# Architecture

## 1. Shape of the system

```
WooCommerce (orders, refunds, products)
        │   CRUD API only — never direct SQL on orders
        ▼
  Event Collectors            idempotent, thin, no economics
        │
        ▼
  Cost Engine  ──────────►  Profit Engine        pure PHP, no WordPress
        │                        │
        ▼                        ▼
  Cost History            Profit Ledger  (immutable, signed events)
                                 │
                                 ▼
                        Aggregation Engine        Action Scheduler, batched
                                 │
              ┌──────────────┬───┴────────┬──────────────┐
              ▼              ▼            ▼              ▼
        daily totals   product daily  category daily  customer
                                 │
                                 ▼
                     Read Models / Reports / REST
                                 │
                    ┌────────────┴────────────┐
                    ▼                         ▼
              Admin UI                  Add-ons, through §8
```

Rule: **economics never lives in a hook.** A WordPress hook may only collect an
event and hand it to a service. Every formula lives in a class that can be
instantiated and tested without loading WordPress.

## 2. Layers

| Layer | Namespace | Knows about WordPress? | Tested by |
|---|---|---|---|
| Domain | `Oxysoft\OxyProfit\Domain` | no | unit tests |
| Engine | `…\Engine` | no | unit tests |
| Persistence | `…\Persistence` | `$wpdb` only | integration tests |
| Integration | `…\Integration` | yes, WooCommerce CRUD | integration tests |
| Admin | `…\Admin` | yes | integration + manual |
| REST | `…\Rest` | yes | integration + security tests |

`Domain` and `Engine` have **zero** WordPress function calls. That is what makes the
Profit Engine testable with plain PHPUnit on a machine without WordPress.

## 3. Key classes

| Class | Responsibility |
|---|---|
| `Domain\Money` | integer minor units + currency, arithmetic, rounding |
| `Domain\Currency` | ISO 4217 exponents |
| `Domain\Allocator` | largest-remainder distribution (invariant A1) |
| `Domain\LedgerEvent` | one immutable economic fact |
| `Domain\EventType` | the closed set of event types and their signs |
| `Domain\OrderSnapshot` | the frozen inputs of one order's calculation |
| `Engine\CostEngine` | resolves unit costs and fee rules for a date |
| `Engine\FeeRule` / `RuleMatcher` | percentage + fixed fees, condition matching |
| `Engine\ProfitEngine` | snapshot → ledger events → order/item profit |
| `Engine\RefundEngine` | refunds, COGS recovery, fee policy |
| `Persistence\LedgerRepository` | append-only writes, idempotent by `event_key` |
| `Persistence\OrderProfitRepository` | materialised order and item rows |
| `Persistence\CostHistoryRepository` | non-overlapping cost intervals |
| `Persistence\Migrator` | schema versions, batched migrations |
| `Integration\OrderCollector` | WooCommerce order hooks → engine input |
| `Integration\RefundCollector` | refund hooks → engine input |
| `Integration\Hpos` | HPOS declaration and order access helpers |
| `Service\AggregationService` | incremental and full aggregate rebuilds |
| `Service\JobRunner` | resumable batch jobs on Action Scheduler |
| `Service\AuditLogger` | who changed what, when, from what to what |

The specification names these `oxyprofit_Profit_Engine`, `oxyprofit_Cost_Engine`, and so on. We
use namespaced classes, which the specification explicitly permits (§52), and keep the
same conceptual boundaries. The mapping is one-to-one.

## 4. Data flow of one order

1. WooCommerce fires a status transition into a relevant status.
2. `OrderCollector` builds a plain input DTO from the CRUD API — no `$wpdb`.
3. `CostEngine` resolves unit costs **for the cost date** and produces an
   `OrderSnapshot`. Fee rules are the ones the order was first counted with, read back
   from its own snapshot; a new order takes the ones in force.
4. The snapshot is persisted first. It is the record of what the engine was told.
5. `ProfitEngine` turns the snapshot into a list of `LedgerEvent`s. Pure function.
6. `LedgerRepository` appends them; duplicates are rejected by the unique
   `event_key`.
7. `OrderProfitRepository` materialises the order and item rows by summing the events.
8. The affected `date_local` is marked dirty; aggregation runs later, batched.

Nothing in this path performs a query that scans the orders table.

## 5. Idempotency

Order status hooks fire more than once in real installations — bulk actions, REST,
plugins re-saving orders, and CLI all reach the same code. Idempotency is therefore
structural, not defensive:

- deterministic `event_key` per (type, order, item, source reference);
- `UNIQUE` index on `event_key`, with `INSERT IGNORE` semantics;
- the materialiser always rebuilds an order's totals from its events rather than
  incrementing them.

A hook that fires ten times produces exactly the same rows as a hook that fires once.

## 6. Immutability and corrections

Ledger rows are append-only. A correction is a new event with `reverses_id` pointing
at the original. This costs storage and buys three things the specification requires:
reproducible history, an audit trail, and the ability to explain any number by
listing the events behind it.

**How a recalculation reaches the ledger.** An event's idempotency key is derived from
what the event *is* — type, order, item, source — and deliberately not from its amount,
so firing the same hook twice writes nothing twice. That is right until an input
changes: a cost corrected months later produces an event with the same key and a
different figure, the insert is ignored as a duplicate, and the order row is rewritten
while the events behind it are not. The two then disagree, quietly.

