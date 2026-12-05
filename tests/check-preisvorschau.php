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
 *
 * Mitschnitt nuc_2026-12-05_preisvorschau-morgen.json (nur gelesen, 05.12.2026 14:23): dieselben Listen #58189 und #51643
 * am Nachmittag, nachdem die Preise für den 06.12.2026 veröffentlicht waren (10 und 24 Stunden, 40 und 96 Viertelstunden),
 * dazu der aktuelle Preis #37532. Der letzte Abschnitt prüft daran die Antwort über zwei Tage.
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
// Die Länge steht mit bis zu zwei Stellen in der Antwort: 1.25 Stunden hießen auf eine Stelle „1.3“ (Code-Review 05.12.2026)
$dauer = static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
// Beginne, die für das günstigste Fenster in Frage kommen: jetzt, der Anfang eines kommenden Eintrags und der Beginn, mit
// dem das Fenster am Ende eines Eintrags endet. Bei Preisen, die je Eintrag gleich bleiben, liegt das günstigste Fenster
// immer an einer dieser Stellen; nur mit den Anfängen fehlten bei 1,5 Stunden an der Stundenliste die Fenster ab halb
// (Code-Review 05.12.2026). Aufsteigend, bei gleichem Preis gilt der frühere.
$beginne = static function (array $liste, int $ab, float $laenge): array {
    $alle = [$ab];
    foreach ($liste as $e) {
        $alle[] = $e['start'];
        $alle[] = $e['end'] - (int)round($laenge * 3600);
    }
    $alle = array_values(array_unique(array_filter($alle, static fn (int $t): bool => $t >= $ab)));
    sort($alle);
    return $alle;
};
// Günstigstes Fenster ganz innerhalb der bekannten Preise
$fenster = static function (array $liste, int $ab, float $laenge) use ($zahl, $dauer, $beginne): ?string {
    $ende = max(array_column($liste, 'end'));
    $bestes = null;
    foreach ($beginne($liste, $ab, $laenge) as $beginn) {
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
        : sprintf('Cheapest %s hour(s): %s to %s, average %s.', $dauer($laenge), $bestes[0] === $ab ? 'now' : date('H:i', $bestes[0]), date('H:i', $bestes[1]), $zahl($bestes[2]));
};
// Unabhängige Gegenprobe ohne Wissen über Preisgrenzen: das kleinste Mittel aller Fenster, die an diesem Tag jetzt oder zu
// einer vollen Minute beginnen und lückenlos in den bekannten Preisen liegen. null = keins passt.
$kleinstesMittel = static function (array $liste, int $ab, float $laenge, string $tag): ?float {
    $sekunden = (int)round($laenge * 3600);
    $ende = max(array_column($liste, 'end'));
    $kleinstes = null;
    for ($beginn = $ab; $beginn + $sekunden <= $ende; $beginn = $beginn - $beginn % 60 + 60) {
        if (date('Y-m-d', $beginn) !== $tag) {
            continue;
        }
        $summe = 0.0;
        $gedeckt = 0;
        foreach ($liste as $e) {
            $anteil = max(0, min($beginn + $sekunden, $e['end']) - max($beginn, $e['start']));
            $summe += $e['price'] * $anteil;
            $gedeckt += $anteil;
        }
        if ($gedeckt === $sekunden && ($kleinstes === null || $summe / $sekunden < $kleinstes)) {
            $kleinstes = $summe / $sekunden;
        }
    }
    return $kleinstes;
};
// Das Mittel, das die Antwort in der Zeile dieses Tages für das günstigste Fenster nennt; null = kein Fenster
$genanntesMittel = static function (array $r, string $tag): ?float {
    foreach (explode("\n", (string)$r['text']) as $zeile) {
        if (str_contains($zeile, '(' . $tag . '): ') && preg_match('/ Cheapest [\d.]+ hour\(s\): \S+ to \S+, average (-?[\d.]+)\. /', $zeile, $m) === 1) {
            return (float)$m[1];
        }
    }
    return null;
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
// Code-Review 05.12.2026, Befund 2: Bei einer Länge, die kein Vielfaches der Einträge ist, kann das günstigste Fenster an
// einem Eintragsende enden statt an einem Anfang zu beginnen. Echter Fall an der Stundenliste: 1,5 Stunden ab 22:30
// (bis Mitternacht, im Mittel 47.96) sind günstiger als jedes Fenster ab einer vollen Stunde (12:00, im Mittel 48.5).
$r = frage(['type' => 'price', 'hours' => 1.5], $stunden, $preis, $jetzt);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. Cheapest 1.5 hour(s): 22:30 to 00:00, average 48. Per hour: '), 'hours=1.5, Stundenliste: das Fenster ab 22:30 ist das günstigste: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 160));
foreach ([[$stunden, $listeStunden, 1.5], [$stunden, $listeStunden, 2.5], [$stunden, $listeStunden, 1.25], [$stunden, $listeStunden, 3.0], [$viertel, $listeViertel, 0.4], [$viertel, $listeViertel, 1.25], [$viertel, $listeViertel, 3.0]] as [$id, $liste, $laenge]) {
    $r = frage(['type' => 'price', 'hours' => $laenge], $id, $preis, $jetzt);
    $genannt = $genanntesMittel($r, '2026-12-05');
    $kleinstes = $kleinstesMittel($kommende($liste, $jetzt), $jetzt, $laenge, '2026-12-05');
    pruefe($genannt !== null && $kleinstes !== null && abs($genannt - $kleinstes) <= 0.05 + 1e-6,
        'Gegenprobe Minute für Minute, ' . ($id === $stunden ? 'Stundenliste' : 'Viertelstunden') . ', hours=' . $laenge . ': kein Fenster ist günstiger als das genannte: genannt ' . json_encode($genannt) . ', kleinstes ' . json_encode($kleinstes === null ? null : round($kleinstes, 2)));
}
// Code-Review 05.12.2026, Befund 3: Die Länge steht, wie sie verlangt war; 1,25 Stunden hießen „1.3 hour(s)“
$r = frage(['type' => 'price', 'hours' => 1.25], $viertel, $preis, $jetzt);
$erwartet = (string)$fenster($listeViertel, $jetzt, 1.25);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. ' . $erwartet . ' Per hour: ') && str_starts_with($erwartet, 'Cheapest 1.25 hour(s): '), 'hours=1.25 steht als 1.25 in der Antwort: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 160) . ' // erwartet: ' . $erwartet);
$r = frage(['type' => 'price', 'hours' => 0.25], $viertel, $preis, $jetzt);
pruefe(!$r['isError'] && str_contains($zeilen($r)[1] ?? '', '. Cheapest 0.25 hour(s): '), 'hours=0.25 steht als 0.25 in der Antwort: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 160));
$r = frage(['type' => 'price', 'hours' => 20.25], $viertel, $preis, $jetzt);
$z = $zeilen($r);
pruefe(!$r['isError'] && end($z) === 'No window of 20.25 hour(s) fits into the known prices.', 'hours=20.25 passt nicht, die Länge steht genau da: ' . json_encode(array_slice($z, 2)));
$r = frage(['type' => 'price', 'hours' => 1.25], $viertel, $preis, $jetzt, $de);
pruefe(str_contains($zeilen($r)[1] ?? '', ' Günstigste 1.25 Stunde(n): '), 'hours=1.25 auf Deutsch: ' . mb_substr($zeilen($r)[1] ?? $r['text'], 0, 160));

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

/* --- Preise für morgen veröffentlicht (zweiter Mitschnitt) ------------------------------------------ */

// Ab hier gilt der Mitschnitt vom Nachmittag; anlage() liest $mitschnitt
$mitschnitt = fixture('nuc_2026-12-05_preisvorschau-morgen.json');
$jetzt = (int)$mitschnitt['jetzt'];
$heute = '2026-12-05';
$morgen = '2026-12-06';
$roh = static fn (int $id): array => json_decode((string)$mitschnitt['variablen'][(string)$id]['wert'], true, 512, JSON_THROW_ON_ERROR);
$amTag = static fn (array $liste, string $tag): array => array_values(array_filter($liste, static fn (array $e): bool => date('Y-m-d', $e['start']) === $tag));
$laufend = static fn (array $liste, int $ab): ?array => array_values(array_filter($liste, static fn (array $e): bool => $e['start'] <= $ab && $e['end'] > $ab))[0] ?? null;
// Günstigste und teuerste Zeit, bei gleichem Preis die frühere
$extreme = static function (array $liste) use ($zahl): string {
    $tief = $hoch = $liste[0];
    foreach ($liste as $e) {
        $tief = $e['price'] < $tief['price'] ? $e : $tief;
        $hoch = $e['price'] > $hoch['price'] ? $e : $hoch;
    }
    return sprintf('lowest %s at %s, highest %s at %s', $zahl((float)$tief['price']), date('H:i', $tief['start']), $zahl((float)$hoch['price']), date('H:i', $hoch['start']));
};
// Günstigstes Fenster, das an diesem Tag beginnt (jetzt, am Anfang eines kommenden Eintrags oder so, dass es am Ende eines
// Eintrags endet); es darf in den Folgetag reichen
$fensterTag = static function (array $kommend, string $tag, int $ab, float $laenge) use ($zahl, $dauer, $beginne): ?string {
    $bestes = null;
    foreach (array_filter($beginne($kommend, $ab, $laenge), static fn (int $t): bool => date('Y-m-d', $t) === $tag) as $beginn) {
        $bis = $beginn + (int)round($laenge * 3600);
        $summe = 0.0;
        $gedeckt = 0;
        foreach ($kommend as $e) {
            $anteil = max(0, min($bis, $e['end']) - max($beginn, $e['start']));
            $summe += $e['price'] * $anteil;
            $gedeckt += $anteil;
        }
        if ($gedeckt === $bis - $beginn && ($bestes === null || $summe / $gedeckt < $bestes[2] - 1e-9)) {
            $bestes = [$beginn, $bis, $summe / $gedeckt];
        }
    }
    return $bestes === null ? null
        : sprintf('Cheapest %s hour(s): %s to %s, average %s.', $dauer($laenge), $bestes[0] === $ab ? 'now' : date('H:i', $bestes[0]), date('H:i', $bestes[1]), $zahl($bestes[2]));
};

$rohStunden = $roh($stunden);
$rohViertel = $roh($viertel);
$jeTag = static fn (array $liste): array => [count($amTag($liste, $heute)), count($amTag($liste, $morgen)), count($liste)];
pruefe($jeTag($rohStunden) === [10, 24, 34] && $jeTag($rohViertel) === [40, 96, 136] && date('Y-m-d H:i', $jetzt) === '2026-12-05 14:23',
    'zweiter Mitschnitt: 10 und 24 Stunden, 40 und 96 Viertelstunden für heute und morgen: ' . json_encode([$jeTag($rohStunden), $jeTag($rohViertel), date('Y-m-d H:i', $jetzt)]));
pruefe(array_filter(array_merge($rohStunden, $rohViertel), static fn (array $e): bool => ($e['level'] ?? '') === '' || $e['price'] <= 0) === [],
    'die Einträge für morgen sind echte Preise, keine Platzhalter');

foreach ([['Stundenliste', $stunden, ''], ['Viertelstunden', $viertel, ' The prices change every 15 minutes, the hours give their average.']] as [$name, $id, $zusatz]) {
    $liste = $roh($id);
    $kommend = $kommende($liste, $jetzt);
    $r = frage(['type' => 'price'], $id, $preis, $jetzt);
    $z = $zeilen($r);
    $kopf = 'Electricity price for 34 hour(s) from 2026-12-05 14:00 to 2026-12-07 00:00, in ct/kWh, now ' . $zahl((float)($laufend($liste, $jetzt)['price'] ?? -1)) . '.' . $zusatz;
    pruefe(!$r['isError'] && $z[0] === $kopf, $name . ' über zwei Tage, Kopfzeile: ' . $z[0] . ' // erwartet: ' . $kopf);
    foreach ([[1, 'Today', $heute], [2, 'Tomorrow', $morgen]] as [$nr, $wort, $tag]) {
        $tagKommend = $amTag($kommend, $tag);
        $erwartet = sprintf('%s (%s): %s, average %s. %s', $wort, $tag, $extreme($tagKommend), $zahl($mittel($tagKommend)), $jeStunde($amTag($liste, $tag), $jetzt));
        pruefe(($z[$nr] ?? '') === $erwartet, $name . ', Zeile „' . $wort . '“: ' . ($z[$nr] ?? '') . ' // erwartet: ' . $erwartet);
    }
    pruefe(count($z) === 3 && !str_contains($r['text'], 'No prices for tomorrow yet.'), $name . ': zwei Tageszeilen, keine Zeile zu fehlenden Preisen: ' . count($z) . ' Zeilen');
    pruefe($r['problem'] === null, $name . ': kein Problem für den Selbsttest: ' . json_encode($r['problem']));

    $r = frage(['type' => 'price', 'hours' => 3], $id, $preis, $jetzt);
    $z = $zeilen($r);
    $fensterHeute = (string)$fensterTag($kommend, $heute, $jetzt, 3.0);
    $fensterMorgen = (string)$fensterTag($kommend, $morgen, $jetzt, 3.0);
    pruefe(!$r['isError'] && str_contains($z[1] ?? '', '. ' . $fensterHeute . ' Per hour: ') && str_starts_with($fensterHeute, 'Cheapest 3 hour(s): '),
        $name . ', hours=3, Fenster heute: ' . mb_substr($z[1] ?? $r['text'], 0, 160) . ' // erwartet: ' . $fensterHeute);
    pruefe(str_contains($z[2] ?? '', '. ' . $fensterMorgen . ' Per hour: ') && str_starts_with($fensterMorgen, 'Cheapest 3 hour(s): ') && !str_contains($fensterMorgen, 'now'),
        $name . ', hours=3, Fenster morgen: ' . mb_substr($z[2] ?? '', 0, 160) . ' // erwartet: ' . $fensterMorgen);
    pruefe(substr_count($r['text'], 'Cheapest 3 hour(s): ') === 2 && count($z) === 3, $name . ', hours=3: je Tag genau ein Fenster, sonst keine Zeile: ' . substr_count($r['text'], 'Cheapest') . ' Fenster, ' . count($z) . ' Zeilen');
}
pruefe($zahl((float)$laufend($rohViertel, $jetzt)['price']) === $zahl((float)$mitschnitt['variablen'][(string)$preis]['wert']), 'Gegenprobe: „now“ der Viertelstunden ist der Wert der Preisvariable im Mitschnitt: '
    . json_encode([$laufend($rohViertel, $jetzt)['price'], $mitschnitt['variablen'][(string)$preis]['wert']]));
// Gegenprobe über beide Tage: Die Stundenliste des Tibber-Moduls ist das auf zwei Stellen gerundete Mittel der Viertelstunden.
// Auf eine Stelle gekürzt weicht deshalb eine Stunde ab (06.12. 04:00: Mittel 43.8475, Stundenliste 43.85, also 43.9 gegen 43.8);
// das ist doppelt gerundet und liegt an den Daten, jede Liste wird für sich richtig wiedergegeben.
$summeJeStunde = [];
foreach ($rohViertel as $e) {
    $stunde = $e['start'] - ($e['start'] + (int)date('Z', $e['start'])) % 3600;
    $summeJeStunde[$stunde] = ($summeJeStunde[$stunde] ?? 0.0) + $e['price'] * ($e['end'] - $e['start']) / 3600;
}
$ungenau = $andereStelle = [];
foreach ($rohStunden as $e) {
    $mittelDerStunde = $summeJeStunde[$e['start']] ?? -1.0;
    if (abs($mittelDerStunde - $e['price']) > 0.005 + 1e-9) {
        $ungenau[] = date('Y-m-d H:i', $e['start']);
    }
    if ($zahl($mittelDerStunde) !== $zahl((float)$e['price'])) {
        $andereStelle[] = date('Y-m-d H:i', $e['start']) . ' ' . $zahl($mittelDerStunde) . '/' . $zahl((float)$e['price']);
    }
}
pruefe(count($summeJeStunde) === 34 && $ungenau === [], 'Gegenprobe über beide Tage: Die Stundenliste ist das auf zwei Stellen gerundete Mittel der Viertelstunden: ' . json_encode($ungenau));
pruefe($andereStelle === ['2026-12-06 04:00 43.8/43.9'], 'auf eine Stelle weicht nur die doppelt gerundete Stunde ab: ' . json_encode($andereStelle));

// Ein Fenster, das heute beginnt, darf in den Folgetag reichen: um 23:10 enden drei Stunden erst morgen
$spaet = (int)strtotime('2026-12-05 23:10:00');
$kommend = $kommende($rohViertel, $spaet);
$r = frage(['type' => 'price', 'hours' => 3], $viertel, $preis, $spaet);
$z = $zeilen($r);
$fensterHeute = (string)$fensterTag($kommend, $heute, $spaet, 3.0);
pruefe(!$r['isError'] && str_contains($z[1] ?? '', '. ' . $fensterHeute . ' Per hour: 23:00 ') && preg_match('/^Cheapest 3 hour\(s\): (now|23:\d\d) to 02:\d\d, /', $fensterHeute) === 1,
    'um 23:10 reicht das Fenster von heute in den Folgetag: ' . mb_substr($z[1] ?? $r['text'], 0, 160) . ' // erwartet: ' . $fensterHeute);
$fensterMorgen = (string)$fensterTag($kommend, $morgen, $spaet, 3.0);
pruefe(str_contains($z[2] ?? '', '. ' . $fensterMorgen . ' Per hour: 00:00 ') && $fensterMorgen !== '', 'um 23:10, Fenster morgen: ' . mb_substr($z[2] ?? '', 0, 160) . ' // erwartet: ' . $fensterMorgen);
// 30 Stunden passen nur noch ab heute, 40 gar nicht
$kommend = $kommende($rohStunden, $jetzt);
$r = frage(['type' => 'price', 'hours' => 30], $stunden, $preis, $jetzt);
$z = $zeilen($r);
$fensterHeute = (string)$fensterTag($kommend, $heute, $jetzt, 30.0);
pruefe(!$r['isError'] && str_contains($z[1] ?? '', '. ' . $fensterHeute . ' Per hour: ') && $fensterHeute !== '' && $fensterTag($kommend, $morgen, $jetzt, 30.0) === null
    && substr_count($r['text'], 'Cheapest') === 1 && count($z) === 3, 'hours=30 passt nur ab heute, morgen bleibt ohne Fenster: ' . mb_substr($z[1] ?? $r['text'], 0, 160) . ' // erwartet: ' . $fensterHeute);
$r = frage(['type' => 'price', 'hours' => 40], $stunden, $preis, $jetzt);
$z = $zeilen($r);
pruefe(!$r['isError'] && !str_contains($r['text'], 'Cheapest') && end($z) === 'No window of 40 hour(s) fits into the known prices.' && count($z) === 4 && !str_contains($r['text'], 'No prices for tomorrow yet.'),
    'hours=40 passt nicht in 34 Stunden: ' . json_encode(array_slice($z, 3)));

// Code-Review 05.12.2026, Befund 2, über zwei Tage: 2,5 Stunden an der Stundenliste. Heute ist das Fenster ab 23:30 das
// günstigste (im Mittel 46.41, ab 23:00 wären es 46.7); es beginnt an keiner Preisgrenze und reicht in den Folgetag.
$kommend = $kommende($rohStunden, $jetzt);
$r = frage(['type' => 'price', 'hours' => 2.5], $stunden, $preis, $jetzt);
$z = $zeilen($r);
pruefe(!$r['isError'] && str_contains($z[1] ?? '', '. Cheapest 2.5 hour(s): 23:30 to 02:00, average 46.4. Per hour: '), 'hours=2.5, Stundenliste, heute: das Fenster ab 23:30: ' . mb_substr($z[1] ?? $r['text'], 0, 160));
$fensterMorgen = (string)$fensterTag($kommend, $morgen, $jetzt, 2.5);
pruefe(str_contains($z[2] ?? '', '. ' . $fensterMorgen . ' Per hour: ') && str_starts_with($fensterMorgen, 'Cheapest 2.5 hour(s): '), 'hours=2.5, Stundenliste, morgen: ' . mb_substr($z[2] ?? '', 0, 160) . ' // erwartet: ' . $fensterMorgen);
foreach ([[$stunden, $rohStunden, 1.5], [$stunden, $rohStunden, 2.5], [$stunden, $rohStunden, 3.5], [$stunden, $rohStunden, 1.25], [$viertel, $rohViertel, 0.4], [$viertel, $rohViertel, 1.25], [$viertel, $rohViertel, 3.0]] as [$id, $liste, $laenge]) {
    $r = frage(['type' => 'price', 'hours' => $laenge], $id, $preis, $jetzt);
    // Nur für morgen: Dessen Fenster liegen ganz in der Liste. Für heute taugt die Gegenprobe Minute für Minute nicht, weil
    // ein Fenster, das um 23:59 beginnt, fast ganz in den günstigen Morgenstunden liegt; gemeint sind Fenster, die an einer
    // Preisgrenze beginnen oder enden (die Prüfung darüber).
    foreach ([$morgen] as $tag) {
        $genannt = $genanntesMittel($r, $tag);
        $kleinstes = $kleinstesMittel($kommende($liste, $jetzt), $jetzt, $laenge, $tag);
        pruefe($genannt !== null && $kleinstes !== null && abs($genannt - $kleinstes) <= 0.05 + 1e-6,
            'Gegenprobe Minute für Minute, ' . ($id === $stunden ? 'Stundenliste' : 'Viertelstunden') . ', hours=' . $laenge . ', ' . $tag . ': genannt ' . json_encode($genannt) . ', kleinstes ' . json_encode($kleinstes === null ? null : round($kleinstes, 2)));
    }
}

// Nach Mitternacht ist der zweite Tag „heute“, und für morgen fehlen die Preise wieder
$nacht = (int)strtotime('2026-12-06 00:10:00');
$r = frage(['type' => 'price'], $stunden, $preis, $nacht);
$z = $zeilen($r);
$kopf = 'Electricity price for 24 hour(s) from 2026-12-06 00:00 to 2026-12-07 00:00, in ct/kWh, now ' . $zahl((float)$amTag($rohStunden, $morgen)[0]['price']) . '.';
pruefe(!$r['isError'] && $z[0] === $kopf, 'um 00:10 des Folgetags, Kopfzeile: ' . $z[0] . ' // erwartet: ' . $kopf);
$erwartet = sprintf('Today (%s): %s, average %s. %s', $morgen, $extreme($amTag($rohStunden, $morgen)), $zahl($mittel($amTag($rohStunden, $morgen))), $jeStunde($amTag($rohStunden, $morgen), $nacht));
pruefe(($z[1] ?? '') === $erwartet && ($z[2] ?? '') === 'No prices for tomorrow yet.' && count($z) === 3, 'um 00:10 heißt der 06.12. „Today“, morgen fehlt: ' . mb_substr($z[1] ?? '', 0, 120) . ' // ' . json_encode(array_slice($z, 2)));

// Auf Deutsch
$r = frage(['type' => 'price', 'hours' => 3], $viertel, $preis, $jetzt, $de);
$z = $zeilen($r);
pruefe(str_starts_with($z[0], 'Strompreis für 34 Stunde(n) von 2026-12-05 14:00 bis 2026-12-07 00:00, in ct/kWh, jetzt ') && str_starts_with($z[1] ?? '', 'Heute (2026-12-05): am günstigsten ')
    && str_starts_with($z[2] ?? '', 'Morgen (2026-12-06): am günstigsten ') && substr_count($r['text'], ' Günstigste 3 Stunde(n): ') === 2 && count($z) === 3 && $letzteAnlage->missing === [],
    'auf Deutsch über zwei Tage: ' . json_encode(array_map(static fn (string $t): string => mb_substr($t, 0, 60), $z), JSON_UNESCAPED_UNICODE) . ' ' . json_encode($letzteAnlage->missing, JSON_UNESCAPED_UNICODE));

ende('Preisvorschau');
