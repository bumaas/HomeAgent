<?php

declare(strict_types=1);

/*
 * Lamellen am Rollladen (B122, Wunsch mb-stern t/144611 #104, 27.12.2026): eine wahlweise zweite Variable am blind
 * (SlatsVariableID, Rolle slats), Feld slats in set_state allein oder mit percent, open und close, Zustandstext und
 * Karte. Nur Prozent, einen Wert für „waagerecht“ kennt das Modul nicht (Burkhard 27.12.2026). Position und Lamelle
 * gehen nacheinander in EINEM Skript hinaus: Eine Fahrt dreht die Lamelle mit, sie muss deshalb danach kommen.
 *
 * Was in forum_2026-12-27_lamellen.json echt und was angenommen ist, steht in der Datei.
 */

require __DIR__ . '/pruefen.php';
require_once dirname(__DIR__) . '/libs/DeviceIndex.php';
require_once dirname(__DIR__) . '/libs/SymconDeviceBackend.php';
require_once __DIR__ . '/FakeBackend.php';

$mitschnitt = fixture('forum_2026-12-27_lamellen.json');
$werte = $mitschnitt['variablen'];
$zeile = $mitschnitt['geraete'][0];
$de = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];

const POSITION = 61001;
const LAMELLE = 61002;

/** @var FakeBackend $anlage */
$anlage = null;

function rufe(string $werkzeug, array $argumente, array $werte, array $liste, ?array $uebersetzungen = null): array
{
    global $anlage;
    $anlage = new FakeBackend($werte, $uebersetzungen);
    try {
        $index = new DeviceIndex($liste, $anlage);
        return match ($werkzeug) {
            'get'    => $index->getState($argumente),
            'set'    => $index->setState($argumente),
            'karten' => $index->cards($argumente, false),
            'lesen'  => $index->cards($argumente, true),
            'karte'  => $index->controlDevice($argumente),
        };
    } catch (Throwable $e) {
        return ['text' => 'FEHLT: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', 'isError' => true];
    }
}

$ende = static fn (array $r): string => (string)array_last(explode(' | ', explode("\n", $r['text'])[1] ?? ''));
$kopf = static fn (array $r): string => explode("\n", $r['text'])[0];
$mit = static fn (int $id, array $neu): array => [$id => $neu + $werte[$id]] + $werte;
$name = ['name' => 'Rollo Büro West'];

/* --- Abfragen ------------------------------------------------------------------------------- */

// Innen 100, außen 0: Rohwert 65 sind 35 % (100 % ist „außen“ wie bei einer eigenen Zeile mit Rotation)
$r = rufe('get', $name, $werte, [$zeile]);
pruefe($ende($r) === 'closed, slats 35 %', 'die Zeile nennt Position und Lamellen: ' . $r['text']);
$r = rufe('get', $name, $werte, [$zeile], $de);
pruefe($ende($r) === 'geschlossen, Lamellen 35 %', 'auf Deutsch: ' . $r['text']);
$r = rufe('get', $name, $werte, [['SlatsInvert' => true] + $zeile]);
pruefe($ende($r) === 'closed, slats 65 %', 'der eigene Haken dreht nur die Lamellen: ' . $r['text']);
$r = rufe('get', $name, $werte, [['Invert' => true] + $zeile]);
pruefe($ende($r) === 'open, slats 35 %', '„Richtung umkehren“ dreht nur die Position: ' . $r['text']);
// Eine Variable ohne Darstellung „Rollladen“ (Profil oder Schieberegler 0 bis 100): größter Wert ist 100 %, wie angezeigt
$r = rufe('get', $name, $mit(LAMELLE, ['bereich' => ['min' => 0, 'max' => 100]]), [$zeile]);
pruefe($ende($r) === 'closed, slats 65 %', 'schlichter Bereich: die angezeigte Prozentzahl: ' . $r['text']);
$r = rufe('get', $name, $mit(LAMELLE, ['bereich' => null]), [$zeile]);
pruefe($ende($r) === 'closed, slats 65 % rechts', 'ohne Bereich bleibt der Text der Anlage: ' . $r['text']);
$r = rufe('get', $name, $werte, [array_diff_key($zeile, ['SlatsVariableID' => 0])]);
pruefe($ende($r) === 'closed', 'ohne Lamellen bleibt die Zeile, wie sie war (schon vorher richtig): ' . $r['text']);
$r = rufe('get', $name, $werte, [['Type' => 'window'] + $zeile]);
pruefe(!str_contains($r['text'], 'slats'), 'ein Fenster hat keine Lamellen: ' . $r['text']);

