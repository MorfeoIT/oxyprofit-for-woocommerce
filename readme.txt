=== OxyProfit – Real Profit for WooCommerce ===
Contributors: oxysoft
Tags: woocommerce, profit, cost of goods, margin, cogs
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turnover is not profit. See what each order, product and category really earned once costs, fees, shipping and refunds are counted.

== Description ==

WooCommerce tells you what you sold. It does not tell you what you kept.

OxyProfit takes the figures a shop already has — what the goods cost, what the payment
processor charged, what the courier was paid, what came back as a refund — and turns
them into one number per order: the **contribution profit**. Then it adds those numbers
up by product, by category and by day.

= What it counts =

* Cost of goods, with a **history**: what a product cost in March is what March's orders are measured with, and changing today's cost does not move last quarter's profit.
* Payment and marketplace fees, as rules: a percentage, a fixed part, or both, on the base your processor actually charges — the whole payment with VAT, or the goods alone. The difference is real money.
* Shipping charged against shipping paid. The quickest way to find out that free delivery is not free.
* Refunds, including whether the goods came back saleable. A refund without a return recovers no cost, and the figures say so.
* Packaging, fulfilment and any other per-unit or per-order cost you record.

= What it refuses to do =

* **It never invents a number.** A product with no cost recorded is flagged, not assumed to be free: the order's profit is shown as an upper bound and left out of margin averages.
* **It never rewrites the past.** Every order is calculated from a frozen snapshot of the costs and rules that applied when it was recognised as a sale.
* **It is not accounting.** It computes no tax, produces no statutory report, and replaces neither an accountant nor an ERP.

= How the numbers are built =

Every figure is the sum of **events** — one for the sale, one for the cost of goods, one
for each fee, one for each refund — stored in an append-only ledger. Nothing is edited
in place; a correction is a new event. That is why any number on any screen can be
opened and read line by line, and why the plugin can check itself: the Health screen
asserts that every order equals the sum of the events behind it, that every daily total
equals the sum of that day's events, and names the rows if they ever disagree.

Money is held as whole cents throughout. No floating-point arithmetic touches a price,
a cost or a total, so the same order gives the same answer on every server and next
year.

= Speed =

Reports read pre-computed daily rows rather than the ledger, so a dashboard costs the
same whether the shop has a hundred orders or a hundred thousand. Measured on a store
of 100,000 orders and 300,000 events: the five dashboard queries take about 3 ms
together, and rebuilding a whole year of aggregates from scratch takes about 33
seconds — as a background job, in batches, not while anyone waits.

= Works with =

