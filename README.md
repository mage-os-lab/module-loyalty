# Loyalty Points

`mage-os/module-loyalty` (`MageOS_Loyalty`) — a module for Mage-OS / Magento Open Source.

Customers earn points on invoiced orders and spend them in the cart at a rate set in the admin.

- Configuration: *Stores > Configuration > Customers > Loyalty Points* (points earned per unit of base currency invoiced, and the base currency value of one point, per website and per customer group; spending caps per order; points lifetime and expiry warning).
- Logged-in customers choose how many points to use, in the cart or in the order summary of Hyvä Checkout and Loki Checkout. The amount is deducted from the grand total, capped by their balance, by the spending caps of an order (a number of points, a share of the subtotal) and by the total, and rounded down to cents.
- Points can expire a set number of days after they were earned. Points are spent oldest first: only what is left of the oldest points expires, and once. Customers are e-mailed once before their points expire.
- REST and GraphQL: balance and history of the logged-in customer, and points used on their cart. See [API](#api).
- Points are spent atomically when the order is placed. They are given back when the order cannot be placed, is canceled (the part not invoiced) or has its payment denied after review, and on credit memos — never more than the order spent.
- A credit memo takes back the points the refunded money earned, at the rate of the day they were earned, and never more than the order earned.
- Customers see their balance and history under *My Account > Loyalty Points*, in their own language.
- Admins see every entry under *Customers > Loyalty Points*, export them, and adjust a balance with a comment.
- The loyalty line is shown in cart totals, the checkout summary, order views, the order e-mail and admin invoices / credit memos.

Limitations: no multi-address checkout (points chosen in the cart are not deducted there, and not spent); one points lifetime for all websites; no guest access to the APIs (guests have no points).

A refund can leave a negative balance: when a customer already spent the points an order earned and that order is refunded, the points are still taken back. The customer cannot use points until the next ones earned bring the balance above zero; an admin can also adjust it.

## Compatibility

Mage-OS 4, PHP 8.3 to 8.5. CI runs the check-extension workflow on the currently supported Mage-OS versions (today Mage-OS 4.2.0 with PHP 8.5); developed on Mage-OS 4.0.0 and, for this version, tested on Mage-OS 4.2.0 with PHP 8.5 (unit and integration tests, PHPStan, PHPCS); unit tests and static analysis also run on PHP 8.3 and 8.4. Mage-OS 3.6 and Magento Open Source 2.4.9 share the same Magento 2.4.9 base (`magento/framework` ^103.0.9): the module still installs on them, but is no longer tested there. REST and GraphQL: see [API](#api); written from core's contracts and unit-tested, points on a cart run on Mage-OS 4.0.0.

- **Luma** (theme and checkout): supported; 1.0 was run in a browser on Mage-OS 4.0.0, the changes of 1.1 were not run in a store. Its *Check Out with Multiple Addresses* does not use points: the orders are placed at their full total and no point is spent.
- **Hyvä Theme**: supported; 1.0 was run on the Hyvä default theme 1.5, the changes of 1.1 were not run in a store. The cart total line follows the default theme's own templates (inline Alpine expressions): it was not run on the Hyvä CSP theme.
- **Hyvä Checkout**: written from the layouts used by `mage-os/module-gift-card`, not run (no licensed install): check it on yours. See [Checkouts](#checkouts).
- **Loki Checkout**: written from the layouts `mage-os/module-gift-card` runs on Loki Checkout 2.8; the points form (use, change, cap) was run on Loki Checkout on Mage-OS 4.0.0, an order placed with points was not: check it on yours. See [Checkouts](#checkouts).
- Since 1.3: the cart form keeps its field once points are used (one template for the Luma and Hyvä cart, Hyvä Checkout and Loki Checkout). Run on the Hyvä cart and Loki Checkout on Mage-OS 4.0.0, with `mage-os/module-gift-card` installed; not run on Luma nor Hyvä Checkout. *Pay for Gift Cards with Points* applies in the quote total every checkout goes through.
- 1.2 (rates by website and customer group, spending caps, expiry and its e-mail, REST and GraphQL) changes no template: the caps and rates apply in the quote total every checkout goes through, the e-mail is a core e-mail template. Written and unit-tested, not run in a store.
- **Elasticsuite**: nothing to integrate. The module touches neither search, product lists nor product attributes.

## Installation

```bash
composer config repositories.mageos-loyalty vcs https://github.com/mage-os-lab/module-loyalty
composer require mage-os/module-loyalty
bin/magento module:enable MageOS_Loyalty
bin/magento setup:upgrade
```

## Configuration

### Stores > Configuration > Customers > Loyalty Points > Loyalty Points

| Setting | Default | Scope | What it does |
|---------|---------|-------|--------------|
| Points Earned per Currency Unit | 1 | Website | Points per unit of base currency invoiced, on the invoice grand total, rounded down. 0 stops earning. |
| Value of One Point | 0.01 | Website | Base currency amount one point is worth when spent in the cart. |
| Rates by Customer Group | empty | Website | Rows of customer group, points earned per currency unit and value of one point. A row replaces the two rates above for that group; an empty cell keeps the rate above. Guests are not listed: they neither earn nor spend points. |
| Maximum Points per Order | 0 | Website | Most points one order can use. Empty or 0: no limit. |
| Maximum Share of Subtotal (%) | 0 | Website | Most of the order subtotal, before discounts, that points can pay. Empty or 0: no limit. |
| Pay for Gift Cards with Points | Yes | Website | No: gift card products are left out of the amount points can pay, and of the subtotal *Maximum Share of Subtotal* applies to. A gift card product is one whose attribute `is_giftcard` (added by `mage-os/module-gift-card`) is set: without that module, this setting has no effect. |

Rates and caps are read for the website of the order, then for the customer group of the order or cart; a website without its own value uses the default one. Points earned are computed when the invoice is paid, at the rate of that day; points spent are given back on cancellations and refunds by amount, so a later change of rate does not change them.

### Stores > Configuration > Customers > Loyalty Points > Points Expiry

| Setting | Default | Scope | What it does |
|---------|---------|-------|--------------|
| Points Lifetime (Days) | 0 | Global | Points not spent this many days after they were earned expire. Empty or 0: points never expire. |
| Warning E-mail (Days Before Expiry) | 30 | Global | The customer is e-mailed once about the points that expire within this many days. Empty or 0: no e-mail. |
| Warning E-mail Sender | General Contact | Store view | Sender of the warning. |
| Warning E-mail Template | Loyalty Points Expiry Warning | Store view | Template of the warning. To change it, create a template from *Loyalty Points Expiry Warning* under *Marketing > Communications > Email Templates* and select it here. |

Access to this section needs the ACL resource *Stores > Settings > Configuration > Loyalty Points*.

![Loyalty points configuration](docs/images/config.png)

### How points expire

A daily cron job (`mageos_loyalty_expire_points`, 03:17) does it: **Magento cron must run**. It does nothing while the lifetime is 0.

- Every point taken from a customer (spent on an order, taken back on a refund, taken away by an admin, expired) consumes the oldest points first. What is left of the points earned more than *lifetime* days ago expires: an *Expired* entry is written in the ledger and lowers the balance. A point expires at most once, and a spent point never expires.
- Points given back on a cancellation or a refund count as earned on the day they are given back.
- **With the warning e-mail** (*Warning E-mail (Days Before Expiry)* above 0): the warning goes out for the points left of those earned more than *lifetime − warning* days ago and not warned about yet, once for each of these earnings, in the language of the customer's store view. It announces an expiry date *warning* days later. Points expire on the later of *earned + lifetime* and the date their warning announced: never without a warning, never before the announced date. So setting a lifetime on a store that already has points, or shortening it, warns customers first and expires their points *warning* days later. A warning is marked as sent before the e-mail leaves, so it is never sent twice; if sending fails, the error is logged, the mark is removed, and the warning goes out at the next run.
- **Without the warning e-mail** (0): what is left of the points earned more than *lifetime* days ago expires at the next run, including when the lifetime is first set on a store that already has points, or shortened.

## API

Both need the customer's token; guests have no points. Amounts paid with points follow the cart's totals.

### REST

| Route | Body | Returns |
|-------|------|---------|
| `GET /V1/customers/me/loyalty-points` | | `balance` and `history` (latest 50 entries: `points`, `type`, `description`, `order_number`, `created_at`) |
| `PUT /V1/carts/mine/loyalty-points` | `{"points": 500}` | Points the cart really uses (capped by the balance, the caps of an order and the total); an error when none can be used, and a 400 error for negative points (use `DELETE` to stop using points) |
| `DELETE /V1/carts/mine/loyalty-points` | | `true` |

### GraphQL

```graphql
query { customer { loyalty_points { balance history { points type description order_number created_at } } } }

mutation { applyLoyaltyPointsToCart(input: {cart_id: "…", points: 500}) {
  cart { applied_loyalty_points { points amount { value currency } } prices { grand_total { value } } } } }

mutation { removeLoyaltyPointsFromCart(input: {cart_id: "…"}) { cart { applied_loyalty_points { points } } } }
```

The cart must be the logged-in customer's own; any other cart is reported as not found. `Magento_Webapi`, `Magento_QuoteGraphQl` and `Magento_CustomerGraphQl` are not required by the module: the routes and fields exist when they are installed.

Partly verified on a store (Mage-OS 4.0.0): putting points on a cart through REST and GraphQL caps them as the cart form does, a call without a token is refused and a customer token gets no other customer's cart. The other routes and fields were written from core's contracts and unit-tested, not called. Check on yours: a customer token reads the balance and deletes points on its cart.

## Admin

### Customers > Loyalty Points

The grid lists every entry of the points ledger: date, customer, type (earned on an invoice, taken back on a refund, spent on an order, returned on a cancellation or a refund, adjustment, expired), points, order number, comment and admin user. It can be filtered and exported (CSV, Excel XML). A customer's balance is the sum of their entries.

*Adjust a Balance*, above the grid, adds points to a customer or takes some away:

| Field | What it does |
|-------|--------------|
| Customer | E-mail address, or customer ID when several accounts (one per website) use the same address. |
| Points | Whole number. A negative number takes points away, and is refused when it exceeds the balance. |
| Comment | Required. The customer sees it in *My Account > Loyalty Points*. |

ACL resources: *Customers > Loyalty Points* to see the grid and export it, and under it *Adjust Balances* to use the form.

## Checkouts

Points chosen in the cart are kept through any checkout, and spent when the order is placed, whatever the checkout.

- **Luma checkout**: the loyalty line is in the order summary; points are chosen in the cart.
- **Hyvä Checkout**: the loyalty line is in the price summary, with the *Use Loyalty Points* form under it.
- **Loki Checkout**: the loyalty line is in the sidebar totals, with the *Use Loyalty Points* form after the coupon code.

In Hyvä Checkout and Loki Checkout the form is the cart's, posted as a plain form: using, changing or removing points reloads the checkout, on the same step. Once points are used, the field keeps their number and can be changed, next to the button that removes them. Neither checkout is required by the module. Both integrations were written from their layouts; on Loki Checkout the form was run (points used, changed, capped), Hyvä Checkout was not run. Check on yours that the line shows in the totals, that the form applies and removes points and comes back to the same step, and that an order placed with points spends them.

On Hyvä, the module's templates use Tailwind classes: rebuild the theme's styles after installing or updating it (the module registers itself for Hyvä's Tailwind compilation).

## Getting started

1. Keep the defaults: 1 point per currency unit, 1 point = 0.01.
2. As a logged-in customer, place an order of 100 and invoice it: the customer gets 100 points, shown under *My Account > Loyalty Points*.
3. In the next cart the customer enters the points to use; 100 points take 1.00 off the grand total.

Guests neither earn nor spend points.

## Troubleshooting

- **Fewer points used than asked for**: the balance, *Maximum Points per Order*, *Maximum Share of Subtotal*, gift card products with *Pay for Gift Cards with Points* set to No, or the grand total capped them; the cart says how many are used.
- **Points do not expire / no warning e-mail**: Magento cron is not running, or *Points Lifetime* (or *Warning E-mail*) is 0. Errors are in `var/log/system.log` ("Loyalty points expiry failed").

- **No points after an order**: points are earned on the invoice, not on order placement, and only for logged-in customers.
- **"Your loyalty points balance has changed" at checkout**: the balance was spent in another order meanwhile; the customer must choose the points again.
- **"points given back to customer …, order … was never saved"** in `var/log/system.log`: the points were spent on an order whose request died before the order was saved (PHP killed, server restart). The hourly cron job `mageos_loyalty_give_back_orphans` removed the *Spent* entry, so the customer has the points again. It looks at the points spent in the last 7 days, more than an hour ago. Nothing to do.
- **Negative balance**: a refund took back points the customer had already spent. See the note under the feature list.
- **Entries of type *Adjustment* with a comment like "Order #000000012" after updating from 1.0**: the entry's text did not match the module's translations (the store changed them), so it kept its text. Refunds and cancellations of such an order give back prorated points, as 1.0 did.

## More

- [CHANGELOG](CHANGELOG.md)
- [Security policy](SECURITY.md)
- [License](LICENSE.txt): Open Software License 3.0. This module contains no code from Adobe Commerce.