/* --- Lamellen allein stellen ------------------------------------------------------------------ */

$r = rufe('set', $name + ['slats' => 50], $werte, [$zeile]);
pruefe($anlage->requests === [[LAMELLE, 50]], 'nur die Lamelle bekommt einen Befehl: ' . json_encode($anlage->requests));
pruefe($kopf($r) === '1 of 1 devices set to slats 50 % (name=Rollo Büro West).' && $ende($r) === 'closed, slats 50 %' && !$r['isError'], 'bestätigt: ' . $r['text']);
$r = rufe('set', $name + ['slats' => 20], $werte, [$zeile], $de);
pruefe($anlage->requests === [[LAMELLE, 80]] && $ende($r) === 'geschlossen, Lamellen 20 %', '20 % sind Rohwert 80, dieselbe Zahl kommt zurück: ' . $r['text']);
$r = rufe('set', $name + ['slats' => 20], $werte, [['SlatsInvert' => true] + $zeile]);
pruefe($anlage->requests === [[LAMELLE, 20]], 'mit Haken Rohwert 20: ' . json_encode($anlage->requests));
$r = rufe('set', $name + ['slats' => 50], $mit(LAMELLE, ['verhalten' => 'stumm']), [$zeile]);
pruefe($kopf($r) === '0 of 1 devices set to slats 50 %, 1 not confirmed yet (name=Rollo Büro West).' && $ende($r) === 'closed, slats to 50 % sent, not confirmed yet (currently 35 %)', 'ohne Bestätigung sagt die Zeile es: ' . $r['text']);
$r = rufe('set', $name + ['slats' => 50], $mit(LAMELLE, ['verhalten' => 'fehler', 'fehlertext' => 'Kanal gestört']), [$zeile]);
pruefe($r['isError'] && $ende($r) === 'closed, slats failed: Kanal gestört', 'ein Fehlschlag steht in der Zeile: ' . $r['text']);
$r = rufe('set', $name + ['slats' => 50], $mit(LAMELLE, ['aktion' => false]), [$zeile]);
pruefe($r['isError'] && $anlage->requests === [] && $ende($r) === 'has no adjustable slats', 'ohne Aktion geht nichts hinaus: ' . $r['text']);
$r = rufe('set', $name + ['slats' => 50], $mit(LAMELLE, ['bereich' => null]), [$zeile]);
pruefe($r['isError'] && $anlage->requests === [], 'ohne Bereich wird nicht geraten: ' . $r['text']);

/* --- Position und Lamellen in einem Aufruf ---------------------------------------------------- */

