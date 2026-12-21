<?php

namespace Modules\Shopping;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class ShoppingDepartment extends Model
{
    use BelongsToFamily;

    protected $table = 'shopping_departments';

    protected $fillable = ['slug', 'name', 'name_key', 'icon', 'position', 'archived_at'];

    protected $casts = ['archived_at' => 'datetime'];

    public function renameTo(string $raw): void
    {
        DepartmentCatalog::rename($this, $raw);
    }

    public function changeIcon(string $icon): void
    {
        DepartmentCatalog::changeIcon($this, $icon);
    }

    public function archive(): void
    {
        DepartmentCatalog::archive($this);
    }

    public function restore(): void
    {
        $this->archived_at = null;
        $this->save();
        SharedProductCategories::syncProjection((int) $this->family_id);
    }
}
