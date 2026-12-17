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
| Authentication to Commerce | Adobe IMS, set up automatically          | Adobe IMS, or a Commerce Integration (OAuth 1.0a), section 3.3  |
| Storefront                 | Edge Delivery Services (EDS)             | Luma (2.4.7 or later), EDS or headless                          |

## 2. Prerequisites

### 2.1 System Requirements

- Adobe Commerce as a Cloud Service (SaaS), or Adobe Commerce 2.4.5 or later (PaaS), with App Management
- PaaS minimum version by storefront:
  - EDS or headless: Adobe Commerce 2.4.5 or later, PHP 8.1 or later
  - Luma: Adobe Commerce 2.4.7 or later, PHP 8.1 to 8.4. The `Eighteentec_Freegift` module needs the newer version
- PaaS: the Adobe Commerce Webhooks and out-of-process totals collector modules (section 2.4). SaaS includes both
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
- Luma (PaaS): shell access to the Magento root, as the file-system owner
- EDS: write access to your storefront GitHub repository

### 2.3 What Is in This Repository

The App Builder app itself is deployed from Adobe Exchange (section 5). This repository holds only the storefront
code. Copy **one** of the two folders, depending on your storefront:

```
freegift-doc/
├── blocks/                         → EDS storefront (SaaS)
│   └── commerce-free-gift/
│       ├── commerce-free-gift.js
│       ├── commerce-free-gift.css
│       └── README.md
└── luma/                           → Luma storefront (PaaS)
    └── Freegift/                   Magento module Eighteentec_Freegift
        ├── registration.php
        ├── composer.json
        ├── etc/  Block/  Controller/  Model/  Observer/  Logger/  Exception/  i18n/
        └── view/frontend/
```

| Your storefront                    | Copy this folder (from this repository) | To this location                                         | Steps       |
| ---------------------------------- | --------------------------------------- | -------------------------------------------------------- | ----------- |
| Edge Delivery Services (EDS)       | `blocks/commerce-free-gift/`            | `<storefront-repo>/blocks/commerce-free-gift/`           | Section 7.1 |
| Luma (PaaS)                        | `luma/Freegift/`                        | `<magento-root>/app/code/Eighteentec/Freegift/`          | Section 7.2 |
| Headless (custom frontend)         | Nothing                                 | Call the two endpoints from section 6.1 directly         | Section 7   |

Copy the folder and its contents, not the parent folder. Do not copy `luma/` into an EDS repository or `blocks/` into Magento. Each storefront requires only its own folder.

### 2.4 Install the Commerce Modules (PaaS Only)

Skip this section on SaaS. The price webhook needs two Adobe modules. Without them, gifts are charged their normal price.
Install them before section 3, because the **Webhooks** settings in section 3.1 come from the first one.

First check whether they are already there. From the Magento root:

```bash
bin/magento module:status Magento_AdobeCommerceWebhooks
composer show magento/module-out-of-process-totals-collector
```

If the first is enabled and the second shows a version, go to section 3. Otherwise, as the file-system owner:

1. **Add the modules:**

```bash
composer require magento/commerce-webhooks=^1.0 --no-update
composer update
composer require magento/module-out-of-process-totals-collector --with-dependencies
```

2. **Enable them.** On-premises:

```bash
bin/magento module:enable --all
bin/magento webhooks:generate:module
bin/magento module:enable Magento_AdobeCommerceWebhookPlugins
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

   `module:enable --all` also turns on modules you disabled on purpose. Disable those again before `setup:upgrade`.

   On Adobe Commerce on Cloud, run `bin/magento module:enable --all` locally, use `ece-tools` 2002.1.16 or later, and
   add this to `.magento.env.yaml`. Then commit it with `composer.json`, `composer.lock` and `app/etc/config.php`, and
   push:

```yaml
stage:
  global:
    ENABLE_WEBHOOKS: true