// Wie das Modul von mb-stern: Position sofort auf dem Ziel, Lamelle dreht mit, der Lamellenbefehl folgt nach der Fahrt
$offen = [POSITION => ['wert' => 0, 'formatiert' => 'Offen', 'verhalten' => 'reaktion', 'reaktion' => ['100' => [[0, POSITION, 100], [0, LAMELLE, 100]], '70' => [[0, POSITION, 70], [0, LAMELLE, 100]]]] + $werte[POSITION],
    LAMELLE => ['wert' => 0, 'verhalten' => 'traege', 'verzoegerungMs' => 40500] + $werte[LAMELLE]];
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $offen, [$zeile]);
pruefe($anlage->requests === [[POSITION, 100], [LAMELLE, 50]], 'erst die Position, dann die Lamelle: ' . json_encode($anlage->requests));
pruefe($anlage->orders === [[[POSITION, 100], [LAMELLE, 50]]], 'beide in einem Auftrag, sonst überholt die Lamelle die Fahrt: ' . json_encode($anlage->orders));
pruefe($kopf($r) === '0 of 1 devices are now closed, slats 50 %, 1 not confirmed yet (name=Rollo Büro West).' && $ende($r) === 'closed, slats to 50 % sent, not confirmed yet (currently 0 %)' && !$r['isError'], 'die Lamelle folgt nach der Fahrt: ' . $r['text']);
$anlage->sleep(45000);
pruefe($anlage->value(LAMELLE) === 50 && $anlage->value(POSITION) === 100, 'nach der Fahrt steht beides am Ziel');
$r = rufe('set', $name + ['percent' => 30, 'slats' => 50], $offen, [$zeile]);
pruefe($anlage->requests === [[POSITION, 70], [LAMELLE, 50]] && str_starts_with($kopf($r), '0 of 1 devices set to 30 %, slats 50 %, 1 not confirmed yet'), 'mit percent: ' . $r['text']);
$r = rufe('set', $name + ['command' => 'close', 'percent' => 30, 'slats' => 50], $offen, [$zeile]);
pruefe($anlage->requests === [[POSITION, 70], [LAMELLE, 50]], 'close mit percent bleibt der Öffnungsgrad: ' . $r['text']);
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $werte, [$zeile]);
pruefe($kopf($r) === '1 of 1 devices are now closed, slats 50 % (name=Rollo Büro West).' && $ende($r) === 'closed, slats 50 %', 'beides bestätigt: ' . $r['text']);
// Ein Rollladen, der seine Fahrt meldet: Die Zeile nennt beide Ziele, gewartet wird nicht bis zum Ende
$fahrend = [POSITION => ['wert' => 0, 'verhalten' => 'fahrend', 'schritt' => 5, 'schrittMs' => 500] + $werte[POSITION], LAMELLE => ['wert' => 0, 'verhalten' => 'stumm'] + $werte[LAMELLE]];
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $fahrend, [$zeile]);
pruefe(str_starts_with($ende($r), 'moving to closed, not there yet') && str_ends_with($ende($r), ', slats to 50 % sent, not confirmed yet (currently 100 %)') && $anlage->slept < 2000, 'unterwegs: ' . $r['text'] . ' / ' . $anlage->slept);
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $mit(POSITION, ['verhalten' => 'fehler', 'fehlertext' => 'Motor blockiert']), [$zeile]);
pruefe($r['isError'] && $anlage->requests === [[POSITION, 100]] && $ende($r) === 'closed, slats failed: Motor blockiert', 'stand er schon am Ziel, sagt die Zeile, dass die Lamelle nicht hinausging: ' . $r['text']);
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $mit(POSITION, ['wert' => 0, 'verhalten' => 'fehler', 'fehlertext' => 'Motor blockiert']), [$zeile]);
pruefe($r['isError'] && $anlage->requests === [[POSITION, 100]] && $ende($r) === 'failed: Motor blockiert', 'scheitert die Fahrt, bleibt die Lamelle, wie sie ist: ' . $r['text']);
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $mit(LAMELLE, ['aktion' => false]), [$zeile]);
pruefe($r['isError'] && $anlage->requests === [], 'lässt sich die Lamelle nicht stellen, fährt auch nichts: ' . $r['text']);

/* --- Review zu build 329 (28.12.2026): Fahrt, Rundung, Rollläden ohne Lamellen ------------------- */

