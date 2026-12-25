# Profit Formulas

**This document is the single source of truth for every economic calculation in the
plugin.** Code must follow this document; when a formula changes, this document is
updated in the same commit and the calculation version is raised.

- Calculation version: **1**
- Status: authoritative
- Last reviewed: 2026-08-11

---

## 1. Money representation

### 1.1 Storage

All monetary values are stored and computed as **signed integers in minor units** of
their currency.

```
EUR 10.25  -> 1025   (exponent 2)
JPY 1025   -> 1025   (exponent 0)
BHD 10.250 -> 10250  (exponent 3)
```

The exponent comes from an internal ISO 4217 table. Currencies absent from the table
fall back to exponent 2. `wc_get_price_decimals()` is a **display** setting and is
never used to decide storage precision, because a store may display 0 decimals while
transacting in cents.

A `Money` value object carries `(int $minor, string $currency)`. Operations between
two `Money` instances of different currencies throw; conversion is explicit.

### 1.2 Rounding

- Rounding mode: **half-up, away from zero** (`round(x, 0, HALF_UP)` semantics, so
  `-0.5 -> -1`, `+0.5 -> +1`).
- Rounding happens **once**, at the moment a ledger event is created, never during
  intermediate arithmetic.
- Intermediate percentage and exchange-rate arithmetic is performed on a scaled
  integer basis with 6 additional decimal digits of headroom, then rounded once.
- No floating-point type is used for any value that reaches the ledger.

### 1.3 Allocation invariant

When an order-level amount `T` (in minor units) is distributed over `n` items with
weights `w_1..w_n`, the plugin uses the **largest remainder method**:

1. `raw_i = T * w_i / Σw`
2. `base_i = floor(raw_i)` (toward zero for negative `T`)
3. distribute the remaining `T - Σ base_i` units one at a time to the items with the
   largest fractional remainder, ties broken by ascending `order_item_id`.

**Invariant A1:** `Σ allocated_i == T` exactly, for every allocation, always.

If `Σw == 0` (for example allocating by revenue on a fully discounted order), the
weight set falls back, in order, to: quantity, then equal split.

### 1.4 Currency conversion

Every ledger event stores both the original amount and the base-currency amount:

```
base_amount_minor = round_half_up(
    amount_minor * exchange_rate * 10^(exp_base - exp_original)
)
```

`exchange_rate` is captured **at event creation time** and stored on the event. It is
never recomputed retroactively. The reporting currency is always the WooCommerce base
currency (`get_woocommerce_currency()`).

**Invariant A2:** re-running a calculation on unchanged inputs, including the stored
exchange rate, yields byte-identical results.

---

## 2. Tax treatment

A single global setting, `oxyprofit_tax_mode`, with two values:

| Mode | Meaning |
|---|---|
| `net` (default) | All revenue and cost figures exclude tax. |
| `gross` | All revenue and cost figures include tax. |

The mode is global and applies to every report; mixed net/gross reporting is not
supported by design. The active mode is displayed on every dashboard and export.

Revenue components in `net` mode are taken from WooCommerce excluding tax
(`get_subtotal()`, `get_total()` minus `get_total_tax()`, `get_shipping_total()`).
Costs entered by the merchant (COGS, packaging, shipping cost, …) are assumed to be
expressed in the **same mode as the setting**; the settings screen states this
explicitly. Changing `oxyprofit_tax_mode` does not rewrite history: it raises an admin
notice offering an explicit, audited recalculation.

---

## 3. Ledger model

Every economic fact is one immutable ledger event with a **signed** base amount.

| Event type | Sign | Description |
|---|:--:|---|
| `SALE` | + | Item revenue at list price (`line_subtotal`) |
| `DISCOUNT` | − | Coupon and price reductions (`line_subtotal - line_total`) |
| `SHIPPING_REVENUE` | + | Shipping charged to the customer |
| `COGS` | − | Product cost of goods sold |
| `PACKAGING` | − | Packaging cost |
| `FULFILLMENT` | − | Pick/pack/handling cost |
| `SHIPPING_COST` | − | Actual carrier cost |
| `GATEWAY_FEE` | − | Payment processor fee |
| `MARKETPLACE_FEE` | − | Marketplace commission |
| `AFFILIATE_FEE` | − | Affiliate commission |
| `ADVERTISING_COST` | − | Attributed or allocated ad spend |
| `REFUND` | − | Revenue returned to the customer |
| `COGS_RECOVERY` | + | COGS written back when goods return to stock |
| `RETURN_COST` | − | Return shipping / restocking cost |
| `REPLACEMENT_COST` | − | Cost of a replacement attributed to the original sale |
| `CHARGEBACK` | − | Chargeback amount and fee |
| `OTHER_COST` | − | Any other variable cost |
| `MANUAL_ADJUSTMENT` | ± | Explicit administrative correction |

