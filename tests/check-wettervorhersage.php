<?php

declare(strict_types=1);

/*
 * Wettervorhersage (Backlog B21, Wunsch mb-stern t/144611 #108, 28.12.2026): der Leser und die Antwort von get_state mit
 * type=weather („Wie wird das Wetter morgen“, „die nächsten drei Tage“, #110). WeatherForecast::slots()
 * macht aus den Variablen einer OpenWeatherMap-Instanz (Ident => Wert) eine Liste kommender Abschnitte, unabhängig vom
 * Wettermodul: start, end, tempMin, tempMax, rain, snow, probability, wind, humidity, text. null heißt „nicht bekannt“.
 *
 * Zeitraum eines Abschnitts: Das Modul nennt seinen Zeitpunkt „Beginn des Vorhersage-Zeitraumes“, OpenWeatherMap nennt ihn
 * „Time of data forecasted“ und die Regenmenge „Rain volume for last 3 hours“. Der Regen gehört danach in die drei Stunden
 * DAVOR, der Zeitpunkt ist das Ende des Abschnitts. Ausdrücklich steht dieser Bezug in der Doku nicht. Dafür spricht der
 * nuc am 28.12.2026: Um 19:08 stand 19:00 noch vorn, um 19:13 war es 22:00. Wäre der Zeitpunkt der Beginn, fehlte der
 * laufende Abschnitt fast immer.
 *
 * Mitschnitt nuc_2026-12-28_wetter.json (nur gelesen, 28.12.2026 19:03). Echt sind alle Werte. Verschoben wird die Uhr.
 * Angenommen und im Test so benannt: Schnee, Regenwahrscheinlichkeit, abgeschaltete Felder, ein leerer Abschnitt (Zeitpunkt
 * 0, so schreibt ihn das Modul laut Quelltext bei fehlenden Daten) und die Tage der Zeitumstellung.
 */

require __DIR__ . '/pruefen.php';
$leser = dirname(__DIR__) . '/libs/WeatherForecast.php';
if (is_file($leser)) {
    require_once $leser;
}

$mitschnitt = fixture('nuc_2026-12-28_wetter.json');
date_default_timezone_set($mitschnitt['zeitzone']);
$jetzt = (int)$mitschnitt['jetzt'];
$werte = array_column($mitschnitt['variablen'], 'wert', 'ident');

/** @return array<int|string, mixed> */
function abschnitte(array $werte, int $jetzt): array
{
    try {
        return WeatherForecast::slots($werte, $jetzt);
    } catch (Throwable $e) {
        return ['FEHLT' => $e->getMessage()];
    }
}
$zeit = static fn (?int $t): string => $t === null ? '-' : date('d.m. H:i', $t);
$ohne = static fn (array $w, string $muster): array => array_filter($w, static fn (string $ident): bool => preg_match($muster, $ident) !== 1, ARRAY_FILTER_USE_KEY);

/* --- Mitschnitt ----------------------------------------------------------------------------------- */

// Eine Stunde vor dem Mitschnitt liegt das Ende des ersten Abschnitts (19:00) noch vor uns
$alle = abschnitte($werte, $jetzt - 3600);
pruefe(count($alle) === 16, '16 Abschnitte: ' . count($alle));
pruefe($zeit($alle[0]['start'] ?? null) === '28.12. 16:00' && $zeit($alle[0]['end'] ?? null) === '28.12. 19:00', 'der Zeitpunkt ist das Ende der drei Stunden: ' . json_encode($alle[0] ?? $alle));
pruefe(($alle[0]['rain'] ?? null) === 0.69 && ($alle[0]['tempMin'] ?? null) === 6.73 && ($alle[0]['tempMax'] ?? null) === 6.83 && ($alle[0]['text'] ?? null) === 'Leichter Regen', 'die Werte des ersten Abschnitts: ' . json_encode($alle[0] ?? $alle));
$enden = array_column($alle, 'end');
$sortiert = $enden;
sort($sortiert);
pruefe(count($enden) === 16 && $enden === $sortiert, 'nach der Zeit geordnet, nicht nach der Reihenfolge der Anlage');
pruefe(abs(array_sum(array_column($alle, 'rain')) - 3.83) < 0.001, 'der Regen aller Abschnitte zusammen: ' . array_sum(array_column($alle, 'rain')));
$trocken = array_values(array_filter($alle, static fn (mixed $a): bool => is_array($a) && $a['rain'] === 0.0));
pruefe(array_map(static fn (array $a): string => $zeit($a['start']), $trocken) === ['29.12. 13:00', '30.12. 07:00', '30.12. 10:00'], 'trocken sind drei Abschnitte: ' . json_encode($trocken));

$kommend = abschnitte($werte, $jetzt);
pruefe(count($kommend) === 15 && $zeit($kommend[0]['start'] ?? null) === '28.12. 19:00', 'ein vergangener Abschnitt fällt weg, der laufende bleibt: ' . json_encode($kommend[0] ?? $kommend));

/* --- Veraltet und unvollständig ------------------------------------------------------------------ */

