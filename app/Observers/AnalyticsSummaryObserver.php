<?php

namespace App\Observers;

use App\Support\AnalyticsSummaryCache;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;

class AnalyticsSummaryObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly AnalyticsSummaryCache $cache) {}

    public function saved(Model $model): void
    {
        $this->cache->invalidate();
    }

    public function deleted(Model $model): void
    {
        $this->cache->invalidate();
    }
}
