<?php

namespace App\Console\Commands;

use App\Support\AppRelease;
use Illuminate\Console\Command;

class RememberAppRelease extends Command
{
    protected $signature = 'app:release';

    protected $description = 'Store the current application release version for page and update checks.';

    public function handle(): int
    {
        $this->line(AppRelease::remember());

        return self::SUCCESS;
    }
}
