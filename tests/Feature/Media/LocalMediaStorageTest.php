<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Media\StoredImage;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\Inventory\InventoryProduct;
use Modules\Projects\Project;
use Modules\Recipes\Recipe;
use Modules\Shopping\ShopBrands;
use Modules\Shopping\ShoppingShop;
use Modules\Spending\SpendEvent;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleDocument;

use function Pest\Laravel\actingAs;

function useUnconfiguredLocalMedia(): void
{
    config(['filesystems.disks.r2.key' => null, 'filesystems.disks.r2.secret' => null, 'filesystems.disks.r2.endpoint' => null]);
    Storage::forgetDisk('r2');
    Storage::forgetDisk('local');
    foreach (['receipts', 'vehicles', 'recipes', 'projects', 'inventory', 'brands', 'fw014'] as $dir) {
        Storage::disk('local')->deleteDirectory($dir);
    }
}

function restoreTestingMediaEnv(): void
{
    config(['filesystems.disks.r2.key' => 'testing']);
}

function localMediaFamily(array $modules): array
{
    $users = User::factory()->count(2)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    foreach ($modules as $module) {
        app(ModuleRegistry::class)->enable($module, $family->id);
    }

    return [$family, $users];
}

afterEach(function () {
    foreach (['receipts', 'vehicles', 'recipes', 'projects', 'inventory', 'brands', 'fw014'] as $dir) {
        Storage::disk('local')->deleteDirectory($dir);
    }
    restoreTestingMediaEnv();
});

it('uses the private local disk when R2 is unconfigured, and R2 when a key is set', function () {
    expect(StoredImage::disk())->toBe('r2');

    useUnconfiguredLocalMedia();
    expect(StoredImage::disk())->toBe('local');

    config(['filesystems.disks.r2.key' => 'explicit-r2-key']);
    expect(StoredImage::disk())->toBe('r2');
});

