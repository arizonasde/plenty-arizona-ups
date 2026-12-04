<?php

namespace ArizonaUps\Helpers;

/**
 * Baut die UPS-ShipmentRequest (Ship API v2409) aus plenty-Adresse und Paketgewicht.
 * Reine Datenumwandlung ohne plenty-Abhängigkeit, damit sie lokal testbar ist.
 */
class UpsRequestBuilder
{
    const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT',
        'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    public static function brauchtZoll(string $iso2): bool
    {
        return !in_array(strtoupper($iso2), self::EU, true);
    }

    /**
     * @param array $cfg Absender und UPS-Einstellungen (Schlüssel wie in config.json)
     * @param array $empfaenger name, attention, street, additional, postalCode, town, countryIso2, phone, email, state
     * @param int $gewichtGramm
     * @param string $referenz Auftragsnummer
     * @param array $positionen Zoll (nur Nicht-EU): [['beschreibung','menge','einzelpreis','zolltarif','herkunft']]
     */
    public static function build(array $cfg, array $empfaenger, int $gewichtGramm, string $referenz, array $positionen = []): array
    {
        $kg = max(0.1, round($gewichtGramm / 1000, 1));
        $zeilen = array_values(array_filter([
            self::kurz($empfaenger['street'] ?? '', 35),
            self::kurz($empfaenger['additional'] ?? '', 35),
        ], 'strlen'));
        $telefon = preg_replace('/[^0-9+]/', '', (string)($empfaenger['phone'] ?? ''));
        if (strlen($telefon) < 6) {
            // UPS verlangt eine Empfänger-Telefonnummer; ohne Angabe die Absendernummer
            $telefon = $cfg['senderPhone'];
        }

        $shipTo = [
            'Name' => self::kurz($empfaenger['name'], 35),
            'AttentionName' => self::kurz($empfaenger['attention'] ?: $empfaenger['name'], 35),
            'Phone' => ['Number' => substr($telefon, 0, 15)],
            'Address' => [
                'AddressLine' => $zeilen,
                'City' => self::kurz($empfaenger['town'], 30),
                'PostalCode' => self::kurz($empfaenger['postalCode'], 9),
                'CountryCode' => strtoupper($empfaenger['countryIso2']),
            ],
        ];
        if (!empty($empfaenger['state'])) {
            $shipTo['Address']['StateProvinceCode'] = $empfaenger['state'];
        }
        if (!empty($empfaenger['email'])) {
            $shipTo['EMailAddress'] = self::kurz($empfaenger['email'], 50);
        }

        $anfrage = [
            'ShipmentRequest' => [
                'Request' => [
                    'RequestOption' => 'nonvalidate',
                    'TransactionReference' => ['CustomerContext' => $referenz],
                ],
                'Shipment' => [
                    'Description' => self::kurz($cfg['description'], 50),
                    'Shipper' => [
                        'Name' => self::kurz($cfg['senderName'], 35),
                        'AttentionName' => self::kurz($cfg['senderAttention'], 35),
                        'ShipperNumber' => $cfg['accountNumber'],
                        'Phone' => ['Number' => $cfg['senderPhone']],
                        'Address' => [
                            'AddressLine' => [self::kurz($cfg['senderStreet'], 35)],
                            'City' => $cfg['senderTown'],
                            'PostalCode' => $cfg['senderPostalCode'],
                            'CountryCode' => $cfg['senderCountry'],
                        ],
                    ],
                    'ShipTo' => $shipTo,
                    'PaymentInformation' => [
                        'ShipmentCharge' => [[
                            'Type' => '01',
                            'BillShipper' => ['AccountNumber' => $cfg['accountNumber']],
                        ]],
                    ],
                    'Service' => ['Code' => $cfg['serviceCode']],
                    'Package' => [[
                        'Packaging' => ['Code' => '02'],
                        'PackageWeight' => [
                            'UnitOfMeasurement' => ['Code' => 'KGS'],
                            'Weight' => (string)$kg,
                        ],
                        'ReferenceNumber' => [['Value' => self::kurz($referenz, 35)]],
                    ]],
                ],
                'LabelSpecification' => [
                    'LabelImageFormat' => ['Code' => 'PNG'],
                    'LabelStockSize' => ['Height' => '6', 'Width' => '4'],
                ],
            ],
        ];

        if (self::brauchtZoll($empfaenger['countryIso2'])) {
            if (!$positionen) {
                throw new \Exception('Nicht-EU-Sendung ohne Zollpositionen');
            }
            $produkte = [];
            foreach ($positionen as $pos) {
                if (empty($pos['zolltarif']) || empty($pos['herkunft'])) {
                    throw new \Exception('Zolltarifnummer oder Herkunftsland fehlt: ' . $pos['beschreibung']);
                }
                $produkte[] = [
                    'Description' => self::kurz($pos['beschreibung'], 35),
                    'Unit' => [
                        'Number' => (string)$pos['menge'],
                        'UnitOfMeasurement' => ['Code' => 'PCS'],
                        'Value' => number_format((float)$pos['einzelpreis'], 2, '.', ''),
                    ],
                    'CommodityCode' => preg_replace('/[^0-9]/', '', (string)$pos['zolltarif']),
                    'OriginCountryCode' => strtoupper($pos['herkunft']),
                ];
            }
            if (!empty($cfg['senderEori'])) {
                $anfrage['ShipmentRequest']['Shipment']['Shipper']['TaxIdentificationNumber'] = $cfg['senderEori'];
            }
            $anfrage['ShipmentRequest']['Shipment']['ShipmentServiceOptions'] = [
                'InternationalForms' => [
                    'FormType' => '01',
                    'InvoiceNumber' => self::kurz($referenz, 35),
                    'InvoiceDate' => date('Ymd'),
                    'ReasonForExport' => 'SALE',
                    'CurrencyCode' => 'EUR',
                    'Contacts' => ['SoldTo' => [
                        'Name' => $shipTo['Name'],
                        'AttentionName' => $shipTo['AttentionName'],
                        'Phone' => $shipTo['Phone'],
                        'Address' => $shipTo['Address'],
                    ]],
                    'Product' => $produkte,
                ],
            ];
        }
        return $anfrage;
    }

