<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->rename('Кредитные обязательства', 'Банк / лизинг');
    }

    public function down(): void
    {
        $this->rename('Банк / лизинг', 'Кредитные обязательства');
    }

    private function rename(string $from, string $to): void
    {
        $rows = DB::table('categories')
            ->where('name', $from)
            ->whereNull('parent_id')
            ->get(['id', 'household_id', 'type']);

        foreach ($rows as $row) {
            $taken = DB::table('categories')
                ->where('household_id', $row->household_id)
                ->where('type', $row->type)
                ->where('name', $to)
                ->whereNull('parent_id')
                ->exists();

            if ($taken) {
                continue;
            }

            DB::table('categories')->where('id', $row->id)->update(['name' => $to]);
        }
    }
};
