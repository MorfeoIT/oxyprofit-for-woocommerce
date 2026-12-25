# Test Plan

Every economic behaviour in `profit-formulas.md` has a test here. A formula without a
test is not considered implemented.

## 1. Levels

| Level | Needs WordPress? | Command |
|---|---|---|
| Unit — Domain, Engine | no | `composer test` |
| Property / invariant | no | part of the unit suite |
| Standards and static analysis | no | `composer lint`, `composer analyse` |
| Integration — schema, repositories, collector, hooks, HPOS | yes | `wp eval-file scripts/verify-integration.php` |
| Benchmark | yes | `wp eval-file scripts/benchmark.php` |

### 1.1 The integration run

`scripts/verify-integration.php` runs through WP-CLI on a WooCommerce **test** store
with the plugin active: euro, prices without tax, HPOS on. It creates its own products
and orders, asserts against them and deletes what it made. Orders and fee rules that
were already there are left saying what they said, and the run checks that too. It still
recalculates every order on the site: never point it at a real shop.

It covers what unit tests cannot reach: that the migrations really create the tables,
that the status hook really fires and writes, that repeated firings really do not
duplicate, that historical costs really survive a price change in the database, and
that orders are read correctly with HPOS on.

An add-on can run its own checks in the same shop: when `OXYPROFIT_VERIFY_EXTRA` holds
the path of a PHP file, it is required half way through, in the same scope.

## 2. Fixtures

Fixtures are deterministic data structures, not database records, for the unit level.
Every scenario below has a fixture file in `tests/Fixtures/Scenarios/` and is asserted
on three things: the **exact list of ledger events**, the **contribution profit**, and
the **margin in basis points** (or `NULL`).

Currency EUR (exponent 2) unless stated. Tax mode `net` unless stated. Amounts shown
in euro; assertions are in minor units.

## 3. Order scenarios

### S01 — Reference fixture (specification §57)

```
revenue 100.00 | COGS 45.00 | shipping cost 7.00 | packaging 1.00 | gateway 2.90
events: SALE +10000, COGS −4500, SHIPPING_COST −700, PACKAGING −100, GATEWAY_FEE −290
expected: profit 44.10   margin 4410 bp
```

### S02 — Quantity greater than one

```
3 × 25.00, unit COGS 9.00
expected: profit 48.00   margin 6400 bp
```

### S03 — Percentage-only fee

```
revenue 80.00 | COGS 30.00 | gateway 2.9% of product revenue
fee = round_half_up(8000 × 290 / 10000) = 232
expected: profit 47.68   margin 5960 bp
```

### S04 — Fixed-only fee

```
revenue 20.00 | COGS 8.00 | gateway 0.35 fixed
expected: profit 11.65   margin 5825 bp
```

### S05 — Percentage + fixed, rounding boundary

```
revenue 59.90 | COGS 20.00 | gateway 3.4% + 0.35 of product revenue
percentage part = round_half_up(5990 × 340 / 10000) = round_half_up(203.66) = 204
fee = 239
expected: profit 37.51   margin 6262 bp
```

### S06 — Coupon discount

```
line subtotal 100.00, coupon −20.00, COGS 45.00
events: SALE +10000, DISCOUNT −2000, COGS −4500
expected: net revenue 80.00   profit 35.00   margin 4375 bp
```

### S07 — 100% coupon

```
line subtotal 50.00, coupon −50.00, COGS 22.00, gateway 0.25 fixed
expected: net revenue 0.00   profit −22.25   margin NULL
```

Asserts that a zero denominator produces `NULL`, never `0%` and never a division error.

### S08 — Shipping revenue above shipping cost

```
revenue 60.00 | shipping revenue 9.90 | shipping cost 6.40 | COGS 25.00
expected: net revenue 69.90   profit 38.50   margin 5508 bp
```

### S09 — Free shipping, shipping loss

```
revenue 30.00 | shipping revenue 0 | shipping cost 7.50 | COGS 12.00
expected: profit 10.50   margin 3500 bp
```

