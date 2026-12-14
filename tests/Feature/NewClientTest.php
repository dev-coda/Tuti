<?php

use App\Models\City;
use App\Models\Contact;
use App\Models\User;
use App\Models\ZoneRoute;
use App\Services\DraftOrderReconciliationService;
use App\Services\MailingService;
use App\Services\NewClientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Password;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::create(['name' => 'admin', 'guard_name' => 'web']);
    Role::create(['name' => 'seller', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin');

    $this->seller = User::factory()->create();
    $this->seller->assignRole('seller');
    $this->seller->update(['zone' => '001']);

    $this->customer = User::factory()->create();

    \App\Models\State::create(['name' => 'ANTIOQUIA']);
    ZoneRoute::create(['zone' => '001', 'route' => '1234']);
});

it('allows guests to access new client form', function () {
    $this->get(route('new-client.create'))
        ->assertOk()
        ->assertSeeText('Registrar Cliente Nuevo');
});

it('allows admins to access the new client form', function () {
    actingAs($this->admin)
        ->get(route('new-client.create'))
        ->assertOk()
        ->assertSeeText('Registrar Cliente Nuevo');
});

it('allows sellers to access the new client form', function () {
    actingAs($this->seller)
        ->get(route('new-client.create'))
        ->assertOk()
        ->assertSeeText('Registrar Cliente Nuevo');
});

it('uses admin layout for admins', function () {
    actingAs($this->admin)
        ->get(route('new-client.create'))
        ->assertOk()
        ->assertSee('sidebar');
});

it('uses page layout for sellers', function () {
    actingAs($this->seller)
        ->get(route('new-client.create'))
        ->assertOk()
        ->assertDontSee('sidebar-toggle-item');
});

it('validates required fields on store', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), [])
        ->assertSessionHasErrors([
            'Documento', 'TipoDocumento', 'TipoPersona', 'NombreNegocio',
            'RazonSocial',
            'IdClasificacionCliente', 'Departamento', 'Ciudad',
            'Direccion', 'Barrio', 'Movil', 'RutaZonaVentas',
            'DiaRecorrido', 'Posicion', 'Pep', 'signature', 'terms_accepted',
            'privacy_accepted', 'documents',
        ])
        // Zona is forced from the authenticated seller, so it is not a missing field.
        ->assertSessionDoesntHaveErrors('Zona');
});

it('validates document format', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'Documento' => 'ABC!@#',
            'TipoDocumento' => 1,
            'RazonSocial' => 'Razon Test',
            'NombreNegocio' => 'Test',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle 1',
            'Barrio' => 'Centro',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'LUNES',
            'Posicion' => 1,
            'Pep' => 'NO',
            'Movil' => '3101234567',
            'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUg',
            'terms_accepted' => '1',
        ])
        ->assertSessionHasErrors('Documento');
});

it('requires PrimerNombre and PrimerApellido for CC and CE documents', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'Documento' => '123456789',
            'TipoDocumento' => 1,
            'RazonSocial' => 'Razon Test',
            'NombreNegocio' => 'Test',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle 1',
            'Barrio' => 'Centro',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'LUNES',
            'Posicion' => 1,
            'Pep' => 'NO',
            'Movil' => '3101234567',
            'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUg',
            'terms_accepted' => '1',
        ])
        ->assertSessionHasErrors(['PrimerNombre', 'PrimerApellido']);
});

it('requires celular on registration', function () {
    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'Documento' => '123456789',
            'TipoDocumento' => 3,
            'TipoPersona' => 'juridica',
            'RazonSocial' => 'Razon Test',
            'NombreNegocio' => 'Test',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle 1',
            'Barrio' => 'Centro',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'LUNES',
            'Posicion' => 1,
            'Pep' => 'NO',
            'Telefono' => '8871234',
            'Correo' => 'test@example.com',
            'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUg',
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
            'documents' => [UploadedFile::fake()->image('rut.jpg')],
        ])
        ->assertSessionHasErrors('Movil');
});

it('rejects more than 6 documents for juridica', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'Documento' => '123456789',
            'TipoDocumento' => 3,
            'TipoPersona' => 'juridica',
            'RazonSocial' => 'Razon Test',
            'NombreNegocio' => 'Test',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle 1',
            'Barrio' => 'Centro',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'LUNES',
            'Posicion' => 1,
            'Pep' => 'NO',
            'Movil' => '3101234567',
            'Correo' => 'test@example.com',
            'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUg',
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
            'documents' => [
                UploadedFile::fake()->image('a.jpg'),
                UploadedFile::fake()->image('b.jpg'),
                UploadedFile::fake()->image('c.jpg'),
                UploadedFile::fake()->image('d.jpg'),
                UploadedFile::fake()->image('e.jpg'),
                UploadedFile::fake()->image('f.jpg'),
                UploadedFile::fake()->image('g.jpg'),
            ],
        ])
        ->assertSessionHasErrors('documents');
});

it('accepts an image of 3 MB and rejects a larger one', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'documents' => [UploadedFile::fake()->image('cedula.jpg')->size(3 * 1024)],
        ]))
        ->assertSessionDoesntHaveErrors('documents.0');

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'documents' => [UploadedFile::fake()->image('cedula.jpg')->size(3 * 1024 + 1)],
        ]))
        ->assertSessionHasErrors('documents.0');
});

