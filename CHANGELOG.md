# Changelog

## Unreleased

### Security

- The checkout's PayPossible endpoint (`paypossible/payment/getCart`) now accepts only a POST with the form key, and
  starts an application only while PayPossible is enabled, for an active quote with items whose payment method is
  PayPossible. The checkout saves the payment method first. Before, any page could send a shopper's browser to the
  URL in the middle of an application and bind their quote to a new lead. Their real approval then placed no order,
  and for a guest the quote's email could be replaced.

### Fixed

- PayPossible callbacks and `paypossible:audit-orders` now recognise the store's own orders. They compared the
  Merchant ID setting with the order's merchant `id`, a UUID. But the setting holds the merchant's code, which is
  what PayPossible's merchant URLs and the module's lead requests use. So a genuine approval could be rejected as
  "order belongs to another merchant", and the audit could flag every order. They now compare the order's merchant
  code.
- An approved PayPossible application no longer goes without an order when PayPossible's callback can't reach
  PayPossible's API, for example during a timeout. PayPossible doesn't retry callbacks. The module now asks
  PayPossible for the order itself, through the lead's loans, and places it with the same checks as the callback:
  - when the shopper returns to the store from PayPossible;
  - every 15 minutes, from cron, for carts whose application started in the last 7 days.

  **Requires the store's cron to be running.**
- Shoppers returning from PayPossible now see the order success page once their order is placed. Before, the
  order was placed in the background, so Magento found no order in their session and showed the cart. If the
  application hasn't been approved yet, they see the cart with a notice saying it's still being processed.
- A PayPossible callback for an order that isn't approved yet is now logged as information, not as a warning.
- Refunds and completing shipments of PayPossible orders work again. 1.1.1 read PayPossible's order `actions` as
  true or false, but the v1 API gives each allowed action as a URL and each disallowed one as null. So 1.1.1 refused
  every credit memo on a PayPossible order ("PayPossible does not allow a refund of this order"), and reported the
  shipment that completes an order as not accepted, so the order wasn't shipped at PayPossible or invoiced.
- On stores with more than one website, shipping, cancelling and refunding a PayPossible order, the refund check and
  `paypossible:audit-orders` now use the PayPossible settings of the order's website: its API token, merchant details
  and Test Mode. Before, they always used the default website's, because the admin and the command line never switch
  to the order's store. So another website's orders were sent with the wrong merchant's token, and the audit flagged
  them as belonging to another merchant. Single-website stores aren't affected.

### Changed

- A PayPossible order id can now be on only one Magento order, enforced by a unique key on
  `sales_order.paypossible_order_id`. It backs up the callback's per-order lock. The id is now stored as the order is
  placed, rather than saved onto it afterwards, so a duplicate order is refused outright, instead of being created
  without the id.
- Composer installs no longer include the module's tests and development tooling (`Test/`, `dev/`, CI and tool
  configs, `composer.lock`). Only the module's code, configuration, templates, `README.md` and `CHANGELOG.md` are
  installed.
- The shipment and credit memo observers load and save orders, invoices, payments, capture transactions and order
  comments through Magento's repositories instead of model `load()` and `save()`. Because the order repository caches
  orders, the shipment that completes an order now records the PayPossible capture on the same order object Magento
  saves, rather than on a second copy loaded from the database. Nothing else changes.
- If the capture transaction for a shipment can't be built, the admin now sees an error and the order isn't invoiced.
  Before, this stopped the shipment with a PHP error.

## 1.1.1 - 2027-01-01

This release adds Magento 2.4.9 and PHP 8.4–8.5 support and fixes a Composer install that broke
the store. It also stops partial refunds and partial shipments from being sent to PayPossible as
whole-order ones. **Read "After upgrading"**: refunds and shipments of PayPossible orders now
behave differently.

### Security

