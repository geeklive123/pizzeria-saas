<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class OnlineOrderCancellationAudit extends Model
{
    use BelongsToCompany, HasUlids;

    public $timestamps = false;

    protected $guarded = ['id'];

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    protected function casts(): array
    {
        return [
            'had_operational_effects' => 'boolean',
            'bank_checked_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las auditorías de cancelación online son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las auditorías de cancelación online no se eliminan.'));
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function onlineOrderRequest(): BelongsTo
    {
        return $this->belongsTo(OnlineOrderRequest::class);
    }
}
