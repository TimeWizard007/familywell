<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryCategory;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryProductMemory;
use Modules\Inventory\ProductCategoryMemory;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function inventoryP4Family(): array
{
    $owner = User::factory()->create(['locale' => 'en']);
    $member = User::factory()->create(['locale' => 'en']);
    $family = Family::factory()->create(['owner_id' => $owner->id, 'timezone' => 'Europe/Warsaw']);
    $family->members()->attach($owner, ['role' => 'admin']);
    $family->members()->attach($member, ['role' => 'member']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    DepartmentCatalog::ensureBuiltins($family->id);

    return [$family, $owner, $member];
}

it('deletes an unused custom category from shopping and inventory', function () {
    [, $owner] = inventoryP4Family();
    $created = actingAs($owner)->postJson('/m/shopping/departments', ['name' => 'P4 unused pantry', 'icon' => 'package'])->assertOk();
    $dept = ShoppingDepartment::query()->findOrFail($created->json('id'));

    actingAs($owner)->deleteJson('/m/shopping/departments/'.$dept->id)->assertOk();
    expect(ShoppingDepartment::query()->find($dept->id))->toBeNull()
        ->and(InventoryCategory::query()->where('key', $dept->slug)->exists())->toBeFalse();

    actingAs($owner)->post('/m/inventory/categories', ['name' => 'P4 unused garden', 'icon' => 'sprout'])->assertRedirect();
    $cat = InventoryCategory::query()->where('name', 'P4 unused garden')->firstOrFail();
    actingAs($owner)->post('/m/inventory/categories/'.$cat->id.'/delete')->assertRedirect();
    expect(InventoryCategory::query()->find($cat->id))->toBeNull()
        ->and(ShoppingDepartment::query()->where('slug', $cat->key)->exists())->toBeFalse();
});

it('deletes an unused archived custom category', function () {
    [, $owner] = inventoryP4Family();
    $created = actingAs($owner)->postJson('/m/shopping/departments', ['name' => 'P4 archived unused', 'icon' => 'box'])->assertOk();
    $id = $created->json('id');
    actingAs($owner)->patchJson('/m/shopping/departments/'.$id, ['archived' => true])->assertOk();

    actingAs($owner)->deleteJson('/m/shopping/departments/'.$id)->assertOk();
    expect(ShoppingDepartment::query()->find($id))->toBeNull();
});

it('refuses to delete a referenced custom category and keeps product memories', function () {
    [$family, $owner] = inventoryP4Family();
    $created = actingAs($owner)->postJson('/m/shopping/departments', ['name' => 'P4 referenced sweets', 'icon' => 'candy'])->assertOk();
    $slug = $created->json('slug');
    $id = $created->json('id');
    $list = ShoppingList::create(['name' => 'Week', 'created_by' => $owner->id]);
    ShoppingItem::create(['shopping_list_id' => $list->id, 'name' => 'P4 candy', 'department' => $slug, 'created_by' => $owner->id]);
    ProductCategoryMemory::confirm('P4 candy', $slug, null, false, $owner);
    InventoryItem::create(['name' => 'P4 candy tin', 'quantity' => 1, 'unit' => 'pieces', 'category' => $slug, 'location' => 'pantry']);

    actingAs($owner)->deleteJson('/m/shopping/departments/'.$id)
        ->assertStatus(422)
        ->assertJsonPath('errors.department.0', fn ($message) => is_string($message) && str_contains($message, 'cannot be deleted'));
    expect(ShoppingDepartment::query()->find($id))->not->toBeNull()
        ->and(ShoppingItem::query()->where('name', 'P4 candy')->value('department'))->toBe($slug)
        ->and(InventoryProductMemory::query()->where('family_id', $family->id)->where('name_key', 'p4 candy')->value('category'))->toBe($slug)
        ->and(InventoryItem::query()->where('name', 'P4 candy tin')->value('category'))->toBe($slug);

    $cat = InventoryCategory::query()->where('key', $slug)->firstOrFail();
    actingAs($owner)->post('/m/inventory/categories/'.$cat->id.'/delete')->assertSessionHasErrors('department');
    expect(InventoryCategory::query()->find($cat->id))->not->toBeNull();
});

it('refuses built-in and other-family category deletion', function () {
    [$family, $owner, $member] = inventoryP4Family();
    $produce = ShoppingDepartment::query()->where('slug', 'produce')->firstOrFail();
    actingAs($owner)->deleteJson('/m/shopping/departments/'.$produce->id)->assertStatus(422);
    expect($produce->fresh())->not->toBeNull();

    $other = ShoppingDepartment::query()->where('slug', 'other')->firstOrFail();
    actingAs($owner)->deleteJson('/m/shopping/departments/'.$other->id)->assertStatus(422);

    $created = actingAs($owner)->postJson('/m/shopping/departments', ['name' => 'P4 member blocked', 'icon' => 'tag'])->assertOk();
    actingAs($member)->deleteJson('/m/shopping/departments/'.$created->json('id'))->assertForbidden();
    expect(ShoppingDepartment::query()->find($created->json('id')))->not->toBeNull();

    [$otherFamily, $otherOwner] = inventoryP4Family();
    actingAs($otherOwner)->deleteJson('/m/shopping/departments/'.$created->json('id'))->assertNotFound();
    expect(ShoppingDepartment::withoutGlobalScopes()->find($created->json('id'))->family_id)->toBe($family->id)
        ->and($otherFamily->id)->not->toBe($family->id);
});

it('keeps archive as the safe path for a used category', function () {
    [, $owner] = inventoryP4Family();
    actingAs($owner)->post('/m/inventory/categories', ['name' => 'P4 used archive', 'icon' => 'tag'])->assertRedirect();
    $cat = InventoryCategory::query()->where('name', 'P4 used archive')->firstOrFail();
    InventoryItem::create(['name' => 'P4 used item', 'quantity' => 1, 'unit' => 'pieces', 'category' => $cat->key]);

    actingAs($owner)->delete('/m/inventory/categories/'.$cat->id)->assertRedirect();
    expect(InventoryCategory::query()->find($cat->id)?->archived_at)->not->toBeNull()
        ->and(InventoryItem::query()->where('name', 'P4 used item')->value('category'))->toBe($cat->key);
});

it('shows a corrected mistaken registration separately from disposal', function () {
    [, $owner] = inventoryP4Family();
    $item = InventoryItem::create(['name' => 'P4 correction camera', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);
    $office = InventoryLocation::query()->where('key', 'office')->firstOrFail();
    InventoryAssets::register($product->fresh(), ['location_id' => $office->id, 'idempotency_key' => 'p4-camera'], $owner->id);
    $asset = InventoryAsset::query()->where('product_id', $product->id)->firstOrFail();
    InventoryAssets::correctRegistration($asset, $owner->id);
    $asset->refresh();

    expect($asset->status)->toBe('disposed')
        ->and($asset->archived_at)->not->toBeNull()
        ->and($asset->location_id)->toBeNull()
        ->and(InventoryAssets::presentationStatus($asset))->toBe('registration_reversed');

    actingAs($owner)->get('/m/inventory/assets/'.$asset->public_id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('asset.status', 'disposed')->where('asset.presentationStatus', 'registration_reversed'));
});

it('returns a Polish required message for a missing close reason', function () {
    [, $owner] = inventoryP4Family();
    $owner->update(['locale' => 'pl']);
    $item = InventoryItem::create(['name' => 'P4 close phone', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);
    $office = InventoryLocation::query()->where('key', 'office')->firstOrFail();
    InventoryAssets::register($product->fresh(), ['location_id' => $office->id, 'idempotency_key' => 'p4-phone'], $owner->id);
    $asset = InventoryAsset::query()->where('product_id', $product->id)->firstOrFail();

    actingAs($owner)->post('/m/inventory/assets/'.$asset->public_id.'/close', ['status' => 'disposed'])
        ->assertSessionHasErrors('reason');
    $message = session('errors')->first('reason');
    expect($message)->toContain('wymagane')
        ->and($message)->not->toContain('The reason field is required.');
});