pruefe(abschnitte($werte, $jetzt + 3 * 86400) === [], 'drei Tage alte Daten ergeben keine Vorhersage');
pruefe(abschnitte($ohne($werte, '/^HourlyForecast/'), $jetzt) === [], 'eine Instanz ohne Vorhersage (nur das aktuelle Wetter) ergibt keine');
pruefe(abschnitte([], $jetzt) === [], 'eine Instanz ohne Variablen ergibt keine');
$leer = abschnitte(['HourlyForecastBegin_15' => 0, 'HourlyForecastTemperatureMin_15' => 0.0] + $werte, $jetzt);
pruefe(count($leer) === 14, 'angenommen: ein Abschnitt mit Zeitpunkt 0 fällt weg: ' . count($leer));
$karg = abschnitte($ohne($werte, '/^HourlyForecast(Conditions|Rain_3h|Humidity)_/'), $jetzt);
pruefe(count($karg) === 15 && array_key_exists('rain', $karg[0] ?? []) && $karg[0]['rain'] === null && $karg[0]['humidity'] === null && $karg[0]['text'] === null, 'angenommen: ein fehlendes Feld ist unbekannt, nicht 0: ' . json_encode($karg[0] ?? $karg));
pruefe(array_key_exists('probability', $kommend[0] ?? []) && $kommend[0]['probability'] === null, 'die Regenwahrscheinlichkeit ist am nuc abgeschaltet, also unbekannt');

/* --- Angenommene Werte ---------------------------------------------------------------------------- */

$winter = abschnitte(['HourlyForecastSnow_3h_01' => 2.5, 'HourlyForecastRainProbability_01' => 80.0] + $werte, $jetzt);
pruefe(($winter[0]['snow'] ?? null) === 2.5 && ($winter[0]['probability'] ?? null) === 80.0 && ($winter[0]['rain'] ?? null) === 0.51, 'Schnee und Wahrscheinlichkeit neben dem Regen: ' . json_encode($winter[0] ?? $winter));
$fuenf = $werte;
for ($i = 16; $i < 40; $i++) {
    $fuenf[sprintf('HourlyForecastBegin_%02d', $i)] = $werte['HourlyForecastBegin_15'] + ($i - 15) * 10800;
}
pruefe(count(abschnitte($fuenf, $jetzt)) === 39, 'das Modul kennt bis zu 40 Abschnitte: ' . count(abschnitte($fuenf, $jetzt)));

// Zeitumstellung am 28.03.2027 (02:00 → 03:00): drei Stunden sind 10800 Sekunden, auf der Uhr also 01:00 bis 05:00
$ende = (int)mktime(5, 0, 0, 3, 28, 2027);
$umstellung = abschnitte(['HourlyForecastBegin_00' => $ende, 'HourlyForecastRain_3h_00' => 1.0], $ende - 3600);
pruefe($zeit($umstellung[0]['start'] ?? null) === '28.03. 01:00' && ($umstellung[0]['end'] ?? 0) - ($umstellung[0]['start'] ?? 0) === 10800, 'über die Zeitumstellung: ' . json_encode($umstellung));

/* --- Was an der Vorhersage fehlt (für den Selbsttest) --------------------------------------------- */

$problem = static function (array $werte, int $jetzt): mixed {
    try {
        return WeatherForecast::problem($werte, $jetzt);
    } catch (Throwable $e) {
        return 'FEHLT: ' . $e->getMessage();
    }
};
pruefe($problem($werte, $jetzt) === null, 'am Mitschnitt fehlt nichts: ' . json_encode($problem($werte, $jetzt)));
pruefe($problem($ohne($werte, '/^HourlyForecast/'), $jetzt) === 'empty', 'ohne Vorhersage: ' . json_encode($problem($ohne($werte, '/^HourlyForecast/'), $jetzt)));
pruefe($problem($werte, $jetzt + 3 * 86400) === 'stale', 'abgelaufen: ' . json_encode($problem($werte, $jetzt + 3 * 86400)));
$letztes = is_callable(['WeatherForecast', 'end']) ? WeatherForecast::end($werte) : null;
pruefe($zeit($letztes) === '30.12. 16:00', 'das Ende der Vorhersage: ' . $zeit($letztes));

/* --- Backend -------------------------------------------------------------------------------------- */

require_once __DIR__ . '/FakeBackend.php';
$anlage = new FakeBackend($mitschnitt['variablen']);
$anlage->instanzen = [(int)$mitschnitt['instanz'] => array_map('intval', array_keys($mitschnitt['variablen']))];
$gelesen = method_exists($anlage, 'identValues') ? $anlage->identValues((int)$mitschnitt['instanz']) : null;
pruefe($gelesen === $werte, 'das Backend liefert die Werte der Instanz nach Ident');
pruefe(method_exists($anlage, 'identValues') && $anlage->identValues(4711) === [], 'eine unbekannte Instanz hat keine');

/* --- Antwort von get_state mit type=weather ------------------------------------------------------- */

require_once dirname(__DIR__) . '/libs/DeviceIndex.php';
$de = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];

