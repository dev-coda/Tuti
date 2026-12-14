<?php

use App\Models\Brand;
use App\Models\City;
use App\Models\Product;
use App\Models\ProductInventory;
use App\Models\Setting;
use App\Models\State;
use App\Models\SupervisorRoute;
use App\Models\Tax;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'seller', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'supervisor', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'supernumerario', 'guard_name' => 'web']);
});

function catalogCity(string $name): City
{
    $state = State::create(['name' => 'Departamento '.$name]);

    return City::create([
        'name' => $name,
        'state_id' => $state->id,
        'active' => true,
        'is_preferred' => true,
    ]);
}

it('shows Cucuta stock to a user domiciled in Cucuta even when the profile zone is Medellin', function () {
    $cucuta = catalogCity('Cúcuta');
    $user = User::factory()->create([
        'zone' => '102',
        'city_id' => $cucuta->id,
    ]);

    expect($user->catalogBodegaCode())->toBe('CU00');
});

it('uses a supervisor Cucuta route instead of a Medellin profile zone', function () {
    $supervisor = User::factory()->create(['zone' => '102']);
    $supervisor->assignRole('supervisor');

    SupervisorRoute::create([
        'user_id' => $supervisor->id,
        'zone' => '409',
        'route' => '',
    ]);

    expect($supervisor->fresh()->catalogBodegaCode())->toBe('CU00');
});

it('uses the supernumerario assigned zone warehouse before the domicile city', function () {
    $medellin = catalogCity('Medellín');
    $staff = User::factory()->create([
        'zone' => '409',
        'covers_all_zones' => false,
        'city_id' => $medellin->id,
    ]);
    $staff->assignRole('supernumerario');

    expect($staff->fresh()->catalogBodegaCode())->toBe('CU00');
});

it('uses the client delivery zone before a stale users.zone', function () {
    $client = User::factory()->create(['zone' => '102']);
    Zone::create([
        'user_id' => $client->id,
        'zone' => '409',
        'route' => 'R1',
        'day' => '1',
        'address' => 'Calle 10',
        'code' => 'CU-1',
    ]);

    expect($client->fresh()->catalogBodegaCode())->toBe('CU00');
});

it('renders the product page with the domicile warehouse stock', function () {
    Setting::updateOrCreate(
        ['key' => 'inventory_enabled'],
        ['name' => 'Inventario', 'value' => '1', 'show' => false]
    );
    Setting::updateOrCreate(
        ['key' => 'global_minimum_inventory'],
        ['name' => 'Minimo', 'value' => '0', 'show' => false]
    );

    $cucuta = catalogCity('Cúcuta');
    $user = User::factory()->create([
        'zone' => '102',
        'city_id' => $cucuta->id,
    ]);

    $tax = Tax::create(['name' => 'IVA bodega', 'tax' => 0]);
    $vendor = Vendor::create([
        'name' => 'Vendor bodega',
        'slug' => 'vendor-bodega',
        'minimum_purchase' => 0,
        'active' => 1,
    ]);
    $brand = Brand::create([
        'name' => 'Marca bodega',
        'slug' => 'marca-bodega',
        'vendor_id' => $vendor->id,
        'active' => 1,
    ]);
    $product = Product::create([
        'name' => 'Pila Cucuta',
        'description' => 'd',
        'short_description' => 'd',
        'sku' => 'SKU-CUCUTA',
        'slug' => 'pila-cucuta',
        'active' => 1,
        'price' => 1000,
        'delivery_days' => 1,
        'discount' => 0,
        'quantity_min' => 1,
        'quantity_max' => 100,
        'step' => 1,
        'tax_id' => $tax->id,
        'brand_id' => $brand->id,
        'package_quantity' => 1,
    ]);

    ProductInventory::create([
        'product_id' => $product->id,
        'bodega_code' => 'CU00',
        'available' => 80,
        'physical' => 80,
        'reserved' => 0,
    ]);
    ProductInventory::create([
        'product_id' => $product->id,
        'bodega_code' => 'MDTAT',
        'available' => 12,
        'physical' => 12,
        'reserved' => 0,
    ]);

    actingAs($user)
        ->get(route('product', $product->slug))
        ->assertOk()
        ->assertSee('80 unidades')
        ->assertDontSee('12 unidades');
});

