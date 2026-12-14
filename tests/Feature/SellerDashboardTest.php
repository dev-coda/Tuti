<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderProduct;
use App\Models\Product;
use App\Models\Tax;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'seller', 'guard_name' => 'web']);
});

it('includes a Tronex brand sales bucket on the seller dashboard', function () {
    Carbon::setTestNow(Carbon::parse('2026-07-29 15:00:00', 'America/Bogota'));

    $seller = User::factory()->create();
    $seller->assignRole('seller');
    $client = User::factory()->create();

    $tax = Tax::create(['name' => 'IVA dash', 'tax' => 0]);
    $vendor = Vendor::create([
        'name' => 'Tronex Vendor',
        'slug' => 'tronex-vendor-dash',
        'minimum_purchase' => 0,
        'active' => 1,
    ]);
    $tronexBrand = Brand::create([
        'name' => 'Tronex',
        'slug' => 'tronex-brand-dash',
        'vendor_id' => $vendor->id,
    ]);
    $gpBrand = Brand::create([
        'name' => 'Gp',
        'slug' => 'gp-brand-dash',
        'vendor_id' => $vendor->id,
    ]);

    // Outside Alcalina/Manganeso/Bombillos — previously untallied for brand Tronex.
    $pilasMoneda = Category::create(['name' => 'Pilas Moneda', 'slug' => 'pilas-moneda-dash']);

    $tronexProduct = Product::create([
        'name' => 'Pila Moneda Tronex',
        'description' => 'd',
        'short_description' => 'd',
        'sku' => 'TRONEX-COIN-1',
        'slug' => 'tronex-coin-dash',
        'active' => 1,
        'price' => 1000,
        'delivery_days' => 1,
        'discount' => 0,
        'quantity_min' => 1,
        'quantity_max' => 100,
        'step' => 1,
        'tax_id' => $tax->id,
        'brand_id' => $tronexBrand->id,
        'package_quantity' => 1,
    ]);
    $tronexProduct->categories()->attach($pilasMoneda->id);

    $gpProduct = Product::create([
        'name' => 'Pila Moneda GP',
        'description' => 'd',
        'short_description' => 'd',
        'sku' => 'GP-COIN-1',
        'slug' => 'gp-coin-dash',
        'active' => 1,
        'price' => 500,
        'delivery_days' => 1,
        'discount' => 0,
        'quantity_min' => 1,
        'quantity_max' => 100,
        'step' => 1,
        'tax_id' => $tax->id,
        'brand_id' => $gpBrand->id,
        'package_quantity' => 1,
    ]);
    $gpProduct->categories()->attach($pilasMoneda->id);

    $order = Order::create([
        'user_id' => $client->id,
        'seller_id' => $seller->id,
        'status_id' => Order::STATUS_PENDING,
        'total' => 3500,
        'discount' => 0,
    ]);

    OrderProduct::create([
        'order_id' => $order->id,
        'product_id' => $tronexProduct->id,
        'quantity' => 2,
        'price' => 1000,
        'discount' => 0,
        'package_quantity' => 1,
    ]);
    OrderProduct::create([
        'order_id' => $order->id,
        'product_id' => $gpProduct->id,
        'quantity' => 3,
        'price' => 500,
        'discount' => 0,
        'package_quantity' => 1,
    ]);

    actingAs($seller);

    $response = getJson(route('api.seller.dashboard', [
        'from_date' => '2026-07-29',
        'to_date' => '2026-07-29',
    ]));

    $response->assertOk();

    $buckets = collect($response->json('sales_buckets'));
    expect($buckets->pluck('label')->all())->toBe([
        'Alcalina',
        'Manganeso',
        'Encendedores',
        'Bombillos',
        'Tronex',
        'Otros',
        'Terceros',
    ]);

    $tronex = $buckets->firstWhere('label', 'Tronex');
    $otros = $buckets->firstWhere('label', 'Otros');

    expect((float) $tronex['total'])->toBe(2000.0)
        ->and((int) $tronex['quantity'])->toBe(2)
        ->and((float) $otros['total'])->toBe(1500.0)
        ->and((int) $otros['quantity'])->toBe(3);

    Carbon::setTestNow();
});

