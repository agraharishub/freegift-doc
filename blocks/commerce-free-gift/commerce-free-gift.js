import { events } from '@dropins/tools/event-bus.js';
import { refreshCart } from '@dropins/storefront-cart/api.js';
import { getConfigValue } from '@dropins/tools/lib/aem/configs.js';
import createModal from '../modal/modal.js';
import { loadCSS } from '../../scripts/aem.js';
import { getUserTokenCookie } from '../../scripts/initializers/index.js';

// Read live (per access) rather than cached once at init, so values resolve
// correctly no matter when this block decorates relative to config init, and so
// there is a single source of truth — no hard-coded URLs in the bundle.
function cfg(path) {
  try {
    const value = getConfigValue(path);
    if (value !== undefined && value !== null && value !== '') return value;
  } catch {
    // config not initialised yet
  }
  return undefined;
}

// The free-gift endpoints live in config.json under `public.default.free-gift`:
//   totals-collector-url, validate-add-url.
function fgConfig(key) {
  return cfg(`free-gift.${key}`);
}

const state = {
  initialized: false,
  modal: null,
  modalContent: null,
  modalBusy: false,
  offer: null,
  remaining: 0,
  inflight: null,
  dismissedSignature: null,
  lastSignature: null,
  lastValidatedSig: null,
  pendingCart: null,
  cart: null,
  observer: null,
};

/* ----------------------------------------------------------------------------
 * Request payload building
 *
 * Both App Builder actions take the customer token raw — no encoding, no `meta`
 * wrapper. A guest sends an empty string (not null/omitted) so the action never
 * has to interpret a missing field.
 * ------------------------------------------------------------------------- */

function customerToken() {
  const raw = getUserTokenCookie();
  if (!raw) return '';
  // Cookies can come back quote-wrapped or whitespace-padded — normalise first.
  return String(raw).trim().replace(/^"+|"+$/g, '');
}

function storeCode() {
  return cfg('headers.all.Store') || 'default';
}

// Evaluation payload for the totals collector. `selectedFreeGift` is a plain SKU
// list; it stays empty on cart-update evaluations because there is no customer
// selection at that point — claiming goes through validate-add's `selectedSku`,
// and the backend derives claimed/remaining from the cart's own free-gift lines.
// No customer group is sent: the action reads the shopper's real group from
// Commerce with the token, so group-restricted rules (Wholesale, Retailer, …)
// match correctly.
function collectorPayload(cartId, selectedSkus = []) {
  return {
    cartId,
    customertoken: customerToken(),
    store: storeCode(),
    selectedFreeGift: selectedSkus,
  };
}

/* ----------------------------------------------------------------------------
 * App Builder API
 * ------------------------------------------------------------------------- */

function cartSignature(cart) {
  if (!cart?.items?.length) return '';
  return cart.items
    .map((i) => `${i.sku}:${i.quantity}`)
    .sort()
    .join('|');
}

// The collector answers with a flat offer:
//   { success, enabled, eligible, ruleId, ruleName, gifts[], claimedQty, remainingQty }
// Anything else — rule disabled, cart not eligible, no gifts — means "no offer",
// and the popup stays closed. `claimedQty`/`remainingQty` are computed backend-side
// from the cart's own free-gift line items, so they are the single source of truth
// and survive logout/login without any client-side bookkeeping.
function parseOffer(data) {
  if (!data || typeof data !== 'object' || Array.isArray(data)) return null;
  if (data.success !== true || data.enabled !== true || data.eligible !== true) return null;

  const gifts = Array.isArray(data.gifts) ? data.gifts.filter((gift) => gift?.sku) : [];
  if (!gifts.length) return null;

  const claimedQty = Math.max(0, Number(data.claimedQty) || 0);
  const remainingQty = Math.max(0, Number(data.remainingQty) || 0);

  return {
    ruleId: data.ruleId ?? null,
    ruleName: data.ruleName ?? '',
    gifts,
    claimedQty,
    remainingQty,
    // Total entitlement for this rule, used for the progress pips.
    totalQty: claimedQty + remainingQty,
  };
}