it('hides Medellin inventory numbers from guests and asks them to register', function () {
    $this->withoutVite();

    Setting::updateOrCreate(
        ['key' => 'inventory_enabled'],
        ['name' => 'Inventario', 'value' => '1', 'show' => false]
    );
    Setting::updateOrCreate(
        ['key' => 'global_minimum_inventory'],
        ['name' => 'Minimo', 'value' => '0', 'show' => false]
    );

    $tax = Tax::create(['name' => 'IVA guest', 'tax' => 0]);
    $vendor = Vendor::create([
        'name' => 'Vendor guest',
        'slug' => 'vendor-guest',
        'minimum_purchase' => 0,
        'active' => 1,
    ]);
    $brand = Brand::create([
        'name' => 'Marca guest',
        'slug' => 'marca-guest',
        'vendor_id' => $vendor->id,
        'active' => 1,
    ]);
    $product = Product::create([
        'name' => 'Pila Medellin',
        'description' => 'd',
        'short_description' => 'd',
        'sku' => 'SKU-MEDELLIN-GUEST',
        'slug' => 'pila-medellin-guest',
        'active' => 1,
        'price' => 1000,
        'delivery_days' => 1,
        'discount' => 0,
        'quantity_min' => 1,
        'quantity_max' => 100,
        'step' => 1,
        'tax_id' => $tax->id,
        'brand_id' => $brand->id,
        'package_quantity' => 1,
    ]);
    ProductInventory::create([
        'product_id' => $product->id,
        'bodega_code' => 'MDTAT',
        'available' => 12,
        'physical' => 12,
        'reserved' => 0,
    ]);

    $product = $product->fresh(['items', 'images', 'brand.vendor', 'bonifications', 'categories']);

    $this->get(route('product', $product->slug))
        ->assertOk()
        ->assertSee('Registrate para conocer disponibilidad')
        ->assertDontSee('12 unidades')
        ->assertDontSee('Inventario: 12')
        ->assertDontSee('data-orderable-stock="12"', false);

    $this->blade('<x-product :product="$product" />', ['product' => $product])
        ->assertSee('Registrate para conocer disponibilidad')
        ->assertDontSee('Inventario:');

    $medellin = catalogCity('Medellín');
    $user = User::factory()->create([
        'zone' => '102',
        'city_id' => $medellin->id,
    ]);

    actingAs($user)
        ->get(route('product', $product->slug))
        ->assertOk()
        ->assertSee('12 unidades')
        ->assertDontSee('Registrate para conocer disponibilidad');
});

it('sends guests who add to cart to the login page with a registration toast', function () {
    $this->withoutVite();

    $tax = Tax::create(['name' => 'IVA cart', 'tax' => 0]);
    $vendor = Vendor::create([
        'name' => 'Vendor cart',
        'slug' => 'vendor-cart',
        'minimum_purchase' => 0,
        'active' => 1,
    ]);
    $brand = Brand::create([
        'name' => 'Marca cart',
        'slug' => 'marca-cart',
        'vendor_id' => $vendor->id,
        'active' => 1,
    ]);
    $product = Product::create([
        'name' => 'Pila carrito',
        'description' => 'd',
        'short_description' => 'd',
        'sku' => 'SKU-CART-GUEST',
        'slug' => 'pila-carrito-guest',
        'active' => 1,
        'price' => 1000,
        'delivery_days' => 1,
        'discount' => 0,
        'quantity_min' => 1,
        'quantity_max' => 100,
        'step' => 1,
        'tax_id' => $tax->id,
        'brand_id' => $brand->id,
        'package_quantity' => 1,
    ]);

    $this->postJson(route('cart.add', $product), ['quantity' => 1])
        ->assertUnauthorized()
        ->assertJsonPath('redirect', route('form'))
        ->assertJsonPath('message', 'Para agregar productos al carrito debes ser comerciante o tendero y estar registrado.');

    $this->post(route('cart.add', $product), ['quantity' => 1])
        ->assertRedirect(route('form'));

    expect(session('cart'))->toBeNull();

    $this->get(route('form'))
        ->assertOk()
        ->assertSee('Para agregar productos al carrito debes ser comerciante o tendero y estar registrado.', false);
});
