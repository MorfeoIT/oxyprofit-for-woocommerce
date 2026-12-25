# Changelog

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