async function collectTotals(cartId) {
  const url = fgConfig('totals-collector-url');
  if (!url) {
    console.warn('[free-gift] free-gift.totals-collector-url is not configured');
    return null;
  }
  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(collectorPayload(cartId)),
    });
    if (!res.ok) {
      console.warn('[free-gift] totals collector request failed:', res.status);
      return null;
    }
    const data = await res.json();
    if (data?.error) {
      console.warn('[free-gift] totals collector returned error:', data.error);
      return null;
    }
    return parseOffer(data);
  } catch (err) {
    console.warn('[free-gift] totals collector request error:', err.message);
    return null;
  }
}

async function validateAddFreeGift({ cartId, ruleId, selectedSku }) {
  const url = fgConfig('validate-add-url');
  if (!url) {
    return { approved: false, error: 'Free gifts are not available right now.' };
  }
  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        selectedSku,
        ruleId,
        cartId,
        customertoken: customerToken(),
        store: storeCode(),
      }),
    });
    const rawText = await res.text();
    let body = null;
    try { body = rawText ? JSON.parse(rawText) : null; } catch { /* non-JSON */ }
    console.debug('[free-gift] validate-add response:', { status: res.status, body });

    // Contract: { success, data: { approved, freegiftLineId, gift, selectedSku } }
    const inner = body?.data && typeof body.data === 'object' ? body.data : body;

    // A refusal that no other selection can fix is terminal — close the popup
    // instead of re-offering a choice that will keep being rejected: the
    // entitlement is used up, the cart no longer qualifies, the shopper's group
    // isn't eligible, or free gifts are switched off.
    const isTerminal = (status, msg) => status === 409
      || /already (in the cart|claimed|been added)|over[- ]?select|fully claimed|all \d+ free|does not qualify|not eligible|currently disabled/i.test(msg || '');

    if (!res.ok) {
      const reason = inner?.error || inner?.reason || inner?.message || rawText;
      return {
        approved: false,
        terminal: isTerminal(res.status, reason),
        error: `Validation failed (${res.status}): ${reason || 'no detail'}`,
      };
    }
    // An explicit `approved` flag wins; when the action reports only `success`
    // (and no rejection reason) a 2xx is taken as approval.
    const approved = inner?.approved === true
      || (inner?.approved === undefined && (inner?.success === true || body?.success === true));

    if (!approved) {
      const reason = inner?.error || inner?.reason || inner?.message || inner?.code;
      return {
        approved: false,
        terminal: isTerminal(res.status, reason),
        error: reason || 'This free gift is no longer available.',
      };
    }

    return {
      approved: true,
      sku: inner.selectedSku || inner.gift?.sku || selectedSku,
      // Set when the gift was added but could not be marked as free, so the price
      // webhook may not zero it. The add itself still succeeded.
      warning: (typeof body?.warning === 'string' && body.warning) || null,
    };
  } catch (err) {
    return { approved: false, error: err?.message || 'Validation request error' };
  }
}

/* ----------------------------------------------------------------------------
 * Free-variant line display
 *
 * Free gifts are separate cart lines. The dropin renders a line's TOTAL from
 * `original_row_total` (the pre-discount value), so a free line shows its base
 * price even though the cart's actual `row_total` is whatever the backend set
 * (e.g. 0). We don't force or hard-code anything — we just bind the displayed
 * line total to the real backend value from the cart query (`rowTotal` /
 * `rowTotalIncludingTax`), and highlight the "Free" option value. The unit price
 * is left untouched so the product's base price stays visible.
 * ------------------------------------------------------------------------- */

// The line-total elements and the cart-model field that holds the real backend
// value for each (from the customerCart query: row_total / row_total_including_tax).
const LINE_TOTAL_BINDINGS = [
  { testid: 'regular-item-total', field: 'rowTotal' },
  { testid: 'including-tax-item-total', field: 'rowTotalIncludingTax' },
];