- The admin order Cancel action, which this module replaces, now requires the **Sales > Operations >
  Orders > Actions > Cancel** permission (`Magento_Sales::cancel`), as Magento's own action does.
  Before, any admin role that could view orders could cancel one by sending the request directly,
  even though the Cancel button was hidden. It also accepts only POST requests again, like core.

### After upgrading

1. If you installed with Composer and `app/code/PayPossible/PaymentGateway` exists, delete it. The
   module lives in `vendor/paypossible/payment-gateway`; the copy in `app/code` makes every
   `bin/magento` command fail (see Fixed).
2. Run `bin/magento setup:upgrade` and `bin/magento setup:di:compile`.
3. Check your merchant details under Stores > Configuration > Sales > Payment Methods >
   PayPossible Payment. If Merchant Name, Address, City, State, Postal Code, Email Address or Phone
   Number still shows a placeholder (`webkul`, `18th street`, `San Francisco`, `CA`, `123456`,
   `test@test.com`, `1234567890`), enter your own.
4. Tell the staff who ship and refund orders:
   - Refund part of a PayPossible order with PayPossible directly. Magento now refuses a partial
     credit memo on a PayPossible order.
   - PayPossible is told about a shipment, and the order is invoiced, only when the last item
     ships. The merchant is paid then, not on the first shipment.
   - PayPossible can't be chosen when creating an order in the admin.
5. If you're upgrading from 1.0.0, also follow the 1.1.0 steps below, including rotating your
   API token and running `bin/magento paypossible:audit-orders`.

### Fixed

- Installable on Magento 2.4.9 and on PHP 8.4 and 8.5. Composer previously rejected any PHP newer
  than 8.3. The supported range is now PHP 8.2–8.5 and Magento 2.4.7–2.4.9. Magento 2.3–2.4.6 and
  PHP versions before 8.2 are no longer claimed; the module never ran on most of them.
- `composer.json` now declares every Magento module and package the module uses: Sales, Quote,
  Checkout, Customer, Backend, Store, Config, Directory, Payment, Ui, `psr/log`, `symfony/console`,
  `ext-json` and `ext-filter`. `module.xml` loads it after Magento_Sales, Magento_Quote,
  Magento_Checkout and Magento_Payment.
- The `paypossible:audit-orders` command's `configure()` now declares a `void` return type, so the
  command also loads on Symfony Console 8.
- The REST API now returns `paypossible_order_id` as an order extension attribute
  (`extension_attributes.paypossible_order_id` on `GET /V1/orders/:id` and order searches). It was
  declared but never populated. It's read-only. The unused `Api\Data\OrderExtensionInterface` and
  `Model\OrderExtension` classes were removed.
- `composer require paypossible/payment-gateway` no longer breaks the store. `composer.json`
  declared an `extra.map`, so Magento's Composer installer also copied the module into
  `app/code/PayPossible/PaymentGateway`. Magento then found it twice and every `bin/magento`
  command failed with "Module 'PayPossible_PaymentGateway' … has been already defined". See step 1
  of "After upgrading".
- A partial credit memo on a PayPossible order no longer refunds the whole order at PayPossible.
  PayPossible only refunds an order once, in full, but every credit memo asked it to. Now a credit
  memo on a PayPossible order is refused, before anything is saved, unless all of these are true:
  - it is the order's first refund;
  - it refunds everything paid: every item, all shipping and no adjustment fee;
  - PayPossible reports the order as refundable.

  This applies to admin credit memos and to the creditmemo, order and invoice refund REST APIs.
  **Behaviour change:** refund part of a PayPossible order with PayPossible directly, not with a
  Magento credit memo. If PayPossible can't be reached, the credit memo is refused, so try again
  later. If PayPossible has no record of the order, the refund goes ahead in Magento with a warning.
