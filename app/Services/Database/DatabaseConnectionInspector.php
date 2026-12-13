<?php

namespace App\Services\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DatabaseConnectionInspector
{
    /**
     * @return array{
     *     Driver: string,
     *     Host: string,
     *     Port: string,
     *     'Database name': string,
     *     Username: string,
     *     'Provider guess': string,
     *     'Server version'?: string,
     *     'Current database'?: string,
     *     'Number of tables': string,
     *     Latency: string
     * }
     */
    public function inspect(): array
    {
        $connectionName = config('database.default');

        if (! is_string($connectionName) || $connectionName === '') {
            throw new RuntimeException('The default database connection is not configured.');
        }

        $connection = DB::connection($connectionName);
        $config = $connection->getConfig();
        $configuredDriver = (string) ($config['driver'] ?? $connection->getDriverName());
        $driver = $configuredDriver === 'mariadb' ? 'mysql' : $configuredDriver;
        $password = is_string($config['password'] ?? null) ? $config['password'] : '';
        $database = (string) ($config['database'] ?? 'N/A');
        $configuredHost = (string) ($config['host'] ?? '');
        $host = $driver === 'sqlite' ? $database : $configuredHost;
        $username = (string) ($config['username'] ?? '');

        $info = [
            'Driver' => $this->redact($driver, $password),
            'Host' => $this->redact($host !== '' ? $host : 'N/A', $password),
            'Port' => $this->redact((string) ($config['port'] ?? 'N/A'), $password),
            'Database name' => $this->redact($database !== '' ? $database : 'N/A', $password),
            'Username' => $username !== ''
                ? $this->redact(substr($username, 0, 3).'***', $password)
                : 'N/A',
            'Provider guess' => $this->guessProvider($driver, $configuredHost),
        ];

        if ($driver === 'pgsql') {
            $info['Server version'] = $this->redact(
                (string) $connection->selectOne('SELECT version() AS version')->version,
                $password,
            );
            $info['Current database'] = $this->redact(
                (string) $connection->selectOne('SELECT current_database() AS database_name')->database_name,
                $password,
            );
        }

        $info['Number of tables'] = (string) $this->tableCount($connection, $driver);
        $info['Latency'] = $this->latency($connection);

        return $info;
    }

    public function guessProvider(string $driver, string $host): string
    {
        $host = strtolower($host);

        if ($driver === 'sqlite' || in_array($host, ['127.0.0.1', 'localhost', '::1', 'sqlite'], true)) {
            return 'Local';
        }

        if (str_contains($host, 'supabase')) {
            preg_match('/(?:^|[.-])([a-z]{2}-[a-z]+-\d)(?:[.-]|$)/', $host, $matches);

            $region = $matches[1] ?? null;
            $regionName = $region === null ? null : $this->supabaseRegionName($region);

            return 'Supabase'.($region === null ? '' : " ({$region}".($regionName === null ? '' : " / {$regionName}").')');
        }

        if (str_contains($host, '.render.com')) {
            foreach ([
                'singapore-postgres' => 'Singapore',
                'oregon-postgres' => 'Oregon',
                'ohio-postgres' => 'Ohio',
                'frankfurt-postgres' => 'Frankfurt',
                'virginia-postgres' => 'Virginia',
            ] as $region => $regionName) {
                if (str_contains($host, $region)) {
                    return "Render (External connection) - {$regionName}";
                }
            }

            return 'Render (External connection)';
        }

        if (str_starts_with($host, 'dpg-') && ! str_contains($host, '.')) {
            return 'Render (Internal connection, private network)';
        }

        return 'Unknown';
    }

    private function supabaseRegionName(string $region): ?string
    {
        return [
            'ap-south-1' => 'Mumbai',
            'ap-southeast-1' => 'Singapore',
            'ap-southeast-2' => 'Sydney',
            'ap-northeast-1' => 'Tokyo',
            'ap-northeast-2' => 'Seoul',
            'ca-central-1' => 'Montreal',
            'eu-central-1' => 'Frankfurt',
            'eu-north-1' => 'Stockholm',
            'eu-west-1' => 'Ireland',
            'eu-west-2' => 'London',
            'eu-west-3' => 'Paris',
            'sa-east-1' => 'Sao Paulo',
            'us-east-1' => 'N. Virginia',
            'us-west-1' => 'N. California',
            'us-west-2' => 'Oregon',
        ][$region] ?? null;
    }

    private function tableCount(Connection $connection, string $driver): int
    {
        $query = match ($driver) {
            'sqlite' => "SELECT COUNT(*) AS aggregate FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            'mysql' => "SELECT COUNT(*) AS aggregate FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'",
            'pgsql' => "SELECT COUNT(*) AS aggregate FROM information_schema.tables WHERE table_catalog = current_database() AND table_type = 'BASE TABLE' AND table_schema NOT IN ('pg_catalog', 'information_schema')",
            default => throw new RuntimeException("Database diagnostics do not support the [{$driver}] driver."),
        };

        return (int) $connection->selectOne($query)->aggregate;
    }

    public function latencyVerdict(float $averageMilliseconds): string
    {
        return match (true) {
            $averageMilliseconds < 5 => 'excellent (same region / private network)',
            $averageMilliseconds <= 30 => 'ok',
            default => 'slow (database is probably in a different region from the app)',
        };
    }

    private function latency(Connection $connection): string
    {
        $elapsedNanoseconds = 0;

        for ($queryNumber = 0; $queryNumber < 20; $queryNumber++) {
            $startedAt = hrtime(true);
            $connection->select('SELECT 1');
            $elapsedNanoseconds += hrtime(true) - $startedAt;
        }

        $averageMilliseconds = $elapsedNanoseconds / 20 / 1_000_000;
        $verdict = $this->latencyVerdict($averageMilliseconds);

        return number_format($averageMilliseconds, 2, '.', '')." ms/query average - {$verdict}";
    }

    private function redact(string $value, string $password): string
    {
        if ($password === '') {
            return $value;
        }

        return str_replace(
            array_unique([$password, rawurlencode($password)]),
            '***',
            $value,
        );
    }
}
