# Changelog

All notable changes to this module are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow [Semantic Versioning](https://semver.org/).

## [1.3.0] - 2026-12-27

Security release: completing PayPal Express for one cart in two browsers no longer gives the points back while the order keeps its discount. Points can also be kept from paying for gift cards, and the cart form lets customers change the points they use.

Upgrade: the update adds an index to the points ledger.

### Added

- *Pay for Gift Cards with Points* (*Stores > Configuration > Customers > Loyalty Points > Loyalty Points*): set to No, points no longer pay for gift card products of `mage-os/module-gift-card`. Yes by default, as before.

### Fixed

- Cart and checkout form: once points are used, their number can be changed in the field; before, the field was locked and the points had to be removed first.

- Cart and checkout form: asking for more points than the balance (or than the caps of an order) now uses the most points allowed, as REST and GraphQL do, and the message says so; before, the message gave the points asked for, and a number sent from a form that already used points removed them.

- Cart and checkout form, REST, GraphQL: when no point can be used on a cart (a cart of gift cards only with *Pay for Gift Cards with Points* set to No, a total of zero), the message is "No loyalty points can be used on this cart." instead of "You have no loyalty points to use.", shown even to a customer with points.

- An order placed twice at the same moment for one cart (PayPal Express completed in two browsers) keeps its points spent. The request that failed gave back the points of the one that succeeded: the order kept its discount, and the customer the points ([GHSA-3v3h-c4v3-j5x4](https://github.com/mage-os-lab/module-loyalty/security/advisories/GHSA-3v3h-c4v3-j5x4)).

### Changed

- The nightly expiry job only handles customers who really have points to expire, instead of every customer with an old earning and a positive balance, and a new index on the points ledger speeds up the job and the balance.

### Compatibility

- CI runs on Mage-OS 4.2.0 instead of 3.6.0: the module still installs on Mage-OS 3.6 and Magento Open Source 2.4.9, but is no longer tested there. PHP 8.3 to 8.5, as before. Development tools: PHPUnit 12 or 13.4 depending on the PHP version, Magento Coding Standard 42, phpstan-magento 0.45, check-extension actions 9.5.0.

## [1.2.0] - 2026-11-28

Points can expire after a warning e-mail, rates and spending caps can be set by website and customer group, and customers can use their points through REST and GraphQL.

Upgrade: points expire only once *Points Lifetime (Days)* is set, and the expiry runs from Magento cron, which must be running. With the warning e-mail on, points already older than the lifetime are warned about first and expire on the date the warning announces; with it off, they expire at the first run: see *How points expire* in the README.

### Added

- Points expiry: a lifetime in days, after which what is left of the points expires, oldest points first. A point expires once at most, and never once spent. The expiry is written in the points history (*Expired*).
- Warning e-mail before points expire, sent once, in the customer's language, with its own template, sender and number of days. With it on, points never expire without a warning nor before the date it announced, also when the lifetime is first set or shortened. A warning that fails to send is sent again at the next run.
- Earning rate and value of a point by website, and by customer group with rows under *Rates by Customer Group*; an empty value keeps the website's or the default rate.
- Spending caps per order: a maximum number of points, and a maximum share of the subtotal.
- REST: balance and history of the logged-in customer (`GET /V1/customers/me/loyalty-points`), points used on their cart (`PUT` and `DELETE /V1/carts/mine/loyalty-points`).
- GraphQL: `customer { loyalty_points }`, `Cart.applied_loyalty_points`, and the mutations `applyLoyaltyPointsToCart` and `removeLoyaltyPointsFromCart`.

### Changed

- The loyalty settings can be set by website; the expiry e-mail settings by store view. Values set before stay the default ones.

### Fixed

- REST and GraphQL: negative points on the cart are refused with an error, and the cart keeps its points; they were taken as 0 and silently removed the points. `DELETE` and `removeLoyaltyPointsFromCart` still remove them.
- Hyvä: the columns of the points history in *My Account* are spaced, like the Hyvä order history.

### Compatibility

- REST and GraphQL need `Magento_Webapi`, `Magento_QuoteGraphQl` and `Magento_CustomerGraphQl`, which the module suggests but does not require. Written and unit-tested, not run on a store.
- No template changes: Luma, Hyvä, Hyvä Checkout and Loki Checkout show the capped amount in the existing loyalty line.

## [1.1.0] - 2026-11-24

Closes several ways points were created or lost around orders, refunds and multi-address checkout, and gives the admin a points ledger with manual adjustments.

Upgrade: grant the new ACL resource *Customers > Loyalty Points* (and *Adjust Balances* under it) to the roles that should see the points ledger or adjust balances. On Hyvä, rebuild the theme's styles. Entries written by 1.0 are given their type and order number by a data patch.

### Added

- *Customers > Loyalty Points*: grid of every ledger entry, with filters and export, and a form to add points to a customer or take some away, with a comment the customer sees and the admin user's name.
- Hyvä Checkout and Loki Checkout: loyalty line in the totals and the *Use Loyalty Points* form in the order summary. Written from their layouts, not run: see *Checkouts* in the README.

### Changed

- A credit memo takes back the refunded share of the points the order earned, at the rate of the day they were earned, and all that is left once the order is fully refunded. It used the rate of the day of the refund, and could take back more than was earned.
- The amount paid with points is rounded down to cents.
- The points history shows each entry in the reader's language; entries stored the text in the language of whoever triggered them.
- Earned points are written when the invoice is saved, and a credit memo's points when it is saved: a document that fails to save no longer moves points.

### Fixed

- Multi-address checkout: points chosen in the cart reduced each order without being spent. They are no longer deducted there.
- With one point worth less than a cent, the order asked for more points than the customer had, and was refused at each attempt.
- A negative balance (points taken back after being spent) increased the grand total of a cart where points were asked for.
- Points stayed spent, with no order, when another module refused the order right before it was placed.
- Points were not given back when a payment in review was denied.
- Several credit memos could give back more points than the order had spent, and a checkout error reported after the order was saved gave the points back while the order stayed.

### Compatibility

- Hyvä Checkout, Loki Checkout: the totals line and the points form are written from their layouts, not run on an install.
- Multi-address checkout: loyalty points cannot be used there.

## [1.0.0] - 2026-11-17

### Added

- Points earned on invoiced orders and spent in the cart, at rates set under *Stores > Configuration > Customers > Loyalty Points*, protected by its own ACL resource `MageOS_Loyalty::config`.
- Points spent atomically when the order is placed, returned on cancellation or credit memo; earned points are taken back on refunds.
- Balance and history under *My Account > Loyalty Points*.
- Loyalty line in cart totals, the checkout summary, order views, the order e-mail and admin invoices / credit memos.
- Storefront: Hyvä default theme and Luma; the module registers itself for Hyvä's Tailwind compilation.
- Admin and storefront texts translated into French, German, Spanish and Italian.
- Supports Mage-OS 3.6 and 4.x / Magento Open Source 2.4.9 (`magento/framework` ^103.0.9), PHP 8.3 to 8.5.