/** Fragt get_state an einer Anlage mit diesen Werten (Ident => Wert) in der Wetterinstanz. */
function frage(array $argumente, array $werte, int $jetzt, ?array $uebersetzungen = null): array
{
    $variablen = [];
    foreach (array_keys($werte) as $nummer => $ident) {
        $variablen[62000 + $nummer] = ['ident' => $ident, 'wert' => $werte[$ident]];
    }
    $anlage = new FakeBackend($variablen, $uebersetzungen);
    $anlage->jetzt = $jetzt;
    $anlage->instanzen = [53770 => array_keys($variablen)];
    try {
        $index = new DeviceIndex([], $anlage);
        $index->setWeather(53770);
        return $index->getState($argumente) + ['fehlend' => $anlage->missing];
    } catch (Throwable $e) {
        return ['text' => 'FEHLT: ' . $e->getMessage(), 'isError' => true, 'fehlend' => []];
    }
}
$r = frage(['type' => 'weather'], $werte, $jetzt);
$zeilen = explode("\n", $r['text']);
pruefe(!$r['isError'] && $zeilen[0] === 'Weather forecast from 2026-12-28 19:00 to 2026-12-30 16:00, per day and in 3-hour steps for the next 48 hours.', 'Kopfzeile: ' . $zeilen[0]);
pruefe(($zeilen[1] ?? '') === 'Today (2026-12-28) from 19:00: 6.8 to 7.1 °C, rain 0.8 mm (19:00-01:00), wind up to 22 km/h, Leichter Regen.', 'heute ab jetzt: ' . ($zeilen[1] ?? ''));
pruefe(($zeilen[2] ?? '') === 'Steps: 19:00-22:00 6.8 °C, rain 0.5 mm, wind 22 km/h, Leichter Regen; 22:00-01:00 7 to 7.1 °C, rain 0.3 mm, wind 22 km/h, Leichter Regen.', 'die Abschnitte von heute: ' . ($zeilen[2] ?? ''));
pruefe(($zeilen[3] ?? '') === 'Tomorrow (2026-12-29): 6.8 to 8 °C, rain 1.3 mm (01:00-13:00, 16:00-01:00), wind up to 28 km/h, mostly Leichter Regen.', 'morgen als ganzer Tag, Regenzeiten zusammengefasst: ' . ($zeilen[3] ?? ''));
pruefe(str_contains($zeilen[4] ?? '', '; 13:00-16:00 7 °C, no rain, wind 20 km/h, Bedeckt; '), 'ein trockener Abschnitt: ' . ($zeilen[4] ?? ''));
pruefe(($zeilen[5] ?? '') === 'Wednesday (2026-12-30) until 16:00: 8.4 to 10.5 °C, rain 1 mm (01:00-07:00, 13:00-16:00), wind up to 23 km/h, mostly Leichter Regen.', 'der letzte Tag nur bis zum Ende der Vorhersage, mit Wochentag: ' . ($zeilen[5] ?? ''));
pruefe(count($zeilen) === 7, 'sieben Zeilen: ' . count($zeilen));
$r = frage(['type' => 'weather'], $werte, $jetzt, $de);
pruefe($r['fehlend'] === [] && str_contains($r['text'], "\nMorgen (2026-12-29): 6.8 bis 8 °C, Regen 1.3 mm (01:00-13:00, 16:00-01:00), Wind bis 28 km/h, meist Leichter Regen.\n") && str_contains($r['text'], "\nMittwoch (2026-12-30) bis 16:00: "), 'auf Deutsch: ' . $r['text'] . json_encode($r['fehlend']));

// Fünf Tage (angenommen: die Abschnitte wiederholen sich): Abschnitte nur für 48 Stunden, danach eine Zeile je Tag
foreach ($werte as $ident => $wert) {
    if (preg_match('/^(HourlyForecast\w+)_(\d\d)$/', (string)$ident, $m) === 1 && !str_starts_with((string)$ident, 'HourlyForecastBegin')) {
        for ($i = (int)$m[2] + 16; $i < 40; $i += 16) {
            $fuenf[sprintf('%s_%02d', $m[1], $i)] = $wert;
        }
    }
}
$r = frage(['type' => 'weather'], $fuenf, $jetzt);
pruefe(substr_count($r['text'], "\nSteps: ") === 3 && preg_match_all('/^\w+ \(2026-12-2[89]\)|^\w+ \(2026-12-3[01]\)|^\w+ \(2027-01-0[12]\)/m', $r['text']) === 6 && preg_match('/^Friday \(2027-01-01\): .+$/m', $r['text']) === 1, 'fünf Tage: ' . $r['text']);
pruefe(strlen($r['text']) < 3000, 'fünf Tage bleiben kurz: ' . strlen($r['text']) . ' Zeichen');

// Schnee, Wahrscheinlichkeit, trocken und unbekannt (angenommen)
$r = frage(['type' => 'weather'], ['HourlyForecastSnow_3h_01' => 2.5, 'HourlyForecastRainProbability_01' => 80.0, 'HourlyForecastRainProbability_02' => 35.0] + $werte, $jetzt);
pruefe(str_contains($r['text'], "\nToday (2026-12-28) from 19:00: 6.8 to 7.1 °C, rain 0.8 mm (19:00-01:00), snow 2.5 mm (19:00-22:00), rain probability up to 80 %, wind up to 22 km/h"), 'Schnee und Wahrscheinlichkeit: ' . $r['text']);
$trockeneWerte = array_map(static fn (mixed $w, string $k): mixed => str_starts_with($k, 'HourlyForecastRain_3h') ? 0 : $w, $werte, array_keys($werte));
$r = frage(['type' => 'weather'], array_combine(array_keys($werte), $trockeneWerte), $jetzt);
pruefe(str_contains($r['text'], "\nTomorrow (2026-12-29): 6.8 to 8 °C, no rain, wind up to 28 km/h") && !str_contains($r['text'], ' mm'), 'ohne Regen steht es da: ' . $r['text']);
$r = frage(['type' => 'weather'], ['HourlyForecastRain_3h_01' => 0.04, 'HourlyForecastRain_3h_02' => 0] + $werte, $jetzt);
pruefe(str_contains($r['text'], 'from 19:00: 6.8 to 7.1 °C, rain 0.1 mm (19:00-22:00)'), 'sehr wenig Regen steht nicht als 0 mm da: ' . $r['text']);
$r = frage(['type' => 'weather'], $ohne($werte, '/^HourlyForecast(Rain_3h|Snow_3h|Conditions)_/'), $jetzt);
pruefe(!$r['isError'] && !str_contains($r['text'], 'rain') && str_contains($r['text'], "\nTomorrow (2026-12-29): 6.8 to 8 °C, wind up to 28 km/h.\n"), 'unbekannter Regen heißt nicht „kein Regen“: ' . $r['text']);