function getCurrency(cart) {
  return (
    cart?.subtotal?.excludingTax?.currency
    || cart?.subtotal?.includingTax?.currency
    || cart?.items?.[0]?.regularPrice?.currency
    || 'USD'
  );
}

function formatMoney(amount, currency) {
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(amount);
  } catch {
    return `$${Number(amount).toFixed(2)}`;
  }
}

// Normalise leaf text (collapse nbsp/whitespace, lowercase) for matching.
function normText(s) {
  return (s || '').replace(/\s+/g, ' ').trim().toLowerCase();
}

// True for a leaf element that renders the free variant value, e.g. "Free" or
// "Variant: Free" — regardless of which tag the dropin used.
function isFreeLeaf(el) {
  if (el.childElementCount) return false;
  const text = normText(el.textContent);
  return text === 'free' || /[:\-–]\s*free$/.test(text);
}

// Bind the displayed line total to the cart query's actual row total for this
// item (no hard-coded value). Leaves the unit price as the product's base price.
function bindBackendLineTotal(entry, item) {
  if (!item) return;
  LINE_TOTAL_BINDINGS.forEach(({ testid, field }) => {
    const price = item[field];
    if (!price || price.value == null) return;
    const formatted = formatMoney(price.value, price.currency || getCurrency(state.cart));
    entry.querySelectorAll(`[data-testid="${testid}"]`).forEach((el) => {
      if (el.dataset.freeGiftTotal === formatted) return;
      el.dataset.freeGiftTotal = formatted;
      el.textContent = formatted;
    });
  });
}

// Highlight the "Free" value and show the backend line total on every
// free-variant cart line. A paid line has no "Free" leaf, so it's left untouched.
function applyFreeVariantDisplay() {
  const items = state.cart?.items || [];
  document.querySelectorAll('[data-testid^="cart-list-item-entry-"]').forEach((entry) => {
    let isFree = false;
    entry.querySelectorAll('*').forEach((el) => {
      if (!isFreeLeaf(el)) return;
      isFree = true;
      if (el.dataset.freeGiftHi !== '1') {
        el.dataset.freeGiftHi = '1';
        el.classList.add('free-gift-variant-free');
      }
    });
    if (!isFree) return;

    // A discounted line already renders correctly: `regular-item-total` is the
    // struck-through ORIGINAL price and a separate `discount-total` shows the
    // actual (already $0). Touching it would strike through $0.00. Only a
    // non-discounted line (no `discount-total`) shows the wrong base price on
    // `regular-item-total`, so bind the backend total only in that case.
    if (entry.querySelector('[data-testid="discount-total"]')) return;

    const uid = (entry.getAttribute('data-testid') || '').replace('cart-list-item-entry-', '');
    bindBackendLineTotal(entry, items.find((i) => i.uid === uid));
  });
}

/* ----------------------------------------------------------------------------
 * Per-line loader for the cart's own quantity / remove mutation
 *
 * Changing a line's quantity runs a GraphQL mutation that can take seconds. The
 * dropin tracks which lines are mid-update in an internal `itemsLoading` set and
 * reflects it by disabling that line's quantity field and remove button — but it
 * renders no spinner, so the line just sits there looking inert for the whole
 * wait. Both of those `disabled` flags come from `itemsLoading.has(uid)` and
 * nothing else, which makes them a reliable per-line "busy" signal to hang a
 * loader on without reaching into dropin internals.
 * ------------------------------------------------------------------------- */

// The quantity FIELD and the remove button only — never the +/- buttons, whose
// disabled state is a normal thing (decrement is disabled at quantity 1) and has
// nothing to do with an in-flight update.
const ITEM_BUSY_SELECTOR = '[name="quantity"]:disabled, [data-testid="cart-item-remove-button"]:disabled';

function applyItemLoaders() {
  document.querySelectorAll('[data-testid^="cart-list-item-entry-"]').forEach((entry) => {
    const busy = !!entry.querySelector(ITEM_BUSY_SELECTOR);
    // Only write when the state actually flips, so this stays a no-op on the many
    // unrelated re-render passes.
    if (entry.classList.contains('free-gift-item-loading') !== busy) {
      entry.classList.toggle('free-gift-item-loading', busy);
    }
  });
}

