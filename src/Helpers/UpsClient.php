<?php

namespace ArizonaUps\Helpers;

use ArizonaUps\Configuration\PluginConfiguration;

/**
 * HTTP-Zugriff auf die UPS REST API (OAuth Client Credentials, Ship, Void).
 */
class UpsClient
{
    private $baseUrl;
    private $clientId;
    private $clientSecret;
    private $accountNumber;
    private $token = null;

    public function __construct(bool $live, string $clientId, string $clientSecret, string $accountNumber)
    {
        $this->baseUrl = $live ? PluginConfiguration::URL_LIVE : PluginConfiguration::URL_TEST;
        $this->clientId = trim($clientId);
        $this->clientSecret = trim($clientSecret);
        $this->accountNumber = trim($accountNumber);
    }

    /**
     * @throws \Exception
     */
    public function ship(array $request): array
    {
        list($status, $body) = $this->call(
            'POST',
            '/api/shipments/' . PluginConfiguration::API_VERSION . '/ship',
            json_encode($request)
        );
        if ($status !== 200) {
            throw new \Exception(UpsRequestBuilder::fehlertext($body, $status));
        }
        return json_decode($body, true) ?: [];
    }

    /**
     * Storniert eine Sendung. Gibt true zurück, wenn UPS die Stornierung bestätigt.
     * @throws \Exception
     */
    public function void(string $trackingNumber): bool
    {
        list($status, $body) = $this->call(
            'DELETE',
            '/api/shipments/' . PluginConfiguration::API_VERSION . '/void/cancel/' . rawurlencode($trackingNumber),
            null
        );
        if ($status !== 200) {
            throw new \Exception(UpsRequestBuilder::fehlertext($body, $status));
        }
        $d = json_decode($body, true);
        $code = $d['VoidShipmentResponse']['SummaryResult']['Status']['Code'] ?? '';
        return $code === '1';
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new \Exception('UPS-Zugangsdaten fehlen in der Plugin-Konfiguration');
        }
        $ch = curl_init($this->baseUrl . '/security/v1/oauth/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
                'Content-Type: application/x-www-form-urlencoded',
                'x-merchant-id: ' . $this->accountNumber,
            ],
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $fehler = curl_error($ch);
        if ($body === false) {
            throw new \Exception('UPS-Anmeldung nicht erreichbar: ' . $fehler);
        }
        $d = json_decode($body, true);
        if ($status !== 200 || empty($d['access_token'])) {
            throw new \Exception('UPS-Anmeldung fehlgeschlagen (' . $status . ')');
        }
        $this->token = $d['access_token'];
        return $this->token;
    }

    private function call(string $method, string $path, $json): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $headers = [
            'Authorization: Bearer ' . $this->token(),
            'Content-Type: application/json',
            'transId: ' . substr(md5(uniqid('', true)), 0, 32),
            'transactionSrc: ArizonaUps',
        ];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $fehler = curl_error($ch);
        if ($body === false) {
            throw new \Exception('UPS nicht erreichbar: ' . $fehler);
        }
        return [$status, (string)$body];
    }
}
