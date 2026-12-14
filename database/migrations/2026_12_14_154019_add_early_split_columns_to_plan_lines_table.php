<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_lines', function (Blueprint $table) {
            $table->unsignedInteger('origin_amount_cents')->nullable();
            $table->foreignId('remainder_line_id')->nullable()->constrained('plan_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plan_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remainder_line_id');
            $table->dropColumn('origin_amount_cents');
        });
    }
};
