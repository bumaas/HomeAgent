<?php

declare(strict_types=1);

/*
 * Wettervorhersage (Backlog B21, Wunsch mb-stern t/144611 #108, 28.12.2026), Teil 1: der Leser. WeatherForecast::slots()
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

ende('Wettervorhersage');
