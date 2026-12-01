# Commerce Free Gift Block

## Overview

The Commerce Free Gift block drives the "free gift with purchase" experience. It is not a visually-decorated block placed on a page; instead it is initialized programmatically by the cart and mini-cart blocks. On every cart change it calls an Adobe App Builder "totals collector" service to evaluate whether the current cart qualifies for one or more free gifts, and if so, presents a modal in which the customer chooses their gift(s). Selected gifts are validated server-side and added as zero-priced cart lines.

It also adjusts the cart UI for free-gift lines: highlighting the "Free" variant value and binding the displayed line total to the real backend row total so a free line does not show its base price.

## Integration

### Initialization

This block exports a default `initFreeGift()` function rather than the standard `decorate(block)`. It is invoked from:

- [commerce-cart.js](../commerce-cart/commerce-cart.js) — `initFreeGift()` is called inside `decorate()`.
- [commerce-mini-cart.js](../commerce-mini-cart/commerce-mini-cart.js) — `initFreeGift()` is called inside `decorate()`.

`initFreeGift()` is idempotent (guarded by `state.initialized`), so calling it from both the cart and mini-cart is safe. On first call it loads the block CSS, starts a `MutationObserver` over the cart list, and subscribes to the `cart/data` event.

### Block Configuration

All settings live in `config.json` under `public.default.free-gift` and are read live (per access) via `getConfigValue('free-gift.<key>')`, so values resolve regardless of when the block decorates relative to config initialization. There are no hard-coded URLs in the bundle.

| Configuration Key | Type | Default | Description | Required | Side Effects |
|-------------------|------|---------|-------------|----------|--------------|
| `totals-collector-url` | string | undefined | App Builder endpoint that evaluates the cart and returns the free-gift offer / remaining count | Yes | Called on every cart change; no offer is produced if missing/unreachable |
| `validate-add-url` | string | undefined | App Builder endpoint that authorizes and adds a specific selected gift | Yes | Called when the customer confirms a gift; add fails if missing |

The `store` value sent to both endpoints is read from `headers.all.Store` in `config.json` (falling back to `"default"`), so it follows the storefront's existing multi-store configuration rather than duplicating it.

### Request / Response Contracts

**Totals collector** — POST, evaluated on every cart change:

```json
{
  "cartId": "t860DcqV0SpCc1JQGypEmB7SPuPymSUi",
  "customertoken": "",
  "store": "default",
  "selectedFreeGift": []
}
```

```json
{
  "success": true,
  "enabled": true,
  "eligible": true,
  "ruleId": "6d17bbf3-538b-4b12-a7d6-4c94442f16d4",
  "ruleName": "Buy 2 get a bracelet",
  "gifts": [
    { "sku": "BR22", "name": "Bracelet", "optionId": 12, "uid": "Y3VzdG9tLW9wdGlvbi8xMg==", "claimedQty": 1 }
  ],
  "claimedQty": 1,
  "remainingQty": 1
}
```

The response is treated as an offer only when `success`, `enabled` and `eligible` are all `true` **and** `gifts` is non-empty. The picker opens only while `remainingQty > 0`; a response such as `{ "eligible": false, "gifts": [], "remainingQty": 0 }` closes/suppresses it. `claimedQty + remainingQty` is the total entitlement, used for the progress pips.

**Validate-add** — POST, on gift confirmation:

```json
{
  "selectedSku": "BR22",
  "ruleId": "6d17bbf3-538b-4b12-a7d6-4c94442f16d4",
  "cartId": "t860DcqV0SpCc1JQGypEmB7SPuPymSUi",
  "customertoken": "",
  "store": "default"
}
```

The action creates the cart line itself and a backend webhook prices it to zero — the storefront issues no `addProductsToCart` mutation, it only re-fetches the cart. Approval is read from `approved: true`; if the action reports only `success: true` (with no rejection reason) a 2xx is taken as approval.

### URL Parameters

None. (The former `?fgdebug` switch was removed: the backend no longer returns its rules to the storefront.)

### Local Storage

This block does not use localStorage. It reads the `auth_dropin_user_token` cookie (via `getUserTokenCookie()`) and sends its **raw** value as `customertoken` — no encoding and no `meta` wrapper. Guests send an empty string. No customer group is sent: the backend reads the shopper's real group from Commerce with the token, so group-restricted rules (Wholesale, Retailer, …) work. Guest carts are supported.

### Events

#### Event Listeners

- `events.on('cart/data', callback, { eager: true })` — On every cart update it stores the cart, re-applies the free-variant display, and runs `processCart()` to (re)evaluate eligibility.

#### Event Emitters

- This block emits no events. It calls `refreshCart()` from the cart dropin API after adding/reconciling a gift, which in turn republishes `cart/data`.

## Behavior Patterns

### Eligibility Evaluation Flow

