<?php

declare(strict_types=1);

/*
 * Hausgerät, dessen Zustand ein Betriebsstatus ist (B121, 12.12.2026): Kochfeld und Backofen am nuc haben keine Steckdose,
 * ihr Betriebsstatus (Text mit Einträgen, Home Connect) steht als Schaltzustand in der Zeile. Die Zeitleiste zeigte
 * „BSH.Common.EnumType.OperationState.Run“, und bei „Was ist an?“ fehlte auch ein laufendes Kochfeld. Ein Text als
 * Zustand eines Hausgeräts gilt deshalb wie der Betriebsstatus (B117).
 *
 * Mitschnitt nuc_2026-12-12_betriebsstatus.json (nur gelesen): ECHT sind Werte, Texte, Einträge, Rohwerte und Zeilen.
 * Beim Mitschnitt stand das Kochfeld auf „Inaktiv“. Für „Läuft“ steht die Uhr auf dem 11.12.2026 19:16:40, als laut
 * Archiv „Run“ galt; der Text dazu ist der echte Eintrag. ANGENOMMEN ist, was als solches markiert ist.
 */

require __DIR__ . '/pruefen.php';
require_once dirname(__DIR__) . '/libs/DeviceIndex.php';
require_once __DIR__ . '/FakeBackend.php';

$mitschnitt = fixture('nuc_2026-12-12_betriebsstatus.json');
date_default_timezone_set($mitschnitt['zeitzone']);
$werte = $mitschnitt['variablen'];
$liste = $mitschnitt['geraete'];
$de = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];

const KOCHFELD = 49681;
const BACKOFEN = 17057;
const LAEUFT_UM = 1797013000;

/** @var FakeBackend $anlage */
$anlage = null;

function rufe(string $werkzeug, array $argumente, array $werte, ?array $zeilen = null, ?array $uebersetzungen = null, ?int $jetzt = null): array
{
    global $anlage, $liste, $mitschnitt;
    $anlage = new FakeBackend($werte, $uebersetzungen);
    $anlage->jetzt = $jetzt ?? $mitschnitt['jetzt'];
    try {
        $index = new DeviceIndex($zeilen ?? $liste, $anlage);
        return match ($werkzeug) {
            'get'    => $index->getState($argumente),
            'set'    => $index->setState($argumente),
            'karten' => $index->cards($argumente, false),
            'chart'  => $index->chart($argumente),
        };
    } catch (Throwable $e) {
        return ['text' => 'FEHLT: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', 'isError' => true];
    }
}

$hat = static fn (array $r, string $zeile): bool => in_array($zeile, explode("\n", (string)$r['text']), true);
$mitStatus = static function (array $werte, int $variable, string $roh): array {
    foreach ($werte[$variable]['optionen'] as [$wert, $text]) {
        if (str_ends_with($wert, '.' . $roh)) {
            $werte[$variable]['wert'] = $wert;
            $werte[$variable]['formatiert'] = $text;
        }
    }
    return $werte;
};
$laeuft = $mitStatus($werte, KOCHFELD, 'Run');

/* --- Zeile ----------------------------------------------------------------------------------------- */
$r = rufe('get', ['room' => 'Küche'], $werte, null, $de);
pruefe($hat($r, 'Küche | Kochfeld | appliance | Inaktiv') && $hat($r, 'Küche | Backofen | appliance | Inaktiv (innen 21 °C)'), 'die Zeilen bleiben (schon vorher richtig): ' . $r['text']);
$r = rufe('get', ['name' => 'Kochfeld'], $laeuft, null, $de, LAEUFT_UM);
pruefe($hat($r, 'Küche | Kochfeld | appliance | Läuft'), 'laufend (schon vorher richtig): ' . $r['text']);

