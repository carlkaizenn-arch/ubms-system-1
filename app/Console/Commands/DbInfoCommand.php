<?php

namespace App\Console\Commands;

use App\Services\Database\DatabaseConnectionInspector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ubms:db-info')]
#[Description('Show safe details about the active database connection')]
class DbInfoCommand extends Command
{
    public function handle(DatabaseConnectionInspector $inspector): int
    {
        foreach ($inspector->inspect() as $label => $value) {
            $this->line("{$label}: {$value}");
        }

        return self::SUCCESS;
    }
}
