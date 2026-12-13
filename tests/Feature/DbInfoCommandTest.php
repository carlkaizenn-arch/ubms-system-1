<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DbInfoCommandTest extends TestCase
{
    public function test_command_reports_resolved_connection_details_without_credentials(): void
    {
        $originalDefault = config('database.default');
        config([
            'database.default' => 'diagnostics',
            'database.connections.diagnostics' => [
                'driver' => 'sqlite',
                'url' => 'sqlite://secretuser:db-secret-value@localhost/:memory:',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('diagnostics');

        $selectOneQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$selectOneQueries): void {
            if (strtoupper(trim($query->sql)) === 'SELECT 1') {
                $selectOneQueries++;
            }
        });

        try {
            $this->artisan('ubms:db-info')
                ->expectsOutputToContain('Driver: sqlite')
                ->expectsOutputToContain('Host: :memory:')
                ->expectsOutputToContain('Username: sec***')
                ->expectsOutputToContain('Provider guess: Local')
                ->expectsOutputToContain('Number of tables:')
                ->expectsOutputToContain('Latency:')
                ->doesntExpectOutputToContain('secretuser')
                ->doesntExpectOutputToContain('db-secret-value')
                ->assertExitCode(0);

            $this->assertSame(20, $selectOneQueries);
        } finally {
            config(['database.default' => $originalDefault]);
            DB::purge('diagnostics');
        }
    }
}
