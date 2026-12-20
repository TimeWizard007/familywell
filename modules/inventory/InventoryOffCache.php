<?php

namespace Modules\Inventory;

use Illuminate\Database\Eloquent\Model;

class InventoryOffCache extends Model
{
    protected $table = 'inventory_off_cache';

    protected $fillable = [
        'gtin14', 'lookup_code', 'status', 'payload', 'image_url', 'fetched_at', 'expires_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'fetched_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