it('folds unclassified brands into Otros so buckets add up to ventas totales', function () {
    Carbon::setTestNow(Carbon::parse('2026-07-29 15:00:00', 'America/Bogota'));

    $seller = User::factory()->create();
    $seller->assignRole('seller');
    $client = User::factory()->create();

    $tax = Tax::create(['name' => 'IVA otros', 'tax' => 0]);
    $vendor = Vendor::create(['name' => 'Vendor otros', 'slug' => 'vendor-otros', 'minimum_purchase' => 0, 'active' => 1]);
    $brand = Brand::create(['name' => 'Marca Sin Clasificar', 'slug' => 'marca-sin-clasificar', 'vendor_id' => $vendor->id]);
    $category = Category::create(['name' => 'Categoria Neutra', 'slug' => 'categoria-neutra-otros']);
    $product = Product::create([
        'name' => 'Producto Sin Clasificar', 'description' => 'd', 'short_description' => 'd',
        'sku' => 'UNCLASS-1', 'slug' => 'producto-sin-clasificar', 'active' => 1, 'price' => 700,
        'delivery_days' => 1, 'discount' => 0, 'quantity_min' => 1, 'quantity_max' => 100, 'step' => 1,
        'tax_id' => $tax->id, 'brand_id' => $brand->id, 'package_quantity' => 1,
    ]);
    $product->categories()->attach($category->id);

    $order = Order::create(['user_id' => $client->id, 'seller_id' => $seller->id, 'status_id' => Order::STATUS_PENDING, 'total' => 700, 'discount' => 0]);
    OrderProduct::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 700, 'discount' => 0, 'package_quantity' => 1]);

    actingAs($seller);
    $response = getJson(route('api.seller.dashboard', ['from_date' => '2026-07-29', 'to_date' => '2026-07-29']));
    $response->assertOk();

    $buckets = collect($response->json('sales_buckets'));
    $otros = $buckets->firstWhere('label', 'Otros');
    expect((float) $otros['total'])->toBe(700.0)
        ->and((int) $otros['quantity'])->toBe(1)
        ->and((float) $buckets->sum(fn ($b) => (float) $b['total']))->toBe((float) $response->json('ventas_totales'));

    Carbon::setTestNow();
});

it('applies 19% IVA per line so buckets equal ventas and gifts stay out of sales', function () {
    Carbon::setTestNow(Carbon::parse('2026-07-29 15:00:00', 'America/Bogota'));

    $seller = User::factory()->create();
    $seller->assignRole('seller');
    $client = User::factory()->create();

    $tax = Tax::create(['name' => 'IVA 19 multi', 'tax' => 19]);
    $vendor = Vendor::create(['name' => 'Tronex Vendor Multi', 'slug' => 'tronex-vendor-multi', 'minimum_purchase' => 0, 'active' => 1]);
    $tronexBrand = Brand::create(['name' => 'Tronex', 'slug' => 'tronex-multi', 'vendor_id' => $vendor->id]);
    $gpBrand = Brand::create(['name' => 'Gp', 'slug' => 'gp-multi', 'vendor_id' => $vendor->id]);
    $alcalina = Category::create(['name' => 'Alcalinas Tronex', 'slug' => 'alcalinas-tronex-multi']);
    $misc = Category::create(['name' => 'Pilas Moneda', 'slug' => 'pilas-moneda-multi']);

    $alcalinaProduct = Product::create([
        'name' => 'Alcalina IVA', 'description' => 'd', 'short_description' => 'd',
        'sku' => 'ALC-IVA-1', 'slug' => 'alc-iva-multi', 'active' => 1, 'price' => 333,
        'delivery_days' => 1, 'discount' => 0, 'quantity_min' => 1, 'quantity_max' => 100, 'step' => 1,
        'tax_id' => $tax->id, 'brand_id' => $tronexBrand->id, 'package_quantity' => 1,
        'calculate_package_price' => false,
    ]);
    $alcalinaProduct->categories()->attach($alcalina->id);

    $tronexProduct = Product::create([
        'name' => 'Tronex IVA', 'description' => 'd', 'short_description' => 'd',
        'sku' => 'TRX-IVA-1', 'slug' => 'trx-iva-multi', 'active' => 1, 'price' => 1000,
        'delivery_days' => 1, 'discount' => 0, 'quantity_min' => 1, 'quantity_max' => 100, 'step' => 1,
        'tax_id' => $tax->id, 'brand_id' => $tronexBrand->id, 'package_quantity' => 1,
        'calculate_package_price' => false,
    ]);
    $tronexProduct->categories()->attach($misc->id);

    $otrosProduct = Product::create([
        'name' => 'GP IVA', 'description' => 'd', 'short_description' => 'd',
        'sku' => 'GP-IVA-1', 'slug' => 'gp-iva-multi', 'active' => 1, 'price' => 500,
        'delivery_days' => 1, 'discount' => 0, 'quantity_min' => 1, 'quantity_max' => 100, 'step' => 1,
        'tax_id' => $tax->id, 'brand_id' => $gpBrand->id, 'package_quantity' => 1,
        'calculate_package_price' => false,
    ]);
    $otrosProduct->categories()->attach($misc->id);

    $giftProduct = Product::create([
        'name' => 'Gift IVA', 'description' => 'd', 'short_description' => 'd',
        'sku' => 'GIFT-IVA-1', 'slug' => 'gift-iva-multi', 'active' => 1, 'price' => 0,
        'delivery_days' => 1, 'discount' => 0, 'quantity_min' => 1, 'quantity_max' => 100, 'step' => 1,
        'tax_id' => $tax->id, 'brand_id' => $tronexBrand->id, 'package_quantity' => 1,
        'calculate_package_price' => false,
    ]);
    $giftProduct->categories()->attach($misc->id);

    $order = Order::create([
        'user_id' => $client->id,
        'seller_id' => $seller->id,
        'status_id' => Order::STATUS_PENDING,
        'total' => 1,
        'discount' => 0,
    ]);

    OrderProduct::create([
        'order_id' => $order->id, 'product_id' => $alcalinaProduct->id,
        'quantity' => 3, 'price' => 333, 'discount' => 0, 'package_quantity' => 1,
    ]);
    OrderProduct::create([
        'order_id' => $order->id, 'product_id' => $tronexProduct->id,
        'quantity' => 1, 'price' => 1000, 'discount' => 0, 'percentage' => 10, 'package_quantity' => 1,
    ]);
    OrderProduct::create([
        'order_id' => $order->id, 'product_id' => $otrosProduct->id,
        'quantity' => 2, 'price' => 500, 'discount' => 0, 'package_quantity' => 1,
    ]);
    OrderProduct::create([
        'order_id' => $order->id, 'product_id' => $giftProduct->id,
        'quantity' => 5, 'price' => 0, 'discount' => 0, 'package_quantity' => 1,
        'is_bonification' => true,
    ]);

    // 333*3=999 → 1188.81; 900*1.19=1071; 1000*1.19=1190
    $expectedAlcalina = 1188.81;
    $expectedTronex = 1071.0;
    $expectedOtros = 1190.0;
    $expectedVentas = round($expectedAlcalina + $expectedTronex + $expectedOtros, 2);

    actingAs($seller);
    $response = getJson(route('api.seller.dashboard', [
        'from_date' => '2026-07-29',
        'to_date' => '2026-07-29',
    ]));

    $response->assertOk();
    $buckets = collect($response->json('sales_buckets'));
    $alcalinaBucket = $buckets->firstWhere('label', 'Alcalina');
    $tronexBucket = $buckets->firstWhere('label', 'Tronex');
    $otrosBucket = $buckets->firstWhere('label', 'Otros');

    expect((float) $response->json('ventas_totales'))->toBe($expectedVentas)
        ->and((float) $alcalinaBucket['total'])->toBe($expectedAlcalina)
        ->and((float) $tronexBucket['total'])->toBe($expectedTronex)
        ->and((float) $otrosBucket['total'])->toBe($expectedOtros)
        ->and((int) $tronexBucket['quantity'])->toBe(1)
        ->and((float) $buckets->sum(fn ($b) => (float) $b['total']))->toBe($expectedVentas)
        ->and(Order::lineNetWithTax($order->products()->where('product_id', $alcalinaProduct->id)->first()->load('product.tax')))
        ->toBe($expectedAlcalina);

    Carbon::setTestNow();
});

