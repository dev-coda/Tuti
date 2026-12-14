<?php

use App\Models\ClientDataUpdateRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\Zone;
use App\Services\ClientDataUpdateDynamicsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function dataUpdateAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function dataUpdateRequest(array $overrides = []): ClientDataUpdateRequest
{
    $client = User::factory()->create([
        'name' => 'Cliente Original',
        'document' => '901234567',
        'business_name' => 'Tienda Original',
        'phone' => '6011111111',
        'email' => fake()->unique()->safeEmail(),
    ]);

    $zone = Zone::create([
        'user_id' => $client->id,
        'zone' => '301',
        'route' => 'R100',
        'day' => '1',
        'address' => 'Calle vieja',
        'code' => 'CR-901',
    ]);

    return ClientDataUpdateRequest::create(array_merge([
        'user_id' => $client->id,
        'zone_id' => $zone->id,
        'document' => '901234567',
        'name' => 'Cliente Nuevo',
        'business_name' => 'Tienda Nueva',
        'email' => 'nuevo@example.com',
        'phone' => '6012222222',
        'mobile_phone' => '3002222222',
        'whatsapp' => '',
        'address' => 'Calle 99',
        'city_name' => '05001',
        'zone_code' => '301',
        'route' => 'R100',
        'day' => '1',
        'previous_data' => [
            'document' => '901234567',
            'name' => 'Cliente Original',
            'phone' => '6011111111',
            'address' => 'Calle vieja',
        ],
    ], $overrides));
}

function fakeDynamicsToken(): void
{
    config([
        'microsoft.resource' => 'https://dynamics.test/',
        'services.fv.company' => 'TRX',
    ]);

    Setting::updateOrCreate(
        ['key' => 'microsoft_token'],
        ['name' => 'Microsoft Token', 'value' => 'test-token', 'show' => false]
    );
}

it('builds a modifyCustRutero payload with the current document and a dane city code', function () {
    $request = dataUpdateRequest([
        'document' => '800999888',
        'whatsapp' => null,
    ]);

    $fields = app(ClientDataUpdateDynamicsService::class)->fieldsFor($request);

    expect($fields['nit'])->toBe('901234567')
        ->and($fields['city'])->toBe('05001')
        ->and($fields['idZone'])->toBe('301')
        ->and($fields['routeZone'])->toBe('R100')
        ->and($fields)->not->toHaveKey('whatsapp');

    $xml = app(ClientDataUpdateDynamicsService::class)->buildXml($fields);

    expect($xml)->toContain('<tem:modifyCustRutero>')
        ->toContain('<dat:Company>TRX</dat:Company>')
        ->toContain('<dyn:nit>901234567</dyn:nit>')
        ->toContain('<dyn:email>nuevo@example.com</dyn:email>')
        ->and(strpos($xml, '<dyn:city>'))->toBeLessThan(strpos($xml, '<dyn:nit>'))
        ->and($xml)->not->toContain('<dyn:whatsapp>');
});

it('downloads the filtered requests as csv and marks them downloaded', function () {
    $admin = dataUpdateAdmin();
    $included = dataUpdateRequest();
    dataUpdateRequest([
        'document' => '111',
        'user_id' => $included->user_id,
        'zone_id' => $included->zone_id,
    ]);

    $response = actingAs($admin)->get(route('admin.client-data-update-requests.export', ['q' => '901234567']));

    $response->assertOk();
    $csv = $response->streamedContent();

    expect($csv)->toContain('901234567')
        ->toContain('CR-901')
        ->toContain('Cliente Nuevo')
        ->not->toContain(';111;');

    expect($included->fresh()->downloaded_at)->not->toBeNull()
        ->and($included->fresh()->statusLabel())->toBe('Descargado');
});

it('downloads only the checkbox-selected requests as csv', function () {
    $admin = dataUpdateAdmin();
    $selected = dataUpdateRequest(['document' => '901234567']);
    $other = dataUpdateRequest([
        'document' => '222333444',
        'user_id' => $selected->user_id,
        'zone_id' => $selected->zone_id,
    ]);

    $response = actingAs($admin)->get(route('admin.client-data-update-requests.export', [
        'ids' => [$selected->id],
    ]));

    $response->assertOk();
    $csv = $response->streamedContent();

    expect($csv)->toContain('901234567')
        ->not->toContain('222333444');

    expect($selected->fresh()->downloaded_at)->not->toBeNull()
        ->and($other->fresh()->downloaded_at)->toBeNull();
});

