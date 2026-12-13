<?php

namespace Tests\Unit\Services\Database;

use App\Services\Database\DatabaseConnectionInspector;
use PHPUnit\Framework\TestCase;

class DatabaseConnectionInspectorTest extends TestCase
{
    public function test_provider_guess_recognizes_local_supabase_and_render_hosts(): void
    {
        $inspector = new DatabaseConnectionInspector;

        $this->assertSame([
            'Local',
            'Supabase (ap-south-1 / Mumbai)',
            'Supabase (ap-southeast-1 / Singapore)',
            'Render (External connection) - Singapore',
            'Render (External connection) - Oregon',
            'Render (External connection) - Ohio',
            'Render (External connection) - Frankfurt',
            'Render (External connection) - Virginia',
            'Render (Internal connection, private network)',
            'Unknown',
        ], [
            $inspector->guessProvider('sqlite', ':memory:'),
            $inspector->guessProvider('pgsql', 'aws-0-ap-south-1.pooler.supabase.com'),
            $inspector->guessProvider('pgsql', 'aws-0-ap-southeast-1.pooler.supabase.com'),
            $inspector->guessProvider('pgsql', 'dpg-test-a.singapore-postgres.render.com'),
            $inspector->guessProvider('pgsql', 'dpg-test-a.oregon-postgres.render.com'),
            $inspector->guessProvider('pgsql', 'dpg-test-a.ohio-postgres.render.com'),
            $inspector->guessProvider('pgsql', 'dpg-test-a.frankfurt-postgres.render.com'),
            $inspector->guessProvider('pgsql', 'dpg-test-a.virginia-postgres.render.com'),
            $inspector->guessProvider('pgsql', 'dpg-test-internal'),
            $inspector->guessProvider('pgsql', 'db.example.test'),
        ]);
    }

    public function test_latency_verdict_matches_the_requested_boundaries(): void
    {
        $inspector = new DatabaseConnectionInspector;

        $this->assertSame([
            'excellent (same region / private network)',
            'ok',
            'ok',
            'slow (database is probably in a different region from the app)',
        ], [
            $inspector->latencyVerdict(4.99),
            $inspector->latencyVerdict(5.0),
            $inspector->latencyVerdict(30.0),
            $inspector->latencyVerdict(30.01),
        ]);
    }
}
