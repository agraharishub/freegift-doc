# Free Gift Engine for Adobe Commerce - Installation Guide

For what the app does and how it works, see [README.md](README.md).

## 1. Overview

Free Gift Engine is an Adobe App Builder app that runs on Adobe I/O Runtime. It adds rule-based free gift offers to
Adobe Commerce: when a cart matches a rule, the shopper picks a gift and it is added as its own cart line priced at 0.

The same app works for SaaS and PaaS. App settings are entered in **Apps → App Management**. Gift pricing needs one
Commerce webhook.

### 1.1 SaaS vs PaaS

|                            | SaaS (Adobe Commerce as a Cloud Service) | PaaS (Adobe Commerce 2.4.5 or later)                            |
| -------------------------- | ---------------------------------------- | --------------------------------------------------------------- |
| Commerce code changes      | None                                     | None. Admin UI SDK 4.2.0 or later only on 2.4.5 to 2.4.7        |
| Authentication to Commerce | Adobe IMS, set up automatically          | Adobe IMS, or a Commerce Integration (OAuth 1.0a), section 3.3  |
| Storefront                 | Edge Delivery Services (EDS)             | Luma, EDS or headless                                           |
| Product links and images   | Set in Configure                         | Luma: detected automatically. EDS or headless: set in Configure |

## 2. Prerequisites

### 2.1 System Requirements

- Adobe Commerce as a Cloud Service (SaaS), or Adobe Commerce 2.4.5 or later (PaaS), with App Management
- App Management is included on SaaS and on PaaS 2.4.8 and later. On PaaS 2.4.5 to 2.4.7 only, install Admin UI SDK
  4.2.0 or later (`magento/commerce-backend-sdk`). Version 4.2.0 or later is required for the **Apps → FreeGift
  Engine** Admin menu. App Management adds the menu when the app is installed.