// Review 28.12.2026, Befund 1: Scheitert der Abruf, bleiben die alten Variablen stehen. Der erste Abschnitt endete um 19:00,
// spätestens da kam der letzte Abruf. Angenommen ist der Ausfall, die Werte sind echt.
$r = frage(['type' => 'weather'], $werte, $jetzt + 32 * 3600);
$zeilen = explode("\n", $r['text']);
pruefe(!$r['isError'] && str_starts_with($zeilen[0], 'Weather forecast from ') && ($zeilen[1] ?? '') === 'This forecast is outdated: the weather instance has received no new data since 2026-12-28 19:00 at the latest.', 'eine alte Vorhersage nennt ihr Alter: ' . $r['text']);
$r = frage(['type' => 'weather'], $werte, $jetzt + 32 * 3600, $de);
pruefe($r['fehlend'] === [] && str_contains($r['text'], "\nDiese Vorhersage ist veraltet: Die Wetterinstanz hat spätestens seit 2026-12-28 19:00 keine neuen Daten bekommen.\n"), 'auf Deutsch: ' . $r['text']);
pruefe(!str_contains(frage(['type' => 'weather'], $werte, $jetzt + 2 * 3600)['text'], 'outdated'), 'zwei Stunden nach dem ersten Abschnitt ist sie noch aktuell (schon vorher richtig)');
pruefe(str_contains(frage(['type' => 'weather'], $werte, $jetzt + 3 * 3600)['text'], 'outdated'), 'nach mehr als drei Stunden nicht mehr');

// Befund 2: Regen den ganzen Tag (angenommen: überall 1 mm) stand als „01:00-01:00“ da
$dauerregen = $werte;
for ($i = 0; $i < 16; $i++) {
    $dauerregen[sprintf('HourlyForecastRain_3h_%02d', $i)] = 1.0;
}
$r = frage(['type' => 'weather'], $dauerregen, $jetzt);
pruefe(str_contains($r['text'], "\nTomorrow (2026-12-29): 6.8 to 8 °C, rain 8 mm (all day), ") && str_contains($r['text'], 'rain 2 mm (19:00-01:00)'), 'Regen den ganzen Tag: ' . $r['text']);
pruefe(str_contains(frage(['type' => 'weather'], $dauerregen, $jetzt, $de)['text'], 'Regen 8 mm (ganztägig)'), 'auf Deutsch „ganztägig“');
// Der Tag der Zeitumstellung hat neun Abschnitte (31.10.2027, 23:00 Sommerzeit bis 01:00 Winterzeit)
$herbst = [];
for ($i = 0; $i < 10; $i++) {
    $herbst[sprintf('HourlyForecastBegin_%02d', $i)] = gmmktime(0, 0, 0, 10, 31, 2027) + $i * 10800;
    $herbst[sprintf('HourlyForecastRain_3h_%02d', $i)] = 1.0;
}
$r = frage(['type' => 'weather'], $herbst, (int)gmmktime(22, 0, 0, 10, 30, 2027));
pruefe(str_contains($r['text'], '(2027-10-31): rain 9 mm (all day).'), 'auch am Tag der Zeitumstellung: ' . $r['text']);

// Befund 4: Alle drei Stunden rücken die Abschnitte um einen Index. Angenommener Zwischenstand: 00 ist neu, 01 noch alt
$zwischen = $werte;
foreach ($werte as $ident => $wert) {
    if (str_ends_with((string)$ident, '_01')) {
        $zwischen[substr((string)$ident, 0, -1) . '0'] = $wert;
    }
}
$zwischen['HourlyForecastRain_3h_00'] = 0.9;
$doppelt = abschnitte($zwischen, $jetzt);
pruefe(count($doppelt) === 15 && ($doppelt[0]['rain'] ?? null) === 0.9, 'ein Abschnitt zählt einmal, der neue gilt: ' . count($doppelt) . ' ' . json_encode($doppelt[0] ?? null));

// Befund 5: Um 00:30 gehört der laufende Abschnitt (22:00 bis 01:00) zum Vortag, dessen Wochentag wie ein kommender klang
$r = frage(['type' => 'weather'], $ohne($werte, '/_0[01]$/'), (int)mktime(0, 30, 0, 12, 29, 2026));
$zeilen = explode("\n", $r['text']);
pruefe(($zeilen[1] ?? '') === 'Now until 01:00: 7 to 7.1 °C, rain 0.3 mm (22:00-01:00), wind up to 22 km/h, Leichter Regen.' && str_starts_with($zeilen[3] ?? '', 'Today (2026-12-29): 6.8 to 8 °C'), 'kurz nach Mitternacht: ' . $r['text']);
$r = frage(['type' => 'weather'], $ohne($werte, '/_0[01]$/'), (int)mktime(0, 30, 0, 12, 29, 2026), $de);
pruefe($r['fehlend'] === [] && str_contains($r['text'], "\nJetzt bis 01:00: "), 'auf Deutsch „Jetzt bis“: ' . $r['text']);