```

3. **Check** that the totals collector method is available. The command must return at least one line:

```bash
bin/magento webhooks:list:all | grep totals_collector
```

Adobe's own instructions: [Install Adobe Commerce Webhooks](https://developer.adobe.com/commerce/extensibility/webhooks/installation/)
and [Install the totals collector module](https://developer.adobe.com/commerce/extensibility/starter-kit/checkout/totals-collector-install).

## 3. Prepare Credentials

Have these ready before you install.

### 3.1 Webhook Public Key (SaaS and PaaS)

Commerce signs every webhook call. The app uses this key to check that price requests really come from your store.

1. Commerce Admin → **Stores → Settings → Configuration → Adobe Services → Webhooks**. On PaaS, if **Webhooks** is
   missing, complete section 2.4 first
2. Under **Digital Signature Configuration**, set it to **Enabled**. If no key exists, click **Regenerate key pair**
3. Click **Save Config**
4. Copy the entire **Public Key**, including the `-----BEGIN PUBLIC KEY-----` and `-----END PUBLIC KEY-----` lines.
   When you paste it, the key must be wrapped in double quotes (`" "`). The quotes are required.

After purchase, find the app in Adobe Exchange under **Manage → App Builder Applications**. Click the app name to open
its page, add a new environment, and paste the key into the **Commerce webhooks public key** field
(`COMMERCE_WEBHOOKS_PUBLIC_KEY`).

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

The app stores the free gift rules in an App Builder Database. Its region is set by the **App Builder Database region**
field (`AIO_DB_REGION`), which you fill in when you add the environment in Adobe Exchange (section 5.1). The field
defaults to `amer`. Installation fails if it is empty.

Choose the region closest to your Commerce instance:

| `AIO_DB_REGION` value | Data center    | Suits stores in                                 |
| --------------------- | -------------- | ----------------------------------------------- |
| `amer`                | United States  | US, Canada, Mexico, Latin America               |
| `emea`                | European Union | EU, UK, Switzerland, Middle East, Africa        |
| `apac`                | Japan          | Japan, India, China, Singapore, South-East Asia |
| `aus`                 | Australia      | Australia, New Zealand, Pacific                 |

The region cannot be changed after installation: the database is never moved. Check your data protection requirements
before choosing.

### 3.5 Commerce Store View Code (SaaS and PaaS)

The **Commerce store view code** field (`COMMERCE_STORE_CODE`) is the store view the app uses when it calls Commerce
GraphQL, sent in the `Store` header. The app uses it when a storefront request does not name a store view, and to read
the store time zone for rules that have no store scope.

- **Default:** `default`. Leave it as is for a single-store instance
- **When to change it:** your storefront runs on a store view with another code (for example `en_us`), or you have
  several store views and want a different one as the fallback. Find the code in Commerce Admin →
  **Stores → Settings → All Stores**, in the **Store View** column (the **Code** field of the store view)
- **Keep it aligned:**
  - EDS or headless: `headers.all.Store` in the storefront configuration (section 7.1 step 3) must be the same code
  - Luma: the module sends the current store view code unless **Store Code Sent to App Builder** is set (section 7.2)
  - Gift rules: a rule with a **Store scope** only applies to carts of that store view. Set the scope to the same code
    the storefront sends, or leave it empty to apply to all store views

A wrong code makes Commerce answer _Requested store is not found_, or makes rules with a store scope never match.

## 4. Quick Start Installation

1. Acquire the Free Gift Engine app from Adobe Exchange and deploy it with the webhook key, database region and store view
   code (sections 3 and 5.1). On PaaS, install the Commerce modules from section 2.4 first
2. In Commerce Admin → **Apps → App Management**, associate, configure and install the app (sections 5.2 to 5.4). The
   Commerce API Base URL (section 3.2) is entered here, under **Configure**
3. Copy the endpoint URLs and register the price webhook (section 6):
   - EDS or headless: create the webhook subscription by hand (section 6.2)
   - Luma (PaaS): do **not** create it. The `Eighteentec_Freegift` module registers it in step 4
4. Connect your storefront with the endpoint URLs from step 3 (section 7):
   - EDS: copy `blocks/commerce-free-gift/` into your storefront repository and publish (section 7.1)
   - Luma (PaaS): copy `luma/Freegift/` into `app/code/Eighteentec/Freegift/`, enable it and configure it (section 7.2)
5. Create and sync your first rule (section 8)
6. Test on the storefront and check everything with the list in section 9

Follow the steps in this order. Each step uses something the step before it produced:

| Step | Needs                                                                           |
| ---- | ------------------------------------------------------------------------------- |
| 2    | The app deployed in step 1                                                      |
| 3    | The app **Installed** in step 2, so **Apps → FreeGift Engine → Settings** shows the endpoint URLs |
| 4    | The endpoint URLs from step 3                                                   |
| 5    | The app installed (step 2) and the storefront connected (step 4), so the rule can be tested as soon as it is synced |
| 6    | Steps 1 to 5 finished                                                           |

## 5. Install the App

### 5.1 Acquire and Deploy from Adobe Exchange

A System Administrator of your Adobe organization:

1. Acquires **Free Gift Engine** from Adobe Exchange
2. Opens **Adobe Exchange → Manage → App Builder Applications → Free Gift Engine**
3. Clicks **Add environment** and fills in the app's fields:

   | Field in Adobe Exchange        | Variable                       | Required | Default   | See         |
   | ------------------------------ | ------------------------------ | -------- | --------- | ----------- |
   | App Builder Database region    | `AIO_DB_REGION`                | Yes      | `amer`    | Section 3.4 |
   | Commerce store view code       | `COMMERCE_STORE_CODE`          | Yes      | `default` | Section 3.5 |
   | Commerce webhooks public key   | `COMMERCE_WEBHOOKS_PUBLIC_KEY` | Yes      | None      | Section 3.1 |

4. Chooses the workspace and clicks **Deploy**

The app is deployed to the selected workspace of your organization.

### 5.2 Associate the App

1. Log in to Commerce Admin
2. Go to **Apps → App Management**
3. Click **Associate App**
4. Select the Project and Workspace of Free Gift Engine (for example Production)
5. Click **Associate**. The **Free Gift Engine** card shows Associated

### 5.3 Configure

On the **Free Gift Engine** card, click **Configure**, fill in the fields and click **Save**:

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
   - creates the free gift rule database in the **App Builder Database region** (`AIO_DB_REGION`, section 3.4, up to 2 minutes)
   - adds the Admin menu **Apps → FreeGift Engine**
2. Wait until the card shows **Installed**. If it shows **Partially Installed** or **Failed**, open the details, fix the
   cause and click **Retry Installation**

## 6. Register the Price Webhook

This webhook prices gift lines at 0. Without it, gifts are added to the cart at full price. Who registers it depends
on your storefront:

| Storefront                          | Section 6.1 (copy URLs) | Section 6.2 (create webhook)                                                          |
| ----------------------------------- | ----------------------- | ------------------------------------------------------------------------------------- |
| EDS (SaaS or PaaS)                  | Yes                     | **Yes.** Register it by hand                                                          |
| Headless (SaaS or PaaS)             | Yes                     | **Yes.** Register it by hand                                                          |
| Luma (PaaS) with `Eighteentec_Freegift` | Yes                 | **No. Skip it.** The module registers the webhook itself from its `etc/webhooks.xml` (section 7.2 step 4) |

Luma: do not create a second subscription in **System → Webhooks**. Two subscriptions on the same method make the price
hook run twice per totals calculation.

### 6.1 Copy the Endpoint URLs

1. Go to **Apps → FreeGift Engine → Settings**
2. The **Endpoint URLs** card lists three URLs. Click **Copy** next to each one when you need it:

| Endpoint                                                   | Used in     |
| ---------------------------------------------------------- | ----------- |
| Price webhook (`…/CustomMenu/freegift-webhook`)            | Section 6.2 |
| Totals collector (`…/CustomMenu/total-collector-freegift`) | Section 7   |
| Validate add (`…/CustomMenu/validate-add`)                 | Section 7   |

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

## 7. Connect Your Storefront

| Storefront                            | Folder from this repository | Section | Price webhook                   |
| ------------------------------------- | --------------------------- | ------- | ------------------------------- |
| Edge Delivery Services (SaaS or PaaS) | `blocks/`                   | 7.1     | Registered by hand (section 6.2) |
| Luma (PaaS)                           | `luma/`                     | 7.2     | Registered by the module        |

**Before you start**, the app must show **Installed** (section 5.4) and you need the three endpoint URLs from section
6.1. EDS and headless stores must also have created the price webhook (section 6.2).

Finish this section before creating rules in section 8. On Luma, the module must be both **enabled** (section 7.2
step 2) and **configured** (step 3); with any App Builder Endpoints field blank, it stays off without showing an
error. Until a rule is synced in section 8, the storefront shows no gift popup: that is expected at this point.

### 7.1 Edge Delivery Services (`blocks/` folder)

Make these changes in your EDS storefront repository (the one based on the Adobe Commerce boilerplate), not in
Commerce and not in the app.

**Before you start**, check that your storefront repository already has these boilerplate pieces. 
| Required in your storefront repository          | Used for                                  |
| ----------------------------------------------- | ----------------------------------------- |
| Cart drop-in `@dropins/storefront-cart` 3.x     | `refreshCart()` and the `cart/data` event |
| `blocks/modal/modal.js`                         | The gift picker popup                     |
| `blocks/commerce-cart/commerce-cart.js`         | Starts the block on the cart page         |
| `blocks/commerce-mini-cart/commerce-mini-cart.js` | Starts the block in the mini-cart       |
| `scripts/aem.js` (exports `loadCSS`)            | Loads the block stylesheet                |
| `scripts/initializers/index.js` (exports `getUserTokenCookie`) | Sends the shopper token for logged-in carts |

1. **Copy the block.** Copy the `commerce-free-gift` folder from `blocks/` in this repository into the `blocks/`
   folder of your storefront repository:

| Copy from (this repository)                       | To (your storefront repository)                   |
| ------------------------------------------------- | ------------------------------------------------- |
| `blocks/commerce-free-gift/commerce-free-gift.js` | `blocks/commerce-free-gift/commerce-free-gift.js` |
| `blocks/commerce-free-gift/commerce-free-gift.css`| `blocks/commerce-free-gift/commerce-free-gift.css`|
| `blocks/commerce-free-gift/README.md`             | `blocks/commerce-free-gift/README.md`             |

```bash
# from the root of your storefront repository
cp -r /path/to/freegift-doc/blocks/commerce-free-gift ./blocks/
```

Result in your storefront repository:

```
<storefront-repo>/
├── blocks/
│   ├── commerce-cart/            (existing, edited in step 2)
│   ├── commerce-free-gift/       ← new
│   │   ├── commerce-free-gift.js
│   │   ├── commerce-free-gift.css
│   │   └── README.md
│   ├── commerce-mini-cart/       (existing, edited in step 2)
│   └── modal/                    (existing)
├── scripts/
└── config.json                   (edited in step 3)
```

Keep the folder name `commerce-free-gift` exactly. The cart files import it by that path.

2. **Start it from the cart and mini-cart.** These two files already exist in your storefront repository. In both,
   add the import, then call `initFreeGift()` as the first line of `decorate()`:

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

Calling it from both files is safe: the block starts only once.

3. **Add the endpoint URLs.** Add a `free-gift` object under `public.default` in `config.json` at the root of your
   storefront repository, or in the Configuration Service:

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

`headers.all.Store` must match the **Commerce store view code** entered when the app was deployed (section 3.5) and
any Store scope you set on rules.

4. **Publish.** Commit and push the new block folder, the two cart files and the config to your publish branch
   (usually `main`):

```bash
git add blocks/commerce-free-gift blocks/commerce-cart/commerce-cart.js blocks/commerce-mini-cart/commerce-mini-cart.js config.json
git commit -m "Add free gift block"
git push origin main
```

Preview at `https://<branch>--<repo>--<owner>.aem.page/cart`, then publish to `.aem.live`.