- Authentication to Commerce:
  - SaaS: Adobe IMS, enabled by default
  - PaaS: [Adobe Identity Management Service (IMS) for Adobe Commerce](https://experienceleague.adobe.com/en/docs/commerce-admin/start/admin/ims/adobe-ims-integration-overview)
    enabled, **or** a Commerce Integration (section 3.3)
- PaaS: store reachable over public HTTPS

### 2.2 Access Requirements

- A System Administrator of your Adobe organization, to acquire and deploy the app from Adobe Exchange
- A Commerce Admin user with access to **Apps → App Management**, to configure and install the app

## 3. Prepare Credentials

Have these ready before you install.

### 3.1 Webhook Public Key (SaaS and PaaS)

Commerce signs every webhook call. The app uses this key to check that price requests really come from your store.

1. Commerce Admin → **Stores → Settings → Configuration → Adobe Services → Webhooks**
2. Under **Digital Signature Configuration**, set it to **Enabled**. If no key exists, click **Regenerate key pair**
3. Click **Save Config**
4. Copy the entire **Public Key**, including the `-----BEGIN PUBLIC KEY-----` and `-----END PUBLIC KEY-----` lines, and enclose it in double quotes (`" "`).

After purchase, find the app in Adobe Exchange under Manage → App Builder Applications. Click the app name to open its page, add a new environment, and paste the webhook key into the `COMMERCE_WEBHOOKS_PUBLIC_KEY` field .

Do not regenerate the key pair after installing. A new key makes the stored key wrong, and gift lines are charged their
normal price.

### 3.2 Commerce API Base URL (SaaS and PaaS)

Use the API URL, not the Admin URL, with a trailing slash:

- SaaS: `https://(region).api.commerce.adobe.com/[tenant-id]/`. 
- PaaS: `https://(your-domain)/rest/`

### 3.3 Commerce Integration (PaaS only)

1. Commerce Admin → **System → Extensions → Integrations → Add New Integration**
2. Name: `Free Gift Engine`.
3. Open the **API** tab and choose **Resource Access: Custom**. Tick at least:
   - Catalog → Inventory → Products (Sync needs write access to add a custom option to gift products)
   - Customers → Customer Groups
   - Stores → Settings → All Stores
   - Stores → Inventory → Sources (optional: shows stock in the gift product list)
4. Click **Save**, then **Activate → Allow**
5. Copy the **Consumer Key**, **Consumer Secret**, **Access Token** and **Access Token Secret**

### 3.4 Database Region (SaaS and PaaS)

The app stores the free gift rules in an App Builder Database. Its region is set by the `DB_REGION` environment
variable, which you fill in when you add the environment in Adobe Exchange (section 5.1), next to
`COMMERCE_WEBHOOKS_PUBLIC_KEY`. Without it, installation fails.

Choose the region closest to your Commerce instance:

| `DB_REGION` value | Data center    | Suits stores in                                 |
| ----------------- | -------------- | ----------------------------------------------- |
| `amer`            | United States  | US, Canada, Mexico, Latin America               |
| `emea`            | European Union | EU, UK, Switzerland, Middle East, Africa        |
| `apac`            | Japan          | Japan, India, China, Singapore, South-East Asia |
| `aus`             | Australia      | Australia, New Zealand, Pacific                 |

The region cannot be changed after installation: the database is never moved. Check your data protection requirements
before choosing.

## 4. Quick Start Installation

1. Acquire the Free Gift Engine app from Adobe Exchange and deploy it with the webhook key and database region
   (sections 3 and 5.1)
2. In Commerce Admin → **Apps → App Management**, associate, configure and install the app (sections 5.2 to 5.4)
3. Register the price webhook (section 6)
4. Create and sync your first rule (section 7)
5. Add the gift picker to your storefront (section 8)
6. Check everything with the list in section 9

## 5. Install the App

### 5.1 Acquire and Deploy from Adobe Exchange

A System Administrator of your Adobe organization:

1. Acquires **Free Gift Engine** from Adobe Exchange
2. Opens **Adobe Exchange → Manage → App Builder Applications → Free Gift Engine**
3. Clicks **Add environment**, fills in `COMMERCE_WEBHOOKS_PUBLIC_KEY` (section 3.1) and `DB_REGION` (section 3.4),
   chooses the workspace and clicks **Deploy**

The app is deployed to the selected workspace of your organization.

### 5.2 Associate the App

1. Log in to Commerce Admin
2. Go to **Apps → App Management**
3. Click **Associate App**
4. Select the Project and Workspace of Free Gift Engine (for example Production)
5. Click **Associate**. The **Adobe Commerce Freegift Extension** card shows Associated

### 5.3 Configure

On the **Adobe Commerce Freegift Extension** card, click **Configure**, fill in the fields and click **Save**:

- **SaaS:** enter only the **Commerce API Base URL**. The other fields are not shown: the app authenticates with Adobe
  IMS automatically
- **PaaS:** enter the **Commerce API Base URL** and the four Commerce Integration credentials

| Field                        | SaaS             | PaaS             |
| ---------------------------- | ---------------- | ---------------- |
| Commerce API Base URL        | From section 3.2 | From section 3.2 |
| Commerce Consumer Key        | Not shown        | From section 3.3 |
| Commerce Consumer Secret     | Not shown        | From section 3.3 |
| Commerce Access Token        | Not shown        | From section 3.3 |
| Commerce Access Token Secret | Not shown        | From section 3.3 |

The app makes no Commerce calls until the base URL is saved here. Credentials are stored encrypted.

### 5.4 Install

1. On the app card, click **Install** and confirm. App Management:
   - creates the free gift rule database in the `DB_REGION` region (section 3.4, up to 2 minutes)
   - adds the Admin menu **Apps → FreeGift Engine**
2. Wait until the card shows **Installed**. If it shows **Partially Installed** or **Failed**, open the details, fix the
   cause and click **Retry Installation**

## 6. Register the Price Webhook

This webhook prices gift lines at 0. Without it, gifts are added to the cart at full price.

PaaS with the `Eighteentec_Freegift` module (section 8.2): skip section 6.2. The module registers the webhook itself.

### 6.1 Copy the Endpoint URLs

1. Go to **Apps → FreeGift Engine → Settings**
2. The **Endpoint URLs** card lists three URLs. Click **Copy** next to each one when you need it:

| Endpoint                                                   | Used in     |
| ---------------------------------------------------------- | ----------- |
| Price webhook (`…/CustomMenu/freegift-webhook`)            | Section 6.2 |
| Totals collector (`…/CustomMenu/total-collector-freegift`) | Section 8   |
| Validate add (`…/CustomMenu/validate-add`)                 | Section 8   |

### 6.2 Create the Webhook Subscription

1. Commerce Admin → **System → Webhooks → Webhooks Subscriptions → Add New Webhook**
2. Fill in:

| Field                  | Value                                                                                    |
| ---------------------- | ---------------------------------------------------------------------------------------- |
| Webhook Method         | `plugin.magento.out_of_process_totals_collector.api.get_total_modifications.item_prices` |
| Webhook Type           | `after`                                                                                  |
| Batch Name             | `freegift`                                                                               |
| Hook Name              | `zero_gift_prices`                                                                       |
| URL                    | The **Price webhook** URL from section 6.1                                               |
| Method                 | `POST`                                                                                   |
| Timeout / Soft timeout | `5000` / `1000` ms                                                                       |
| Required               | Yes                                                                                      |
| Fallback error message | `Could not apply the free gift price.`                                                   |
| Active                 | Yes                                                                                      |
| Hook fields            | Leave empty to send the full payload                                                     |

3. Click **Save**

## 7. Create Your First Rule

### 7.1 Turn the Engine On

1. Go to **Apps → FreeGift Engine → Settings**
2. Make sure **Free Gift Engine** is Enabled and click **Save**. It is on by default

### 7.2 Create a Rule

1. Go to **Overview → Buy N items, get a free gift → Create** (or **Rules → New rule**)
2. Fill in:
   - Name: `Test – buy 2 get 1`
   - Enabled: on
   - Priority: `0`. It is fixed at 0, so the gift is offered once per cart: the popup shows until the customer claims
     it, then stops
   - Store scope / Customer groups: leave empty (all)
   - Minimum quantity: `2`
   - Free gift quantity: `1`
   - Gift product pool: search for your gift product and tick it
3. Click **Save**

### 7.3 Sync the Rule

1. In **Rules**, click **Sync** on the new rule
2. The app adds a custom option titled **Variant** to each gift product, or reuses it if it already exists
3. The button changes to **Synced** and the status becomes **Active**

Click **Sync** again every time you add gift products to a rule.

## 8. Connect Your Storefront

| Storefront                            | Section |
| ------------------------------------- | ------- |
| Edge Delivery Services (SaaS or PaaS) | 8.1     |
| Luma (PaaS)                           | 8.2     |

### 8.1 Edge Delivery Services

Make these changes in your storefront repository, not in the app.

1. **Add the block.** Copy the `commerce-free-gift` block (section 2.3) into your repository:

```
blocks/commerce-free-gift/
├── commerce-free-gift.js
├── commerce-free-gift.css
└── README.md
```

It needs the standard boilerplate pieces: cart drop-in `@dropins/storefront-cart` 3.x, `blocks/modal/`,
`blocks/commerce-cart/`, `blocks/commerce-mini-cart/`, and `getUserTokenCookie` in `scripts/initializers/index.js`.

2. **Start it from the cart and mini-cart.** In both files, add the import, then call `initFreeGift()` as the first line
   of `decorate()`:

`blocks/commerce-cart/commerce-cart.js`

```diff
  import createModal from '../modal/modal.js';
+ import initFreeGift from '../commerce-free-gift/commerce-free-gift.js';
  ...
  export default async function decorate(block) {
+   initFreeGift();
+
    // Configuration
```

`blocks/commerce-mini-cart/commerce-mini-cart.js`

```diff
  import createMiniPDP from '../../scripts/components/commerce-mini-pdp/commerce-mini-pdp.js';
+ import initFreeGift from '../commerce-free-gift/commerce-free-gift.js';
  ...
  export default async function decorate(block) {
+   initFreeGift();
+
    const {
```

3. **Add the endpoint URLs.** Add a `free-gift` object under `public.default` in `config.json`, or in the Configuration
   Service:

```json
{
  "public": {
    "default": {
      "headers": { "all": { "Store": "default" } },
      "free-gift": {
        "totals-collector-url": "<Totals collector URL from section 6.1>",
        "validate-add-url": "<Validate add URL from section 6.1>"
      }
    }
  }
}
```

`headers.all.Store` must match the store view code entered when the app was deployed (section 5.1) and any Store scope you set on rules.

4. **Publish.** Commit and push the block, the two cart files and the config to your publish branch (usually `main`).
   Preview at `https://<branch>--<repo>--<owner>.aem.page/cart`, then publish to `.aem.live`.

### 8.2 Luma (PaaS): Eighteentec_Freegift Module

For Adobe Commerce 2.4.7 or later with PHP 8.1 to 8.3. The module shows the gift popup, calls the app from the server
and prices the gift line at 0. Get the module as described in section 2.3.

1. **Install.** Run from the Magento root as the file-system owner, not root:

```bash
composer require eighteentec/module-freegift      # or copy it to app/code/Eighteentec/Freegift
bin/magento maintenance:enable
bin/magento module:enable Eighteentec_Freegift
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
bin/magento maintenance:disable
```

2. **Configure** in Commerce Admin → **Stores → Configuration → 18th Digitech → Free Gift**:

| Setting                        | Value                                                        |
| ------------------------------ | ------------------------------------------------------------ |
| Enable Free Gift               | Yes. The module stays off while either endpoint URL is blank |
| Totals Collector URL           | **Totals collector** URL from section 6.1                    |
| Validate Add URL               | **Validate add** URL from section 6.1                        |
| Item Prices Webhook URL        | **Price webhook** URL from section 6.1                       |
| Zero the Gift Line Price       | Yes (default). Commerce prices the gift line at 0 itself     |
| Send Customer Token            | Yes, so logged-in carts work                                 |
| Store Code Sent to App Builder | Leave empty                                                  |

3. **Flush the cache:** **System → Cache Management → Flush Magento Cache**

The Commerce API base URL from section 5.3 must point at this same Commerce instance. Otherwise every check fails with
_Requested store is not found_ or _Could not find a cart_.

## 9. Verify Installation

- [ ] App Management shows the app as **Installed**
- [ ] **Apps → FreeGift Engine** opens with Overview, Rules, Gift Products, Settings and User Guide
- [ ] **Rules → New rule** loads customer groups and store views from Commerce
- [ ] **Settings → Endpoint URLs** shows three URLs
- [ ] The `item_prices` webhook subscription is **Active** (not needed with the PaaS module)
- [ ] The first rule is **Synced** and **Active**
- [ ] On the storefront, as a guest, adding 2 items opens the gift picker
- [ ] The chosen gift is its own cart line, marked **Free**, with a **0.00** line total
- [ ] Lowering the quantity to 1 removes the gift automatically
- [ ] The same works for a logged-in shopper
- [ ] PaaS module: the gift line is also **0.00** in **Customers → _customer_ → Manage Shopping Cart**

## 10. Troubleshooting

| Problem                                                                                  | Fix                                                                                                 |
| ---------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| App not listed in App Management                                                         | In Adobe Exchange → Manage, check the environment is **Deployed** in the same organization          |
| PaaS: no **Apps** or **FreeGift Engine** menu                                            | On 2.4.5 to 2.4.7, install Admin UI SDK 4.2.0 or later (section 2.1), then flush the cache          |
| Menu **Apps → FreeGift Engine** missing                                                  | The installation did not finish (section 5.4), or the browser cache is stale. Reload Commerce Admin |
| Install fails: _DB_REGION is not set_                                | Set `DB_REGION` on the environment in Adobe Exchange (section 3.4), redeploy, then **Retry Installation** |
| Install fails: _The database for this workspace is in region 'X', but 'Y' is set in DB_REGION_ | The database already exists in region X and is never moved. Set `DB_REGION` to X, redeploy, then retry |
| Install fails: `Database provisioning timed out`                                         | Click **Retry Installation**. The first set-up can take longer                                      |
| `COMMERCE_BASE_URL is not set in the business configuration`                             | Complete section 5.3                                                                                |
| `COMMERCE_BASE_URL is missing the tenant id`                                             | The SaaS URL must end in `/[tenant-id]/`                                                            |
| Customer groups / store views do not load                                                | Wrong base URL, or (PaaS) wrong Integration credentials or missing API access (section 3.3)         |
| **Sync** fails: _Custom options could not be created_                                    | PaaS: the Integration needs write access to Catalog → Products. The gift must be a simple product   |
| Rule stays **Inactive**                                                                  | Not synced, or a gift product was added after the last Sync. Click **Sync**                         |
| No gift picker; console says URL not configured                                          | The `free-gift` keys are missing or in the wrong place (section 8.1 step 3)                         |
| No gift picker; request returns `{}`                                                     | The engine is paused (Settings)                                                                     |
| No gift picker; `eligible: false`                                                        | Check the rule's dates, store scope, customer groups and min cart amount, and that `Store` matches  |
| Gift added at full price                                                                 | The webhook is missing or inactive (section 6.2), or the public key is wrong or was regenerated     |
| Checkout shows _Could not apply the free gift price._                                    | Commerce could not reach the price webhook. Check the URL against section 6.1                       |
| PaaS: _Requested store is not found_ / _Could not find a cart_                           | The base URL points at another Commerce instance, or the store code is wrong                        |
| PaaS: `403` or redirect on `/freegift/cart/*`                                            | Missing form key. Make sure `Magento_PageCache` is enabled and flush the cache                      |
| PaaS module: anything else                                                               | Turn on **Debug Logging** in the module settings and read `var/log/eighteentec_freegift.log`        |

## 11. Uninstall

Uninstalling **deletes all your rules**. Note down any rules you want to keep first.

1. Commerce Admin → **System → Webhooks → Webhooks Subscriptions**: delete the `zero_gift_prices` subscription
2. Remove the storefront integration: the `commerce-free-gift` block, the two `initFreeGift()` calls and the `free-gift`
   config keys (EDS), or disable the `Eighteentec_Freegift` module (PaaS)
3. **Apps → App Management** → app card → **Uninstall**. This removes the rule database and the Admin menu entry
4. Optional: remove the **Variant** custom option from your gift products

## 12. Privacy and Security

- The app stores no shopper names, addresses or payment details
- Shopper tokens are used only during a request and are never stored
- To know which cart lines are gifts, the app keeps the cart ID, SKU and rule ID for 24 hours
- PaaS Integration credentials are stored encrypted
- Every price webhook call is checked against your Commerce public key. Unsigned or wrongly signed calls are refused

## 13. Support

Contact 18th DigiTech support at [support email] with:

- SaaS or PaaS, and the Commerce version
- The app version (shown on the app card in App Management)
- What you did, what you expected, and the exact error message
- For a cart problem: the masked cart ID and the time it happened