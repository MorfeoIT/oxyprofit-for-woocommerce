# Security

The plugin handles a store's cost structure and margins. That is commercially
sensitive data: a leak is not a privacy incident only, it is a competitive one. The
threat model therefore includes logged-in low-privilege users, not just outsiders.

## 1. Threat model

| Actor | Concern |
|---|---|
| Unauthenticated visitor | must reach nothing at all |
| Customer / subscriber | must not see any cost, margin or profit figure |
| Shop manager | sees only what its assigned capabilities allow; costs are separable from profit |
| Compromised admin session | audit log records who changed what; CSRF protection on every write |
| Malicious CSV | import is an attack surface: parsing, formulas, and memory |
| Third-party plugin | filters must not become an injection path |

## 2. Capabilities

Custom capabilities, never a bare role check:

```
oxyprofit_view_profit          oxyprofit_view_costs         oxyprofit_use_simulator
oxyprofit_view_cogs            oxyprofit_edit_costs         oxyprofit_manage_settings
oxyprofit_edit_cogs            oxyprofit_view_ad_cost       oxyprofit_export_data
oxyprofit_view_company_profit
```

Rules:

- every admin screen, AJAX handler, admin-post handler and REST route checks a
  capability, with no exception;
- `manage_woocommerce` alone is never sufficient for profit data;
- capabilities are granted to `administrator` on activation, and to `shop_manager`
  only for the viewing subset, configurable afterwards;
- capability checks happen in the controller, before any query runs, so an
  unauthorised request never touches the database.

## 3. Request integrity

- Every state-changing admin request carries a nonce, verified with
  `check_admin_referer()` / `check_ajax_referer()`.
- REST routes declare a real `permission_callback`. `__return_true` is banned; the
  integration checks walk the registered route list **on a live site** and assert that no
  route of this plugin uses it or leaves the callback empty. The bare namespace index is
  WordPress's own route and lists routes rather than data.
- Reading profit needs `oxyprofit_view_profit`; reading the plugin's own health needs
  `oxyprofit_manage_settings`. **Cost fields are removed from a response when the caller
  may not see costs** — absent, not zeroed. See `docs/rest-api.md`.
- There are no write routes. Recalculation, imports and repairs are admin actions with
  their own capabilities and their own nonces, so the REST surface has nothing to forge.
- Authentication is WordPress's own — cookies with `X-WP-Nonce`, or an application
  password. This plugin adds no API key and no authentication of its own.

## 4. Data handling

- Input: sanitize on the way in, validate against an explicit schema, reject rather
  than coerce. Money fields accept a documented numeric format and are converted to
  minor units by one function.
- SQL: every query is built with `$wpdb->prepare()`. Table names come from a constant
  built on `$wpdb->prefix`, never from input. `ORDER BY` and `LIMIT` values come from
  allow-lists, not from the request.
- Output: escape at the point of output (`esc_html`, `esc_attr`, `esc_url`,
  `wp_kses_post`). No echoed variable without an escaping function.
- Never trust `$_GET`, `$_POST`, REST bodies, CSV contents, or a remote API response.

## 5. CSV

Import (see `docs/cost-import.md` for the format itself):

- importing costs requires `oxyprofit_edit_cogs`, and the upload carries a nonce;
- the extension is checked; the MIME type the browser declares is not trusted and not
  used, and the contents are parsed as CSV whatever the file claims to be;
- a size ceiling (5 MB) and a row ceiling (5,000) apply. A larger file is **refused
  with a message asking for it to be split** — there is no batch importer yet, and
  saying "it went through" while dropping rows would be worse than refusing;
- the header row must match a known column set exactly; unknown columns are rejected,
  not ignored, because a column silently dropped is a column the merchant believes was
  applied;
- encoding is normalised to UTF-8 and a BOM is stripped, so a file exported from Excel
  on a Windows machine does not arrive as broken bytes;
