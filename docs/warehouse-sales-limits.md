# سهمیه و حدود فروش کالا

## Setting a rule

Open `/warehouse/sales-limits` in the warehouse menu. Select any number of main
categories, subcategories, products or variants within one level. The saved scope
is the union of eligible physical items at save time, including category
descendants. Review and save the rule again to include newly introduced SKUs.
The ten-thousand-item limit applies to the expanded selection.

Products and variants open in a multi-select dialog. Browse a product to see
its variants and central stock, or switch to searching all variants. On a
phone, use «تغییر کالا» to return to the product list. Selections persist across
products, searches and filters. Select all applies to the filtered results
across pages, limited to the current product when browsing by product.
Use selection review to find or remove individual choices. Confirm to update
the form, or cancel to discard edits in the dialog. Changing the scope level
resets the selection. Categories remain selectable directly in the form.

Set a per-document, per-seller, per-customer or company-wide limit. For the last
three scopes choose daily reset or one cumulative allowance for an inclusive
Jalali date range. Both dates are required for a cumulative allowance. The day
uses the application time zone (Asia/Tehran). The 4, 7, 15 and 30 day shortcuts
include the selected start date and default to today if it is blank.

Preview uses current inventory. The optional simulator subtracts the previous
usage entered by the operator. Saving writes an inactive rule with a historical
snapshot. To start enforcement, review and confirm activation from the saved
rules tab. Future rules start on the selected day. Expired and archived rules
are inactive. Stop an active rule before editing it. Restoring an archived
rule leaves it disabled. Pre-existing rules require review and a new save.

## Enforcement

The two internal preinvoice submission paths check active rules inside the same
transaction as the official reservation. They lock the rules before changing
items, release the order's own temporary hold, read current stock and prior
usage with locking reads, and reject any violated limit. A failed submission
rolls back all changes including released holds and the submission date.
Draft saves and pre-existing documents are unaffected. Every applicable rule
must pass, including the minimum order quantity.

The percentage is fixed while its quantity ceiling tracks free central stock.
For example, 10% of 2,000 permits a total of 200. If 60 have already been
committed during the period, 140 remain. A stock decrease can bring the
remaining allowance to zero. A count limit uses the configured count and
physical stock is still checked separately. Hybrid mode takes the smaller of
the count and the percentage ceiling. Percentages use integer basis points and
round down. Independent limits are calculated for each SKU. A shared limit
combines stock, period usage and requested quantities across all selected SKUs.
Stored snapshots remain unchanged for audit and the detail view requests live
limits separately.

The source is `warehouse_stocks.quantity`, which already reflects reservations.
Only physical, sellable items from the central warehouse are included when
saving. An automatic bundle uses component capacity and is excluded. Products
with variants use variant stock, excluding aggregate parent rows.

Orders with valid unreleased official commitments and their non-cancelled
invoices count once using the original submission date. After conversion the
actual invoice items and effective seller/customer are authoritative. For older
records use the last official reservation date, then the invoice or order
creation date. In-period commitments before activation also count. Temporary
drafts, expired or released commitments, cancelled invoices, external orders
and showroom lines do not count. A resubmission excludes itself. No sales
return credit is applied to usage.

## Weekly customer quota for all variants

The weekly rule starts at its configured activation time, which can be the
following Saturday. It does not retroactively revoke a submitted order.
For each covered central variant, the ordinary allowance is 30% of that
week's fixed basis per customer. When exceptions are enabled, the sales
manager can authorize cumulative usage up to 50% of the basis. Both
percentages round down. Above 50%, the sales manager must forward the
request for final approval by the assigned executive. Even with both
approvals, the order cannot exceed the currently sellable stock.
Approval to increase quota is separate from the manager's sales-terms review.

When only 1–4 units of the variant are sellable immediately before this
order, all remaining units can be sold without a weekly quota approval.
Reconstruct that quantity by including this order's own valid holds once.
Other orders' holds stay excluded. Do not subtract the requested quantity
before deciding the exemption. At 5 units or more the weekly limits apply
again, including earlier commitments in the same week. Nothing may exceed
physical availability. Independent rules, such as a separate daily limit,
remain in effect. Recheck at submission and on quantity increases.

An unexpired referral to the seller retains its original hold. When proposing
revised quantities, exclude that order's own prior usage from the weekly
total during preview, manager review, and final resubmission.

## Access and integrity

The existing `page.warehouse.sales_limits` permission covers all configuration
endpoints, including activation. Administrator bypass is unchanged. No new
grants are required. Mutations check session CSRF. Creates use a unique request
UUID and actor lock. Updates, activation, deactivation and archiving check the
rule version under lock and reject stale edits. Every change records a revision
and activity log in the same transaction.

## Verification and release

Run the following from the project directory with the test database configured.

```sh
php tests/run.php --configuration phpunit.xml tests/Feature/WarehouseSalesLimitsTest.php tests/Feature/SalesLimitUsageTest.php tests/Feature/SalesLimitGuardTest.php
php tests/run.php --configuration phpunit.xml tests/browser/WarehouseSalesLimitFixtureTest.php
node tests/browser/warehouse-sales-limits.cjs
```

The browser checks use Playwright, local assets and isolated HTTP fixtures.
On installations that have the original rules tables, deploy only the additive
migration `2026_12_20_223000_enable_warehouse_sales_limits.php`. It adds two
nullable timestamps. It never activates an existing rule or backfills orders.
Verify the route and preview in read-only mode on the live site. Preserve
saved rules and revisions during rollback.
