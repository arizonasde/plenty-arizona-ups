<?php
// Lokaler Test: PNG-Label -> PDF. Aufruf: php tests/label_pdf_test.php <png> <pdf>
require __DIR__ . '/../src/Helpers/LabelPdf.php';

$png = file_get_contents($argv[1]);
$pdf = \ArizonaUps\Helpers\LabelPdf::fromPng($png);
file_put_contents($argv[2], $pdf);
echo 'PDF ' . strlen($pdf) . " Bytes\n";