// The dropin re-renders the cart list asynchronously, so re-apply on DOM changes.
// Cheap and self-limiting: the dataset guards mean our own writes don't re-trigger.
function startFreeLineObserver() {
  if (state.observer) return;
  // The dropin re-renders the cart list in many small mutations, so a raw
  // observer callback ran the full-cart-list scan (applyFreeVariantDisplay) once
  // per mutation. Coalesce each burst into a single pass on the next frame — the
  // resulting DOM is identical, just far fewer runs.
  let scheduled = false;
  const schedule = () => {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      applyFreeVariantDisplay();
      applyItemLoaders();
    });
  };
  state.observer = new MutationObserver(schedule);
  // `disabled` is watched as well as the DOM tree: a line going busy is an
  // attribute flip on an existing element, not a re-render. The filter keeps this
  // narrow, and our own writes touch `class`, so they can't retrigger the pass.
  state.observer.observe(document.body, {
    childList: true,
    subtree: true,
    attributes: true,
    attributeFilter: ['disabled'],
  });
}

/* ----------------------------------------------------------------------------
 * Cart loader
 *
 * One loader covering the whole cart (and mini-cart drawer), shown while the
 * totals collector evaluates a cart change and while a claimed gift is being
 * added + the cart re-fetched. A single overlay reads as one "working" state,
 * rather than a spinner appearing on every line at once.
 *
 * Reference-counted so overlapping work (an evaluation and a gift add) can't hide
 * it before both finish.
 * ------------------------------------------------------------------------- */

const LOADER = 'free-gift-loading';
let loaderCount = 0;

function cartLoaderTargets() {
  return document.querySelectorAll('.commerce-cart, .commerce-mini-cart');
}

function showCartLoader() {
  loaderCount += 1;
  cartLoaderTargets().forEach((el) => el.classList.add(LOADER));
}

function hideCartLoader() {
  loaderCount = Math.max(0, loaderCount - 1);
  if (loaderCount === 0) {
    cartLoaderTargets().forEach((el) => el.classList.remove(LOADER));
  }
}

/* ----------------------------------------------------------------------------
 * Gift warning notice
 *
 * Shown when validate-add added the gift but reports a `warning`. The popup has
 * closed by then and the cart re-renders its own markup, so the notice lives on
 * document.body and stays until the shopper dismisses it.
 * ------------------------------------------------------------------------- */

function showGiftWarning(message) {
  document.querySelector('.free-gift-notice')?.remove();

  const notice = document.createElement('div');
  notice.className = 'free-gift-notice';
  notice.setAttribute('role', 'alert');

  const text = document.createElement('p');
  text.className = 'free-gift-notice__text';
  text.textContent = message;

  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'free-gift-notice__close';
  close.setAttribute('aria-label', 'Dismiss');
  close.textContent = '×';
  close.addEventListener('click', () => notice.remove());

  notice.appendChild(text);
  notice.appendChild(close);
  document.body.appendChild(notice);
}

/* ----------------------------------------------------------------------------
 * Gift selection popup
 * ------------------------------------------------------------------------- */

