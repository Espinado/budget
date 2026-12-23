<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reminder_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('occurrence_key', 80);
            $table->date('payment_on');
            $table->string('kind', 20);
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['user_id', 'occurrence_key', 'payment_on', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reminder_sends');
    }
};