/* --- „Was ist an?“ --------------------------------------------------------------------------------- */
$r = rufe('get', ['room' => 'Küche', 'active_only' => true], $laeuft, null, null, LAEUFT_UM);
pruefe($r['text'] === "1 of 2 checked devices active (room=Küche).\nKüche | Kochfeld | appliance | Läuft", 'das laufende Kochfeld ist aktiv, der inaktive Backofen geprüft: ' . $r['text']);
$r = rufe('get', ['room' => 'Küche', 'active_only' => true], $werte);
pruefe($r['text'] === '0 of 2 checked devices active (room=Küche).', 'beide inaktiv: geprüft und nicht aktiv: ' . $r['text']);
// Alle Einträge des Kochfelds: dieselbe Einteilung wie beim Betriebsstatus neben einer Steckdose
$aktiv = [];
foreach ($werte[KOCHFELD]['optionen'] as [$wert, $text]) {
    $probe = $mitStatus($werte, KOCHFELD, substr((string)strrchr($wert, '.'), 1));
    if (str_starts_with(rufe('get', ['name' => 'Kochfeld', 'active_only' => true], $probe)['text'], '1 of 1 ')) {
        $aktiv[] = $text;
    }
}
pruefe($aktiv === ['Läuft', 'Pause', 'Abbrechen', 'Verzögerter Start', 'Aktion erforderlich'], 'aktiv sind genau diese Einträge: ' . json_encode($aktiv, JSON_UNESCAPED_UNICODE));
// ANGENOMMEN: ein Text, den das Modul nicht kennt. Er zählt weiter nicht, geraten wird nichts.
$fremd = $werte;
$fremd[KOCHFELD] = ['wert' => 'Kindersicherung', 'formatiert' => 'Kindersicherung'] + $fremd[KOCHFELD];
$r = rufe('get', ['room' => 'Küche', 'active_only' => true], $fremd);
pruefe(str_starts_with($r['text'], '0 of 1 checked devices active') && $hat($r, '1 device(s) without on/off were not counted (appliance).'), 'unbekannter Text: nicht gezählt, und die Antwort sagt es: ' . $r['text']);

/* --- Zeitleiste ------------------------------------------------------------------------------------ */
$r = rufe('get', ['name' => 'Kochfeld', 'from' => '2026-12-11'], $werte, null, $de);
pruefe(str_contains($r['text'], 'Inaktiv 22 h 24 min') && str_contains($r['text'], 'Läuft 1 h 35 min') && str_contains($r['text'], 'Bereit 2 min'), 'Zeitleiste mit den Texten der Einträge: ' . mb_substr($r['text'], 0, 400));
pruefe(!$r['isError'] && !str_contains($r['text'], 'BSH.'), 'kein Rohwert in der Zeitleiste: ' . mb_substr($r['text'], 0, 400));
$r = rufe('chart', ['name' => 'Kochfeld', 'from' => '2026-12-11'], $werte, null, $de);
$json = (string)json_encode($r['structuredContent'] ?? null, JSON_UNESCAPED_UNICODE);
pruefe(!($r['isError'] ?? true) && str_contains($json, 'Läuft') && !str_contains($json . $r['text'], 'BSH.'), 'das Band im Diagramm ebenso: ' . mb_substr($r['text'] . ' ' . $json, 0, 400));
// Echter Fall: Der Betriebsstatus des Backofens ist nicht archiviert
$r = rufe('get', ['name' => 'Backofen', 'from' => '2026-12-11'], $werte);
pruefe(str_contains($r['text'], '#' . BACKOFEN), 'ohne Archiv nennt die Antwort die Variable (schon vorher richtig): ' . mb_substr($r['text'], 0, 400));

/* --- Karte ----------------------------------------------------------------------------------------- */
$k = rufe('karten', ['name' => 'Kochfeld'], $laeuft, null, null, LAEUFT_UM)['structuredContent']['cards'][0] ?? [];
pruefe(($k['active'] ?? null) === true && ($k['controls'] ?? null) === [] && ($k['text'] ?? '') === 'Läuft', 'Karte laufend: aktiv, ohne Schalter: ' . json_encode($k, JSON_UNESCAPED_UNICODE));
$k = rufe('karten', ['name' => 'Kochfeld'], $werte)['structuredContent']['cards'][0] ?? [];
pruefe(($k['active'] ?? null) === false && ($k['controls'] ?? null) === [], 'Karte inaktiv: nicht aktiv, ohne Schalter: ' . json_encode($k, JSON_UNESCAPED_UNICODE));

