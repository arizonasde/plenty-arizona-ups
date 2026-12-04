<?php

namespace ArizonaUps\Helpers;

/**
 * Packt ein UPS-PNG-Label (1400x800, quer) in ein PDF im Format 4x6 Zoll (hochkant).
 * Ohne Zusatzbibliothek: die PNG-Bilddaten (IDAT) werden unverändert mit
 * FlateDecode + PNG-Prädiktor in das PDF übernommen. Der weiße Rand rechts
 * (über 1200 px) fällt beim Zuschnitt auf die Seite weg (wie "shouldCrop" bei Heista).
 */
class LabelPdf
{
    const PAGE_W = 288.0; // 4 Zoll in pt
    const PAGE_H = 432.0; // 6 Zoll in pt
    const LABEL_PX = 1200; // nutzbare Labellänge in px

    /**
     * @param string $png Binärdaten des PNG
     * @return string PDF-Binärdaten
     * @throws \Exception
     */
    public static function fromPng(string $png): string
    {
        if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new \Exception('Label ist kein PNG');
        }
        $pos = 8;
        $idat = '';
        $palette = '';
        $w = $h = $bits = $colorType = $interlace = null;
        $len = strlen($png);
        while ($pos + 8 <= $len) {
            $n = self::uint32(substr($png, $pos, 4));
            $type = substr($png, $pos + 4, 4);
            $data = substr($png, $pos + 8, $n);
            if ($type === 'IHDR') {
                $w = self::uint32(substr($data, 0, 4));
                $h = self::uint32(substr($data, 4, 4));
                $bits = ord($data[8]);
                $colorType = ord($data[9]);
                $interlace = ord($data[12]);
            } elseif ($type === 'PLTE') {
                $palette = $data;
            } elseif ($type === 'IDAT') {
                $idat .= $data;
            } elseif ($type === 'IEND') {
                break;
            }
            $pos += 12 + $n;
        }
        if (!$w || !$h || $idat === '') {
            throw new \Exception('PNG unvollständig');
        }
        if ($interlace) {
            throw new \Exception('PNG mit Interlacing wird nicht unterstützt');
        }
        if ($colorType === 0) {
            $colorSpace = '/DeviceGray';
            $colors = 1;
        } elseif ($colorType === 2) {
            $colorSpace = '/DeviceRGB';
            $colors = 3;
        } elseif ($colorType === 3) {
            $colorSpace = '[/Indexed /DeviceRGB ' . (strlen($palette) / 3 - 1) . ' <' . bin2hex($palette) . '>]';
            $colors = 1;
        } else {
            throw new \Exception('PNG-Farbtyp ' . $colorType . ' (Alpha) wird nicht unterstützt');
        }

        // Querformat -> im Uhrzeigersinn drehen; 1200 px = Seitenhöhe
        $scale = self::PAGE_H / ($w > $h ? min($w, self::LABEL_PX) : $h);
        if ($w > $h) {
            $imgLong = $w * $scale;   // entlang der Seitenhöhe (wird unten abgeschnitten)
            $imgShort = $h * $scale;  // entlang der Seitenbreite
            $x = (self::PAGE_W - $imgShort) / 2;
            $matrix = sprintf('0 %.4F %.4F 0 %.4F %.4F', -$imgLong, $imgShort, $x, self::PAGE_H);
        } else {
            $imgW = $w * $scale;
            $imgH = $h * $scale;
            $matrix = sprintf('%.4F 0 0 %.4F %.4F 0', $imgW, $imgH, (self::PAGE_W - $imgW) / 2);
        }
        $content = "q 0 0 " . self::PAGE_W . " " . self::PAGE_H . " re W n " . $matrix . " cm /Im1 Do Q";

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . ']'
            . ' /Resources << /XObject << /Im1 5 0 R >> >> /Contents 4 0 R >>';
        $objects[4] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        $objects[5] = '<< /Type /XObject /Subtype /Image /Width ' . $w . ' /Height ' . $h
            . ' /ColorSpace ' . $colorSpace . ' /BitsPerComponent ' . $bits
            . ' /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors ' . $colors
            . ' /BitsPerComponent ' . $bits . ' /Columns ' . $w . ' >>'
            . ' /Length ' . strlen($idat) . " >>\nstream\n" . $idat . "\nendstream";

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $nr => $body) {
            $offsets[$nr] = strlen($pdf);
            $pdf .= $nr . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $pdf;
    }

    private static function uint32(string $b): int
    {
        return (ord($b[0]) << 24) | (ord($b[1]) << 16) | (ord($b[2]) << 8) | ord($b[3]);
    }
}