### 7.2 Luma (PaaS): `luma/` folder, Eighteentec_Freegift Module

For Adobe Commerce 2.4.7 or later with PHP 8.1 to 8.4. The module shows the gift popup on Luma, calls the app from the
server, registers the price webhook and prices the gift line at 0.

**Before you start**, check that the Adobe Commerce Webhooks and totals collector modules from section 2.4 are
installed. The module's `etc/webhooks.xml` depends on it:

```bash
bin/magento module:status Magento_AdobeCommerceWebhooks
bin/magento webhooks:list:all | grep totals_collector
```

If either command returns nothing, complete section 2.4 first. Without these modules, gifts are added at full price.

1. **Copy the module.** The Magento module name is `Eighteentec_Freegift`, so it must sit in
   `app/code/Eighteentec/Freegift/`. Copy the **contents** of `luma/Freegift/` there:

| Copy from (this repository) | To (your Magento root)            |
| --------------------------- | --------------------------------- |
| `luma/Freegift/`            | `app/code/Eighteentec/Freegift/`  |

```bash
# from the Magento root, as the file-system owner (not root)
mkdir -p app/code/Eighteentec
cp -r /path/to/freegift-doc/luma/Freegift app/code/Eighteentec/
```

Result in Magento:

```
<magento-root>/
└── app/
    └── code/
        └── Eighteentec/
            └── Freegift/
                ├── registration.php      ← must be directly in this folder
                ├── composer.json
                ├── Block/
                ├── Controller/
                ├── Exception/
                ├── Logger/
                ├── Model/
                ├── Observer/
                ├── etc/
                ├── i18n/
                └── view/
```