* **HPOS** (WooCommerce's high-performance order storage). Orders are read only through
  WooCommerce's own API, never assumed to live in wp_posts.
* Simple, variable and variation products; guest and registered customers.
* Stores selling in more than one currency: costs are converted with the rate frozen on
  the order, and an order whose rate is unknown is excluded and reported rather than
  guessed at.

= Who may see what =

Cost structure is commercially sensitive, so the plugin adds its own capabilities. A
shop manager can be allowed to see profit without being allowed to see costs, and the
distinction is respected everywhere — screens, CSV exports and the REST API alike. A
user who may export data but may not see costs gets a file with the cost columns
removed, not zeroed.

= OxyProfit Pro =

A separate plugin adds the parts that say what to change rather than what happened: the
price simulator (break-even price, price for a target margin, deepest sustainable
discount, break-even CPA and ROAS), customer and cohort profitability, and comparative
reports by payment method, shipping method and country. None of that is in this plugin.

No figure is ever behind a licence. A shop that stops paying keeps every figure it had,
complete and correct, and loses only those screens.

== Installation ==

1. Install and activate WooCommerce 9.0 or later.
2. Install and activate OxyProfit.
3. Open **OxyProfit → Costs** and record what your products cost. You can type them in,
   or download the CSV template, fill it in and upload it back.
4. Open **OxyProfit → Costs → Fees and shipping** and write down what your payment
   methods charge and what the courier costs you.

Figures appear as orders reach a status that counts as a sale — by default *processing*
and *completed*. Orders placed before the plugin was installed are listed on the Health
screen, where they can be calculated a batch at a time.

== Frequently Asked Questions ==

= Will it change my old orders if I update a cost? =

No. Each order keeps the costs that were in force when it was recognised as a sale, and
those are stored with the order. Recording today's cost affects today's orders.

= I sell one product at a loss. Will it be obvious? =

Yes — that is most of the point. The dashboard has a "losing money" list, and it says
plainly when there is nothing in it rather than padding itself with profitable products.

= Where do I enter the fees of my payment method? =

In **OxyProfit → Costs → Fees and shipping**. A rule is a percentage, a fixed amount, or
both, for one payment method, one shipping method or one country, or for every order. It
does not need to integrate with anything: you copy the rates from your contract.

= I had been selling for a while before I wrote the fees down. What about those orders? =

They stay as they were counted, until you say otherwise. On the same screen you can apply
today's rules to the orders from a date on; it runs in the background, and the figures
they had before stay in the ledger.

= What is contribution profit? =

Revenue after every cost that varies with the sale: goods, packaging, fulfilment,
shipping, payment fees and any advertising booked against the order. It is what the sale
contributed towards the shop's fixed costs. It is not net profit, and the plugin never
calls it that.

= Does it phone home? =

No. No order, customer or financial data leaves the site. There is no telemetry and no
external calculation service. The one request the plugin makes is to oxywp.com, to ask
whether a newer version exists — see "External services" below, which also says how to
switch it off.

= What about my customers' personal data? =

The plugin stores none. Guests are grouped by a keyed hash of the billing address, never
the address itself, so two orders can be recognised as the same person without the
plugin ever knowing who. WordPress's own erasure tool is supported: it unlinks the
figures from the person and keeps the money, which is a financial record.

= Is the CSV export safe to open in Excel? =

Yes. Every cell that could be read as a formula is neutralised on the way out, so a
product named `=HYPERLINK(...)` arrives as text rather than as a live link in your
spreadsheet.

== Screenshots ==

1. The dashboard: what you kept, where the money went line by line, and the products making and losing the most.
2. Reports, order by order: net revenue, cost of goods, shipping, fees, refunds, profit and margin.
3. Costs: cost of goods per product, each one valid from a date, so the past keeps the cost it was sold at.
4. Health: the plugin checking its own figures against the events behind them.
5. The profit breakdown on the WooCommerce order screen, next to the order itself.
6. Fees and shipping: what each payment method charges and what the courier costs, as rules.

== External services ==

This plugin is not in the WordPress.org directory, so it asks the site it is distributed from, oxywp.com, whether a newer version exists.

* What is requested: one small file, https://oxywp.com/downloads/oxyprofit-for-woocommerce.json, when WordPress checks for updates (about twice a day) and when you open the Updates screen. When you choose to update, the new package is downloaded from the same site and compared with its published checksum before it is installed.
* What is sent: the plugin's name and version, in the User-Agent of the request. Nothing about your site: no address, no email, no usage data. As with any request, the server sees the IP address it comes from.
* How to switch it off: add `define( 'OXYWP_DISABLE_UPDATE_CHECKS', true );` to wp-config.php. The plugin then asks nothing at all, and new versions are installed by hand.

oxywp.com is run by Oxysoft. Privacy policy: https://oxywp.com/privacy.html

== Changelog ==

= 0.2.2 =
* Updates arrive on their own. This plugin is not in the WordPress.org directory, so until now a site was never told that a new version existed: from this one on WordPress shows it on the Plugins screen like any other update, and the package is checked against its published checksum before it is installed. "External services" below says exactly what is asked and how to switch it off.
* Tested with WordPress 7.2 and WooCommerce 11.4.

= 0.2.1 =
* New screen, Costs → Fees and shipping: what each payment method charges and what shipping really costs you, as a percentage, a fixed amount, or both. The calculation was already there, but there was no way to enter the rules.
* Payment fees can be taken on the amount paid, VAT included, which is what payment providers charge on.
* An order keeps the fee rules it was counted with. A rule changed later no longer reaches it when its status changes; you can apply today's rules to past orders on purpose, from a date on.
* Fixed when a rule has a fixed amount and the order is in another currency: the amount is converted.
* An order that ships nothing has no shipping cost, and an order with nothing to pay has no payment fee.

= 0.2.0 =
* The price simulator, customers and cohorts, and the comparative reports are now entirely in OxyProfit Pro. They used to be in this plugin, switched off. Everything in this plugin is usable, and it still records every figure.
* Public hooks for add-ons: report tabs and CSV reports.
* The Italian translation also loads on WordPress 6.5 and 6.6.

= 0.1.1 =
* Italian translation included: 283 strings, with the financial vocabulary the reports need — contribution profit, net revenue, cost of goods, break-even price.
* The package no longer carries the pictures that belong to the plugin directory listing: banners, icons and screenshots, 3.4 MB of them, were being installed on every site that used the plugin. The directory reads them from its own repository, which is what the file beside them always said.

= 0.1.0 =
* First release.
* Cost of goods per product and per variation, with history: every order keeps the cost that was valid on its date.
* Profit per order, order line, product and category, built from an append-only ledger of the events that produced it.
* Shipping paid against shipping charged, packaging and handling costs, payment gateway fees per gateway.
* Refunds and partial refunds, with or without restock, and free replacements attributed to the original sale.
* Dashboard, daily totals, product and category reports, and the loss-making products surfaced.
* Bulk costs: download the whole catalogue as CSV, fill it in, upload it back. You are told what would change before anything does, and an ambiguous amount is refused instead of guessed.
* CSV export a spreadsheet will not execute.
* Separate capabilities for seeing profit and seeing costs, honoured in the reports, the exports and the API.
* Read-only REST API.
* A health screen where the plugin checks its own figures: every order equals the sum of its own events, every day equals the sum of that day's.
* HPOS ready. Nothing is calculated elsewhere: your costs stay in your own database.

== Upgrade Notice ==

= 0.2.1 =
Payment fees and shipping costs now have their own screen. Write yours down there: without them the profit shown is too high.

= 0.2.0 =
If you use OxyProfit Pro, update it to 0.2.0 as well.
