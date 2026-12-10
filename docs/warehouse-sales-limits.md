# سهمیه و حدود فروش کالا

## Current release: configure and preview

Warehouse sidebar → `/warehouse/sales-limits`. Real canonical central inventory,
server-side draft rules, immutable revision snapshots, editable settings and
recoverable archive. **No enforcement hook exists in preinvoice, reservation,
invoice or stock mutation services.** Every API payload explicitly reports
`enforced: false`; activation fields are prohibited. Dates and per-document /
seller-day / customer-day / company-day scope are configuration metadata only.
Daily consumption, overlapping-rule resolution and the live hall integration
belong to a later approved release.

Rules target a main category (including descendants), subcategory, product or
variant. Caps use count, percentage (two decimal places), or the smaller of both.
They are capped by stock and rounded down with integer arithmetic. Allocation
is independent per variant or one shared cap across the selected range. A shared
row limit means the amount that row could request from the common pool; do not
sum those row limits. Minimum exceeding a positive-stock cap blocks saving.

`warehouse_stocks.quantity` is already available stock after reservation;
cached product/variant stock and reserved projections are not subtracted again.
Only the unique active central warehouse is included. Variant stock rows replace
parent aggregates, missing stock is zero, inactive or non-sellable variants are
excluded. Automatic bundles are excluded because they have computed component
capacity rather than independent physical stock. The page never calls stock
helpers that reclaim expired holds or create a missing warehouse.

Preview and save each read current inventory; save recomputes its own basis and
never trusts a browser snapshot. Each saved version retains that basis and its
capture time. Later inventory changes do not rewrite historical snapshots.
Opening an existing draft recomputes a current preview; saving it records a new
basis and revision. Up to 10,000 variants are supported per scope, with an explicit
validation error above that threshold. Preview display and catalog are paged;
totals always include the entire selected scope.

## Guided interface

The warehouse workflow has three sequential steps: choose scope, configure
quota, then review and save. No scope is selected automatically and no inventory
preview request or item list is loaded on entry. The final review validates the
server-calculated result before exposing Save. Back navigation preserves entered
values; editing starts with the existing scope preselected. Validity dates and
order simulation are optional collapsed sections. The management tab has been
removed from this operational page for a later dedicated management view.

Scope selection uses a single searchable combobox for categories, products and
variants. Product/variant results load through the existing paginated lookup API;
category results filter locally. The selected ID is cleared immediately when the
search text or category filter changes, preventing submission of an old choice.
Keyboard arrows, Enter, Escape, clear selection, loading, empty and error states
are supported. Pagination retains the original query after choosing a result.

Product and variant lookup can be narrowed by a main category, one of its
subcategories, and positive available stock in the active central warehouse.
This stock filter changes search results only, not saved quota scope. It uses
canonical variant rows and excludes parent aggregates and other warehouses.
The optional validity fields open the existing Jalali calendar with a compact
page-scoped style; selecting or clearing a date invalidates the current preview.
Server-side date validation remains authoritative.

## Access and integrity

All eight named `warehouse.sales-limits.*` routes are owned by the independent
`page.warehouse.sales_limits` permission. Administrator bypass is unchanged.
This permission does not confer preinvoice, price or inventory-write access.
Deployment adds this page only for the existing scoped reservation warehouse
staff, preserving all other grants. Future assignments use the existing page
access controls.

Unsafe routes explicitly check session CSRF even though historical global CSRF
exceptions exist. Creates use a unique request UUID and actor lock for retry
idempotency. Edits and archive/restore require the current version and lock the
rule; stale clients receive 409. Rule, immutable revision and activity log are
written in one transaction. No hard-delete endpoint is exposed.

## Verification and release

`php vendor/bin/phpunit tests/Feature/WarehouseSalesLimitsTest.php`
checks stock authority, category descendants, rounding, scopes, Persian decimal
input, dates, eligibility, no business-table changes, fresh save snapshots,
retry idempotency, version conflicts, archive/restore/history, permission and CSRF.
Canonical inventory authority regressions also pass. Browser checks cover the
rendered production Blade/CSS/JS with service-generated fixture inventory and
mocked HTTP writes, including save/reload/edit, conflict UI, catalog lookup,
simulation, archive/restore and desktop/mobile rendering. Live verification is
read-only and does not create test rules in production.

The broader AuthorizationCatalogRegressionTest has four pre-existing failures
(role form, invoice reassignment, owner bypass, return sidebar active state),
reproduced against pre-release catalog/routes/sidebar. These remain outside this
feature; do not describe the whole historical access suite as passing.

Deploy only migration
`2026_12_10_210000_create_warehouse_sales_limit_rules.php`; do not run unrelated
pending migrations or broad permission reseeders. Back up relevant ACL pivots
before additive grants. Rollback application code without dropping the additive
tables; saved draft/revision data must be retained for later recovery.
