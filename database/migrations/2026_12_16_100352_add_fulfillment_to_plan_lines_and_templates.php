<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_lines', function (Blueprint $table) {
            $table->string('fulfillment')->default('expense');
            $table->unsignedBigInteger('fulfilled_cents')->default(0);
        });

        Schema::table('plan_templates', function (Blueprint $table) {
            $table->string('fulfillment')->default('expense');
        });

        Schema::table('transfers', function (Blueprint $table) {
            $table->foreignId('plan_line_id')->nullable()->constrained('plan_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_line_id');
        });

        Schema::table('plan_templates', function (Blueprint $table) {
            $table->dropColumn('fulfillment');
        });

        Schema::table('plan_lines', function (Blueprint $table) {
            $table->dropColumn(['fulfillment', 'fulfilled_cents']);
        });
    }
};