**Invariant B1 — the master invariant:**

```
contribution_profit(scope) = Σ base_amount_minor of all ledger events in scope
```

Every number the plugin displays must be derivable by summing ledger events. A
dashboard figure that cannot be decomposed into ledger events is a bug.

**Invariant B2:** ledger rows are never updated or deleted in normal operation. A
correction is a new compensating event carrying `reverses_id`. Administrative
deletion exists only in the data-integrity tools and is always audited.

**Invariant B3 — idempotency:** every event carries a deterministic `event_key`,
unique in the table. Re-firing the same WooCommerce hook produces the same key and
is rejected by the unique index rather than duplicated.

```
event_key = sha1( event_type | order_id | order_item_id | source_type
                  | source_reference | calculation_version )
```

`source_reference` disambiguates repeatable facts (for example a refund id, or the
sequence number of a manual adjustment).

---

## 4. Order profit

### 4.1 Revenue

```
product_revenue_gross = Σ_items line_subtotal
discount_total        = Σ_items (line_subtotal − line_total) + order_level_discounts
product_revenue_net   = product_revenue_gross − discount_total   ( = Σ_items line_total )
shipping_revenue      = order shipping total
refund_total          = Σ refunds (revenue actually returned, always ≥ 0)

net_revenue = product_revenue_net + shipping_revenue − refund_total
```

### 4.2 Variable costs

```
variable_cost = product_cogs
              + packaging_cost
              + fulfillment_cost
              + shipping_cost
              + gateway_fee
              + marketplace_fee
              + affiliate_fee
              + advertising_cost
              + chargeback_cost
              + return_cost
              + replacement_cost
              + other_variable_cost
              − cogs_recovery
```

### 4.3 Profit

```
contribution_profit = net_revenue − variable_cost

allocated_profit    = contribution_profit − allocated_fixed_cost      (optional)

margin_percent      = contribution_profit / net_revenue × 100
```

`margin_percent` is **undefined** (rendered `—`, stored `NULL`) when
`net_revenue == 0`. It is never reported as `0%` and never as `∞`. When
`net_revenue < 0` (refunds exceeding revenue) the margin is also stored `NULL` and the
order is flagged `NEGATIVE_REVENUE`, because a ratio against a negative denominator is
not interpretable as a margin.

`margin_percent` is stored as an integer in **basis points** (`4410` = 44.10%) to keep
the whole schema free of floating point.

### 4.4 Item profit

Order-level costs are pushed down to items with the allocation rules of §1.3:

| Cost | Default allocation weight |
|---|---|
| Gateway fee | item net revenue |
| Marketplace fee | item net revenue |
| Affiliate fee | item net revenue |
| Shipping cost | item weight, falling back to quantity |
| Advertising cost | item net revenue |
| Order-level manual costs | item net revenue |

Weights are filterable (`oxyprofit_cost_allocation_weights`). Shipping revenue is allocated
with the same weight as shipping cost.

**Invariant C1:** `Σ item_contribution_profit == order_contribution_profit` exactly, and
`Σ item_net_revenue == order_net_revenue` with it.

Note what the second half means in practice: **shipping revenue is allocated to the
lines**, so an item's net revenue already carries its share of it. Reconciling the lines
against the order minus shipping would subtract it twice. The integrity check made
exactly that mistake on its first run, and the store said so.

---

## 5. Cost resolution

### 5.1 Resolution order

For a given `(product_id, variation_id, date)` the cost engine resolves the unit cost
by taking the **first** source that returns a value:

1. `oxyprofit_product_cost` filter (third-party override)
2. plugin cost history row valid at `date` (`effective_from <= date < effective_to`)
3. WooCommerce native COGS value, if the installed WooCommerce version provides it
4. variation cost, then parent product cost
5. category default cost rule
6. global default cost rule
7. `null` → the order is flagged `MISSING_COST`, no COGS event is written, and the
   order appears in the *incomplete data* report

