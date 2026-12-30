<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/McpProtocol.php';
require_once __DIR__ . '/../libs/OAuthServer.php';
require_once __DIR__ . '/../libs/DeviceIndex.php';
require_once __DIR__ . '/../libs/PromptCatalog.php';
require_once __DIR__ . '/../libs/RoomIndex.php';
require_once __DIR__ . '/../libs/SceneIndex.php';
require_once __DIR__ . '/../libs/AlexaImport.php';
require_once __DIR__ . '/../libs/SignInGuard.php';
require_once __DIR__ . '/../libs/SymconDeviceBackend.php';
require_once __DIR__ . '/../libs/WeatherForecast.php';

/**
 * Home Agent: ein MCP-Server über einen WebHook, durch den KI-Assistenten das Haus bedienen.
 *
 * Der Assistent sieht nur die Geräte der Freigabeliste und wenige, einfache Werkzeuge.
 * Endpunkt: /hook/homeagent/<InstanzID>, Anmeldung per „Authorization: Bearer <Token>“.
 * Jeder Assistent hat seinen eigenen Zugang (Token, Standardraum, nur lesen); die Geräteliste
 * gibt es einmal.
 */
class HomeAgent extends IPSModuleStrict
{
    private const STATUS_NO_TOKEN = 104;
    private const STATUS_LIST_INVALID = 201;

    /** So viele Szenennamen nennt die Werkzeugbeschreibung höchstens; jede kostet den Assistenten Token. */
    private const SCENES_IN_DESCRIPTION = 30;

    /** So lange bleibt ein gemeldeter Fehlschlag abholbar; die Werkzeuge warten höchstens 2 Sekunden. */
    private const FAILURE_KEEP_SECONDS = 60;

    /** So viele pausierte Mediaplayer hält der Buffer „Paused“, jeden höchstens DeviceIndex::PAUSE_MEMORY_MS. */
    private const PAUSED_MAX_ENTRIES = 50;

    /** So lange und so viele Fahrtmerker hält der Buffer „Travels“ (wie DeviceIndex: zwei Minuten). */
    private const TRAVEL_KEEP_MS = 120000;
    private const TRAVEL_MAX_ENTRIES = 50;

    /** Höchstzahl gemerkter Fehlschläge und Länge ihres Texts; mehr hält der Buffer nicht sinnvoll. */
    private const FAILURE_MAX_ENTRIES = 50;
    private const FAILURE_TEXT_LENGTH = 300;

    /** Kürzere Tokens sind ein Fehler der Zugangsliste; der Knopf „Token erzeugen“ liefert 64 Zeichen. */
    private const TOKEN_MIN_LENGTH = 24;

    /** Satz für Instructions und get_state beim Nur-Lese-Zugang. */
    private const READ_ONLY_NOTE = 'This access can only read the house, it cannot switch or set anything.';

    /** Farben für Fehler im Formular: „Rot“ der Doku für Listenzeilen (#FFC0C0), dazu ein dunkles Rot für Text. */
    private const ROW_COLOR_ERROR = '#FFC0C0';

    /** Aufklappbare Bereiche des Formulars, deren Zustand das Modul sich merkt. */
    private const PANELS = ['PanelAccesses', 'PanelRooms', 'PanelDevices', 'PanelScenes', 'PanelBalance', 'PanelWeather', 'PanelTrouble', 'PanelClaude', 'PanelHA', 'PanelOther'];

    /**
     * Was nicht geklappt hat (Burkhard 12.10.2026): höchstens so viele Einträge, je Art ein Hinweis für den
     * Anwender. Abgewiesene Anmeldungen desselben Absenders innerhalb von zehn Minuten sind ein Eintrag.
     */
    private const PROBLEMS_MAX_ENTRIES = 50;
    private const PROBLEMS_SIGN_IN_MERGE_SECONDS = 600;
    private const PROBLEM_HINTS = [
        'unknown_room'   => 'Room unknown: enter the word as an alias of a room in the room list.',
        'unknown_name'   => 'Name unknown: enter the word as an alias of the device. A faulty entry is disabled and is not found either.',
        'unknown_floor'  => 'Floor unknown: check the floors in the room list.',
        'unknown_scene'  => 'Scene unknown: enter the word as an alias of the scene.',
        'no_match'       => 'No device fits this combination of room, type and name.',
        'ambiguous'      => 'Several devices fit: give them distinct names, or the assistant says the room as well.',
        'read_only'      => 'The devices are set to query only.',
        'not_understood' => 'The devices cannot do this.',
        'left_out'       => 'Some devices cannot do this and were left out.',
        'not_confirmed'  => 'The device has not confirmed: check whether it is reachable.',
        'failed'         => 'The action failed: check the device and the action of its variable.',
        'invalid'        => 'The assistant sent a request the module does not accept.',
        'sign_in'        => 'Sign-in rejected: check the token or the address in the client.',
    ];

    /**
     * Protokoll zur Fehlersuche (Burkhard 12.10.2026): standardmäßig aus, zwei Dateien im Log-Verzeichnis,
     * gewechselt nach 24 Stunden oder nach der eingestellten Zeilenzahl. Eine Zeile ist höchstens so lang.
     */
    private const LOG_ROTATE_SECONDS = 86400;

    /** Seite des Diagramms für show_chart (MCP Apps, Backlog B63). */
    private const CHART_URI = 'ui://homeagent/chart';

    /** Seite der Gerätekarten für show_devices und control_device (MCP Apps, Burkhard 12.10.2026). */
    private const DEVICES_URI = 'ui://homeagent/devices';

    /** Seite des Kamerabilds für show_camera und camera_image (MCP Apps, B102). */
    private const CAMERA_URI = 'ui://homeagent/camera';

    /** Die Seiten der MCP Apps und ihre Dateien. */
    private const APP_PAGES = [self::CHART_URI => 'chart.html', self::DEVICES_URI => 'devices.html', self::CAMERA_URI => 'camera.html'];
    private const LOG_MIN_LINES = 10;
    private const LOG_LINE_MAX = 2000;
    private const LOG_SHOW_LINES = 200;

    /** Zeilen ohne Anmeldung je Absender und Zeitraum im Protokoll (writeAnonymousLog). */
    private const ANONYMOUS_LOG_LINES = 10;
    private const ANONYMOUS_LOG_SECONDS = 600;

    /** Anzeige und Download nehmen von jeder Protokolldatei höchstens so viele Bytes vom Ende. */
    private const LOG_TAIL_BYTES = 3 * 1048576;

    private const LABEL_COLOR_ERROR = 0xC00000;

    /** Kopfzeilen der Anmeldeseiten: nicht einbetten, nichts nachladen, nichts zwischenspeichern. */
    private const HTML_HEADERS = [
        'Content-Type'            => 'text/html; charset=utf-8',
        'Cache-Control'           => 'no-store',
        'X-Content-Type-Options'  => 'nosniff',
        'X-Frame-Options'         => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
        'Referrer-Policy'         => 'no-referrer',
    ];

    /** Connect Control; seine Adresse ist die öffentliche Basis für OAuth. */
    private const CONNECT_MODULE_ID = '{9486D575-BE8C-4ED8-B5B5-20930E26DE6F}';

    /** Client-Dokumente (CIMD): Größe, Zeitlimit, Zwischenspeicher. */
    private const CLIENT_DOCUMENT_MAX_BYTES = 5120;
    private const CLIENT_DOCUMENT_TIMEOUT = 5;
    private const CLIENT_DOCUMENT_KEEP_SECONDS = 3600;
    /** Ein nicht lesbares Client-Dokument wird so lange nicht erneut geholt (Code-Review 12.10.2026). */
    private const CLIENT_DOCUMENT_FAILURE_SECONDS = 60;
    private const CLIENT_DOCUMENT_MAX_ENTRIES = 10;
    /**
     * So viele Client-Dokumente holt das Modul je Minute höchstens, über alle Absender. oauth/authorize ist ohne Anmeldung
     * erreichbar, und jeder Abruf hält einen PHP-Thread der Anlage bis zu 5 s (Security-Review 24.10.2026).
     */
    private const CLIENT_DOCUMENT_FETCHES = 10;

    /** Höchstgröße eines Körpers an oauth/authorize und oauth/token; beide sind ohne Anmeldung erreichbar. */
    private const OAUTH_BODY_MAX = 8192;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Accesses', '[]');
        $this->RegisterPropertyString('Rooms', '[]');
        $this->RegisterPropertyString('Devices', '[]');
        $this->RegisterPropertyString('Scenes', '[]');
        // Anmeldung per OAuth (Claude-App mit „Sign in“), anfangs aus; feste Tokens gelten weiter.
        // Gekoppelte OAuth-Clients (Familien von Erneuerungstokens, nur Hashes); überlebt einen Neustart.
        $this->RegisterAttributeString('OAuthGrants', '{}');
        // Je Zugang (SHA-256 des Tokens) der Fingerabdruck der zuletzt geholten Werkzeugliste, für die Spalte „Werkzeugliste“
        $this->RegisterAttributeString('ToolLists', '{}');
        // Aufgeklappte Bereiche des Formulars, damit sie beim nächsten Öffnen wieder so stehen.
        $this->RegisterAttributeString('ExpandedPanels', '[]');
        // Was nicht geklappt hat, für die Liste im Formular; überlebt einen Neustart.
        $this->RegisterAttributeString('Problems', '[]');
        // Protokoll zur Fehlersuche, standardmäßig aus (Burkhard 12.10.2026).
        $this->RegisterPropertyBoolean('LogEnabled', false);
        $this->RegisterPropertyInteger('LogLines', 5000);
        // Energiebilanz (B82, Burkhard 17.10.2026): je Netzanschluss, PV-Anlage und Batterie eine Zeile mit Namen
        $this->RegisterPropertyString('Sources', '[]');
        // Kosten in Euro (B72): Strompreis als archivierte Variable (ct/kWh oder €/kWh) und Einspeisevergütung in ct/kWh
        $this->RegisterPropertyInteger('PriceVariableID', 0);
        $this->RegisterPropertyFloat('FeedInTariff', 0.0);
        // Preisvorschau (B118): Textvariable mit den kommenden Preisen als JSON-Liste (start, end, price)
        $this->RegisterPropertyInteger('PriceForecastVariableID', 0);
        // Wettervorhersage (B21): Instanz eines Wettermoduls aus WeatherForecast::MODULES
        $this->RegisterPropertyInteger('WeatherInstanceID', 0);

