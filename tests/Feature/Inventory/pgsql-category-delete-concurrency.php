<?php

// Isolated PostgreSQL 16 checks for unused category deletion versus concurrent reference creation.
// Run only against a throwaway database. Not part of the sqlite Pest suite.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProductMemory;
use Modules\Inventory\ProductCategoryMemory;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/fw-home5-p5-category-delete-concurrency.json';

if ($role === 'parent') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    DepartmentCatalog::ensureBuiltins($family->id);
    $dept = DepartmentCatalog::provision((int) $family->id, 'P5 race pantry', 'package', true);
    $list = ShoppingList::create(['name' => 'P5 race list', 'created_by' => $user->id]);
    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'department_id' => $dept->id,
        'slug' => $dept->slug,
        'list_id' => $list->id,
    ]));

    $failed = false;
    $spawnPair = function (string $roleA, string $roleB): array {
        $a = proc_open([PHP_BINARY, __FILE__, $roleA], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
        $b = proc_open([PHP_BINARY, __FILE__, $roleB], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb);
        $outA = trim(stream_get_contents($pa[1]).stream_get_contents($pa[2]));
        $outB = trim(stream_get_contents($pb[1]).stream_get_contents($pb[2]));
        fclose($pa[1]);
        fclose($pa[2]);
        fclose($pb[1]);
        fclose($pb[2]);

        return [proc_close($a), $outA, proc_close($b), $outB];
    };

    [$codeDel, $outDel, $codeRef, $outRef] = $spawnPair('delete', 'reference');
    if ($outDel !== '') {
        echo $outDel, "\n";
    }
    if ($outRef !== '') {
        echo $outRef, "\n";
    }

    $deptGone = ShoppingDepartment::withoutGlobalScopes()->whereKey($dept->id)->doesntExist();
    $itemRefs = (int) DB::table('shopping_items')->where('family_id', $family->id)->where('department', $dept->slug)->count();
    $memoryRefs = (int) DB::table('inventory_product_memories')->where('family_id', $family->id)->where('category', $dept->slug)->count();
    $orphan = $deptGone && ($itemRefs > 0 || $memoryRefs > 0);
    $kept = ! $deptGone && ($itemRefs > 0 || $memoryRefs > 0);
    $deletedClean = $deptGone && $itemRefs === 0 && $memoryRefs === 0;
    if ($codeDel === 0 && $codeRef === 0 && ! $orphan && ($kept || $deletedClean) && ! str_contains($outDel.$outRef, 'SQLSTATE')) {
        echo 'PASS concurrent delete versus reference kept integrity dept_gone='.(int) $deptGone." items={$itemRefs} memories={$memoryRefs}\n";
    } else {
        echo 'FAIL concurrent delete versus reference orphan='.(int) $orphan.' dept_gone='.(int) $deptGone." items={$itemRefs} memories={$memoryRefs} codes={$codeDel},{$codeRef}\n";
        $failed = true;
    }

    $memoryDept = DepartmentCatalog::provision((int) $family->id, 'P5 race memory', 'box', true);
    $state = json_decode((string) file_get_contents($stateFile), true);
    $state['department_id'] = $memoryDept->id;
    $state['slug'] = $memoryDept->slug;
    file_put_contents($stateFile, json_encode($state));

    [$codeDel2, $outDel2, $codeMem, $outMem] = $spawnPair('delete', 'memory');
    if ($outDel2 !== '') {
        echo $outDel2, "\n";
    }
    if ($outMem !== '') {
        echo $outMem, "\n";
    }
    $deptGone2 = ShoppingDepartment::withoutGlobalScopes()->whereKey($memoryDept->id)->doesntExist();
    $memoryRefs2 = (int) InventoryProductMemory::withoutGlobalScopes()
        ->where('family_id', $family->id)
        ->where('category', $memoryDept->slug)
        ->count();
    $orphan2 = $deptGone2 && $memoryRefs2 > 0;
    $kept2 = ! $deptGone2 && $memoryRefs2 > 0;
    $deletedClean2 = $deptGone2 && $memoryRefs2 === 0;
    if ($codeDel2 === 0 && $codeMem === 0 && ! $orphan2 && ($kept2 || $deletedClean2) && ! str_contains($outDel2.$outMem, 'SQLSTATE')) {
        echo 'PASS concurrent delete versus memory kept integrity dept_gone='.(int) $deptGone2." memories={$memoryRefs2}\n";
    } else {
        echo 'FAIL concurrent delete versus memory orphan='.(int) $orphan2.' dept_gone='.(int) $deptGone2." memories={$memoryRefs2} codes={$codeDel2},{$codeMem}\n";
        $failed = true;
    }

    exit($failed ? 1 : 0);
}

$state = json_decode((string) file_get_contents($stateFile), true);
CurrentFamily::set((int) $state['family_id']);

if ($role === 'delete') {
    $dept = ShoppingDepartment::withoutGlobalScopes()->find((int) $state['department_id']);
    if (! $dept) {
        echo "delete missing\n";
        exit(0);
    }
    try {
        DepartmentCatalog::deleteUnusedCustom($dept);
        echo "delete removed\n";
    } catch (ValidationException $e) {
        echo "delete refused\n";
    }
    exit(0);
}

if ($role === 'reference') {
    $user = User::query()->findOrFail((int) $state['user_id']);
    try {
        ShoppingItem::create([
            'shopping_list_id' => (int) $state['list_id'],
            'name' => 'P5 race item',
            'department' => (string) $state['slug'],
            'created_by' => $user->id,
        ]);
        ProductCategoryMemory::confirm('P5 race item', (string) $state['slug'], null, false, $user);
        echo "reference stored\n";
    } catch (ValidationException) {
        echo "reference refused\n";
    }
    exit(0);
}

if ($role === 'memory') {
    $user = User::query()->findOrFail((int) $state['user_id']);
    ProductCategoryMemory::confirm('P5 race memory item', (string) $state['slug'], null, false, $user);
    $stored = InventoryProductMemory::withoutGlobalScopes()
        ->where('family_id', (int) $state['family_id'])
        ->where('name_key', 'p5 race memory item')
        ->value('category');
    echo $stored === (string) $state['slug'] ? "memory stored\n" : "memory stored without deleted category\n";
    exit(0);
}

fwrite(STDERR, "unknown role\n");
exit(2);