// Angenommen in diesem Abschnitt: der Fahrstatus 61004, die gerundete Rückmeldung 49,8 und der Zeitablauf; kein
// Mitschnitt enthält einen Aktor mit Lamellen in Fahrt. Echt sind Darstellung und Richtung beider Variablen.
const FAHRSTATUS = 61004;
$mitStatus = ['MovingVariableID' => FAHRSTATUS] + $zeile;
$faehrt = [FAHRSTATUS => ['wert' => true, 'aktion' => false]] + $mit(LAMELLE, ['verhalten' => 'stumm']);
// Befund 1: Die Lamelle steht zufällig schon auf 35 %, der Rollladen fährt aber noch und dreht sie mit
$r = rufe('set', $name + ['slats' => 35], $faehrt, [$mitStatus]);
pruefe($kopf($r) === '0 of 1 devices set to slats 35 %, 1 not confirmed yet (name=Rollo Büro West).' && $ende($r) === 'moving (currently closed), slats to 35 % sent, not confirmed yet (currently 35 %)' && !$r['isError'], 'während der Fahrt zählt eine passende Lamelle nicht: ' . $r['text']);
pruefe($anlage->slept === 0, 'eine Fahrt, die schon lief, wird nicht abgewartet (schon vorher richtig): ' . $anlage->slept);
$r = rufe('karte', ['device' => DeviceIndex::cardKey($mitStatus), 'slats' => 35], $faehrt, [$mitStatus]);
pruefe(str_starts_with($r['text'], '0 of 1') && ($r['structuredContent']['problem'] ?? null) === null && ($r['structuredContent']['cards'][0]['moving'] ?? null) === true, 'die Fahrt ist kein Problem, die Karte fragt weiter nach: ' . json_encode($r));
$r = rufe('set', $name + ['command' => 'close', 'slats' => 35], $faehrt, [$mitStatus]);
pruefe(str_starts_with($kopf($r), '0 of 1') && $ende($r) === 'closed, slats to 35 % sent, not confirmed yet (currently 35 %)', 'ebenso mit close, wenn die Position schon am Ziel steht und der Fahrstatus noch läuft: ' . $r['text']);
// Ohne Fahrstatus zählt das gemerkte Ziel der Fahrt; nach ihrem Ende gilt die Lamelle wieder als gestellt
$anlage = new FakeBackend($mit(POSITION, ['wert' => 0, 'verhalten' => 'fahrend', 'schritt' => 5, 'schrittMs' => 500]));
$index = new DeviceIndex([$zeile], $anlage);
$index->setState($name + ['command' => 'close']);
$r = $index->setState($name + ['slats' => 35]);
pruefe(str_starts_with($kopf($r), '0 of 1') && str_starts_with($ende($r), 'moving to closed'), 'ohne Fahrstatus zählt das gemerkte Ziel: ' . $r['text']);
$anlage->sleep(20000);
$r = $index->setState($name + ['slats' => 35]);
pruefe(str_starts_with($kopf($r), '1 of 1') && $ende($r) === 'closed, slats 35 %', 'nach der Fahrt ist sie bestätigt (schon vorher richtig): ' . $r['text']);
// Meldet der Aktor das Drehen selbst als Fahrt, wird dessen Ende abgewartet
$dreht = [FAHRSTATUS => ['wert' => false, 'aktion' => false]] + $mit(LAMELLE, ['verhalten' => 'reaktion', 'reaktion' => ['50' => [[0, FAHRSTATUS, true], [300, LAMELLE, 50], [900, FAHRSTATUS, false]]]]);
$r = rufe('set', $name + ['slats' => 50], $dreht, [$mitStatus]);
pruefe(str_starts_with($kopf($r), '1 of 1') && $ende($r) === 'closed, slats 50 %', 'das Drehen selbst gilt nicht als offene Fahrt: ' . $r['text']);
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $dreht, [$mitStatus]);
pruefe(str_starts_with($kopf($r), '1 of 1') && $ende($r) === 'closed, slats 50 %', 'ebenso mit close (schon vorher richtig): ' . $r['text']);

