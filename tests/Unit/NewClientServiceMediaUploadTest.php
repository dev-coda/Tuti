<?php

use App\Services\NewClientService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Cache::flush();
    config()->set('cliente_nuevo', [
        'base_url' => 'http://example.test/clienteConectat',
        'token' => 'static-token',
        'auth' => [
            'url' => null,
            'username' => null,
            'password' => null,
            'username_field' => 'username',
            'password_field' => 'password',
            'token_field' => 'token',
            'ttl_seconds' => 3300,
        ],
    ]);
});

it('sends the signature and only the first three photos to activity', function () {
    $photos = [
        jpegUpload('cedula-1.jpg', 10, 20, 30),
        jpegUpload('cedula-2.jpg', 40, 50, 60),
        jpegUpload('rut-foto.jpg', 70, 80, 90),
        jpegUpload('extra-foto.jpg', 200, 10, 10),
    ];
    $extraPdf = textUpload('rut.pdf', "%PDF-1.4\n%MARKER-RUT-STORED-IN-TUTI\n%%EOF\n", 'application/pdf');
    $signature = textUpload('firma.pdf', "%PDF-1.4\n%SIGNATURE-ONLY\n%%EOF\n", 'application/pdf');

    Http::fake([
        'http://example.test/*' => Http::response([
            'Success' => 'OK',
            'bdPdf' => true,
            'imagenes' => ['guardado' => ['cedula-1.jpg', 'cedula-2.jpg', 'rut-foto.jpg']],
        ], 200),
    ]);

    $result = (new NewClientService())->uploadMedia(42, $signature, [
        $extraPdf,
        $photos[0],
        $photos[1],
        $photos[2],
        $photos[3],
    ]);

    expect($result['success'])->toBeTrue()
        ->and($result['warning'])->toContain('rut.pdf')
        ->and($result['warning'])->toContain('extra-foto.jpg');

    Http::assertSent(function ($request) use ($photos) {
        $body = (string) $request->body();

        expect(substr_count($body, 'name="imagenes[]"'))->toBe(3)
            ->and($body)->toContain('filename="firma.pdf"')
            ->and($body)->toContain('Content-Type: application/pdf')
            ->and($body)->toContain('%SIGNATURE-ONLY')
            ->and($body)->toContain('filename="cedula-1.jpg"')
            ->and($body)->toContain('filename="cedula-2.jpg"')
            ->and($body)->toContain('filename="rut-foto.jpg"')
            ->and($body)->not->toContain('filename="extra-foto.jpg"')
            ->and($body)->not->toContain('MARKER-RUT-STORED-IN-TUTI')
            ->and($body)->not->toContain(file_get_contents($photos[3]->getPathname()));

        return str_contains($request->url(), '/AuthMediaClienteNuevo/cargaArchivos');
    });
});

it('does not send an imagenes field when the registration has no photos', function () {
    Http::fake([
        'http://example.test/*' => Http::response(['Success' => 'OK', 'bdPdf' => true], 200),
    ]);

    $result = (new NewClientService())->uploadMedia(7, textUpload('firma.pdf', "%PDF-1.4\n%%EOF\n", 'application/pdf'), [
        textUpload('camara.pdf', "%PDF-1.4\n%CAMARA-LOCAL\n%%EOF\n", 'application/pdf'),
    ]);

    expect($result['success'])->toBeTrue();

    Http::assertSent(function ($request) {
        $body = (string) $request->body();

        expect($body)->not->toContain('name="imagenes[]"')
            ->and($body)->not->toContain('CAMARA-LOCAL')
            ->and($body)->toContain('filename="firma.pdf"');

        return true;
    });
});

it('keeps the registration successful when activity stores the signature and rejects a photo', function () {
    Http::fake([
        'http://example.test/*' => Http::response([
            'Success' => 'OK',
            'bdPdf' => true,
            'imagenes' => [
                'guardado' => [],
                'error_extension' => ['Tipo de archivo no permitido en el archivo. Solo JPG, PNG.'],
            ],
        ], 200),
    ]);

    $result = (new NewClientService())->uploadMedia(7, textUpload('firma.pdf', "%PDF-1.4\n%%EOF\n", 'application/pdf'), [
        jpegUpload('cedula.jpg', 1, 2, 3),
    ]);

    expect($result['success'])->toBeTrue()
        ->and($result['warning'])->toContain('Solo JPG, PNG');
});

it('fails the upload when activity does not store the signature pdf', function () {
    Http::fake([
        'http://example.test/*' => Http::response([
            'Success' => 'OK',
            'bdPdf' => false,
        ], 200),
    ]);

    $result = (new NewClientService())->uploadMedia(7, textUpload('firma.pdf', "%PDF-1.4\n%%EOF\n", 'application/pdf'), []);

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('no guardó el PDF');
});

function jpegUpload(string $name, int $red, int $green, int $blue): UploadedFile
{
    $image = imagecreatetruecolor(2, 2);
    $color = imagecolorallocate($image, $red, $green, $blue);
    imagefill($image, 0, 0, $color);
    ob_start();
    imagejpeg($image);
    $bytes = ob_get_clean();
    imagedestroy($image);

    return textUpload($name, $bytes, 'image/jpeg');
}

function textUpload(string $name, string $bytes, string $mime): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'media');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, $mime, null, true);
}
