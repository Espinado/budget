<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'occurrence_key', 'payment_on', 'kind', 'sent_at'])]
class PaymentReminderSend extends Model
{
    public const KindDayBefore = 'day_before';

    public const KindOnDay = 'on_day';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'payment_on' => 'date',
            'sent_at' => 'datetime',
        ];
    }
}
