<?php

use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\VolumeDiscount;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

function directDiscountAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

it('finds product references by SKU when creating a discount', function () {
    $admin = directDiscountAdmin();
    $product = Product::factory()->create([
        'name' => 'Alimento Hill\'s "Adult"',
        'sku' => 'REF-77881',
        'active' => true,
    ]);

    actingAs($admin)
        ->getJson(route('promociones.elements', ['type' => 'products', 'search' => 'REF-77881']))
        ->assertOk()
        ->assertJsonFragment([
            'id' => $product->id,
            'name' => 'Alimento Hill\'s "Adult"',
            'description' => 'Referencia: REF-77881',
        ]);
});

it('applies a direct discount to selected references and shows the discount tag', function () {
    Setting::updateOrCreate(
        ['key' => 'auto_tag_descuento_enabled'],
        ['name' => 'Auto tag descuento', 'value' => '1', 'show' => false]
    );
    Cache::forget('setting_auto_tag_descuento_enabled');

    $admin = directDiscountAdmin();
    $product = Product::factory()->create([
        'discount' => 0,
        'discount_type' => 'percentage',
        'active' => true,
    ]);

    actingAs($admin)
        ->post(route('promociones.descuento-directo.store'), [
            'discount' => 12,
            'discount_type' => 'percentage',
            'product_ids' => json_encode([$product->id]),
        ])
        ->assertRedirect(route('promociones.descuento-directo'));

    $product->refresh();
    expect((int) $product->discount)->toBe(12);
    expect($product->discount_type)->toBe('percentage');

    $tag = collect($product->fresh()->load('brand.vendor', 'bonifications')->getActiveTags())
        ->firstWhere('type', 'auto_descuento');

    expect($tag)->not->toBeNull();
    expect($tag['content'])->toBe('-12%');
});

it('accepts a JSON reference list when creating a volume discount', function () {
    $admin = directDiscountAdmin();
    $product = Product::factory()->create(['active' => true]);

    actingAs($admin)
        ->post(route('volume-discounts.store'), [
            'name' => 'Volumen referencias',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'min_quantity' => 2,
            'applies_to' => 'products',
            'applies_to_ids' => json_encode([$product->id]),
            'valid_from' => now()->subMinute()->format('Y-m-d H:i:s'),
            'valid_to' => now()->addMonth()->format('Y-m-d H:i:s'),
            'active' => 1,
        ])
        ->assertRedirect(route('promociones.descuento-volumen'));

    $discount = VolumeDiscount::query()->where('name', 'Volumen referencias')->first();
    expect($discount)->not->toBeNull();
    expect($discount->applies_to_ids)->toBe([$product->id]);
    expect($discount->products->pluck('id')->all())->toBe([$product->id]);
});
