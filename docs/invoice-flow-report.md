# تحلیل مسیر فاکتورها در انبار

Financial report `/finance/reports/invoice-flow`; same `page.finance.accounts`
and `finance.reports.view` access as the existing financial reports. Index,
detail and XLSX endpoints are GET-only, private/no-store. No permission grants,
stock operations, invoice edits or new production migrations are involved.

## Cohort and evidence

Daily, Jalali calendar month or custom dates (maximum 366 days), based on the
earliest **documented pending_collection transition** across operational
`sales_havaleh_histories` and `hall_queue_transitions` for invoice sources only.
First-entry aggregation is performed before range filtering. Re-entry does not
create another invoice. Outcomes include subsequent events up to the snapshot
time, even beyond the selected entry interval. The date represents the first
recorded entry, not an inferred creation/receipt/shipping timestamp.

An operational status history entry takes precedence over its matching Hall
observer entry (same old/new statuses, within two seconds). Hall omits internal
warehouse substates, so these are compatible. Missing financial steps or a
latest event inconsistent with current status produce `unknown`; current status
alone never establishes a direct route. Records without entry evidence are
excluded from dated cohorts; their global count is explicitly independent of
filters and not included in percentages. History capture failures cannot be
repaired by this report.

The main referral KPI counts all invoices with documented post-entry collection
referrals, including later cancellation/unknown routes. A separate exclusive
distribution uses: unknown, cancelled, reapproval, open warehouse, direct.
Groups reconcile to total; the referral KPI overlaps groups and is not added to
their sum. Repeat collection edits while still awaiting reapproval remain in
item history, but do not create a new referral round. Observer duplicates are
also deduplicated. A new transition back into reapproval is a new round.

Actor and reason filters must match the SAME referral event. They select invoices,
then retain their full histories. Primary denominator is the filtered cohort;
reason percentages use referral rounds or referred unique invoices (the latter
may overlap across reasons). Seller ownership uses `Invoice::effectiveSellerSql`.

## Collection revisions

Revisions are used by several editors. Item/reason data is attached only when
it can match an operational `collection_items_updated` event by actor and time
(two seconds). Missing/ambiguous matches are not attributed to warehouse.
Reason notes belong to an entire revision, not individual lines. Detail shows
all recorded status events and matched collection revisions; no receipt images,
attachments or unrestricted invoice links are embedded.

History analysis preserves all changes. The secondary net view sums documented
quantity deltas per invoice/product/variant snapshot; restored quantities cancel.
It is explicitly **not** a reconstructed full entry-vs-exit snapshot. New-row net
increases are included with increases. Missing external edits and missing revision
data cannot be recovered; do not describe the net view as complete financial
reconciliation. Currency is integer rials throughout; no price conversion.

## Interface and performance

Scoped RTL CSS/JS, Persian numbers, progressive tabs, donut and daily stacks,
reason and seller drilldowns, product load-more, paginated/searchable invoice
list, lazy detail dialog with abort/retry and safe text rendering. XLSX applies
the same filters and selected chart subset; user strings are explicitly text
cells (formula-safe). Printing uses chart overview with original cohort filters;
it is not a print of the current list subset. Local assets only.

The report uses bounded 250-invoice batches with grouped history/revision reads;
requests over 20,000 cohort invoices fail with an explicit narrowing message.
Each build runs in one transaction for consistent reads on the deployment's
repeatable-read database. No long-lived cache hides workflow changes.

## Validation and release

`php vendor/bin/phpunit tests/Feature/InvoiceFlowReportTest.php tests/Feature/FinanceReportsDirectoryTest.php`

Browser fixture uses real Blade + service-generated SQLite test data:
`php vendor/bin/phpunit tests/browser/InvoiceFlowFixtureTest.php` then
`node tests/browser/invoice-flow.cjs` with `PLAYWRIGHT_MODULE` configured.
Checks include drilldowns, retry/abort, XSS-safe text, export selection, paging,
periods, mobile overflow and print. Production checks must remain read-only.

Deploy application/assets together, rebuild route/view caches as appropriate;
no database backfill, schema migration or permission reseed. Rollback by reverting
this release's code only. Saved business data is unaffected.