it('stores receipts, vehicle documents and photos on local private storage when R2 is unconfigured', function () {
    useUnconfiguredLocalMedia();
    [$family, $users] = localMediaFamily(['spending', 'vehicles', 'recipes', 'projects', 'inventory']);

    actingAs($users[0])->post('/m/spending/events', ['name' => 'Trip', 'currency' => 'EUR'])->assertRedirect();
    $event = SpendEvent::first();
    actingAs($users[0])->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '12.00', 'currency' => 'EUR', 'category' => 'food', 'payer_key' => 'u'.$users[0]->id, 'spent_at' => '2026-07-16',
        'receipts' => [UploadedFile::fake()->create('r.jpg', 80, 'image/jpeg')],
        'receipts_thumb' => [UploadedFile::fake()->create('r.thumb.jpg', 10, 'image/jpeg')],
    ])->assertRedirect();
    $receipt = $event->spends()->first()->receipts()->first();
    expect($receipt)->not->toBeNull();
    Storage::disk('local')->assertExists([$receipt->path, $receipt->path.'.thumb.jpg']);
    actingAs($users[0])->get("/m/spending/spends/receipts/{$receipt->id}")->assertOk();

    $vehicle = Vehicle::create(['make' => 'Dacia', 'model' => 'Duster', 'year' => 2019, 'current_mileage' => 1000]);
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/photo", [
        'photo' => UploadedFile::fake()->create('car.jpg', 80, 'image/jpeg'),
        'photo_thumb' => UploadedFile::fake()->create('car.thumb.jpg', 10, 'image/jpeg'),
    ])->assertRedirect();
    $vehicle->refresh();
    Storage::disk('local')->assertExists($vehicle->photo_path);
    actingAs($users[0])->get("/m/vehicles/{$vehicle->id}/photo")->assertOk();

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/documents", [
        'type' => 'insurance',
        'title' => 'RCA',
        'file' => UploadedFile::fake()->create('rca.pdf', 80, 'application/pdf'),
    ])->assertRedirect();
    $document = VehicleDocument::first();
    Storage::disk('local')->assertExists($document->file_path);
    actingAs($users[0])->get("/m/vehicles/{$vehicle->id}/documents/{$document->id}/file")->assertOk();

    $recipe = Recipe::createFor($users[0], ['title' => 'Soup']);
    actingAs($users[0])->post("/m/recipes/{$recipe->id}/photo", [
        'photo' => UploadedFile::fake()->create('soup.jpg', 80, 'image/jpeg'),
    ])->assertRedirect();
    $recipe->refresh();
    Storage::disk('local')->assertExists($recipe->photo_path);
    actingAs($users[0])->get("/m/recipes/{$recipe->id}/photo")->assertOk();

    actingAs($users[0])->post('/m/projects', ['name' => 'Shed'])->assertRedirect();
    $project = Project::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/projects/{$project->id}/cover", [
        'photo' => UploadedFile::fake()->create('cover.jpg', 80, 'image/jpeg'),
    ])->assertRedirect();
    $project->refresh();
    Storage::disk('local')->assertExists($project->cover_path);
    actingAs($users[0])->get("/m/projects/{$project->id}/cover")->assertOk();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Olive oil',
        'stock_unit' => 'bottles',
        'purchase_unit' => 'bottles',
        'purchase_to_stock' => '1',
    ])->assertRedirect();
    $product = InventoryProduct::where('name', 'Olive oil')->firstOrFail();
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/photo", [
        'photo' => UploadedFile::fake()->create('oil.jpg', 80, 'image/jpeg'),
        'photo_thumb' => UploadedFile::fake()->create('oil.thumb.jpg', 10, 'image/jpeg'),
    ])->assertRedirect();
    $product->refresh();
    Storage::disk('local')->assertExists($product->image_path);
    actingAs($users[0])->get("/m/inventory/products/{$product->public_id}/photo")->assertOk();

    expect(is_file(storage_path('app/private/'.$receipt->path)))->toBeTrue()
        ->and(rtrim(Storage::disk('local')->path(''), '/'))->toBe(storage_path('app/private'));
});