// Befund 3: gerundete Rückmeldung. Bestätigt ist, was in ganzen Prozent gleich ist, so wie die Zeile es nennt
$gerundet = static fn (float $meldung): array => $mit(LAMELLE, ['wert' => 65.0, 'verhalten' => 'reaktion', 'reaktion' => ['50' => [[0, LAMELLE, $meldung]]]]);
$r = rufe('set', $name + ['slats' => 50], $gerundet(49.8), [$zeile]);
pruefe(str_starts_with($kopf($r), '1 of 1') && $ende($r) === 'closed, slats 50 %', '49,8 statt 50 ist bestätigt: ' . $r['text']);
$r = rufe('set', $name + ['command' => 'close', 'slats' => 50], $gerundet(49.8), [$zeile]);
pruefe(str_starts_with($kopf($r), '1 of 1') && $ende($r) === 'closed, slats 50 %', 'ebenso mit close: ' . $r['text']);
$r = rufe('set', $name + ['slats' => 50], $gerundet(47.0), [$zeile]);
pruefe(str_starts_with($kopf($r), '0 of 1') && str_ends_with($ende($r), 'slats to 50 % sent, not confirmed yet (currently 53 %)'), '47 ist es nicht (schon vorher richtig): ' . $r['text']);

// Befund 4: Mit einer Fahrt kommen auch die Rollläden ohne Lamellen mit, Fenster mit Antrieb nicht
$schlicht = ['Name' => 'Rollo Süd', 'LevelVariableID' => 61003, 'SlatsVariableID' => 0] + $zeile;
$fenster = ['Name' => 'Dachfenster', 'Type' => 'window', 'LevelVariableID' => 61005, 'SlatsVariableID' => 0] + $zeile;
$raum = $offen + [61003 => ['wert' => 0, 'formatiert' => 'Offen'] + $werte[POSITION], 61005 => ['wert' => 0, 'formatiert' => 'Offen'] + $werte[POSITION]];
$raum[LAMELLE] = ['verhalten' => 'reaktion', 'reaktion' => ['50' => [[100, LAMELLE, 50]]]] + $raum[LAMELLE];
$r = rufe('set', ['room' => 'Büro', 'command' => 'close', 'slats' => 50], $raum, [$schlicht, $zeile, $fenster]);
pruefe($anlage->requests === [[61003, 100], [POSITION, 100], [LAMELLE, 50]], 'der Rollladen ohne Lamellen fährt mit, das Fenster nicht: ' . json_encode($anlage->requests));
pruefe($r['text'] === "2 of 2 devices are now closed (room=Büro).\nBüro | Rollo Süd | blind | closed\nBüro | Rollo Büro West | blind | closed, slats 50 %\n"
    . "1 device(s) of the selection do not understand \"slats\" and were left out.\n1 blind(s) have no slats and were only moved: Rollo Süd.", 'die Antwort sagt, wer keine Lamellen hat: ' . $r['text']);
$r = rufe('set', ['room' => 'Büro', 'type' => 'blind', 'percent' => 30, 'slats' => 50], $raum, [$schlicht, $zeile, $fenster], $de);
pruefe($anlage->requests === [[61003, 70], [POSITION, 70], [LAMELLE, 50]] && str_starts_with($r['text'], '2 von 2 Geräten auf 30 % gestellt (')
    && str_ends_with($r['text'], "\n1 Rollladen/Rollläden ohne Lamellen, nur gefahren: Rollo Süd.") && $anlage->missing === [], 'ebenso mit percent, auf Deutsch: ' . $r['text']);
$r = rufe('set', ['room' => 'Büro', 'command' => 'close', 'slats' => 50], $raum, [$schlicht]);
pruefe($r['isError'] && $anlage->requests === [], 'kennt keiner Lamellen, bleibt es bei der Absage (schon vorher richtig): ' . $r['text']);

// Befund 2: Die Kartenseite wartet auf den verlangten Wert. Hier nur der Quelltext, das Verhalten im Browser ist
// nicht Teil der Suite.
$seite = (string)file_get_contents(dirname(__DIR__) . '/HomeAgent/devices.html');
pruefe(str_contains($seite, 'watch(card.key, Date.now(), 0, slats ? slats.target : undefined)') && str_contains($seite, '(fresh.moving || waiting || round < 1)') && str_contains($seite, 'if (!fresh.moving && !waiting) { delete replies[key]; }'), 'die Karte fragt nach, bis die Lamelle steht, und behält so lange den Hinweis');

/* --- Absagen und Auswahl ---------------------------------------------------------------------- */

