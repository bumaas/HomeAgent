<?php

declare(strict_types=1);

/*
 * Preisvorschau (Backlog B118, Burkhard 05.12.2026: „ich möchte auch gerne auf die zukünftigen Tibber-Preise zugreifen
 * können“): Neben dem Strompreis nimmt das Modul eine Textvariable mit einer JSON-Liste kommender Preise (je Eintrag
 * start, end, price; das Format des Tibber-Moduls von da8ter). get_state mit type=price nennt daraus die Stundenpreise
 * ab jetzt, je Tag die günstigste und teuerste Zeit, mit hours das günstigste zusammenhängende Fenster.
 *
 * Mitschnitt nuc_2026-12-05_preisvorschau.json (nur gelesen, 05.12.2026 09:50): die Stundenliste #58189, die
 * Viertelstundenliste #51643 und der aktuelle Preis #37532 (Einheit „Cent“). Beide Listen beginnen mit der laufenden
 * Stunde und enden um Mitternacht, die Preise für morgen waren noch nicht veröffentlicht. Dazu #10253, eine Liste, die
 * eine ältere Fassung des Tibber-Moduls am 21.09.2025 zuletzt geschrieben hat: Sie füllt den Folgetag mit Platzhaltern
 * (price 0, level leer).
 *
 * Echt sind alle Listen und Werte. Verschoben wird nur die Uhr (wie in den anderen Tests über FakeBackend::$jetzt).
 * Angenommen und im Test so benannt: eine Liste in Euro und eine abgeschnittene Liste, beides gab es an keiner Anlage.
 * Eine Liste mit veröffentlichten Preisen für morgen fehlt noch als Mitschnitt (sie entsteht erst am Nachmittag).
 */

require __DIR__ . '/pruefen.php';
require_once dirname(__DIR__) . '/libs/DeviceIndex.php';
require_once __DIR__ . '/FakeBackend.php';

$mitschnitt = fixture('nuc_2026-12-05_preisvorschau.json');
date_default_timezone_set($mitschnitt['zeitzone']);
$de = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];
$stunden = (int)$mitschnitt['stunden'];
$viertel = (int)$mitschnitt['viertel'];
$alt = (int)$mitschnitt['alt'];
$preis = (int)$mitschnitt['preis'];
$jetzt = (int)$mitschnitt['jetzt'];
$letzteAnlage = null;

/**
 * @param array<int, array<string, mixed>> $aendern Felder einzelner Variablen für die angenommenen Fälle
 */
function anlage(int $jetzt, ?array $uebersetzungen = null, array $aendern = []): FakeBackend
{
    global $mitschnitt, $letzteAnlage;
    $variablen = $mitschnitt['variablen'];
    foreach ($aendern as $id => $felder) {
        $variablen[(string)$id] = $felder + $variablen[(string)$id];
    }
    $anlage = new FakeBackend($variablen, $uebersetzungen);
    $anlage->jetzt = $jetzt;
    return $letzteAnlage = $anlage;
}
function frage(array $argumente, int $liste, int $einheit, int $jetzt, ?array $uebersetzungen = null, array $aendern = []): array
{
    try {
        $index = new DeviceIndex([], anlage($jetzt, $uebersetzungen, $aendern));
        if ($liste > 0) {
            $index->setForecast($liste, $einheit);
        }
        return $index->getState($argumente) + ['problem' => $index->forecastProblem()];
    } catch (Throwable $e) {
        return ['text' => 'FEHLT: ' . $e->getMessage(), 'isError' => true, 'problem' => 'FEHLT'];
    }
}
$zahl = static fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
$zeilen = static fn (array $r): array => explode("\n", $r['text']);

/* --- Nachrechnen aus den Rohdaten ---------------------------------------------------------------- */