A missing cost is **never** silently treated as zero, because zero cost inflates
profit. Orders with `MISSING_COST` are excluded from margin averages and counted
separately.

### 5.2 Cost date

`oxyprofit_cost_date_basis` selects which date is used to look up the historical cost:

- `order_created` (default)
- `order_paid`
- `order_completed`

### 5.3 Percentage + fixed fees

A fee rule is `(percentage_bp, fixed_minor, base)` where `base` is one of:

| Base | Meaning |
|---|---|
| `product_revenue_net` | goods after discounts — what the items actually earned |
| `product_revenue_gross` | goods at list price, before discounts — used by affiliate schemes that pay on the catalogue price |
| `order_total` | goods after discounts **plus shipping revenue**, without tax when the reports are net |
| `amount_paid` | what the customer paid, tax included — the usual base for a payment gateway, which takes its share of the VAT as well |

Processors disagree about this and the difference is systematic, not a rounding
error, so the base is declared per rule and never assumed.

```
fee = round_half_up(base_amount * percentage_bp / 10000) + fixed_minor
```

Example — 1.5% + €0.25 on an order base of €59.90:

```
round_half_up(5990 * 150 / 10000) = round_half_up(89.85) = 90
fee = 90 + 25 = 115   ( = €1.15 )
```

The fixed part is written in the store's currency. On an order in another one it is
converted with the same rate as the unit costs, before it is added.

Two orders never get a fee, whatever the conditions say: a `gateway` rule does not apply
when nothing was paid, and a `shipping` rule does not apply when the order has no
shipping method.

### 5.4 Rule matching

Rules are evaluated by descending `priority`, then by descending specificity
(number of conditions actually set), then by ascending `id`. Within one fee type the
best non-stackable rule wins, **plus** every matching rule marked `stackable`.

Not stacking by default is the safer error: a store that writes two overlapping
gateway rules is charged once, not twice. Stacking has to be asked for.

The id is the final tie-break so that the outcome never depends on the order rows
came back from the database in — the same store and the same order always produce the
same fee.

Conditions available: `gateway`, `shipping_method`, `country`, `category_id`,
`product_id`, `variation_id`, `coupon`, `customer_role`, `order_total_min/max`
(inclusive), `quantity_min/max` (inclusive). A condition left unset restricts
nothing. String conditions are compared ignoring case.

### 5.5 Manual order costs

A figure typed onto a single order — a real carrier invoice, a one-off expense —
**replaces** the rule's estimate for that kind of cost rather than adding to it.
Someone who entered the actual number knows better than a rule that guessed. Costs of
other types are unaffected, and the manual entry carries a note, because a number
nobody can explain six months later is worse than no number.

---

## 6. Historical accuracy

**Invariant D1 — the snapshot rule:**

> Changing a product's current cost never changes the profit of an order that was
> already snapshotted.

When an order first reaches an economically relevant status (`oxyprofit_relevant_statuses`,
default `processing` and `completed`), the engine writes a **snapshot**: the resolved
unit costs, fee rules and rates in force at that moment, stored on the order profit
row. All later recalculations of that order reuse the snapshot.

The only ways to alter a snapshot are:

- the *Apply today's rules* action of the fees screen, which reprices the orders from a
  date on with the fee rules in force now; it asks before running and is audited. It
  does not touch unit costs, which follow their own dates;
- a compensating `MANUAL_ADJUSTMENT` event.

**Required regression scenario (release gate):**

```
Product cost = 10 ; Order A created ; product cost changed to 15 ; Order B created
=> Order A COGS = 10   and   Order B COGS = 15    — always
```

### 6.1 Status transitions and double counting

A sale is recognised **once**, on the first transition into any relevant status.
Moving `pending → processing → completed` must not produce two `SALE` events; the
`event_key` of §3/B3 makes this structural rather than a matter of hook ordering.

A transition **out** of the relevant set (for example `completed → cancelled`) writes
compensating events reversing the recognised ones; it never deletes the originals.

---

## 7. Refunds

A WooCommerce refund is a set of ledger events, not a subtraction from a total.

For each refund:

```
REFUND            = − refunded amount (items + shipping, split per line)
COGS_RECOVERY     = + refunded_quantity × snapshotted unit cost   [conditional]
RETURN_COST       = − return shipping / restocking, if entered
```

### 7.1 COGS recovery