it('rejects unsupported document files', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'Documento' => '123456789',
            'TipoDocumento' => 3,
            'RazonSocial' => 'Razon Test',
            'NombreNegocio' => 'Test',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle 1',
            'Barrio' => 'Centro',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'LUNES',
            'Posicion' => 1,
            'Pep' => 'NO',
            'Movil' => '3101234567',
            'Correo' => 'test@example.com',
            'signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUg',
            'terms_accepted' => '1',
            'documents' => [
                UploadedFile::fake()->create('doc.txt', 100, 'text/plain'),
            ],
        ])
        ->assertSessionHasErrors('documents.0');
});

it('builds correct XML in service', function () {
    $service = new NewClientService();

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('buildClientXml');
    $method->setAccessible(true);

    $xml = $method->invoke($service, [
        'Documento' => '123456789',
        'TipoDocumento' => '3',
        'PrimerNombre' => 'Juan',
        'SegundoNombre' => '',
        'PrimerApellido' => 'Perez',
        'SegundoApellido' => '',
        'NombreNegocio' => 'Tienda El Sol',
        'IdClasificacionCliente' => '3',
        'Departamento' => 'ANTIOQUIA',
        'Ciudad' => 'MEDELLIN',
        'Telefono' => '8871234',
        'Movil' => '3101234567',
        'Whatsapp' => '',
        'Correo' => 'test@example.com',
        'Direccion' => 'Calle 10 # 5-20',
        'Barrio' => 'Centro',
        'Zona' => '001',
        'RutaZonaVentas' => 'RUTA-NORTE',
        'DiaRecorrido' => 'LUNES',
        'Posicion' => '5',
        'Pep' => 'SI',
    ]);

    expect($xml)->toContain('<ClienteNuevo>')
        ->toContain('<Documento>123456789</Documento>')
        ->toContain('<TipoDocumento>3</TipoDocumento>')
        ->toContain('<PrimerNombre>Juan</PrimerNombre>')
        ->toContain('<NombreNegocio>Tienda El Sol</NombreNegocio>')
        ->toContain('<Direccion>Calle 10 # 5-20</Direccion>')
        ->toContain('<Pep>SI</Pep>')
        ->toContain('</ClienteNuevo>');
});

/**
 * Valid base64 PNG data URL large enough to pass signature processing.
 */
function validSignatureDataUrl(): string
{
    $img = imagecreatetruecolor(120, 60);
    $white = imagecolorallocate($img, 255, 255, 255);
    imagefill($img, 0, 0, $white);
    $black = imagecolorallocate($img, 0, 0, 0);
    imageline($img, 10, 30, 110, 30, $black);
    ob_start();
    imagepng($img);
    $png = ob_get_clean();
    imagedestroy($img);

    return 'data:image/png;base64,'.base64_encode($png);
}

it('returns prefill data for an existing client in sucursal lookup', function () {
    $client = User::factory()->create([
        'name' => 'Juan Carlos Perez Gomez',
        'document' => '900123456',
        'business_name' => 'Tienda El Sol',
        'phone' => '8871234',
        'mobile_phone' => '3101234567',
        'whatsapp' => '3107654321',
        'email' => 'cliente@example.com',
    ]);
    $client->zones()->create([
        'zone' => '001',
        'route' => '1111',
        'day' => '1-Lunes',
        'address' => 'Sucursal principal',
        'code' => 'SUC-1',
    ]);

    actingAs($this->seller)
        ->getJson(route('new-client.existing-client', ['document' => '900123456']))
        ->assertOk()
        ->assertJson([
            'found' => true,
            'client' => [
                'Documento' => '900123456',
                'RazonSocial' => 'Juan Carlos Perez Gomez',
                'NombreNegocio' => 'Tienda El Sol',
                'PrimerNombre' => 'Juan',
                'SegundoNombre' => 'Carlos',
                'PrimerApellido' => 'Perez',
                'SegundoApellido' => 'Gomez',
                'Telefono' => '8871234',
                'Movil' => '3101234567',
                'Whatsapp' => '3107654321',
                'Correo' => 'cliente@example.com',
            ],
        ]);
});

it('returns not found for unknown document in sucursal lookup', function () {
    actingAs($this->seller)
        ->getJson(route('new-client.existing-client', ['document' => '999999999']))
        ->assertNotFound()
        ->assertJson(['found' => false]);
});

it('blocks guests and regular customers from sucursal lookup', function () {
    $this->getJson(route('new-client.existing-client', ['document' => '900123456']))
        ->assertUnauthorized();

    // Role middleware redirects authenticated users without the required role.
    $response = actingAs($this->customer)
        ->getJson(route('new-client.existing-client', ['document' => '900123456']));

    expect($response->status())->toBeIn([302, 403]);
});

it('rejects sucursal registration when document does not belong to an existing client', function () {
    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'is_sucursal' => '1',
            'Documento' => '999999999',
            'TipoDocumento' => 3,
            'TipoPersona' => 'juridica',
            'RazonSocial' => 'Razon Test',
            'NombreNegocio' => 'Test',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle 1',
            'Barrio' => 'Centro',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'LUNES',
            'Posicion' => 1,
            'Pep' => 'NO',
            'Movil' => '3101234567',
            'Correo' => 'sucursal.missing@example.com',
            'signature' => validSignatureDataUrl(),
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
            'documents' => [UploadedFile::fake()->image('rut.jpg')],
        ])
        ->assertSessionHasErrors('Documento');
});

