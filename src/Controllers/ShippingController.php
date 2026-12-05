<?php

namespace ArizonaUps\Controllers;

use ArizonaUps\Configuration\PluginConfiguration;
use ArizonaUps\Helpers\LabelPdf;
use ArizonaUps\Helpers\UpsClient;
use ArizonaUps\Helpers\UpsRequestBuilder;
use Plenty\Modules\Document\Contracts\DocumentRepositoryContract;
use Plenty\Modules\Item\Item\Contracts\ItemRepositoryContract;
use Plenty\Modules\Item\Variation\Contracts\VariationRepositoryContract;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Modules\Order\Shipping\Countries\Contracts\CountryRepositoryContract;
use Plenty\Modules\Order\Shipping\Information\Contracts\ShippingInformationRepositoryContract;
use Plenty\Modules\Order\Shipping\Package\Contracts\OrderShippingPackageRepositoryContract;
use Plenty\Modules\Plugin\Storage\Contracts\StorageRepositoryContract;
use Plenty\Plugin\ConfigRepository;
use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Log\Loggable;

/**
 * Versand-Center: "Versandaufträge anmelden" und "Versandaufträge stornieren" für UPS.
 */
class ShippingController extends Controller
{
    use Loggable;

    private $orderRepository;
    private $packageRepository;
    private $shippingInformationRepository;
    private $storageRepository;
    private $config;
    private $ergebnis = [];

    public function __construct(
        OrderRepositoryContract $orderRepository,
        OrderShippingPackageRepositoryContract $packageRepository,
        ShippingInformationRepositoryContract $shippingInformationRepository,
        StorageRepositoryContract $storageRepository,
        ConfigRepository $config
    ) {
        $this->orderRepository = $orderRepository;
        $this->packageRepository = $packageRepository;
        $this->shippingInformationRepository = $shippingInformationRepository;
        $this->storageRepository = $storageRepository;
        $this->config = $config;
    }

    /**
     * @param Request $request
     * @param array|int $orderIds
     * @return array
     */
    /**
     * Liefert die gespeicherten Label-PDFs der Aufträge (Download/Druck im Versand-Center).
     */
    public function getLabels(Request $request, $orderIds)
    {
        $labels = [];
        foreach ($this->auftragsIds($request, $orderIds) as $orderId) {
            foreach ($this->packageRepository->listOrderShippingPackages($orderId) as $paket) {
                $pfad = (string)$paket->labelPath;
                if ($pfad === '') {
                    continue;
                }
                $praefix = PluginConfiguration::PLUGIN_NAME . '/';
                $schluessel = strpos($pfad, $praefix) === 0 ? substr($pfad, strlen($praefix)) : $pfad;
                if ($this->storageRepository->doesObjectExist(PluginConfiguration::PLUGIN_NAME, $schluessel)) {
                    $labels[] = $this->storageRepository->getObject(PluginConfiguration::PLUGIN_NAME, $schluessel)->body;
                }
            }
        }
        return $labels;
    }

    public function registerShipments(Request $request, $orderIds)
    {
        $cfg = $this->einstellungen();
        $ups = $this->client($cfg);

        foreach ($this->offeneAuftraege($this->auftragsIds($request, $orderIds)) as $orderId) {
            try {
                $order = $this->orderRepository->findOrderById($orderId);
                $empfaenger = $this->empfaenger($order->deliveryAddress);
                $positionen = UpsRequestBuilder::brauchtZoll($empfaenger['countryIso2']) ? $this->zollPositionen($order) : [];
                $pakete = $this->packageRepository->listOrderShippingPackages($orderId);
                if (!count($pakete)) {
                    throw new \Exception('Auftrag hat kein Paket');
                }

                $sendungen = [];
                foreach ($pakete as $paket) {
                    $anfrage = UpsRequestBuilder::build($cfg, $empfaenger, (int)$paket->weight, (string)$orderId, $positionen);
                    $antwort = UpsRequestBuilder::parseResponse($ups->ship($anfrage));
                    $nr = $antwort[0]['trackingNumber'];
                    $pdf = LabelPdf::fromPng($antwort[0]['png']);
                    $datei = $this->storageRepository->uploadObject(
                        PluginConfiguration::PLUGIN_NAME,
                        'labels/' . date('Y-m-d') . '/' . $orderId . '_' . $nr . '.pdf',
                        $pdf
                    );
                    $this->packageRepository->updateOrderShippingPackage(
                        $paket->id,
                        ['packageNumber' => $nr, 'label' => $datei->key]
                    );
                    $sendungen[] = ['labelUrl' => $datei->key, 'shipmentNumber' => $nr];
                    if (!empty($antwort[0]['rechnungPdf'])) {
                        $this->rechnungAblegen($orderId, $antwort[0]['rechnungPdf']);
                    }
                }

                $this->shippingInformationRepository->saveShippingInformation([
                    'orderId' => $orderId,
                    'transactionId' => implode(',', array_column($sendungen, 'shipmentNumber')),
                    'shippingServiceProvider' => PluginConfiguration::PLUGIN_NAME,
                    'shippingStatus' => 'registered',
                    'shippingCosts' => 0.00,
                    'additionalData' => $sendungen,
                    'registrationAt' => date(\DateTime::W3C),
                    'shipmentAt' => date(\DateTime::W3C),
                ]);

                $this->ergebnis[$orderId] = [
                    'success' => true,
                    'message' => 'UPS ' . ($cfg['live'] ? '' : 'TEST ') . implode(', ', array_column($sendungen, 'shipmentNumber')),
                    'newPackagenumber' => false,
                    'packages' => $sendungen,
                ];
            } catch (\Throwable $e) {
                $this->getLogger(__METHOD__)->error('ArizonaUps::Log.registerFailed', ['orderId' => $orderId, 'fehler' => $e->getMessage()]);
                $this->ergebnis[$orderId] = [
                    'success' => false,
                    'message' => $e->getMessage(),
                    'newPackagenumber' => false,
                    'packages' => [],
                ];
            }
        }

        return $this->ergebnis;
    }