foreach ([['slats' => 101], ['slats' => -1], ['slats' => '50']] as $falsch) {
    $r = rufe('set', $name + $falsch, $werte, [$zeile]);
    pruefe($r['isError'] && $anlage->requests === [] && $r['text'] === 'Parameter "slats" must be a number from 0 to 100.', json_encode($falsch) . ' wird abgewiesen: ' . $r['text']);
}
foreach ([['command' => 'stop'], ['command' => 'on'], ['temperature' => 21], ['volume' => 10], ['humidity' => 50], ['color' => 'red'], ['mode' => 'auto'], ['color_temperature' => 3000]] as $dazu) {
    $r = rufe('set', $name + ['slats' => 50] + $dazu, $werte, [$zeile]);
    pruefe($r['isError'] && $anlage->requests === [] && $r['text'] === 'Nothing was changed. Give slats alone or with percent, open or close.', 'slats mit ' . json_encode($dazu) . ': ' . $r['text']);
}
$ohne = ['Name' => 'Rollo Süd', 'LevelVariableID' => 61003, 'SlatsVariableID' => 0] + $zeile;
$zwei = $werte + [61003 => $werte[POSITION]];
$r = rufe('set', ['room' => 'Büro', 'type' => 'blind', 'slats' => 50], $zwei, [$zeile, $ohne]);
pruefe($anlage->requests === [[LAMELLE, 50]] && str_contains($r['text'], '1 device(s) of the selection do not understand "slats" and were left out.'), 'ein Rollladen ohne Lamellen wird ausgelassen und gezählt: ' . $r['text']);
$r = rufe('set', ['name' => 'Rollo Süd', 'slats' => 50], $zwei, [$zeile, $ohne]);
pruefe($r['isError'] && str_contains($r['text'], 'cannot do "slats"'), 'beim Namen: eine Absage: ' . $r['text']);
pruefe(DeviceIndex::abilitiesOf($zeile) === ['open', 'close', 'percent', 'slats'], 'der Rollladen versteht slats: ' . json_encode(DeviceIndex::abilitiesOf($zeile)));
pruefe(DeviceIndex::abilitiesOf(['ReadOnly' => true] + $zeile) === [], '„Nur abfragen“ versteht nichts (schon vorher richtig)');
pruefe(DeviceIndex::offeredAbilities([$zeile]) === ['open', 'close', 'percent', 'slats'], 'das Schema bietet slats an: ' . json_encode(DeviceIndex::offeredAbilities([$zeile])));

/* --- Karte ------------------------------------------------------------------------------------ */

