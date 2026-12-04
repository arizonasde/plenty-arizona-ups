# ArizonaUps – eigenes UPS-Versand-Plugin für plentyONE

Ersatz für das Heista-Plugin „UpsRestApi“ (Plugin 102). Meldet UPS-Sendungen über die UPS REST API (Ship v2409) an,
legt Sendungsnummer und Label (PDF 4×6, aus dem UPS-PNG erzeugt) am Paket ab und storniert Sendungen (Void).

- Versand-Center: „Versandaufträge anmelden“ / „stornieren“ wie bisher, Label-Druck über plentyBase
- Modus Test (wwwcie.ups.com, Muster-Labels „SAMPLE“) oder Live (onlinetools.ups.com)
- Einstellungen: UPS-Zugang, Kundennummer, Service (11 = UPS Standard), Absender
- Lokale Tests: `php tests/label_pdf_test.php <png> <pdf>`, `tests/ende_zu_ende_test.php` (nur UPS-Testserver)

Nicht-EU (z. B. CH, GB): UPS-Handelsrechnung mit Zolltarifnummer und Herkunftsland aus plenty; das Rechnungs-PDF wird als Dokument „UPS-Zollrechnung“ am Auftrag abgelegt.