        $this->RegisterHook($this->hookPath());
    }

    /**
     * Beim Laden der gespeicherten Konfiguration (Start, Modul-Update): Bis build 191 stand die Bilanz in Einzelfeldern
     * (B82, Burkhard 17.10.2026: „Wie kann ich mir Listen und Felder vorstellen? Ist das nicht verwirrend“). Sie wandern
     * als benannte Zeilen vor die Liste „Quellen“ und verschwinden aus der Konfiguration. Bis build 267 tat das
     * ApplyChanges per IPS_SetProperty, was die Store-Richtlinie 13 verbietet (Prüfung der Beta 19641, 28.10.2026).
     */
    public function Migrate(string $JSONData): string
    {
        // Laut Doku Pflicht
        parent::Migrate($JSONData);

        // Als Objekte lesen, damit leere Objekte der Persistenz beim Zurückschreiben Objekte bleiben
        $data = json_decode($JSONData);
        if (!is_object($data) || !is_object($data->configuration ?? null)) {
            return '';
        }
        $config = $data->configuration;
        $legacy = array_merge(array_values(DeviceIndex::BALANCE), array_values(DeviceIndex::BALANCE_POWER), ['InvertGridPower', 'InvertBatteryPower']);
        if (!array_any($legacy, static fn (string $name): bool => property_exists($config, $name))) {
            return '';
        }
        $id = static function (?string $name) use ($config): int {
            $value = $name === null ? 0 : (int)($config->{$name} ?? 0);
            return $value > 1 ? $value : 0;
        };
        $invert = ['grid' => (bool)($config->InvertGridPower ?? false), 'solar' => false, 'battery' => (bool)($config->InvertBatteryPower ?? false)];
        // Die Rechnung bleibt dieselbe: Ein einzelnes Leistungsfeld ohne Gegenfeld war ein Sensor mit Vorzeichen, wie eine
        // Zeile mit PowerIn ohne PowerOut.
        $rows = [];
        foreach (DeviceIndex::SOURCE_KEYS as $type => [$in, $out]) {
            $row = ['Type' => $type, 'Name' => $this->Translate(self::SOURCE_NAMES[$type]),
                'EnergyIn' => $id(DeviceIndex::BALANCE[$in]), 'EnergyOut' => $id($out === null ? null : DeviceIndex::BALANCE[$out]),
                'PowerIn' => $id(DeviceIndex::BALANCE_POWER[$in]), 'PowerOut' => $id($out === null ? null : DeviceIndex::BALANCE_POWER[$out]),
                'Invert' => $invert[$type]];
            if (max($row['EnergyIn'], $row['EnergyOut'], $row['PowerIn'], $row['PowerOut']) > 1) {
                $rows[] = $row;
            }
        }
        if ($rows !== []) {
            $stored = $config->Sources ?? '[]';
            $list = is_string($stored) ? json_decode($stored, true) : json_decode((string)json_encode($stored), true);
            $merged = array_merge($rows, is_array($list) ? array_values($list) : []);
            $config->Sources = is_string($stored) ? (string)json_encode($merged) : $merged;
        }
        foreach ($legacy as $name) {
            unset($config->{$name});
        }
        return (string)json_encode($data);
    }

    public function ApplyChanges(): void
    {
        // Die Referenzen erst, wenn der Kernel bereit ist (wie BlindControl).
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        parent::ApplyChanges();

        // Eingetragene Vorschläge aus Alexa sind jetzt gespeichert (oder verworfen)
        $this->SetBuffer('AlexaPending', '');

        $this->SetSummary($this->GetEndpoint());

        // Ein fehlendes Token füllt ApplyChanges nicht nach: Die Property gehört dem Anwender (Store-Richtlinie 13,
        // Prüfung der Beta 19641 am 28.10.2026). Das Token entsteht im Formular als Startwert der Spalte oder mit
        // „Neues Token“ (UIAccessAdded, UIGenerateToken) und wird mit „Übernehmen“ gespeichert.
        // Die Felder der Bilanz bis build 191 übernimmt Migrate() in die Liste „Quellen“.

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->registerReferences();
        }

        if (!$this->hasAccessWithToken()) {
            $this->SetStatus(self::STATUS_NO_TOKEN);
            return;
        }

        // Ein fehlerhafter Eintrag (Zugang, Gerät, Szene, Energiebilanz) sperrt nur sich selbst, auch
        // wenn seine Variable erst später gelöscht wird. Fehler in der Raumliste, oder kein gültiger
        // Zugang mehr, schließen den Endpunkt.
        $problems = $this->validateLists();
        if ($this->endpointClosed($problems)) {
            $this->SetStatus(self::STATUS_LIST_INVALID);
            $this->LogMessage($this->Translate($this->closedHeading($problems)) . ': ' . implode('; ', array_column($problems, 'text')), KL_ERROR);
            return;
        }
        if ($problems !== []) {
            $this->LogMessage($this->Translate('Faulty entries are disabled until they are corrected') . ': ' . implode('; ', array_column($problems, 'text')), KL_WARNING);
        }

        if ($this->GetStatus() !== IS_ACTIVE && $this->GetStatus() !== IS_CREATING) {
            $this->LogMessage($this->Translate('Configuration is valid again, the endpoint is ready'), KL_MESSAGE);
        }
        $this->SetStatus(IS_ACTIVE);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
        if ($Message === IPS_KERNELMESSAGE && ($Data[0] ?? 0) === KR_READY) {
            $this->registerReferences();
        }
    }

    /**
     * Liefert dasselbe wie das Werkzeug „get_state“, für Skripte und zum Prüfen ohne Assistent.
     * Leere Parameter bedeuten „ohne Einschränkung“.
     */
    public function QueryState(string $Room, string $Type, string $Name, bool $ActiveOnly): string
    {
        return $this->deviceIndex()->getState(['room' => $Room, 'type' => $Type, 'name' => $Name, 'active_only' => $ActiveOnly])['text'];
    }

    /**
     * Schaltet die passenden Geräte ein oder aus, wie „set_state“ mit on oder off. Mindestens einer
     * der drei Filter muss gesetzt sein; ein Name muss genau ein Gerät treffen.
     */
    public function SwitchDevices(string $Room, string $Type, string $Name, bool $On): string
    {
        $arguments = ['room' => $Room, 'type' => $Type, 'name' => $Name, 'on' => $On];
        $started = hrtime(true);
        return $this->logged('SwitchDevices', $arguments, $this->deviceIndex()->switchDevices($arguments), null, null, $started)['text'];
    }

    /**
     * Stellt Helligkeit oder Position in Prozent (0 bis 100), wie „set_state“ mit percent.
     */
    public function SetLevel(string $Room, string $Type, string $Name, float $Percent): string
    {
        $arguments = ['room' => $Room, 'type' => $Type, 'name' => $Name, 'percent' => $Percent];
        $started = hrtime(true);
        return $this->logged('SetLevel', $arguments, $this->deviceIndex()->setLevel($arguments), null, null, $started)['text'];
    }

    /**
     * Startet wie das Werkzeug „run_scene“ genau eine Szene der Szenenliste. Ohne Namen wird nichts
     * gestartet, die Antwort nennt dann die Szenen. Der Raum darf leer bleiben.
     */
    public function RunScene(string $Room, string $Name): string
    {
        return $this->callTool('run_scene', ['room' => $Room, 'name' => $Name])['text'];
    }

    /**
     * Die Instanz hat keine eigenen Variablen. Einzige Aktion ist die Rückmeldung eines
     * Aktionsskripts, dass das Schalten eines Geräts gescheitert ist (siehe SymconDeviceBackend).
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident !== 'ActionFailed') {
            trigger_error(sprintf($this->Translate('Unknown action "%s". This instance has no variables of its own; devices are controlled with HAGT_SwitchDevices, HAGT_SetLevel and HAGT_RunScene.'), $Ident), E_USER_WARNING);
            return;
        }
        $report = json_decode((string)$Value, true);
        // Der Schlüssel kommt aus SymconDeviceBackend::request (12 Hex-Zeichen). Aufrufen kann die
        // Aktion jedes Skript der Anlage; deshalb Schlüssel prüfen und den Text begrenzen.
        if (!is_array($report) || !is_string($report['key'] ?? null) || preg_match('/^[0-9a-f]{12}$/', $report['key']) !== 1 || !is_string($report['error'] ?? null)) {
            trigger_error($this->Translate('ActionFailed expects a JSON object with key, variable and error.'), E_USER_WARNING);
            return;
        }
        // Ins Log geht jeder Fehlschlag, auch wenn der Assistent seine Antwort längst hat, und zwar mit Datei und
        // Stacktrace einer Exception. Der Assistent bekommt davon nur die Meldung (DeviceIndex::errorText).
        $this->LogMessage(sprintf($this->Translate('Action on variable %d failed: %s'), (int)($report['variable'] ?? 0), DeviceIndex::singleLine($report['error'], self::FAILURE_TEXT_LENGTH)), KL_WARNING);
        $this->storeFailure($report['key'], DeviceIndex::singleLine(DeviceIndex::errorText($report['error']), self::FAILURE_TEXT_LENGTH));
    }

    /**
     * Prüft ohne Nebenwirkung, ob der Endpunkt benutzbar ist: Token, Freigabeliste, lesbare Variablen.
     * Erste Zeile „OK“ oder „ERROR“, danach je Punkt eine Zeile.
     */
    public function RunSelfTest(): string
    {
        return $this->checkedOnce(fn (): string => $this->selfTest());
    }

    /** Nur für das Formular: der Selbsttest im Fenster „Ergebnis“, eine Zeile je Befund (B99, das Meldungsfenster war zu schmal). */
    public function UIShowSelfTest(): void
    {
        $this->showResult($this->Translate('Self-test'), $this->RunSelfTest());
    }

    /** Nur für das Formular: der Zustand aller freigegebenen Geräte im Fenster „Ergebnis“. */
    public function UIShowState(): void
    {
        $this->showResult($this->Translate('State of all released devices'), $this->QueryState('', '', '', false));
    }

    private function showResult(string $caption, string $text): void
    {
        $this->UpdateFormField('ResultCaption', 'caption', $caption);
        $this->UpdateFormField('ResultView', 'values', (string)json_encode(array_map(static fn (string $line): array => ['Line' => $line], explode("\n", $text))));
        $this->UpdateFormField('ResultPopup', 'visible', true);
    }

    /** Gerät im Selbsttest: „Name (Raum)“ wie die Fehler der Liste, nicht „Raum Name“ ohne Grenze (B99). */
    private function entryLabel(array $entry): string
    {
        $name = trim((string)($entry['Name'] ?? ''));
        $room = trim((string)($entry['Room'] ?? ''));
        $name = $name === '' ? '?' : $name;
        return $room === '' ? $name : $name . ' (' . $room . ')';
    }

    /** Anzahl mit Einzahl oder Mehrzahl, beide als Schlüssel für Translate() (B99, statt „Gerät(e)“). */
    private function countText(int $count, string $one, string $many): string
    {
        return sprintf($this->Translate($count === 1 ? $one : $many), $count);
    }

    /**
     * Zahl für Texte an den Anwender, ohne Nullen am Ende. Das Dezimalzeichen kommt aus der Übersetzung des Schlüssels
     * „.“, deutsch also ein Komma (B99). Antworten an den Assistenten bleiben beim Punkt.
     */
    private function localNumber(float $value, int $decimals): string
    {
        return str_replace('.', $this->Translate('.'), rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.'));
    }

    /** Schlusszeile zur Energiebilanz, auch ohne Problem: „keine“ sähe sonst aus wie „in Ordnung“ (B99). */
    private function balanceLine(): string
    {
        $sources = $this->sources();
        if ($sources === []) {
            return $this->Translate('Energy balance: none');
        }
        if ($this->usableSources() === []) {
            return $this->Translate('Energy balance: disabled until the errors above are corrected');
        }
        $names = array_map(fn (array $source): string => trim((string)($source['Name'] ?? '')) ?: $this->Translate(self::SOURCE_NAMES[(string)($source['Type'] ?? '')] ?? '?'), $sources);
        $line = sprintf($this->Translate('Energy balance: %s'), $this->countText(count($sources), '%d source', '%d sources') . ' (' . implode(', ', $names) . ')');
        $price = $this->priceVariable();
        if ($price === 0) {
            return $line;
        }
        $unit = $this->priceUnitProblem($price);
        return $line . sprintf($this->Translate(', electricity price from "%s"'), IPS_GetName($price)) . match (true) {
            $unit === null => '',
            $unit === ''   => $this->Translate(' (no unit, no costs)'),
            default        => sprintf($this->Translate(' (unit "%s", no costs)'), $unit),
        };
    }

    private function selfTest(): string
    {
        $lines = [];
        $ok = true;
        if (!$this->hasAccessWithToken()) {
            $ok = false;
            $lines[] = $this->Translate('No access yet: add an access under "Endpoint and accesses" and click "Apply". The module creates the token itself.');
        }
        foreach ($this->validateDeviceList() as $error) {
            $ok = false;
            $lines[] = $error;
        }
        $list = $this->usableDevices();
        $count = count($list);
        $sceneCount = count($this->usableScenes());
        if ($count === 0 && $sceneCount === 0) {
            $ok = false;
            $lines[] = $this->Translate('The device list is empty, the assistant sees no devices');
        }
        $backend = $this->backend();
        foreach ($list as $entry) {
            // Ein Gerät mit „nur abfragen“ soll gar nicht geschaltet werden, ihm fehlt also nichts.
            if (!in_array((string)($entry['Type'] ?? ''), DeviceIndex::CONTROLLABLE, true) || ($entry['ReadOnly'] ?? false) === true) {
                continue;
            }
            // Geschaltet wird der Zustand, gestellt die Stufe: Fehlt an einer davon die Aktion, kann der Assistent sie nur lesen.
            // Der Fahrstatus wird nur gelesen und braucht keine Aktion (Homematic WORKING hat keine).
            // Beim Thermostat wird der Sollwert gestellt; die Ist-Temperatur ist ein Messwert.
            if ((string)($entry['Type'] ?? '') === 'thermostat') {
                $setpoint = DeviceIndex::rolesOf($entry)['setpoint'] ?? 0;
                if ($setpoint > 0 && !$backend->hasAction($setpoint)) {
                    $lines[] = sprintf($this->Translate('Note: %s has no action on its setpoint, the assistant can read it but not set it'), $this->entryLabel($entry));
                }
                continue;
            }
            foreach (array_intersect_key(DeviceIndex::rolesOf($entry), ['state' => true, 'level' => true]) as $variableId) {
                if (!$backend->hasAction($variableId)) {
                    // Mit Raum, sonst ist der Hinweis bei gleichnamigen Geräten nicht eindeutig.
                    $lines[] = sprintf($this->Translate('Note: %s has no action on its state variable, the assistant can read it but not switch it'), $this->entryLabel($entry));
                    break;
                }
            }
        }
        // Kameras (B102): Das Modul frischt kein Bild auf (Burkhard 10.11.2026), ein altes oder fehlendes fällt hier auf.
        foreach ($list as $entry) {
            $imageId = DeviceIndex::rolesOf($entry)['image'] ?? 0;
            $image = $imageId > 0 ? $backend->image($imageId) : null;
            if ($image === null) {
                continue;
            }
            if (!$image['available'] || $image['size'] <= 0 || $image['updated'] <= 0) {
                $lines[] = sprintf($this->Translate('Note: %s: the media object holds no image yet'), $this->entryLabel($entry));
            } elseif ($backend->timestamp() - $image['updated'] > 86400) {
                $lines[] = sprintf($this->Translate('Note: %s: the image is from %s, older than a day; the module does not refresh it, its source does (interval or event)'), $this->entryLabel($entry), date('Y-m-d H:i', $image['updated']));
            }
        }
        // Verbrauch über Zeiträume gibt es nur aus einem Zähler, den das Archiv als Zähler aggregiert. Die Hinweise
        // nennen die Variable mit ID, Zähler an Aktor und Messgerät heißen oft gleich.
        $named = static fn (int $id): string => IPS_GetName($id) . ' (#' . $id . ')';
        foreach ($list as $entry) {
            $meter = DeviceIndex::rolesOf($entry)['energy'] ?? 0;
            $counter = $meter > 0 && IPS_VariableExists($meter) ? $backend->counterSum($meter, 4, 0, 0) : false;
            if ($counter === null) {
                $lines[] = sprintf($this->Translate('Note: %s: the energy meter %s is not archived as a counter, so there is no consumption over periods'), $this->entryLabel($entry), $named($meter));
            } elseif (is_array($counter) && !DeviceIndex::isEnergyUnit($counter['unit'])) {
                $lines[] = sprintf($this->Translate('Note: %s: the energy meter %s counts in %s, not in kWh, so it is left out of the consumption'), $this->entryLabel($entry), $named($meter), trim($counter['unit']));
            }
            // Wärmezähler (B83) ebenso, sonst fehlen Wärme und Arbeitszahl ohne Hinweis
            $heat = DeviceIndex::rolesOf($entry)['heat'] ?? 0;
            $counter = $heat > 0 && IPS_VariableExists($heat) ? $backend->counterSum($heat, 4, 0, 0) : false;
            if ($counter === null) {
                $lines[] = sprintf($this->Translate('Note: %s: the heat meter %s is not archived as a counter, so there is no heat over periods'), $this->entryLabel($entry), $named($heat));
            } elseif (is_array($counter) && !DeviceIndex::isEnergyUnit($counter['unit'])) {
                $lines[] = sprintf($this->Translate('Note: %s: the heat meter %s counts in %s, not in kWh, so there is no heat over periods'), $this->entryLabel($entry), $named($heat), trim($counter['unit']));
            }
            // Ohne Wärmezähler kommt die Wärme aus den Stundenmitteln der Wärmeleistung
            $output = DeviceIndex::rolesOf($entry)['heatpower'] ?? 0;
            if ($heat === 0 && $output > 0 && IPS_VariableExists($output) && $backend->history($output, 3, 0, 0) === null) {
                $lines[] = sprintf($this->Translate('Note: %s: the heat output %s is not archived, so there is no heat over periods'), $this->entryLabel($entry), $named($output));
            }
        }
        // Strompreis ohne Einheit: Cent oder Euro rät das Modul nicht, dann gibt es keine Kosten
        $unit = $this->priceUnitProblem($this->priceVariable());
        if ($unit !== null) {
            $lines[] = $unit === ''
                ? sprintf($this->Translate('Note: the electricity price %s has no unit, so there are no costs; its presentation or profile needs ct/kWh or €/kWh as suffix'), $named($this->priceVariable()))
                : sprintf($this->Translate('Note: the electricity price %s has the unit "%s", which is neither cents nor euros, so there are no costs; its presentation or profile needs ct/kWh or €/kWh as suffix'), $named($this->priceVariable()), $unit);
        }
        // Preisvorschau (B118): Ohne Einheit, ohne Liste oder abgelaufen gibt es keine kommenden Preise
        $forecast = $this->forecastVariable();
        if ($forecast > 0) {
            $forecastIndex = $this->deviceIndex();
            $note = match ($forecastIndex->forecastProblem()) {
                'unit'  => sprintf($this->Translate('Note: the price forecast %s has no unit, it takes it from the electricity price, whose presentation or profile needs ct/kWh or €/kWh as suffix'), $named($forecast)),
                'list'  => sprintf($this->Translate('Note: the price forecast %s holds no list of prices; it needs a string variable with a JSON list whose entries have start, end and price'), $named($forecast)),
                'stale' => sprintf($this->Translate('Note: the price forecast %s holds no coming prices, its last entry ended %s'), $named($forecast), date('Y-m-d H:i', $forecastIndex->forecastEnd())),
                default => null,
            };
            if ($note !== null) {
                $lines[] = $note;
            }
        }
        // Wettervorhersage (B21): falsche Instanz, keine Vorhersage, abgelaufen oder veraltet
        $weather = $this->weatherInstance();
        $entered = $this->weatherProperty();
        if ($entered > 1 && $weather === 0) {
            $lines[] = sprintf($this->Translate('Note: the weather instance #%d does not exist or is not a supported weather module'), $entered);
        } elseif ($weather > 0) {
            $values = $backend->identValues($weather);
            $note = match (WeatherForecast::problem($values, $backend->timestamp())) {
                'empty' => sprintf($this->Translate('Note: the weather instance %s holds no forecast; set its count there, 32 for the 3-hour forecast (OpenWeatherData), 7 for the daily and 48 for the hourly forecast (OpenWeatherOneCall)'), $named($weather)),
                'stale' => sprintf($this->Translate('Note: the weather instance %s holds no coming forecast, its last one ended %s'), $named($weather), date('Y-m-d H:i', (int)WeatherForecast::end($values))),
                default => ($outdated = WeatherForecast::outdated($values, $backend->timestamp())) === null ? null
                    : sprintf(match ($outdated['part']) {
                        'days'  => $this->Translate('Note: the daily forecast of the weather instance %s is outdated, it has received no new one since %s at the latest'),
                        'steps' => $this->Translate('Note: the hourly forecast of the weather instance %s is outdated, it has received no new one since %s at the latest'),
                        default => $this->Translate('Note: the forecast of the weather instance %s is outdated, it has received no new data since %s at the latest'),
                    }, $named($weather), date('Y-m-d H:i', $outdated['since'])),
            };
            if ($note !== null) {
                $lines[] = $note;
            }
        }
        // Umweltertrag ohne Strom: Die Wärme wäre zu niedrig, das Modul nennt dann nur den Ertrag
        foreach (DeviceIndex::yieldWithoutElectricity($list) as $index) {
            $lines[] = sprintf($this->Translate('Note: %s: the heat is the environmental yield, but without energy meter and power there is no electricity to add'), $this->entryLabel($list[$index]));
        }
        // Klimagerät, dessen Betriebsart kein „Aus“ kennt und das keine Ein-Aus-Variable trägt (B116): Ausgeschaltet
        // erschiene es als „Heizen“ oder „Kühlen“.
        foreach ($this->deviceIndex()->modesWithoutOff() as [$name, $room]) {
            $lines[] = sprintf($this->Translate('Note: %s has a mode without "off" and no on/off variable; switched off it still shows its last mode. If the device has a variable of its own for on/off, enter it as "On/off"'), $this->entryLabel(['Name' => $name, 'Room' => $room]));
        }
        // Raumklima: temperature und humidity meinen das Klima des Raums. Stehen viele davon in einem Raum, sind es Werte
        // von Geräten und Anlagen, die als measurement gemeint sind (Blindtest nuc 12.11.2026: 17 Zeilen im Keller).
        foreach (DeviceIndex::crowdedClimate($list, $this->roomIndex()) as $crowd) {
            $lines[] = $crowd['type'] === 'humidity'
                ? sprintf($this->Translate('Note: room "%s" has %d humidity values; the type humidity means the climate of the room. Enter other humidity values as measurement, or name the humidity of the room in the room list'), $crowd['room'], $crowd['count'])
                : sprintf($this->Translate('Note: room "%s" has %d temperatures; the type temperature means the climate of the room. Enter the values of devices and systems (flow, storage tank, freezer) as measurement, or name the temperature of the room in the room list'), $crowd['room'], $crowd['count']);
        }
        foreach ($this->missingClimate() as $gap) {
            $lines[] = $gap['kind'] === 'humidity'
                ? sprintf($this->Translate('Note: room "%s": the variable for the humidity (#%d) does not exist, the entry has no effect'), $gap['room'], $gap['variable'])
                : sprintf($this->Translate('Note: room "%s": the variable for the temperature (#%d) does not exist, the entry has no effect'), $gap['room'], $gap['variable']);
        }
        // Energiebilanz: Jeder Zähler muss als Zähler archiviert sein, sonst gibt es keinen Hausverbrauch, und jede
        // Leistung eine Leistung; die Hinweise nennen die Quelle mit Namen.
        foreach ($this->usableSources() as $source) {
            [$in, $out] = DeviceIndex::SOURCE_KEYS[(string)$source['Type']];
            foreach ([[$in, 'EnergyIn'], [$out, 'EnergyOut']] as [$key, $field]) {
                $variableId = (int)($source[$field] ?? 0);
                if ($key === null || $variableId <= 1) {
                    continue;
                }
                $caption = $this->balanceCaption($key) . ' "' . trim((string)($source['Name'] ?? '')) . '"';
                $counter = $backend->counterSum($variableId, 4, 0, 0);
                if ($counter === null) {
                    $lines[] = sprintf($this->Translate('Note: energy balance: %s %s is not archived as a counter, so there is no house consumption'), $caption, $named($variableId));
                } elseif (!DeviceIndex::isEnergyUnit($counter['unit'])) {
                    $lines[] = sprintf($this->Translate('Note: energy balance: %s %s counts in %s, not in kWh, so there is no house consumption'), $caption, $named($variableId), trim($counter['unit']));
                }
            }
            foreach ([[$in, 'PowerIn'], [$out, 'PowerOut']] as [$key, $field]) {
                $variableId = (int)($source[$field] ?? 0);
                if ($key !== null && $variableId > 1 && !DeviceIndex::isPowerUnit($backend->unit($variableId))) {
                    $lines[] = sprintf($this->Translate('Note: energy balance: %s %s is in %s, not a power value, so there is no house power'), $this->powerCaption($key) . ' "' . trim((string)($source['Name'] ?? '')) . '"', $named($variableId), $backend->unit($variableId));
                }
            }
        }

        // Sensoren mit Vorzeichen: wie der aktuelle Wert zählt, damit der Anwender die Richtung am Haus prüft (B77).
        foreach ($this->deviceIndex()->signedPowers() as $signed) {
            $line = sprintf($this->Translate('Energy balance: %s %s reads %s W now and counts as %s %s W'), $this->powerCaption($signed['key']) . ($signed['source'] === '' ? '' : ' "' . $signed['source'] . '"'), IPS_GetName($signed['variable']),
                (string)(int)round($signed['raw']), $this->balanceCaption($signed['counted']), (string)(int)round($signed['watts']));
            $lines[] = $signed['inverted'] ? $line . $this->Translate(', reversed by the checkbox') : $line;
        }
        // Raumliste: Ein Tippfehler im Raum eines Geräts fällt hier auf, denn der Raum bleibt freier Text.
        $rooms = $this->roomIndex();
        if ($rooms->names() !== []) {
            $unlisted = [];
            foreach (array_merge($list, $this->sceneList()) as $entry) {
                $room = trim((string)($entry['Room'] ?? ''));
                if ($room !== '' && !$rooms->isListed($room)) {
                    $unlisted[$room] = ($unlisted[$room] ?? 0) + (isset($entry['ScriptID']) ? 0 : 1);
                }
            }
            foreach ($unlisted as $room => $devices) {
                $lines[] = sprintf($this->Translate('Note: room "%s" (%s) is not in the room list, so it has neither aliases nor a floor'), $room, $this->countText($devices, '%d device', '%d devices'));
            }
            foreach ($rooms->names() as $name) {
                if (!array_any(array_merge($list, $this->sceneList()), static fn (array $entry): bool => DeviceIndex::normalize((string)($entry['Room'] ?? '')) === DeviceIndex::normalize($name))) {
                    $lines[] = sprintf($this->Translate('Note: room "%s" of the room list has no device'), $name);
                }
            }
        }
        // Rollläden: welcher Rohwert offen und welcher geschlossen ist, und woher das Modul es weiß.
        // Hier sieht der Anwender, ob auf und zu richtig herum erkannt sind.
        foreach ($list as $entry) {
            $level = (string)($entry['Type'] ?? '') === 'blind' ? (DeviceIndex::rolesOf($entry)['level'] ?? 0) : 0;
            if ($level === 0) {
                continue;
            }
            $label = $this->entryLabel($entry);
            $inverted = (bool)($entry['Invert'] ?? false);
            $range = $backend->range($level);
            $travel = DeviceIndex::travel($range, $inverted);
            if ($range === null || $travel === null) {
                $lines[] = sprintf($this->Translate('Note: blind %s has no known value range, the assistant cannot set it'), $label);
                continue;
            }
            $source = match ($range['source']) {
                'presentation' => $this->Translate('from the blind presentation'),
                'rotation'     => $this->Translate('from the blind presentation, rotation'),
                'reversed'     => sprintf($this->Translate('from the profile name %s'), $range['profile']),
                'module'       => sprintf($this->Translate('from the module %s'), $range['module'] ?? ''),
                default        => $this->Translate('default: the smallest value is open'),
            };
            if ($inverted) {
                $source .= $this->Translate(', reversed by the checkbox');
            }
            $number = fn (float $value): string => $this->localNumber($value, 2);
            $lines[] = sprintf($this->Translate('Blind %s: open at %s, closed at %s (%s)'), $label, $number($travel['open']), $number($travel['closed']), $source);
            // Lamellen: dieselbe Auskunft über ihre Richtung, dazu fehlende Aktion oder fehlender Bereich (B122)
            $slats = DeviceIndex::rolesOf($entry)['slats'] ?? 0;
            if ($slats > 0 && IPS_VariableExists($slats)) {
                $slatsInverted = (bool)($entry['SlatsInvert'] ?? false);
                $slatsTravel = DeviceIndex::slatsTravel($backend->range($slats), $slatsInverted);
                if ($slatsTravel === null) {
                    $lines[] = sprintf($this->Translate('Note: blind %s: the slats variable has no known value range, the assistant cannot set it'), $label);
                } else {
                    $lines[] = sprintf($this->Translate('Blind %s: slats 0 %% at %s, 100 %% at %s'), $label, $number($slatsTravel['closed']), $number($slatsTravel['open']))
                        . ($slatsInverted ? $this->Translate(', reversed by the checkbox') : '');
                }
                if (($entry['ReadOnly'] ?? false) !== true && !$backend->hasAction($slats)) {
                    $lines[] = sprintf($this->Translate('Note: blind %s: the slats variable has no action, the assistant can read it but not set it'), $label);
                }
            }
            $moving = DeviceIndex::rolesOf($entry)['moving'] ?? 0;
            if ($moving > 0 && IPS_VariableExists($moving)) {
                $lines[] = sprintf($this->Translate('Blind %s reports its movement through %s'), $label, IPS_GetName($moving));
            }
            // Anhalten: über die Stoppvariable oder über das Modul des Rollladens.
            $stop = DeviceIndex::rolesOf($entry)['stop'] ?? 0;
            $stopVia = $backend->stopMethod($level, $stop);
            if ($stop > 0 && IPS_VariableExists($stop) && $stopVia === '') {
                $lines[] = sprintf($this->Translate('Note: blind %s: the stop variable has no entry "Stop", the assistant cannot stop it'), $label);
            } elseif ($stopVia === 'variable') {
                $lines[] = sprintf($this->Translate('Blind %s stops through %s'), $label, IPS_GetName($stop));
            } elseif ($stopVia !== '') {
                $lines[] = sprintf($this->Translate('Blind %s stops through the %s module'), $label, $stopVia);
            }
        }
        // Zähler (B82): Darunter gemessen ist mehr als der Zähler selbst, dann hängt etwas am falschen Zähler.
        $today = (int)strtotime('today');
        foreach ($this->deviceIndex()->meterOverruns((int)strtotime('-30 days', $today), 0) as $overrun) {
            $kwh = fn (float $value): string => $this->localNumber($value, 1);
            $lines[] = sprintf($this->Translate('Note: meter %s: %s kWh are measured below it in the last 30 days, more than its own %s kWh; check "Measured by"'), $this->entryLabel(['Room' => $overrun['room'], 'Name' => $overrun['name']]), $kwh($overrun['below']), $kwh($overrun['meter']));
        }
        // Energiezähler (B78): Das Archiv zählt mehr, als der Zählerstand gestiegen ist; genannt werden die drei größten Monate.
        foreach ($this->deviceIndex()->counterJumps() as $jump) {
            $kwh = fn (float $value): string => $this->localNumber($value, 1);
            $largest = $jump['months'];
            arsort($largest);
            $shown = array_slice($largest, 0, 3, true);
            ksort($shown);
            $months = implode(', ', array_map(static fn (int $month, float $value): string => date('m/Y', $month) . ' +' . $kwh($value) . ' kWh', array_keys($shown), $shown));
            if (count($largest) > 3) {
                $months .= $this->countText(count($largest) - 3, ' and %d more month', ' and %d more months');
            }
            $caption = $jump['key'] === '' ? $jump['label'] : $this->balanceCaption($jump['key']) . ' "' . $jump['label'] . '"';
            // Mit der ID: Zähler an Aktor und Messgerät heißen oft gleich (Tester 22.10.2026: zweimal „Gesamter Verbrauch“).
            $lines[] = sprintf($this->Translate($jump['heat'] ?? false
                ? 'Note: %s %s: the archive counts more than the heat meter reading rose (%s). Usually that is a single wrong value, which counts as heat'
                : 'Note: %s %s: the archive counts more than the meter reading rose (%s). Usually that is a single wrong value, which counts as consumption'), $caption, IPS_GetName($jump['variable']) . ' (#' . $jump['variable'] . ')', $months);
        }
        // Thermostate: in welchem Bereich und mit welcher Schrittweite der Assistent stellen darf.
        foreach ($list as $entry) {
            $setpoint = (string)($entry['Type'] ?? '') === 'thermostat' ? (DeviceIndex::rolesOf($entry)['setpoint'] ?? 0) : 0;
            if ($setpoint === 0 || !IPS_VariableExists($setpoint)) {
                continue;
            }
            $label = $this->entryLabel($entry);
            $range = $backend->setpointRange($setpoint);
            if ($range === null) {
                $lines[] = sprintf($this->Translate('Note: thermostat %s has no known value range, temperatures are sent unchecked'), $label);
                continue;
            }
            $unit = trim($backend->unit($setpoint));
            $number = fn (float $value): string => $this->localNumber($value, 2);
            // Ohne bekannte Schrittweite nicht „in Schritten von 0“ (B81)
            $lines[] = $range['step'] > 0
                ? sprintf($this->Translate('Thermostat %s: %s to %s %s in steps of %s'), $label, $number($range['min']), $number($range['max']), $unit === '' ? '°C' : $unit, $number($range['step']))
                : sprintf($this->Translate('Thermostat %s: %s to %s %s without a fixed step'), $label, $number($range['min']), $number($range['max']), $unit === '' ? '°C' : $unit);
        }
        // Ventile (B101): Eine Variable, deren Einträge nur Namen tragen, ist ein Status und keine Stellung (Homematic IP:
        // VALVE_STATE ist die Adaption, die Stellung steht in LEVEL; nuc 25.10.2026).
        foreach ($list as $entry) {
            foreach (array_intersect_key(DeviceIndex::rolesOf($entry), ['valve' => true, 'valve2' => true, 'valve3' => true]) as $valve) {
                $names = [];
                foreach ($backend->options($valve) ?? [] as [, $caption]) {
                    $caption = trim($caption);
                    if ($caption === '' || str_contains($caption, '%') || is_numeric(str_replace(',', '.', $caption))) {
                        $names = [];
                        break;
                    }
                    $names[] = $caption;
                }
                if ($names !== []) {
                    $lines[] = sprintf($this->Translate('Note: %s: the valve position %s has named states (%s), so it is a status and not a position; Homematic IP keeps the position in LEVEL'),
                        $this->entryLabel($entry), $named($valve), implode(', ', array_slice($names, 0, 2)) . (count($names) > 2 ? ', …' : ''));
                }
            }
        }
        // Dieselbe Leistung oder derselbe Zähler an zwei Geräten (Messsteckdose und Gerät dahinter) zählt nur einmal.
        foreach (['power', 'energy'] as $role) {
            $users = [];
            foreach ($list as $entry) {
                $variable = DeviceIndex::rolesOf($entry)[$role] ?? 0;
                if ($variable > 0) {
                    $users[$variable][] = $this->entryLabel($entry);
                }
            }
            foreach ($users as $variable => $names) {
                if (count($names) > 1) {
                    $lines[] = sprintf($this->Translate('Note: %s is used by %s and %s, consumption and power count it only once'), IPS_VariableExists($variable) ? IPS_GetName($variable) : '#' . $variable, implode(', ', array_slice($names, 0, -1)), (string)array_last($names));
                }
            }
        }
        foreach ($this->accessList() as $access) {
            if ($access['InPath'] && $access['Token'] !== '') {
                $lines[] = sprintf($this->Translate('Note: access "%s" also accepts its token as the last part of the address, for clients that cannot send a login'), $access['Name']);
            }
        }
        foreach ($this->unknownDefaultRooms() as $access => $room) {
            $lines[] = sprintf($this->Translate('Note: access "%s": default room "%s" is neither in the room list nor the room of a device, it has no effect until this is corrected'), $access, $room);
        }
        if ($this->oauthBase() !== '') {
            $lines[] = sprintf($this->Translate('Sign-in with OAuth: %s paired'), $this->countText(count($this->oauthClientRows()), '%d assistant', '%d assistants'));
        } elseif ($this->connectConfigured()) {
            $lines[] = $this->Translate('Sign-in with OAuth for the Claude app: not available right now, Symcon Connect is set up but not connected');
        } else {
            $lines[] = $this->Translate('Sign-in with OAuth for the Claude app: not available, Symcon Connect is not active');
        }
        $lines[] = $this->balanceLine();
        $lines[] = sprintf($this->Translate('%s, %s, endpoint %s'), $this->countText($count, '%d released device', '%d released devices'), $this->countText($sceneCount, '%d scene', '%d scenes'), $this->GetEndpoint());
        return implode("\n", array_merge([$ok ? 'OK' : 'ERROR'], $lines));
    }

    public function GetConfigurationForm(): string
    {
        // Ein neu geladenes Formular zeigt die gespeicherten Listen; nicht Übernommenes aus Alexa ist wieder Vorschlag.
        $this->SetBuffer('AlexaPending', '');
        // Einmal prüfen für das ganze Formular: Die Spalte „Werkzeugliste“ baut je Zugang die Werkzeugliste, und jede
        // prüfte die Listen erneut (Review 14.10.2026: über 30 volle Prüfungen bei vier Zugängen)
        return $this->checkedOnce(fn (): string => $this->configurationForm());
    }

    private function configurationForm(): string
    {
        $form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);
        $problems = $this->validateLists();
        $failedRows = ['Accesses' => [], 'Rooms' => [], 'Devices' => [], 'Scenes' => []];
        foreach ($problems as $problem) {
            $failedRows[$problem['list']][$problem['index']] = true;
        }
        // Die Listen stecken in aufklappbaren Bereichen; angepasst wird jedes Element, auch verschachtelt.
        $base = $this->oauthBase();
        $usable = $this->usableAccesses();
        $expanded = $this->expandedPanels();
        $connectConfigured = $base === '' && $this->connectConfigured();
        $adjust = function (array &$element) use (&$adjust, $failedRows, $base, $usable, $expanded, $connectConfigured): void {
            // Bereich „Endpunkt und Zugänge“: je Assistent eine Anleitung mit echten Adressen
            // (Burkhard 12.10.2026: „für einsteiger wirkt es kompliziert“).
            $name = (string)($element['name'] ?? '');
            if ($name === 'Endpoint') {
                $element['caption'] = sprintf($this->Translate('Endpoint in the home network: %s'), $this->localEndpoint());
            }
            if ($name === 'ClaudeStep1') {
                $element['caption'] = sprintf($this->Translate('1. In the Claude app open "Connectors" › "Add connector", add a custom connector with this address and sign in: %s'), $base);
            }
            if (in_array($name, ['ClaudeStep1', 'PairingRow', 'ClaudeStep2'], true)) {
                $element['visible'] = $base !== '';
            }
            // Bereiche und Unterbereiche merken sich ihren Zustand (Unterbereiche: Burkhard 12.10.2026)
            if (($element['type'] ?? '') === 'ExpansionPanel' && in_array($name, self::PANELS, true)) {
                $element['expanded'] = in_array($name, $expanded, true);
            }
            // Ohne Connect-Instanz der Hinweis, dass die App Connect braucht; ist Connect eingerichtet, aber gerade
            // getrennt, ein eigener (Burkhard 12.10.2026, Verbindungsabbruch am nuc).
            if ($name === 'ClaudeNoConnect') {
                $element['visible'] = $base === '' && !$connectConfigured;
            }
            if ($name === 'ClaudeConnectDown') {
                $element['visible'] = $base === '' && $connectConfigured;
            }
            if (in_array($name, ['PairingAccess', 'AddressAccess', 'TokenAccess'], true)) {
                $names = array_values(array_map(static fn (array $access): string => $access['Name'], array_filter($usable, static fn (array $access): bool => $name !== 'AddressAccess' || $access['InPath'])));
                $element['options'] = array_map(static fn (string $access): array => ['caption' => $access, 'value' => $access], $names);
                // Ohne benutzbaren Zugang ein leerer Eintrag: Ein Wert, den keine Auswahl kennt, lässt die Konsole das
                // Übernehmen ablehnen, und ein neuer Zugang bekommt sein Token erst beim Übernehmen (loerdy 13.10.2026)
                if ($names === []) {
                    $element['options'] = [['caption' => '-', 'value' => '']];
                }
                // Beim Kopplungscode zuerst ein Zugang, an dem schon ein Claude-Connector hängt
                $paired = $name === 'PairingAccess' ? array_values(array_intersect(array_column($this->oauthClientRows(), 'Access'), $names)) : [];
                $element['value'] = $paired[0] ?? $names[0] ?? '';
            }
            if ($name === 'Problems') {
                $element['values'] = $this->problemRows();
            }
            if ($name === 'PanelTrouble') {
                $element['caption'] = $this->troubleCaption();
            }
            if ($name === 'OAuthClients') {
                $rows = array_map(fn (array $row): array => $row + ['Revoke' => '✖ ' . $this->Translate('revoke')], $this->oauthClientRows());
                $element['values'] = $rows;
                $element['rowCount'] = max(1, min(8, count($rows)));
                $element['visible'] = $base !== '' && $rows !== [];
            }
            if ($name === 'Accesses') {
                // Eine neue Zeile bekommt ihr Token als Startwert der Spalte, gespeichert mit „Übernehmen“
                // (Store-Richtlinie 13); nach jedem Hinzufügen setzt UIAccessAdded einen neuen.
                foreach ($element['columns'] as &$column) {
                    if ($column['name'] === 'Token') {
                        $column['add'] = self::newToken();
                    }
                }
                unset($column);
                // Nur die Spalte Verbindung; die Konsole ergänzt die gespeicherten Zeilen der Reihe nach,
                // die Tokens kommen also nicht in die Werte.
                $element['values'] = array_map(fn (array $access): array => ['Connection' => $this->connectionOf($access), 'Tools' => $this->toolListStatus($access)], $this->accessList());
                // So hoch wie die Liste, ab mehr als fünf Zugängen mit Scrollbalken (Burkhard 12.10.2026)
                $element['rowCount'] = max(3, min(5, count($this->accessList())));
            }

            if (($element['name'] ?? '') === 'Devices') {
                // Der Dialog einer Zeile hängt vom Gerätetyp ab und entsteht deshalb bei jedem Öffnen
                // neu; die Vorlage dafür steht als „form“ der Liste in der form.json.
                $element['form'] = "return json_decode(HAGT_UIDeviceForm(\$id, \$Devices['Type'] ?? 'light', \$Devices['Room'] ?? '', \$Devices['MeteredBy'] ?? 0), true);";
                // Die sichtbaren Spalten zu den Variablen sind Text, den das Modul füllt: der Name der
                // Variable oder „-“. Eine Variablenauswahl als Spalte zeigte für jedes leere Feld „Kein(e)“.
                $list = json_decode($this->ReadPropertyString('Devices'), true);
                $element['values'] = array_map(fn (array $row): array => $this->deviceLabels($row), is_array($list) ? array_values($list) : []);
            }
            // Raumliste: die Texte zu den Variablen für Temperatur und Luftfeuchte des Raums
            if (($element['name'] ?? '') === 'Rooms') {
                $element['values'] = array_map(fn (array $row): array => $this->roomLabels($row), $this->listProperty('Rooms'));
            }
            // Quellen der Bilanz (B82): Dialog je Art wie bei den Geräten, sichtbar sind die Namen der Variablen
            if (($element['name'] ?? '') === 'Sources') {
                $element['form'] = "return json_decode(HAGT_UISourceForm(\$id, \$Sources['Type'] ?? 'grid', \$Sources['PowerOut'] ?? 0), true);";
                $element['values'] = array_map(fn (array $row): array => $this->sourceLabels($row), $this->storedSources());
            }
            // Räume der Geräteliste, die in der Raumliste fehlen (B75); der Dialog zeigt den eigenen Raum mit Zusatz (B97)
            if (($element['name'] ?? '') === 'DefaultRoomsUnknown') {
                $unknown = $this->unknownDefaultRooms();
                $element['visible'] = $unknown !== [];
                $element['caption'] = sprintf($this->Translate('These default rooms are neither in the room list nor the room of a device and have no effect: %s'),
                    implode(', ', array_map(fn (string $access, string $room): string => sprintf($this->Translate('%s (access "%s")'), $room, $access), array_keys($unknown), $unknown)));
            }
            if (($element['name'] ?? '') === 'RoomsMissing') {
                $missing = $this->missingRooms();
                $element['visible'] = $missing !== [];
                $element['caption'] = sprintf($this->Translate('These rooms of the device list are missing in the room list: %s. In the device dialog they carry the note "not in the room list".'), implode(', ', $missing));
            }

            // Fehlerhafte Zeilen rot. Die Konsole ergänzt die gespeicherten Zeilen der Reihe nach um
            // die Werte aus „values“, auch um die Farbe; die Sortierung in der Ansicht stört das nicht.
            if (isset($failedRows[$element['name'] ?? ''])) {
                $count = count($this->listProperty($element['name']));
                for ($index = 0; $index < $count; $index++) {
                    $element['values'][$index] = ($element['values'][$index] ?? []) + ['rowColor' => isset($failedRows[$element['name']][$index]) ? self::ROW_COLOR_ERROR : ''];
                }
            }
            foreach (array_keys($element['items'] ?? []) as $child) {
                if (is_array($element['items'][$child])) {
                    $adjust($element['items'][$child]);
                }
            }
        };
        // Jeder Bereich und Unterbereich steht so, wie der Anwender ihn zuletzt gelassen hat; anfangs sind
        // alle zu (Burkhard, 10.10.2026: einheitlich, und den Zustand merken). Das setzt $adjust.
        foreach (array_keys($form['elements']) as $index) {
            $adjust($form['elements'][$index]);
        }

        // Vorschlag aus Alexa nur, wenn es eine Alexa-Instanz gibt; die erste ist vorgewählt.
        // Auswahl und Knopf stehen zusammen in einer Zeile (RowLayout).
        $alexas = IPS_GetInstanceListByModuleID(AlexaImport::MODULE_ID);
        foreach ($form['actions'] as &$row) {
            foreach ($row['items'] ?? [] as $index => $action) {
                if (($action['name'] ?? '') === 'AlexaInstance') {
                    $row['items'][$index]['options'] = array_map(static fn (int $id): array => ['caption' => IPS_GetName($id) . ' (#' . $id . ')', 'value' => $id], $alexas);
                    $row['items'][$index]['value'] = $alexas[0] ?? 0;
                }
                if (in_array($action['name'] ?? '', ['AlexaInstance', 'ImportAlexa'], true)) {
                    $row['items'][$index]['visible'] = $alexas !== [];
                }
            }
        }
        unset($row);

        // Die Fehler stehen oben im Formular, nicht nur im Log.
        if ($problems !== []) {
            $heading = $this->endpointClosed($problems) ? $this->closedHeading($problems) : 'Faulty entries are disabled until they are corrected';
            $labels = [['type' => 'Label', 'name' => 'ListErrors', 'caption' => $this->Translate($heading) . ':', 'bold' => true, 'color' => self::LABEL_COLOR_ERROR]];
            foreach ($problems as $number => $problem) {
                $labels[] = ['type' => 'Label', 'name' => 'ListError' . $number, 'caption' => $problem['text'], 'color' => self::LABEL_COLOR_ERROR];
            }
            array_splice($form['elements'], 0, 0, $labels);
        }
        return (string)json_encode($form);
    }

    /**
     * Nur für das Konfigurationsformular: liefert den Bearbeitungsdialog einer Zeile der
     * Freigabeliste als JSON. Sichtbar sind die Fähigkeiten, die der Gerätetyp haben kann.
     */
    public function UIDeviceForm(string $Type, string $Room = '', int $MeteredBy = 0): string
    {
        $type = array_key_exists($Type, DeviceIndex::TYPES) ? $Type : array_key_first(DeviceIndex::TYPES);
        $form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);
        $dialog = [];
        $typeOptions = [];
        foreach (self::allElements($form['elements']) as $element) {
            if (($element['name'] ?? '') === 'Devices') {
                $dialog = $element['form'];
                $typeOptions = array_column($element['columns'], 'edit', 'name')['Type']['options'];
            }
        }
        $fields = $this->deviceDialogFields($type);
        foreach ($dialog as &$element) {
            // Die drei Ventile stehen nebeneinander in einer Zeile (B101, Burkhard 25.10.2026)
            foreach ($element['items'] ?? [] as $index => $item) {
                $field = $fields[(string)($item['name'] ?? '')] ?? null;
                if ($field !== null) {
                    $element['items'][$index]['visible'] = $field['visible'];
                    $element['items'][$index]['caption'] = $field['caption'];
                }
            }
            $name = (string)($element['name'] ?? '');
            if ($name === 'Type') {
                // Die Typen stehen nur einmal in der form.json, bei der Spalte der Liste.
                $element['options'] = $typeOptions;
            }
            if (isset($fields[$name])) {
                $element['visible'] = $fields[$name]['visible'];
                if ($fields[$name]['caption'] !== '') {
                    $element['caption'] = $fields[$name]['caption'];
                }
            } elseif (isset($element['caption'])) {
                $element['caption'] = $this->Translate($element['caption']);
            }
            foreach ($element['options'] ?? [] as $index => $option) {
                $element['options'][$index]['caption'] = $this->Translate($option['caption']);
            }
            // Raum als Auswahl (B75, Wunsch doctee t/144611 #16, Burkhard 13.10.2026: ein angelegter Raum oder keiner):
            // „-“ und die Räume der Raumliste, Raumnamen ohne Übersetzung. Die Konsole füllt das Feld mit dem Wert der
            // Zeile; steht der nicht wörtlich in der Raumliste (Alias, andere Schreibweise, fehlender Raum), bekommt er
            // einen eigenen Eintrag: Ein Wert ohne Eintrag ließe die Konsole das Übernehmen ablehnen (loerdy 13.10.2026).
            if ($name === 'Room') {
                $rooms = $this->roomIndex()->names();
                sort($rooms, SORT_STRING | SORT_FLAG_CASE);
                $element['options'] = array_merge([['caption' => '-', 'value' => '']], array_map(static fn (string $room): array => ['caption' => $room, 'value' => $room], $rooms));
                $element['value'] = trim($Room) === '' ? '' : $Room;
                if (!in_array($element['value'], array_column($element['options'], 'value'), true)) {
                    $listed = $this->roomIndex()->nameOf($Room);
                    $element['options'][] = ['caption' => $listed !== null ? trim($Room) . ' (' . $listed . ')' : sprintf($this->Translate('%s (not in the room list)'), trim($Room)), 'value' => $Room];
                }
            }
            // „gemessen von“ (B82): „-“ und die Zähler der gespeicherten Liste, Wert ist ihre Energievariable. Ein neuer
            // Zähler erscheint erst nach dem Übernehmen, wie ein neuer Raum. Ein Wert ohne Zähler bekommt einen eigenen
            // Eintrag, sonst ließe die Konsole das Übernehmen nicht zu.
            if ($name === 'MeteredBy') {
                $element['options'] = [['caption' => '-', 'value' => 0]];
                foreach ($this->deviceList() as $row) {
                    $energy = DeviceIndex::rolesOf($row)['energy'] ?? 0;
                    if ((string)($row['Type'] ?? '') === 'meter' && $energy > 0) {
                        $room = trim((string)($row['Room'] ?? ''));
                        $element['options'][] = ['caption' => trim((string)($row['Name'] ?? '')) . ($room === '' ? '' : ' (' . $room . ')'), 'value' => $energy];
                    }
                }
                $element['value'] = $MeteredBy > 1 ? $MeteredBy : 0;
                if (!in_array($element['value'], array_column($element['options'], 'value'), true)) {
                    $element['options'][] = ['caption' => sprintf($this->Translate('#%d (no meter in the list)'), $MeteredBy), 'value' => $MeteredBy];
                }
            }
        }
        unset($element);
        return (string)json_encode($dialog);
    }

    /**
     * Nur für das Konfigurationsformular, Knopf „Geräte aus Alexa vorschlagen“: öffnet das
     * Vorschlagsfenster mit einem Haken je Zeile. Die Freigabeliste bleibt unberührt; die Vorschläge
     * liegen im Buffer, bis UIApplyAlexa die angehakten übernimmt. Gibt die Meldung zurück.
     */
    public function UIImportAlexa(int $AlexaID): string
    {
        if ($AlexaID <= 0 || !IPS_InstanceExists($AlexaID) || IPS_GetInstance($AlexaID)['ModuleInfo']['ModuleID'] !== AlexaImport::MODULE_ID) {
            return $this->Translate('Choose an Alexa instance.');
        }
        $config = json_decode(IPS_GetConfiguration($AlexaID), true);
        $info = static function (int $id): ?array {
            if (!IPS_VariableExists($id)) {
                return null;
            }
            // Das Profil verrät einen Rollladen, der nur Fahrbefehle kennt (~ShutterMoveStop).
            $variable = IPS_GetVariable($id);
            $profile = $variable['VariableCustomProfile'] !== '' ? $variable['VariableCustomProfile'] : $variable['VariableProfile'];
            if ($profile === '') {
                $profile = (string)(IPS_GetVariablePresentation($id)['PROFILE'] ?? '');
            }
            return ['parent' => IPS_GetParent($id), 'path' => IPS_GetLocation($id), 'profile' => $profile];
        };
        // Schon eingetragen, aber noch nicht übernommen zählt als freigegeben, sonst käme es doppelt in die Liste.
        $pending = $this->alexaPending();
        $result = AlexaImport::propose(is_array($config) ? $config : [], $info, array_merge($this->deviceList(), $pending['Devices']),
            new RoomIndex(array_merge($this->listProperty('Rooms'), $pending['Rooms'])), fn (string $text): string => $this->Translate($text));
        $this->SetBuffer('AlexaProposals', (string)json_encode($result['rows']));
        // Etage und Alias der Räume aus dem Objektbaum, für die Raumliste beim Freigeben.
        $this->SetBuffer('AlexaRooms', (string)json_encode($result['rooms']));
        // Burkhard, 10.10.2026: „Übernehmen“ in der Liste hieß alles oder nichts; im Fenster wählt
        // der Anwender je Zeile.
        $this->UpdateFormField('AlexaProposals', 'values', (string)json_encode($this->proposalValues($result['rows'], true)));
        $this->UpdateFormField('AlexaSummary', 'caption', $result['message']);
        $this->UpdateFormField('AlexaPopup', 'visible', true);
        return $result['message'];
    }

    /**
     * Nur für das Vorschlagsfenster, Knopf „Ausgewählte freigeben“: trägt die angehakten Vorschläge in die
     * Geräteliste des Formulars ein, neue Räume in die Raumliste. Gespeichert wird erst mit „Übernehmen“
     * (Store-Richtlinie 13: Properties gehören dem Anwender, Review 28.10.2026).
     *
     * @param string $Selected JSON-Liste der Nummern der angehakten Vorschläge
     */
    public function UIApplyAlexa(string $Selected): string
    {
        $rows = json_decode($this->GetBuffer('AlexaProposals'), true);
        if (!is_array($rows) || $rows === []) {
            return $this->Translate('Propose devices first.');
        }
        // Je angehakter Zeile die Nummer und der Raum aus dem Fenster; eine bloße Nummer behält den Raum.
        $selection = json_decode($Selected, true);
        $pending = $this->alexaPending();
        $storedRooms = $this->listProperty('Rooms');
        $rooms = new RoomIndex(array_merge($storedRooms, $pending['Rooms']));
        $chosen = [];
        $newRooms = [];
        foreach (is_array($selection) ? $selection : [] as $item) {
            [$index, $room] = is_array($item) ? [$item[0] ?? null, $item[1] ?? null] : [$item, null];
            if (!is_int($index) || !isset($rows[$index])) {
                continue;
            }
            $row = $rows[$index];
            if (is_string($room)) {
                // Ein Alias wird zum Namen der Raumliste, sonst hielte der Selbsttest den Raum für unbekannt.
                $room = trim($room);
                $row['Room'] = $rooms->nameOf($room) ?? $room;
                if ($row['Room'] !== '' && $rooms->nameOf($row['Room']) === null) {
                    $newRooms[DeviceIndex::normalize($row['Room'])] ??= $row['Room'];
                }
            }
            $chosen[] = $row;
        }
        if ($chosen === []) {
            return $this->Translate('Nothing was selected.');
        }
        $pending['Devices'] = array_merge($pending['Devices'], $chosen);
        if ($newRooms !== []) {
            $proposed = [];
            foreach (json_decode($this->GetBuffer('AlexaRooms'), true) ?: [] as $room) {
                $proposed[DeviceIndex::normalize((string)$room['Name'])] = $room;
            }
            $added = array_map(static fn (string $name): array => [
                'Name'    => $name,
                'Aliases' => (string)($proposed[DeviceIndex::normalize($name)]['Aliases'] ?? ''),
                'Floor'   => (string)($proposed[DeviceIndex::normalize($name)]['Floor'] ?? ''),
            ], array_values($newRooms));
            $pending['Rooms'] = array_merge($pending['Rooms'], $added);
        }
        // Die Listen im Formular entstehen aus den gespeicherten und allem, was seit dem Öffnen eingetragen wurde;
        // ein zweiter Vorschlag vor dem Übernehmen verliert so das erste nicht. Ungespeicherte Änderungen von Hand an
        // diesen Listen gehen verloren (steht in der README).
        $this->SetBuffer('AlexaPending', (string)json_encode($pending));
        $this->UpdateFormField('Devices', 'values', (string)json_encode($this->listValues('Devices', array_merge($this->deviceList(), $pending['Devices']))));
        if ($pending['Rooms'] !== []) {
            $this->UpdateFormField('Rooms', 'values', (string)json_encode($this->listValues('Rooms', array_merge($storedRooms, $pending['Rooms']))));
        }
        $this->SetBuffer('AlexaProposals', '');
        $this->UpdateFormField('AlexaPopup', 'visible', false);
        // Ein Popup-Knopf zeigt jede Ausgabe rot im Popup, außer sie beginnt mit „MESSAGE:“ (Doku
        // PopupAlert, buttons). Absagen bleiben rot im offenen Fenster, der Erfolg schließt es.
        return 'MESSAGE:' . ($newRooms === []
            ? sprintf($this->Translate('%d device(s) added to the device list, save them with "Apply".'), count($chosen))
            : sprintf($this->Translate('%d device(s) added to the device list and %d room(s) to the room list, save them with "Apply".'), count($chosen), count($newRooms)));
    }

    /**
     * Aus Alexa eingetragene, noch nicht übernommene Geräte und Räume (Buffer `AlexaPending`), bis zum nächsten
     * Übernehmen oder Öffnen des Formulars.
     *
     * @return array{Devices: list<array<string, mixed>>, Rooms: list<array<string, mixed>>}
     */
    private function alexaPending(): array
    {
        $pending = json_decode($this->GetBuffer('AlexaPending'), true);
        return [
            'Devices' => is_array($pending['Devices'] ?? null) ? array_values($pending['Devices']) : [],
            'Rooms'   => is_array($pending['Rooms'] ?? null) ? array_values($pending['Rooms']) : [],
        ];
    }

    /**
     * Ganze Zeilen einer Liste für UpdateFormField: Anders als beim Laden des Formulars ergänzt die Konsole hier
     * nichts aus der Property. Dazu wie in configurationForm() die Beschriftungen der Geräte und die Farbe
     * fehlerhafter gespeicherter Zeilen; Spalten ohne edit speichert die Konsole nicht.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function listValues(string $list, array $rows): array
    {
        $failed = [];
        foreach ($this->validateLists() as $problem) {
            if ($problem['list'] === $list) {
                $failed[$problem['index']] = true;
            }
        }
        $values = [];
        foreach (array_values($rows) as $index => $row) {
            // Eine Raumzeile aus der Zeit vor den Klimaspalten oder aus dem Alexa-Vorschlag hat sie noch nicht
            $values[] = array_merge($row + ($list === 'Rooms' ? array_fill_keys(array_keys(self::ROOM_CLIMATE), 0) : []), match ($list) {
                'Devices' => $this->deviceLabels($row),
                'Rooms'   => $this->roomLabels($row),
                default   => [],
            }, ['rowColor' => isset($failed[$index]) ? self::ROW_COLOR_ERROR : '']);
        }
        return $values;
    }

    /**
     * Nur für das Vorschlagsfenster, Knöpfe „Alle anhaken“ und „Keine anhaken“: setzt den Haken
     * jeder Zeile neu.
     */
    public function UISetAlexaTakes(bool $Take): void
    {
        $rows = json_decode($this->GetBuffer('AlexaProposals'), true);
        if (is_array($rows) && $rows !== []) {
            $this->UpdateFormField('AlexaProposals', 'values', (string)json_encode($this->proposalValues($rows, $Take)));
        }
    }

    /**
     * Zeilen des Vorschlagsfensters: Haken, Raum, Name, Typ in der Sprache der Anlage, Alias, Nummer.
     *
     * @param list<array<string, mixed>> $rows Vorschläge aus AlexaImport
     * @return list<array<string, mixed>>
     */
    private function proposalValues(array $rows, bool $take): array
    {
        $captions = $this->typeCaptions();
        $values = [];
        foreach ($rows as $index => $row) {
            $values[] = ['Take' => $take, 'Room' => $row['Room'], 'Name' => $row['Name'], 'Type' => $captions[$row['Type']] ?? $row['Type'], 'Aliases' => $row['Aliases'], 'Index' => $index];
        }
        return $values;
    }

    /**
     * Alle Elemente eines Formulars, auch die in aufklappbaren Bereichen (ExpansionPanel) und Zeilen.
     *
     * @param list<array<string, mixed>> $elements
     * @return list<array<string, mixed>>
     */
    private static function allElements(array $elements): array
    {
        $all = [];
        foreach ($elements as $element) {
            $all[] = $element;
            if (is_array($element['items'] ?? null)) {
                $all = array_merge($all, self::allElements($element['items']));
            }
        }
        return $all;
    }

    /** @return list<string> Namen der aufgeklappten Bereiche; vor dem Neuladen der Bibliothek fehlt das Attribut */
    private function expandedPanels(): array
    {
        $raw = $this->ReadAttributeString('ExpandedPanels');
        $list = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($list) ? array_values(array_intersect(self::PANELS, $list)) : [];
    }

    /** @return array<string, string> Gerätetyp => Beschriftung aus der Typauswahl der form.json, übersetzt */
    private function typeCaptions(): array
    {
        $form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);
        foreach (self::allElements($form['elements']) as $element) {
            if (($element['name'] ?? '') === 'Devices') {
                $options = array_column($element['columns'], 'edit', 'name')['Type']['options'];
                return array_map(fn (string $caption): string => $this->Translate($caption), array_column($options, 'caption', 'value'));
            }
        }
        return [];
    }

    /**
     * Nur für das Konfigurationsformular: ein Bereich wurde auf- oder zugeklappt. Die Konsole meldet
     * nur den Klick, deshalb wechselt der gemerkte Zustand jedes Mal.
     */
    public function UITogglePanel(string $Panel): void
    {
        if (!in_array($Panel, self::PANELS, true)) {
            return;
        }
        $expanded = $this->expandedPanels();
        $expanded = in_array($Panel, $expanded, true) ? array_values(array_diff($expanded, [$Panel])) : array_merge($expanded, [$Panel]);
        $this->WriteAttributeString('ExpandedPanels', (string)json_encode($expanded));
    }

    /**
     * Nur für den Bearbeiten-Dialog eines Zugangs („Neues Token“): schreibt ein neues Token in das unsichtbare Feld
     * „Token“, gespeichert wird es mit OK und „Übernehmen“. Gezeigt wird es nicht; dafür gibt es „Token anzeigen“ und
     * „Adresse anzeigen“.
     */
    public function UIGenerateToken(): string
    {
        $this->UpdateFormField('Token', 'value', self::newToken());
        return $this->Translate('A new token has been created. It takes effect when you close this dialog with OK and then press "Apply". You can then show it under "Connect other assistants" ("Show token") or "Connect Home Assistant" ("Show address").');
    }

    /**
     * Nur für die Zugangsliste (onAdd): Die nächste neue Zeile bekommt ein anderes Token als Startwert, sonst hätten
     * zwei Zeilen, die vor dem Übernehmen hinzukommen, dasselbe.
     */
    public function UIAccessAdded(): void
    {
        $form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);
        foreach (self::allElements($form['elements']) as $element) {
            if (($element['name'] ?? '') === 'Accesses') {
                $index = array_search('Token', array_column($element['columns'], 'name'), true);
                if ($index !== false) {
                    $this->UpdateFormField('Accesses', 'columns.' . $index . '.add', self::newToken());
                }
            }
        }
    }

    /** Neues Token eines Zugangs: 64 Hex-Zeichen. */
    private static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Nur für das Formular: das Token eines Zugangs für Clients, die es im Header schicken, erst auf Knopfdruck. */
    public function UIShowToken(string $AccessName): void
    {
        foreach ($this->usableAccesses() as $access) {
            if ($access['Name'] === trim($AccessName)) {
                $this->showSecret(sprintf($this->Translate('Token of the access "%s":'), $access['Name']), $access['Token']);
                return;
            }
        }
        $this->showSecret(sprintf($this->Translate('There is no usable access named "%s"'), $AccessName), '');
    }

    /**
     * Öffnet das Fenster „Kopieren“ mit einem breiten Textfeld. Als Ausgabe eines Knopfs öffnete die Konsole eine
     * Adresse im Browser, und ein Token passte nicht in das Meldungsfenster (Burkhard 12.10.2026). Ohne Wert nur
     * der Hinweis.
     */
    private function showSecret(string $caption, string $value): void
    {
        $this->UpdateFormField('SecretCaption', 'caption', $caption);
        $this->UpdateFormField('SecretValue', 'value', $value);
        $this->UpdateFormField('SecretValue', 'visible', $value !== '');
        $this->UpdateFormField('SecretPopup', 'visible', true);
    }

    /**
     * Nur für das Formular: die Adresse mit Token eines Zugangs im Heimnetz, zum Eintragen in Home
     * Assistant, im Fenster „Kopieren“. Erst auf Knopfdruck, damit das Token nicht im Formular steht.
     */
    public function UIShowAddress(string $AccessName): void
    {
        foreach ($this->usableAccesses() as $access) {
            if ($access['Name'] !== trim($AccessName)) {
                continue;
            }
            if (!$access['InPath']) {
                $this->showSecret(sprintf($this->Translate('The access "%s" does not accept its token in the address. Tick "Token also in the address" for it first.'), $access['Name']), '');
                return;
            }
            $this->showSecret(sprintf($this->Translate('Address with token of the access "%s":'), $access['Name']), $this->localEndpoint() . '/' . $access['Token']);
            return;
        }
        $this->showSecret(sprintf($this->Translate('There is no usable access named "%s"'), $AccessName), '');
    }

    /**
     * Nur für das Konfigurationsformular: liefert den Bearbeitungsdialog einer Zeile der Liste „Quellen“ als JSON (B82).
     * Sichtbar und beschriftet sind die Felder der Art: Netz mit Bezug und Einspeisung, PV nur mit dem Ertrag, Batterie mit
     * entladen und geladen.
     */
    public function UISourceForm(string $Type, int $PowerOut = 0): string
    {
        $type = array_key_exists($Type, DeviceIndex::SOURCE_KEYS) ? $Type : 'grid';
        $form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);
        $dialog = [];
        $typeOptions = [];
        foreach (self::allElements($form['elements']) as $element) {
            if (($element['name'] ?? '') === 'Sources') {
                $dialog = $element['form'];
                $typeOptions = array_column($element['columns'], 'edit', 'name')['Type']['options'];
            }
        }
        $fields = $this->sourceDialogFields($type, $PowerOut);
        foreach ($dialog as &$element) {
            $name = (string)($element['name'] ?? '');
            if ($name === 'Type') {
                $element['options'] = $typeOptions;
            }
            if (isset($fields[$name])) {
                $element['visible'] = $fields[$name]['visible'];
                $element['caption'] = $fields[$name]['caption'];
            } elseif (isset($element['caption'])) {
                $element['caption'] = $this->Translate($element['caption']);
            }
            foreach ($element['options'] ?? [] as $index => $option) {
                $element['options'][$index]['caption'] = $this->Translate($option['caption']);
            }
            // Ein unbekannter Typ (per Skript gesetzt) braucht einen Eintrag, sonst verweigert die Konsole das Übernehmen
            // („Aktueller Wert ist nicht verfügbar“; Review 18.10.2026, N9). Die Zeile ist ohnehin gesperrt und rot.
            if ($name === 'Type' && $Type !== '' && !array_key_exists($Type, DeviceIndex::SOURCE_KEYS)) {
                $element['options'][] = ['caption' => sprintf($this->Translate('%s (unknown type)'), $Type), 'value' => $Type];
            }
        }
        unset($element);
        return (string)json_encode($dialog);
    }

    /**
     * Nur für das Konfigurationsformular: Im offenen Dialog einer Quelle folgen die Felder der Art und die Textspalten den
     * gewählten Variablen. Was die Art nicht hat (bei PV der zweite Zähler, die zweite Leistung, die Umkehr), wird leer.
     */
    public function UISourceChanged(string $Type, int $EnergyIn, int $EnergyOut, int $PowerIn, int $PowerOut): void
    {
        $type = array_key_exists($Type, DeviceIndex::SOURCE_KEYS) ? $Type : 'grid';
        $row = ['Type' => $type, 'EnergyIn' => $EnergyIn, 'EnergyOut' => $EnergyOut, 'PowerIn' => $PowerIn, 'PowerOut' => $PowerOut];
        foreach ($this->sourceDialogFields($type, $PowerOut) as $name => $field) {
            $this->UpdateFormField($name, 'visible', $field['visible']);
            $this->UpdateFormField($name, 'caption', $field['caption']);
            if (!$field['visible']) {
                $this->UpdateFormField($name, 'value', $name === 'Invert' ? false : 0);
                $row[$name] = 0;
            }
        }
        foreach ($this->sourceLabels($row) as $name => $label) {
            $this->UpdateFormField($name, 'value', $label);
        }
    }

    /**
     * Felder des Dialogs einer Quelle, die von der Art abhängen.
     *
     * @return array<string, array{visible: bool, caption: string}>
     */
    private function sourceDialogFields(string $type, int $powerOut = 0): array
    {
        $captions = match ($type) {
            'solar'   => ['Solar production (energy meter)', null, 'Solar power', null, null],
            'battery' => ['Battery discharge (energy meter)', 'Battery charge (energy meter)', 'Battery discharge power (alone with a sign: negative = charging)', 'Battery charge power', 'Reverse sign (positive = charging)'],
            default   => ['Grid import (energy meter)', 'Grid export (energy meter)', 'Grid import power (alone with a sign: negative = export)', 'Grid export power', 'Reverse sign (positive = grid export)'],
        };
        $fields = [];
        foreach (['EnergyIn', 'EnergyOut', 'PowerIn', 'PowerOut', 'Invert'] as $number => $name) {
            $fields[$name] = ['visible' => $captions[$number] !== null, 'caption' => $this->Translate($captions[$number] ?? ['Energy meter', 'Second energy meter', 'Power', 'Second power', 'Reverse sign'][$number])];
        }
        // Mit zweiter Leistung gibt es kein Vorzeichen zu drehen; der Haken wirkte nicht (Review 18.10.2026, N10)
        $fields['Invert']['visible'] = $fields['Invert']['visible'] && $powerOut <= 1;
        return $fields;
    }

    /**
     * Textspalten einer Quelle: die Namen der Zähler bzw. Leistungen, bei Netz und Batterie beide mit „/“, sonst „-“.
     *
     * @return array{EnergyLabel: string, PowerLabel: string}
     */
    private function sourceLabels(array $row): array
    {
        $nameOf = static function (int $variableId): string {
            if ($variableId <= 1) {
                return '-';
            }
            return IPS_VariableExists($variableId) ? IPS_GetName($variableId) : '#' . $variableId . ' ?';
        };
        $two = (DeviceIndex::SOURCE_KEYS[(string)($row['Type'] ?? '')][1] ?? null) !== null;
        $labels = [];
        foreach (['EnergyLabel' => ['EnergyIn', 'EnergyOut'], 'PowerLabel' => ['PowerIn', 'PowerOut']] as $label => [$in, $out]) {
            $names = $two ? [$nameOf((int)($row[$in] ?? 0)), $nameOf((int)($row[$out] ?? 0))] : [$nameOf((int)($row[$in] ?? 0))];
            $labels[$label] = array_unique($names) === ['-'] ? '-' : implode(' / ', $names);
            // Eine Leistung allein im ersten Feld ist ein Sensor mit Vorzeichen und vollständig; „/ -“ sah nach einem
            // fehlenden Feld aus (Burkhard 17.10.2026). Bei den Zählern fehlt dann wirklich etwas, dort bleibt es.
            if ($label === 'PowerLabel' && $two && $names[0] !== '-' && $names[1] === '-') {
                $labels[$label] = $names[0] . ' ' . $this->Translate('(signed)');
            }
        }
        return $labels;
    }

    /**
     * Nur für das Konfigurationsformular: passt den geöffneten Bearbeitungsdialog an, wenn dort
     * ein anderer Gerätetyp oder eine andere Variable gewählt wird. Die Felder folgen dem Typ, und
     * die Texte für die Spalten der Liste folgen den gewählten Variablen.
     */
    public function UIDeviceChanged(string $Type, int $StateVariableID, int $LevelVariableID, int $MovingVariableID = 0, int $PowerVariableID = 0, int $EnergyVariableID = 0, int $StopVariableID = 0, int $SetpointVariableID = 0, int $ColorTempVariableID = 0, int $ColorVariableID = 0, int $PlaybackVariableID = 0, int $VolumeVariableID = 0, int $MuteVariableID = 0, int $TitleVariableID = 0, int $ArtistVariableID = 0, int $HumidityVariableID = 0, int $ModeVariableID = 0, int $FanVariableID = 0, int $HeatVariableID = 0, int $HeatPowerVariableID = 0, int $ValveVariableID = 0, int $Valve2VariableID = 0, int $Valve3VariableID = 0, int $ImageMediaID = 0, int $InsideVariableID = 0, int $SwitchVariableID = 0, int $OperationVariableID = 0, int $RemainingVariableID = 0, int $SlatsVariableID = 0): void
    {
        $type = array_key_exists($Type, DeviceIndex::TYPES) ? $Type : array_key_first(DeviceIndex::TYPES);
        foreach ($this->deviceDialogFields($type) as $name => $field) {
            $this->UpdateFormField($name, 'visible', $field['visible']);
            // Die Zeile der Ventile (RowLayout) hat keine Beschriftung
            if ($field['caption'] !== '') {
                $this->UpdateFormField($name, 'caption', $field['caption']);
            }
            // Ein ausgeblendetes „gemessen von“ wird geleert, sonst bliebe ein alter Wert unsichtbar stehen (Review M5)
            if ($name === 'MeteredBy' && !$field['visible']) {
                $this->UpdateFormField($name, 'value', 0);
            }
        }
        foreach ($this->deviceLabels(['Type' => $type, 'StateVariableID' => $StateVariableID, 'LevelVariableID' => $LevelVariableID, 'MovingVariableID' => $MovingVariableID, 'PowerVariableID' => $PowerVariableID, 'EnergyVariableID' => $EnergyVariableID, 'StopVariableID' => $StopVariableID, 'SetpointVariableID' => $SetpointVariableID, 'ColorTempVariableID' => $ColorTempVariableID, 'ColorVariableID' => $ColorVariableID,
            'PlaybackVariableID' => $PlaybackVariableID, 'VolumeVariableID' => $VolumeVariableID, 'MuteVariableID' => $MuteVariableID, 'TitleVariableID' => $TitleVariableID, 'ArtistVariableID' => $ArtistVariableID, 'HumidityVariableID' => $HumidityVariableID, 'ModeVariableID' => $ModeVariableID, 'FanVariableID' => $FanVariableID,
            'HeatVariableID' => $HeatVariableID, 'HeatPowerVariableID' => $HeatPowerVariableID, 'ValveVariableID' => $ValveVariableID, 'Valve2VariableID' => $Valve2VariableID,
            'Valve3VariableID' => $Valve3VariableID, 'ImageMediaID' => $ImageMediaID, 'InsideVariableID' => $InsideVariableID, 'SwitchVariableID' => $SwitchVariableID,
            'OperationVariableID' => $OperationVariableID, 'RemainingVariableID' => $RemainingVariableID, 'SlatsVariableID' => $SlatsVariableID]) as $name => $label) {
            $this->UpdateFormField($name, 'value', $label);
        }
    }

    /**
     * Die Kopfzeilen, die das Protokoll 2026-07-28 mit dem Körper vergleicht; Symcon legt sie wie PHP als HTTP_* ab.
     *
     * @return array<string, string> Namen klein
     */
    private static function mcpHeaders(array $server): array
    {
        $headers = [];
        foreach (['mcp-protocol-version' => 'HTTP_MCP_PROTOCOL_VERSION', 'mcp-method' => 'HTTP_MCP_METHOD', 'mcp-name' => 'HTTP_MCP_NAME'] as $name => $key) {
            if (isset($server[$key])) {
                $headers[$name] = trim((string)$server[$key]);
            }
        }
        return $headers;
    }

    /** Namen im Heimnetz, unter denen der Rechnername der Anlage erreichbar sein kann (Origin-Prüfung). */
    private const LOCAL_SUFFIXES = ['local', 'fritz.box', 'lan', 'home.arpa', 'home', 'internal'];

    /**
     * Zeigt eine Origin-Kopfzeile auf diese Anlage? Verglichen wird der Name ohne Port mit den eigenen Namen: IP-Adressen,
     * localhost, Rechnername (auch mit LOCAL_SUFFIXES) und die Connect-Adresse. Bis build 171 mit der Host-Kopfzeile, die
     * bei DNS-Rebinding aber denselben fremden Namen trägt wie die Origin (Review 14.10.2026).
     */
    private function originAllowed(string $origin): bool
    {
        $hostOf = static function (string $url): string {
            $parts = parse_url($url);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return '';
            }
            return trim(strtolower($parts['host']), '[]');
        };
        $given = $hostOf($origin);
        if ($given === '') {
            return false;
        }
        $own = ['localhost', '127.0.0.1', '::1', $this->localAddress(), $hostOf($this->connectUrl())];
        if (function_exists('Sys_GetNetworkInfo')) {
            foreach (Sys_GetNetworkInfo() as $adapter) {
                $own[] = strtolower((string)($adapter['IP'] ?? ''));
            }
        }
        $name = strtolower(explode('.', $this->hostName())[0]);
        if ($name !== '') {
            $own[] = $name;
            foreach (self::LOCAL_SUFFIXES as $suffix) {
                $own[] = $name . '.' . $suffix;
            }
        }
        return in_array($given, array_filter($own), true);
    }

    /** Rechnername der Anlage. */
    protected function hostName(): string
    {
        return (string)gethostname();
    }

    /**
     * Vorlagen (Prompts) für einen Zugang nach der Freigabeliste: „Haus verlassen“, „Gute Nacht“, „Energiebericht“
     * (Backlog B63). Ein Nur-Lese-Zugang bekommt keine Frage nach dem Schalten.
     */
    private function promptCatalog(?array $access): PromptCatalog
    {
        $devices = $this->usableDevices();
        $energy = $this->balanceKeys() !== [] || array_any($devices, static fn (array $row): bool => isset(DeviceIndex::rolesOf($row)['energy']));
        return new PromptCatalog(array_values(array_unique(array_column($devices, 'Type'))), $energy, ($access['ReadOnly'] ?? false) === true, fn (string $text): string => $this->Translate($text));
    }

    /** Vorlagen für die Protokollschicht: mit null die Liste, mit einem Namen die Vorlage; null = es gibt keine. */
    private function promptsFor(?array $access): ?callable
    {
        $catalog = $this->promptCatalog($access);
        if ($catalog->list() === []) {
            return null;
        }
        return static fn (?string $name): ?array => $name === null ? $catalog->list() : $catalog->get($name);
    }

    /**
     * Adresse einer Seite mit den ersten acht Zeichen ihres SHA-256 (ui://homeagent/chart/1a2b3c4d). claude.ai nahm am
     * 13.10.2026 eine über eine halbe Stunde alte Seite aus dem Zwischenspeicher, ohne resources/read, trotz ttlMs 300000.
     * Eine geänderte Seite hat so eine neue Adresse, sobald der Client die Werkzeugliste neu holt.
     */
    private function resourceUri(string $base): string
    {
        $file = self::APP_PAGES[$base];
        $hash = hash_file('sha256', __DIR__ . '/' . $file);
        return $hash === false ? $base : $base . '/' . substr($hash, 0, 8);
    }

    /**
     * Seite einer MCP App (ui://), null = gibt es nicht: das Diagramm von show_chart und die Gerätekarten. Mit
     * Prüfsumme oder ohne, auch einer älteren aus einer zwischengespeicherten Werkzeugliste: es gibt nur die heutige Seite.
     */
    private function readResource(string $uri): ?string
    {
        $base = preg_replace('#/[0-9a-f]{8}$#', '', $uri);
        $file = self::APP_PAGES[$base] ?? null;
        if ($file === null) {
            return null;
        }
        $html = file_get_contents(__DIR__ . '/' . $file);
        return $html === false ? null : $html;
    }

    /** Adresse des Endpunkts relativ zum Webserver, z. B. /hook/homeagent/12345. */
    public function GetEndpoint(): string
    {
        return '/hook/' . $this->hookPath();
    }

    /**
     * Alle Properties als JSON, Listen als Liste und jedes Token als <token>, zum Sichern vor einer Änderung und zum
     * Prüfen danach. Über IPS_GetProperty kamen die Tokens in die Ausgabe des Assistenten (Review des
     * Einrichtungsauftrags 22.10.2026); ein leeres Token bleibt leer, daran sieht er, ob eines fehlt.
     */
    public function ExportConfiguration(): string
    {
        $config = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        if (!is_array($config)) {
            return '{}';
        }
        foreach (['Accesses', 'Rooms', 'Devices', 'Scenes', 'Sources'] as $name) {
            $list = json_decode((string)($config[$name] ?? '[]'), true);
            $config[$name] = is_array($list) ? array_values($list) : [];
        }
        $config['Accesses'] = $this->maskedAccesses($config['Accesses']);
        return (string)json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * Hängt einen Zugang mit neuem Token an die gespeicherte Liste Accesses an und übernimmt ihn. Für Skripte und den
     * Einrichtungsauftrag (EINRICHTUNG.md): Sie lesen die Konfiguration nur über ExportConfiguration, das jedes Token als
     * <token> ausgibt. Schrieben sie die Liste Accesses selbst zurück, ersetzte <token> die echten Tokens, und jeder
     * verbundene Assistent wäre getrennt.
     *
     * Store-Richtlinie 13 (IPS_SetProperty, IPS_ApplyChanges): bewusste Ausnahme, die einzige im Modul. Die Funktion
     * ändert nichts von sich aus. Sie läuft nur, wenn der Anwender oder sein Skript sie ausdrücklich aufruft, wirkt also wie
     * dessen eigenes IPS_SetProperty, und lässt die vorhandenen Zugänge unverändert.
     */
    public function AddAccess(string $Name, bool $ReadOnly, bool $InPath, string $DefaultRoom): string
    {
        $name = trim($Name);
        if ($name === '') {
            return $this->Translate('The access needs a name');
        }
        $accesses = $this->listProperty('Accesses');
        foreach ($accesses as $row) {
            if (mb_strtolower(trim((string)($row['Name'] ?? ''))) === mb_strtolower($name)) {
                return sprintf($this->Translate('There is already an access named "%s"'), $name);
            }
        }
        $accesses[] = ['Name' => $name, 'Token' => self::newToken(), 'DefaultRoom' => trim($DefaultRoom), 'ReadOnly' => $ReadOnly, 'InPath' => $InPath];
        IPS_SetProperty($this->InstanceID, 'Accesses', (string)json_encode($accesses));
        // Übernehmen über den einmaligen Timer wie in ApplyChanges, ein Selbstaufruf lehnt die Rust-Edition ab
        $this->RegisterOnceTimer('ApplyTokens', 'IPS_ApplyChanges(' . $this->InstanceID . ');');
        return sprintf($this->Translate('Access "%s" added with a new token, it is applied in a few seconds'), $name);
    }

    /**
     * @param list<array<string, mixed>> $accesses
     * @return list<array<string, mixed>>
     */
    private function maskedAccesses(array $accesses): array
    {
        foreach ($accesses as &$row) {
            if (array_key_exists('Token', $row)) {
                $row['Token'] = trim((string)$row['Token']) === '' ? '' : '<token>';
            }
        }
        unset($row);
        return $accesses;
    }

    /**
     * Die Adressen eines Zugangs (leerer Name = alle) für Skripte und KI-Assistenten, das Token nur als
     * Platzhalter <token>. Im Einrichtungs-Blindtest vom 12.10.2026 suchte der Agent die fertige Adresse;
     * das Token selbst käme über den MCP-Server von Symcon beim Agenten an und gehört nur ins Formular.
     */
    public function GetAddresses(string $AccessName): string
    {
        $name = trim($AccessName);
        $accesses = array_values(array_filter($this->usableAccesses(), static fn (array $access): bool => $name === '' || $access['Name'] === $name));
        if ($accesses === []) {
            return sprintf($this->Translate('There is no usable access named "%s"'), $name);
        }
        $connect = rtrim($this->connectUrl(), '/');
        $blocks = [];
        foreach ($accesses as $access) {
            $suffix = $access['InPath'] ? '/<token>' : '';
            $lines = [sprintf(
                $this->Translate('Access "%s": %s, %s'),
                $access['Name'],
                $this->Translate($access['ReadOnly'] ? 'may only query' : 'may query and switch'),
                $this->Translate($access['InPath'] ? 'token also in the address' : 'token in the header')
            )];
            $lines[] = sprintf($this->Translate('Home network: %s'), $this->localEndpoint() . $suffix);
            if ($connect !== '') {
                $lines[] = sprintf($this->Translate('Internet (Symcon Connect): %s'), $connect . $this->GetEndpoint() . $suffix);
                $lines[] = $this->Translate('Sign-in with OAuth: possible with a pairing code for this access (HAGT_CreatePairingCode or the form), then the address without token');
            } else {
                $lines[] = $this->Translate($this->connectConfigured() ? 'Internet: no address right now, Symcon Connect is set up but not connected' : 'Internet: no address, Symcon Connect is not set up');
                $lines[] = $this->Translate('Sign-in with OAuth: not possible without an active Symcon Connect');
            }
            if (!$access['InPath']) {
                $lines[] = $this->Translate('Send the token as the header Authorization: Bearer <token>');
            }
            $blocks[] = implode("\n", $lines);
        }
        return implode("\n\n", $blocks) . "\n" . $this->Translate('The token is shown in the form ("Show address", "Show token"); no script function returns it.');
    }

    protected function ProcessHookData(): void
    {
        $this->checkedOnce(function (): void {
            $this->handleHook();
        });
    }

    /** Körper der Anfrage, höchstens $limit Bytes (0 = ganz); erst nach der Anmeldung gelesen. */
    protected function requestBody(int $limit = 0): string
    {
        return (string)($limit > 0 ? file_get_contents('php://input', false, null, 0, $limit) : file_get_contents('php://input'));
    }

    /**
     * Körper einer Anfrage an einen OAuth-Endpunkt. Diese Endpunkte sind ohne Anmeldung erreichbar,
     * deshalb höchstens OAUTH_BODY_MAX Bytes; null = länger.
     */
    private function oauthBody(): ?string
    {
        $body = $this->requestBody(self::OAUTH_BODY_MAX + 1);
        return strlen($body) > self::OAUTH_BODY_MAX ? null : $body;
    }

    private function handleHook(): void
    {
        // Die Origin-Kopfzeile prüft der Hook nach den OAuth-Pfaden; ins Protokoll kommt sie nur, wenn sie abgewiesen wird
        // (bis build 173 jede, zum Messen, was echte Clients schicken, 12.10.2026)
        $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin !== '') {
            $this->SendDebug('Hook', 'Origin: ' . $origin, 0);
        }
        $ready = $this->GetStatus() === IS_ACTIVE;
        // Nicht bereit ist kein Anmeldefehler: Bei 401 sucht ein Client wie HA nach OAuth, und der
        // Anwender nach einem falschen Token. Einzelheiten stehen im Log, nicht in der Antwort.
        if (!$ready) {
            $this->SendDebug('Hook', 'rejected: endpoint not ready (status ' . $this->GetStatus() . ')', 0);
            $this->send(['status' => 503, 'headers' => ['Retry-After' => '60'] + McpProtocol::BASE_HEADERS, 'body' => (string)json_encode(['error' => 'Endpoint not ready, check the configuration of the Symcon instance'])]);
            return;
        }
        // Gesperrt wird vor der Anmeldung: Auch ein richtiges Token kommt dann nicht durch, sonst
        // ginge das Raten weiter und ein Treffer wäre an der Antwort zu erkennen.
        $blocked = SignInGuard::blockedFor($this->signInState(), time(), SignInGuard::sender($_SERVER));
        if ($blocked > 0) {
            $this->SendDebug('Hook', 'rejected: endpoint blocked for ' . $blocked . ' s after too many rejected sign-ins', 0);
            $this->send(['status' => 429, 'headers' => ['Retry-After' => (string)$blocked] + McpProtocol::BASE_HEADERS, 'body' => (string)json_encode(['error' => 'Too many rejected sign-ins, retry after ' . $blocked . ' s'])]);
            return;
        }
        // OAuth: Die reservierten Unterpfade beantwortet das Modul selbst. Sie sind nie ein Token in
        // der Adresse und zählen nie als Fehlversuch; ohne Schalter oder ohne Connect gibt es sie nicht.
        $route = OAuthServer::route($_SERVER['REQUEST_URI'] ?? '', $this->GetEndpoint());
        if ($route !== null) {
            $oauthBase = $this->oauthBase();
            $response = match (true) {
                $oauthBase === ''            => OAuthServer::error(404, 'invalid_request', 'Sign-in with OAuth is not enabled for this endpoint'),
                $route === 'oauth/authorize' => $this->authorize($oauthBase),
                $route === 'oauth/token'     => $this->token($oauthBase),
                default                      => OAuthServer::metadata($_SERVER['REQUEST_METHOD'] ?? 'GET', $route, $oauthBase)
                    ?? OAuthServer::error(503, 'temporarily_unavailable', 'Sign-in is not available yet'),
            };
            $this->SendDebug('OAuth', ($_SERVER['REQUEST_METHOD'] ?? '?') . ' ' . $route . ' → HTTP ' . $response['status'], 0);
            // Metadaten holt jeder Client beim Verbinden, sie sagen im Protokoll nichts
            if ($route === 'oauth/authorize' || $route === 'oauth/token') {
                $this->writeAnonymousLog(SignInGuard::sender($_SERVER), 'OAuth', ($_SERVER['REQUEST_METHOD'] ?? '?') . ' ' . $route, 'HTTP ' . $response['status']);
            }
            $this->send($response);
            return;
        }
        // Origin-Prüfung (MCP, Schutz vor DNS-Rebinding): Eine Origin-Kopfzeile kommt nur aus einem Browser und muss
        // auf diese Anlage zeigen. Claude Code, Home Assistant und die Claude-App über claude.ai schicken keine
        // (Protokoll am nuc, 12.10.2026). Vor dem Token geprüft und kein Fehlversuch.
        if ($origin !== '' && !$this->originAllowed($origin)) {
            $this->SendDebug('Hook', 'rejected: Origin not allowed', 0);
            $this->writeAnonymousLog(SignInGuard::sender($_SERVER), 'origin rejected', mb_substr($origin, 0, 200), 'HTTP 403');
            $this->send(['status' => 403, 'headers' => McpProtocol::BASE_HEADERS, 'body' => (string)json_encode(['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'Origin not allowed']])]);
            return;
        }
        // Die Anmeldung bestimmt den Zugang, und der Zugang bestimmt Werkzeugliste, Standardraum und
        // Anleitung. Die Adresse geht nie ins Debug oder Log: Bei Zugängen mit Token im Pfad trägt
        // sie das Token.
        $accesses = $this->usableAccesses();
        $pathToken = McpProtocol::tokenFromPath($_SERVER['REQUEST_URI'] ?? '', $this->GetEndpoint());
        $index = McpProtocol::findAccess($_SERVER['HTTP_AUTHORIZATION'] ?? '', $pathToken, $accesses);
        $access = $index === null ? null : $accesses[$index];
        // Sonst ein OAuth-Zugriffstoken: Es gilt für den gekoppelten Zugang, solange dieser
        // benutzbar ist und dasselbe Token trägt (nur im Header, nie in der Adresse). Die
        // Connect-Adresse wird nur dann ermittelt, ein festes Token braucht sie nicht.
        $viaOAuth = false;
        $oauthClient = '';
        $oauthBase = $access === null ? $this->oauthBase() : '';
        if ($access === null && $oauthBase !== '') {
            $access = $this->oauthAccess((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $accesses, $oauthClient);
            $viaOAuth = $access !== null;
        }
        // Der Connector von claude.ai merkt sich die Werkzeugliste je Konto, auch wenn Claude Code ohne Apps fragt; er
        // bekommt deshalb immer die Liste mit Apps (26.10.2026).
        $alwaysApps = $viaOAuth && OAuthServer::sharesToolList($oauthClient);
        // Die zuletzt ausgelieferte Werkzeugliste dieser Anfrage (mit oder ohne Apps), für die Spalte „Werkzeugliste“
        $served = null;
        $called = false;
        $response = McpProtocol::handleHttp(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $access !== null,
            fn (): string => $this->requestBody(),
            function (bool $apps = false) use ($access, &$served, $alwaysApps): array {
                $apps = $apps || $alwaysApps;
                $tools = $this->tools($access, $apps);
                $served = [$apps, $tools];
                return $tools;
            },
            function (string $name, array $arguments, ?string $client = null) use ($access, &$called): array {
                $called = true;
                return $this->callTool($name, $arguments, $access, $client);
            },
            $this->serverInfo($access),
            self::mcpHeaders($_SERVER),
            fn (string $uri): ?string => $this->readResource($uri),
            $this->promptsFor($access)
        );

        // Mit OAuth nennt der 401 die Metadaten; daran erkennt ein Client, dass er sich anmelden kann.
        // Kam ein Token mit, erneuert der Client zuerst (error="invalid_token").
        if ($access === null && $oauthBase !== '' && $response['status'] === 401) {
            $response['headers']['WWW-Authenticate'] = OAuthServer::challenge($oauthBase, trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? '')) !== '');
        }
        if ($access === null) {
            // Gezählt wird nur, was nach Raten aussieht: ein Token, das nicht gilt. Eine Anfrage
            // ohne Anmeldung (Beginn der OAuth-Suche) und ein abgelaufenes OAuth-Token gehören zum
            // normalen Ablauf; sonst sperrte sich der Endpunkt nach einem Neustart selbst.
            $authorization = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
            $expired = $oauthBase !== '' && OAuthServer::isExpiredToken($this->storedJson('OAuthTokens'), $authorization, time());
            $attempted = $authorization !== '' || $pathToken !== '';
            $this->SendDebug('Hook', 'rejected: ' . ($expired ? 'OAuth token expired' : ($attempted ? 'authorization wrong' : 'no authorization')), 0);
            if ($attempted && !$expired) {
                // Über Connect kommt jede Anfrage von 127.0.0.1, der Absender steht in X-Forwarded-For.
                $sender = SignInGuard::sender($_SERVER);
                $this->recordSignInFailure($sender);
                $this->rememberProblem(['access' => '–', 'request' => '', 'result' => '', 'kind' => 'sign_in', 'sender' => $sender]);
                $this->writeAnonymousLog($sender, 'sign-in rejected', 'from ' . $sender, 'token missing or wrong');
            }
        } else {
            $this->SendDebug('Request', ($_SERVER['REQUEST_METHOD'] ?? '?') . ' ' . implode(', ', $response['methods'] ?? []) . ' → HTTP ' . $response['status'] . ' (' . ($_SERVER['REMOTE_ADDR'] ?? '?') . ', access ' . $access['Name'] . ($viaOAuth ? ', OAuth' : '') . ')', 0);
            // Holt der Assistent die Werkzeugliste, merkt sich das Modul ihren Fingerabdruck für das Formular
            if (in_array('tools/list', $response['methods'] ?? [], true) && $served !== null) {
                $this->rememberToolList($access, $served[0], McpProtocol::toolsFingerprint($served[1]));
            }
            // Werkzeugaufrufe schreibt logged(); hier nur Anmeldung, Werkzeugliste und Ähnliches
            if (!in_array('tools/call', $response['methods'] ?? [], true)) {
                $this->writeLog((string)$access['Name'], implode(', ', $response['methods'] ?? []), $viaOAuth ? 'OAuth' : '', (string)($response['client'] ?? ''), 'HTTP ' . $response['status']);
            } elseif (!$called) {
                // Schon das Protokoll hat den Aufruf abgewiesen (unbekanntes Werkzeug, Kopfzeilen); sonst stünde er nirgends
                $error = json_decode((string)($response['body'] ?? ''), true)['error'] ?? [];
                $this->writeLog((string)$access['Name'], 'tools/call', (string)($response['client'] ?? ''), 'HTTP ' . $response['status'],
                    mb_substr(trim(($error['code'] ?? '') . ' ' . ($error['message'] ?? '')), 0, 300));
            }
        }
        $this->send($response);
    }

    /**
     * Kopplungscode für die Anmeldung per OAuth: sechs Ziffern, zehn Minuten gültig, einmal
     * verwendbar. Der Assistent, der ihn auf der Anmeldeseite eingibt, erbt Rechte und
     * Standardraum dieses Zugangs.
     */
    public function CreatePairingCode(string $AccessName): string
    {
        if ($this->oauthBase() === '') {
            return $this->Translate('Sign-in with OAuth needs an active Symcon Connect');
        }
        foreach ($this->usableAccesses() as $access) {
            if ($access['Name'] !== trim($AccessName)) {
                continue;
            }
            $code = sprintf('%06d', random_int(0, 999999));
            $now = time();
            if (!$this->changeStored('OAuthPairings', static fn (array $pairings): array => OAuthServer::createPairing($pairings, hash('sha256', $access['Token']), $code, $now))) {
                return $this->Translate('The instance is busy, please try again');
            }
            $this->SendDebug('OAuth', 'pairing code created for access ' . $access['Name'], 0);
            return sprintf($this->Translate('Pairing code for the access "%s": %s, valid until %s'), $access['Name'], $code, date('H:i', $now + OAuthServer::PAIRING_SECONDS));
        }
        return sprintf($this->Translate('There is no usable access named "%s"'), $AccessName);
    }

    /** Widerruft eine OAuth-Kopplung: Zugriffs- und Erneuerungstoken des Clients gelten sofort nicht mehr. */
    public function UIRevokeClient(string $Family): void
    {
        $this->changeStored('OAuthGrants', static function (array $families) use ($Family): array {
            unset($families[$Family]);
            return $families;
        }, true);
        $this->SendDebug('OAuth', 'pairing revoked', 0);
        $rows = array_map(fn (array $row): array => $row + ['Revoke' => '✖ ' . $this->Translate('revoke')], $this->oauthClientRows());
        $this->UpdateFormField('OAuthClients', 'values', (string)json_encode($rows));
        $this->UpdateFormField('OAuthClients', 'visible', $rows !== []);
    }

    /**
     * Zeilen der Liste „Gekoppelte Assistenten“: Client mit Host der client_id (den Namen wählt der
     * Client selbst), Zugang, gekoppelt, zuletzt benutzt, gültig bis; die zuletzt benutzte zuerst. Keine Tokens.
     *
     * @return list<array{Client: string, Access: string, Paired: string, Used: string, Expires: string, Family: string}>
     */
    private function oauthClientRows(): array
    {
        $rows = [];
        $families = array_filter($this->storedJson('OAuthGrants', true), static fn (mixed $family): bool => is_array($family) && ($family['expires'] ?? 0) > time());
        uasort($families, static fn (array $a, array $b): int => OAuthServer::lastUse($b) <=> OAuthServer::lastUse($a));
        foreach ($families as $family) {
            $host = (string)parse_url((string)$family['client_id'], PHP_URL_HOST);
            $name = trim((string)($family['client_name'] ?? ''));
            $rows[] = [
                'Client'    => $this->clientLabel($family),
                'Access'    => $this->accessNameFor((string)$family['access']) ?? $this->Translate('(access removed or token changed)'),
                'Paired'    => date('d.m.Y H:i', (int)$family['created']),
                'Used'      => date('d.m.Y H:i', OAuthServer::lastUse($family)),
                'Expires'   => date('d.m.Y', (int)$family['expires']),
                'Family'    => (string)$family['id'],
            ];
        }
        return $rows;
    }

    /**
     * Autorisierungsendpunkt. GET zeigt die Einwilligungsseite und verbraucht nichts (der Service
     * Worker der Visualisierung ruft sie ein zweites Mal ab), erst das POST mit dem Kopplungscode
     * stellt einen Autorisierungscode aus.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function authorize(string $base): array
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if ($post) {
            $body = $this->oauthBody();
            if ($body === null) {
                return $this->htmlPage(413, $this->Translate('The request is too large.'));
            }
            parse_str($body, $params);
        } else {
            $params = $_GET;
        }
        $params = array_filter($params, 'is_string');
        $client = $this->clientDocument((string)($params['client_id'] ?? ''));
        $check = OAuthServer::checkAuthorize($params, $base, $client);
        if ($check['status'] === 'page') {
            $this->SendDebug('OAuth', 'authorize rejected: ' . $check['error'], 0);
            // Eine angegebene, aber nicht lesbare client_id zählt als Fehlversuch, sonst ließen sich Abrufe ungebremst
            // auslösen; ohne client_id wird nichts abgerufen (Review R7)
            if ($check['error'] === 'client' && ($params['client_id'] ?? '') !== '') {
                $this->recordSignInFailure(SignInGuard::sender($_SERVER));
            }
            return $this->htmlPage(400, $check['error'] === 'client'
                ? $this->Translate('The assistant could not be identified, its client document is not readable.')
                : $this->Translate('The return address of the assistant is not allowed.'));
        }
        if ($check['status'] === 'redirect') {
            $this->SendDebug('OAuth', 'authorize rejected: ' . $check['error'], 0);
            return $this->redirectTo($check['location']);
        }
        $back = static fn (array $query): string => OAuthServer::redirect($params['redirect_uri'], array_filter($query + ['state' => $params['state'] ?? '', 'iss' => $base], static fn (string $v): bool => $v !== ''));
        if (!$post) {
            return $this->consentPage($client, $params, $base, '');
        }
        if (($params['decision'] ?? '') !== 'allow') {
            $this->SendDebug('OAuth', 'authorize denied by the user for ' . $client['client_name'], 0);
            return $this->redirectTo($back(['error' => 'access_denied']));
        }

        $now = time();
        $access = null;
        $stored = $this->changeStored('OAuthPairings', static function (array $pairings) use ($params, $now, &$access): array {
            $used = OAuthServer::usePairing($pairings, (string)($params['pairing_code'] ?? ''), $now);
            $access = $used['access'];
            return $used['pairings'];
        });
        if (!$stored) {
            return $this->htmlPage(503, $this->Translate('The instance is busy, please try again'));
        }
        $accessName = $access === null ? null : $this->accessNameFor($access);
        if ($accessName === null) {
            $this->SendDebug('OAuth', 'authorize: wrong or expired pairing code', 0);
            $this->recordSignInFailure(SignInGuard::sender($_SERVER));
            return $this->consentPage($client, $params, $base, $this->Translate('The pairing code is wrong or has expired.'));
        }

        $code = OAuthServer::newToken();
        $grant = [
            'client_id'      => $client['client_id'],
            'client_name'    => $client['client_name'],
            'redirect_uri'   => $params['redirect_uri'],
            'code_challenge' => $params['code_challenge'],
            'scope'          => (string)($params['scope'] ?? ''),
            'resource'       => $base,
            'access'         => (string)$access,
        ];
        if (!$this->changeStored('OAuthCodes', static fn (array $codes): array => OAuthServer::issueCode($codes, $code, $grant, $now))) {
            return $this->htmlPage(503, $this->Translate('The instance is busy, please try again'));
        }
        $this->SendDebug('OAuth', 'authorization code issued for ' . $client['client_name'] . ', access ' . $accessName, 0);
        return $this->redirectTo($back(['code' => $code]));
    }

    /**
     * Token-Endpunkt: löst einen Autorisierungscode ein oder erneuert mit einem Erneuerungstoken.
     * Erneuerungstokens rotieren; der Zugang muss noch benutzbar sein und dasselbe Token tragen.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function token(string $base): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $response = OAuthServer::error(405, 'invalid_request', 'Only POST is supported');
            $response['headers']['Allow'] = 'POST';
            return $response;
        }
        $body = $this->oauthBody();
        if ($body === null) {
            return OAuthServer::error(413, 'invalid_request', 'The request is too large');
        }
        parse_str($body, $params);
        $params = array_filter($params, 'is_string');
        $now = time();
        $grantType = (string)($params['grant_type'] ?? '');
        if ($grantType === 'authorization_code') {
            $redeemed = null;
            $stored = $this->changeStored('OAuthCodes', static function (array $codes) use ($params, $base, $now, &$redeemed): array {
                $redeemed = OAuthServer::redeemCode($codes, $params, $base, $now);
                return $redeemed['codes'];
            });
            if (!$stored || $redeemed === null || $redeemed['error'] !== null) {
                return $this->tokenError($stored ? ($redeemed['error'] ?? 'temporarily_unavailable') : 'temporarily_unavailable', $grantType);
            }
            $grant = $redeemed['grant'];
            $accessName = $this->accessNameFor($grant['access']);
            if ($accessName === null) {
                return $this->tokenError('invalid_grant', $grantType);
            }
            $family = bin2hex(random_bytes(8));
            // Jede Kopplung bekommt eine Familie, auch ohne offline_access: Über sie gilt ein
            // Zugriffstoken und lässt sich widerrufen. Das Erneuerungstoken geht dann nicht hinaus.
            $refreshToken = OAuthServer::newToken();
            if (!$this->changeStored('OAuthGrants', static fn (array $families): array => OAuthServer::startFamily($families, $family, $grant, $refreshToken, $now), true)) {
                return $this->tokenError('temporarily_unavailable', $grantType);
            }
            if (!in_array('offline_access', explode(' ', $grant['scope']), true)) {
                $refreshToken = null;
            }
            return $this->issueTokens(['family' => $family, 'access' => $grant['access'], 'client_id' => $grant['client_id'], 'scope' => $grant['scope']], $refreshToken, $accessName, $now);
        }
        if ($grantType === 'refresh_token') {
            $refreshToken = OAuthServer::newToken();
            $refreshed = null;
            // Rotiert wird nur für einen benutzbaren Zugang; sonst ginge die Kopplung bei einem
            // vorübergehenden Fehler in der Liste verloren.
            $usable = array_map(static fn (array $access): string => hash('sha256', $access['Token']), array_values($this->usableAccesses()));
            $stored = $this->changeStored('OAuthGrants', static function (array $families) use ($params, $refreshToken, $base, $now, $usable, &$refreshed): array {
                $refreshed = OAuthServer::refresh($families, $params, $refreshToken, $base, $now, $usable);
                return $refreshed['families'];
            }, true);
            if (!$stored || $refreshed === null || $refreshed['error'] !== null) {
                return $this->tokenError($stored ? ($refreshed['error'] ?? 'temporarily_unavailable') : 'temporarily_unavailable', $grantType);
            }
            $family = $refreshed['family'];
            $accessName = $this->accessNameFor($family['access']);
            if ($accessName === null) {
                return $this->tokenError('invalid_grant', $grantType);
            }
            return $this->issueTokens(['family' => $family['id'], 'access' => $family['access'], 'client_id' => $family['client_id'], 'scope' => $family['scope']], $refreshToken, $accessName, $now);
        }
        return $this->tokenError($grantType === '' ? 'invalid_request' : 'unsupported_grant_type', $grantType);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function issueTokens(array $binding, ?string $refreshToken, string $accessName, int $now): array
    {
        $accessToken = OAuthServer::newToken();
        if (!$this->changeStored('OAuthTokens', static fn (array $tokens): array => OAuthServer::issueAccessToken($tokens, $accessToken, $binding, $now))) {
            return $this->tokenError('temporarily_unavailable', '');
        }
        $this->SendDebug('OAuth', 'tokens issued for ' . $binding['client_id'] . ', access ' . $accessName, 0);
        return OAuthServer::tokenResponse($accessToken, $refreshToken, $binding['scope']);
    }

    /**
     * Fehlerantwort des Token-Endpunkts. Ein ungültiger Code oder ein ungültiges Erneuerungstoken
     * zählt als Fehlversuch.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function tokenError(string $error, string $grantType): array
    {
        $this->SendDebug('OAuth', 'token rejected (' . ($grantType === '' ? '-' : $grantType) . '): ' . $error, 0);
        if ($error === 'invalid_grant') {
            $this->recordSignInFailure(SignInGuard::sender($_SERVER));
        }
        return OAuthServer::error($error === 'temporarily_unavailable' ? 503 : 400, $error, match ($error) {
            'temporarily_unavailable' => 'The instance is busy, please try again',
            'invalid_grant'          => 'The code or refresh token is invalid, expired or was issued to another client',
            'unsupported_grant_type' => 'Only authorization_code and refresh_token are supported',
            'invalid_target'         => 'The resource is not this endpoint',
            'invalid_scope'          => 'The scope exceeds the granted scope',
            default                  => 'A required parameter is missing',
        });
    }

    /**
     * Zugang zu einem OAuth-Zugriffstoken aus dem Authorization-Header; null, wenn das Token
     * unbekannt, abgelaufen oder widerrufen ist oder der Zugang nicht mehr passt.
     *
     * @param array<int, array{Name: string, Token: string, DefaultRoom: string, ReadOnly: bool, InPath: bool}> $accesses benutzbare Zugänge
     */
    private function oauthAccess(string $authorization, array $accesses, string &$clientId = ''): ?array
    {
        $entry = OAuthServer::accessFor($this->storedJson('OAuthTokens'), $this->storedJson('OAuthGrants', true), $authorization, time());
        if ($entry === null) {
            return null;
        }
        $clientId = (string)($entry['client_id'] ?? '');
        foreach ($accesses as $access) {
            if (hash_equals($entry['access'], hash('sha256', $access['Token']))) {
                // Für „Zuletzt benutzt“ in der Liste der Kopplungen, höchstens alle zehn Minuten gespeichert
                $now = time();
                $family = (string)$entry['family'];
                if (OAuthServer::markUsed($this->storedJson('OAuthGrants', true), $family, $now) !== null) {
                    $this->changeStored('OAuthGrants', static fn (array $families): array => OAuthServer::markUsed($families, $family, $now) ?? $families, true);
                }
                // Das erste Zugriffstoken nach einer Erneuerung bestätigt sie; erst dann verfällt das vorige Erneuerungstoken
                if (OAuthServer::confirm($this->storedJson('OAuthGrants', true), $entry, $now) !== null) {
                    $this->changeStored('OAuthGrants', static fn (array $families): array => OAuthServer::confirm($families, $entry, $now) ?? $families, true);
                }
                return $access;
            }
        }
        return null;
    }

    /** Name des benutzbaren Zugangs, dessen Token diesen Hash hat; null = keiner (gelöscht oder Token geändert). */
    private function accessNameFor(string $accessHash): ?string
    {
        foreach ($this->usableAccesses() as $access) {
            if (hash_equals($accessHash, hash('sha256', $access['Token']))) {
                return $access['Name'];
            }
        }
        return null;
    }

    /**
     * Client-Dokument (CIMD) einer client_id, geprüft; null, wenn es nicht abrufbar oder ungültig
     * ist. Gültige Dokumente hält der Buffer eine Stunde.
     *
     * @return ?array{client_id: string, client_name: string, redirect_uris: list<string>}
     */
    private function clientDocument(string $clientId): ?array
    {
        if (!OAuthServer::clientIdAllowed($clientId)) {
            return null;
        }
        $now = time();
        $cache = json_decode($this->GetBuffer('OAuthClients'), true);
        $cache = is_array($cache) ? array_filter($cache, static fn (mixed $e): bool => is_array($e) && ($e['fetched'] ?? 0) > $now - self::CLIENT_DOCUMENT_KEEP_SECONDS) : [];
        if (isset($cache[$clientId]['client'])) {
            return $cache[$clientId]['client'];
        }
        // Ein nicht lesbares Dokument kurz merken: oauth/authorize ist ohne Anmeldung erreichbar, jede
        // Wiederholung würde sonst erneut bis zum Zeitlimit warten.
        if (array_key_exists($clientId, $cache) && ($cache[$clientId]['fetched'] ?? 0) > $now - self::CLIENT_DOCUMENT_FAILURE_SECONDS) {
            return null;
        }
        $allowed = false;
        $this->changeStored('OAuthFetches', static function (array $window) use ($now, &$allowed): array {
            if ((int)($window['start'] ?? 0) <= $now - 60) {
                $window = ['start' => $now, 'count' => 0];
            }
            $allowed = (int)$window['count'] < self::CLIENT_DOCUMENT_FETCHES;
            $window['count'] = (int)$window['count'] + ($allowed ? 1 : 0);
            return $window;
        });
        if (!$allowed) {
            $this->SendDebug('OAuth', 'client document not fetched, too many fetches in the last minute: ' . $clientId, 0);
            return null;
        }
        $json = $this->fetchClientDocument($clientId);
        $client = $json === null ? null : OAuthServer::clientFromDocument($clientId, $json);
        if ($client === null) {
            $this->SendDebug('OAuth', 'client document not usable: ' . $clientId, 0);
            $cache[$clientId] = ['client' => null, 'fetched' => $now];
            $this->SetBuffer('OAuthClients', (string)json_encode(array_slice($cache, -self::CLIENT_DOCUMENT_MAX_ENTRIES, null, true)));
            return null;
        }
        $cache[$clientId] = ['client' => $client, 'fetched' => $now];
        $this->SetBuffer('OAuthClients', (string)json_encode(array_slice($cache, -self::CLIENT_DOCUMENT_MAX_ENTRIES, null, true)));
        return $client;
    }

    /**
     * Holt ein Client-Dokument: nur HTTPS, keine Weiterleitung, Zeitlimit und Größengrenze, und die
     * Adresse, mit der verbunden wurde, muss öffentlich sein.
     */
    protected function fetchClientDocument(string $url): ?string
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, self::clientDocumentOptions());
        $body = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return is_string($body) && $status === 200 && strlen($body) <= self::CLIENT_DOCUMENT_MAX_BYTES ? $body : null;
    }

    /**
     * curl-Optionen für das Client-Dokument. Die Namensauflösung macht curl selbst, asynchron und damit
     * innerhalb von CURLOPT_CONNECTTIMEOUT; die eigene Auflösung vorher hatte kein Zeitlimit, und ein stummer
     * Nameserver hielt eine Anfrage ohne Anmeldung beliebig lange fest (Code-Review 12.10.2026). Geprüft
     * wird die Adresse nach dem Verbindungsaufbau und vor dem Senden der Anfrage (CURLOPT_PREREQFUNCTION,
     * curl 8.21 an nuc und Testbox).
     *
     * @return array<int, mixed>
     */
    private static function clientDocumentOptions(): array
    {
        return [
            CURLOPT_RETURNTRANSFER   => true,
            CURLOPT_FOLLOWLOCATION   => false,
            CURLOPT_PROTOCOLS_STR    => 'https',
            CURLOPT_CONNECTTIMEOUT   => self::CLIENT_DOCUMENT_TIMEOUT,
            CURLOPT_TIMEOUT          => self::CLIENT_DOCUMENT_TIMEOUT,
            CURLOPT_HTTPHEADER       => ['Accept: application/json'],
            CURLOPT_NOPROGRESS       => false,
            CURLOPT_XFERINFOFUNCTION => static fn (mixed $handle, int $total, int $received): int => $received > self::CLIENT_DOCUMENT_MAX_BYTES ? 1 : 0,
            CURLOPT_PREREQFUNCTION   => static fn (mixed $handle, string $primaryIp, string $localIp, int $primaryPort, int $localPort): int => OAuthServer::publicAddress($primaryIp) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT,
        ];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function consentPage(array $client, array $params, string $base, string $error): array
    {
        $texts = [
            'title'     => $this->Translate('Connect %s with Home Agent'),
            'intro'     => $this->Translate('The assistant gets the rights and the default room of the access whose pairing code you enter.'),
            'returnTo'  => $this->Translate('Afterwards you return to %s.'),
            'codeLabel' => $this->Translate('Pairing code'),
            'help'      => $this->Translate('Create the pairing code in the Home Agent instance for the access this assistant should use. It is valid for 10 minutes.'),
            'allow'     => $this->Translate('Allow'),
            'deny'      => $this->Translate('Deny'),
            'error'     => $error,
        ];
        return ['status' => 200, 'headers' => self::HTML_HEADERS, 'body' => OAuthServer::consentPage($texts, $client, $params, $base . '/oauth/authorize')];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function htmlPage(int $status, string $text): array
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return ['status' => $status, 'headers' => self::HTML_HEADERS, 'body' => '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Home Agent</title></head><body style="font-family:system-ui,sans-serif;max-width:28rem;margin:2rem auto;padding:0 1rem"><h1 style="font-size:1.3rem">' . $e($this->Translate('Sign-in failed')) . '</h1><p>' . $e($text) . '</p></body></html>'];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function redirectTo(string $location): array
    {
        return ['status' => 302, 'headers' => ['Location' => $location, 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => ''];
    }

    /**
     * Liest, ändert und schreibt einen JSON-Speicher unter einer Sperre (gleichzeitige Anfragen):
     * einen Buffer, mit $attribute das gleichnamige Attribut. false = Sperre nicht bekommen, nichts
     * geändert; der Aufrufer darf dann nichts ausgeben, was gespeichert sein müsste.
     */
    private function changeStored(string $name, callable $change, bool $attribute = false): bool
    {
        $lock = 'HAGT_' . $name . '_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            $this->SendDebug('OAuth', 'store ' . $name . ' busy', 0);
            return false;
        }
        try {
            $value = $this->storedJson($name, $attribute);
            $json = (string)json_encode((object)$change($value));
            if ($attribute) {
                $this->WriteAttributeString($name, $json);
            } else {
                $this->SetBuffer($name, $json);
            }
            return true;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Inhalt eines JSON-Buffers (mit $attribute: des Attributs), [] wenn leer oder ungültig. */
    private function storedJson(string $name, bool $attribute = false): array
    {
        $value = json_decode($attribute ? $this->ReadAttributeString($name) : $this->GetBuffer($name), true);
        return is_array($value) ? $value : [];
    }

    /**
     * Öffentliche Adresse des Endpunkts für OAuth; '' = ohne aktives Connect, dann gibt es kein OAuth.
     * Einen eigenen Schalter gibt es seit build 80 nicht mehr (Burkhard 12.10.2026).
     */
    private function oauthBase(): string
    {
        $connect = rtrim($this->connectUrl(), '/');
        return $connect === '' ? '' : $connect . $this->GetEndpoint();
    }

    /** Endpunkt im Heimnetz mit der IP der Anlage; ohne bekannte IP mit Platzhalter. 3777 ist der Standardport. */
    private function localEndpoint(): string
    {
        $ip = $this->localAddress();
        return 'http://' . ($ip === '' ? '<address>' : $ip) . ':3777' . $this->GetEndpoint();
    }

    /** Erste private IPv4-Adresse der Anlage (Sys_GetNetworkInfo), sonst ''. */
    protected function localAddress(): string
    {
        if (!function_exists('Sys_GetNetworkInfo')) {
            return '';
        }
        foreach (Sys_GetNetworkInfo() as $adapter) {
            $ip = (string)($adapter['IP'] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
                return $ip;
            }
        }
        return '';
    }

    /**
     * Name eines per OAuth gekoppelten Clients für die Spalte „Verbindung“: Claude-App und Claude Code beim
     * Namen, wie der Unterbereich heißt (beide melden sich von claude.ai), sonst Name und Host der client_id.
     *
     * @param array<string, mixed> $family
     */
    private function clientLabel(array $family): string
    {
        $id = (string)($family['client_id'] ?? '');
        $known = [
            'https://claude.ai/oauth/mcp-oauth-client-metadata'    => 'Claude app',
            'https://claude.ai/oauth/claude-code-client-metadata'  => 'Claude Code',
        ];
        if (isset($known[$id])) {
            return $this->Translate($known[$id]);
        }
        $host = (string)parse_url($id, PHP_URL_HOST);
        $name = trim((string)($family['client_name'] ?? ''));
        return $name === '' ? $host : $name . ' (' . $host . ')';
    }

    /**
     * Wie ein Zugang verbunden ist, in Worten für die Spalte „Verbindung“: per OAuth angemeldete
     * Clients (Host der client_id), sonst Token in der Adresse oder im Header.
     *
     * @param array{Name: string, Token: string, DefaultRoom: string, ReadOnly: bool, InPath: bool} $access
     */
    private function rememberToolList(array $access, bool $apps, string $fingerprint): void
    {
        $key = hash('sha256', (string)$access['Token']);
        $now = time();
        $known = $this->storedJson('ToolLists', true)[$key] ?? null;
        // Höchstens alle zehn Minuten schreiben, claude.ai holt die Liste beim Verbinden mehrmals
        if (is_array($known) && ($known['fingerprint'] ?? '') === $fingerprint && ($known['apps'] ?? null) === $apps && $now - (int)($known['time'] ?? 0) < 600) {
            return;
        }
        $this->changeStored('ToolLists', static function (array $lists) use ($key, $apps, $fingerprint, $now): array {
            $lists[$key] = ['fingerprint' => $fingerprint, 'apps' => $apps, 'time' => $now];
            return $lists;
        }, true);
    }

    /**
     * Stand der Werkzeugliste eines Zugangs für die Spalte „Werkzeugliste“: noch nicht geholt, aktuell oder veraltet,
     * verglichen mit der Liste, die der Assistent heute bekäme (mit oder ohne Apps wie beim letzten Abholen).
     */
    private function toolListStatus(array $access): string
    {
        $known = $access['Token'] === '' ? null : ($this->storedJson('ToolLists', true)[hash('sha256', $access['Token'])] ?? null);
        if (!is_array($known)) {
            return $this->Translate('not fetched yet');
        }
        $current = McpProtocol::toolsFingerprint($this->tools($access, (bool)($known['apps'] ?? false))) === ($known['fingerprint'] ?? '');
        return sprintf($this->Translate($current ? 'current, fetched %s' : 'outdated, fetched %s'), date('d.m. H:i', (int)($known['time'] ?? 0)));
    }

    private function connectionOf(array $access): string
    {
        $clients = [];
        if ($access['Token'] !== '') {
            $hash = hash('sha256', $access['Token']);
            foreach ($this->storedJson('OAuthGrants', true) as $family) {
                if (is_array($family) && ($family['access'] ?? '') === $hash && ($family['expires'] ?? 0) > time()) {
                    $clients[] = $this->clientLabel($family);
                }
            }
        }
        if ($clients !== []) {
            return sprintf($this->Translate('signed in: %s'), implode(', ', array_unique($clients)));
        }
        return $this->Translate($access['InPath'] ? 'address with token' : 'token in the header');
    }

    /** Gibt es eine Connect-Instanz, auch wenn sie gerade nicht verbunden ist? */
    protected function connectConfigured(): bool
    {
        return IPS_GetInstanceListByModuleID(self::CONNECT_MODULE_ID) !== [];
    }

    /** Adresse der Anlage über Symcon Connect, '' ohne aktive Connect-Instanz. */
    protected function connectUrl(): string
    {
        foreach (IPS_GetInstanceListByModuleID(self::CONNECT_MODULE_ID) as $id) {
            if (IPS_GetInstance($id)['InstanceStatus'] === IS_ACTIVE) {
                return CC_GetConnectURL($id);
            }
        }
        return '';
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    protected function send(array $response): void
    {
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $response['body'];
    }

    /**
     * Werkzeugliste für tools/list. Namen, Parameter und Beschreibung bleiben englisch, wie bei
     * MCP üblich; übersetzt werden nur die Antworttexte der Werkzeuge.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * @param bool $apps der Client zeigt MCP Apps (Claude-App); nur dann gibt es show_chart (Backlog B63)
     */
    private function tools(?array $access = null, bool $apps = false): array
    {
        // Der Standardraum des Zugangs und die Etagen der Raumliste stehen in den Beschreibungen,
        // damit der Assistent sie ohne eigenen Aufruf kennt. Ohne Etagen gibt es den Parameter nicht.
        $defaultRoom = $this->defaultRoomOf($access);
        $readOnly = ($access['ReadOnly'] ?? false) === true;
        $floors = $this->roomIndex()->floors();
        $floor = $floors === [] ? [] : ['floor' => ['type' => 'string', 'description' => 'Floor, for all rooms of a floor. Known floors: ' . implode(', ', $floors) . '.']];
        $defaultRule = $defaultRoom === '' ? '' : 'Without room, name and floor the room ' . $defaultRoom . ' is meant; "all" means the whole house.';
        // HA Assist am nuc (10.10.2026): „Rollladen im Bad oben“ wurde zu room=Bad, weil das Modell
        // die Raumnamen nicht kannte. Räume sind Vokabular wie die Etagen.
        $knownRooms = array_values(array_unique(array_filter(array_merge(
            array_map(static fn (array $row): string => trim((string)($row['Room'] ?? '')), $this->usableDevices()),
            $this->roomIndex()->names()
        ), static fn (string $room): bool => $room !== '')));
        sort($knownRooms, SORT_STRING | SORT_FLAG_CASE);
        $roomsText = $knownRooms === [] ? '' : 'Known rooms: ' . implode(', ', $knownRooms) . '. ';
        // Verbrauch über Zeiträume nur, wenn ein freigegebenes Gerät einen Zähler hat oder die
        // Energiebilanz eingetragen ist. Ohne Bilanz muss die Beschreibung die Grenze nennen: HA Assist
        // gab die Summe der Geräte sonst als Hausverbrauch aus (09.10.2026).
        // Ein Wärmezähler (B83) braucht dieselben Zeiträume wie ein Stromzähler
        $hasMeters = array_any($this->usableDevices(), static fn (array $row): bool => isset(DeviceIndex::rolesOf($row)['energy']) || isset(DeviceIndex::rolesOf($row)['heat']) || isset(DeviceIndex::rolesOf($row)['heatpower']));
        $hasBalance = $this->balanceKeys() !== [];
        // Teile der Bilanz für show_chart (B74), nur die eingetragenen, auch aus der Liste der Quellen
        $usableBalance = $this->balanceKeys();
        $parts = array_keys(array_filter(DeviceIndex::PARTS, static fn (string $key): bool => isset($usableBalance[$key])));
        // Die Leistung jetzt (period=now) mit einem Gerät mit Leistung oder der Leistungsbilanz.
        $hasPowerBalance = $this->balanceKeys(true) !== [];
        // Kosten gibt es nur mit einem Strompreis in Cent oder Euro; ohne das Feld nennt es auch keine Beschreibung
        $price = $this->priceVariable();
        $hasCosts = $price > 0 && $this->priceUnitProblem($price) === null;
        // Preisvorschau (B118): type=price und hours nur mit Liste und einer Einheit am Strompreis
        $hasForecast = $this->hasForecast();
        // Wettervorhersage (B21): type=weather nur mit Wetterinstanz
        $hasWeather = $this->weatherInstance() > 0;
        $hasWindows = array_any($this->usableDevices(), static fn (array $row): bool => ($row['Type'] ?? '') === 'window');
        $hasPower = $hasPowerBalance || array_any($this->usableDevices(), static fn (array $row): bool => isset(DeviceIndex::rolesOf($row)['power']));
        // Verlauf von Messwerten (Temperatur, Feuchte …) über dieselben Zeiträume.
        $hasHistory = array_any($this->usableDevices(), static fn (array $row): bool => DeviceIndex::isMeasured($row));
        // Zeitleiste für Zustände (B69): ob die Variable archiviert ist, sagt erst die Antwort.
        $hasTimeline = array_any($this->usableDevices(), static fn (array $row): bool => DeviceIndex::hasTimeline($row));
        // Gerätekarten nur für Clients mit Apps; get_state verweist dann fürs Zeigen darauf (Claude-App 12.10.2026:
        // „Zeig mir die Lichter im Wohnzimmer“ ergab eine Tabelle über get_state).
        $hasCards = $apps && $this->usableDevices() !== [];
        // Ebenso fürs Diagramm (Claude-App 12.10.2026: „Hausverbrauch von gestern als Diagramm“ ergab get_state und eine
        // selbst gezeichnete SVG-Datei).
        $hasChart = $apps && ($hasHistory || $hasTimeline || $hasMeters || $hasBalance);
        $consumption = $hasMeters || $hasBalance
            ? 'Energy consumption over this period instead of the state, in kWh; the first line gives the total. '
                . ($hasBalance
                    ? 'For the whole house (no room, type or name) the first line gives the house consumption from grid, solar and battery.'
                    : 'Covers only devices with their own energy meter, not the whole house.')
                // Zähler (B82): sonst addiert ein Modell Unterverteilung und Geräte darunter
                . (array_any($this->usableDevices(), static fn (array $row): bool => ($row['Type'] ?? '') === 'meter')
                    ? ' A meter (type meter) never counts in a device total; its line names what is measured below it and the rest that is not metered.' : '')
            : '';
        $period = $hasMeters || $hasBalance || $hasPower || $hasHistory || $hasTimeline ? ['period' => ['type' => 'string', 'enum' => array_merge($hasPower ? [DeviceIndex::NOW] : [], DeviceIndex::PERIODS), 'description' => trim($consumption
            . ($hasPower ? ' "now" gives the current power in W instead. For minimum and maximum power over a period add type=power (one call, not one per day).' : '')
            . ($hasHistory ? ' For measured values such as temperature or humidity: the history per hour, day or month (minimum / average / maximum).' : '')
            . ($hasTimeline ? ' For devices with on/off, open/closed or a selection: when and how long each state lasted (archived states only).' : ''))]] : [];
        // Freie Zeiträume für Verbrauch, Verlauf und Zeitleiste; das heutige Datum braucht das Modell für „im Januar“.
        if ($hasMeters || $hasBalance || $hasHistory || $hasTimeline || $hasPower) {
            $period['from'] = ['type' => 'string', 'description' => 'Instead of period: first day, YYYY-MM-DD, or a start hour, YYYY-MM-DD HH:MM. Today is ' . date('Y-m-d') . '.'];
            $period['to'] = ['type' => 'string', 'description' => 'Last day, inclusive; without it only the day given in from. With HH:MM the end hour, exclusive; without it a from with time runs until now. At most 48 hours with times.'];
        }
        $tools = [[
            'name'        => 'get_state',
            'title'       => 'Get state',
            'description' => 'Returns the current state of released devices, filtered by room, type and name (all optional). '
                . 'The first line gives the count, then one line per device: room | name | type | state. '
                . 'Example: "Is any light still on?" → type=light, active_only=true. "Are all windows closed?" → type=window, active_only=true. '
                . ($hasMeters ? '"How much did the washing machine use last month?" → name=washing machine, period=last_month. '
                    . '"How much did the washing machine use in January?" → name=washing machine, from=' . date('Y') . '-01-01, to=' . date('Y') . '-01-31. ' : '')
                // Wärmepumpe (B83): Wärme und Arbeitszahl stehen in der Zeile des Verbrauchs, nur mit Wärmezähler (Tokens)
                . (array_any($this->usableDevices(), static fn (array $row): bool => isset(DeviceIndex::rolesOf($row)['heat']) || isset(DeviceIndex::rolesOf($row)['heatpower']))
                    ? '"What was the performance factor of the heat pump in January?" → name=heat pump, from=' . date('Y') . '-01-01, to=' . date('Y') . '-01-31 (heat, electricity and performance factor in one line). ' : '')
                . ($hasBalance ? '"How much electricity did we use yesterday?" → period=yesterday. ' : '')
                . ($hasPower ? '"How much power are we using right now?" → period=now. '
                    . '"What was the highest power of the dryer last month?" → name=dryer, type=power, period=last_month. '
                    // Die Claude-App beantwortete „min und max Werte der Leistung für Oktober“ ohne dieses Beispiel mit 17
                    // Abfragen je Tag und Tagesverbräuchen in kWh (nuc, 18.10.2026)
                    . '"Minimum and maximum power in October?" → type=power, from=' . date('Y') . '-10-01, to=' . date('Y') . '-10-31. ' : '')
                . ($hasHistory ? '"How warm was it in the guest room over the last 30 days?" → room=Gast, type=temperature, from=' . date('Y-m-d', strtotime('-29 days')) . ', to=' . date('Y-m-d') . '. ' : '')
                . ($hasForecast ? '"When is electricity cheapest tomorrow?" → type=price. "When should the dishwasher run, it takes three hours?" → type=price, hours=3. ' : '')
                // Ohne den Hinweis auf das Web suchte der Assistent eines Anwenders das Wetter immer im Internet (t/144611 #110)
                . ($hasWeather ? '"What will the weather be like tomorrow?" or "over the next three days?" → type=weather, do not search the web for it. '
                    . ($hasWindows ? '"It is going to rain, are any windows still open?" → type=weather, then type=window, active_only=true. ' : '') : '')
                . (array_any($this->usableDevices(), static fn (array $row): bool => ($row['Type'] ?? '') === 'window' && in_array('open', DeviceIndex::abilitiesOf($row), true))
                    ? 'Windows marked "with drive" can be opened and closed with set_state, the others only report their state. ' : '')
                . 'If nothing matches, the answer lists the known rooms and types. The last line gives the current date and time.'
                . ($hasChart ? ' When the user asks for a chart, diagram, graph, heatmap, cumulative curve or scatter plot, use show_chart instead (one call instead of one per day).' : '')
                . ($hasCards ? ' When the user wants to see devices ("show me …") or to switch them by hand, use show_devices instead.' : '')
                . ($readOnly ? ' ' . self::READ_ONLY_NOTE : ''),
            'inputSchema' => [
                'type'                 => 'object',
                'properties'           => [
                    'room'        => ['type' => 'string', 'description' => 'Room as the user calls it, e.g. Küche. ' . $roomsText . ($defaultRule === '' ? 'Empty = all rooms.' : $defaultRule)],
                ] + $floor + [
                    // type=power ist kein Gerätetyp (B84): Verlauf der Leistung mit Zeitraum, sonst die Leistung jetzt
                    'type'        => ['type' => 'string', 'enum' => array_merge(array_keys(DeviceIndex::TYPES), $hasPower ? [DeviceIndex::POWER_TYPE] : [], $hasForecast ? [DeviceIndex::PRICE_TYPE] : [], $hasWeather ? [DeviceIndex::WEATHER_TYPE] : []), 'description' => 'Device type. Empty = all types. A device the user names (e.g. floor heating) goes into name; leave type empty unless the type is clear.'
                        . ($hasPower ? ' power is not a device type: all matching devices with a power value; with a period the minimum and maximum power with their time, for the whole house the house power per hour and the grid power; without a period the current power.' : '')
                        // type=price ist kein Gerätetyp (B118): die kommenden Preise aus der Preisvorschau
                        . ($hasForecast ? ' price is not a device type: the coming electricity prices per hour from now, with the lowest and highest price of each day; without room, name or period.' : '')
                        . ($hasWeather ? ' weather is not a device type: the weather forecast for the house, all coming days in one answer with temperature, rain and wind; without room, name or period.' : '')],
                    'name'        => ['type' => 'string', 'description' => 'Device name or alias, a partial word is enough.'],
                    'active_only' => ['type' => 'boolean', 'description' => 'Only devices that are on, open or report presence.'],
                ] + $period + ($hasForecast ? ['hours' => ['type' => 'number', 'description' => 'Only with type=price: length in hours of the cheapest continuous window to find, for example 3 for a washing programme.']] : []),
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ]];

        // Kameras (B102): get_state nennt nur die Aufnahmezeit. Das Bild liefert show_camera, und nur Zugängen mit dem
        // Haken „Kamerabilder“ (Burkhard 10.11.2026: Standard aus). Ohne ihn sagt die Beschreibung es, damit der
        // Assistent eine Absage richtig begründet, statt „es gibt keine Kamera“ zu sagen.
        $cameras = array_values(array_unique(array_map(static fn (array $row): string => trim((string)($row['Name'] ?? '')),
            array_filter($this->usableDevices(), static fn (array $row): bool => ($row['Type'] ?? '') === 'camera'))));
        $images = ($access['Images'] ?? false) === true;
        if ($cameras !== []) {
            $tools[0]['description'] .= $images
                ? ' A camera (type camera) only gives the time of its stored image here; for the image itself use show_camera.'
                : ' A camera (type camera) only gives the time of its stored image. Camera images are not released for this access.';
        }

        // Diagramm als MCP App, nur für Clients, die Apps anmelden, und nur mit einem Gerät, das einen Verlauf haben kann
        // (Leitbild: angeboten wird nur, was es gibt; andere Clients zahlen keine Tokens dafür).
        // Mit der Energiebilanz auch der Hausverbrauch als Stapeldiagramm (Burkhard 12.10.2026).
        if ($apps && ($hasHistory || $hasTimeline || $hasBalance || $hasMeters || $hasPower)) {
            $historyTypes = array_values(array_unique(array_column(array_filter($this->usableDevices(), static fn (array $row): bool => DeviceIndex::isMeasured($row)), 'Type')));
            // Verbrauch je Gerät heißt im Diagramm type=energy, der Verlauf der Leistung type=power; Gerätetypen sind das nicht
            if ($hasMeters) {
                $historyTypes[] = 'energy';
            }
            if ($hasPower) {
                $historyTypes[] = DeviceIndex::POWER_TYPE;
            }
            $tools[] = [
                'name'        => 'show_chart',
                'title'       => 'Show chart',
                'description' => ($hasHistory ? 'Shows the history of measured values (temperature, humidity, air quality and others) as a chart in the chat. ' : '')
                    . ($hasTimeline ? 'Devices with on/off, open/closed or a selection appear as bands showing when each state lasted. ' : '')
                    . ($hasBalance ? 'Without room, floor, type or name it shows the house consumption as stacked bars (grid, solar used directly, battery, grid export below), with self-sufficiency and self-consumed solar as rings. ' : '')
                    . ($hasPowerBalance ? 'period=now without room, floor, type or name shows the current house power as rings. ' : '')
                    . ($hasMeters ? 'type=energy shows the consumption per device with an energy meter as stacked bars, the largest five first; a room or name with meters and no measured values does the same. ' : '')
                    . 'cumulative=true answers where consumption stands in the month or year, with a projection. '
                    . 'heatmap=true shows when in the day something happens, for example consumption per hour over a month. '
                    . 'versus gives a scatter chart with the relation in words, for example heat pump power against outdoor temperature. '
                    . 'Use it when the user asks for a chart, diagram, graph or curve; for numbers alone use get_state. Without a period: today. '
                    . 'The answer gives only a summary, the values themselves go to the chart. '
                    . ($hasHistory ? 'Example: "Show me the temperature in the guest room over the last 30 days" → room=Gast, type=temperature, from=' . date('Y-m-d', strtotime('-29 days')) . ', to=' . date('Y-m-d') . '.' : '')
                    . ($hasBalance ? ($hasHistory ? ' ' : '') . 'Example: "Show me our electricity consumption this month" → period=this_month.' : ''),
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => [
                        'room' => ['type' => 'string', 'description' => 'Room as the user calls it, or several rooms separated by commas to compare them in one chart. ' . $roomsText],
                    ] + $floor + ($historyTypes === [] ? [] : [
                        'type'   => ['type' => 'string', 'enum' => $historyTypes, 'description' => 'Type of measured value' . ($hasMeters ? ', or energy for the consumption per device' : '')
                            . ($hasPower ? ', or power for the power of the matching devices over the period (without room or name the house power per hour and the grid power, with part the power of that part)' : '') . '. Empty = all measured values that match.'],
                    ]) + [
                        'name'   => ['type' => 'string', 'description' => 'Device name or alias, a partial word is enough.'],
                        'period' => ['type' => 'string', 'enum' => array_merge($hasPowerBalance ? [DeviceIndex::NOW] : [], DeviceIndex::PERIODS), 'description' => 'Period of the chart, per hour for today and yesterday, per day for weeks and months, per month for years.'],
                        'from'   => ['type' => 'string', 'description' => 'Instead of period: first day, YYYY-MM-DD, or a start hour, YYYY-MM-DD HH:MM. Today is ' . date('Y-m-d') . '.'],
                        'to'     => ['type' => 'string', 'description' => 'Last day, inclusive, or the end hour, YYYY-MM-DD HH:MM, exclusive.'],
                        ...($hasCosts ? ['costs' => ['type' => 'boolean', 'description' => 'true: the house consumption as costs in euros (grid import times the hourly price, feed-in below), also as heatmap or cumulative. Only without room, floor, type and name.']] : []),
                        ...($parts === [] ? [] : ['part' => ['type' => 'string', 'enum' => $parts, 'description' => 'Only this meter of the energy balance instead of the house consumption, for example feed_in for the grid export' . ($hasCosts ? '; with costs=true grid in euros or feed_in as feed-in revenue' : '') . '. ' . ($hasPowerBalance ? 'With type=power its power over the period as a line with minimum and maximum. Only without room, floor and name.' : 'Only without room, floor, type and name.')]]),
                        'cumulative' => ['type' => 'boolean', 'description' => 'true: consumption' . ($hasCosts ? ' (or costs)' : '') . ' added up day by day with a projection to the end of the period, with compare also the comparison period. Without a period: this year.'],
                        'heatmap' => ['type' => 'boolean', 'description' => 'true: one value per hour as a heatmap of one device (without room, type or name the house consumption), a row per day up to 62 days, otherwise per weekday. Without a period: last month.'],
                        'versus'  => ['type' => 'string', 'description' => 'Name of a second device for a scatter chart: it goes on the x axis, the device chosen by room, type or name (without them the house consumption) on the y axis, for example versus=outdoor temperature with name=heat pump. Without a period: last month.'],
                        'compare' => ['type' => 'string', 'enum' => DeviceIndex::COMPARES, 'description' => 'Compare with the previous period (yesterday, last week, last month, last year) or the same period a year before; drawn as a dashed line or as marks on the bars.'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                '_meta'       => ['ui' => ['resourceUri' => $this->resourceUri(self::CHART_URI)]],
            ];
        }

        // Gerätekarten als MCP App (Burkhard 12.10.2026): Zustand mit Schaltern, Schiebereglern und Knöpfen im Chat.
        if ($hasCards) {
            $tools[] = [
                'name'        => 'show_devices',
                'title'       => 'Show devices',
                'description' => 'Shows the matching devices as cards in the chat' . ($readOnly ? '' : ', with switches, sliders and buttons the user can operate directly') . '. '
                    . 'Use it whenever the user asks to be shown devices ("show me the lights in the living room", "show me the blinds") or wants to operate them by hand; for a question with a plain answer ("is any light on?") use get_state. '
                    . 'The answer gives the same lines as get_state.'
                    . ($cameras !== [] && $images ? ' To show a camera use show_camera, its card only gives the time of the image.' : ''),
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => [
                        'room'        => ['type' => 'string', 'description' => 'Room as the user calls it. ' . $roomsText . ($defaultRule === '' ? 'Empty = all rooms.' : $defaultRule)],
                    ] + $floor + [
                        'type'        => ['type' => 'string', 'enum' => array_keys(DeviceIndex::TYPES), 'description' => 'Device type. Empty = all types.'],
                        'name'        => ['type' => 'string', 'description' => 'Device name or alias, a partial word is enough.'],
                        'active_only' => ['type' => 'boolean', 'description' => 'Only devices that are on, open or report presence.'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                '_meta'       => ['ui' => ['resourceUri' => $this->resourceUri(self::DEVICES_URI)]],
            ];
        }

        // Ein Bild ist eine Abfrage, auch ein Nur-Lese-Zugang mit dem Haken bekommt das Werkzeug.
        if ($cameras !== [] && $images) {
            $shownCameras = array_slice($cameras, 0, self::SCENES_IN_DESCRIPTION);
            $moreCameras = count($cameras) - count($shownCameras);
            $tools[] = [
                'name'        => 'show_camera',
                'title'       => 'Show camera image',
                'description' => 'Returns the stored still image of one released camera so that you can look at it, together with the time it was taken. '
                    . 'It is not a live view: the image may be old, so always tell the user when it was taken. '
                    . 'The name must match exactly one camera, otherwise no image is fetched and the answer lists the candidates. '
                    . 'Cameras: ' . implode(', ', $shownCameras) . ($moreCameras > 0 ? ' and ' . $moreCameras . ' more' : '') . '.'
                    // Claude-App 10.11.2026: Der Bildblock geht nur ans Modell, der Anwender sah eine winzige Vorschau („Ich
                    // sehe das Bild nicht“). Mit Apps zeigt die Seite das Bild, sonst soll das Modell es beschreiben.
                    . ($apps ? ' The user sees the image in the chat as well.' : ' Only you see the image, the user does not: describe what it shows.'),
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => [
                        'name' => ['type' => 'string', 'description' => 'Name or alias of the camera, a partial word is enough.'],
                        'room' => ['type' => 'string', 'description' => 'Room of the camera, only needed if several cameras share a name.'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            ] + ($apps ? ['_meta' => ['ui' => ['resourceUri' => $this->resourceUri(self::CAMERA_URI)]]] : []);
            // Die Seite holt ihr Bild selbst, in Stücken: Ein Ergebnis über rund 150.000 Zeichen erreicht sie bei
            // claude.ai nicht. Nur sie sieht das Werkzeug (visibility „app“).
            if ($apps) {
                $tools[] = [
                    'name'        => 'camera_image',
                    'title'       => 'Camera image for the view',
                    'description' => 'Loads the image of one camera in parts for its view in show_camera.',
                    'inputSchema' => [
                        'type'                 => 'object',
                        'properties'           => [
                            'device' => ['type' => 'string', 'description' => 'Key of the camera from show_camera.'],
                            'name'   => ['type' => 'string'],
                            'room'   => ['type' => 'string'],
                            'offset' => ['type' => 'integer', 'minimum' => 0],
                        ],
                        'additionalProperties' => false,
                    ],
                    'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                    '_meta'       => ['ui' => ['resourceUri' => $this->resourceUri(self::CAMERA_URI), 'visibility' => ['app']]],
                ];
            }
        }

        // Ein Nur-Lese-Zugang bekommt allein die Abfrage; alles Schreibende kennt er nicht.
        if (($access['ReadOnly'] ?? false) === true) {
            return $tools;
        }

        // Bedienen von der Karte aus: nur die Seite sieht das Werkzeug (visibility „app“), das Modell nimmt set_state.
        if ($apps && DeviceIndex::offeredAbilities($this->deviceIndex()->entries()) !== []) {
            $tools[] = [
                'name'        => 'control_device',
                'title'       => 'Control device',
                'description' => 'Operates one device from its card in show_devices.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => [
                        'device'      => ['type' => 'string', 'description' => 'Key of the card.'],
                        'command'     => ['type' => 'string', 'enum' => ['on', 'off', 'open', 'close', 'stop', 'play', 'pause', 'next', 'previous']],
                        'percent'     => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                        'slats'       => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                        'temperature' => ['type' => 'number'],
                        'humidity'    => ['type' => 'number'],
                        'volume'      => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                        'mode'        => ['type' => 'string'],
                        'fan_speed'   => ['type' => 'string'],
                        'color_temperature' => ['type' => 'number'],
                        'color'       => ['type' => 'string', 'enum' => array_keys(DeviceIndex::COLORS)],
                    ],
                    'required'             => ['device'],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
                '_meta'       => ['ui' => ['resourceUri' => $this->resourceUri(self::DEVICES_URI), 'visibility' => ['app']]],
            ];
        }

        // Ein Werkzeug für alles, was schaltet oder stellt. Sein Schema nennt nur, was mindestens
        // ein freigegebenes Gerät kann: ohne Rollladen kein open und close, ohne Stufe kein percent,
        // ohne schaltbares Gerät gar kein Werkzeug. Ein neues Feld (Uhrzeit, Sollwert, Farbe) kommt
        // hier als weitere Eigenschaft dazu, sobald DeviceIndex::abilitiesOf() es kennt. Die
        // Einträge der Freigabeliste tragen den Stoppweg, den erst die Anlage kennt.
        $index = $this->deviceIndex();
        $devices = $index->entries();
        $offered = DeviceIndex::offeredAbilities($devices);
        if ($offered !== []) {
            $commands = array_values(array_intersect(DeviceIndex::COMMANDS, $offered));
            $hasPercent = in_array('percent', $offered, true);
            $hasSlats = in_array('slats', $offered, true);
            $hasTemperature = in_array('temperature', $offered, true);
            $hasColorTemperature = in_array('color_temperature', $offered, true);
            $hasColor = in_array('color', $offered, true);
            $hasHumidity = in_array('humidity', $offered, true);
            $hasMode = in_array('mode', $offered, true);
            $hasFan = in_array('fan_speed', $offered, true);
            $hasBlinds = in_array('open', $offered, true);
            $hasStop = in_array('stop', $offered, true);
            $hasVolume = in_array('volume', $offered, true);
            $hasVolumeChange = in_array('volume_change', $offered, true);
            $hasMute = in_array('mute', $offered, true);
            $hasTiltWindows = array_any($devices, static fn (array $row): bool => ($row['Type'] ?? '') === 'window' && ($row['Tilt'] ?? false) === true && DeviceIndex::abilitiesOf($row) !== []);
            $types = array_values(array_intersect(array_keys(DeviceIndex::TYPES), array_column(array_filter($devices, static fn (array $row): bool => DeviceIndex::abilitiesOf($row) !== []), 'Type')));
            $properties = [
                'room' => ['type' => 'string', 'description' => rtrim('Room as the user calls it, e.g. Küche. ' . $roomsText . $defaultRule)],
            ] + $floor + [
                'type' => ['type' => 'string', 'enum' => $types, 'description' => 'Device type, for groups such as all lights of a room. A device the user names (e.g. floor heating) goes into name; leave type empty unless the type is clear.'],
                'name' => ['type' => 'string', 'description' => 'Name or alias of one single device, a partial word is enough.'],
            ];
            if ($commands !== []) {
                // Jeder Teil nur, wenn ein freigegebenes Gerät ihn versteht.
                $hasMedia = in_array('play', $offered, true);
                // B86: Ein Mediaplayer ohne schaltbares Ein/Aus pausiert bei off und setzt bei on mit type=media fort; dieselbe
                // Prüfung wie in setState, auch ein Statustext ohne Aktion zählt (Review 18.10.2026, N11).
                $pausesOnOff = $hasMedia && array_any($devices, static fn (array $e): bool => !$e['ReadOnly'] && $index->pausesOnOff($e));
                $specials = array_any($devices, static fn (array $e): bool => !$e['ReadOnly'] && ($e['SpecialVia'] ?? []) !== []);
                // Klimagerät mit Ein-Aus-Variable (B116): Die Regel steht hier, eine Absage kostet eine Runde
                $airConditioners = array_any($devices, static fn (array $e): bool => !$e['ReadOnly'] && $e['Type'] === 'thermostat' && isset($e['roles']['switch']));
                $parts = array_filter([
                    in_array('on', $commands, true) ? 'on/off switch a device' : '',
                    // type=thermostat schaltet ein Klimagerät auch ein; neben einem Sonder-Sollwert stellt es dabei Heizkörper
                    // auf „On“, deshalb dann der Rat zum Namen (Nachreview 15.11.2026, Befund 2; Nachreview von af87f1c,
                    // Befund 4: „only with its name“ allein widersprach dem)
                    $airConditioners ? 'on switches an air conditioner on only with its name or type=thermostat'
                        . ($specials ? '; prefer the name, type=thermostat also sets radiator thermostats to their special setpoint On' : '') : '',
                    $specials ? 'on/off set a thermostat to its special setpoint On/Off, only with type=thermostat or its name' : '',
                    $pausesOnOff ? 'off pauses a media player without power switch, on with type=media resumes it' : '',
                    $hasBlinds ? 'open/close move a blind or window all the way' : '',
                    $hasStop && $hasBlinds ? ($hasMedia ? 'stop halts a moving blind or window and ends playback of a media player' : 'stop halts a moving blind or window') : ($hasMedia ? 'stop ends playback' : ''),
                    $hasMedia ? 'play/pause/next/previous control a media player' : '',
                ]);
                $properties['command'] = ['type' => 'string', 'enum' => $commands, 'description' => ucfirst(implode(', ', $parts)) . '.'];
            }
            if ($hasPercent) {
                $properties['percent'] = ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => $hasBlinds ? 'Brightness of a light, or how far a blind or window is open (0 closed, 100 open).' : 'Brightness of a light, 0 switches it off.'];
            }
            if ($hasSlats) {
                $properties['slats'] = ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => 'Slats of a blind in percent between their two end positions, the same number get_state gives; alone or with percent, open or close in one call.'];
            }
            if ($hasTemperature) {
                $properties['temperature'] = ['type' => 'number', 'description' => 'Target temperature in °C for a thermostat (heating setpoint).'];
            }
            if ($hasHumidity) {
                $properties['humidity'] = ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => 'Target humidity in percent for a humidifier or dehumidifier.'];
            }
            // Auswahl per Name: die Einträge der freigegebenen Geräte als Vokabular, ohne feste Liste,
            // damit ein Modell auch „high“ für „Hoch“ schicken kann.
            $known = function (string $role) use ($devices): string {
                $backend = $this->backend();
                $names = [];
                foreach ($devices as $row) {
                    if (DeviceIndex::abilitiesOf($row) === []) {
                        continue;
                    }
                    // Aufbereitete Einträge tragen ihre Variablen unter „roles“ (Bedienungs-Blindtest 12.10.2026)
                    foreach ($backend->options((int)($row['roles'][$role] ?? 0)) ?? [] as [, $caption]) {
                        $names[$caption] = true;
                    }
                }
                return implode(', ', array_keys($names));
            };
            if ($hasMode) {
                $list = $known('mode');
                $properties['mode'] = ['type' => 'string', 'description' => 'Operating mode by name.' . ($list === '' ? '' : ' Known modes: ' . $list . '.')];
            }
            if ($hasFan) {
                $list = $known('fan');
                $properties['fan_speed'] = ['type' => 'string', 'description' => 'Fan speed by name.' . ($list === '' ? '' : ' Known fan speeds: ' . $list . '.')];
            }
            if ($hasColorTemperature) {
                $properties['color_temperature'] = ['type' => 'number', 'minimum' => 1000, 'maximum' => 20000, 'description' => 'Colour temperature of a light in Kelvin: 2700 warm white, 4000 neutral white, 6500 cool white. Switches the light on; values outside its range go to the nearest end.'];
            }
            if ($hasColor) {
                $properties['color'] = ['type' => 'string', 'enum' => array_keys(DeviceIndex::COLORS), 'description' => 'Colour of a light. Switches the light on.'];
            }
            if ($hasVolume) {
                $properties['volume'] = ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => 'Volume of a media player in percent.'];
            }
            if ($hasVolumeChange) {
                $properties['volume_change'] = ['type' => 'number', 'minimum' => -100, 'maximum' => 100, 'description' => 'Changes the volume of a media player by this many percentage points; louder or quieter without a number means 10 or -10.'];
            }
            if ($hasMute) {
                $properties['mute'] = ['type' => 'boolean', 'description' => 'true mutes a media player, false unmutes it.'];
            }
            // Was der Assistent angeben kann, in der Reihenfolge des Schemas.
            $fields = array_values(array_filter([$commands !== [] ? 'a command' : '', $hasPercent ? 'percent' : '', $hasSlats ? 'slats' : '', $hasTemperature ? 'temperature' : '', $hasHumidity ? 'humidity' : '', $hasMode ? 'mode' : '', $hasFan ? 'fan_speed' : '', $hasColorTemperature ? 'color_temperature' : '', $hasColor ? 'color' : '', $hasVolume ? 'volume' : '', $hasVolumeChange ? 'volume_change' : '', $hasMute ? 'mute' : '']));
            $give = count($fields) > 1 ? implode(', ', array_slice($fields, 0, -1)) . ' or ' . array_last($fields) : $fields[0];
            $tools[] = [
                'name'        => 'set_state',
                'title'       => 'Switch or set',
                'description' => 'Switches or sets released devices: give ' . $give . '. '
                    . 'Give at least one of ' . ($floors === [] ? 'room, type and name' : 'room, floor, type and name') . '. A name must match exactly one device, otherwise nothing is changed and the answer lists the candidates; for groups use room and type. '
                    . (in_array('play', $offered, true) ? 'command=play alone resumes the media players paused in the last hour. ' : '')
                    . 'Devices of a group that do not understand the command are left out. '
                    . 'The answer waits up to 2 seconds for the devices to confirm: first line the count, then one line per device: room | name | type | result. '
                    . ($hasBlinds ? 'Blinds are slow: "moving" or "command sent" is a normal answer, not a failure. ' : '')
                    // HA Assist am nuc (09.10.2026): „Kipp das Fenster“ lehnte das Modell sonst ab.
                    . ($hasTiltWindows ? 'Tilt windows open by tilting: "tilt the window" means command=open. ' : '')
                    . (in_array('on', $commands, true) ? 'Example: "Lights off in the living room" → room=Wohnzimmer, type=light, command=off.' : 'Example:')
                    . (in_array('play', $offered, true) ? ' "Pause the music in the conservatory" → room=Wintergarten, type=media, command=pause.' : '')
                    . ($hasVolumeChange ? ' "Louder in the bathroom" → room=Bad, type=media, volume_change=10.' : '')
                    . (in_array('play', $offered, true) && in_array('volume', $offered, true) ? ' "Quiet music in the conservatory" → room=Wintergarten, type=media, command=play, volume=15.' : '')
                    . (in_array('play', $offered, true) && in_array('volume', $offered, true) ? ' "Quiet music in the conservatory" → room=Wintergarten, type=media, command=play, volume=15.' : '')
                    . ($hasPercent ? ' "Dim the ceiling light to a third" → name=Deckenlicht, percent=33.' : '')
                    . ($hasSlats ? ' "Close the blinds in the office with the slats at half" → room=Büro, type=blind, command=close, slats=50.' : '')
                    . ($hasTemperature ? ' "Set the heating in the guest room to 21 degrees" → room=Gast, temperature=21.' : '')
                    . ($hasHumidity ? ' "Set the dehumidifier in the basement to 50 percent" → room=Keller, type=humidifier, humidity=50.' : '')
                    . ($hasFan ? ' "Set the dehumidifier fan to high" → type=humidifier, fan_speed=high.' : ''),
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => $properties,
                    'additionalProperties' => false,
                ],
                // Zweimal „lauter“ ist lauter als einmal.
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => !$hasVolumeChange, 'openWorldHint' => false],
            ];
        }

        // Das Szenen-Werkzeug gibt es nur mit Szenen. Ihre Namen stehen in der Beschreibung, damit
        // der Assistent sie ohne eigenen Aufruf kennt.
        $scenes = $this->sceneIndex()->labels();
        if ($scenes !== []) {
            $shown = array_slice($scenes, 0, self::SCENES_IN_DESCRIPTION);
            $more = count($scenes) - count($shown);
            $tools[] = [
                'name'        => 'run_scene',
                'title'       => 'Start a scene',
                'description' => 'Starts one released scene, a prepared script or flow script of the home such as "movie night". '
                    . 'The name must match exactly one scene, otherwise nothing is started and the answer lists the candidates. '
                    . 'Without a name nothing is started and the answer lists all scenes. The answer confirms the start, not the effect. '
                    . 'Scenes: ' . implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '') . '.',
                'inputSchema' => [
                    'type'                 => 'object',
                    'properties'           => [
                        'name' => ['type' => 'string', 'description' => 'Name or alias of the scene, a partial word is enough.'],
                        'room' => ['type' => 'string', 'description' => 'Room of the scene, only needed if several scenes share a name.'],
                    ],
                    'additionalProperties' => false,
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ];
        }
        return $tools;
    }

    /**
     * Angaben für „initialize“. Ein Zugang mit Standardraum bekommt gesagt, wo er steht.
     *
     * @return array{name: string, title: string, version: string, instructions: string}
     */
    private function serverInfo(?array $access = null): array
    {
        $instructions = $this->Translate('You control a smart home by voice. Answer briefly and in the language of the user. Use the room names and types from the tool answers. Do not count yourself, the first line of every answer gives the count.');
        // HA Assist am nuc (09.10.2026): Nach „fährt“ meldete das Modell „ist jetzt ganz aufgemacht“.
        $instructions .= ' ' . $this->Translate('"moving" or "command sent" means the device has not arrived yet; then say that it is still moving.');
        // Claude-App (10.10.2026): Über den Nur-Lese-Zugang begründete Claude eine Absage mit einem
        // fehlenden Werkzeug statt mit dem Zugang.
        if (($access['ReadOnly'] ?? false) === true) {
            $instructions .= ' ' . $this->Translate(self::READ_ONLY_NOTE);
        }
        $defaultRoom = $this->defaultRoomOf($access);
        if ($defaultRoom !== '') {
            $instructions .= ' ' . sprintf($this->Translate('You are in room %s. Commands and questions without a room mean this room; use room=all for the whole house.'), $defaultRoom);
        }
        return [
            // Mit dem Namen der Instanz: HA zeigt den Servernamen in der Liste beim Agenten, und zwei
            // Instanzen hießen dort vorher beide „symcon-voicecontrol“.
            'name'         => 'Symcon ' . IPS_GetName($this->InstanceID),
            'title'        => $this->Translate('Symcon Home Agent'),
            'version'      => $this->version(),
            'instructions' => $instructions,
        ];
    }

    /**
     * @param null|array<string, mixed> $access Zugang, über den der Aufruf kam; null bei den Skriptfunktionen
     * @return array{text: string, isError: bool}
     */
    private function callTool(string $name, array $arguments, ?array $access = null, ?string $client = null): array
    {
        $started = hrtime(true);
        $readOnly = ($access['ReadOnly'] ?? false) === true;
        $defaultRoom = $this->defaultRoomOf($access);
        // Kamerabilder nur für Zugänge mit dem Haken (B102); Skriptfunktionen haben keinen Zugang und kein Bild.
        $images = ($access['Images'] ?? false) === true;
        $index = match (true) {
            $name === 'show_camera'                => $images ? $this->deviceIndex($defaultRoom) : null,
            $name === 'camera_image'               => $images ? $this->deviceIndex($defaultRoom) : null,
            $name === 'get_state'                  => $this->deviceIndex($defaultRoom),
            $name === 'show_chart'                 => $this->deviceIndex($defaultRoom),
            $name === 'show_devices'               => $this->deviceIndex($defaultRoom),
            $readOnly                              => null,
            $name === 'set_state'                  => $this->deviceIndex($defaultRoom),
            $name === 'control_device'             => $this->deviceIndex($defaultRoom),
            $name === 'run_scene'                  => $this->sceneIndex(),
            default                                => null,
        };
        $outcome = match (true) {
            in_array($name, ['show_camera', 'camera_image'], true) && !$images => ['text' => $this->Translate('Camera images are not released for this access.'), 'isError' => true],
            $index === null                        => ['text' => 'Unknown tool ' . $name, 'isError' => true],
            $name === 'show_camera'                => $this->withNow($index->camera($arguments)),
            $name === 'camera_image'               => $index->cameraPart($arguments),
            $name === 'get_state'                  => $this->withNow($this->withImageNote($index->getState($arguments), $index, $access)),
            $name === 'show_chart'                 => $index->chart($arguments),
            $name === 'show_devices'               => $this->withImageNote($index->cards($arguments, $readOnly), $index, $access),
            $name === 'control_device'             => $index->controlDevice($arguments),
            $name === 'set_state'                  => $index->setState($arguments),
            default                                => $index->runScene($arguments),
        };
        return $this->logged($name, $arguments, $outcome, $access, $index === null ? 'invalid' : $index->problem(), $started, $client);
    }

    /**
     * Nennt eine Antwort eine Kamera und hat der Zugang den Haken „Kamerabilder“ nicht, sagt es die Antwort selbst.
     * Die Beschreibung von get_state allein reicht nicht: Clients halten Werkzeuglisten lange fest, und ein Assistent
     * meldete seinem Anwender nur, die Schnittstelle schicke kein Bild. Skriptfunktionen haben keinen Zugang.
     *
     * @param array<string, mixed>      $outcome
     * @param null|array<string, mixed> $access
     * @return array<string, mixed>
     */
    private function withImageNote(array $outcome, DeviceIndex $index, ?array $access): array
    {
        if ($access !== null && ($access['Images'] ?? false) !== true && $index->namedCamera()) {
            $outcome['text'] .= "\n" . $this->Translate('Camera images are not released for this access (checkbox "Camera images" at the access).');
        }
        return $outcome;
    }

    /**
     * Hängt Datum, Uhrzeit und Wochentag an eine Antwort von get_state. Zum Zeitpunkt des Aufrufs,
     * weil Clients Anleitung und Werkzeugliste lange zwischenspeichern (Backlog B14, wie HAs
     * GetDateTime). Die Skriptfunktionen bekommen die Zeile nicht.
     *
     * @param array{text: string, isError: bool, image?: array{data: string, mimeType: string}} $outcome
     * @return array{text: string, isError: bool, image?: array{data: string, mimeType: string}}
     */
    private function withNow(array $outcome): array
    {
        $now = time();
        $outcome['text'] .= "\n" . sprintf($this->Translate('Now: %s'), date('Y-m-d H:i', $now) . ' (' . $this->Translate(date('l', $now)) . ')');
        return $outcome;
    }

    /**
     * Schreibt Aufruf und Antwort ins Debug der Instanz, für Werkzeuge wie für Skriptfunktionen.
     *
     * @param array{text: string, isError: bool} $outcome
     * @param null|array<string, mixed> $access
     * @return array{text: string, isError: bool}
     */
    private function logged(string $name, array $arguments, array $outcome, ?array $access = null, ?string $problem = null, ?int $started = null, ?string $client = null): array
    {
        $this->SendDebug('Tool', ($access === null ? '' : '[' . $access['Name'] . '] ') . $name . ' ' . json_encode($arguments, JSON_UNESCAPED_UNICODE) . ' → ' . ($outcome['isError'] ? 'ERROR: ' : '') . str_replace("\n", ' ‖ ', $outcome['text']), 0);
        $request = self::compactArguments($arguments);
        // In die Liste nur, was ein Assistent nicht erreicht hat; Skriptfunktionen sieht der Aufrufer selbst.
        if ($access !== null && $problem !== null) {
            $this->rememberProblem([
                'access'  => (string)$access['Name'],
                'request' => trim($name . ' ' . $request),
                'result'  => DeviceIndex::singleLine((string)strtok($outcome['text'], "\n"), self::FAILURE_TEXT_LENGTH),
                'kind'    => $problem,
            ]);
        }
        $this->writeLog($access === null ? 'script' : (string)$access['Name'], $name, (string)$client, $request, ($started === null ? 0 : intdiv(hrtime(true) - $started, 1_000_000)) . ' ms', $outcome['text']);
        return $outcome;
    }

    /** Argumente eines Aufrufs kurz und lesbar: room=Küche command=on, leere weggelassen. */
    private static function compactArguments(array $arguments): string
    {
        $parts = [];
        foreach ($arguments as $key => $value) {
            if ($value === '' || $value === null || $value === []) {
                continue;
            }
            $parts[] = $key . '=' . match (true) {
                is_bool($value)   => $value ? 'true' : 'false',
                is_scalar($value) => (string)$value,
                default           => (string)json_encode($value, JSON_UNESCAPED_UNICODE),
            };
        }
        return DeviceIndex::singleLine(implode(' ', $parts), self::FAILURE_TEXT_LENGTH);
    }

    /**
     * Merkt einen Eintrag für „Was nicht geklappt hat“, die neuesten 50. Abgewiesene Anmeldungen desselben
     * Absenders kurz hintereinander zählen in einem Eintrag, sonst füllt ein Client mit altem Token die Liste.
     *
     * @param array{access: string, request: string, result: string, kind: string, sender?: string} $entry
     */
    private function rememberProblem(array $entry): void
    {
        $now = time();
        $this->changeStored('Problems', static function (array $list) use ($entry, $now): array {
            $list = array_values($list);
            $last = array_key_last($list);
            if ($entry['kind'] === 'sign_in' && $last !== null && ($list[$last]['kind'] ?? '') === 'sign_in'
                && ($list[$last]['sender'] ?? '') === ($entry['sender'] ?? '') && $now - (int)$list[$last]['time'] <= self::PROBLEMS_SIGN_IN_MERGE_SECONDS) {
                $list[$last]['count'] = (int)($list[$last]['count'] ?? 1) + 1;
                $list[$last]['time'] = $now;
                return $list;
            }
            $list[] = $entry + ['time' => $now, 'count' => 1];
            return array_slice($list, -self::PROBLEMS_MAX_ENTRIES);
        }, true);
    }

    /** @return list<array{Time: string, Access: string, Request: string, Result: string, Hint: string}> neueste zuerst */
    private function problemRows(): array
    {
        $rows = [];
        foreach (array_reverse(array_values($this->storedJson('Problems', true))) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $signIn = ($entry['kind'] ?? '') === 'sign_in';
            $count = (int)($entry['count'] ?? 1);
            $rows[] = [
                'Time'    => date('d.m. H:i:s', (int)($entry['time'] ?? 0)),
                'Access'  => (string)($entry['access'] ?? ''),
                'Request' => $signIn ? sprintf($this->Translate('Sign-in from %s'), (string)($entry['sender'] ?? '?')) : (string)($entry['request'] ?? ''),
                'Result'  => ($signIn ? $this->Translate('Token missing or wrong') : (string)($entry['result'] ?? '')) . ($count > 1 ? ' (' . $count . '×)' : ''),
                'Hint'    => $this->Translate(self::PROBLEM_HINTS[$entry['kind'] ?? ''] ?? self::PROBLEM_HINTS['invalid']),
            ];
        }
        return $rows;
    }

    /** Überschrift des Bereichs: mit der Zahl der Einträge der letzten 24 Stunden. */
    private function troubleCaption(): string
    {
        $since = time() - 86400;
        $recent = count(array_filter($this->storedJson('Problems', true), static fn (mixed $entry): bool => is_array($entry) && (int)($entry['time'] ?? 0) >= $since));
        return $recent === 0 ? $this->Translate('What did not work') : sprintf($this->Translate('What did not work (%d in the last 24 hours)'), $recent);
    }

    /** Nur für das Formular: leert die Liste „Was nicht geklappt hat“. */
    public function UIClearProblems(): void
    {
        $this->changeStored('Problems', static fn (array $list): array => [], true);
        $this->UpdateFormField('Problems', 'values', '[]');
        $this->UpdateFormField('PanelTrouble', 'caption', $this->troubleCaption());
    }

    /**
     * Pfad einer Protokolldatei: die aktuelle oder die vorige.
     *
     * Store-Richtlinie 1 (Zugriff auf lokale Dateien): bewusste Ausnahme. Das Modul schreibt, liest und löscht nur diese
     * beiden Dateien im Logverzeichnis von Symcon, homeagent_<InstanzID>.log und .old.log, und nur, wenn der Anwender
     * „Protokoll führen“ einschaltet. Der Pfad ist fest und hängt von keiner Eingabe ab.
     */
    private function logFile(bool $old = false): string
    {
        return rtrim(IPS_GetLogDir(), '/\\') . DIRECTORY_SEPARATOR . 'homeagent_' . $this->InstanceID . ($old ? '.old.log' : '.log');
    }

    /**
     * Schreibt eine Zeile ins Protokoll, wenn es eingeschaltet ist. Nach 24 Stunden oder der eingestellten
     * Zeilenzahl wird die aktuelle Datei zur vorigen, so liegen immer ein bis zwei Tage vor. Tokens,
     * Adressen und Kopplungscodes übergibt kein Aufrufer.
     */
    private function writeLog(string ...$fields): void
    {
        if (!$this->ReadPropertyBoolean('LogEnabled')) {
            return;
        }
        $now = microtime(true);
        // Leere Felder fallen weg (initialize ohne Argumente)
        $line = date('Y-m-d H:i:s', (int)$now) . sprintf('.%03d', (int)(($now - floor($now)) * 1000)) . ' | ' . implode(' | ', array_filter($fields, static fn (string $field): bool => $field !== ''));
        $line = mb_substr(str_replace(["\r\n", "\n", "\r"], ' ‖ ', $line), 0, self::LOG_LINE_MAX);
        $lock = 'HAGT_Log_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return;
        }
        try {
            $current = $this->logFile();
            if (!is_dir(dirname($current))) {
                @mkdir(dirname($current), 0777, true);
            }
            $state = json_decode($this->GetBuffer('LogState'), true);
            if (!is_file($current)) {
                $state = ['started' => (int)$now, 'lines' => 0];
            } elseif (!is_array($state)) {
                // Nach einem Neustart: Beginn aus der ersten Zeile, Zeilen gezählt, ohne die Datei ganz einzulesen (Review
                // 14.10.2026: file() brauchte das Doppelte der Datei und sprengte bei großen Dateien das memory_limit)
                $first = '';
                $count = 0;
                $handle = @fopen($current, 'rb');
                if ($handle !== false) {
                    $first = (string)fgets($handle);
                    rewind($handle);
                    while (!feof($handle)) {
                        $count += substr_count((string)fread($handle, 65536), "\n");
                    }
                    fclose($handle);
                }
                $state = ['started' => (int)(strtotime(substr($first, 0, 19)) ?: filemtime($current)), 'lines' => $count];
            }
            $max = max(self::LOG_MIN_LINES, $this->ReadPropertyInteger('LogLines'));
            if ((int)$state['lines'] >= $max || (int)$state['started'] <= (int)$now - self::LOG_ROTATE_SECONDS) {
                @rename($current, $this->logFile(true));
                $state = ['started' => (int)$now, 'lines' => 0];
            }
            file_put_contents($current, $line . "\n", FILE_APPEND | LOCK_EX);
            $state['lines'] = (int)$state['lines'] + 1;
            $this->SetBuffer('LogState', (string)json_encode($state));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /**
     * Zeile ohne Anmeldung (abgewiesene Origin, Anmeldung, OAuth): je Absender höchstens ANONYMOUS_LOG_LINES in
     * ANONYMOUS_LOG_SECONDS, von allen zusammen das Zehnfache, beim Erreichen einmal ein Hinweis. Review 14.10.2026: Wer die
     * Adresse kannte, verdrängte mit solchen Zeilen die echten aus beiden Dateien.
     */
    private function writeAnonymousLog(string $sender, string ...$fields): void
    {
        if (!$this->ReadPropertyBoolean('LogEnabled')) {
            return;
        }
        $now = time();
        $verdict = 'quiet';
        $this->changeStored('LogQuiet', static function (array $quiet) use ($sender, $now, &$verdict): array {
            if ((int)($quiet['since'] ?? 0) <= $now - self::ANONYMOUS_LOG_SECONDS) {
                $quiet = ['since' => $now, 'all' => 0, 'senders' => []];
            }
            $mine = (int)($quiet['senders'][$sender] ?? 0);
            $all = (int)($quiet['all'] ?? 0);
            if ($mine < self::ANONYMOUS_LOG_LINES && $all < self::ANONYMOUS_LOG_LINES * 10) {
                $verdict = 'write';
            } elseif ($mine === self::ANONYMOUS_LOG_LINES || $all === self::ANONYMOUS_LOG_LINES * 10) {
                $verdict = 'notice';
            }
            if (count($quiet['senders'] ?? []) < 1000 || isset($quiet['senders'][$sender])) {
                $quiet['senders'][$sender] = $mine + 1;
            }
            $quiet['all'] = $all + 1;
            return $quiet;
        });
        if ($verdict === 'write') {
            $this->writeLog('–', ...$fields);
        } elseif ($verdict === 'notice') {
            $this->writeLog('–', sprintf('further lines from %s suppressed for %d min', $sender, intdiv(self::ANONYMOUS_LOG_SECONDS, 60)));
        }
    }

    /**
     * Inhalt beider Protokolldateien, die vorige zuerst, von jeder höchstens die letzten $tail Bytes in ganzen Zeilen.
     * Anzeige und Download lasen beide Dateien ganz (Review 14.10.2026: der Download brauchte rund das 3,8-Fache beider
     * Dateien, mit 5000 vollen Zeilen mehr als die 64 MB der SymBox).
     */
    private function logText(int $tail = self::LOG_TAIL_BYTES): string
    {
        $text = '';
        foreach ([$this->logFile(true), $this->logFile()] as $file) {
            $size = is_file($file) ? (int)filesize($file) : 0;
            if ($size === 0) {
                continue;
            }
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            if ($size > $tail) {
                fseek($handle, -$tail, SEEK_END);
                fgets($handle);
            }
            $text .= (string)stream_get_contents($handle);
            fclose($handle);
        }
        return $text;
    }

    /** Nur für das Formular: die letzten Zeilen des Protokolls, neueste zuerst, im Fenster „Protokoll“. */
    public function UIShowLog(): void
    {
        $lines = array_reverse(array_slice(array_values(array_filter(explode("\n", $this->logText(self::LOG_SHOW_LINES * self::LOG_LINE_MAX * 2)), static fn (string $line): bool => $line !== '')), -self::LOG_SHOW_LINES));
        $this->UpdateFormField('LogView', 'values', (string)json_encode(array_map(static fn (string $line): array => ['Line' => $line], $lines)));
        $this->UpdateFormField('LogPopup', 'visible', true);
    }

    /**
     * Nur für das Formular: beide Protokolldateien als eine Textdatei. Der Knopf trägt den Parameter download,
     * dann lädt die Konsole eine Data-URL als Datei herunter (Doku Button, ab 7.0).
     */
    public function UIDownloadLog(): string
    {
        $text = $this->logText();
        return $text === '' ? $this->Translate('The protocol is empty.') : 'data:text/plain;charset=utf-8;base64,' . base64_encode($text);
    }

    /** Nur für das Formular: löscht beide Protokolldateien. */
    public function UIClearLog(): void
    {
        $lock = 'HAGT_Log_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return;
        }
        try {
            foreach ([$this->logFile(true), $this->logFile()] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            $this->SetBuffer('LogState', '');
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function deviceIndex(string $defaultRoom = ''): DeviceIndex
    {
        $index = new DeviceIndex($this->usableDevices(), $this->backend(), $this->roomIndex(), $defaultRoom);
        $index->addSources($this->usableSources());
        $index->setTariff($this->priceVariable(), (float)@$this->ReadPropertyFloat('FeedInTariff'));
        $index->setForecast($this->forecastVariable(), $this->forecastUnitVariable());
        $index->setWeather($this->weatherInstance());
        return $index;
    }

    private function sceneIndex(): SceneIndex
    {
        return new SceneIndex($this->usableScenes(), $this->backend(), $this->roomIndex());
    }

    /**
     * Geräte ohne Fehler in ihrer Zeile. Geprüft wird bei jedem Aufruf, damit ein Gerät, dessen
     * Variable gelöscht wurde, sofort gesperrt ist und nicht erst nach dem nächsten Übernehmen.
     *
     * @return list<array<string, mixed>>
     */
    private function usableDevices(): array
    {
        return $this->withoutFaultyRows($this->deviceList(), 'Devices');
    }

    /** @return list<array<string, mixed>> */
    private function usableScenes(): array
    {
        return $this->withoutFaultyRows($this->sceneList(), 'Scenes');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withoutFaultyRows(array $rows, string $listName): array
    {
        $faulty = array_column(array_filter($this->validateLists(), static fn (array $p): bool => $p['list'] === $listName), 'index');
        return array_values(array_filter($rows, static fn (array $row, int $index): bool => !in_array($index, $faulty, true), ARRAY_FILTER_USE_BOTH));
    }

    /** Die Variable des Strompreises, wenn sie existiert und eine Bilanz eingetragen ist; sonst 0 (B72). */
    private function priceVariable(): int
    {
        // Vor dem Neuladen der Bibliothek gibt es die Property bei bestehenden Instanzen noch nicht.
        $id = (int)@$this->ReadPropertyInteger('PriceVariableID');
        return $id > 1 && IPS_VariableExists($id) && $this->balanceKeys() !== [] ? $id : 0;
    }

    /**
     * Was an der Einheit des Strompreises fehlt: null = nichts (oder kein Strompreis), '' = keine Einheit, sonst die
     * Einheit, die weder Cent noch Euro ist. Dann gibt es keine Kosten. Die Regel selbst steht in DeviceIndex.
     */
    private function priceUnitProblem(int $price): ?string
    {
        if ($price === 0) {
            return null;
        }
        $unit = trim($this->backend()->unit($price));
        return DeviceIndex::priceUnitKnown($unit) ? null : $unit;
    }

    /** Die Textvariable der Preisvorschau (B118), wenn sie existiert; sonst 0. */
    private function forecastVariable(): int
    {
        // Vor dem Neuladen der Bibliothek gibt es die Property bei bestehenden Instanzen noch nicht.
        $id = (int)@$this->ReadPropertyInteger('PriceForecastVariableID');
        return $id > 1 && IPS_VariableExists($id) ? $id : 0;
    }

    /**
     * Der Strompreis als Quelle der Einheit für die Preisvorschau: Die Liste trägt keine. Anders als für die Kosten
     * (priceVariable) braucht es dafür keine Energiebilanz.
     */
    private function forecastUnitVariable(): int
    {
        $id = (int)@$this->ReadPropertyInteger('PriceVariableID');
        return $id > 1 && IPS_VariableExists($id) ? $id : 0;
    }

    /** Die eingetragene Wetterinstanz, ungeprüft (0 oder 1 = keine). */
    private function weatherProperty(): int
    {
        // Vor dem Neuladen der Bibliothek gibt es die Property bei bestehenden Instanzen noch nicht.
        return (int)@$this->ReadPropertyInteger('WeatherInstanceID');
    }

    /** Die Wetterinstanz (B21), wenn sie existiert und zu einem unterstützten Modul gehört; sonst 0. */
    private function weatherInstance(): int
    {
        $id = $this->weatherProperty();
        return $id > 1 && IPS_InstanceExists($id) && in_array(IPS_GetInstance($id)['ModuleInfo']['ModuleID'], WeatherForecast::MODULES, true) ? $id : 0;
    }

    /** Gibt es die Preisvorschau samt Einheit? Nur dann nennt die Werkzeugliste type=price und hours. */
    private function hasForecast(): bool
    {
        $unit = $this->forecastUnitVariable();
        return $this->forecastVariable() > 0 && $unit > 0 && DeviceIndex::priceUnitKnown($this->backend()->unit($unit));
    }

    /**
     * Quellen der Bilanz (B82), die Liste „Quellen“. Die alten Felder bis build 191 übernimmt Migrate().
     *
     * @return list<array<string, mixed>>
     */
    private function sources(): array
    {
        return $this->storedSources();
    }

    /** @return list<array<string, mixed>> */
    private function storedSources(): array
    {
        // Vor dem Neuladen der Bibliothek gibt es die Property bei bestehenden Instanzen noch nicht.
        $rows = json_decode((string)@$this->ReadPropertyString('Sources'), true);
        return is_array($rows) ? array_values($rows) : [];
    }

    /** Namen der übernommenen Felder je Art, in der Sprache der Anlage. */
    private const SOURCE_NAMES = ['grid' => 'Grid', 'solar' => 'Solar', 'battery' => 'Battery'];

    private function sourcesUsable(): bool
    {
        return !array_any($this->validateLists(), static fn (array $p): bool => $p['list'] === 'Sources');
    }

    /** @return list<array<string, mixed>> */
    private function usableSources(): array
    {
        return $this->sourcesUsable() ? $this->sources() : [];
    }

    /**
     * Teile der Bilanz, die eingetragen und benutzbar sind.
     *
     * @return array<string, true> Schlüssel aus DeviceIndex::BALANCE
     */
    private function balanceKeys(bool $power = false): array
    {
        $keys = [];
        foreach ($this->usableSources() as $source) {
            [$in, $out] = DeviceIndex::SOURCE_KEYS[(string)$source['Type']];
            foreach ([[$in, $power ? 'PowerIn' : 'EnergyIn'], [$out, $power ? 'PowerOut' : 'EnergyOut']] as [$key, $field]) {
                if ($key !== null && (int)($source[$field] ?? 0) > 1) {
                    $keys[$key] = true;
                }
            }
        }
        return $keys;
    }

    /**
     * Der Endpunkt schließt nur bei Fehlern in der Raumliste oder ohne gültigen Zugang; alle anderen
     * Fehler sperren ihren Eintrag.
     *
     * @param list<array{list: string, index: int, text: string}> $problems
     */
    private function endpointClosed(array $problems): bool
    {
        return array_any($problems, static fn (array $p): bool => $p['list'] === 'Rooms') || $this->usableAccesses() === [];
    }

    /** Überschrift bei geschlossenem Endpunkt: nur, was wirklich vorliegt (B96). Englischer Schlüssel für Translate(). */
    private function closedHeading(array $problems): string
    {
        $rooms = array_any($problems, static fn (array $p): bool => $p['list'] === 'Rooms');
        $accesses = $this->usableAccesses() === [];
        return match (true) {
            $rooms && $accesses => 'The room list has errors and no access is free of errors, the endpoint stays closed until this is corrected',
            $rooms              => 'The room list has errors, the endpoint stays closed until this is corrected',
            default             => 'No access is free of errors, the endpoint stays closed until this is corrected',
        };
    }

    /**
     * Meldet jedes Objekt der Listen als Referenz, damit Symcon beim Löschen einer Variable oder
     * eines Skripts die Instanz nennt (wie BlindControl). Alte Referenzen fallen vorher weg.
     */
    private function registerReferences(): void
    {
        foreach ($this->GetReferenceList() as $reference) {
            $this->UnregisterReference($reference);
        }
        // Die Preisvorschau und der Strompreis als Quelle ihrer Einheit, auch ohne Energiebilanz
        $variables = [$this->priceVariable(), $this->forecastVariable(), $this->forecastVariable() > 0 ? $this->forecastUnitVariable() : 0];
        foreach ($this->sources() as $source) {
            foreach (['EnergyIn', 'EnergyOut', 'PowerIn', 'PowerOut'] as $field) {
                $variables[] = (int)($source[$field] ?? 0);
            }
        }
        // Raumklima: die Variablen, die für Temperatur und Luftfeuchte eines Raums stehen
        foreach ($this->listProperty('Rooms') as $room) {
            foreach (self::ROOM_CLIMATE as $field => $kind) {
                $variables[] = (int)($room[$field] ?? 0);
            }
        }
        // Das Standbild einer Kamera (B102) ist ein Medienobjekt
        $media = [];
        foreach ($this->deviceList() as $entry) {
            $roles = DeviceIndex::rolesOf($entry);
            $media[] = $roles['image'] ?? 0;
            unset($roles['image']);
            $variables = array_merge($variables, array_values($roles));
        }
        $scripts = array_map(static fn (array $entry): int => (int)($entry['ScriptID'] ?? 0), $this->sceneList());
        $ids = array_merge(
            array_filter(array_unique($media), static fn (int $id): bool => $id > 1 && IPS_MediaExists($id)),
            array_filter(array_unique($variables), static fn (int $id): bool => IPS_VariableExists($id)),
            array_filter(array_unique($scripts), static fn (int $id): bool => IPS_ScriptExists($id)),
            array_filter([$this->weatherInstance()])
        );
        foreach ($ids as $id) {
            $this->RegisterReference($id);
        }
    }

    private function roomIndex(): RoomIndex
    {
        // Innerhalb von checkedOnce() gilt die Raumliste der Anfrage; sie wird je Anfrage sonst bis zu sechsmal gebaut,
        // jedes Mal mit IPS_VariableExists je Klimavariable (Code-Review 13.11.2026, Befund 10).
        if ($this->rooms !== null) {
            return $this->rooms;
        }
        // Raumklima: Eine Variable, die es nicht mehr gibt, wirkt nicht, so wie ein unbekannter Standardraum. Gesperrt
        // wird nichts, der Selbsttest nennt sie (missingClimate).
        return new RoomIndex(array_map(static function (array $room): array {
            foreach (self::ROOM_CLIMATE as $field => $label) {
                if (self::climateGone((int)($room[$field] ?? 0))) {
                    $room[$field] = 0;
                }
            }
            return $room;
        }, $this->listProperty('Rooms')));
    }

    /** Raumliste der laufenden Anfrage (checkedOnce()); null = jeder Aufruf baut sie selbst. */
    private ?RoomIndex $rooms = null;

    /** Eine Klimavariable der Raumliste, die angegeben ist, aber nicht mehr existiert (roomIndex(), missingClimate()). */
    private static function climateGone(int $variable): bool
    {
        return $variable > 1 && !IPS_VariableExists($variable);
    }

    /** Spalten der Raumliste für das Klima des Raums und wie der Selbsttest sie nennt. */
    private const ROOM_CLIMATE = ['TemperatureVariableID' => 'temperature', 'HumidityVariableID' => 'humidity'];

    /** Name eines Objekts mit dem Ort darüber, so wie ihn die Textspalten der Listen zeigen. */
    private static function objectLabel(int $objectId): string
    {
        $parent = IPS_GetParent($objectId);
        return IPS_GetName($objectId) . ($parent > 0 ? ' (' . IPS_GetLocation($parent) . ')' : '');
    }

    /**
     * Texte für die sichtbaren Spalten der Raumliste, wie deviceLabels() für die Geräteliste: der Name der Variable mit
     * ihrem Ort, „-“ ohne Angabe. Die Variablenauswahl als Spalte zeigte „Kein(e)“ in jeder leeren Zelle und schnitt den
     * Ort vor dem Gerät ab (Hardcopy 13.11.2026).
     *
     * @param array<string, mixed> $row Zeile der Property Rooms
     * @return array<string, string> Spaltenname (TemperatureLabel, HumidityLabel) => Text
     */
    private function roomLabels(array $row): array
    {
        $labels = [];
        foreach (self::ROOM_CLIMATE as $field => $kind) {
            $variableId = (int)($row[$field] ?? 0);
            $labels[str_replace('VariableID', 'Label', $field)] = match (true) {
                $variableId <= 1                  => '-',
                IPS_VariableExists($variableId)   => self::objectLabel($variableId),
                default                           => '#' . $variableId . ' ?',
            };
        }
        return $labels;
    }

    /**
     * Nur für das Konfigurationsformular: zieht im Dialog einer Raumzeile die unsichtbaren Texte nach, wenn dort eine
     * andere Variable für Temperatur oder Luftfeuchte gewählt wird; aus ihnen entstehen die Spalten der Liste.
     */
    public function UIRoomChanged(int $TemperatureVariableID, int $HumidityVariableID): void
    {
        foreach ($this->roomLabels(['TemperatureVariableID' => $TemperatureVariableID, 'HumidityVariableID' => $HumidityVariableID]) as $field => $label) {
            $this->UpdateFormField($field, 'value', $label);
        }
    }

    /**
     * Angaben zum Klima in der Raumliste, deren Variable es nicht gibt.
     *
     * @return list<array{room: string, kind: string, variable: int}>
     */
    private function missingClimate(): array
    {
        $missing = [];
        foreach ($this->listProperty('Rooms') as $room) {
            foreach (self::ROOM_CLIMATE as $field => $kind) {
                $variable = (int)($room[$field] ?? 0);
                if (self::climateGone($variable)) {
                    $missing[] = ['room' => trim((string)($room['Name'] ?? '')), 'kind' => $kind, 'variable' => $variable];
                }
            }
        }
        return $missing;
    }

    /**
     * Räume aus Zeilen der Geräteliste (auch fehlerhafter), die weder als Name noch als Alias in der Raumliste stehen.
     *
     * @return list<string>
     */
    private function missingRooms(): array
    {
        $index = $this->roomIndex();
        $missing = [];
        foreach ($this->listProperty('Devices') as $row) {
            $room = trim((string)($row['Room'] ?? ''));
            if ($room !== '' && $index->nameOf($room) === null) {
                $missing[mb_strtolower($room)] ??= $room;
            }
        }
        $missing = array_values($missing);
        sort($missing, SORT_STRING | SORT_FLAG_CASE);
        return $missing;
    }

    /** Beschriftung einer Leistung der Energiebilanz in Selbsttest und Log, in der Sprache der Anlage. */
    private function powerCaption(string $key): string
    {
        return $this->Translate(match ($key) {
            'import'    => 'grid import power',
            'export'    => 'grid export power',
            'solar'     => 'solar power',
            'charge'    => 'battery charge power',
            default     => 'battery discharge power',
        });
    }

    /** Beschriftung eines Bilanzzählers in Selbsttest und Log, in der Sprache der Anlage. */
    private function balanceCaption(string $key): string
    {
        return $this->Translate(match ($key) {
            'import'    => 'grid import',
            'export'    => 'grid export',
            'solar'     => 'solar production',
            'charge'    => 'battery charge',
            default     => 'battery discharge',
        });
    }

    /** @return list<array<string, mixed>> */
    private function deviceList(): array
    {
        return $this->listProperty('Devices');
    }

    /**
     * Zugänge in fester Form: je Assistent ein Token, dazu Standardraum, „nur lesen“ und ob das
     * Token auch in der Adresse stehen darf.
     *
     * @return list<array{Name: string, Token: string, DefaultRoom: string, ReadOnly: bool, InPath: bool}>
     */
    private function accessList(): array
    {
        return array_map(static fn (array $row): array => [
            'Name'        => trim((string)($row['Name'] ?? '')),
            // Beim Einfügen mitkopierte Leerzeichen am Rand gehören nicht zum Token
            'Token'       => trim((string)($row['Token'] ?? '')),
            'DefaultRoom' => trim((string)($row['DefaultRoom'] ?? '')),
            'ReadOnly'    => (bool)($row['ReadOnly'] ?? false),
            'InPath'      => (bool)($row['InPath'] ?? false),
            // Kamerabilder (B102): nur mit diesem Haken liefert show_camera ein Bild
            'Images'      => (bool)($row['Images'] ?? false),
        ], $this->listProperty('Accesses'));
    }

    /**
     * Zugänge, über die man sich anmelden kann: mit Token und ohne Fehler in ihrer Zeile. Die
     * Schlüssel bleiben die Zeilen der Property.
     *
     * @return array<int, array{Name: string, Token: string, DefaultRoom: string, ReadOnly: bool, InPath: bool}>
     */
    private function usableAccesses(): array
    {
        $faulty = array_column(array_filter($this->validateLists(), static fn (array $p): bool => $p['list'] === 'Accesses'), 'index');
        return array_filter($this->accessList(), static fn (array $access, int $index): bool => $access['Token'] !== '' && !in_array($index, $faulty, true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Zugänge, deren Standardraum weder in der Raumliste noch bei einem Gerät steht: Name des Zugangs => Raum.
     * Der Standardraum bleibt freier Text. Ein Tippfehler sperrte bis build 241 den Zugang und mit ihm oft den
     * Endpunkt (Durchsicht des Formulars 24.10.2026: Standardraum eingetragen, bevor es Räume gab); jetzt wirkt er
     * nur nicht und wird genannt (B96).
     *
     * @return array<string, string>
     */
    private function unknownDefaultRooms(): array
    {
        $unknown = [];
        foreach ($this->accessList() as $access) {
            if ($access['DefaultRoom'] !== '' && !$this->knowsRoom($access['DefaultRoom'])) {
                $unknown[$access['Name']] = $access['DefaultRoom'];
            }
        }
        return $unknown;
    }

    private function knowsRoom(string $room): bool
    {
        return $this->roomIndex()->isKnown($room)
            || array_any($this->deviceList(), static fn (array $entry): bool => DeviceIndex::normalize((string)($entry['Room'] ?? '')) === DeviceIndex::normalize($room));
    }

    /** Standardraum eines Zugangs, leer, wenn es keinen gibt oder der Raum unbekannt ist (B96). */
    private function defaultRoomOf(?array $access): string
    {
        $room = trim((string)($access['DefaultRoom'] ?? ''));
        return $room !== '' && $this->knowsRoom($room) ? $room : '';
    }

    private function hasAccessWithToken(): bool
    {
        return array_any(array_column($this->accessList(), 'Token'), static fn (string $token): bool => $token !== '');
    }

    /** @return list<array<string, mixed>> Zeilen einer Listen-Property */
    private function listProperty(string $name): array
    {
        // Vor dem Neuladen der Bibliothek gibt es eine neue Property bei bestehenden Instanzen noch nicht.
        $list = json_decode((string)@$this->ReadPropertyString($name), true);
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /** @return list<array<string, mixed>> */
    private function sceneList(): array
    {
        return $this->listProperty('Scenes');
    }

    private function backend(): SymconDeviceBackend
    {
        return new SymconDeviceBackend(
            fn (string $text): string => $this->Translate($text),
            $this->InstanceID,
            fn (string $key): ?string => $this->readFailure($key),
            fn (int $variable): ?array => $this->readTravel($variable),
            fn (int $variable, ?array $travel) => $this->storeTravel($variable, $travel),
            fn (): array => $this->readPaused(),
            fn (array $variables, int $at) => $this->storePaused($variables, $at)
        );
    }

    /**
     * Mediaplayer, die per Werkzeug pausiert wurden: Wiedergabevariable => Zeitpunkt in ms. „play“
     * ohne Raum setzt sie fort, solange der Merker jünger als eine Stunde ist.
     *
     * @return array<int, int>
     */
    private function readPaused(): array
    {
        $paused = json_decode((string)$this->GetBuffer('Paused'), true);
        $result = [];
        foreach (is_array($paused) ? $paused : [] as $variable => $at) {
            if (is_int($at)) {
                $result[(int)$variable] = $at;
            }
        }
        return $result;
    }

    /**
     * Merkt pausierte Mediaplayer; ältere als eine Stunde fallen heraus, höchstens 50 bleiben. Unter einer
     * Sperre wie die übrigen Buffer, sonst verlieren zwei gleichzeitige Pausen einen Merker (Code-Review 12.10.2026).
     */
    private function storePaused(array $variables, int $at): void
    {
        $lock = 'HAGT_Paused_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return;
        }
        try {
            $paused = array_filter($this->readPaused(), static fn (int $time): bool => $time >= $at - DeviceIndex::PAUSE_MEMORY_MS);
            foreach ($variables as $variable) {
                unset($paused[(int)$variable]);
                $paused[(int)$variable] = $at;
            }
            $this->SetBuffer('Paused', (string)json_encode(array_slice($paused, -self::PAUSED_MAX_ENTRIES, null, true)));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /**
     * Gemerkte Fahrt eines Rollladens. Der Buffer überlebt die einzelne Anfrage: Ein späteres
     * get_state soll das Ziel nennen, solange der Rollladen fährt.
     *
     * @return null|array{target: int|float, since: int}
     */
    private function readTravel(int $variable): ?array
    {
        $travels = json_decode((string)$this->GetBuffer('Travels'), true);
        $travel = is_array($travels) ? ($travels[(string)$variable] ?? null) : null;
        return is_array($travel) && isset($travel['target'], $travel['since']) ? ['target' => $travel['target'], 'since' => (int)$travel['since']] : null;
    }

    /** Schreibt oder löscht einen Fahrtmerker; alte Merker fallen dabei heraus, höchstens 50 bleiben. */
    private function storeTravel(int $variable, ?array $travel): void
    {
        $lock = 'HAGT_Travel_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return;
        }
        try {
            $travels = json_decode((string)$this->GetBuffer('Travels'), true);
            $limit = (int)round(microtime(true) * 1000) - self::TRAVEL_KEEP_MS;
            $travels = array_filter(is_array($travels) ? $travels : [], static fn (mixed $t): bool => is_array($t) && (int)($t['since'] ?? 0) > $limit);
            unset($travels[(string)$variable]);
            if ($travel !== null) {
                $travels[(string)$variable] = $travel;
            }
            $travels = array_slice($travels, -self::TRAVEL_MAX_ENTRIES, null, true);
            $this->SetBuffer('Travels', (string)json_encode($travels));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Merkt den Fehlschlag einer Aktion, bis das wartende Werkzeug ihn abholt. */
    private function storeFailure(string $key, string $error): void
    {
        $lock = 'HAGT_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return;
        }
        try {
            $failures = json_decode((string)$this->GetBuffer('ActionFailures'), true);
            $failures = array_filter(is_array($failures) ? $failures : [], static fn (array $f): bool => $f['time'] > time() - self::FAILURE_KEEP_SECONDS);
            $failures[$key] = ['error' => $error, 'time' => time()];
            $failures = array_slice($failures, -self::FAILURE_MAX_ENTRIES, null, true);
            $this->SetBuffer('ActionFailures', (string)json_encode($failures, JSON_INVALID_UTF8_SUBSTITUTE));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function signInState(): array
    {
        $state = json_decode((string)$this->GetBuffer('SignInFailures'), true);
        return is_array($state) ? $state : [];
    }

    /** Zählt einen abgewiesenen Anmeldeversuch; ins Log kommt höchstens zweimal je Minute etwas (SignInGuard). */
    private function recordSignInFailure(string $sender): void
    {
        $lock = 'HAGT_SignIn_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return;
        }
        try {
            $step = SignInGuard::failure($this->signInState(), time(), $sender);
            $this->SetBuffer('SignInFailures', (string)json_encode($step['state']));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        foreach ($step['events'] as $event) {
            $text = match ($event[0]) {
                'first'       => sprintf($this->Translate('Rejected sign-in at the endpoint (token missing or wrong, from %s).'), $sender),
                'summary'     => sprintf($this->Translate('%d rejected sign-ins at the endpoint in the minute from %s.'), $event[1], date('H:i:s', $event[2])),
                'blocked'     => sprintf($this->Translate('Too many rejected sign-ins from %s, this sender is blocked for %d s.'), (string)$event[1], SignInGuard::BLOCK_SECONDS),
                'blocked_all' => sprintf($this->Translate('Too many rejected sign-ins, the endpoint is blocked for %d s.'), SignInGuard::BLOCK_SECONDS),
            };
            $this->LogMessage($text, KL_WARNING);
        }
    }

    private function readFailure(string $key): ?string
    {
        $failures = json_decode((string)$this->GetBuffer('ActionFailures'), true);
        return is_array($failures) && is_string($failures[$key]['error'] ?? null) ? $failures[$key]['error'] : null;
    }

    /** @return list<string> Klartext je fehlerhaftem Eintrag */
    /** @return list<string> Klartext je Fehler der Listen, die Zeile über ihren Namen benannt */
    /** Ergebnis der Prüfung für die laufende Anfrage; null = jeder Aufruf prüft selbst. */
    private ?array $problems = null;

    /**
     * Führt $work mit einmal geprüften Listen aus. Eine Anfrage fragt die Prüfung rund zehnmal ab
     * (Zugänge, Werkzeugliste, Aufruf); bei 152 Geräten kostete das am nuc über 4 s. Danach wird
     * wieder bei jedem Aufruf geprüft, eine gelöschte Variable sperrt ihr Gerät also sofort.
     */
    private function checkedOnce(callable $work): mixed
    {
        if ($this->problems !== null) {
            return $work();
        }
        $this->rooms = $this->roomIndex();
        try {
            $this->problems = $this->findProblems();
            return $work();
        } finally {
            $this->problems = null;
            $this->rooms = null;
        }
    }

    private function validateDeviceList(): array
    {
        return array_column($this->validateLists(), 'text');
    }

    /**
     * Prüft Zugänge, Räume, Geräte und Szenen. Die Zeile wird über ihren Namen benannt, nicht über
     * ihre Nummer: Die Listen lassen sich in der Konsole nach Spalten sortieren.
     *
     * @return list<array{list: string, index: int, text: string}> index = Zeile in der gespeicherten Liste
     */
    private function validateLists(): array
    {
        return $this->problems ?? $this->findProblems();
    }

    /**
     * Die Prüfung selbst. Beschriftungen entstehen erst für eine fehlerhafte Zeile; jede Übersetzung
     * kostet, und eine fehlerfreie Liste braucht keine.
     *
     * @return list<array{list: string, index: int, text: string}>
     */
    protected function findProblems(): array
    {
        $list = $this->deviceList();
        $rooms = $this->roomIndex();
        $errors = [];
        $add = function (string $listName, int $index, Closure $row, string $problem) use (&$errors): void {
            $errors[] = ['list' => $listName, 'index' => $index, 'text' => $row() . ': ' . $problem];
        };

        $tokens = [];
        foreach ($this->accessList() as $index => $access) {
            $row = fn (): string => $this->rowLabel('Access', $access['Name']);
            if ($access['Name'] === '') {
                $add('Accesses', $index, $row, $this->Translate('name is missing'));
            }
            if ($access['Token'] === '') {
                $add('Accesses', $index, $row, $this->Translate('token is missing'));
            } elseif (strlen($access['Token']) < self::TOKEN_MIN_LENGTH) {
                $add('Accesses', $index, $row, sprintf($this->Translate('token is shorter than %d characters'), self::TOKEN_MIN_LENGTH));
            } elseif (in_array($access['Token'], $tokens, true)) {
                $add('Accesses', $index, $row, $this->Translate('token is used twice'));
            }
            $tokens[] = $access['Token'];
            // Ein unbekannter Standardraum sperrt nichts (B96), ihn nennen Formular und Selbsttest (unknownDefaultRooms).
        }

        $seen = [];
        foreach ($this->listProperty('Rooms') as $index => $room) {
            $row = fn (): string => $this->rowLabel('Room', trim((string)($room['Name'] ?? '')));
            $key = DeviceIndex::normalize((string)($room['Name'] ?? ''));
            if ($key === '') {
                $add('Rooms', $index, $row, $this->Translate('name is missing'));
            } elseif (isset($seen[$key])) {
                $add('Rooms', $index, $row, $this->Translate('name is used twice'));
            }
            $seen[$key] = true;
        }

        foreach ($list as $index => $entry) {
            $row = fn (): string => $this->rowLabel('Device', trim((string)($entry['Name'] ?? '')), trim((string)($entry['Room'] ?? '')));
            if (trim((string)($entry['Name'] ?? '')) === '') {
                $add('Devices', $index, $row, $this->Translate('name is missing'));
            }
            $type = (string)($entry['Type'] ?? '');
            if (!array_key_exists($type, DeviceIndex::TYPES)) {
                $add('Devices', $index, $row, $this->Translate('unknown type'));
                continue;
            }
            // Geprüft werden nur die Fähigkeiten des Typs; was nach einem Typwechsel sonst noch in der Zeile steht, zählt nicht.
            $caption = fn (string $role): string => $this->roleCaptions($type)[$role];
            $roles = DeviceIndex::rolesOf($entry);
            $required = DeviceIndex::TYPE_ROLES[$type]['required'];
            if (array_intersect($required, array_keys($roles)) === []) {
                $add('Devices', $index, $row, $type === 'camera' ? $this->Translate('no image selected') : sprintf($this->Translate('no variable selected for %s'), implode(' / ', array_map($caption, $required))));
            }
            foreach ($roles as $role => $variableId) {
                // Das Standbild einer Kamera (B102) ist ein Medienobjekt vom Typ Bild. Ein Stream trägt die Zugangsdaten
                // der Kamera in seiner Adresse und ist kein Standbild.
                if ($role === 'image') {
                    if (!IPS_MediaExists($variableId)) {
                        $add('Devices', $index, $row, $this->Translate('the image does not exist'));
                    } elseif (IPS_GetMedia($variableId)['MediaType'] !== MEDIATYPE_IMAGE) {
                        $add('Devices', $index, $row, $this->Translate('the selected media object is not an image (a stream does not count)'));
                    }
                    continue;
                }
                if (!IPS_VariableExists($variableId)) {
                    $add('Devices', $index, $row, sprintf($this->Translate('variable for %s does not exist'), $caption($role)));
                }
            }
        }
        // „gemessen von“ (B82): ein Verweis ins Leere oder ein Kreis sperrt die Zeile, sonst stimmt der Rest nicht
        foreach (DeviceIndex::meterProblems($list) as $index => $problem) {
            $entry = $list[$index];
            $row = fn (): string => $this->rowLabel('Device', trim((string)($entry['Name'] ?? '')), trim((string)($entry['Room'] ?? '')));
            $add('Devices', $index, $row, $this->Translate($problem === 'cycle' ? 'the meters in "Measured by" measure each other in a circle' : '"Measured by" names no meter of the list'));
        }
        // Quellen der Bilanz (B82): ein Fehler sperrt die ganze Bilanz, sonst wäre der Hausverbrauch falsch
        $sources = $this->sources();
        $sourceProblems = DeviceIndex::sourceProblems($sources);
        foreach ($sources as $index => $source) {
            $row = fn (): string => $this->rowLabel('Source', trim((string)($source['Name'] ?? '')));
            if (isset($sourceProblems[$index])) {
                $add('Sources', $index, $row, $this->Translate(match ($sourceProblems[$index]) {
                    'unknown_type' => 'unknown type',
                    'empty'        => 'no variable selected',
                    'duplicate'    => 'a variable of this row is already used in the balance, it would count twice',
                    default        => 'a solar plant has only its production, no second meter or power',
                }));
                continue;
            }
            [$in, $out] = DeviceIndex::SOURCE_KEYS[(string)$source['Type']];
            foreach ([[$in, 'EnergyIn'], [$out, 'EnergyOut'], [$in, 'PowerIn'], [$out, 'PowerOut']] as [$key, $field]) {
                $variableId = (int)($source[$field] ?? 0);
                if ($key !== null && $variableId > 1 && !IPS_VariableExists($variableId)) {
                    $caption = str_starts_with($field, 'Power') ? $this->powerCaption($key) : $this->balanceCaption($key);
                    $add('Sources', $index, $row, sprintf($this->Translate('variable for %s does not exist'), $caption));
                }
            }
        }
        foreach ($this->sceneList() as $index => $entry) {
            $row = fn (): string => $this->rowLabel('Scene', trim((string)($entry['Name'] ?? '')));
            if (trim((string)($entry['Name'] ?? '')) === '') {
                $add('Scenes', $index, $row, $this->Translate('name is missing'));
            }
            if (!IPS_ScriptExists((int)($entry['ScriptID'] ?? 0))) {
                $add('Scenes', $index, $row, $this->Translate('script does not exist'));
            }
        }
        return $errors;
    }

    /** „Zugang „Küche““, „Gerät „Rollo“ (Küche)“ bzw. „Zugang ohne Namen“, in der Sprache der Anlage. */
    private function rowLabel(string $kind, string $name, string $room = ''): string
    {
        $label = $name === '' ? $this->Translate($kind . ' without a name') : sprintf($this->Translate($kind . ' "%s"'), $name);
        return $room === '' ? $label : $label . ' (' . $room . ')';
    }

    /**
     * Beschriftung der Fähigkeiten je Gerätetyp, in der Sprache der Anlage.
     *
     * @return array<string, string> Fähigkeit => Beschriftung
     */
    private function roleCaptions(string $type): array
    {
        $captions = match (true) {
            $type === 'light'                                  => ['state' => $this->Translate('Switching state'), 'level' => $this->Translate('Brightness'), 'colortemp' => $this->Translate('Colour temperature'), 'color' => $this->Translate('Colour')],
            $type === 'blind'                                  => ['level' => $this->Translate('Position'), 'moving' => $this->Translate('Moving state'), 'stop' => $this->Translate('Stop')],
            $type === 'window'                                 => ['state' => $this->Translate('Contact'), 'level' => $this->Translate('Drive (opening)'), 'moving' => $this->Translate('Moving state'), 'stop' => $this->Translate('Stop')],
            $type === 'door'                                   => ['state' => $this->Translate('Contact')],
            $type === 'thermostat'                             => ['state' => $this->Translate('Current temperature'), 'setpoint' => $this->Translate('Setpoint'), 'mode' => $this->Translate('Mode'), 'fan' => $this->Translate('Fan speed'),
                'valve' => $this->Translate('Valve position'), 'valve2' => $this->Translate('Valve position 2'), 'valve3' => $this->Translate('Valve position 3')],
            $type === 'media'                                  => ['state' => $this->Translate('On/off')],
            $type === 'humidifier'                             => ['state' => $this->Translate('On/off'), 'humidity' => $this->Translate('Current humidity'), 'setpoint' => $this->Translate('Target humidity'), 'mode' => $this->Translate('Mode'), 'fan' => $this->Translate('Fan speed')],
            $type === 'fan'                                    => ['state' => $this->Translate('On/off'), 'mode' => $this->Translate('Mode'), 'fan' => $this->Translate('Fan speed')],
            in_array($type, ['presence', 'water_leak'], true)  => ['state' => $this->Translate('Detector')],
            DeviceIndex::TYPES[$type] === null                 => ['state' => $this->Translate('Measured value')],
            default                                            => ['state' => $this->Translate('Switching state')],
        };
        // Fähigkeiten, die der Typ nicht hat, bleiben im Dialog unsichtbar und behalten ihren allgemeinen Namen.
        return $captions + ['state' => $this->Translate('State or measured value'), 'level' => $this->Translate('Brightness/position'), 'moving' => $this->Translate('Moving state'),
            'stop' => $this->Translate('Stop'), 'power' => $this->Translate('Power'), 'energy' => $this->Translate('Energy meter (archived as counter)'), 'setpoint' => $this->Translate('Setpoint'),
            'colortemp' => $this->Translate('Colour temperature'), 'color' => $this->Translate('Colour'), 'playback' => $this->Translate('Playback'),
            'volume' => $this->Translate('Volume'), 'mute' => $this->Translate('Mute'), 'title' => $this->Translate('Title'), 'artist' => $this->Translate('Artist'), 'humidity' => $this->Translate('Humidity'), 'mode' => $this->Translate('Mode'), 'fan' => $this->Translate('Fan speed'),
            'heat' => $this->Translate('Heat meter (archived as counter)'), 'heatpower' => $this->Translate('Heat output'),
            'valve' => $this->Translate('Valve position'), 'valve2' => $this->Translate('Valve position 2'), 'valve3' => $this->Translate('Valve position 3'),
            'image' => $this->Translate('Image (media object with a still image)'), 'inside' => $this->Translate('Inside temperature'), 'switch' => $this->Translate('On/off'),
            'operation' => $this->Translate('Operating state'), 'remaining' => $this->Translate('Remaining time'), 'slats' => $this->Translate('Slats')];
    }

    /**
     * Texte für die Spalten der Geräteliste: je Fähigkeit der Name der gewählten Variable, sonst „-“.
     * Fähigkeiten, die der Typ nicht hat, zählen nicht, auch wenn die Zeile noch eine Variable trägt.
     *
     * @return array<string, string> Spaltenname (StateLabel, LevelLabel) => Text
     */
    private function deviceLabels(array $row): array
    {
        $roles = DeviceIndex::rolesOf($row);
        $labels = [];
        foreach (DeviceIndex::ROLES as $role => $key) {
            $variableId = $roles[$role] ?? 0;
            $label = '-';
            // Das Standbild einer Kamera ist ein Medienobjekt (ImageMediaID), alles andere eine Variable
            if ($variableId > 0 && ($role === 'image' ? IPS_MediaExists($variableId) : IPS_VariableExists($variableId))) {
                $label = self::objectLabel($variableId);
            } elseif ($variableId > 0) {
                $label = '#' . $variableId . ' ?';
            }
            $labels[(string)preg_replace('/(Variable|Media)ID$/', 'Label', $key)] = $label;
        }
        // Sichtbar sind in der Liste nur Zustand und Stufe; bei einer Kamera steht dort ihr Bild.
        if ((string)($row['Type'] ?? '') === 'camera') {
            $labels['StateLabel'] = $labels['ImageLabel'];
        }
        return $labels;
    }

    /**
     * Felder des Bearbeitungsdialogs, die vom Gerätetyp abhängen.
     *
     * @return array<string, array{visible: bool, caption: string}> Feldname => Sichtbarkeit und Beschriftung
     */
    private function deviceDialogFields(string $type): array
    {
        $captions = $this->roleCaptions($type);
        $fields = [];
        foreach (DeviceIndex::ROLES as $role => $key) {
            $fields[$key] = ['visible' => in_array($role, DeviceIndex::TYPE_ROLES[$type]['roles'], true), 'caption' => $captions[$role]];
        }
        // „Umgekehrt“ dreht bei Schaltern und Meldern den Wahrheitswert, beim Rollladen die Skala; ein Messwert hat nichts zu drehen.
        $invert = match (true) {
            $type === 'blind'                                 => $this->Translate('Reverse direction (if open and closed are swapped)'),
            in_array($type, ['window', 'door'], true)         => $this->Translate('Inverted (the variable reports "on" or a number above 0 when it is closed)'),
            in_array($type, ['presence', 'water_leak'], true) => $this->Translate('Inverted (the variable reports "on" or a number above 0 when nothing is detected)'),
            DeviceIndex::TYPES[$type] === null                => null,
            default                                           => $this->Translate('Inverted (the variable reports "on" when the device is off)'),
        };
        $fields['Invert'] = ['visible' => $invert !== null, 'caption' => $invert ?? $this->Translate('Inverted')];
        $fields['ValveRow'] = ['visible' => in_array('valve', DeviceIndex::TYPE_ROLES[$type]['roles'], true), 'caption' => ''];
        // „gemessen von“ (B82) bei allem, was Energie oder Leistung misst, auch beim Zähler unter einem Zähler
        $fields['MeteredBy'] = ['visible' => array_intersect(['energy', 'power'], DeviceIndex::TYPE_ROLES[$type]['roles']) !== [], 'caption' => $this->Translate('Measured by (meter above it)')];
        // Ein Kippfenster heißt ganz offen „gekippt“.
        $fields['Tilt'] = ['visible' => $type === 'window', 'caption' => $this->Translate('Tilt window (fully open means tilted)')];
        // Umweltertrag (Vaillant über ebusd): nur bei Typen mit Wärme
        $fields['HeatIsYield'] = ['visible' => in_array('heat', DeviceIndex::TYPE_ROLES[$type]['roles'], true), 'caption' => $this->Translate('Heat is the environmental yield (electricity is added)')];
        // Die Richtung der Lamellen ist unabhängig von der Position (B122)
        $fields['SlatsInvert'] = ['visible' => in_array('slats', DeviceIndex::TYPE_ROLES[$type]['roles'], true), 'caption' => $this->Translate('Reverse slats (if 0 % and 100 % are swapped)')];
        // „Nur abfragen“ ergibt nur bei Typen Sinn, die sich sonst schalten ließen.
        $fields['ReadOnly'] = ['visible' => in_array($type, DeviceIndex::CONTROLLABLE, true) || $type === 'window', 'caption' => $this->Translate('Query only (the assistant must not switch this device)')];
        return $fields;
    }

    private function hookPath(): string
    {
        return 'homeagent/' . $this->InstanceID;
    }

    private function version(): string
    {
        $library = json_decode((string)file_get_contents(__DIR__ . '/../library.json'), true);
        return ($library['version'] ?? '?') . '.' . ($library['build'] ?? '?');
    }
}