Recovery depends on the recorded condition of the returned goods:

| Condition | COGS recovered |
|---|---|
| `restocked` | yes, in full |
| `lost` | no |
| `damaged` | no |
| `unknown` (default) | configurable, default **no** |

Default is "not recovered" because assuming recovery overstates profit. WooCommerce's
own restock action, when used, sets the condition to `restocked` automatically.

### 7.1b Reversals

A refunded fee is recorded as an event of **the same type with the opposite sign**,
marked as a reversal, not as a generic adjustment. A gateway fee of €2.90 with €1.45
returned produces two `GATEWAY_FEE` events, −290 and +145, and the payment-fee column
reads €1.45 — which is what the payment actually cost.

Booking the return as a `MANUAL_ADJUSTMENT` would leave the same profit but a wrong
breakdown: the fee column would claim €2.90 with an unexplained credit sitting
somewhere else. The waterfall has to be right line by line, not just at the bottom.

### 7.2 Fees on refunds

`oxyprofit_refund_fee_policy` decides what happens to the gateway fee:

| Policy | Behaviour |
|---|---|
| `retained` (default) | the whole original fee stays a cost |
| `percentage_returned` | the percentage part is refunded pro-rata, the fixed part is retained |
| `fully_returned` | the whole fee is refunded pro-rata |

Packaging, fulfillment and outbound shipping costs are **never** recovered on a
refund: they were already incurred.

**Invariant E1:** a refund can never increase contribution profit, unless an explicit
compensating event (`COGS_RECOVERY`, `MANUAL_ADJUSTMENT`) accounts for the increase.
This is asserted as a property test.

### 7.3 Required scenario (release gate)

```
2 units sold at 50.00, unit COGS 20.00, shipping revenue 5.00, shipping cost 7.00,
gateway 1.5% + 0.25 on order total, 1 unit refunded and restocked
```

is enumerated with its expected event list and expected profit in
`docs/test-plan.md` §4 and implemented as a fixture.

---

## 8. Replacements

A free replacement order is not a €0 profitable order. The plugin stores an explicit
relation:

```
replacement_order_id  ->  original_order_id
```

The replacement's costs (COGS, shipping, packaging) are written as
`REPLACEMENT_COST` events **carrying the original order's `order_id`**, so they land
on the original sale's profit, while remaining traceable to the replacement order via
`source_reference`.

```
Original sale contribution profit   +45.00
Replacement COGS                    −45.00
Replacement shipping                 −7.00
------------------------------------------
Final profit for the original sale   −7.00
```

The replacement order itself reports a contribution profit of 0 and is marked
`REPLACEMENT`, so it is excluded from order-count averages.

**How that zero is arrived at matters.** A replacement books its revenue events, which
for a free replacement are zero, and **no cost events at all**: its costs are booked
once, against the original sale. Booking them in both places would count them twice;
booking them only on the replacement would leave a free order that appears to have
cost nothing, which is precisely the illusion this section exists to prevent.

The amount attributed to the original is the replacement's own cost total — goods,
packaging, fulfillment and any order-level cost such as the carriage — carried as a
`REPLACEMENT_COST` event on the original order with `source_reference`
`replacement:<order id>`, so the bill can always be traced to the shipment that caused
it. Several replacements of one sale are several events, never a merged total.

---

## 9. Price simulator

Not in this plugin. The simulator is part of OxyProfit Pro, and so are its formulas.
The number is kept so that the sections after it do not move: the code refers to them.

---

## 10. Aggregates

Daily aggregates are keyed on the **site-local date** of the event, derived once at
event creation and stored alongside the UTC timestamp, so that a timezone change does
not silently reshuffle history.

Category attribution is a genuine many-to-many relation: a product in three categories
would triple-count revenue. The plugin therefore attributes each item to **one
primary category** (`oxyprofit_primary_category` filter; default: the product's lowest-id
category), and states this on the category report. A separate opt-in "all categories"
view exists and is explicitly labelled as non-additive.

**Invariant F1:** `Σ daily aggregates over a period == Σ ledger events over the same
period`, verified by the *Verify ledger* integrity tool and asserted for every day on
the test store by the integration checks.

### 10.1 Two sources, dated differently

The daily totals and the product figures answer different questions and are dated
accordingly. This is a deliberate choice with a visible consequence, so it is stated
here rather than left to be discovered.