1. A `cart/data` event fires (item added, quantity increased/decreased, item removed). The block computes a stable cart signature (`sku:qty` pairs, sorted).
2. If the signature equals the last validated signature (the echo from our own `refreshCart`), evaluation is skipped to avoid an infinite loop.
3. If a validation call is already in flight, the latest cart is stashed as `pendingCart` and evaluated once the in-flight call settles — so no add/qty/remove is ever dropped.
4. Otherwise the totals collector is called (with a per-item cart loader shown during evaluation) and its flat response is parsed into an offer.
5. `refreshCart()` is called so the UI reflects any server-side reconciliation (e.g. removing a free line the customer no longer qualifies for).
6. The backend returns at most one offer (highest-priority rule). `remainingQty` is derived from the cart's own free-gift line items, so it survives logout/login without client-side bookkeeping.

### Gift Selection Flow

1. If `remainingQty > 0` and the offer is not dismissed for the current cart signature, a modal opens with a radio list of available gifts and a progress indicator (pips) when more than one gift is allowed. Gifts with `claimedQty > 0` are marked "Claimed" but stay selectable while entitlement remains.
2. The customer selects a gift and confirms. `validate-add` is called with the offer's `ruleId` and the selected SKU.
3. **As soon as validate-add answers, the picker closes** and the wait moves onto the cart: a blocking loader covers the cart (or mini-cart drawer) until the re-fetched cart reflects the new zero-priced line. One entitlement is optimistically consumed. The customer sees a single "working" state rather than a modal spinner followed by a separate cart repaint.
4. If gifts remain, the refreshed cart carries a new signature, so the normal `cart/data` → totals-collector cycle re-offers the picker for the next gift — the offer is re-read from the backend rather than replayed from a stale snapshot. A successful claim explicitly clears the dismissal memory so the re-offer is never suppressed.
5. A **retryable** rejection keeps the picker open with an inline error (closing it would hide the only feedback). A **terminal** rejection (HTTP 409 / "already claimed" / "already been added" / "fully claimed" / over-selection / "does not qualify" / "not eligible" / "currently disabled") closes it quietly.
6. If the customer dismisses the modal with gifts still available, that cart signature is remembered so the popup does not nag for the same cart state.

### Loaders

Two loaders, covering the two consecutive waits a cart change produces:

| Class | Scope | Shown while |
|-------|-------|-------------|
| `free-gift-item-loading` | the one cart line | that line's own quantity / remove GraphQL mutation is in flight — from the click until the updated cart comes back |
| `free-gift-loading` | whole cart / mini-cart drawer | the totals collector is evaluating the updated cart, and while a claimed gift is being added + re-fetched |

A quantity change therefore reads as: spinner on the line being changed → line settles → whole-cart spinner while eligibility is re-evaluated. The line-level phase matters because that mutation is by far the slower of the two.

**How the per-line phase is detected.** The block does not own that mutation — the cart drop-in does. The drop-in tracks in-flight lines in an internal `itemsLoading: Set<uid>` and reflects it by disabling that line's quantity field and remove button, but renders no spinner. Both `disabled` flags derive from `itemsLoading.has(uid)` and nothing else, so the block keys off them (`[name="quantity"]:disabled`, `[data-testid="cart-item-remove-button"]:disabled`) rather than reaching into drop-in internals. The `+`/`−` buttons are deliberately **not** used as a signal: decrement is disabled at quantity 1 as a normal state. Detection rides the existing `MutationObserver`, which also watches the `disabled` attribute since a line going busy is an attribute flip rather than a re-render.

The whole-cart loader is reference-counted, so overlapping work (an evaluation plus a gift add) never hides it early, and it uses a dedicated class so the cart drop-in — which clears its own loading state on every `cart/data` — cannot strip it mid-evaluation. Its spinner is pinned to the viewport on the cart page (which can be taller than the viewport) and centred within the drawer for the mini cart.

### Free-Variant Line Display

- A `MutationObserver` watches the cart list (which the dropin re-renders asynchronously) and re-applies display tweaks; dataset guards prevent the block's own writes from re-triggering it.
- Lines whose value text is "Free" get the `free-gift-variant-free` highlight.
- For a non-discounted free line, the displayed line total is bound to the backend `rowTotal` / `rowTotalIncludingTax` from the cart query. Discounted lines already render correctly and are left untouched. The unit price is never modified.

## Error Handling

- **Config not initialized / missing keys**: `fgConfig()` returns `undefined`; a missing URL is logged and treated as "no offer", so the popup stays closed.
- **No customer token**: A guest cart sends `customertoken: ""`. This is a supported state, not an error — the backend decides eligibility.
- **Totals collector failure**: Non-OK responses, error bodies, malformed/`success: false` payloads, and network errors are logged as warnings and treated as "no offer" — the modal closes / does not open.
- **Validate-add rejection**: Terminal rejections (HTTP 409, or "already claimed / already been added / fully claimed / over-selected / does not qualify / not eligible / currently disabled" messages) set remaining to 0 and close the popup quietly. Non-terminal rejections surface an inline error in the modal so the customer can retry.
- **refreshCart failure**: Logged as a warning; the rest of the flow continues.