it('loads selected requests into dynamics and copies the new contact data locally', function () {
    fakeDynamicsToken();
    $admin = dataUpdateAdmin();
    $request = dataUpdateRequest();

    Http::fake([
        'https://dynamics.test/*' => Http::response(
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><modifyCustRuteroResponse><result><modifyCustRuteroResult>OK</modifyCustRuteroResult></result></modifyCustRuteroResponse></s:Body></s:Envelope>',
            200
        ),
    ]);

    actingAs($admin)
        ->post(route('admin.client-data-update-requests.load'), ['ids' => [$request->id]])
        ->assertRedirect()
        ->assertSessionHas('success');

    Http::assertSent(function ($sent) {
        return $sent->hasHeader('SOAPAction', 'http://tempuri.org/DWSSalesForce/modifyCustRutero')
            && str_contains($sent->body(), '<dyn:phone>6012222222</dyn:phone>')
            && str_contains($sent->body(), '<dyn:nit>901234567</dyn:nit>');
    });

    $request->refresh();
    expect($request->dynamics_status)->toBe(ClientDataUpdateRequest::DYNAMICS_LOADED)
        ->and($request->dynamics_loaded_by)->toBe($admin->id)
        ->and($request->client->fresh()->phone)->toBe('6012222222')
        ->and($request->client->fresh()->email)->toBe('nuevo@example.com')
        ->and($request->zone->fresh()->address)->toBe('Calle 99')
        ->and($request->client->fresh()->document)->toBe('901234567');
});

it('records a dynamics failure and leaves the local client unchanged', function () {
    fakeDynamicsToken();
    $admin = dataUpdateAdmin();
    $request = dataUpdateRequest();

    Http::fake([
        'https://dynamics.test/*' => Http::response(
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><modifyCustRuteroResponse><result><modifyCustRuteroResult>Cliente no existe</modifyCustRuteroResult></result></modifyCustRuteroResponse></s:Body></s:Envelope>',
            200
        ),
    ]);

    actingAs($admin)
        ->post(route('admin.client-data-update-requests.load'), ['ids' => [$request->id]])
        ->assertRedirect()
        ->assertSessionHas('error');

    $request->refresh();
    expect($request->dynamics_status)->toBe(ClientDataUpdateRequest::DYNAMICS_FAILED)
        ->and($request->dynamics_message)->toContain('Cliente no existe')
        ->and($request->client->fresh()->phone)->toBe('6011111111');
});

it('skips requests that were already loaded into dynamics', function () {
    fakeDynamicsToken();
    $admin = dataUpdateAdmin();
    $loaded = dataUpdateRequest(['dynamics_status' => ClientDataUpdateRequest::DYNAMICS_LOADED]);
    $pending = dataUpdateRequest();

    Http::fake([
        'https://dynamics.test/*' => Http::response(
            '<modifyCustRuteroResult>OK</modifyCustRuteroResult>',
            200
        ),
    ]);

    actingAs($admin)
        ->post(route('admin.client-data-update-requests.load'), ['ids' => [$loaded->id, $pending->id]])
        ->assertSessionHas('success');

    Http::assertSentCount(1);
    expect($pending->fresh()->dynamics_status)->toBe(ClientDataUpdateRequest::DYNAMICS_LOADED);
});

it('forbids a seller from downloading or loading data update requests', function () {
    Role::firstOrCreate(['name' => 'seller', 'guard_name' => 'web']);
    $seller = User::factory()->create();
    $seller->assignRole('seller');

    actingAs($seller)
        ->get(route('admin.client-data-update-requests.export'))
        ->assertRedirect(route('home'));

    actingAs($seller)
        ->post(route('admin.client-data-update-requests.load'), ['ids' => [1]])
        ->assertRedirect(route('home'));
});
