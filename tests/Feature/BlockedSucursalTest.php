<?php

use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Zone;
use App\Repositories\UserRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'seller', 'guard_name' => 'web']);

    config(['microsoft.resource' => 'https://dynamics.test']);

    Setting::updateOrCreate(
        ['key' => 'microsoft_token'],
        ['name' => 'Microsoft token', 'value' => 'test-token', 'show' => false]
    );
});

function blockedSucursal(string $code, string $locked = ''): array
{
    return [
        'code' => $code,
        'zone' => '933',
        'route' => '1234',
        'day' => 'LUNES',
        'address' => 'Calle '.$code,
        'name' => 'Cliente '.$code,
        'locked' => $locked,
    ];
}

it('calls getRuterosAll and keeps only sucursales whose Locked field is empty', function () {
    Http::fake([
        'https://dynamics.test*' => Http::response(fakeGetRuterosSoap([
            blockedSucursal('OPEN', ''),
            blockedSucursal('LOCKED', 'Cartera'),
        ])),
    ]);

    $user = User::factory()->create([
        'document' => '900111222',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    $result = UserRepository::syncUserRuteroData($user);

    expect($result['synced'])->toBeTrue()
        ->and($result['failure'])->toBeNull()
        ->and($user->fresh()->all_sucursales_blocked)->toBeFalse();

    $codes = $user->zones()->pluck('code')->all();
    expect($codes)->toBe(['OPEN']);

    Http::assertSent(function ($request) {
        $action = $request->header('SOAPAction')[0] ?? '';
        $body = $request->body();

        return $action === 'http://tempuri.org/DWSSalesForce/getRuterosAll'
            && str_contains($body, '<tem:getRuterosAll>')
            && str_contains($body, '<tem:_getRuterosAll>')
            && ! str_contains($body, '<tem:getRuteros>')
            && ! str_contains($body, '<tem:_getRuteros>');
    });
});

it('ignores a locked sucursal even when an order still points at that zone', function () {
    Http::fake([
        'https://dynamics.test*' => Http::response(fakeGetRuterosSoap([
            blockedSucursal('KEEP', ''),
            blockedSucursal('HOLD', 'Si'),
        ])),
    ]);

    $user = User::factory()->create([
        'document' => '900111333',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    $held = Zone::create([
        'user_id' => $user->id,
        'route' => '1234',
        'zone' => '933',
        'day' => 'LUNES',
        'address' => 'Calle HOLD',
        'code' => 'HOLD',
    ]);

    Order::create([
        'user_id' => $user->id,
        'total' => 10000,
        'discount' => 0,
        'status_id' => Order::STATUS_DRAFT,
        'zone_id' => $held->id,
        'zone_snapshot' => [
            'id' => $held->id,
            'code' => 'HOLD',
            'route' => '1234',
            'zone' => '933',
            'day' => 'LUNES',
            'address' => 'Calle HOLD',
        ],
        'delivery_method' => Order::DELIVERY_METHOD_TRONEX,
        'shipping_provider' => Order::SHIPPING_PROVIDER_TRONEX,
    ]);

    UserRepository::syncUserRuteroData($user);

    $held->refresh();
    expect($held->is_blocked)->toBeTrue()
        ->and($user->fresh()->selectableSucursales()->pluck('code')->all())->toBe(['KEEP']);
});

it('tells the seller when every sucursal is blocked', function () {
    Http::fake([
        'https://dynamics.test*' => Http::response(fakeGetRuterosSoap([
            blockedSucursal('BLOCKED', 'Cartera'),
        ])),
    ]);

    $seller = User::factory()->create(['zone' => '933']);
    $seller->assignRole('seller');

    $client = User::factory()->create([
        'document' => '900111444',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    Zone::create([
        'user_id' => $client->id,
        'route' => '1234',
        'zone' => '933',
        'day' => 'LUNES',
        'address' => 'Calle vieja',
        'code' => 'OLD',
    ]);

    $this->actingAs($seller)
        ->post(route('seller.setclient'), ['document' => '900111444'])
        ->assertRedirect(route('cart'))
        ->assertSessionHas('warning', UserRepository::BLOCKED_SUCURSAL_MESSAGE)
        ->assertSessionMissing('success');

    $client->refresh();
    expect($client->all_sucursales_blocked)->toBeTrue()
        ->and($client->hasOnlyBlockedSucursales())->toBeTrue()
        ->and($client->zones()->count())->toBe(0);
});

it('does not open a new client when the only sucursal is blocked', function () {
    Http::fake([
        'https://dynamics.test*' => Http::response(fakeGetRuterosSoap([
            blockedSucursal('BLOCKED', 'Cartera'),
        ])),
    ]);

    $seller = User::factory()->create();
    $seller->assignRole('seller');

    $this->actingAs($seller)
        ->from(route('home'))
        ->post(route('seller.setclient'), ['document' => '900111555'])
        ->assertRedirect(route('home'))
        ->assertSessionHas('warning', UserRepository::BLOCKED_SUCURSAL_MESSAGE);

    expect(User::where('document', '900111555')->exists())->toBeFalse();
});
