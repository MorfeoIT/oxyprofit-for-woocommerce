# The cost file

How OxyProfit reads and writes a CSV of product costs. The exported file and the
accepted file are the same shape on purpose: what the plugin writes, the plugin reads
back without a single complaint. That round trip is checked on a real store by
`scripts/verify-integration.php`, not assumed.

## 1. Columns

The first line names the columns. Order does not matter, case does not matter, and
`Cost Type`, `cost-type` and `cost_type` are the same column.

| Column | Required | Meaning |
|---|---|---|
| `sku` | one of `sku` / `product_id` | The product's SKU. A variation has its own SKU and is named by it. |
| `product_id` | one of `sku` / `product_id` | The product's id. `0` means "this row identifies by SKU". |
| `variation_id` | no | The variation's id, when identifying by id rather than SKU. |
| `cost_type` | no | `cogs`, `packaging`, `fulfillment` or `other`. Left out: `cogs`. |
| `cost` | yes | The unit cost. Left empty: this row changes nothing. |
| `currency` | no | Three-letter code. Left out: the store's currency. |
| `effective_from` | no | `YYYY-MM-DD`, the day the cost starts applying. Left out: today. |

A column that is not on this list stops the whole file. That is deliberate: a column
the importer drops silently is a column the merchant believes was applied.

When a row carries both a SKU and an id, **the SKU wins** — it is the field a human
edited, while the id column of an exported template is the one they left alone.

## 2. Separators, encoding, size

- Comma, semicolon or tab, whichever the file uses. The header line decides.
- Quoted fields may contain the separator, and a newline.
- UTF-8, with or without a byte order mark. A file that is not valid UTF-8 is read as
  Windows-1252, which is what Excel on an Italian machine produces.
- Up to 5,000 rows and 5 MB. A larger file is refused with a message asking for it to
  be split, rather than half-applied.

## 3. Amounts

The rule is stricter than the one a single field typed by hand gets, because nobody
reads eight hundred rows afterwards.

| Written | Read as | Why |
|---|---|---|
| `10.00`, `10` | 10.00 | The ordinary case. |
| `10,50` | 10.50 | Half of Europe writes it this way. |
| `1 234.50` | 1234.50 | A space is a thousands separator nobody misreads. |
| `1.234,50` | 1234.50 | Both separators present: the rightmost is the decimal mark, in every convention. |
| `1.234` | 1.234 | The dot is the decimal mark this plugin writes and reads everywhere else. |
| `0,500` | 0.500 | A leading zero cannot be a thousands group. |
| `1,234` | **refused** | 1.234 to a German and 1234 to an American. A thousandfold cost error would not be noticed until the margins looked odd months later. |
| `-5.00` | **refused** | A cost is what you paid, not a discount. |
| `ten euro`, `=10*2` | **refused** | Not a number. |
| empty | nothing happens | See below. |

**An empty cost is silence, not a mistake.** The exported template carries one row per
product, blank where no cost is recorded yet; those rows are counted and reported as
left alone. A template that could not be uploaded again unchanged would not be a
template.

## 4. Duplicates

The same product, the same cost type and the same date twice in one file is refused on
the second row. The file is telling two stories, and applying the last one silently is
how a merchant ends up with a cost nobody meant to set.

The same product on two different dates is not a duplicate — it is a cost history, and
importing it is the supported way to load one.

## 5. What an import does not do

Changing a cost **never moves an order that has already been counted**. Every order
carries the costs that were in force when it was recognised, frozen in its snapshot;
the cost table is only consulted when an order is calculated for the first time. This
is invariant D1 in `docs/profit-formulas.md`, and the integration checks assert it
across an import.

So a file dated in the past corrects the *record*, not the reports. To make old orders
use a corrected cost, they have to be recalculated deliberately — which is a separate
action, precisely because it rewrites history.

## 6. Preview first

An upload is described before it is applied: how many costs would be created, how many
would change, how many rows say nothing new, and every row that could not be used with
the reason. The preview and the apply run through the same resolution code, because a
plan that is not the thing that runs is not a plan.

The uploaded file is held for fifteen minutes so the apply does not need a second
upload. Files over 1 MB are not held; those are previewed and then uploaded again.
