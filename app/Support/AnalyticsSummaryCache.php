<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AnalyticsSummaryCache
{
    public function remember(string $group, string $key, Closure $callback): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $callback();
        }

        Cache::add('analytics-summary:version', 1, now()->addYears(5));
        $version = Cache::get('analytics-summary:version', 1);
        $cacheKey = 'analytics-summary:'.$version.':'.$group.':'.hash('sha256', $key);

        return Cache::remember($cacheKey, now()->addSeconds(15), $callback);
    }

    public function invalidate(): void
    {
        Cache::add('analytics-summary:version', 1, now()->addYears(5));
        Cache::increment('analytics-summary:version');
    }
}