`registration.php` must be at `app/code/Eighteentec/Freegift/registration.php`. A path such as
`app/code/Eighteentec/Freegift/Freegift/registration.php` or `app/code/Eighteentec/luma/Freegift/...` is wrong and
Magento will not find the module.

On Adobe Commerce on Cloud, commit `app/code/Eighteentec/Freegift/` to your Cloud project repository and push. The
deploy runs the commands in step 2 for you; skip to step 3.

2. **Enable it.** From the Magento root, as the file-system owner:

```bash
bin/magento maintenance:enable
bin/magento module:enable Eighteentec_Freegift
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
bin/magento maintenance:disable
```

Check that it is on:

```bash
bin/magento module:status Eighteentec_Freegift     # Module is enabled
```

3. **Configure** in Commerce Admin → **Stores → Configuration → 18th Digitech → Free Gift**, at **Default Config**
   scope.

The module builds each endpoint URL as `{Runtime API Host}/api/v1/web/{Runtime Namespace}/{Package Name}/{Action}`.
Take the parts from the URLs in section 6.1. The examples below come from the URL
`https://adobeioruntime.net/api/v1/web/1234567-freegift/CustomMenu/total-collector-freegift`.

**General**

| Setting                  | Value                                                    |
| ------------------------ | -------------------------------------------------------- |
| Enable Free Gift         | Yes                                                      |
| Zero the Gift Line Price | Yes (default). Commerce prices the gift line at 0 itself |
| Debug Logging            | No. Turn on only while troubleshooting                   |