$karte = rufe('karten', $name, $werte, [$zeile], $de)['structuredContent']['cards'][0] ?? [];
pruefe(($karte['controls']['slats'] ?? null) === ['label' => 'Lamellen', 'value' => 35], 'die Karte hat einen Regler für die Lamellen: ' . json_encode($karte));
pruefe(($karte['status'] ?? '') === 'geschlossen' && ($karte['figure']['value'] ?? '') === '0', 'links steht nur die Position, die Lamellen zeigt ihr Regler: ' . json_encode($karte));
$karte = rufe('lesen', $name, $werte, [$zeile], $de)['structuredContent']['cards'][0] ?? [];
pruefe(!isset($karte['controls']['slats']) && ($karte['status'] ?? '') === 'geschlossen, Lamellen 35 %', 'ohne Bedienung steht die Lamelle im Text: ' . json_encode($karte));
$r = rufe('karte', ['device' => DeviceIndex::cardKey($zeile), 'slats' => 80], $werte, [$zeile]);
pruefe($anlage->requests === [[LAMELLE, 20]] && ($r['structuredContent']['cards'][0]['controls']['slats']['value'] ?? null) === 80, 'der Regler stellt über control_device: ' . json_encode($r));
// Die Seite wartet auf den Wert, den der Regler am Ziel zeigt (Nachreview 28.12.2026): Kennt die Variable weniger als 100
// Stufen, ist das nicht der verlangte. Angenommen ist der Bereich 0 bis 90, mitgeschnitten ist 0 bis 100.
pruefe(($r['structuredContent']['cards'][0]['controls']['slats']['target'] ?? null) === 80, 'die Antwort nennt das Ziel des Reglers: ' . json_encode($r));
$grob = $mit(LAMELLE, ['bereich' => ['max' => 90, 'geschlossen' => 90] + $werte[LAMELLE]['bereich']]);
$r = rufe('karte', ['device' => DeviceIndex::cardKey($zeile), 'slats' => 5], $grob, [$zeile]);
$regler = $r['structuredContent']['cards'][0]['controls']['slats'] ?? [];
pruefe($anlage->requests === [[LAMELLE, 86]] && ($regler['value'] ?? null) === 4 && ($regler['target'] ?? null) === 4, 'gerundet auf eine Stufe der Variable: ' . json_encode($r));
$r = rufe('karte', ['device' => DeviceIndex::cardKey($zeile), 'command' => 'close'], $werte, [$zeile]);
pruefe(isset($r['structuredContent']['cards'][0]['controls']['slats']) && !isset($r['structuredContent']['cards'][0]['controls']['slats']['target']), 'ohne Lamellenbefehl kein Ziel (schon vorher richtig): ' . json_encode($r));
$r = rufe('karte', ['device' => DeviceIndex::cardKey($zeile), 'slats' => 50], $mit(LAMELLE, ['verhalten' => 'fehler', 'fehlertext' => 'Kanal gestört']), [$zeile]);
pruefe($r['isError'] && !isset($r['structuredContent']['cards'][0]['controls']['slats']['target']), 'nach einem Fehlschlag gibt es nichts abzuwarten (schon vorher richtig): ' . json_encode($r));
$r = rufe('karte', ['device' => DeviceIndex::cardKey($zeile), 'slats' => '50'], $werte, [$zeile]);
pruefe($r['isError'] && $anlage->requests === [] && !str_starts_with($r['text'], 'FEHLT'), 'ein ungültiger Wert bleibt eine Absage (schon vorher richtig): ' . json_encode($r));

/* --- Aktionsskript: zwei Aktionen nacheinander ------------------------------------------------- */

// Das Skript läuft an der Anlage in einem eigenen Thread; hier mit Ersatzfunktionen
$ablauf = [];
$scheitert = 0;
function RequestAction(int $id, mixed $wert): bool
{
    global $ablauf, $scheitert;
    $ablauf[] = [$id, $wert];
    if ($id === $scheitert) {
        trigger_error('Motor blockiert', E_USER_WARNING);
        return false;
    }
    return true;
}
function IPS_RequestAction(int $id, string $ident, string $wert): bool
{
    global $ablauf;
    $ablauf[] = [$id, $ident, json_decode($wert, true)];
    return true;
}
$skript = (new ReflectionClass(SymconDeviceBackend::class))->getConstant('SEQUENCE_SCRIPT');
$schritte = json_encode([['variable' => POSITION, 'value' => 100, 'key' => 'aaaaaaaaaaaa'], ['variable' => LAMELLE, 'value' => 50.0, 'key' => 'bbbbbbbbbbbb']], JSON_PRESERVE_ZERO_FRACTION);
$starte = static function () use ($skript, $schritte): void {
    $_IPS = ['HAGT_INSTANCE' => 4711, 'HAGT_STEPS' => $schritte];
    if (is_string($skript)) {
        eval($skript);
    }
};
$starte();
pruefe($ablauf === [[POSITION, 100], [LAMELLE, 50.0]], 'beide Aktionen in der Reihenfolge, die Kommazahl bleibt eine: ' . json_encode($ablauf));
$ablauf = [];
$scheitert = POSITION;
$starte();
pruefe($ablauf === [[POSITION, 100], [4711, 'ActionFailed', ['key' => 'aaaaaaaaaaaa', 'variable' => POSITION, 'error' => 'Motor blockiert']]], 'nach einem Fehlschlag geht der zweite Befehl nicht hinaus: ' . json_encode($ablauf));

ende('Lamellen');