// (Re)render the picker into the persistent modal content node. Called on first
// open and again after every successful claim while gifts remain, so the popup
// stays up until the customer has consumed their full entitlement.
function renderPicker(offer, remaining, onConfirm) {
  const wrap = state.modalContent;
  if (!wrap) return;
  wrap.innerHTML = '';
  // A fresh render is always idle — clear any busy state left over from the
  // previous round, otherwise the list keeps `pointer-events: none`.
  wrap.classList.remove('free-gift--busy');
  state.modalBusy = false;

  const title = document.createElement('h2');
  title.className = 'free-gift__title';
  title.textContent = 'You qualify for a FREE gift!';
  wrap.appendChild(title);

  // `totalQty` is the entitlement snapshot from the collector (claimed +
  // remaining); `remaining` is what is left right now, decrementing as gifts are
  // claimed without another round-trip.
  const total = offer.totalQty || remaining;
  const claimed = Math.max(0, total - remaining);

  const subtitle = document.createElement('p');
  subtitle.className = 'free-gift__subtitle';
  subtitle.textContent = remaining === 1
    ? 'Choose your free gift (1 remaining).'
    : `Choose your free gifts — ${remaining} of ${total} remaining.`;
  wrap.appendChild(subtitle);

  if (total > 1) {
    const progress = document.createElement('div');
    progress.className = 'free-gift__progress';
    for (let i = 0; i < total; i += 1) {
      const pip = document.createElement('span');
      pip.className = `free-gift__pip${i < claimed ? ' free-gift__pip--done' : ''}`;
      progress.appendChild(pip);
    }
    wrap.appendChild(progress);
  }

  const list = document.createElement('div');
  list.className = 'free-gift__list';

  let selectedSku = null;
  const confirmBtn = document.createElement('button');

  offer.gifts.forEach((gift, idx) => {
    const id = `free-gift-opt-${idx}`;
    const row = document.createElement('label');
    row.className = 'free-gift__item';
    row.htmlFor = id;

    const radio = document.createElement('input');
    radio.type = 'radio';
    radio.name = 'free-gift-choice';
    radio.id = id;
    radio.value = gift.sku;
    radio.className = 'free-gift__radio';
    radio.addEventListener('change', () => {
      selectedSku = gift.sku;
      confirmBtn.disabled = false;
    });

    const info = document.createElement('div');
    info.className = 'free-gift__info';

    const name = document.createElement('span');
    name.className = 'free-gift__name';
    name.textContent = gift.name;

    const sku = document.createElement('span');
    sku.className = 'free-gift__sku';
    sku.textContent = `SKU: ${gift.sku}`;

    info.appendChild(name);
    info.appendChild(sku);

    // Already in the cart from an earlier round — flagged, but still selectable
    // while entitlement remains (the backend has the final say).
    const claimedQty = Math.max(0, Number(gift.claimedQty) || 0);
    if (claimedQty > 0) {
      row.classList.add('free-gift__item--claimed');
      const claimedNote = document.createElement('span');
      claimedNote.className = 'free-gift__claimed';
      claimedNote.textContent = claimedQty > 1 ? `Claimed ×${claimedQty}` : 'Claimed';
      info.appendChild(claimedNote);
    }

    const badge = document.createElement('span');
    badge.className = 'free-gift__badge';
    badge.textContent = 'FREE';

    row.appendChild(radio);
    row.appendChild(info);
    row.appendChild(badge);
    list.appendChild(row);
  });

  wrap.appendChild(list);

  const errorEl = document.createElement('p');
  errorEl.className = 'free-gift__error';
  errorEl.hidden = true;
  wrap.appendChild(errorEl);

  const actions = document.createElement('div');
  actions.className = 'free-gift__actions';

  confirmBtn.type = 'button';
  confirmBtn.className = 'free-gift__btn free-gift__btn--primary';
  confirmBtn.disabled = true;

  const confirmSpinner = document.createElement('span');
  confirmSpinner.className = 'free-gift__spinner';
  confirmSpinner.hidden = true;
  const confirmLabel = document.createElement('span');
  confirmLabel.className = 'free-gift__btn-label';
  const idleLabel = remaining > 1 ? 'Add this gift' : 'Add free gift to cart';
  confirmLabel.textContent = idleLabel;
  confirmBtn.appendChild(confirmSpinner);
  confirmBtn.appendChild(confirmLabel);

  const setLoading = (loading) => {
    state.modalBusy = loading;
    confirmBtn.disabled = loading || !selectedSku;
    confirmSpinner.hidden = !loading;
    confirmLabel.textContent = loading ? 'Adding to cart…' : idleLabel;
    wrap.classList.toggle('free-gift--busy', loading);
  };

  confirmBtn.addEventListener('click', async () => {
    if (!selectedSku) return;
    errorEl.hidden = true;
    errorEl.textContent = '';
    setLoading(true);
    try {
      await onConfirm(selectedSku);
    } catch (err) {
      console.error('[free-gift] add failed:', err);
      errorEl.textContent = err?.message || 'Could not add the free gift. Please try again.';
      errorEl.hidden = false;
      setLoading(false);
    }
  });

  actions.appendChild(confirmBtn);
  wrap.appendChild(actions);
}

