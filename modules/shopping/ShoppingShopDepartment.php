<?php

namespace Modules\Shopping;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class ShoppingShopDepartment extends Model
{
    use BelongsToFamily;

    protected $table = 'shopping_shop_departments';

    protected $fillable = ['store', 'department_slug', 'position'];
}
