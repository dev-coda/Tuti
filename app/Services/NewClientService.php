<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class NewClientService
{
    private string $baseUrl;

    private string $staticToken;

    /**
     * @var array{url:?string,username:?string,password:?string,username_field:string,password_field:string,token_field:string,ttl_seconds:int}
     */
    private array $authConfig;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('cliente_nuevo.base_url'), '/');
        $this->staticToken = trim((string) config('cliente_nuevo.token'));
        $this->authConfig = [
            'url' => config('cliente_nuevo.auth.url'),
            'username' => config('cliente_nuevo.auth.username'),
            'password' => config('cliente_nuevo.auth.password'),
            'username_field' => (string) config('cliente_nuevo.auth.username_field', 'username'),
            'password_field' => (string) config('cliente_nuevo.auth.password_field', 'password'),
            'token_field' => (string) config('cliente_nuevo.auth.token_field', 'token'),
            'ttl_seconds' => (int) config('cliente_nuevo.auth.ttl_seconds', 3300),
        ];
    }

    /**
     * Step 1: Register the client by sending XML to AuthClienteNuevo.
     *
     * @return array{success: bool, id?: int, codigo_cliente?: string, message: string, raw?: array}
     */
    public function registerClient(array $data): array
    {
        $xml = $this->buildClientXml($data);

        Log::info('NewClientService: sending client registration', [
            'url' => $this->baseUrl.'/AuthClienteNuevo/clienteNuevo',
            'xml_length' => strlen($xml),
        ]);

        try {
            $response = $this->sendWithTokenRetry(function (string $token) use ($xml) {
                return Http::withHeaders([
                    'Content-Type' => 'application/xml',
                    'Tokenconectat' => $token,
                ])->withBody($xml, 'application/xml')
                    ->timeout(30)
                    ->post($this->baseUrl.'/AuthClienteNuevo/clienteNuevo');
            });

            $body = $response->json() ?? [];

            if ($response->successful() && ($body['Success'] ?? '') === 'OK') {
                return [
                    'success' => true,
                    'id' => (int) ($body['id'] ?? 0),
                    'codigo_cliente' => $body['CodigoCliente'] ?? '',
                    'message' => $body['Mensaje'] ?? 'Cliente registrado exitosamente.',
                    'raw' => $body,
                ];
            }

            $errorMessage = $body['Mensaje'] ?? $body['message'] ?? $response->body();

            Log::warning('NewClientService: registration failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [
                'success' => false,
                'message' => "Error del servidor ({$response->status()}): {$errorMessage}",
            ];
        } catch (\Throwable $e) {
            Log::error('NewClientService: registration exception', [
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Error de conexión con el servicio externo: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Step 2: Upload the signature PDF and up to 3 registration photos.
     *
     * Activity's cargaArchivos accepts one `pdf` plus at most 3 `imagenes[]`
     * (jpeg/png). More than three images, or sending `imagenes` when there are
     * none, rejects the whole request. Document PDFs and extra photos stay
     * stored in Tuti and are not transmitted.
     *
     * Expect: 100-continue breaks uploads larger than 1MB on the production
     * Activity host, so it is disabled. Strict redirects keep the multipart
     * body when that host answers with an http/https redirect.
     *
     * @param  UploadedFile[]  $attachments  Registration files already stored locally.
     * @return array{success: bool, message: string, warning?: string, raw?: array}
     */
    public function uploadMedia(int $clientId, UploadedFile $pdf, array $attachments = []): array
    {
        try {
            $packed = $this->packActivityMedia($pdf, $attachments);
        } catch (\Throwable $e) {
            Log::error('NewClientService: could not prepare media upload', [
                'client_id' => $clientId,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'No se pudieron preparar los documentos para enviarlos: '.$e->getMessage(),
            ];
        }

        Log::info('NewClientService: uploading media', [
            'client_id' => $clientId,
            'attachments_count' => count($attachments),
            'images_sent' => count($packed['images']),
            'skipped' => $packed['skipped'],
            'pdf_bytes' => strlen($packed['pdf']),
        ]);

        try {
            $response = $this->sendWithTokenRetry(function (string $token) use ($packed, $clientId) {
                $request = Http::withHeaders([
                    'Tokenconectat' => $token,
                ])->withOptions([
                    'expect' => false,
                    'allow_redirects' => [
                        'max' => 5,
                        'strict' => true,
                        'referer' => false,
                        'protocols' => ['http', 'https'],
                    ],
                ])->timeout(120)
                    ->attach('pdf', $packed['pdf'], 'firma.pdf', [
                        'Content-Type' => 'application/pdf',
                    ]);

                foreach ($packed['images'] as $image) {
                    $request = $request->attach(
                        'imagenes[]',
                        $image['contents'],
                        $image['filename'],
                        ['Content-Type' => $image['mime']]
                    );
                }

                return $request->post($this->baseUrl.'/AuthMediaClienteNuevo/cargaArchivos', [
                    'id' => (string) $clientId,
                ]);
            });

            $decoded = $response->json();
            $body = is_array($decoded) ? $decoded : [];
            $warning = $this->activityMediaWarning($packed['skipped'], $body);

            if ($response->successful() && ($body['Success'] ?? '') === 'OK' && $this->activityPdfWasStored($body)) {
                return [
                    'success' => true,
                    'message' => 'Archivos cargados exitosamente.',
                    'warning' => $warning,
                    'skipped' => $packed['skipped'],
                    'raw' => $body,
                ];
            }

            $errorMessage = is_array($body)
                ? ($body['Mensaje'] ?? $body['message'] ?? $response->body())
                : $response->body();
            if (! $this->activityPdfWasStored($body) && ($body['Success'] ?? '') === 'OK') {
                $errorMessage = 'El servicio externo no guardó el PDF de la firma.';
            }
            if ($warning) {
                $errorMessage = trim($errorMessage.' '.$warning);
            }

            Log::warning('NewClientService: media upload failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'skipped' => $packed['skipped'],
            ]);

            return [
                'success' => false,
                'message' => "Error al subir archivos ({$response->status()}): {$errorMessage}",
                'warning' => $warning,
                'skipped' => $packed['skipped'],
                'raw' => $body,
            ];
        } catch (\Throwable $e) {
            Log::error('NewClientService: media upload exception', [
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Error de conexión al subir archivos: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Signature PDF, plus the first 3 jpeg/png photos. Other files are listed
     * as skipped because the caller already stored them in Tuti.
     *
     * @param  UploadedFile[]  $attachments
     * @return array{pdf: string, images: array<int, array{contents: string, filename: string, mime: string}>, skipped: array<int, string>}
     */
    private function packActivityMedia(UploadedFile $pdf, array $attachments): array
    {
        $signature = $this->fileBytes($pdf);
        if ($signature === '' || ! str_starts_with(ltrim($signature), '%PDF')) {
            throw new RuntimeException('El PDF de firma no es un PDF válido.');
        }

        $images = [];
        $skipped = [];
        foreach ($attachments as $attachment) {
            if (! $attachment instanceof UploadedFile) {
                continue;
            }

            $originalName = $attachment->getClientOriginalName() ?: 'archivo';
            $bytes = $this->fileBytes($attachment);
            $imageKind = $bytes === '' ? null : $this->imageKind($bytes);
            if ($imageKind === null || count($images) >= 3) {
                $skipped[] = $originalName;

                continue;
            }

            $extension = $imageKind === 'png' ? 'png' : 'jpg';
            $images[] = [
                'contents' => $bytes,
                'filename' => $this->safeUploadName($originalName, $extension, count($images) + 1),
                'mime' => $imageKind === 'png' ? 'image/png' : 'image/jpeg',
            ];
        }

        return [
            'pdf' => $signature,
            'images' => $images,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  array<int, string>  $skipped
     * @param  array<string, mixed>  $body
     */
    private function activityMediaWarning(array $skipped, array $body): ?string
    {
        $parts = [];
        if ($skipped !== []) {
            $parts[] = 'El servicio de Cliente Nuevo solo recibe el PDF de la firma y máximo 3 imágenes JPG o PNG. Estos archivos quedaron guardados en TUTI: '.implode(', ', $skipped).'.';
        }

        $problems = [];
        $images = is_array($body['imagenes'] ?? null) ? $body['imagenes'] : [];
        foreach ($images as $key => $value) {
            if ($key === 'guardado') {
                continue;
            }
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $problems[] = trim($item);
                }
            }
        }
        if ($problems !== []) {
            $parts[] = 'El servicio externo reportó: '.implode(' ', $problems);
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function activityPdfWasStored(array $body): bool
    {
        if (! array_key_exists('bdPdf', $body)) {
            return true;
        }

        $value = $body['bdPdf'];
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return ! in_array(strtolower(trim($value)), ['false', '0', 'no', ''], true);
        }

        return (bool) $value;
    }

    private function fileBytes(UploadedFile $file): string
    {
        $bytes = $file->getContent();

        return is_string($bytes) ? $bytes : '';
    }

    private function imageKind(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }

        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }

        return null;
    }

    private function safeUploadName(string $original, string $extension, int $index): string
    {
        $base = Str::ascii((string) pathinfo($original, PATHINFO_FILENAME));
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', $base) ?: '';
        $base = trim((string) $base, '-_');
        if ($base === '') {
            $base = 'documento-'.$index;
        }

        return $base.'.'.$extension;
    }

    private function buildClientXml(array $data): string
    {
        $fields = [
            'Documento', 'TipoDocumento', 'PrimerNombre', 'SegundoNombre',
            'PrimerApellido', 'SegundoApellido', 'NombreNegocio',
            'IdClasificacionCliente', 'Departamento', 'Ciudad',
            'Telefono', 'Movil', 'Whatsapp', 'Correo',
            'Direccion', 'Barrio', 'Zona', 'RutaZonaVentas',
            'DiaRecorrido', 'Posicion', 'Pep',
        ];

        // Persona jurídica is the only case where the ERP must receive the
        // razón social as the client name. Clearing the apellidos is what makes
        // Activity treat the account as jurídica ("si no hay nombres/apellidos,
        // NombreNegocio se usa como RazonSocial"). Cédula, cédula de extranjería,
        // PPT, and an explicit persona natural — even with NIT — keep the
        // person's name so the account is not created as persona jurídica.
        if ($this->shouldSendRazonSocialAsClientName($data)) {
            $data['PrimerNombre'] = trim((string) $data['RazonSocial']);
            $data['SegundoNombre'] = '';
            $data['PrimerApellido'] = '';
            $data['SegundoApellido'] = '';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n<ClienteNuevo>\n";

        foreach ($fields as $field) {
            $value = htmlspecialchars((string) ($data[$field] ?? ''), ENT_XML1, 'UTF-8');
            $xml .= "  <{$field}>{$value}</{$field}>\n";
        }

        $xml .= '</ClienteNuevo>';

        return $xml;
    }

    /**
     * Jurídica only. A cédula (1), cédula de extranjería (2) or PPT (4) is always
     * a natural person. NIT (3) is jurídica unless the seller explicitly chose
     * persona natural (persona natural con NIT).
     */
    private function shouldSendRazonSocialAsClientName(array $data): bool
    {
        $tipo = (int) ($data['TipoDocumento'] ?? 0);
        if (in_array($tipo, [1, 2, 4], true)) {
            return false;
        }

        $persona = $data['TipoPersona'] ?? null;
        if ($persona === 'natural') {
            return false;
        }

        $razonSocial = trim((string) ($data['RazonSocial'] ?? ''));

        return $tipo === 3 && $razonSocial !== '';
    }

    /**
     * Execute a request authenticated with Tokenconectat and retry once on 401 when using credential-based auth.
     */
    private function sendWithTokenRetry(callable $requestFactory): \Illuminate\Http\Client\Response
    {
        $response = $requestFactory($this->resolveProcessToken());
        if ($response->status() === 401 && $this->usesCredentialAuth()) {
            Log::warning('NewClientService: token rejected, forcing token refresh and retry');
            $response = $requestFactory($this->resolveProcessToken(true));
        }

        return $response;
    }

    private function resolveProcessToken(bool $forceRefresh = false): string
    {
        if ($this->usesCredentialAuth()) {
            return $this->fetchCredentialToken($forceRefresh);
        }

        if ($this->staticToken === '') {
            throw new RuntimeException(
                'ClienteNuevo token is not configured. Set CLIENTE_NUEVO_TOKEN or configure CLIENTE_NUEVO_AUTH_* credentials.'
            );
        }

        return $this->staticToken;
    }

    private function usesCredentialAuth(): bool
    {
        return !empty($this->authConfig['url'])
            && !empty($this->authConfig['username'])
            && !empty($this->authConfig['password']);
    }

    private function fetchCredentialToken(bool $forceRefresh = false): string
    {
        $cacheKey = sprintf(
            'cliente_nuevo:token:%s',
            md5((string) $this->authConfig['url'].'|'.(string) $this->authConfig['username'])
        );

        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $authUrl = (string) $this->authConfig['url'];
        $usernameField = (string) $this->authConfig['username_field'];
        $passwordField = (string) $this->authConfig['password_field'];
        $tokenField = (string) $this->authConfig['token_field'];

        $response = Http::asForm()
            ->timeout(20)
            ->post($authUrl, [
                $usernameField => (string) $this->authConfig['username'],
                $passwordField => (string) $this->authConfig['password'],
            ]);

        if (!$response->successful()) {
            throw new RuntimeException(
                "ClienteNuevo auth failed ({$response->status()}): ".$response->body()
            );
        }

        $body = $response->json();
        $token = is_array($body) ? trim((string) data_get($body, $tokenField, '')) : '';

        if ($token === '') {
            throw new RuntimeException(
                "ClienteNuevo auth succeeded but token field '{$tokenField}' was not found in response."
            );
        }

        $ttl = max(60, (int) $this->authConfig['ttl_seconds']);
        Cache::put($cacheKey, $token, now()->addSeconds($ttl));

        return $token;
    }
}
