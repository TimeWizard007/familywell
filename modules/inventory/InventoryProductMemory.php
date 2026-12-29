<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Modules\Shopping\DepartmentCatalog;

class InventoryProductMemory extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_product_memories';

    protected $fillable = [
        'family_id', 'name_key', 'display_name', 'category', 'inventory_product_id',
    ];

    public function save(array $options = [])
    {
        if ($this->isDirty('category') || ! $this->exists) {
            return DepartmentCatalog::guardReference($this->category, fn () => parent::save($options));
        }

        return parent::save($options);
    }
}
