<?php

namespace App\Jobs;

use App\Services\Analytics\AnalyticsGenerator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GenerateAnalytics implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public int $timeout = 600;

    public function handle(AnalyticsGenerator $generator): void
    {
        $generator->generate();
    }
}
