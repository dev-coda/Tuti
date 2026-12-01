<?php

namespace App\Services;

use App\Models\ClientDataUpdateRequest;
use App\Services\Shipping\DaneCodeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes a client data-update request to Dynamics through
 * DWSSalesForce/modifyCustRutero (DIITDWSSalesForceGroup).
 *
 * The contract takes one customer per call (ArrayOfNewCustomerm is a single
 * record, not a repeating list). Field order follows the sandbox WSDL.
 */
class ClientDataUpdateDynamicsService
{
    private const SOAP_ACTION = 'http://tempuri.org/DWSSalesForce/modifyCustRutero';

    /** @var list<string> */
    private const FIELD_ORDER = [
        'address',
        'city',
        'companyName',
        'dayTrip',
        'email',
        'idZone',
        'nameCust',
        'newDayTrip',
        'newRouteZone',
        'nit',
        'phone',
        'phoneMobile',
        'routeZone',
        'whatsapp',
    ];

    /**
     * @return array{success: bool, message: string}
     */
    public function push(ClientDataUpdateRequest $request): array
    {
        $request->loadMissing(['client.city.state', 'zone']);

        $fields = $this->fieldsFor($request);
        if (($fields['nit'] ?? '') === '') {
            return [
                'success' => false,
                'message' => 'La solicitud no tiene documento para identificar el cliente en Dynamics.',
            ];
        }

        if (($fields['idZone'] ?? '') === '' && ($fields['routeZone'] ?? '') === '') {
            return [
                'success' => false,
                'message' => 'La solicitud no tiene zona ni ruta para identificar el rutero en Dynamics.',
            ];
        }

        $resource = rtrim((string) config('microsoft.resource'), '/');
        if ($resource === '') {
            return [
                'success' => false,
                'message' => 'MICROSOFT_RESOURCE_URL no está configurada.',
            ];
        }

        try {
            $token = MicrosoftTokenService::currentOrRefresh($resource.'/');
            $response = Http::withHeaders([
                'Content-Type' => 'text/xml;charset=UTF-8',
                'SOAPAction' => self::SOAP_ACTION,
                'Authorization' => 'Bearer '.$token,
            ])->timeout(40)->send('POST', $resource.'/soap/services/DIITDWSSalesForceGroup', [
                'body' => $this->buildXml($fields),
            ]);
        } catch (Throwable $e) {
            Log::warning('modifyCustRutero request failed', [
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'No se pudo conectar con Dynamics: '.$e->getMessage(),
            ];
        }

        [$success, $message] = $this->interpretResponse($response->status(), (string) $response->body());
        $message = $this->withLocalNotes($request, $fields, $message);

        if (! $success) {
            Log::warning('modifyCustRutero rejected the update', [
                'request_id' => $request->id,
                'status' => $response->status(),
                'message' => $message,
            ]);
        }

        return ['success' => $success, 'message' => $message];
    }

    /**
     * Non-empty Dynamics fields in WSDL order. Empty values are omitted so
     * modifyCustRutero does not blank existing customer data.
     *
     * @return array<string, string>
     */
    public function fieldsFor(ClientDataUpdateRequest $request): array
    {
        $request->loadMissing(['client.city.state', 'zone']);

        $previous = is_array($request->previous_data) ? $request->previous_data : [];
        $nit = $this->digits(
            (string) ($request->client?->document ?: ($previous['document'] ?? '') ?: $request->document)
        );

        $route = trim((string) ($request->route ?: $request->zone?->route ?: ''));
        $day = trim((string) ($request->day ?: $request->zone?->day ?: ''));
        $oldRoute = trim((string) ($previous['route'] ?? ''));
        $oldDay = trim((string) ($previous['day'] ?? ''));

        $routeChanged = $oldRoute !== '' && $route !== '' && strcasecmp($oldRoute, $route) !== 0;
        $dayChanged = $oldDay !== '' && $day !== '' && strcasecmp($oldDay, $day) !== 0;

        $values = [
            'address' => trim((string) $request->address),
            'city' => $this->cityCode($request),
            'companyName' => trim((string) $request->business_name),
            'dayTrip' => $dayChanged ? $oldDay : $day,
            'email' => trim((string) $request->email),
            'idZone' => trim((string) ($request->zone_code ?: $request->zone?->zone ?: '')),
            'nameCust' => trim((string) $request->name),
            'newDayTrip' => $dayChanged ? $day : '',
            'newRouteZone' => $routeChanged ? $route : '',
            'nit' => $nit,
            'phone' => trim((string) $request->phone),
            'phoneMobile' => trim((string) $request->mobile_phone),
            'routeZone' => $routeChanged ? $oldRoute : $route,
            'whatsapp' => trim((string) $request->whatsapp),
        ];

        $fields = [];
        foreach (self::FIELD_ORDER as $field) {
            if ($values[$field] !== '') {
                $fields[$field] = $values[$field];
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, string>  $fields
     */
    public function buildXml(array $fields): string
    {
        $customer = '';
        foreach (self::FIELD_ORDER as $field) {
            if (! isset($fields[$field]) || $fields[$field] === '') {
                continue;
            }

            $customer .= '<dyn:'.$field.'>'.$this->xmlEscape($fields[$field]).'</dyn:'.$field.'>';
        }

        $company = $this->xmlEscape((string) config('services.fv.company', 'TRX'));

        return '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:dat="http://schemas.microsoft.com/dynamics/2013/01/datacontracts" xmlns:tem="http://tempuri.org" xmlns:dyn="http://schemas.datacontract.org/2004/07/Dynamics.AX.Application">'
            .'<soapenv:Header><dat:CallContext><dat:Company>'.$company.'</dat:Company></dat:CallContext></soapenv:Header>'
            .'<soapenv:Body><tem:modifyCustRutero><tem:ArrayOfNewCustomer><dyn:newCustomer>'
            .$customer
            .'</dyn:newCustomer></tem:ArrayOfNewCustomer></tem:modifyCustRutero></soapenv:Body>'
            .'</soapenv:Envelope>';
    }

    /**
     * Copy the requested contact data onto the local client after Dynamics accepts it.
     * The document is the Dynamics lookup key and is not overwritten.
     */
    public function applyToLocalClient(ClientDataUpdateRequest $request): ?string
    {
        $client = $request->client;
        if (! $client) {
            return null;
        }

        $map = [
            'name' => 'name',
            'business_name' => 'business_name',
            'email' => 'email',
            'phone' => 'phone',
            'mobile_phone' => 'mobile_phone',
            'whatsapp' => 'whatsapp',
        ];

        $dirty = [];
        foreach ($map as $from => $to) {
            $value = trim((string) ($request->{$from} ?? ''));
            if ($value !== '') {
                $dirty[$to] = $value;
            }
        }

        try {
            if ($dirty !== []) {
                $client->fill($dirty)->save();
            }

            $address = trim((string) $request->address);
            if ($request->zone && $address !== '') {
                $request->zone->forceFill(['address' => $address])->save();
            }
        } catch (Throwable $e) {
            Log::warning('Client data update applied in Dynamics but not locally', [
                'request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return 'Dynamics aceptó el cambio, pero TUTI no pudo copiar los datos locales: '.$e->getMessage();
        }

        return null;
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function interpretResponse(int $status, string $body): array
    {
        if ($status < 200 || $status >= 300) {
            $fault = $this->xmlValue($body, 'faultstring');

            return [false, $fault !== '' ? $fault : 'Dynamics respondió HTTP '.$status.'.'];
        }

        if (stripos($body, 'faultstring') !== false) {
            $fault = $this->xmlValue($body, 'faultstring');

            return [false, $fault !== '' ? $fault : 'Dynamics devolvió un error SOAP.'];
        }

        $result = $this->xmlValue($body, 'modifyCustRuteroResult');
        if ($result === '') {
            return [false, 'Dynamics no devolvió un resultado de modifyCustRutero.'];
        }

        if (preg_match('/error|fall[oó]|exception|invalid|no existe|rechaz|no se encontr/i', $result)) {
            return [false, $result];
        }

        return [true, $result];
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function withLocalNotes(ClientDataUpdateRequest $request, array $fields, string $message): string
    {
        $notes = [];
        $requestedDocument = $this->digits((string) $request->document);
        if ($requestedDocument !== '' && $requestedDocument !== ($fields['nit'] ?? '')) {
            $notes[] = 'El documento solicitado difiere del registrado. Se usó el documento actual como NIT y no se cambió en Dynamics.';
        }

        $cityName = trim((string) $request->city_name);
        if ($cityName !== '' && ! isset($fields['city'])) {
            $notes[] = 'La ciudad "'.$cityName.'" no se envió porque no se pudo resolver su código DANE.';
        }

        if ($notes === []) {
            return $message;
        }

        return trim($message.' '.implode(' ', $notes));
    }

    private function cityCode(ClientDataUpdateRequest $request): string
    {
        $raw = trim((string) $request->city_name);
        if ($raw === '') {
            return '';
        }

        $asCode = DaneCodeService::normalize($raw);
        if ($asCode !== null) {
            return substr($asCode, 0, 5);
        }

        $fromName = DaneCodeService::forCity($raw, $request->client?->city?->state?->name);
        if ($fromName !== null) {
            return substr($fromName, 0, 5);
        }

        $clientCode = trim((string) ($request->client?->city_code ?? ''));
        $clientCity = trim((string) ($request->client?->city?->name ?? ''));
        if ($clientCode !== '' && $clientCity !== '' && mb_strtolower($clientCity, 'UTF-8') === mb_strtolower($raw, 'UTF-8')) {
            $normalized = DaneCodeService::normalize($clientCode);

            return $normalized ? substr($normalized, 0, 5) : '';
        }

        return '';
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    private function xmlValue(string $body, string $localName): string
    {
        $xml = @simplexml_load_string($body);
        if ($xml === false) {
            return '';
        }

        $nodes = $xml->xpath('//*[local-name()="'.$localName.'"]');

        return $nodes ? trim((string) $nodes[0]) : '';
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