### S10 — Full refund, goods restocked, fee retained

```
original: revenue 100.00, COGS 45.00, shipping cost 5.00, packaging 1.00,
          gateway 1.5% + 0.25 on order total (fee 1.75)
original profit: 47.25
refund: 100.00, condition restocked, refund_fee_policy retained
events added: REFUND −10000, COGS_RECOVERY +4500
expected: profit −7.75   margin NULL   (the 7.75 is the fee, shipping and packaging)
```

### S11 — Partial refund, 1 of 2 units, restocked  *(release gate §74)*

```
2 × 50.00 | unit COGS 20.00 | shipping revenue 5.00 | shipping cost 7.00
gateway 1.5% + 0.25 on order total including shipping (105.00)
  percentage part = round_half_up(10500 × 150 / 10000) = round_half_up(157.5) = 158
  fee = 1.83
original profit: 56.17
refund: 1 unit = 50.00, restocked, fee retained, shipping not refunded
events added: REFUND −5000, COGS_RECOVERY +2000
expected: net revenue 55.00   profit 26.17   margin 4758 bp
```

### S12 — Same refund, goods damaged

```
as S11 but condition damaged → no COGS_RECOVERY
expected: profit 6.17   margin 1122 bp
```

The S11/S12 pair is the proof that the return condition actually drives the result.

### S13 — Shipping-only refund

```
revenue 40.00 | shipping revenue 6.00 | shipping cost 6.00 | COGS 15.00
refund: shipping 6.00
expected: net revenue 40.00   profit 19.00   margin 4750 bp
```

### S14 — Refund with proportional fee return

```
revenue 100.00 | COGS 40.00 | gateway 2.9% (2.90)
refund 50.00, restocked, refund_fee_policy percentage_returned
events added: REFUND −5000, COGS_RECOVERY +2000, GATEWAY_FEE reversal +145
expected: net revenue 50.00   profit 28.55   margin 5710 bp
```

### S15 — Replacement  *(release gate §75)*

```
original: revenue 100.00, COGS 45.00, shipping cost 6.00, packaging 1.00, gateway 3.00
original profit before replacement: 45.00
replacement order at 0.00: COGS 45.00, shipping 7.00, linked to the original
events added on the ORIGINAL order:
  REPLACEMENT_COST −4500, REPLACEMENT_COST −700
expected: original order profit −7.00
          replacement order profit 0.00, flag REPLACEMENT, excluded from averages
```

### S16 — Historical cost  *(release gate §73)*

```
cost 10.00 effective 2026-01-01
order A on 2026-02-10: 1 × 30.00      → COGS 10.00, profit 20.00, margin 6667 bp
cost changed to 15.00 effective 2026-03-01
order B on 2026-03-15: 1 × 30.00      → COGS 15.00, profit 15.00, margin 5000 bp
cost changed again to 21.00
re-materialise order A                 → COGS still 10.00, profit still 20.00
```

The third step is the one that matters: recalculation must read the snapshot, not the
current cost.

### S17 — Variation cost overrides parent

```
parent COGS 12.00, variation COGS 14.50
order: 2 × 35.00 of the variation
expected: COGS 29.00   profit 41.00   margin 5857 bp
```

### S18 — Missing cost

```
product with no cost in any source | revenue 50.00 | gateway 0.30 fixed
expected: no COGS event, profit 49.70, flag MISSING_COST
          order excluded from margin averages and listed in the incomplete-data report
```

Asserts that an absent cost is never coerced to zero silently.

### S19 — Deleted product

```
order item whose product no longer exists, snapshot unit cost 10.00, revenue 25.00
expected: recalculation succeeds from the snapshot, profit 15.00, no fatal, no zero cost
```

### S20 — Negative profit

```
revenue 15.00 | COGS 12.00 | shipping cost 6.90 | gateway 0.35
expected: profit −4.25   margin −2833 bp
```

### S21 — Zero-revenue order