So the calculator does not append, it **reconciles**
(`LedgerRepository::reconcile()`): it sums what the ledger already holds for the order,
per chain, and compares it with what the calculation now says.

| Situation | What is written |
|---|---|
| The ledger already says it | nothing |
| A fact nobody recorded yet | the event |
| A fact that changed | a compensating event of the opposite amount, then the replacement — both carrying `reverses_id` |
| A fact that stopped being true | the compensating event alone |

Comparison is **per chain, not per row**: a fact corrected once is three rows that add
up to the current figure, and comparing rows would correct the same fact again on every
recalculation. The decision itself is pure and unit-tested
(`Domain\LedgerReconciliation`); the repository only writes what it is told.

This was not found by reasoning about it. The integrity checker's first full run
reported six orders whose profit disagreed with their own events, and this is why.

The only writer that may remove ledger rows is the *Verify ledger* integrity tool,
under `oxyprofit_manage_settings`, always writing to the audit log.

## 7. This plugin and OxyProfit Pro

Two plugins, one engine. This one records and calculates everything, and shows what
was earned: dashboard, orders, products, categories, refunds, costs, the read API. It
is complete on its own and asks no licence of anybody.

**OxyProfit Pro** is a separate plugin that requires this one. It adds screens — the
price simulator, customers and cohorts, comparison by payment method, shipping method
and country — and none of their code is in here. It carries no second copy of the
engine: it attaches through §8, the way any other add-on would, and reads the tables
this plugin writes.

`Support\FeatureGate` answers *does this installation have that*. The default provider,
`FreeLicense`, is a list: no option, no request, nothing to expire. An add-on replaces
it through `oxyprofit_license_provider`, and must keep granting `Feature::free()`.

**No figure is ever behind a licence check.** A shop whose licence lapses keeps every
figure it had, correct and complete, and loses only the Pro screens.

## 8. What an add-on can attach to

`Oxysoft\OxyProfit\EXTENSION_API` is a whole number. It goes up only when something in
this section changes shape, so an add-on checks it and nothing else.

| Hook | Kind | For |
|---|---|---|
| `oxyprofit_init` | action | the plugin has started: register screens and routes here |
| `oxyprofit_report_tabs` | filter | tabs on the reports screen, label by key |
| `oxyprofit_render_report` | action | draw such a tab: `$tab, $period, $currency` |
| `oxyprofit_export_reports` | filter | names of further CSV reports |
| `oxyprofit_export_table` | filter | the table behind one: `header`, `rows`, and `costs`, the columns that are costs |
| `oxyprofit_license_provider` | filter | which features this installation has |

An add-on adds and never replaces: a tab or a report with the name of one of ours is
ignored. The nonce, the capability, the rate limit and the formula escaping of an export
stay here whoever built the table.

It may also use these classes: `Admin\ReportTable`, `Admin\Dashboard::SLUG`,
`Admin\Reports::SLUG`, `Domain\Money`, `Domain\Currency`, `Domain\Period`,
`Domain\FeeBase`, `Domain\CostType`, `Export\CsvWriter`, `Persistence\Tables`,
`Persistence\CatalogueRepository`, `Persistence\CostRuleRepository`,
`Rest\ReportsController::NAMESPACE_V1`, `Support\Capabilities`, `Support\Feature` and
`Support\FeatureGate`.

## 9. Performance strategy

Target: a store with 100,000+ orders, with no dashboard query scanning the orders
table.

- The dashboard reads `oxyprofit_daily_totals` — one row per day, so a year is 365 rows.
- Product and category screens read their daily aggregates, paginated, date-bounded.
- The ledger is only read when the user drills into a specific order or asks for an
  explanation.
- Aggregation is incremental: writing an event marks its `date_local` dirty, and a
  scheduled job recomputes only dirty days.
- Full rebuilds exist, are explicit, batched, resumable, and never triggered
  automatically.
- Admin assets load only on the plugin's own screens.

Budgets and measured results live in `docs/performance.md`.

## 10. Extensibility

Besides the hooks for add-ons in §8:

```
oxyprofit_cost_sources            filter — where unit costs come from, in priority order
oxyprofit_primary_category        filter — category attribution
oxyprofit_relevant_statuses       filter — which statuses recognise a sale
oxyprofit_exchange_rate           filter — the rate frozen on a foreign-currency order
oxyprofit_base_to_order_rate      filter — the same, the other way round
oxyprofit_export_rate_limit       filter — exports per user in five minutes
oxyprofit_order_profit_calculated action — after an order is materialised
oxyprofit_day_aggregated          action — after a day's totals are rebuilt
```

Compatibility with specific gateways, currency plugins, bundle and subscription
plugins lives in `Integration\Compat\*`, one class per third-party plugin. The core
contains no `if ( class_exists( 'SomeOtherPlugin' ) )` branches.

## 11. Explainability

Every displayed number must be traceable:

```
dashboard KPI → daily total → order → order item → ledger events
```

The order screen shows the breakdown; a debug panel, gated behind
`oxyprofit_manage_settings` and a setting, shows the raw events, the resolved costs, the
matched rules, the formula and the calculation version for that order. This is a
support tool as much as a development one.

## 12. Deliberate non-goals

No microservices, no external data warehouse, no mandatory SaaS dependency, no
frontend framework, no AI in the calculation path. The plugin must work entirely
inside a standard WordPress installation, offline.