// Einträge der Liste ohne Platzhalter (level leer)
$eintraege = static fn (int $id): array => array_values(array_filter(
    json_decode((string)$mitschnitt['variablen'][(string)$id]['wert'], true, 512, JSON_THROW_ON_ERROR),
    static fn (array $e): bool => ($e['level'] ?? null) !== ''
));
$kommende = static fn (array $liste, int $ab): array => array_values(array_filter($liste, static fn (array $e): bool => $e['end'] > $ab));
// Mittel je Stunde für alle Stunden, die noch nicht vorbei sind; die laufende Stunde zählt mit allen ihren Einträgen
$jeStunde = static function (array $liste, int $ab) use ($zahl): string {
    $summe = $dauer = [];
    foreach ($liste as $e) {
        $stunde = $e['start'] - ($e['start'] + (int)date('Z', $e['start'])) % 3600;
        if ($stunde + 3600 <= $ab) {
            continue;
        }
        $summe[$stunde] = ($summe[$stunde] ?? 0.0) + $e['price'] * ($e['end'] - $e['start']);
        $dauer[$stunde] = ($dauer[$stunde] ?? 0) + $e['end'] - $e['start'];
    }
    ksort($summe);
    $teile = [];
    foreach ($summe as $stunde => $s) {
        $teile[] = date('H:i', $stunde) . ' ' . $zahl($s / $dauer[$stunde]);
    }
    return 'Per hour: ' . implode(', ', $teile) . '.';
};
$mittel = static function (array $liste): float {
    $summe = $dauer = 0.0;
    foreach ($liste as $e) {
        $summe += $e['price'] * ($e['end'] - $e['start']);
        $dauer += $e['end'] - $e['start'];
    }
    return $summe / $dauer;
};
// Günstigstes Fenster: Beginn jetzt oder am Anfang eines kommenden Eintrags, ganz innerhalb der bekannten Preise
$fenster = static function (array $liste, int $ab, float $laenge) use ($zahl): ?string {
    $ende = max(array_column($liste, 'end'));
    $bestes = null;
    foreach (array_merge([$ab], array_column(array_filter($liste, static fn (array $e): bool => $e['start'] > $ab), 'start')) as $beginn) {
        $bis = $beginn + (int)round($laenge * 3600);
        if ($bis > $ende) {
            continue;
        }
        $summe = 0.0;
        $gedeckt = 0;
        foreach ($liste as $e) {
            $anteil = min($bis, $e['end']) - max($beginn, $e['start']);
            $summe += $anteil > 0 ? $e['price'] * $anteil : 0.0;
            $gedeckt += max(0, $anteil);
        }
        // Ein Fenster zählt nur, wenn die Liste es lückenlos mit Preisen deckt
        if ($gedeckt !== $bis - $beginn) {
            continue;
        }
        if ($bestes === null || $summe / ($bis - $beginn) < $bestes[2] - 1e-9) {
            $bestes = [$beginn, $bis, $summe / ($bis - $beginn)];
        }
    }
    return $bestes === null ? null
        : sprintf('Cheapest %s hour(s): %s to %s, average %s.', $zahl($laenge), $bestes[0] === $ab ? 'now' : date('H:i', $bestes[0]), date('H:i', $bestes[1]), $zahl($bestes[2]));
};

$listeStunden = $eintraege($stunden);
$listeViertel = $eintraege($viertel);
$listeAlt = $eintraege($alt);
pruefe(count($listeStunden) === 15 && count($listeViertel) === 60 && count($listeAlt) === 15 && date('Y-m-d H:i', $jetzt) === '2026-12-05 09:50',
    'Mitschnitt: 15 Stunden, 60 Viertelstunden, 15 echte Einträge der alten Liste: ' . json_encode([count($listeStunden), count($listeViertel), count($listeAlt), date('Y-m-d H:i', $jetzt)]));

/* --- Stundenliste -------------------------------------------------------------------------------- */