- A partial shipment of a PayPossible order no longer marks the whole order shipped at PayPossible,
  and no longer invoices the whole order. PayPossible's ship call is for the whole order and can only
  be made once, but every shipment made it. Now:
  - a partial shipment saves normally and adds an order comment; PayPossible isn't told;
  - the shipment that ships the last item asks PayPossible whether the order can ship, tells it the
    order shipped, and invoices the order, as before;
  - an order PayPossible already has as shipped (for example, shipped by 1.1.0 on an earlier partial
    shipment) completes with a notice instead of "PayPossible did not accept the shipment".

  **Behaviour change:** the merchant is paid by PayPossible when the last item ships, not the first.
- PayPossible is no longer offered when an admin creates an order. Such an order was placed with no
  PayPossible application. The method is still offered in the storefront checkout.
- The module no longer ships placeholder merchant details (`webkul`, `18th street`, `San Francisco`,
  `CA`, `123456`, `test@test.com`, `1234567890`) as configuration defaults. They were sent to
  PayPossible with ship, cancel and refund requests when a merchant hadn't entered their own.
  If you saved the PayPossible settings without changing those prefilled values, they are stored in
  your configuration; see step 3 of "After upgrading".

### Changed

- Logging uses a DI virtual type of Magento's logger, injected as `Psr\Log\LoggerInterface`. The log
  file (`var/log/paypossible.log`) and its format are unchanged. The `PayPossible\PaymentGateway\Logger\Logger`
  and `PayPossible\PaymentGateway\Logger\Handler` classes have been removed.
- Shipment invoices are now requested as offline captures. Behaviour is unchanged: Magento already
  paid them offline, because the payment method doesn't capture online. Making it explicit keeps
  invoices paid if the method later becomes a gateway.
- Removed a checkout layout instruction that removed the `page.messages` container. Magento_Checkout
  already removes it on the checkout page, so nothing changes on a standard store.

## 1.1.0 - 2026-12-28

### Security

This release fixes two serious vulnerabilities. **All merchants should upgrade, then follow the steps
under "After upgrading".**

- **Merchant API token exposed at checkout.** Earlier versions included the merchant's PayPossible API
  token in the checkout page, where any visitor could read it. The token is now used only on the
  server.
- **Orders could be placed without financing approval.** Earlier versions trusted the PayPossible
  callback request without verifying it. Now each callback is checked against the PayPossible API.
  An order is placed only if PayPossible reports it as approved, for this merchant, for this cart,
  and for the cart's total.
- Hardened the ship, cancel and refund requests to PayPossible. An invalid stored PayPossible order
  id can no longer redirect them to other API endpoints.
- The PayPossible order id is now escaped in the admin order view.

### After upgrading

1. **Rotate your PayPossible API token**, then enter the new token under Stores > Configuration >
   Sales > Payment Methods > PayPossible Payment. Upgrading does not revoke a token that was
   already exposed.
2. Run `bin/magento setup:upgrade` and `bin/magento setup:di:compile`.
3. **Audit existing orders**: run `bin/magento paypossible:audit-orders`. It lists orders whose
   PayPossible order doesn't exist, was never approved, belongs to another merchant, or is for a
   different amount or cart. Review every flagged order before shipping it. The command changes
   nothing.

### Changed

- Shipping a PayPossible order creates the invoice only after PayPossible confirms the shipment.
  Otherwise the admin sees PayPossible's reason and the order is not invoiced.
- Cancelling a PayPossible order in the admin first cancels it at PayPossible, and the order stays
  open if PayPossible refuses. Orders that PayPossible has no record of can still be cancelled.
- The callback responds with JSON instead of a browser redirect.
- Carts are sent to PayPossible with exact totals (unit prices, tax, shipping and discount to the
  cent). Carts whose total includes amounts PayPossible can't represent, such as store credit or
  gift cards, can no longer be financed; the reason is logged.
- Item quantities are now sent with ship, cancel and refund requests (they were sent as 0).

### Fixed

- Admin order Cancel failed for every order while this module was installed.
- Shipping could loop forever if the capture transaction couldn't be created.

## 1.0.0 - 2025-09-11

Initial release.
