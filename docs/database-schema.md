# Database Schema

Schema version: **1** (option `oxyprofit_db_version`)
Table prefix: `{$wpdb->prefix}oxyprofit_`
Engine: InnoDB, `utf8mb4_unicode_ci`

All monetary columns are `BIGINT` **minor units** (see `profit-formulas.md` §1).
No monetary value is ever stored as `FLOAT`, `DOUBLE` or `DECIMAL`.

---

## 1. Design rules

1. WooCommerce order data is read through the CRUD API only. These tables never join
   against `wp_posts` or `wp_postmeta` to find orders — HPOS makes that assumption
   invalid.
2. `wp_postmeta` and order meta are not used as an analytical store. Order meta holds
   only per-order values that belong to the order itself (the profit summary shown in
   the order screen), and it is a cache of the tables below, not the source.
3. Every table has a primary key, an explicit index plan, and appears in the migration
   manager.
4. Timestamps are stored UTC as `DATETIME`. Every table that is aggregated by day also
   stores a site-local `DATE` computed once at write time.
5. No foreign keys: WordPress installs vary in engine support and a broken FK on a
   large store is worse than an orphan row. Referential integrity is enforced in the
   service layer and checked by the *Verify ledger* tool.

---

## 2. `oxyprofit_profit_ledger`