it('registers a sucursal for an existing client without demoting their status', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $client = User::factory()->create([
        'name' => 'Tienda El Sol SAS',
        'email' => 'tienda.sol@example.com',
        'document' => '900123456',
        'business_name' => 'Tienda El Sol',
        'status_id' => User::ACTIVE,
        'client_status' => User::CLIENT_STATUS_CLIENTE,
    ]);
    $client->zones()->create([
        'zone' => '001',
        'route' => '1111',
        'day' => '1-Lunes',
        'address' => 'Sucursal principal',
        'code' => 'SUC-1',
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true,
            'id' => 55,
            'codigo_cliente' => 'C-0055',
            'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturn([
            'success' => true,
            'message' => 'ok',
        ]);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), [
            'is_sucursal' => '1',
            'Documento' => '900123456',
            'TipoDocumento' => 3,
            'TipoPersona' => 'juridica',
            'RazonSocial' => 'Tienda El Sol SAS',
            'NombreNegocio' => 'Tienda El Sol',
            'IdClasificacionCliente' => 1,
            'Departamento' => 'ANTIOQUIA',
            'Ciudad' => 'MEDELLIN',
            'Direccion' => 'Calle Nueva Sucursal 2',
            'Barrio' => 'Laureles',
            'Zona' => '001',
            'RutaZonaVentas' => '1234',
            'DiaRecorrido' => 'MARTES',
            'Posicion' => 3,
            'Pep' => 'NO',
            'Movil' => '3101234567',
            'Correo' => 'tienda.sol@example.com',
            'signature' => validSignatureDataUrl(),
            'terms_accepted' => '1',
            'privacy_accepted' => '1',
            'documents' => [UploadedFile::fake()->image('rut.jpg')],
        ])
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    expect(session('success'))->toContain('Sucursal registrada');

    $client->refresh();
    expect($client->client_status)->toBe(User::CLIENT_STATUS_CLIENTE)
        ->and((int) $client->status_id)->toBe(User::ACTIVE)
        ->and($client->zones()->count())->toBe(2);

    $newZone = $client->zones()->where('route', '1234')->first();
    expect($newZone)->not->toBeNull()
        ->and($newZone->zone)->toBe('001')
        ->and($newZone->day)->toBe('MARTES');
});

function validNewClientPayload(array $overrides = []): array
{
    return array_merge([
        'Documento' => '900123456',
        'TipoDocumento' => 3,
        'TipoPersona' => 'juridica',
        'RazonSocial' => 'Tienda El Sol SAS',
        'NombreNegocio' => 'Tienda El Sol',
        'IdClasificacionCliente' => 1,
        'Departamento' => 'ANTIOQUIA',
        'Ciudad' => 'MEDELLIN',
        'Direccion' => 'Calle 10 # 5-20',
        'Barrio' => 'Centro',
        'Zona' => '001',
        'RutaZonaVentas' => '1234',
        'DiaRecorrido' => 'LUNES',
        'Posicion' => 1,
        'Pep' => 'NO',
        'Movil' => '3101234567',
        'Correo' => 'cliente.nuevo@example.com',
        'signature' => validSignatureDataUrl(),
        'terms_accepted' => '1',
        'privacy_accepted' => '1',
        'documents' => [UploadedFile::fake()->image('rut.jpg')],
    ], $overrides);
}

it('rejects submission without attached documents', function () {
    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload(['documents' => []]))
        ->assertSessionHasErrors('documents');
});

it('requires a real correo and stores it on the provisioned client', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true, 'id' => 77, 'codigo_cliente' => 'C-0077', 'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    $this->mock(DraftOrderReconciliationService::class, function ($mock) {
        $mock->shouldReceive('syncUserFromRutero')->andReturn([
            'success' => true, 'synced' => false, 'promoted' => false, 'message' => 'ok',
        ]);
    });

    $this->mock(\App\Services\MailingService::class, function ($mock) {
        $mock->shouldReceive('sendClientRegistrationInviteEmail')->once()->andReturn(true);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '43800986',
            'Correo' => 'yazmin.munoz@example.com',
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    $user = User::query()->where('document', '43800986')->first();
    expect($user)->not->toBeNull()
        ->and($user->email)->toBe('yazmin.munoz@example.com')
        ->and(User::isInvalidClientEmail($user->email))->toBeFalse();
});

it('sends a password-setup invite email after seller client registration', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true, 'id' => 88, 'codigo_cliente' => 'C-0088', 'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    $this->mock(DraftOrderReconciliationService::class, function ($mock) {
        $mock->shouldReceive('syncUserFromRutero')->andReturn([
            'success' => true, 'synced' => false, 'promoted' => false, 'message' => 'ok',
        ]);
    });

    $this->mock(\App\Services\MailingService::class, function ($mock) {
        $mock->shouldReceive('sendClientRegistrationInviteEmail')
            ->once()
            ->withArgs(fn (User $user) => $user->email === 'cliente.nuevo@example.com')
            ->andReturn(true);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload())
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');
});

