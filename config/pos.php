<?php

return [
    'statutory_eligible_skus' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('POS_STATUTORY_ELIGIBLE_SKUS', '')),
    ))),
    'cashier_discount_percents' => array_values(array_unique(array_filter(array_map(
        'intval', explode(',', (string) env('POS_CASHIER_DISCOUNT_PERCENTS', '')),
    ), fn (int $percent): bool => $percent > 0 && $percent < 100))),
];
