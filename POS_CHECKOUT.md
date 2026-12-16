# UBMS point of sale

## Rollout

Run `php artisan migrate` in the target environment. The migration adds sale approver, encrypted discount credential, and item VAT-exemption fields. Keep the deployed `APP_KEY` and continue to protect it as an application secret. Run the regular asset build during deployment. The POS script uses the existing static asset pipeline.

Configure `POS_STATUTORY_ELIGIBLE_SKUS` with the comma-separated catalog SKUs confirmed to qualify for the 20% Senior Citizen or PWD discount and VAT exemption. The default list is empty. Review eligibility and supporting documents at the counter. Mixed carts continue to charge VAT on regular items. This checkout implements the 20% program for configured items. The separate basic-necessities program, other exemptions, and promotion comparison require their own rules and workflow. [BIR joint memorandum circular](https://bir-cdn.bir.gov.ph/local/pdf/RMC%20No.%2071-2022%20Annex%20A.pdf) · [BIR Revenue Regulations 5-2017](https://bir-cdn.bir.gov.ph/BIR/pdf/RR%20No.%205-2017.pdf)

Set `POS_CASHIER_DISCOUNT_PERCENTS` to comma-separated, approved whole-sale percentages. When unset, cashiers have no ordinary discount presets. Admins can apply a fixed or percentage discount to the sale or individual items. After changing either environment setting, rebuild the Laravel configuration cache if the deployment uses one.

## Checkout and reversals

F2 selects the search box, Enter adds an exact SKU or barcode match when available, F4 focuses payment, and Escape closes a dialog or opens the clear-cart confirmation. A held cart is limited to one per cashier per browser tab. Resume it in that tab. Tender and statutory ID values are entered again. Checkout rechecks locked Store stock and submitted prices.

A split payment records separate cash and e-wallet rows. The payment provider processes any external return. The Admin action records a full POS refund or void after the corresponding provider action, restores stock, and preserves a reason in the activity log. Service orders and partial refunds use their separate business workflows. Sales and finance totals exclude reversed transactions, and the Refunds list shows refundable sales on the date the reversal was recorded. Refresh the analytics snapshot with `php artisan analytics:generate` to include recorded full POS refunds in the refund-rate analysis.

## Files changed

- Controllers and routing. `app/Http/Controllers/Sales/SaleController.php`, `app/Http/Controllers/Finance/RefundController.php`, `routes/web.php`.
- Models, calculations, and schema. `app/Models/Sale.php`, `app/Models/SaleItem.php`, `app/Services/VatCalculator.php`, `config/pos.php`, `database/migrations/2026_12_16_000001_add_pos_discount_details.php`.
- Views and assets. `resources/views/sales/{create,index,show}.blade.php`, `resources/views/finance/refunds/index.blade.php`, `public/css/ubms.css`, `public/js/pos.js`.
- Analytics and tests. `app/Services/Analytics/{PredictionReader,RefundAnalysisService}.php`, `resources/views/components/analytics/module.blade.php`, `tests/Feature/PointOfSaleCheckoutTest.php`, `tests/Feature/FinanceModuleTest.php`.
