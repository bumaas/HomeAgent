<?php

declare(strict_types=1);

/*
 * Das Modul im offiziellen Kernel-Stub (Submodul tests/stubs): Hook-Anmeldung in Create,
 * Status je nach Konfiguration, Klartext im Log bei fehlerhafter Freigabeliste und die
 * Skriptfunktion QueryState mit echten Stub-Variablen.
 */

require __DIR__ . '/pruefen.php';
require_once __DIR__ . '/stubs/autoload.php';
require_once dirname(__DIR__) . '/HomeAgent/module.php';

final class HomeAgentHarness extends HomeAgent
{
    public const MODULE_ID = '{89E40AE0-BB2A-40B8-A16F-C9C5FFBFC09F}';

    /** @var list<string> */
    public static array $hooks = [];

    /** Wie oft die Listen ganz geprüft wurden (findProblems). */
    public static int $problemChecks = 0;

    protected function findProblems(): array
    {
        self::$problemChecks++;
        return parent::findProblems();
    }

    protected function RegisterHook(string $HookPath): bool
    {
        self::$hooks[] = $HookPath; // der Stub hat hier nur einen leeren Rumpf
        return true;
    }

    public function logs(): array
    {
        return IPS\LogServer::getLogMessages((string)$this->InstanceID);
    }

    /** @var list<array{0: string, 1: string, 2: mixed}> Änderungen am geöffneten Dialog */
    public array $formUpdates = [];

    protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
    {
        $this->formUpdates[] = [$Field, $Parameter, $Value];
        return true;
    }

    /** Zählt die Übersetzungen; jede kostet unter Symcon Zeit, ein Maß für die Arbeit je Anfrage. */
    public static int $translations = 0;

    public function Translate(string $Text): string
    {
        self::$translations++;
        return parent::Translate($Text);
    }

    /** Körper der nächsten Hook-Anfrage; php://input ist in der CLI leer. */
    public static string $body = '';

    /** @var int höchstens so viele Bytes liest das Modul; 0 = ohne Grenze */
    public static int $bodyLimit = 0;

    protected function requestBody(int $limit = 0): string
    {
        self::$bodyLimit = $limit;
        return $limit > 0 ? substr(self::$body, 0, $limit) : self::$body;
    }

    /** @var array<string, string> Client-Dokumente (CIMD) nach Adresse; ohne Netz im Test. */
    public static array $documents = [];

    /** @var list<string> abgerufene Client-Dokumente */
    public static array $fetched = [];

    protected function fetchClientDocument(string $url): ?string
    {
        self::$fetched[] = $url;
        return self::$documents[$url] ?? null;
    }

    /** Connect-Adresse der Anlage; der Kernel-Stub kennt CC_GetConnectURL nicht. */
    public static string $connect = '';

    public static int $connectCalls = 0;

    /** IP der Anlage im Heimnetz, wie sie Sys_GetNetworkInfo am nuc liefert. */
    public static string $lanIp = '192.168.178.86';

    /** Gibt es eine Connect-Instanz, auch wenn sie gerade nicht verbunden ist? */
    public static bool $connectConfigured = false;

    protected function connectConfigured(): bool
    {
        return self::$connectConfigured;
    }

    protected function localAddress(): string
    {
        return self::$lanIp;
    }

    /** Rechnername der Anlage, wie gethostname() ihn am nuc liefert. */
    protected function hostName(): string
    {
        return 'nuc';
    }

    protected function connectUrl(): string
    {
        self::$connectCalls++;
        return self::$connect;
    }

    /** @var ?array{status: int, headers: array<string, string>, body: string} letzte Antwort des Hooks */
    public ?array $response = null;

    protected function send(array $response): void
    {
        $this->response = $response;
        echo $response['body'];
    }

    /** Das Backend, mit dem die Werkzeuge arbeiten (Fahrtmerker im Buffer „Travels“). */
    public function testBackend(): SymconDeviceBackend
    {
        return \Closure::bind(fn (): SymconDeviceBackend => $this->backend(), $this, HomeAgent::class)();
    }
}

/** Ergebnis des Aufrufs; null, solange es die Funktion nicht gibt (roter Lauf vor dem Umbau). */
function oderNull(callable $aufruf): mixed
{
    try {
        return $aufruf();
    } catch (Error) {
        return null;
    }
}

function neueInstanz(): HomeAgentHarness
{
    $id = IPS\ObjectManager::registerObject(1 /* Instance */);
    IPS\InstanceManager::createInstance($id, [
        'ModuleID'   => HomeAgentHarness::MODULE_ID,
        'ModuleName' => 'HomeAgent',
        'ModuleType' => 3,
        'Class'      => HomeAgentHarness::class,
    ]);
    return IPS\InstanceManager::getInstanceInterface($id);
}

function variable(int $typ, mixed $wert): int
{
    $id = IPS_CreateVariable($typ);
    SetValue($id, $wert);
    return $id;
}

/** Alle Formularelemente, auch die in aufklappbaren Bereichen (ExpansionPanel) und Zeilen (RowLayout). */
function flach(array $elemente): array
{
    $alle = [];
    foreach ($elemente as $e) {
        $alle[] = $e;
        if (is_array($e['items'] ?? null)) {
            $alle = array_merge($alle, flach($e['items']));
        }
    }
    return $alle;
}

IPS\Kernel::reset();
$m = neueInstanz();
$iid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($m);

pruefe(HomeAgentHarness::$hooks === ['homeagent/' . $iid], 'Create meldet den Hook homeagent/<InstanzID> an: ' . json_encode(HomeAgentHarness::$hooks));
pruefe($m->GetEndpoint() === '/hook/homeagent/' . $iid, 'GetEndpoint nennt den vollen Pfad');
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === 104, 'ohne Token Status 104, nicht aktiv: ' . IPS_GetInstance($iid)['InstanceStatus']);
// Der Text zu 104 sagt, wo und was zu tun ist; das Token erzeugt das Modul beim Übernehmen selbst (Burkhard 14.10.2026:
// „Legen Sie einen Zugang mit Token an“ war für Anwender nicht deutlich genug)
$status104 = array_values(array_filter(json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/form.json'), true)['status'], static fn (array $s): bool => $s['code'] === 104))[0]['caption'] ?? '';
$deutsch = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de'][$status104] ?? '';
pruefe($deutsch === 'Noch kein Zugang: Fügen Sie unter „Endpunkt und Zugänge“ einen Zugang hinzu und klicken Sie auf „Übernehmen“. Das Token erzeugt das Modul selbst.', 'Status 104 auf Deutsch: ' . $deutsch);
pruefe(str_contains($m->RunSelfTest(), $status104), 'der Selbsttest sagt dasselbe: ' . $m->RunSelfTest());
// Die übrigen Texte aus Sicht des Anwenders (Burkhard 14.10.2026): Status 201 ohne „das Log“, Home Assistant in der
// richtigen Reihenfolge, Schritte der Claude-App mit „Sie“ und den Menünamen der App, „Umgekehrt“ ohne „true“
$deutschVon = static fn (string $englisch): string => json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de'][$englisch] ?? '';
$status201 = array_values(array_filter(json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/form.json'), true)['status'], static fn (array $s): bool => $s['code'] === 201))[0]['caption'] ?? '';
pruefe($deutschVon($status201) === 'Die Raumliste ist fehlerhaft, oder kein Zugang ist fehlerfrei. Die roten Zeilen im Formular nennen den Fehler.', 'Status 201 auf Deutsch: ' . $deutschVon($status201));
pruefe($deutschVon('1. In the Claude app open "Connectors" › "Add connector", add a custom connector with this address and sign in: %s') === '1. Öffnen Sie in der Claude-App „Konnektoren“ › „Connector hinzufügen“, legen Sie einen eigenen Connector mit dieser Adresse an und melden Sie sich an: %s'
    && $deutschVon('2. Create a pairing code for the access') === '2. Erzeugen Sie einen Kopplungscode für den Zugang', 'Schritte der Claude-App mit „Sie“ und den Menünamen der App');
pruefe(str_starts_with($deutschVon('1. Tick "Token also in the address" for the access and click "Apply". 2. In Home Assistant add the integration "Model Context Protocol" and enter the address that "Show address" gives.'), '1. Setzen Sie beim Zugang „Token auch in der Adresse“'), 'Home Assistant: zuerst der Haken, dann die Integration');
// ohne den unsichtbaren Hinweis für Skripte, dort beschreibt „true“ die Property
$alleDeutsch = implode("\n", array_filter(json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de'], static fn (string $text): bool => !str_starts_with($text, 'Hinweis für Skripte')));
pruefe(!str_contains($alleDeutsch, '(true =') && !str_contains($alleDeutsch, 'Zähler, die als Zähler archiviert'), 'kein „true“ in den Beschriftungen, keine doppelte Erklärung der Zähler');

$licht = variable(VARIABLETYPE_BOOLEAN, true);
$temperatur = variable(VARIABLETYPE_FLOAT, 21.5);
IPS_SetProperty($iid, 'Accesses', json_encode([['Name' => 'Test', 'Token' => 'abc-token-0123456789abcdef', 'DefaultRoom' => '', 'ReadOnly' => false, 'InPath' => false]]));
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $licht, 'LevelVariableID' => 1, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Temperatur', 'Aliases' => '', 'Type' => 'temperature', 'StateVariableID' => $temperatur, 'LevelVariableID' => 0, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Token und gültige Liste: aktiv');

pruefe(str_starts_with($m->RunSelfTest(), "OK\n"), 'Selbsttest bei gültiger Konfiguration OK: ' . $m->RunSelfTest());

$text = $m->QueryState('küche', 'light', '', true);
pruefe(str_starts_with($text, '1 of 1 checked devices active') && str_contains($text, 'Küche | Deckenlicht | light | on'), 'QueryState mit Stub-Variable: ' . $text);
pruefe(str_contains($m->QueryState('', 'temperature', '', false), '| 21.5'), 'Messwert kommt über GetValueFormatted');

// Sicherung für den Einrichtungsauftrag (Review des Auftrags 22.10.2026): IPS_GetProperty auf Accesses gab die Tokens in
// die Ausgabe des Assistenten, die im Chat steht. ExportConfiguration liefert alle Properties, die Tokens als <token>.
$export = (string)oderNull(static fn () => $m->ExportConfiguration());
$exportiert = json_decode($export, true);
pruefe(is_array($exportiert), 'ExportConfiguration liefert JSON: ' . $export);
pruefe(!str_contains($export, 'abc-token-0123456789abcdef'), 'ExportConfiguration gibt kein Token heraus: ' . $export);
pruefe(($exportiert['Accesses'][0]['Token'] ?? null) === '<token>' && ($exportiert['Accesses'][0]['Name'] ?? null) === 'Test', 'das Token steht als <token>, der Rest der Zeile bleibt: ' . json_encode($exportiert['Accesses'] ?? null));
pruefe(($exportiert['Devices'] ?? null) === json_decode((string)IPS_GetProperty($iid, 'Devices'), true), 'Listen kommen als Liste, nicht als JSON-Text: ' . json_encode($exportiert['Devices'] ?? null));
pruefe(array_diff(['Rooms', 'Scenes', 'Sources', 'PriceVariableID', 'FeedInTariff', 'LogEnabled'], array_keys(is_array($exportiert) ? $exportiert : [])) === [], 'alle Properties sind dabei: ' . json_encode(array_keys(is_array($exportiert) ? $exportiert : [])));
$maskiert = oderNull(static fn () => \Closure::bind(fn () => $this->maskedAccesses([['Name' => 'A', 'Token' => ''], ['Name' => 'B', 'Token' => 'xyz-token-0123456789abcdef']]), $m, HomeAgent::class)());
pruefe($maskiert === [['Name' => 'A', 'Token' => ''], ['Name' => 'B', 'Token' => '<token>']], 'ein leeres Token bleibt leer, damit der Assistent sieht, ob eines fehlt: ' . json_encode($maskiert));
// Ein neuer Zugang ohne die Liste Accesses zu schreiben: Aus dem Export käme <token> zurück und ersetzte die echten Tokens.
$z = neueInstanz();
$zid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($z);
IPS_SetProperty($zid, 'Accesses', json_encode([['Name' => 'Alt', 'Token' => 'alt-token-0123456789abcdef', 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => false]]));
IPS_ApplyChanges($zid);
$antwort = (string)oderNull(static fn () => $z->AddAccess('Claude-App', false, false, 'Küche'));
$zugaenge = json_decode((string)IPS_GetProperty($zid, 'Accesses'), true);
pruefe(count($zugaenge) === 2 && $zugaenge[0]['Token'] === 'alt-token-0123456789abcdef', 'AddAccess hängt an und lässt das vorhandene Token: ' . $antwort);
pruefe(array_diff_key($zugaenge[1] ?? [], ['Token' => 0]) === ['Name' => 'Claude-App', 'DefaultRoom' => 'Küche', 'ReadOnly' => false, 'InPath' => false], 'die neue Zeile hat alle Felder: ' . json_encode(array_diff_key($zugaenge[1] ?? [], ['Token' => 0])));
// Store-Richtlinie 13 (28.10.2026): ApplyChanges füllt kein Token mehr nach, AddAccess bringt seins selbst mit.
pruefe(preg_match('/^[0-9a-f]{64}$/', (string)($zugaenge[1]['Token'] ?? '')) === 1 && $antwort === 'Access "Claude-App" added with a new token, it is applied in a few seconds', 'AddAccess legt den Zugang gleich mit Token an: ' . $antwort);
$doppelt = (string)oderNull(static fn () => $z->AddAccess('claude-app', true, false, ''));
pruefe(count(json_decode((string)IPS_GetProperty($zid, 'Accesses'), true)) === 2 && str_contains($doppelt, 'already'), 'ein Name, den es schon gibt, legt nichts an: ' . $doppelt);
$leer = (string)oderNull(static fn () => $z->AddAccess(' ', true, false, ''));
pruefe(count(json_decode((string)IPS_GetProperty($zid, 'Accesses'), true)) === 2 && $leer !== '', 'ohne Namen legt AddAccess nichts an: ' . $leer);

// Schaltende Skriptfunktionen: Die Stub-Variablen haben keine Aktion, also darf nichts geschaltet werden.
$text = $m->SwitchDevices('Küche', 'light', '', false);
pruefe(str_starts_with($text, '0 of 1 devices are now off') && str_contains($text, '| cannot be switched'), 'SwitchDevices ohne Aktion: ' . $text);
pruefe(GetValue($licht) === true, 'die Variable bleibt unverändert');
pruefe(str_contains($m->SetLevel('', '', 'Deckenlicht', 50.0), 'has no adjustable brightness or position'), 'SetLevel ohne Stufenvariable');
pruefe(str_starts_with($m->SwitchDevices('', '', '', true), 'Nothing was changed'), 'SwitchDevices ohne Filter ändert nichts');
pruefe(str_contains($m->RunSelfTest(), 'Note: Deckenlicht (Küche) has no action'), 'Selbsttest weist auf das nicht schaltbare Licht hin, mit Raum und Name: ' . $m->RunSelfTest());

// Wertebereich: aus der Darstellung, sonst aus dem Legacy-Profil, sonst unbekannt
$anlage = new SymconDeviceBackend(static fn (string $t): string => $t);
$stufe = variable(VARIABLETYPE_INTEGER, 254);
IPS_SetVariableCustomPresentation($stufe, ['PRESENTATION' => VARIABLE_PRESENTATION_SLIDER, 'MIN' => 1, 'MAX' => 254, 'PERCENTAGE' => true]);
$bereich = static fn (?array $r): ?array => $r === null ? null : ['min' => $r['min'], 'max' => $r['max']];
pruefe($bereich($anlage->range($stufe)) === ['min' => 1.0, 'max' => 254.0], 'Bereich aus der Darstellung (wie Hue Aurelle): ' . json_encode($anlage->range($stufe)));
$rollo = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetVariableCustomProfile($rollo, '~Shutter');
pruefe($bereich($anlage->range($rollo)) === ['min' => 0.0, 'max' => 100.0], 'Bereich aus dem Legacy-Profil: ' . json_encode($anlage->range($rollo)));

// Rollladenrichtung: die Darstellung Rollladen sagt sie selbst, ein Profil mit „.Reversed“ dreht sie, sonst ist der kleinste Wert offen
$richtung = static fn (?array $r): ?array => $r === null ? null : ['open' => $r['open'] ?? null, 'closed' => $r['closed'] ?? null, 'source' => $r['source'] ?? null];
pruefe($richtung($anlage->range($rollo)) === ['open' => 0.0, 'closed' => 100.0, 'source' => 'default'], '~Shutter: kleinster Wert offen: ' . json_encode($anlage->range($rollo)));
$rolloDarstellung = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetVariableCustomPresentation($rolloDarstellung, ['PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER, 'USAGE_TYPE' => 0, 'OPEN_OUTSIDE_VALUE' => 100, 'CLOSE_INSIDE_VALUE' => 0]);
$r = $anlage->range($rolloDarstellung);
pruefe($richtung($r) === ['open' => 100.0, 'closed' => 0.0, 'source' => 'presentation'] && $bereich($r) === ['min' => 0.0, 'max' => 100.0], 'Darstellung Rollladen liefert Richtung und Bereich (wie beim HomeAssistant-Modul): ' . json_encode($r));
$lamelle = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetVariableCustomPresentation($lamelle, ['PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER, 'USAGE_TYPE' => 1, 'OPEN_OUTSIDE_VALUE' => 0, 'CLOSE_INSIDE_VALUE' => 100]);
pruefe(($anlage->range($lamelle)['source'] ?? null) === 'rotation', 'Darstellung Rollladen mit Rotation wird als solche erkannt: ' . json_encode($anlage->range($lamelle)));
$ohneWerte = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetVariableCustomPresentation($ohneWerte, ['PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER, 'USAGE_TYPE' => 0, 'OPEN_OUTSIDE_VALUE' => 5, 'CLOSE_INSIDE_VALUE' => 5]);
pruefe($anlage->range($ohneWerte) === null, 'Darstellung Rollladen ohne Spanne: Bereich unbekannt');
IPS_CreateVariableProfile('Rollladen.Reversed', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileValues('Rollladen.Reversed', 0, 1, 0);
$rolloHm = variable(VARIABLETYPE_FLOAT, 0.0);
IPS_SetVariableCustomProfile($rolloHm, 'Rollladen.Reversed');
$r = $anlage->range($rolloHm);
pruefe($richtung($r) === ['open' => 1.0, 'closed' => 0.0, 'source' => 'reversed'] && ($r['profile'] ?? '') === 'Rollladen.Reversed', 'Profil mit .Reversed (wie Homematic LEVEL): größter Wert offen: ' . json_encode($r));
// Fehlende Variablen heißen hier 69993 bis 69999: Der Kernel-Stub vergibt IDs zufällig aus 10000 bis 59999, mit 59999
// traf es in der CI am 18.10.2026 eine echte Variable mit Rollladen-Darstellung, und der Lauf brach ab.
pruefe($anlage->range($licht) === null && $anlage->range(69999) === null, 'ohne Bereich und ohne Variable: unbekannt');

// Rollläden aus dem HomeAssistant-Modul: Die Position (Ident cover_status) ist dort ein Schieberegler 0 bis 100 %
// ohne Rollladen-Darstellung, und Home Assistant zählt 100 als offen (Blindtest 11.10.2026, Mitschnitt Testbox).
$haMitschnitt = json_decode((string)file_get_contents(__DIR__ . '/fixtures/testbox_2026-10-11_ha_rollladen.json'), true);
final class HaDeviceAttrappe extends IPSModule
{
}
$haGeraet = static function (array $modul): int {
    $id = IPS\ObjectManager::registerObject(1 /* Instance */);
    IPS\InstanceManager::createInstance($id, $modul + ['Class' => HaDeviceAttrappe::class]);
    return $id;
};
$haVariable = static function (array $mitschnitt, int $geraet, string $ident): int {
    $id = variable($mitschnitt['typ'], (float)$mitschnitt['wert']);
    IPS_SetParent($id, $geraet);
    IPS_SetIdent($id, $ident);
    IPS_SetVariableCustomPresentation($id, $mitschnitt['darstellung']);
    return $id;
};
$haRollo = $haVariable($haMitschnitt['rolllaeden'][0], $haGeraet($haMitschnitt['modul']), 'cover_status');
$r = $anlage->range($haRollo);
pruefe($richtung($r) === ['open' => 100.0, 'closed' => 0.0, 'source' => 'module'] && $bereich($r) === ['min' => 0.0, 'max' => 100.0] && ($r['module'] ?? '') === 'Home Assistant', 'HomeAssistant-Modul, Position als Schieberegler: 100 ist offen: ' . json_encode($r));
$haDarstellung = $haVariable($haMitschnitt['rolllaeden'][2], $haGeraet($haMitschnitt['modul']), 'cover_status');
pruefe(($anlage->range($haDarstellung)['source'] ?? null) === 'presentation', 'HomeAssistant-Modul mit Darstellung Rollladen: die Darstellung entscheidet: ' . json_encode($anlage->range($haDarstellung)));
$haHelligkeit = $haVariable($haMitschnitt['rolllaeden'][0], $haGeraet($haMitschnitt['modul']), 'light_brightness');
pruefe(($anlage->range($haHelligkeit)['source'] ?? null) === 'default', 'HomeAssistant-Modul, keine Rollladen-Position: Standard bleibt: ' . json_encode($anlage->range($haHelligkeit)));
$fremd = $haVariable($haMitschnitt['rolllaeden'][0], $haGeraet(['ModuleID' => '{00000000-0000-0000-0000-000000000001}', 'ModuleName' => 'Anderes', 'ModuleType' => 3]), 'cover_status');
pruefe(($anlage->range($fremd)['source'] ?? null) === 'default', 'anderes Modul mit demselben Ident: Standard bleibt: ' . json_encode($anlage->range($fremd)));
pruefe($anlage->hasAction($licht) === false && $anlage->read(69999) === null, 'keine Aktion, fehlende Variable');

// Profil mit leerem Suffix: Symcon hängt ein Leerzeichen an, die Antwort soll es nicht tragen
IPS_CreateVariableProfile('Test.Position', VARIABLETYPE_INTEGER);
IPS_SetVariableProfileText('Test.Position', '', ' ');
$position = variable(VARIABLETYPE_INTEGER, 5);
IPS_SetVariableCustomProfile($position, 'Test.Position');
pruefe(GetValueFormatted($position) === '5 ' && $anlage->read($position)['formatted'] === '5', 'Leerzeichen am Ende des Anzeigetexts entfällt: ' . json_encode($anlage->read($position)));

// Fehlschlag einer Aktion: Das Aktionsskript meldet ihn an die Instanz, das wartende Werkzeug holt ihn ab
$lesen = new ReflectionMethod(HomeAgent::class, 'readFailure');
pruefe($lesen->invoke($m, 'a1b2a1b2a1b2') === null, 'ohne Meldung kein Fehlschlag');
IPS_RequestAction($iid, 'ActionFailed', json_encode(['key' => 'a1b2a1b2a1b2', 'variable' => $licht, 'error' => 'Cannot auto-convert value for parameter VariableValue (stod)']));
IPS_RequestAction($iid, 'ActionFailed', json_encode(['key' => 'c3d4c3d4c3d4', 'variable' => $temperatur, 'error' => 'No valid action available']));
pruefe($lesen->invoke($m, 'a1b2a1b2a1b2') === 'Cannot auto-convert value for parameter VariableValue (stod)' && $lesen->invoke($m, 'c3d4c3d4c3d4') === 'No valid action available', 'gemeldete Fehlschläge sind je Auftrag abholbar');
pruefe(str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Action on variable ' . $licht . ' failed: Cannot auto-convert'), 'jeder Fehlschlag steht im Log');
$mitInstanz = new SymconDeviceBackend(static fn (string $t): string => $t, $iid, static fn (string $key): ?string => $lesen->invoke($m, $key));
pruefe($mitInstanz->failure($licht) === null, 'failure() ohne ausgelöste Aktion: nichts');
// Ein Fehlertext mit ungültigem UTF-8 (Fremdmodul, CP850-Ausgabe unter Windows) muss trotzdem
// ankommen (Code- und Sicherheitsreview 06.10.2026). Vorher lieferte json_encode im
// Aktionsskript false, die Meldung wurde als „kein JSON“ abgewiesen und ging verloren.
$scheitert = variable(VARIABLETYPE_BOOLEAN, false);
$aktion = IPS_CreateScript(0);
IPS_SetScriptContent($aktion, '<?php throw new Exception("Gerät meldet: \x81bertragung gestört");');
IPS_SetVariableCustomAction($scheitert, $aktion);
try {
    $mitInstanz->request($scheitert, true);
    $text = $mitInstanz->failure($scheitert);
    pruefe(is_string($text) && mb_check_encoding($text, 'UTF-8') && str_contains($text, "\u{FFFD}bertragung gestört"), 'Fehlertext mit ungültigem Byte kommt ersetzt an: ' . json_encode($text));
} catch (Throwable $e) {
    pruefe(false, 'Fehlertext mit ungültigem Byte geht verloren: ' . get_class($e) . ' ' . $e->getMessage());
}
foreach (['Toggle' => true, 'ActionFailed' => 'kein JSON'] as $ident => $wert) {
    try {
        IPS_RequestAction($iid, $ident, $wert);
        pruefe(false, 'RequestAction ' . $ident . ' hätte eine Warnung geben müssen');
    } catch (ErrorException $e) {
        pruefe(str_contains($e->getMessage(), $ident === 'Toggle' ? 'Unknown action "Toggle"' : 'ActionFailed expects'), 'RequestAction ' . $ident . ' wird mit Klartext abgewiesen: ' . $e->getMessage());
    }
}

/* --- Zugänge: mehrere Assistenten an einer Instanz, jeder mit eigenem Token ----------------- */

$setze = static function (string $property, array $wert) use ($iid): void {
    IPS_SetProperty($iid, $property, json_encode($wert));
    IPS_ApplyChanges($iid);
};
$zugang = static fn (string $name, string $token, string $raum = '', bool $nurLesen = false, bool $imPfad = false): array => ['Name' => $name, 'Token' => $token, 'DefaultRoom' => $raum, 'ReadOnly' => $nurLesen, 'InPath' => $imPfad];
$status = static fn (): int => IPS_GetInstance($iid)['InstanceStatus'];
$logText = static fn (): string => implode("\n", array_column($m->logs(), 'Message'));
$geraeteStart = json_decode(IPS_GetProperty($iid, 'Devices'), true);

$setze('Accesses', [$zugang('Leer', '')]);
$gefuellt = json_decode(IPS_GetProperty($iid, 'Accesses'), true);
// Store-Richtlinie 13 (Prüfung der Beta 19641, 28.10.2026): Die Property gehört dem Anwender. Das Token entsteht
// beim Hinzufügen im Formular (Startwert der Spalte) oder mit „Neues Token“ und wird mit „Übernehmen“ gespeichert.
pruefe(($gefuellt[0]['Token'] ?? null) === '' && $status() === 104, 'ApplyChanges schreibt kein Token in die Property, ohne Token bleibt der Endpunkt zu: ' . $status());
$setze('Accesses', [$zugang('A', 'abc-token-0123456789abcdef'), $zugang('', 'def-token-0123456789abcdef'), $zugang('C', ''), $zugang('D', 'abc-token-0123456789abcdef'), $zugang('E', 'xyz-token-0123456789abcdef', 'Dachboden')]);
pruefe($status() === IS_ACTIVE, 'fehlerhafte Zugänge sperren nur sich selbst, A hält den Endpunkt offen: Status ' . $status());
pruefe(str_contains($logText(), 'Faulty entries are disabled until they are corrected: '), 'das Log sagt, dass die fehlerhaften Zugänge gesperrt sind: ' . $logText());
$log = $logText();
pruefe(str_contains($log, 'Access without a name: name is missing') && str_contains($log, 'Access "C": token is missing') && str_contains($log, 'Access "D": token is used twice'), 'Log nennt Zugänge ohne Name, ohne Token und mit doppeltem Token: ' . $log);
// B96 (Durchsicht des Formulars 24.10.2026): Ein unbekannter Standardraum sperrt den Zugang nicht mehr. Ein neuer
// Zugang mit Standardraum vor der Raumliste schloss sonst den ganzen Endpunkt. Er wirkt nur nicht, bis er stimmt.
pruefe(!str_contains($log, 'default room "Dachboden"'), 'unbekannter Standardraum ist kein Fehler der Zeile: ' . $log);
pruefe(str_contains($m->RunSelfTest(), 'Note: access "E": default room "Dachboden" is neither in the room list nor the room of a device, it has no effect until this is corrected'), 'der Selbsttest nennt den unbekannten Standardraum: ' . $m->RunSelfTest());
$setze('Accesses', [$zugang('E', 'xyz-token-0123456789abcdef', 'Dachboden')]);
pruefe($status() === IS_ACTIVE, 'ein Zugang mit unbekanntem Standardraum hält den Endpunkt allein offen: Status ' . $status());
$hinweisE = array_column(flach(json_decode($m->GetConfigurationForm(), true)['elements']), null, 'name')['DefaultRoomsUnknown'] ?? [];
pruefe(($hinweisE['visible'] ?? false) === true && ($hinweisE['caption'] ?? '') === 'These default rooms are neither in the room list nor the room of a device and have no effect: Dachboden (access "E")', 'das Formular nennt den unbekannten Standardraum unter den Zugängen: ' . json_encode($hinweisE));
$zugangE = $zugang('E', 'xyz-token-0123456789abcdef', 'Dachboden');
pruefe(!str_contains((string)json_encode((new ReflectionMethod(HomeAgent::class, 'tools'))->invoke($m, $zugangE)), 'Dachboden')
    && !str_contains((new ReflectionMethod(HomeAgent::class, 'serverInfo'))->invoke($m, $zugangE)['instructions'], 'Dachboden'), 'ein unbekannter Standardraum steht weder in den Werkzeugen noch in den instructions');
// Überschrift der Fehler oben im Formular: nur, was wirklich vorliegt (B96)
$setze('Accesses', [$zugang('Kurz', 'zu-kurz')]);
$kopf = array_column(flach(json_decode($m->GetConfigurationForm(), true)['elements']), null, 'name')['ListErrors']['caption'] ?? '';
pruefe($status() === 201 && $kopf === 'No access is free of errors, the endpoint stays closed until this is corrected:', 'ohne fehlerfreien Zugang nennt die Überschrift nur die Zugänge: ' . $kopf);
pruefe(!str_contains($log, 'abc-token-0123456789abcdef') && !str_contains($log, 'xyz-token-0123456789abcdef'), 'kein Token steht im Log');

$zugaenge = [$zugang('Küche', 'abc-token-0123456789abcdef', 'Küche'), $zugang('Gast', 'gast-token-0123456789abcdef', '', true), $zugang('HA', 'pfad-token-0123456789abcdef', '', false, true)];
$setze('Accesses', $zugaenge);
pruefe($status() === IS_ACTIVE, 'drei gültige Zugänge, der Standardraum ist der Raum eines Geräts: aktiv, nicht ' . $status());

$werkzeuge = new ReflectionMethod(HomeAgent::class, 'tools');
$namen = static fn (?array $z): array => array_column($werkzeuge->invoke($m, $z), 'name');
pruefe($namen($zugaenge[1]) === ['get_state'], 'ein Nur-Lese-Zugang sieht nur get_state: ' . implode(', ', $namen($zugaenge[1])));
pruefe($namen($zugaenge[0]) === ['get_state', 'set_state'] && $namen(null) === $namen($zugaenge[0]), 'ein voller Zugang sieht alle Werkzeuge: ' . implode(', ', $namen($zugaenge[0])));
$aufruf = new ReflectionMethod(HomeAgent::class, 'callTool');
$r = $aufruf->invoke($m, 'set_state', ['room' => 'Küche', 'command' => 'off'], $zugaenge[1]);
pruefe($r['isError'] && str_contains($r['text'], 'Unknown tool') && GetValue($licht) === true, 'ein schreibender Aufruf über den Nur-Lese-Zugang wird abgewiesen: ' . $r['text']);
$r = $aufruf->invoke($m, 'get_state', ['type' => 'temperature'], $zugaenge[1]);
pruefe(!$r['isError'] && str_starts_with($r['text'], '1 device(s) found (type=temperature).'), 'lesen darf der Nur-Lese-Zugang: ' . $r['text']);
$r = $aufruf->invoke($m, 'get_state', ['type' => 'temperature'], $zugaenge[0]);
pruefe(str_starts_with($r['text'], '1 device(s) found (room=Küche, type=temperature).'), 'der Standardraum des Zugangs gilt im Werkzeug: ' . $r['text']);
pruefe(str_starts_with($m->QueryState('', 'temperature', '', false), '1 device(s) found (type=temperature).'), 'Skriptfunktionen haben keinen Standardraum');
$info = new ReflectionMethod(HomeAgent::class, 'serverInfo');
pruefe(str_ends_with($info->invoke($m, $zugaenge[0])['instructions'], ' You are in room Küche. Commands and questions without a room mean this room; use room=all for the whole house.'), 'instructions nennen den Standardraum: ' . $info->invoke($m, $zugaenge[0])['instructions']);
pruefe(!str_contains($info->invoke($m, $zugaenge[1])['instructions'], 'You are in room') && !str_contains($info->invoke($m, null)['instructions'], 'You are in room'), 'ohne Standardraum kein solcher Satz');
// HA Assist am nuc (09.10.2026): Nach „fährt“ sagte das Modell „ist jetzt ganz aufgemacht“.
pruefe(str_contains($info->invoke($m, null)['instructions'], '"moving" or "command sent" means the device has not arrived yet; then say that it is still moving.'), 'instructions erklären „fährt“: ' . $info->invoke($m, null)['instructions']);
// Claude-App (10.10.2026): Über den Nur-Lese-Zugang lehnte Claude das Schalten ab, nannte als Grund aber
// ein fehlendes Werkzeug. Instructions und Beschreibung von get_state sagen es jetzt beim Nur-Lese-Zugang.
$nurLesen = 'This access can only read the house, it cannot switch or set anything.';
pruefe(str_contains($info->invoke($m, $zugaenge[1])['instructions'], ' ' . $nurLesen), 'instructions nennen den Nur-Lese-Zugang: ' . $info->invoke($m, $zugaenge[1])['instructions']);
pruefe(!str_contains($info->invoke($m, $zugaenge[0])['instructions'], $nurLesen) && !str_contains($info->invoke($m, null)['instructions'], $nurLesen), 'ein voller Zugang bekommt den Satz nicht');
$beschreibung = static fn (?array $z): string => array_column($werkzeuge->invoke($m, $z), 'description', 'name')['get_state'];
pruefe(str_contains($beschreibung($zugaenge[1]), $nurLesen), 'get_state nennt beim Nur-Lese-Zugang den Grund: ' . $beschreibung($zugaenge[1]));
pruefe(!str_contains($beschreibung($zugaenge[0]), $nurLesen), 'beim vollen Zugang nicht');
// Zwei Instanzen hießen in HA gleich („symcon-voicecontrol“); der Servername trägt jetzt den Namen der Instanz.
IPS_SetName($iid, 'Sprachsteuerung (Test)');
pruefe($info->invoke($m, null)['name'] === 'Symcon Sprachsteuerung (Test)', 'der Servername nennt die Instanz: ' . $info->invoke($m, null)['name']);
pruefe(!isset(array_column($werkzeuge->invoke($m, null), 'inputSchema', 'name')['set_state']['properties']['color_temperature']), 'ohne Licht mit Farbtemperatur kein Feld color_temperature');
$farbtemperatur = variable(VARIABLETYPE_INTEGER, 370);
$geraeteMitFarbe = json_decode(IPS_GetProperty($iid, 'Devices'), true);
$geraeteMitFarbe[0]['ColorTempVariableID'] = $farbtemperatur;
$farbe = variable(VARIABLETYPE_INTEGER, 0);
$geraeteMitFarbe[0]['ColorVariableID'] = $farbe;
IPS_SetProperty($iid, 'Devices', json_encode($geraeteMitFarbe));
IPS_ApplyChanges($iid);
$feld = array_column($werkzeuge->invoke($m, null), 'inputSchema', 'name')['set_state']['properties']['color_temperature'] ?? [];
pruefe(($feld['type'] ?? '') === 'number' && str_contains($feld['description'] ?? '', '2700 warm white'), 'mit einem Licht mit Farbtemperatur bietet set_state color_temperature an: ' . json_encode($feld));
$feld = array_column($werkzeuge->invoke($m, null), 'inputSchema', 'name')['set_state']['properties']['color'] ?? [];
pruefe(($feld['enum'] ?? []) === array_keys(DeviceIndex::COLORS), 'und color mit der festen Liste der Farben: ' . json_encode($feld));
IPS_SetProperty($iid, 'Devices', json_encode(array_map(static function (array $g): array {
    unset($g['ColorTempVariableID'], $g['ColorVariableID']);
    return $g;
}, $geraeteMitFarbe)));
IPS_ApplyChanges($iid);
$schema = array_column($werkzeuge->invoke($m, $zugaenge[0]), 'inputSchema', 'name');
pruefe(str_contains($schema['set_state']['properties']['room']['description'] ?? '', 'the room Küche is meant; "all" means the whole house') && str_contains($schema['get_state']['properties']['room']['description'], 'the room Küche is meant'), 'die Beschreibung von room nennt Standardraum und all: ' . ($schema['set_state']['properties']['room']['description'] ?? '?'));
$schema = array_column($werkzeuge->invoke($m, null), 'inputSchema', 'name');
pruefe($schema['get_state']['properties']['room']['description'] === 'Room as the user calls it, e.g. Küche. Known rooms: Küche. Empty = all rooms.' && ($schema['set_state']['properties']['room']['description'] ?? '') === 'Room as the user calls it, e.g. Küche. Known rooms: Küche.', 'ohne Standardraum: Beispiel, bekannte Räume, bei get_state „leer = alle“: ' . $schema['get_state']['properties']['room']['description']);
pruefe(!isset($schema['get_state']['properties']['floor']) && !isset($schema['set_state']['properties']['floor']), 'ohne Etagen gibt es den Parameter floor nicht');
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Note: access "HA" also accepts its token as the last part of the address') && !str_contains($test, 'access "Küche" also'), 'Selbsttest nennt den Zugang mit Token im Pfad: ' . $test);

$formular = json_decode($m->GetConfigurationForm(), true);
$benannt = array_column(array_filter(flach($formular['elements']), static fn (array $e): bool => isset($e['name'])), null, 'name');
pruefe(isset($benannt['Accesses'], $benannt['Rooms']) && !isset($benannt['Token']) && !isset($benannt['AllowTokenInPath']) && !isset($benannt['EndpointWithToken']), 'Formular: Listen für Zugänge und Räume statt des einen Tokens: ' . implode(', ', array_keys($benannt)));
$zugangsSpalten = array_column($benannt['Accesses']['columns'] ?? [], null, 'name');
pruefe(array_keys($zugangsSpalten) === ['Name', 'ReadOnly', 'Images', 'DefaultRoom', 'Connection', 'Tools', 'Token', 'InPath'], 'Spalten der Zugänge, mit Kamerabildern und Werkzeugliste: ' . json_encode(array_keys($zugangsSpalten)));
pruefe(($zugangsSpalten['Tools']['save'] ?? null) === false, 'die Spalte Werkzeugliste ist nur Anzeige');
pruefe(($zugangsSpalten['Token']['visible'] ?? true) === false && ($zugangsSpalten['Token']['save'] ?? false) === true && ($zugangsSpalten['InPath']['visible'] ?? true) === false && ($zugangsSpalten['InPath']['save'] ?? false) === true, 'Token und „Token in der Adresse“ sind unsichtbar, werden aber gespeichert');
pruefe(($zugangsSpalten['Connection']['save'] ?? null) === false && ($zugangsSpalten['Name']['save'] ?? false) === true && ($zugangsSpalten['DefaultRoom']['save'] ?? false) === true, 'die Spalte Verbindung ist nur Anzeige, Name und Standardraum werden gespeichert');
$zugangsDialog = array_column(flach($benannt['Accesses']['form'] ?? []), null, 'name');
// Burkhard 12.10.2026: Das Token braucht der Anwender nur für Claude Code und ähnliche Clients. Im Dialog steht es
// deshalb gar nicht mehr sichtbar; ein leeres Token füllt das Modul beim Übernehmen.
pruefe(($zugangsDialog['Token']['visible'] ?? true) === false && !isset($zugangsDialog['Token']['validate']) && isset($zugangsDialog['Name'], $zugangsDialog['ReadOnly'], $zugangsDialog['DefaultRoom'], $zugangsDialog['InPath']), 'der Bearbeiten-Dialog zeigt das Token nicht: ' . json_encode($zugangsDialog['Token'] ?? null));
pruefe(array_column($benannt['Rooms']['columns'] ?? [], 'name') === ['Name', 'Aliases', 'Floor', 'TemperatureLabel', 'TemperatureVariableID', 'HumidityLabel', 'HumidityVariableID'], 'Spalten der Raumliste, seit 13.11.2026 mit dem Klima des Raums');
pruefe(str_contains($m->GetConfigurationForm(), 'Bearer <token>') && !str_contains($m->GetConfigurationForm(), 'gast-token-0123456789abcdef'), 'das Formular nennt das Token nur mit Platzhalter, kein echtes Token');

/* --- Raumliste mit Aliasen und Etagen -------------------------------------------------------- */

$setze('Rooms', [['Name' => 'Küche', 'Aliases' => 'Kochbereich', 'Floor' => 'EG'], ['Name' => '', 'Aliases' => '', 'Floor' => ''], ['Name' => 'küche', 'Aliases' => '', 'Floor' => '']]);
pruefe($status() === 201 && str_contains($logText(), 'Room without a name: name is missing') && str_contains($logText(), 'Room "küche": name is used twice'), 'fehlerhafte Raumliste: Status 201 mit Klartext: ' . $status());
$kopf = array_column(flach(json_decode($m->GetConfigurationForm(), true)['elements']), null, 'name')['ListErrors']['caption'] ?? '';
pruefe($kopf === 'The room list has errors, the endpoint stays closed until this is corrected:', 'bei fehlerhafter Raumliste nennt die Überschrift nur die Raumliste: ' . $kopf);
$setze('Rooms', [['Name' => 'Küche', 'Aliases' => 'Kochbereich', 'Floor' => 'EG'], ['Name' => 'Bad', 'Aliases' => '', 'Floor' => 'OG']]);
pruefe($status() === IS_ACTIVE, 'gültige Raumliste: aktiv');
$schema = array_column($werkzeuge->invoke($m, null), 'inputSchema', 'name');
pruefe(str_ends_with($schema['get_state']['properties']['floor']['description'] ?? '', 'Known floors: EG, OG.') && isset($schema['set_state']['properties']['floor']), 'mit Etagen nennen die Werkzeuge den Parameter floor samt den bekannten Etagen');
// HA Assist am nuc (10.10.2026): „Rollladen im Bad oben“ wurde zu room=Bad, das Modell kannte die
// Raumnamen nicht. room nennt die Räume der Geräte und der Raumliste, sortiert und ohne Doppelte.
pruefe(str_contains($schema['get_state']['properties']['room']['description'], 'Known rooms: Bad, Küche.') && str_contains($schema['set_state']['properties']['room']['description'] ?? '', 'Known rooms: Bad, Küche.'), 'room nennt die Räume aus Geräten und Raumliste: ' . $schema['get_state']['properties']['room']['description']);
pruefe(str_contains(array_column($werkzeuge->invoke($m, null), 'description', 'name')['set_state'] ?? '', 'Give at least one of room, floor, type and name.'), 'die Auswahlregel nennt die Etage');
$r = $aufruf->invoke($m, 'get_state', ['floor' => 'eg'], null);
pruefe(str_starts_with($r['text'], '2 device(s) found (floor=eg).'), 'Etage über das Werkzeug: ' . $r['text']);
pruefe(str_starts_with($m->QueryState('Kochbereich', 'light', '', false), '1 device(s) found (room=Kochbereich, type=light).'), 'Raum-Alias auch in der Skriptfunktion: ' . $m->QueryState('Kochbereich', 'light', '', false));
$setze('Accesses', [$zugang('Küche', 'abc-token-0123456789abcdef', 'Kochbereich')]);
pruefe($status() === IS_ACTIVE, 'der Standardraum darf ein Alias der Raumliste sein');

// Selbsttest: Tippfehler im Raum und Räume ohne Gerät als Hinweis, kein Fehler. „Nur abfragen“ je Gerät.
$setze('Devices', array_merge($geraeteStart, [['Room' => 'Flur', 'Name' => 'Flurlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $licht, 'LevelVariableID' => 0, 'Invert' => false, 'ReadOnly' => true]]));
$test = $m->RunSelfTest();
pruefe(str_starts_with($test, "OK\n") && str_contains($test, 'Note: room "Flur" (1 device) is not in the room list') && str_contains($test, 'Note: room "Bad" of the room list has no device') && !str_contains($test, 'room "Küche"'), 'Selbsttest weist auf Räume außerhalb der Liste und Räume ohne Gerät hin: ' . $test);
pruefe(str_contains($test, 'Note: Deckenlicht (Küche) has no action') && !str_contains($test, 'Flurlicht has no action'), 'bei „nur abfragen“ entfällt der Hinweis auf die fehlende Aktion');
pruefe($m->SwitchDevices('', '', 'Flurlicht', false) === 'Nothing was changed: the devices matching name=Flurlicht can only be read.', '„nur abfragen“ bei Namensnennung: ' . $m->SwitchDevices('', '', 'Flurlicht', false));
pruefe(str_contains($m->QueryState('', '', 'Flurlicht', false), 'Flur | Flurlicht | light | on'), 'abfragen lässt sich das Gerät');

$setze('Rooms', []);
$setze('Devices', $geraeteStart);
$setze('Accesses', [$zugang('Test', 'abc-token-0123456789abcdef')]);
pruefe($status() === IS_ACTIVE && !str_contains($m->RunSelfTest(), 'room list') && !str_contains($m->RunSelfTest(), 'last part of the address'), 'ohne Raumliste und ohne Pfad-Zugang keine Hinweise dazu');

// Szenen: ein Skript der Anlage, gestartet über RunScene
$skript = IPS_CreateScript(SCRIPTTYPE_PHP);
IPS_SetProperty($iid, 'Scenes', json_encode([['Room' => 'Küche', 'Name' => 'Kochen', 'Aliases' => 'Kochlicht', 'ScriptID' => $skript]]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'gültige Szenenliste: aktiv');
pruefe($anlage->scriptExists($skript) && !$anlage->scriptExists(69999) && !$anlage->scriptExists(0), 'scriptExists kennt das Skript, 0 und Fremdes nicht');
pruefe($m->RunScene('', 'kochlicht') === 'Scene "Kochen" was started.', 'RunScene über den Alias: ' . $m->RunScene('', 'kochlicht'));
pruefe(str_starts_with($m->RunScene('', ''), '1 scene(s) available, none was started') && str_contains($m->RunScene('', ''), "\nKüche | Kochen"), 'RunScene ohne Namen nennt die Szenen: ' . $m->RunScene('', ''));
pruefe(str_contains($m->RunSelfTest(), '2 released devices, 1 scene, endpoint'), 'Selbsttest zählt die Szenen: ' . $m->RunSelfTest());
// B99 (Durchsicht des Formulars 24.10.2026): Ohne Bilanz sagt der Selbsttest es, sonst sieht „keine Bilanz“ aus wie
// „Bilanz in Ordnung“. Zahlen im deutschen Text mit Komma, das Trennzeichen kommt aus der Übersetzung.
pruefe(str_contains($m->RunSelfTest(), "\nEnergy balance: none\n"), 'ohne Bilanz nennt der Selbsttest sie als „keine“: ' . $m->RunSelfTest());
pruefe($deutschVon('.') === ',' && $deutschVon('Energy balance: none') === 'Energiebilanz: keine', 'Dezimalkomma und Bilanzzeile auf Deutsch');
// Ausgabe in einem breiten Fenster, eine Zeile je Befund
$m->formUpdates = [];
if (method_exists($m, 'UIShowSelfTest')) {
    $m->UIShowSelfTest();
}
$zeilen = [];
$offen = false;
foreach ($m->formUpdates as [$feld, $parameter, $wert]) {
    if ($feld === 'ResultView' && $parameter === 'values') {
        $zeilen = array_column(json_decode((string)$wert, true), 'Line');
    }
    $offen = $offen || ($feld === 'ResultPopup' && $parameter === 'visible' && $wert === true);
}
pruefe($offen && $zeilen === explode("\n", $m->RunSelfTest()), 'der Selbsttest erscheint im Fenster „Ergebnis“, eine Zeile je Befund: ' . json_encode($zeilen, JSON_UNESCAPED_UNICODE));
$m->formUpdates = [];
if (method_exists($m, 'UIShowState')) {
    $m->UIShowState();
}
$zeilen = [];
foreach ($m->formUpdates as [$feld, $parameter, $wert]) {
    if ($feld === 'ResultView' && $parameter === 'values') {
        $zeilen = array_column(json_decode((string)$wert, true), 'Line');
    }
}
pruefe($zeilen === explode("\n", $m->QueryState('', '', '', false)), 'der Zustand erscheint im selben Fenster: ' . json_encode($zeilen, JSON_UNESCAPED_UNICODE));
$knoepfeB99 = array_column(json_decode($m->GetConfigurationForm(), true)['actions'], 'onClick', 'caption');
pruefe(($knoepfeB99['Show state of all released devices'] ?? '') === 'HAGT_UIShowState($id);', 'der Knopf für den Zustand öffnet das Fenster: ' . json_encode($knoepfeB99));

/* --- Drei Werkzeuge; das Schema von set_state nennt nur, was ein freigegebenes Gerät kann --- */

$liste = $werkzeuge->invoke($m, null);
pruefe(array_column($liste, 'name') === ['get_state', 'set_state', 'run_scene'], 'drei Werkzeuge: ' . implode(', ', array_column($liste, 'name')));
// B98 (24.10.2026): Ablaufpläne starten als Szene wie Skripte (am nuc belegt: IPS_RunScript auf einen Ablaufplan mit
// einem Schritt „Warten“, Status 2 „Erfolgreich beendet“); Beschreibung und Formular nennen beide.
$szenenBeschreibung = (string)(array_column($liste, 'description', 'name')['run_scene'] ?? '');
pruefe(str_contains($szenenBeschreibung, 'a prepared script or flow script of the home'), 'run_scene nennt Skripte und Ablaufpläne: ' . $szenenBeschreibung);
$szenenListe = array_column(flach(json_decode($m->GetConfigurationForm(), true)['elements']), null, 'name')['Scenes'] ?? [];
pruefe(($szenenListe['caption'] ?? '') === 'Released scenes (scripts or flow scripts the assistant may start)'
    && $deutschVon('Released scenes (scripts or flow scripts the assistant may start)') === 'Freigegebene Szenen (Skripte oder Ablaufpläne, die der Assistent starten darf)', 'die Szenenliste nennt Ablaufpläne: ' . ($szenenListe['caption'] ?? '–'));
$hinweise = array_column($liste, 'annotations', 'name');
pruefe(array_unique(array_column($hinweise, 'openWorldHint')) === [false] && count(array_column($hinweise, 'openWorldHint')) === 3, 'alle drei Werkzeuge tragen openWorldHint false: ' . json_encode($hinweise));
pruefe(($hinweise['get_state']['readOnlyHint'] ?? null) === true && ($hinweise['set_state'] ?? null) === ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false], 'Annotationen von get_state und set_state: ' . json_encode($hinweise['set_state'] ?? null));
$stellen = static fn (): ?array => array_column($werkzeuge->invoke($m, null), 'inputSchema', 'name')['set_state'] ?? null;
$s1 = $stellen();
pruefe(($s1['properties']['command']['enum'] ?? null) === ['on', 'off'] && !isset($s1['properties']['percent']) && ($s1['properties']['type']['enum'] ?? null) === ['light'], 'nur ein Licht mit Schalter: on und off, kein percent, Typ light: ' . json_encode($s1['properties'] ?? null));
pruefe(!isset($s1['required']) && ($s1['additionalProperties'] ?? null) === false, 'kein Pflichtfeld im Schema (command oder percent), keine weiteren Felder');
$r = $aufruf->invoke($m, 'set_state', ['room' => 'Küche', 'command' => 'off'], null);
pruefe(str_starts_with($r['text'], '0 of 1 devices are now off (room=Küche).') && str_contains($r['text'], '| cannot be switched') && GetValue($licht) === true, 'set_state über das Modul, Stub-Variable ohne Aktion: ' . $r['text']);
foreach (['switch_device', 'set_level'] as $alt) {
    $r = $aufruf->invoke($m, $alt, ['room' => 'Küche', 'on' => false, 'percent' => 0], null);
    pruefe($r['isError'] && str_contains($r['text'], 'Unknown tool'), 'das frühere Werkzeug ' . $alt . ' gibt es nicht mehr: ' . $r['text']);
}
pruefe(str_starts_with($m->SwitchDevices('Küche', 'light', '', false), '0 of 1 devices are now off') && str_contains($m->SetLevel('', '', 'Deckenlicht', 50.0), 'has no adjustable brightness or position'), 'die Skriptfunktionen SwitchDevices und SetLevel bleiben');

$setze('Devices', array_merge($geraeteStart, [['Room' => 'Küche', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'Invert' => false]]));
$s2 = $stellen();
pruefe(($s2['properties']['command']['enum'] ?? null) === ['on', 'off', 'open', 'close'] && isset($s2['properties']['percent']) && ($s2['properties']['type']['enum'] ?? null) === ['light', 'blind'], 'mit Rollladen kommen open, close und percent dazu: ' . json_encode(array_keys($s2['properties'] ?? [])));
$setze('Devices', [$geraeteStart[1]]);
pruefe($namen(null) === ['get_state', 'run_scene'], 'ohne schaltbares Gerät gibt es set_state nicht: ' . implode(', ', $namen(null)));
$setze('Devices', [$geraeteStart[0] + ['ReadOnly' => true], $geraeteStart[1]]);
pruefe($namen(null) === ['get_state', 'run_scene'], 'auch nicht, wenn alles Schaltbare „nur abfragen“ ist: ' . implode(', ', $namen(null)));
$setze('Devices', $geraeteStart);

IPS_SetProperty($iid, 'Scenes', json_encode([['Room' => '', 'Name' => '', 'Aliases' => '', 'ScriptID' => 1]]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'fehlerhafte Szene sperrt nur sich selbst: aktiv');
$log = implode("\n", array_column($m->logs(), 'Message'));
pruefe(str_contains($log, 'Scene without a name: name is missing') && str_contains($log, 'Scene without a name: script does not exist'), 'Log nennt die fehlerhafte Szene: ' . $log);
IPS_SetProperty($iid, 'Scenes', '[]');

/* --- Gerät mit Fähigkeiten: Validierung je Typ ------------------------------------------- */

IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => $licht, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Lampe', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 0, 'LevelVariableID' => 1, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Dimmer', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $licht, 'LevelVariableID' => 69999, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Tür', 'Aliases' => '', 'Type' => 'door', 'StateVariableID' => $licht, 'LevelVariableID' => 69999, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Temperatur', 'Aliases' => '', 'Type' => 'temperature', 'StateVariableID' => 69998, 'LevelVariableID' => 0, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Zeilen ohne die Fähigkeit ihres Typs sperren nur sich selbst: aktiv');
$log = implode("\n", array_column($m->logs(), 'Message'));
pruefe(str_contains($log, 'Device "Rollo" (Küche): no variable selected for Position'), 'Rollladen ohne Position wird benannt: ' . $log);
pruefe(str_contains($log, 'Device "Lampe" (Küche): no variable selected for Switching state / Brightness'), 'Licht braucht Schaltzustand oder Helligkeit');
pruefe(str_contains($log, 'Device "Dimmer" (Küche): variable for Brightness does not exist'), 'fehlende Helligkeitsvariable wird benannt');
pruefe(!str_contains($log, 'Device "Tür"'), 'eine Fähigkeit, die nicht zum Typ gehört, wird nicht geprüft');
pruefe(str_contains($log, 'Device "Temperatur" (Küche): variable for Measured value does not exist'), 'fehlender Messwert wird benannt');
$geraeteWerte = array_column(flach(json_decode($m->GetConfigurationForm(), true)['elements']), null, 'name')['Devices']['values'] ?? [];
pruefe(array_column($geraeteWerte, 'rowColor') === ['#FFC0C0', '#FFC0C0', '#FFC0C0', '', '#FFC0C0'], 'in der Geräteliste sind genau die fehlerhaften Zeilen rot: ' . json_encode(array_column($geraeteWerte, 'rowColor')));
pruefe(($geraeteWerte[3]['StateLabel'] ?? null) !== null, 'die Textspalten bleiben gefüllt');

$dimmerStufe = variable(VARIABLETYPE_INTEGER, 40); // ohne Darstellung: Die Schieberegler-Darstellung kann der Stub nicht formatieren
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Dimmer', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 0, 'LevelVariableID' => $dimmerStufe, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Tür', 'Aliases' => '', 'Type' => 'door', 'StateVariableID' => $licht, 'LevelVariableID' => 69999, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Rollladen mit Position, Licht nur mit Helligkeit, Fenster mit Kontakt: aktiv');
$text = $m->QueryState('', '', '', false);
pruefe(str_starts_with($text, '3 device(s) found') && !str_contains($text, 'not available') && str_contains($text, 'Küche | Dimmer | light | on (') && str_contains($text, 'Küche | Tür | door | open'), 'alle drei sind abfragbar: ' . $text);
pruefe(str_contains($m->RunSelfTest(), 'Note: Rollo (Küche) has no action') && str_contains($m->RunSelfTest(), 'Note: Dimmer (Küche) has no action'), 'Selbsttest prüft die Aktion an der Variable, die gestellt wird: ' . $m->RunSelfTest());

// Den Selbsttest gibt es als Knopf im Formular, dort liest der Anwender die erkannte Richtung ab
$knoepfe = array_column(json_decode($m->GetConfigurationForm(), true)['actions'], 'onClick', 'caption');
pruefe(($knoepfe['Run self-test'] ?? '') === 'HAGT_UIShowSelfTest($id);', 'Formular hat den Knopf für den Selbsttest: ' . json_encode($knoepfe));

// Hinweis für Skripte und KI-Assistenten: Was im Blindtest vom 11.10.2026 fehlte (Backlog B52), steht drin,
// englisch im Formular und deutsch in der Übersetzung.
$hinweis = '';
foreach (flach(json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/form.json'), true)['elements']) as $element) {
    if (str_starts_with((string)($element['caption'] ?? ''), 'Hint for scripts and AI assistants')) {
        $hinweis = (string)$element['caption'];
    }
}
$hinweisDe = (string)(json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de'][$hinweis] ?? '');
foreach ([
    // Prompttest 13.10.2026: Der Hinweistext nannte für die Claude-App noch das Token in der Adresse; seit OAuth ist der
    // empfohlene Weg die Anmeldung mit Kopplungscode, und die Werkzeuge für Diagramme und Karten fehlten.
    'Home Assistant (MCP integration) only works with InPath.'                                                                                       => 'Home Assistant (MCP-Integration) geht nur mit InPath.',
    'The Claude app signs in with OAuth: a custom connector with the Connect address from the instance Connect Control (or another public HTTPS address) followed by the hook path, without a token, and HAGT_CreatePairingCode for the pairing code; it needs neither InPath nor the token.' => 'Die Claude-App meldet sich per OAuth an: benutzerdefinierter Connector mit der Connect-Adresse aus der Instanz Connect Control (oder einer anderen öffentlichen HTTPS-Adresse), dahinter der Hook-Pfad ohne Token, und HAGT_CreatePairingCode für den Kopplungscode; sie braucht weder InPath noch das Token.',
    'Clients that show MCP Apps, such as the Claude app, also get show_chart (history, consumption and the energy balance as charts) and show_devices (device cards with switches and sliders, operated through control_device, which only the cards see).' => 'Clients, die MCP Apps anzeigen, etwa die Claude-App, bekommen dazu show_chart (Verlauf, Verbrauch und Energiebilanz als Diagramm) und show_devices (Gerätekarten mit Schaltern und Reglern, bedient über control_device, das nur die Karten sehen).',
    'Depending on the released devices set_state also offers slats, humidity, mode, fan_speed, color_temperature, color, volume, volume_change and mute, and the commands play, pause, next and previous.' => 'Je nach freigegebenen Geräten bietet set_state außerdem slats, humidity, mode, fan_speed, color_temperature, color, volume, volume_change und mute sowie die Befehle play, pause, next und previous.',
    // Energiebilanz als Liste der Quellen (B82, Burkhard 17.10.2026), mit Vorzeichen je Zeile (B77)
    'The energy balance is the property Sources, a JSON list with one row per grid connection, solar plant or battery: Type (grid, solar or battery), Name, EnergyIn and EnergyOut (energy meters archived as counters: grid import and export, solar production, battery discharge and charge), PowerIn and PowerOut (the current power in the same order) and Invert. Solar only has EnergyIn and PowerIn.' => 'Die Energiebilanz ist die Property Sources, eine JSON-Liste mit einer Zeile je Netzanschluss, PV-Anlage oder Batterie: Type (grid, solar oder battery), Name, EnergyIn und EnergyOut (als Zähler archivierte Energiezähler: Netzbezug und Einspeisung, PV-Ertrag, Batterie entladen und geladen), PowerIn und PowerOut (die aktuelle Leistung in derselben Reihenfolge) und Invert. solar hat nur EnergyIn und PowerIn.',
    'A single signed power in PowerIn counts negative as export or charging, Invert reverses it; HAGT_RunSelfTest shows how the current value counts.' => 'Eine einzelne Leistung mit Vorzeichen in PowerIn zählt negativ als Einspeisung bzw. Laden, Invert kehrt sie um; HAGT_RunSelfTest zeigt, wie der aktuelle Wert zählt.',
    // Seit build 267 füllt ApplyChanges kein Token mehr nach (Store-Richtlinie 13)
    'A new access gets a token of 64 hex characters, in the form and with HAGT_AddAccess; a token set by script needs at least 24 characters.' => 'Ein neuer Zugang bekommt ein Token aus 64 Hex-Zeichen, im Formular und mit HAGT_AddAccess; ein per Skript gesetztes Token braucht mindestens 24 Zeichen.',
    'Room names are the words the user speaks (Küche, Bad oben), without technical additions.'                                                      => 'Raumnamen sind die Wörter, die der Anwender spricht (Küche, Bad oben), ohne technische Zusätze.',
    // Zähler mit „gemessen von“ (B82, 17.10.2026)
    'water_leak, temperature, humidity, air_quality, measurement, meter, camera.' => 'water_leak, temperature, humidity, air_quality, measurement, meter, camera.',
    // Kamera (B102, 10.11.2026)
    'Name, Token, DefaultRoom, ReadOnly, InPath, Images.' => 'Name, Token, DefaultRoom, ReadOnly, InPath, Images.',
    'Images lets an access fetch the still images of released cameras with show_camera, also with ReadOnly; the user sets it in the form, HAGT_AddAccess creates accesses without it. Without Images get_state still names the cameras.' => 'Mit Images darf ein Zugang die Standbilder freigegebener Kameras mit show_camera abrufen, auch mit ReadOnly; der Anwender setzt es im Formular, HAGT_AddAccess legt Zugänge ohne es an. Ohne Images nennt get_state die Kameras trotzdem.',
    'The type camera needs ImageMediaID, a media object of type image that holds a still image (for example the image of an Image Grabber); a stream does not count. The answers name when the image was taken, the module does not refresh it.' => 'Der Typ camera braucht ImageMediaID, ein Medienobjekt vom Typ Bild mit einem Standbild (etwa das Bild eines Image Grabber); ein Stream zählt nicht. Die Antworten nennen, von wann das Bild ist, das Modul frischt es nicht auf.',
    'The type meter (a sub-distribution, wallbox or flat meter) needs EnergyVariableID and never counts in a device total. MeteredBy is the EnergyVariableID of the meter above a device or meter (0 = none); the answers name per meter what is measured below it and the rest.' => 'Der Typ meter (Unterverteilung, Wallbox, Wohnungszähler) braucht EnergyVariableID und zählt nie in einer Gerätesumme. MeteredBy ist die EnergyVariableID des Zählers über einem Gerät oder Zähler (0 = keiner); die Antworten nennen je Zähler, was darunter gemessen ist, und den Rest.',
    // Raum als Auswahl der Raumliste (B75, Burkhard 13.10.2026)
    'The Room of a device is a room of the room list or empty; the form names rooms that are missing there.' => 'Der Raum eines Geräts ist ein Raum der Raumliste oder leer; das Formular nennt Räume, die dort fehlen.',
    'The fields of each type (volume, mode, fan and others) are named by HAGT_UIDeviceForm(int $InstanceID, string $Type, string $Room, int $MeteredBy); \'\' and 0 are enough for Room and MeteredBy.'                           => 'Die Felder je Typ (Lautstärke, Modus, Lüfter und andere) nennt HAGT_UIDeviceForm(int $InstanceID, string $Type, string $Room, int $MeteredBy); für Room und MeteredBy genügen \'\' und 0.',
    // Prompttest an der Testbox 22.10.2026: volle Signatur, Feldnamen als Schlüssel, Abgrenzung der Messwerte, Einheit der Wärme
    'HAGT_UISourceForm(int $InstanceID, string $Type, int $PowerOut) names the fields of each type; 0 is enough for PowerOut.' => 'Die Felder je Art nennt HAGT_UISourceForm(int $InstanceID, string $Type, int $PowerOut); für PowerOut genügt 0.',
    'The name of each field is its key in the rows of Devices (for example PowerVariableID, EnergyVariableID, MeteredBy).' => 'Der Name jedes Felds ist sein Schlüssel in den Zeilen von Devices (etwa PowerVariableID, EnergyVariableID, MeteredBy).',
    // seit 13.11.2026 mit dem Raumklima davor und der Temperatur von Geräten und Anlagen dahinter
    'air_quality is for CO2, VOC, particulate matter and air quality indices, measurement for every other value such as brightness or pressure, and for the temperature' => 'air_quality ist für CO2, VOC, Feinstaub und Luftqualitätsindizes, measurement für alle anderen Werte wie Helligkeit oder Luftdruck und für die Temperatur',
    // Prompttest am nuc 22.10.2026: Pflichtfelder je Typ, fehlende Schlüssel, Aliase, Einheiten, Melder mit Zahl
    'Each type needs at least one of these fields: light StateVariableID or LevelVariableID, blind LevelVariableID, window StateVariableID or LevelVariableID, thermostat SetpointVariableID, appliance StateVariableID or PowerVariableID, media StateVariableID, PlaybackVariableID or VolumeVariableID, humidifier StateVariableID or SetpointVariableID, fan StateVariableID or FanVariableID, meter EnergyVariableID, camera ImageMediaID, all other types StateVariableID; an ID of 0 or 1 means not set. A missing key counts as 0; the columns ending in Label are filled by the form, a script may leave them out.' => 'Jeder Typ braucht mindestens eines dieser Felder: light StateVariableID oder LevelVariableID, blind LevelVariableID, window StateVariableID oder LevelVariableID, thermostat SetpointVariableID, appliance StateVariableID oder PowerVariableID, media StateVariableID, PlaybackVariableID oder VolumeVariableID, humidifier StateVariableID oder SetpointVariableID, fan StateVariableID oder FanVariableID, meter EnergyVariableID, camera ImageMediaID, alle anderen Typen StateVariableID; eine ID von 0 oder 1 bedeutet nicht gesetzt. Ein fehlender Schlüssel zählt als 0; die Spalten, die auf Label enden, füllt das Formular, ein Skript kann sie weglassen.',
    'Room names are the words the user speaks (Küche, Bad oben), without technical additions. Each room name may appear only once; an alias may belong to several rooms, room= then means all of them.' => 'Raumnamen sind die Wörter, die der Anwender spricht (Küche, Bad oben), ohne technische Zusätze. Jeder Raumname darf nur einmal vorkommen; ein Alias darf zu mehreren Räumen gehören, room= meint dann alle.',
    'Power, also a heat output, counts in mW, W, kW or MW (without a unit W); energy meters and heat meters count in mWh, Wh, kWh or MWh (without a unit kWh) and are archived as counters. Any other unit does not count.' => 'Leistung, auch eine Wärmeleistung, zählt in mW, W, kW oder MW (ohne Einheit W); Energie- und Wärmezähler zählen in mWh, Wh, kWh oder MWh (ohne Einheit kWh) und sind als Zähler archiviert. Eine andere Einheit zählt nicht.',
    'For every blind HAGT_RunSelfTest shows which value counts as open; if open and closed are swapped, set Invert. window, door, presence and water_leak count as active (open, detected) when the value is true or above 0, with Invert only when it is false or 0; a window contact with 0 closed, 1 tilted and 2 open thus counts as open from 1.' => 'Für jeden Rollladen zeigt HAGT_RunSelfTest, welcher Wert als offen gilt; sind offen und geschlossen vertauscht, Invert setzen. window, door, presence und water_leak gelten als aktiv (offen, erkannt), wenn der Wert true oder über 0 ist, mit Invert nur bei false oder 0; ein Fensterkontakt mit 0 zu, 1 gekippt und 2 offen gilt also ab 1 als offen.',
    'For every blind HAGT_RunSelfTest shows which value counts as open; if open and closed are swapped, set Invert.'                                 => 'Für jeden Rollladen zeigt HAGT_RunSelfTest, welcher Wert als offen gilt; sind offen und geschlossen vertauscht, Invert setzen.',
    // Einrichtungs-Blindtest 12.10.2026 (Backlog B58, B59)
    'The volume counts in percent of the range of the variable, also for a range in dB (-80 to 18 dB: 50 % = -31 dB), and is sent in the step size of the variable.' => 'Die Lautstärke zählt in Prozent des Bereichs der Variable, auch bei einem Bereich in dB (-80 bis 18 dB: 50 % = -31 dB), und wird in der Schrittweite der Variable gesendet.',
    'HAGT_GetAddresses(int $InstanceID, string $AccessName): string names the addresses of an access (empty name = all accesses) with <token> as a placeholder; no script function returns a token.' => 'HAGT_GetAddresses(int $InstanceID, string $AccessName): string nennt die Adressen eines Zugangs (leerer Name = alle Zugänge) mit <token> als Platzhalter; keine Skriptfunktion gibt ein Token heraus.',
    // Prompttest eines Testers 22.10.2026: kein Typ für Rauchmelder, Einheit „ct“ des Strompreises, ChatGPT fehlte
    'A smoke detector is measurement.' => 'Ein Rauchmelder ist measurement.',
    // Review des Einrichtungsauftrags 22.10.2026: Sichern ohne Tokens, Speichern mit voller Signatur
    'HAGT_ExportConfiguration(int $InstanceID): string returns all properties as JSON, lists as lists and every token as <token> (an empty token stays empty); no other function reads Accesses without tokens.' => 'HAGT_ExportConfiguration(int $InstanceID): string liefert alle Properties als JSON, Listen als Liste und jedes Token als <token> (ein leeres Token bleibt leer); keine andere Funktion liest Accesses ohne Tokens.',
    'Properties are written with IPS_SetProperty(int $InstanceID, string $Name, mixed $Value), a list as JSON text, and take effect with IPS_ApplyChanges(int $InstanceID).' => 'Properties schreibt IPS_SetProperty(int $InstanceID, string $Name, mixed $Value), eine Liste als JSON-Text, wirksam werden sie mit IPS_ApplyChanges(int $InstanceID).',
    // Store-Richtlinie 13 (28.10.2026): ApplyChanges füllt kein Token mehr nach
    'HAGT_AddAccess(int $InstanceID, string $Name, bool $ReadOnly, bool $InPath, string $DefaultRoom): string adds an access with a new token and applies it. A script that does not know the tokens adds accesses this way and never writes Accesses itself.' => 'HAGT_AddAccess(int $InstanceID, string $Name, bool $ReadOnly, bool $InPath, string $DefaultRoom): string legt einen Zugang mit neuem Token an und übernimmt ihn. Ein Skript, das die Tokens nicht kennt, legt Zugänge so an und schreibt Accesses nie selbst.',
    // Prompttest 23.10.2026: Neben „ct/kWh“ blieb offen, ob die Einheit „ct“ allein genügt
    'PriceVariableID (electricity price, archived, in ct/kWh or €/kWh; a suffix containing ct or Cent means cents, ct alone is enough, with € or EUR euros; without one of them there are no costs)' => 'PriceVariableID (Strompreis, archiviert, in ct/kWh oder €/kWh; ein Suffix, das ct oder Cent enthält, bedeutet Cent, ct allein genügt, mit € oder EUR Euro; ohne eines davon gibt es keine Kosten)',
    'Other assistants such as ChatGPT, Codex or Claude Code use their own token, in the header or with InPath in the address.' => 'Andere Assistenten wie ChatGPT, Codex oder Claude Code nutzen ihr eigenes Token, im Header oder mit InPath in der Adresse.',
    // nuc 26.10.2026: Vaillant über ebusd zählt als Ertrag nur den Umweltertrag
    'HeatIsYield true if both count only the environmental yield without the electricity (Vaillant over ebusd: energy yield, yield power); the module then adds the electricity' => 'HeatIsYield true, wenn beide nur den Umweltertrag ohne den Strom zählen (Vaillant über ebusd: Energieertrag, Ertragsleistung); das Modul rechnet dann den Strom dazu',
] as $en => $de) {
    pruefe(str_contains($hinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($hinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
// Seit build 268 sind die alten Felder der Bilanz keine Properties mehr; ein Skript, das sie setzt, liefe ins Leere.
pruefe(!str_contains($hinweis, 'GridImportVariableID') && !str_contains($hinweisDe, 'GridImportVariableID'), 'der Hinweistext nennt die alten Felder der Bilanz nicht mehr');
// Der Einrichtungsauftrag in beiden Fassungen (Review 22.10.2026): Modul-GUID statt Suche, Sichern und Prüfen über
// ExportConfiguration statt IPS_GetProperty (gab die Tokens aus), Speichern mit voller Signatur
foreach (['EINRICHTUNG.md', 'EINRICHTUNG.en.md'] as $datei) {
    $auftrag = (string)file_get_contents(dirname(__DIR__) . '/' . $datei);
    foreach ([HomeAgentHarness::MODULE_ID, 'HAGT_ExportConfiguration(<', 'HAGT_AddAccess(<', 'IPS_SetProperty(<', 'IPS_ApplyChanges(<', 'IPS_GetInstanceListByModuleID('] as $muss) {
        pruefe(str_contains($auftrag, $muss), $datei . ' nennt ' . $muss);
    }
    foreach (['IPS_GetProperty', 'IPS_GetConfiguration(', 'with ReadOnly. ', 'mit ReadOnly. ', 'Küche EG', 'ground floor" and', ' zunächst.', ' at first.'] as $nicht) {
        pruefe(!str_contains($auftrag, $nicht), $datei . ' enthält nicht mehr: ' . $nicht);
    }
    // Prompttest 23.10.2026 (ChatGPT, neue Instanz): Vorrang der Vorlagen, Zeitstempel bei doppelter Anbindung, Gerät ohne
    // Raum und unklares „gemessen von“ als offene Frage
    $muster = $datei === 'EINRICHTUNG.md'
        ? ['aus Schritt 0 übernommen ist, geht vor', 'VariableUpdated', 'nicht mit leerem Raum', 'welcher Zähler über ihm misst (MeteredBy)']
        : ['taken over in step 0 comes first', 'VariableUpdated', 'do not add it with an empty', 'which meter measures above it (MeteredBy)'];
    // Prompttest 25.10.2026 (Qwen über Open WebUI): Modul-ID der Alexa-Instanz und woran eine Variable mit Aktion zu
    // erkennen ist
    $muster[] = AlexaImport::MODULE_ID;
    $muster[] = $datei === 'EINRICHTUNG.md' ? 'HasAction(<VariablenID>)' : 'HasAction(<VariableID>)';
    // Prompttest 25.10.2026 (Qwen mit open-terminal): Das Modell riet Funktionsnamen und hielt Fehlerantworten für Daten
    $muster[] = $datei === 'EINRICHTUNG.md' ? 'https://www.symcon.de/de/llms/function-index.md' : 'https://www.symcon.de/en/llms/function-index.md';
    $muster[] = $datei === 'EINRICHTUNG.md' ? 'Eine Antwort mit „error“ ist ein Fehler' : 'An answer with "error" is an error';
    // Prompttest 25.10.2026 (doctee, zwei Standorte): Hauptzähler nur in Sources, je Standort mit eigener Bilanz eine Instanz
    $muster[] = $datei === 'EINRICHTUNG.md' ? 'Der Zähler am Netzanschluss gehört nur in Sources' : 'The meter at the grid connection belongs only in Sources';
    $muster[] = $datei === 'EINRICHTUNG.md' ? 'mehrere Standorte mit eigener Energiebilanz' : 'several sites with their own energy balance';
    // Burkhard 12.11.2026: Der Auftrag schlägt auch die Messwerte der Heizungsanlage vor (Vorlauf, Rücklauf, Heizkurve …),
    // mit Deckel, weil ein Regler am eBUS leicht 80 Variablen hat
    array_push($muster, ...($datei === 'EINRICHTUNG.md'
        ? ['Messwerte der Heizungsanlage', 'Warmwasserspeicher mit Ist- und Solltemperatur als thermostat',
            'mehr als etwa zwölf Messwerte einer Heizungsanlage', 'Messwerte der Heizung als eigenen Block']
        : ['Measurements of the heating system', 'hot water tank with actual and target temperature as thermostat',
            'more than about twelve measurements of a heating system', 'measurements of the heating as a separate block']));
    // Probelauf am nuc 12.11.2026 (frischer Agent, nur der Auftrag): Speicher war doppelt geregelt, „die archivierte“
    // entschied nie (alle archiviert), ReadOnly des Speichers, Betriebsart oder Status, Raum und eigene Fühler blieben offen
    array_push($muster, ...($datei === 'EINRICHTUNG.md'
        ? ['wähl eine und nenne die anderen in der Tabelle', 'als thermostat mit ReadOnly',
            'je Heizkreis und fürs Warmwasser die Betriebsart', 'Raum ist der des Wärmeerzeugers', 'Eigene Fühler an Vor- und Rücklauf']
        : ['choose one and name the others in the table', 'as thermostat with ReadOnly',
            'for each heating circuit and for hot water the operating mode', 'The room is that of the heat generator',
            'Separate sensors on flow and return']));
    // Blindtest am nuc 12.11.2026: Der Auftrag legte Vorlauf, Strangfühler und Kühlgeräte als temperature in den Keller,
    // „Wie warm ist es im Keller?“ lieferte danach 17 Zeilen. temperature und humidity sind das Klima des Raums, die
    // Temperatur eines Geräts oder einer Anlage ist measurement (Burkhard 13.11.2026).
    array_push($muster, ...($datei === 'EINRICHTUNG.md'
        ? ['Das Klima der Räume steht in der Raumliste', 'Die Temperatur eines Geräts oder einer Anlage',
            'alle als measurement', 'ohne Solltemperatur als measurement', 'schlag die Änderung vor']
        : ['The climate of the rooms goes into the room list', 'The temperature of a device or system',
            'all as measurement', 'without a target temperature as measurement', 'propose the change']));
    foreach ($datei === 'EINRICHTUNG.md' ? ['Vorlauf-Soll als temperature', 'ohne Solltemperatur als temperature'] : ['flow setpoint as temperature', 'without a target temperature as temperature'] as $nicht) {
        pruefe(!str_contains((string)preg_replace('/\s+/', ' ', $auftrag), $nicht), $datei . ' trägt keine technische Temperatur mehr als temperature ein: ' . $nicht);
    }
    // Probelauf 12.11.2026: Wie man „archiviert“ feststellt, stand nirgends (Index der Modulfunktionen, Modul-ID des
    // Archivs, Aggregationstyp laut Doku AC_GetAggregationType); über JSON-RPC kam das Formular englisch
    array_push($muster, 'function-index-modules.md', '{43192F0B-135B-4CE7-A0A7-1475603F3060}', 'Hint for scripts and AI assistants', ...($datei === 'EINRICHTUNG.md'
        ? ['AC_GetAggregationVariables(<ArchivID>, false)', 'AggregationType (0 Standard, 1 Zähler)']
        : ['AC_GetAggregationVariables(<ArchiveID>, false)', 'AggregationType (0 standard, 1 counter)']));
    $doppelt = $datei === 'EINRICHTUNG.md' ? 'und Speichertemperatur als temperature' : 'and tank temperature as temperature';
    pruefe(!str_contains((string)preg_replace('/\s+/', ' ', $auftrag), $doppelt), $datei . ' regelt den Speicher nicht mehr doppelt');
    foreach ($muster as $muss) {
        pruefe(str_contains(preg_replace('/\s+/', ' ', $auftrag), $muss), $datei . ' nennt ' . $muss);
    }
    // Was der Anwender vor dem Absenden ändert, steht als eine Zeile ganz oben (Burkhard 22.10.2026: „die Stellen findet
    // man nur schwer“); nach den Assistenten fragt der Agent selbst.
    $marke = $datei === 'EINRICHTUNG.md' ? 'ZUGANGSDATEI' : 'CREDENTIALS_FILE';
    $kopf = $datei === 'EINRICHTUNG.md' ? 'Richte in Symcon' : 'Set up the module';
    $block = '';
    // der Auftrag ist der Codeblock, in dem der Kopfsatz steht, nicht die Beispiele der curl-Datei davor
    foreach (explode("\n```\n", $auftrag) as $teil) {
        if (str_contains($teil, $kopf)) {
            $block = "```\n" . $teil;
        }
    }
    pruefe(str_starts_with($block, "```\n") && str_contains(explode("\n", $block)[2] ?? '', $marke . ' = '), $datei . ': die Angabe steht in der zweiten Zeile des Auftrags: ' . (explode("\n", $block)[2] ?? ''));
    pruefe(substr_count($block, $marke) >= 3, $datei . ': der Auftrag nutzt ' . $marke . ' statt eines Platzhalters in Klammern');
    foreach (['<Pfad zur Datei', '<path to the file', '<Assistenten', '<assistants'] as $nicht) {
        pruefe(!str_contains($block, $nicht), $datei . ': kein Platzhalter mehr für den Anwender: ' . $nicht);
    }
}
pruefe(!str_contains($hinweis, 'the Claude app (custom connector without sign-in) only work with InPath'),'der Hinweistext schickt die Claude-App nicht mehr auf den Weg mit Token in der Adresse');

// Der Selbsttest nennt je Rollladen die Richtung und woher sie stammt
pruefe(str_contains($m->RunSelfTest(), 'Blind Rollo (Küche): open at 0, closed at 100 (default: the smallest value is open)'), 'Selbsttest nennt die Richtung des Rollladens: ' . $m->RunSelfTest());
pruefe(str_contains($m->QueryState('', 'blind', '', false), 'Küche | Rollo | blind | open'), 'QueryState rechnet die Position selbst: ' . $m->QueryState('', 'blind', '', false));
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rolloHm, 'Invert' => false],
    ['Room' => 'Bad', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rolloDarstellung, 'Invert' => true],
    ['Room' => 'Flur', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $licht, 'Invert' => false],
    ['Room' => 'Wohnzimmer', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $haRollo, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Blind Rollo (Wohnzimmer): open at 100, closed at 0 (from the module Home Assistant)'), 'Richtung aus dem Modul des Geräts: ' . $test);
pruefe(str_contains($test, 'Blind Rollo (Küche): open at 1, closed at 0 (from the profile name Rollladen.Reversed)'), 'Richtung aus dem Profilnamen: ' . $test);
pruefe(str_contains($test, 'Blind Rollo (Bad): open at 0, closed at 100 (from the blind presentation, reversed by the checkbox)'), 'Richtung aus der Darstellung, vom Haken umgekehrt: ' . $test);
pruefe(str_contains($test, 'Note: blind Rollo (Flur) has no known value range, the assistant cannot set it'), 'Rollladen ohne Bereich wird benannt: ' . $test);
// Den Anzeigetext der Darstellung Rollladen kann der Stub nicht bilden (GetValueFormatted wirft dort),
// abgefragt wird deshalb nur der Rollladen mit Legacy-Profil. Die Darstellung prüft check-switch.php.
$text = $m->QueryState('Küche', 'blind', '', false);
pruefe(str_contains($text, 'Küche | Rollo | blind | closed'), 'Rohwert 0 heißt bei einem Profil mit .Reversed geschlossen: ' . $text);

/* --- Bearbeitungsdialog je Typ ------------------------------------------------------------ */

$formular = json_decode($m->GetConfigurationForm(), true);
$geraete = array_values(array_filter(flach($formular['elements']), static fn ($e) => ($e['name'] ?? '') === 'Devices'))[0];
$spalten = array_column($geraete['columns'], 'name');
pruefe(in_array('StateVariableID', $spalten, true) && in_array('LevelVariableID', $spalten, true) && in_array('ReadOnly', $spalten, true) && !in_array('VariableID', $spalten, true), 'Spalten der Liste im neuen Format: ' . implode(', ', $spalten));
pruefe(($geraete['form'] ?? null) === "return json_decode(HAGT_UIDeviceForm(\$id, \$Devices['Type'] ?? 'light', \$Devices['Room'] ?? '', \$Devices['MeteredBy'] ?? 0), true);", 'die Liste erzeugt ihren Dialog je Zeile über das Modul, mit Raum und Zähler der Zeile: ' . json_encode($geraete['form'] ?? null));
pruefe(in_array('MeteredBy', $spalten, true), 'die Liste speichert „gemessen von“ (B82): ' . implode(', ', $spalten));
// Raum als Auswahl (B75): keine Hilfsspalte mehr, der Raum der Zeile ist der Wert der Auswahl
pruefe(!in_array('RoomChoice', $spalten, true), 'keine Spalte RoomChoice: ' . implode(', ', $spalten));
// Burkhard, 10.10.2026: Endpunkt mit Zugängen, Räume, Geräte, Szenen und Energiebilanz je einzeln aufklappbar
$oben = $formular['elements'];
$bereiche = array_values(array_filter($oben, static fn (array $e): bool => ($e['type'] ?? '') === 'ExpansionPanel'));
$inhalt = array_map(static fn (array $b): array => array_values(array_filter(array_column($b['items'], 'name'))), $bereiche);
pruefe(count($bereiche) === 7 && $inhalt[0] === ['Accesses', 'DefaultRoomsUnknown', 'ConnectHeading', 'PanelClaude', 'PanelHA', 'PanelOther'] && $inhalt[1] === ['Rooms'] && $inhalt[2] === ['RoomsMissing', 'Devices'] && $inhalt[3] === ['Scenes'] && in_array('Sources', array_column(flach($bereiche[4]['items']), 'name'), true) && $inhalt[5] === ['WeatherInstanceID'] && in_array('Problems', array_column(flach($bereiche[6]['items']), 'name'), true), 'sieben Bereiche in dieser Reihenfolge, zuletzt „Was nicht geklappt hat“: ' . json_encode($inhalt));
pruefe(array_values(array_filter(array_column(array_filter($oben, static fn (array $e): bool => ($e['type'] ?? '') !== 'ExpansionPanel'), 'name'))) === [], 'oben steht außer den Bereichen nur Erklärtext, kein Feld: ' . json_encode(array_column($oben, 'name')));
// Burkhard, 10.10.2026: einheitlich zugeklappt, und jeder Bereich merkt sich seinen Zustand
$zustand = static fn (): array => array_map(static fn (array $b): bool => ($b['expanded'] ?? false) === true, array_values(array_filter(json_decode($m->GetConfigurationForm(), true)['elements'], static fn (array $e): bool => ($e['type'] ?? '') === 'ExpansionPanel')));
pruefe($zustand() === [false, false, false, false, false, false, false], 'anfangs sind alle Bereiche zu, auch mit leerer Liste: ' . json_encode($zustand()));
pruefe(array_map(static fn (array $b): string => $b['onClick'] ?? '', $bereiche) === array_map(static fn (string $n): string => "HAGT_UITogglePanel(\$id, '$n');", ['PanelAccesses', 'PanelRooms', 'PanelDevices', 'PanelScenes', 'PanelBalance', 'PanelWeather', 'PanelTrouble']), 'jeder Bereich meldet das Auf- und Zuklappen: ' . json_encode(array_column($bereiche, 'onClick')));
oderNull(static fn () => $m->UITogglePanel('PanelDevices'));
pruefe($zustand() === [false, false, true, false, false, false, false], 'nach dem Aufklappen bleibt „Geräte“ beim nächsten Öffnen auf: ' . json_encode($zustand()));
oderNull(static fn () => $m->UITogglePanel('PanelDevices'));
oderNull(static fn () => $m->UITogglePanel('Unbekannt'));
pruefe($zustand() === [false, false, false, false, false, false, false], 'nach dem Zuklappen wieder zu, ein unbekannter Name ändert nichts: ' . json_encode($zustand()));

// Unterbereiche in „Endpunkt und Zugänge“: je Assistent ein aufklappbarer Bereich, der sich seinen Zustand merkt
$unter = array_column(array_values(array_filter($bereiche[0]['items'], static fn (array $e): bool => ($e['type'] ?? '') === 'ExpansionPanel')), null, 'name');
pruefe(array_keys($unter) === ['PanelClaude', 'PanelHA', 'PanelOther'], 'drei Unterbereiche für Claude-App, Home Assistant und andere Assistenten: ' . json_encode(array_keys($unter)));
pruefe(array_values(array_filter(array_column($unter['PanelClaude']['items'] ?? [], 'name'))) === ['ClaudeStep1', 'ClaudeNoConnect', 'ClaudeConnectDown', 'PairingRow', 'ClaudeStep2', 'OAuthClients'], 'Claude-App: Schritte und gekoppelte Assistenten: ' . json_encode(array_column($unter['PanelClaude']['items'] ?? [], 'name')));
$kopplungen = array_values(array_filter($unter['PanelClaude']['items'] ?? [], static fn (array $e): bool => ($e['name'] ?? '') === 'OAuthClients'))[0] ?? [];
pruefe(array_column($kopplungen['columns'] ?? [], 'name') === ['Client', 'Access', 'Paired', 'Used', 'Expires', 'Family', 'Revoke'], 'Kopplungen mit „Zuletzt benutzt“ statt „Zuletzt erneuert“: ' . json_encode(array_column($kopplungen['columns'] ?? [], 'name')));
pruefe(array_values(array_filter(array_column($unter['PanelHA']['items'] ?? [], 'name'))) === ['HAText', 'AddressRow'], 'Home Assistant: Text und Adresse anzeigen');
pruefe(array_values(array_filter(array_column($unter['PanelOther']['items'] ?? [], 'name'))) === ['Endpoint', 'OtherText', 'TokenRow'], 'Andere Assistenten: Endpunkt, Text, Token anzeigen');
pruefe(array_map(static fn (array $b): string => $b['onClick'] ?? '', array_values($unter)) === ["HAGT_UITogglePanel(\$id, 'PanelClaude');", "HAGT_UITogglePanel(\$id, 'PanelHA');", "HAGT_UITogglePanel(\$id, 'PanelOther');"], 'jeder Unterbereich meldet das Auf- und Zuklappen');
$unterZustand = static function () use ($m): array {
    $zugaenge = array_values(array_filter(json_decode($m->GetConfigurationForm(), true)['elements'], static fn (array $e): bool => ($e['name'] ?? '') === 'PanelAccesses'))[0];
    return array_map(static fn (array $b): bool => ($b['expanded'] ?? false) === true, array_values(array_filter($zugaenge['items'], static fn (array $e): bool => ($e['type'] ?? '') === 'ExpansionPanel')));
};
pruefe($unterZustand() === [false, false, false], 'die Unterbereiche sind anfangs zu');
oderNull(static fn () => $m->UITogglePanel('PanelHA'));
pruefe($unterZustand() === [false, true, false], 'aufgeklappt bleibt „Home Assistant verbinden“ beim nächsten Öffnen auf: ' . json_encode($unterZustand()));
oderNull(static fn () => $m->UITogglePanel('PanelHA'));

$de = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true, 512, JSON_THROW_ON_ERROR)['translations']['de'];
$dialogFehler = [];
$ohneUebersetzung = [];
$felder = [];
foreach (DeviceIndex::TYPES as $typ => $woerter) {
    $dialog = json_decode((string)oderNull(static fn () => $m->UIDeviceForm($typ)), true);
    if (!is_array($dialog)) {
        $dialogFehler[] = $typ . ': kein gültiges JSON';
        continue;
    }
    // Die drei Ventile stehen nebeneinander in einer Zeile (B101, Burkhard 25.10.2026)
    $felder[$typ] = array_column(flach($dialog), null, 'name');
    if (array_keys($felder[$typ]) !== ['Room', 'Name', 'Aliases', 'Type', 'StateVariableID', 'StateLabel', 'OperationVariableID', 'OperationLabel', 'RemainingVariableID', 'RemainingLabel', 'ImageMediaID', 'ImageLabel', 'HumidityVariableID', 'HumidityLabel', 'SetpointVariableID', 'SetpointLabel', 'SwitchVariableID', 'SwitchLabel', 'ModeVariableID', 'ModeLabel', 'FanVariableID', 'FanLabel', 'ValveRow', 'ValveVariableID', 'Valve2VariableID', 'Valve3VariableID', 'ValveLabel', 'Valve2Label', 'Valve3Label', 'ColorTempVariableID', 'ColorTempLabel', 'ColorVariableID', 'ColorLabel', 'PlaybackVariableID', 'PlaybackLabel', 'VolumeVariableID', 'VolumeLabel', 'MuteVariableID', 'MuteLabel', 'TitleVariableID', 'TitleLabel', 'ArtistVariableID', 'ArtistLabel', 'LevelVariableID', 'LevelLabel', 'SlatsVariableID', 'SlatsLabel', 'MovingVariableID', 'MovingLabel', 'StopVariableID', 'StopLabel', 'PowerVariableID', 'PowerLabel', 'EnergyVariableID', 'EnergyLabel', 'HeatVariableID', 'HeatLabel', 'HeatPowerVariableID', 'HeatPowerLabel', 'InsideVariableID', 'InsideLabel', 'HeatIsYield', 'MeteredBy', 'Invert', 'SlatsInvert', 'Tilt', 'ReadOnly']) {
        $dialogFehler[] = $typ . ': Felder ' . implode(', ', array_keys($felder[$typ]));
        continue;
    }
    $rollenDesTyps = DeviceIndex::TYPE_ROLES[$typ]['roles'];
    foreach (DeviceIndex::ROLES as $rolle => $schluessel) {
        if ($felder[$typ][$schluessel]['visible'] !== in_array($rolle, $rollenDesTyps, true)) {
            $dialogFehler[] = $typ . ': Sichtbarkeit von ' . $schluessel;
        }
    }
    // „gemessen von“ (B82) bei jedem Typ mit Leistung oder Zähler, auch beim Zähler selbst
    if (($felder[$typ]['MeteredBy']['visible'] ?? null) !== (array_intersect(['energy', 'power'], $rollenDesTyps) !== [])) {
        $dialogFehler[] = $typ . ': Sichtbarkeit von MeteredBy';
    }
    if ($felder[$typ]['Invert']['visible'] !== ($woerter !== null || $typ === 'blind')) {
        $dialogFehler[] = $typ . ': Sichtbarkeit von Invert';
    }
    if ($felder[$typ]['ReadOnly']['visible'] !== (in_array($typ, DeviceIndex::CONTROLLABLE, true) || $typ === 'window')) {
        $dialogFehler[] = $typ . ': Sichtbarkeit von ReadOnly';
    }
    foreach ($dialog as $element) {
        // Die Einträge der Raum- und Zählerauswahl sind Räume und Zähler des Anwenders, kein Text des Moduls
        foreach (array_merge([$element['caption'] ?? ''], in_array($element['name'] ?? '', ['Room', 'MeteredBy'], true) ? [] : array_column($element['options'] ?? [], 'caption')) as $beschriftung) {
            if ($beschriftung !== '' && !isset($de[$beschriftung])) {
                $ohneUebersetzung[] = $beschriftung;
            }
        }
    }
}
pruefe($dialogFehler === [] && count($felder) === count(DeviceIndex::TYPES), 'Dialog für jeden Typ: gültiges JSON, alle Felder, nur die Fähigkeiten des Typs sichtbar: ' . implode('; ', $dialogFehler));
pruefe($ohneUebersetzung === [] && $felder !== [], 'jede Beschriftung der Dialoge hat eine deutsche Übersetzung, es fehlen: ' . implode(' / ', array_unique($ohneUebersetzung)));
pruefe(($felder['light']['StateVariableID']['caption'] ?? '') === 'Switching state' && ($felder['light']['LevelVariableID']['caption'] ?? '') === 'Brightness', 'Licht: Schaltzustand und Helligkeit');
pruefe(($felder['blind']['LevelVariableID']['caption'] ?? '') === 'Position' && ($felder['blind']['Invert']['caption'] ?? '') === 'Reverse direction (if open and closed are swapped)', 'Rollladen: Position, Richtung umkehren');
pruefe(($felder['window']['StateVariableID']['caption'] ?? '') === 'Contact' && ($felder['window']['Invert']['caption'] ?? '') === 'Inverted (the variable reports "on" or a number above 0 when it is closed)', 'Fenster: Kontakt, Umkehr');
pruefe(($felder['temperature']['StateVariableID']['caption'] ?? '') === 'Measured value', 'Messwert');
pruefe(($felder['socket']['Invert']['caption'] ?? '') === 'Inverted (the variable reports "on" when the device is off)', 'Steckdose: Umkehr');
pruefe(array_column($felder['light']['Type']['options'] ?? [], 'value') === array_keys(DeviceIndex::TYPES), 'die Typauswahl nennt alle Typen');
pruefe(($felder['light']['Type']['onChange'] ?? '') === 'HAGT_UIDeviceChanged($id, $Type, $StateVariableID, $LevelVariableID, $MovingVariableID, $PowerVariableID, $EnergyVariableID, $StopVariableID, $SetpointVariableID, $ColorTempVariableID, $ColorVariableID, $PlaybackVariableID, $VolumeVariableID, $MuteVariableID, $TitleVariableID, $ArtistVariableID, $HumidityVariableID, $ModeVariableID, $FanVariableID, $HeatVariableID, $HeatPowerVariableID, $ValveVariableID, $Valve2VariableID, $Valve3VariableID, $ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);', 'ein Typwechsel im Dialog ruft das Modul');
pruefe(($felder['blind']['MovingVariableID']['visible'] ?? false) === true && ($felder['blind']['MovingVariableID']['caption'] ?? '') === 'Moving state' && ($felder['blind']['MovingVariableID']['type'] ?? '') === 'SelectVariable', 'Rollladen: wahlweise ein Fahrstatus');
pruefe(($felder['light']['MovingVariableID']['visible'] ?? true) === false, 'beim Licht gibt es keinen Fahrstatus');
// Farbtemperatur (build 57): wahlweise beim Licht, nicht beim Schalter.
pruefe(($felder['light']['ColorTempVariableID']['visible'] ?? false) === true && ($felder['light']['ColorTempVariableID']['caption'] ?? '') === 'Colour temperature' && ($felder['switch']['ColorTempVariableID']['visible'] ?? true) === false, 'Licht: wahlweise Farbtemperatur');
pruefe(($felder['light']['ColorVariableID']['visible'] ?? false) === true && ($felder['light']['ColorVariableID']['caption'] ?? '') === 'Colour' && ($felder['blind']['ColorVariableID']['visible'] ?? true) === false, 'Licht: wahlweise Farbe');
// Mediaplayer (build 60): Ein/Aus, Wiedergabe, Lautstärke, Stumm, Titel und Interpret.
pruefe(array_map(static fn (string $f): string => ($felder['media'][$f]['visible'] ?? false) ? ($felder['media'][$f]['caption'] ?? '') : '', ['StateVariableID', 'PlaybackVariableID', 'VolumeVariableID', 'MuteVariableID', 'TitleVariableID', 'ArtistVariableID']) === ['On/off', 'Playback', 'Volume', 'Mute', 'Title', 'Artist'], 'Mediaplayer: sechs Felder mit eigenen Beschriftungen: ' . json_encode(array_map(static fn (array $f): string => ($f['visible'] ?? false) ? ($f['caption'] ?? '') : '-', $felder['media'] ?? []), JSON_UNESCAPED_UNICODE));
pruefe(($felder['light']['PlaybackVariableID']['visible'] ?? true) === false && ($felder['media']['LevelVariableID']['visible'] ?? true) === false && ($felder['media']['ReadOnly']['visible'] ?? false) === true, 'Wiedergabe nur beim Mediaplayer, dort keine Helligkeit, aber „Nur abfragen“ (steuerbar seit build 61)');
pruefe(($felder['media']['PlaybackVariableID']['onChange'] ?? '') === 'HAGT_UIDeviceChanged($id, $Type, $StateVariableID, $LevelVariableID, $MovingVariableID, $PowerVariableID, $EnergyVariableID, $StopVariableID, $SetpointVariableID, $ColorTempVariableID, $ColorVariableID, $PlaybackVariableID, $VolumeVariableID, $MuteVariableID, $TitleVariableID, $ArtistVariableID, $HumidityVariableID, $ModeVariableID, $FanVariableID, $HeatVariableID, $HeatPowerVariableID, $ValveVariableID, $Valve2VariableID, $Valve3VariableID, $ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);', 'die Wahl der Wiedergabe zieht den Spaltentext nach');
// Luftentfeuchter (build 65): Ein/Aus, Ist-Feuchte, Zielfeuchte.
pruefe(array_map(static fn (string $f): string => ($felder['humidifier'][$f]['visible'] ?? false) ? ($felder['humidifier'][$f]['caption'] ?? '') : '', ['StateVariableID', 'HumidityVariableID', 'SetpointVariableID', 'ModeVariableID', 'FanVariableID']) === ['On/off', 'Current humidity', 'Target humidity', 'Mode', 'Fan speed'], 'Luftentfeuchter: fünf Felder mit eigenen Beschriftungen: ' . json_encode(array_map(static fn (array $f): string => ($f['visible'] ?? false) ? ($f['caption'] ?? '') : '-', $felder['humidifier'] ?? []), JSON_UNESCAPED_UNICODE));
pruefe(($felder['thermostat']['HumidityVariableID']['visible'] ?? true) === false && ($felder['humidifier']['ReadOnly']['visible'] ?? false) === true, 'Ist-Feuchte nur beim Luftentfeuchter, der ist steuerbar');
// Lüftung (build 90): Ein/Aus, Betriebsmodus, Lüfterstufe, wahlweise Leistung und Zähler.
pruefe(array_map(static fn (string $f): string => ($felder['fan'][$f]['visible'] ?? false) ? ($felder['fan'][$f]['caption'] ?? '') : '', ['StateVariableID', 'ModeVariableID', 'FanVariableID', 'HumidityVariableID', 'SetpointVariableID']) === ['On/off', 'Mode', 'Fan speed', '', ''] && ($felder['fan']['ReadOnly']['visible'] ?? false) === true, 'Lüftung: Ein/Aus, Modus und Lüfterstufe, steuerbar: ' . json_encode(array_keys(array_filter($felder['fan'] ?? [], static fn ($e) => $e['visible'] ?? false))));
// Wärmepumpe (B83): Wärmezähler und Wärmeleistung wahlweise beim Gerät, sonst nirgends
pruefe(array_map(static fn (string $f): string => ($felder['appliance'][$f]['visible'] ?? false) ? ($felder['appliance'][$f]['caption'] ?? '') : '', ['HeatVariableID', 'HeatPowerVariableID']) === ['Heat meter (archived as counter)', 'Heat output']
    && ($felder['socket']['HeatVariableID']['visible'] ?? true) === false && ($felder['meter']['HeatVariableID']['visible'] ?? true) === false, 'Gerät: Wärmezähler und Wärmeleistung, nicht bei Steckdose und Zähler');
pruefe(($felder['appliance']['HeatVariableID']['type'] ?? '') === 'SelectVariable' && ($felder['appliance']['HeatPowerVariableID']['onChange'] ?? '') === ($felder['light']['Type']['onChange'] ?? '-'), 'die Wahl der Wärmeleistung zieht den Spaltentext nach');
$m->formUpdates = [];
$waerme = variable(VARIABLETYPE_FLOAT, 23.642);
IPS_SetName($waerme, 'V_Heizen_Summe Wärme');
oderNull(static fn () => $m->UIDeviceChanged('appliance', 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, $waerme));
pruefe(in_array(['HeatLabel', 'value', 'V_Heizen_Summe Wärme'], $m->formUpdates, true) && in_array(['HeatPowerLabel', 'value', '-'], $m->formUpdates, true), 'die Wahl des Wärmezählers zieht den unsichtbaren Text nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$spalten = [];
foreach (flach(json_decode($m->GetConfigurationForm(), true)['elements']) as $element) {
    if (($element['name'] ?? '') === 'Devices') {
        $spalten = array_column($element['columns'], null, 'name');
    }
}
pruefe(isset($spalten['HeatVariableID'], $spalten['HeatLabel'], $spalten['HeatPowerVariableID'], $spalten['HeatPowerLabel']) && ($spalten['HeatVariableID']['add'] ?? null) === 1, 'die Geräteliste hat Spalten für Wärmezähler und Wärmeleistung');
$m->formUpdates = [];
$lautstaerke = variable(VARIABLETYPE_INTEGER, 37);
IPS_SetName($lautstaerke, 'Lautstärke');
oderNull(static fn () => $m->UIDeviceChanged('media', 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, $lautstaerke));
pruefe(in_array(['VolumeLabel', 'value', 'Lautstärke'], $m->formUpdates, true) && in_array(['PlaybackLabel', 'value', '-'], $m->formUpdates, true), 'die Wahl der Lautstärke zieht den unsichtbaren Text nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
pruefe(($felder['window']['LevelVariableID']['visible'] ?? false) === true && ($felder['window']['LevelVariableID']['caption'] ?? '') === 'Drive (opening)' && ($felder['window']['MovingVariableID']['visible'] ?? false) === true, 'Fenster: wahlweise Antrieb und Fahrstatus');
pruefe(($felder['window']['Tilt']['visible'] ?? false) === true && ($felder['window']['Tilt']['caption'] ?? '') === 'Tilt window (fully open means tilted)' && ($felder['blind']['Tilt']['visible'] ?? true) === false, 'Haken „Kippfenster“ nur beim Fenster');
// Umweltertrag (nuc 26.10.2026): nur bei Typen mit Wärme
pruefe(($felder['appliance']['HeatIsYield']['visible'] ?? false) === true && ($felder['appliance']['HeatIsYield']['caption'] ?? '') === 'Heat is the environmental yield (electricity is added)'
    && ($felder['light']['HeatIsYield']['visible'] ?? true) === false && ($felder['meter']['HeatIsYield']['visible'] ?? true) === false, 'Haken „Wärme ist Umweltertrag“ nur beim Gerät mit Wärme');
pruefe(($felder['blind']['MovingVariableID']['onChange'] ?? '') === 'HAGT_UIDeviceChanged($id, $Type, $StateVariableID, $LevelVariableID, $MovingVariableID, $PowerVariableID, $EnergyVariableID, $StopVariableID, $SetpointVariableID, $ColorTempVariableID, $ColorVariableID, $PlaybackVariableID, $VolumeVariableID, $MuteVariableID, $TitleVariableID, $ArtistVariableID, $HumidityVariableID, $ModeVariableID, $FanVariableID, $HeatVariableID, $HeatPowerVariableID, $ValveVariableID, $Valve2VariableID, $Valve3VariableID, $ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);', 'die Wahl des Fahrstatus zieht den Spaltentext nach');
pruefe(($felder['light']['StateVariableID']['type'] ?? '') === 'SelectVariable' && ($felder['light']['LevelVariableID']['type'] ?? '') === 'SelectVariable', 'Fähigkeiten sind Variablenauswahlen');
$fremd = json_decode((string)oderNull(static fn () => $m->UIDeviceForm('herd')), true);
pruefe(is_array($fremd) && array_column(flach($fremd), null, 'name') === ($felder['light'] ?? []), 'unbekannter Typ: Dialog wie für ein Licht');

// Raum im Gerätedialog als Auswahl (B75, Wunsch doctee t/144611 #16, Burkhard 13.10.2026: nur ein angelegter Raum oder
// keiner): „-“ und die Räume der Raumliste. Ein Alias wählt seinen Raum vor. Ein Raum, der in der Raumliste fehlt, bleibt
// als eigener Eintrag stehen (ein Wert ohne Eintrag sperrt das Übernehmen), und das Formular nennt ihn über der Liste.
$rp = IPS\ObjectManager::registerObject(1);
IPS\InstanceManager::createInstance($rp, ['ModuleID' => HomeAgentHarness::MODULE_ID, 'ModuleName' => 'HomeAgent', 'ModuleType' => 3, 'Class' => HomeAgentHarness::class]);
$raumProbe = IPS\InstanceManager::getInstanceInterface($rp);
IPS_SetProperty($rp, 'Rooms', json_encode([['Name' => 'Küche', 'Aliases' => 'Kochen', 'Floor' => ''], ['Name' => 'Bad oben', 'Aliases' => 'Bad_DG', 'Floor' => '']]));
IPS_SetProperty($rp, 'Devices', json_encode([
    ['Room' => 'Wohnzimmer', 'Name' => 'Stehlampe', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 69999, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => 'Bad_DG', 'Name' => 'Spiegel', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 69995, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Ofen', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => 69998, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => 'Küche ', 'Name' => 'Spüle', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => 69997, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => '', 'Name' => 'Ohne Raum', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => 69996, 'LevelVariableID' => 0, 'Invert' => false],
]));
IPS_ApplyChanges($rp);
$raumFeld = static function (string $raum) use ($raumProbe): array {
    $dialog = json_decode((string)oderNull(static fn () => $raumProbe->UIDeviceForm('light', $raum)), true);
    return is_array($dialog) ? $dialog : [];
};
$raumAuswahl = static fn (string $raum): array => array_column($raumFeld($raum), null, 'name')['Room'] ?? [];
$auswahl = $raumAuswahl('Küche');
pruefe(($auswahl['type'] ?? '') === 'Select' && !isset($auswahl['onChange']), 'der Raum ist eine Auswahl: ' . json_encode($auswahl, JSON_UNESCAPED_UNICODE));
pruefe(array_column($auswahl['options'] ?? [], 'value') === ['', 'Bad oben', 'Küche'] && ($auswahl['options'][0]['caption'] ?? '') === '-', 'Einträge: „-“, dann die Räume der Raumliste sortiert: ' . json_encode($auswahl['options'] ?? [], JSON_UNESCAPED_UNICODE));
pruefe(($auswahl['value'] ?? null) === 'Küche', 'vorgewählt der Raum der Zeile');
// Die Konsole füllt den Dialog mit dem Wert der Zeile (Testbox 13.10.2026), eine andere Schreibweise oder ein Alias braucht
// deshalb einen eigenen Eintrag, sonst sperrt die Konsole das Übernehmen; die Beschriftung nennt den Raum dazu
$alias = $raumAuswahl('Kochen');
pruefe(($alias['value'] ?? null) === 'Kochen' && array_column($alias['options'] ?? [], 'caption', 'value')['Kochen'] === 'Kochen (Küche)', 'ein Alias steht als eigener Eintrag mit seinem Raum: ' . json_encode($alias['options'] ?? [], JSON_UNESCAPED_UNICODE));
$schreibweise = $raumAuswahl('küche ');
pruefe(($schreibweise['value'] ?? null) === 'küche ' && in_array('küche ', array_column($schreibweise['options'] ?? [], 'value'), true), 'eine andere Schreibweise bleibt wörtlich als Eintrag: ' . json_encode($schreibweise['options'] ?? [], JSON_UNESCAPED_UNICODE));
pruefe(($raumAuswahl('')['value'] ?? null) === '' && array_column($raumAuswahl('')['options'] ?? [], 'value') === ['', 'Bad oben', 'Küche'], 'ohne Raum steht „-“ da (Burkhard: der Raum darf leer bleiben)');
$fremdRaum = $raumAuswahl('Wohnzimmer');
pruefe(($fremdRaum['value'] ?? null) === 'Wohnzimmer' && array_column($fremdRaum['options'] ?? [], 'value') === ['', 'Bad oben', 'Küche', 'Wohnzimmer'] && str_starts_with((string)(end($fremdRaum['options'])['caption'] ?? ''), 'Wohnzimmer ('), 'ein Raum ohne Eintrag in der Raumliste bleibt als eigener Eintrag mit Hinweis: ' . json_encode($fremdRaum['options'] ?? [], JSON_UNESCAPED_UNICODE));
pruefe(!method_exists($raumProbe, 'UIRoomChosen'), 'UIRoomChosen gibt es nicht mehr');
$raumFormular = array_column(flach(json_decode($raumProbe->GetConfigurationForm(), true)['elements']), null, 'name');
pruefe(!in_array('RoomChoice', array_merge(...array_map('array_keys', $raumFormular['Devices']['values'] ?? [[]])), true), 'die Zeilen tragen kein RoomChoice mehr');
$fehlend = $raumFormular['RoomsMissing'] ?? [];
pruefe(($fehlend['visible'] ?? false) === true && str_contains((string)($fehlend['caption'] ?? ''), 'Wohnzimmer') && !str_contains((string)($fehlend['caption'] ?? ''), 'Küche') && !str_contains((string)($fehlend['caption'] ?? ''), 'Bad'), 'über der Liste stehen die Räume, die in der Raumliste fehlen: ' . ($fehlend['caption'] ?? '–'));
// B97 (Durchsicht des Formulars 24.10.2026): Der Dialog zeigt den eigenen Raum mit „(nicht in der Raumliste)“, der
// Hinweis sagte aber, er biete nur Räume der Raumliste an.
pruefe(str_ends_with((string)($fehlend['caption'] ?? ''), '. In the device dialog they carry the note "not in the room list".'), 'der Hinweis beschreibt den Dialog richtig: ' . ($fehlend['caption'] ?? '–'));
pruefe((json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de']['These rooms of the device list are missing in the room list: %s. In the device dialog they carry the note "not in the room list".'] ?? '') ==='Diese Räume der Geräteliste fehlen in der Raumliste: %s. Im Gerätedialog stehen sie mit dem Zusatz „nicht in der Raumliste“.', 'der Hinweis auf Deutsch');
// Ein Alias zählt als Raum der Raumliste
IPS_SetProperty($rp, 'Devices', json_encode([
    ['Room' => 'Bad_DG', 'Name' => 'Spiegel', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 69995, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => '', 'Name' => 'Ohne Raum', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => 69996, 'LevelVariableID' => 0, 'Invert' => false],
]));
IPS_ApplyChanges($rp);
$raumHinweis = array_column(flach(json_decode($raumProbe->GetConfigurationForm(), true)['elements']), null, 'name')['RoomsMissing'] ?? [];
pruefe(($raumHinweis['visible'] ?? true) === false, 'fehlt keiner, ist der Hinweis unsichtbar: ' . ($raumHinweis['caption'] ?? ''));
IPS_DeleteInstance($rp);

$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('blind', 0, 0));
pruefe(in_array(['StateVariableID', 'visible', false], $m->formUpdates, true) && in_array(['LevelVariableID', 'visible', true], $m->formUpdates, true) && in_array(['LevelVariableID', 'caption', 'Position'], $m->formUpdates, true) && in_array(['Invert', 'caption', 'Reverse direction (if open and closed are swapped)'], $m->formUpdates, true), 'Typwechsel auf Rollladen passt den offenen Dialog an: ' . json_encode($m->formUpdates));
// Ein Typ ohne Energie und Leistung blendet „gemessen von“ aus und leert es (Review 18.10.2026, M5)
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('door', 0, 0));
pruefe(in_array(['MeteredBy', 'visible', false], $m->formUpdates, true) && in_array(['MeteredBy', 'value', 0], $m->formUpdates, true), 'Typwechsel auf Tür leert „gemessen von“: ' . json_encode(array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'MeteredBy'))));
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('socket', 0, 0));
pruefe(!in_array(['MeteredBy', 'value', 0], $m->formUpdates, true), 'Typwechsel auf Steckdose behält „gemessen von“');
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('humidity', 0, 0));
pruefe(in_array(['Invert', 'visible', false], $m->formUpdates, true) && in_array(['StateVariableID', 'caption', 'Measured value'], $m->formUpdates, true), 'Typwechsel auf Messwert blendet die Umkehr aus: ' . json_encode($m->formUpdates));

IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => '', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => 69999, 'LevelVariableID' => 0, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Ofen', 'Aliases' => '', 'Type' => 'herd', 'StateVariableID' => $licht, 'LevelVariableID' => 0, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'fehlerhafte Geräte sperren nur sich selbst: aktiv');
$geraeteBereich = array_values(array_filter(json_decode($m->GetConfigurationForm(), true)['elements'], static fn (array $e): bool => in_array('Devices', array_column($e['items'] ?? [], 'name'), true)))[0] ?? [];
pruefe(($geraeteBereich['expanded'] ?? false) === false, 'eine fehlerhafte Geräteliste ändert den gemerkten Zustand nicht, der Fehler steht oben im Formular');
$log = implode("\n", array_column($m->logs(), 'Message'));
pruefe(str_contains($log, 'Device without a name (Küche): name is missing') && str_contains($log, 'Device without a name (Küche): variable for Switching state does not exist') && str_contains($log, 'Device "Ofen" (Küche): unknown type'), 'Log nennt jeden fehlerhaften Eintrag: ' . $log);

IPS_SetProperty($iid, 'Devices', '[]');
$logsVorher = count($m->logs());
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'nach Korrektur aktiv');
pruefe(!str_contains(implode("\n", array_column(array_slice($m->logs(), $logsVorher), 'Message')), 'Faulty entries'), 'nach Korrektur keine Warnung mehr');

pruefe(str_starts_with($m->RunSelfTest(), "ERROR\n") && str_contains($m->RunSelfTest(), 'is empty'), 'Selbsttest meldet die leere Liste: ' . $m->RunSelfTest());

$formular = json_decode($m->GetConfigurationForm(), true);
$endpunkt = array_values(array_filter(flach($formular['elements']), static fn ($e) => ($e['name'] ?? '') === 'Endpoint'))[0]['caption'];
pruefe(str_ends_with($endpunkt, '/hook/homeagent/' . $iid), 'Formular zeigt den Endpunkt: ' . $endpunkt);

/* --- Textspalten der Geräteliste: Name der Variable oder „-“ statt „Kein(e)“ --------------- */

$schalter = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetName($schalter, 'Status');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Lampe', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $schalter, 'LevelVariableID' => 1, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => $schalter, 'LevelVariableID' => 69998, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$formular = json_decode($m->GetConfigurationForm(), true);
$geraete = array_values(array_filter(flach($formular['elements']), static fn ($e) => ($e['name'] ?? '') === 'Devices'))[0];
$spalten = array_column($geraete['columns'], null, 'name');
pruefe(isset($spalten['StateLabel'], $spalten['LevelLabel']) && !isset($spalten['StateLabel']['edit']) && ($spalten['StateLabel']['add'] ?? null) === '-', 'sichtbar sind Textspalten ohne Variablenauswahl, neue Zeilen zeigen „-“');
pruefe(($spalten['StateVariableID']['visible'] ?? true) === false && ($spalten['LevelVariableID']['visible'] ?? true) === false && isset($spalten['StateVariableID']['edit']), 'die Variablen selbst bleiben als unsichtbare, gespeicherte Spalten in der Zeile');
// Schnellfilter (Burkhard 25.10.2026: „im gerätetab wäre es hilfreich, wenn man einen filter setzen könnte“, nur für die
// Geräte): die Textspalten, die man sieht; Haken wie Umgekehrt und Nur abfragen haben keinen Text, die anderen Listen keinen Filter.
$gefiltert = array_keys(array_filter($spalten, static fn (array $c): bool => ($c['quickFilter'] ?? false) === true));
pruefe($gefiltert === ['Room', 'Name', 'Aliases', 'Type', 'StateLabel', 'LevelLabel'], 'Geräteliste mit Schnellfilter auf Raum, Name, Aliase, Typ und den Variablen: ' . json_encode($gefiltert));
$andere = [];
foreach (flach($formular['elements']) as $e) {
    if (($e['type'] ?? '') === 'List' && ($e['name'] ?? '') !== 'Devices' && array_any($e['columns'] ?? [], static fn (array $c): bool => ($c['quickFilter'] ?? false) === true)) {
        $andere[] = $e['name'];
    }
}
pruefe($andere === [], 'die anderen Listen bleiben ohne Schnellfilter: ' . json_encode($andere));
$werte = $geraete['values'] ?? [];
pruefe(($werte[0] ?? null) === ['StateLabel' => 'Status', 'LevelLabel' => '-', 'MovingLabel' => '-', 'StopLabel' => '-', 'PowerLabel' => '-', 'EnergyLabel' => '-', 'SetpointLabel' => '-', 'ColorTempLabel' => '-', 'ColorLabel' => '-', 'PlaybackLabel' => '-', 'VolumeLabel' => '-', 'MuteLabel' => '-', 'TitleLabel' => '-', 'ArtistLabel' => '-', 'HumidityLabel' => '-', 'ModeLabel' => '-', 'FanLabel' => '-', 'HeatLabel' => '-', 'HeatPowerLabel' => '-', 'ValveLabel' => '-', 'Valve2Label' => '-', 'Valve3Label' => '-', 'ImageLabel' => '-', 'InsideLabel' => '-', 'SwitchLabel' => '-', 'OperationLabel' => '-', 'RemainingLabel' => '-', 'SlatsLabel' => '-', 'rowColor' => ''], 'Licht ohne Helligkeit: Name der Variable und „-“: ' . json_encode($werte[0] ?? null, JSON_UNESCAPED_UNICODE));
pruefe(($werte[1] ?? null) === ['StateLabel' => '-', 'LevelLabel' => '#69998 ?', 'MovingLabel' => '-', 'StopLabel' => '-', 'PowerLabel' => '-', 'EnergyLabel' => '-', 'SetpointLabel' => '-', 'ColorTempLabel' => '-', 'ColorLabel' => '-', 'PlaybackLabel' => '-', 'VolumeLabel' => '-', 'MuteLabel' => '-', 'TitleLabel' => '-', 'ArtistLabel' => '-', 'HumidityLabel' => '-', 'ModeLabel' => '-', 'FanLabel' => '-', 'HeatLabel' => '-', 'HeatPowerLabel' => '-', 'ValveLabel' => '-', 'Valve2Label' => '-', 'Valve3Label' => '-', 'ImageLabel' => '-', 'InsideLabel' => '-', 'SwitchLabel' => '-', 'OperationLabel' => '-', 'RemainingLabel' => '-', 'SlatsLabel' => '-', 'rowColor' => '#FFC0C0'], 'Rollladen: der Zustand zählt nicht zum Typ, eine gelöschte Variable ist kenntlich und die Zeile rot: ' . json_encode($werte[1] ?? null, JSON_UNESCAPED_UNICODE));

$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('light', $schalter, 0));
pruefe(in_array(['StateLabel', 'value', 'Status'], $m->formUpdates, true) && in_array(['LevelLabel', 'value', '-'], $m->formUpdates, true), 'eine andere Variable im Dialog zieht den Spaltentext nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$dialog = array_column(json_decode($m->UIDeviceForm('light'), true), null, 'name');
pruefe(($dialog['StateLabel']['visible'] ?? true) === false && ($dialog['StateVariableID']['onChange'] ?? '') === 'HAGT_UIDeviceChanged($id, $Type, $StateVariableID, $LevelVariableID, $MovingVariableID, $PowerVariableID, $EnergyVariableID, $StopVariableID, $SetpointVariableID, $ColorTempVariableID, $ColorVariableID, $PlaybackVariableID, $VolumeVariableID, $MuteVariableID, $TitleVariableID, $ArtistVariableID, $HumidityVariableID, $ModeVariableID, $FanVariableID, $HeatVariableID, $HeatPowerVariableID, $ValveVariableID, $Valve2VariableID, $Valve3VariableID, $ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);', 'der Dialog trägt die Spaltentexte unsichtbar mit und meldet jede Variablenwahl');
$laeuft = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetName($laeuft, 'WORKING');
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('blind', 0, 0, $laeuft));
pruefe(in_array(['MovingLabel', 'value', 'WORKING'], $m->formUpdates, true), 'die Wahl des Fahrstatus zieht den unsichtbaren Text nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));

/* --- Fenster mit Antrieb im Werkzeugschema (09.10.2026) ------------------------------------- */

$antrieb = variable(VARIABLETYPE_FLOAT, 1.0);
$antriebAktion = IPS_CreateScript(0);
IPS_SetScriptContent($antriebAktion, '<?php SetValue($_IPS["VARIABLE"], $_IPS["VALUE"]);');
IPS_SetVariableCustomAction($antrieb, $antriebAktion);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Flur', 'Name' => 'Fenster', 'Aliases' => '', 'Type' => 'window', 'StateVariableID' => 0, 'LevelVariableID' => $antrieb, 'Invert' => false, 'Tilt' => true],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Fenster nur mit Antrieb ist gültig');
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(in_array('window', $schema['type']['enum'] ?? [], true) && ($schema['command']['enum'] ?? []) === ['open', 'close'], 'set_state bietet window mit open und close an: ' . json_encode($schema['type']['enum'] ?? null) . ' ' . json_encode($schema['command']['enum'] ?? null));
pruefe(str_contains($schema['percent']['description'] ?? '', 'how far a blind or window is open'), 'percent heißt bei Rollläden und Fenstern „wie weit offen“: ' . ($schema['percent']['description'] ?? ''));
// HA Assist am nuc (09.10.2026): „Kipp das Fenster im Flur wieder“ lehnte das Modell ab, es kenne nur
// öffnen und schließen. Bei einem Kippfenster heißt öffnen kippen; das muss in der Beschreibung stehen.
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', 'Tilt windows open by tilting: "tilt the window" means command=open.'), 'die Beschreibung erklärt das Kippen: ' . ($werkzeuge['set_state']['description'] ?? ''));
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Flur', 'Name' => 'Fenster', 'Aliases' => '', 'Type' => 'window', 'StateVariableID' => 0, 'LevelVariableID' => $antrieb, 'Invert' => false, 'Tilt' => false],
]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(!str_contains($werkzeuge['set_state']['description'] ?? '', 'Tilt windows'), 'ohne Kippfenster kein Satz dazu');

/* --- Fahrstatus: Validierung, Selbsttest, Fahrtmerker im Buffer (Rollladen-Paket 09.10.2026) --- */

IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'MovingVariableID' => 69997, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'gelöschte Fahrstatus-Variable sperrt nur das Gerät: aktiv');
pruefe(str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Device "Rollo" (Küche): variable for Moving state does not exist'), 'das Log nennt den fehlenden Fahrstatus');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'MovingVariableID' => $laeuft, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'mit Fahrstatus aktiv');
pruefe(str_contains($m->RunSelfTest(), 'Blind Rollo (Küche) reports its movement through WORKING'), 'der Selbsttest nennt den Fahrstatus: ' . $m->RunSelfTest());
// Der Fahrstatus wird nur gelesen und braucht keine Aktion (nuc 09.10.2026: Homematic WORKING hat
// keine, der Selbsttest meldete „hat keine Aktion“, obwohl die Position eine hat).
$position = variable(VARIABLETYPE_INTEGER, 0);
$positionAktion = IPS_CreateScript(0);
IPS_SetScriptContent($positionAktion, '<?php SetValue($_IPS["VARIABLE"], $_IPS["VALUE"]);');
IPS_SetVariableCustomAction($position, $positionAktion);
IPS_SetVariableCustomProfile($position, '~Shutter');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $position, 'MovingVariableID' => $laeuft, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(!str_contains($m->RunSelfTest(), 'Note: Rollladen (Gast) has no action'), 'Fahrstatus ohne Aktion: kein Hinweis „hat keine Aktion“: ' . $m->RunSelfTest());
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'MovingVariableID' => $laeuft, 'Invert' => false],
]));
IPS_ApplyChanges($iid);

$merker = $m->testBackend();
$merker->rememberTravel($rollo, ['target' => 100, 'since' => $merker->now()]);
pruefe($m->testBackend()->rememberedTravel($rollo) === ['target' => 100, 'since' => $merker->rememberedTravel($rollo)['since'] ?? -1], 'der Fahrtmerker überlebt die Anfrage (Buffer „Travels“)');
$merker->rememberTravel($rollo, null);
pruefe($m->testBackend()->rememberedTravel($rollo) === null, 'und lässt sich löschen');
$merker->rememberTravel(11111, ['target' => 1, 'since' => $merker->now() - 130000]);
$merker->rememberTravel($rollo, ['target' => 50, 'since' => $merker->now()]);
pruefe($m->testBackend()->rememberedTravel(11111) === null, 'Merker älter als 2 Minuten fallen beim nächsten Schreiben heraus');
for ($i = 1; $i <= 60; $i++) {
    $merker->rememberTravel(20000 + $i, ['target' => $i, 'since' => $merker->now()]);
}
pruefe($m->testBackend()->rememberedTravel(20001) === null && $m->testBackend()->rememberedTravel(20060) !== null, 'höchstens 50 Merker, die ältesten gehen zuerst');

/* --- Stopp (09.10.2026): Stoppvariable, sonst Weg nach Modul (HomeMatic, KLF200) -------------- */

pruefe(($felder['blind']['StopVariableID']['visible'] ?? false) === true && ($felder['blind']['StopVariableID']['caption'] ?? '') === 'Stop' && ($felder['blind']['StopVariableID']['type'] ?? '') === 'SelectVariable', 'Rollladen: wahlweise eine Stoppvariable');
pruefe(($felder['window']['StopVariableID']['visible'] ?? false) === true && ($felder['light']['StopVariableID']['visible'] ?? true) === false, 'Fenster ja, Licht nein');
$stoppTaster = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetName($stoppTaster, 'STOP');
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('blind', 0, 0, 0, 0, 0, $stoppTaster));
pruefe(in_array(['StopLabel', 'value', 'STOP'], $m->formUpdates, true), 'die Wahl der Stoppvariable zieht den unsichtbaren Text nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));

// Ein Stopp über die Modulfunktion hat keinen Wert. IPS_RunScriptTextEx nimmt null in den Parametern
// nicht an (nuc 09.10.2026: „Cannot auto-convert value for parameter Parameters (Type is not
// supported)“, der Kernel-Stub nimmt es an). Die Parameter dürfen deshalb kein null tragen.
$parameter = !method_exists(SymconDeviceBackend::class, 'actionParameters') ? null : ((new ReflectionMethod(SymconDeviceBackend::class, 'actionParameters'))->invoke(null, 4711, null, $iid, 'a1b2a1b2a1b2'));
pruefe(is_array($parameter) && !in_array(null, $parameter, true) && ($parameter['HAGT_VARIABLE'] ?? 0) === 4711, 'Parameter des Aktionsskripts ohne null: ' . json_encode($parameter));
$parameter = !method_exists(SymconDeviceBackend::class, 'actionParameters') ? null : ((new ReflectionMethod(SymconDeviceBackend::class, 'actionParameters'))->invoke(null, 4711, 2, $iid, 'a1b2a1b2a1b2'));
pruefe(($parameter['HAGT_VALUE'] ?? null) === 2, 'mit Wert steht er in HAGT_VALUE: ' . json_encode($parameter));

// Stoppweg an der Anlage: Wahrheitswert mit Aktion, Eintrag „Stop“ im Profil, sonst keiner
$stoppAktion = IPS_CreateScript(0);
IPS_SetScriptContent($stoppAktion, '<?php SetValue($_IPS["VARIABLE"], $_IPS["VALUE"]);');
IPS_SetVariableCustomAction($stoppTaster, $stoppAktion);
$haAktion = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetName($haAktion, 'Aktion');
IPS_CreateVariableProfile('VoiceControlTest.CoverAction', VARIABLETYPE_INTEGER);
IPS_SetVariableProfileAssociation('VoiceControlTest.CoverAction', 0, 'Öffnen', '', -1);
IPS_SetVariableProfileAssociation('VoiceControlTest.CoverAction', 1, 'Schließen', '', -1);
IPS_SetVariableProfileAssociation('VoiceControlTest.CoverAction', 2, 'Stop', '', -1);
IPS_SetVariableCustomProfile($haAktion, 'VoiceControlTest.CoverAction');
IPS_SetVariableCustomAction($haAktion, $stoppAktion);
$ohneStopp = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetVariableCustomAction($ohneStopp, $stoppAktion);
$stoppweg = static fn (int $position, int $stopp): ?string => oderNull(static fn () => $m->testBackend()->stopMethod($position, $stopp));
pruefe($stoppweg($position, $stoppTaster) === 'variable', 'Wahrheitswert mit Aktion taugt als Stoppvariable: ' . json_encode($stoppweg($position, $stoppTaster)));
pruefe($stoppweg($position, $haAktion) === 'variable', 'Zahl mit Profileintrag „Stop“ ebenso (HomeAssistant-Modul): ' . json_encode($stoppweg($position, $haAktion)));
pruefe($stoppweg($position, $ohneStopp) === '' && $stoppweg($position, 0) === '', 'ohne Eintrag „Stop“ und ohne passendes Modul kein Stoppweg: ' . json_encode([$stoppweg($position, $ohneStopp), $stoppweg($position, 0)]));
oderNull(static fn () => $m->testBackend()->stop($position, $haAktion));
pruefe(GetValue($haAktion) === 2, 'der Stopp sendet den Wert des Eintrags „Stop“ an die Aktion: ' . json_encode(GetValue($haAktion)));

// Schema, Selbsttest und Validierung
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $position, 'StopVariableID' => $haAktion, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'mit Stoppvariable aktiv');
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(($schema['command']['enum'] ?? []) === ['open', 'close', 'stop'], 'set_state bietet stop an: ' . json_encode($schema['command']['enum'] ?? null));
pruefe(str_contains($schema['command']['description'] ?? '', 'stop halts a moving blind or window'), 'die Beschreibung erklärt stop: ' . ($schema['command']['description'] ?? ''));
pruefe(str_contains($m->RunSelfTest(), 'Blind Rollladen (Gast) stops through Aktion'), 'der Selbsttest nennt den Stoppweg: ' . $m->RunSelfTest());
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $position, 'StopVariableID' => $ohneStopp, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(str_contains($m->RunSelfTest(), 'Note: blind Rollladen (Gast): the stop variable has no entry "Stop", the assistant cannot stop it'), 'eine Stoppvariable ohne Eintrag „Stop“ fällt im Selbsttest auf: ' . $m->RunSelfTest());
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(!in_array('stop', $werkzeuge['set_state']['inputSchema']['properties']['command']['enum'] ?? [], true) && isset($werkzeuge['set_state']), 'dann bietet das Schema kein stop an');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $position, 'StopVariableID' => 69996, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Device "Rollladen" (Gast): variable for Stop does not exist'), 'gelöschte Stoppvariable: aktiv, das Log nennt sie');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'MovingVariableID' => $laeuft, 'Invert' => false],
]));
IPS_ApplyChanges($iid);

/* --- Leistung und Verbrauch (09.10.2026) ----------------------------------------------------- */

pruefe(($felder['socket']['PowerVariableID']['visible'] ?? false) === true && ($felder['socket']['PowerVariableID']['caption'] ?? '') === 'Power'
    && ($felder['socket']['EnergyVariableID']['visible'] ?? false) === true && ($felder['socket']['EnergyVariableID']['caption'] ?? '') === 'Energy meter (archived as counter)', 'Steckdose: wahlweise Leistung und Zähler');
pruefe(($felder['light']['PowerVariableID']['visible'] ?? false) === true && ($felder['window']['PowerVariableID']['visible'] ?? true) === false && ($felder['temperature']['EnergyVariableID']['visible'] ?? true) === false, 'Licht ja, Fenster und Messwert nein');
$leistung = variable(VARIABLETYPE_FLOAT, 26.1);
IPS_SetName($leistung, 'POWER');
$zaehler = variable(VARIABLETYPE_FLOAT, 427530.6);
IPS_SetName($zaehler, 'ENERGY_COUNTER');
IPS_CreateVariableProfile('VoiceControlTest.Wh', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileText('VoiceControlTest.Wh', '', ' Wh');
IPS_SetVariableCustomProfile($zaehler, 'VoiceControlTest.Wh');
$steckdose = variable(VARIABLETYPE_BOOLEAN, true);
$steckdoseAktion = IPS_CreateScript(0);
IPS_SetScriptContent($steckdoseAktion, '<?php SetValue($_IPS["VARIABLE"], $_IPS["VALUE"]);');
IPS_SetVariableCustomAction($steckdose, $steckdoseAktion);
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('socket', $steckdose, 0, 0, $leistung, $zaehler));
pruefe(in_array(['PowerLabel', 'value', 'POWER'], $m->formUpdates, true) && in_array(['EnergyLabel', 'value', 'ENERGY_COUNTER'], $m->formUpdates, true), 'die Wahl von Leistung und Zähler zieht die Texte nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));

$entfeuchter = ['Room' => 'Keller', 'Name' => 'Entfeuchter', 'Aliases' => '', 'Type' => 'socket', 'StateVariableID' => $steckdose, 'PowerVariableID' => $leistung, 'EnergyVariableID' => $zaehler, 'Invert' => false];
IPS_SetProperty($iid, 'Devices', json_encode([['EnergyVariableID' => 69996] + $entfeuchter]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Device "Entfeuchter" (Keller): variable for Energy meter (archived as counter) does not exist'), 'gelöschter Zähler: aktiv, das Log nennt ihn');

// Ohne Archiv: gültig, aber der Selbsttest sagt, dass es keinen Verlauf gibt
IPS_SetProperty($iid, 'Devices', json_encode([$entfeuchter]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Gerät mit Leistung und Zähler: aktiv');
// Mit der ID wie beim Fehlwert (build 233): Zähler an Aktor und Messgerät heißen oft gleich.
pruefe(str_contains($m->RunSelfTest(), 'Note: Entfeuchter (Keller): the energy meter ENERGY_COUNTER (#' . $zaehler . ') is not archived as a counter, so there is no consumption over periods'), 'Selbsttest: Zähler ohne Archiv, mit ID: ' . $m->RunSelfTest());
// Wärmezähler (B83): derselbe Hinweis wie beim Stromzähler
$waermezaehler = variable(VARIABLETYPE_FLOAT, 23.642);
IPS_SetName($waermezaehler, 'V_Heizen_Summe Wärme');
$waermepumpe = ['Room' => 'Heizungsraum', 'Name' => 'Wärmepumpe', 'Aliases' => '', 'Type' => 'appliance', 'StateVariableID' => $steckdose, 'HeatVariableID' => $waermezaehler, 'Invert' => false];
IPS_SetProperty($iid, 'Devices', json_encode([$entfeuchter, $waermepumpe]));
IPS_ApplyChanges($iid);
$selbsttest = $m->RunSelfTest();
pruefe(str_contains($selbsttest, 'Note: Wärmepumpe (Heizungsraum): the heat meter V_Heizen_Summe Wärme (#' . $waermezaehler . ') is not archived as a counter, so there is no heat over periods'), 'Selbsttest: Wärmezähler ohne Archiv: ' . $selbsttest);
$beschreibung = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name')['get_state']['description'] ?? '';
pruefe(str_contains($beschreibung, '"What was the performance factor of the heat pump in January?" → name=heat pump, from=' . date('Y') . '-01-01, to=' . date('Y') . '-01-31 (heat, electricity and performance factor in one line). '), 'mit Wärmezähler nennt get_state ein Beispiel für die Arbeitszahl: ' . $beschreibung);
// Ohne Wärmezähler kommt die Wärme aus der Wärmeleistung; die muss dann archiviert sein
$waermeleistung = variable(VARIABLETYPE_FLOAT, 4.18);
IPS_SetName($waermeleistung, 'Wärmeleistung');
IPS_SetProperty($iid, 'Devices', json_encode([$entfeuchter, array_merge($waermepumpe, ['HeatVariableID' => 0, 'HeatPowerVariableID' => $waermeleistung])]));
IPS_ApplyChanges($iid);
$selbsttest = $m->RunSelfTest();
pruefe(str_contains($selbsttest, 'Note: Wärmepumpe (Heizungsraum): the heat output Wärmeleistung (#' . $waermeleistung . ') is not archived, so there is no heat over periods'), 'Selbsttest: Wärmeleistung ohne Archiv und ohne Wärmezähler: ' . $selbsttest);
$beschreibung = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name')['get_state']['description'] ?? '';
pruefe(str_contains($beschreibung, 'performance factor of the heat pump'), 'auch mit Wärmeleistung allein nennt get_state das Beispiel: ' . $beschreibung);
IPS_SetProperty($iid, 'Devices', json_encode([$entfeuchter, array_merge($waermepumpe, ['HeatPowerVariableID' => $waermeleistung])]));
IPS_ApplyChanges($iid);
pruefe(!str_contains($m->RunSelfTest(), 'the heat output'), 'mit Wärmezähler braucht die Wärmeleistung kein Archiv: ' . $m->RunSelfTest());
IPS_SetProperty($iid, 'Devices', json_encode([$entfeuchter]));
IPS_ApplyChanges($iid);
$beschreibung = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name')['get_state']['description'] ?? '';
pruefe(!str_contains($beschreibung, 'performance factor'), 'ohne Wärmezähler kein Beispiel (Tokens): ' . $beschreibung);
IPS_SetProperty($iid, 'Devices', json_encode([$entfeuchter]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$periode = $werkzeuge['get_state']['inputSchema']['properties']['period'] ?? [];
pruefe(($periode['enum'] ?? null) === ['now', 'today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year'], 'get_state bietet period an, sobald ein Gerät einen Zähler hat: ' . json_encode($periode));
// HA Assist am nuc (09.10.2026): „Wie viel Strom haben wir heute schon verbraucht?“ beantwortete das
// Modell mit der Summe der Geräte mit Zähler als Hausverbrauch. Die Beschreibung muss die Grenze nennen.
pruefe(str_contains($periode['description'] ?? '', 'Covers only devices with their own energy meter, not the whole house.'), 'period sagt, dass nur Geräte mit eigenem Zähler zählen: ' . ($periode['description'] ?? ''));
pruefe(str_contains($werkzeuge['get_state']['description'] ?? '', '"How much did the washing machine use last month?" → name=washing machine, period=last_month'), 'die Beschreibung nennt ein Beispiel für den Verbrauch: ' . ($werkzeuge['get_state']['description'] ?? ''));
// Zeitleiste (B69, 13.10.2026): period nennt auch „wann und wie lange“ für Geräte mit Zustand
pruefe(str_contains($periode['description'] ?? '', 'For devices with on/off, open/closed or a selection: when and how long each state lasted (archived states only).'), 'period nennt die Zeitleiste: ' . ($periode['description'] ?? ''));
// Freie Zeiträume (09.10.2026): from und to neben period, mit dem heutigen Datum für das Modell
$von = $werkzeuge['get_state']['inputSchema']['properties']['from'] ?? [];
$bis = $werkzeuge['get_state']['inputSchema']['properties']['to'] ?? [];
pruefe(($von['type'] ?? '') === 'string' && str_contains($von['description'] ?? '', 'Instead of period: first day, YYYY-MM-DD, or a start hour, YYYY-MM-DD HH:MM. Today is ' . date('Y-m-d') . '.'), 'from mit Format und heutigem Datum: ' . json_encode($von));
pruefe(($bis['type'] ?? '') === 'string' && str_contains($bis['description'] ?? '', 'Last day, inclusive; without it only the day given in from.'), 'to: ' . json_encode($bis));
pruefe(str_contains($werkzeuge['get_state']['description'] ?? '', '"How much did the washing machine use in January?" → name=washing machine, from=' . date('Y') . '-01-01, to=' . date('Y') . '-01-31.'), 'Beispiel für einen Monat: ' . ($werkzeuge['get_state']['description'] ?? ''));
$text = $m->QueryState('Keller', '', 'Entfeuchter', false);
pruefe(str_contains($text, 'Keller | Entfeuchter | socket | on (26.1'), 'QueryState nennt die Leistung: ' . $text);

// Mit Archiv als Zähler: die Summe kommt aus AC_GetAggregatedValues
IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/CoreStubs/library.json');
$archiv = IPS_CreateInstance('{43192F0B-135B-4CE7-A0A7-1475603F3060}'); // Archive Control
AC_SetLoggingStatus($archiv, $zaehler, true);
AC_SetAggregationType($archiv, $zaehler, 1);
$tag = mktime(0, 0, 0, 10, 8, 2026);
AC_StubsAddAggregatedValues($archiv, $zaehler, 1, [
    ['TimeStamp' => $tag, 'Duration' => 86400, 'Avg' => 2868.4, 'Min' => 0, 'Max' => 0, 'MinTime' => 0, 'MaxTime' => 0],
    ['TimeStamp' => $tag + 86400, 'Duration' => 86400, 'Avg' => 1387.2, 'Min' => 0, 'Max' => 0, 'MinTime' => 0, 'MaxTime' => 0],
]);
pruefe(!str_contains($m->RunSelfTest(), 'is not archived as a counter'), 'Selbsttest: archivierter Zähler ohne Hinweis: ' . $m->RunSelfTest());
$summe = oderNull(static fn () => $m->testBackend()->counterSum($zaehler, 1, $tag, $tag + 86399));
pruefe($summe === ['sum' => 2868.4, 'unit' => 'Wh'], 'counterSum über das Archiv, Einheit aus dem Profil: ' . json_encode($summe));
$summe = oderNull(static fn () => $m->testBackend()->counterSum($zaehler, 1, $tag, 0));
pruefe(is_array($summe) && abs($summe['sum'] - 4255.6) < 0.001, 'bis jetzt zählt der laufende Tag mit: ' . json_encode($summe));
$reihe = oderNull(static fn () => $m->testBackend()->counterSeries($zaehler, 1, $tag, 0));
pruefe($reihe === ['rows' => [['time' => $tag, 'sum' => 2868.4], ['time' => $tag + 86400, 'sum' => 1387.2]], 'unit' => 'Wh'], 'counterSeries je Zeitraum aufsteigend, für das Stapeldiagramm: ' . json_encode($reihe));
pruefe(oderNull(static fn () => $m->testBackend()->counterSeries($leistung, 1, $tag, 0)) === null, 'counterSeries ohne Zähler im Archiv: null');
pruefe(oderNull(static fn () => $m->testBackend()->counterSum($leistung, 1, $tag, 0)) === null, 'nicht archiviert: null');
AC_SetLoggingStatus($archiv, $leistung, true);
pruefe(oderNull(static fn () => $m->testBackend()->counterSum($leistung, 1, $tag, 0)) === null, 'archiviert, aber nicht als Zähler: null');
pruefe(is_int(oderNull(static fn () => $m->testBackend()->timestamp())), 'die Uhr der Anlage');

// Grenze von 10000 Datensätzen je Abfrage (Review 14.10.2026). Echt ist die Grenze: laut Doku AC_GetAggregatedValues und
// AC_GetLoggedValues „10000 ist das harte Limit, welches immer greift“, die neuesten zuerst; der Kernel-Stub bildet das
// nach. Angenommen sind die Werte: 15000 Stunden (from=2025-01-01 bis Mitte 2026, so rechnen Kosten und Heatmap) und 12000
// Änderungen eines Präsenzmelders. Vorher fehlten die ältesten 5000 Stunden bzw. 2000 Änderungen ohne Hinweis.
$beginn = mktime(0, 0, 0, 1, 1, 2025);
$stunden = static fn (int $anzahl, int $wert): array => array_map(static fn (int $i): array => ['TimeStamp' => $beginn + $i * 3600, 'Duration' => 3600, 'Avg' => $wert, 'Min' => 0, 'Max' => $wert, 'MinTime' => 0, 'MaxTime' => 0], range(0, $anzahl - 1));
$stundenzaehler = variable(VARIABLETYPE_FLOAT, 0.0);
AC_SetLoggingStatus($archiv, $stundenzaehler, true);
AC_SetAggregationType($archiv, $stundenzaehler, 1);
AC_StubsAddAggregatedValues($archiv, $stundenzaehler, 0, $stunden(15000, 1));
$reihe = oderNull(static fn () => $m->testBackend()->counterSeries($stundenzaehler, 0, $beginn, $beginn + 15000 * 3600 - 1));
pruefe(count($reihe['rows'] ?? []) === 15000 && ($reihe['rows'][0]['time'] ?? 0) === $beginn && ($reihe['rows'][14999]['time'] ?? 0) === $beginn + 14999 * 3600, 'counterSeries über 15000 Stunden: alle, die ältesten zuerst: ' . count($reihe['rows'] ?? []) . ' ab ' . date('Y-m-d H:i', $reihe['rows'][0]['time'] ?? 0));
$messwert = variable(VARIABLETYPE_FLOAT, 0.0);
AC_SetLoggingStatus($archiv, $messwert, true);
AC_StubsAddAggregatedValues($archiv, $messwert, 0, $stunden(12000, 20));
$reihe = oderNull(static fn () => $m->testBackend()->history($messwert, 0, $beginn, $beginn + 12000 * 3600 - 1));
pruefe(count($reihe['rows'] ?? []) === 12000 && ($reihe['rows'][0]['time'] ?? 0) === $beginn, 'history über 12000 Stunden: alle: ' . count($reihe['rows'] ?? []));
$praesenz = variable(VARIABLETYPE_BOOLEAN, false);
AC_SetLoggingStatus($archiv, $praesenz, true);
AC_AddLoggedValues($archiv, $praesenz, array_map(static fn (int $i): array => ['TimeStamp' => $beginn + 60 + $i * 600, 'Value' => $i % 2 === 0], range(0, 11999)));
$reihe = oderNull(static fn () => $m->testBackend()->stateSeries($praesenz, $beginn, $beginn + 12000 * 600));
pruefe(count($reihe['changes'] ?? []) === 12000 && ($reihe['changes'][0] ?? null) === [$beginn + 60, true] && ($reihe['changes'][11999][0] ?? 0) === $beginn + 60 + 11999 * 600, 'stateSeries mit 12000 Änderungen: alle, die erste zuerst: ' . count($reihe['changes'] ?? []) . ' / ' . json_encode($reihe['changes'][0] ?? null));

/* --- Energiebilanz (09.10.2026, seit B82 als Liste der Quellen): Hausverbrauch wie bei HA ------- */

// Seit B82 (Burkhard 17.10.2026) steht die Bilanz nur noch in der Liste „Quellen“, eine Zeile je Netzanschluss, PV-Anlage
// oder Batterie. Die Felder der Bilanz gibt es im Formular nicht mehr, die Properties bleiben für die Übernahme.
$bilanzFelder = ['GridImportVariableID', 'GridExportVariableID', 'SolarVariableID', 'BatteryChargeVariableID', 'BatteryDischargeVariableID'];
$leistungFelder = ['GridImportPowerVariableID', 'GridExportPowerVariableID', 'SolarPowerVariableID', 'BatteryChargePowerVariableID', 'BatteryDischargePowerVariableID'];
$formular = json_decode($m->GetConfigurationForm(), true);
$namen = array_column(flach($formular['elements']), 'name');
pruefe(in_array('Sources', $namen, true) && array_intersect(array_merge($bilanzFelder, $leistungFelder, ['InvertGridPower', 'InvertBatteryPower']), $namen) === [], 'die Bilanz steht im Formular nur als Liste, ohne die alten Felder: ' . json_encode(array_values(array_intersect(array_merge($bilanzFelder, $leistungFelder, ['InvertGridPower', 'InvertBatteryPower']), $namen))));
$bilanzZeile = static fn (string $art, string $name, int $ein = 0, int $aus = 0, int $leistungEin = 0, int $leistungAus = 0, bool $umkehren = false): array => ['Type' => $art, 'Name' => $name, 'EnergyIn' => $ein, 'EnergyOut' => $aus, 'PowerIn' => $leistungEin, 'PowerOut' => $leistungAus, 'Invert' => $umkehren];
$setzeBilanz = static function (array $zeilen) use ($iid): void {
    IPS_SetProperty($iid, 'Sources', json_encode($zeilen));
    IPS_ApplyChanges($iid);
};
// Nur Bilanz, kein Gerät mit Zähler: period gibt es trotzdem, und die Beschreibung nennt das ganze Haus
IPS_SetProperty($iid, 'Devices', json_encode([['EnergyVariableID' => 0] + $entfeuchter]));
$setzeBilanz([$bilanzZeile('grid', 'Grid', $zaehler)]);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'mit Netzbezug aktiv');
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$periode = $werkzeuge['get_state']['inputSchema']['properties']['period'] ?? [];
pruefe(isset($periode['enum']), 'period gibt es auch nur mit der Bilanz: ' . json_encode($periode));
$von = $werkzeuge['get_state']['inputSchema']['properties']['from']['description'] ?? '';
pruefe(str_contains($von, 'YYYY-MM-DD HH:MM') && str_contains($werkzeuge['get_state']['inputSchema']['properties']['to']['description'] ?? '', 'HH:MM'), 'from und to nennen die Uhrzeit (Burkhard 12.10.2026: stundengenau): ' . $von);
pruefe(str_contains($periode['description'] ?? '', 'For the whole house (no room, type or name) the first line gives the house consumption from grid, solar and battery.') && !str_contains($periode['description'] ?? '', 'not the whole house'), 'period nennt den Hausverbrauch: ' . ($periode['description'] ?? ''));
pruefe(!str_contains($m->RunSelfTest(), 'energy balance'), 'archivierter Netzbezug: kein Hinweis: ' . $m->RunSelfTest());
// Hausverbrauch als Stapeldiagramm (Burkhard 12.10.2026): show_chart gibt es mit Bilanz auch ohne Messwert
$mitApps = array_column(json_decode((string)json_encode(oderNull(static fn () => \Closure::bind(fn () => $this->tools(null, true), $m, HomeAgent::class)()) ?? []), true), null, 'name');
pruefe(isset($mitApps['show_chart']) && str_contains($mitApps['show_chart']['description'] ?? '', 'stacked bars'), 'mit Bilanz: show_chart nennt den Hausverbrauch als Stapel: ' . ($mitApps['show_chart']['description'] ?? json_encode(array_keys($mitApps))));
// Ohne Messwert und Zähler bleibt vom Feld type nur power, weil der Entfeuchter eine Leistung hat (B84)
pruefe(($mitApps['show_chart']['inputSchema']['properties']['type']['enum'] ?? null) === ['power'], 'ohne Messwert und Zähler nur type=power: ' . json_encode($mitApps['show_chart']['inputSchema']['properties']['type'] ?? null));
pruefe(in_array('power', $werkzeuge['get_state']['inputSchema']['properties']['type']['enum'] ?? [], true) && str_contains($werkzeuge['get_state']['inputSchema']['properties']['type']['description'] ?? '', 'minimum and maximum power'), 'get_state bietet type=power an, wenn ein Gerät eine Leistung hat: ' . json_encode($werkzeuge['get_state']['inputSchema']['properties']['type'] ?? null));
// Die Claude-App beantwortete „min und max Werte der Leistung für Oktober“ trotz type=power in der Liste mit 17 Abfragen je
// Tag und nannte Tagesverbräuche in kWh (nuc, 18.10.2026). Beispiel fürs Haus und Hinweis bei period führen zu type=power.
pruefe(str_contains($werkzeuge['get_state']['description'] ?? '', '"Minimum and maximum power in October?" → type=power, from=' . date('Y') . '-10-01, to=' . date('Y') . '-10-31.'), 'get_state nennt ein Beispiel für Minimum und Maximum der Leistung: ' . ($werkzeuge['get_state']['description'] ?? ''));
pruefe(str_contains($werkzeuge['get_state']['inputSchema']['properties']['period']['description'] ?? '', 'For minimum and maximum power over a period add type=power (one call, not one per day).'), 'period verweist für Minimum und Maximum der Leistung auf type=power: ' . ($werkzeuge['get_state']['inputSchema']['properties']['period']['description'] ?? ''));
// B87 (Vergleichslauf 18.10.2026): „Ist die Fußbodenheizung an?“ ergab in 2 von 13 Läufen type=thermostat und „keine
// Fußbodenheizung“, die Geräte sind Schalter. Ein genanntes Gerät gehört in name.
$genannt = 'A device the user names (e.g. floor heating) goes into name; leave type empty unless the type is clear.';
pruefe(str_contains($werkzeuge['get_state']['inputSchema']['properties']['type']['description'] ?? '', $genannt), 'get_state: type schickt genannte Geräte zu name: ' . json_encode($werkzeuge['get_state']['inputSchema']['properties']['type']['description'] ?? null));
pruefe(str_contains($werkzeuge['set_state']['inputSchema']['properties']['type']['description'] ?? '', $genannt), 'set_state: type schickt genannte Geräte zu name: ' . json_encode($werkzeuge['set_state']['inputSchema']['properties']['type']['description'] ?? null));
// Teil der Bilanz (B74, 13.10.2026): part nennt nur die eingetragenen Zähler
pruefe(($mitApps['show_chart']['inputSchema']['properties']['part']['enum'] ?? null) === ['grid'], 'show_chart bietet part nur mit den Teilen der Bilanz an: ' . json_encode($mitApps['show_chart']['inputSchema']['properties']['part'] ?? null));
pruefe(!str_contains($mitApps['show_chart']['inputSchema']['properties']['part']['description'] ?? 'type=power', 'type=power'), 'ohne Leistung in der Bilanz nennt part keinen Leistungsverlauf: ' . json_encode($mitApps['show_chart']['inputSchema']['properties']['part'] ?? null));
// Ringe für Autarkie und Eigenverbrauch (Anregung pitti, t/144633, 13.10.2026)
pruefe(str_contains($mitApps['show_chart']['description'] ?? '', 'with self-sufficiency and self-consumed solar as rings'), 'show_chart nennt die Ringe: ' . ($mitApps['show_chart']['description'] ?? ''));
pruefe(!in_array('now', $mitApps['show_chart']['inputSchema']['properties']['period']['enum'] ?? ['now'], true), 'ohne Leistungsbilanz kein now im Diagramm');
$setzeBilanz([$bilanzZeile('grid', 'Grid', $zaehler), $bilanzZeile('solar', 'Solar', $leistung)]);
pruefe(str_contains($m->RunSelfTest(), 'Note: energy balance: solar production "Solar" POWER (#' . $leistung . ') is not archived as a counter, so there is no house consumption'), 'Selbsttest: Bilanzzähler nicht als Zähler archiviert: ' . $m->RunSelfTest());
// Plausibilität der Zähler (B78): der „Verbrauch“ der betreuten Anlage aus mix_2026-10-17_zaehlerstand.json mit seinen
// echten Aggregaten und Ablesungen im Archiv des Kernel-Stubs, als Netzbezug eingetragen.
$plausibel = fixture('mix_2026-10-17_zaehlerstand.json');
$verbrauchQuelle = $plausibel['betreut']['variablen']['14339'];
$alteZone = date_default_timezone_get();
date_default_timezone_set($plausibel['zeitzone']);
$verbrauch = variable(VARIABLETYPE_FLOAT, $verbrauchQuelle['wert']);
IPS_SetName($verbrauch, 'Verbrauch');
IPS_CreateVariableProfile('HomeAgentTest.kWh', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileText('HomeAgentTest.kWh', '', ' kWh');
IPS_SetVariableCustomProfile($verbrauch, 'HomeAgentTest.kWh');
AC_SetLoggingStatus($archiv, $verbrauch, true);
AC_SetAggregationType($archiv, $verbrauch, 1);
foreach ([3, 4] as $stufe) {
    AC_StubsAddAggregatedValues($archiv, $verbrauch, $stufe, array_map(static fn (array $a): array => ['TimeStamp' => $a['zeit'], 'Duration' => 0, 'Avg' => $a['summe'], 'Min' => 0, 'Max' => 0, 'MinTime' => 0, 'MaxTime' => 0], $verbrauchQuelle['aggregate'][(string)$stufe]));
}
AC_AddLoggedValues($archiv, $verbrauch, array_map(static fn (array $r): array => ['TimeStamp' => $r[0], 'Value' => $r[1]], $verbrauchQuelle['ablesungen']));
$ablesung = oderNull(static fn () => $m->testBackend()->counterReadings($verbrauch, [$verbrauchQuelle['ablesungen'][1][0], $verbrauchQuelle['ablesungen'][1][0] + 1, 1000]));
pruefe($ablesung === [$verbrauchQuelle['ablesungen'][1][0] => (float)$verbrauchQuelle['ablesungen'][0][1], $verbrauchQuelle['ablesungen'][1][0] + 1 => (float)$verbrauchQuelle['ablesungen'][1][1], 1000 => null], 'counterReadings: der letzte Satz vor dem Zeitpunkt, vor dem ersten keiner: ' . json_encode($ablesung));
pruefe(oderNull(static fn () => $m->testBackend()->counterReadings($leistung, [1000])) === null, 'counterReadings ohne Zähler im Archiv: null');
// Nach jetzt ist der Zählerstand der Wert der Variable, ohne Archiv: In einer betreuten Anlage brauchte die Abfrage des
// letzten Satzes eines Netzzählers, der alle paar Sekunden schreibt, 0,9 bis 1,4 s je Zähler (Selbsttest 8,2 s, 18.10.2026).
SetValue($verbrauch, $verbrauchQuelle['wert'] + 1.5);
$spaeter = time() + 60;
pruefe(oderNull(static fn () => $m->testBackend()->counterReadings($verbrauch, [$spaeter])) === [$spaeter => (float)$verbrauchQuelle['wert'] + 1.5], 'counterReadings nach jetzt: der Wert der Variable');
// „Jetzt“ als festes Zeichen (Review 18.10.2026, N3): Die Bibliothek übergab $now + 1, und war die Uhr im Backend schon eine
// Sekunde weiter, kam der Satz doch aus dem Archiv
$jetzt = defined('DeviceBackend::LATEST') ? constant('DeviceBackend::LATEST') : -1;
pruefe($jetzt > 0 && oderNull(static fn () => $m->testBackend()->counterReadings($verbrauch, [$jetzt])) === [$jetzt => (float)$verbrauchQuelle['wert'] + 1.5], 'counterReadings mit DeviceBackend::LATEST: der Wert der Variable');
SetValue($verbrauch, 0.0);
pruefe(oderNull(static fn () => $m->testBackend()->counterReadings($verbrauch, [$spaeter])) === [$spaeter => (float)$verbrauchQuelle['ablesungen'][count($verbrauchQuelle['ablesungen']) - 1][1]], 'nach jetzt mit 0 in der Variable: der letzte Satz über 0 aus dem Archiv');
// Ein stillgelegter Zähler geht übers Archiv: Nach einer Reparatur kann es neuere Sätze haben als die Variable (alter
// Netzzähler der betreuten Anlage, nach dem 12.05.2026 unverändert, im Archiv aufgefüllt bis zum 14.05.)
SetValue($verbrauch, $verbrauchQuelle['wert'] + 1.5);
$variablen = new ReflectionProperty(\IPS\VariableManager::class, 'variables');
$liste = $variablen->getValue();
$liste[$verbrauch]['VariableUpdated'] = time() - 2 * 86400;
$variablen->setValue(null, $liste);
pruefe(oderNull(static fn () => $m->testBackend()->counterReadings($verbrauch, [$spaeter])) === [$spaeter => (float)$verbrauchQuelle['ablesungen'][count($verbrauchQuelle['ablesungen']) - 1][1]], 'nach jetzt mit seit zwei Tagen unveränderter Variable: der letzte Satz aus dem Archiv');
SetValue($verbrauch, $verbrauchQuelle['wert']);
$setzeBilanz([$bilanzZeile('grid', 'Netz', $verbrauch)]);
$test = $m->RunSelfTest();
// Mit der ID: Zwei Zähler mit gleichem Namen („Gesamter Verbrauch“ an Aktor und Powermeter) verwechselte ein Tester (22.10.2026).
pruefe(str_contains($test, "\nEnergy balance: 1 source (Netz)\n"), 'mit einer Quelle nennt der Selbsttest sie: ' . $test);
pruefe(str_contains($test, 'Note: grid import "Netz" Verbrauch (#' . $verbrauch . '): the archive counts more than the meter reading rose (01/2024 +659.8 kWh). Usually that is a single wrong value'), 'Selbsttest nennt den Zähler mit ID und den Monat mit Fehlwert, nicht den Neustart im Mai 2026: ' . $test);
date_default_timezone_set($alteZone);
$setzeBilanz([$bilanzZeile('grid', 'Grid', $zaehler), $bilanzZeile('battery', 'Battery', 0, 69995)]);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Source "Battery": variable for battery charge does not exist'), 'gelöschter Bilanzzähler: aktiv, das Log nennt ihn mit Quelle und Teil: ' . implode(' | ', array_slice(array_column($m->logs(), 'Message'), -2)));
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(!str_contains($werkzeuge['get_state']['inputSchema']['properties']['period']['description'] ?? '', 'house consumption'), 'eine Bilanz mit gelöschtem Zähler ist gesperrt, period nennt keinen Hausverbrauch mehr: ' . json_encode($werkzeuge['get_state']['inputSchema']['properties']['period'] ?? null));
pruefe(in_array($zaehler, $m->GetReferenceList(), true), 'die Zähler der Bilanz sind als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
// Aktuelle Leistung (09.10.2026), period=now
$setzeBilanz([]); // der Abschnitt davor hinterlässt einen gelöschten Bilanzzähler
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$periode = $werkzeuge['get_state']['inputSchema']['properties']['period'] ?? [];
pruefe(($periode['enum'][0] ?? null) === 'now' && str_contains($periode['description'] ?? '', '"now" gives the current power in W instead.'), 'mit einem Gerät mit Leistung bietet period „now“ an: ' . json_encode($periode));
pruefe(str_contains($werkzeuge['get_state']['description'] ?? '', '"How much power are we using right now?" → period=now.'), 'die Beschreibung nennt ein Beispiel: ' . ($werkzeuge['get_state']['description'] ?? ''));
// Mit Leistungsbilanz zeigt show_chart mit period=now die Hausleistung als Ringe (13.10.2026)
$setzeBilanz([$bilanzZeile('grid', 'Grid', 0, 0, $leistung)]);
$mitApps = array_column(json_decode((string)json_encode(oderNull(static fn () => \Closure::bind(fn () => $this->tools(null, true), $m, HomeAgent::class)()) ?? []), true), null, 'name');
pruefe(($mitApps['show_chart']['inputSchema']['properties']['period']['enum'][0] ?? null) === 'now', 'mit Leistungsbilanz: show_chart bietet now an: ' . json_encode($mitApps['show_chart']['inputSchema']['properties']['period'] ?? null));
pruefe(str_contains($mitApps['show_chart']['description'] ?? '', 'period=now without room, floor, type or name shows the current house power as rings.'), 'show_chart erklärt now: ' . ($mitApps['show_chart']['description'] ?? json_encode(array_keys($mitApps))));
// Mit Zähler und Leistung nennt part auch den Leistungsverlauf (Claude-App 05.11.2026: PV-Leistung von heute)
$setzeBilanz([$bilanzZeile('grid', 'Grid', $zaehler, 0, $leistung)]);
$mitApps = array_column(json_decode((string)json_encode(oderNull(static fn () => \Closure::bind(fn () => $this->tools(null, true), $m, HomeAgent::class)()) ?? []), true), null, 'name');
pruefe(str_contains($mitApps['show_chart']['inputSchema']['properties']['part']['description'] ?? '', 'With type=power its power over the period'), 'part nennt den Leistungsverlauf: ' . json_encode($mitApps['show_chart']['inputSchema']['properties']['part'] ?? null));
pruefe(str_contains($mitApps['show_chart']['inputSchema']['properties']['type']['description'] ?? '', 'with part the power of that part'), 'type verweist auf part: ' . json_encode($mitApps['show_chart']['inputSchema']['properties']['type'] ?? null));
$setzeBilanz([$bilanzZeile('grid', 'Grid', 0, 0, $zaehler)]);
pruefe(str_contains($m->RunSelfTest(), 'Note: energy balance: grid import power "Grid" ENERGY_COUNTER (#' . $zaehler . ') is in Wh, not a power value, so there is no house power'), 'Selbsttest: ein Zähler als Leistung: ' . $m->RunSelfTest());
$setzeBilanz([$bilanzZeile('solar', 'Solar', 0, 0, 69994)]);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Source "Solar": variable for solar power does not exist'), 'gelöschte Leistungsvariable: aktiv, das Log nennt sie');
$setzeBilanz([]);

// Vorzeichen umkehren (B77, Burkhard 14.10.2026): Der Marstek Venus E meldet positiv = laden. Der Haken steht je Zeile;
// der Selbsttest nennt den Rohwert und wie er zählt.
$jetzt = static fn (): string => (string)strtok((string)(oderNull(static fn () => \Closure::bind(fn () => $this->deviceIndex()->getState(['period' => 'now'])['text'], $m, HomeAgent::class)()) ?? ''), "\n");
$setzeBilanz([$bilanzZeile('battery', 'Battery', 0, 0, $leistung, 0, true)]);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Energy balance: battery discharge power "Battery" POWER reads 26 W now and counts as battery charge 26 W, reversed by the checkbox'), 'Selbsttest: Batterie umgekehrt, positiv zählt als Laden: ' . $test);
pruefe(str_contains($jetzt(), 'battery charge 26 W'), 'get_state period=now zählt die Batterie als Laden: ' . $jetzt());
$setzeBilanz([$bilanzZeile('battery', 'Battery', 0, 0, $leistung)]);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Energy balance: battery discharge power "Battery" POWER reads 26 W now and counts as battery discharge 26 W') && !str_contains($test, 'battery charge 26 W'), 'Selbsttest ohne Haken: positiv zählt als Entladen: ' . $test);
pruefe(str_contains($jetzt(), 'battery discharge 26 W'), 'get_state ohne Haken: Entladen: ' . $jetzt());
$setzeBilanz([$bilanzZeile('grid', 'Grid', 0, 0, $leistung, 0, true)]);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Energy balance: grid import power "Grid" POWER reads 26 W now and counts as grid export 26 W, reversed by the checkbox'), 'Selbsttest: Netz umgekehrt, positiv zählt als Einspeisung: ' . $test);
$setzeBilanz([]);

// Ein Zähler, der keine Energie zählt (Wasser, Gas), fällt im Selbsttest auf
$wasser = variable(VARIABLETYPE_FLOAT, 352171.0);
IPS_SetName($wasser, 'WASSER');
IPS_CreateVariableProfile('VoiceControlTest.m3', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileText('VoiceControlTest.m3', '', ' m³');
IPS_SetVariableCustomProfile($wasser, 'VoiceControlTest.m3');
AC_SetLoggingStatus($archiv, $wasser, true);
AC_SetAggregationType($archiv, $wasser, 1);
IPS_SetProperty($iid, 'Devices', json_encode([['EnergyVariableID' => $wasser] + $entfeuchter]));
$setzeBilanz([$bilanzZeile('grid', 'Grid', $wasser)]);
$selbsttest = $m->RunSelfTest();
pruefe(str_contains($selbsttest, 'Note: Entfeuchter (Keller): the energy meter WASSER (#' . $wasser . ') counts in m³, not in kWh, so it is left out of the consumption'), 'Selbsttest: Gerätezähler in m³: ' . $selbsttest);
pruefe(str_contains($selbsttest, 'Note: energy balance: grid import "Grid" WASSER (#' . $wasser . ') counts in m³, not in kWh, so there is no house consumption'), 'Selbsttest: Bilanzzähler in m³: ' . $selbsttest);
$setzeBilanz([]);

/* --- Heizungs-Sollwert (10.10.2026): Typ thermostat, Bereich aus Profil oder Darstellung ----- */

pruefe(($felder['thermostat']['SetpointVariableID']['visible'] ?? false) === true && ($felder['thermostat']['SetpointVariableID']['caption'] ?? '') === 'Setpoint'
    && ($felder['thermostat']['SetpointVariableID']['type'] ?? '') === 'SelectVariable', 'Thermostat: Feld Sollwert im Dialog');
pruefe(($felder['thermostat']['StateVariableID']['caption'] ?? '') === 'Current temperature' && ($felder['thermostat']['LevelVariableID']['visible'] ?? true) === false, 'Thermostat: Ist-Temperatur, keine Stufe');
pruefe(($felder['thermostat']['Invert']['visible'] ?? true) === false && ($felder['thermostat']['ReadOnly']['visible'] ?? false) === true, 'Thermostat: kein „Umgekehrt“, aber „Nur abfragen“');
// Klimagerät = Thermostat mit Modus und Lüfterstufe (B19, 13.10.2026)
pruefe(($felder['thermostat']['ModeVariableID']['visible'] ?? false) === true && ($felder['thermostat']['ModeVariableID']['caption'] ?? '') === 'Mode'
    && ($felder['thermostat']['FanVariableID']['visible'] ?? false) === true && ($felder['thermostat']['FanVariableID']['caption'] ?? '') === 'Fan speed', 'Thermostat: Felder Modus und Lüfterstufe im Dialog');
pruefe(($felder['light']['SetpointVariableID']['visible'] ?? true) === false, 'beim Licht gibt es keinen Sollwert');
// Ventilstellung (B101): drei Felder nebeneinander, nur beim Thermostat
pruefe(array_map(static fn (string $f): string => ($felder['thermostat'][$f]['visible'] ?? false) ? ($felder['thermostat'][$f]['caption'] ?? '') : '', ['ValveVariableID', 'Valve2VariableID', 'Valve3VariableID'])
    === ['Valve position', 'Valve position 2', 'Valve position 3'] && ($felder['thermostat']['ValveRow']['type'] ?? '') === 'RowLayout' && ($felder['thermostat']['ValveRow']['visible'] ?? false) === true,
    'Thermostat: drei Ventilfelder in einer Zeile: ' . json_encode($felder['thermostat']['ValveRow'] ?? null, JSON_UNESCAPED_UNICODE));
pruefe(($felder['light']['ValveRow']['visible'] ?? true) === false && ($felder['humidifier']['ValveRow']['visible'] ?? true) === false, 'Licht und Entfeuchter ohne Ventilzeile');
pruefe(in_array(['caption' => 'Thermostat', 'value' => 'thermostat'], $felder['light']['Type']['options'] ?? [], true), 'Typauswahl mit Thermostat');

// Wertebereich des Sollwerts: Darstellung (HomeAssistant-Modul), sonst Profil; Sonderwerte am Rand
// mit Text statt Zahl („On“ bei Temperature.HM_30.5 am nuc) zählen nicht dazu.
$anlage = new SymconDeviceBackend(static fn (string $t): string => $t);
$sollbereich = static fn (int $id): mixed => oderNull(static fn () => $anlage->setpointRange($id));
IPS_CreateVariableProfile('Temperature.HM_30.5', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileValues('Temperature.HM_30.5', 6, 30.5, 0.5);
IPS_SetVariableProfileText('Temperature.HM_30.5', '', ' °C');
IPS_SetVariableProfileDigits('Temperature.HM_30.5', 1);
foreach ([[16, '16,0'], [17, '17,0'], [21, '21,0'], [30.5, 'On']] as [$wert, $text]) {
    IPS_SetVariableProfileAssociation('Temperature.HM_30.5', $wert, $text, '', -1);
}
$soll = variable(VARIABLETYPE_FLOAT, 21.0);
IPS_SetName($soll, 'SET_TEMPERATURE');
IPS_SetVariableCustomProfile($soll, 'Temperature.HM_30.5');
$sollAktion = IPS_CreateScript(0);
IPS_SetScriptContent($sollAktion, '<?php SetValue($_IPS["VARIABLE"], $_IPS["VALUE"]);');
IPS_SetVariableCustomAction($soll, $sollAktion);
pruefe($sollbereich($soll) === ['min' => 6.0, 'max' => 30.0, 'step' => 0.5], 'Profil wie am nuc: 30,5 „On“ ist ein Sonderwert, „16,0“ eine Zahl: ' . json_encode($sollbereich($soll)));
$sollAlt = variable(VARIABLETYPE_FLOAT, 100.0);
IPS_SetVariableCustomProfile($sollAlt, '~Temperature.HM');
pruefe($sollbereich($sollAlt) === ['min' => 6.0, 'max' => 30.0, 'step' => 0.5], '~Temperature.HM (HM-CC-TC): 6 bis 30: ' . json_encode($sollbereich($sollAlt)));
IPS_CreateVariableProfile('VoiceControlTest.SollAusEin', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileValues('VoiceControlTest.SollAusEin', 4.5, 30.5, 0.5);
IPS_SetVariableProfileAssociation('VoiceControlTest.SollAusEin', 4.5, 'Aus', '', -1);
IPS_SetVariableProfileAssociation('VoiceControlTest.SollAusEin', 30.5, 'Ein', '', -1);
$sollAusEin = variable(VARIABLETYPE_FLOAT, 20.0);
IPS_SetVariableCustomProfile($sollAusEin, 'VoiceControlTest.SollAusEin');
pruefe($sollbereich($sollAusEin) === ['min' => 5.0, 'max' => 30.0, 'step' => 0.5], 'Sonderwerte an beiden Rändern fallen heraus: ' . json_encode($sollbereich($sollAusEin)));
// Profil ohne Schrittweite, gelesen an einer betreuten Anlage (16.10.2026, Homematic-IP-Wandthermostate): Einträge
// 15 bis 24, „On“ bei 30,5. Vorher blieb 30,5 im Bereich, „+“ bei 30 öffnete das Ventil ganz. Ohne Schrittweite
// endet der Bereich 0,5 vor dem Sonderwert; die Einträge begrenzen die Eingabe nicht (Burkhard 16.10.2026).
IPS_CreateVariableProfile('Temperature.HM_my', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileValues('Temperature.HM_my', 6, 30.5, 0);
IPS_SetVariableProfileText('Temperature.HM_my', '', ' °C');
IPS_SetVariableProfileDigits('Temperature.HM_my', 1);
foreach ([[15, '15,0'], [16, '16,0'], [17, '17,0'], [18, '18,0'], [19, '19,0'], [20, '20,0'], [20.5, '20,5'], [21, '21,0'], [21.5, '21,5'], [22, '22,0'], [22.5, '22,5'], [23, '23,0'], [23.5, '23,5'], [24, '24,0'], [30.5, 'On']] as [$wert, $text]) {
    IPS_SetVariableProfileAssociation('Temperature.HM_my', $wert, $text, '', -1);
}
$sollOhneSchritt = variable(VARIABLETYPE_FLOAT, 22.0);
IPS_SetVariableCustomProfile($sollOhneSchritt, 'Temperature.HM_my');
// Ohne Schrittweite gilt der kleinste Abstand der Einträge mit Zahlen als Raster (B81, Burkhard 18.10.2026): Der Selbsttest
// meldete dort „in Schritten von 0“, set_state rundete gar nicht, die Karte nahm stillschweigend 0,5.
pruefe($sollbereich($sollOhneSchritt) === ['min' => 6.0, 'max' => 30.0, 'step' => 0.5], 'ohne Schrittweite: „On“ bei 30,5 fällt heraus, Ende 30, Raster aus den Einträgen 0,5: ' . json_encode($sollbereich($sollOhneSchritt)));
IPS_CreateVariableProfile('HomeAgentTest.SollOhneRaster', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileValues('HomeAgentTest.SollOhneRaster', 6, 30, 0);
$sollOhneRaster = variable(VARIABLETYPE_FLOAT, 21.0);
IPS_SetVariableCustomProfile($sollOhneRaster, 'HomeAgentTest.SollOhneRaster');
pruefe($sollbereich($sollOhneRaster) === ['min' => 6.0, 'max' => 30.0, 'step' => 0.0], 'ohne Schrittweite und ohne Einträge bleibt sie 0: ' . json_encode($sollbereich($sollOhneRaster)));
// Grobe Einträge sind kein Raster (Review 18.10.2026, M2): Zwei Zahlen an den Rändern ergaben Schrittweite 24 (21 °C wurde
// 30 °C), Farbbänder bei 5, 18, 22 und 26 ergaben 4. Ein Raster braucht mindestens drei Abstände, alle ein Vielfaches des
// kleinsten, und höchstens 1.
$grob = static function (string $name, array $eintraege) use ($sollbereich): ?array {
    IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
    IPS_SetVariableProfileValues($name, 5, 30, 0);
    foreach ($eintraege as [$wert, $text]) {
        IPS_SetVariableProfileAssociation($name, $wert, $text, '', -1);
    }
    $id = variable(VARIABLETYPE_FLOAT, 21.0);
    IPS_SetVariableCustomProfile($id, $name);
    return $sollbereich($id);
};
$r = $grob('HomeAgentTest.Raender', [[6, '6,0'], [30, '30,0']]);
pruefe(($r['step'] ?? null) === 0.0, 'zwei Einträge an den Rändern sind kein Raster: ' . json_encode($r));
$r = $grob('HomeAgentTest.Farbband', [[5, '5'], [18, '18'], [22, '22'], [26, '26']]);
pruefe(($r['step'] ?? null) === 0.0, 'Farbbänder 5, 18, 22, 26 sind kein Raster: ' . json_encode($r));
$r = $grob('HomeAgentTest.Luecke', [[15, '15,0'], [15.5, '15,5'], [16, '16,0'], [17.25, '17,25']]);
pruefe(($r['step'] ?? null) === 0.0, 'ein Abstand, der kein Vielfaches des kleinsten ist, ergibt kein Raster: ' . json_encode($r));
$r = $grob('HomeAgentTest.Dicht', [[15, '15,0'], [15.5, '15,5'], [16, '16,0'], [17, '17,0']]);
pruefe(($r['step'] ?? null) === 0.5, 'dichte Einträge mit einer Lücke bleiben ein Raster von 0,5: ' . json_encode($r));
// Ein Eintrag ohne Text (nur Farbe) oder mit Formatnamen zeigt den Wert selbst und ist kein Sonderwert (Review 18.10.2026,
// N7). Echt vom nuc gelesen (19.10.2026): „Bodenfeuchte“ 0 bis 100, Schritt 1, Einträge „%d“ ab 0; vorher begann der
// Bereich bei 1. Der Eintrag nur aus einem Leerzeichen ist angenommen (Farbband ohne Beschriftung; ein leerer Name löscht den Eintrag).
IPS_CreateVariableProfile('Bodenfeuchte', VARIABLETYPE_INTEGER);
IPS_SetVariableProfileValues('Bodenfeuchte', 0, 100, 1);
IPS_SetVariableProfileText('Bodenfeuchte', '', ' %');
foreach ([[0, 16711680], [8, 16743936], [25, 16776960], [30, 8322816], [35, 65280], [40, 65406], [45, 65535], [48, 32511]] as [$wert, $farbe]) {
    IPS_SetVariableProfileAssociation('Bodenfeuchte', $wert, '%d', '', $farbe);
}
$feuchteFormat = variable(VARIABLETYPE_INTEGER, 40);
IPS_SetVariableCustomProfile($feuchteFormat, 'Bodenfeuchte');
pruefe($sollbereich($feuchteFormat) === ['min' => 0.0, 'max' => 100.0, 'step' => 1.0], 'Formatname „%d“ am Rand ist kein Sonderwert: ' . json_encode($sollbereich($feuchteFormat)));
$r = $grob('HomeAgentTest.FarbeAmRand', [[5, ' '], [30, ' ']]);
pruefe(($r['min'] ?? null) === 5.0 && ($r['max'] ?? null) === 30.0, 'Einträge ohne Text an den Rändern sind keine Sonderwerte: ' . json_encode($r));
$r = $grob('HomeAgentTest.OnAmRand', [[30, 'On']]);
pruefe(($r['max'] ?? null) === 29.5, 'ein Text am Rand bleibt ein Sonderwert: ' . json_encode($r));

// Farbmodus neben der Farbvariable (16.10.2026): Ident endet auf color_mode, wie bei Zigbee2MQTT, dem
// HomeAssistant-Modul (auch mit Entitätsnamen davor) und Matter; andere Geschwister zählen nicht.
$lampe = IPS_CreateCategory();
$farbe = variable(VARIABLETYPE_INTEGER, 0xFF0000);
IPS_SetParent($farbe, $lampe);
$helligkeit = variable(VARIABLETYPE_INTEGER, 100);
IPS_SetParent($helligkeit, $lampe);
IPS_SetIdent($helligkeit, 'brightness');
pruefe(oderNull(static fn () => $anlage->colorMode($farbe)) === null, 'ohne Farbmodus-Variable: null');
$modus = variable(VARIABLETYPE_STRING, 'XY');
IPS_SetParent($modus, $lampe);
IPS_SetIdent($modus, 'light_wohnzimmer_licht_esstisch_color_mode');
pruefe(oderNull(static fn () => $anlage->colorMode($farbe)) === ['ident' => 'light_wohnzimmer_licht_esstisch_color_mode', 'value' => 'XY'], 'Farbmodus neben der Farbe gefunden: ' . json_encode(oderNull(static fn () => $anlage->colorMode($farbe))));
pruefe(oderNull(static fn () => $anlage->colorMode(69998)) === null, 'unbekannte Variable: null');
$haSoll = variable(VARIABLETYPE_FLOAT, 21.5);
IPS_SetVariableCustomPresentation($haSoll, ['PRESENTATION' => VARIABLE_PRESENTATION_SLIDER, 'MIN' => 6, 'MAX' => 30, 'STEP_SIZE' => 0.5, 'SUFFIX' => ' °C']);
pruefe($sollbereich($haSoll) === ['min' => 6.0, 'max' => 30.0, 'step' => 0.5], 'Darstellung Schieberegler (HomeAssistant-Modul): ' . json_encode($sollbereich($haSoll)));
pruefe($sollbereich(variable(VARIABLETYPE_FLOAT, 20.0)) === null && $sollbereich(69999) === null, 'ohne Profil und Darstellung oder ohne Variable: unbekannt');

// Freigabeliste mit Thermostat: Schema, Abfrage, Stellen, Selbsttest, Validierung
$ist = variable(VARIABLETYPE_FLOAT, 21.7);
IPS_SetVariableCustomProfile($ist, '~Temperature');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Heizung', 'Aliases' => 'Thermostat', 'Type' => 'thermostat', 'StateVariableID' => $ist, 'SetpointVariableID' => $soll, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Thermostat mit Sollwert: aktiv');
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(($schema['temperature']['type'] ?? '') === 'number' && str_contains($schema['temperature']['description'] ?? '', 'Target temperature in °C'), 'set_state hat temperature: ' . json_encode($schema['temperature'] ?? null));
pruefe(!isset($schema['percent']) && ($schema['type']['enum'] ?? []) === ['thermostat'], 'nur ein Thermostat: kein percent, Typ thermostat: ' . json_encode(array_keys($schema)));
// 30,5 „On“ im Profil ist ein Sonder-Sollwert: command bietet nur on an, und die Beschreibung sagt, wofür (26.10.2026).
pruefe(($schema['command']['enum'] ?? null) === ['on'] && str_contains($schema['command']['description'] ?? '', 'special setpoint On/Off, only with type=thermostat or its name'),
    'Sonder-Sollwert „On“: command mit on und seiner Beschreibung: ' . json_encode($schema['command'] ?? null));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', '"Set the heating in the guest room to 21 degrees" → room=Gast, temperature=21.'), 'die Beschreibung nennt ein Beispiel: ' . ($werkzeuge['set_state']['description'] ?? ''));
pruefe(in_array('thermostat', $werkzeuge['get_state']['inputSchema']['properties']['type']['enum'] ?? [], true), 'get_state kennt den Typ thermostat');
$text = $m->QueryState('Gast', 'thermostat', '', false);
pruefe(str_contains($text, 'Gast | Heizung | thermostat | setpoint 21 °C (currently ' . GetValueFormatted($ist) . ')'), 'Abfrage über den Kernel-Stub, die Ist-Temperatur als Anzeigetext der Anlage: ' . $text);
$aufruf = new ReflectionMethod(HomeAgent::class, 'callTool');
$r = oderNull(static fn () => $aufruf->invoke($m, 'set_state', ['room' => 'Gast', 'temperature' => 22.5], null));
pruefe(is_array($r) && GetValue($soll) === 22.5, 'Stellen über das Werkzeug schreibt den Sollwert: ' . json_encode(GetValue($soll)) . ' ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Thermostat Heizung (Gast): 6 to 30 °C in steps of 0.5'), 'der Selbsttest nennt den Bereich des Sollwerts: ' . $test);
// Ohne bekannte Schrittweite sagt der Selbsttest das, statt „in Schritten von 0“ (B81)
IPS_SetVariableCustomProfile($soll, 'HomeAgentTest.SollOhneRaster');
pruefe(str_contains($m->RunSelfTest(), 'Thermostat Heizung (Gast): 6 to 30 °C without a fixed step'), 'ohne Schrittweite: ' . $m->RunSelfTest());
// Mit dem Profil der betreuten Anlage rundet set_state auf das Raster der Einträge (0,5)
IPS_SetVariableCustomProfile($soll, 'Temperature.HM_my');
oderNull(static fn () => $aufruf->invoke($m, 'set_state', ['room' => 'Gast', 'temperature' => 21.3], null));
pruefe(GetValue($soll) === 21.5, 'set_state rundet 21,3 auf 21,5: ' . json_encode(GetValue($soll)));
IPS_SetVariableCustomProfile($soll, 'Temperature.HM_30.5');
pruefe(!str_contains($test, 'Gast Heizung has no action'), 'die Ist-Temperatur braucht keine Aktion: ' . $test);
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('thermostat', $ist, 0, 0, 0, 0, 0, $soll));
pruefe(in_array(['SetpointLabel', 'value', 'SET_TEMPERATURE'], $m->formUpdates, true) && in_array(['SetpointVariableID', 'visible', true], $m->formUpdates, true), 'die Wahl des Sollwerts zieht den Spaltentext nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));

// Darstellung „Wert“ mit festem Text am Rand (nuc 25.10.2026, Mitschnitt): Homematic IP 4,5 bis 30,5, Intervalle „Off“ bei
// 4,5 und „On“ bei 30,5. Vorher galt nur der Rand eines Profils als Sonderwert; mit der Darstellung blieb 30,5 im Bereich,
// die Zeile meldete „Soll 30.5 °C“ statt „On“, und set_state nahm 30,5 an.
$wertMitschnitt = json_decode((string)file_get_contents(__DIR__ . '/fixtures/nuc_2026-10-25_darstellung_wert.json'), true)['sollwerte'];
$wertSoll = [];
foreach ($wertMitschnitt as $s) {
    $id = variable($s['typ'], (float)$s['wert']);
    IPS_SetVariableCustomPresentation($id, $s['darstellung']);
    IPS_SetVariableCustomAction($id, $sollAktion);
    $wertSoll[] = $id;
}
pruefe($sollbereich($wertSoll[0]) === ['min' => 5.0, 'max' => 30.0, 'step' => 0.5], 'Darstellung Wert: „Off“ bei 4,5 und „On“ bei 30,5 fallen heraus: ' . json_encode($sollbereich($wertSoll[0])));
pruefe($sollbereich($wertSoll[2]) === ['min' => 5.0, 'max' => 30.0, 'step' => 0.5], 'ebenso am Wandthermostat HM-TC-IT: ' . json_encode($sollbereich($wertSoll[2])));
$wertEintraege = oderNull(static fn () => $anlage->options($wertSoll[0])) ?? [];
pruefe(in_array([30.5, 'On'], $wertEintraege, true) && in_array([4.5, 'Off'], $wertEintraege, true), 'die festen Texte der Intervalle sind Einträge: ' . json_encode($wertEintraege));
// Zeile und set_state folgen aus Bereich und Einträgen (check-sollwert.php); den Anzeigetext eines Schiebereglers bildet der
// Kernel-Stub nicht, deshalb hier nur das Backend.

// Ventilstellung (B101, Mitschnitt nuc 25.10.2026): VALVE_STATE eines Homematic-IP-Thermostats ist der Adaptionsstatus
// (Profil HM.ValveState mit benannten Zuständen), die Stellung steht in LEVEL. Der Selbsttest nennt eine Ventilvariable,
// deren Einträge nur Namen tragen; eine Stellung mit ~Intensity.100 oder ~Intensity.1 bleibt still.
$ventilMitschnitt = fixture('nuc_2026-10-25_ventile.json')['variablen'];
IPS_CreateVariableProfile('HM.ValveState', VARIABLETYPE_INTEGER);
foreach ($ventilMitschnitt['36250']['optionen'] as [$wert, $text]) {
    IPS_SetVariableProfileAssociation('HM.ValveState', $wert, $text, '', -1);
}
$adaption = variable(VARIABLETYPE_INTEGER, 4);
IPS_SetName($adaption, 'VALVE_STATE');
IPS_SetVariableCustomProfile($adaption, 'HM.ValveState');
$stellung = variable(VARIABLETYPE_FLOAT, 0.68);
IPS_SetName($stellung, 'LEVEL');
IPS_SetVariableCustomProfile($stellung, '~Intensity.1');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Heizung', 'Aliases' => '', 'Type' => 'thermostat', 'StateVariableID' => $ist, 'SetpointVariableID' => $soll, 'ValveVariableID' => $stellung, 'Invert' => false],
    ['Room' => 'Bad', 'Name' => 'Heizung', 'Aliases' => '', 'Type' => 'thermostat', 'StateVariableID' => $ist, 'SetpointVariableID' => $soll, 'ValveVariableID' => $stellung, 'Valve3VariableID' => $adaption, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Note: Heizung (Bad): the valve position VALVE_STATE (#' . $adaption . ') has named states (STATE_NOT_AVAILABLE, RUN_TO_START, …), so it is a status and not a position; Homematic IP keeps the position in LEVEL'), 'Selbsttest nennt den Adaptionsstatus als Ventil: ' . $test);
pruefe(!str_contains($test, 'Heizung (Gast): the valve position'), 'LEVEL bleibt still: ' . $test);
pruefe(in_array($stellung, $m->GetReferenceList(), true) && in_array($adaption, $m->GetReferenceList(), true), 'die Ventile sind als Referenz angemeldet');
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('thermostat', $ist, 0, SetpointVariableID: $soll, Valve2VariableID: $stellung));
pruefe(in_array(['Valve2Label', 'value', 'LEVEL'], $m->formUpdates, true) && in_array(['ValveLabel', 'value', '-'], $m->formUpdates, true)
    && in_array(['ValveRow', 'visible', true], $m->formUpdates, true), 'die Wahl eines Ventils zieht den Spaltentext nach: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged('light', 0, 0));
pruefe(in_array(['ValveRow', 'visible', false], $m->formUpdates, true), 'beim Licht verschwindet die Ventilzeile: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$ventilHinweis = '';
foreach (flach(json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/form.json'), true)['elements']) as $e) {
    $ventilHinweis = str_starts_with((string)($e['caption'] ?? ''), 'Hint for scripts') ? $e['caption'] : $ventilHinweis;
}
$ventilHinweisDe = (string)($de[$ventilHinweis] ?? '');
pruefe(str_contains($ventilHinweis, 'ValveVariableID, Valve2VariableID and Valve3VariableID') && str_contains($ventilHinweis, 'LEVEL')
    && str_contains($ventilHinweisDe, 'ValveVariableID, Valve2VariableID und Valve3VariableID') && str_contains($ventilHinweisDe, 'LEVEL'), 'der Hinweistext nennt die Ventilfelder, auch deutsch');

$sollOhneAktion = variable(VARIABLETYPE_FLOAT, 20.0);
IPS_SetVariableCustomProfile($sollOhneAktion, '~Temperature.HM');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Heizung', 'Aliases' => '', 'Type' => 'thermostat', 'StateVariableID' => $ist, 'SetpointVariableID' => $sollOhneAktion, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(str_contains($m->RunSelfTest(), 'Note: Heizung (Gast) has no action on its setpoint, the assistant can read it but not set it'), 'Sollwert ohne Aktion fällt im Selbsttest auf: ' . $m->RunSelfTest());
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Gast', 'Name' => 'Heizung', 'Aliases' => '', 'Type' => 'thermostat', 'StateVariableID' => $ist, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && str_contains(implode("\n", array_column($m->logs(), 'Message')), 'Device "Heizung" (Gast): no variable selected for Setpoint'), 'Thermostat ohne Sollwert: aktiv, das Log nennt es');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Rollo', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'MovingVariableID' => $laeuft, 'Invert' => false],
]));
IPS_ApplyChanges($iid);

/* --- Alexa-Import (build 37/39): Vorschläge im Fenster, freigegeben wird nur, was angehakt ist --- */

// Aktionen nach Namen, auch innerhalb einer Zeile (RowLayout)
$aktionen = static function () use ($m): array {
    $flach = [];
    foreach (json_decode($m->GetConfigurationForm(), true)['actions'] ?? [] as $element) {
        foreach (($element['type'] ?? '') === 'RowLayout' ? $element['items'] : [$element] as $e) {
            if (isset($e['name'])) {
                $flach[$e['name']] = $e;
            }
        }
    }
    return $flach;
};
$zeilen = array_values(array_filter(json_decode($m->GetConfigurationForm(), true)['actions'] ?? [], static fn (array $e): bool => ($e['type'] ?? '') === 'RowLayout'));
pruefe(array_filter($zeilen, static fn (array $z): bool => array_column($z['items'], 'name') === ['AlexaInstance', 'ImportAlexa']) !== [], 'Auswahl und Knopf stehen in einer Zeile (Burkhard: Platz sparen)');
pruefe(($aktionen()['AlexaInstance']['visible'] ?? true) === false, 'ohne Alexa-Instanz ist die Auswahl unsichtbar: ' . json_encode($aktionen()['AlexaInstance'] ?? null));

// Ersatz für das Alexa-Modul von Symcon: echte GUID, Listen als Properties wie am nuc (#10110)
final class AlexaErsatz extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();
        foreach (['DeviceGenericSwitch', 'DeviceLightSwitch', 'DeviceLightDimmer', 'DeviceLock', 'DeviceShutter', 'DeviceThermostat', 'DeviceTemperatureSensor', 'DeviceSimpleScene'] as $liste) {
            $this->RegisterPropertyString($liste, '[]');
        }
    }
}
$alexa = IPS\ObjectManager::registerObject(1 /* Instance */);
IPS\InstanceManager::createInstance($alexa, ['ModuleID' => '{CC759EB6-7821-4AA5-9267-EF08C6A6A5B3}', 'ModuleName' => 'Alexa', 'ModuleType' => 0, 'Class' => AlexaErsatz::class]);
IPS_SetName($alexa, 'Alexa');
$kuechenlicht = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetName($kuechenlicht, 'STATE');
$flurlicht = variable(VARIABLETYPE_BOOLEAN, false);
$schloss = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetProperty($alexa, 'DeviceLightSwitch', json_encode([
    ['Status' => 'OK', 'ID' => '1', 'Name' => 'Deckenlicht Küche', 'PowerControllerID' => $kuechenlicht],
    ['Status' => 'OK', 'ID' => '3', 'Name' => 'Deckenlicht Flur', 'PowerControllerID' => $flurlicht],
]));
IPS_SetProperty($alexa, 'DeviceLock', json_encode([['Status' => 'OK', 'ID' => '2', 'Name' => 'Tür Küche', 'LockControllerID' => $schloss]]));
IPS_ApplyChanges($alexa);
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Küche', 'Aliases' => '', 'Floor' => ''], ['Name' => 'Flur', 'Aliases' => '', 'Floor' => '']]));
IPS_ApplyChanges($iid);
$vorher = IPS_GetProperty($iid, 'Devices');

$auswahl = $aktionen()['AlexaInstance'] ?? [];
pruefe(($auswahl['type'] ?? '') === 'Select' && ($auswahl['visible'] ?? false) === true && ($auswahl['options'] ?? []) === [['caption' => 'Alexa (#' . $alexa . ')', 'value' => $alexa]] && ($auswahl['value'] ?? 0) === $alexa, 'Auswahl nennt die Alexa-Instanz und wählt sie vor: ' . json_encode($auswahl, JSON_UNESCAPED_UNICODE));
pruefe(($aktionen()['ImportAlexa']['onClick'] ?? '') === 'HAGT_UIImportAlexa($id, $AlexaInstance);' && ($aktionen()['ImportAlexa']['visible'] ?? false) === true, 'Knopf für den Vorschlag: ' . json_encode($aktionen()['ImportAlexa'] ?? null));
$fenster = $aktionen()['AlexaPopup'] ?? [];
$elemente = array_column($fenster['popup']['items'] ?? [], null, 'name');
pruefe(($fenster['type'] ?? '') === 'PopupAlert' && ($fenster['visible'] ?? true) === false, 'das Vorschlagsfenster ist ein PopupAlert und anfangs zu: ' . json_encode(array_diff_key($fenster, ['popup' => 1])));
pruefe(array_column($elemente['AlexaProposals']['columns'] ?? [], 'name') === ['Take', 'Room', 'Name', 'Type', 'Aliases', 'Index'] && (($elemente['AlexaProposals']['columns'][0]['edit']['type'] ?? '') === 'CheckBox'), 'Vorschlagsliste mit Haken je Zeile: ' . json_encode(array_column($elemente['AlexaProposals']['columns'] ?? [], 'name')));
pruefe(isset($elemente['AlexaSummary']) && str_contains($fenster['popup']['buttons'][0]['onClick'] ?? '', 'HAGT_UIApplyAlexa($id, json_encode($ausgewaehlt))'), 'Meldung im Fenster und Knopf „Ausgewählte freigeben“: ' . json_encode($fenster['popup']['buttons'] ?? null));
pruefe((array_column($elemente['AlexaProposals']['columns'] ?? [], null, 'name')['Room']['edit']['type'] ?? '') === 'ValidationTextBox' && str_contains($fenster['popup']['buttons'][0]['onClick'] ?? '', "[\$zeile['Index'], \$zeile['Room']]"), 'der Raum ist im Fenster bearbeitbar und geht mit der Nummer an das Modul: ' . ($fenster['popup']['buttons'][0]['onClick'] ?? ''));

$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIImportAlexa($alexa));
$felder = [];
foreach ($m->formUpdates as [$feld, $parameter, $wert]) {
    $felder[$feld . '.' . $parameter] = $wert;
}
$vorschlaege = json_decode((string)($felder['AlexaProposals.values'] ?? '[]'), true);
pruefe(str_starts_with($meldung, '2 device(s) proposed, 0 already released, 1 without a matching type (lock 1)') && ($felder['AlexaSummary.caption'] ?? '') === $meldung, 'Meldung im Fenster: ' . $meldung);
pruefe(($felder['AlexaPopup.visible'] ?? null) === true, 'das Fenster öffnet sich');
pruefe(count($vorschlaege) === 2 && ($vorschlaege[0] ?? null) === ['Take' => true, 'Room' => 'Küche', 'Name' => 'Deckenlicht', 'Type' => 'Light', 'Aliases' => 'Deckenlicht Küche', 'Index' => 0], 'Vorschläge mit vorbelegtem Haken: ' . json_encode($vorschlaege, JSON_UNESCAPED_UNICODE));
pruefe(!isset($felder['Devices.values']) && IPS_GetProperty($iid, 'Devices') === $vorher, 'die Freigabeliste bleibt beim Vorschlagen unberührt');

// Alle oder keine anhaken: Knöpfe im Fenster (ein Knopf in popup.buttons schlösse es ohne Ausgabe)
$knoepfe = [];
foreach ($fenster['popup']['items'] ?? [] as $element) {
    foreach (($element['type'] ?? '') === 'RowLayout' ? $element['items'] : [] as $knopf) {
        $knoepfe[$knopf['caption'] ?? ''] = $knopf['onClick'] ?? '';
    }
}
pruefe($knoepfe === ['Tick all' => 'HAGT_UISetAlexaTakes($id, true);', 'Tick none' => 'HAGT_UISetAlexaTakes($id, false);'], 'Knöpfe „Alle anhaken“ und „Keine anhaken“ über der Liste: ' . json_encode($knoepfe));
$haken = static function (bool $an) use ($m): ?array {
    $m->formUpdates = [];
    oderNull(static fn () => $m->UISetAlexaTakes($an));
    $werte = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'AlexaProposals' && $u[1] === 'values'));
    return isset($werte[0]) ? array_column(json_decode((string)$werte[0][2], true), 'Take') : null;
};
pruefe($haken(false) === [false, false], 'keine anhaken: ' . json_encode($haken(false)));
pruefe($haken(true) === [true, true], 'alle anhaken: ' . json_encode($haken(true)));

// Store-Richtlinie 13 (Review 28.10.2026): Properties gehören dem Anwender. Die angehakten Vorschläge kommen per
// UpdateFormField in die Listen des Formulars, gespeichert wird erst mit „Übernehmen“. $uebernehmen spielt die Konsole
// nach (Doku List, „Speichern und Laden von Listen“): Spalten ohne edit und save fallen weg, ebenso rowColor, Werte
// ohne Spalte bleiben.
$ohneEdit = ['Devices' => [], 'Rooms' => []];
$sammeln = static function (array $elemente) use (&$sammeln, &$ohneEdit): void {
    foreach ($elemente as $element) {
        if (!is_array($element)) {
            continue;
        }
        if (isset($ohneEdit[$element['name'] ?? ''])) {
            foreach ($element['columns'] as $spalte) {
                if (!isset($spalte['edit']) && !($spalte['save'] ?? false)) {
                    $ohneEdit[$element['name']][] = $spalte['name'];
                }
            }
        }
        $sammeln($element['items'] ?? []);
    }
};
$sammeln(json_decode((string)file_get_contents(__DIR__ . '/../HomeAgent/form.json'), true)['elements']);
// seit 13.11.2026 hat auch die Raumliste zwei Textspalten (Temperatur und Luftfeuchte des Raums)
pruefe(in_array('StateLabel', $ohneEdit['Devices'], true) && $ohneEdit['Rooms'] === ['TemperatureLabel', 'HumidityLabel'], 'Beschriftungsspalten der Geräte- und der Raumliste werden nicht gespeichert: ' . json_encode($ohneEdit));
$listenImFormular = static function () use ($m): array {
    $listen = [];
    foreach ($m->formUpdates as [$feld, $parameter, $wert]) {
        if (in_array($feld, ['Devices', 'Rooms'], true) && $parameter === 'values') {
            $listen[$feld] = json_decode((string)$wert, true);
        }
    }
    return $listen;
};
$uebernehmen = static function (array $listen) use ($iid, $ohneEdit): void {
    foreach ($listen as $liste => $zeilen) {
        $weg = array_flip(array_merge($ohneEdit[$liste], ['rowColor']));
        IPS_SetProperty($iid, $liste, (string)json_encode(array_map(static fn (array $zeile): array => array_diff_key($zeile, $weg), $zeilen)));
    }
    IPS_ApplyChanges($iid);
};

$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIApplyAlexa('[1]'));
$imFormular = $listenImFormular();
$geraeteImFormular = $imFormular['Devices'] ?? [];
$neu = end($geraeteImFormular) ?: [];
// Ein Popup-Knopf zeigt jede Ausgabe rot im Popup, außer sie beginnt mit „MESSAGE:“ (Doku PopupAlert, buttons).
pruefe($meldung === 'MESSAGE:1 device(s) added to the device list, save them with "Apply".', 'Erfolg als Meldungsdialog mit Hinweis auf Übernehmen: ' . $meldung);
pruefe(IPS_GetProperty($iid, 'Devices') === $vorher, 'das Freigeben schreibt keine Property (Store-Richtlinie 13)');
pruefe(count($imFormular['Devices'] ?? []) === count(json_decode($vorher, true)) + 1 && ($neu['Room'] ?? '') === 'Flur' && ($neu['StateVariableID'] ?? 0) === $flurlicht && ($neu['StateLabel'] ?? '-') !== '-', 'die Geräteliste im Formular bekommt die angehakte Zeile mit Beschriftung: ' . json_encode($neu, JSON_UNESCAPED_UNICODE));
pruefe(!isset($imFormular['Rooms']) && in_array(['AlexaPopup', 'visible', false], $m->formUpdates, true), 'ohne neuen Raum bleibt die Raumliste, das Fenster geht zu');
$uebernehmen($imFormular);
$liste = json_decode(IPS_GetProperty($iid, 'Devices'), true);
$neu = end($liste) ?: [];
pruefe(count($liste) === count(json_decode($vorher, true)) + 1 && ($neu['Room'] ?? '') === 'Flur' && ($neu['StateVariableID'] ?? 0) === $flurlicht && !isset($neu['StateLabel']), 'nach dem Übernehmen ist nur die angehakte Zeile gespeichert: ' . json_encode($neu, JSON_UNESCAPED_UNICODE));
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Instanz aktiv');
pruefe((string)oderNull(static fn () => $m->UIApplyAlexa('[0]')) === 'Propose devices first.', 'ohne neuen Vorschlag gibt es nichts freizugeben');
oderNull(static fn () => $m->UIImportAlexa($alexa));
$m->formUpdates = [];
pruefe((string)oderNull(static fn () => $m->UIApplyAlexa('[]')) === 'Nothing was selected.' && $listenImFormular() === [], 'ohne Haken ändert sich keine Liste');
$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIImportAlexa($alexa));
pruefe(str_starts_with($meldung, '1 device(s) proposed, 1 already released'), 'beim nächsten Vorschlag ist das Flurlicht schon freigegeben: ' . $meldung);

// Stufe 1 der Räume (Burkhard, 10.10.2026): Raum im Fenster ändern, ein neuer Raum kommt in die Raumliste
$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIApplyAlexa('[[0, "Wohnküche"]]'));
$imFormular = $listenImFormular();
pruefe($meldung === 'MESSAGE:1 device(s) added to the device list and 1 room(s) to the room list, save them with "Apply".', 'Meldung nennt den neuen Raum: ' . $meldung);
pruefe(array_column($imFormular['Rooms'] ?? [], 'Name') === ['Küche', 'Flur', 'Wohnküche'] && count(json_decode(IPS_GetProperty($iid, 'Rooms'), true)) === 2, 'der neue Raum steht in der Raumliste des Formulars, gespeichert ist er noch nicht: ' . json_encode($imFormular['Rooms'] ?? null, JSON_UNESCAPED_UNICODE));// Bis zum Übernehmen zählt das Eingetragene als freigegeben; ein zweiter Vorschlag böte es sonst noch einmal an, und
// sein Freigeben ersetzte die Liste ohne das erste.
$meldung = (string)oderNull(static fn () => $m->UIImportAlexa($alexa));
pruefe(str_starts_with($meldung, '0 device(s) proposed, 2 already released'), 'eingetragen, aber nicht übernommen, zählt als freigegeben: ' . $meldung);
$uebernehmen($imFormular);
$liste = json_decode(IPS_GetProperty($iid, 'Devices'), true);
$raumNamen = array_column(json_decode(IPS_GetProperty($iid, 'Rooms'), true), 'Name');
pruefe((end($liste)['Room'] ?? '') === 'Wohnküche' && $raumNamen === ['Küche', 'Flur', 'Wohnküche'], 'Gerät im geänderten Raum, der Raum steht in der Raumliste: ' . json_encode($raumNamen, JSON_UNESCAPED_UNICODE));
IPS_SetProperty($iid, 'Devices', $vorher);
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Küche', 'Aliases' => 'Kochen', 'Floor' => ''], ['Name' => 'Flur', 'Aliases' => '', 'Floor' => '']]));
IPS_ApplyChanges($iid);
oderNull(static fn () => $m->UIImportAlexa($alexa));
$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIApplyAlexa('[[0, "kochen"], [1, " "]]'));
$imFormular = $listenImFormular();
// Ein neu geöffnetes Formular zeigt die gespeicherten Listen; was nicht übernommen wurde, ist dann wieder Vorschlag.
oderNull(static fn () => $m->GetConfigurationForm());
$meldung2 = (string)oderNull(static fn () => $m->UIImportAlexa($alexa));
pruefe(str_starts_with($meldung2, '2 device(s) proposed, 0 already released'), 'nach neuem Öffnen des Formulars zählt nur Gespeichertes: ' . $meldung2);
$uebernehmen($imFormular);
$liste = json_decode(IPS_GetProperty($iid, 'Devices'), true);
$neue = array_slice($liste, -2);
pruefe($meldung === 'MESSAGE:2 device(s) added to the device list, save them with "Apply".' && !isset($imFormular['Rooms']) && count(json_decode(IPS_GetProperty($iid, 'Rooms'), true)) === 2, 'ein Alias ist kein neuer Raum: ' . $meldung);
pruefe(array_column($neue, 'Room') === ['Küche', ''], 'der Alias wird zum Namen aus der Raumliste, ein geleerter Raum bleibt leer: ' . json_encode(array_column($neue, 'Room'), JSON_UNESCAPED_UNICODE));
IPS_SetProperty($iid, 'Devices', $vorher);
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Küche', 'Aliases' => '', 'Floor' => ''], ['Name' => 'Flur', 'Aliases' => '', 'Floor' => '']]));
IPS_ApplyChanges($iid);
// Raumvorschlag mit Etage (build 56): Liegen die Geräte eines vorgeschlagenen Raums unter verschiedenen
// Etagen-Kategorien, entsteht je Etage ein Raum mit dem gemeinsamen Namen als Alias (Burkhard, 10.10.2026).
$baum = static function (array $namen): int {
    $eltern = 0;
    foreach ($namen as $name) {
        $kategorie = IPS_CreateCategory();
        IPS_SetName($kategorie, $name);
        IPS_SetParent($kategorie, $eltern);
        $eltern = $kategorie;
    }
    return $eltern;
};
$dieleUnten = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetParent($dieleUnten, $baum(['Hardware', 'EG', 'Diele', 'Diele_EG_Schalter']));
$dieleOben = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetParent($dieleOben, $baum(['Hardware', 'OG', 'Diele', 'Diele_OG_Schalter']));
IPS_SetProperty($alexa, 'DeviceLightSwitch', json_encode([
    ['Status' => 'OK', 'ID' => '5', 'Name' => 'Diele Erdgeschoss', 'PowerControllerID' => $dieleUnten],
    ['Status' => 'OK', 'ID' => '6', 'Name' => 'Diele Obergeschoss', 'PowerControllerID' => $dieleOben],
]));
IPS_SetProperty($alexa, 'DeviceLock', '[]');
IPS_ApplyChanges($alexa);
$m->formUpdates = [];
oderNull(static fn () => $m->UIImportAlexa($alexa));
$felder = [];
foreach ($m->formUpdates as [$feld, $parameter, $wert]) {
    $felder[$feld . '.' . $parameter] = $wert;
}
$vorschlagsRaeume = array_column(json_decode((string)($felder['AlexaProposals.values'] ?? '[]'), true), 'Room');
pruefe($vorschlagsRaeume === ['Diele EG', 'Diele OG'], 'je Etage ein Raum im Fenster: ' . json_encode($vorschlagsRaeume, JSON_UNESCAPED_UNICODE));
$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIApplyAlexa('[[0, "Diele EG"], [1, "Diele OG"]]'));
$uebernehmen($listenImFormular());
$raumListe = json_decode(IPS_GetProperty($iid, 'Rooms'), true);
pruefe($meldung === 'MESSAGE:2 device(s) added to the device list and 2 room(s) to the room list, save them with "Apply".' && array_slice($raumListe, 2) === [['Name' => 'Diele EG', 'Aliases' => 'Diele', 'Floor' => 'EG', 'TemperatureVariableID' => 0, 'HumidityVariableID' => 0], ['Name' => 'Diele OG', 'Aliases' => 'Diele', 'Floor' => 'OG', 'TemperatureVariableID' => 0, 'HumidityVariableID' => 0]], 'neue Räume mit Etage und gemeinsamem Alias: ' . json_encode($raumListe, JSON_UNESCAPED_UNICODE));
$r = $aufruf->invoke($m, 'get_state', ['room' => 'Diele'], null);
pruefe(str_starts_with($r['text'], '2 device(s) found (room=Diele).'), 'der gemeinsame Alias trifft beide Räume: ' . $r['text']);
$r = $aufruf->invoke($m, 'get_state', ['floor' => 'OG'], null);
pruefe(str_starts_with($r['text'], '1 device(s) found (floor=OG).'), 'die Etage wirkt: ' . $r['text']);
IPS_SetProperty($alexa, 'DeviceLightSwitch', json_encode([
    ['Status' => 'OK', 'ID' => '1', 'Name' => 'Deckenlicht Küche', 'PowerControllerID' => $kuechenlicht],
    ['Status' => 'OK', 'ID' => '3', 'Name' => 'Deckenlicht Flur', 'PowerControllerID' => $flurlicht],
]));
IPS_ApplyChanges($alexa);
IPS_SetProperty($iid, 'Devices', $vorher);
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Küche', 'Aliases' => '', 'Floor' => ''], ['Name' => 'Flur', 'Aliases' => '', 'Floor' => '']]));
IPS_ApplyChanges($iid);
// Rollladen nur mit Fahrbefehl: Profil wie am nuc (~ShutterMoveStop 0 Öffnen, 2 Stop, 4 Schließen)
if (!IPS_VariableProfileExists('~ShutterMoveStop')) {
    IPS_CreateVariableProfile('~ShutterMoveStop', VARIABLETYPE_INTEGER);
    IPS_SetVariableProfileValues('~ShutterMoveStop', 0, 4, 0);
    foreach ([[0, 'Öffnen'], [2, 'Stop'], [4, 'Schließen']] as [$wert, $text]) {
        IPS_SetVariableProfileAssociation('~ShutterMoveStop', $wert, $text, '', -1);
    }
}
$fahrbefehl = variable(VARIABLETYPE_INTEGER, 2);
IPS_SetVariableCustomProfile($fahrbefehl, '~ShutterMoveStop');
IPS_SetProperty($alexa, 'DeviceShutter', json_encode([['Status' => 'OK', 'ID' => '4', 'Name' => 'Rollladen Küche', 'RangeControllerShutterID' => $fahrbefehl]]));
IPS_ApplyChanges($alexa);
$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIImportAlexa($alexa));
$felder = [];
foreach ($m->formUpdates as [$feld, $parameter, $wert]) {
    $felder[$feld . '.' . $parameter] = $wert;
}
pruefe(str_contains($meldung, 'blind without position 1') && !in_array('Rollladen', array_column(json_decode((string)($felder['AlexaProposals.values'] ?? '[]'), true), 'Name'), true), 'ein Alexa-Rollladen mit ~ShutterMoveStop wird nicht als Position vorgeschlagen: ' . $meldung);
IPS_SetProperty($alexa, 'DeviceShutter', '[]');
IPS_ApplyChanges($alexa);

$m->formUpdates = [];
$meldung = (string)oderNull(static fn () => $m->UIImportAlexa($iid));
pruefe($meldung === 'Choose an Alexa instance.' && !in_array(['AlexaPopup', 'visible', true], $m->formUpdates, true), 'eine andere Instanz wird abgewiesen: ' . $meldung);
IPS_SetProperty($iid, 'Devices', $vorher);
IPS_ApplyChanges($iid);
/* --- Verlauf von Messwerten (10.10.2026): Zeiträume auch ohne Zähler im Schema ------------------ */

$geraeteVorher = IPS_GetProperty($iid, 'Devices');
$raumTemperatur = variable(VARIABLETYPE_FLOAT, 21.5);
IPS_SetProperty($iid, 'Devices', json_encode([['Room' => 'Gast', 'Name' => 'Temperatur', 'Aliases' => '', 'Type' => 'temperature', 'StateVariableID' => $raumTemperatur, 'Invert' => false]]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$abfrage = $werkzeuge['get_state'] ?? [];
$felder = $abfrage['inputSchema']['properties'] ?? [];
pruefe(isset($felder['period'], $felder['from'], $felder['to']) && !in_array('now', $felder['period']['enum'] ?? [], true), 'nur ein Temperatursensor: period, from und to gibt es für den Verlauf, „now“ nicht: ' . json_encode(array_keys($felder)));
pruefe(str_contains($felder['period']['description'] ?? '', 'For measured values such as temperature or humidity: the history per hour, day or month (minimum / average / maximum).'), 'die Beschreibung nennt den Verlauf: ' . ($felder['period']['description'] ?? ''));
pruefe(str_contains($abfrage['description'] ?? '', '"How warm was it in the guest room over the last 30 days?" → room=Gast, type=temperature, from='), 'mit Beispiel: ' . ($abfrage['description'] ?? ''));
IPS_SetProperty($iid, 'Devices', $geraeteVorher);
IPS_ApplyChanges($iid);

/* --- Tokens: Mindestlänge, erzeugen, Fehlversuche (Sicherheitsreview 06.10.2026) ------------- */

IPS_SetProperty($iid, 'Devices', json_encode($geraeteStart)); // der Abschnitt davor hinterlässt eine fehlerhafte Liste
$setze('Accesses', [$zugang('Lang', 'lang-token-0123456789abcdef')]);
pruefe($status() === IS_ACTIVE, 'Ausgangslage: aktiv, nicht ' . $status());
$formular = json_decode($m->GetConfigurationForm(), true);
pruefe(array_filter($formular['elements'], static fn (array $e): bool => str_starts_with((string)($e['name'] ?? ''), 'ListError')) === [], 'ohne Fehler keine Fehlermeldung im Formular');
pruefe(array_filter(array_column(array_column(flach($formular['elements']), null, 'name')['Accesses']['values'] ?? [], 'rowColor')) === [], 'und keine rote Zeile');
$setze('Accesses', [$zugang('Kurz', 'abc123'), $zugang('Lang', 'lang-token-0123456789abcdef')]);
pruefe($status() === IS_ACTIVE, 'ein Token unter 24 Zeichen sperrt nur seinen Zugang, „Lang“ bleibt offen: Status ' . $status());
pruefe(str_contains($logText(), 'Access "Kurz": token is shorter than 24 characters') && !str_contains($logText(), 'abc123'), 'das Log nennt den Zugang, aber nicht das Token');

// Fehler im Formular: oben die Meldungen, in der Liste die Zeile rot (Wunsch Burkhard 06.10.2026,
// „Zugang 3“ taugt nicht, weil sich die Spalten sortieren lassen, und der Hinweis gehört ins Formular)
$formular = json_decode($m->GetConfigurationForm(), true);
$elemente = array_column(flach($formular['elements']), null, 'name');
$fehlerTexte = array_column(array_filter($formular['elements'], static fn (array $e): bool => str_starts_with((string)($e['name'] ?? ''), 'ListError')), 'caption');
pruefe(count($fehlerTexte) === 2 && in_array('Access "Kurz": token is shorter than 24 characters', $fehlerTexte, true), 'oben im Formular stehen Überschrift und Fehler: ' . json_encode($fehlerTexte));
pruefe(in_array('Faulty entries are disabled until they are corrected:', $fehlerTexte, true), 'die Überschrift sagt, dass nur die Zugänge gesperrt sind: ' . json_encode($fehlerTexte));
pruefe(array_column($elemente['Accesses']['values'] ?? [], 'rowColor') === ['#FFC0C0', ''], 'die fehlerhafte Zeile ist rot, die andere nicht: ' . json_encode($elemente['Accesses']['values'] ?? null));
pruefe(!str_contains(json_encode($formular), 'abc123'), 'das Formular trägt das Token nicht in die Werte');

$ausgaben = [];
try {
    $ausgaben[] = (string)$m->UIGenerateToken();
    $ausgaben[] = (string)$m->UIGenerateToken();
} catch (Throwable $e) {
    pruefe(false, 'UIGenerateToken fehlt: ' . $e->getMessage());
}
$geleert = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'Token' && $u[1] === 'value'));
// Store-Richtlinie 13: Das neue Token steht gleich im Dialogfeld, gespeichert wird es mit OK und „Übernehmen“.
pruefe(count($geleert) === 2 && preg_match('/^[0-9a-f]{64}$/', (string)$geleert[0][2]) === 1 && preg_match('/^[0-9a-f]{64}$/', (string)$geleert[1][2]) === 1 && $geleert[0][2] !== $geleert[1][2], 'der Knopf „Neues Token“ schreibt je Klick ein neues Token ins unsichtbare Feld');
// Neue Zeilen bekommen ihr Token als Startwert der Spalte; nach jedem Hinzufügen setzt onAdd einen neuen, damit
// zwei Zeilen vor dem Übernehmen nicht dasselbe bekommen.
$tokenSpalte = static function (array $formular): array {
    $liste = array_values(array_filter(flach($formular['elements']), static fn ($e) => ($e['name'] ?? '') === 'Accesses'))[0] ?? [];
    $index = array_search('Token', array_column($liste['columns'] ?? [], 'name'), true);
    return [$index, (string)($liste['columns'][$index]['add'] ?? ''), (string)($liste['onAdd'] ?? '')];
};
[$tokenIndex, $start1, $onAdd] = $tokenSpalte(json_decode($m->GetConfigurationForm(), true));
[, $start2] = $tokenSpalte(json_decode($m->GetConfigurationForm(), true));
pruefe(preg_match('/^[0-9a-f]{64}$/', $start1) === 1 && $start1 !== $start2, 'jedes Formular trägt ein frisches Token als Startwert der Spalte');
pruefe($onAdd === 'HAGT_UIAccessAdded($id);', 'die Zugangsliste meldet das Hinzufügen: ' . $onAdd);
$m->formUpdates = [];
oderNull(static fn () => $m->UIAccessAdded());
$naechster = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'Accesses' && $u[1] === 'columns.' . $tokenIndex . '.add'));
pruefe(count($naechster) === 1 && preg_match('/^[0-9a-f]{64}$/', (string)$naechster[0][2]) === 1 && $naechster[0][2] !== $start2, 'nach dem Hinzufügen bekommt die nächste Zeile ein neues Token: ' . json_encode($naechster));
pruefe(preg_match('/[0-9a-f]{24,}/', $ausgaben[0] ?? '') === 0 && str_contains($ausgaben[0] ?? '', 'Show token'), 'er zeigt kein Token und sagt, wo man das neue findet: ' . json_encode($ausgaben[0] ?? null));
// Burkhard 28.10.2026: „nicht ganz verständlich“. Das Token ist schon da, gilt nach OK und „Übernehmen“, und die
// Meldung nennt die Bereiche, in denen die Knöpfe stehen.
pruefe(($ausgaben[0] ?? '') === 'A new token has been created. It takes effect when you close this dialog with OK and then press "Apply". You can then show it under "Connect other assistants" ("Show token") or "Connect Home Assistant" ("Show address").', 'die Meldung sagt, wann das Token gilt und wo es steht: ' . json_encode($ausgaben[0] ?? null));
$formular = json_decode($m->GetConfigurationForm(), true);
$knopf = array_values(array_filter(flach(array_column(array_filter(flach($formular['elements']), static fn ($e) => ($e['name'] ?? '') === 'Accesses'), 'form')[0] ?? []), static fn ($e) => str_contains((string)($e['onClick'] ?? ''), 'HAGT_UIGenerateToken')))[0] ?? [];
pruefe(($knopf['onClick'] ?? '') === 'echo HAGT_UIGenerateToken($id);' && ($knopf['caption'] ?? '') === 'New token', 'der Knopf „Neues Token“ steht im Bearbeiten-Dialog: ' . json_encode($knopf));
// B95 (Durchsicht des Formulars 24.10.2026): Der Knopf steht auch im Dialog einer neuen Zeile, an der noch kein
// Assistent hängt; die Rückfrage gilt deshalb nur für den Fall, dass schon einer den Zugang nutzt.
pruefe(($knopf['confirm'] ?? '') === 'If an assistant already uses this access, it is disconnected until it gets the new token. Continue?', 'der Knopf fragt vorher, passend auch für eine neue Zeile: ' . json_encode($knopf['confirm'] ?? null));
pruefe((json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de']['If an assistant already uses this access, it is disconnected until it gets the new token. Continue?'] ?? '') === 'Nutzt schon ein Assistent diesen Zugang, ist er getrennt, bis er das neue Token bekommt. Fortfahren?', 'die Rückfrage auf Deutsch');
pruefe(!in_array('GeneratedToken', array_column(flach($formular['actions']), 'name'), true) && !in_array('echo HAGT_UIGenerateToken($id);', array_column(flach($formular['actions']), 'onClick'), true), 'unten im Formular gibt es Knopf und Feld nicht mehr');

// Die Bremse selbst, mit vorgegebener Uhrzeit
if (is_file(dirname(__DIR__) . '/libs/SignInGuard.php')) {
    require_once dirname(__DIR__) . '/libs/SignInGuard.php';
}
if (class_exists('SignInGuard')) {
    $ereignisse = static fn (array $schritt): array => array_column($schritt['events'], 0);
    $s = SignInGuard::failure([], 1000);
    pruefe($ereignisse($s) === ['first'], 'der erste Fehlversuch einer Minute wird gemeldet: ' . json_encode($s['events']));
    for ($t = 1001; $t <= 1004; $t++) {
        $s = SignInGuard::failure($s['state'], $t);
        pruefe($s['events'] === [], 'weitere Fehlversuche derselben Minute bleiben still');
    }
    $s = SignInGuard::failure($s['state'], 1070);
    pruefe($s['events'] === [['summary', 5, 1000], ['first']], 'nach der Minute kommt die Zusammenfassung der vorigen: ' . json_encode($s['events']));

    $s = ['state' => []];
    for ($t = 0; $t < 20; $t++) {
        $s = SignInGuard::failure($s['state'], 2000 + $t);
    }
    pruefe(in_array('blocked', $ereignisse($s), true) && SignInGuard::blockedFor($s['state'], 2019) === 60 && SignInGuard::blockedFor($s['state'], 2050) === 29, 'nach 20 Fehlversuchen in einer Minute 60 s Sperre: ' . SignInGuard::blockedFor($s['state'], 2019));
    pruefe(SignInGuard::blockedFor($s['state'], 2079) === 0 && SignInGuard::blockedFor([], 2079) === 0, 'danach ist der Endpunkt wieder offen');
    $s = SignInGuard::failure($s['state'], 2079);
    pruefe($ereignisse($s) === ['summary', 'first'], 'der nächste Fehlversuch beginnt eine neue Minute: ' . json_encode($s['events']));
} else {
    pruefe(false, 'die Klasse SignInGuard fehlt');
}

// Am Hook: Fehlversuche ins Log, nach 20 in einer Minute 429 für alle
$token = 'lang-token-0123456789abcdef';
$setze('Accesses', [$zugang('Lang', $token)]);
pruefe($status() === IS_ACTIVE, 'Ausgangslage für den Hook: aktiv, nicht ' . $status());
$hook = new ReflectionMethod(HomeAgent::class, 'ProcessHookData');
$anfrage = static function (string $auth) use ($hook, $m, $iid): string {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $iid, 'HTTP_AUTHORIZATION' => $auth, 'REMOTE_ADDR' => '192.0.2.1'];
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        $ausgabe = (string)ob_get_clean();
    }
    return $ausgabe;
};
$vorher = count($m->logs());
$a = $anfrage('Bearer ' . $token);
pruefe(str_contains($a, 'Parse error'), 'das richtige Token kommt durch (leerer Körper ergibt Parse error): ' . $a . ' Status ' . $status());
for ($i = 1; $i <= 19; $i++) {
    $anfrage('Bearer falsch-' . $i);
}
$neu = array_column(array_slice($m->logs(), $vorher), 'Message');
pruefe(count(array_filter($neu, static fn (string $t): bool => str_contains($t, 'Rejected sign-in'))) === 1, 'von 19 Fehlversuchen einer Minute steht einer im Log: ' . implode(' / ', $neu));
pruefe(str_contains($anfrage('Bearer ' . $token), 'Parse error'), 'nach 19 Fehlversuchen kommt das richtige Token noch durch');
$anfrage('Bearer falsch-20');
pruefe(str_contains($logText(), 'Too many rejected sign-ins from 192.0.2.1, this sender is blocked for 60 s'), 'der 20. Fehlversuch sperrt den Absender und steht im Log: ' . $logText());
$a = $anfrage('Bearer ' . $token);
pruefe(str_contains($a, 'Too many rejected sign-ins'), 'während der Sperre bekommt auch das richtige Token eine Absage: ' . $a);
pruefe(!str_contains($logText(), $token) && !str_contains($logText(), 'falsch-'), 'kein Token steht im Log');

// Je Absender (Backlog B60): Über Connect kommt alles von 127.0.0.1, der Absender steht in X-Forwarded-For.
// 20 falsche Tokens von einem Angreifer sperren nur ihn, der eigene Assistent kommt über Connect weiter durch.
$ueberConnect = static function (string $auth, string $absender) use ($hook, $m, $iid): string {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $iid, 'HTTP_AUTHORIZATION' => $auth, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => $absender];
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        $ausgabe = (string)ob_get_clean();
    }
    return $ausgabe;
};
for ($i = 1; $i <= 20; $i++) {
    $ueberConnect('Bearer falsch-' . $i, '203.0.113.9');
}
pruefe(str_contains($ueberConnect('Bearer ' . $token, '203.0.113.9'), 'Too many rejected sign-ins'), 'der Angreifer ist gesperrt, auch mit richtigem Token');
pruefe(str_contains($ueberConnect('Bearer ' . $token, '160.79.106.181'), 'Parse error'), 'der eigene Assistent über Connect kommt durch');
pruefe(str_contains($ueberConnect('Bearer ' . $token, '10.0.0.1, 160.79.106.181'), 'Parse error'), 'ein vorangestellter falscher Absender hilft dem Angreifer nicht, gezählt wird der letzte Eintrag');
pruefe(str_contains($logText(), 'Too many rejected sign-ins from 203.0.113.9, this sender is blocked for 60 s'), 'das Log nennt den gesperrten Absender');

/* --- Rest aus Code- und Sicherheitsreview 06.10.2026 ------------------------------------------ */

// Nicht bereit (Status 104 oder 201): eine Antwort, die das sagt, statt „falsches Token“ (401).
// Vorher begann ein Client wie HA bei 401 mit der OAuth-Suche, und man suchte einen Tokenfehler.
$setze('Accesses', []);
pruefe($status() === 104, 'Ausgangslage: kein Zugang, Status 104');
$a = $anfrage('Bearer ' . $token);
pruefe(str_contains($a, 'not ready') && !str_contains($a, 'Missing or invalid bearer token'), 'nicht bereit wird als solches gemeldet: ' . $a);
pruefe(!str_contains($a, '104') && !str_contains($a, 'Access'), 'ohne Einzelheiten der Konfiguration: ' . $a);

// Ein Token mit Leerzeichen am Rand gilt wie ohne; die Mindestlänge zählt ohne Rand
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', ''); // die Sperre aus dem Abschnitt davor aufheben
$setze('Accesses', [$zugang('Rand', ' ' . $token . ' ')]);
pruefe($status() === IS_ACTIVE && str_contains($anfrage('Bearer ' . $token), 'Parse error'), 'eingefügtes Leerzeichen am Rand stört nicht: Status ' . $status());
$setze('Accesses', [$zugang('Kurz mit Rand', str_repeat(' ', 10) . 'kurz-token' . str_repeat(' ', 10))]);
pruefe($status() === 201, 'Leerzeichen zählen nicht zur Mindestlänge: Status ' . $status());

// ActionFailed begrenzen: Schlüssel prüfen, Text kürzen und ohne Steuerzeichen, höchstens 50 Einträge
$setze('Accesses', [$zugang('Lang', $token)]);
$lang = "Erste Zeile\nZweite Zeile\r\n" . str_repeat('x', 1000);
IPS_RequestAction($iid, 'ActionFailed', json_encode(['key' => 'aaaaaaaaaaaa', 'variable' => $licht, 'error' => $lang]));
$text = (string)$lesen->invoke($m, 'aaaaaaaaaaaa');
pruefe(mb_strlen($text) <= 300 && !preg_match('/[\x00-\x1F]/', $text) && str_starts_with($text, 'Erste Zeile Zweite Zeile'), 'Fehlertext gekürzt und einzeilig: ' . mb_strlen($text) . ' ' . json_encode(mb_substr($text, 0, 40)));
$alleLogs = $m->logs();
$letzte = (string)(end($alleLogs)['Message'] ?? '');
pruefe(!preg_match('/[\x00-\x1F]/', $letzte) && mb_strlen($letzte) < 400, 'auch im Log einzeilig und gekürzt: ' . mb_strlen($letzte));
// Exception eines fremden Moduls (Sonos, nuc 13.11.2026): Der Assistent bekommt nur die Meldung, das Log den ganzen Text
$roh = fixture('nuc_2026-11-13_fehlertexte.json')['sonos_701'];
IPS_RequestAction($iid, 'ActionFailed', json_encode(['key' => 'bbbbbbbbbbbb', 'variable' => $licht, 'error' => $roh]));
$text = (string)$lesen->invoke($m, 'bbbbbbbbbbbb');
pruefe($text === 'Error during Soap Call: UPnPError s:Client 701 (ERROR_AV_UPNP_AVT_INVALID_TRANSITION)', 'vom Fehlertext einer Exception bleibt für den Assistenten die Meldung: ' . json_encode($text));
$alleLogs = $m->logs();
$letzte = (string)(end($alleLogs)['Message'] ?? '');
pruefe(str_contains($letzte, 'sonosAccess.php:812') && str_contains($letzte, 'Stack trace'), 'das Log behält Datei, Zeile und Stacktrace: ' . json_encode(mb_substr($letzte, 0, 200)));
foreach (['../etc', 'ABCDEFABCDEF', str_repeat('a', 13), ''] as $schluessel) {
    try {
        IPS_RequestAction($iid, 'ActionFailed', json_encode(['key' => $schluessel, 'variable' => $licht, 'error' => 'x']));
        pruefe(false, 'ungültiger Schlüssel hätte abgewiesen werden müssen: ' . json_encode($schluessel));
    } catch (ErrorException $e) {
        pruefe(str_contains($e->getMessage(), 'ActionFailed expects'), 'ungültiger Schlüssel wird abgewiesen: ' . json_encode($schluessel));
    }
}
for ($i = 0; $i < 60; $i++) {
    IPS_RequestAction($iid, 'ActionFailed', json_encode(['key' => sprintf('%012x', $i), 'variable' => $licht, 'error' => 'Fehler ' . $i]));
}
$gemerkt = json_decode((string)(new ReflectionMethod($m, 'GetBuffer'))->invoke($m, 'ActionFailures'), true);
pruefe(is_array($gemerkt) && count($gemerkt) <= 50 && $lesen->invoke($m, sprintf('%012x', 59)) === 'Fehler 59' && $lesen->invoke($m, sprintf('%012x', 0)) === null, 'höchstens 50 Einträge, die ältesten fallen heraus: ' . (is_array($gemerkt) ? count($gemerkt) : '?'));

/* --- Mediaplayer im Werkzeugschema (build 61) ---------------------------------------------------- */

$wiedergabe = variable(VARIABLETYPE_INTEGER, 3);
IPS_SetVariableCustomAction($wiedergabe, $antriebAktion);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Wintergarten', 'Name' => 'Sonos', 'Aliases' => '', 'Type' => 'media', 'PlaybackVariableID' => $wiedergabe, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Mediaplayer nur mit Wiedergabe ist gültig');
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(($schema['command']['enum'] ?? null) === ['on', 'off', 'stop', 'play', 'pause', 'next', 'previous'] && ($schema['type']['enum'] ?? null) === ['media'], 'set_state bietet die Wiedergabebefehle an: ' . json_encode($schema['command'] ?? null));
pruefe(str_contains($schema['command']['description'] ?? '', 'play/pause/next/previous control a media player') && str_contains($schema['command']['description'] ?? '', 'stop ends playback') && str_contains($schema['command']['description'] ?? '', 'off pauses a media player without power switch, on with type=media resumes it'), 'die Beschreibung erklärt die Befehle: ' . ($schema['command']['description'] ?? ''));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', '"Pause the music in the conservatory" → room=Wintergarten, type=media, command=pause.'), 'mit Beispielsatz: ' . ($werkzeuge['set_state']['description'] ?? ''));

// Review 18.10.2026 (N11): Pausiert wird jeder Player ohne schaltbares Ein/Aus, auch einer mit Statustext (HomeAssistant-Modul,
// Zeichenkette ohne Aktion); mit Wahrheitswert und Aktion schaltet off aus, dann steht der Satz nicht da.
$beschreibung = static function (int $zustand) use ($iid, $m, $wiedergabe): string {
    IPS_SetProperty($iid, 'Devices', json_encode([
        ['Room' => 'Wintergarten', 'Name' => 'Sonos', 'Aliases' => '', 'Type' => 'media', 'StateVariableID' => $zustand, 'PlaybackVariableID' => $wiedergabe, 'Invert' => false],
    ]));
    IPS_ApplyChanges($iid);
    $liste = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
    return $liste['set_state']['inputSchema']['properties']['command']['description'] ?? '';
};
$text = $beschreibung(variable(VARIABLETYPE_STRING, 'playing'));
pruefe(str_contains($text, 'off pauses a media player'), 'Statustext ohne Aktion: off pausiert, die Beschreibung sagt es: ' . $text);
$schalter = variable(VARIABLETYPE_BOOLEAN, true);
IPS_SetVariableCustomAction($schalter, $antriebAktion);
$text = $beschreibung($schalter);
pruefe(!str_contains($text, 'off pauses'), 'Ein/Aus mit Aktion: off schaltet aus, kein Satz zum Pausieren: ' . $text);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Wintergarten', 'Name' => 'Sonos', 'Aliases' => '', 'Type' => 'media', 'PlaybackVariableID' => $wiedergabe, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(($werkzeuge['set_state']['annotations']['idempotentHint'] ?? null) === true && !isset($schema['volume']), 'ohne Lautstärke bleibt set_state idempotent');

/* --- Lautstärke und Stumm im Werkzeugschema (build 62) ------------------------------------------- */

$lautstaerke = variable(VARIABLETYPE_INTEGER, 20);
IPS_SetVariableCustomAction($lautstaerke, $antriebAktion);
$stumm = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetVariableCustomAction($stumm, $antriebAktion);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Wintergarten', 'Name' => 'Sonos', 'Aliases' => '', 'Type' => 'media', 'PlaybackVariableID' => $wiedergabe, 'VolumeVariableID' => $lautstaerke, 'MuteVariableID' => $stumm, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(($schema['volume']['type'] ?? null) === 'number' && ($schema['volume']['minimum'] ?? null) === 0 && ($schema['volume']['maximum'] ?? null) === 100, 'volume in Prozent: ' . json_encode($schema['volume'] ?? null));
pruefe(($schema['volume_change']['type'] ?? null) === 'number' && ($schema['volume_change']['minimum'] ?? null) === -100 && ($schema['volume_change']['maximum'] ?? null) === 100 && str_contains($schema['volume_change']['description'] ?? '', '10'), 'volume_change in Punkten, lauter ohne Zahl ist 10: ' . json_encode($schema['volume_change'] ?? null));
pruefe(($schema['mute']['type'] ?? null) === 'boolean', 'mute als Wahrheitswert: ' . json_encode($schema['mute'] ?? null));
pruefe(($werkzeuge['set_state']['annotations']['idempotentHint'] ?? null) === false, 'volume_change ist nicht idempotent: ' . json_encode($werkzeuge['set_state']['annotations'] ?? null));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', '"Louder in the bathroom" → room=Bad, type=media, volume_change=10.'), 'Beispiel für lauter: ' . ($werkzeuge['set_state']['description'] ?? ''));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', 'command=play alone resumes the media players paused in the last hour.'), 'play allein ist erklärt: ' . ($werkzeuge['set_state']['description'] ?? ''));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', 'give a command, volume, volume_change or mute.'), 'die Felder stehen in der Aufzählung: ' . ($werkzeuge['set_state']['description'] ?? ''));

/* --- Fenster mit Antrieb in der Beschreibung von get_state (build 63) ----------------------------- */

$kontakt = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Dachboden', 'Name' => 'Giebelfenster', 'Aliases' => '', 'Type' => 'window', 'StateVariableID' => $kontakt, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(!str_contains($werkzeuge['get_state']['description'] ?? '', 'with drive'), 'nur Kontakte: kein Satz zum Antrieb');
$antrieb = variable(VARIABLETYPE_FLOAT, 0.0);
IPS_SetVariableCustomAction($antrieb, $antriebAktion);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Dachboden', 'Name' => 'Giebelfenster', 'Aliases' => '', 'Type' => 'window', 'StateVariableID' => $kontakt, 'Invert' => false],
    ['Room' => 'Flur', 'Name' => 'Fenster', 'Aliases' => '', 'Type' => 'window', 'LevelVariableID' => $antrieb, 'Invert' => false, 'Tilt' => true],
]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(str_contains($werkzeuge['get_state']['description'] ?? '', 'Windows marked "with drive" can be opened and closed with set_state, the others only report their state.'), 'get_state erklärt „with drive“: ' . ($werkzeuge['get_state']['description'] ?? ''));

/* --- Fehlerhafter Zugang sperrt nur sich selbst (build 64, Backlog B06) --------------------------- */

(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
IPS_SetProperty($iid, 'Devices', json_encode($geraeteStart));
$setze('Accesses', [$zugang('Kurz', 'abc123'), $zugang('Lang', $token), $zugang('Dachboden', 'boden-token-0123456789abcdef', 'Dachboden')]);
pruefe($status() === IS_ACTIVE, 'zwei fehlerhafte Zugänge, einer gültig: aktiv, nicht ' . $status());
pruefe(str_contains($anfrage('Bearer ' . $token), 'Parse error'), 'der gültige Zugang kommt durch');
$a = $anfrage('Bearer abc123');
pruefe(str_contains($a, 'Missing or invalid bearer token'), 'der Zugang mit zu kurzem Token ist gesperrt: ' . $a);
$a = $anfrage('Bearer boden-token-0123456789abcdef');
pruefe(str_contains($a, 'Parse error'), 'der Zugang mit unbekanntem Standardraum ist benutzbar, der Raum wirkt nur nicht (B96): ' . $a);
$setze('Accesses', [$zugang('Kurz', 'abc123'), $zugang('', 'ohne-name-token-0123456789abcdef')]);
pruefe($status() === 201, 'ohne einen gültigen Zugang bleibt der Endpunkt zu: Status ' . $status());
$setze('Accesses', [$zugang('Lang', $token)]);
IPS_SetProperty($iid, 'Devices', json_encode([['Room' => 'Küche', 'Name' => '', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $licht, 'Invert' => false]]));
IPS_ApplyChanges($iid);
pruefe($status() === IS_ACTIVE, 'ein Fehler in der Geräteliste sperrt nur das Gerät: Status ' . $status());
IPS_SetProperty($iid, 'Devices', json_encode($geraeteStart));
IPS_ApplyChanges($iid);

/* --- Fehlerhaftes Gerät, Szene oder Bilanz sperrt nur sich selbst, Referenzen (Blindtest 11.10.2026) --- */
// Anlass: Geräte der Blindtest-Instanz zeigten auf Variablen, die danach gelöscht wurden. Das Formular meldete
// die Fehler, der Status blieb 102, und die Referenzsuche von Symcon fand die Instanz nicht.
$weg = variable(VARIABLETYPE_BOOLEAN, true);
$setze('Devices', array_merge($geraeteStart, [['Room' => 'Keller', 'Name' => 'Zwischenstecker', 'Aliases' => '', 'Type' => 'socket', 'StateVariableID' => $weg, 'Invert' => false]]));
pruefe($status() === IS_ACTIVE && str_contains($m->QueryState('Keller', '', '', false), 'Zwischenstecker'), 'Ausgangslage: Zwischenstecker freigegeben: ' . $m->QueryState('Keller', '', '', false));
pruefe(in_array($weg, $m->GetReferenceList(), true) && in_array($licht, $m->GetReferenceList(), true), 'die Variablen der Geräte sind als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
IPS_DeleteVariable($weg);
pruefe($status() === IS_ACTIVE, 'Variable gelöscht: der Endpunkt bleibt offen');
$text = $m->QueryState('', '', '', false);
pruefe(!str_contains($text, 'Zwischenstecker') && str_contains($text, 'Deckenlicht'), 'das Gerät ohne Variable ist sofort gesperrt, die übrigen bleiben: ' . $text);
$text = $m->SwitchDevices('', '', 'Zwischenstecker', true);
pruefe(!str_contains($text, '| on'), 'das gesperrte Gerät lässt sich nicht schalten: ' . $text);
$formular = json_decode($m->GetConfigurationForm(), true);
$fehlerTexte = array_column(array_filter($formular['elements'], static fn (array $e): bool => str_starts_with((string)($e['name'] ?? ''), 'ListError')), 'caption');
pruefe(in_array('Faulty entries are disabled until they are corrected:', $fehlerTexte, true) && array_any($fehlerTexte, static fn (string $t): bool => str_starts_with($t, 'Device "Zwischenstecker" (Keller): variable for')), 'das Formular sagt, dass nur der Eintrag gesperrt ist: ' . json_encode($fehlerTexte));
pruefe(!str_contains(json_encode($formular), 'endpoint stays closed'), 'und nicht, dass der Endpunkt zu ist');
IPS_ApplyChanges($iid);
pruefe($status() === IS_ACTIVE && str_contains($logText(), 'Faulty entries are disabled until they are corrected: Device "Zwischenstecker" (Keller)'), 'beim Übernehmen: aktiv, Warnung im Log: ' . $logText());
pruefe(!in_array($weg, $m->GetReferenceList(), true) && in_array($licht, $m->GetReferenceList(), true), 'die gelöschte Variable ist keine Referenz mehr: ' . json_encode($m->GetReferenceList()));
$kino = IPS_CreateScript(SCRIPTTYPE_PHP);
$setze('Scenes', [['Room' => '', 'Name' => 'Kino', 'Aliases' => '', 'ScriptID' => $kino], ['Room' => '', 'Name' => 'Party', 'Aliases' => '', 'ScriptID' => 69993]]);
pruefe($status() === IS_ACTIVE && in_array($kino, $m->GetReferenceList(), true), 'Szene mit gelöschtem Skript: aktiv, das gültige Skript ist Referenz');
pruefe(str_starts_with($m->RunScene('', 'Party'), 'Nothing was started'), 'die gesperrte Szene startet nicht: ' . $m->RunScene('', 'Party'));
pruefe($m->RunScene('', 'Kino') === 'Scene "Kino" was started.', 'die gültige startet: ' . $m->RunScene('', 'Kino'));
$setze('Scenes', []);
$setze('Rooms', [['Name' => '', 'Aliases' => '', 'Floor' => '']]);
pruefe($status() === 201, 'ein Fehler in der Raumliste schließt weiterhin den Endpunkt: Status ' . $status());
$formular = json_decode($m->GetConfigurationForm(), true);
pruefe(str_contains(json_encode($formular), 'The room list has errors, the endpoint stays closed until this is corrected'), 'das Formular sagt dann, dass der Endpunkt zu ist');
$setze('Rooms', []);
$setze('Devices', $geraeteStart);
pruefe($status() === IS_ACTIVE, 'Ausgangslage wiederhergestellt');

/* --- Luftentfeuchter im Werkzeugschema (build 65) ------------------------------------------------- */

$feuchteSoll = variable(VARIABLETYPE_FLOAT, 55.0);
IPS_SetVariableCustomAction($feuchteSoll, $antriebAktion);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Keller', 'Name' => 'Luftentfeuchter', 'Aliases' => '', 'Type' => 'humidifier', 'SetpointVariableID' => $feuchteSoll, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Luftentfeuchter nur mit Zielfeuchte ist gültig: ' . IPS_GetInstance($iid)['InstanceStatus']);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(($schema['humidity']['type'] ?? null) === 'number' && ($schema['humidity']['minimum'] ?? null) === 0 && ($schema['humidity']['maximum'] ?? null) === 100 && !isset($schema['command']), 'humidity in Prozent, ohne Befehle: ' . json_encode($schema));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', 'give humidity.') && str_contains($werkzeuge['set_state']['description'] ?? '', '"Set the dehumidifier in the basement to 50 percent" → room=Keller, type=humidifier, humidity=50.'), 'Aufzählung und Beispiel: ' . ($werkzeuge['set_state']['description'] ?? ''));

/* --- Auswahl per Name im Werkzeugschema (build 66) ------------------------------------------------ */

$modus = variable(VARIABLETYPE_STRING, 'Smart');
IPS_SetVariableCustomAction($modus, $antriebAktion);
$luefter = variable(VARIABLETYPE_STRING, 'Low');
IPS_SetVariableCustomAction($luefter, $antriebAktion);
// Darstellung wie am nuc gelesen (Luftentfeuchter über das HomeAssistant-Modul, #25833 und #28873, 12.10.2026)
IPS_SetVariableCustomPresentation($modus, ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => '[{"Caption":"Setzen","Color":-1,"IconActive":false,"IconValue":"","Value":"Set"},{"Caption":"Smart","Color":-1,"IconActive":false,"IconValue":"","Value":"Smart"},{"Caption":"Kontinuierlich","Color":-1,"IconActive":false,"IconValue":"","Value":"Continuous"},{"Caption":"Entfeuchten","Color":-1,"IconActive":false,"IconValue":"","Value":"Dry"}]']);
IPS_SetVariableCustomPresentation($luefter, ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => '[{"Caption":"Niedrig","Color":-1,"IconActive":false,"IconValue":"","Value":"Low"},{"Caption":"Medium","Color":-1,"IconActive":false,"IconValue":"","Value":"Medium"},{"Caption":"Hoch","Color":-1,"IconActive":false,"IconValue":"","Value":"High"}]']);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Keller', 'Name' => 'Luftentfeuchter', 'Aliases' => '', 'Type' => 'humidifier', 'SetpointVariableID' => $feuchteSoll, 'ModeVariableID' => $modus, 'FanVariableID' => $luefter, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
$schema = $werkzeuge['set_state']['inputSchema']['properties'] ?? [];
pruefe(($schema['mode']['type'] ?? null) === 'string' && !isset($schema['mode']['enum']) && str_starts_with($schema['mode']['description'] ?? '', 'Operating mode by name'), 'mode als Text ohne feste Liste: ' . json_encode($schema['mode'] ?? null));
pruefe(($schema['fan_speed']['type'] ?? null) === 'string' && str_starts_with($schema['fan_speed']['description'] ?? '', 'Fan speed by name'), 'fan_speed als Text: ' . json_encode($schema['fan_speed'] ?? null));
// Bedienungs-Blindtest 12.10.2026: Der Agent fand Modi und Lüfterstufen nirgends, das Vokabular fehlte in der
// Beschreibung (rolesOf() auf schon aufbereitete Einträge, die ihre Variablen unter „roles“ tragen).
pruefe(str_ends_with($schema['mode']['description'] ?? '', 'Known modes: Setzen, Smart, Kontinuierlich, Entfeuchten.'), 'die Beschreibung nennt die Modi: ' . ($schema['mode']['description'] ?? ''));
pruefe(str_ends_with($schema['fan_speed']['description'] ?? '', 'Known fan speeds: Niedrig, Medium, Hoch.'), 'die Beschreibung nennt die Lüfterstufen: ' . ($schema['fan_speed']['description'] ?? ''));
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', 'give humidity, mode or fan_speed.') && str_contains($werkzeuge['set_state']['description'] ?? '', '"Set the dehumidifier fan to high" → type=humidifier, fan_speed=high.'), 'Aufzählung und Beispiel: ' . ($werkzeuge['set_state']['description'] ?? ''));

/* --- Lautstärke mit Befehl im Beispiel (Leitbild „schnell vor günstig“, 12.10.2026) ---------------- */

$lautMedia = variable(VARIABLETYPE_INTEGER, 20);
$wiedergabeMedia = variable(VARIABLETYPE_INTEGER, 1);
IPS_SetVariableCustomAction($wiedergabeMedia, $antriebAktion);
IPS_SetVariableCustomAction($lautMedia, $antriebAktion);
IPS_SetVariableCustomPresentation($lautMedia, ['PRESENTATION' => VARIABLE_PRESENTATION_SLIDER, 'MIN' => 0, 'MAX' => 100]);
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Wintergarten', 'Name' => 'Sonos', 'Aliases' => '', 'Type' => 'media', 'VolumeVariableID' => $lautMedia, 'PlaybackVariableID' => $wiedergabeMedia, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(str_contains($werkzeuge['set_state']['description'] ?? '', '"Quiet music in the conservatory" → room=Wintergarten, type=media, command=play, volume=15.'), 'Beispiel mit Lautstärke und Befehl in einem Aufruf: ' . ($werkzeuge['set_state']['description'] ?? ''));

/* --- Datum und Uhrzeit als Schlusszeile von get_state (Backlog B14) ------------------------------- */

$werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
pruefe(str_contains($werkzeuge['get_state']['description'] ?? '', 'The last line gives the current date and time.'), 'get_state nennt die Schlusszeile: ' . ($werkzeuge['get_state']['description'] ?? ''));
$aufrufZeit = new ReflectionMethod(HomeAgent::class, 'callTool');
$vorher = time();
$r = $aufrufZeit->invoke($m, 'get_state', ['room' => 'Keller'], null);
$letzte = (string)array_last(explode("\n", $r['text']));
pruefe(preg_match('/^Now: (\d{4}-\d{2}-\d{2} \d{2}:\d{2}) \((Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\)$/', $letzte, $treffer) === 1, 'letzte Zeile mit Datum, Uhrzeit und Wochentag: ' . $letzte);
pruefe(isset($treffer[1]) && abs(strtotime($treffer[1]) - $vorher) < 120 && ($treffer[2] ?? '') === date('l', strtotime($treffer[1])), 'die Zeit stimmt: ' . ($treffer[1] ?? '-'));
$r = $aufrufZeit->invoke($m, 'get_state', ['room' => 'nirgendwo'], null);
pruefe(str_starts_with((string)array_last(explode("\n", $r['text'])), 'Now: '), 'auch bei leerem Treffer: ' . $r['text']);
$r = $aufrufZeit->invoke($m, 'set_state', ['room' => 'Keller', 'humidity' => 55], null);
pruefe(!str_contains($r['text'], 'Now: '), 'set_state bleibt ohne Zeitzeile: ' . $r['text']);
foreach (['Now: %s', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $text) {
    pruefe(isset($de[$text]), 'deutsche Übersetzung für „' . $text . '“');
}

/* --- Leistung an zwei Geräten: Hinweis im Selbsttest (build 69, Backlog B47) ---------------------- */

$steckdosenLeistung = variable(VARIABLETYPE_FLOAT, 264.6);
IPS_SetName($steckdosenLeistung, 'Leistung Entfeuchter');
IPS_SetProperty($iid, 'Devices', json_encode([
    ['Room' => 'Keller', 'Name' => 'Entfeuchter', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => $licht, 'PowerVariableID' => $steckdosenLeistung, 'Invert' => false],
    ['Room' => 'Keller', 'Name' => 'Luftentfeuchter', 'Aliases' => '', 'Type' => 'humidifier', 'SetpointVariableID' => $feuchteSoll, 'PowerVariableID' => $steckdosenLeistung, 'Invert' => false],
]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Luftentfeuchter mit Leistung ist gültig: ' . IPS_GetInstance($iid)['InstanceStatus']);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Note: Leistung Entfeuchter is used by Entfeuchter (Keller) and Luftentfeuchter (Keller), consumption and power count it only once'), 'der Selbsttest nennt die doppelt genutzte Leistung: ' . $test);
pruefe(isset($de['Note: %s is used by %s and %s, consumption and power count it only once']), 'deutsche Übersetzung des Hinweises');

/* --- Laufzeit: Listen einmal je Anfrage prüfen, Texte nur für Fehler (build 72) ------------------ */

// Anlass 11.10.2026: get_state am nuc (152 Geräte) brauchte 4,5 bis 6,2 s statt 0,02 bis 0,4 s. Seit
// build 71 prüft jeder Aufruf die Listen, und das rund zehnmal je Anfrage; jede Prüfung übersetzte
// je Gerät über 20 Beschriftungen, auch für fehlerfreie Zeilen. Gezählt werden die Übersetzungen.
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
$viele = [];
for ($i = 1; $i <= 40; $i++) {
    $viele[] = ['Room' => 'Halle', 'Name' => 'Leuchte ' . $i, 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $licht, 'Invert' => false];
}
IPS_SetProperty($iid, 'Scenes', '[]');
IPS_SetProperty($iid, 'Rooms', '[]');
IPS_SetProperty($iid, 'Devices', json_encode($viele));
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Lang', $token)]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'Ausgangslage Laufzeit: 40 Leuchten, aktiv: ' . IPS_GetInstance($iid)['InstanceStatus']);

$werkzeugAufruf = static function (array $argumente) use ($hook, $m, $iid, $token): string {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $iid, 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'REMOTE_ADDR' => '192.0.2.1'];
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_state', 'arguments' => $argumente]]);
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        $ausgabe = (string)ob_get_clean();
        HomeAgentHarness::$body = '';
    }
    return $ausgabe;
};
HomeAgentHarness::$translations = 0;
$a = $werkzeugAufruf(['room' => 'Halle']);
$anzahl = HomeAgentHarness::$translations;
pruefe(str_contains($a, '40 of 40 checked devices active') || str_contains($a, '40 device'), 'get_state über den Hook liefert alle 40 Leuchten: ' . substr($a, 0, 200));
pruefe($anzahl < 200, 'ein Werkzeugaufruf mit 40 fehlerfreien Geräten übersetzt höchstens 200 Texte, nicht ' . $anzahl);

HomeAgentHarness::$translations = 0;
$m->RunSelfTest();
pruefe(HomeAgentHarness::$translations < 200, 'der Selbsttest mit 40 fehlerfreien Geräten übersetzt höchstens 200 Texte, nicht ' . HomeAgentHarness::$translations);

// Fehlerhafte Zeilen nennen weiter Gerät, Raum und Fähigkeit
$geloescht = variable(VARIABLETYPE_BOOLEAN, false);
IPS_DeleteVariable($geloescht);
$viele[] = ['Room' => 'Halle', 'Name' => 'Weg', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $geloescht, 'Invert' => false];
IPS_SetProperty($iid, 'Devices', json_encode($viele));
IPS_ApplyChanges($iid);
$test = $m->RunSelfTest();
pruefe(str_contains($test, 'Device "Weg" (Halle): variable for Switching state does not exist'), 'der Fehlertext nennt weiter Gerät, Raum und Fähigkeit: ' . $test);
$a = $werkzeugAufruf(['room' => 'Halle']);
pruefe(str_contains($a, '40 of 40 checked devices active') || str_contains($a, '40 device'), 'das fehlerhafte Gerät bleibt gesperrt, die übrigen 40 antworten: ' . substr($a, 0, 200));

/* --- OAuth Teil 1: Schalter, Metadaten unter dem Hook (build 72) --------------------------------- */

// Anfragen wie im Mitschnitt vom 11.10.2026: über Connect, also von 127.0.0.1 mit X-Forwarded-For
$fehlversuche = static fn (): string => (string)(new ReflectionMethod($m, 'GetBuffer'))->invoke($m, 'SignInFailures');
$oauthAnfrage = static function (string $methode, string $pfad, string $auth = '') use ($hook, $m, $iid): array {
    $_SERVER = ['REQUEST_METHOD' => $methode, 'REQUEST_URI' => '/hook/homeagent/' . $iid . $pfad, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '160.79.106.181'];
    if ($auth !== '') {
        $_SERVER['HTTP_AUTHORIZATION'] = $auth;
    }
    $m->response = null;
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        ob_end_clean();
    }
    return $m->response ?? ['status' => 0, 'headers' => [], 'body' => ''];
};
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
$setze('Accesses', [$zugang('Pfad', $token, '', false, true)]);
pruefe($status() === IS_ACTIVE, 'Ausgangslage OAuth: aktiv, nicht ' . $status());

pruefe(!array_key_exists('OAuthEnabled', json_decode(IPS_GetConfiguration($iid), true)), 'keinen Schalter mehr: OAuth gibt es, sobald Connect aktiv ist (Burkhard 12.10.2026)');

// ohne Connect: wie bisher, die reservierten Pfade sind aber nie ein Token und zählen nicht als Fehlversuch
$a = $oauthAnfrage('POST', '');
pruefe($a['status'] === 401 && ($a['headers']['WWW-Authenticate'] ?? '') === 'Bearer', 'ohne Connect: 401 ohne Metadaten: ' . json_encode($a['headers']['WWW-Authenticate'] ?? null));
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
$a = $oauthAnfrage('GET', '/.well-known/oauth-protected-resource');
pruefe($a['status'] === 404 && !str_contains($a['body'], 'resource'), 'ohne Connect: Metadaten gibt es nicht (404): ' . $a['status']);
pruefe($fehlversuche() === '', 'ohne Connect: die Metadatenabfrage zählt nicht als Fehlversuch: ' . $fehlversuche());

// Ohne Connect: Claude erreicht die Anlage nicht
HomeAgentHarness::$connect = '';
$a = $oauthAnfrage('GET', '/.well-known/openid-configuration');
pruefe($a['status'] === 404, 'ohne Connect: keine Metadaten: ' . $a['status']);
$a = $oauthAnfrage('POST', '');
pruefe(($a['headers']['WWW-Authenticate'] ?? '') === 'Bearer', 'ohne Connect: 401 ohne Metadaten');

// mit Connect: Ablauf wie im Mitschnitt
HomeAgentHarness::$connect = 'https://example.ipmagic.de/';
$basis = 'https://example.ipmagic.de/hook/homeagent/' . $iid;
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
$a = $oauthAnfrage('POST', '');
pruefe($a['status'] === 401 && ($a['headers']['WWW-Authenticate'] ?? '') === 'Bearer resource_metadata="' . $basis . '/.well-known/oauth-protected-resource", scope="mcp"', 'mit Connect: 401 nennt die Metadaten unter dem Hook: ' . json_encode($a['headers']['WWW-Authenticate'] ?? null));
$stand = $fehlversuche();
$a = $oauthAnfrage('GET', '/.well-known/oauth-protected-resource');
$pr = json_decode($a['body'], true);
pruefe($a['status'] === 200 && ($pr['resource'] ?? null) === $basis && ($pr['authorization_servers'] ?? null) === [$basis], 'Ressourcen-Metadaten mit der Connect-Adresse: ' . $a['body']);
$a = $oauthAnfrage('GET', '/.well-known/openid-configuration');
$as = json_decode($a['body'], true);
pruefe($a['status'] === 200 && ($as['issuer'] ?? null) === $basis && ($as['authorization_endpoint'] ?? null) === $basis . '/oauth/authorize', 'Autorisierungsserver-Metadaten unter dem Hook: ' . $a['body']);
$a = $oauthAnfrage('GET', '/.well-known/oauth-protected-resource?x=1');
pruefe($a['status'] === 200, 'ein Query-String stört die Metadaten nicht');
$a = $oauthAnfrage('GET', '/oauth/authorize?response_type=code');
pruefe($a['status'] === 400 && !isset($a['headers']['Location']), 'authorize ohne Client (seit Teil 2): Fehlerseite ohne Weiterleitung: ' . $a['status']);
$a = $oauthAnfrage('POST', '/oauth/token');
pruefe($a['status'] === 400 && str_contains($a['body'], 'invalid_request'), 'token ohne Felder (seit Teil 3): 400 invalid_request: ' . $a['status'] . ' ' . $a['body']);
foreach (['/oauth/register'] as $pfad) {
    $a = $oauthAnfrage('POST', $pfad);
    pruefe($a['status'] === 503 && str_contains($a['body'], 'temporarily_unavailable'), 'noch nicht gebaut: ' . $pfad . ' antwortet 503 temporarily_unavailable: ' . $a['status'] . ' ' . $a['body']);
}
pruefe($stand === '' && $fehlversuche() === '', 'weder das POST ohne Anmeldung noch die OAuth-Adressen zählen als Fehlversuch (Review R7): ' . $fehlversuche());

// Feste Tokens gelten weiter, im Header und in der Adresse
pruefe(str_contains($oauthAnfrage('POST', '', 'Bearer ' . $token)['body'], 'Parse error'), 'mit Connect: Token im Header kommt durch');
pruefe(str_contains($oauthAnfrage('POST', '/' . $token)['body'], 'Parse error'), 'mit Connect: Token in der Adresse kommt durch');
$a = $oauthAnfrage('POST', '', 'Bearer falsch-0123456789abcdefghij');
pruefe($a['status'] === 401 && str_contains($a['headers']['WWW-Authenticate'] ?? '', 'resource_metadata='), 'falsches Token: 401 mit Metadaten, damit Claude die Anmeldung neu startet');
try {
    IPS_ApplyChanges($iid);
} catch (Throwable) {
    // ohne die Property (roter Lauf) gibt es nichts zurückzusetzen
}
HomeAgentHarness::$connect = '';

/* --- OAuth Teil 2: Kopplungscode, Einwilligung, Autorisierungscode (build 74) -------------------- */

$claudeId = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
$callback = 'https://claude.ai/api/mcp/auth_callback';
HomeAgentHarness::$documents = [$claudeId => (string)file_get_contents(__DIR__ . '/fixtures/oauth_claude_cimd_2026-10-11.json')];
HomeAgentHarness::$fetched = [];
HomeAgentHarness::$connect = 'https://example.ipmagic.de';
$basis = 'https://example.ipmagic.de/hook/homeagent/' . $iid;
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true), $zugang('Andere', 'andere-token-0123456789abcdef')]));
try {
} catch (Throwable) {
    pruefe(false, 'die Property OAuthEnabled fehlt');
}
IPS_ApplyChanges($iid);
pruefe($status() === IS_ACTIVE, 'Ausgangslage OAuth Teil 2: aktiv, nicht ' . $status());

// Kopplungscode je Zugang; Anfrage wie im Mitschnitt, code_challenge aus RFC 7636 Anhang B
$kopplung = static function (string $name) use ($m): string {
    try {
        return $m->CreatePairingCode($name);
    } catch (Throwable) {
        return '';
    }
};
$text = $kopplung('Claude-App');
$code = preg_match('/\b(\d{6})\b/', $text, $treffer) === 1 ? $treffer[1] : '';
pruefe($code !== '' && str_contains($text, 'Claude-App'), 'CreatePairingCode nennt Zugang und sechsstelligen Code: ' . $text);
pruefe(preg_match('/\b\d{6}\b/', $kopplung('Gibt es nicht')) !== 1, 'für einen unbekannten Zugang gibt es keinen Code: ' . $kopplung('Gibt es nicht'));
pruefe(!str_contains($logText(), $code ?: 'kein Code'), 'der Kopplungscode steht nicht im Log');

$abfrage = [
    'response_type' => 'code', 'client_id' => $claudeId, 'redirect_uri' => $callback,
    'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'code_challenge_method' => 'S256',
    'state' => str_repeat('s', 43), 'scope' => 'mcp offline_access', 'resource' => $basis, 'prompt' => 'consent',
];
$autorisieren = static function (string $methode, array $abfrage, array $formular = []) use ($hook, $m, $iid): array {
    $_SERVER = ['REQUEST_METHOD' => $methode, 'REQUEST_URI' => '/hook/homeagent/' . $iid . '/oauth/authorize' . ($methode === 'GET' ? '?' . http_build_query($abfrage) : ''), 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '79.250.0.1'];
    $_GET = $methode === 'GET' ? $abfrage : [];
    HomeAgentHarness::$body = $methode === 'POST' ? http_build_query($abfrage + $formular) : '';
    $m->response = null;
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
        $_GET = [];
    }
    return $m->response ?? ['status' => 0, 'headers' => [], 'body' => ''];
};

// GET zeigt die Einwilligung und verbraucht nichts (der Service Worker ruft die Seite ein zweites Mal)
$a = $autorisieren('GET', $abfrage);
pruefe($a['status'] === 200 && str_starts_with($a['headers']['Content-Type'] ?? '', 'text/html'), 'GET authorize: Einwilligungsseite als HTML: ' . $a['status'] . ' ' . substr($a['body'], 0, 120));
pruefe(str_contains($a['body'], 'Claude') && str_contains($a['body'], 'claude.ai') && str_contains($a['body'], 'action="' . $basis . '/oauth/authorize"'), 'die Seite nennt Client und Host der Rücksprungadresse');
pruefe(($a['headers']['X-Frame-Options'] ?? '') === 'DENY' && str_contains($a['headers']['Content-Security-Policy'] ?? '', "frame-ancestors 'none'"), 'die Seite lässt sich nicht einbetten');
pruefe(HomeAgentHarness::$fetched === [$claudeId], 'das Client-Dokument wurde von seiner Adresse geholt: ' . json_encode(HomeAgentHarness::$fetched));
$a = $autorisieren('GET', $abfrage);
pruefe($a['status'] === 200 && count(HomeAgentHarness::$fetched) === 1, 'zweites GET: wieder die Seite, das Dokument kommt aus dem Zwischenspeicher');
pruefe($fehlversuche() === '', 'ein GET zählt nicht als Fehlversuch');

// ChatGPT (Forum 09.12.2026): Sein Dokument nennt im Einzelfeld private_key_jwt und in der Liste auch none, die Anmeldung
// endete mit „client document not usable“. Fixture ist das echte Dokument vom 09.12.2026.
$chatgptId = 'https://chatgpt.com/oauth/client.json';
HomeAgentHarness::$documents[$chatgptId] = (string)file_get_contents(__DIR__ . '/fixtures/oauth_chatgpt_cimd_2026-12-09.json');
$a = $autorisieren('GET', ['client_id' => $chatgptId, 'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect'] + $abfrage);
pruefe($a['status'] === 200 && str_contains($a['body'], 'ChatGPT') && str_contains($a['body'], 'chatgpt.com'), 'ChatGPT bekommt die Einwilligungsseite mit Name und Host: ' . $a['status']);
pruefe($fehlversuche() === '', 'ChatGPTs Dokument zählt nicht als Fehlversuch');

// Fehler vor der Prüfung der Rücksprungadresse: Fehlerseite, keine Weiterleitung
$a = $autorisieren('GET', ['redirect_uri' => 'https://evil.example/cb'] + $abfrage);
pruefe($a['status'] === 400 && !isset($a['headers']['Location']), 'fremde Rücksprungadresse: 400 ohne Weiterleitung');
$a = $autorisieren('GET', ['client_id' => 'https://unbekannt.example/client'] + $abfrage);
pruefe($a['status'] === 400 && !isset($a['headers']['Location']), 'Client-Dokument nicht lesbar: 400 ohne Weiterleitung');
// Code-Review 12.10.2026 (Befund 1): oauth/authorize ist ohne Anmeldung erreichbar, und gethostbynamel() hatte
// kein Zeitlimit. Ein nicht lesbares Dokument wird kurz gemerkt, damit Wiederholungen nicht jedes Mal warten.
$a = $autorisieren('GET', ['client_id' => 'https://unbekannt.example/client'] + $abfrage);
pruefe(count(array_keys(HomeAgentHarness::$fetched, 'https://unbekannt.example/client', true)) === 1, 'ein nicht lesbares Client-Dokument wird nicht gleich noch einmal geholt: ' . json_encode(HomeAgentHarness::$fetched));
// Security-Review 24.10.2026 (Befund 1): Mit wechselnder client_id holte jede Anfrage ohne Anmeldung ein Dokument (bis 5 s
// je PHP-Thread der Anlage), ungebremst. Ein nicht lesbares Dokument zählt jetzt als Fehlversuch, und neue Dokumente
// holt das Modul höchstens CLIENT_DOCUMENT_FETCHES je Minute, über alle Absender.
pruefe($fehlversuche() !== '', 'ein nicht lesbares Client-Dokument zählt als Fehlversuch');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'OAuthFetches', ''); // die Abrufe weiter oben zählen nicht mit
$geholtVorher = count(HomeAgentHarness::$fetched);
for ($i = 1; $i <= 15; $i++) {
    $autorisieren('GET', ['client_id' => 'https://flut' . $i . '.example/client'] + $abfrage);
}
$neuGeholt = count(HomeAgentHarness::$fetched) - $geholtVorher;
pruefe($neuGeholt === 10, 'höchstens 10 neue Client-Dokumente je Minute, über alle Absender: ' . $neuGeholt);
pruefe($fehlversuche() !== '', 'auch ohne Abruf zählt eine nicht lesbare client_id als Fehlversuch');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'OAuthFetches', '');
try {
    $optionen = (new ReflectionMethod(HomeAgent::class, 'clientDocumentOptions'))->invoke(null);
} catch (Throwable $e) {
    $optionen = [];
}
$vorher = $optionen[CURLOPT_PREREQFUNCTION] ?? null;
pruefe(is_callable($vorher) && $vorher(null, '10.0.0.1', '10.0.0.2', 443, 50000) === CURL_PREREQFUNC_ABORT && $vorher(null, '160.79.106.181', '10.0.0.2', 443, 50000) === CURL_PREREQFUNC_OK, 'die Adresse wird nach dem Verbindungsaufbau geprüft, bevor die Anfrage hinausgeht: privat abbrechen, öffentlich weiter');
pruefe(($optionen[CURLOPT_CONNECTTIMEOUT] ?? 0) === 5 && !isset($optionen[CURLOPT_RESOLVE]) && ($optionen[CURLOPT_PROTOCOLS_STR] ?? '') === 'https', 'curl löst selbst auf, mit Zeitlimit 5 s, nur HTTPS: ' . json_encode(array_keys($optionen)));
$quelle = (string)file_get_contents(dirname(__DIR__) . '/HomeAgent/module.php');
pruefe(!str_contains($quelle, 'gethostbynamel'), 'keine Namensauflösung ohne Zeitlimit mehr');
$a = $autorisieren('GET', ['client_id' => 'https://192.168.178.86/client'] + $abfrage);
pruefe($a['status'] === 400 && !in_array('https://192.168.178.86/client', HomeAgentHarness::$fetched, true), 'eine Adresse im eigenen Netz wird gar nicht erst abgerufen');
$a = $autorisieren('GET', ['code_challenge_method' => 'plain'] + $abfrage);
pruefe($a['status'] === 302 && str_starts_with($a['headers']['Location'] ?? '', $callback . '?error=invalid_request'), 'Fehler nach geprüfter Rücksprungadresse gehen zurück an den Client: ' . ($a['headers']['Location'] ?? '-'));

// POST: falscher Code, Ablehnen, richtiger Code
$a = $autorisieren('POST', $abfrage, ['pairing_code' => $code === '000000' ? '000001' : '000000', 'decision' => 'allow']);
pruefe($a['status'] === 200 && !isset($a['headers']['Location']) && str_contains($a['body'], 'pairing_code'), 'falscher Kopplungscode: Seite wieder mit Hinweis: ' . $a['status']);
pruefe($fehlversuche() !== '', 'ein falscher Kopplungscode zählt als Fehlversuch');
$a = $autorisieren('POST', $abfrage, ['pairing_code' => '', 'decision' => 'deny']);
pruefe($a['status'] === 302 && ($a['headers']['Location'] ?? '') === $callback . '?error=access_denied&state=' . str_repeat('s', 43) . '&iss=' . rawurlencode($basis), 'Ablehnen: access_denied mit state und iss: ' . ($a['headers']['Location'] ?? '-'));
$a = $autorisieren('POST', $abfrage, ['pairing_code' => $code, 'decision' => 'allow']);
$ziel = (string)($a['headers']['Location'] ?? '');
parse_str((string)parse_url($ziel, PHP_URL_QUERY), $antwort);
pruefe($a['status'] === 302 && str_starts_with($ziel, $callback . '?code=') && ($antwort['state'] ?? '') === str_repeat('s', 43) && ($antwort['iss'] ?? '') === $basis, 'richtiger Code: Weiterleitung mit code, state und iss: ' . $ziel);
$autCode = (string)($antwort['code'] ?? '');
pruefe(strlen($autCode) >= 43, 'der Autorisierungscode hat mindestens 256 Bit: ' . strlen($autCode));
$puffer = (string)(new ReflectionMethod($m, 'GetBuffer'))->invoke($m, 'OAuthCodes');
pruefe($puffer !== '' && !str_contains($puffer, $autCode) && !str_contains($puffer, $code), 'Codes nur als Hash im Buffer');
pruefe(!str_contains($logText(), $autCode) && !str_contains($logText(), $code), 'kein Code im Log');
$a = $autorisieren('POST', $abfrage, ['pairing_code' => $code, 'decision' => 'allow']);
pruefe($a['status'] === 200 && !isset($a['headers']['Location']), 'derselbe Kopplungscode gilt nur einmal');

try {
    IPS_ApplyChanges($iid);
} catch (Throwable) {
}
HomeAgentHarness::$connect = '';

/* --- OAuth Teil 3: Token-Endpunkt (build 75) ------------------------------------------------------ */

// Form der Token-Anfrage angenommen nach Claude-Doku und RFC 6749 (noch kein Mitschnitt).
HomeAgentHarness::$connect = 'https://example.ipmagic.de';
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true), $zugang('Andere', 'andere-token-0123456789abcdef')]));
try {
} catch (Throwable) {
}
IPS_ApplyChanges($iid);
$tokenAnfrage = static function (array $formular, string $methode = 'POST') use ($hook, $m, $iid): array {
    $_SERVER = ['REQUEST_METHOD' => $methode, 'REQUEST_URI' => '/hook/homeagent/' . $iid . '/oauth/token', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '160.79.106.181', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
    HomeAgentHarness::$body = http_build_query($formular);
    $m->response = null;
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
    }
    $antwort = $m->response ?? ['status' => 0, 'headers' => [], 'body' => ''];
    return $antwort + ['json' => json_decode($antwort['body'], true) ?? []];
};
$neuerCode = static function () use ($kopplung, $autorisieren, $abfrage): string {
    $text = $kopplung('Claude-App');
    $kopplungscode = preg_match('/\b(\d{6})\b/', $text, $t) === 1 ? $t[1] : '';
    $a = $autorisieren('POST', $abfrage, ['pairing_code' => $kopplungscode, 'decision' => 'allow']);
    parse_str((string)parse_url((string)($a['headers']['Location'] ?? ''), PHP_URL_QUERY), $q);
    return (string)($q['code'] ?? '');
};
$autCode = $neuerCode();
pruefe($autCode !== '', 'Ausgangslage Token: ein Autorisierungscode aus Teil 2');
$einloesen = ['grant_type' => 'authorization_code', 'code' => $autCode, 'redirect_uri' => $callback, 'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'client_id' => $claudeId, 'resource' => $basis];

$a = $tokenAnfrage($einloesen);
pruefe($a['status'] === 200 && ($a['json']['token_type'] ?? '') === 'Bearer' && ($a['json']['expires_in'] ?? 0) === 3600 && strlen((string)($a['json']['access_token'] ?? '')) >= 43 && strlen((string)($a['json']['refresh_token'] ?? '')) >= 43, 'Code eingelöst: Zugriffs- und Erneuerungstoken: ' . $a['status'] . ' ' . $a['body']);
pruefe(($a['headers']['Cache-Control'] ?? '') === 'no-store' && ($a['headers']['Content-Type'] ?? '') === 'application/json', 'Token-Antwort nicht zwischenspeichern');
$zugriff1 = (string)($a['json']['access_token'] ?? '');
$erneuern1 = (string)($a['json']['refresh_token'] ?? '');
try {
    $gespeichert = (string)(new ReflectionMethod($m, 'ReadAttributeString'))->invoke($m, 'OAuthGrants') . (string)(new ReflectionMethod($m, 'GetBuffer'))->invoke($m, 'OAuthTokens');
} catch (Throwable) {
    $gespeichert = ''; // ohne das Attribut (roter Lauf)
}
pruefe($gespeichert !== '' && $zugriff1 !== '' && !str_contains($gespeichert, $zugriff1) && !str_contains($gespeichert, $erneuern1), 'Tokens nur als Hash im Attribut und Buffer');
pruefe(!str_contains($logText(), $zugriff1 ?: 'x') && !str_contains($logText(), $erneuern1 ?: 'x'), 'kein Token im Log');

$a = $tokenAnfrage($einloesen);
pruefe($a['status'] === 400 && ($a['json']['error'] ?? '') === 'invalid_grant', 'derselbe Code ein zweites Mal: invalid_grant');
$a = $tokenAnfrage(['grant_type' => 'password', 'client_id' => $claudeId]);
pruefe($a['status'] === 400 && ($a['json']['error'] ?? '') === 'unsupported_grant_type', 'andere grant_type: unsupported_grant_type');
$a = $tokenAnfrage([], 'GET');
pruefe($a['status'] === 405, 'Token-Endpunkt nur per POST');

// Erneuern mit Rotation, Wiederverwendung widerruft die Familie
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern1, 'client_id' => $claudeId]);
$erneuern2 = (string)($a['json']['refresh_token'] ?? '');
pruefe($a['status'] === 200 && $erneuern2 !== '' && $erneuern2 !== $erneuern1 && ($a['json']['access_token'] ?? '') !== $zugriff1, 'Erneuern liefert neue Tokens: ' . $a['status'] . ' ' . ($a['json']['error'] ?? ''));
// Die Antwort mit $erneuern2 ging verloren (betreute Anlage 16.10.2026): Das vorige gilt noch, solange die
// Erneuerung unbenutzt ist. Das nie zugestellte $erneuern2 ist danach verbraucht und widerruft die Familie.
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern1, 'client_id' => $claudeId]);
$erneuern3 = (string)($a['json']['refresh_token'] ?? '');
pruefe($a['status'] === 200 && $erneuern3 !== '' && $erneuern3 !== $erneuern2, 'voriges Erneuerungstoken vor Benutzung der Erneuerung: neues Paar: ' . $a['status'] . ' ' . ($a['json']['error'] ?? ''));
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern2, 'client_id' => $claudeId]);
pruefe($a['status'] === 400 && ($a['json']['error'] ?? '') === 'invalid_grant', 'das nie zugestellte Erneuerungstoken: invalid_grant');
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern3, 'client_id' => $claudeId]);
pruefe($a['status'] === 400 && ($a['json']['error'] ?? '') === 'invalid_grant', 'nach der Wiederverwendung gilt auch das neue nicht mehr');

// Ein geändertes Token des Zugangs trennt dessen OAuth-Clients
$autCode = $neuerCode();
$a = $tokenAnfrage(['code' => $autCode] + $einloesen);
$erneuern3 = (string)($a['json']['refresh_token'] ?? '');
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', 'neues-token-0123456789abcdef', 'Halle', true)]));
IPS_ApplyChanges($iid);
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern3, 'client_id' => $claudeId]);
pruefe($erneuern3 !== '' && $a['status'] === 400 && ($a['json']['error'] ?? '') === 'invalid_grant', 'Zugang mit neuem Token: Erneuern scheitert mit invalid_grant');
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => 'erfunden-0123456789', 'client_id' => $claudeId]);
pruefe($fehlversuche() !== '', 'ungültige Erneuerungen zählen als Fehlversuch');

try {
    IPS_ApplyChanges($iid);
} catch (Throwable) {
}
HomeAgentHarness::$connect = '';

/* --- OAuth Teil 4: Anmeldung mit dem Zugriffstoken (build 76) ------------------------------------- */

HomeAgentHarness::$connect = 'https://example.ipmagic.de';
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true), $zugang('Andere', 'andere-token-0123456789abcdef')]));
try {
} catch (Throwable) {
}
IPS_ApplyChanges($iid);
$mcp = static function (string $auth, string $methode, array $params = []) use ($hook, $m, $iid): array {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $iid, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '160.79.106.181'];
    if ($auth !== '') {
        $_SERVER['HTTP_AUTHORIZATION'] = $auth;
    }
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $methode, 'params' => (object)$params]);
    $m->response = null;
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
    }
    $antwort = $m->response ?? ['status' => 0, 'headers' => [], 'body' => ''];
    return $antwort + ['json' => json_decode($antwort['body'], true) ?? []];
};
$koppeln = static function (string $scope = 'mcp offline_access') use ($neuerCode, $tokenAnfrage, $einloesen): array {
    $code = $neuerCode();
    return $tokenAnfrage(['code' => $code] + $einloesen)['json'];
};
$tokens = $koppeln();
$zugriff = (string)($tokens['access_token'] ?? '');
pruefe($zugriff !== '', 'Ausgangslage: Zugriffstoken über Kopplung, Code und Token-Endpunkt');

// Der OAuth-Client bekommt die Werkzeuge und Antworten des gekoppelten Zugangs. Über den Connector von claude.ai immer mit
// Apps: claude.ai merkt sich die Liste je Konto, eine Claude-Code-Sitzung über dieselben Connectors holte sie ohne Apps,
// und der Chat verlor show_chart und show_devices (nuc und betreute Anlage 26.10.2026, 11:45:28 claude-code 2.1.310).
$perOAuth = $mcp('Bearer ' . $zugriff, 'tools/list');
$perToken = $mcp('Bearer ' . $token, 'tools/list');
$namen = static fn (array $a): array => array_column($a['json']['result']['tools'] ?? [], 'name');
pruefe($perOAuth['status'] === 200 && $namen($perOAuth) === ['get_state', 'show_chart', 'show_devices'] && $namen($perToken) === ['get_state'],
    'tools/list über claude.ai mit Apps, mit dem festen Token ohne (nur abfragen): ' . json_encode([$namen($perOAuth), $namen($perToken)]));
// Protokoll 2026-07-28 wie claude-code über die claude.ai-Connectors: ohne io.modelcontextprotocol/ui
$modern = static function (string $auth, string $client) use ($hook, $m, $iid): array {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $iid, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '160.79.106.181',
        'HTTP_AUTHORIZATION' => $auth, 'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/list'];
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => [
        'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
        'io.modelcontextprotocol/clientInfo'         => ['name' => $client, 'version' => '2.1.310'],
        'io.modelcontextprotocol/clientCapabilities' => (object)[],
    ]]]);
    $m->response = null;
    ob_start();
    try {
        $hook->invoke($m);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
    }
    $antwort = $m->response ?? ['status' => 0, 'headers' => [], 'body' => ''];
    return $antwort + ['json' => json_decode($antwort['body'], true) ?? []];
};
$a = $modern('Bearer ' . $zugriff, 'claude-code');
pruefe(in_array('show_chart', $namen($a), true), 'claude-code ohne Apps-Fähigkeit über den Connector von claude.ai: trotzdem mit Apps: ' . $a['status'] . ' ' . json_encode($namen($a)) . ' ' . substr($a['body'], 0, 120));
$a = $modern('Bearer ' . $token, 'claude-code');
pruefe($a['status'] === 200 && $namen($a) === ['get_state'], 'claude-code mit festem Token bleibt ohne Apps: ' . $a['status'] . ' ' . json_encode($namen($a)));
$init = $mcp('Bearer ' . $zugriff, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object)[], 'clientInfo' => ['name' => 'claude-ai', 'version' => '0.1.0']]);
pruefe(str_contains((string)($init['json']['result']['instructions'] ?? ''), 'only read'), 'die Anleitung sagt dem Assistenten, dass der Zugang nur abfragen kann: ' . substr((string)($init['json']['result']['instructions'] ?? ''), 0, 160));
$aufruf = $mcp('Bearer ' . $zugriff, 'tools/call', ['name' => 'get_state', 'arguments' => (object)[]]);
pruefe(str_contains((string)($aufruf['json']['result']['content'][0]['text'] ?? ''), 'room=Halle'), 'ohne Raum gilt der Standardraum des Zugangs: ' . substr((string)($aufruf['json']['result']['content'][0]['text'] ?? ''), 0, 120));
pruefe(!str_contains($logText(), $zugriff), 'das Zugriffstoken steht nicht im Log');

// Ungültig, abgelaufen, widerrufen, Zugang geändert: 401 mit invalid_token und Metadaten
$basis = 'https://example.ipmagic.de/hook/homeagent/' . $iid;
$erwartet = 'Bearer resource_metadata="' . $basis . '/.well-known/oauth-protected-resource", scope="mcp", error="invalid_token"';
$a = $mcp('Bearer erfundenes-zugriffstoken-0123456789', 'tools/list');
pruefe($a['status'] === 401 && ($a['headers']['WWW-Authenticate'] ?? '') === $erwartet, 'unbekanntes Token: 401 mit invalid_token: ' . json_encode($a['headers']['WWW-Authenticate'] ?? null));
$a = $mcp('', 'tools/list');
pruefe($a['status'] === 401 && !str_contains($a['headers']['WWW-Authenticate'] ?? '', 'invalid_token'), 'ohne Anmeldung: 401 ohne invalid_token');
$puffer = (new ReflectionMethod($m, 'GetBuffer'));
$alt = (string)$puffer->invoke($m, 'OAuthTokens');
$abgelaufen = array_map(static fn (array $e): array => ['expires' => time() - 1] + $e, (array)json_decode($alt, true));
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'OAuthTokens', json_encode($abgelaufen));
$a = $mcp('Bearer ' . $zugriff, 'tools/list');
pruefe($a['status'] === 401 && ($a['headers']['WWW-Authenticate'] ?? '') === $erwartet, 'abgelaufenes Zugriffstoken: 401, Claude erneuert dann');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'OAuthTokens', $alt);
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 200, 'Gegenprobe: mit gültigem Ablauf wieder 200');
try {
    (new ReflectionMethod($m, 'WriteAttributeString'))->invoke($m, 'OAuthGrants', '{}');
} catch (Throwable) {
}
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 401, 'widerrufene Kopplung: das Zugriffstoken gilt sofort nicht mehr');

$zugriff = (string)($koppeln()['access_token'] ?? '');
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 200, 'neue Kopplung gilt');
HomeAgentHarness::$connect = '';
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 401, 'ohne Connect: OAuth-Tokens gelten nicht');
HomeAgentHarness::$connect = 'https://example.ipmagic.de';
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', 'neues-token-0123456789abcdef', 'Halle', true)]));
IPS_ApplyChanges($iid);
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 401, 'neues Token am Zugang: das Zugriffstoken gilt sofort nicht mehr');

try {
    IPS_ApplyChanges($iid);
} catch (Throwable) {
}
HomeAgentHarness::$connect = '';

/* --- Befunde aus /code-review vom 11.10.2026 (build 78) ------------------------------------------ */

HomeAgentHarness::$connect = 'https://example.ipmagic.de';
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Halle', 'Aliases' => '', 'Floor' => '']]));
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true)]));
IPS_ApplyChanges($iid);
pruefe($status() === IS_ACTIVE, 'Ausgangslage Review: aktiv, nicht ' . $status());

// R9: Ein Aufruf mit festem Token braucht die Connect-Adresse nicht
HomeAgentHarness::$connectCalls = 0;
$a = $mcp('Bearer ' . $token, 'tools/list');
pruefe($a['status'] === 200 && HomeAgentHarness::$connectCalls === 0, 'festes Token: keine Abfrage der Connect-Adresse, nicht ' . HomeAgentHarness::$connectCalls);

// R7: Was zum normalen Ablauf gehört, zählt nicht als Fehlversuch
$mcp('', 'tools/list');
pruefe($fehlversuche() === '', 'eine Anfrage ohne Anmeldung (Beginn der OAuth-Suche) zählt nicht');
$tokens = $koppeln();
$zugriff = (string)($tokens['access_token'] ?? '');
$alt = (string)(new ReflectionMethod($m, 'GetBuffer'))->invoke($m, 'OAuthTokens');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'OAuthTokens', json_encode(array_map(static fn (array $e): array => ['expires' => time() - 1] + $e, (array)json_decode($alt, true))));
$a = $mcp('Bearer ' . $zugriff, 'tools/list');
pruefe($a['status'] === 401 && $fehlversuche() === '', 'ein abgelaufenes Zugriffstoken zählt nicht: ' . $fehlversuche());
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'OAuthTokens', $alt);
$mcp('Bearer erfundenes-token-0123456789abcdef', 'tools/list');
pruefe($fehlversuche() !== '', 'ein unbekanntes Token zählt weiter');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'SignInFailures', '');

// R1: Erneuern, während der Zugang nicht benutzbar ist, kostet die Kopplung nicht
$erneuern = (string)($tokens['refresh_token'] ?? '');
// Ein fehlender Name sperrt den Zugang; ein zweiter hält den Endpunkt offen. Bis build 241 sperrte hier ein
// Tippfehler im Standardraum, das tut er seit B96 nicht mehr.
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('', $token, 'Halle', true), $zugang('Andere', 'andere-token-0123456789abcdef')]));
IPS_ApplyChanges($iid);
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern, 'client_id' => $claudeId]);
pruefe($a['status'] === 400 && ($a['json']['error'] ?? '') === 'invalid_grant', 'Zugang gesperrt: Erneuern scheitert: ' . $a['status']);
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true)]));
IPS_ApplyChanges($iid);
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => $erneuern, 'client_id' => $claudeId]);
pruefe($a['status'] === 200 && isset($a['json']['access_token']), 'Zugang wieder benutzbar: dasselbe Erneuerungstoken gilt noch: ' . $a['status'] . ' ' . ($a['json']['error'] ?? ''));

// R2: Ist die Sperre belegt, gibt es keine Tokens, die nie gespeichert wurden
$code = $neuerCode();
IPS_SemaphoreEnter('HAGT_OAuthGrants_' . $iid, 0);
$a = $tokenAnfrage(['code' => $code] + $einloesen);
IPS_SemaphoreLeave('HAGT_OAuthGrants_' . $iid);
pruefe($a['status'] === 503 && ($a['json']['error'] ?? '') === 'temporarily_unavailable' && !isset($a['json']['access_token']), 'Sperre belegt: 503 statt ungespeicherter Tokens: ' . $a['status'] . ' ' . $a['body']);
IPS_SemaphoreEnter('HAGT_OAuthPairings_' . $iid, 0);
$text = $kopplung('Claude-App');
IPS_SemaphoreLeave('HAGT_OAuthPairings_' . $iid);
pruefe(preg_match('/\b\d{6}\b/', $text) !== 1, 'Sperre belegt: kein Kopplungscode, der nie gespeichert wurde: ' . $text);

// R6: Der Körper der OAuth-Endpunkte ist begrenzt
$a = $tokenAnfrage(['grant_type' => 'refresh_token', 'refresh_token' => str_repeat('x', 20000), 'client_id' => $claudeId]);
pruefe($a['status'] === 413 && HomeAgentHarness::$bodyLimit > 0 && HomeAgentHarness::$bodyLimit <= 16384, 'Token-Endpunkt: übergroßer Körper 413, gelesen mit Grenze ' . HomeAgentHarness::$bodyLimit . ': ' . $a['status']);
$a = $autorisieren('POST', $abfrage, ['pairing_code' => str_repeat('1', 20000), 'decision' => 'allow']);
pruefe($a['status'] === 413 && HomeAgentHarness::$bodyLimit > 0 && HomeAgentHarness::$bodyLimit <= 16384, 'Autorisierung: übergroßer Körper 413: ' . $a['status']);

try {
    IPS_ApplyChanges($iid);
} catch (Throwable) {
}
HomeAgentHarness::$connect = '';

/* --- OAuth im Formular und im Selbsttest (build 79) ---------------------------------------------- */

HomeAgentHarness::$connect = '';
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true)]));
IPS_ApplyChanges($iid);
pruefe(str_contains($m->RunSelfTest(), 'Sign-in with OAuth for the Claude app: not available, Symcon Connect is not active'), 'Selbsttest ohne Connect: ' . $m->RunSelfTest());

HomeAgentHarness::$connect = 'https://example.ipmagic.de';
$basis = 'https://example.ipmagic.de/hook/homeagent/' . $iid;
try {
    (new ReflectionMethod($m, 'WriteAttributeString'))->invoke($m, 'OAuthGrants', '{}');
} catch (Throwable) {
}
$tokens = $koppeln();
$zugriff = (string)($tokens['access_token'] ?? '');
pruefe(str_contains($m->RunSelfTest(), 'Sign-in with OAuth: 1 assistant paired'), 'Selbsttest nennt die gekoppelten Assistenten: ' . $m->RunSelfTest());

$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
$element = static function (string $name) use (&$alle): ?array {
    foreach ($alle as $e) {
        if (($e['name'] ?? '') === $name) {
            return $e;
        }
    }
    return null;
};
$mitAufruf = static function (string $aufruf) use (&$alle): ?array {
    foreach ($alle as $e) {
        if (str_contains((string)($e['onClick'] ?? ''), $aufruf)) {
            return $e;
        }
    }
    return null;
};
pruefe($element('OAuthEnabled') === null, 'Formular: kein Schalter „Anmeldung per OAuth“ mehr');
pruefe(str_contains((string)($element('ClaudeStep1')['caption'] ?? ''), $basis) && ($element('ClaudeStep1')['visible'] ?? true) === true && ($element('ClaudeNoConnect')['visible'] ?? true) === false, 'Formular: Schritt 1 nennt die Adresse für die Claude-App: ' . ($element('ClaudeStep1')['caption'] ?? '-'));
$auswahl = $element('PairingAccess');
pruefe(($auswahl['type'] ?? '') === 'Select' && array_column($auswahl['options'] ?? [], 'value') === ['Claude-App'] && ($auswahl['value'] ?? '') === 'Claude-App', 'Formular: Auswahl des Zugangs direkt am Knopf, vorbelegt: ' . json_encode($auswahl));
pruefe($mitAufruf('HAGT_CreatePairingCode($id, $PairingAccess)') !== null, 'Formular: Knopf Kopplungscode für den gewählten Zugang');
pruefe($mitAufruf("HAGT_CreatePairingCode(\$id, \$Accesses['Name'])") === null, 'kein Knopf mehr, der eine ausgewählte Zeile voraussetzt');
$liste = $element('OAuthClients');
$zeile = $liste['values'][0] ?? [];
pruefe(($liste['type'] ?? '') === 'List' && ($liste['loadValuesFromConfiguration'] ?? true) === false && count($liste['values'] ?? []) === 1, 'Formular: Liste der gekoppelten Assistenten mit einer Zeile: ' . json_encode($liste['values'] ?? null));
// Burkhard 12.10.2026: wie in der Spalte „Verbindung“ heißt der Client so wie der Unterbereich
pruefe(($zeile['Client'] ?? '') === 'Claude app' && ($zeile['Access'] ?? '') === 'Claude-App' && ($zeile['Family'] ?? '') !== '', 'Zeile nennt Client mit Host und Zugang: ' . json_encode($zeile));
pruefe(preg_match('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/', (string)($zeile['Paired'] ?? '')) === 1 && preg_match('/^\d{2}\.\d{2}\.\d{4}$/', (string)($zeile['Expires'] ?? '')) === 1, 'Zeile mit Datum der Kopplung und Ablauf: ' . json_encode($zeile));
$spalte = array_column($liste['columns'] ?? [], null, 'name')['Revoke'] ?? [];
pruefe(($spalte['onClick'] ?? '') === "HAGT_UIRevokeClient(\$id, \$OAuthClients['Family']);" && ($spalte['confirm'] ?? '') !== '' && ($zeile['Revoke'] ?? '') === '✖ revoke' && ($spalte['caption'] ?? '') === 'Action', 'Formular: „widerrufen“ als Spalte in der Zeile, mit Rückfrage: ' . json_encode($spalte));
pruefe($mitAufruf("HAGT_UIRevokeClient(\$id, \$OAuthClients['Family'])") === null, 'kein Knopf mehr, der eine ausgewählte Zeile voraussetzt');
pruefe(($liste['visible'] ?? true) === true && ($liste['rowCount'] ?? 0) === 1, 'die Liste ist sichtbar und so hoch wie ihre Einträge: ' . json_encode($liste['rowCount'] ?? null));
pruefe(!str_contains((string)json_encode($formular), $zugriff ?: 'kein Token'), 'kein Token im Formular');

// Widerrufen trennt sofort
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 200, 'vor dem Widerruf gilt das Zugriffstoken');
$m->formUpdates = [];
try {
    $m->UIRevokeClient((string)($zeile['Family'] ?? ''));
} catch (Throwable $e) {
    pruefe(false, 'UIRevokeClient fehlt: ' . $e->getMessage());
}
pruefe($mcp('Bearer ' . $zugriff, 'tools/list')['status'] === 401, 'nach dem Widerruf gilt das Zugriffstoken sofort nicht mehr');
$aktualisiert = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'OAuthClients' && $u[1] === 'values'));
pruefe($aktualisiert !== [] && json_decode((string)end($aktualisiert)[2], true) === [], 'die Liste im offenen Formular wird leer: ' . json_encode($m->formUpdates));
pruefe(str_contains($m->RunSelfTest(), 'Sign-in with OAuth: 0 assistants paired'), 'Selbsttest nach dem Widerruf: ' . $m->RunSelfTest());

HomeAgentHarness::$connect = '';
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
pruefe(($element('ClaudeStep1')['visible'] ?? true) === false && ($element('PairingRow')['visible'] ?? true) === false && ($element('ClaudeStep2')['visible'] ?? true) === false, 'ohne Connect: keine Schritte für die Claude-App');
pruefe(($element('ClaudeNoConnect')['visible'] ?? false) === true && ($element('ClaudeConnectDown')['visible'] ?? true) === false, 'ohne Connect: der Hinweis, dass die Claude-App Connect braucht');
// Burkhard 12.10.2026: Connect war kurz getrennt (Log 10:10 bis 10:11), das Formular sagte „braucht ein aktives
// Symcon Connect“. Ist Connect eingerichtet, aber gerade getrennt, sagt es das.
HomeAgentHarness::$connectConfigured = true;
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
pruefe(($element('ClaudeConnectDown')['visible'] ?? false) === true && ($element('ClaudeNoConnect')['visible'] ?? true) === false, 'Connect eingerichtet, aber getrennt: eigener Hinweis');
pruefe(str_contains($m->RunSelfTest(), 'Sign-in with OAuth for the Claude app: not available right now, Symcon Connect is set up but not connected'), 'Selbsttest bei getrenntem Connect: ' . $m->RunSelfTest());
HomeAgentHarness::$connectConfigured = false;

/* --- Einsteigerfreundlicher Bereich „Endpunkt und Zugänge“ (build 80) ----------------------------- */

// Burkhard 12.10.2026 zum Formular: „für einsteiger wirkt es kompliziert“. Die Zugänge zeigen in Worten,
// wie sie verbunden sind; darunter steht je Assistent, was zu tun ist, mit echten Adressen.
HomeAgentHarness::$connect = 'https://example.ipmagic.de';
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude-App', $token, 'Halle', true), $zugang('Home Assistant', 'ha-token-0123456789abcdefgh', '', false, true), $zugang('Claude Code', 'cc-token-0123456789abcdefgh')]));
IPS_ApplyChanges($iid);
try {
    (new ReflectionMethod($m, 'WriteAttributeString'))->invoke($m, 'OAuthGrants', '{}');
} catch (Throwable) {
}
$koppeln();
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
$verbindung = array_column($element('Accesses')['values'] ?? [], 'Connection');
// Burkhard 12.10.2026: „angemeldet: Claude-App“ statt „claude.ai“, dann weiß man, wo man suchen muss
pruefe($verbindung === ['signed in: Claude app', 'address with token', 'token in the header'], 'Spalte Verbindung je Zugang in Worten, mit dem Namen des Unterbereichs: ' . json_encode($verbindung));
$bezeichnung = static function (array $familie) use ($m): ?string {
    try {
        return (new ReflectionMethod($m, 'clientLabel'))->invoke($m, $familie);
    } catch (Throwable) {
        return null;
    }
};
pruefe($bezeichnung(['client_id' => 'https://claude.ai/oauth/claude-code-client-metadata', 'client_name' => 'Claude Code']) === 'Claude Code', 'Claude Code meldet sich auch von claude.ai und heißt Claude Code');
pruefe($bezeichnung(['client_id' => 'https://example.org/client.json', 'client_name' => 'Mein Client']) === 'Mein Client (example.org)', 'ein unbekannter Client mit seinem Namen und Host');
pruefe(!str_contains((string)json_encode($formular), $token) && !str_contains((string)json_encode($formular), 'ha-token-0123456789abcdefgh'), 'kein Token im Formular');
$endpunkt = (string)($element('Endpoint')['caption'] ?? '');
pruefe(str_contains($endpunkt, 'http://192.168.178.86:3777/hook/homeagent/' . $iid) && !str_contains($endpunkt, '<address>'), 'Endpunkt im Heimnetz mit der echten IP: ' . $endpunkt);
$adressAuswahl = $element('AddressAccess');
pruefe(array_column($adressAuswahl['options'] ?? [], 'value') === ['Home Assistant'], 'Adresse mit Token nur für Zugänge mit „Token in der Adresse“: ' . json_encode($adressAuswahl['options'] ?? null));
// Burkhard 12.10.2026: Die Adresse als Ausgabe des Knopfs öffnete die Konsole im Browser, das Token passte nicht in
// das kleine Meldungsfenster. Beides steht jetzt in einem eigenen Fenster in einem breiten Textfeld zum Kopieren.
$fenster = $element('SecretPopup');
$feld = array_column(flach($fenster['popup']['items'] ?? []), null, 'name');
pruefe(($fenster['type'] ?? '') === 'PopupAlert' && ($fenster['visible'] ?? true) === false && ($feld['SecretValue']['type'] ?? '') === 'ValidationTextBox' && isset($feld['SecretCaption']), 'eigenes Fenster mit Textfeld zum Kopieren, anfangs zu: ' . json_encode($fenster));
pruefe($mitAufruf('HAGT_UIShowAddress($id, $AddressAccess);') !== null && $mitAufruf('echo HAGT_UIShowAddress($id, $AddressAccess);') === null, 'Knopf „Adresse anzeigen“ neben der Auswahl, ohne Ausgabe');
$gezeigt = static function (callable $aufruf) use ($m): array {
    $m->formUpdates = [];
    oderNull($aufruf);
    $werte = [];
    foreach ($m->formUpdates as [$name, $parameter, $wert]) {
        $werte[$name . '.' . $parameter] = $wert;
    }
    return $werte;
};
$w = $gezeigt(static fn () => $m->UIShowAddress('Home Assistant'));
pruefe(($w['SecretValue.value'] ?? '') === 'http://192.168.178.86:3777/hook/homeagent/' . $iid . '/ha-token-0123456789abcdefgh' && ($w['SecretValue.visible'] ?? null) === true && ($w['SecretPopup.visible'] ?? null) === true && str_contains((string)($w['SecretCaption.caption'] ?? ''), 'Home Assistant'), 'Adresse mit Token im Fenster zum Kopieren: ' . json_encode($w));
$w = $gezeigt(static fn () => $m->UIShowAddress('Claude Code'));
pruefe(!str_contains((string)json_encode($w), 'cc-token') && ($w['SecretValue.visible'] ?? null) === false && str_contains((string)($w['SecretCaption.caption'] ?? ''), 'Token also in the address'), 'ohne „Token in der Adresse“ keine Adresse mit Token, sondern ein Hinweis im Fenster: ' . json_encode($w));
$tokenAuswahl = $element('TokenAccess');
pruefe(array_column($tokenAuswahl['options'] ?? [], 'value') === ['Claude-App', 'Home Assistant', 'Claude Code'], 'Token anzeigen: Auswahl aller benutzbaren Zugänge: ' . json_encode($tokenAuswahl['options'] ?? null));
pruefe($mitAufruf('HAGT_UIShowToken($id, $TokenAccess);') !== null && $mitAufruf('echo HAGT_UIShowToken($id, $TokenAccess);') === null, 'Knopf „Token anzeigen“ neben der Auswahl, ohne Ausgabe');
$w = $gezeigt(static fn () => $m->UIShowToken('Claude Code'));
pruefe(($w['SecretValue.value'] ?? '') === 'cc-token-0123456789abcdefgh' && ($w['SecretPopup.visible'] ?? null) === true && str_contains((string)($w['SecretCaption.caption'] ?? ''), 'Claude Code'), 'das Token im Fenster zum Kopieren: ' . json_encode($w));
$w = $gezeigt(static fn () => $m->UIShowToken('Gibt es nicht'));
pruefe(!str_contains((string)json_encode($w), 'token-') && ($w['SecretValue.visible'] ?? null) === false, 'unbekannter Zugang: kein Token: ' . json_encode($w));
HomeAgentHarness::$lanIp = '';
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
pruefe(str_contains((string)($element('Endpoint')['caption'] ?? ''), 'http://<address>:3777/hook/homeagent/' . $iid), 'ohne bekannte IP bleibt der Platzhalter: ' . ($element('Endpoint')['caption'] ?? '-'));
HomeAgentHarness::$lanIp = '192.168.178.86';
HomeAgentHarness::$connect = '';

/* --- Pausenmerker unter Sperre (Code-Review 12.10.2026, Befund 3) -------------------------------- */

// Alle anderen Buffer, die gleichzeitige Anfragen ändern, liegen unter einer Semaphore; der Merker der pausierten
// Mediaplayer nicht. Zwei gleichzeitige Pausen konnten so einen Merker verlieren. Im Kernel-Stub ist eine belegte
// Semaphore sofort „nicht frei“: Dann darf storePaused nichts schreiben.
$merken = static function (array $variablen, int $um) use ($m): void {
    try {
        (new ReflectionMethod($m, 'storePaused'))->invoke($m, $variablen, $um);
    } catch (Throwable) {
    }
};
$pausiert = static fn (): string => (string)(new ReflectionMethod($m, 'GetBuffer'))->invoke($m, 'Paused');
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'Paused', '');
IPS_SemaphoreEnter('HAGT_Paused_' . $iid, 0);
$merken([12345], 1_000_000);
pruefe($pausiert() === '', 'belegte Sperre: der Pausenmerker wird nicht ohne Sperre geschrieben: ' . $pausiert());
IPS_SemaphoreLeave('HAGT_Paused_' . $iid);
$merken([12345], 1_000_000);
pruefe(json_decode($pausiert(), true) === ['12345' => 1_000_000], 'freie Sperre: der Merker steht im Buffer: ' . $pausiert());
pruefe(IPS_SemaphoreEnter('HAGT_Paused_' . $iid, 0), 'die Sperre ist danach wieder frei');
IPS_SemaphoreLeave('HAGT_Paused_' . $iid);
(new ReflectionMethod($m, 'SetBuffer'))->invoke($m, 'Paused', '');

/* --- Token beim Übernehmen per Skript (Blindtest 12.10.2026) ------------------------------------ */

// Echt (Testbox 9.1 Rust, 12.10.2026, per Skript und direkt per JSON-RPC): Ruft ApplyChanges sich selbst über
// IPS_ApplyChanges auf, lehnt der Kernel das ab („Instanz #… ist durch eine selbst gestartete Operation belegt
// (re-entranter Aufruf abgelehnt)“), das äußere IPS_ApplyChanges liefert false, die Instanz bleibt auf 104.
// Angenommen: Ein einmaliger Timer läuft im Kernel erst nach dem laufenden ApplyChanges; die Probe stellt ihn
// deshalb zurück und führt ihn danach aus.
class HomeAgentRustProbe extends HomeAgent
{
    public static int $tiefe = 0;
    public static int $abgelehnt = 0;
    public static array $timer = [];

    protected function RegisterHook(string $HookPath): bool
    {
        return true; // der Stub hat hier nur einen leeren Rumpf
    }

    public function ApplyChanges(): void
    {
        if (self::$tiefe > 0) {
            self::$abgelehnt++;
            return;
        }
        self::$tiefe++;
        try {
            parent::ApplyChanges();
        } finally {
            self::$tiefe--;
        }
    }

    protected function RegisterOnceTimer(string $Ident, string $ScriptText): bool
    {
        self::$timer[$Ident] = [$ScriptText, $this->InstanceID];
        return true;
    }
}
$probeModul = ['ModuleID' => HomeAgentHarness::MODULE_ID, 'ModuleName' => 'HomeAgent', 'ModuleType' => 3, 'Class' => HomeAgentRustProbe::class];
$probe = IPS\ObjectManager::registerObject(1);
IPS\InstanceManager::createInstance($probe, $probeModul);
// Jede Auswahl muss einen Wert aus ihren Einträgen tragen, sonst lehnt die Konsole das Übernehmen ab („Aktueller Wert
// "" ist nicht verfügbar“). Ein neuer Zugang hat bis zum Übernehmen kein Token und ist nicht benutzbar; ohne
// Übernehmen bekommt er nie eins (loerdy im Forum, 13.10.2026).
$auswahlOhneWert = static function (int $instanz): array {
    $formular = json_decode(IPS_GetConfigurationForm($instanz), true);
    $fehler = [];
    foreach (flach(array_merge($formular['elements'], $formular['actions'] ?? [])) as $e) {
        if (($e['type'] ?? '') === 'Select' && !in_array($e['value'] ?? null, array_column($e['options'] ?? [], 'value'), true)) {
            $fehler[] = ($e['name'] ?? '?') . '=' . json_encode($e['value'] ?? null);
        }
    }
    return $fehler;
};
$leer = $auswahlOhneWert($probe);
pruefe($leer === [], 'ohne Zugang trägt jede Auswahl einen ihrer Einträge: ' . implode(', ', $leer));
IPS_SetProperty($probe, 'Accesses', json_encode([['Name' => 'A', 'Token' => '', 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => false]]));
$leer = $auswahlOhneWert($probe);
pruefe($leer === [], 'mit einem neuen Zugang ohne Token trägt jede Auswahl einen ihrer Einträge: ' . implode(', ', $leer));
HomeAgentRustProbe::$abgelehnt = 0;
IPS_ApplyChanges($probe);
pruefe(HomeAgentRustProbe::$abgelehnt === 0, 'ApplyChanges ruft sich nicht selbst auf (Rust lehnt das ab): ' . HomeAgentRustProbe::$abgelehnt . ' abgelehnte Aufrufe');
// Store-Richtlinie 13 (28.10.2026): Ein fehlendes Token füllt ApplyChanges nicht mehr nach, also auch kein Timer
pruefe(HomeAgentRustProbe::$timer === [], 'ohne alte Bilanzfelder plant ApplyChanges kein zweites Übernehmen: ' . json_encode(HomeAgentRustProbe::$timer));
HomeAgentRustProbe::$timer = [];
$probeZugang = json_decode(IPS_GetProperty($probe, 'Accesses'), true);
pruefe(($probeZugang[0]['Token'] ?? null) === '' && IPS_GetInstance($probe)['InstanceStatus'] === 104, 'der Zugang bleibt ohne Token, die Instanz meldet es: ' . IPS_GetInstance($probe)['InstanceStatus']);
IPS_DeleteInstance($probe);

/* --- Adressen für Skripte und KI-Assistenten (Backlog B59, Blindtest 12.10.2026) ------------------- */

// Im Blindtest suchte der Agent die fertige Adresse; UIShowAddress und UIShowToken öffnen nur ein Fenster und
// liefern nichts. HAGT_GetAddresses nennt die Adressen, das Token nur als Platzhalter: Über den MCP-Server von
// Symcon käme es sonst beim Agenten an.
$merkeConnect = [HomeAgentHarness::$connect, HomeAgentHarness::$connectConfigured, HomeAgentHarness::$lanIp];
HomeAgentHarness::$lanIp = '192.168.178.86';
$setze('Accesses', [$zugang('Claude-App', str_repeat('a1', 32), '', false, true), $zugang('Nur Header', str_repeat('b2', 32), '', true, false)]);
$pfad = '/hook/homeagent/' . $iid;
$adressen = static fn (string $name): string => (string)oderNull(static fn () => $m->GetAddresses($name));

HomeAgentHarness::$connect = '';
HomeAgentHarness::$connectConfigured = false;
$a = $adressen('Claude-App');
pruefe(str_starts_with($a, 'Access "Claude-App": may query and switch, token also in the address'), 'erste Zeile nennt Zugang, Rechte und Anmeldung: ' . $a);
pruefe(str_contains($a, "\nHome network: http://192.168.178.86:3777" . $pfad . '/<token>' . "\n"), 'Adresse im Heimnetz mit Platzhalter: ' . $a);
pruefe(str_contains($a, "\nInternet: no address, Symcon Connect is not set up\n"), 'ohne Connect keine Adresse aus dem Internet: ' . $a);
pruefe(str_contains($a, "\nSign-in with OAuth: not possible without an active Symcon Connect\n"), 'ohne Connect kein OAuth: ' . $a);
pruefe(str_ends_with($a, "\n" . 'The token is shown in the form ("Show address", "Show token"); no script function returns it.'), 'Schlusszeile sagt, wo das Token steht: ' . $a);
pruefe(!str_contains($a, 'a1a1a1'), 'das Token steht nie in der Antwort');

HomeAgentHarness::$connectConfigured = true;
$a = $adressen('Claude-App');
pruefe(str_contains($a, "\nInternet: no address right now, Symcon Connect is set up but not connected\n"), 'Connect eingerichtet, aber getrennt: ' . $a);

HomeAgentHarness::$connect = 'https://beispiel.ipmagic.de';
$a = $adressen('Claude-App');
pruefe(str_contains($a, "\nInternet (Symcon Connect): https://beispiel.ipmagic.de" . $pfad . '/<token>' . "\n"), 'Adresse über Connect mit Platzhalter: ' . $a);
pruefe(str_contains($a, "\nSign-in with OAuth: possible with a pairing code for this access (HAGT_CreatePairingCode or the form), then the address without token\n"), 'mit Connect geht OAuth: ' . $a);

$a = $adressen('Nur Header');
pruefe(str_starts_with($a, 'Access "Nur Header": may only query, token in the header'), 'Nur-Lese-Zugang mit Token im Header: ' . $a);
pruefe(str_contains($a, "\nHome network: http://192.168.178.86:3777" . $pfad . "\n") && str_contains($a, "\nInternet (Symcon Connect): https://beispiel.ipmagic.de" . $pfad . "\n"), 'ohne Token in der Adresse kein Platzhalter im Pfad: ' . $a);
pruefe(str_contains($a, "\nSend the token as the header Authorization: Bearer <token>\n"), 'sagt, wie das Token mitgeht: ' . $a);
pruefe(!str_contains($a, 'b2b2b2'), 'auch hier kein Token');

$a = $adressen('');
pruefe(substr_count($a, 'Access "') === 2 && str_contains($a, "\n\nAccess \"Nur Header\"") && substr_count($a, 'no script function returns it') === 1, 'leerer Name: alle Zugänge, durch Leerzeilen getrennt, Schlusszeile einmal: ' . $a);
pruefe($adressen('Gibt es nicht') === 'There is no usable access named "Gibt es nicht"', 'unbekannter Zugang: ' . $adressen('Gibt es nicht'));
pruefe(($m->RunSelfTest() !== '') && !str_contains(json_encode($m->GetConfigurationForm()), 'a1a1a1a1'), 'das Formular zeigt die Tokens weiter nicht');
[HomeAgentHarness::$connect, HomeAgentHarness::$connectConfigured, HomeAgentHarness::$lanIp] = $merkeConnect;

/* --- Gliederung mit Unterbereichen und kleine Punkte (build 84) ---------------------------------- */

HomeAgentHarness::$connect = 'https://example.ipmagic.de';
$fuenf = [$zugang('Claude Code', 'cc-token-0123456789abcdefgh'), $zugang('Claude-App', $token, 'Halle', true), $zugang('A3', 'a3-token-0123456789abcdefgh'), $zugang('A4', 'a4-token-0123456789abcdefgh'), $zugang('A5', 'a5-token-0123456789abcdefgh')];
IPS_SetProperty($iid, 'Accesses', json_encode($fuenf));
IPS_ApplyChanges($iid);
$koppeln();
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
pruefe(($element('Accesses')['rowCount'] ?? 0) === 5, 'fünf Zugänge, fünf Zeilen ohne Scrollbalken: ' . json_encode($element('Accesses')['rowCount'] ?? null));
pruefe(($element('PairingAccess')['value'] ?? '') === 'Claude-App', 'Kopplungscode: vorausgewählt ist der Zugang, an dem schon ein Claude-Connector hängt: ' . json_encode($element('PairingAccess')['value'] ?? null));
IPS_SetProperty($iid, 'Accesses', json_encode(array_merge($fuenf, array_map(static fn (int $n): array => $zugang('B' . $n, 'b' . $n . '-token-0123456789abcdefgh'), range(1, 6)))));
IPS_ApplyChanges($iid);
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
// Burkhard 12.10.2026: ab mehr als fünf Einträgen ein Scrollbalken
pruefe(($element('Accesses')['rowCount'] ?? 0) === 5, 'bei elf Zugängen fünf Zeilen, der Rest mit Scrollbalken: ' . json_encode($element('Accesses')['rowCount'] ?? null));
IPS_SetProperty($iid, 'Accesses', json_encode([$zugang('Claude Code', 'cc-token-0123456789abcdefgh')]));
IPS_ApplyChanges($iid);
try {
    (new ReflectionMethod($m, 'WriteAttributeString'))->invoke($m, 'OAuthGrants', '{}');
} catch (Throwable) {
}
$formular = json_decode($m->GetConfigurationForm(), true);
$alle = flach(array_merge($formular['elements'], $formular['actions'] ?? []));
pruefe(($element('Accesses')['rowCount'] ?? 0) === 3, 'ein Zugang: mindestens drei Zeilen: ' . json_encode($element('Accesses')['rowCount'] ?? null));
pruefe(($element('OAuthClients')['visible'] ?? true) === false, 'ohne gekoppelte Assistenten keine leere Liste');
pruefe(!str_contains((string)json_encode($formular), '/<Token>'), 'der Text unter „Andere Assistenten“ ist kürzer, ohne /<Token>');
HomeAgentHarness::$connect = '';

/* --- Was nicht geklappt hat und Protokoll (Burkhard 12.10.2026) -------------------------------------- */

// Der Anwender soll sehen, wenn ein Assistent etwas nicht erreicht hat, etwa bei einem abweichenden Raum- oder
// Gerätenamen. Dazu ein Protokoll zum Einschalten, standardmäßig aus, zwei Dateien im Wechsel nach 24 Stunden
// oder n Zeilen, beide zusammen herunterzuladen. Tokens und Kopplungscodes stehen nie darin.
$p = neueInstanz();
$pid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($p);
$pToken = str_repeat('c3', 32);
$kueche = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetProperty($pid, 'Devices', json_encode([['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $kueche, 'Invert' => false]]));
IPS_SetProperty($pid, 'Accesses', json_encode([['Name' => 'Claude-App', 'Token' => $pToken, 'DefaultRoom' => '', 'ReadOnly' => false, 'InPath' => true]]));
IPS_ApplyChanges($pid);
pruefe(IPS_GetInstance($pid)['InstanceStatus'] === IS_ACTIVE, 'Ausgangslage: aktiv');
$pHook = new ReflectionMethod(HomeAgent::class, 'ProcessHookData');
$ruf = static function (string $werkzeug, array $argumente, string $auth = '', string $pfad = '', string $absender = '192.0.2.5') use ($pHook, $p, $pid, $pToken): void {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid . $pfad, 'REMOTE_ADDR' => $absender, 'HTTP_AUTHORIZATION' => $auth === '' ? 'Bearer ' . $pToken : $auth];
    if ($pfad !== '') {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $werkzeug, 'arguments' => (object)$argumente]]);
    ob_start();
    try {
        $pHook->invoke($p);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
    }
};
$pFormular = static fn (): array => json_decode($p->GetConfigurationForm(), true);
$pElement = static function (string $name) use ($pFormular): array {
    foreach (flach($pFormular()['elements']) as $e) {
        if (($e['name'] ?? '') === $name) {
            return $e;
        }
    }
    return [];
};
$zeilen = static fn (): array => $pElement('Problems')['values'] ?? [];

pruefe($pElement('PanelTrouble') !== [] && ($pElement('PanelTrouble')['caption'] ?? '') === 'What did not work', 'Bereich „Was nicht geklappt hat“, ohne Einträge ohne Zahl: ' . json_encode($pElement('PanelTrouble')['caption'] ?? null));
pruefe($zeilen() === [], 'anfangs ist die Liste leer');

$ruf('get_state', ['room' => 'Badezimmer']);
$ruf('get_state', ['room' => 'Küche']);
$ruf('set_state', ['name' => 'Stehlampe', 'command' => 'on']);
$z = $zeilen();
pruefe(count($z) === 2, 'zwei Einträge, die erfolgreiche Abfrage fehlt: ' . json_encode($z, JSON_UNESCAPED_UNICODE));
pruefe(($z[0]['Request'] ?? '') === 'set_state name=Stehlampe command=on' && ($z[1]['Request'] ?? '') === 'get_state room=Badezimmer', 'neueste zuerst, Anfrage kompakt: ' . json_encode(array_column($z, 'Request'), JSON_UNESCAPED_UNICODE));
pruefe(($z[1]['Access'] ?? '') === 'Claude-App' && preg_match('/^\d\d\.\d\d\. \d\d:\d\d:\d\d$/', (string)($z[1]['Time'] ?? '')) === 1, 'Zugang und Zeit: ' . json_encode($z[1] ?? null, JSON_UNESCAPED_UNICODE));
pruefe(str_starts_with((string)($z[1]['Result'] ?? ''), 'No released device matches room=Badezimmer.'), 'Ergebnis ist die erste Zeile der Antwort: ' . ($z[1]['Result'] ?? ''));
pruefe(($z[1]['Hint'] ?? '') === 'Room unknown: enter the word as an alias of a room in the room list.', 'Hinweis zum Raum: ' . ($z[1]['Hint'] ?? ''));
pruefe(($z[0]['Hint'] ?? '') === 'Name unknown: enter the word as an alias of the device. A faulty entry is disabled and is not found either.', 'Hinweis zum Namen: ' . ($z[0]['Hint'] ?? ''));
pruefe(($pElement('PanelTrouble')['caption'] ?? '') === 'What did not work (2 in the last 24 hours)', 'die Überschrift zählt die letzten 24 Stunden: ' . ($pElement('PanelTrouble')['caption'] ?? ''));

// Skriptfunktionen haben keinen Assistenten, sie kommen nicht in die Liste
$p->SwitchDevices('Badezimmer', '', '', true);
pruefe(count($zeilen()) === 2, 'Skriptfunktionen stehen nicht in der Liste: ' . count($zeilen()));

// Abgewiesene Anmeldungen desselben Absenders werden zusammengefasst
for ($i = 0; $i < 3; $i++) {
    $ruf('get_state', [], 'Bearer falsch-' . $i, '', '192.0.2.7');
}
$z = $zeilen();
pruefe(count($z) === 3 && ($z[0]['Request'] ?? '') === 'Sign-in from 192.0.2.7' && ($z[0]['Result'] ?? '') === 'Token missing or wrong (3×)' && ($z[0]['Access'] ?? '') === '–', 'drei Fehlversuche, ein Eintrag: ' . json_encode($z[0] ?? null, JSON_UNESCAPED_UNICODE));
pruefe(($z[0]['Hint'] ?? '') === 'Sign-in rejected: check the token or the address in the client.', 'Hinweis zur Anmeldung');

// Höchstens 50 Einträge
for ($i = 0; $i < 55; $i++) {
    $ruf('get_state', ['name' => 'Gibtsnicht' . $i]);
}
pruefe(count($zeilen()) === 50 && ($zeilen()[0]['Request'] ?? '') === 'get_state name=Gibtsnicht54', 'höchstens 50, die neuesten bleiben: ' . count($zeilen()));
oderNull(static fn () => $p->UIClearProblems());
pruefe($zeilen() === [] && ($pElement('PanelTrouble')['caption'] ?? '') === 'What did not work', 'Liste leeren');

// Protokoll: standardmäßig aus
$logAktuell = IPS_GetLogDir() . DIRECTORY_SEPARATOR . 'homeagent_' . $pid . '.log';
$logAlt = IPS_GetLogDir() . DIRECTORY_SEPARATOR . 'homeagent_' . $pid . '.old.log';
@unlink($logAktuell);
@unlink($logAlt);
// Vor dem Umbau gibt es die Properties nicht; der Stub wirft dann eine Exception.
$eigenschaft = static function (string $name, mixed $wert = null) use ($pid): mixed {
    try {
        if ($wert !== null) {
            IPS_SetProperty($pid, $name, $wert);
            return null;
        }
        return IPS_GetProperty($pid, $name);
    } catch (Throwable) {
        return 'FEHLT';
    }
};
pruefe($eigenschaft('LogEnabled') === false && $eigenschaft('LogLines') === 5000, 'Protokoll aus, 5000 Zeilen je Datei: ' . json_encode([$eigenschaft('LogEnabled'), $eigenschaft('LogLines')]));
$ruf('get_state', ['room' => 'Küche']);
pruefe(!file_exists($logAktuell), 'ohne Schalter keine Datei');

$eigenschaft('LogEnabled', true);
$eigenschaft('LogLines', 10);
IPS_ApplyChanges($pid);
$ruf('get_state', ['room' => 'Küche']);
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3} \| Claude-App \| get_state \| room=Küche \| \d+ ms \| 1 device\(s\) found \(room=Küche\)\. ‖ Küche \| Deckenlicht \| light \| off/u', $inhalt) === 1, 'eine Zeile je Werkzeugaufruf: ' . $inhalt);
$ruf('get_state', ['room' => 'Küche'], '', '/' . $pToken);
$ruf('get_state', [], 'Bearer falsch-x', '', '192.0.2.8');
$p->SwitchDevices('Badezimmer', '', '', true);
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(!str_contains($inhalt, $pToken) && !str_contains($inhalt, 'falsch-x'), 'weder das Token aus der Adresse noch ein falsches Token stehen im Protokoll');
pruefe(str_contains($inhalt, ' | – | sign-in rejected | from 192.0.2.8 | token missing or wrong'), 'abgewiesene Anmeldung mit Absender: ' . $inhalt);
pruefe(str_contains($inhalt, ' | script | SwitchDevices | room=Badezimmer on=true | '), 'Skriptfunktionen mit „script“: ' . $inhalt);
// Anfragen ohne Argumente (initialize) ohne leeres Feld (Burkhard 12.10.2026: Kleinigkeit)
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken];
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object)[], 'clientInfo' => ['name' => 'Test', 'version' => '1']]]);
ob_start();
$pHook->invoke($p);
ob_end_clean();
HomeAgentHarness::$body = '';
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(str_contains($inhalt, ' | Claude-App | initialize | Test 1 | HTTP 200') && !str_contains($inhalt, '|  |'), 'ohne Argumente kein leeres Feld, mit Name und Version des Clients: ' . $inhalt);
// Origin ins Protokoll (MCP verlangt eine Prüfung; zuerst sehen, was echte Clients schicken, 12.10.2026)
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken, 'HTTP_ORIGIN' => 'https://beispiel.example'];
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
ob_start();
$pHook->invoke($p);
ob_end_clean();
HomeAgentHarness::$body = '';
$inhalt = (string)@file_get_contents($logAktuell);
// Seit der Messung (12.10.2026) steht nur noch die abgewiesene Origin im Protokoll, nicht jede (Review 14.10.2026: die
// Zeile kam vor der Anmeldung und ließ sich beliebig oft auslösen)
pruefe(str_contains($inhalt, ' | – | origin rejected | https://beispiel.example | HTTP 403') && !str_contains($inhalt, ' | – | origin | '), 'eine fremde Origin steht als abgewiesen im Protokoll, ohne eigene Zeile davor: ' . $inhalt);
// Für die Zählungen des Rundlaufs unten: eine Zeile für die weggefallene Origin-Zeile
$ruf('get_state', ['room' => 'Küche']);

// Rundlauf nach Zeilen: bei 10 Zeilen wird gewechselt
for ($i = 0; $i < 5; $i++) {
    $ruf('get_state', ['room' => 'Küche']);
}
$alt = file_exists($logAlt) ? file($logAlt, FILE_IGNORE_NEW_LINES) : [];
$neu = file_exists($logAktuell) ? file($logAktuell, FILE_IGNORE_NEW_LINES) : [];
pruefe(count($alt) === 10 && count($neu) === 2, 'nach 12 Zeilen: 10 in der alten, 2 in der neuen Datei: ' . count($alt) . ' / ' . count($neu));

// Rundlauf nach Zeit: die aktuelle Datei begann vor mehr als 24 Stunden
(new ReflectionMethod($p, 'SetBuffer'))->invoke($p, 'LogState', json_encode(['started' => time() - 90000, 'lines' => 2]));
$ruf('get_state', ['room' => 'Küche']);
$alt = file_exists($logAlt) ? file($logAlt, FILE_IGNORE_NEW_LINES) : [];
$neu = file_exists($logAktuell) ? file($logAktuell, FILE_IGNORE_NEW_LINES) : [];
pruefe(count($alt) === 2 && count($neu) === 1, 'nach 24 Stunden gewechselt, auch mit wenigen Zeilen: ' . count($alt) . ' / ' . count($neu));

// Herunterladen: beide Dateien, die alte zuerst, als Data-URL (Doku Button, Parameter download)
$daten = (string)oderNull(static fn () => $p->UIDownloadLog());
$praefix = 'data:text/plain;charset=utf-8;base64,';
$text = str_starts_with($daten, $praefix) ? (string)base64_decode(substr($daten, strlen($praefix))) : '';
pruefe($text === implode("\n", $alt) . "\n" . implode("\n", $neu) . "\n", 'Download enthält beide Dateien, die alte zuerst: ' . substr($daten, 0, 60));
$knoepfe = [];
foreach (flach($pFormular()['elements']) as $e) {
    if (($e['type'] ?? '') === 'Button') {
        $knoepfe[$e['caption'] ?? ''] = $e;
    }
}
pruefe(($knoepfe['Download protocol']['download'] ?? '') === 'homeagent.log' && ($knoepfe['Download protocol']['onClick'] ?? '') === 'echo HAGT_UIDownloadLog($id);', 'Knopf zum Herunterladen: ' . json_encode($knoepfe['Download protocol'] ?? null));
pruefe(isset($knoepfe['Show protocol'], $knoepfe['Clear protocol'], $knoepfe['Clear list']) && ($knoepfe['Clear protocol']['confirm'] ?? '') !== '', 'Knöpfe Anzeigen, Leeren (mit Rückfrage), Liste leeren: ' . implode(', ', array_keys($knoepfe)));

// Anzeigen: die letzten Zeilen, neueste zuerst, im Fenster
$p->formUpdates = [];
oderNull(static fn () => $p->UIShowLog());
$werte = [];
$sichtbar = false;
foreach ($p->formUpdates as [$feld, $parameter, $wert]) {
    if ($feld === 'LogView' && $parameter === 'values') {
        $werte = json_decode((string)$wert, true);
    }
    if ($feld === 'LogPopup' && $parameter === 'visible') {
        $sichtbar = $wert === true;
    }
}
pruefe($sichtbar && count($werte) === 3 && ($werte[0]['Line'] ?? '') === end($neu), 'Fenster mit den Zeilen, neueste zuerst: ' . json_encode(array_slice($werte, 0, 1), JSON_UNESCAPED_UNICODE));

// Leeren: beide Dateien weg
oderNull(static fn () => $p->UIClearLog());
pruefe(!file_exists($logAktuell) && !file_exists($logAlt), 'Protokoll leeren löscht beide Dateien');
pruefe(oderNull(static fn () => $p->UIDownloadLog()) === 'The protocol is empty.', 'leeres Protokoll: Hinweis statt Download');

// Große Protokolldateien (Review 14.10.2026): Nach einem Neustart las writeLog die Datei mit file() ganz ein, Anzeige und
// Download beide Dateien ganz. Gemessen: file() braucht rund das Doppelte der Datei, der Download rund das 3,8-Fache beider;
// bei 30000 vollen Zeilen sprengte das die 128 MB am nuc, der Download mit 5000 Zeilen schon die 64 MB der SymBox.
// Angenommen ist der Inhalt: 20 MB gleichartige Zeilen, wie sie LogLines = 100000 erlaubt hätte.
$grosseDatei = static function (string $datei, int $megabyte): void {
    $zeile = date('Y-m-d H:i:s') . '.000 | Claude Code | get_state | room=Küche | ' . str_repeat('x', 900) . "\n";
    $h = fopen($datei, 'wb');
    for ($i = 0, $n = (int)($megabyte * 1048576 / strlen($zeile)); $i < $n; $i++) {
        fwrite($h, $zeile);
    }
    fclose($h);
};
$grosseDatei($logAktuell, 20);
(new ReflectionMethod($p, 'SetBuffer'))->invoke($p, 'LogState', '');
$vorher = memory_get_usage();
memory_reset_peak_usage();
$ruf('get_state', ['room' => 'Küche']);
$spitze = memory_get_peak_usage() - $vorher;
pruefe($spitze < 8 * 1048576, 'nach einem Neustart liest writeLog eine Datei von 20 MB nicht ganz ein: ' . round($spitze / 1048576, 1) . ' MB');
pruefe(file_exists($logAlt) && filesize($logAlt) > 19 * 1048576 && filesize($logAktuell) < 1048576, 'gewechselt wie bisher, die große Datei ist jetzt die alte: ' . round(filesize($logAlt) / 1048576) . ' MB');
$vorher = memory_get_usage();
memory_reset_peak_usage();
$daten = (string)oderNull(static fn () => $p->UIDownloadLog());
$spitze = memory_get_peak_usage() - $vorher;
$text = str_starts_with($daten, $praefix) ? (string)base64_decode(substr($daten, strlen($praefix))) : '';
pruefe($spitze < 30 * 1048576 && strlen($text) <= 3 * 1048576 + filesize($logAktuell) && str_ends_with($text, (string)file_get_contents($logAktuell)) && str_starts_with($text, date('Y')), 'Download: vom alten Teil nur die letzten 3 MB, ganze Zeilen, der neue ganz: ' . round($spitze / 1048576, 1) . ' MB Spitze, ' . round(strlen($text) / 1048576, 1) . ' MB Text');
unset($daten, $text);
$vorher = memory_get_usage();
memory_reset_peak_usage();
oderNull(static fn () => $p->UIShowLog());
$spitze = memory_get_peak_usage() - $vorher;
pruefe($spitze < 20 * 1048576, 'Anzeigen liest nicht beide Dateien ganz: ' . round($spitze / 1048576, 1) . ' MB');
oderNull(static fn () => $p->UIClearLog());

// Zeilen ohne Anmeldung (Review 14.10.2026): Origin, OAuth-Pfade und abgewiesene Anmeldungen schrieb das Modul vor der
// Anmeldung bei jeder Anfrage. Wer die Adresse kennt, verdrängte so die echten Zeilen aus beiden Dateien. Jetzt je Absender
// höchstens zehn Zeilen in zehn Minuten und ein Hinweis, Abrufe der OAuth-Metadaten gar nicht.
$eigenschaft('LogLines', 1000);
IPS_ApplyChanges($pid);
$anfrage = static function (array $server) use ($pHook, $p, $pid): void {
    $_SERVER = $server + ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.9'];
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    ob_start();
    try {
        $pHook->invoke($p);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
    }
};
for ($i = 0; $i < 30; $i++) {
    $anfrage(['HTTP_ORIGIN' => 'https://boese.example']);
    $anfrage(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/hook/homeagent/' . $pid . '/.well-known/oauth-authorization-server', 'REMOTE_ADDR' => '192.0.2.10']);
}
$ruf('get_state', ['room' => 'Küche']);
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(substr_count($inhalt, ' | origin rejected | ') === 10 && substr_count($inhalt, 'further lines from 192.0.2.9 suppressed') === 1, 'dreißig fremde Origins eines Absenders: zehn Zeilen und ein Hinweis: ' . substr_count($inhalt, ' | origin rejected | ') . ' / ' . substr_count($inhalt, 'suppressed'));
pruefe(!str_contains($inhalt, '.well-known'), 'Abrufe der OAuth-Metadaten stehen nicht im Protokoll');
pruefe(str_contains($inhalt, ' | Claude-App | get_state | room=Küche'), 'ein angemeldeter Aufruf danach steht weiter drin');
oderNull(static fn () => $p->UIClearLog());
(new ReflectionMethod($p, 'SetBuffer'))->invoke($p, 'LogQuiet', '');
$eigenschaft('LogLines', 10);
IPS_ApplyChanges($pid);
// Nach 2026-07-28 trägt jede Anfrage den Client; die Zeile nennt ihn mit Name und Version (Burkhard 12.10.2026)
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken,
    'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => 'get_state'];
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_state', 'arguments' => ['room' => 'Küche'],
    '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'Anthropic/ClaudeAI', 'version' => '1.0.0'], 'io.modelcontextprotocol/clientCapabilities' => (object)[]]]]);
ob_start();
try {
    $pHook->invoke($p);
} finally {
    ob_end_clean();
    HomeAgentHarness::$body = '';
}
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(str_contains($inhalt, ' | Claude-App | get_state | Anthropic/ClaudeAI 1.0.0 | room=Küche | '), 'der Werkzeugaufruf nennt den Client: ' . $inhalt);
// Ein Werkzeugaufruf, den schon das Protokoll abweist (unbekanntes Werkzeug, Kopfzeilen passen nicht), stand nirgends.
// Anlass 13.10.2026: Die Karten meldeten „Tool call failed“, im Protokoll war kein Aufruf zu sehen. Die Zeile nennt den
// Client mit Fähigkeiten.
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken,
    'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/call', 'HTTP_MCP_NAME' => 'switch_all'];
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'switch_all', 'arguments' => ['device' => '1', 'command' => 'on'],
    '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'claude-ai', 'version' => '0.1.0'], 'io.modelcontextprotocol/clientCapabilities' => (object)[]]]]);
ob_start();
try {
    $pHook->invoke($p);
} finally {
    ob_end_clean();
    HomeAgentHarness::$body = '';
}
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(preg_match('/ \| Claude-App \| tools\/call \| claude-ai 0\.1\.0 \| HTTP 200 \| -32602 Unknown tool: switch_all/u', $inhalt) === 1, 'abgewiesener Werkzeugaufruf mit Client und Fehler im Protokoll: ' . $inhalt);
$_SERVER['HTTP_MCP_NAME'] = 'get_state';
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'control_device', 'arguments' => (object)[],
    '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 'claude-ai', 'version' => '0.1.0']]]]);
ob_start();
try {
    $pHook->invoke($p);
} finally {
    ob_end_clean();
    HomeAgentHarness::$body = '';
}
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(preg_match('/ \| Claude-App \| tools\/call \| claude-ai 0\.1\.0 \| HTTP 400 \| -32020 Header mismatch/u', $inhalt) === 1, 'Kopfzeile passt nicht: HTTP 400 im Protokoll: ' . $inhalt);
// Gemessen am nuc 13.10.2026 12:59: claude.ai schickt den Aufruf von der Karte ohne Client und ohne Fähigkeiten
// („tools/call | ? | -32602 Unknown tool: control_device“); um 10:29 kam er noch als „claude-ai 0.1.0“. Die App-Werkzeuge
// stehen weiter nur in der Liste für Clients mit Apps, aufrufen lassen sie sich aber immer (die Rechte des Zugangs gelten).
$_SERVER['HTTP_MCP_NAME'] = 'control_device';
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'control_device', 'arguments' => ['device' => '1', 'command' => 'on'],
    '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]]);
ob_start();
try {
    $pHook->invoke($p);
    $ausgabe = (string)ob_get_contents();
} finally {
    ob_end_clean();
    HomeAgentHarness::$body = '';
}
$inhalt = (string)@file_get_contents($logAktuell);
pruefe(!str_contains($ausgabe, 'Unknown tool') && preg_match('/ \| Claude-App \| control_device \| device=1 command=on \| /u', $inhalt) === 1, 'Aufruf von der Karte ohne Client und Fähigkeiten erreicht control_device: ' . substr($ausgabe, 0, 200) . ' / ' . substr($inhalt, -300));
// Werkzeugliste je Zugang (Burkhard 12.10.2026): holt der Assistent die Liste, merkt sich das Modul ihren Fingerabdruck;
// ändert sich danach die Freigabeliste so, dass sich die Werkzeuge ändern, zeigt die Spalte „veraltet“.
$listeHolen = static function () use ($pHook, $p, $pid, $pToken): void {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken];
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
    ob_start();
    try {
        $pHook->invoke($p);
    } finally {
        ob_end_clean();
        HomeAgentHarness::$body = '';
    }
};
$werkzeugStand = static fn (): string => (string)(($pElement('Accesses')['values'][0] ?? [])['Tools'] ?? '');
pruefe($werkzeugStand() === 'not fetched yet', 'noch nicht geholt: ' . $werkzeugStand());
$listeHolen();
pruefe(str_starts_with($werkzeugStand(), 'current, fetched '), 'nach tools/list aktuell: ' . $werkzeugStand());
$geraeteVorher = IPS_GetProperty($pid, 'Devices');
$rollo = variable(VARIABLETYPE_INTEGER, 0);
IPS_SetProperty($pid, 'Devices', json_encode(array_merge(json_decode($geraeteVorher, true), [['Room' => 'Küche', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $rollo, 'Invert' => false]])));
IPS_ApplyChanges($pid);
pruefe(str_starts_with($werkzeugStand(), 'outdated, fetched '), 'ein Rollladen bringt open und close: veraltet: ' . $werkzeugStand());
$listeHolen();
pruefe(str_starts_with($werkzeugStand(), 'current, fetched '), 'erneut geholt: wieder aktuell: ' . $werkzeugStand());
IPS_SetProperty($pid, 'Devices', $geraeteVorher);
IPS_ApplyChanges($pid);
$eigenschaft('LogEnabled', false);
IPS_ApplyChanges($pid);

/* --- Origin-Prüfung (MCP, Schutz vor DNS-Rebinding, 12.10.2026) ------------------------------------- */

// Gemessen am nuc (Protokoll 12.10.2026): Claude Code, Home Assistant und die Claude-App über claude.ai schicken keine
// Origin-Kopfzeile. Schickt ein Browser eine, muss sie auf diese Anlage zeigen (Host der Anfrage oder Connect-Adresse),
// sonst 403, bevor das Token geprüft wird; ein Fehlversuch ist das nicht.
$origin = static function (string $herkunft, string $host = '192.168.178.86:3777') use ($pHook, $p, $pid, $pToken): array {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken, 'HTTP_HOST' => $host];
    if ($herkunft !== '') {
        $_SERVER['HTTP_ORIGIN'] = $herkunft;
    }
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    $p->response = null;
    ob_start();
    $pHook->invoke($p);
    ob_end_clean();
    HomeAgentHarness::$body = '';
    return $p->response ?? ['status' => 0, 'body' => ''];
};
HomeAgentHarness::$connect = 'https://beispiel.ipmagic.de';
pruefe($origin('')['status'] === 200, 'ohne Origin wie bisher');
pruefe($origin('http://192.168.178.86:3777')['status'] === 200, 'Origin auf den Host der Anfrage geht durch');
pruefe($origin('https://beispiel.ipmagic.de')['status'] === 200, 'Origin auf die Connect-Adresse geht durch');
$a = $origin('https://boese.example');
pruefe($a['status'] === 403 && str_contains($a['body'], 'Origin'), 'fremde Origin: 403: ' . $a['status'] . ' ' . $a['body']);
pruefe($origin('http://192.168.178.86:3777.boese.example')['status'] === 403, 'ein Host, der nur so anfängt, zählt nicht');
pruefe($origin('null')['status'] === 403, 'Origin „null“ (Datei, Sandbox) zählt als fremd');
$merke = $p->logs();
$origin('https://boese.example');
pruefe(!str_contains(implode("\n", array_column(array_slice($p->logs(), count($merke)), 'Message')), 'Rejected sign-in'), 'eine fremde Origin ist kein Fehlversuch beim Anmelden');
// DNS-Rebinding (Review 14.10.2026): Die Seite des Angreifers lässt ihren Namen auf die Anlage zeigen, Host und Origin
// sind dann beide dieser Name. Verglichen wird deshalb mit den eigenen Namen der Anlage, nicht mit der Host-Kopfzeile.
pruefe($origin('http://boese.example:3777', 'boese.example:3777')['status'] === 403, 'Rebinding: Origin gleich Host, aber fremder Name: 403');
pruefe($origin('http://nuc:3777', 'nuc:3777')['status'] === 200 && $origin('http://nuc.fritz.box:3777', 'nuc.fritz.box:3777')['status'] === 200 && $origin('http://NUC.local:3777', 'nuc.local:3777')['status'] === 200, 'der Rechnername, auch mit .fritz.box und .local, geht durch');
pruefe($origin('http://nuc.boese.example:3777', 'nuc.boese.example:3777')['status'] === 403, 'der Rechnername vor einer fremden Domain zählt nicht');
pruefe($origin('http://localhost:3777', 'localhost:3777')['status'] === 200 && $origin('http://192.168.178.86:82', '192.168.178.86:82')['status'] === 200 && $origin('http://[::1]:3777', '[::1]:3777')['status'] === 200, 'localhost, ::1 und die eigene IP auch an einem anderen Port');
HomeAgentHarness::$connect = '';

// Formular (Review 14.10.2026): Die Spalte „Werkzeugliste“ baut je Zugang die Werkzeugliste, und jede prüfte die Listen
// erneut (über 30 volle Prüfungen bei vier Zugängen; am nuc 523 bis 542 ms je Öffnen). Jetzt einmal je Formular.
HomeAgentHarness::$problemChecks = 0;
$p->GetConfigurationForm();
pruefe(HomeAgentHarness::$problemChecks === 1, 'das Formular prüft die Listen einmal: ' . HomeAgentHarness::$problemChecks . '-mal');

/* --- Protokoll 2026-07-28 am Hook (Backlog B62) -------------------------------------------------- */

// Das Modul reicht die Kopfzeilen der Anfrage an die Protokollschicht weiter; Symcon legt sie als HTTP_* in $_SERVER.
$discover = fixture('claude_code_2026-10-12_mcp_2026-07-28.json')['anfragen'][0];
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken,
    'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'server/discover'];
HomeAgentHarness::$body = (string)json_encode($discover['koerper'], JSON_UNESCAPED_SLASHES);
$p->response = null;
ob_start();
$pHook->invoke($p);
ob_end_clean();
HomeAgentHarness::$body = '';
$antwort = json_decode((string)($p->response['body'] ?? ''), true);
pruefe(($p->response['status'] ?? 0) === 200 && ($antwort['result']['supportedVersions'][0] ?? null) === '2026-07-28', 'server/discover über den Hook: ' . ($p->response['status'] ?? 0) . ' ' . ($p->response['body'] ?? ''));
pruefe(str_contains((string)($antwort['result']['instructions'] ?? ''), 'smart home'), 'mit der Anleitung des Zugangs: ' . ($antwort['result']['instructions'] ?? ''));
unset($_SERVER['HTTP_MCP_METHOD']);
HomeAgentHarness::$body = (string)json_encode($discover['koerper'], JSON_UNESCAPED_SLASHES);
ob_start();
$pHook->invoke($p);
ob_end_clean();
HomeAgentHarness::$body = '';
pruefe(($p->response['status'] ?? 0) === 400 && str_contains((string)($p->response['body'] ?? ''), '-32020'), 'ohne Mcp-Method abgewiesen, die Kopfzeilen kommen also an: ' . ($p->response['body'] ?? ''));

/* --- show_chart nur für Clients mit MCP Apps (Backlog B63) ----------------------------------------- */

// Die Claude-App meldet „io.modelcontextprotocol/ui“ an (Protokoll am nuc 12.10.2026). Nur ihr bietet das Modul
// show_chart an, und nur, wenn ein freigegebenes Gerät einen Verlauf haben kann.
$kuecheTemp = variable(VARIABLETYPE_FLOAT, 21.5);
IPS_SetProperty($pid, 'Devices', json_encode([
    ['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $kueche, 'Invert' => false],
    ['Room' => 'Küche', 'Name' => 'Temperatur', 'Aliases' => '', 'Type' => 'temperature', 'StateVariableID' => $kuecheTemp, 'Invert' => false],
]));
IPS_ApplyChanges($pid);
$zugangP = ['Name' => 'Claude-App', 'Token' => $pToken, 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => true];
$werkzeugNamen = static fn (bool $apps): array => array_column(oderNull(static fn () => \Closure::bind(fn () => $this->tools($zugangP, $apps), $p, HomeAgent::class)()) ?? [], null, 'name');
$mit = $werkzeugNamen(true);
// Die Adresse der Seite trägt einen Teil ihres SHA-256: claude.ai nahm am 13.10.2026 eine Seite aus dem Zwischenspeicher,
// die über eine halbe Stunde alt war (kein resources/read trotz ttlMs 300000). Eine geänderte Seite hat so eine neue Adresse.
$chartUri = 'ui://homeagent/chart/' . substr(hash_file('sha256', dirname(__DIR__) . '/HomeAgent/chart.html'), 0, 8);
$kartenUri = 'ui://homeagent/devices/' . substr(hash_file('sha256', dirname(__DIR__) . '/HomeAgent/devices.html'), 0, 8);
pruefe(isset($mit['show_chart']) && ($mit['show_chart']['_meta']['ui']['resourceUri'] ?? null) === $chartUri, 'mit Apps: show_chart mit Verweis auf die Seite des Diagramms samt Prüfsumme: ' . json_encode($mit['show_chart']['_meta'] ?? array_keys($mit)));
pruefe(($mit['show_chart']['annotations']['readOnlyHint'] ?? null) === true && !isset($mit['show_chart']['inputSchema']['properties']['active_only']), 'liest nur, ohne active_only: ' . json_encode($mit['show_chart']['inputSchema']['properties'] ?? null));
pruefe(!in_array('now', $mit['show_chart']['inputSchema']['properties']['period']['enum'] ?? ['now'], true), 'period ohne now');
// Kosten in Euro (B72, 13.10.2026): das Feld costs gibt es nur mit Strompreis in der Energiebilanz
pruefe(!isset($mit['show_chart']['inputSchema']['properties']['costs']), 'ohne Strompreis kein costs in show_chart');
pruefe(!isset($mit['show_chart']['inputSchema']['properties']['part']), 'ohne Bilanz kein part in show_chart');
$formular = (string)file_get_contents(dirname(__DIR__) . '/HomeAgent/form.json');
pruefe(str_contains($formular, '"name": "PriceVariableID"') && str_contains($formular, '"name": "FeedInTariff"') && str_contains($formular, 'PriceVariableID (electricity price'), 'Formular und Hinweistext nennen Strompreis und Einspeisevergütung');
// Summenkurve (B73, 13.10.2026)
pruefe(($mit['show_chart']['inputSchema']['properties']['cumulative']['type'] ?? '') === 'boolean' && str_contains($mit['show_chart']['description'] ?? '', 'cumulative=true'), 'show_chart bietet cumulative an');
// Heatmap (B71, 13.10.2026)
pruefe(($mit['show_chart']['inputSchema']['properties']['heatmap']['type'] ?? '') === 'boolean' && str_contains($mit['show_chart']['description'] ?? '', 'heatmap=true'), 'show_chart bietet heatmap an: ' . json_encode($mit['show_chart']['inputSchema']['properties']['heatmap'] ?? null));
// Punktwolke (B70, 13.10.2026)
pruefe(isset($mit['show_chart']['inputSchema']['properties']['versus']) && str_contains($mit['show_chart']['description'] ?? '', 'versus gives a scatter chart'), 'show_chart bietet versus für die Punktwolke an: ' . json_encode($mit['show_chart']['inputSchema']['properties']['versus'] ?? null));
// Vergleich zweier Zeiträume (B69, 13.10.2026)
pruefe(($mit['show_chart']['inputSchema']['properties']['compare']['enum'] ?? null) === ['previous', 'year_before'], 'show_chart bietet compare an: ' . json_encode($mit['show_chart']['inputSchema']['properties']['compare'] ?? null));
pruefe(str_contains($mit['show_chart']['inputSchema']['properties']['room']['description'] ?? '', 'several rooms separated by commas'), 'room nimmt mehrere Räume für einen Vergleich: ' . ($mit['show_chart']['inputSchema']['properties']['room']['description'] ?? ''));
pruefe(!isset($werkzeugNamen(false)['show_chart']), 'ohne Apps kein show_chart');
// Claude-App 12.10.2026: „Zeig mir den Hausverbrauch von gestern als Diagramm“ ergab get_state und eine selbst gezeichnete
// SVG-Datei statt show_chart. Mit Apps verweist get_state deshalb für Diagramme auf show_chart, ohne Apps nicht.
pruefe(str_contains($mit['get_state']['description'] ?? '', 'use show_chart') && !str_contains($werkzeugNamen(false)['get_state']['description'] ?? 'show_chart', 'show_chart'), 'get_state verweist für Diagramme auf show_chart: ' . ($mit['get_state']['description'] ?? ''));
// Claude-App 14.10.2026: „Zeig mir den Hausverbrauch vom letzten Monat als Heatmap“ ergab 32 Aufrufe von get_state, je Tag
// einer, und eine selbst gezeichnete Heatmap aus Tageswerten. Der Verweis nennt deshalb die Diagrammarten beim Namen.
pruefe(str_contains($mit['get_state']['description'] ?? '', 'heatmap, cumulative curve or scatter plot, use show_chart instead'), 'get_state nennt Heatmap, Summenkurve und Punktwolke beim Verweis auf show_chart');
pruefe(str_contains($mit['get_state']['description'] ?? '', 'one call instead of one per day'), 'get_state sagt, dass show_chart einen Aufruf statt einen je Tag braucht');
$nurLicht = json_encode([['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $kueche, 'Invert' => false]]);
IPS_SetProperty($pid, 'Devices', $nurLicht);
IPS_ApplyChanges($pid);
// Seit den Bändern (B69) hat auch ein Licht eine Zeitleiste fürs Diagramm
pruefe(str_contains($werkzeugNamen(true)['show_chart']['description'] ?? '', 'Devices with on/off, open/closed or a selection appear as bands showing when each state lasted.'), 'nur ein Licht: show_chart mit Bändern: ' . json_encode(array_keys($werkzeugNamen(true))));
IPS_SetProperty($pid, 'Devices', json_encode([['Room' => 'Küche', 'Name' => 'Rollladen', 'Aliases' => '', 'Type' => 'blind', 'LevelVariableID' => $kuecheTemp, 'Invert' => false]]));
IPS_ApplyChanges($pid);
// Seit der Zeitleiste fahrender Geräte (10.11.2026) hat auch ein Rollladen ein Band, aus seiner Position
pruefe(isset($werkzeugNamen(true)['show_chart']) && str_contains($werkzeugNamen(true)['get_state']['inputSchema']['properties']['period']['description'] ?? '', 'when and how long each state lasted'), 'nur ein Rollladen: show_chart und Zeitleiste in period');
IPS_SetProperty($pid, 'Devices', json_encode([['Room' => 'Küche', 'Name' => 'Leiste', 'Aliases' => '', 'Type' => 'light', 'LevelVariableID' => $kuecheTemp, 'Invert' => false]]));
IPS_ApplyChanges($pid);
pruefe(!isset($werkzeugNamen(true)['show_chart']), 'ohne Gerät mit Verlauf oder Zustand kein show_chart, auch mit Apps: ' . json_encode(array_keys($werkzeugNamen(true))));
// Nur ein Gerät mit Zähler: show_chart mit type=energy für den Verbrauch je Gerät (Burkhard 12.10.2026)
$lichtZaehler = variable(VARIABLETYPE_FLOAT, 1234.5);
IPS_SetProperty($pid, 'Devices', json_encode([['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $kueche, 'EnergyVariableID' => $lichtZaehler, 'Invert' => false]]));
IPS_ApplyChanges($pid);
$nurZaehler = $werkzeugNamen(true);
pruefe(($nurZaehler['show_chart']['inputSchema']['properties']['type']['enum'] ?? null) === ['energy'] && str_contains($nurZaehler['show_chart']['description'] ?? '', 'type=energy'), 'mit Zähler: show_chart mit type=energy: ' . json_encode($nurZaehler['show_chart'] ?? null, JSON_UNESCAPED_UNICODE));
IPS_SetProperty($pid, 'Devices', $nurLicht);
IPS_ApplyChanges($pid);
$seite = oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/chart'), $p, HomeAgent::class)());
pruefe(is_string($seite) && str_starts_with(ltrim($seite), '<!DOCTYPE html>') && str_contains($seite, 'ui/initialize') && str_contains($seite, 'ui/notifications/tool-result'), 'die Seite des Diagramms meldet sich beim Client an und nimmt das Ergebnis entgegen');
pruefe(is_string($seite) && str_contains($seite, 'labels.band') && str_contains($seite, 'type="checkbox"') === false && str_contains($seite, '"checkbox"'), 'die Seite hat einen Schalter für das Band mit der Beschriftung vom Modul');
pruefe(oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/anderes'), $p, HomeAgent::class)()) === null, 'andere Ressourcen gibt es nicht');
pruefe(oderNull(static fn () => \Closure::bind(fn () => $this->readResource($chartUri), $p, HomeAgent::class)()) === $seite, 'die Adresse mit Prüfsumme liefert die Seite');
pruefe(oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/chart/0123abcd'), $p, HomeAgent::class)()) === $seite, 'eine ältere Prüfsumme aus einer zwischengespeicherten Werkzeugliste liefert die heutige Seite');
pruefe(oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/chart/x'), $p, HomeAgent::class)()) === null, 'eine Adresse ohne gültige Prüfsumme gibt es nicht');

/* --- Gerätekarten (MCP App, Burkhard 12.10.2026) ------------------------------------------------- */

// Nur das Licht ist freigegeben. show_devices für jeden Zugang mit Apps, control_device nur zum Schalten und nur für die
// Seite (_meta.ui.visibility ["app"]: der Host zeigt es dem Modell nicht).
$zugangS = ['Name' => 'Claude-App schalten', 'Token' => $pToken, 'DefaultRoom' => '', 'ReadOnly' => false, 'InPath' => true];
$schalten = array_column(oderNull(static fn () => \Closure::bind(fn () => $this->tools($zugangS, true), $p, HomeAgent::class)()) ?? [], null, 'name');
pruefe(isset($schalten['show_devices']) && ($schalten['show_devices']['_meta']['ui']['resourceUri'] ?? null) === $kartenUri, 'show_devices mit der Seite der Karten samt Prüfsumme: ' . json_encode($schalten['show_devices']['_meta'] ?? array_keys($schalten)));
pruefe(isset($schalten['show_devices']['inputSchema']['properties']['room'], $schalten['show_devices']['inputSchema']['properties']['active_only']) && !isset($schalten['show_devices']['inputSchema']['properties']['period']), 'show_devices filtert wie get_state, ohne Zeitraum: ' . json_encode(array_keys($schalten['show_devices']['inputSchema']['properties'] ?? [])));
pruefe(($schalten['control_device']['_meta']['ui']['visibility'] ?? null) === ['app'] && ($schalten['control_device']['_meta']['ui']['resourceUri'] ?? null) === $kartenUri, 'control_device nur für die Seite: ' . json_encode($schalten['control_device']['_meta'] ?? null));
pruefe(($schalten['control_device']['inputSchema']['required'] ?? null) === ['device'] && in_array('on', $schalten['control_device']['inputSchema']['properties']['command']['enum'] ?? [], true), 'control_device braucht den Schlüssel der Karte: ' . json_encode($schalten['control_device']['inputSchema'] ?? null));
pruefe(($schalten['control_device']['inputSchema']['properties']['mode']['type'] ?? null) === 'string' && ($schalten['control_device']['inputSchema']['properties']['fan_speed']['type'] ?? null) === 'string', 'control_device nimmt mode und fan_speed als Name: ' . json_encode(array_keys($schalten['control_device']['inputSchema']['properties'] ?? [])));
$lesen = $werkzeugNamen(true);
// Jedes Feld, das die Karte schickt und controlDevice annimmt, steht im Schema (Review 14.10.2026: volume fehlte bei
// additionalProperties false; ein Host, der Aufrufe der App gegen das Schema prüft, hätte die Lautstärke abgewiesen).
$felder = array_keys($schalten['control_device']['inputSchema']['properties'] ?? []);
sort($felder);
// Seit 16.10.2026 mit color_temperature und color; maßgeblich ist DeviceIndex::CARD_FIELDS
$kartenFelder = defined(DeviceIndex::class . '::CARD_FIELDS') ? array_merge(DeviceIndex::CARD_FIELDS, ['device']) : [];
sort($kartenFelder);
pruefe($felder === $kartenFelder && in_array('color', $felder, true) &&($schalten['control_device']['inputSchema']['properties']['volume']['type'] ?? null) === 'number', 'control_device nennt alle Felder der Karte, auch volume: ' . json_encode($felder));
pruefe(isset($lesen['show_devices']) && !isset($lesen['control_device']), 'Nur-Lese-Zugang: Karten ja, Bedienen nein: ' . json_encode(array_keys($lesen)));
pruefe(!isset($werkzeugNamen(false)['show_devices']), 'ohne Apps keine Karten');
// Claude-App 12.10.2026: „Zeig mir die Lichter im Wohnzimmer“ ergab eine Tabelle über get_state statt der Karten. Mit Apps
// verweist get_state deshalb fürs Zeigen auf show_devices, und show_devices nennt „show me“ ausdrücklich.
pruefe(str_contains($schalten['get_state']['description'] ?? '', 'use show_devices') && !str_contains($werkzeugNamen(false)['get_state']['description'] ?? 'show_devices', 'show_devices'), 'mit Apps verweist get_state fürs Zeigen auf die Karten, ohne Apps nicht: ' . ($schalten['get_state']['description'] ?? ''));
pruefe(str_contains($schalten['show_devices']['description'] ?? '', '"show me'), 'show_devices nennt „show me“: ' . ($schalten['show_devices']['description'] ?? ''));
$karten = oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/devices'), $p, HomeAgent::class)());
pruefe(is_string($karten) && oderNull(static fn () => \Closure::bind(fn () => $this->readResource($kartenUri), $p, HomeAgent::class)()) === $karten, 'die Karten auch unter der Adresse mit Prüfsumme');
pruefe(is_string($karten) && str_contains($karten, 'ui/initialize') && str_contains($karten, '"control_device"') && str_contains($karten, 'ui/update-model-context'), 'die Seite der Karten bedient über control_device und sagt dem Modell, was geschah');
// Auswahl für Modus und Lüfterstufe auf den Karten (13.10.2026)
pruefe(is_string($karten) && str_contains($karten, 'c.options') && str_contains($karten, 'node("select"'), 'die Seite zeichnet eine Auswahl je Eintrag in controls.options');
pruefe(is_string($karten) && str_contains($karten, 'structuredContent.problem'), 'die Karte zeigt die Antwort nur bei einem Problem');
// Eine Antwort ersetzt nur ihre eigene Karte, die Sperre hängt am Schlüssel, eine bediente Karte wartet (Review
// 14.10.2026; das Verhalten selbst prüft ein Chrome-Prüfstand außerhalb der CI, siehe ENTWICKLUNG.md „Nachführen“)
pruefe(is_string($karten) && str_contains($karten, 'el.replaceWith(cardElement(') && str_contains($karten, 'busy[card.key]') && str_contains($karten, 'function inUse(') && preg_match('/function replace\(fresh\) \{(?:(?!\n  \}).)*\n    draw\(\);\n  \}/s', $karten) !== 1, 'eine Antwort zeichnet nur ihre Karte neu, gesperrt bleibt sie bis zur Antwort');
// Die Seiten der Apps laden nichts nach (CSP der Apps): kein Skript oder Stylesheet von außen, kein @import, keine Bilder
// über http(s), kein fetch oder XMLHttpRequest. Das ist die eigentliche Regel. Die Größe ist nur eine Bremse gegen eine
// versehentlich eingebettete Bibliothek (Burkhard 13.10.2026, Weg 1): Die Grenze wuchs vorher mit jeder Diagrammart
// (20, 30, 40, 50 KB) und hatte damit ihren Zweck verloren. Die Seiten gehen an die App, nicht ans Sprachmodell.
$nachladen = '/<script[^>]+src=|<link[^>]+href=["\']https?:|@import|url\(\s*["\']?https?:|\bfetch\s*\(|XMLHttpRequest/i';
foreach (['Karten' => $karten, 'Diagramme' => $seite] as $was => $html) {
    pruefe(is_string($html) && !preg_match($nachladen, $html), 'die Seite der ' . $was . ' lädt nichts nach');
    pruefe(strlen((string)$html) < 100000, 'die Seite der ' . $was . ' bettet keine Bibliothek ein (unter 100 KB): ' . strlen((string)$html) . ' Bytes');
}
// Screenshot der Claude-App 13.10.2026: Achse bis -0,5 bei fast keiner Einspeisung, ein grüner Punkt für
// „Einspeisung 0 kWh“, und rechts blieb ein Drittel frei
pruefe(is_string($seite) && str_contains($seite, 'if (-low < high * 0.03) { low = 0; }'), 'kaum Einspeisung: kein Bereich unter der Nulllinie');
pruefe(is_string($seite) && str_contains($seite, 'if (share >= 0.01) {'), 'Bögen unter 1 % fallen weg');
// Burkhard 14.10.2026 auf dem iPhone: „der verlauf der linien und des bandes könnte etwas weicher sein“. Monotone Kurve
// (Steffen), die zwischen zwei Punkten nie über sie hinausschießt: Minimum und Maximum bleiben echte Werte
// Hardcopy iPhone 14.10.2026: Die Zeichnung (640 breit) wird auf rund 380 px verkleinert, die Achsen standen bei 6 bis 7 px.
// Die Schrift in der Zeichnung wächst deshalb mit der Verkleinerung (--k, höchstens 1,6), Ringe behalten ihre Größen
pruefe(is_string($seite) && str_contains($seite, 'svg text { fill: var(--muted); font-size: calc(11px * var(--k, 1)); }'), 'die Schrift der Achsen wächst mit der Verkleinerung der Zeichnung');
pruefe(is_string($seite) && str_contains($seite, 'function axisScale(') && str_contains($seite, 'Math.min(1.6, Math.max(1, 640 / width))') && str_contains($seite, 'window.addEventListener("resize", axisScale)') && str_contains($seite, "lastData = data;\n    axisScale();"), 'der Faktor folgt der Breite, auch nach dem Drehen');
// pitti 14.10.2026: Die Ersatzwerte folgen den Theme-Farben der Kachel-Visu (Inhalt #000000/#ffffff, Karte #ffffff/#333438).
foreach (['chart.html', 'devices.html'] as $datei) {
    $quelle = (string)file_get_contents(dirname(__DIR__) . '/HomeAgent/' . $datei);
    pruefe(str_contains($quelle, '--fg: var(--color-text-primary, #000000);') && substr_count($quelle, '--fg: var(--color-text-primary, #ffffff);') === 2, "$datei: Textfarbe wie das Theme der Kachel-Visu");
    pruefe(substr_count($quelle, '--bg: var(--color-background-primary, #333438);') === 2 && !str_contains($quelle, '#1e1e1e'), "$datei: dunkler Hintergrund wie die Karte im Theme der Kachel-Visu");
}
pruefe(is_string($seite) && str_contains($seite, 'function smoothPath(') && str_contains($seite, 'Math.min(Math.abs(s0), Math.abs(s1), 0.5 * Math.abs(p1))'), 'die Seite hat eine monotone Kurve');
pruefe(is_string($seite) && substr_count($seite, 'el("path", { d: smoothPath(') >= 2 && str_contains($seite, 'smoothPath(top, true) + " L" + smoothPath(bottom, false)'), 'Mittel, Vergleich und Band im Verlauf werden als Kurve gezeichnet');
pruefe(is_string($seite) && str_contains($seite, '.ring svg { max-height: 270px; }') && !str_contains($seite, 'max-width: 320px'), 'die Ringkarten füllen die Breite');

/* --- Zähler mit „gemessen von“ (B82) ------------------------------------------------------------- */

// Tageswerte vom nuc (Fixture nuc_2026-10-17_zaehler.json, September 2026): Schalterleiste 16,73 kWh, Waschmaschine
// 7,34 kWh und Kühltruhe 10,63 kWh. Hängen beide Geräte an der Leiste, liegt darunter mehr als der Zähler misst.
$z = neueInstanz();
$zid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($z);
$leisteE = variable(VARIABLETYPE_FLOAT, 842.86);
IPS_SetName($leisteE, 'Gesamt Energie');
$waschE = variable(VARIABLETYPE_FLOAT, 188.6);
$truheE = variable(VARIABLETYPE_FLOAT, 33.2);
$truheS = variable(VARIABLETYPE_BOOLEAN, true);
$waschS = variable(VARIABLETYPE_BOOLEAN, true);
$gestern = (int)strtotime('yesterday');
foreach ([[$leisteE, 16.73], [$waschE, 7.34], [$truheE, 10.63]] as [$var, $kwh]) {
    AC_SetLoggingStatus($archiv, $var, true);
    AC_SetAggregationType($archiv, $var, 1);
    AC_StubsAddAggregatedValues($archiv, $var, 1, [['TimeStamp' => $gestern, 'Duration' => 86400, 'Avg' => $kwh, 'Min' => 0, 'Max' => 0, 'MinTime' => 0, 'MaxTime' => 0]]);
}
$zugangZ = ['Name' => 'Test', 'Token' => str_repeat('c', 32), 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => false];
IPS_SetProperty($zid, 'Accesses', json_encode([$zugangZ]));
$leisteZeile = ['Room' => 'Wohnzimmer', 'Name' => 'Schalterleiste', 'Aliases' => '', 'Type' => 'meter', 'EnergyVariableID' => $leisteE, 'MeteredBy' => 0];
$waschZeile = ['Room' => 'Keller', 'Name' => 'Waschmaschine', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => $waschS, 'EnergyVariableID' => $waschE, 'MeteredBy' => $leisteE];
$truheZeile = ['Room' => 'Keller', 'Name' => 'Kühltruhe', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => $truheS, 'EnergyVariableID' => $truheE, 'MeteredBy' => $leisteE];
IPS_SetProperty($zid, 'Devices', json_encode([$leisteZeile, $waschZeile, $truheZeile]));
IPS_ApplyChanges($zid);
pruefe(IPS_GetInstance($zid)['InstanceStatus'] === IS_ACTIVE, 'Zähler mit Geräten darunter: aktiv');
$testZ = $z->RunSelfTest();
pruefe(str_contains($testZ, 'Note: meter Schalterleiste (Wohnzimmer): 18 kWh are measured below it in the last 30 days, more than its own 16.7 kWh; check "Measured by"'), 'Selbsttest: darunter mehr als der Zähler (B82): ' . $testZ);
$zeilenZ = explode("\n", $z->QueryState('', 'meter', '', false));
pruefe(($zeilenZ[1] ?? '') === 'Wohnzimmer | Schalterleiste | meter | 842.86', 'QueryState mit type=meter: ' . implode(' ‖ ', $zeilenZ));
$werkzeugeZ = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $z, HomeAgent::class)()), true), null, 'name');
pruefe(str_contains($werkzeugeZ['get_state']['inputSchema']['properties']['period']['description'] ?? '', 'A meter (type meter) never counts in a device total; its line names what is measured below it and the rest that is not metered.'), 'period erklärt die Zähler: ' . ($werkzeugeZ['get_state']['inputSchema']['properties']['period']['description'] ?? ''));

// Dialog: Auswahl „gemessen von“ mit den Zählern der Liste, Wert der Zeile
$dialogZ = array_column(json_decode((string)oderNull(static fn () => $z->UIDeviceForm('switch', '', $leisteE)), true) ?? [], null, 'name');
$auswahl = $dialogZ['MeteredBy'] ?? [];
pruefe(($auswahl['type'] ?? '') === 'Select' && ($auswahl['visible'] ?? false) === true && ($auswahl['caption'] ?? '') === 'Measured by (meter above it)' && ($auswahl['options'] ?? []) === [['caption' => '-', 'value' => 0], ['caption' => 'Schalterleiste (Wohnzimmer)', 'value' => $leisteE]] && ($auswahl['value'] ?? null) === $leisteE, 'Dialog: Auswahl mit „-“ und dem Zähler: ' . json_encode($auswahl, JSON_UNESCAPED_UNICODE));
$fremdZ = array_column(json_decode((string)oderNull(static fn () => $z->UIDeviceForm('switch', '', 99999)), true) ?? [], null, 'name')['MeteredBy'] ?? [];
pruefe(array_last($fremdZ['options'] ?? [0]) === ['caption' => '#99999 (no meter in the list)', 'value' => 99999] && ($fremdZ['value'] ?? null) === 99999, 'Dialog: ein Wert ohne Zähler bekommt einen eigenen Eintrag: ' . json_encode($fremdZ['options'] ?? null, JSON_UNESCAPED_UNICODE));
pruefe((array_column(json_decode((string)oderNull(static fn () => $z->UIDeviceForm('door')), true) ?? [], null, 'name')['MeteredBy']['visible'] ?? null) === false, 'Dialog: bei der Tür ohne Zähler unsichtbar');
// Klimagerät und Receiver nehmen Strom auf (B85): Leistung, Zähler und „gemessen von“ im Dialog
foreach (['thermostat', 'media'] as $typB85) {
    $dialogB85 = array_column(json_decode((string)oderNull(static fn () => $z->UIDeviceForm($typB85)), true) ?? [], null, 'name');
    pruefe(($dialogB85['PowerVariableID']['visible'] ?? null) === true && ($dialogB85['EnergyVariableID']['visible'] ?? null) === true && ($dialogB85['MeteredBy']['visible'] ?? null) === true, 'Dialog ' . $typB85 . ': Leistung, Zähler und „gemessen von“ sichtbar');
}

// Verweis ins Leere und Kreis sperren die Zeile
IPS_SetProperty($zid, 'Devices', json_encode([$leisteZeile, ['MeteredBy' => $truheE] + $waschZeile, ['MeteredBy' => 99999] + $truheZeile]));
IPS_ApplyChanges($zid);
$testZ = $z->RunSelfTest();
pruefe(str_contains($testZ, 'Device "Kühltruhe" (Keller): "Measured by" names no meter of the list'), 'Selbsttest: Verweis ins Leere: ' . $testZ);
pruefe(str_contains($testZ, 'Device "Waschmaschine" (Keller): "Measured by" names no meter of the list') && !str_contains($testZ, 'Device "Schalterleiste"'), 'auch die Truhe als Oberzähler ist kein Zähler, die Leiste ist fehlerfrei: ' . $testZ);
$kreis = ['Room' => '', 'Name' => 'Haushalt', 'Aliases' => '', 'Type' => 'meter', 'EnergyVariableID' => $truheE, 'MeteredBy' => $leisteE];
IPS_SetProperty($zid, 'Devices', json_encode([['MeteredBy' => $truheE] + $leisteZeile, $kreis]));
IPS_ApplyChanges($zid);
$testZ = $z->RunSelfTest();
pruefe(str_contains($testZ, 'Device "Schalterleiste" (Wohnzimmer): the meters in "Measured by" measure each other in a circle') && str_contains($testZ, 'Device "Haushalt": the meters in "Measured by" measure each other in a circle'), 'Selbsttest: Kreis: ' . $testZ);

/* --- Quellen der Energiebilanz (B82, Stufe b, als einzige Liste seit 17.10.2026) ----------------- */

// Burkhard 17.10.2026 („Wie kann ich mir Listen und Felder vorstellen? Ist das nicht verwirrend“): ein Ort für alle Quellen,
// jede mit Namen, der Dialog zeigt je Art die passenden Felder wie der Gerätedialog.
$q = neueInstanz();
$qid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($q);
$formularQ = json_decode($q->GetConfigurationForm(), true);
$bilanzBereich = array_values(array_filter($formularQ['elements'], static fn (array $e): bool => ($e['name'] ?? '') === 'PanelBalance'))[0] ?? [];
$quellenListe = array_values(array_filter(flach($bilanzBereich['items'] ?? []), static fn (array $e): bool => ($e['name'] ?? '') === 'Sources'))[0] ?? [];
$spaltenQ = array_column($quellenListe['columns'] ?? [], null, 'name');
pruefe(($quellenListe['type'] ?? '') === 'List' && array_keys($spaltenQ) === ['Type', 'Name', 'EnergyLabel', 'PowerLabel', 'EnergyIn', 'EnergyOut', 'PowerIn', 'PowerOut', 'Invert'], 'Liste „Quellen“ mit Textspalten und versteckten IDs: ' . json_encode(array_keys($spaltenQ)));
pruefe(array_keys(array_filter($spaltenQ, static fn (array $c): bool => ($c['visible'] ?? true) !== false)) === ['Type', 'Name', 'EnergyLabel', 'PowerLabel', 'Invert'], 'sichtbar sind Art, Name, Zähler, Leistung und Umkehr: ' . json_encode(array_keys(array_filter($spaltenQ, static fn (array $c): bool => ($c['visible'] ?? true) !== false))));
pruefe(array_column($spaltenQ['Type']['edit']['options'] ?? [], 'value') === ['grid', 'solar', 'battery'], 'Arten grid, solar, battery');
pruefe(($quellenListe['form'] ?? null) === "return json_decode(HAGT_UISourceForm(\$id, \$Sources['Type'] ?? 'grid', \$Sources['PowerOut'] ?? 0), true);", 'der Dialog entsteht je Zeile über das Modul: ' . json_encode($quellenListe['form'] ?? null));
$dialogQ = static fn (string $art): array => array_column(json_decode((string)(oderNull(static fn () => $q->UISourceForm($art)) ?? '[]'), true) ?? [], null, 'name');
$pv = $dialogQ('solar');
pruefe(($pv['EnergyIn']['caption'] ?? '') === 'Solar production (energy meter)' && ($pv['PowerIn']['caption'] ?? '') === 'Solar power'
    && ($pv['EnergyOut']['visible'] ?? true) === false && ($pv['PowerOut']['visible'] ?? true) === false && ($pv['Invert']['visible'] ?? true) === false, 'Dialog PV: nur Ertrag und Leistung: ' . json_encode(array_map(static fn (array $f): array => [$f['caption'] ?? '', $f['visible'] ?? true], $pv)));
$akku = $dialogQ('battery');
pruefe(($akku['EnergyIn']['caption'] ?? '') === 'Battery discharge (energy meter)' && ($akku['EnergyOut']['caption'] ?? '') === 'Battery charge (energy meter)'
    && ($akku['Invert']['visible'] ?? false) === true && str_contains($akku['Invert']['caption'] ?? '', 'positive = charging'), 'Dialog Batterie: entladen, geladen, Umkehr: ' . json_encode(array_map(static fn (array $f): array => [$f['caption'] ?? '', $f['visible'] ?? true], $akku)));
$netz = $dialogQ('grid');
pruefe(($netz['EnergyIn']['caption'] ?? '') === 'Grid import (energy meter)' && ($netz['EnergyOut']['caption'] ?? '') === 'Grid export (energy meter)' && str_contains($netz['Invert']['caption'] ?? '', 'positive = grid export')
    && str_contains($netz['Type']['onChange'] ?? '', 'HAGT_UISourceChanged($id, $Type, $EnergyIn, $EnergyOut, $PowerIn, $PowerOut);') && array_column($netz['Type']['options'] ?? [], 'value') === ['grid', 'solar', 'battery'], 'Dialog Netz: Bezug und Einspeisung, Wechsel der Art meldet sich: ' . json_encode($netz['Type'] ?? null));
// Ein unbekannter Typ (per Skript gesetzt) bekommt einen eigenen Eintrag, sonst verweigert die Konsole das Übernehmen
// („Aktueller Wert ist nicht verfügbar“; Review 18.10.2026, N9)
$wind = $dialogQ('wind');
pruefe(in_array('wind', array_column($wind['Type']['options'] ?? [], 'value'), true) && str_contains((string)(array_column($wind['Type']['options'] ?? [], 'caption', 'value')['wind'] ?? ''), 'wind'), 'unbekannter Typ hat einen Eintrag: ' . json_encode($wind['Type']['options'] ?? null));
pruefe(array_column($netz['Type']['options'] ?? [], 'value') === ['grid', 'solar', 'battery'], 'bekannter Typ: keine zusätzlichen Einträge');
// Mit zweiter Leistung hat „Umgekehrt“ keine Wirkung und ist ausgeblendet (N10)
$zweiLeistungen = array_column(json_decode((string)(oderNull(static fn () => $q->UISourceForm('grid', 12345)) ?? '[]'), true) ?? [], null, 'name');
pruefe(($zweiLeistungen['Invert']['visible'] ?? true) === false, 'Netz mit zwei Leistungen: kein Haken „Umgekehrt“');
$q->formUpdates = [];
oderNull(static fn () => $q->UISourceChanged('battery', 0, 0, 12345, 23456));
pruefe(in_array(['Invert', 'visible', false], $q->formUpdates, true) && in_array(['Invert', 'value', false], $q->formUpdates, true), 'zweite Leistung im offenen Dialog: Umkehr ausgeblendet und aus: ' . json_encode(array_values(array_filter($q->formUpdates, static fn (array $u): bool => $u[0] === 'Invert'))));
$q->formUpdates = [];
oderNull(static fn () => $q->UISourceChanged('battery', 0, 0, 12345, 0));
pruefe(in_array(['Invert', 'visible', true], $q->formUpdates, true), 'eine Leistung mit Vorzeichen: Umkehr sichtbar');
// Wechsel auf PV im offenen Dialog: Felder folgen der Art, die zweiten Werte fallen weg, die Textspalten folgen
$q->formUpdates = [];
$bezugQ = variable(VARIABLETYPE_FLOAT, 2000.0);
IPS_SetName($bezugQ, 'Bezug');
oderNull(static fn () => $q->UISourceChanged('solar', $bezugQ, $bezugQ, 0, 0));
pruefe(in_array(['EnergyOut', 'visible', false], $q->formUpdates, true) && in_array(['EnergyOut', 'value', 0], $q->formUpdates, true) && in_array(['EnergyIn', 'caption', 'Solar production (energy meter)'], $q->formUpdates, true)
    && in_array(['EnergyLabel', 'value', 'Bezug'], $q->formUpdates, true), 'Wechsel auf PV: ' . json_encode($q->formUpdates));

$netzQ = variable(VARIABLETYPE_FLOAT, 1.077);
$pvQ = variable(VARIABLETYPE_FLOAT, 1504.0);
$batterieQ = variable(VARIABLETYPE_FLOAT, 1112.0);
IPS_SetName($batterieQ, 'Battery Power');
IPS_SetProperty($qid, 'Accesses', json_encode([['Name' => 'Test', 'Token' => str_repeat('d', 32), 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => false]]));
IPS_SetProperty($qid, 'Sources', json_encode([$bilanzZeile('grid', 'Netz', 0, 0, $netzQ), $bilanzZeile('solar', 'Dach', 0, 0, $pvQ), $bilanzZeile('battery', 'Marstek', 0, 0, $batterieQ, 0, true)]));
IPS_ApplyChanges($qid);
// Werte der betreuten Anlage (Fixture betreut_2026-10-14_batterie.json, Zeitpunkt „laden“): Netz 1.077 W, PV 1504 W,
// Batterie 1112 W (positiv = laden).
$indexQ = oderNull(static fn () => \Closure::bind(fn () => $this->deviceIndex(), $q, HomeAgent::class)());
$jetztQ = $indexQ instanceof DeviceIndex ? explode("\n", $indexQ->getState(['period' => 'now'])['text'])[0] : '';
pruefe($jetztQ === 'House power 393 W (all devices, period=now): grid import 1, solar 1504, battery discharge 0, battery charge 1112 W.', 'die Quellen zählen in der Hausleistung, die Batterie umgekehrt: ' . $jetztQ);
$testQ = $q->RunSelfTest();
pruefe(str_contains($testQ, 'Energy balance: battery discharge power "Marstek" Battery Power reads 1112 W now and counts as battery charge 1112 W, reversed by the checkbox'), 'der Selbsttest nennt die Quelle mit Namen: ' . $testQ);
$referenzen = IPS_GetInstance($qid)['References'] ?? oderNull(static fn () => \Closure::bind(fn () => $this->GetReferenceList(), $q, HomeAgent::class)());
pruefe(is_array($referenzen) && in_array($batterieQ, $referenzen, true), 'die Variable der Liste ist Referenz: ' . json_encode($referenzen));
$werteQ = array_values(array_filter(flach(json_decode($q->GetConfigurationForm(), true)['elements']), static fn (array $e): bool => ($e['name'] ?? '') === 'Sources'))[0]['values'] ?? [];
// Eine einzelne Leistung mit Vorzeichen ist vollständig, ein „/ -“ sah nach einem fehlenden Feld aus (Burkhard 17.10.2026)
pruefe(($werteQ[2]['PowerLabel'] ?? '') === 'Battery Power (signed)' && ($werteQ[1]['EnergyLabel'] ?? '') === '-', 'die Textspalten nennen die Variablen, eine Leistung mit Vorzeichen ohne „/ -“: ' . json_encode($werteQ));
// Nur eine PV-Anlage: show_chart bietet part=pv an
$zaehlerQ = variable(VARIABLETYPE_FLOAT, 110100.0);
IPS_SetProperty($qid, 'Sources', json_encode([$bilanzZeile('solar', 'Garage', $zaehlerQ)]));
IPS_ApplyChanges($qid);
$werkzeugeQ = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(null, true), $q, HomeAgent::class)()), true), null, 'name');
pruefe(in_array('pv', $werkzeugeQ['show_chart']['inputSchema']['properties']['part']['enum'] ?? [], true), 'eine PV-Anlage in der Liste: part=pv: ' . json_encode($werkzeugeQ['show_chart']['inputSchema']['properties']['part'] ?? null));
// Nachreview 15.11.2026 (Builds 307 und 308), Befund 3: Ohne das Feld costs nennen es auch die Beschreibungen von part und
// cumulative nicht („Angeboten wird nur, was es gibt“)
$kostenGenannt = static fn (array $werkzeuge): array => array_keys(array_filter($werkzeuge['show_chart']['inputSchema']['properties'], static fn (array $feld): bool => str_contains((string)($feld['description'] ?? ''), 'costs')));
pruefe($kostenGenannt($werkzeugeQ) === [], 'ohne Strompreis nennt keine Beschreibung von show_chart Kosten: ' . json_encode($kostenGenannt($werkzeugeQ)));
// Nachreview 15.11.2026, Befund 2: Ein Strompreis ohne Einheit ergibt keine Kosten (vorher galt ein Mittel über 2 als
// Cent, ein billiger Tag als Euro). Das Feld costs gibt es dann nicht, Selbsttest und Zustand sagen es.
$preisQ = variable(VARIABLETYPE_FLOAT, 31.5);
IPS_SetName($preisQ, 'Preis');
IPS_SetProperty($qid, 'PriceVariableID', $preisQ);
IPS_ApplyChanges($qid);
$mitPreis = static fn (): array => array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(null, true), $q, HomeAgent::class)()), true), null, 'name');
$testQ = $q->RunSelfTest();
pruefe(str_contains($testQ, 'Note: the electricity price Preis (#' . $preisQ . ') has no unit, so there are no costs; its presentation or profile needs ct/kWh or €/kWh as suffix'), 'Selbsttest: Strompreis ohne Einheit: ' . $testQ);
pruefe(str_contains($testQ, 'electricity price from "Preis" (no unit, no costs)'), 'die Zeile zur Bilanz sagt es auch: ' . $testQ);
pruefe(!isset($mitPreis()['show_chart']['inputSchema']['properties']['costs']), 'ohne Einheit kein costs in show_chart');
pruefe($kostenGenannt($mitPreis()) === [], 'ohne Einheit nennt auch keine Beschreibung Kosten: ' . json_encode($kostenGenannt($mitPreis())));
IPS_CreateVariableProfile('HomeAgentTest.ct', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileText('HomeAgentTest.ct', '', ' ct');
IPS_SetVariableCustomProfile($preisQ, 'HomeAgentTest.ct');
$testQ = $q->RunSelfTest();
pruefe(!str_contains($testQ, 'has no unit') && !str_contains($testQ, 'no costs') && str_contains($testQ, 'electricity price from "Preis"'), 'mit „ct“ kein Hinweis: ' . $testQ);
pruefe(isset($mitPreis()['show_chart']['inputSchema']['properties']['costs']), 'mit Einheit bietet show_chart costs an');
pruefe($kostenGenannt($mitPreis()) === ['costs', 'part', 'cumulative'], 'mit Einheit nennen costs, part und cumulative die Kosten: ' . json_encode($kostenGenannt($mitPreis())));
// Befund 1: Die Einheit kommt aus der wirksamen Darstellung, nicht nur aus dem Profil. Echt (Mitschnitt nuc 15.11.2026,
// #10320): Profil mit Suffix „Liter“, eigene Darstellung mit Suffix „m³“ und Umrechnung 1000 je Wertebereich; Symcon zeigt
// „358.926 m³“. Die Rohwerte bleiben Liter, deshalb gilt bei einer Umrechnung weiter das Profil.
$darstellungQ = json_decode((string)file_get_contents(__DIR__ . '/fixtures/nuc_2026-11-15_profil-und-darstellung.json'), true)['variable'];
$einheitQ = static fn (int $id): string => (string)oderNull(static fn () => \Closure::bind(fn () => $this->backend()->unit($id), $q, HomeAgent::class)());
IPS_CreateVariableProfile('JCD.Liter', VARIABLETYPE_INTEGER);
IPS_SetVariableProfileText('JCD.Liter', '', (string)$darstellungQ['ProfilSuffix']);
$literQ = variable(VARIABLETYPE_INTEGER, 358926);
IPS\VariableManager::setVariableProfile($literQ, 'JCD.Liter');
IPS_SetVariableCustomPresentation($literQ, $darstellungQ['VariableCustomPresentation']);
pruefe($einheitQ($literQ) === 'Liter', 'Darstellung mit Umrechnung: Die Rohwerte tragen die Einheit des Profils: ' . $einheitQ($literQ));
// Dieselbe Darstellung ohne Umrechnung: Jetzt beschreibt ihr Suffix die Rohwerte (angenommen, an keiner Anlage so gefunden)
$ohneUmrechnung = ['INTERVALS_ACTIVE' => false, 'INTERVALS' => '[]'] + $darstellungQ['VariableCustomPresentation'];
IPS_SetVariableCustomPresentation($literQ, $ohneUmrechnung);
pruefe($einheitQ($literQ) === 'm³', 'Darstellung ohne Umrechnung geht dem Profil vor: ' . $einheitQ($literQ));
// Der Fall des Befunds (angenommen): Preisvariable mit einem Profil ohne Suffix, der Anwender trägt „ct/kWh“ in einer
// eigenen Darstellung ein, wie es der Selbsttest nennt
IPS_CreateVariableProfile('HomeAgentTest.ohne', VARIABLETYPE_FLOAT);
IPS_SetVariableCustomProfile($preisQ, '');
IPS\VariableManager::setVariableProfile($preisQ, 'HomeAgentTest.ohne');
IPS_SetVariableCustomPresentation($preisQ, ['SUFFIX' => ' ct/kWh'] + $ohneUmrechnung);
$testQ = $q->RunSelfTest();
pruefe(!str_contains($testQ, 'no costs') && isset($mitPreis()['show_chart']['inputSchema']['properties']['costs']), 'Profil ohne Suffix, „ct/kWh“ in der Darstellung: Kosten gibt es: ' . $testQ);
// Ein Suffix nur in der Darstellung, das Profil hat einen anderen: Es bleibt beim Profil, wenn die Darstellung keinen nennt
IPS_SetVariableCustomPresentation($preisQ, ['SUFFIX' => ''] + $ohneUmrechnung);
IPS_SetVariableProfileText('HomeAgentTest.ohne', '', ' ct');
pruefe($einheitQ($preisQ) === 'ct', 'Darstellung ohne Suffix: Es gilt der Suffix des Profils: ' . $einheitQ($preisQ));
// Befund 2: Eine Einheit, die weder Cent noch Euro ist, heißt nicht „keine Einheit“
IPS_SetVariableProfileText('HomeAgentTest.ohne', '', ' Rp./kWh');
$testQ = $q->RunSelfTest();
pruefe(str_contains($testQ, 'Note: the electricity price Preis (#' . $preisQ . ') has the unit "Rp./kWh", which is neither cents nor euros, so there are no costs; its presentation or profile needs ct/kWh or €/kWh as suffix'), 'Selbsttest: Strompreis in Rappen: ' . $testQ);
pruefe(str_contains($testQ, 'electricity price from "Preis" (unit "Rp./kWh", no costs)') && !str_contains($testQ, 'no unit'), 'die Zeile zur Bilanz nennt die Einheit: ' . $testQ);
pruefe(!isset($mitPreis()['show_chart']['inputSchema']['properties']['costs']), 'in Rappen kein costs in show_chart');
IPS_SetProperty($qid, 'PriceVariableID', 0);
IPS_ApplyChanges($qid);
// Fehler: PV mit zweitem Zähler, gelöschte Variable; dann ist die Bilanz gesperrt
IPS_SetProperty($qid, 'Sources', json_encode([$bilanzZeile('solar', 'Garage', $zaehlerQ, $zaehlerQ), $bilanzZeile('grid', 'Tibber', 69997)]));
IPS_ApplyChanges($qid);
$testQ = $q->RunSelfTest();
pruefe(str_contains($testQ, 'Source "Garage": a solar plant has only its production, no second meter or power'), 'Selbsttest: PV mit zweitem Zähler: ' . $testQ);
pruefe(str_contains($testQ, 'Source "Tibber": variable for grid import does not exist'), 'Selbsttest: gelöschte Variable mit dem Teil der Bilanz: ' . $testQ);
$werkzeugeQ = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(null, true), $q, HomeAgent::class)()), true), null, 'name');
pruefe(!isset($werkzeugeQ['get_state']['inputSchema']['properties']['period']), 'eine fehlerhafte Quelle sperrt die Bilanz: ' . json_encode(array_keys($werkzeugeQ['get_state']['inputSchema']['properties'] ?? [])));
// Dieselbe Variable in zwei Zeilen (Review 18.10.2026, M4): Meldung an der späteren Zeile, die Bilanz ist gesperrt
IPS_SetProperty($qid, 'Sources', json_encode([$bilanzZeile('solar', 'Garage', $zaehlerQ), $bilanzZeile('solar', 'Garage nochmal', $zaehlerQ)]));
IPS_ApplyChanges($qid);
$testQ = $q->RunSelfTest();
pruefe(str_contains($testQ, 'Source "Garage nochmal": a variable of this row is already used in the balance, it would count twice'), 'Selbsttest: doppelte Variable: ' . $testQ);
$werkzeugeQ = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(null, true), $q, HomeAgent::class)()), true), null, 'name');
pruefe(!isset($werkzeugeQ['get_state']['inputSchema']['properties']['period']), 'eine doppelte Variable sperrt die Bilanz: ' . json_encode(array_keys($werkzeugeQ['get_state']['inputSchema']['properties'] ?? [])));

// Übernahme der alten Felder bis build 191: Sie wandern als benannte Zeilen vor die Liste. Seit build 268 in Migrate
// (Store-Richtlinie 13: kein IPS_SetProperty), die alten Properties sind nicht mehr registriert und stehen nur noch in
// der Persistenz, wie in der settings.json einer alten Instanz. Der Stub ruft Migrate wie der Kernel nach einem Update.
// Orakel ist die Rechnung der Bibliothek mit den Feldern (Konstruktor wie bis build 191); die Zahlen müssen gleich sein.
$u = neueInstanz();
$uid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($u);
$f = ['GridImportVariableID' => variable(VARIABLETYPE_FLOAT, 100.0), 'GridExportVariableID' => variable(VARIABLETYPE_FLOAT, 50.0), 'SolarVariableID' => variable(VARIABLETYPE_FLOAT, 300.0),
    'BatteryChargeVariableID' => variable(VARIABLETYPE_FLOAT, 20.0), 'BatteryDischargeVariableID' => variable(VARIABLETYPE_FLOAT, 10.0),
    'GridImportPowerVariableID' => variable(VARIABLETYPE_FLOAT, -500.0), 'SolarPowerVariableID' => variable(VARIABLETYPE_FLOAT, 1500.0),
    'BatteryChargePowerVariableID' => variable(VARIABLETYPE_FLOAT, 200.0), 'BatteryDischargePowerVariableID' => variable(VARIABLETYPE_FLOAT, 0.0)];
$garage = $bilanzZeile('solar', 'Garage', 0, 0, variable(VARIABLETYPE_FLOAT, 700.0));
$orakel = new DeviceIndex([], $u->testBackend(), null, '', array_combine(array_keys(DeviceIndex::BALANCE), array_map(static fn (string $p): int => $f[$p] ?? 0, DeviceIndex::BALANCE)),
    array_combine(array_keys(DeviceIndex::BALANCE_POWER), array_map(static fn (string $p): int => $f[$p] ?? 0, DeviceIndex::BALANCE_POWER)));
$orakel->setInvertedPower(['import']);
$orakel->addSources([$garage]);
$zahlen = static fn (string $text): string => (string)preg_replace('/ \(of this [^)]*\)/', '', (string)strtok($text, "\n"));
$erwartet = $zahlen($orakel->getState(['period' => 'now'])['text']);
IPS_SetProperty($uid, 'Accesses', json_encode([['Name' => 'Test', 'Token' => str_repeat('e', 32), 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => false]]));
IPS_SetProperty($uid, 'Sources', json_encode([$garage]));
IPS_ApplyChanges($uid);
$alteFelder = array_merge(array_keys($f), ['InvertGridPower', 'InvertBatteryPower']);
$registriert = array_keys(json_decode((string)IPS_GetConfiguration($uid), true));
pruefe(array_intersect($alteFelder, $registriert) === [], 'die alten Felder sind keine Properties mehr: ' . json_encode(array_values(array_intersect($alteFelder, $registriert))));
$persistenz = $u->GetPersistence();
foreach ($f as $property => $variableId) {
    $persistenz['configuration'][$property] = $variableId;
}
$persistenz['configuration']['InvertGridPower'] = true;
$persistenz['configuration']['InvertBatteryPower'] = false;
$u->ApplyPersistence($persistenz);
pruefe(\IPS\InstanceManager::migrateInstance($uid) === true, 'Migrate übernimmt die alten Felder beim Update');
IPS_ApplyChanges($uid);
$uebernommen = json_decode((string)IPS_GetProperty($uid, 'Sources'), true);
pruefe($uebernommen === [
    $bilanzZeile('grid', 'Grid', $f['GridImportVariableID'], $f['GridExportVariableID'], $f['GridImportPowerVariableID'], 0, true),
    $bilanzZeile('solar', 'Solar', $f['SolarVariableID'], 0, $f['SolarPowerVariableID']),
    $bilanzZeile('battery', 'Battery', $f['BatteryDischargeVariableID'], $f['BatteryChargeVariableID'], $f['BatteryDischargePowerVariableID'], $f['BatteryChargePowerVariableID']),
    $garage,
], 'Übernahme: die Felder stehen als Zeilen vor der Liste: ' . json_encode($uebernommen));
$rest = array_intersect_key($u->GetPersistence()['configuration'], array_flip($alteFelder));
pruefe($rest === [], 'Übernahme: die alten Felder sind danach aus der Persistenz verschwunden: ' . json_encode($rest));
$indexU = oderNull(static fn () => \Closure::bind(fn () => $this->deviceIndex(), $u, HomeAgent::class)());
$gerechnet = $indexU instanceof DeviceIndex ? $zahlen($indexU->getState(['period' => 'now'])['text']) : '';
pruefe($gerechnet === $erwartet && $erwartet !== '', 'Übernahme ändert die Hausleistung nicht: ' . $gerechnet . ' / Orakel ' . $erwartet);
pruefe(\IPS\InstanceManager::migrateInstance($uid) === false, 'ein zweiter Lauf von Migrate ändert nichts');
IPS_ApplyChanges($uid);
pruefe(count(json_decode((string)IPS_GetProperty($uid, 'Sources'), true)) === 4, 'ein zweites Übernehmen übernimmt nichts doppelt');
pruefe(IPS_GetInstance($uid)['InstanceStatus'] === IS_ACTIVE, 'nach der Übernahme aktiv: ' . IPS_GetInstance($uid)['InstanceStatus']);

/* --- Vorlagen am Modul (Prompts, Backlog B63) ---------------------------------------------------- */

// Nur das Licht ist freigegeben (siehe oben), der Zugang darf nur abfragen.
$katalogP = oderNull(static fn () => \Closure::bind(fn () => $this->promptCatalog($zugangP), $p, HomeAgent::class)());
pruefe($katalogP instanceof PromptCatalog && array_column($katalogP->list(), 'name') === ['leave_home', 'good_night'], 'Vorlagen nach Freigabeliste, ohne Zähler kein Energiebericht: ' . json_encode($katalogP instanceof PromptCatalog ? array_column($katalogP->list(), 'name') : null));
$nacht = $katalogP instanceof PromptCatalog ? (string)($katalogP->get('good_night')['messages'][0]['content']['text'] ?? '') : '';
pruefe(str_contains($nacht, 'type=light') && !str_contains($nacht, 'ask whether'), 'Nur-Lese-Zugang: keine Frage nach dem Schalten: ' . $nacht);
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $pid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $pToken];
HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'prompts/list']);
$p->response = null;
ob_start();
$pHook->invoke($p);
ob_end_clean();
HomeAgentHarness::$body = '';
pruefe(str_contains((string)($p->response['body'] ?? ''), '"leave_home"'), 'prompts/list über den Hook: ' . ($p->response['body'] ?? ''));

/* --- Kamera (B102, Build 1): Standbild als Medienobjekt ------------------------------------------ */
// Anlass: Claude-App 10.11.2026, „Gibt es eine Kamera?“. Eine Kamera ist ein Gerät mit einem Medienobjekt vom Typ Bild
// (am nuc das Bild des ONVIF Image Grabber); get_state nennt, von wann das Bild ist. Ein Stream trägt die Zugangsdaten
// der Kamera in seiner Adresse und zählt nicht. Die Medienobjekte hier legt der Kernel-Stub an, ihre Werte sind
// angenommen; die echten Metadaten prüft check-kamera.php am Mitschnitt.
$k = neueInstanz();
$kid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($k);
$bild = IPS_CreateMedia(MEDIATYPE_IMAGE);
IPS_SetName($bild, 'Image');
IPS_SetMediaContent($bild, base64_encode('kein echtes Bild, nur Inhalt'));
$strom = IPS_CreateMedia(MEDIATYPE_STREAM);
$leer = IPS_CreateMedia(MEDIATYPE_IMAGE);
$fort = IPS_CreateMedia(MEDIATYPE_IMAGE);
$alt = IPS_CreateMedia(MEDIATYPE_IMAGE);
IPS_SetMediaContent($alt, base64_encode('altes Bild'));
// Aufnahmezeiten setzen: der Stub kennt dafür keine Funktion
$medien = new ReflectionProperty(\IPS\MediaManager::class, 'medias');
$stand = $medien->getValue();
$stand[$bild]['MediaUpdated'] = time() - 600;
$stand[$alt]['MediaUpdated'] = time() - 3 * 86400;
$medien->setValue(null, $stand);
$kameraZeile = static fn (string $name, int $medium, string $raum = 'Außen'): array => ['Room' => $raum, 'Name' => $name, 'Aliases' => '', 'Type' => 'camera', 'ImageMediaID' => $medium];
IPS_SetProperty($kid, 'Accesses', json_encode([['Name' => 'Claude-App', 'Token' => str_repeat('d4', 32), 'DefaultRoom' => '', 'ReadOnly' => false, 'InPath' => false]]));
IPS_SetProperty($kid, 'Devices', json_encode([
    $kameraZeile('Einfahrt', $bild),
    $kameraZeile('Ohne Bild', 0),
    $kameraZeile('Gelöscht', $fort),
    $kameraZeile('Stream', $strom),
    $kameraZeile('Leer', $leer, 'Keller'),
    $kameraZeile('Alt', $alt, 'Keller'),
]));
IPS_DeleteMedia($fort, true);
IPS_ApplyChanges($kid);
pruefe(IPS_GetInstance($kid)['InstanceStatus'] === IS_ACTIVE, 'Kamera: die Instanz ist aktiv: ' . IPS_GetInstance($kid)['InstanceStatus']);
$log = implode("\n", array_column($k->logs(), 'Message'));
pruefe(str_contains($log, 'Device "Ohne Bild" (Außen): no image selected'), 'Kamera ohne Medienobjekt: Fehler der Zeile: ' . $log);
pruefe(str_contains($log, 'Device "Gelöscht" (Außen): the image does not exist'), 'Kamera mit gelöschtem Medienobjekt: Fehler der Zeile: ' . $log);
pruefe(str_contains($log, 'Device "Stream" (Außen): the selected media object is not an image (a stream does not count)'), 'ein Stream ist kein Bild: Fehler der Zeile: ' . $log);
pruefe(!str_contains($log, 'Device "Einfahrt"') && !str_contains($log, 'Device "Leer"') && !str_contains($log, 'no variable selected'), 'gültige Kameras und ein leeres Bild sind kein Fehler der Zeile, von Variablen ist keine Rede: ' . $log);
$antwort = (string)oderNull(static fn () => $k->QueryState('', 'camera', '', false));
pruefe(str_starts_with($antwort, '3 device(s) found (type=camera).') && str_contains($antwort, 'Außen | Einfahrt | camera | image from ' . date('Y-m-d H:i', time() - 600)), 'die Kamera steht mit Aufnahmezeit in der Abfrage: ' . $antwort);
pruefe(str_contains($antwort, 'Keller | Leer | camera | no image available') && !str_contains($antwort, 'Stream') && !str_contains($antwort, 'Gelöscht') && !str_contains($antwort, 'Ohne Bild'), 'ein leeres Bild sagt es, fehlerhafte Zeilen sind gesperrt: ' . $antwort);
pruefe(in_array($bild, $k->GetReferenceList(), true) && in_array($alt, $k->GetReferenceList(), true) && in_array($strom, $k->GetReferenceList(), true), 'jedes vorhandene Medienobjekt der Liste ist als Referenz angemeldet, wie bei Variablen auch das einer fehlerhaften Zeile: ' . json_encode($k->GetReferenceList()));

// Selbsttest: altes und fehlendes Bild nennen, ein frisches nicht
$test = (string)oderNull(static fn () => $k->RunSelfTest());
pruefe(str_contains($test, 'Note: Alt (Keller): the image is from ' . date('Y-m-d H:i', time() - 3 * 86400) . ', older than a day; the module does not refresh it, its source does (interval or event)'), 'Selbsttest nennt ein altes Bild mit Datum: ' . $test);
pruefe(str_contains($test, 'Note: Leer (Keller): the media object holds no image yet'), 'Selbsttest nennt ein leeres Medienobjekt: ' . $test);
pruefe(!str_contains($test, 'Note: Einfahrt (Außen)'), 'ein frisches Bild bleibt still: ' . $test);
pruefe(!str_contains($test, 'has no action on its state variable') && !str_contains($test, 'energy meter'), 'keine Hinweise zu Aktion oder Zähler bei Kameras: ' . $test);

// Formular: Typ in der Auswahl, Dialogfeld für das Medienobjekt, Spaltentext
$kForm = json_decode($k->GetConfigurationForm(), true);
$kListe = array_column(flach($kForm['elements']), null, 'name')['Devices'] ?? [];
$kSpalten = array_column($kListe['columns'] ?? [], null, 'name');
pruefe(in_array(['caption' => 'Camera', 'value' => 'camera'], $kSpalten['Type']['edit']['options'] ?? [], true), 'der Typ Kamera steht in der Auswahl: ' . json_encode(array_column($kSpalten['Type']['edit']['options'] ?? [], 'value')));
pruefe(($kSpalten['ImageMediaID']['edit']['type'] ?? '') === 'SelectMedia' && ($kSpalten['ImageMediaID']['visible'] ?? true) === false && ($kSpalten['ImageMediaID']['add'] ?? null) === 1
    && ($kSpalten['ImageLabel']['add'] ?? null) === '-' && ($kSpalten['ImageLabel']['visible'] ?? true) === false, 'Spalten für Bild und Bildtext wie bei den Variablen: ' . json_encode([$kSpalten['ImageMediaID'] ?? null, $kSpalten['ImageLabel'] ?? null]));
$kWerte = $kListe['values'] ?? [];
pruefe(($kWerte[0]['ImageLabel'] ?? null) === 'Image' && ($kWerte[0]['StateLabel'] ?? null) === 'Image' && ($kWerte[0]['rowColor'] ?? null) === '', 'die Liste zeigt den Namen des Bildes, auch in der sichtbaren Spalte: ' . json_encode($kWerte[0] ?? null, JSON_UNESCAPED_UNICODE));
pruefe(($kWerte[2]['ImageLabel'] ?? null) === '#' . $fort . ' ?' && ($kWerte[2]['rowColor'] ?? '') !== '', 'ein gelöschtes Bild ist kenntlich, die Zeile rot: ' . json_encode($kWerte[2] ?? null, JSON_UNESCAPED_UNICODE));
pruefe(($kWerte[1]['ImageLabel'] ?? null) === '-' && ($kWerte[1]['StateLabel'] ?? null) === '-', 'ohne Bild steht „-“: ' . json_encode($kWerte[1] ?? null, JSON_UNESCAPED_UNICODE));
$kDialog = array_column(flach(json_decode((string)oderNull(static fn () => $k->UIDeviceForm('camera')), true) ?? []), null, 'name');
pruefe(($kDialog['ImageMediaID']['type'] ?? '') === 'SelectMedia' && ($kDialog['ImageMediaID']['visible'] ?? false) === true && ($kDialog['ImageMediaID']['caption'] ?? '') === 'Image (media object with a still image)'
    && str_ends_with((string)($kDialog['ImageMediaID']['onChange'] ?? ''), '$Valve3VariableID, $ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);'), 'Dialog der Kamera: Auswahl eines Medienobjekts: ' . json_encode($kDialog['ImageMediaID'] ?? null));
$sichtbar = array_keys(array_filter($kDialog, static fn (array $e): bool => ($e['visible'] ?? true) === true));
pruefe($sichtbar === ['Room', 'Name', 'Aliases', 'Type', 'ImageMediaID'], 'sonst zeigt der Dialog einer Kamera nur Raum, Name, Aliase und Typ: ' . json_encode($sichtbar));
$andereDialoge = array_map(static fn (string $typ): array => array_column(flach(json_decode($k->UIDeviceForm($typ), true)), null, 'name'), ['light', 'meter', 'door']);
pruefe(!array_any($andereDialoge, static fn (array $d): bool => ($d['ImageMediaID']['visible'] ?? true) !== false), 'andere Typen zeigen das Bildfeld nicht');
$k->formUpdates = [];
oderNull(static fn () => $k->UIDeviceChanged('camera', 0, 0, ImageMediaID: $bild));
pruefe(in_array(['ImageLabel', 'value', 'Image'], $k->formUpdates, true) && in_array(['StateLabel', 'value', 'Image'], $k->formUpdates, true) && in_array(['ImageMediaID', 'visible', true], $k->formUpdates, true)
    && in_array(['StateVariableID', 'visible', false], $k->formUpdates, true), 'die Wahl eines Bildes zieht den Spaltentext nach: ' . json_encode($k->formUpdates, JSON_UNESCAPED_UNICODE));
$k->formUpdates = [];
oderNull(static fn () => $k->UIDeviceChanged('light', $kueche, 0, ImageMediaID: $bild));
pruefe(in_array(['ImageLabel', 'value', '-'], $k->formUpdates, true) && in_array(['StateLabel', 'value', IPS_GetName($kueche)], $k->formUpdates, true) && in_array(['ImageMediaID', 'visible', false], $k->formUpdates, true),
    'beim Licht zählt ein altes Bild der Zeile nicht: ' . json_encode($k->formUpdates, JSON_UNESCAPED_UNICODE));

// Werkzeugliste: get_state kennt den Typ, set_state bietet für Kameras nichts an
$kWerkzeuge = array_column(\Closure::bind(fn () => $this->tools(null, false), $k, HomeAgent::class)(), null, 'name');
pruefe(in_array('camera', $kWerkzeuge['get_state']['inputSchema']['properties']['type']['enum'] ?? [], true), 'get_state nennt camera als Typ');
pruefe(!isset($kWerkzeuge['set_state']), 'nur Kameras freigegeben: kein set_state: ' . json_encode(array_keys($kWerkzeuge)));

// Wird das Bild gelöscht, ist die Kamera sofort gesperrt
IPS_DeleteMedia($bild, true);
$antwort = (string)oderNull(static fn () => $k->QueryState('Außen', '', '', false));
pruefe(!str_contains($antwort, 'Einfahrt'), 'gelöschtes Bild: die Kamera ist ohne Übernehmen gesperrt: ' . $antwort);

/* --- show_camera und der Haken „Kamerabilder“ (B102, Build 2) ------------------------------------ */
// Entscheidung Burkhard 10.11.2026: Bilder nur für Zugänge mit dem Haken „Kamerabilder“ (Images), Standard aus;
// get_state nennt die Kamera trotzdem. Ein Bild der Einfahrt ist heikler als ein Schaltzustand und geht an den
// Anbieter des Assistenten. Das Bild hier ist das echte Cover des Sonos vom nuc (PNG 1 x 1, 68 Byte), klein genug,
// um ohne GD durchzugehen; das Verkleinern prüft check-kamerabild.php.
$z = neueInstanz();
$zid = (int)(new ReflectionProperty(IPSModuleStrict::class, 'InstanceID'))->getValue($z);
$zCover = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
$zBild = IPS_CreateMedia(MEDIATYPE_IMAGE);
IPS_SetMediaContent($zBild, $zCover);
[$zMit, $zOhne, $zLesen] = [str_repeat('e5', 32), str_repeat('f6', 32), str_repeat('a7', 32)];
$zLicht = variable(VARIABLETYPE_BOOLEAN, false);
$zGeraete = [
    ['Room' => 'Außen', 'Name' => 'Einfahrt', 'Aliases' => '', 'Type' => 'camera', 'ImageMediaID' => $zBild],
    ['Room' => 'Küche', 'Name' => 'Deckenlicht', 'Aliases' => '', 'Type' => 'light', 'StateVariableID' => $zLicht, 'Invert' => false],
];
IPS_SetProperty($zid, 'Devices', json_encode($zGeraete));
IPS_SetProperty($zid, 'Accesses', json_encode([
    ['Name' => 'Mit Bild', 'Token' => $zMit, 'DefaultRoom' => '', 'ReadOnly' => false, 'InPath' => false, 'Images' => true],
    ['Name' => 'Ohne Bild', 'Token' => $zOhne, 'DefaultRoom' => '', 'ReadOnly' => false, 'InPath' => false],
    ['Name' => 'Nur lesen', 'Token' => $zLesen, 'DefaultRoom' => '', 'ReadOnly' => true, 'InPath' => false, 'Images' => true],
]));
IPS_ApplyChanges($zid);
pruefe(IPS_GetInstance($zid)['InstanceStatus'] === IS_ACTIVE, 'Kamerabilder: die Instanz ist aktiv');
$zZugaenge = array_column((array)oderNull(static fn () => \Closure::bind(fn () => $this->accessList(), $z, HomeAgent::class)()), null, 'Name');
pruefe(($zZugaenge['Mit Bild']['Images'] ?? null) === true && ($zZugaenge['Ohne Bild']['Images'] ?? null) === false, 'der Haken steht am Zugang, ohne Angabe ist er aus: ' . json_encode(array_column($zZugaenge, 'Images', 'Name')));
$zWerkzeuge = static fn (?array $zugang, bool $apps = false): array => array_column((array)\Closure::bind(fn () => $this->tools($zugang, $apps), $z, HomeAgent::class)(), null, 'name');

$mit = $zWerkzeuge($zZugaenge['Mit Bild'] ?? null);
pruefe(array_keys($mit) === ['get_state', 'show_camera', 'set_state'], 'mit Haken gibt es show_camera: ' . json_encode(array_keys($mit)));
$kamera = $mit['show_camera'] ?? [];
pruefe(array_keys($kamera['inputSchema']['properties'] ?? []) === ['name', 'room'] && ($kamera['inputSchema']['additionalProperties'] ?? true) === false, 'show_camera nimmt Name und Raum: ' . json_encode($kamera['inputSchema'] ?? null));
pruefe(($kamera['annotations'] ?? null) === ['readOnlyHint' => true, 'openWorldHint' => false], 'show_camera liest nur: ' . json_encode($kamera['annotations'] ?? null));
pruefe(str_contains((string)($kamera['description'] ?? ''), 'Cameras: Einfahrt.') && str_contains((string)($kamera['description'] ?? ''), 'when it was taken') && str_contains((string)($kamera['description'] ?? ''), 'exactly one camera'),
    'die Beschreibung nennt die Kameras, die Aufnahmezeit und die Regel für genau eine Kamera: ' . ($kamera['description'] ?? ''));
pruefe(str_contains((string)($mit['get_state']['description'] ?? ''), 'for the image itself use show_camera'), 'get_state verweist fürs Bild auf show_camera: ' . ($mit['get_state']['description'] ?? ''));
$ohne = $zWerkzeuge($zZugaenge['Ohne Bild'] ?? null);
pruefe(array_keys($ohne) === ['get_state', 'set_state'], 'ohne Haken kein show_camera: ' . json_encode(array_keys($ohne)));
pruefe(str_contains((string)($ohne['get_state']['description'] ?? ''), 'Camera images are not released for this access') && !str_contains((string)($ohne['get_state']['description'] ?? ''), 'show_camera'),
    'get_state sagt dem Assistenten, dass Bilder für diesen Zugang nicht freigegeben sind: ' . ($ohne['get_state']['description'] ?? ''));
pruefe(array_keys($zWerkzeuge($zZugaenge['Nur lesen'] ?? null)) === ['get_state', 'show_camera'], 'ein Nur-Lese-Zugang mit Haken sieht Bilder, ein Bild ist eine Abfrage: ' . json_encode(array_keys($zWerkzeuge($zZugaenge['Nur lesen'] ?? null))));
pruefe(!isset($zWerkzeuge(null)['show_camera']), 'ohne Zugang (Skript) gibt es das Werkzeug nicht');
$mitApps = $zWerkzeuge($zZugaenge['Mit Bild'] ?? null, true);
pruefe(isset($mitApps['show_camera'], $mitApps['show_devices']), 'mit Apps bleibt show_camera neben den Karten: ' . json_encode(array_keys($mitApps)));

// Aufruf
$zRuf = static fn (?array $zugang, array $argumente): array => (array)\Closure::bind(fn () => $this->callTool('show_camera', $argumente, $zugang), $z, HomeAgent::class)();
$r = $zRuf($zZugaenge['Mit Bild'] ?? null, ['name' => 'Einfahrt']);
pruefe(($r['isError'] ?? true) === false && ($r['image'] ?? null) === ['data' => $zCover, 'mimeType' => 'image/png'], 'mit Haken kommt das Bild: ' . json_encode(array_diff_key($r, ['image' => 0]), JSON_UNESCAPED_UNICODE));
pruefe(str_contains((string)($r['text'] ?? ''), 'Außen | Einfahrt | camera | image from ') && str_contains((string)($r['text'] ?? ''), "\nNow: "), 'der Text nennt Aufnahmezeit und die Zeit jetzt: ' . ($r['text'] ?? ''));
$r = $zRuf($zZugaenge['Ohne Bild'] ?? null, ['name' => 'Einfahrt']);
pruefe(($r['isError'] ?? false) === true && !isset($r['image']) && str_contains((string)($r['text'] ?? ''), 'Camera images are not released for this access'), 'ohne Haken auch per Aufruf kein Bild, mit Begründung: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $zRuf(null, ['name' => 'Einfahrt']);
pruefe(($r['isError'] ?? false) === true && !isset($r['image']), 'ohne Zugang kein Bild: ' . json_encode($r, JSON_UNESCAPED_UNICODE));

// Ohne Haken sagt es auch die Antwort, sobald eine Kamera darin steht (build 282). Anlass: Tester 10.11.2026, acht
// Kameras, Zugang ohne Haken; der Assistent rief show_devices, bekam nur die Aufnahmezeit und meldete „die
// Schnittstelle schickt nur die Zeitangabe“. Die Beschreibung von get_state allein reicht nicht, Clients halten
// Werkzeuglisten lange fest, und show_devices sagte es nirgends.
$zFrage = static fn (?array $zugang, string $werkzeug, array $argumente): array => (array)\Closure::bind(fn () => $this->callTool($werkzeug, $argumente, $zugang), $z, HomeAgent::class)();
$zSatz = 'Camera images are not released for this access (checkbox "Camera images" at the access).';
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'get_state', ['type' => 'camera']);
$zText = (string)($r['text'] ?? '');
pruefe(($r['isError'] ?? true) === false && str_contains($zText, 'Einfahrt | camera | image from ') && str_contains($zText, "\n" . $zSatz . "\nNow: "),
    'get_state ohne Haken: die Antwort nennt die Kamera und sagt, dass Bilder nicht freigegeben sind, vor der Zeit jetzt: ' . $zText);
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'get_state', ['room' => 'Küche']);
pruefe(str_contains((string)($r['text'] ?? ''), 'Deckenlicht') && !str_contains((string)($r['text'] ?? ''), 'Camera images'), 'get_state ohne Kamera unter den Treffern: kein Satz zu Bildern: ' . ($r['text'] ?? ''));
$r = $zFrage($zZugaenge['Mit Bild'] ?? null, 'get_state', ['type' => 'camera']);
pruefe(str_contains((string)($r['text'] ?? ''), 'Einfahrt') && !str_contains((string)($r['text'] ?? ''), 'not released'), 'get_state mit Haken: kein Satz: ' . ($r['text'] ?? ''));
$r = $zFrage(null, 'get_state', ['type' => 'camera']);
pruefe(str_contains((string)($r['text'] ?? ''), 'Einfahrt') && !str_contains((string)($r['text'] ?? ''), 'not released'), 'get_state ohne Zugang (Skript): kein Satz: ' . ($r['text'] ?? ''));
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'show_devices', ['name' => 'Einfahrt']);
pruefe(($r['isError'] ?? true) === false && str_ends_with((string)($r['text'] ?? ''), "\n" . $zSatz) && isset($r['structuredContent']),
    'show_devices ohne Haken: der Text endet mit dem Satz, die Karte bleibt: ' . ($r['text'] ?? ''));
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'show_devices', ['room' => 'Küche']);
pruefe(!str_contains((string)($r['text'] ?? ''), 'Camera images'), 'show_devices ohne Kamera: kein Satz: ' . ($r['text'] ?? ''));
// Mit active_only fällt die Kamera weg (sie kennt kein an/aus); dann gehört der Satz nicht in die Antwort (Code-Review
// 13.11.2026, Befund 4: stateOf() lief vor dem Filter für jeden Treffer und merkte sich die Kamera).
SetValue($zLicht, true);
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'get_state', ['active_only' => true]);
pruefe(str_contains((string)($r['text'] ?? ''), 'Küche | Deckenlicht | light | ') && !str_contains((string)($r['text'] ?? ''), 'Einfahrt') && !str_contains((string)($r['text'] ?? ''), 'Camera images'),
    'get_state active_only ohne Kamera in der Antwort: kein Satz zu Bildern: ' . ($r['text'] ?? ''));
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'show_devices', ['active_only' => true]);
pruefe(array_column($r['structuredContent']['cards'] ?? [], 'name') === ['Deckenlicht'] && !str_contains((string)($r['text'] ?? ''), 'Camera images'),
    'show_devices active_only ohne Kamera auf den Karten: kein Satz: ' . ($r['text'] ?? ''));
$r = $zFrage($zZugaenge['Ohne Bild'] ?? null, 'get_state', []);
pruefe(str_contains((string)($r['text'] ?? ''), 'Einfahrt | camera') && str_contains((string)($r['text'] ?? ''), $zSatz), 'ohne active_only steht die Kamera drin und der Satz bleibt: ' . ($r['text'] ?? ''));
SetValue($zLicht, false);
$r = $zFrage($zZugaenge['Mit Bild'] ?? null, 'show_devices', ['name' => 'Einfahrt']);
pruefe(!str_contains((string)($r['text'] ?? ''), 'not released'), 'show_devices mit Haken: kein Satz: ' . ($r['text'] ?? ''));

// Über den Hook: der Bildblock in der Antwort, im Protokoll nur der Text
IPS_SetProperty($zid, 'LogEnabled', true);
IPS_ApplyChanges($zid);
$zHook = new ReflectionMethod(HomeAgent::class, 'ProcessHookData');
$zAnfrage = static function (string $token, string $methode, array $params = []) use ($z, $zid, $zHook): array {
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/hook/homeagent/' . $zid, 'REMOTE_ADDR' => '192.0.2.5', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    HomeAgentHarness::$body = (string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $methode] + ($params === [] ? [] : ['params' => $params]));
    $z->response = null;
    ob_start();
    $zHook->invoke($z);
    ob_end_clean();
    HomeAgentHarness::$body = '';
    return (array)json_decode((string)($z->response['body'] ?? ''), true);
};
$antwort = $zAnfrage($zMit, 'tools/call', ['name' => 'show_camera', 'arguments' => ['name' => 'Einfahrt']]);
$inhalt = $antwort['result']['content'] ?? [];
pruefe(count($inhalt) === 2 && ($inhalt[0]['type'] ?? '') === 'text' && ($inhalt[1] ?? null) === ['type' => 'image', 'data' => $zCover, 'mimeType' => 'image/png'], 'Hook: Text und Bildblock: ' . json_encode($antwort, JSON_UNESCAPED_UNICODE));
$antwort = $zAnfrage($zOhne, 'tools/call', ['name' => 'show_camera', 'arguments' => ['name' => 'Einfahrt']]);
pruefe(!str_contains(json_encode($antwort), $zCover) && (isset($antwort['error']) || ($antwort['result']['isError'] ?? false) === true), 'Hook ohne Haken: kein Bild: ' . json_encode($antwort, JSON_UNESCAPED_UNICODE));
$antwort = $zAnfrage($zOhne, 'tools/list');
pruefe(array_column($antwort['result']['tools'] ?? [], 'name') === ['get_state', 'set_state'], 'Hook ohne Haken: die Werkzeugliste nennt show_camera nicht: ' . json_encode(array_column($antwort['result']['tools'] ?? [], 'name')));
$zLog = '';
foreach ((array)glob(IPS_GetLogDir() . DIRECTORY_SEPARATOR . 'homeagent_' . $zid . '*.log') as $datei) {
    $zLog .= (string)file_get_contents((string)$datei);
}
pruefe(str_contains($zLog, ' | Mit Bild | show_camera | ') && str_contains($zLog, 'Einfahrt | camera | image from') && !str_contains($zLog, substr($zCover, 0, 40)), 'das Protokoll nennt den Aufruf und den Text, nie den Bildinhalt: ' . $zLog);

// Formular: Spalte und Haken im Dialog
$zForm = json_decode($z->GetConfigurationForm(), true);
$zListe = array_column(flach($zForm['elements']), null, 'name')['Accesses'] ?? [];
$zSpalte = array_column($zListe['columns'] ?? [], null, 'name')['Images'] ?? [];
pruefe(($zSpalte['caption'] ?? '') === 'Camera images' && ($zSpalte['add'] ?? null) === false && ($zSpalte['edit']['type'] ?? '') === 'CheckBox' && ($zSpalte['save'] ?? false) === true, 'Spalte Kamerabilder, bei neuen Zugängen aus: ' . json_encode($zSpalte));
$zDialog = array_column(flach($zListe['form'] ?? []), null, 'name')['Images'] ?? [];
pruefe(($zDialog['type'] ?? '') === 'CheckBox' && str_contains((string)($zDialog['caption'] ?? ''), 'provider of the assistant') && str_contains((string)($zDialog['caption'] ?? ''), 'Home Assistant'),
    'der Haken im Dialog sagt, wohin die Bilder gehen, und warnt bei Home Assistant: ' . json_encode($zDialog));
pruefe(($de[(string)($zDialog['caption'] ?? '')] ?? '') !== '' && ($de['Camera images'] ?? '') === 'Kamerabilder', 'beides ist übersetzt');
$export = json_decode((string)oderNull(static fn () => $z->ExportConfiguration()), true);
pruefe(($export['Accesses'][0]['Images'] ?? null) === true && ($export['Accesses'][0]['Token'] ?? '') === '<token>', 'der Export nennt den Haken, das Token bleibt Platzhalter: ' . json_encode($export['Accesses'][0] ?? null));
// HAGT_AddAccess legt Zugänge ohne Kamerabilder an: Ein Einrichtungsagent soll sich das Recht nicht selbst geben
$signatur = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(HomeAgent::class, 'AddAccess'))->getParameters());
pruefe($signatur === ['Name', 'ReadOnly', 'InPath', 'DefaultRoom'], 'AddAccess behält seine Signatur: ' . json_encode($signatur));

// Ohne freigegebene Kamera: weder Werkzeug noch ein Wort darüber
IPS_SetProperty($zid, 'Devices', json_encode([$zGeraete[1]]));
IPS_ApplyChanges($zid);
$ohneKamera = $zWerkzeuge($zZugaenge['Mit Bild'] ?? null);
pruefe(!isset($ohneKamera['show_camera']) && !str_contains((string)($ohneKamera['get_state']['description'] ?? ''), 'amera'), 'ohne Kamera kein show_camera und kein Satz dazu: ' . json_encode(array_keys($ohneKamera)));

/* --- Ansicht des Kamerabilds in der App (B102, Build 3) ------------------------------------------ */
// Claude-App 10.11.2026: show_camera lieferte das Bild, Claude beschrieb es, der Anwender sah davon nur eine winzige
// Vorschau („Ich sehe das Bild nicht“). Mit Apps trägt show_camera deshalb eine Seite, die das Bild im Chat zeigt.
// Die Seite holt es über camera_image (nur für sie sichtbar) in Stücken: Ein Ergebnis über rund 150.000 Zeichen
// erreicht sie bei claude.ai nicht (Doku der Connectors, gelesen 10.11.2026).
IPS_SetProperty($zid, 'Devices', json_encode($zGeraete));
IPS_ApplyChanges($zid);
$kameraUri = 'ui://homeagent/camera/' . substr((string)hash_file('sha256', dirname(__DIR__) . '/HomeAgent/camera.html'), 0, 8);
$mitApps = $zWerkzeuge($zZugaenge['Mit Bild'] ?? null, true);
pruefe(($mitApps['show_camera']['_meta'] ?? null) === ['ui' => ['resourceUri' => $kameraUri]], 'mit Apps trägt show_camera die Seite des Kamerabilds, mit Prüfsumme: ' . json_encode($mitApps['show_camera']['_meta'] ?? null));
pruefe(str_contains((string)($mitApps['show_camera']['description'] ?? ''), 'The user sees the image in the chat as well'), 'mit Apps weiß das Modell, dass der Anwender das Bild sieht: ' . ($mitApps['show_camera']['description'] ?? ''));
$ohneApps = $zWerkzeuge($zZugaenge['Mit Bild'] ?? null, false);
pruefe(!isset($ohneApps['show_camera']['_meta']) && str_contains((string)($ohneApps['show_camera']['description'] ?? ''), 'Only you see the image, the user does not: describe what it shows'),
    'ohne Apps keine Seite, und das Modell soll das Bild beschreiben: ' . ($ohneApps['show_camera']['description'] ?? ''));
$teil = $mitApps['camera_image'] ?? [];
pruefe(($teil['_meta'] ?? null) === ['ui' => ['resourceUri' => $kameraUri, 'visibility' => ['app']]], 'camera_image sieht nur die Seite: ' . json_encode($teil['_meta'] ?? null));
pruefe(array_keys($teil['inputSchema']['properties'] ?? []) === ['device', 'name', 'room', 'offset'] && ($teil['inputSchema']['properties']['offset']['type'] ?? '') === 'integer' && ($teil['annotations']['readOnlyHint'] ?? false) === true,
    'camera_image nimmt Schlüssel oder Name und Raum, dazu die Stelle: ' . json_encode($teil['inputSchema'] ?? null));
pruefe(!isset($ohneApps['camera_image']) && !isset($zWerkzeuge($zZugaenge['Ohne Bild'] ?? null, true)['camera_image']), 'ohne Apps oder ohne Haken steht camera_image nicht in der Liste');
pruefe(isset($zWerkzeuge($zZugaenge['Nur lesen'] ?? null, true)['camera_image']), 'ein Nur-Lese-Zugang mit Haken bekommt es wie show_camera');
pruefe(str_contains((string)($mitApps['show_devices']['description'] ?? ''), 'To show a camera use show_camera') && !str_contains((string)($zWerkzeuge($zZugaenge['Ohne Bild'] ?? null, true)['show_devices']['description'] ?? ''), 'show_camera'),
    'show_devices verweist für Kameras auf show_camera, nur mit Haken: ' . ($mitApps['show_devices']['description'] ?? ''));

// Die Seite selbst
$kameraSeite = oderNull(static fn () => \Closure::bind(fn () => $this->readResource($kameraUri), $z, HomeAgent::class)());
pruefe(is_string($kameraSeite) && $kameraSeite === file_get_contents(dirname(__DIR__) . '/HomeAgent/camera.html'), 'die Seite kommt unter ihrer Adresse mit Prüfsumme');
pruefe(oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/camera/00000000'), $z, HomeAgent::class)()) === $kameraSeite
    && oderNull(static fn () => \Closure::bind(fn () => $this->readResource('ui://homeagent/camera'), $z, HomeAgent::class)()) === $kameraSeite, 'auch unter einer alten Prüfsumme und ohne: die heutige Seite');
pruefe(is_string($kameraSeite) && !preg_match($nachladen, $kameraSeite) && strlen($kameraSeite) < 100000, 'die Seite lädt nichts nach und bettet keine Bibliothek ein: ' . strlen((string)$kameraSeite) . ' Bytes');
pruefe(is_string($kameraSeite) && str_contains($kameraSeite, 'name: "camera_image"') && str_contains($kameraSeite, '"ui/notifications/tool-result"') && str_contains($kameraSeite, '"ui/notifications/tool-input"')
    && str_contains($kameraSeite, '"data:" + first.mimeType + ";base64,"') && str_contains($kameraSeite, 'p.total !== first.total || p.taken !== first.taken'),
    'die Seite holt das Bild über camera_image, kennt Ergebnis und Argumente und beginnt bei geändertem Bild neu');
// Claude-App 10.11.2026: Argumente und Ergebnis lösten je ein Laden aus, sechs Aufrufe statt drei. Ein laufendes oder
// fertiges Laden wird nicht neu begonnen; die Stücke nach dem ersten kommen gleichzeitig (das Verhalten selbst prüft
// dev/camera_render.php in Chrome)
pruefe(is_string($kameraSeite) && str_contains($kameraSeite, '(views[0].loading || views[0].src)') && str_contains($kameraSeite, 'if (!view.src && !view.loading) { load(') && str_contains($kameraSeite, 'Promise.all(offsets.map('),
    'ein laufendes Laden wird nicht wiederholt, die übrigen Stücke kommen gleichzeitig');
pruefe(is_string($kameraSeite) && str_contains($kameraSeite, 'var TYPES = ["image/jpeg", "image/png", "image/gif", "image/webp"];') && !str_contains($kameraSeite, 'innerHTML'), 'nur Bildformate als data:-Adresse, kein innerHTML');

// Aufruf von camera_image: das Bild in Stücken. Das Bild ist ein PNG von 1 x 1 mit einem angehängten Textblock von
// 200 KB (angenommen, damit ohne GD mehrere Stücke entstehen; der Kopf ist der des echten Covers).
$crc = static fn (string $typ, string $daten): string => pack('N', strlen($daten)) . $typ . $daten . pack('N', crc32($typ . $daten));
$roh = (string)base64_decode($zCover);
$lang = substr($roh, 0, -12) . $crc('tEXt', 'Comment' . "\0" . str_repeat('Home Agent ', 18200)) . substr($roh, -12);
pruefe(getimagesizefromstring($lang) !== false && strlen($lang) > 200000, 'Ausgangslage: gültiges PNG über 200 KB: ' . strlen($lang));
IPS_SetMediaContent($zBild, base64_encode($lang));
$zTeil = static fn (?array $zugang, array $argumente): array => (array)\Closure::bind(fn () => $this->callTool('camera_image', $argumente, $zugang), $z, HomeAgent::class)();
$r = $zTeil($zZugaenge['Mit Bild'] ?? null, ['device' => (string)$zBild]);
$erwartet = base64_encode($lang);
pruefe(($r['isError'] ?? true) === false && !isset($r['image']) && ($r['structuredContent']['total'] ?? 0) === strlen($erwartet) && strlen((string)($r['structuredContent']['data'] ?? '')) === 100000 && ($r['structuredContent']['name'] ?? '') === 'Einfahrt',
    'erstes Stück von 100.000 Zeichen mit Gesamtlänge: ' . json_encode(array_diff_key($r['structuredContent'] ?? [], ['data' => 0]), JSON_UNESCAPED_UNICODE));
pruefe(!str_contains((string)($r['text'] ?? ''), 'Now: '), 'ein Stück trägt keine Zeile mit der Zeit jetzt: ' . ($r['text'] ?? ''));
$alle = (string)($r['structuredContent']['data'] ?? '');
for ($stelle = 100000; $stelle < strlen($erwartet); $stelle += 100000) {
    $alle .= (string)($zTeil($zZugaenge['Mit Bild'] ?? null, ['device' => (string)$zBild, 'offset' => $stelle])['structuredContent']['data'] ?? '');
}
pruefe($alle === $erwartet, 'die Stücke ergeben das Bild: ' . strlen($alle) . ' von ' . strlen($erwartet));
$r = $zTeil($zZugaenge['Mit Bild'] ?? null, ['name' => 'Einfahrt']);
pruefe(($r['isError'] ?? true) === false && ($r['structuredContent']['device'] ?? '') === (string)$zBild, 'auch über den Namen');
$r = $zTeil($zZugaenge['Ohne Bild'] ?? null, ['device' => (string)$zBild]);
pruefe(($r['isError'] ?? false) === true && !isset($r['structuredContent']) && str_contains((string)($r['text'] ?? ''), 'Camera images are not released for this access'), 'ohne Haken kein Stück: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
$r = $zTeil(null, ['device' => (string)$zBild]);
pruefe(($r['isError'] ?? false) === true && !isset($r['structuredContent']), 'ohne Zugang kein Stück');
// Über den Hook, wie die Seite ruft: auch wenn der Client beim Aufruf keine Apps anmeldet
$antwort = $zAnfrage($zMit, 'tools/call', ['name' => 'camera_image', 'arguments' => ['device' => (string)$zBild, 'offset' => 100000]]);
pruefe(($antwort['result']['structuredContent']['offset'] ?? -1) === 100000 && ($antwort['result']['structuredContent']['data'] ?? '') === substr($erwartet, 100000, 100000) && count($antwort['result']['content'] ?? []) === 1,
    'Hook: zweites Stück in structuredContent, im Inhalt nur die kurze Zeile: ' . json_encode(array_diff_key($antwort['result']['structuredContent'] ?? [], ['data' => 0]), JSON_UNESCAPED_UNICODE));
pruefe(strlen((string)json_encode($antwort)) < 150000, 'die Antwort bleibt unter 150.000 Zeichen: ' . strlen((string)json_encode($antwort)));
$antwort = $zAnfrage($zMit, 'tools/call', ['name' => 'show_camera', 'arguments' => ['name' => 'Einfahrt']]);
pruefe(($antwort['result']['structuredContent']['kind'] ?? '') === 'camera' && ($antwort['result']['structuredContent']['images'][0]['device'] ?? '') === (string)$zBild && ($antwort['result']['content'][1]['type'] ?? '') === 'image',
    'Hook: show_camera gibt dem Modell das Bild und der Seite die Kamera: ' . json_encode($antwort['result']['structuredContent'] ?? null, JSON_UNESCAPED_UNICODE));
$zLog = '';
foreach ((array)glob(IPS_GetLogDir() . DIRECTORY_SEPARATOR . 'homeagent_' . $zid . '*.log') as $datei) {
    $zLog .= (string)file_get_contents((string)$datei);
}
pruefe(str_contains($zLog, ' | Mit Bild | camera_image | ') && str_contains($zLog, 'Image of camera "Einfahrt": part 2 of 3.') && !str_contains($zLog, substr($erwartet, 100000, 60)), 'das Protokoll nennt das Stück, nie seinen Inhalt: ' . substr($zLog, -400));

// Die Kamerakarte in show_devices hat ein eigenes Symbol
$kartenSeite = (string)file_get_contents(dirname(__DIR__) . '/HomeAgent/devices.html');
pruefe(preg_match('/\n    camera: "M[^"]+",?\n/', $kartenSeite) === 1, 'die Kartenseite kennt ein Symbol für die Kamera');

// Raumklima (Stufe 1, Burkhard 13.11.2026): temperature und humidity sind das Klima des Raums. Das sagen Hinweistext und
// Typauswahl, und der Selbsttest nennt einen Raum mit mehr als drei verschiedenen Temperaturen. Die Zählung selbst prüft
// check-raumklima.php am Mitschnitt des nuc; hier stehen vier Platzhaltervariablen des Stubs im Raum „Keller“.
$formular = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/form.json'), true);
$uebersetzt = json_decode((string)file_get_contents(dirname(__DIR__) . '/HomeAgent/locale.json'), true)['translations']['de'];
$klimaHinweis = '';
foreach (flach($formular['elements']) as $element) {
    if (str_starts_with((string)($element['caption'] ?? ''), 'Hint for scripts and AI assistants')) {
        $klimaHinweis = (string)$element['caption'];
    }
}
$klimaHinweisDe = (string)($uebersetzt[$klimaHinweis] ?? '');
foreach ([
    'temperature and humidity mean the climate of a room' => 'temperature und humidity meinen das Klima eines Raums',
    'and for the temperature of a device or system (flow, return, storage tank, freezer)' => 'und für die Temperatur eines Geräts oder einer Anlage (Vorlauf, Rücklauf, Speicher, Kühltruhe)',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
$typNamen = [];
// die Typauswahl steckt im Bearbeitungsdialog einer Listenspalte, deshalb durch das ganze Formular
array_walk_recursive($formular, static function (mixed $wert, int|string $schluessel) use (&$typNamen, &$zuletzt): void {
    if ($schluessel === 'caption') {
        $zuletzt = $wert;
    } elseif ($schluessel === 'value' && in_array($wert, ['temperature', 'humidity'], true)) {
        $typNamen[$wert] = $zuletzt;
    }
});
pruefe($typNamen === ['temperature' => 'Room temperature', 'humidity' => 'Room humidity'], 'die Typauswahl nennt beide Typen als Werte des Raums: ' . json_encode($typNamen));
pruefe(($uebersetzt['Room temperature'] ?? '') === 'Raumtemperatur' && ($uebersetzt['Room humidity'] ?? '') === 'Raumluftfeuchte', 'deutsch Raumtemperatur und Raumluftfeuchte');
$fuehler = [variable(VARIABLETYPE_FLOAT, 18.0), variable(VARIABLETYPE_FLOAT, 33.0), variable(VARIABLETYPE_FLOAT, 30.0), variable(VARIABLETYPE_FLOAT, -21.0)];
$klimaZeilen = [];
foreach (['Temperatur', 'Vorlauf', 'Rücklauf', 'Temperatur Kühltruhe'] as $nr => $name) {
    $klimaZeilen[] = ['Room' => 'Keller', 'Name' => $name, 'Aliases' => '', 'Type' => 'temperature', 'StateVariableID' => $fuehler[$nr], 'LevelVariableID' => 0, 'Invert' => false];
}
IPS_SetProperty($iid, 'Devices', json_encode($klimaZeilen));
IPS_ApplyChanges($iid);
$klimaTest = $m->RunSelfTest();
// seit Stufe 2 nennt der Satz auch den Weg über die Raumliste
$klimaSatz = 'Note: room "Keller" has 4 temperatures; the type temperature means the climate of the room. Enter the values of devices and systems (flow, storage tank, freezer) as measurement, or name the temperature of the room in the room list';
pruefe(str_contains($klimaTest, $klimaSatz), 'der Selbsttest nennt den Raum mit vier Temperaturen: ' . $klimaTest);
pruefe(($uebersetzt[str_replace(['"Keller"', ' 4 '], ['"%s"', ' %d '], $klimaSatz)] ?? '') === 'Hinweis: Raum „%s“ hat %d Temperaturen; der Typ Raumtemperatur meint das Klima des Raums. Tragen Sie die Werte von Geräten und Anlagen (Vorlauf, Speicher, Kühltruhe) als sonstigen Messwert ein, oder nennen Sie die Temperatur des Raums in der Raumliste', 'der Hinweis ist übersetzt');
pruefe(array_key_exists('Note: room "%s" has %d humidity values; the type humidity means the climate of the room. Enter other humidity values as measurement, or name the humidity of the room in the room list', $uebersetzt), 'der Hinweis zur Luftfeuchte ist übersetzt');
foreach ([1, 2, 3] as $nr) {
    $klimaZeilen[$nr]['Type'] = 'measurement';
}
IPS_SetProperty($iid, 'Devices', json_encode($klimaZeilen));
IPS_ApplyChanges($iid);
pruefe(!str_contains($m->RunSelfTest(), 'temperatures;'), 'als Messwert eingetragen entfällt der Hinweis: ' . $m->RunSelfTest());

// Raumklima Stufe 2 (Burkhard 13.11.2026): Die Raumliste nennt je Raum die Variable für Temperatur und Luftfeuchte. Die
// Suche selbst prüft check-raumklima.php am Mitschnitt; hier Formular, Referenzen, Selbsttest und eine Variable, die es
// nicht gibt (#69997, Platzhalter).
$raumSpalten = array_column(array_column(flach($formular['elements']), null, 'name')['Rooms']['columns'] ?? [], null, 'name');
pruefe(($raumSpalten['TemperatureVariableID']['edit']['type'] ?? '') === 'SelectVariable' && ($raumSpalten['HumidityVariableID']['edit']['type'] ?? '') === 'SelectVariable'
    && ($raumSpalten['TemperatureVariableID']['add'] ?? null) === 0 && ($raumSpalten['HumidityVariableID']['add'] ?? null) === 0, 'die Raumliste hat je eine Variablenspalte für Temperatur und Luftfeuchte: ' . json_encode(array_keys($raumSpalten)));
pruefe(($raumSpalten['TemperatureVariableID']['caption'] ?? '') === 'Temperature' && ($uebersetzt['Temperature'] ?? '') === 'Temperatur' && ($raumSpalten['HumidityVariableID']['caption'] ?? '') === 'Humidity', 'mit den Überschriften Temperatur und Luftfeuchte');
// Hardcopy Burkhard 13.11.2026: Die Variablenauswahl als Spalte zeigte „Kein(e)“ in jeder leeren Zelle und im Keller
// „TEMPERATURE (Hardware\Hom…“, abgeschnitten vor dem Gerät. Sichtbar ist deshalb wie in der Geräteliste ein Text, den
// das Modul füllt; die Auswahl steht nur im Dialog.
pruefe(($raumSpalten['TemperatureVariableID']['visible'] ?? true) === false && ($raumSpalten['HumidityVariableID']['visible'] ?? true) === false, 'die Variablenauswahl ist in der Liste unsichtbar');
pruefe(($raumSpalten['TemperatureLabel']['caption'] ?? '') === 'Temperature' && ($raumSpalten['HumidityLabel']['caption'] ?? '') === 'Humidity'
    && !isset($raumSpalten['TemperatureLabel']['edit']) && !isset($raumSpalten['HumidityLabel']['edit'])
    && ($raumSpalten['TemperatureLabel']['add'] ?? null) === '-' && ($raumSpalten['HumidityLabel']['add'] ?? null) === '-', 'sichtbar sind zwei Textspalten ohne Eingabe, leer mit „-“: ' . json_encode(array_keys($raumSpalten)));
$raumDialog = array_column(array_column(flach($formular['elements']), null, 'name')['Rooms']['form'] ?? [], null, 'name');
pruefe(array_keys($raumDialog) === ['Name', 'Aliases', 'Floor', 'TemperatureVariableID', 'TemperatureLabel', 'HumidityVariableID', 'HumidityLabel'], 'der Dialog einer Raumzeile: ' . json_encode(array_keys($raumDialog)));
$raumWechsel = 'HAGT_UIRoomChanged($id, $TemperatureVariableID, $HumidityVariableID);';
pruefe(($raumDialog['TemperatureVariableID']['type'] ?? '') === 'SelectVariable' && ($raumDialog['TemperatureVariableID']['onChange'] ?? '') === $raumWechsel
    && ($raumDialog['HumidityVariableID']['type'] ?? '') === 'SelectVariable' && ($raumDialog['HumidityVariableID']['onChange'] ?? '') === $raumWechsel, 'die Auswahl im Dialog zieht den Text nach');
pruefe(($raumDialog['TemperatureLabel']['visible'] ?? true) === false && ($raumDialog['HumidityLabel']['visible'] ?? true) === false, 'die Textfelder im Dialog sind unsichtbar');
foreach ([0, 1, 2, 3] as $nr) {
    $klimaZeilen[$nr]['Type'] = 'temperature';
}
IPS_SetProperty($iid, 'Devices', json_encode($klimaZeilen));
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Keller', 'Aliases' => '', 'Floor' => '', 'TemperatureVariableID' => $fuehler[0], 'HumidityVariableID' => 69997]]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'eine Raumvariable, die es nicht gibt, sperrt nichts');
$klimaText = $m->QueryState('Keller', 'temperature', '', false);
pruefe(str_starts_with($klimaText, "1 device(s) found (room=Keller, type=temperature).\nKeller | Temperatur | temperature | ") && str_ends_with($klimaText, "\n3 further temperature value(s) there are not the room temperature; ask for them with name: Vorlauf, Rücklauf, Temperatur Kühltruhe."), 'über das Modul nennt der Keller nur seine Temperatur: ' . $klimaText);
pruefe(str_starts_with($m->QueryState('Keller', 'humidity', '', false), 'No released device matches'), 'die fehlende Feuchtevariable ergibt keine Zeile: ' . $m->QueryState('Keller', 'humidity', '', false));
$klimaTest = $m->RunSelfTest();
pruefe(!str_contains($klimaTest, 'temperatures;'), 'mit Angabe am Raum entfällt der Hinweis auf die vielen Temperaturen: ' . $klimaTest);
pruefe(str_contains($klimaTest, 'Note: room "Keller": the variable for the humidity (#69997) does not exist, the entry has no effect'), 'der Selbsttest nennt die Raumvariable, die es nicht gibt: ' . $klimaTest);
pruefe(($uebersetzt['Note: room "%s": the variable for the humidity (#%d) does not exist, the entry has no effect'] ?? '') === 'Hinweis: Raum „%s“: Die Variable für die Luftfeuchte (#%d) gibt es nicht, die Angabe wirkt nicht'
    && ($uebersetzt['Note: room "%s": the variable for the temperature (#%d) does not exist, the entry has no effect'] ?? '') === 'Hinweis: Raum „%s“: Die Variable für die Temperatur (#%d) gibt es nicht, die Angabe wirkt nicht', 'beide Hinweise sind übersetzt');
pruefe(($uebersetzt['%d further temperature value(s) there are not the room temperature; ask for them with name: %s.'] ?? '') === '%d weitere Temperatur(en) dort sind nicht die Raumtemperatur; mit name abfragen: %s.'
    && ($uebersetzt['%d further humidity value(s) there are not the room humidity; ask for them with name: %s.'] ?? '') === '%d weitere Feuchtewert(e) dort sind nicht die Raumluftfeuchte; mit name abfragen: %s.'
    && ($uebersetzt['%s and %d more'] ?? '') === '%s und %d weitere', 'die Schlusszeilen sind übersetzt');
pruefe(!isset($uebersetzt['%d further temperature value(s) there are not the room temperature; ask for them with name.']), 'die alte Schlusszeile ohne Namen ist aus der locale.json entfernt');
// Ein Raum, dessen Variable in keiner Gerätezeile steht, antwortet selbst und meldet sie als Referenz
$raumFuehler = variable(VARIABLETYPE_FLOAT, 17.5);
IPS_SetProperty($iid, 'Rooms', json_encode([['Name' => 'Keller', 'Aliases' => '', 'Floor' => '', 'TemperatureVariableID' => $raumFuehler, 'HumidityVariableID' => 0]]));
IPS_ApplyChanges($iid);
pruefe(in_array($raumFuehler, $m->GetReferenceList(), true), 'die Variable des Raums ist als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
IPS_SetName($raumFuehler, 'TEMPERATURE');
$raumWerte = array_column(flach(json_decode($m->GetConfigurationForm(), true)['elements']), null, 'name')['Rooms']['values'] ?? [];
pruefe(str_starts_with((string)($raumWerte[0]['TemperatureLabel'] ?? ''), 'TEMPERATURE') && ($raumWerte[0]['HumidityLabel'] ?? '') === '-', 'das Formular füllt die Textspalten: ' . json_encode($raumWerte, JSON_UNESCAPED_UNICODE));
$m->formUpdates = [];
oderNull(static fn () => $m->UIRoomChanged($raumFuehler, 69997));
pruefe(in_array(['TemperatureLabel', 'value', $raumWerte[0]['TemperatureLabel'] ?? '?'], $m->formUpdates, true) && in_array(['HumidityLabel', 'value', '#69997 ?'], $m->formUpdates, true), 'die Wahl im Dialog setzt die Texte, eine fehlende Variable mit Fragezeichen: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$m->formUpdates = [];
oderNull(static fn () => $m->UIRoomChanged(0, 1));
pruefe(in_array(['TemperatureLabel', 'value', '-'], $m->formUpdates, true) && in_array(['HumidityLabel', 'value', '-'], $m->formUpdates, true), 'ohne Auswahl „-“: ' . json_encode($m->formUpdates));
$klimaText = $m->QueryState('Keller', 'temperature', '', false);
pruefe(str_starts_with($klimaText, "1 device(s) found (room=Keller, type=temperature).\nKeller | Temperature | temperature | ") && str_contains($klimaText, '4 further temperature value(s)'), 'der Raum antwortet ohne eigene Gerätezeile: ' . $klimaText);
foreach ([
    'The property Rooms is an optional JSON list (Name, Aliases, Floor, TemperatureVariableID, HumidityVariableID)' => 'Die Property Rooms ist eine optionale JSON-Liste (Name, Aliases, Floor, TemperatureVariableID, HumidityVariableID)',
    'type=temperature and type=humidity then return only this value for the room' => 'type=temperature und type=humidity liefern für den Raum dann nur diesen Wert',
    'the room answers even without a device row' => 'der Raum antwortet auch ohne eigene Gerätezeile',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
foreach (['EINRICHTUNG.md' => ['TemperatureVariableID', 'HumidityVariableID', 'nicht als eigene Gerätezeile'], 'EINRICHTUNG.en.md' => ['TemperatureVariableID', 'HumidityVariableID', 'not as a device row of its own']] as $klimaDatei => $klimaMuster) {
    $klimaAuftrag = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $klimaDatei));
    foreach ($klimaMuster as $muss) {
        pruefe(str_contains($klimaAuftrag, $muss), $klimaDatei . ' nennt ' . $muss);
    }
}

// Raumklima Stufe 3 (Burkhard 13.11.2026): die Innentemperatur als Fähigkeit von Schalter, Steckdose und Gerät
// (Kühlschrank, Kühltruhe). Zustandstext und Karte prüft check-innentemperatur.php am Mitschnitt; hier Dialog, Liste,
// Hinweistext, Referenz und die Zeile über das Modul, mit Platzhaltervariablen des Stubs.
$innenDialog = static fn (string $typ): array => array_column(flach(json_decode($m->UIDeviceForm($typ, '', 0), true)), null, 'name');
foreach (['switch', 'socket', 'appliance'] as $typ) {
    $feld = $innenDialog($typ)['InsideVariableID'] ?? [];
    pruefe(($feld['visible'] ?? null) === true && ($feld['caption'] ?? '') === 'Inside temperature' && ($feld['type'] ?? '') === 'SelectVariable', 'Dialog ' . $typ . ' zeigt die Innentemperatur: ' . json_encode($feld));
}
pruefe(($innenDialog('light')['InsideVariableID']['visible'] ?? null) === false && ($innenDialog('thermostat')['InsideVariableID']['visible'] ?? null) === false, 'bei Licht und Thermostat bleibt das Feld unsichtbar');
pruefe(str_ends_with((string)($innenDialog('switch')['InsideVariableID']['onChange'] ?? ''), '$Valve3VariableID, $ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);') && ($innenDialog('switch')['InsideLabel']['visible'] ?? null) === false, 'die Auswahl ruft die Dialogfunktion mit dem neuen Parameter, der Text dazu ist unsichtbar');
$innenSpalten = array_column(array_column(flach($formular['elements']), null, 'name')['Devices']['columns'] ?? [], null, 'name');
pruefe(($innenSpalten['InsideVariableID']['visible'] ?? true) === false && ($innenSpalten['InsideVariableID']['edit']['type'] ?? '') === 'SelectVariable' && ($innenSpalten['InsideLabel']['visible'] ?? true) === false, 'die Geräteliste speichert das Feld in einer unsichtbaren Spalte');
pruefe(($uebersetzt['Inside temperature'] ?? '') === 'Innentemperatur' && ($uebersetzt['inside %s'] ?? '') === 'innen %s', 'Innentemperatur und „innen“ sind übersetzt');
$innenFuehler = variable(VARIABLETYPE_FLOAT, -19.0);
IPS_SetName($innenFuehler, 'Temperatur');
$innenSchalter = variable(VARIABLETYPE_BOOLEAN, true);
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged(Type: 'switch', StateVariableID: $innenSchalter, LevelVariableID: 0, InsideVariableID: $innenFuehler));
$innenText = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'InsideLabel' && $u[1] === 'value'))[0][2] ?? null;
pruefe(is_string($innenText) && str_starts_with($innenText, 'Temperatur'), 'die Wahl im Dialog setzt den Text zur Innentemperatur: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
IPS_SetProperty($iid, 'Rooms', '[]');
IPS_SetProperty($iid, 'Devices', json_encode([['Room' => 'Keller', 'Name' => 'Kühltruhe', 'Aliases' => '', 'Type' => 'switch', 'StateVariableID' => $innenSchalter, 'LevelVariableID' => 0, 'Invert' => false, 'ReadOnly' => true, 'InsideVariableID' => $innenFuehler]]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && in_array($innenFuehler, $m->GetReferenceList(), true), 'aktiv, der Fühler ist als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
$innenZeile = $m->QueryState('Keller', '', 'Kühltruhe', false);
pruefe(str_contains($innenZeile, 'Keller | Kühltruhe | switch | on (inside ') && str_ends_with($innenZeile, ')'), 'über das Modul nennt die Kühltruhe ihre Innentemperatur: ' . $innenZeile);
foreach ([
    'A switch, socket or appliance can also have InsideVariableID, the temperature inside the device (fridge, freezer)' => 'Schalter, Steckdose und Gerät können auch InsideVariableID haben, die Temperatur im Gerät (Kühlschrank, Kühltruhe)',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
foreach (['EINRICHTUNG.md' => ['InsideVariableID', 'Fühler in einem Kühlgerät'], 'EINRICHTUNG.en.md' => ['InsideVariableID', 'sensor inside a fridge or freezer']] as $innenDatei => $innenMuster) {
    $innenAuftrag = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $innenDatei));
    foreach ($innenMuster as $muss) {
        pruefe(str_contains($innenAuftrag, $muss), $innenDatei . ' nennt ' . $muss);
    }
}

// Klimagerät mit eigener Ein-Aus-Variable (B116, 15.11.2026). Zustand, Schalten, Zeitleiste und Karte prüft
// check-klima-ein-aus.php am Mitschnitt; hier Dialog, Liste, Hinweistext, Referenz, Selbsttest und die Zeile über das
// Modul, mit Platzhaltervariablen des Stubs.
$schaltFeld = $innenDialog('thermostat')['SwitchVariableID'] ?? [];
pruefe(($schaltFeld['visible'] ?? null) === true && ($schaltFeld['caption'] ?? '') === 'On/off' && ($schaltFeld['type'] ?? '') === 'SelectVariable', 'Dialog des Thermostats zeigt Ein/Aus: ' . json_encode($schaltFeld));
pruefe(($innenDialog('light')['SwitchVariableID']['visible'] ?? null) === false && ($innenDialog('switch')['SwitchVariableID']['visible'] ?? null) === false, 'bei Licht und Schalter bleibt das Feld unsichtbar');
pruefe(str_ends_with((string)($schaltFeld['onChange'] ?? ''), '$ImageMediaID, $InsideVariableID, $SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);') && ($innenDialog('thermostat')['SwitchLabel']['visible'] ?? null) === false, 'die Auswahl ruft die Dialogfunktion mit dem neuen Parameter, der Text dazu ist unsichtbar');
$schaltSpalten = array_column(array_column(flach($formular['elements']), null, 'name')['Devices']['columns'] ?? [], null, 'name');
pruefe(($schaltSpalten['SwitchVariableID']['visible'] ?? true) === false && ($schaltSpalten['SwitchVariableID']['edit']['type'] ?? '') === 'SelectVariable' && ($schaltSpalten['SwitchLabel']['visible'] ?? true) === false, 'die Geräteliste speichert Ein/Aus in einer unsichtbaren Spalte');
pruefe(($uebersetzt['on/off'] ?? '') === 'Ein/Aus' && ($uebersetzt['%d on/off timeline(s).'] ?? '') !== '' && ($uebersetzt['%d device(s) are switched off and stay off (%s). Switch one on with command=on and its name.'] ?? '') !== '', 'die neuen Texte sind übersetzt');
$schaltBetrieb = variable(VARIABLETYPE_BOOLEAN, false);
IPS_SetName($schaltBetrieb, 'Betrieb');
$schaltSoll = variable(VARIABLETYPE_FLOAT, 24.0);
$schaltArt = variable(VARIABLETYPE_INTEGER, 3);
IPS_CreateVariableProfile('HomeAgentTest.Betriebsart', VARIABLETYPE_INTEGER);
IPS_SetVariableProfileAssociation('HomeAgentTest.Betriebsart', 2, 'Kühlen', '', -1);
IPS_SetVariableProfileAssociation('HomeAgentTest.Betriebsart', 3, 'Heizen', '', -1);
IPS_SetVariableCustomProfile($schaltArt, 'HomeAgentTest.Betriebsart');
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged(Type: 'thermostat', StateVariableID: 0, LevelVariableID: 0, SetpointVariableID: $schaltSoll, SwitchVariableID: $schaltBetrieb));
$schaltText = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'SwitchLabel' && $u[1] === 'value'))[0][2] ?? null;
pruefe(is_string($schaltText) && str_starts_with($schaltText, 'Betrieb'), 'die Wahl im Dialog setzt den Text zu Ein/Aus: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$schaltZeile = ['Room' => 'Büro', 'Name' => 'Klimaanlage', 'Aliases' => '', 'Type' => 'thermostat', 'StateVariableID' => 0, 'LevelVariableID' => 0, 'Invert' => false, 'ReadOnly' => true, 'SetpointVariableID' => $schaltSoll, 'ModeVariableID' => $schaltArt];
IPS_SetProperty($iid, 'Devices', json_encode([$schaltZeile + ['SwitchVariableID' => $schaltBetrieb]]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && in_array($schaltBetrieb, $m->GetReferenceList(), true), 'aktiv, die Ein-Aus-Variable ist als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
$schaltAntwort = $m->QueryState('Büro', '', 'Klimaanlage', false);
pruefe(str_contains($schaltAntwort, 'Büro | Klimaanlage | thermostat | off (setpoint ') && !str_contains($schaltAntwort, 'Heizen'), 'über das Modul ist das ausgeschaltete Klimagerät aus: ' . $schaltAntwort);
pruefe(!str_contains($m->RunSelfTest(), 'has a mode without "off"'), 'Selbsttest mit Ein-Aus-Variable: kein Hinweis: ' . $m->RunSelfTest());
// Code-Review 15.11.2026, Befund 6: Die Beschreibung von command nennt die Regel für on, sonst braucht das Modell eine
// zweite Runde (über Home Assistant erreicht nur die Werkzeugbeschreibung das Modell).
$schaltSchema = static function () use ($m): string {
    $werkzeuge = array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(), $m, HomeAgent::class)()), true), null, 'name');
    return (string)($werkzeuge['set_state']['inputSchema']['properties']['command']['description'] ?? '');
};
IPS_SetProperty($iid, 'Devices', json_encode([['ReadOnly' => false] + $schaltZeile + ['SwitchVariableID' => $schaltBetrieb]]));
IPS_ApplyChanges($iid);
// Nachreview von af87f1c (25.11.2026), Befund 4: „only with its name“ stimmte nicht, type=thermostat schaltet es auch ein
pruefe(str_contains($schaltSchema(), 'on switches an air conditioner on only with its name or type=thermostat') && !str_contains($schaltSchema(), 'special setpoint'),
    'command nennt die Regel für das Einschalten eines Klimageräts mit beiden Wegen: ' . $schaltSchema());
// Nachreview 15.11.2026, Befund 2: Neben einem Klimagerät mit Ein-Aus-Variable schaltet on mit type=thermostat auch
// dieses ein; die Beschreibung des Sonder-Sollwerts sagt es. Das Thermostat „Heizung“ von oben trägt 30,5 „On“.
$schaltHeizung = ['Room' => 'Gast', 'Name' => 'Heizung', 'Aliases' => '', 'Type' => 'thermostat', 'StateVariableID' => $ist, 'SetpointVariableID' => $soll, 'Invert' => false];
IPS_SetProperty($iid, 'Devices', json_encode([$schaltHeizung]));
IPS_ApplyChanges($iid);
pruefe(str_contains($schaltSchema(), 'special setpoint On/Off, only with type=thermostat or its name') && !str_contains($schaltSchema(), 'air conditioner'), 'nur Sonder-Sollwert: Beschreibung wie bisher (schon vorher richtig): ' . $schaltSchema());
IPS_SetProperty($iid, 'Devices', json_encode([['ReadOnly' => false] + $schaltZeile + ['SwitchVariableID' => $schaltBetrieb], $schaltHeizung]));
IPS_ApplyChanges($iid);
// Nachreview von af87f1c, Befund 4: Die Warnung stand hinter „on … only with its name“ und widersprach ihm. Jetzt steht beim
// Klimagerät, dass type=thermostat auch Heizkörper auf „On“ stellt; kein Satzteil sagt mehr „nur mit Namen“ allein.
pruefe(str_contains($schaltSchema(), 'on switches an air conditioner on only with its name or type=thermostat; prefer the name, type=thermostat also sets radiator thermostats to their special setpoint On')
    && str_contains($schaltSchema(), 'special setpoint On/Off, only with type=thermostat or its name')
    && preg_match('/only with its name(?! or type=thermostat)/', $schaltSchema()) === 0,
    'Sonder-Sollwert neben Klimagerät: die Beschreibung widerspricht sich nicht und rät zum Namen: ' . $schaltSchema());
IPS_SetProperty($iid, 'Devices', json_encode([['ReadOnly' => false] + $schaltZeile]));
IPS_ApplyChanges($iid);
pruefe(!str_contains($schaltSchema(), 'air conditioner'), 'ohne Ein-Aus-Variable steht die Regel nicht in command (schon vorher richtig): ' . $schaltSchema());
IPS_SetProperty($iid, 'Devices', json_encode([$schaltZeile]));
IPS_ApplyChanges($iid);
pruefe(str_contains($m->RunSelfTest(), 'Note: Klimaanlage (Büro) has a mode without "off" and no on/off variable'), 'Selbsttest nennt die Betriebsart ohne „Aus“ und ohne Ein-Aus-Variable: ' . $m->RunSelfTest());
pruefe(str_contains($klimaHinweis, 'A thermostat can also have SwitchVariableID, the on/off variable of an air conditioner whose module keeps on/off apart from the mode'), 'Hinweistext nennt SwitchVariableID');
pruefe(str_contains($klimaHinweisDe, 'Ein Thermostat kann auch SwitchVariableID haben, die Ein-Aus-Variable eines Klimageräts, dessen Modul an/aus von der Betriebsart trennt'), 'Hinweistext deutsch nennt SwitchVariableID');
foreach (['EINRICHTUNG.md' => ['SwitchVariableID', 'eigene Variable für an/aus'], 'EINRICHTUNG.en.md' => ['SwitchVariableID', 'variable of its own for on/off']] as $schaltDatei => $schaltMuster) {
    $schaltAuftrag = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $schaltDatei));
    foreach ($schaltMuster as $muss) {
        pruefe(str_contains($schaltAuftrag, $muss), $schaltDatei . ' nennt ' . $muss);
    }
}
// Hausgeräte mit Betriebsstatus (B117 Stufe 0, 25.11.2026). Zeile, aktiv, off und Zeitleiste prüft check-hausgeraete.php
// am Mitschnitt; hier Dialog, Liste, Hinweistext, Referenz und Einrichtungsauftrag, mit Platzhaltervariablen des Stubs.
foreach (['OperationVariableID' => 'Operating state', 'RemainingVariableID' => 'Remaining time'] as $betriebName => $betriebText) {
    $betriebFeld = $innenDialog('appliance')[$betriebName] ?? [];
    pruefe(($betriebFeld['visible'] ?? null) === true && ($betriebFeld['caption'] ?? '') === $betriebText && ($betriebFeld['type'] ?? '') === 'SelectVariable'
        && str_ends_with((string)($betriebFeld['onChange'] ?? ''), '$SwitchVariableID, $OperationVariableID, $RemainingVariableID, $SlatsVariableID);'), 'Dialog des Hausgeräts zeigt ' . $betriebName . ': ' . json_encode($betriebFeld));
    pruefe(($innenDialog('switch')[$betriebName]['visible'] ?? null) === false && ($innenDialog('thermostat')[$betriebName]['visible'] ?? null) === false, 'bei Schalter und Thermostat bleibt ' . $betriebName . ' unsichtbar');
    $betriebLabel = str_replace('VariableID', 'Label', $betriebName);
    pruefe(($innenSpalten[$betriebName]['visible'] ?? true) === false && ($innenSpalten[$betriebName]['edit']['type'] ?? '') === 'SelectVariable' && ($innenSpalten[$betriebLabel]['visible'] ?? true) === false,
        'die Geräteliste speichert ' . $betriebName . ' in einer unsichtbaren Spalte');
}
pruefe(($uebersetzt['Operating state'] ?? '') === 'Betriebsstatus' && ($uebersetzt['Remaining time'] ?? '') === 'Restlaufzeit' && ($uebersetzt['%s left'] ?? '') === 'noch %s', 'die neuen Texte sind übersetzt');
$betriebStatus = variable(VARIABLETYPE_STRING, 'BSH.Common.EnumType.OperationState.Run');
IPS_SetName($betriebStatus, 'Betriebsstatus');
$betriebRest = variable(VARIABLETYPE_INTEGER, 600);
$betriebSteckdose = variable(VARIABLETYPE_BOOLEAN, true);
$betriebLeistung = variable(VARIABLETYPE_FLOAT, 2000.0);
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged(Type: 'appliance', StateVariableID: $betriebSteckdose, LevelVariableID: 0, PowerVariableID: $betriebLeistung, OperationVariableID: $betriebStatus, RemainingVariableID: $betriebRest));
$betriebText = array_values(array_filter($m->formUpdates, static fn (array $u): bool => $u[0] === 'OperationLabel' && $u[1] === 'value'))[0][2] ?? null;
pruefe(is_string($betriebText) && str_starts_with($betriebText, 'Betriebsstatus'), 'die Wahl im Dialog setzt den Text zum Betriebsstatus: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
IPS_SetProperty($iid, 'Devices', json_encode([['Room' => 'Keller', 'Name' => 'Waschmaschine', 'Aliases' => '', 'Type' => 'appliance', 'StateVariableID' => $betriebSteckdose, 'LevelVariableID' => 0,
    'PowerVariableID' => $betriebLeistung, 'Invert' => false, 'ReadOnly' => false, 'OperationVariableID' => $betriebStatus, 'RemainingVariableID' => $betriebRest]]));
IPS_ApplyChanges($iid);
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE && in_array($betriebStatus, $m->GetReferenceList(), true) && in_array($betriebRest, $m->GetReferenceList(), true),
    'aktiv, Betriebsstatus und Restlaufzeit sind als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
pruefe(str_contains($m->QueryState('Keller', '', 'Waschmaschine', false), '| Waschmaschine | appliance | on, '), 'über das Modul nennt die Zeile den Betriebsstatus: ' . $m->QueryState('Keller', '', 'Waschmaschine', false));
foreach ([
    'An appliance can also have OperationVariableID (operating state, e.g. Home Connect) and RemainingVariableID (remaining time)' => 'Ein Gerät kann auch OperationVariableID (Betriebsstatus, etwa Home Connect) und RemainingVariableID (Restlaufzeit) haben',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
foreach (['EINRICHTUNG.md' => ['OperationVariableID', 'RemainingVariableID', 'Betriebsstatus'], 'EINRICHTUNG.en.md' => ['OperationVariableID', 'RemainingVariableID', 'operating state']] as $betriebDatei => $betriebMuster) {
    $betriebAuftrag = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $betriebDatei));
    foreach ($betriebMuster as $muss) {
        pruefe(str_contains($betriebAuftrag, $muss), $betriebDatei . ' nennt ' . $muss);
    }
}
// Preisvorschau (B118, 05.12.2026). Die Antworten prüft check-preisvorschau.php am Mitschnitt; hier Formular, Hinweistext,
// Export, Werkzeugliste, Referenz, Selbsttest und der Weg über das Modul. Die Listen stammen aus demselben Mitschnitt.
$vorschauMitschnitt = json_decode((string)file_get_contents(__DIR__ . '/fixtures/nuc_2026-12-05_preisvorschau.json'), true, 512, JSON_THROW_ON_ERROR);
$vorschauFeld = array_values(array_filter(flach($formular['elements']), static fn (array $e): bool => ($e['name'] ?? '') === 'PriceForecastVariableID'))[0] ?? [];
pruefe(($vorschauFeld['type'] ?? '') === 'SelectVariable' && ($vorschauFeld['caption'] ?? '') === 'Price forecast' && ($vorschauFeld['validVariableTypes'] ?? null) === [3],
    'das Formular hat die Preisvorschau als Auswahl einer Textvariable: ' . json_encode($vorschauFeld));
pruefe(($uebersetzt['Price forecast'] ?? '') === 'Preisvorschau', 'das Feld ist übersetzt');
foreach ([
    'PriceForecastVariableID (optional, a string variable with the coming prices as a JSON list, each entry with start and end as Unix time and price in the unit of PriceVariableID, as the Tibber module writes it; then get_state with type=price gives the coming prices, with hours the cheapest window)'
        => 'PriceForecastVariableID (optional, eine Textvariable mit den kommenden Preisen als JSON-Liste, je Eintrag start und end als Unix-Zeit und price in der Einheit von PriceVariableID, wie das Tibber-Modul sie schreibt; dann nennt get_state mit type=price die kommenden Preise, mit hours das günstigste Fenster)',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
foreach (['EINRICHTUNG.md' => ['PriceForecastVariableID', 'Preisvorschau'], 'EINRICHTUNG.en.md' => ['PriceForecastVariableID', 'price forecast']] as $vorschauDatei => $vorschauMuster) {
    $vorschauAuftrag = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $vorschauDatei));
    foreach ($vorschauMuster as $muss) {
        pruefe(str_contains($vorschauAuftrag, $muss), $vorschauDatei . ' nennt ' . $muss);
    }
}
// Fahrstatus und Stopp im Hinweistext (einfachich PN t/145179 #2, 09.12.2026): Sein Assistent fand MovingVariableID nur als
// Feldname im Formular und wusste nicht, ob Homematic IP ACTIVITY_STATE passt. Die Wertelisten stammen von der Zentrale
// (getParamsetDescription am Rollladenkanal, 09.12.2026): PROCESS STABLE 0, NOT_STABLE 1; ACTIVITY_STATE UNKNOWN 0, UP 1,
// DOWN 2, STABLE 3.
foreach ([
    'A blind and a window with a drive can also have MovingVariableID (optional, only read, needs no action; it tells whether the device is moving right now; false, 0 or one of the texts stop, stopped and idle mean it stands still, every other value means it is moving; Homematic WORKING, Homematic IP PROCESS and the run status of the Velux KLF200 fit, Homematic IP ACTIVITY_STATE does not, it is 3 at rest; if no variable fits, the field stays empty)'
        => 'Ein Rollladen und ein Fenster mit Antrieb können dazu MovingVariableID haben (optional, wird nur gelesen und braucht keine Aktion; sie sagt, ob das Gerät gerade fährt; false, 0 oder einer der Texte stop, stopped und idle heißen, dass es steht, jeder andere Wert, dass es fährt; es passen Homematic WORKING, Homematic IP PROCESS und der Laufstatus des Velux KLF200, nicht Homematic IP ACTIVITY_STATE, das im Stillstand auf 3 steht; passt keine Variable, bleibt das Feld leer)',
    'StopVariableID (optional, a variable that halts the travel, a boolean with an action or a selection with the entry Stop; Homematic and Velux KLF200 devices are stopped without it)'
        => 'StopVariableID (optional, eine Variable, die die Fahrt anhält, also ein Wahrheitswert mit Aktion oder eine Auswahl mit dem Eintrag Stop; Homematic- und Velux-KLF200-Geräte hält das Modul auch ohne sie an)',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
// Abschluss des Prompttests (einfachich PN t/145179 #2 und #10, 09. und 10.12.2026, Codex an einer Anlage mit 1700 Instanzen
// und 6500 Variablen): „nicht gesetzt“ stand nur bei den Geräten, und wie ein Netzzähler mit zwei Tarifregistern (HT, NT)
// in die Bilanz gehört, stand nirgends.
foreach ([
    'Every variable field works that way, also in Rooms and Sources and in the properties PriceVariableID and PriceForecastVariableID: 0 or 1 means not set, a missing key in a list counts as 0.'
        => 'So ist es bei jedem Variablenfeld, auch in Rooms und Sources und bei den Properties PriceVariableID und PriceForecastVariableID: 0 oder 1 bedeutet nicht gesetzt, ein fehlender Schlüssel in einer Liste zählt als 0.',
    'Rows of the same type add up; a grid meter with two tariff registers (HT and NT) gets one grid row per register.'
        => 'Zeilen derselben Art zählen zusammen; ein Netzzähler mit zwei Tarifregistern (HT und NT) bekommt je Register eine Zeile grid.',
] as $en => $de) {
    pruefe(str_contains($klimaHinweis, $en), 'Hinweistext nennt: ' . $en);
    pruefe(str_contains($klimaHinweisDe, $de), 'Hinweistext deutsch nennt: ' . $de);
}
// Derselbe Prompttest, Stellen des Auftrags: Alexa führte eine Steckdose als „Fernseher“, ein vorhandener Name widersprach
// dem Objektpfad seiner Variable, mehrere Kanäle schalteten denselben Verbraucher, drei Rollladenaktoren lieferten Soll-
// und Istposition getrennt, und nach einem Selbsttest mit OK und Hinweisen war unklar, ob der Assistent anhalten soll.
foreach ([
    'EINRICHTUNG.md' => [
        'Der Name aus Alexa ist nur ein Anhalt', 'eine Schaltsteckdose bleibt socket', 'Je Verbraucher eine Zeile',
        'nimm den ersten mit Aktion', '„Test“ im Namen entscheidet das nicht', 'zwei Tarifregister (HT und NT)',
        'einen zweiten Zähler derselben Messstelle', 'Soll- und Istposition getrennt', 'Widerspricht der Name eines vorhandenen Eintrags',
        'Hinweise halten dich nicht auf', 'nur bei einem Fehler hältst du an',
    ],
    'EINRICHTUNG.en.md' => [
        'The name from Alexa is only a clue', 'a switched socket stays socket', 'One row per consumer',
        'take the first one with an action', '"Test" in the name does not decide that', 'two tariff registers (HT and NT)',
        'a second meter of the same metering point', 'target and actual position separately', 'If the name of an existing entry contradicts',
        'Notes do not stop you', 'only an error makes you stop',
    ],
] as $abschlussDatei => $abschlussMuster) {
    $abschlussAuftrag = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $abschlussDatei));
    foreach ($abschlussMuster as $muss) {
        pruefe(str_contains($abschlussAuftrag, $muss), $abschlussDatei . ' nennt ' . $muss);
    }
}
// Die Anmeldung per OAuth mit ChatGPT hat ein Anwender bestätigt (Forum t/144611 #92, 09.12.2026, 1.6 build 322).
foreach ([
    'README.md'    => ['erprobt sind die Claude-App und ChatGPT', 'mit ChatGPT noch nicht erprobt'],
    'README.en.md' => ['the Claude app and ChatGPT have been tried', 'not been tried with ChatGPT yet'],
] as $erprobtDatei => [$erprobtNeu, $erprobtAlt]) {
    $erprobtText = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $erprobtDatei));
    pruefe(str_contains($erprobtText, $erprobtNeu), $erprobtDatei . ' nennt ' . $erprobtNeu);
    pruefe(!str_contains($erprobtText, $erprobtAlt), $erprobtDatei . ' enthält nicht mehr: ' . $erprobtAlt);
}
// ChatGPT zeigt Karten und Diagramme samt Bedienung (Forum t/144611 #94, 11.12.2026), und seine Anmeldeseite nennt
// chatgpt.com; „etwas anderes als claude.ai“ hieße dort fälschlich ablehnen.
foreach ([
    'README.md' => [
        ['(claude.ai bei der Claude-App, chatgpt.com bei ChatGPT), klicken Sie auf **Ablehnen**', 'In der Claude-App und in ChatGPT zeichnet das Modul', 'zeigen die Claude-App und ChatGPT die Geräte als Karten', '(#diagramme-gerätekarten-und-vorlagen)', 'Erprobt sind Claude Code, Home Assistant, die Claude-App und ChatGPT'],
        ['etwas anderes als claude.ai', 'Andere Assistenten sehen das Werkzeug dafür nicht', 'Vorlagen in der Claude-App'],
    ],
    'README.en.md' => [
        ['(claude.ai for the Claude app, chatgpt.com for ChatGPT), click **Deny**', 'In the Claude app and in ChatGPT the module draws', 'the Claude app and ChatGPT show the devices as cards', '(#charts-device-cards-and-templates)', 'Claude Code, Home Assistant, the Claude app and ChatGPT have been tried'],
        ['anything other than claude.ai', 'Other assistants do not see the tool for it', 'templates in the Claude app'],
    ],
] as $kartenDatei => [$kartenNeu, $kartenAlt]) {
    $kartenText = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $kartenDatei));
    foreach ($kartenNeu as $muss) {
        pruefe(str_contains($kartenText, $muss), $kartenDatei . ' nennt ' . $muss);
    }
    foreach ($kartenAlt as $darfNicht) {
        pruefe(!str_contains($kartenText, $darfNicht), $kartenDatei . ' enthält nicht mehr: ' . $darfNicht);
    }
}
// Einrichtung in ChatGPT, Schritte eines Anwenders (Forum t/144611 #98, 20.12.2026); die Scopes müssen die des Moduls sein.
foreach ([
    'README.md'    => ['### ChatGPT verbinden', '(#chatgpt-verbinden)', 'https://chatgpt.com/plugins', 'Benutzerdefinierten MCP-Server hinzufügen', 'Metadatendokument für die Client-Kennung (CIMD)', '`mcp` und `offline_access`', 'Der Sprachdialog der iPhone-App ist mit Pro erprobt'],
    'README.en.md' => ['### Connecting ChatGPT', '(#connecting-chatgpt)', 'https://chatgpt.com/plugins', 'Add custom MCP server', 'Client ID Metadata Document (CIMD)', '`mcp` and `offline_access`', 'The voice dialogue of the iPhone app has been tried with Pro'],
] as $gptDatei => $gptMuster) {
    $gptText = (string)preg_replace('/\s+/', ' ', (string)file_get_contents(dirname(__DIR__) . '/' . $gptDatei));
    foreach ($gptMuster as $muss) {
        pruefe(str_contains($gptText, $muss), $gptDatei . ' nennt ' . $muss);
    }
}
$vorschauWerkzeuge = static fn (): array => array_column(json_decode((string)json_encode(\Closure::bind(fn () => $this->tools(null, false), $m, HomeAgent::class)()), true), null, 'name');
$vorschauSchema = static fn (): array => $vorschauWerkzeuge()['get_state']['inputSchema']['properties'];
// Im roten Lauf gibt es die Property noch nicht; der Kernel-Stub wirft dann eine Exception
$vorschauSetzen = static function (int $wert) use ($iid): void {
    try {
        IPS_SetProperty($iid, 'PriceForecastVariableID', $wert);
    } catch (Throwable) {
    }
};
$vorschauPreis = variable(VARIABLETYPE_FLOAT, (float)$vorschauMitschnitt['variablen']['37532']['wert']);
IPS_SetName($vorschauPreis, 'Aktueller Preis');
// Abgelaufen ist die alte Liste des Mitschnitts (zuletzt geschrieben am 21.09.2025)
$vorschauListe = variable(VARIABLETYPE_STRING, (string)$vorschauMitschnitt['variablen']['10253']['wert']);
IPS_SetName($vorschauListe, 'Preisvorschaudaten');
// Ihr letzter echter Eintrag endet am 22.09.2025 um 00:00 Ortszeit des nuc; dieser Test läuft in der Zeitzone des Rechners
$vorschauEnde = date('Y-m-d H:i', (int)strtotime('2025-09-22 00:00:00 Europe/Berlin'));
IPS_SetProperty($iid, 'PriceVariableID', $vorschauPreis);
IPS_ApplyChanges($iid);
pruefe(!in_array('price', $vorschauSchema()['type']['enum'], true) && !isset($vorschauSchema()['hours']) && !str_contains($vorschauWerkzeuge()['get_state']['description'], 'type=price'),
    'ohne Preisvorschau nennt get_state weder type=price noch hours');
$vorschauSetzen($vorschauListe);
IPS_ApplyChanges($iid);
pruefe(array_key_exists('PriceForecastVariableID', json_decode($m->ExportConfiguration(), true)), 'der Export nennt die Preisvorschau');
pruefe(in_array($vorschauListe, $m->GetReferenceList(), true) && in_array($vorschauPreis, $m->GetReferenceList(), true),
    'Liste und Strompreis sind als Referenz gemeldet, auch ohne Energiebilanz: ' . json_encode($m->GetReferenceList()));
// Der Strompreis trägt noch keine Einheit: keine Preise, kein Typ, der Selbsttest sagt es
$vorschauTest = $m->RunSelfTest();
pruefe(str_contains($vorschauTest, 'Note: the price forecast Preisvorschaudaten (#' . $vorschauListe . ') has no unit, it takes it from the electricity price, whose presentation or profile needs ct/kWh or €/kWh as suffix'),
    'Selbsttest: Strompreis ohne Einheit: ' . $vorschauTest);
pruefe(!in_array('price', $vorschauSchema()['type']['enum'], true) && !isset($vorschauSchema()['hours']), 'ohne Einheit kein type=price');
// Wie am nuc: der Strompreis in „Cent“
IPS_CreateVariableProfile('HomeAgentTest.Cent', VARIABLETYPE_FLOAT);
IPS_SetVariableProfileText('HomeAgentTest.Cent', '', ' ' . $vorschauMitschnitt['variablen']['37532']['einheit']);
IPS_SetVariableCustomProfile($vorschauPreis, 'HomeAgentTest.Cent');
pruefe(in_array('price', $vorschauSchema()['type']['enum'], true) && ($vorschauSchema()['hours']['type'] ?? '') === 'number', 'mit Einheit bietet get_state type=price und hours an: ' . json_encode($vorschauSchema()['hours'] ?? null));
pruefe(str_contains($vorschauSchema()['type']['description'], 'price is not a device type: the coming electricity prices per hour from now')
    && str_contains($vorschauWerkzeuge()['get_state']['description'], '"When is electricity cheapest tomorrow?" → type=price.')
    && str_contains($vorschauWerkzeuge()['get_state']['description'], 'type=price, hours=3'), 'die Beschreibungen nennen den Weg: ' . $vorschauSchema()['type']['description']);
$vorschauTest = $m->RunSelfTest();
pruefe(str_contains($vorschauTest, 'Note: the price forecast Preisvorschaudaten (#' . $vorschauListe . ') holds no coming prices, its last entry ended ' . $vorschauEnde) && !str_contains($vorschauTest, 'has no unit'),
    'Selbsttest: abgelaufene Liste: ' . $vorschauTest);
pruefe($m->QueryState('', 'price', '', false) === 'The price forecast holds no coming prices; its last entry ended ' . $vorschauEnde . '.','über das Modul: die Absage der abgelaufenen Liste: ' . $m->QueryState('', 'price', '', false));
// Eine Zahl statt einer Liste (der aktuelle Preis selbst)
$vorschauSetzen($vorschauPreis);
IPS_ApplyChanges($iid);
$vorschauTest = $m->RunSelfTest();
pruefe(str_contains($vorschauTest, 'Note: the price forecast Aktueller Preis (#' . $vorschauPreis . ') holds no list of prices; it needs a string variable with a JSON list whose entries have start, end and price'),
    'Selbsttest: keine Liste: ' . $vorschauTest);
// Die Stundenliste des Mitschnitts, um ganze Stunden verschoben, sodass sie wie am nuc mit der laufenden Stunde beginnt:
// Die Uhr des Kernel-Stubs lässt sich nicht stellen. Preise und Aufbau bleiben die des Mitschnitts.
$vorschauEintraege = json_decode((string)$vorschauMitschnitt['variablen']['58189']['wert'], true, 512, JSON_THROW_ON_ERROR);
$vorschauVersatz = (time() - time() % 3600) - (int)$vorschauEintraege[0]['start'];
SetValue($vorschauListe, json_encode(array_map(static fn (array $e): array => ['start' => $e['start'] + $vorschauVersatz, 'end' => $e['end'] + $vorschauVersatz] + $e, $vorschauEintraege)));
$vorschauSetzen($vorschauListe);
IPS_ApplyChanges($iid);
$vorschauTest = $m->RunSelfTest();
pruefe(!str_contains($vorschauTest, 'price forecast'), 'Selbsttest mit laufender Liste: kein Hinweis: ' . $vorschauTest);
$vorschauAntwort = $m->QueryState('', 'price', '', false);
pruefe(str_starts_with($vorschauAntwort, 'Electricity price for 15 hour(s) from ' . date('Y-m-d H:00') . ' to ') && str_contains($vorschauAntwort, ', in ct/kWh, now 51.3.'), 'über das Modul: die kommenden Preise: ' . mb_substr($vorschauAntwort, 0, 160));
// Als Werkzeugaufruf mit hours: Die Antwort nennt das Fenster und endet mit Datum und Uhrzeit
$vorschauAufruf = oderNull(static fn () => \Closure::bind(fn () => $this->callTool('get_state', ['type' => 'price', 'hours' => 3], null), $m, HomeAgent::class)());
pruefe(is_array($vorschauAufruf) && ($vorschauAufruf['isError'] ?? true) === false && str_contains((string)($vorschauAufruf['text'] ?? ''), 'Cheapest 3 hour(s): ') && str_contains((string)($vorschauAufruf['text'] ?? ''), date('Y-m-d')),
    'get_state mit type=price und hours=3 über das Modul: ' . mb_substr(json_encode($vorschauAufruf, JSON_UNESCAPED_UNICODE), 0, 300));
IPS_SetProperty($iid, 'PriceVariableID', 0);
$vorschauSetzen(0);
IPS_ApplyChanges($iid);

// Lamellen am Rollladen (B122, 27.12.2026). Antworten, Reihenfolge und Karte prüft check-lamellen.php; hier Dialog, Liste,
// Werkzeugschema, Referenz, Selbsttest, Hinweistext und Einrichtungsauftrag, mit Platzhaltervariablen des Stubs.
$lamellenFeld = $innenDialog('blind')['SlatsVariableID'] ?? [];
pruefe(($lamellenFeld['visible'] ?? null) === true && ($lamellenFeld['caption'] ?? '') === 'Slats' && ($lamellenFeld['type'] ?? '') === 'SelectVariable', 'Dialog des Rollladens zeigt die Lamellen: ' . json_encode($lamellenFeld));
pruefe(($innenDialog('blind')['SlatsInvert']['visible'] ?? null) === true && ($innenDialog('blind')['SlatsInvert']['caption'] ?? '') === 'Reverse slats (if 0 % and 100 % are swapped)', 'dazu ein eigener Haken für ihre Richtung');
pruefe(($innenDialog('window')['SlatsVariableID']['visible'] ?? null) === false && ($innenDialog('window')['SlatsInvert']['visible'] ?? null) === false && ($innenDialog('light')['SlatsInvert']['visible'] ?? null) === false, 'bei Fenster und Licht nicht');
pruefe(($innenSpalten['SlatsVariableID']['visible'] ?? true) === false && ($innenSpalten['SlatsVariableID']['edit']['type'] ?? '') === 'SelectVariable' && ($innenSpalten['SlatsLabel']['visible'] ?? true) === false
    && ($innenSpalten['SlatsInvert']['visible'] ?? true) === false && ($innenSpalten['SlatsInvert']['edit']['type'] ?? '') === 'CheckBox', 'die Geräteliste speichert beides in unsichtbaren Spalten');
pruefe(($uebersetzt['Slats'] ?? '') === 'Lamellen' && ($uebersetzt['slats %s'] ?? '') === 'Lamellen %s', 'die Texte sind übersetzt');
$lamellenPosition = variable(VARIABLETYPE_INTEGER, 100);
IPS_SetVariableCustomPresentation($lamellenPosition, ['PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER, 'USAGE_TYPE' => 0, 'OPEN_OUTSIDE_VALUE' => 0, 'CLOSE_INSIDE_VALUE' => 100]);
$lamellenWert = variable(VARIABLETYPE_INTEGER, 65);
IPS_SetName($lamellenWert, 'Drehgrad');
IPS_SetVariableCustomPresentation($lamellenWert, ['PRESENTATION' => VARIABLE_PRESENTATION_SHUTTER, 'USAGE_TYPE' => 1, 'OPEN_OUTSIDE_VALUE' => 0, 'CLOSE_INSIDE_VALUE' => 100]);
$m->formUpdates = [];
oderNull(static fn () => $m->UIDeviceChanged(Type: 'blind', StateVariableID: 0, LevelVariableID: $lamellenPosition, SlatsVariableID: $lamellenWert));
pruefe(in_array(['SlatsLabel', 'value', 'Drehgrad'], $m->formUpdates, true), 'die Wahl im Dialog setzt den Text: ' . json_encode($m->formUpdates, JSON_UNESCAPED_UNICODE));
$lamellenZeile = ['Room' => 'Büro', 'Name' => 'Rollo West', 'Aliases' => '', 'Type' => 'blind', 'StateVariableID' => 0, 'LevelVariableID' => $lamellenPosition, 'SlatsVariableID' => $lamellenWert, 'Invert' => false, 'ReadOnly' => false];
$lamellenSchema = static function (array $zeile) use ($iid, $m): array {
    IPS_SetProperty($iid, 'Devices', json_encode([$zeile]));
    IPS_ApplyChanges($iid);
    $werkzeuge = \Closure::bind(fn (): array => $this->tools(['Name' => 'Test', 'ReadOnly' => false], true), $m, HomeAgent::class)();
    return array_column($werkzeuge, null, 'name');
};
$lamellenTools = oderNull(static fn () => $lamellenSchema($lamellenZeile)) ?? [];
$lamellenEigenschaft = $lamellenTools['set_state']['inputSchema']['properties']['slats'] ?? [];
pruefe(($lamellenEigenschaft['type'] ?? '') === 'number' && ($lamellenEigenschaft['minimum'] ?? null) === 0 && ($lamellenEigenschaft['maximum'] ?? null) === 100 && str_contains($lamellenEigenschaft['description'] ?? '', 'with percent, open or close'), 'set_state bietet slats an: ' . json_encode($lamellenEigenschaft));
pruefe(($lamellenTools['control_device']['inputSchema']['properties']['slats']['type'] ?? '') === 'number', 'die Karte darf slats schicken');
pruefe(in_array($lamellenWert, $m->GetReferenceList(), true), 'die Lamelle ist als Referenz gemeldet');
$lamellenTest = $m->RunSelfTest();
pruefe(str_contains($lamellenTest, 'Blind Rollo West (Büro): slats 0 % at 100, 100 % at 0'), 'Selbsttest nennt die Richtung der Lamellen: ' . $lamellenTest);
pruefe(str_contains($lamellenTest, 'Note: blind Rollo West (Büro): the slats variable has no action, the assistant can read it but not set it'), 'Selbsttest nennt die fehlende Aktion: ' . $lamellenTest);
$lamellenTools = oderNull(static fn () => $lamellenSchema(['SlatsInvert' => true] + $lamellenZeile));
pruefe(str_contains($m->RunSelfTest(), 'Blind Rollo West (Büro): slats 0 % at 0, 100 % at 100, reversed by the checkbox'), 'mit Haken umgekehrt: ' . $m->RunSelfTest());
$lamellenOhneBereich = variable(VARIABLETYPE_INTEGER, 10);
oderNull(static fn () => $lamellenSchema(['SlatsVariableID' => $lamellenOhneBereich] + $lamellenZeile));
pruefe(str_contains($m->RunSelfTest(), 'Note: blind Rollo West (Büro): the slats variable has no known value range, the assistant cannot set it'), 'ohne Bereich ein Hinweis: ' . $m->RunSelfTest());
$lamellenTools = oderNull(static fn () => $lamellenSchema(['SlatsVariableID' => 0] + $lamellenZeile)) ?? [];
pruefe(isset($lamellenTools['set_state']) && !isset($lamellenTools['set_state']['inputSchema']['properties']['slats']), 'ohne Lamellen bietet set_state slats nicht an (schon vorher richtig)');
// Der Kernel-Stub formatiert die Darstellung „Rollladen“ nicht, deshalb hier zwei Variablen mit Profil
$lamellenProfil = variable(VARIABLETYPE_INTEGER, 65);
IPS_SetVariableCustomProfile($lamellenProfil, '~Intensity.100');
$lamellenRollo = variable(VARIABLETYPE_INTEGER, 100);
IPS_SetVariableCustomProfile($lamellenRollo, '~Shutter');
oderNull(static fn () => $lamellenSchema(['LevelVariableID' => $lamellenRollo, 'SlatsVariableID' => $lamellenProfil] + $lamellenZeile));
pruefe(str_contains($m->QueryState('Büro', '', '', false), '| closed, slats 65 %'), 'über das Modul nennt die Zeile die Lamellen: ' . $m->QueryState('Büro', '', '', false));
pruefe(str_contains($klimaHinweis, 'A blind can also have SlatsVariableID (optional, the slats of a venetian blind'), 'Hinweistext nennt SlatsVariableID');
pruefe(str_contains($klimaHinweisDe, 'Ein Rollladen kann dazu SlatsVariableID haben (optional, die Lamellen einer Jalousie'), 'Hinweistext deutsch nennt SlatsVariableID');
foreach (['EINRICHTUNG.md' => ['SlatsVariableID', 'Lamellen'], 'EINRICHTUNG.en.md' => ['SlatsVariableID', 'slats']] as $lamellenDatei => $lamellenMuster) {
    foreach ($lamellenMuster as $muss) {
        pruefe(str_contains((string)file_get_contents(dirname(__DIR__) . '/' . $lamellenDatei), $muss), $lamellenDatei . ' nennt ' . $muss);
    }
}
// Wettervorhersage (B21, 28.12.2026), Teil 1: Auswahl der Instanz, Export, Referenz und Selbsttest. Den Leser prüft
// check-wettervorhersage.php an demselben Mitschnitt. Die Wetterinstanz ist nachgebaut, Idents und Werte sind echt.
final class WetterInstanz extends IPSModuleStrict
{
}
$wetterMitschnitt = json_decode((string)file_get_contents(__DIR__ . '/fixtures/nuc_2026-12-28_wetter.json'), true, 512, JSON_THROW_ON_ERROR);
$oneCallMitschnitt = json_decode((string)file_get_contents(__DIR__ . '/fixtures/forum_2026-12-29_wetter-onecall.json'), true, 512, JSON_THROW_ON_ERROR);
$wetterInstanz = static function (string $modul, string $name): int {
    $id = IPS\ObjectManager::registerObject(1 /* Instance */);
    IPS\InstanceManager::createInstance($id, ['ModuleID' => $modul, 'ModuleName' => $name, 'ModuleType' => 3, 'Class' => WetterInstanz::class]);
    IPS_SetName($id, $name);
    return $id;
};
$wetterFeld = array_values(array_filter(flach($formular['elements']), static fn (array $e): bool => ($e['name'] ?? '') === 'WeatherInstanceID'))[0] ?? [];
pruefe(($wetterFeld['type'] ?? '') === 'SelectInstance' && ($wetterFeld['validModules'] ?? null) === [$wetterMitschnitt['modul'], $oneCallMitschnitt['modul']], 'das Formular wählt eine Instanz von OpenWeatherData oder OpenWeatherOneCall: ' . json_encode($wetterFeld));
pruefe(($uebersetzt['Weather forecast'] ?? '') === 'Wettervorhersage' && ($uebersetzt['Weather instance'] ?? '') === 'Wetterinstanz', 'Bereich und Feld sind übersetzt');
pruefe(!str_contains($m->RunSelfTest(), 'weather'), 'ohne Wetterinstanz sagt der Selbsttest nichts dazu (schon vorher richtig)');
$wetterSetzen = static function (int $wert) use ($iid): void {
    try {
        IPS_SetProperty($iid, 'WeatherInstanceID', $wert);
    } catch (Throwable) {
    }
    IPS_ApplyChanges($iid);
};
$wetter = $wetterInstanz($wetterMitschnitt['modul'], 'Wetterdienst');
$wetterSetzen($wetter);
pruefe(array_key_exists('WeatherInstanceID', json_decode($m->ExportConfiguration(), true)), 'der Export nennt die Wetterinstanz');
pruefe(in_array($wetter, $m->GetReferenceList(), true), 'die Wetterinstanz ist als Referenz gemeldet: ' . json_encode($m->GetReferenceList()));
pruefe(IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, 'die Instanz bleibt aktiv');
pruefe(str_contains($m->RunSelfTest(), 'Note: the weather instance Wetterdienst (#' . $wetter . ') holds no forecast'), 'Selbsttest: Instanz ohne Vorhersage: ' . $m->RunSelfTest());
// Der Mitschnitt, um ganze Tage in die Vergangenheit geschoben, dann so, dass sein erster Abschnitt gerade läuft
$wetterIds = [];
foreach ($wetterMitschnitt['variablen'] as $eintrag) {
    $wetterIds[$eintrag['ident']] = variable(is_string($eintrag['wert']) ? VARIABLETYPE_STRING : VARIABLETYPE_FLOAT, is_string($eintrag['wert']) ? $eintrag['wert'] : (float)$eintrag['wert']);
    IPS_SetParent($wetterIds[$eintrag['ident']], $wetter);
    IPS_SetIdent($wetterIds[$eintrag['ident']], $eintrag['ident']);
}
$wetterStellen = static function (int $erster) use ($wetterIds): void {
    for ($i = 0; $i < 16; $i++) {
        SetValue($wetterIds[sprintf('HourlyForecastBegin_%02d', $i)], (float)($erster + $i * 10800));
    }
};
$wetterErster = time() - time() % 3600 - 10 * 86400;
$wetterStellen($wetterErster);
pruefe(str_contains($m->RunSelfTest(), 'Note: the weather instance Wetterdienst (#' . $wetter . ') holds no coming forecast, its last one ended ' . date('Y-m-d H:i', $wetterErster + 15 * 10800)), 'Selbsttest: abgelaufene Vorhersage: ' . $m->RunSelfTest());
$wetterErster = time() - time() % 3600 - 32 * 3600;
$wetterStellen($wetterErster);
pruefe(str_contains($m->RunSelfTest(), 'Note: the forecast of the weather instance Wetterdienst (#' . $wetter . ') is outdated, it has received no new data since ' . date('Y-m-d H:i', $wetterErster) . ' at the latest'), 'Selbsttest: veraltete Vorhersage (Review 28.12.2026): ' . $m->RunSelfTest());
$wetterStellen(time() - time() % 3600 + 3600);
pruefe(!str_contains($m->RunSelfTest(), 'the weather instance'), 'Selbsttest: mit laufender Vorhersage kein Hinweis (schon vorher richtig): ' . $m->RunSelfTest());
$wetterAntwort = $m->QueryState('', 'weather', '', false);
pruefe(str_starts_with($wetterAntwort, 'Weather forecast from ') && preg_match('~rain 0[.]7 mm, wind 20 km/h, Leichter Regen[;.]~', $wetterAntwort) === 1, 'über das Modul: die Vorhersage: ' . $wetterAntwort);
$wetterAufruf = oderNull(static fn () => \Closure::bind(fn () => $this->callTool('get_state', ['type' => 'weather'], null), $m, HomeAgent::class)());
pruefe(str_contains((string)json_encode($wetterAufruf), 'Weather forecast from ') && str_contains((string)json_encode($wetterAufruf), 'Now: '), 'als Werkzeugaufruf mit Datum und Uhrzeit: ' . mb_substr((string)json_encode($wetterAufruf), 0, 200));
$wetterText = static fn (): string => $vorschauWerkzeuge()['get_state']['description'];
pruefe(in_array('weather', $vorschauSchema()['type']['enum'], true) && str_contains($vorschauSchema()['type']['description'], 'weather is not a device type: the weather forecast for the house'), 'das Schema bietet type=weather an: ' . $vorschauSchema()['type']['description']);
pruefe(str_contains($wetterText(), '"What will the weather be like tomorrow?" or "over the next three days?" → type=weather, do not search the web for it.'), 'die Beschreibung sagt, dass die Vorhersage hier liegt (t/144611 #110): ' . $wetterText());
pruefe(!str_contains($wetterText(), 'are any windows still open?'), 'ohne Fenster kein Beispiel mit Fenstern (schon vorher richtig)');
$wetterGeraete = IPS_GetProperty($iid, 'Devices');
IPS_SetProperty($iid, 'Devices', json_encode([['Room' => 'Büro', 'Name' => 'Fenster', 'Type' => 'window', 'StateVariableID' => variable(VARIABLETYPE_BOOLEAN, false)]]));
IPS_ApplyChanges($iid);
pruefe(str_contains($wetterText(), '"It is going to rain, are any windows still open?" → type=weather, then type=window, active_only=true.'), 'mit Fenster ein Beispiel für beides: ' . $wetterText());
IPS_SetProperty($iid, 'Devices', $wetterGeraete);
IPS_ApplyChanges($iid);
// OpenWeatherOneCall: Vorhersage je Tag, die Tage des Mitschnitts so verschoben, dass der erste heute ist
$oneCall = $wetterInstanz($oneCallMitschnitt['modul'], 'OneCall');
$wetterSetzen($oneCall);
pruefe(in_array($oneCall, $m->GetReferenceList(), true) && str_contains($m->RunSelfTest(), 'Note: the weather instance OneCall (#' . $oneCall . ') holds no forecast; set its count there, 32 for the 3-hour forecast (OpenWeatherData), 7 for the daily and 48 for the hourly forecast (OpenWeatherOneCall)'), 'OneCall ohne Vorhersage: ' . $m->RunSelfTest());
foreach ($oneCallMitschnitt['werte'] as $ident => $wert) {
    if (preg_match('/^DailyForecastBegin_(\d\d)$/', $ident, $treffer) === 1) {
        $wert = mktime(12, 0, 0, (int)date('n'), (int)date('j') + (int)$treffer[1], (int)date('Y'));
    }
    $id = variable(is_string($wert) ? VARIABLETYPE_STRING : VARIABLETYPE_FLOAT, is_string($wert) ? $wert : (float)$wert);
    IPS_SetParent($id, $oneCall);
    IPS_SetIdent($id, $ident);
}
pruefe(!str_contains($m->RunSelfTest(), 'the weather instance'), 'OneCall mit Vorhersage: kein Hinweis: ' . $m->RunSelfTest());
pruefe(str_contains($m->QueryState('', 'weather', '', false), 'Tomorrow (' . date('Y-m-d', (int)strtotime('tomorrow 12:00')) . '): 0.3 to 8.4 °C, no rain, precipitation probability 45 %, wind up to 25 km/h, Bedeckt.'), 'OneCall über das Modul: ' . $m->QueryState('', 'weather', '', false));
// Dazu die Stunden des zweiten Mitschnitts, erst vor zehn Stunden stehen geblieben, dann ab der laufenden Stunde
$oneCallStunden = [];
foreach (json_decode((string)file_get_contents(__DIR__ . '/fixtures/forum_2026-12-30_wetter-onecall-stunden.json'), true, 512, JSON_THROW_ON_ERROR)['werte'] as $ident => $wert) {
    if (str_starts_with($ident, 'HourlyForecast')) {
        $id = variable(is_string($wert) ? VARIABLETYPE_STRING : VARIABLETYPE_FLOAT, is_string($wert) ? $wert : (float)$wert);
        IPS_SetParent($id, $oneCall);
        IPS_SetIdent($id, $ident);
        $oneCallStunden[$ident] = $id;
    }
}
$stundenStellen = static function (int $erste) use ($oneCallStunden): void {
    for ($i = 0; $i < 6; $i++) {
        SetValue($oneCallStunden[sprintf('HourlyForecastBegin_%02d', $i)], (float)($erste + $i * 3600));
    }
};
$laufendeStunde = time() - time() % 3600;
$stundenStellen($laufendeStunde - 10 * 3600);
pruefe(str_contains($m->RunSelfTest(), 'Note: the hourly forecast of the weather instance OneCall (#' . $oneCall . ') is outdated, it has received no new one since ' . date('Y-m-d H:i', $laufendeStunde - 9 * 3600) . ' at the latest'), 'Selbsttest: nur die Stunden sind veraltet: ' . $m->RunSelfTest());
$stundenStellen($laufendeStunde);
pruefe(!str_contains($m->RunSelfTest(), 'weather instance') && str_contains($m->QueryState('', 'weather', '', false), "\nSteps: " . date('H:i', $laufendeStunde) . '-'), 'OneCall mit Tagen und Stunden: ' . $m->QueryState('', 'weather', '', false));
pruefe(str_contains($klimaHinweis, 'with its 3-hour, daily or hourly forecast') && str_contains($klimaHinweisDe, 'mit ihrer 3-Stunden-, Tages- oder Stundenvorhersage'), 'der Hinweistext nennt die Stundenvorhersage');
// Ein anderes Modul (per Skript eingetragen) und eine gelöschte Instanz wirken nicht, gesperrt wird nichts
$fremd = $wetterInstanz('{11111111-2222-3333-4444-555555555555}', 'Fremd');
foreach ([$fremd => 'ein anderes Modul', 69997 => 'eine gelöschte Instanz'] as $wetterFalsch => $wetterFall) {
    $wetterSetzen($wetterFalsch);
    pruefe(str_contains($m->RunSelfTest(), 'Note: the weather instance #' . $wetterFalsch . ' does not exist or is not a supported weather module') && !in_array($wetterFalsch, $m->GetReferenceList(), true)
        && IPS_GetInstance($iid)['InstanceStatus'] === IS_ACTIVE, $wetterFall . ' wirkt nicht: ' . $m->RunSelfTest());
}
foreach ([0, 1] as $wetterLeer) {
    $wetterSetzen($wetterLeer);
    pruefe(!str_contains($m->RunSelfTest(), 'weather'), $wetterLeer . ' heißt nicht gesetzt (schon vorher richtig)');
}
$wetterSetzen(0);
pruefe(!in_array('weather', $vorschauSchema()['type']['enum'], true) && !str_contains($wetterText(), 'weather'), 'ohne Wetterinstanz nennt get_state kein type=weather (schon vorher richtig)');
pruefe(str_contains($klimaHinweis, 'WeatherInstanceID (optional, an OpenWeatherData or OpenWeatherOneCall instance of the module OpenWeatherMap') && str_contains($klimaHinweisDe, 'WeatherInstanceID (optional, eine Instanz OpenWeatherData oder OpenWeatherOneCall des Moduls OpenWeatherMap'), 'der Hinweistext nennt die Wetterinstanz');
foreach (['EINRICHTUNG.md' => ['WeatherInstanceID', 'Wettervorhersage', 'OpenWeatherOneCall'], 'EINRICHTUNG.en.md' => ['WeatherInstanceID', 'weather forecast', 'OpenWeatherOneCall'],
    'README.md' => ['„Wie wird das Wetter morgen?“', 'OpenWeatherData', '`weather`'], 'README.en.md' => ['"What will the weather be like tomorrow?"', 'OpenWeatherData', '`weather`']] as $wetterDatei => $wetterMuster) {
    foreach ($wetterMuster as $muss) {
        pruefe(str_contains((string)file_get_contents(dirname(__DIR__) . '/' . $wetterDatei), $muss), $wetterDatei . ' nennt ' . $muss);
    }
}
IPS_SetProperty($iid, 'Devices', '[]');
IPS_ApplyChanges($iid);

ende('Modul');