$r = frage(['type' => 'price'], $stunden, $preis, $jetzt);
$z = $zeilen($r);
pruefe(!$r['isError'] && $z[0] === 'Electricity price for 15 hour(s) from 2026-12-05 09:00 to 2026-12-06 00:00, in ct/kWh, now 51.3.', 'Stundenliste, Kopfzeile: ' . $z[0]);
$tag = 'Today (2026-12-05): lowest 47.1 at 23:00, highest 59.2 at 17:00, average ' . $zahl($mittel($listeStunden)) . '. ' . $jeStunde($listeStunden, $jetzt);
pruefe(($z[1] ?? '') === $tag, 'Stundenliste, Tageszeile: ' . ($z[1] ?? '') . ' // erwartet: ' . $tag);
pruefe(str_contains($z[1] ?? '', 'Per hour: 09:00 51.3, 10:00 50.7, 11:00 49.4,') && str_ends_with($z[1] ?? '', ', 23:00 47.1.'), 'die Stunden stehen mit Uhrzeit und Preis in der Zeile: ' . ($z[1] ?? ''));
pruefe(($z[2] ?? '') === 'No prices for tomorrow yet.' && count($z) === 3, 'morgen ist noch nicht veröffentlicht, das sagt die letzte Zeile: ' . json_encode(array_slice($z, 2)));
pruefe($r['problem'] === null, 'kein Problem für den Selbsttest: ' . json_encode($r['problem']));

/* --- Viertelstundenliste ------------------------------------------------------------------------- */

$r = frage(['type' => 'price'], $viertel, $preis, $jetzt);
$z = $zeilen($r);
pruefe(!$r['isError'] && $z[0] === 'Electricity price for 15 hour(s) from 2026-12-05 09:00 to 2026-12-06 00:00, in ct/kWh, now 48.5. The prices change every 15 minutes, the hours give their average.',
    'Viertelstunden, Kopfzeile: ' . $z[0]);
pruefe($zahl((float)$mitschnitt['variablen'][(string)$preis]['wert']) === '48.5', 'Gegenprobe: „now“ ist der Wert der Preisvariable im Mitschnitt');
$kommend = $kommende($listeViertel, $jetzt);
$tag = 'Today (2026-12-05): lowest 45.5 at 23:45, highest 59.6 at 17:30, average ' . $zahl($mittel($kommend)) . '. ' . $jeStunde($listeViertel, $jetzt);
pruefe(($z[1] ?? '') === $tag, 'Viertelstunden, Tageszeile: ' . ($z[1] ?? '') . ' // erwartet: ' . $tag);
pruefe($jeStunde($listeViertel, $jetzt) === $jeStunde($listeStunden, $jetzt), 'Gegenprobe: Die Stundenmittel der Viertelstunden sind die Stundenliste des Tibber-Moduls');
pruefe(count($kommend) === 57 && $kommend[0]['start'] === strtotime('2026-12-05 09:45'), 'Minimum, Maximum und Mittel zählen ab dem laufenden Eintrag (09:45)');

/* --- Günstigstes Fenster ------------------------------------------------------------------------- */

$r = frage(['type' => 'price', 'hours' => 3], $viertel, $preis, $jetzt);
$erwartet = (string)$fenster($listeViertel, $jetzt, 3.0);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. ' . $erwartet . ' Per hour: '), 'hours=3, Viertelstunden: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 200) . ' // erwartet: ' . $erwartet);
pruefe(preg_match('/^Cheapest 3 hour\(s\): \d\d:(00|15|30|45) to \d\d:(00|15|30|45), average [\d.]+\.$/', $erwartet) === 1, 'das Fenster beginnt an einer Viertelstunde: ' . $erwartet);
$r = frage(['type' => 'price', 'hours' => 1.5], $stunden, $preis, $jetzt);
$erwartet = (string)$fenster($listeStunden, $jetzt, 1.5);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. ' . $erwartet . ' Per hour: ') && str_starts_with($erwartet, 'Cheapest 1.5 hour(s): '), 'hours=1.5, Stundenliste: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 200) . ' // erwartet: ' . $erwartet);
// Das günstigste Fenster kann das jetzt beginnende sein: Uhr auf 23:10, eine halbe Stunde passt nur noch ab jetzt oder 23:30
$spaet = (int)strtotime('2026-12-05 23:10:00');
$r = frage(['type' => 'price', 'hours' => 0.5], $viertel, $preis, $spaet);
$erwartet = (string)$fenster($listeViertel, $spaet, 0.5);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. ' . $erwartet . ' Per hour: '), 'hours=0.5 um 23:10: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 200) . ' // erwartet: ' . $erwartet);
$r = frage(['type' => 'price', 'hours' => 20], $viertel, $preis, $jetzt);
$z = $zeilen($r);
pruefe(!$r['isError'] && !str_contains($r['text'], 'Cheapest') && end($z) === 'No window of 20 hour(s) fits into the known prices.' && count($z) === 4,
    'hours=20 passt nicht in 14 Stunden: ' . json_encode(array_slice($z, 2)));
