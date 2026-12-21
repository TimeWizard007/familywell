<?php

// Isolated PostgreSQL 16 checks for concurrent canonical category creation and collisions.
// Run only against a throwaway database. Not part of the sqlite Pest suite.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryCategory;
use Modules\Inventory\InventoryItem;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\SharedProductCategories;
use Modules\Shopping\ShoppingDepartment;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/fw010-p1-category-concurrency.json';

if ($role === 'parent') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'user_id' => $user->id]));

    $failed = false;
    $run = function (string $childRole) {
        $proc = proc_open([PHP_BINARY, __FILE__, $childRole], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), trim($out)];
    };

    [$codeA, $outA] = [null, null];
    $a = proc_open([PHP_BINARY, __FILE__, 'create-a'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
    $b = proc_open([PHP_BINARY, __FILE__, 'create-b'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb);
    $outA = trim(stream_get_contents($pa[1]).stream_get_contents($pa[2]));
    $outB = trim(stream_get_contents($pb[1]).stream_get_contents($pb[2]));
    fclose($pa[1]);
    fclose($pa[2]);
    fclose($pb[1]);
    fclose($pb[2]);
    $codeA = proc_close($a);
    $codeB = proc_close($b);
    if ($outA !== '') {
        echo $outA, "\n";
    }
    if ($outB !== '') {
        echo $outB, "\n";
    }

    CurrentFamily::set($family->id);
    $sameName = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('name_key', 'camping')->count();
    if ($codeA === 0 && $codeB === 0 && $sameName === 1 && ! str_contains($outA.$outB, 'SQLSTATE')) {
        echo "PASS concurrent identical category create kept one family row\n";
    } else {
        echo "FAIL concurrent identical category create count={$sameName} codes={$codeA},{$codeB}\n";
        $failed = true;
    }

    $c = proc_open([PHP_BINARY, __FILE__, 'ensure-a'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pc);
    $d = proc_open([PHP_BINARY, __FILE__, 'ensure-b'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pd);
    $outC = trim(stream_get_contents($pc[1]).stream_get_contents($pc[2]));
    $outD = trim(stream_get_contents($pd[1]).stream_get_contents($pd[2]));
    fclose($pc[1]);
    fclose($pc[2]);
    fclose($pd[1]);
    fclose($pd[2]);
    $codeC = proc_close($c);
    $codeD = proc_close($d);
    if ($outC !== '') {
        echo $outC, "\n";
    }
    if ($outD !== '') {
        echo $outD, "\n";
    }

    $slugs = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->pluck('slug');
    $builtin = $slugs->intersect(SharedProductCategories::slugs())->unique()->count();
    $dupes = $slugs->count() !== $slugs->unique()->count();
    if ($codeC === 0 && $codeD === 0 && $builtin === 37 && ! $dupes && ! str_contains($outC.$outD, 'SQLSTATE')) {
        echo "PASS concurrent builtin ensure kept 37 unique canonical slugs\n";
    } else {
        echo "FAIL concurrent builtin ensure builtin={$builtin} total=".$slugs->count()." codes={$codeC},{$codeD}\n";
        $failed = true;
    }

    try {
        DB::table('shopping_departments')->insert([
            'family_id' => $family->id,
            'slug' => 'camping-dup',
            'name' => 'Camping',
            'name_key' => 'camping',
            'icon' => 'star',
            'position' => 99,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        echo "FAIL unique name_key allowed a collision\n";
        $failed = true;
    } catch (Throwable $e) {
        echo "PASS unique family name_key rejected a colliding insert\n";
    }

    try {
        DB::transaction(function () use ($family) {
            DepartmentCatalog::provision((int) $family->id, 'Camping', 'star', true);
            DepartmentCatalog::provision((int) $family->id, 'Camping', 'star', true);
            ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->count();
        });
        echo "PASS unique collision inside a transaction left PostgreSQL usable\n";
    } catch (Throwable $e) {
        echo 'FAIL transaction aborted after unique collision: '.$e->getMessage()."\n";
        $failed = true;
    }

    $populated = Family::factory()->create(['owner_id' => $stateUser = $family->owner_id]);
    $populated->members()->attach($family->owner_id, ['role' => 'admin']);
    foreach (InventoryCategory::DEFAULTS as $i => $row) {
        DB::table('inventory_categories')->insert($row + [
            'family_id' => $populated->id,
            'is_default' => true,
            'position' => $i,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    CurrentFamily::set($populated->id);
    InventoryItem::create(['name' => 'Tape', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'household']);
    file_put_contents($stateFile, json_encode(['family_id' => $populated->id, 'user_id' => $family->owner_id]));

    $e = proc_open([PHP_BINARY, __FILE__, 'migrate-a'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pe);
    $f = proc_open([PHP_BINARY, __FILE__, 'migrate-b'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pf);
    $outE = trim(stream_get_contents($pe[1]).stream_get_contents($pe[2]));
    $outF = trim(stream_get_contents($pf[1]).stream_get_contents($pf[2]));
    fclose($pe[1]);
    fclose($pe[2]);
    fclose($pf[1]);
    fclose($pf[2]);
    $codeE = proc_close($e);
    $codeF = proc_close($f);
    if ($outE !== '') {
        echo $outE, "\n";
    }
    if ($outF !== '') {
        echo $outF, "\n";
    }
    $tape = DB::table('inventory_items')->where('family_id', $populated->id)->where('name', 'Tape')->value('category');
    $completed = DB::table('inventory_category_migrations')->where('family_id', $populated->id)->where('status', 'completed')->count();
    $household = DB::table('shopping_departments')->where('family_id', $populated->id)->where('slug', 'household')->value('name');
    if ($codeE === 0 && $codeF === 0 && $tape === 'supplies' && $completed === 1 && $household === 'Household Cleaning' && ! str_contains($outE.$outF, 'SQLSTATE')) {
        echo "PASS concurrent populated migration rewrote household to supplies once\n";
    } else {
        echo "FAIL concurrent populated migration tape={$tape} completed={$completed} household={$household} codes={$codeE},{$codeF}\n";
        $failed = true;
    }

    $g = proc_open([PHP_BINARY, __FILE__, 'alias-a'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pg);
    $h = proc_open([PHP_BINARY, __FILE__, 'alias-b'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ph);
    $outG = trim(stream_get_contents($pg[1]).stream_get_contents($pg[2]));
    $outH = trim(stream_get_contents($ph[1]).stream_get_contents($ph[2]));
    fclose($pg[1]);
    fclose($pg[2]);
    fclose($ph[1]);
    fclose($ph[2]);
    $codeG = proc_close($g);
    $codeH = proc_close($h);
    if ($outG !== '') {
        echo $outG, "\n";
    }
    if ($outH !== '') {
        echo $outH, "\n";
    }
    $aliases = DB::table('inventory_category_aliases')->where('family_id', $populated->id)->where('namespace', 'inventory')->where('source_key', 'race-alias')->count();
    if ($codeG === 0 && $codeH === 0 && $aliases === 1 && ! str_contains($outG.$outH, 'SQLSTATE')) {
        echo "PASS concurrent alias insert kept one row\n";
    } else {
        echo "FAIL concurrent alias insert count={$aliases} codes={$codeG},{$codeH}\n";
        $failed = true;
    }

    exit($failed ? 1 : 0);
}

$state = json_decode((string) file_get_contents($stateFile), true);
CurrentFamily::set((int) $state['family_id']);

if (str_starts_with($role, 'create-')) {
    DepartmentCatalog::provision((int) $state['family_id'], 'Camping', 'star', true);
    echo $role." created\n";
    exit(0);
}

if (str_starts_with($role, 'ensure-')) {
    SharedProductCategories::ensure((int) $state['family_id']);
    echo $role." ensured\n";
    exit(0);
}

if (str_starts_with($role, 'migrate-')) {
    SharedProductCategories::migrateFamily((int) $state['family_id']);
    echo $role." migrated\n";
    exit(0);
}

if (str_starts_with($role, 'alias-')) {
    DB::transaction(function () use ($state) {
        $inserted = DB::table('inventory_category_aliases')->insertOrIgnore([
            'family_id' => (int) $state['family_id'],
            'namespace' => 'inventory',
            'source_key' => 'race-alias',
            'canonical_slug' => 'supplies',
            'note' => 'concurrency',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            DB::table('inventory_category_aliases')
                ->where('family_id', (int) $state['family_id'])
                ->where('namespace', 'inventory')
                ->where('source_key', 'race-alias')
                ->update(['canonical_slug' => 'supplies', 'updated_at' => now()]);
        }
        DB::table('inventory_category_aliases')->where('family_id', (int) $state['family_id'])->count();
    });
    echo $role." aliased\n";
    exit(0);
}

fwrite(STDERR, "unknown role\n");
exit(2);
