/**
 * Eighteentec_Freegift
 *
 * Watches the cart, asks the App Builder totals collector whether a free gift is due,
 * and lets the customer claim one.
 *
 * @copyright Copyright (c) 18th Digitech
 */
define([
    'uiComponent',
    'ko',
    'jquery',
    'underscore',
    'Magento_Customer/js/customer-data',
    'mage/translate',
    'Magento_Ui/js/modal/modal',
    'mage/cookies'
], function (Component, ko, $, _, customerData, $t) {
    'use strict';

    var SHOWN_KEY = 'eighteentec-freegift-shown',
        REMOVED_KEY = 'eighteentec-freegift-removed',
        CLAIMED_KEY = 'eighteentec-freegift-claimed';

    return Component.extend({
        defaults: {
            template: 'Eighteentec_Freegift/popup',
            statusUrl: '',
            addUrl: '',
            popupTitle: '',
            autoOpen: true,
            oncePerState: true,
            showTrigger: true,
            reloadCartPage: true,
            isCartPage: false,
            refreshDelay: 0
        },

        /** @inheritdoc */
        initialize: function () {
            this._super();

            this.ruleId = null;
            this.stateKey = '';
            this.modalElement = null;
            this.openPending = false;
            this.modalOpen = false;
            this.skipNextAutoOpen = false;
            this.lastCartSignature = null;
            this.loaderCount = 0;
            this.isReloadingPage = false;

            this.requestState = _.debounce(this.requestState.bind(this), this.refreshDelay);

            this.watchCart();

            return this;
        },

        /** @inheritdoc */
        initObservable: function () {
            this._super();

            this.gifts = ko.observableArray([]);
            this.selectedSku = ko.observable(null);
            this.remainingQty = ko.observable(0);
            this.isEligible = ko.observable(false);
            this.isLoading = ko.observable(false);
            this.errorMessage = ko.observable('');

            this.canSubmit = ko.computed(function () {
                return !!this.selectedSku() && !this.isLoading();
            }, this);

            this.subtitle = ko.computed(function () {
                var remaining = this.remainingQty();

                return remaining === 1
                    ? $t('Choose your free gift (1 remaining).')
                    : $t('Choose your free gift (%1 remaining).').replace('%1', remaining);
            }, this);

            this.showTriggerButton = ko.computed(function () {
                return this.showTrigger && this.isEligible();
            }, this);

            return this;
        },

        /**
         * Re-checks the offer whenever the cart contents change - an add, a quantity
         * increase/decrease or a removal all bump the `cart` customer-data section.
         */
        watchCart: function () {
            var cart = customerData.get('cart');

            this.lastCartSignature = this.getCartSignature(cart());

            cart.subscribe(function (data) {
                var signature = this.getCartSignature(data);

                if (signature === this.lastCartSignature) {
                    return;
                }

                this.lastCartSignature = signature;
                this.requestState(true);
            }, this);

            this.requestState(false);
        },

        /**
         * Fingerprints the cart so unrelated section reloads do not trigger a call.
         *
         * @param {Object} data
         * @return {String}
         */
        getCartSignature: function (data) {
            if (!data || typeof data.summary_count === 'undefined') {
                return 'unknown';
            }

            return JSON.stringify({
                count: data.summary_count,
                subtotal: data.subtotalAmount,
                items: _.map(data.items || [], function (item) {
                    return [item.product_sku || item.item_id, item.qty];
                })
            });
        },

        /**
         * @param {Boolean} cartChanged - true when triggered by a cart update
         */
        requestState: function (cartChanged) {
            var self = this,
                // A claimed gift can be taken back out by this check (e.g. "buy 6 get 1" and the
                // cart drops to 5), so block the page while it runs. On the cart page this
                // includes the check right after "Update Shopping Cart" reloads the page.
                withLoader = this.hasClaimedGift() && (cartChanged === true || this.isCartPage);

            if (!this.statusUrl) {
                return;
            }

            if (withLoader) {
                this.startLoader();
            }

            $.ajax({
                url: this.statusUrl,
                type: 'POST',
                dataType: 'json',
                global: false,
                showLoader: false,
                data: {
                    'form_key': $.mage.cookies.get('form_key')
                }
            }).done(function (response) {
                self.applyState(response, cartChanged === true);
            }).fail(function () {
                self.isEligible(false);
                self.closePopup();
            }).always(function () {
                if (withLoader) {
                    self.stopLoader();
                }
            });
        },

        /**
         * @param {Object} state
         * @param {Boolean} cartChanged
         */
        applyState: function (state, cartChanged) {
            var gifts, skus;

            this.handleRemovedGifts(state);
            this.setClaimedQty(state && state.claimedQty);

            gifts = this.eligibleGifts(state);

            if (!gifts) {
                this.isEligible(false);
                this.gifts([]);
                this.closePopup();

                // Re-arm the once-per-state guard. The state key fingerprints the offer,
                // not the claim history, so a cart that qualifies again after the gift is
                // removed rebuilds the exact key that was already marked as shown - the
                // popup would then stay hidden for the rest of the session. Clearing the
                // marker while no offer stands means the next qualifying state counts as
                // unseen, without nagging on repeat views of a state that still holds.
                this.stateKey = '';
                this.setShownStateKey('');

                return;
            }

            this.ruleId = state.ruleId;
            this.stateKey = state.stateKey || '';
            this.remainingQty(state.remainingQty || 0);
            this.gifts(gifts);
            this.isEligible(true);

            skus = _.pluck(gifts, 'sku');

            if (!_.contains(skus, this.selectedSku())) {
                this.selectedSku(null);
            }

            if (this.shouldAutoOpen(cartChanged)) {
                this.openPopup();
            }
        },

        /**
         * Every one of these has to hold before the popup may be considered:
         * a plain object envelope, success, enabled, eligible, and at least one gift
         * carrying a SKU. Anything else means no popup.
         *
         * @param {Object} state
         * @return {Array|null} the usable gifts, or null when not eligible
         */
        eligibleGifts: function (state) {
            var gifts;

            if (!_.isObject(state) || _.isArray(state) || state.error) {
                return null;
            }

            if (state.success !== true || state.enabled !== true || state.eligible !== true) {
                return null;
            }

            if (!_.isArray(state.gifts)) {
                return null;
            }

            gifts = _.filter(state.gifts, function (gift) {
                return _.isObject(gift) && !!gift.sku;
            });

            return gifts.length ? gifts : null;
        },

        /**
         * The collector removes gifts server-side when the cart stops qualifying.
         * Refresh the cart sections once so the storefront stops showing the gift line.
         *
         * The refresh re-fires the cart subscription, but the next response no longer
         * reports the removal, so this settles after a single round trip.
         *
         * @param {Object} state
         */
        handleRemovedGifts: function (state) {
            var removed = state && state.removedGifts,
                signature;

            if (!removed || !removed.length) {
                // Clear the marker so a later, genuinely new removal is acted on again.
                this.writeStorage(REMOVED_KEY, '');

                return;
            }

            // Act on each distinct removal once only, and remember it across page loads:
            // a collector that keeps echoing the same removal must never put the cart
            // page into a reload loop.
            signature = JSON.stringify(removed);

            if (signature === this.readStorage(REMOVED_KEY)) {
                return;
            }

            this.writeStorage(REMOVED_KEY, signature);
            this.skipNextAutoOpen = true;

            if (this.reloadCartPage && this.isCartPage) {
                // The cart section was cached before the gift was removed; mark it stale
                // so the minicart reloads it after the page reload.
                customerData.invalidate(['cart']);
                this.reloadPage();

                return;
            }

            // Keep the page blocked until the minicart no longer shows the removed gift.
            this.startLoader();
            $.when(customerData.reload(['cart'], true)).always(this.stopLoader.bind(this));
        },

        /**
         * Auto-opens on every cart change; on plain page views it opens only once per
         * offer state so the customer is not nagged on each navigation.
         *
         * @param {Boolean} cartChanged
         * @return {Boolean}
         */
        shouldAutoOpen: function (cartChanged) {
            if (!this.autoOpen) {
                return false;
            }

            if (this.skipNextAutoOpen) {
                this.skipNextAutoOpen = false;

                return false;
            }

            if (cartChanged || !this.oncePerState) {
                return true;
            }

            return this.getShownStateKey() !== this.stateKey;
        },

        /**
         * Wires the Magento modal once the template has rendered.
         *
         * @param {Element} element
         */
        initModal: function (element) {
            this.modalElement = $(element);

            var self = this;

            this.modalElement.modal({
                type: 'popup',
                modalClass: 'eighteen-freegift-modal',
                title: this.popupTitle,
                responsive: true,
                clickableOverlay: true,
                buttons: [],

                // Magento stacks a fresh overlay per openModal call, so the flag below has
                // to follow the widget's own lifecycle - closing by overlay click or the X
                // never routes through closePopup().
                closed: function () {
                    self.modalOpen = false;
                }
            });

            if (this.openPending) {
                this.openPending = false;
                this.openPopup();
            }
        },

        openPopup: function () {
            if (!this.modalElement) {
                this.openPending = true;

                return;
            }

            // Re-opening an open modal stacks a second overlay over the first, which then
            // swallows every click on the gift list. Repeat opens are routine now that the
            // popup re-fires per qualifying page view, so they have to be dropped here.
            if (this.modalOpen) {
                return;
            }

            this.errorMessage('');
            this.setShownStateKey(this.stateKey);
            this.modalOpen = true;
            this.modalElement.modal('openModal');
        },

        closePopup: function () {
            if (this.modalElement && this.modalOpen) {
                this.modalElement.modal('closeModal');
            }

            this.modalOpen = false;
        },

        /**
         * @param {Object} gift
         */
        selectGift: function (gift) {
            this.selectedSku(gift.sku);
        },

        /**
         * @param {Object} gift
         * @return {String}
         */
        formatSku: function (gift) {
            return $t('SKU: %1').replace('%1', gift.sku);
        },

        /**
         * Sends the chosen SKU to the validate-add action, then refreshes the cart.
         */
        addGift: function () {
            var self = this;

            if (!this.canSubmit()) {
                return;
            }

            this.isLoading(true);
            this.errorMessage('');
            this.startLoader();

            $.ajax({
                url: this.addUrl,
                type: 'POST',
                dataType: 'json',
                global: false,
                showLoader: false,
                data: {
                    'form_key': $.mage.cookies.get('form_key'),
                    'selectedSku': this.selectedSku(),
                    'ruleId': this.ruleId || ''
                }
            }).done(function (response) {
                if (!response || !response.success) {
                    self.errorMessage(
                        (response && response.message) || $t('The free gift could not be added. Please try again.')
                    );
                    self.stopLoader();

                    return;
                }

                self.onGiftAdded(response);
            }).fail(function () {
                self.errorMessage($t('The free gift could not be added. Please try again.'));
                self.stopLoader();
            }).always(function () {
                self.isLoading(false);
            });
        },

        /**
         * @param {Object} response
         */
        onGiftAdded: function (response) {
            // The cart reload below re-fires the cart subscription - do not re-open on it.
            var sections = ['cart'];

            this.skipNextAutoOpen = true;
            this.selectedSku(null);

            // Partial success: the gift was added but may not be free. The controller put
            // the warning in the session, and the messages section shows it on the page.
            if (response.warning) {
                sections.push('messages');
            }

            if (response.reloadCartPage && this.isCartPage) {
                // The loader started in addGift() stays up until the page is replaced.
                // Mark the sections stale so they are reloaded after the reload.
                customerData.invalidate(sections);
                this.reloadPage();
            } else {
                // Release the loader started in addGift() once the minicart shows the gift.
                $.when(customerData.reload(sections, true)).always(this.stopLoader.bind(this));
            }

            if (response.status) {
                this.stateKey = response.status.stateKey || '';
                this.setShownStateKey(this.stateKey);
                this.applyState(response.status, false);
            }

            if (!response.status || !response.status.eligible) {
                this.closePopup();
            }
        },

        /**
         * Shows Magento's full-page loader. Calls are counted so overlapping
         * requests keep it up until the last one finishes.
         */
        startLoader: function () {
            if (this.loaderCount++ === 0) {
                $('body').trigger('processStart');
            }
        },

        stopLoader: function () {
            // A page reload is pending - leave the loader up until the page is replaced.
            if (this.isReloadingPage || this.loaderCount === 0) {
                return;
            }

            if (--this.loaderCount === 0) {
                $('body').trigger('processStop');
            }
        },

        reloadPage: function () {
            this.startLoader();
            this.isReloadingPage = true;
            window.location.reload();
        },

        /**
         * Whether a gift is currently claimed in this cart. Kept in session storage so the
         * check made right after a full page load (cart page update) knows it too.
         *
         * @return {Boolean}
         */
        hasClaimedGift: function () {
            return parseInt(this.readStorage(CLAIMED_KEY), 10) > 0;
        },

        /**
         * @param {Number} qty
         */
        setClaimedQty: function (qty) {
            this.writeStorage(CLAIMED_KEY, String(parseInt(qty, 10) || 0));
        },

        /**
         * @return {String}
         */
        getShownStateKey: function () {
            return this.readStorage(SHOWN_KEY);
        },

        /**
         * @param {String} key
         */
        setShownStateKey: function (key) {
            this.writeStorage(SHOWN_KEY, key || '');
        },

        /**
         * @param {String} name
         * @return {String}
         */
        readStorage: function (name) {
            try {
                return window.sessionStorage.getItem(name) || '';
            } catch (e) {
                return '';
            }
        },

        /**
         * @param {String} name
         * @param {String} value
         */
        writeStorage: function (name, value) {
            try {
                window.sessionStorage.setItem(name, value);
            } catch (e) {
                // Private browsing - the popup simply opens again next time.
            }
        }
    });
});
