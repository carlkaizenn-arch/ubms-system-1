<?php

namespace Tests\Feature\Services\Database;

use App\Services\Database\DatabaseConnectionInspector;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseConnectionInspectorTest extends TestCase
{
    public function test_inspector_uses_url_resolved_config_and_never_exposes_passwords(): void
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

        try {
            $info = app(DatabaseConnectionInspector::class)->inspect();

            $this->assertSame('sqlite', $info['Driver']);
            $this->assertSame(':memory:', $info['Host']);
            $this->assertSame('sec***', $info['Username']);
            $this->assertSame('Local', $info['Provider guess']);
            $this->assertSame('0', $info['Number of tables']);
            $this->assertStringContainsString('ms/query average', $info['Latency']);
            $this->assertStringNotContainsString('secretuser', implode(' ', $info));
            $this->assertStringNotContainsString('db-secret-value', implode(' ', $info));
        } finally {
            config(['database.default' => $originalDefault]);
            DB::purge('diagnostics');
        }
    }
}