/* --- ANGENOMMEN: Zeile ohne „Nur abfragen“, mit Restlaufzeit, mit beiden Feldern -------------------- */
// Schalten lässt sich der Text nicht, auch ohne den Haken: wie „Nur abfragen“ (Code-Review 21.12.2026, Befund 2). Vorher
// bekam die Karte einen Schalter, der nie wirkte, und „Küche aus“ meldete beide Geräte als gescheitert.
$offen = array_map(static fn (array $g): array => ['ReadOnly' => false] + $g, $liste);
$r = rufe('set', ['room' => 'Küche', 'command' => 'off'], $laeuft, $offen, null, LAEUFT_UM);
pruefe($anlage->requests === [] && $r['text'] === 'Nothing was changed: the devices matching room=Küche can only be read.', '„Küche aus“ mit Kochfeld und Backofen allein: nur abfragen: ' . $r['text']);
$r = rufe('set', ['name' => 'Kochfeld', 'command' => 'off'], $laeuft, $offen, null, LAEUFT_UM);
pruefe($anlage->requests === [] && $r['text'] === 'Nothing was changed: the devices matching name=Kochfeld can only be read.', 'mit Namen ebenso: ' . $r['text']);
$k = rufe('karten', ['name' => 'Kochfeld'], $laeuft, $offen, null, LAEUFT_UM)['structuredContent']['cards'][0] ?? [];
pruefe(($k['active'] ?? null) === true && ($k['controls'] ?? null) === [], 'die Karte hat keinen Schalter: ' . json_encode($k, JSON_UNESCAPED_UNICODE));
// Daneben ein Licht, das sich schalten lässt: „Küche aus“ schaltet nur dieses und nennt keinen Fehlschlag
$mitLicht = $laeuft;
$mitLicht[69991] = ['wert' => true, 'formatiert' => 'An', 'aktion' => true];
$r = rufe('set', ['room' => 'Küche', 'command' => 'off'], $mitLicht, [...$offen, ['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 69991]], null, LAEUFT_UM);
pruefe($anlage->requests === [[69991, false]] && !$r['isError'] && str_starts_with($r['text'], '1 of 1 devices are now off (room=Küche).') && !str_contains($r['text'], 'Kochfeld') && !str_contains($r['text'], 'Backofen'), '„Küche aus“ schaltet nur das Licht: ' . $r['text']);
$rest = $laeuft;
$rest[69990] = ['wert' => 1200, 'formatiert' => '0:20:00', 'aktion' => false, 'einheit' => 'Sekunden'];
$mitRest = [['RemainingVariableID' => 69990] + $liste[1]];
pruefe($hat(rufe('get', ['name' => 'Kochfeld'], $rest, $mitRest), 'Küche | Kochfeld | appliance | Läuft, 0:20:00 left'), 'die Restlaufzeit steht bei laufendem Programm dahinter: ' . rufe('get', ['name' => 'Kochfeld'], $rest, $mitRest)['text']);
// Derselbe Betriebsstatus in beiden Feldern (der Dialog verlangt Schaltzustand oder Leistung)
$beide = [['OperationVariableID' => KOCHFELD] + $liste[1]];
$r = rufe('get', ['name' => 'Kochfeld', 'active_only' => true], $laeuft, $beide, null, LAEUFT_UM);
pruefe($r['text'] === "1 of 1 checked devices active (name=Kochfeld).\nKüche | Kochfeld | appliance | Läuft", 'in beiden Feldern eingetragen: einmal „Läuft“, aktiv: ' . $r['text']);

/* --- ANGENOMMEN: Text im Schaltzustand, daneben ein Betriebsstatus aus einer anderen Variable --------- */
// Der Text ist dann der Zustand des Geräts, wie bis build 324: „Off“ mit einem alten „Run“ daneben meldete „Läuft“ und
// zählte bei „Was ist an?“ (Code-Review 21.12.2026, Befund 1).
$zwei = $laeuft;
$zwei[69992] = ['wert' => 'Off', 'formatiert' => 'Off', 'aktion' => false];
$zweiZeilen = [['StateVariableID' => 69992, 'OperationVariableID' => KOCHFELD] + $liste[1]];
$r = rufe('get', ['name' => 'Kochfeld'], $zwei, $zweiZeilen, null, LAEUFT_UM);
pruefe($hat($r, 'Küche | Kochfeld | appliance | Off'), 'der eigene Zustand bleibt stehen: ' . $r['text']);
$r = rufe('get', ['name' => 'Kochfeld', 'active_only' => true], $zwei, $zweiZeilen, null, LAEUFT_UM);
pruefe(!str_contains($r['text'], 'checked devices active') && !str_contains($r['text'], 'Läuft'), 'ein alter Betriebsstatus macht es nicht aktiv: ' . $r['text']);
$k = rufe('karten', ['name' => 'Kochfeld'], $zwei, [['ReadOnly' => false] + $zweiZeilen[0]], null, LAEUFT_UM)['structuredContent']['cards'][0] ?? [];
pruefe(array_key_exists('active', $k) && $k['active'] === null && $k['text'] === 'Off' && $k['controls'] === [], 'die Karte ebenso, ohne Schalter: ' . json_encode($k, JSON_UNESCAPED_UNICODE));

ende('Betriebsstatus als Zustand');