    /**
     * @param Request $request
     * @param array|int $orderIds
     * @return array
     */
    public function deleteShipments(Request $request, $orderIds)
    {
        $ups = $this->client($this->einstellungen());

        foreach ($this->auftragsIds($request, $orderIds) as $orderId) {
            try {
                $info = $this->shippingInformationRepository->getShippingInformationByOrderId($orderId);
                $nummern = [];
                foreach ((array)($info->additionalData ?? []) as $daten) {
                    if (!empty($daten['shipmentNumber'])) {
                        $nummern[] = $daten['shipmentNumber'];
                    }
                }
                foreach ($nummern as $nr) {
                    if (!$ups->void($nr)) {
                        throw new \Exception('UPS hat die Stornierung von ' . $nr . ' nicht bestätigt');
                    }
                }
                $this->shippingInformationRepository->resetShippingInformation($orderId);
                $this->ergebnis[$orderId] = [
                    'success' => true,
                    'message' => 'UPS storniert: ' . implode(', ', $nummern),
                    'newPackagenumber' => false,
                    'packages' => null,
                ];
            } catch (\Throwable $e) {
                $this->getLogger(__METHOD__)->error('ArizonaUps::Log.deleteFailed', ['orderId' => $orderId, 'fehler' => $e->getMessage()]);
                $this->ergebnis[$orderId] = [
                    'success' => false,
                    'message' => $e->getMessage(),
                    'newPackagenumber' => false,
                    'packages' => null,
                ];
            }
        }

        return $this->ergebnis;
    }

    private function einstellungen(): array
    {
        return [
            'live' => $this->wert('mode', '0') === '1',
            'clientId' => $this->wert('clientId', ''),
            'clientSecret' => $this->wert('clientSecret', ''),
            'accountNumber' => $this->wert('accountNumber', '0B178D'),
            'serviceCode' => $this->wert('serviceCode', '11'),
            'description' => $this->wert('description', 'Bekleidung'),
            'senderName' => $this->wert('senderName', 'ARIZONAS GmbH'),
            'senderAttention' => $this->wert('senderAttention', 'Versand'),
            'senderStreet' => $this->wert('senderStreet', 'Im Winkel 7'),
            'senderPostalCode' => $this->wert('senderPostalCode', '67547'),
            'senderTown' => $this->wert('senderTown', 'Worms'),
            'senderCountry' => $this->wert('senderCountry', 'DE'),
            'senderPhone' => $this->wert('senderPhone', '062415003701'),
            'senderEori' => $this->wert('senderEori', ''),
        ];
    }

    private function wert(string $key, string $standard): string
    {
        $wert = trim((string)$this->config->get(PluginConfiguration::PLUGIN_NAME . '.' . $key, $standard));
        return $wert === '' ? $standard : $wert;
    }

    private function client(array $cfg): UpsClient
    {
        return pluginApp(UpsClient::class, [$cfg['live'], $cfg['clientId'], $cfg['clientSecret'], $cfg['accountNumber']]);
    }

    private function empfaenger($adresse): array
    {
        if (!$adresse) {
            throw new \Exception('Auftrag hat keine Lieferadresse');
        }
        $person = trim($adresse->firstName . ' ' . $adresse->lastName);
        $firma = trim((string)$adresse->companyName);
        $iso = $adresse->country ? $adresse->country->isoCode2 : '';
        if ($iso === '') {
            throw new \Exception('Lieferland ohne ISO-Code');
        }
        return [
            'name' => $firma !== '' ? $firma : $person,
            'attention' => $person,
            'street' => trim($adresse->street . ' ' . $adresse->houseNumber),
            'additional' => (string)$adresse->additional,
            'postalCode' => (string)$adresse->postalCode,
            'town' => (string)$adresse->town,
            'countryIso2' => $iso,
            'state' => $adresse->state ? (string)$adresse->state->isoCode : '',
            'phone' => (string)$adresse->phone,
            'email' => (string)$adresse->email,
        ];
    }

