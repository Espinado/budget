<?php

namespace App\Console\Commands;

use App\Services\Budget\DailyCreditRecalc;
use Illuminate\Console\Command;

class AccrueCreditInterest extends Command
{
    protected $signature = 'credits:accrue-interest';

    protected $description = 'Записать начисленные проценты по открытым кредитам на сегодня';

    public function handle(DailyCreditRecalc $recalc): int
    {
        $updated = $recalc->accrue();
        $this->info('Обновлено кредитов: '.$updated);

        return self::SUCCESS;
    }
}
