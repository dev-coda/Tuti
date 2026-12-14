<?php

use App\Models\Brand;
use App\Models\City;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\State;
use App\Models\Tax;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

it('defaults the autonomous minimum purchase amount to 100000', function () {
    expect(Setting::autonomousMinimumPurchaseAmount())->toBe(100000.0);
});

it('reads the configured autonomous minimum purchase amount', function () {
    Setting::updateOrCreate(
        ['key' => 'autonomous_min_amount'],
        ['name' => 'Mínimo autónomo', 'value' => '250000', 'show' => false]
    );

    expect(Setting::autonomousMinimumPurchaseAmount())->toBe(250000.0);
});

it('falls back to legacy fv_min_amount when autonomous key is missing', function () {
    Setting::query()->where('key', 'autonomous_min_amount')->delete();
    \Illuminate\Support\Facades\Cache::forget('setting_autonomous_min_amount');
    \Illuminate\Support\Facades\Cache::forget('setting_fv_min_amount');

    Setting::updateOrCreate(
        ['key' => 'fv_min_amount'],
        ['name' => 'Mínimo FV', 'value' => '175000', 'show' => false]
    );

    expect(Setting::autonomousMinimumPurchaseAmount())->toBe(175000.0);
});

function autonomousMinCheckoutFixtures(int $productPrice = 10_000): array
{
    Setting::updateOrCreate(['key' => 'inventory_enabled'], ['name' => 'inv', 'value' => '0', 'show' => false]);
    Setting::updateOrCreate(['key' => 'min_amount'], ['name' => 'min', 'value' => '0', 'show' => false]);
    Setting::updateOrCreate(
        ['key' => 'autonomous_min_amount'],
        ['name' => 'Mínimo autónomo', 'value' => '100000', 'show' => false]
    );

    $state = State::create(['name' => 'Antioquia Aut Min']);
    $city = City::create(['name' => 'Medellín Aut Min', 'state_id' => $state->id, 'active' => true, 'is_preferred' => true]);

    $tax = Tax::create(['name' => 'IVA aut min', 'tax' => 0]);
    $vendor = Vendor::create(['name' => 'V aut min', 'slug' => 'v-aut-min', 'minimum_purchase' => 0, 'active' => 1]);
    $brand = Brand::create(['name' => 'B aut min', 'slug' => 'b-aut-min', 'vendor_id' => $vendor->id]);
    $product = Product::create([
        'name' => 'Aut min product',
        'description' => 'd',
        'short_description' => 'd',
        'sku' => 'AUT-MIN-1',
        'slug' => 'aut-min-1',
        'active' => 1,
        'price' => $productPrice,
        'delivery_days' => 1,
        'discount' => 0,
        'quantity_min' => 1,
        'quantity_max' => 100,
        'step' => 1,
        'tax_id' => $tax->id,
        'brand_id' => $brand->id,
        'package_quantity' => 1,
    ]);

    return compact('city', 'product');
}

it('blocks autonomous client checkout below the autonomous minimum', function () {
    ['city' => $city, 'product' => $product] = autonomousMinCheckoutFixtures();

    $client = User::factory()->create(['city_id' => $city->id]);
    $zone = Zone::create([
        'user_id' => $client->id,
        'route' => 'R-AUT',
        'zone' => '933',
        'day' => '1',
        'address' => 'Calle Autonomo',
        'code' => 'AUT-1',
    ]);

    session()->put('cart', [
        ['product_id' => $product->id, 'quantity' => 1, 'variation_id' => null],
    ]);

    actingAs($client)
        ->post(route('cart.process'), [
            'zone_id' => $zone->id,
            'delivery_method' => Order::DELIVERY_METHOD_TRONEX,
            'observations' => '',
        ])
        ->assertSessionHas('error');

    expect((string) session('error'))->toContain('pedidos autónomos')
        ->and(Order::query()->count())->toBe(0);
});

it('allows seller-placed RUTA checkout below the autonomous minimum', function () {
    Role::firstOrCreate(['name' => 'seller', 'guard_name' => 'web']);
    ['city' => $city, 'product' => $product] = autonomousMinCheckoutFixtures();

    $seller = User::factory()->create(['city_id' => $city->id]);
    $seller->assignRole('seller');
    $client = User::factory()->create(['city_id' => $city->id]);
    $zone = Zone::create([
        'user_id' => $client->id,
        'route' => 'R-RUTA',
        'zone' => '933',
        'day' => '1',
        'address' => 'Calle Ruta',
        'code' => 'RUTA-1',
    ]);

    actingAs($seller)
        ->withSession([
            'user_id' => $client->id,
            'cart' => [
                ['product_id' => $product->id, 'quantity' => 1, 'variation_id' => null],
            ],
        ])
        ->post(route('cart.process'), [
            'zone_id' => $zone->id,
            'delivery_method' => Order::DELIVERY_METHOD_TRONEX,
            'observations' => '',
        ])
        ->assertSessionMissing('error');

    $order = Order::query()->first();
    expect($order)->not->toBeNull()
        ->and($order->seller_id)->toBe($seller->id)
        ->and($order->user_id)->toBe($client->id);
});