it('opens the seller report to admins and keeps every bucket on the same IVA basis', function () {
    Carbon::setTestNow(Carbon::parse('2026-07-29 15:00:00', 'America/Bogota'));
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

    $seller = User::factory()->create();
    $seller->assignRole('seller');
    $otherSeller = User::factory()->create();
    $otherSeller->assignRole('seller');
    $admin = User::factory()->create();
    $admin->assignRole('admin');
    $client = User::factory()->create();

    $tax = Tax::create(['name' => 'IVA 19', 'tax' => 19]);
    $vendor = Vendor::create(['name' => 'Tronex Vendor IVA', 'slug' => 'tronex-vendor-iva', 'minimum_purchase' => 0, 'active' => 1]);
    $brand = Brand::create(['name' => 'Tronex', 'slug' => 'tronex-iva', 'vendor_id' => $vendor->id]);
    $category = Category::create(['name' => 'Pilas Moneda', 'slug' => 'pilas-moneda-iva']);
    $product = Product::create([
        'name' => 'Pila IVA', 'description' => 'd', 'short_description' => 'd',
        'sku' => 'IVA-1', 'slug' => 'pila-iva', 'active' => 1, 'price' => 1000,
        'delivery_days' => 1, 'discount' => 0, 'quantity_min' => 1, 'quantity_max' => 100, 'step' => 1,
        'tax_id' => $tax->id, 'brand_id' => $brand->id, 'package_quantity' => 1,
        'calculate_package_price' => false,
    ]);
    $product->categories()->attach($category->id);

    $order = Order::create([
        'user_id' => $client->id,
        'seller_id' => $seller->id,
        'status_id' => Order::STATUS_PENDING,
        'total' => 1,
        'discount' => 0,
    ]);
    OrderProduct::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 2,
        'price' => 1000,
        'discount' => 0,
        'percentage' => 10,
        'package_quantity' => 1,
    ]);

    actingAs($otherSeller)
        ->getJson(route('api.seller.dashboard', ['from_date' => '2026-07-29', 'to_date' => '2026-07-29']))
        ->assertOk()
        ->assertJsonPath('total_pedidos', 0);

    $response = actingAs($admin)->getJson(route('api.seller.dashboard', [
        'from_date' => '2026-07-29',
        'to_date' => '2026-07-29',
    ]));

    $response->assertOk();
    $buckets = collect($response->json('sales_buckets'));
    $tronex = $buckets->firstWhere('label', 'Tronex');

    expect($response->json('total_pedidos'))->toBe(1)
        ->and((float) $response->json('ventas_totales'))->toBe(2142.0)
        ->and((float) $tronex['total'])->toBe(2142.0)
        ->and((float) $buckets->sum(fn ($bucket) => (float) $bucket['total']))->toBe(2142.0);

    Carbon::setTestNow();
});
