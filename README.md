# OxyProfit for WooCommerce

Know your real profit — before you sell.

WooCommerce tells you what you sold. This plugin tells you what you kept: cost of
goods, packaging, fulfillment, real shipping cost, gateway fees, refunds and
replacements, resolved into one profit figure per order, product and category.

Free, and complete on its own. Product page and download:
[oxywp.com](https://oxywp.com/plugins/oxyprofit-for-woocommerce/).

![The dashboard: what you kept, and where the money went line by line](.wordpress-org/screenshot-1.png)

| Fees and shipping, as rules | Profit order by order |
|---|---|
| ![Payment fees and shipping costs](.wordpress-org/screenshot-6.png) | ![Reports, order by order](.wordpress-org/screenshot-2.png) |

Download the installable zip from
[Releases](https://github.com/MorfeoIT/oxyprofit-for-woocommerce/releases/latest):
WordPress 6.5+, WooCommerce 9.0+, PHP 8.1+.

---

## Principles

The product is only worth what its numbers are worth, so three rules come before
everything else:

1. **Every number is explainable.** A dashboard figure decomposes into daily totals,
   into orders, into items, into individual ledger events. If you cannot get from a
   figure to the events behind it, that is a bug.
2. **Every historical number is reproducible.** Changing a product's cost today never
   changes what an order earned last March. Costs are snapshotted when the sale is
   recognised.
3. **Nothing leaves the site.** No telemetry, no external calculation service, no
   financial data sent anywhere. The one request the plugin makes is the update check
   against oxywp.com, which carries the plugin's name and version and nothing else, and
   can be switched off with `OXYWP_DISABLE_UPDATE_CHECKS`. Any future integration will
   be opt-in and separately disableable.

It is a profitability analysis tool. It is not accounting software, it does not
compute taxes, and it does not replace an accountant or an ERP.

## Documentation

| Document | What it holds |
|---|---|
| [docs/profit-formulas.md](docs/profit-formulas.md) | **The source of truth for every calculation.** Money handling, rounding, tax modes, the ledger, refunds, break-even mathematics |
| [docs/architecture.md](docs/architecture.md) | Layers, data flow, idempotency, what an add-on can attach to |
| [docs/database-schema.md](docs/database-schema.md) | Tables, indexes, migrations, uninstall behaviour |
| [docs/test-plan.md](docs/test-plan.md) | The 26 economic scenarios with their expected figures |
| [docs/rest-api.md](docs/rest-api.md) | The read-only API |
| [docs/security.md](docs/security.md) | Threat model, capabilities, CSV safety, release gate |
| [docs/performance.md](docs/performance.md) | Budgets for a 100k-order store, and measured results |

## Requirements

- PHP 8.1+
- WordPress 6.5+
- WooCommerce 9.0+, HPOS supported and expected

## Development

```bash
composer install
composer test       # unit suite: no WordPress, no database
composer lint       # WordPress Coding Standards
composer analyse    # PHPStan, level 8
```

The unit suite needs no WordPress at all: the `Domain` and `Engine` layers are plain
PHP with no WordPress function calls, which is what makes the economics testable in
isolation.

On a WooCommerce **test** store with WP-CLI:

```bash
wp eval-file scripts/verify-integration.php
```

It creates its own products and orders and cleans up afterwards. It exists because a
whole class of defect only shows up there: the first run found that the ledger insert
was failing silently, with no unit test able to see it.

Coding standards: WordPress Coding Standards via `phpcs`, static analysis via
`phpstan`. Rules are not relaxed to make a build pass.

## Layout

```
oxyprofit-for-woocommerce.php   bootstrap, requirements, HPOS declaration
src/Domain/                       money, allocation, event types — framework-free
src/Engine/                       cost engine, profit engine
src/Persistence/                  repositories, migrations
src/Integration/                  WooCommerce collectors and compatibility
src/Admin/  src/Rest/             interface and API
tests/Unit/                       the unit suite
docs/                             the documents above
scripts/                          integration checks, benchmark
```

## OxyProfit Pro

A separate, paid plugin adds the price simulator, customers and cohorts, and reports by
payment method, shipping method and country. None of its code is here, and no figure in
this plugin depends on it.

## Licence

GPL-2.0-or-later.