foreach ([0, -2, 49] as $falsch) {
    $r = frage(['type' => 'price', 'hours' => $falsch], $viertel, $preis, $jetzt);
    pruefe($r['isError'] && $r['text'] === 'Parameter "hours" must be a number of hours up to 48.', 'hours=' . $falsch . ' wird abgewiesen: ' . $r['text']);
}
$r = frage(['hours' => 3], $viertel, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === 'Parameter "hours" only works with type=price.', 'hours ohne type=price: ' . $r['text']);

/* --- Die Uhr läuft weiter ------------------------------------------------------------------------ */

$abend = (int)strtotime('2026-12-05 20:10:00');
$r = frage(['type' => 'price'], $stunden, $preis, $abend);
$z = $zeilen($r);
pruefe(!$r['isError'] && $z[0] === 'Electricity price for 4 hour(s) from 2026-12-05 20:00 to 2026-12-06 00:00, in ct/kWh, now 54.7.', 'um 20:10 noch vier Stunden: ' . $z[0]);
pruefe(str_starts_with($z[1] ?? '', 'Today (2026-12-05): lowest 47.1 at 23:00, highest 54.7 at 20:00, ') && str_ends_with($z[1] ?? '', 'Per hour: 20:00 54.7, 21:00 51.2, 22:00 49.6, 23:00 47.1.'), 'um 20:10: ' . ($z[1] ?? ''));
// Dieselbe Liste vom Vortag aus gesehen: Ihre Einträge liegen dann „morgen“, einen laufenden Preis gibt es nicht
$vortag = (int)strtotime('2026-12-04 15:00:00');
$r = frage(['type' => 'price'], $stunden, $preis, $vortag);
$z = $zeilen($r);
pruefe(!$r['isError'] && $z[0] === 'Electricity price for 15 hour(s) from 2026-12-05 09:00 to 2026-12-06 00:00, in ct/kWh.', 'vom Vortag aus: Kopfzeile ohne „now“: ' . $z[0]);
pruefe(str_starts_with($z[1] ?? '', 'Tomorrow (2026-12-05): lowest 47.1 at 23:00, highest 59.2 at 17:00, ') && count($z) === 2, 'vom Vortag aus heißt der Tag „Tomorrow“, ohne Zeile zu fehlenden Preisen: ' . json_encode(array_map(static fn (string $s): string => mb_substr($s, 0, 80), $z)));
$r = frage(['type' => 'price', 'hours' => 3], $stunden, $preis, $vortag);
$erwartet = (string)$fenster($listeStunden, $vortag, 3.0);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. ' . $erwartet . ' Per hour: ') && !str_contains($erwartet, 'now'), 'Fenster am Folgetag: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 200) . ' // erwartet: ' . $erwartet);

/* --- Alte Liste: Platzhalter und abgelaufen ------------------------------------------------------- */

