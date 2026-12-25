# The read API

Everything the screens show, available to a script. Read-only: recalculation, imports
and repairs are admin actions with their own capabilities and their own nonces, and no
REST route of this plugin writes anything.

Namespace: `oxyprofit/v1`.

## 1. Who may call it

| Route | Capability |
|---|---|
| `/summary`, `/daily`, `/products`, `/orders/<id>` | `oxyprofit_view_profit` |
| `/integrity` | `oxyprofit_manage_settings` |

Every route declares a real `permission_callback`. `__return_true` is banned, and the
integration checks walk the registered route list on a live site to prove no route of
this plugin uses it or leaves the callback empty — a read route with no permission
callback is how a shop's margins end up in a search engine.

**Cost fields are dropped for a caller who may not see costs.** `oxyprofit_view_profit`
answers *how much did I earn*; `oxyprofit_view_costs` / `oxyprofit_view_cogs` answer
*out of what*. A caller with the first and not the second receives revenue, profit and
margin, and no cost breakdown at all — not zeroes, absent fields.

Authentication is WordPress's own: cookies with a nonce for a logged-in browser,
application passwords for a script. This plugin adds no authentication of its own and
no API key.

## 2. Routes

### `GET /oxyprofit/v1/summary`

Store-wide totals for a range.

| Parameter | Meaning |
|---|---|
| `from`, `to` | `YYYY-MM-DD`. Omitted, the last thirty days. A date that is not a real calendar date is a 400, not a silent fallback. |

```json
{
  "from": "2026-07-13", "to": "2026-08-11", "currency": "EUR",
  "totals": { "net_revenue_minor": 481900, "contribution_profit_minor": 118455, "orders": 92, "…": 0 },
  "flagged": 3
}
```

`flagged` is how many orders in the range carry a missing cost or another problem. It
is there so a caller can decide whether to trust the total, the same way the dashboard
does.

### `GET /oxyprofit/v1/daily`

One point per day, gaps included — a quiet day is a zero, not a missing entry.

### `GET /oxyprofit/v1/products`

Products ranked by contribution profit. `limit` is 1–100, default 20.

### `GET /oxyprofit/v1/orders/<id>`

One order's stored result together with the ledger events behind it — the answer to
"why is this number what it is". The frozen snapshot is not returned: it holds the cost
structure of the order, and the events already explain the figure.

An order with no profit row is a **404**, not an empty result. It means the plugin never
calculated it, which is a different thing from a profit of zero.

### `GET /oxyprofit/v1/integrity`

Whether the plugin's own figures still add up. Same report as the Health screen:

```json
{
  "healthy": true, "clean": false, "affected": 0,
  "checks": [ { "name": "orders_against_events", "passed": true, "affected": 0, "sample": [], "severity": "broken", "detail": "…" } ]
}
```

`healthy` is false only when an invariant is broken. `clean` is false when there is
anything at all to say — including caveats such as orders with a missing cost, which are
not inconsistencies: the figures agree with each other, they are simply an upper bound.
Calling that "corrupt" would teach people to ignore the report.

## 3. Amounts

Every amount is an **integer in minor units** and every field carrying one says so in
its name (`…_minor`). No floats cross the wire: `118455` in a `EUR` response is
€1,184.55. Rates are basis points, so `2000` is 20%.

The currency is stated in each response rather than assumed, because a store can change
it and old figures do not follow.
