<?php

namespace App\Services\Analytics;

class RefundAnalysisService
{
    public function generate(ForecastSnapshot $snapshot, ForecastMath $math): void
    {
        // No refund ledger exists. A voided order cannot be classified as a refund.
        $snapshot->add('refunds', 'source_unavailable', null, label: 'Refund transactions are not recorded');
    }
}