it('rejects registration without correo', function () {
    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload(['Correo' => null]))
        ->assertSessionHasErrors('Correo');
});

it('requires accepting the terms before the registration can be sent', function () {
    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload(['terms_accepted' => null]))
        ->assertSessionHasErrors('terms_accepted');
});

it('requires accepting the privacy policy (habeas data)', function () {
    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload(['privacy_accepted' => null]))
        ->assertSessionHasErrors('privacy_accepted');
});

it('accepts PPT as document type and requires contact names for it', function () {
    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'TipoDocumento' => 4,
            'PrimerNombre' => null,
            'PrimerApellido' => null,
        ]))
        ->assertSessionHasErrors(['PrimerNombre', 'PrimerApellido'])
        ->assertSessionDoesntHaveErrors('TipoDocumento');
});

it('strips the NIT verification digit and uppercases registered data', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $captured = null;
    $this->mock(NewClientService::class, function ($mock) use (&$captured) {
        $mock->shouldReceive('registerClient')->once()->andReturnUsing(function (array $data) use (&$captured) {
            $captured = $data;

            return ['success' => true, 'id' => 10, 'codigo_cliente' => 'C-0010', 'message' => 'ok'];
        });
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '900123456-7',
            'RazonSocial' => 'tienda el sol sas',
            'NombreNegocio' => 'tienda el sol',
            'Direccion' => 'calle 10 # 5-20',
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    expect($captured)->not->toBeNull()
        ->and($captured['Documento'])->toBe('900123456')
        ->and($captured['RazonSocial'])->toBe('TIENDA EL SOL SAS')
        ->and($captured['NombreNegocio'])->toBe('TIENDA EL SOL')
        ->and($captured['Direccion'])->toBe('CALLE 10 # 5-20');
});

it('sends the razon social instead of the contact name for NIT clients', function () {
    $service = new NewClientService();

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('buildClientXml');
    $method->setAccessible(true);

    $xml = $method->invoke($service, [
        'Documento' => '900123456',
        'TipoDocumento' => 3,
        'RazonSocial' => 'TIENDA EL SOL SAS',
        'PrimerNombre' => 'JUAN',
        'SegundoNombre' => 'CARLOS',
        'PrimerApellido' => 'PEREZ',
        'SegundoApellido' => 'GOMEZ',
        'NombreNegocio' => 'TIENDA EL SOL',
    ]);

    expect($xml)->toContain('<PrimerNombre>TIENDA EL SOL SAS</PrimerNombre>')
        ->toContain('<SegundoNombre></SegundoNombre>')
        ->toContain('<PrimerApellido></PrimerApellido>')
        ->toContain('<SegundoApellido></SegundoApellido>')
        ->not->toContain('JUAN');
});

it('keeps the contact name for natural person clients', function () {
    $service = new NewClientService();

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('buildClientXml');
    $method->setAccessible(true);

    $xml = $method->invoke($service, [
        'Documento' => '123456789',
        'TipoDocumento' => 1,
        'TipoPersona' => 'juridica',
        'RazonSocial' => 'TIENDA EL SOL SAS',
        'PrimerNombre' => 'JUAN',
        'PrimerApellido' => 'PEREZ',
    ]);

    expect($xml)->toContain('<TipoDocumento>1</TipoDocumento>')
        ->toContain('<PrimerNombre>JUAN</PrimerNombre>')
        ->toContain('<PrimerApellido>PEREZ</PrimerApellido>')
        ->not->toContain('TIENDA EL SOL SAS');
});

it('keeps the person name when a NIT is explicitly persona natural', function () {
    $service = new NewClientService();

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('buildClientXml');
    $method->setAccessible(true);

    $xml = $method->invoke($service, [
        'Documento' => '1234567890',
        'TipoDocumento' => 3,
        'TipoPersona' => 'natural',
        'RazonSocial' => 'TIENDA YAZMIN',
        'PrimerNombre' => 'YAZMIN',
        'PrimerApellido' => 'MUNOZ',
        'NombreNegocio' => 'TIENDA YAZMIN',
    ]);

    expect($xml)->toContain('<TipoDocumento>3</TipoDocumento>')
        ->toContain('<PrimerNombre>YAZMIN</PrimerNombre>')
        ->toContain('<PrimerApellido>MUNOZ</PrimerApellido>')
        ->not->toContain('<PrimerNombre>TIENDA YAZMIN</PrimerNombre>');
});

it('rejects registration when TipoPersona is missing', function () {
    $payload = validNewClientPayload();
    unset($payload['TipoPersona']);

    actingAs($this->seller)
        ->post(route('new-client.store'), $payload)
        ->assertSessionHasErrors('TipoPersona');
});

it('registers a NIT with persona natural without flipping to juridica', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $captured = null;
    $this->mock(NewClientService::class, function ($mock) use (&$captured) {
        $mock->shouldReceive('registerClient')->once()->andReturnUsing(function (array $data) use (&$captured) {
            $captured = $data;

            return ['success' => true, 'id' => 42, 'codigo_cliente' => 'C-0042', 'message' => 'ok'];
        });
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '900123456',
            'TipoDocumento' => 3,
            'TipoPersona' => 'natural',
            'RazonSocial' => 'Tienda Natural NIT',
            'NombreNegocio' => 'Tienda Natural NIT',
            'PrimerNombre' => 'Ana',
            'PrimerApellido' => 'Lopez',
            'Correo' => 'ana.natural.nit@example.com',
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    expect($captured)->not->toBeNull()
        ->and((int) $captured['TipoDocumento'])->toBe(3)
        ->and($captured['TipoPersona'])->toBe('natural')
        ->and($captured['PrimerNombre'])->toBe('ANA')
        ->and($captured['PrimerApellido'])->toBe('LOPEZ');

    $contact = Contact::query()->where('nit', '900123456')->first();
    expect($contact)->not->toBeNull()
        ->and($contact->person_type)->toBe('natural');
});

it('registers a cedula with verification digit as persona natural', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    Contact::withoutEvents(function () {
        Contact::create([
            'person_type' => 'juridica',
            'name' => 'TIENDA VIEJA SAS',
            'nit' => '1234567890',
            'email' => 'vieja@example.com',
            'phone' => '3100000000',
            'status' => 'interesado',
        ]);
    });

    $captured = null;
    $this->mock(NewClientService::class, function ($mock) use (&$captured) {
        $mock->shouldReceive('registerClient')->once()->andReturnUsing(function (array $data) use (&$captured) {
            $captured = $data;

            return ['success' => true, 'id' => 15, 'codigo_cliente' => 'C-0015', 'message' => 'ok'];
        });
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '1234567890-1',
            'TipoDocumento' => 1,
            'TipoPersona' => 'juridica',
            'RazonSocial' => 'Tienda Yazmin',
            'NombreNegocio' => 'Tienda Yazmin',
            'PrimerNombre' => 'Yazmin',
            'PrimerApellido' => 'Munoz',
            'Correo' => 'yazmin.nueva@example.com',
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    expect($captured)->not->toBeNull()
        ->and($captured['Documento'])->toBe('1234567890')
        ->and((int) $captured['TipoDocumento'])->toBe(1)
        ->and($captured['TipoPersona'])->toBe('natural')
        ->and($captured['PrimerNombre'])->toBe('YAZMIN')
        ->and($captured['PrimerApellido'])->toBe('MUNOZ');

    $user = User::query()->where('document', '1234567890')->first();
    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('YAZMIN MUNOZ');

    $contact = Contact::query()->where('nit', '1234567890')->first();
    expect($contact)->not->toBeNull()
        ->and($contact->person_type)->toBe('natural')
        ->and($contact->name)->toBe('YAZMIN MUNOZ');
});

it('embeds the habeas data authorization in the signature pdf', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true, 'id' => 11, 'codigo_cliente' => 'C-0011', 'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturnUsing(function ($clientId, $pdf) {
            $content = $pdf->getContent();
            expect($content)->toContain('%PDF-1.4')
                ->toContain('HABEAS DATA')
                ->toContain('Firma del representante legal o suplente');

            return ['success' => true, 'message' => 'ok'];
        });
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload())
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');
});