function closeModal() {
  state.modal?.removeModal();
  state.modal = null;
  state.modalContent = null;
  state.modalBusy = false;
  state.offer = null;
}

// The validate-add action adds the free-gift line server-side, so an immediate
// re-fetch can race the backend commit and miss the new line. Re-fetch until the
// line actually shows up (item count grew, or the gift sku is present), with a
// short backoff between tries. Each refreshCart() emits cart/data, which updates
// state.cart and re-renders the list — no full page reload needed.
async function reloadCartForGift({ expectedSku, beforeCount = 0 }, attempts = 3) {
  for (let i = 0; i < attempts; i += 1) {
    // eslint-disable-next-line no-await-in-loop
    await refreshCart().catch((err) => console.warn('[free-gift] refreshCart failed:', err));
    const items = state.cart?.items || [];
    const added = items.length > beforeCount
      || (expectedSku && items.some((it) => it.sku === expectedSku));
    if (added) return;
    // eslint-disable-next-line no-await-in-loop
    await new Promise((resolve) => { setTimeout(resolve, 400); });
  }
}

async function handleConfirm(sku) {
  const cartId = state.cart?.id;
  if (!cartId) throw new Error('Cart is not ready yet. Please try again.');

  const { offer } = state;
  const ruleId = offer?.ruleId ?? null;
  const beforeCount = state.cart?.items?.length || 0;

  const approval = await validateAddFreeGift({ cartId, ruleId, selectedSku: sku });
  if (!approval?.approved) {
    if (approval?.terminal) {
      // Entitlement is exhausted server-side — stop offering and close quietly.
      console.debug('[free-gift] validate-add says no more gifts available — closing popup');
      state.remaining = 0;
      state.dismissedSignature = state.lastSignature;
      closeModal();
      return;
    }
    throw new Error(approval?.error || 'This free gift is no longer available.');
  }

  // Approved: the action added the gift as its own cart line (priced to zero by
  // the backend webhook). Optimistically consume one entitlement; the next
  // totals-collector call reconciles remaining against the cart's free-gift lines.
  state.remaining = Math.max(0, (state.remaining || 0) - 1);

  // The answer has arrived, so the picker's job is done — hide it immediately and
  // move the wait onto the cart itself. The customer gets one clear "working"
  // state over the cart instead of a modal spinner followed by a cart repaint.
  closeModal();

  // Don't let the close suppress the next offer: dismissal memory exists for the
  // user closing the dialog themselves, not for a successful claim.
  state.dismissedSignature = null;

  // Re-fetch until the new line actually shows up (retries cover backend eventual
  // consistency). The cart stays under the blocking loader for the whole wait.
  showCartLoader();
  try {
    await reloadCartForGift({ expectedSku: approval.sku || sku, beforeCount });
  } finally {
    hideCartLoader();
  }

  if (approval.warning) {
    console.warn('[free-gift] gift added but not recorded:', approval.warning);
    showGiftWarning(approval.warning);
  }

  // If entitlement remains, the refreshed cart carries a new signature, so the
  // cart/data → totals-collector cycle re-offers the picker for the next gift.
  // No manual re-render needed — the offer is re-read from the backend instead of
  // being replayed from a stale snapshot.
}

