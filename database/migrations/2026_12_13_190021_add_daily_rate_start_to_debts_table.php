<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->date('rate_started_on')->nullable()->after('rate_effective_on');
            $table->unsignedInteger('prior_annual_rate_bps')->nullable()->after('rate_started_on');
        });
    }

    public function down(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->dropColumn(['rate_started_on', 'prior_annual_rate_bps']);
        });
    }
};