// Absagen
$r = frage(['type' => 'weather'], $werte, $jetzt + 3 * 86400);
pruefe($r['isError'] && $r['text'] === 'The weather instance holds no coming forecast; its last one ended 2026-12-30 16:00.', 'abgelaufen: ' . $r['text']);
$r = frage(['type' => 'weather'], $ohne($werte, '/^HourlyForecast/'), $jetzt);
pruefe($r['isError'] && $r['text'] === 'The weather instance holds no forecast.', 'ohne Vorhersage: ' . $r['text']);
$r = frage(['type' => 'weather', 'room' => 'Garten', 'period' => 'yesterday'], $werte, $jetzt);
pruefe($r['isError'] && $r['text'] === 'type=weather gives the coming weather, all days in one answer; leave out room, period.', 'Filter: ' . $r['text']);
$r = frage(['type' => 'weather', 'hours' => 3], $werte, $jetzt);
pruefe($r['isError'] && $r['text'] === 'Parameter "hours" only works with type=price.', 'hours gehört zum Preis: ' . $r['text']);

/* --- OpenWeatherOneCall: Vorhersage je Tag ---------------------------------------------------------- */

// Mitschnitt eines Anwenders (t/144611 #115). Echt sind alle Werte; angenommen und so benannt sind der Ausfall des Abrufs,
// Zwischenstände und die Tage der Zeitumstellung. Der Zeitpunkt eines Tages ist 12:00 Ortszeit.
$oneCall = fixture('forum_2026-12-29_wetter-onecall.json');
$tage = $oneCall['werte'];
$jetzt = (int)$oneCall['jetzt'];
$alle = abschnitte($tage, $jetzt);
pruefe(count($alle) === 7, 'sieben Tage: ' . count($alle));
pruefe($zeit($alle[0]['start'] ?? null) === '29.12. 00:00' && $zeit($alle[0]['end'] ?? null) === '30.12. 00:00' && $zeit($alle[6]['end'] ?? null) === '05.01. 00:00', 'ein Tag reicht von Mitternacht bis Mitternacht: ' . json_encode($alle[0] ?? $alle));
pruefe(($alle[3]['tempMin'] ?? null) === 1.25 && ($alle[3]['tempMax'] ?? null) === 4.97 && ($alle[3]['rain'] ?? null) === 2.67 && ($alle[3]['snow'] ?? null) === 4.46 && ($alle[3]['probability'] ?? null) === 100.0
    && ($alle[3]['wind'] ?? null) === 35.0 && ($alle[3]['text'] ?? null) === 'Regen und Schnee', 'die Werte vom 01.01.: ' . json_encode($alle[3] ?? $alle));
pruefe($problem($tage, $jetzt) === null, 'am Mitschnitt fehlt nichts: ' . json_encode($problem($tage, $jetzt)));

$r = frage(['type' => 'weather'], $tage, $jetzt);
$zeilen = explode("\n", $r['text']);
pruefe(!$r['isError'] && $zeilen[0] === 'Weather forecast from 2026-12-29 to 2027-01-04, only per day (the whole day, hours already past included), without times of day.', 'Kopfzeile: ' . $zeilen[0]);
pruefe(($zeilen[1] ?? '') === 'Today (2026-12-29): 4.4 to 8.2 °C, rain 0.2 mm, precipitation probability 21 %, wind up to 11 km/h, Leichter Regen.', 'heute: ' . ($zeilen[1] ?? ''));
pruefe(($zeilen[2] ?? '') === 'Tomorrow (2026-12-30): 0.3 to 8.4 °C, no rain, precipitation probability 45 %, wind up to 25 km/h, Bedeckt.', 'morgen: ' . ($zeilen[2] ?? ''));
pruefe(($zeilen[4] ?? '') === 'Friday (2027-01-01): 1.3 to 5 °C, rain 2.7 mm, snow 4.5 mm, precipitation probability 100 %, wind up to 35 km/h, Regen und Schnee.', 'Regen und Schnee: ' . ($zeilen[4] ?? ''));
pruefe(count($zeilen) === 8 && !str_contains($r['text'], 'all day') && !str_contains($r['text'], 'Steps') && !str_contains($r['text'], 'outdated'), 'je Tag eine Zeile, keine Uhrzeiten: ' . $r['text']);
$r = frage(['type' => 'weather'], $tage, $jetzt, $de);
pruefe($r['fehlend'] === [] && str_starts_with($r['text'], 'Wettervorhersage von 2026-12-29 bis 2027-01-04, nur je Tag (der ganze Tag, auch die vergangenen Stunden), ohne Uhrzeiten.') && str_contains($r['text'], "\nMorgen (2026-12-30): 0.3 bis 8.4 °C, kein Regen, Niederschlagswahrscheinlichkeit 45 %, Wind bis 25 km/h, Bedeckt.\n"), 'auf Deutsch: ' . $r['text'] . json_encode($r['fehlend']));

// Abgeschaltete Felder sind unbekannt
$r = frage(['type' => 'weather'], $ohne($tage, '/^DailyForecast(RainProbability|Conditions)_/'), $jetzt);
pruefe(!$r['isError'] && str_contains($r['text'], "\nTomorrow (2026-12-30): 0.3 to 8.4 °C, no rain, wind up to 25 km/h.\n"), 'ohne Wahrscheinlichkeit und Wetterlage: ' . $r['text']);