**App Builder Endpoints**

| Setting                        | Value                                    | Example                     |
| ------------------------------ | ---------------------------------------- | --------------------------- |
| Runtime API Host               | Host part of the URLs                    | `https://adobeioruntime.net`|
| Runtime Namespace              | Your App Builder namespace               | `1234567-freegift`          |
| Package Name                   | Part after the namespace                 | `CustomMenu`                |
| Totals Collector Action        | Last part of the **Totals collector** URL| `total-collector-freegift`  |
| Validate & Add Action          | Last part of the **Validate add** URL    | `validate-add`              |
| Item Prices Webhook Action     | Last part of the **Price webhook** URL   | `freegift-webhook`          |
| Send Customer Token            | Yes, so logged-in carts work             |                             |
| Store Code Sent to App Builder | Leave empty (uses the current store view code) |                       |

If the URLs in section 6.1 look like `https://1234567-freegift.adobeioruntime.net/api/v1/web/CustomMenu/...`, the
namespace is the part before `.adobeioruntime.net`. Enter `https://adobeioruntime.net` as the host.

The module stays off while any of these fields is blank.

4. **Register the webhook and flush the cache.** The price webhook URL is read from the settings above, so reload the
   webhook configuration after saving them:

```bash
bin/magento cache:clean config
bin/magento webhooks:list          # shows eighteentec_freegift_price_capture
bin/magento cache:flush
```

Or in Commerce Admin: **System → Cache Management → Flush Magento Cache**.

The Commerce API base URL from section 5.3 must point at this same Commerce instance. Otherwise every check fails with
_Requested store is not found_ or _Could not find a cart_.

## 8. Create Your First Rule

**Before you start**, the app must be installed and its Admin pages must open:

- [ ] **Apps → App Management** shows the app card as **Installed**, not Partially Installed or Failed (section 5.4)
- [ ] **Apps → FreeGift Engine → Settings** opens and shows the three Endpoint URLs
- [ ] **Rules → New rule** loads your customer groups and store views. If they stay empty, the Commerce API Base URL or
      (PaaS) the Integration credentials in section 5.3 are wrong. Fix them before creating rules
