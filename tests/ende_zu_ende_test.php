<?php
// Lokaler Ende-zu-Ende-Test des Plugin-Codes gegen den UPS-TESTSERVER (wwwcie, keine echten Sendungen).
// Aufruf: php tests/ende_zu_ende_test.php <empfaenger.json> <ausgabeordner>
// empfaenger.json: Liste von {orderId, gewicht, empfaenger{...}} (aus plenty gelesen, siehe ups_testdaten.py)
namespace ArizonaUps\Configuration { require __DIR__ . '/../src/Configuration/PluginConfiguration.php'; }

namespace {
    require __DIR__ . '/../src/Helpers/LabelPdf.php';
    require __DIR__ . '/../src/Helpers/UpsRequestBuilder.php';
    require __DIR__ . '/../src/Helpers/UpsClient.php';

    use ArizonaUps\Helpers\LabelPdf;
    use ArizonaUps\Helpers\UpsClient;
    use ArizonaUps\Helpers\UpsRequestBuilder;

    // Zugang kommt über Umgebungsvariablen (vom Aufrufer aus config.ini [ups] gesetzt)
    $u = ['client_id' => getenv('UPS_CLIENT_ID'), 'client_secret' => getenv('UPS_CLIENT_SECRET'), 'kundennummer' => getenv('UPS_KUNDENNUMMER')];
    $cfg = json_decode(file_get_contents(__DIR__ . '/../config.json'), true);
    $c = [];
    foreach ($cfg as $f) {
        $c[$f['key']] = $f['default'];
    }
    $ups = new UpsClient(false, $u['client_id'], $u['client_secret'], $u['kundennummer']);
    $faelle = json_decode(file_get_contents($argv[1]), true);
    $ok = 0;
    foreach ($faelle as $f) {
        try {
            $req = UpsRequestBuilder::build($c, $f['empfaenger'], $f['gewicht'], (string)$f['orderId'], $f['positionen'] ?? []);
            $res = UpsRequestBuilder::parseResponse($ups->ship($req));
            $pdf = LabelPdf::fromPng($res[0]['png']);
            file_put_contents($argv[2] . '/' . $f['orderId'] . '.pdf', $pdf); if (!empty($res[0]['rechnungPdf'])) { file_put_contents($argv[2] . '/' . $f['orderId'] . '_rechnung.pdf', $res[0]['rechnungPdf']); echo '  + Zollrechnung ' . strlen($res[0]['rechnungPdf']) . " Bytes\n"; }
            echo $f['orderId'] . ' ' . $f['empfaenger']['countryIso2'] . " OK " . $res[0]['trackingNumber'] . ' PDF ' . strlen($pdf) . "\n";
            $ok++;
        } catch (\Throwable $e) {
            echo $f['orderId'] . ' ' . $f['empfaenger']['countryIso2'] . ' FEHLER ' . $e->getMessage() . "\n";
        }
    }
    echo "Ergebnis: $ok von " . count($faelle) . " ok\n";
}