// Angenommen: Der Abruf scheitert. Nach Mitternacht holt das Wettermodul neu, bis 03:00 gilt der gestrige Stand noch
$r = frage(['type' => 'weather'], $tage, (int)mktime(0, 20, 0, 12, 30, 2026));
pruefe(!$r['isError'] && str_contains($r['text'], "\nToday (2026-12-30): 0.3 to 8.4 °C") && !str_contains($r['text'], '2026-12-29') && !str_contains($r['text'], 'outdated'), 'kurz nach Mitternacht fällt der Vortag weg, ohne Warnung: ' . $r['text']);
$r = frage(['type' => 'weather'], $tage, (int)mktime(8, 0, 0, 12, 31, 2026));
pruefe(!$r['isError'] && str_contains($r['text'], "\nThis forecast is outdated: the weather instance has received no new data since 2026-12-30 00:00 at the latest.\nToday (2026-12-31): "), 'ein alter Stand nennt sein Alter: ' . $r['text']);
$r = frage(['type' => 'weather'], $tage, (int)mktime(8, 0, 0, 1, 6, 2027));
pruefe($r['isError'] && $r['text'] === 'The weather instance holds no coming forecast; its last one ended 2027-01-05 00:00.', 'abgelaufen: ' . $r['text']);

// Angenommener Zwischenstand beim Weiterrücken: 00 ist schon der 30.12., 01 noch der alte 30.12.; dazu ein stehen
// gebliebener Tag am Ende, weil der Abruf weniger Tage lieferte
$zwischen = ['DailyForecastBegin_00' => $tage['DailyForecastBegin_01'], 'DailyForecastRain_00' => 9.0, 'DailyForecastBegin_06' => $tage['DailyForecastBegin_00'] - 86400] + $tage;
$doppelt = abschnitte($zwischen, $jetzt + 86400);
pruefe(array_map(static fn (mixed $a): string => is_array($a) ? $zeit($a['start']) : '-', $doppelt) === ['30.12. 00:00', '31.12. 00:00', '01.01. 00:00', '02.01. 00:00', '03.01. 00:00'] && ($doppelt[0]['rain'] ?? null) === 9.0, 'jeder Tag einmal, der vordere gilt: ' . json_encode($doppelt));
pruefe(!str_contains(frage(['type' => 'weather'], $zwischen, $jetzt + 86400)['text'], 'outdated'), 'ein alter Tag am Ende macht die Vorhersage nicht veraltet');

// Am Tag der Zeitumstellung (28.03.2027, 23 Stunden) bleibt es ein Tag
$umstellung = abschnitte(['DailyForecastBegin_00' => (int)mktime(12, 0, 0, 3, 28, 2027), 'DailyForecastRain_00' => 1.0], (int)mktime(8, 0, 0, 3, 28, 2027));
pruefe($zeit($umstellung[0]['start'] ?? null) === '28.03. 00:00' && $zeit($umstellung[0]['end'] ?? null) === '29.03. 00:00', 'Tag der Zeitumstellung: ' . json_encode($umstellung));

/* --- OpenWeatherOneCall: dazu die Stunden ------------------------------------------------------------ */

// Mitschnitt desselben Anwenders (t/144611 #120) mit sechs Stunden. Der Zeitpunkt ist der Beginn der Stunde: Um 18:54 stand
// 18:00 vorn. Echt sind alle Werte; in den sechs Stunden fällt nichts, Regen, Schnee, Wahrscheinlichkeit, weitere Stunden und
// Ausfälle sind angenommen.
$mitStunden = fixture('forum_2026-12-30_wetter-onecall-stunden.json');
$beides = $mitStunden['werte'];
$jetzt = (int)$mitStunden['jetzt'];
$nurStunden = $ohne($beides, '/^DailyForecast/');
$stunden = abschnitte($nurStunden, $jetzt);
pruefe(count($stunden) === 6 && $zeit($stunden[0]['start'] ?? null) === '30.12. 18:00' && $zeit($stunden[0]['end'] ?? null) === '30.12. 19:00', 'sechs Stunden, der Zeitpunkt ist ihr Beginn: ' . json_encode($stunden[0] ?? $stunden));
pruefe(($stunden[5]['tempMin'] ?? null) === 8.25 && ($stunden[5]['tempMax'] ?? null) === 8.25 && ($stunden[5]['rain'] ?? null) === 0.0 && ($stunden[5]['snow'] ?? null) === 0.0 && ($stunden[5]['text'] ?? null) === 'Bedeckt', 'die Werte einer Stunde: ' . json_encode($stunden[5] ?? $stunden));
pruefe($zeit(abschnitte($nurStunden, $jetzt + 3600)[0]['start'] ?? null) === '30.12. 19:00', 'eine vergangene Stunde fällt weg');
pruefe($problem($nurStunden, $jetzt) === null && $problem($nurStunden, $jetzt + 86400) === 'stale', 'nur Stunden sind auch eine Vorhersage: ' . json_encode($problem($nurStunden, $jetzt)));
pruefe($zeit(WeatherForecast::end($beides)) === '06.01. 00:00', 'das Ende ist das des letzten Tages: ' . $zeit(WeatherForecast::end($beides)));