$damals = (int)$mitschnitt['variablen'][(string)$alt]['geaendert'];
$r = frage(['type' => 'price'], $alt, $preis, $damals);
$z = $zeilen($r);
$kopf = sprintf('Electricity price for 15 hour(s) from 2025-09-21 09:00 to 2025-09-22 00:00, in ct/kWh, now %s.', $zahl((float)$listeAlt[0]['price']));
pruefe(!$r['isError'] && $z[0] === $kopf, 'alte Liste zu ihrer Zeit: Platzhalter für morgen zählen nicht als Stunden: ' . $z[0] . ' // erwartet: ' . $kopf);
$kleinster = min(array_column($listeAlt, 'price'));
pruefe($kleinster > 0 && str_starts_with($z[1] ?? '', 'Today (2025-09-21): lowest ' . $zahl((float)$kleinster) . ' at ') && !str_contains($r['text'], ' 0,') && !str_contains($r['text'], 'lowest 0 '),
    'ein Platzhalter mit Preis 0 ist nicht der günstigste Preis: ' . mb_substr($z[1] ?? '', 0, 120));
pruefe(($z[2] ?? '') === 'No prices for tomorrow yet.' && count($z) === 3, 'Platzhalter für morgen heißen „noch keine Preise“: ' . json_encode(array_slice($z, 2)));
$r = frage(['type' => 'price'], $alt, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === 'The price forecast holds no coming prices; its last entry ended 2025-09-22 00:00.', 'abgelaufene Liste: Absage mit dem Ende des letzten Eintrags: ' . $r['text']);
pruefe($r['problem'] === 'stale', 'für den Selbsttest: stale: ' . json_encode($r['problem']));
$nachMitternacht = (int)strtotime('2026-12-06 00:00:00');
$r = frage(['type' => 'price'], $viertel, $preis, $nachMitternacht);
pruefe($r['isError'] && $r['text'] === 'The price forecast holds no coming prices; its last entry ended 2026-12-06 00:00.', 'genau am Ende des letzten Eintrags ist die Liste abgelaufen: ' . $r['text']);

/* --- Einheit ------------------------------------------------------------------------------------- */

$ohneEinheit = 'The price forecast is not usable: it takes its unit from the electricity price of the module, and that is missing or has no suffix with ct/kWh or €/kWh.';
$r = frage(['type' => 'price'], $stunden, 0, $jetzt);
pruefe($r['isError'] && $r['text'] === $ohneEinheit && $r['problem'] === 'unit', 'ohne Strompreis keine Einheit, keine Preise: ' . $r['text'] . ' ' . json_encode($r['problem']));
// Die Textvariable der Liste selbst trägt keine Einheit (echt): als Quelle der Einheit taugt sie nicht
$r = frage(['type' => 'price'], $stunden, $stunden, $jetzt);
pruefe($r['isError'] && $r['text'] === $ohneEinheit, 'eine Variable ohne Einheit: geraten wird nicht: ' . $r['text']);
// Angenommen (an keiner Anlage gefunden): Der Strompreis steht in €/kWh, dann gilt auch die Liste in Euro
$r = frage(['type' => 'price'], $stunden, $preis, $jetzt, null, [$preis => ['einheit' => ' €/kWh']]);
pruefe(!$r['isError'] && str_ends_with($zeilen($r)[0], 'in ct/kWh, now 5130.'), 'Strompreis in Euro: Die Liste wird in Cent umgerechnet: ' . $zeilen($r)[0]);

/* --- Keine Liste --------------------------------------------------------------------------------- */

$keineListe = 'The price forecast holds no list of prices.';
$r = frage(['type' => 'price'], $preis, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === $keineListe && $r['problem'] === 'list', 'eine Zahl statt einer Liste (der aktuelle Preis): ' . $r['text'] . ' ' . json_encode($r['problem']));
$r = frage(['type' => 'price'], 69990, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === $keineListe, 'die Variable fehlt: ' . $r['text']);
// Angenommen: eine abgeschnittene Liste (kein gültiges JSON)
$r = frage(['type' => 'price'], $stunden, $preis, $jetzt, null, [$stunden => ['wert' => substr((string)$mitschnitt['variablen'][(string)$stunden]['wert'], 0, 500)]]);
pruefe($r['isError'] && $r['text'] === $keineListe, 'abgeschnittenes JSON: ' . $r['text']);