    /**
     * Liest Sendungsnummer und Labelbild aus der UPS-Antwort.
     * @return array [['trackingNumber' => ..., 'png' => binär], ...]
     * @throws \Exception
     */
    public static function parseResponse(array $antwort): array
    {
        $ergebnis = $antwort['ShipmentResponse']['ShipmentResults'] ?? null;
        if (!$ergebnis) {
            throw new \Exception('UPS-Antwort ohne ShipmentResults');
        }
        $pakete = $ergebnis['PackageResults'] ?? [];
        if (isset($pakete['TrackingNumber'])) {
            $pakete = [$pakete];
        }
        $liste = [];
        foreach ($pakete as $p) {
            $bild = base64_decode($p['ShippingLabel']['GraphicImage'] ?? '', true);
            if (empty($p['TrackingNumber']) || $bild === false || $bild === '') {
                throw new \Exception('UPS-Antwort ohne Sendungsnummer oder Label');
            }
            $liste[] = ['trackingNumber' => $p['TrackingNumber'], 'png' => $bild];
        }
        if (!$liste) {
            throw new \Exception('UPS-Antwort ohne Pakete');
        }
        $formular = $ergebnis['Form']['Image']['GraphicImage'] ?? '';
        if ($formular !== '') {
            $liste[0]['rechnungPdf'] = base64_decode($formular, true) ?: '';
        }
        return $liste;
    }

    /**
     * Fehlertext aus einer UPS-Fehlerantwort.
     */
    public static function fehlertext(string $body, int $status): string
    {
        $d = json_decode($body, true);
        $teile = [];
        foreach (($d['response']['errors'] ?? []) as $e) {
            $teile[] = ($e['code'] ?? '') . ' ' . ($e['message'] ?? '');
        }
        return 'UPS ' . $status . ': ' . ($teile ? implode('; ', $teile) : substr($body, 0, 300));
    }

    private static function kurz($text, int $max): string
    {
        $text = trim(preg_replace('/\s+/', ' ', (string)$text));
        return mb_substr($text, 0, $max);
    }
}
