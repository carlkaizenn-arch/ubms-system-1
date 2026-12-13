<?php

namespace Tests\Feature;

use Tests\TestCase;

class DatabaseConnectionConfigurationTest extends TestCase
{
    public function test_pgsql_prefers_explicit_host_over_stale_database_urls(): void
    {
        $config = $this->loadDatabaseConfigWithEnvironment([
            'DB_HOST' => 'aws-0-ap-southeast-2.pooler.supabase.com',
            'DB_URL' => 'postgresql://render.example:5432/ubms_db',
            'DATABASE_URL' => 'postgresql://another-render.example:5432/ubms_db',
        ]);

        $this->assertSame(
            'aws-0-ap-southeast-2.pooler.supabase.com',
            $config['connections']['pgsql']['host'],
        );
        $this->assertNull($config['connections']['pgsql']['url']);
    }

    public function test_pgsql_keeps_db_url_support_when_no_host_is_configured(): void
    {
        $url = 'postgresql://supabase.example:5432/postgres';
        $config = $this->loadDatabaseConfigWithEnvironment([
            'DB_HOST' => null,
            'DB_URL' => $url,
            'DATABASE_URL' => null,
        ]);

        $this->assertSame($url, $config['connections']['pgsql']['url']);
    }

    public function test_pgsql_keeps_database_url_support_when_no_host_is_configured(): void
    {
        $url = 'postgresql://supabase.example:5432/postgres';
        $config = $this->loadDatabaseConfigWithEnvironment([
            'DB_HOST' => null,
            'DB_URL' => null,
            'DATABASE_URL' => $url,
        ]);

        $this->assertSame($url, $config['connections']['pgsql']['url']);
    }

    /**
     * @param  array{DB_HOST: string|null, DB_URL: string|null, DATABASE_URL: string|null}  $variables
     * @return array<string, mixed>
     */
    private function loadDatabaseConfigWithEnvironment(array $variables): array
    {
        $originalValues = [];

        foreach (array_keys($variables) as $name) {
            $originalValues[$name] = [
                'env_exists' => array_key_exists($name, $_ENV),
                'env_value' => $_ENV[$name] ?? null,
                'server_exists' => array_key_exists($name, $_SERVER),
                'server_value' => $_SERVER[$name] ?? null,
                'process_value' => getenv($name),
            ];

            $value = $variables[$name];

            if ($value === null) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);

                continue;
            }

            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }

        try {
            return require config_path('database.php');
        } finally {
            foreach ($originalValues as $name => $original) {
                if ($original['env_exists']) {
                    $_ENV[$name] = $original['env_value'];
                } else {
                    unset($_ENV[$name]);
                }

                if ($original['server_exists']) {
                    $_SERVER[$name] = $original['server_value'];
                } else {
                    unset($_SERVER[$name]);
                }

                if ($original['process_value'] === false) {
                    putenv($name);
                } else {
                    putenv("{$name}={$original['process_value']}");
                }
            }
        }
    }
}
