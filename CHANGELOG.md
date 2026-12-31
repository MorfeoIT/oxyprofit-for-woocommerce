# Changelog

## 0.2.2

- **`self-update.php`: updates from oxywp.com.** The `Update URI` header hands the question to `update_plugins_oxywp.com`, and takes the plugin out of what WordPress asks WordPress.org. The file is generated from the family template (sito-oxysoft, `strumenti/aggiornatore-plugin/`): edit the template, never the copy. A build for the directory leaves the file and the header out.
- The readme says what that request is ("External services") and no longer says the
  plugin makes no external calls.
- Tested up to WordPress 7.2, WooCommerce 11.4.

## 0.2.1

- **Fees and shipping have a screen** (Costs → Fees and shipping). The engine had been
  able to apply fee rules since the first release, and nothing in the plugin could
  create one. Percentage, fixed amount or both; payment method, shipping method,
  country; on, off, edit, delete. Changing needs `oxyprofit_edit_costs`, looking needs
  `oxyprofit_view_costs`.
- **New fee base, the amount paid** (`amount_paid`): payment providers take their share
  of the VAT too, and the existing bases leave it out in a shop that reports net.
- **An order keeps the rules it was counted with.** They are stored in its snapshot, as
  `docs/profit-formulas.md` section 6 always said; until now a recalculation read
  today's. Applying today's rules to the past is a separate, audited action that runs
  in the background.
- The fixed part of a rule is converted into the currency of the order. Before, such an
  order could not be calculated.
- An order that ships nothing gets no shipping cost, and one with nothing to pay no
  payment fee.

## 0.2.0

- **What belongs to OxyProfit Pro is now in OxyProfit Pro.** The price simulator,
  customers and cohorts, the reports by payment method, shipping method and country,
  their CSV files and the `/customers` route are no longer in this plugin, where they
  sat switched off. What is here is all usable. Every figure is still recorded, the
  customer roll-up and its erasure included.
- **Public hooks for add-ons**: `oxyprofit_report_tabs`, `oxyprofit_render_report`,
  `oxyprofit_export_reports`, `oxyprofit_export_table`, and the `EXTENSION_API` number
  that says which shape they have. See `docs/architecture.md`, section 8.
- The Italian translation in the package loads on WordPress 6.5 and 6.6 too: before 6.7
  WordPress does not look inside the plugin for it by itself.
- The integration run leaves the store's own orders, totals and fee rules as it found
  them.

## 0.1.1

- Italian translation included.
- The package no longer carries the pictures that belong to the plugin directory
  listing.

## 0.1.0

First release: cost history, profit per order, line, product and category from an
append-only ledger, fee rules, refunds and replacements, bulk costs by CSV, exports,
read-only REST API, health screen.