it('stores every registration document locally and passes them to media upload', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true, 'id' => 42, 'codigo_cliente' => 'C-0042', 'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturnUsing(function ($clientId, $pdf, $attachments) {
            expect($clientId)->toBe(42);
            expect($pdf->getClientOriginalName())->toBe('firma.pdf');
            expect($attachments)->toHaveCount(2);
            $names = collect($attachments)->map(fn ($f) => $f->getClientOriginalName())->all();
            expect($names)->toContain('cedula.jpg')->toContain('rut.pdf');

            return ['success' => true, 'message' => 'ok'];
        });
    });

    $this->mock(DraftOrderReconciliationService::class, function ($mock) {
        $mock->shouldReceive('syncUserFromRutero')->andReturn([
            'success' => true, 'synced' => false, 'promoted' => false, 'message' => 'ok',
        ]);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'documents' => [
                UploadedFile::fake()->image('cedula.jpg'),
                UploadedFile::fake()->create('rut.pdf', 100, 'application/pdf'),
            ],
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    $contact = Contact::query()->where('nit', '900123456')->first();
    expect($contact)->not->toBeNull();
    expect($contact->documents)->not->toBeEmpty();
    expect(collect($contact->documents)->filter(fn ($p) => str_contains($p, 'signatures/')))->not->toBeEmpty();
    expect(collect($contact->documents)->filter(fn ($p) => str_contains($p, 'new-client-documents/')))->not->toBeEmpty();
});

it('escapes XML special characters in service', function () {
    $service = new NewClientService();

    $reflection = new ReflectionClass($service);
    $method = $reflection->getMethod('buildClientXml');
    $method->setAccessible(true);

    $xml = $method->invoke($service, [
        'NombreNegocio' => 'Tienda <El & Sol>',
        'Direccion' => 'Calle "5" & 10',
    ]);

    expect($xml)->toContain('Tienda &lt;El &amp; Sol&gt;')
        ->toContain('Calle "5" &amp; 10');
});