$r = frage(['type' => 'weather'], $beides, $jetzt);
$zeilen = explode("\n", $r['text']);
pruefe(!$r['isError'] && $zeilen[0] === 'Weather forecast from 2026-12-30 to 2027-01-05, per day (the whole day, hours already past included) and in 3-hour steps until 2026-12-31 00:00.', 'Kopfzeile: ' . $zeilen[0]);
pruefe(($zeilen[1] ?? '') === 'Today (2026-12-30): 1 to 8.3 °C, no rain, precipitation probability 0 %, wind up to 25 km/h, Bedeckt.', 'heute aus der Tagesvorhersage: ' . ($zeilen[1] ?? ''));
pruefe(($zeilen[2] ?? '') === 'Steps: 18:00-21:00 4.8 to 4.9 °C, no rain, wind up to 9 km/h, Bedeckt; 21:00-00:00 5.4 to 8.3 °C, no rain, wind up to 26 km/h, Bedeckt.', 'die Stunden zu Abschnitten zusammengefasst: ' . ($zeilen[2] ?? ''));
pruefe(count($zeilen) === 9 && str_starts_with($zeilen[3] ?? '', 'Tomorrow (2026-12-31): 3.3 to 10 °C, rain 5.9 mm, snow 2 mm, ') && substr_count($r['text'], 'Steps: ') === 1 && !str_contains($r['text'], 'outdated'), 'die übrigen Tage ohne Abschnitte: ' . $r['text']);
$r = frage(['type' => 'weather'], $beides, $jetzt, $de);
pruefe($r['fehlend'] === [] && str_starts_with($r['text'], 'Wettervorhersage von 2026-12-30 bis 2027-01-05, je Tag (der ganze Tag, auch die vergangenen Stunden) und bis 2026-12-31 00:00 in 3-Stunden-Schritten.') && str_contains($r['text'], "\nAbschnitte: 18:00-21:00 4.8 bis 4.9 °C, kein Regen, Wind bis 9 km/h, Bedeckt; "), 'auf Deutsch: ' . $r['text'] . json_encode($r['fehlend']));

// Angenommen: Regen ab 19:00, Schnee um 22:00. „Regnet es heute Abend noch?“ braucht die Stunde
$nass = ['HourlyForecastRain_1h_01' => 0.4, 'HourlyForecastRain_1h_02' => 0.6, 'HourlyForecastRain_1h_03' => 1.0, 'HourlyForecastRain_1h_04' => 1.0, 'HourlyForecastRain_1h_05' => 1.0,
    'HourlyForecastSnow_1h_04' => 0.3, 'HourlyForecastRainProbability_03' => 80] + $beides;
$r = frage(['type' => 'weather'], $nass, $jetzt);
pruefe(str_contains($r['text'], "\nSteps: 18:00-21:00 4.8 to 4.9 °C, rain 1 mm (19:00-21:00), wind up to 9 km/h, Bedeckt; 21:00-00:00 5.4 to 8.3 °C, rain 3 mm, snow 0.3 mm (22:00-23:00), precipitation probability 80 %, wind up to 26 km/h, Bedeckt.\n"), 'Regen und Schnee mit der Stunde, ohne Zeiten beim ganzen Abschnitt: ' . $r['text']);

// Nur Stunden (die Tage sind abgeschaltet): die Tageszeile entsteht aus ihnen und nennt „ab“
$r = frage(['type' => 'weather'], $ohne($nass, '/^DailyForecast/'), $jetzt);
$zeilen = explode("\n", $r['text']);
pruefe($zeilen[0] === 'Weather forecast from 2026-12-30 18:00 to 2026-12-31 00:00, per day and in 3-hour steps for the next 48 hours.', 'nur Stunden, Kopfzeile: ' . $zeilen[0]);
pruefe(($zeilen[1] ?? '') === 'Today (2026-12-30) from 18:00: 4.8 to 8.3 °C, rain 4 mm (19:00-00:00), snow 0.3 mm (22:00-23:00), precipitation probability 80 %, wind up to 26 km/h, Bedeckt.' && count($zeilen) === 3, 'nur Stunden, die letzte zählt noch zu heute: ' . $r['text']);

// 48 Stunden (angenommen: die sechs wiederholen sich)
$voll = $beides;
foreach ($beides as $ident => $wert) {
    if (preg_match('/^(HourlyForecast\w+)_(\d\d)$/', $ident, $m) === 1) {
        for ($i = (int)$m[2] + 6; $i < 48; $i += 6) {
            $voll[sprintf('%s_%02d', $m[1], $i)] = $m[1] === 'HourlyForecastBegin' ? $beides['HourlyForecastBegin_00'] + $i * 3600 : $wert;
        }
    }
}
$r = frage(['type' => 'weather'], $voll, $jetzt);
pruefe(count(abschnitte($voll, $jetzt)) === 55 && substr_count($r['text'], "\nSteps: ") === 3 && substr_count($r['text'], '; ') === 13 && str_contains(explode("\n", $r['text'])[0], 'until 2027-01-01 18:00.'), '48 Stunden: ' . $r['text']);
pruefe(strlen($r['text']) < 3000, '48 Stunden bleiben kurz: ' . strlen($r['text']) . ' Zeichen');
// Um 19:10 beginnt der erste Abschnitt mit der laufenden Stunde
pruefe(str_contains(frage(['type' => 'weather'], $beides, (int)mktime(19, 10, 0, 12, 30, 2026))['text'], "\nSteps: 19:00-21:00 4.9 °C, "), 'der erste Abschnitt beginnt mit der laufenden Stunde');
// Reicht die Tagesvorhersage kürzer als die Stunden, kommt der Tag aus den Stunden
$r = frage(['type' => 'weather'], $ohne($voll, '/^DailyForecast\w+_0[1-6]$/'), $jetzt);
pruefe(str_starts_with($r['text'], 'Weather forecast from 2026-12-30 to 2027-01-01, ') && str_contains($r['text'], "\nTomorrow (2026-12-31): 4.8 to 8.3 °C, no rain, ") && str_contains($r['text'], "\nFriday (2027-01-01) until 18:00: "), 'nur ein Tag und 48 Stunden: ' . $r['text']);