| Aggregate | Built from | Dated by |
|---|---|---|
| `daily_totals` | the ledger | **the event** — a June refund lands in June |
| `product_profit_daily`, `category_profit_daily` | the materialised line rows | **the sale** — a June refund moves March's product figures |

The daily totals come from the ledger because that is the only way F1 can hold and
the only way a closed month stays closed. The product figures come from the line rows
because a line's share of the order-level costs — the gateway fee, the carriage — is
worked out when the order is calculated and is not something the ledger carries; the
alternative would be a product view that ignores every cost except the goods, which
is what the plugins this one is meant to improve on already do.

**The consequence:** over a period containing refunds of earlier orders, the product
figures will not add up to the daily totals. Both are correct answers to their own
question. Reports must not present one as a decomposition of the other.

---

## 11. Undefined and refused results

The engine never invents a number. These situations produce an explicit state, not a
fallback value:

| Situation | Result |
|---|---|
| No cost found for a product | `MISSING_COST`, no COGS event, excluded from averages |
| `net_revenue == 0` | margin `NULL` |
| `net_revenue < 0` | margin `NULL`, flag `NEGATIVE_REVENUE` |
| Missing exchange rate for a foreign-currency order | `MISSING_RATE`, order excluded from base-currency totals and listed in the integrity report |

---

## 12. Calculation versioning

Every `oxyprofit_order_profit` row and every ledger event stores `calculation_version`.

- Version 1: this document.
- A change that alters the numeric result of an existing scenario requires a new
  version, a migration note, and the ability to identify which rows were produced by
  which version.
- Bug fixes that make results match this document are corrections, not new versions,
  and are recorded in `CHANGELOG.md` with the affected scenario.

---

## 13. What this plugin is not

The output is a profitability analysis, not accounting. It does not compute income
tax, does not produce statutory reports, and does not replace an accountant or an ERP.
No documentation or UI string may claim otherwise.

---

## 14. Customers and cohorts

### 14.1 Who a customer is

WooCommerce files every guest order under customer id 0. Grouping on that would
produce one enormous customer whose lifetime profit is the sum of every guest in the
shop — a number that looks like an answer and means nothing.

So a customer is identified by a **key**:

| Buyer | Key |
|---|---|
| Registered | `u:<user id>` |
| Guest with a billing address | `g:<HMAC-SHA256 of the lowercased address, keyed with a site salt>` |
| Guest with no address | `g:order-<order id>` |
| Erased on request | `x:<hash of the previous key>` |

The address itself is never stored by this plugin. The hash answers the only question
the reports ask — *are these two orders the same person* — and answers nothing else.
The salt is generated once per site and never rotated: rotating it would silently turn
every returning guest into a new one, and the history would not break loudly, it would
just stop being true.

A guest order with no address at all is its own customer. Merging those orders would
invent a repeat buyer who never existed; keeping them apart only understates loyalty,
which is the safer error.

### 14.2 What a customer's figures are

The per-customer row is the **sum of that customer's orders**, and it is rebuilt from
them rather than incremented:

```
orders            = COUNT(orders)
first_order_date  = MIN(order_date_local)
last_order_date   = MAX(order_date_local)
lifetime_revenue  = Σ net_revenue
lifetime_cost     = Σ (product + packaging + fulfillment + shipping + gateway
                        + marketplace + affiliate + advertising + other − cogs_recovery)
lifetime_profit   = Σ contribution_profit
cohort_month      = first_order_date, truncated to the month
```

**Invariant G1:** the sum of `lifetime_profit` over every customer equals the sum of
`contribution_profit` over every order. Every order belongs to exactly one customer,
so the two tables must agree; the integration checks assert it on a real store.

Rebuilding rather than incrementing is deliberate. An incremented total that has
drifted is worse than no total, because nothing announces it.

### 14.3 Acquisition cost

`acquisition_cost` is the **advertising cost recorded on the customer's first order**,
and nothing more. It is not a share of a monthly ad budget, not a modelled CAC, and not
an attribution of spend across channels — the plugin has no way to know those, and
inventing them would make every derived figure a guess.

Where no advertising cost was recorded, it is zero, and the screens say so.

### 14.4 Who reads these figures

Nobody, in this plugin. The table is written, checked and anonymised here on every
installation; the screens that read it — new against returning, cohorts — are in
OxyProfit Pro. It is kept regardless because a history cannot be started in arrears.