async function openOrUpdateGiftModal(offer, remaining) {
  state.offer = offer;

  // Already open: only repaint when the entitlement actually changed and the
  // user isn't mid-add, so a background cart refresh doesn't stack a second
  // dialog or wipe an in-progress selection.
  if (state.modal) {
    if (!state.modalBusy && remaining !== state.remaining) {
      state.remaining = remaining;
      renderPicker(offer, remaining, handleConfirm);
    }
    return;
  }

  state.remaining = remaining;
  const content = document.createElement('div');
  content.className = 'free-gift';
  state.modalContent = content;
  renderPicker(offer, remaining, handleConfirm);

  state.modal = await createModal([content]);
  state.modal.block?.setAttribute('id', 'free-gift-modal');
  state.modal.block?.classList.add('free-gift-modal-wrapper');

  const dialog = state.modal.block?.querySelector('dialog');
  dialog?.addEventListener('close', () => {
    if (state.modal) {
      // User dismissed with gifts still available — don't nag for this cart state.
      state.dismissedSignature = state.lastSignature;
      state.modal = null;
      state.modalContent = null;
      state.offer = null;
      state.modalBusy = false;
    }
  });

  state.modal.showModal();
}

/* ----------------------------------------------------------------------------
 * Orchestration
 * ------------------------------------------------------------------------- */

async function processCart(cart) {
  if (!cart?.id || !cart.items?.length) {
    closeModal();
    state.dismissedSignature = null;
    state.lastSignature = '';
    state.lastValidatedSig = '';
    return;
  }

  const sig = cartSignature(cart);
  state.lastSignature = sig;

  // Skip only the echo from our own refreshCart (identical cart) — otherwise the
  // re-fetch below would loop forever. Every real change has a new signature.
  if (sig === state.lastValidatedSig) return;

  // A change arrived while a previous call is still running: remember the latest
  // cart and validate it as soon as the in-flight call settles, so no add / qty /
  // remove is ever dropped.
  if (state.inflight) {
    state.pendingCart = cart;
    return;
  }

  state.lastValidatedSig = sig;
  // Show the cart loader only while the totals collector is evaluating; hide it
  // as soon as the response arrives. The cart-update graphql (refreshCart below)
  // uses the cart's own loader, not this one.
  showCartLoader();
  state.inflight = collectTotals(cart.id).finally(() => {
    state.inflight = null;
    const pending = state.pendingCart;
    state.pendingCart = null;
    if (pending && cartSignature(pending) !== state.lastValidatedSig) {
      processCart(pending);
    }
  });
  const offer = await state.inflight;
  hideCartLoader();

  // The totals collector reconciles the cart server-side — e.g. it removes a
  // "Variant: Free" line the customer is no longer eligible for (paid qty fell
  // below the threshold). Re-fetch so the UI reflects any such change; the
  // resulting cart/data repaints the lines (and, with a new signature, triggers
  // one more evaluation that then settles).
  refreshCart().catch((err) => console.warn('[free-gift] refreshCart failed:', err));

  // Not enabled / not eligible / no gifts → nothing to offer.
  if (!offer) {
    closeModal();
    return;
  }

  const remaining = offer.remainingQty;

  // Entitlement fully consumed — popup stays closed (also the logout/login case,
  // since remainingQty is derived from the cart's own free-gift lines).
  if (remaining <= 0) {
    console.debug('[free-gift] no remaining free gifts — popup will not open');
    closeModal();
    return;
  }

  // Respect an explicit dismissal for the current cart state (but always keep an
  // already-open modal in sync with the latest remaining count).
  if (!state.modal && state.dismissedSignature && state.dismissedSignature === sig) {
    console.debug('[free-gift] popup dismissed for current cart signature, skipping');
    return;
  }
  if (!state.modal) state.dismissedSignature = null;

  console.debug(`[free-gift] ${remaining} free gift(s) remaining — showing popup`, offer.gifts);
  openOrUpdateGiftModal(offer, remaining);
}

export default function initFreeGift() {
  if (state.initialized) return;
  state.initialized = true;

  loadCSS(`${window.hlx.codeBasePath}/blocks/commerce-free-gift/commerce-free-gift.css`);
  startFreeLineObserver();

  // Call the totals collector immediately on every cart change (add / remove /
  // qty update). processCart de-dupes in-flight calls, so rapid changes won't
  // stack requests.
  events.on('cart/data', (cart) => {
    state.cart = cart;
    applyFreeVariantDisplay();
    applyItemLoaders();
    processCart(cart);
  }, { eager: true });
}