// Zwischenstand beim Weiterrücken und stehen gebliebene Stunde am Ende: jede Stunde einmal, die vordere gilt
$zwischen = ['HourlyForecastBegin_00' => $beides['HourlyForecastBegin_01'], 'HourlyForecastRain_1h_00' => 9.0, 'HourlyForecastBegin_05' => $beides['HourlyForecastBegin_00'] - 3600] + $nurStunden;
$doppelt = abschnitte($zwischen, $jetzt);
pruefe(array_map(static fn (mixed $a): string => is_array($a) ? $zeit($a['start']) : '-', $doppelt) === ['30.12. 19:00', '30.12. 20:00', '30.12. 21:00', '30.12. 22:00'] && ($doppelt[0]['rain'] ?? null) === 9.0, 'jede Stunde einmal: ' . json_encode($doppelt));

// Das Wettermodul ruft Tage und Stunden getrennt ab (API 4.0, eigene Intervalle), eines kann allein ausfallen
$r = frage(['type' => 'weather'], $voll, (int)mktime(23, 30, 0, 12, 30, 2026));
pruefe(str_contains($r['text'], "\nThe steps are outdated: the weather instance has received no new hourly forecast since 2026-12-30 19:00 at the latest.\nToday ") && !str_contains($r['text'], 'This forecast is outdated'), 'nur die Stunden sind alt: ' . $r['text']);
$r = frage(['type' => 'weather'], $voll, (int)mktime(23, 30, 0, 12, 30, 2026), $de);
pruefe($r['fehlend'] === [] && str_contains($r['text'], "\nDie Abschnitte sind veraltet: Die Wetterinstanz hat spätestens seit 2026-12-30 19:00 keine neue Stundenvorhersage bekommen.\n"), 'auf Deutsch: ' . $r['text']);
$r = frage(['type' => 'weather'], $beides, (int)mktime(8, 0, 0, 12, 31, 2026));
pruefe(str_contains($r['text'], "\nThis forecast is outdated: the weather instance has received no new data since 2026-12-31 00:00 at the latest.\nToday (2026-12-31): ") && !str_contains($r['text'], 'Steps') && str_contains($r['text'], 'only per day'), 'beides alt, die Stunden sind vorbei: ' . $r['text']);
$frisch = $voll;
for ($i = 0; $i < 48; $i++) {
    $frisch[sprintf('HourlyForecastBegin_%02d', $i)] = (int)mktime(8, 0, 0, 12, 31, 2026) + $i * 3600;
}
$r = frage(['type' => 'weather'], $frisch, (int)mktime(8, 20, 0, 12, 31, 2026));
pruefe(str_contains($r['text'], "\nThe lines per day are outdated: the weather instance has received no new daily forecast since 2026-12-31 00:00 at the latest.\n") && !str_contains($r['text'], 'steps are outdated'), 'nur die Tage sind alt: ' . $r['text']);
pruefe(frage(['type' => 'weather'], $frisch, (int)mktime(8, 20, 0, 12, 31, 2026), $de)['fehlend'] === [], 'auf Deutsch ohne fehlenden Text');

// Review 30.12.2026, Befund 2: Ist kein gespeicherter Tag mehr übrig, kommen die Tageszeilen aus den frischen Stunden und sind
// nicht veraltet (angenommen: eine Anzahl von einem Tag, dessen Abruf ausfiel). Der Selbsttest meldet die Tage weiter
$ohneTage = $ohne($frisch, '/^DailyForecast\w+_0[1-6]$/');
$r = frage(['type' => 'weather'], $ohneTage, (int)mktime(8, 20, 0, 12, 31, 2026));
pruefe(!$r['isError'] && str_contains($r['text'], "\nToday (2026-12-31) from 08:00: ") && !str_contains($r['text'], 'outdated'), 'Tageszeilen aus frischen Stunden heißen nicht veraltet: ' . $r['text']);
pruefe((WeatherForecast::outdated($ohneTage, (int)mktime(8, 20, 0, 12, 31, 2026))['part'] ?? null) === 'days', 'für den Selbsttest bleiben die Tage veraltet (schon vorher richtig)');

// Zeitumstellung am 31.10.2027: die Stunde 02:00 gibt es zweimal
$herbst = [];
for ($i = 0; $i < 5; $i++) {
    $herbst[sprintf('HourlyForecastBegin_%02d', $i)] = (int)gmmktime(22, 0, 0, 10, 30, 2027) + $i * 3600;
    $herbst[sprintf('HourlyForecastRain_1h_%02d', $i)] = 1.0;
}
$r = frage(['type' => 'weather'], $herbst, (int)gmmktime(22, 5, 0, 10, 30, 2027));
pruefe(count(abschnitte($herbst, (int)gmmktime(22, 5, 0, 10, 30, 2027))) === 5 && str_contains($r['text'], "\nSteps: 00:00-03:00 rain 4 mm; 03:00-04:00 rain 1 mm."), 'doppelte Stunde der Zeitumstellung: ' . $r['text']);

ende('Wettervorhersage');