- [ ] Your storefront is connected (section 7): the EDS block is published, or the Luma module is enabled and
      configured

Rules cannot be saved or synced until the first three are true. Once the rule is synced (section 8.3), the gift popup
appears on the storefront straight away, so you can go on to section 9.

### 8.1 Turn the Engine On

1. Go to **Apps → FreeGift Engine → Settings**
2. Make sure **Free Gift Engine** is Enabled and click **Save**. It is on by default

### 8.2 Create a Rule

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

### 8.3 Sync the Rule

1. In **Rules**, click **Sync** on the new rule
2. The app adds a custom option titled **Variant** to each gift product, or reuses it if it already exists
3. The button changes to **Synced** and the status becomes **Active**

Click **Sync** again every time you add gift products to a rule.

## 9. Verify Installation

Check in the same order as the installation.

**App (section 5)**

- [ ] App Management shows the app as **Installed**
- [ ] **Apps → FreeGift Engine** opens with Overview, Rules, Gift Products, Settings and User Guide

**Endpoint URLs and price webhook (section 6)**

- [ ] **Settings → Endpoint URLs** shows three URLs
- [ ] EDS or headless: the `zero_gift_prices` subscription you created in section 6.2 is **Active**. Luma: there is no
      manual subscription. The module's webhook is checked in the Storefront group below

**Storefront (section 7)**

- [ ] EDS: `blocks/commerce-free-gift/` is published and `config.json` has the `free-gift` keys
- [ ] Luma: `bin/magento module:status Eighteentec_Freegift` says enabled, and `bin/magento webhooks:list` shows
      `eighteentec_freegift_price_capture`

**Rule (section 8)**

- [ ] **Rules → New rule** loads customer groups and store views from Commerce
- [ ] The first rule is **Synced** and **Active**

**End-to-end test on the storefront**

- [ ] As a guest, adding 2 items opens the gift picker
- [ ] The chosen gift is its own cart line, marked **Free**, with a **0.00** line total
- [ ] Lowering the quantity to 1 removes the gift automatically
- [ ] The same works for a logged-in shopper
- [ ] Luma: the gift line is also **0.00** in **Customers → _customer_ → Manage Shopping Cart**

## 10. Troubleshooting

Problems are grouped in installation order.

