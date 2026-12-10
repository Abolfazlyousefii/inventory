# RET-001 — Customer purchase return selection

Implemented on `main`, 2026-12-10. No database migration or production financial-data change.

## Runtime changes

- `public/js/customer-purchase-return.js`: explicit item checkboxes, page-only select-all with indeterminate state, independent row settings, Persian/Arabic integer input, quantity stepper, persistent selections across AJAX filters/pages, customer reset and stale-response guards.
- `public/css/customer-purchase-return.css`: compact RTL selected-row styling, responsive controls, dark mode and reduced-motion support.
- `resources/views/vouchers/return-from-sale/partials/customer-purchases-dialog.blade.php`: page selection toolbar, clear-selection action, live counts and automatic asset versioning.
- `resources/views/vouchers/return-from-sale/create.blade.php`: dispatch customer change to clear the purchase selection immediately.

Existing catalogue, preview, allocation, reference invoices, historical prices, inventory workflow and authorization endpoints remain unchanged. Damaged goods remain restricted to the returns warehouse; central destinations retain their existing approval process. Preview sends selected valid rows only. Backend revalidates capacity and the allocation version at save time.

## Validation evidence

- RED: new browser test failed on missing `[data-pick]` before implementation.
- `tests/Client/customer-purchase-return-multiselect.cjs`: 18 grouped scenarios pass across 1366px and 390px, including selection, page state, independent settings, Persian quantities, invalid values, payload exclusion, search races, network retry, customer reset, layout and dark mode. No browser page errors.
- `tests/Client/customer-purchase-return-dialog.cjs`: existing hidden-modal integration passes on mobile and desktop.
- `tests/Feature/CustomerPurchaseReturnTest.php`: 13 tests, 69 assertions pass, including allocation to multiple invoices, historical refunds, stale-version protection, access, duplicate and invalid rows.
- Related feature suite (`SalesReturn|CustomerPurchaseReturn`): **263 pass, 3 fail, 1076 assertions**.

The same three failures were reproduced with all four runtime files restored to their pre-change HEAD contents (39 pass, 3 fail). They are existing failures, not introduced by RET-001:

1. `SalesReturnDirectWorkflowTest`: health check after a requeued return switches back to return-only.
2. `SalesReturnFirstPatchTest`: obsolete source-string assertion for draft cancel actions.
3. `SalesReturnSourceRouteRegressionTest`: hard-coded expected shared-view call count (3 versus existing 4).

These are not changed in this UI task. The broader suite is **not fully green**.

## Other local files

The previously untracked correspondence maintenance utilities are retained with CLI-only guards and syntax checked. They are not executed as part of deployment. Rehearsal session files are excluded from Git; screenshots and temporary diagnostic files are not committed.

## Release

Deploy with a clean fast-forward of `main`; clear compiled Blade views. No migration, financial document mutation, inventory adjustment or maintenance utility execution is needed. Verify rendered create form and the asset HTTP responses read-only. User authorized publication in the direct task request.