- amounts are validated against a strict pattern before conversion, stricter than the
  one a single typed field gets: an amount that could mean two different numbers is
  refused rather than guessed at;
- product identification is by id or SKU, resolved through WooCommerce, never by a raw
  SQL lookup;
- nothing is written until a preview has been offered, and the preview and the apply
  run through the same resolution code.

Export:

- any cell whose value begins with `=`, `+`, `-`, `@`, a tab or a carriage return is
  prefixed with a single quote, mitigating spreadsheet formula injection; leading
  whitespace does not protect a formula, so it is skipped before the check;
- every field is quoted and internal quotes doubled (RFC 4180), and the file carries a
  BOM so Excel on Windows does not mangle accented product names;
- the download name is rebuilt from `[A-Za-z0-9_-]`, so it can carry neither a path nor
  a response header;
- exports require `oxyprofit_export_data`; the report name comes from an allow-list and
  the date range is validated, both before any query runs;
- **a user who may export but may not see costs does not receive cost columns**: they
  are dropped from the header and from every row. `oxyprofit_export_data` is permission
  to take the figures out of the site, not permission to see more of them;
- row ceilings bound the file (5,000 orders, 100 products), and a per-user ceiling of
  30 exports per five minutes bounds the rate. The ceiling is filterable through
  `oxyprofit_export_rate_limit`;
- **a report added by an add-on goes through the same gates**, in the same order, and its
  cost columns are dropped the same way: it names them, the exporter removes them.

Files are assembled in memory rather than streamed. With the row ceilings above the
largest file is a few hundred kilobytes, which is smaller than a single order edit
screen; streaming becomes worth its complexity only when the ceilings are raised, and
that has not been worth it so far.

## 6. Logging and privacy

- Logs use the WooCommerce logger with a dedicated source per channel
  (`oxyprofit-calculation`, `oxyprofit-import`, `oxyprofit-integration`, `oxyprofit-error`).
- Passwords, tokens, secrets and API keys are never logged.
- Customer personal data is not logged, and none is stored by this plugin. Customer
  profitability keys on the user id for registered buyers, and on an **HMAC-SHA256 of
  the lowercased billing address** for guests. The address itself is never written to
  the plugin's tables.
- The key for that HMAC is generated once per site and stored in
  `oxyprofit_customer_salt`. It is deliberately **not** one of WordPress's own salts:
  those can be rotated, and a rotated key would silently turn every returning guest
  into a new customer. Being site-owned also means two shops cannot discover a shared
  customer by comparing hashes.
- A guest order with no billing address becomes its own customer rather than joining a
  pool of anonymous ones, so the reports never invent a repeat buyer.
- No order, customer or financial data leaves the site. There is no telemetry, no
  phone-home, and no external calculation service. Any future integration is opt-in,
  documented, individually disableable, and limited to the fields it needs.
- The WordPress personal data **eraser** is implemented for the customer profitability
  table. What it erases is the **link to a person**, not the money: the customer key on
  every order of that person is replaced with an anonymous one, and the roll-up is
  rebuilt under the new key. Deleting the figures instead would break the invariant
  that the customer table totals the same as the order table — quietly, one customer at
  a time — and a shop's earnings are its own financial records. The eraser reports this
  as *retained*, which is what it is.

## 7. Release gate

Manually verified before every release candidate:

- [ ] a subscriber account reaches no profit data, in the admin, in AJAX, or in REST
- [ ] a shop manager sees only its granted subset
- [ ] every plugin REST route rejects an unauthenticated request
- [ ] a write request with a missing or stale nonce is refused
- [ ] injection probes on every filter, sort and search parameter
- [ ] no unescaped output on any admin screen
- [ ] a CSV export containing `=cmd()` opens inert in a spreadsheet
- [ ] a CSV import of a renamed executable is refused

Findings are recorded here with the release they were fixed in.

## 8. Reporting

Security issues are handled privately before disclosure. The contact address is in
`README.md`.