it('forces the authenticated seller zone into the cliente nuevo API payload', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $captured = null;
    $this->mock(NewClientService::class, function ($mock) use (&$captured) {
        $mock->shouldReceive('registerClient')->once()->andReturnUsing(function (array $data) use (&$captured) {
            $captured = $data;

            return ['success' => true, 'id' => 20, 'codigo_cliente' => 'C-0020', 'message' => 'ok'];
        });
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    $this->mock(DraftOrderReconciliationService::class, function ($mock) {
        $mock->shouldReceive('syncUserFromRutero')->once()->andReturn([
            'success' => false,
            'synced' => false,
            'promoted' => false,
            'drafts' => [
                'drafts_attempted' => 0,
                'drafts_queued' => 0,
                'drafts_waiting' => 0,
                'drafts_failed' => 0,
            ],
            'message' => 'No se encontró rutero en Dynamics para este documento.',
            'user' => null,
        ]);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            // Attempt to register into a different zone than the seller's.
            'Zona' => '999',
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    expect($captured)->not->toBeNull()
        ->and($captured['Zona'])->toBe('001');

    $client = User::query()->where('document', '900123456')->first();
    expect($client)->not->toBeNull()
        ->and($client->zones()->where('zone', '001')->exists())->toBeTrue()
        ->and($client->zones()->where('zone', '999')->exists())->toBeFalse();
});

it('attempts a non-blocking rutero sync after seller client creation', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true, 'id' => 21, 'codigo_cliente' => 'C-0021', 'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    $this->mock(DraftOrderReconciliationService::class, function ($mock) {
        $mock->shouldReceive('syncUserFromRutero')
            ->once()
            ->withArgs(function (User $user, bool $promoteIfPossible, bool $transmitDrafts) {
                return $user->document === '900123456'
                    && $promoteIfPossible === true
                    && $transmitDrafts === false;
            })
            ->andReturn([
                'success' => false,
                'synced' => false,
                'promoted' => false,
                'drafts' => [
                    'drafts_attempted' => 0,
                    'drafts_queued' => 0,
                    'drafts_waiting' => 0,
                    'drafts_failed' => 0,
                ],
                'message' => 'No se encontró rutero en Dynamics para este documento.',
                'user' => null,
            ]);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload())
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');
});

it('rejects seller registration when the seller has no assigned zone', function () {
    $this->seller->update(['zone' => null]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload(['Zona' => '001']))
        ->assertSessionHasErrors('Zona');
});

it('prefills agregar sucursal from mi ruta deep link', function () {
    $client = User::factory()->create([
        'name' => 'Juan Carlos Perez Gomez',
        'document' => '900123456',
        'business_name' => 'Tienda El Sol',
        'phone' => '8871234',
        'mobile_phone' => '3101234567',
        'email' => 'cliente@example.com',
    ]);
    $client->zones()->create([
        'zone' => '001',
        'route' => '1111',
        'day' => '1-Lunes',
        'address' => 'Sucursal principal',
        'code' => 'SUC-1',
    ]);

    actingAs($this->seller)
        ->get(route('new-client.create', [
            'mode' => 'sucursal',
            'document' => '900123456',
            'return' => 'mi-ruta',
        ]))
        ->assertOk()
        ->assertSee('name="return"', false)
        ->assertSee('value="mi-ruta"', false)
        ->assertSee('value="1"', false) // is_sucursal
        ->assertSee('Agregar sucursal')
        ->assertSee('value="900123456"', false)
        ->assertSee('Tienda El Sol')
        ->assertSee('Cliente encontrado');
});

it('shows an error on deep link when seller does not cover the client zone', function () {
    $client = User::factory()->create([
        'name' => 'Cliente Otra Zona',
        'document' => '800800800',
        'business_name' => 'Otra Zona SAS',
    ]);
    $client->zones()->create([
        'zone' => '999',
        'route' => '9999',
        'day' => '1-Lunes',
        'address' => 'Otra ciudad',
        'code' => 'OUT-1',
    ]);

    actingAs($this->seller)
        ->get(route('new-client.create', [
            'mode' => 'sucursal',
            'document' => '800800800',
            'return' => 'mi-ruta',
        ]))
        ->assertOk()
        ->assertSeeText('No tienes cobertura sobre este cliente para agregar una sucursal.');
});

it('rejects sucursal registration when seller does not cover the client', function () {
    $client = User::factory()->create([
        'document' => '800800800',
        'business_name' => 'Otra Zona SAS',
        'status_id' => User::ACTIVE,
        'client_status' => User::CLIENT_STATUS_CLIENTE,
    ]);
    $client->zones()->create([
        'zone' => '999',
        'route' => '9999',
        'day' => '1-Lunes',
        'address' => 'Otra ciudad',
        'code' => 'OUT-1',
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'is_sucursal' => '1',
            'Documento' => '800800800',
            'RazonSocial' => 'Otra Zona SAS',
            'NombreNegocio' => 'Otra Zona',
        ]))
        ->assertSessionHasErrors('Documento');
});