it('keeps local media private, family-scoped, and raster-only', function () {
    useUnconfiguredLocalMedia();
    [$familyA, $usersA] = localMediaFamily(['spending', 'vehicles', 'inventory']);

    actingAs($usersA[0])->post('/m/spending/events', ['name' => 'A', 'currency' => 'EUR']);
    $eventA = SpendEvent::first();
    actingAs($usersA[0])->post("/m/spending/events/{$eventA->id}/spends", [
        'amount' => '5.00', 'currency' => 'EUR', 'category' => 'food', 'payer_key' => 'u'.$usersA[0]->id, 'spent_at' => '2026-07-16',
        'receipts' => [UploadedFile::fake()->create('r.jpg', 40, 'image/jpeg')],
    ]);
    $receiptA = $eventA->spends()->first()->receipts()->first();

    $vehicleA = Vehicle::create(['make' => 'Dacia', 'model' => 'Duster', 'year' => 2019, 'current_mileage' => 1000]);
    actingAs($usersA[0])->post("/m/vehicles/{$vehicleA->id}/documents", [
        'type' => 'insurance',
        'title' => 'RCA',
        'file' => UploadedFile::fake()->create('rca.pdf', 40, 'application/pdf'),
    ]);
    $documentA = VehicleDocument::first();

    actingAs($usersA[0])->post('/m/inventory/products', [
        'name' => 'Soap',
        'stock_unit' => 'pieces',
        'purchase_unit' => 'pieces',
        'purchase_to_stock' => '1',
    ]);
    $productA = InventoryProduct::where('name', 'Soap')->firstOrFail();
    actingAs($usersA[0])->post("/m/inventory/products/{$productA->public_id}/photo", [
        'photo' => UploadedFile::fake()->create('soap.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();
    actingAs($usersA[0])->post("/m/inventory/products/{$productA->public_id}/photo", [
        'photo' => UploadedFile::fake()->create('soap.svg', 20, 'image/svg+xml'),
    ])->assertSessionHasErrors('photo');

    auth()->logout();
    $this->get("/m/spending/spends/receipts/{$receiptA->id}")->assertRedirect();
    $this->get('/storage/'.$receiptA->path)->assertForbidden();

    [$familyB, $usersB] = localMediaFamily(['spending', 'vehicles', 'inventory']);
    actingAs($usersB[0])->get("/m/spending/spends/receipts/{$receiptA->id}")->assertNotFound();
    actingAs($usersB[0])->get("/m/vehicles/{$vehicleA->id}/documents/{$documentA->id}/file")->assertNotFound();
    actingAs($usersB[0])->get("/m/inventory/products/{$productA->public_id}/photo")->assertNotFound();

    $teen = User::factory()->create();
    $familyA->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $familyA->id])
        ->get("/m/inventory/products/{$productA->public_id}/photo")
        ->assertNotFound();
});

it('deletes local media from the same disk used for upload', function () {
    useUnconfiguredLocalMedia();
    [, $users] = localMediaFamily(['projects']);
    actingAs($users[0])->post('/m/projects', ['name' => 'Shed']);
    $project = Project::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/projects/{$project->id}/cover", [
        'photo' => UploadedFile::fake()->create('cover.jpg', 40, 'image/jpeg'),
        'photo_thumb' => UploadedFile::fake()->create('cover.thumb.jpg', 8, 'image/jpeg'),
    ]);
    $path = $project->fresh()->cover_path;
    Storage::disk('local')->assertExists([$path, $path.'.thumb.jpg']);

    actingAs($users[0])->delete("/m/projects/{$project->id}/cover")->assertRedirect();
    Storage::disk('local')->assertMissing([$path, $path.'.thumb.jpg']);
});

it('returns a clean 404 for a missing dynamic brand logo without R2', function () {
    useUnconfiguredLocalMedia();
    $started = microtime(true);
    $this->get('/brands/x/x-lidl.png')->assertNotFound();
    expect(microtime(true) - $started)->toBeLessThan(2);
});

it('stores weekly shop logos on local disk when R2 is unconfigured', function () {
    useUnconfiguredLocalMedia();
    ShopBrands::forgetFinds();
    localMediaFamily(['shopping']);
    ShoppingShop::create(['name' => 'Fornetti']);
    Http::fake([
        'www.wikidata.org/*action=wbsearchentities*' => Http::response(['search' => [
            ['id' => 'Q1', 'label' => 'Fornetti', 'description' => 'Hungarian bakery chain', 'match' => ['text' => 'Fornetti']],
        ]]),
        'www.wikidata.org/*action=wbgetentities*' => Http::response(['entities' => ['Q1' => [
            'labels' => ['en' => ['value' => 'Fornetti']],
            'claims' => ['P154' => [['mainsnak' => ['datavalue' => ['value' => 'Fornetti logo.svg']]]]],
        ]]]),
        'commons.wikimedia.org/*' => Http::response(str_repeat('P', 2000)),
    ]);

    $this->artisan('shops:find-logos')->assertSuccessful();

    Storage::disk('local')->assertExists('brands/x-fornetti.png');
    $this->get('/brands/x/x-fornetti.png')->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('still stores media on R2 when R2 is explicitly configured', function () {
    config(['filesystems.disks.r2.key' => 'explicit-r2-key']);
    Storage::fake('r2');
    expect(StoredImage::disk())->toBe('r2');

    [, $users] = localMediaFamily(['projects']);
    actingAs($users[0])->post('/m/projects', ['name' => 'Reno']);
    $project = Project::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/projects/{$project->id}/cover", [
        'photo' => UploadedFile::fake()->create('cover.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();
    Storage::disk('r2')->assertExists($project->fresh()->cover_path);
});
