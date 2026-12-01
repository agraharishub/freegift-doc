# Free Gift Engine for Adobe Commerce

Free Gift Engine adds **"buy N items, get a free gift"** promotions to Adobe Commerce. It is a paid Adobe App Builder app by 18th DigiTech and works with Adobe Commerce as a Cloud Service (SaaS) and with Adobe Commerce on Cloud / on-premise (PaaS).

To install it, see [INSTALL.md](INSTALL.md).


## What it does

- **Gift rules in Commerce Admin.** Create rules under **Apps → FreeGift Engine**: how many items the shopper must buy, how many gifts they get, and which products can be chosen as gifts
- **Two rule types.** *Simple*: buy N items, get X gifts. *Advanced*: tiers, for example 6 items → 1 gift, 12 items → 2 gifts
- **Conditions.** Limit a rule by date window, store view, customer groups and minimum cart amount. When several rules match, the one with the highest priority wins
- **Gift picker on the storefront.** When the cart qualifies, the shopper chooses their gift from a popup
- **Gift priced at 0.** The gift is added as its own cart line at 0.00. A paid copy of the same product keeps its normal price
- **Automatic cleanup.** If the shopper removes items and the cart no longer qualifies, the gift is taken out of the cart
- **One switch for everything.** Pause all promotions from **Settings** without deleting any rule


## Example

You want to give a free tote bag to every shopper who buys 6 or more items.

1. In **Apps → FreeGift Engine**, create a *Simple* rule: **Minimum quantity** `6`, **Free gift quantity** `1`, gift product **Tote bag**. Save it and click **Sync**
2. A shopper adds 4 items to the cart. Nothing happens yet
3. They add 2 more. The cart now has 6 items, and a popup offers the tote bag
4. They pick it. The cart shows a new line, **Tote bag – Free**, priced **0.00**. The 6 paid items keep their prices
5. They remove one paid item. The cart drops to 5 items, so the tote bag is removed automatically


## How it works

```
Commerce Admin                     Free Gift Engine                     Storefront / Commerce
──────────────                     ────────────────                     ─────────────────────
1. Create a rule ────────────────► saved in the app's database
2. Click Sync    ────────────────► adds a "Variant" option to each gift product

                                                                        shopper changes the cart
3.                                 checks the cart against the rules ◄─ storefront asks: does it qualify?
                                   removes gifts the cart no longer earns
                                   answers: eligible, which gifts ────► storefront shows the gift picker

4.                                 adds the chosen gift line          ◄─ shopper picks a gift
                                   (option Variant = "Free")

5.                                 price webhook                      ◄─ Commerce calculates totals
                                   checks Commerce's signature
                                   sets the gift line price to 0     ──► gift line shows 0.00
```

1. **Create a rule.** The merchant sets up the promotion in Commerce Admin. Rules are stored in the app's own database, not in Commerce
2. **Sync.** The app adds a custom option called **Variant** to each gift product. Adding the gift with `Variant = "Free"` keeps it on its own cart line, separate from any paid copy of the same product
3. **Check the cart.** After every cart change, the storefront asks the app whether the cart qualifies. The app reads the cart from Commerce, finds the winning rule, and removes any gift the cart no longer earns. For logged-in shoppers, the customer group is read from Commerce, so it can't be faked from the browser
4. **Add the gift.** When the shopper picks a gift, the app adds it to the cart and remembers that line as a gift
5. **Price it at 0.** When Commerce calculates the cart totals, it calls the app's price webhook. The app checks that the call is signed by your Commerce instance, then sets the price of each gift line to 0

The storefront part is ready-made: a block for Edge Delivery Services storefronts, and the `Eighteentec_Freegift` module for Luma on PaaS. Other storefronts call the app's two endpoints directly.