The immutable event log. Everything else is derived from it.

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED AUTO_INCREMENT | PK |
| `event_key` | CHAR(40) NOT NULL | sha1 idempotency key, **UNIQUE** |
| `event_type` | VARCHAR(32) NOT NULL | see formulas §3 |
| `order_id` | BIGINT UNSIGNED NULL | economic owner of the event |
| `order_item_id` | BIGINT UNSIGNED NULL | |
| `product_id` | BIGINT UNSIGNED NULL | parent product |
| `variation_id` | BIGINT UNSIGNED NULL | 0 when not a variation |
| `customer_id` | BIGINT UNSIGNED NULL | 0 for guests |
| `channel` | VARCHAR(64) NULL | |
| `campaign` | VARCHAR(64) NULL | |
| `country` | CHAR(2) NULL | billing or shipping, per setting |
| `currency` | CHAR(3) NOT NULL | original currency |
| `amount_minor` | BIGINT NOT NULL | signed, original currency |
| `exchange_rate` | DECIMAL(24,12) NOT NULL DEFAULT 1 | captured at write time |
| `base_currency` | CHAR(3) NOT NULL | |
| `base_amount_minor` | BIGINT NOT NULL | signed, reporting currency |
| `tax_amount_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `tax_included` | TINYINT(1) NOT NULL DEFAULT 0 | |
| `quantity` | DECIMAL(14,4) NOT NULL DEFAULT 0 | |
| `unit_amount_minor` | BIGINT NULL | |
| `event_at` | DATETIME NOT NULL | UTC |
| `event_date_local` | DATE NOT NULL | site timezone, for daily aggregation |
| `source_type` | VARCHAR(32) NOT NULL | `order`, `refund`, `rule`, `manual`, `import`, `replacement` |
| `source_reference` | VARCHAR(191) NULL | refund id, rule id, job id … |
| `reverses_id` | BIGINT UNSIGNED NULL | set on compensating events **and on the replacement that follows one**: it names the row the correction chain started from, so the three rows read as one fact and can be summed as one |
| `calculation_version` | SMALLINT UNSIGNED NOT NULL | |
| `created_at` | DATETIME NOT NULL | |
| `created_by` | BIGINT UNSIGNED NOT NULL DEFAULT 0 | user id, 0 = system |
| `metadata` | LONGTEXT NULL | JSON, non-authoritative |

Indexes

```
PRIMARY KEY (id)
UNIQUE KEY uniq_event_key (event_key)
KEY idx_order (order_id, event_type)
KEY idx_product_date (product_id, event_date_local)
KEY idx_date_type (event_date_local, event_type)
KEY idx_customer (customer_id, event_date_local)
KEY idx_reverses (reverses_id)
```

`category_id` is deliberately **not** a ledger column: a product belongs to many
categories, so storing one on the event would either lose information or multiply
revenue. Category attribution happens in the aggregation layer
(`profit-formulas.md` §10).

---

## 3. `oxyprofit_order_profit`

One materialised row per order, plus the cost snapshot.

| Column | Type | Notes |
|---|---|---|
| `order_id` | BIGINT UNSIGNED | PK |
| `status` | VARCHAR(20) NOT NULL | order status at last calculation |
| `currency` | CHAR(3) NOT NULL | |
| `base_currency` | CHAR(3) NOT NULL | |
| `gross_revenue_minor` | BIGINT NOT NULL DEFAULT 0 | before discounts |
| `discount_total_minor` | BIGINT NOT NULL DEFAULT 0 | positive magnitude |
| `refund_total_minor` | BIGINT NOT NULL DEFAULT 0 | positive magnitude |
| `net_revenue_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `product_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `packaging_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `fulfillment_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `shipping_revenue_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `shipping_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `gateway_fee_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `marketplace_fee_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `affiliate_fee_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `advertising_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `other_variable_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `cogs_recovery_minor` | BIGINT NOT NULL DEFAULT 0 | positive magnitude |
| `contribution_profit_minor` | BIGINT NOT NULL DEFAULT 0 | signed |
| `allocated_fixed_cost_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `allocated_profit_minor` | BIGINT NOT NULL DEFAULT 0 | signed |
| `margin_bp` | INT NULL | basis points, NULL when undefined |
| `flags` | VARCHAR(191) NOT NULL DEFAULT '' | csv: `MISSING_COST`, `NEGATIVE_REVENUE`, `REPLACEMENT`, `MISSING_RATE` |
| `snapshot` | LONGTEXT NULL | JSON: resolved costs, matched rules, rates |
| `snapshot_at` | DATETIME NULL | when the snapshot was frozen |
| `calculation_version` | SMALLINT UNSIGNED NOT NULL | |
| `order_date_local` | DATE NOT NULL | |
| `customer_id` | BIGINT UNSIGNED NOT NULL DEFAULT 0 | |
| `country` | CHAR(2) NULL | |
| `payment_method` | VARCHAR(64) NULL | |
| `shipping_method` | VARCHAR(64) NULL | |
| `replacement_of_order_id` | BIGINT UNSIGNED NULL | |
| `calculated_at` | DATETIME NOT NULL | |

```
PRIMARY KEY (order_id)
KEY idx_date (order_date_local)
KEY idx_customer (customer_id)
KEY idx_country_date (country, order_date_local)
KEY idx_payment_date (payment_method, order_date_local)
KEY idx_flags (flags(32))
KEY idx_replacement (replacement_of_order_id)
```

The `snapshot` column is what makes invariant D1 hold: it stores the resolved unit
costs and, under `fee_rules`, the rules in force when the order was first counted, so a
recalculation reproduces the original figures. A row written before 0.2.1 has no
`fee_rules` and is priced with the rules in force the next time it is calculated, which
are then kept.

---

## 4. `oxyprofit_order_item_profit`

| Column | Type |
|---|---|
| `order_item_id` | BIGINT UNSIGNED, PK |
| `order_id` | BIGINT UNSIGNED |
| `product_id` | BIGINT UNSIGNED |
| `variation_id` | BIGINT UNSIGNED |
| `primary_category_id` | BIGINT UNSIGNED NULL |
| `quantity` | DECIMAL(14,4) |
| `refunded_quantity` | DECIMAL(14,4) |
| `gross_revenue_minor` … `other_variable_cost_minor` | BIGINT, same breakdown as §3 |
| `unit_cost_minor` | BIGINT NULL — snapshotted |
| `contribution_profit_minor` | BIGINT |
| `margin_bp` | INT NULL |
| `flags` | VARCHAR(191) |
| `order_date_local` | DATE |

```
PRIMARY KEY (order_item_id)
KEY idx_order (order_id)
KEY idx_product_date (product_id, order_date_local)
KEY idx_variation_date (variation_id, order_date_local)
KEY idx_category_date (primary_category_id, order_date_local)
```

---

## 5. `oxyprofit_cost_history`

Versioned product and variation costs. Non-overlapping intervals per key.

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED AI | PK |
| `product_id` | BIGINT UNSIGNED NOT NULL | |
| `variation_id` | BIGINT UNSIGNED NOT NULL DEFAULT 0 | |
| `cost_type` | VARCHAR(20) NOT NULL | `cogs`, `packaging`, `fulfillment`, `other` |
| `currency` | CHAR(3) NOT NULL | |
| `cost_minor` | BIGINT NOT NULL | |
| `effective_from` | DATE NOT NULL | |
| `effective_to` | DATE NULL | NULL = current |
| `source` | VARCHAR(32) NOT NULL | `manual`, `csv`, `woo_native`, `api`, `rule` |
| `created_at` | DATETIME NOT NULL | |
| `created_by` | BIGINT UNSIGNED NOT NULL DEFAULT 0 | |

```
PRIMARY KEY (id)
UNIQUE KEY uniq_interval (product_id, variation_id, cost_type, effective_from)
KEY idx_lookup (product_id, variation_id, cost_type, effective_from, effective_to)
```

Writing a new cost closes the open interval (`effective_to = new effective_from`)
inside a transaction. Overlaps are rejected, not merged.

---

## 6. `oxyprofit_cost_rules`

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED AI | PK |
| `rule_type` | VARCHAR(24) NOT NULL | `gateway`, `marketplace`, `affiliate`, `shipping`, `packaging`, `fulfillment`, `other` |
| `label` | VARCHAR(191) NOT NULL | |
| `percentage_bp` | INT NOT NULL DEFAULT 0 | basis points |
| `fixed_minor` | BIGINT NOT NULL DEFAULT 0 | |
| `currency` | CHAR(3) NOT NULL | |
| `fee_base` | VARCHAR(32) NOT NULL | `amount_paid`, `order_total`, `product_revenue_net`, `product_revenue_gross` |
| `conditions` | LONGTEXT NOT NULL | JSON, see formulas §5.4 |
| `priority` | INT NOT NULL DEFAULT 10 | |
| `stackable` | TINYINT(1) NOT NULL DEFAULT 0 | |
| `enabled` | TINYINT(1) NOT NULL DEFAULT 1 | |
| `created_at` / `updated_at` | DATETIME | |

```
PRIMARY KEY (id)
KEY idx_active (enabled, rule_type, priority)
```

---

## 7. Aggregate tables

### 7.1 `oxyprofit_product_profit_daily`

```
date_local DATE, product_id BIGINT UNSIGNED, variation_id BIGINT UNSIGNED
PRIMARY KEY (date_local, product_id, variation_id)
KEY idx_product (product_id, date_local)
```

Measures: `orders`, `units`, `refunded_units`, `gross_revenue_minor`,
`discount_minor`, `refund_minor`, `net_revenue_minor`, `cogs_minor`,
`other_cost_minor`, `contribution_profit_minor`, `updated_at`.

### 7.2 `oxyprofit_category_profit_daily`

```
PRIMARY KEY (date_local, category_id)
```

Same measures. Attribution is single-primary-category (formulas §10).

### 7.3 `oxyprofit_daily_totals`

Store-wide daily roll-up, the table the dashboard reads first.

```
PRIMARY KEY (date_local)
```

Measures: full cost breakdown of §3 plus `orders`, `units`, `customers_new`,
`customers_returning`.

### 7.4 `oxyprofit_customer_profit`

```
PRIMARY KEY (customer_key)
KEY idx_profit (lifetime_profit_minor)
KEY idx_cohort (cohort_month)
KEY idx_customer_id (customer_id)
```

Measures: `orders`, `first_order_date`, `last_order_date`, `cohort_month`,
`lifetime_revenue_minor`, `lifetime_cost_minor`, `lifetime_profit_minor`,
`refund_minor`, `acquisition_cost_minor`, `updated_at`.

Keyed on `customer_key`, not on `customer_id`: WooCommerce files every guest order
under customer 0, so a table keyed on the user id would merge every guest in the shop
into one row. `oxyprofit_order_profit` carries the same key, indexed with the order
date. Guest orders are grouped by a **keyed hash** of the billing email, never by the
address itself; the personal-data eraser replaces the key with an anonymous one and
leaves the figures, which are financial records. See formulas §14.

The table is rebuilt from `oxyprofit_order_profit` rather than incremented, and
invariant G1 requires the two to total the same.

---

## 8. `oxyprofit_jobs`

Resumable background work (import, rebuild, recalculation, CSV).

| Column | Type |
|---|---|
| `id` | BIGINT UNSIGNED AI, PK |
| `job_type` | VARCHAR(32) |
| `status` | VARCHAR(16) — `queued`, `running`, `paused`, `failed`, `done`, `cancelled` |
| `cursor_position` | VARCHAR(191) NULL — named this way because `CURSOR` is a MySQL reserved word |
| `processed` / `failed_count` / `total` | BIGINT UNSIGNED |
| `args` | LONGTEXT (JSON) |
| `last_error` | TEXT NULL |
| `started_at` / `updated_at` / `finished_at` | DATETIME NULL |
| `created_by` | BIGINT UNSIGNED |

```
KEY idx_status (status, job_type)
```

---

## 9. `oxyprofit_audit_log`

Every manual change to economically relevant data.

| Column | Type |
|---|---|
| `id` | BIGINT UNSIGNED AI, PK |
| `object_type` | VARCHAR(32) — `product_cost`, `cost_rule`, `order_cost`, `adjustment`, `setting`, `recalculation` |
| `object_id` | VARCHAR(64) |
| `action` | VARCHAR(24) — `create`, `update`, `delete`, `run` |
| `old_value` / `new_value` | LONGTEXT NULL (JSON) |
| `reason` | TEXT NULL |
| `user_id` | BIGINT UNSIGNED |
| `created_at` | DATETIME |

```
KEY idx_object (object_type, object_id)
KEY idx_date (created_at)
```

---

## 10. Settings

Settings live in a single autoloaded option, `oxyprofit_settings`, not in a table.

Deviation from the indicative schema in the specification (§8), justified: settings
are a handful of scalars read on nearly every request and never queried
analytically. The options API gives caching and multisite semantics for free, and one
autoloaded option is cheaper than a table read. Schema version and migrations still
apply to the option's shape.

---

## 11. Migrations

- `oxyprofit_db_version` (option) holds the installed schema version.
- Migrations are numbered, incremental and idempotent: each checks the current state
  before acting, so an interrupted upgrade can be re-run safely.
- Large migrations (index additions on the ledger) run through Action Scheduler in
  batches, never inside the `admin_init` request that detected the version gap.
- Ordinary upgrades never drop a column or delete rows. A destructive change requires
  a new table plus a copy migration.
- Downgrades are not supported and are refused with a clear message rather than
  attempted.

## 12. Uninstall

Deactivation removes nothing.

Uninstall reads `oxyprofit_settings['delete_data_on_uninstall']`, default **false**. With
the default, `uninstall.php` leaves every table in place and only removes the
capability assignments. Data deletion must be an explicit, deliberate choice.
