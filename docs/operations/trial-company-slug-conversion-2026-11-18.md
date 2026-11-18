# Einmalige Trial-Slug-Neuvergabe beim Vertragsabschluss

## Verhalten

Im Checkout fuer die erste Produktbuchung aus dem Dashboard erscheint eine
optionale, standardmaessig angehakte Checkbox:

> Meine bisherige Trial-Webadresse einmalig an den Firmennamen anpassen.

Angeboten wird sie nur fuer Firmen mit source=wcag_tool, leerem converted_at,
einem Slug im Muster trial-603 (einschliesslich numerischer Kollisionssuffixe)
und ohne bisherigen Vertrag. Auch geloeschte Vertraege gelten als vorherige
Vertraege. Eine manuell geaenderte Firmenadresse bleibt bestehen.

Der Hinweis zeigt den bisherigen Adressbestandteil und erklaert, dass bereits
verwendete Links und QR-Codes damit anschliessend nicht mehr funktionieren.
Es gibt keine automatische Weiterleitung vom alten Slug. ID und ULID bleiben
gleich; die Widget-Einbindung wird dadurch nicht geaendert.

Die Checkbox kann abgewaehlt werden. Ein verstecktes Formularfeld uebermittelt
dann explizit 0, damit die Abwahl auch nach einem Validierungsfehler bestehen
bleibt. Bei Abwahl bleibt der bisherige Slug erhalten. Auch spaetere Aenderungen
des Firmennamens loesen keine weitere Slug-Neuvergabe aus. Eine nachtraegliche
Umbenennung existierender Kunden ist nicht Teil dieser Aenderung.

## Umsetzung

- TrialCompanySlugService prueft Zustimmung, echten Firmennamen und Zugehoerigkeit
  der ausgewaehlten Firma zum angemeldeten Benutzer vor den Checkout-Nebenwirkungen.
  Die erwartete alte Adresse und die Firmen-ID werden serverseitig festgehalten.
- Der Checkout verwendet fuer Datenaktualisierung und Mollie-Kundenzuordnung
  dieselbe ausgewaehlte, berechtigte Firma. Das funktioniert auch bei mehreren
  Firmen oder bereits vorhandener Mollie-Kundennummer nach einem Zahlungsabbruch.
- Bei Rechnungskauf wird die Zustimmung direkt an die Vertragsanlage gegeben.
- Bei Onlinezahlung wird sie in den Zahlungsmetadaten hinterlegt. Der Webhook
  uebernimmt sie erst bei status=paid. Fuer solche Bestellungen werden bei
  open/failed/canceled noch keine Subscription und kein Vertrag angelegt.
  Die bestehenden Wege ohne diese Option erhalten diese zusaetzliche Bedingung nicht.
- Vertrag und Slug werden in derselben DB-Transaktion gespeichert. Dabei wird die
  Firmenzeile gesperrt und erneut geprueft: gleiche Firma, gleicher Trial-Slug,
  kein anderer (auch geloeschter) Vertrag, noch keine abgeschlossene Konvertierung.
- Der vorhandene SlugService erzeugt aus dem aktuellen Firmennamen den neuen
  Slug, einschliesslich seiner bestehenden Kollisionssuffixe, begrenzt auf 255 Zeichen.
  Globale onUpdate-Einstellungen werden nicht geaendert.
- contracts.data.trial_slug_rename protokolliert company_id, old_slug, new_slug und
  changed_at. Wiederholte Anwendung derselben Zustimmung veraendert die Adresse
  nicht erneut. Eine inzwischen manuell geaenderte Adresse wird respektiert.

source und converted_at werden durch diese Slug-Option nicht geaendert.
Die bestehende allgemeine Webhook-Idempotenz und die Rechtevergabe bei manueller
Vertragsanlage werden nicht neu gestaltet. Der Slug-Schutz verhindert eine zweite
Umbenennung, ist aber keine allgemeine Absicherung gegen doppelte Mollie-Vertraege.
Die vorhandene Slug-Kollisionslogik ersetzt keinen eindeutigen DB-Index bei
gleichzeitiger Slug-Erzeugung fuer verschiedene Firmen.

## Dateien und Installation

Gemeinsam ausliefern:

- app/Services/TrialCompanySlugService.php (neu)
- app/Http/Controllers/CheckoutController.php
- app/Http/Controllers/MolliePaymentController.php
- resources/views/components/site-partials/checkout/summary-upgrade.blade.php

Keine Migration und keine zusaetzliche Abhaengigkeit erforderlich. Gecachte
Views und PHP-Code nach dem vorhandenen Deployment-Verfahren aktualisieren.
Bereits vor dieser Aenderung gestartete Zahlungen haben keine Zustimmung in
ihren Metadaten und fuehren daher auch nicht zu einer Umbenennung.

Die Umsetzung wurde lokal vorbereitet und getestet. Das Einspielen auf Test-
oder Produktionsserver erfolgt separat; dabei werden keine lokalen Testkonten
oder Zugangsdaten uebertragen.

## Tests

tests/Feature/TrialCompanySlugTest.php verwendet eine temporaere SQLite-Datenbank,
echte Slug-Erzeugung, Vertrags-Model-Hooks und die beiden Checkout-Codepfade.
Mollie-Aufrufe und Rechnungsversand sind gemockt; kein externer Zahlungsdienst
und keine bestehende Kunden-Datenbank werden angesprochen.

Geprueft sind Zustimmung/Ablehnung, unveraenderte Adresse vor Vertragsanlage,
einmalige Neuvergabe mit Audit, Namenskollision, manuelle Zwischenkorrektur,
frueherer geloeschter Vertrag, fremde Firmen-ID, Trial-Platzhaltername,
Checkbox-Vorauswahl und erhaltene Abwahl nach Validierungsfehler, Rechnungskauf, Online-Metadaten, bestehende Mollie-Kundennummer,
Webhook-Zustaende open/failed/canceled/paid und Transaktionsrollback bei Schreibfehler.

Gemeinsam mit der Widget-Regressionssuite: 24 Tests, 816 Assertions erfolgreich
unter PHP 8.3.36. Davon 13 Tests fuer diese Erweiterung.

```sh
PHPRC=/dev/null PHP_INI_SCAN_DIR= /opt/homebrew/opt/php@8.3/bin/php vendor/bin/phpunit tests/Feature/TrialCompanySlugTest.php tests/Feature/WidgetDeliveryTest.php
```

Der PHP-Aufruf umgeht nur fuer diese lokale Installation eine Imagick-
Startwarnung. Die Tests umgehen zudem eine lokale _Dashboard.php-Sicherung mit
falschem Klassennamen, ohne diese fremde Datei zu veraendern. SQLite-Tests sind
kein Beleg fuer MariaDB-Parallelitaet oder einen realen Mollie-Zahlungsdurchlauf.
Auf dem Testserver sollte eine Trial-Buchung mit und ohne Checkbox auch im
Browser sowie mit einer Mollie-Testzahlung durchgespielt werden.
