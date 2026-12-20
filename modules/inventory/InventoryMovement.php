<?php

namespace Modules\Inventory;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryMovement extends Model
{
    use BelongsToFamily;

    public $timestamps = false;

    protected $table = 'inventory_movements';

    protected $fillable = [
        'family_id', 'product_id', 'type', 'idempotency_key', 'payload_hash',
        'reverses_id', 'user_id', 'package_id', 'conversion_quantity', 'note', 'result', 'created_at',
    ];

    protected $casts = [
        'result' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $movement) {
            $dirty = array_keys($movement->getDirty());
            if ($dirty === ['result'] && $movement->getOriginal('result') === null) {
                return;
            }
            throw new \RuntimeException('Posted inventory movements are immutable.');
        });
        static::deleting(function () {
            throw new \RuntimeException('Posted inventory movements cannot be deleted.');
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryMovementLine::class, 'movement_id')->orderBy('ordinal');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reversed(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }
}
