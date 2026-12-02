# Payment Gateway for Paynet e-Commerce Checkout for WooCommerce

WooCommerce payment gateway for the Paynet Ecom API (cards, Apple Pay, Google Pay, Paynet wallet, MIA, Cash Invoice via the Paynet payment page).

Status: **stage 7б — payment methods on the site and own icons, in 1.0.0 before WordPress.org** (payments, refunds, saved cards, switching from the old plugin, EN/RU/RO). Description for WordPress.org: `readme.txt`.

## Try it without installing anything

[Open in WordPress Playground](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/paynet-business/paynet-woocommerce/main/playground/blueprint.json) — WordPress + WooCommerce + this plugin in your browser. Requires the repository to be public.

## Acceptance of each stage

GitHub → **Actions** → latest run of **CI**:

1. **Summary** — table of scenarios (✅/❌), unit tests, Plugin Check, Playground link.
2. **Artifacts → video-stage-N** — one MP4 with the scenarios of the stage (the final run: all specification scenarios, x3 speed).
3. **Artifacts → paynet-for-woocommerce-zip** — the archive for manual installation (`paynet-for-woocommerce-1.0.0.zip` + checksum). The final E2E run installs the plugin from this very archive.

## Development

```bash
composer install && vendor/bin/phpunit          # unit tests
cd e2e && npm install && npx wp-env start --config ../.wp-env.json && npx playwright test
```

### Payment methods and icons (stage 7б)

- Setting **Payment methods on the site** (`methods`): `all` (default → `MoneyType: All`) or the chosen ids `card,paynet,mia,cashinvoice` → `Card`, `Paynet`, `MIA`, `CashInvoice`. Two or more → the customer chooses at checkout (`paynet_wc_method`); the choice is stored in order meta `_paynet_method` and is part of the request hash, so paying again with another method creates a new attempt.
- Saved cards (`CardLinkHash`) are sent only for `all` and `card`.
- Icons: `assets/images/*.svg` (Apple Pay and Google Pay — official marks, do not edit). The merchant can replace any icon from the media library (`icon_replace`). Filters: `paynet_wc_icon_url( $url, $id )`, `paynet_wc_icons( $icons, $context )`.

### Translations

Source strings are English. Russian and Romanian are bundled in `languages/` (a language pack from translate.wordpress.org takes priority once it exists). No WP-CLI needed:

```bash
php tools/i18n.php pot     # refresh languages/paynet-for-woocommerce.pot from the code
php tools/i18n.php po      # add new strings to the .po files (empty), drop obsolete ones
# translate the empty msgstr in languages/*.po (any text editor or Poedit)
php tools/i18n.php mo      # compile .mo
php tools/i18n.php check   # what CI runs: everything translated, placeholders match, files up to date
```

Documentation: https://docs.paynet.md/api/ · License: GPLv2 or later