it('redirects to mi cuenta mi ruta after sucursal registration when return is mi-ruta', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $client = User::factory()->create([
        'name' => 'Tienda El Sol SAS',
        'document' => '900123456',
        'business_name' => 'Tienda El Sol',
        'status_id' => User::ACTIVE,
        'client_status' => User::CLIENT_STATUS_CLIENTE,
    ]);
    $client->zones()->create([
        'zone' => '001',
        'route' => '1111',
        'day' => '1-Lunes',
        'address' => 'Sucursal principal',
        'code' => 'SUC-1',
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true,
            'id' => 55,
            'codigo_cliente' => 'C-0055',
            'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturn([
            'success' => true,
            'message' => 'ok',
        ]);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'is_sucursal' => '1',
            'Documento' => '900123456',
            'return' => 'mi-ruta',
            'Direccion' => 'Calle Nueva Sucursal 2',
            'Barrio' => 'Laureles',
            'DiaRecorrido' => 'MARTES',
            'Posicion' => 3,
        ]))
        ->assertRedirect(route('clients.orders.index', ['tab' => 'mi-ruta']))
        ->assertSessionHas('success');

    expect(session('success'))->toContain('Sucursal registrada');
});

it('lets a guest create an account through self-service ultima milla registration', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
        $mock->shouldNotReceive('uploadMedia');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldReceive('sendClientRegistrationInviteEmail')
            ->once()
            ->withArgs(fn (User $user) => $user->email === 'ultima.milla@example.com')
            ->andReturn(true);
    });

    $state = \App\Models\State::query()->where('name', 'ANTIOQUIA')->first();
    $city = City::create([
        'name' => 'MEDELLIN',
        'state_id' => $state->id,
        'active' => true,
        'is_preferred' => true,
    ]);

    $this->post(route('new-client.store'), validNewClientPayload([
        'Documento' => '800111222',
        'Correo' => 'ultima.milla@example.com',
        'Zona' => null,
        'RutaZonaVentas' => null,
        'DiaRecorrido' => null,
        'Posicion' => null,
    ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success');

    expect(session('success'))->toContain('generar tu contraseña');

    $user = User::query()->where('document', '800111222')->first();
    expect($user)->not->toBeNull()
        ->and($user->email)->toBe('ultima.milla@example.com')
        ->and($user->client_status)->toBe(User::CLIENT_STATUS_PROSPECTO)
        ->and((int) $user->status_id)->toBe(User::PENDING)
        ->and((int) $user->city_id)->toBe((int) $city->id);

    $contact = Contact::query()->where('nit', '800111222')->first();
    expect($contact)->not->toBeNull()
        ->and($contact->new_client_mode)->toBe('self_service')
        ->and((int) $contact->city_id)->toBe((int) $city->id);

    $token = Password::broker()->createToken($user);
    $this->post(route('password.store'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NuevaClave123!',
        'password_confirmation' => 'NuevaClave123!',
    ])->assertRedirect(route('login'));

    $this->post(route('login'), [
        'email' => 'ultima.milla@example.com',
        'password' => 'NuevaClave123!',
    ])->assertRedirect('/');

    $this->assertAuthenticatedAs($user->fresh());
});

it('rejects guest self-service registration that would take over an existing client', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $existing = User::factory()->create([
        'document' => '800111222',
        'email' => 'cliente.real@example.com',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldNotReceive('sendClientRegistrationInviteEmail');
    });

    $expectedMessage = 'Este documento ya está registrado. Ya eres cliente: inicia sesión con el correo cliente.real@example.com y, si lo necesitas, actualiza tus datos desde tu cuenta.';

    $this->from(route('new-client.create'))
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '800111222',
            'Correo' => 'atacante@example.com',
            'Zona' => null,
            'RutaZonaVentas' => null,
            'DiaRecorrido' => null,
            'Posicion' => null,
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHasErrors(['Documento' => $expectedMessage])
        ->assertSessionHas('existing_client', function (array $alert) use ($expectedMessage) {
            return $alert['message'] === $expectedMessage
                && $alert['email'] === 'cliente.real@example.com';
        });

    $this->get(route('new-client.create'))
        ->assertOk()
        ->assertSeeText($expectedMessage)
        ->assertSeeText('Iniciar sesión')
        ->assertSee(route('login'), false);

    $existing->refresh();
    expect($existing->email)->toBe('cliente.real@example.com')
        ->and($existing->client_status)->toBe(User::CLIENT_STATUS_CLIENTE)
        ->and((int) $existing->status_id)->toBe(User::ACTIVE);

    expect(Contact::query()->where('nit', '800111222')->exists())->toBeFalse();
});

it('matches an existing client by document digits only and ignores NIT hyphen or DV', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    User::factory()->create([
        'document' => '800111222',
        'email' => 'cliente.nit@example.com',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldNotReceive('sendClientRegistrationInviteEmail');
    });

    $this->from(route('new-client.create'))
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '800111222-5',
            'TipoDocumento' => 3,
            'Correo' => 'otro.correo@example.com',
            'Zona' => null,
            'RutaZonaVentas' => null,
            'DiaRecorrido' => null,
            'Posicion' => null,
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHasErrors('Documento')
        ->assertSessionHas('existing_client', function (array $alert) {
            return $alert['email'] === 'cliente.nit@example.com'
                && str_contains($alert['message'], 'cliente.nit@example.com');
        });

    expect(User::query()->where('email', 'otro.correo@example.com')->exists())->toBeFalse();
});