| Step                  | Problem                                                                                  | Fix                                                                                                 |
| --------------------- | ---------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| App (5)               | App not listed in App Management                                                         | In Adobe Exchange → Manage, check the environment is **Deployed** in the same organization          |
| App (5)               | PaaS: no **Apps** or **FreeGift Engine** menu                                            | On 2.4.5 to 2.4.7, install Admin UI SDK 4.2.0 or later (section 2.1), then flush the cache          |
| App (5)               | Menu **Apps → FreeGift Engine** missing                                                  | The installation did not finish (section 5.4), or the browser cache is stale. Reload Commerce Admin |
| App (5)               | Install fails: _AIO_DB_REGION is not set_                                                | Set **App Builder Database region** (`AIO_DB_REGION`) on the environment in Adobe Exchange (section 3.4), redeploy, then **Retry Installation** |
| App (5)               | Install fails: _The database for this workspace is in region 'X', but 'Y' was requested_ | The database already exists in region X and is never moved. Set **App Builder Database region** (`AIO_DB_REGION`) to X, redeploy, then retry |
| App (5)               | Install fails: `Database provisioning timed out`                                         | Click **Retry Installation**. The first set-up can take longer                                      |
| App (5)               | `COMMERCE_BASE_URL is not set in the business configuration`                             | Complete section 5.3                                                                                |
| App (5)               | `COMMERCE_BASE_URL is missing the tenant id`                                             | The SaaS URL must end in `/[tenant-id]/`                                                            |
| Webhook (6)           | Gift added at full price                                                                 | EDS or headless: the webhook is missing or inactive (section 6.2). Luma: see the module rows below. Or the public key is wrong or was regenerated (section 3.1). PaaS: the Commerce modules are missing (section 2.4) |
| Webhook (6)           | Checkout shows _Could not apply the free gift price._                                    | Commerce could not reach the price webhook. Check the URL against section 6.1                       |
| Storefront (7.1)      | EDS: console error `Failed to fetch dynamically imported module …/commerce-free-gift.js` | The block is not at `blocks/commerce-free-gift/` in the storefront repository, or not pushed (section 7.1) |
| Storefront (7.1)      | EDS: no gift picker; console says URL not configured                                     | The `free-gift` keys are missing or in the wrong place (section 7.1 step 3)                         |
| Storefront (7.2)      | Luma: `Module 'Eighteentec_Freegift' was not found`                                      | `registration.php` is not at `app/code/Eighteentec/Freegift/registration.php`. Fix the path (section 7.2 step 1) |
| Storefront (7.2)      | Luma: no popup and nothing in the log                                                    | One of the **App Builder Endpoints** fields is blank (section 7.2 step 3)                           |
| Storefront (7.2)      | Luma: gift added at full price                                                           | Adobe Commerce Webhooks is missing, or `eighteentec_freegift_price_capture` is not in `bin/magento webhooks:list` (section 7.2 step 4) |
| Storefront (7.2)      | Luma: `403` or redirect on `/freegift/cart/*`                                            | Missing form key. Make sure `Magento_PageCache` is enabled and flush the cache                      |
| Storefront (7.2)      | Luma: anything else                                                                      | Turn on **Debug Logging** in the module settings and read `var/log/eighteentec_freegift.log`        |
| Rule (8)              | Customer groups / store views do not load                                                | Wrong base URL (section 5.3), or (PaaS) wrong Integration credentials or missing API access (section 3.3) |
| Rule (8)              | **Sync** fails: _Custom options could not be created_                                    | PaaS: the Integration needs write access to Catalog → Products. The gift must be a simple product   |
| Rule (8)              | Rule stays **Inactive**                                                                  | Not synced, or a gift product was added after the last Sync. Click **Sync**                         |
| End-to-end test (9)   | No gift picker; request returns `{}`                                                     | The engine is paused (section 8.1)                                                                  |
| End-to-end test (9)   | No gift picker; `eligible: false`                                                        | Check the rule's dates, store scope, customer groups and min cart amount, and that `Store` matches  |
| End-to-end test (9)   | PaaS: _Requested store is not found_ / _Could not find a cart_                           | The base URL points at another Commerce instance, or the store view code is wrong: check the **Commerce store view code** field and `headers.all.Store` (section 3.5) |

## 11. Uninstall

Uninstalling **deletes all your rules**. Note down any rules you want to keep first. Remove things in the reverse order
of installation:

1. **Storefront (section 7):**
   - EDS: delete `blocks/commerce-free-gift/`, remove the import and `initFreeGift()` call from
     `blocks/commerce-cart/commerce-cart.js` and `blocks/commerce-mini-cart/commerce-mini-cart.js`, remove the
     `free-gift` keys from `config.json`, then push
   - Luma: `bin/magento module:disable Eighteentec_Freegift`, delete `app/code/Eighteentec/Freegift/`, then run
     `bin/magento setup:upgrade && bin/magento setup:di:compile && bin/magento cache:flush`. This also removes the
     module's price webhook
2. **Price webhook (section 6.2), EDS or headless only:** Commerce Admin → **System → Webhooks → Webhooks
   Subscriptions**: delete the `zero_gift_prices` subscription
3. **App (section 5):** **Apps → App Management** → app card → **Uninstall**. This removes the rule database and the
   Admin menu entry
4. Optional: remove the **Variant** custom option from your gift products

## 12. Privacy and Security

- The app stores no shopper names, addresses or payment details
- Shopper tokens are used only during a request and are never stored
- To know which cart lines are gifts, the app keeps the cart ID, SKU and rule ID for 24 hours
- PaaS Integration credentials are stored encrypted
- Every price webhook call is checked against your Commerce public key. Unsigned or wrongly signed calls are refused

## 13. Support

Contact 18th DigiTech support at [support@18dapps.com](mailto:support@18dapps.com) with:

- SaaS or PaaS, and the Commerce version
- The app version (shown on the app card in App Management)
- What you did, what you expected, and the exact error message
- For a cart problem: the masked cart ID and the time it happened