<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['household_id', 'user_id', 'client_key', 'transfer_id'])]
class TransferDraftKey extends Model
{
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }
}
