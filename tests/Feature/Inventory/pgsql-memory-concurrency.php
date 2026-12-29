<?php

// Isolated PostgreSQL 16 checks for concurrent product-memory writes and uniqueness.
// Run only against a throwaway database. Not part of the sqlite Pest suite.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProductMemory;
use Modules\Inventory\ProductCategoryMemory;
use Modules\Shopping\DepartmentCatalog;
use Throwable;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/fw-home5-p5-memory-concurrency.json';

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

    $otherUser = User::factory()->create();
    $other = Family::factory()->create(['owner_id' => $otherUser->id]);
    $other->members()->attach($otherUser, ['role' => 'admin']);
    CurrentFamily::set($other->id);
    app(ModuleRegistry::class)->enable('shopping', $other->id);
    app(ModuleRegistry::class)->enable('inventory', $other->id);
    InventoryLocation::ensureDefaults($other->id);
    DepartmentCatalog::ensureBuiltins($other->id);

    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'other_family_id' => $other->id,
        'other_user_id' => $otherUser->id,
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
    $spawn = function (string $childRole) {
        $proc = proc_open([PHP_BINARY, __FILE__, $childRole], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out];
    };

    [$codeA, $outA, $codeB, $outB] = $spawnPair('confirm-a', 'confirm-b');
    if ($outA !== '') {
        echo $outA, "\n";
    }
    if ($outB !== '') {
        echo $outB, "\n";
    }
    CurrentFamily::set($family->id);
    $same = InventoryProductMemory::withoutGlobalScopes()
        ->where('family_id', $family->id)
        ->where('name_key', 'p5 milk')
        ->count();
    if ($codeA === 0 && $codeB === 0 && $same === 1 && ! str_contains($outA.$outB, 'SQLSTATE')) {
        echo "PASS concurrent identical memory confirm kept one family row\n";
    } else {
        echo "FAIL concurrent identical memory confirm count={$same} codes={$codeA},{$codeB}\n";
        $failed = true;
    }

    [$codeC, $outC] = $spawn('confirm-other');
    if ($outC !== '') {
        echo $outC, "\n";
    }
    $cross = InventoryProductMemory::withoutGlobalScopes()->where('name_key', 'p5 milk')->count();
    $otherCount = InventoryProductMemory::withoutGlobalScopes()
        ->where('family_id', $other->id)
        ->where('name_key', 'p5 milk')
        ->count();
    if ($codeC === 0 && $cross === 2 && $otherCount === 1 && ! str_contains($outC, 'SQLSTATE')) {
        echo "PASS same name_key stayed isolated across families\n";
    } else {
        echo "FAIL cross-family memory isolation cross={$cross} other={$otherCount} code={$codeC}\n";
        $failed = true;
    }

    try {
        DB::table('inventory_product_memories')->insert([
            'family_id' => $family->id,
            'name_key' => 'p5 milk',
            'display_name' => 'P5 milk',
            'category' => 'dairy',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        echo "FAIL unique family name_key allowed a colliding memory insert\n";
        $failed = true;
    } catch (Throwable) {
        echo "PASS unique family name_key rejected a colliding memory insert\n";
    }

    [$codeD, $outD, $codeE, $outE] = $spawnPair('update-a', 'update-b');
    if ($outD !== '') {
        echo $outD, "\n";
    }
    if ($outE !== '') {
        echo $outE, "\n";
    }
    $updated = InventoryProductMemory::withoutGlobalScopes()
        ->where('family_id', $family->id)
        ->where('name_key', 'p5 milk')
        ->first();
    $updatedCount = InventoryProductMemory::withoutGlobalScopes()
        ->where('family_id', $family->id)
        ->where('name_key', 'p5 milk')
        ->count();
    $category = $updated?->category;
    if ($codeD === 0 && $codeE === 0 && $updatedCount === 1 && in_array($category, ['dairy', 'produce'], true) && ! str_contains($outD.$outE, 'SQLSTATE')) {
        echo "PASS concurrent remembered-category updates kept one row\n";
    } else {
        echo "FAIL concurrent remembered-category updates count={$updatedCount} category={$category} codes={$codeD},{$codeE}\n";
        $failed = true;
    }

    exit($failed ? 1 : 0);
}

$state = json_decode((string) file_get_contents($stateFile), true);

if (str_starts_with($role, 'confirm-') && $role !== 'confirm-other') {
    CurrentFamily::set((int) $state['family_id']);
    $user = User::query()->findOrFail((int) $state['user_id']);
    ProductCategoryMemory::confirm('P5 milk', 'dairy', null, false, $user);
    echo $role." confirmed\n";
    exit(0);
}

if ($role === 'confirm-other') {
    CurrentFamily::set((int) $state['other_family_id']);
    $user = User::query()->findOrFail((int) $state['other_user_id']);
    ProductCategoryMemory::confirm('P5 milk', 'produce', null, false, $user);
    echo $role." confirmed\n";
    exit(0);
}

if ($role === 'update-a') {
    CurrentFamily::set((int) $state['family_id']);
    ProductCategoryMemory::updateRemembered('P5 milk', 'dairy');
    echo $role." updated\n";
    exit(0);
}

if ($role === 'update-b') {
    CurrentFamily::set((int) $state['family_id']);
    ProductCategoryMemory::updateRemembered('P5 milk', 'produce');
    echo $role." updated\n";
    exit(0);
}

fwrite(STDERR, "unknown role\n");
exit(2);