/* --- Widersprüche und ohne Vorschau ---------------------------------------------------------------- */

$r = frage(['type' => 'price', 'room' => 'Küche'], $stunden, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === 'type=price gives the coming electricity prices of the house; leave out room.', 'mit Raum: ' . $r['text']);
$r = frage(['type' => 'price', 'name' => 'Waschmaschine', 'period' => 'today', 'active_only' => true], $stunden, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === 'type=price gives the coming electricity prices of the house; leave out name, active_only, period.', 'mit Name, active_only und Zeitraum: ' . $r['text']);
$r = frage(['type' => 'price', 'from' => '2026-12-06'], $stunden, $preis, $jetzt);
pruefe($r['isError'] && $r['text'] === 'type=price gives the coming electricity prices of the house; leave out from.', 'mit from: ' . $r['text']);
$r = frage(['type' => 'price'], 0, 0, $jetzt);
pruefe($r['isError'] && str_starts_with($r['text'], 'Unknown type "price".') && $r['problem'] === null, 'ohne Preisvorschau gibt es den Typ nicht: ' . $r['text']);

/* --- Übersetzung --------------------------------------------------------------------------------- */

$fehlend = [];
$r = frage(['type' => 'price', 'hours' => 3], $viertel, $preis, $jetzt, $de);
$fehlend = array_merge($fehlend, $letzteAnlage->missing);
$z = $zeilen($r);
pruefe($z[0] === 'Strompreis für 15 Stunde(n) von 2026-12-05 09:00 bis 2026-12-06 00:00, in ct/kWh, jetzt 48.5. Die Preise wechseln alle 15 Minuten, die Stunden nennen ihr Mittel.', 'auf Deutsch, Kopfzeile: ' . $z[0]);
pruefe(str_starts_with($z[1] ?? '', 'Heute (2026-12-05): am günstigsten 45.5 um 23:45, am teuersten 59.6 um 17:30, im Mittel ') && str_contains($z[1] ?? '', ' Günstigste 3 Stunde(n): ') && str_contains($z[1] ?? '', ' Je Stunde: 09:00 51.3, '),
    'auf Deutsch, Tageszeile: ' . mb_substr($z[1] ?? '', 0, 200));
pruefe(($z[2] ?? '') === 'Für morgen gibt es noch keine Preise.', 'auf Deutsch, morgen: ' . ($z[2] ?? ''));
foreach ([[['type' => 'price', 'hours' => 20], $viertel, $preis, $jetzt], [['type' => 'price'], $alt, $preis, $jetzt], [['type' => 'price'], $stunden, 0, $jetzt], [['type' => 'price'], $preis, $preis, $jetzt],
    [['type' => 'price', 'room' => 'Küche'], $stunden, $preis, $jetzt], [['hours' => 3], $stunden, $preis, $jetzt], [['type' => 'price', 'hours' => 49], $stunden, $preis, $jetzt],
    [['type' => 'price', 'hours' => 3], $stunden, $preis, $vortag], [['type' => 'price', 'hours' => 0.5], $viertel, $preis, $spaet]] as [$argumente, $liste, $einheit, $uhr]) {
    $r = frage($argumente, $liste, $einheit, $uhr, $de);
    $fehlend = array_merge($fehlend, $letzteAnlage->missing);
}
pruefe($fehlend === [] && !str_starts_with($r['text'], 'FEHLT'), 'jeder Text der Preisvorschau ist übersetzt: ' . json_encode(array_values(array_unique($fehlend)), JSON_UNESCAPED_UNICODE));

ende('Preisvorschau');
