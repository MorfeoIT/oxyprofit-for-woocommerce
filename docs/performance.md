# Performance

Design target: a store with **100,000+ orders**, on ordinary shared or VPS hosting,
with no dashboard query scanning the orders table.

## 1. Budget

These are pass/fail gates, not aspirations. A release candidate that misses one is
blocked until the architecture is fixed.

| Metric | Budget |
|---|---|
| Dashboard first paint, 100k orders, 90-day range | < 1.5 s server time |
| Dashboard queries per page load | ≤ 12 |
| Rows read per KPI | ≤ number of days in the range |
| Product report, 100k orders, paginated | < 1.0 s |
| Order screen profit panel | ≤ 3 queries |
| Incremental daily aggregation, one day | < 2 s |
| Full rebuild, 100k orders | completes in batches, no request over 20 s |
| Peak memory, any batch | < 128 MB |
| Orders table full scans | **0** |

## 2. How the budget is met

- The dashboard reads `oxyprofit_daily_totals`: one row per day, so a year of history is
  365 rows regardless of order volume.
- Product and category screens read their own aggregates, always bounded by
  a date range and paginated.
- The ledger is read only when drilling into a single order or explaining a figure.
- Aggregation is incremental: an event marks its `date_local` dirty and a scheduled
  job recomputes only dirty days. Full rebuilds are explicit and batched.
- Every analytical query has a supporting index; see `database-schema.md`.
- `SELECT *` is not used in analytical paths; each query lists its columns.
- N+1 patterns are avoided by loading orders and items in batches through the CRUD
  API.
- Admin CSS and JS load only on the plugin's screens.

## 3. Method

`scripts/benchmark.php` generates a synthetic store spread over 365 days, rebuilds
every aggregate from scratch, then times the queries a dashboard actually issues. Run
it with WP-CLI on the test site:

```bash
wp eval-file scripts/benchmark.php 100000
```

**What it measures, and what it does not.** The rows go straight into this plugin's
own tables rather than being created as WooCommerce orders. Aggregation and the
dashboard read those tables, so the figures below are the real cost of the work they
do. The **collector** — reading an order through the WooCommerce CRUD API — is *not*
measured here: a hundred thousand real orders would take hours to create on a shared
test store, and the collector's cost is per-order at save time, not per-page at read
time.

Synthetic rows use order ids from 900,000,000 up and are deleted afterwards, so a
benchmark cannot collide with or leave behind real data.

## 4. Results

Measured 11/08/2026 on the test site: WordPress 7.0.3, WooCommerce 11.0.0,
PHP 8.3.31, MariaDB 11.4, HPOS enabled. Schema version 2.

| Orders | Ledger events | Full rebuild, 365 days | Throughput | Dashboard, 5 queries | Rows read per KPI |
|---:|---:|---:|---:|---:|---:|
| 1,000 | 3,000 | 1.4 s | 718 orders/s | 1.5 ms | 365 |
| 10,000 | 30,000 | 7.4 s | 1,346 orders/s | 2.2 ms | 365 |
| 100,000 | 300,000 | 33.4 s | 2,994 orders/s | 3.3 ms | 365 |

Individual dashboard queries at 100,000 orders:

| Query | Time |
|---|---:|
| KPI totals, 90-day range | 0.3 ms |
| Daily profit chart | 0.2 ms |
| Top products by profit | 1.2 ms |
| Loss-making products | 1.2 ms |
| Category breakdown | 0.4 ms |

### What the numbers say

**The dashboard does not care how big the store is.** Five queries take 1.5 ms at a
thousand orders and 3.3 ms at a hundred thousand — the difference is the product and
category aggregates growing, not the order count. The KPI queries read 365 rows at
every size, because that is how many days a year has. This is the whole point of the
aggregate tables, and it is now measured rather than asserted.

**Throughput improves with size**, from 718 to 2,994 orders per second, because the
per-day overhead is fixed and busier days amortise it. A full rebuild of a
hundred-thousand-order store takes half a minute — and a full rebuild is the rare
case. The ordinary case is one order changing, which marks one day and recomputes
that day alone.

**Against the budget** in §1: the 100k dashboard target was under 1.5 s and it is
3.3 ms; the "rows per KPI ≤ days in range" target holds exactly; full rebuild
"completes in batches with no request over 20 s" holds because the work is done 25
days at a time by a scheduled action, not in one request.

Peak memory reads 122 MB, but that is almost entirely WP-CLI and WordPress
themselves: the same figure appears at 1,000 orders and at 100,000, so the plugin's
own contribution is not visible at this resolution. It has not been isolated, and no
claim is made about it.

### Not yet measured

- The collector, per order, through the CRUD API.
- A dataset with a realistic spread of refunds, replacements and currencies; these
  rows are plain sales.
- `EXPLAIN` plans and query counts per admin screen — there is only one screen so far.

Claims about performance in the README, the readme.txt or the UI stay limited to
what this table supports.