it('does not leak placeholder tuti emails when an existing cliente has no public email', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    User::factory()->create([
        'document' => '800111222',
        'email' => 'cliente_800111222@tuti.com',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldNotReceive('sendClientRegistrationInviteEmail');
    });

    $expectedMessage = 'Este documento ya está registrado. Ya eres cliente: inicia sesión con el correo registrado en tu cuenta y, si lo necesitas, actualiza tus datos desde allí.';

    $this->from(route('new-client.create'))
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '800111222',
            'Correo' => 'atacante@example.com',
            'Zona' => null,
            'RutaZonaVentas' => null,
            'DiaRecorrido' => null,
            'Posicion' => null,
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHasErrors(['Documento' => $expectedMessage])
        ->assertSessionHas('existing_client', function (array $alert) use ($expectedMessage) {
            return $alert['message'] === $expectedMessage
                && $alert['email'] === null;
        });

    $this->get(route('new-client.create'))
        ->assertOk()
        ->assertSeeText($expectedMessage)
        ->assertDontSee('cliente_800111222@tuti.com')
        ->assertSee(route('login'), false);
});

it('lets a guest complete self-service registration over a prospecto stub with placeholder email', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    $stub = User::factory()->create([
        'document' => '800111222',
        'email' => 'cliente_800111222@tuti.com',
        'client_status' => User::CLIENT_STATUS_PROSPECTO,
        'status_id' => User::PENDING,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
        $mock->shouldNotReceive('uploadMedia');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldReceive('sendClientRegistrationInviteEmail')
            ->once()
            ->withArgs(fn (User $user) => $user->email === 'prospecto.claim@example.com')
            ->andReturn(true);
    });

    $this->post(route('new-client.store'), validNewClientPayload([
        'Documento' => '800111222',
        'Correo' => 'prospecto.claim@example.com',
        'Zona' => null,
        'RutaZonaVentas' => null,
        'DiaRecorrido' => null,
        'Posicion' => null,
    ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success')
        ->assertSessionMissing('existing_client');

    $stub->refresh();
    expect($stub->email)->toBe('prospecto.claim@example.com')
        ->and($stub->client_status)->toBe(User::CLIENT_STATUS_PROSPECTO);
});

it('blocks guest self-service when a prospecto already has a real login email', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    User::factory()->create([
        'document' => '800111222',
        'email' => 'prospecto.real@example.com',
        'client_status' => User::CLIENT_STATUS_PROSPECTO,
        'status_id' => User::PENDING,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldNotReceive('sendClientRegistrationInviteEmail');
    });

    $expectedMessage = 'Este documento ya está registrado. Inicia sesión con el correo prospecto.real@example.com y, si lo necesitas, actualiza tus datos desde tu cuenta.';

    $this->from(route('new-client.create'))
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '800111222',
            'Correo' => 'otro.prospecto@example.com',
            'Zona' => null,
            'RutaZonaVentas' => null,
            'DiaRecorrido' => null,
            'Posicion' => null,
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHasErrors(['Documento' => $expectedMessage])
        ->assertSessionHas('existing_client', function (array $alert) {
            return $alert['email'] === 'prospecto.real@example.com';
        });
});

it('blocks guest self-service when a pendiente already has a real login email', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    User::factory()->create([
        'document' => '800111222',
        'email' => 'pendiente.real@example.com',
        'client_status' => User::CLIENT_STATUS_PENDIENTE,
        'status_id' => User::PENDING,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldNotReceive('registerClient');
    });

    $this->mock(MailingService::class, function ($mock) {
        $mock->shouldNotReceive('sendClientRegistrationInviteEmail');
    });

    $this->from(route('new-client.create'))
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '800111222',
            'Correo' => 'otro.pendiente@example.com',
            'Zona' => null,
            'RutaZonaVentas' => null,
            'DiaRecorrido' => null,
            'Posicion' => null,
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHasErrors('Documento')
        ->assertSessionHas('existing_client', function (array $alert) {
            return $alert['email'] === 'pendiente.real@example.com'
                && str_contains($alert['message'], 'pendiente.real@example.com')
                && ! str_contains($alert['message'], 'Ya eres cliente');
        });
});

it('does not block seller registration of an existing document', function () {
    \Illuminate\Support\Facades\Storage::fake('public');

    User::factory()->create([
        'document' => '900123456',
        'email' => 'cliente.existente@example.com',
        'client_status' => User::CLIENT_STATUS_CLIENTE,
        'status_id' => User::ACTIVE,
    ]);

    $this->mock(NewClientService::class, function ($mock) {
        $mock->shouldReceive('registerClient')->once()->andReturn([
            'success' => true, 'id' => 91, 'codigo_cliente' => 'C-0091', 'message' => 'ok',
        ]);
        $mock->shouldReceive('uploadMedia')->once()->andReturn(['success' => true, 'message' => 'ok']);
    });

    $this->mock(DraftOrderReconciliationService::class, function ($mock) {
        $mock->shouldReceive('syncUserFromRutero')->andReturn([
            'success' => true, 'synced' => false, 'promoted' => false, 'message' => 'ok',
        ]);
    });

    actingAs($this->seller)
        ->post(route('new-client.store'), validNewClientPayload([
            'Documento' => '900123456',
            'Correo' => 'cliente.existente@example.com',
        ]))
        ->assertRedirect(route('new-client.create'))
        ->assertSessionHas('success')
        ->assertSessionMissing('existing_client');
});