    /**
     * Positionen für die UPS-Handelsrechnung (Nicht-EU): Name, Menge, Bruttopreis, Zolltarif, Herkunftsland.
     */
    private function zollPositionen($order): array
    {
        /** @var VariationRepositoryContract $variationen */
        $variationen = pluginApp(VariationRepositoryContract::class);
        /** @var ItemRepositoryContract $artikel */
        $artikel = pluginApp(ItemRepositoryContract::class);
        /** @var CountryRepositoryContract $laender */
        $laender = pluginApp(CountryRepositoryContract::class);

        $liste = [];
        foreach ($order->orderItems as $pos) {
            if ((int)$pos->itemVariationId <= 0 || (float)$pos->quantity <= 0) {
                continue;
            }
            $variation = $variationen->findById((int)$pos->itemVariationId);
            $item = $artikel->show((int)$variation->itemId, ['producingCountryId', 'customsTariffNumber']);
            $tarif = trim((string)$variation->customsTariffNumber);
            if ($tarif === '') {
                $daten = $variation->toArray();
                $tarif = trim((string)($daten['customsTariffNumber'] ?? $daten['customs_tariff_number'] ?? ''));
            }
            if ($tarif === '') {
                $voll = $variationen->show((int)$pos->itemVariationId, [], 'de');
                $tarif = trim((string)$voll->customsTariffNumber);
                if ($tarif === '') {
                    $daten = $voll->toArray();
                    $tarif = trim((string)($daten['customsTariffNumber'] ?? $daten['customs_tariff_number'] ?? ''));
                }
            }
            if ($tarif === '') {
                $tarif = trim((string)$item->customsTariffNumber);
            }
            $landId = (int)$item->producingCountryId;
            $herkunft = '';
            if ($landId > 0) {
                $herkunft = (string)$laender->findIsoCode($landId, 'iso_code_2');
                if ($herkunft === '') {
                    $land = $laender->getCountryById($landId);
                    $herkunft = $land ? (string)$land->isoCode2 : '';
                }
            }
            if ($tarif === '' || $herkunft === '') {
                $felder = [];
                foreach ($variation->toArray() as $k => $w) {
                    if (stripos((string)$k, 'custom') !== false || stripos((string)$k, 'tarif') !== false) {
                        $felder[] = $k . '=' . (is_array($w) ? 'array' : (string)$w);
                    }
                }
                throw new \Exception('Zolldaten fehlen bei Variante ' . (int)$pos->itemVariationId
                    . ' {' . implode(',', $felder) . '}'
                    . ' (Tarif: ' . ($tarif === '' ? 'leer' : $tarif) . ', Herkunft-ID ' . $landId
                    . ' → ' . ($herkunft === '' ? 'leer' : $herkunft) . ')');
            }
            $preis = 0.0;
            foreach ($pos->amounts as $betrag) {
                $preis = (float)$betrag->priceGross;
                break;
            }
            $liste[] = [
                'beschreibung' => (string)$pos->orderItemName,
                'menge' => (int)$pos->quantity,
                'einzelpreis' => $preis,
                'zolltarif' => $tarif,
                'herkunft' => $herkunft,
            ];
        }
        if (!$liste) {
            throw new \Exception('Keine Artikelpositionen für die Zollrechnung');
        }
        return $liste;
    }

    /**
     * Legt die UPS-Handelsrechnung als hochgeladenes Dokument am Auftrag ab (Druck im Lager).
     */
    private function rechnungAblegen(int $orderId, string $pdf)
    {
        try {
            /** @var DocumentRepositoryContract $dokumente */
            $dokumente = pluginApp(DocumentRepositoryContract::class);
            $dokumente->uploadOrderDocuments($orderId, 'uploaded', [
                'documents' => [[
                    'content' => base64_encode($pdf),
                    'numberWithPrefix' => 'UPS-Zollrechnung ' . $orderId,
                    'displayDate' => date(\DateTime::W3C),
                ]],
            ]);
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('ArizonaUps::Log.invoiceFailed', ['orderId' => $orderId, 'fehler' => $e->getMessage()]);
        }
    }

    private function auftragsIds(Request $request, $orderIds): array
    {
        if (is_numeric($orderIds)) {
            return [(int)$orderIds];
        }
        if (!is_array($orderIds)) {
            $orderIds = $request->get('orderIds');
        }
        return is_array($orderIds) ? $orderIds : [];
    }

    private function offeneAuftraege(array $orderIds): array
    {
        $offen = [];
        foreach ($orderIds as $orderId) {
            $info = $this->shippingInformationRepository->getShippingInformationByOrderId($orderId);
            if ($info->shippingStatus == null || $info->shippingStatus == 'open') {
                $offen[] = $orderId;
            } else {
                $this->ergebnis[$orderId] = [
                    'success' => false,
                    'message' => 'Bereits angemeldet (' . $info->shippingStatus . ') – erst stornieren',
                    'newPackagenumber' => false,
                    'packages' => [],
                ];
            }
        }
        return $offen;
    }
}
