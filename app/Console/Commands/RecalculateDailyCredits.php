<?php

namespace App\Console\Commands;

use App\Services\Budget\DailyCreditRecalc;
use App\Support\Money;
use Illuminate\Console\Command;

class RecalculateDailyCredits extends Command
{
    protected $signature = 'credits:recalculate-daily {--dry-run : Показать таблицу и ничего не сохранять} {--apply : Сохранить пересчёт, если он безопасен}';

    protected $description = 'Перевести кредиты на ежедневные проценты и пересобрать только будущие строки';

    public function handle(DailyCreditRecalc $recalc): int
    {
        $apply = (bool) $this->option('apply') && ! $this->option('dry-run');
        $result = $recalc->run($apply);

        $this->table(
            ['Кредит', 'Режим', 'Основная сумма', 'Проценты', 'Закрытие', 'Следующий платёж', 'Прошлое'],
            array_map(fn (array $row): array => [
                $row['name'],
                $row['mode_before'].' → '.$row['mode_after'],
                Money::format($row['principal_before']).' → '.Money::format($row['principal_after']),
                Money::format($row['interest_before']).' → '.Money::format($row['interest_after']),
                Money::format($row['close_before']).' → '.Money::format($row['close_after']),
                Money::format($row['next_before']).' → '.Money::format($row['next_after']),
                $row['past_unchanged'] ? 'без изменений' : 'изменено',
            ], $result['rows']),
        );

        foreach ($result['reasons'] as $reason) {
            $this->error($reason);
        }

        if ($result['blocked']) {
            $this->error('Пересчёт не сохранён.');

            return self::FAILURE;
        }

        $this->info($result['applied'] ? 'Пересчёт сохранён.' : 'Пробный прогон. Ничего не сохранено.');

        return self::SUCCESS;
    }
}