```
free product | revenue 0.00 | COGS 5.00 | shipping cost 4.00
expected: profit −9.00   margin NULL
```

### S22 — Tax modes must not mix

```
item price 122.00 including 22% VAT
mode gross: revenue 122.00, COGS entered gross 61.00 → profit 61.00, margin 5000 bp
mode net:   revenue 100.00, COGS entered net   50.00 → profit 50.00, margin 5000 bp
```

Asserts identical margins and that no code path reads a gross revenue against a net
cost.

### S23 — Multi-currency foundation

```
order currency USD, base currency EUR, exchange_rate 0.92
revenue 120.00 USD → 110.40 EUR | COGS 50.00 USD → 46.00 EUR
expected: base profit 64.40 EUR   margin 5833 bp
then: exchange rate changes to 0.85 → the stored result is unchanged
```

### S24 — Idempotency

```
the same status transition is processed 5 times
expected: the event set and every total are identical to a single run
          the unique index on event_key rejects the duplicates
```

### S25 — Allocation invariant

```
order-level fee 3.33 over three items with net revenue 10.00 / 20.00 / 33.33
raw shares: 52.5817 / 105.1634 / 175.2549 → floors 52 / 105 / 175, remainder 1
largest remainder goes to item 1
expected allocation: 53 / 105 / 175, sum exactly 333
```

### S26 — Chargeback

```
S01 order, then a chargeback of 100.00 plus a 15.00 fee
events added: CHARGEBACK −11500
expected: profit −70.90
```

## 4. Simulator scenarios

In OxyProfit Pro, with the simulator.

## 5. Property and invariant tests

Randomised over generated inputs, with a fixed seed recorded on failure.

| Id | Invariant |
|---|---|
| P1 | `Σ signed ledger events == contribution profit`, for every order |
| P2 | `Σ item profit == order profit`, exactly, for every allocation weight set |
| P3 | every allocation sums to the allocated total (invariant A1) |
| P4 | a refund never increases contribution profit without a compensating event |
| P5 | re-running the engine on the same snapshot is byte-identical |
| P6 | processing hooks N times equals processing them once |
| P7 | changing a current cost never changes a snapshotted order |
| P8 | `Σ daily aggregates == Σ ledger events` over the same period |
| P9 | no monetary value ever passes through a float |

P9 is enforced statically: the domain layer's monetary API accepts and returns `int`,
and PHPStan at max level rejects a float reaching it.

## 6. Integration tests

```
order creation and status transitions (pending → processing → completed)
transition out of a relevant status (completed → cancelled) writes reversals
refund creation through the WooCommerce UI and the CRUD API
partial refund with and without restock
order edit after calculation
variable products and variation selection
HPOS enabled and HPOS disabled, same results
product cost edit does not touch history
CSV import and export round-trip
scheduled aggregation, incremental and full rebuild
job interruption and resume
uninstall with and without delete_data_on_uninstall
upgrade from the previous schema version
```

## 7. Security tests

```
subscriber cannot reach any profit screen or REST route
shop_manager reaches only what its capabilities allow
REST routes without permission_callback do not exist (asserted over the route list)
REST returns 401/403 for unauthenticated and under-privileged requests
admin-post and AJAX handlers reject a missing or stale nonce
every $wpdb call in the codebase uses prepare (asserted by a static scan)
output escaping on every admin template
CSV export neutralises leading = + - @ and tab
CSV import rejects wrong MIME, oversize files, unknown columns, non-numeric money
```

## 8. Benchmarks

Datasets of 1k, 10k and 100k orders generated by `scripts/generate-dataset.php`.
Measured: aggregation time, dashboard query time and count, peak memory, slowest
query. Results and the pass/fail budget are recorded in `docs/performance.md`.

Hard gate: no dashboard KPI may issue a query that scans the orders table.

## 9. Definition of done for a test

A scenario counts as covered when it asserts the event list, the profit **and** the
margin — not just the final number. Asserting only the total hides errors that cancel
out, which is exactly the class of bug this plugin cannot afford.
