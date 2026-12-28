<?php

declare(strict_types=1);

require_once __DIR__ . '/DeviceBackend.php';
require_once __DIR__ . '/RoomIndex.php';
require_once __DIR__ . '/CameraImage.php';
require_once __DIR__ . '/WeatherForecast.php';

/**
 * Freigabeliste des Home Agent: findet Geräte nach Raum, Typ und Name, beschreibt ihren
 * Zustand in kurzen Textzeilen und schaltet sie. Ohne Symcon-Abhängigkeit; Werte, Aktionen
 * und Übersetzungen kommen über das DeviceBackend, damit Tests mit echten Mitschnitten
 * arbeiten können.
 */
final class DeviceIndex
{
    /** Gerätetypen der Freigabeliste mit den Wörtern für aktiv/inaktiv (null = Messwert). */
    public const TYPES = [
        'light'       => ['on', 'off'],
        'switch'      => ['on', 'off'],
        'socket'      => ['on', 'off'],
        'appliance'   => ['on', 'off'],
        'blind'       => null,
        'thermostat'  => null,
        'media'       => ['on', 'off'],
        'humidifier'  => ['on', 'off'],
        'fan'         => ['on', 'off'],
        'window'      => ['open', 'closed'],
        'door'        => ['open', 'closed'],
        'presence'    => ['detected', 'not detected'],
        'water_leak'  => ['leak detected', 'no leak'],
        'temperature' => null,
        'humidity'    => null,
        'air_quality' => null,
        'measurement' => null,
        'meter'       => null,
        'camera'      => null,
    ];

    /** Nur diese Typen lassen sich schalten oder stellen; alle anderen sind Melder und Messwerte. */
    public const CONTROLLABLE = ['light', 'switch', 'socket', 'appliance', 'blind', 'thermostat', 'media', 'humidifier', 'fan'];

    /**
     * Fähigkeiten eines Geräts und der Schlüssel, unter dem ihre Variable in der Zeile steht.
     * „state“ ist der Zustand (an/aus, offen/zu, erkannt) oder bei Messwerten der Wert selbst,
     * „level“ die Helligkeit oder Position, „power“ die aktuelle Leistung, „energy“ der Zähler,
     * der im Archiv als Zähler aggregiert wird, „stop“ eine eigene Stoppvariable (ohne sie sucht
     * das Backend einen Weg über das Modul des Geräts), „setpoint“ der Sollwert eines Thermostats
     * (beim Thermostat ist „state“ die Ist-Temperatur), „heat“ ein Wärmezähler und „heatpower“ die Wärmeleistung einer
     * Wärmepumpe (B83; beide zählen nie in einer Stromsumme), „valve“ bis „valve3“ die Ventilstellungen der Heizkörper
     * eines Thermostats (B101, es zählt die offenste), „image“ das Standbild einer Kamera (B102). Das ist die einzige
     * Fähigkeit, die keine Variable ist, sondern ein Medienobjekt vom Typ Bild; gelesen wird sie nur über
     * DeviceBackend::image(). Eine neue Fähigkeit kostet einen Eintrag hier,
     * einen in TYPE_ROLES und ein Feld im Bearbeitungsdialog des Moduls.
     */
    public const ROLES = [
        'state'  => 'StateVariableID',
        'level'  => 'LevelVariableID',
        'moving' => 'MovingVariableID',
        'stop'   => 'StopVariableID',
        'power'  => 'PowerVariableID',
        'energy'   => 'EnergyVariableID',
        'setpoint' => 'SetpointVariableID',
        'colortemp' => 'ColorTempVariableID',
        'color'     => 'ColorVariableID',
        'playback'  => 'PlaybackVariableID',
        'volume'    => 'VolumeVariableID',
        'mute'      => 'MuteVariableID',
        'title'     => 'TitleVariableID',
        'artist'    => 'ArtistVariableID',
        'humidity'  => 'HumidityVariableID',
        'mode'      => 'ModeVariableID',
        'fan'       => 'FanVariableID',
        'heat'      => 'HeatVariableID',
        'heatpower' => 'HeatPowerVariableID',
        'valve'     => 'ValveVariableID',
        'valve2'    => 'Valve2VariableID',
        'valve3'    => 'Valve3VariableID',
        'image'     => 'ImageMediaID',
        // Innentemperatur eines Kühlgeräts (Raumklima Stufe 3): gehört zum Gerät, nicht zum Klima des Raums
        'inside'    => 'InsideVariableID',
        // Ein/Aus eines Klimageräts, dessen Modul an/aus von der Betriebsart trennt (B116)
        'switch'    => 'SwitchVariableID',
        // Betriebsstatus und Restlaufzeit eines Hausgeräts (B117, Home Connect: Waschmaschine, Trockner, Spülmaschine)
        'operation' => 'OperationVariableID',
        'remaining' => 'RemainingVariableID',
        // Lamellen einer Jalousie neben ihrer Position (B122)
        'slats'     => 'SlatsVariableID',
    ];

    /**
     * Werte eines Betriebsstatus, bei denen ein Programm läuft bzw. keins (B117). Verglichen wird das letzte Glied des
     * Werts ohne Satzzeichen, klein: Home Connect meldet `BSH.Common.EnumType.OperationState.Run` usw. (Mitschnitt nuc
     * 25.11.2026, alle neun Einträge). Auch Pause, verzögerter Start, „Aktion erforderlich“ und Abbrechen zählen als
     * laufend: Dann steckt Wasser oder Wäsche im Gerät, und „aus“ wäre ein Stromausfall mitten im Programm.
     */
    private const OPERATION_RUNNING = ['run', 'running', 'pause', 'paused', 'delayedstart', 'actionrequired', 'aborting'];

    private const OPERATION_IDLE = ['ready', 'finished', 'inactive', 'off', 'idle', 'error'];

    /**
     * Farben, die „set_state“ mit „color“ annimmt, als RGB (0xRRGGBB). Eine feste Liste wie bei Home
     * Assistant: Namen trifft ein Sprachmodell zuverlässiger als Zahlen (Entscheidung Burkhard, 10.10.2026).
     */
    public const COLORS = [
        'red'       => 0xFF0000,
        'orange'    => 0xFF8000,
        'yellow'    => 0xFFFF00,
        'green'     => 0x00FF00,
        'turquoise' => 0x00FFFF,
        'blue'      => 0x0000FF,
        'purple'    => 0x8000FF,
        'pink'      => 0xFF00FF,
        'white'     => 0xFFFFFF,
    ];

    /**
     * Werte einer Wiedergabevariable je Profil (an der Anlage gelesen, nuc 10.10.2026). Die Profile
     * ~Playback… nennt die Doku für die Darstellung Media Player; der eingebaute Media Player von Symcon
     * nutzt ~PlayerStatus und zählt anders. Ein anderes Profil gilt als unbekannt.
     */
    private const PLAYBACK_CODES = [
        '~Playback'                   => ['stop' => 1, 'play' => 2, 'pause' => 3],
        '~PlaybackNoStop'             => ['play' => 2, 'pause' => 3],
        '~PlaybackPreviousNext'       => ['previous' => 0, 'stop' => 1, 'play' => 2, 'pause' => 3, 'next' => 4],
        '~PlaybackPreviousNextNoStop' => ['previous' => 0, 'play' => 2, 'pause' => 3, 'next' => 4],
        '~PlayerStatus'               => ['previous' => 0, 'play' => 1, 'pause' => 2, 'stop' => 3, 'next' => 4],
    ];

    /**
     * Zustandswörter, die das HomeAssistant-Modul in seinen Statustext schreibt (die Zustände eines
     * media_player bei Home Assistant, am nuc gelesen: playing, paused): Wiedergabephase, aktiv, Wort.
     */
    private const MEDIA_STATES = [
        'playing'   => ['play', true, 'playing'],
        'paused'    => ['pause', false, 'paused'],
        'idle'      => ['stop', false, 'idle'],
        'buffering' => [null, true, 'buffering'],
        'standby'   => [null, false, 'standby'],
        'on'        => [null, true, 'on'],
        'off'       => [null, false, 'off'],
    ];

    /** Deutsche Namen der Farben in normalisierter Form, falls ein Assistent sie unübersetzt schickt. */
    private const COLOR_WORDS = [
        'rot' => 'red', 'gelb' => 'yellow', 'gruen' => 'green', 'tuerkis' => 'turquoise', 'blau' => 'blue',
        'lila' => 'purple', 'violett' => 'purple', 'rosa' => 'pink', 'weiss' => 'white',
    ];

    /**
     * Je Typ die Fähigkeiten, die ein Gerät haben kann („roles“), und die, von denen mindestens
     * eine gesetzt sein muss („required“). Was nicht zum Typ gehört, wird beim Einlesen verworfen.
     */
    public const TYPE_ROLES = [
        'light'       => ['roles' => ['state', 'level', 'power', 'energy', 'colortemp', 'color'], 'required' => ['state', 'level']],
        'switch'      => ['roles' => ['state', 'power', 'energy', 'inside'], 'required' => ['state']],
        'socket'      => ['roles' => ['state', 'power', 'energy', 'inside'], 'required' => ['state']],
        // Wärmepumpe (B83): Wärmezähler und Wärmeleistung wahlweise, daraus Arbeitszahl und Leistungszahl
        // Hausgerät mit Programm (B117): Betriebsstatus und Restlaufzeit wahlweise
        'appliance'   => ['roles' => ['state', 'power', 'energy', 'heat', 'heatpower', 'inside', 'operation', 'remaining'], 'required' => ['state', 'power']],
        'blind'       => ['roles' => ['level', 'moving', 'stop', 'slats'], 'required' => ['level']],
        // Klimagerät und AV-Receiver nehmen Strom auf (B85): Leistung und Zähler wahlweise. Bis zu drei Ventile (B101,
        // Burkhard 25.10.2026: drei feste Felder), ein Raum hat oft mehrere Heizkörper an einem Thermostat.
        'thermostat'  => ['roles' => ['state', 'setpoint', 'mode', 'fan', 'power', 'energy', 'valve', 'valve2', 'valve3', 'switch'], 'required' => ['setpoint']],
        'media'       => ['roles' => ['state', 'playback', 'volume', 'mute', 'title', 'artist', 'power', 'energy'], 'required' => ['state', 'playback', 'volume']],
        'humidifier'  => ['roles' => ['state', 'humidity', 'setpoint', 'mode', 'fan', 'power', 'energy'], 'required' => ['state', 'setpoint']],
        'fan'         => ['roles' => ['state', 'mode', 'fan', 'power', 'energy'], 'required' => ['state', 'fan']],
        'window'      => ['roles' => ['state', 'level', 'moving', 'stop'], 'required' => ['state', 'level']],
        'door'        => ['roles' => ['state'], 'required' => ['state']],
        'presence'    => ['roles' => ['state'], 'required' => ['state']],
        'water_leak'  => ['roles' => ['state'], 'required' => ['state']],
        'temperature' => ['roles' => ['state'], 'required' => ['state']],
        'humidity'    => ['roles' => ['state'], 'required' => ['state']],
        'air_quality' => ['roles' => ['state'], 'required' => ['state']],
        'measurement' => ['roles' => ['state'], 'required' => ['state']],
        // Zähler (B82): Unterverteilung, Wallbox, Wohnungszähler. Zählt nie in einer Gerätesumme; was er misst, hängt über
        // „gemessen von“ (MeteredBy) an ihm. Nur Verbrauch, eine Erzeugung gehört in die Energiebilanz.
        'meter'       => ['roles' => ['energy', 'power'], 'required' => ['energy']],
        // Kamera (B102): ein Standbild als Medienobjekt. Das Modul frischt es nicht auf (Burkhard 10.11.2026: es könnte
        // das letzte Bewegungsbild gewünscht sein), es nennt die Aufnahmezeit.
        'camera'      => ['roles' => ['image'], 'required' => ['image']],
    ];

    /**
     * Zähler der Energiebilanz und die Property, in der das Modul ihre Variable hält. Den
     * Hausverbrauch rechnet das Werkzeug daraus wie Home Assistant: Bezug + PV-Ertrag + Batterie
     * entladen − Einspeisung − Batterie geladen. Ohne PV und Batterie ist der Bezug der Hausverbrauch.
     */
    public const BALANCE = [
        'import'    => 'GridImportVariableID',
        'export'    => 'GridExportVariableID',
        'solar'     => 'SolarVariableID',
        'charge'    => 'BatteryChargeVariableID',
        'discharge' => 'BatteryDischargeVariableID',
    ];

    /**
     * Leistungen der Energiebilanz für „period=now“, gleiche Schlüssel und Rechnung wie BALANCE. Ein
     * einzelner Netzsensor mit Vorzeichen geht auch (negativ = Einspeisung), ebenso ein
     * Batteriesensor (negativ = laden), wie bei Home Assistant.
     */
    public const BALANCE_POWER = [
        'import'    => 'GridImportPowerVariableID',
        'export'    => 'GridExportPowerVariableID',
        'solar'     => 'SolarPowerVariableID',
        'charge'    => 'BatteryChargePowerVariableID',
        'discharge' => 'BatteryDischargePowerVariableID',
    ];

    /**
     * Einträge, die neben dem Wort für aktiv bzw. inaktiv nichts sagen und deshalb nicht in Klammern stehen. Ein
     * Eintrag des anderen Zustands bleibt stehen: „offen (Geschlossen)“ zeigt den fehlenden Haken „Umgekehrt“.
     */
    private const PLAIN_CAPTIONS = [['open', 'opened', 'offen', 'geöffnet', 'auf', 'on', 'an'], ['closed', 'geschlossen', 'zu', 'off', 'aus']];

    /** Sensoren mit Vorzeichen der Leistungsbilanz und das Feld, in das ihr negativer Wert fällt. */
    private const SIGNED_POWER = ['import' => 'export', 'discharge' => 'charge'];

    /** Zeitraum „jetzt“: die aktuelle Leistung statt des Verbrauchs. */
    public const NOW = 'now';

    /** Reihenfolge in der Antwort, Vorzeichen in der Rechnung und Wort in der Antwort. */
    private const BALANCE_TERMS = [
        'import'    => [1, 'grid import'],
        'solar'     => [1, 'solar'],
        'discharge' => [1, 'battery discharge'],
        'export'    => [-1, 'grid export'],
        'charge'    => [-1, 'battery charge'],
    ];

    /** Typen, deren Zeitraum einen Verlauf statt eines Verbrauchs meint. */
    private const HISTORY_TYPES = ['temperature', 'humidity', 'air_quality', 'measurement', 'thermostat'];

    /** Höchstens so viele Messwerte je Verlauf, sonst wird die Antwort zu lang. */
    private const HISTORY_MAX = 5;

    /**
     * type=power (B84) ist kein Gerätetyp: mit Zeitraum der Verlauf der Leistung, sonst die Leistung jetzt. Ein Verlauf der
     * Leistung nennt je Gerät nur Minimum und Maximum (die Tabelle nur bei einem), deshalb mehr Geräte als beim Messwert.
     */
    public const POWER_TYPE = 'power';
    /**
     * type=price (B118) ist kein Gerätetyp: die kommenden Strompreise aus der Preisvorschau, mit hours das günstigste
     * zusammenhängende Fenster. Den Typ gibt es nur mit eingetragener Preisvorschau.
     */
    public const PRICE_TYPE = 'price';

    /** Wettervorhersage (B21), kein Gerätetyp: type=weather in get_state */
    public const WEATHER_TYPE = 'weather';
    /** Längstes Fenster in Stunden, das hours suchen lässt. */
    private const FORECAST_WINDOW_MAX = 48;
    /** So viele Tage nennt der Hinweis auf Stunden mit negativem Hausverbrauch. */
    private const INCONSISTENT_DAYS = 5;

    /** Längster Zeitraum der Hausleistung bei type=power in Tagen (Speicher, Review 18.10.2026). */
    private const HOUSE_POWER_DAYS = 400;
    private const POWER_HISTORY_MAX = 20;

    /** Aggregationsstufe des Archivs (Doku AC_GetAggregatedValues) => Wort und Datumsformat je Zeile. */
    private const HISTORY_LEVELS = [0 => ['hour', 'Y-m-d H:i'], 1 => ['day', 'Y-m-d'], 3 => ['month', 'Y-m']];

    /** Fürs ganze Haus nennt die Antwort nur so viele Geräte, die größten zuerst; der Rest wird zusammengefasst. */
    private const TOP_DEVICES = 5;

    /** Zeitleiste (B69): so viele Abschnitte stehen einzeln da, sonst nur die Summen mit Anzahl. */
    private const TIMELINE_SECTIONS = 12;

    /** „seit“ eines fahrenden Geräts: So viele Rohwerte vor dem Zeitraum liest das Modul, um den Beginn des Zustands zu finden. */
    private const SINCE_ROWS = 500;

    /** Abschnitte nur, wenn höchstens so viele Geräte eine Zeitleiste haben und der Zeitraum höchstens zwei Tage ist (Tokens). */
    private const TIMELINE_DETAIL = 5;

    /** Höchstens so viele Bänder in einem Diagramm. */
    private const TIMELINE_CHART_MAX = 10;

    /** Vergleich in show_chart (B69): der Zeitraum davor oder derselbe ein Jahr früher. */
    public const COMPARES = ['previous', 'year_before'];

    /** Teile der Energiebilanz für show_chart (part, B74) und ihr Zähler in der Bilanz. */
    public const PARTS = ['grid' => 'import', 'feed_in' => 'export', 'pv' => 'solar', 'battery_charge' => 'charge', 'battery_discharge' => 'discharge'];

    /** Zeiträume für den Verbrauch („period“ von get_state), in der Reihenfolge des Schemas. */
    public const PERIODS = ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year'];

    /** Verben des Werkzeugs „set_state“, in der Reihenfolge, in der das Schema sie nennt. */
    public const COMMANDS = ['on', 'off', 'open', 'close', 'stop', 'play', 'pause', 'next', 'previous'];

    /** Texte von Sonder-Sollwerten, die command on und off meinen (Homematic „On“ und „Off“). */
    private const SPECIAL_WORDS = ['on' => 'on', 'ein' => 'on', 'an' => 'on', 'off' => 'off', 'aus' => 'off'];

    /** So lange wartet ein schaltendes Werkzeug höchstens auf die Rückmeldung der Geräte. */
    private const CONFIRM_TIMEOUT_MS = 2000;

    /**
     * So lange nach dem Senden wartet ein Wiedergabebefehl mindestens auf einen Fehlschlag, bevor die Variable als Beleg
     * zählt (B110): Das Sonos-Modul setzt sie schon beim Senden (nach 12 bis 24 ms), die Ablehnung des Geräts stand
     * nach 31 bis 47 ms fest (nuc 13.11.2026).
     */
    private const PLAYBACK_SETTLE_MS = 200;

    /** So lange setzt „play“ ohne Raum die per Werkzeug pausierten Mediaplayer fort (wie Home Assistant). */
    public const PAUSE_MEMORY_MS = 3600000;

    /** Längster Zustandstext je Antwortzeile, damit ein von außen gefüllter Text die Antwort nicht aufbläht. */
    private const VALUE_TEXT_LENGTH = 200;

    /**
     * Längster Zustandstext, wenn die Abfrage genau ein Gerät trifft: Wer gezielt nach einem Text fragt (Wettervorhersage
     * als Messwert, t/144611 #79), will ihn ganz hören.
     */
    private const FULL_TEXT_LENGTH = 2000;
    private const CONFIRM_STEP_MS = 50;

    /** So lange gilt das gemerkte Ziel einer Fahrt, wenn es nicht erreicht wird. */
    private const TRAVEL_KEEP_MS = 120000;

    /** Steht ein Rollladen mit Fahrstatus so lange, ist seine Fahrt vorbei (etwa am Wandtaster angehalten). */
    private const TRAVEL_STALE_MS = 3000;

    /** Texte eines Fahrstatus, die „steht“ bedeuten (Groß- und Kleinschreibung egal). */
    private const NOT_MOVING_TEXTS = ['', 'stop', 'stopped', 'idle'];

    /** Diese Raumangaben meinen ausdrücklich das ganze Haus und heben den Standardraum auf. */
    private const ALL_ROOMS = ['all', '*'];

    /** @var list<array{Name: string, Aliases: string, Room: string, Type: string, Invert: bool, ReadOnly: bool, roles: array<string, int>}> */
    private array $entries;

    private DeviceBackend $backend;

    private RoomIndex $rooms;

    /** Raum des Zugangs: gilt, wenn ein Aufruf weder Raum noch Name noch Etage nennt ('' = keiner). */
    private string $defaultRoom;

    /** @var array<string, int> Zähler der Energiebilanz: Schlüssel aus BALANCE => Variablen-ID */
    private array $balance;

    /** @var array<string, int> Leistungen der Energiebilanz: Schlüssel aus BALANCE_POWER => Variablen-ID */
    private array $powerBalance;

    /** @var list<string> Sensoren mit Vorzeichen, deren Vorzeichen umgekehrt gilt (B77): 'import', 'discharge' */
    private array $invertedPower = [];

    /**
     * Quellen der Bilanz (B82): Art => Schlüssel des ersten und des zweiten Zählers bzw. der Leistung
     * (Netz: Bezug und Einspeisung, Batterie: entladen und geladen, PV hat nur den ersten).
     */
    public const SOURCE_KEYS = ['grid' => ['import', 'export'], 'solar' => ['solar', null], 'battery' => ['discharge', 'charge']];

    /** @var array<string, list<array{variable: int, name: string}>> alle Zähler je Schlüssel der Bilanz, das Feld zuerst (Name '') */
    private array $balanceVars = [];

    /** @var array<string, list<array{variable: int, name: string, signed: ?bool, inverted: bool}>> alle Leistungen je Schlüssel; signed null = Feld der Bilanz */
    private array $powerVars = [];

    /** @var array<string, int> die Leistungsfelder der Bilanz ohne die Liste: ob ein Sensor ein Gegenfeld hat */
    private array $powerFields = [];

    /** Art des Problems der letzten Anfrage, null = alles erreicht (problem()). */
    private ?string $problem = null;

    /**
     * Ob die letzte Anfrage eine Kamera mit ihrem Zustand genannt hat (namedCamera()). Gesetzt in line() und cardOf(), nicht
     * in stateOf(): Das läuft auch für Treffer, die active_only danach weglässt (Code-Review 13.11.2026, Befund 4).
     */
    private bool $cameraNamed = false;

    /** Während chart(): hier sammelt history() die Daten fürs Diagramm statt der Tabellenzeilen. */
    private ?array $chart = null;

    /** Während controlDevice(): nur das Gerät mit diesem Kartenschlüssel ist zu finden. */
    private ?string $onlyKey = null;

    /** Hat blindText() zuletzt eine laufende Fahrt gemeldet? Für `moving` der Karte. */
    private bool $blindMoving = false;

    /** Höchstens so viele Karten je Aufruf; die übrigen nennt die Seite nur als Anzahl. */
    private const CARDS_MAX = 30;

    /**
     * Gruppe einer Karte je Typ (Gestaltung nach pitti, 13.10.2026). Die Reihenfolge von CARD_GROUP_LABELS ist die der
     * Überschriften auf der Seite.
     */
    private const CARD_GROUPS = [
        'blind' => 'cover', 'light' => 'light', 'switch' => 'power', 'socket' => 'power', 'appliance' => 'power',
        'thermostat' => 'climate', 'humidifier' => 'climate', 'fan' => 'climate', 'temperature' => 'climate',
        'humidity' => 'climate', 'air_quality' => 'climate', 'measurement' => 'measure', 'window' => 'opening',
        'door' => 'opening', 'presence' => 'sensor', 'water_leak' => 'sensor', 'media' => 'media', 'meter' => 'measure',
        'camera' => 'sensor',
    ];
    private const CARD_GROUP_LABELS = [
        'cover' => 'Blinds', 'light' => 'Lights', 'power' => 'Switches and sockets', 'climate' => 'Climate',
        'measure' => 'Measurements', 'opening' => 'Windows and doors', 'sensor' => 'Sensors', 'media' => 'Media',
    ];

    /** Während chart() mit type=energy: Verbrauch je Gerät statt Verlauf bzw. Hausstapel. */
    private bool $chartByDevice = false;

    /** Während chart() mit cumulative=true: fester Raster (0 Stunde, 1 Tag) statt der Stufe aus dem Zeitraum (B73). */
    private ?int $forceLevel = null;

    /** Während chart() mit costs=true: der Hausverbrauch als Kosten in Euro (B72). */
    private bool $chartCosts = false;

    /** Während chart() mit part: nur dieser Zähler der Bilanz (Schlüssel aus PARTS) statt des Hausstapels (B74). */
    private string $chartPart = '';

    /** Teile der Bilanz je Abschnitt aus dem letzten Hausstapel; compareChart rechnet daraus die Ringe des Vergleichs. */
    private ?array $chartParts = null;

    /** Strompreis (Variable in ct/kWh oder €/kWh, archiviert) und Einspeisevergütung in ct/kWh; 0 = keine (B72). */
    private int $priceVariable = 0;
    private float $feedIn = 0.0;

    /** So viele Geräte bekommen im Stapeldiagramm einen eigenen Stapel, der Rest heißt „übrige Geräte“. */
    private const CHART_DEVICES = 5;

    /**
     * @param list<array<string, mixed>> $entries Zeilen der Formularliste „Devices“
     * @param null|RoomIndex $rooms Raumliste mit Aliasen und Etagen
     * @param string $defaultRoom Standardraum des Zugangs, über den die Anfrage kam
     * @param array<string, int> $balance Zähler der Energiebilanz (Schlüssel aus BALANCE); IDs bis 1 gelten als nicht gesetzt
     * @param array<string, int> $powerBalance Leistungen der Energiebilanz (Schlüssel aus BALANCE_POWER)
     */
    public function __construct(array $entries, DeviceBackend $backend, ?RoomIndex $rooms = null, string $defaultRoom = '', array $balance = [], array $powerBalance = [])
    {
        $this->balance = array_filter(array_map('intval', array_intersect_key($balance, self::BALANCE)), static fn (int $id): bool => $id > 1);
        $this->powerBalance = array_filter(array_map('intval', array_intersect_key($powerBalance, self::BALANCE_POWER)), static fn (int $id): bool => $id > 1);
        $this->powerFields = $this->powerBalance;
        foreach ($this->balance as $key => $id) {
            $this->balanceVars[$key] = [['variable' => $id, 'name' => '']];
        }
        foreach ($this->powerBalance as $key => $id) {
            $this->powerVars[$key] = [['variable' => $id, 'name' => '', 'signed' => null, 'inverted' => false]];
        }
        $rooms ??= new RoomIndex([]);
        $entries = array_merge(array_values($entries), self::climateRows($entries, $rooms, $backend));
        $this->entries = array_map(static fn (array $e): array => [
            'Name'     => trim((string)($e['Name'] ?? '')),
            'Aliases'  => (string)($e['Aliases'] ?? ''),
            'Room'     => trim((string)($e['Room'] ?? '')),
            'Type'     => (string)($e['Type'] ?? 'measurement'),
            'Invert'   => (bool)($e['Invert'] ?? false),
            'ReadOnly' => (bool)($e['ReadOnly'] ?? false),
            'Tilt'     => (bool)($e['Tilt'] ?? false),
            // Wärmezähler und Wärmeleistung zählen nur den Umweltertrag, der Strom kommt dazu (Vaillant über ebusd)
            'HeatIsYield' => (bool)($e['HeatIsYield'] ?? false),
            // Richtung der Lamellen, unabhängig von der Richtung der Position (B122)
            'SlatsInvert' => (bool)($e['SlatsInvert'] ?? false),
            'roles'    => self::rolesOf($e),
            // Zähler, an dem das Gerät hängt (B82): seine Energievariable, 0 = keiner
            'MeteredBy' => self::meteredByOf($e),
        ], $entries);
        // Stelle in der Liste, damit ein Treffer aus find() seinen Knoten im Zählerbaum wiederfindet
        foreach ($this->entries as $index => &$entry) {
            $entry['Index'] = $index;
        }
        unset($entry);
        // Wie sich ein Rollladen oder Fenster anhalten lässt, weiß erst die Anlage.
        foreach ($this->entries as &$entry) {
            $entry['StopVia'] = self::moves($entry) && isset($entry['roles']['level'])
                ? $backend->stopMethod($entry['roles']['level'], $entry['roles']['stop'] ?? 0)
                : '';
        }
        unset($entry);
        // Ebenso die Sonder-Sollwerte „On“ und „Off“ eines Thermostats ohne Modus; ein Klimagerät geht über den Modus aus.
        foreach ($this->entries as &$entry) {
            $entry['SpecialVia'] = $entry['Type'] === 'thermostat' && isset($entry['roles']['setpoint']) && !isset($entry['roles']['mode']) && !isset($entry['roles']['switch'])
                ? self::specialSetpoints($backend, $entry['roles']['setpoint'])
                : [];
        }
        unset($entry);
        $this->backend = $backend;
        $this->rooms = $rooms;
        $this->defaultRoom = trim($defaultRoom);
    }

    /** Typen, die eine Angabe der Raumliste beantwortet, und der Name ihrer gedachten Zeile. */
    private const CLIMATE_KINDS = ['temperature' => 'Temperature', 'humidity' => 'Humidity'];

    /** So viele Namen nennt ein Hinweis (Schlusszeile des Raumklimas, Absage beim Verlauf) höchstens, den Rest als Anzahl. */
    private const NOTE_NAMES_MAX = 20;

    /** Namen in einer Schlusszeile von set_state: Sie hängt an jeder Antwort und ist nur ein Hinweis. */
    private const CLOSING_NAMES_MAX = 5;

    /**
     * Nach roomClimate(): die Treffer, die nicht das Klima ihres Raums waren (Name und Raum), und nach welchem Typ gefragt war.
     *
     * @var list<array{0: string, 1: string}>
     */
    private array $besideClimate = [];
    private string $climateKind = '';

    /**
     * Raumklima: Nennt die Raumliste für einen Raum die Variable seiner Temperatur oder Luftfeuchte und steht sie in keiner
     * Gerätezeile dieses Raums, antwortet der Raum selbst. Dafür entsteht eine gedachte Zeile, nur zum Abfragen, mit
     * der alles Weitere (Zustand, Verlauf, Diagramm, Karte) wie mit einer eingetragenen arbeitet.
     *
     * @param list<array<string, mixed>> $rows Zeilen der Property Devices
     * @return list<array<string, mixed>>
     */
    private static function climateRows(array $rows, RoomIndex $rooms, DeviceBackend $backend): array
    {
        $added = [];
        foreach ($rooms->climates() as $room) {
            foreach (self::CLIMATE_KINDS as $kind => $name) {
                $variable = $room[$kind];
                if ($variable > 0 && !array_any($rows, static fn (array $row): bool => self::climateKindOf($row) === $kind
                    && self::normalize((string)($row['Room'] ?? '')) === self::normalize($room['name']) && (self::rolesOf($row)['state'] ?? 0) === $variable)) {
                    $added[] = ['Room' => $room['name'], 'Name' => $backend->translate($name), 'Aliases' => '', 'Type' => $kind, 'StateVariableID' => $variable, 'ReadOnly' => true];
                }
            }
        }
        return $added;
    }

    /** Zählt die Zeile bei type=temperature bzw. type=humidity mit? Bei der Temperatur auch die Ist-Temperatur eines Thermostats. */
    private static function climateKindOf(array $row): ?string
    {
        return match ((string)($row['Type'] ?? '')) {
            'temperature', 'thermostat' => 'temperature',
            'humidity'                  => 'humidity',
            default                     => null,
        };
    }

    /**
     * Raumklima beim Lesen: Hat der Raum eines Treffers eine Angabe in der Raumliste, zählt bei type=temperature bzw.
     * type=humidity ohne Namen nur diese Variable. Die übrigen Treffer des Raums fallen weg und werden gezählt
     * (climateNote). Räume ohne Angabe und jede Suche mit Namen bleiben, wie sie sind.
     *
     * @param list<array<string, mixed>> $matches
     * @return list<array<string, mixed>>
     */
    private function roomClimate(array $matches, string $type, string $name): array
    {
        $this->besideClimate = [];
        $this->climateKind = $type;
        if ($name !== '' || !isset(self::CLIMATE_KINDS[$type])) {
            return $matches;
        }
        $kept = [];
        foreach ($matches as $entry) {
            $variable = $this->rooms->climateOf($entry['Room'])[$type];
            if ($variable > 0 && ($entry['roles']['state'] ?? 0) !== $variable) {
                $this->besideClimate[] = [(string)$entry['Name'], (string)$entry['Room']];
                continue;
            }
            $kept[] = $entry;
        }
        return $kept;
    }

    /**
     * Suche zum Lesen (get_state, Karten, Heatmap, Punktwolke): find() und danach das Klima des Raums. Jede lesende
     * Suche geht hierüber, sonst fehlt ihr die Regel (Code-Review 13.11.2026, Befund 8). Schalten, Kandidaten und die
     * Fehlersuche bleiben bei find(), weil roomClimate() die Zählung für climateNote() zurücksetzt.
     *
     * @return list<array<string, mixed>>
     */
    private function findForReading(string $room, string $type, string $name, string $floor): array
    {
        $matches = $this->roomClimate($this->find($room, $type, $name, $floor), $type, $name);
        // Eine eingetragene Zeile geht vor; erst wenn keine passt, antwortet ein genanntes Gerät mit seiner Innentemperatur.
        return $matches === [] ? $this->insideRows($room, $type, $name, $floor) : $matches;
    }

    /** Typen, unter denen ein mit Namen genanntes Gerät mit seiner Innentemperatur als Messwert antwortet. */
    private const INSIDE_TYPES = ['temperature', 'measurement'];

    /**
     * Innentemperatur als Messwert: Wird ein Gerät mit Fühler (inside) beim Namen und mit type=temperature oder
     * type=measurement gefragt, antwortet es mit einer gedachten Messwertzeile, nur zum Lesen. Damit gibt es Verlauf,
     * Diagramm, Heatmap und Punktwolke der Innentemperatur über die Wege der Messwerte (Burkhard 13.11.2026: „Wie kalt
     * war die Kühltruhe gestern?“). Ohne Namen nie: type=temperature meint das Klima des Raums.
     *
     * @return list<array<string, mixed>>
     */
    private function insideRows(string $room, string $type, string $name, string $floor): array
    {
        if (trim($name) === '' || !in_array($type, self::INSIDE_TYPES, true)) {
            return [];
        }
        return array_map(static fn (array $entry): array => array_merge($entry, [
            'Type'      => 'measurement',
            'Invert'    => false,
            'ReadOnly'  => true,
            'roles'     => ['state' => $entry['roles']['inside']],
            'MeteredBy' => 0,
        ]), $this->find($room, '', $name, $floor, static fn (array $entry): bool => isset($entry['roles']['inside'])));
    }

    /**
     * Schlusszeile bei einem Zeitraum für Geräte mit Innentemperatur: Die Antwort nennt Verbrauch oder Zeitleiste, den Weg
     * zum Verlauf des Fühlers muss sie selbst nennen (Home Assistant gibt die Anleitung des Servers nicht ans Modell).
     *
     * @param array{text: string, isError: bool} $result
     * @param list<array<string, mixed>> $matches
     * @return array{text: string, isError: bool}
     */
    private function withInsideNote(array $result, array $matches): array
    {
        if (!$result['isError'] && array_any($matches, static fn (array $entry): bool => isset($entry['roles']['inside']))) {
            $result['text'] .= "\n" . $this->t('For the inside temperature over time ask with name and type=temperature.');
        }
        return $result;
    }

    /**
     * Schlusszeile zu roomClimate(): wie viele Werte dort nicht das Klima des Raums sind und wie sie heißen. Ohne Namen riet
     * das Modell name=Temperatur und bekam wieder nur den Raumwert (Code-Review 13.11.2026).
     */
    private function climateNote(): string
    {
        if ($this->besideClimate === []) {
            return '';
        }
        return sprintf($this->climateKind === 'humidity'
            ? $this->t('%d further humidity value(s) there are not the room humidity; ask for them with name: %s.')
            : $this->t('%d further temperature value(s) there are not the room temperature; ask for them with name: %s.'), count($this->besideClimate), $this->nameList($this->besideClimate));
    }

    /**
     * Namen für einen Hinweis, mit dem ein Modell gezielt weiterfragt: aus mehreren Räumen jeder mit seinem Raum, nach
     * $max Namen nur noch die Anzahl.
     *
     * @param list<array{0: string, 1: string}> $named Name und Raum
     */
    private function nameList(array $named, int $max = self::NOTE_NAMES_MAX): string
    {
        $oneRoom = count(array_unique(array_map(static fn (array $n): string => self::normalize($n[1]), $named))) === 1;
        $names = array_values(array_unique(array_map(static fn (array $n): string => $oneRoom ? $n[0] : $n[0] . ' (' . $n[1] . ')', $named)));
        $list = implode(', ', array_slice($names, 0, $max));
        if (count($names) > $max) {
            $list = sprintf($this->t('%s and %d more'), $list, count($names) - $max);
        }
        return $list;
    }

    /**
     * @param array{text: string, isError: bool} $result
     * @return array{text: string, isError: bool}
     */
    private function withClimateNote(array $result): array
    {
        $note = $this->climateNote();
        if ($note !== '' && !$result['isError']) {
            $result['text'] .= "\n" . $note;
        }
        return $result;
    }

    /**
     * Die Geräte, wie die Werkzeuge sie sehen: mit Fähigkeiten („roles“) und Stoppweg („StopVia“).
     * Daraus baut das Modul das Schema.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Fähigkeiten einer Zeile der Freigabeliste: Fähigkeit => Variablen-ID. Es zählt nur, was zum
     * Typ der Zeile gehört; IDs bis 1 bedeuten „nicht gesetzt“ (1 ist die leere Objektauswahl).
     *
     * @param array<string, mixed> $row
     * @return array<string, int>
     */
    public static function rolesOf(array $row): array
    {
        $roles = [];
        foreach (self::TYPE_ROLES[(string)($row['Type'] ?? 'measurement')]['roles'] ?? [] as $role) {
            $id = (int)($row[self::ROLES[$role]] ?? 0);
            if ($id > 1) {
                $roles[$role] = $id;
            }
        }
        return $roles;
    }

    /**
     * Werkzeug „get_state“: Zustand der passenden Geräte, erste Zeile mit der Anzahl.
     *
     * @return array{text: string, isError: bool}
     */
    public function getState(array $arguments): array
    {
        $room = trim((string)($arguments['room'] ?? ''));
        $floor = trim((string)($arguments['floor'] ?? ''));
        $type = trim((string)($arguments['type'] ?? ''));
        $name = trim((string)($arguments['name'] ?? ''));
        $activeOnly = (bool)($arguments['active_only'] ?? false);
        $period = trim((string)($arguments['period'] ?? ''));
        $fromText = trim((string)($arguments['from'] ?? ''));
        $toText = trim((string)($arguments['to'] ?? ''));

        // Preisvorschau (B118): type=price fragt kein Gerät ab, hours gehört nur dazu
        if ($type === self::PRICE_TYPE && $this->forecastVariable > 0) {
            return $this->priceForecast($arguments);
        }
        if (($arguments['hours'] ?? null) !== null) {
            return $this->fail($this->t('Parameter "hours" only works with type=price.'));
        }
        if ($type === self::WEATHER_TYPE && $this->weatherInstance > 0) {
            return $this->weather($arguments);
        }

        // Freier Zeitraum: erster und letzter Tag, beide eingeschlossen; ohne „to“ nur der eine Tag. Mit Uhrzeit
        // (Burkhard 12.10.2026: „nicht stundengenau“) ganze Stunden: „from“ abgerundet, „to“ aufgerundet und das Ende,
        // ohne „to“ bis jetzt, höchstens 48 Stunden. $range = [Stufe, Beginn, Ende], $rangeLabel für die Kopfzeile.
        $range = null;
        $rangeLabel = '';
        $rangeLevel = 1;
        if ($fromText !== '' || $toText !== '') {
            if ($period !== '') {
                return $this->fail($this->t('Give either period or from and to, not both.'));
            }
            if ($fromText === '') {
                return $this->fail($this->t('Parameter "to" needs "from".'));
            }
            $first = self::parseMoment($fromText, false);
            $last = $toText === '' ? null : self::parseMoment($toText, true);
            if ($first === null || ($toText !== '' && $last === null)) {
                return $this->fail(sprintf($this->t('Parameter "%s" must be a date like 2026-01-31.'), $first === null ? 'from' : 'to'));
            }
            $now = $this->backend->timestamp();
            if (!$first['hourly'] && !($last['hourly'] ?? false)) {
                $lastDay = $last['time'] ?? $first['time'];
                if ($lastDay < $first['time']) {
                    return $this->fail($this->t('Parameter "to" must not be before "from".'));
                }
                $range = self::rangeBounds($first['time'], $lastDay, $now);
                $rangeLabel = ', from=' . date('Y-m-d', $first['time']) . ', to=' . date('Y-m-d', $lastDay);
                $rangeLevel = $this->chartLevel('', $range[1], $range[2]);
            } else {
                $start = $first['time'];
                // Ein Tag ohne Uhrzeit als Ende zählt ganz mit
                $end = $last === null ? null : ($last['hourly'] ? $last['time'] : (int)strtotime('+1 day', $last['time']));
                if ($end !== null && $end <= $start) {
                    return $this->fail($this->t('Parameter "to" must not be before "from".'));
                }
                if (($end ?? $now) - $start > 48 * 3600) {
                    return $this->fail($this->t('With a time of day the period may be at most 48 hours. Leave out the times for whole days.'));
                }
                $range = [0, $start, $end === null || $end > $now ? 0 : $end - 1];
                $rangeLabel = ', from=' . date('Y-m-d H:i', $start) . ($end === null ? '' : ', to=' . date('Y-m-d H:i', $end));
                $rangeLevel = 0;
            }
        }

        $powerMode = $type === self::POWER_TYPE;
        if ($type !== '' && !$powerMode && !array_key_exists($type, self::TYPES)) {
            return $this->fail(sprintf($this->t('Unknown type "%s". Allowed: %s.'), $type, implode(', ', array_keys(self::TYPES))));
        }
        if ($period !== '' && $period !== self::NOW && !in_array($period, self::PERIODS, true)) {
            return $this->fail(sprintf($this->t('Unknown period "%s". Allowed: %s.'), $period, implode(', ', self::PERIODS)));
        }
        if ($floor !== '' && !$this->rooms->knowsFloor($floor)) {
            return $this->fail($this->unknownFloor($floor));
        }

        $room = $this->effectiveRoom($room, $name, $floor);
        $filter = $this->describeFilter($room, $type, $name, $floor);
        // type=power ist kein Gerätetyp und hat kein Raumklima
        $matches = $this->findForReading($room, $powerMode ? '' : $type, $name, $floor);
        if ($powerMode) {
            return $this->powerState($matches, $room === '' && $floor === '' && $name === '', $filter, $range, $rangeLabel, $rangeLevel, $period);
        }
        // Ein Haus mit Energiebilanz braucht für den Hausverbrauch über einen Zeitraum keine freigegebenen Geräte (gefunden
        // am Mitschnitt nur mit Bilanzzählern, 13.10.2026)
        // Ebenso die Hausleistung jetzt mit einer Leistungsbilanz (B77, Test mit einer Bilanz ohne Geräte).
        $houseOnly = $room === '' && $floor === '' && $type === '' && $name === ''
            && (($this->balance !== [] && ($range !== null || ($period !== '' && $period !== self::NOW)))
                || ($this->powerBalance !== [] && $range === null && $period === self::NOW));
        if ($matches === [] && !$houseOnly) {
            $this->noMatch($room, $name);
            $text = sprintf($this->t('No released device matches %s.'), $filter) . ' ' . $this->knownRoomsAndTypes();
            // Mit gültigem Filter ist „kein Treffer“ eine Auskunft („Gibt es eine Kamera?“, Claude-App 10.11.2026: richtige
            // Antwort, aber „Fehlgeschlagen“ in der App). Ein unbekannter Raum bleibt ein Fehler, dort hilft dem Modell ein
            // zweiter Versuch mit der Raumliste; ein Diagramm ohne Gerät gibt es nicht.
            if ($this->problem === 'unknown_room' || $this->chart !== null) {
                return $this->fail($text);
            }
            $this->nothingMatched = true;
            return ['text' => $text, 'isError' => false];
        }
        // Die Bilanz gilt nur fürs ganze Haus; nach Raum, Etage, Typ oder Name zählen die Geräte.
        $wholeHouse = $room === '' && $floor === '' && $type === '' && $name === '';
        // Ein Zeitraum für Messwerte meint ihren Verlauf (Claude-App, 10.10.2026: „Diagramm der
        // Temperaturen im Gästezimmer der letzten 30 Tage“). Wo Zähler sind und fürs ganze Haus bleibt es beim Verbrauch.
        if (($range !== null || ($period !== '' && $period !== self::NOW)) && !$wholeHouse
            && (($this->chart !== null && !$this->chartByDevice
                    && (array_any($matches, static fn (array $e): bool => self::isMeasured($e)) || !array_any($matches, static fn (array $e): bool => isset($e['roles']['energy']))))
                || in_array($type, self::HISTORY_TYPES, true)
                // Ein Thermostat hat auch ohne Ist-Temperatur einen Verlauf: Sollwert und Ventile (Pflicht ist nur der Sollwert)
                || (!array_any($matches, static fn (array $e): bool => isset($e['roles']['energy']) || self::hasHeat($e))
                    && array_any($matches, fn (array $e): bool => self::isMeasured($e) || $this->isTimed($e) || ($type !== 'temperature' && $e['Type'] === 'thermostat' && isset($e['roles']['setpoint'])))))) {
            // roomClimate() hat vor dem Verlauf gezählt; history() sucht nicht selbst und lässt die Zählung stehen
            if ($range !== null) {
                [, $from, $to] = $range;
                $result = $this->history($matches, $rangeLevel, $from, $to, $filter . $rangeLabel, $room !== '', $type !== 'temperature');
            } else {
                [, $from, $to] = self::periodBounds($period, $this->backend->timestamp());
                $result = $this->history($matches, $this->chartLevel($period, $from, $to), $from, $to, $filter . ', period=' . $period, $room !== '', $type !== 'temperature');
            }
            return $this->withInsideNote($this->withClimateNote($result), $matches);
        }
        if ($range !== null) {
            return $this->withInsideNote($this->consumption($matches, $range, $filter . $rangeLabel, $wholeHouse, $rangeLevel), $wholeHouse ? [] : $matches);
        }
        if ($period !== '') {
            if ($period === self::NOW) {
                return $this->power($matches, $filter . ', period=' . $period, $wholeHouse);
            }
            $bounds = self::periodBounds($period, $this->backend->timestamp());
            return $this->withInsideNote($this->consumption($matches, $bounds, $filter . ', period=' . $period, $wholeHouse, $this->chartLevel($period, $bounds[1], $bounds[2])), $wholeHouse ? [] : $matches);
        }

        $lines = [];
        $active = 0;
        $checked = 0;
        $uncounted = [];
        $windows = 0;
        $driven = 0;
        $states = array_map(fn (array $entry): array => $this->stateOf($entry), $matches);
        // Kennt keins an/aus, gilt active_only nicht: „0 von 0 aktiv“ las Qwen3 als „kein Rollladen offen“,
        // obwohl einer offen war (joga1_2000, t/144611 #63, 26.10.2026). Dann alle mit ihrem Zustand.
        $noneCountable = $activeOnly && $matches !== [] && !array_any($states, static fn (array $s): bool => $s['active'] !== null);
        if ($noneCountable) {
            $activeOnly = false;
        }
        foreach ($matches as $i => $entry) {
            $state = $states[$i];
            if ($state['active'] !== null) {
                $checked++;
                if ($state['active']) {
                    $active++;
                }
            } else {
                $uncounted[] = $entry['Type'];
            }
            if ($activeOnly && $state['active'] !== true) {
                continue;
            }
            // Fenster, die set_state fahren kann, sonst sehen alle Fensterzeilen gleich aus (Claude-App
            // 11.10.2026: „Welche Fenster kannst du öffnen?“ blieb unbeantwortet).
            if ($entry['Type'] === 'window') {
                $windows++;
            }
            if ($entry['Type'] === 'window' && in_array('open', self::abilitiesOf($entry), true)) {
                $driven++;
                $drive = $this->t('with drive');
                $state['text'] = str_ends_with($state['text'], ')') ? substr($state['text'], 0, -1) . ', ' . $drive . ')' : $state['text'] . ' (' . $drive . ')';
            }
            $lines[] = $this->line($entry, $state['text'], count($matches) === 1 ? self::FULL_TEXT_LENGTH : self::VALUE_TEXT_LENGTH);
        }

        if ($activeOnly) {
            $head = sprintf($this->t('%d of %d checked devices active (%s).'), $active, $checked, $filter);
            // Rollläden und Messwerte kennen kein „an“; sie still wegzulassen ließ offen, welche
            // Geräte gezählt wurden (Blindtest 08.10.2026). Die Typen bleiben wie die Filterangabe
            // unübersetzt, damit der Assistent mit ihnen weiterfragen kann.
            if ($uncounted !== []) {
                $lines[] = sprintf($this->t('%d device(s) without on/off were not counted (%s).'), count($uncounted), implode(', ', array_unique($uncounted)));
            }
        } elseif ($noneCountable) {
            $head = sprintf($this->t('%d device(s) found (%s). None of them knows on/off, so all are listed with their state.'), count($matches), $filter);
        } else {
            $head = sprintf($this->t('%d device(s) found (%s).'), count($matches), $filter);
        }
        // Das Werkzeug zählt, nicht das Modell: Die Claude-App schrieb zweimal „fünf Fenster mit Antrieb“ und
        // zählte dann sechs auf (11.10.2026). Nur bei gemischten Treffern, sonst sagt die Zeile nichts Neues.
        if ($driven > 0 && $driven < $windows) {
            $lines[] = sprintf($this->t('%d of %d windows have a drive.'), $driven, $windows);
        }
        if ($this->climateNote() !== '') {
            $lines[] = $this->climateNote();
        }
        return ['text' => implode("\n", array_merge([$head], $lines)), 'isError' => false];
    }

    /**
     * Verbrauch der passenden Geräte über einen Zeitraum, aus den Aggregaten des Archivs. Die erste
     * Zeile nennt die Summe, damit der Assistent nicht selbst rechnet; Geräte ohne Zähler bleiben
     * außen vor und werden am Ende gezählt. Fürs ganze Haus steht davor der Hausverbrauch aus der
     * Energiebilanz, die Geräte sind ein Teil davon und werden nie dazuaddiert.
     *
     * @param list<array<string, mixed>> $matches
     * @param array{0: int, 1: int, 2: int} $bounds Stufe, Beginn, Ende (0 = bis jetzt)
     * @return array{text: string, isError: bool}
     */
    /**
     * Jede Zähler- bzw. Leistungsvariable nur einmal, unter dem ersten Gerät der Liste. Eine
     * Messsteckdose und das Gerät dahinter dürfen dieselbe Variable tragen (Luftentfeuchter im Keller,
     * 11.10.2026), ohne dass Raum oder Haus sie doppelt summieren. Wie beim Verlauf (history()).
     *
     * @param list<array<string, mixed>> $matches
     * @return list<array<string, mixed>>
     */
    private static function firstPerVariable(array $matches, string $role): array
    {
        $seen = [];
        return array_values(array_filter($matches, static function (array $entry) use ($role, &$seen): bool {
            $id = $entry['roles'][$role] ?? 0;
            if ($id === 0) {
                return true;
            }
            if (isset($seen[$id])) {
                return false;
            }
            return $seen[$id] = true;
        }));
    }

    /**
     * „gemessen von“ einer Zeile, nur bei Typen mit Energie oder Leistung (wie der Dialog das Feld zeigt). Ein alter Wert
     * aus der Zeit als Steckdose sperrte eine Tür, deren Dialog das Feld nicht mehr zeigt (Review 18.10.2026, M5).
     */
    private static function meteredByOf(array $row): int
    {
        $roles = self::TYPE_ROLES[(string)($row['Type'] ?? '')]['roles'] ?? [];
        return array_intersect(['energy', 'power'], $roles) !== [] ? (int)($row['MeteredBy'] ?? 0) : 0;
    }

    /**
     * Fehler in „gemessen von“ je Zeile der Freigabeliste (B82). MeteredBy ist die Energievariable eines Zählers der
     * Liste; ein Verweis auf etwas anderes (unknown_meter) und ein Kreis über Zähler (cycle, auch auf sich selbst)
     * sperren die Zeile. Home Assistant übergeht solche Verweise still, dann stimmt der Rest „nicht erfasst“ nicht mehr.
     *
     * @param list<array<string, mixed>> $rows Zeilen der Formularliste „Devices“
     * @return array<int, string> Zeile => unknown_meter | cycle
     */
    public static function meterProblems(array $rows): array
    {
        $meters = [];
        foreach ($rows as $index => $row) {
            $energy = self::rolesOf($row)['energy'] ?? 0;
            if ((string)($row['Type'] ?? '') === 'meter' && $energy > 0) {
                $meters[$energy] = $index;
            }
        }
        $problems = [];
        foreach ($rows as $index => $row) {
            $parent = self::meteredByOf($row);
            if ($parent <= 1) {
                continue;
            }
            if (!isset($meters[$parent])) {
                $problems[$index] = 'unknown_meter';
                continue;
            }
            // Der Kette nach oben folgen, bis sie endet oder wieder bei dieser Zeile ankommt
            $seen = [$index => true];
            $at = $meters[$parent];
            while (!isset($seen[$at])) {
                $seen[$at] = true;
                $next = (int)($rows[$at]['MeteredBy'] ?? 0);
                if (!isset($meters[$next])) {
                    break;
                }
                $at = $meters[$next];
            }
            if ($at === $index) {
                $problems[$index] = 'cycle';
            }
        }
        ksort($problems);
        return $problems;
    }

    /**
     * Zählerbaum für eine Rolle (energy oder power, B82): alle Zähler und jedes Gerät mit dieser Variable, jede Variable
     * einmal (wie firstPerVariable), über „gemessen von“ an ihren Zähler gehängt. Je Knoten der eigene Wert, die Summe der
     * direkten Kinder und der Wert, mit dem er oben zählt: der eigene, ohne ihn die Summe darunter (Haushaltszähler ohne
     * Leistung). Ein Verweis auf einen Zähler, den es nicht gibt (gesperrt), macht die Zeile zur obersten.
     *
     * @param callable(array<string, mixed>): (float|string|null) $valueOf Wert des Knotens, ein Text bei einem Fehler
     * @return array{own: array<int, float|string|null>, below: array<int, ?float>, count: array<int, int>, value: array<int, ?float>, top: list<int>, children: array<int, list<int>>}
     */
    private function meterTree(string $role, callable $valueOf): array
    {
        $meterOf = [];
        // Eine Variable, die ein Zähler trägt, zählt bei ihm und nie zusätzlich an einem Gerät, gleich in welcher
        // Reihenfolge (Review 18.10.2026, M3: ein Gerät vor dem Zähler zählte oben doppelt)
        $meterVariables = [];
        foreach ($this->entries as $index => $entry) {
            if ($entry['Type'] === 'meter' && isset($entry['roles']['energy'])) {
                $meterOf[$entry['roles']['energy']] = $index;
            }
            if ($entry['Type'] === 'meter' && isset($entry['roles'][$role])) {
                $meterVariables[$entry['roles'][$role]] = true;
            }
        }
        $nodes = [];
        $seen = [];
        foreach ($this->entries as $index => $entry) {
            $id = $entry['roles'][$role] ?? 0;
            if ($entry['Type'] !== 'meter' && ($id === 0 || isset($seen[$id]) || isset($meterVariables[$id]))) {
                continue;
            }
            if ($id !== 0) {
                $seen[$id] = true;
            }
            $nodes[$index] = $entry;
        }
        $children = [];
        $top = [];
        foreach ($nodes as $index => $entry) {
            $parent = $meterOf[$entry['MeteredBy']] ?? null;
            if ($parent !== null && $parent !== $index && isset($nodes[$parent])) {
                $children[$parent][] = $index;
            } else {
                $top[] = $index;
            }
        }
        $own = [];
        foreach ($nodes as $index => $entry) {
            $own[$index] = isset($entry['roles'][$role]) ? $valueOf($entry) : null;
        }
        $value = [];
        $below = [];
        $count = [];
        $resolve = static function (int $index, array $path) use (&$resolve, &$value, &$below, &$count, $own, $children): ?float {
            if (array_key_exists($index, $value)) {
                return $value[$index];
            }
            // Ein Kreis sperrt die Zeilen schon in der Prüfung der Liste; hier nur, damit nichts endlos läuft
            if (isset($path[$index])) {
                return null;
            }
            $path[$index] = true;
            $sum = null;
            $valued = 0;
            foreach ($children[$index] ?? [] as $child) {
                $childValue = $resolve($child, $path);
                if ($childValue !== null) {
                    $sum = ($sum ?? 0.0) + $childValue;
                    $valued++;
                }
            }
            $below[$index] = $sum;
            $count[$index] = $valued;
            return $value[$index] = is_float($own[$index]) ? $own[$index] : $sum;
        };
        foreach (array_keys($nodes) as $index) {
            $resolve($index, []);
        }
        return ['own' => $own, 'below' => $below, 'count' => $count, 'value' => $value, 'top' => $top, 'children' => $children];
    }

    /**
     * Zeile eines Zählers: sein Wert, was darunter gemessen ist, und der Rest „nicht erfasst“, nur wenn er positiv ist.
     * null, wenn der Zähler diese Variable nicht hat (ein Zähler ohne Leistung bei period=now).
     *
     * @param callable(float): string $format
     */
    private function meterLine(array $meter, array $tree, callable $format): ?string
    {
        $own = $tree['own'][$meter['Index']] ?? null;
        if (!is_float($own)) {
            return is_string($own) ? $this->line($meter, $own) : null;
        }
        $below = $tree['below'][$meter['Index']] ?? null;
        if ($below === null) {
            return $this->line($meter, $format($own));
        }
        $count = $tree['count'][$meter['Index']];
        return $this->line($meter, $own - $below > 0
            ? sprintf($this->t('%s, of this %s measured below it by %d meter(s) or device(s), %s not metered'), $format($own), $format($below), $count, $format($own - $below))
            : sprintf($this->t('%s, of this %s measured below it by %d meter(s) or device(s)'), $format($own), $format($below), $count));
    }

    /** Gibt es in der Freigabeliste einen Zähler? Dann zählt fürs Haus die oberste Ebene (B82). */
    private function hasMeters(): bool
    {
        return array_any($this->entries, static fn (array $entry): bool => $entry['Type'] === 'meter');
    }

    /**
     * Satz „davon“ fürs ganze Haus mit Zählern: die oberste Ebene (Zähler und Geräte ohne „gemessen von“) und der Rest.
     *
     * @param callable(float): string $format
     */
    private function topLevelLine(array $tree, float $house, string $text, callable $format): ?string
    {
        $sum = 0.0;
        $meters = 0;
        $devices = 0;
        foreach ($tree['top'] as $index) {
            $value = $tree['value'][$index];
            if ($value === null) {
                continue;
            }
            $sum += $value;
            $this->entries[$index]['Type'] === 'meter' ? $meters++ : $devices++;
        }
        return $meters + $devices === 0 ? null : sprintf($this->t($text), $format($sum), $meters, $devices, $format(max(0.0, $house - $sum)));
    }

    /**
     * Für den Selbsttest (B82): Zähler, unter denen mehr gemessen ist als 105 % ihres eigenen Werts. Dann hängt ein Gerät
     * am falschen Zähler oder ein Zähler zählt in einer anderen Einheit.
     *
     * @return list<array{room: string, name: string, meter: float, below: float}> kWh im Zeitraum
     */
    public function meterOverruns(int $from, int $to): array
    {
        $tree = $this->meterTree('energy', function (array $entry) use ($from, $to): ?float {
            $counter = $this->backend->counterSum($entry['roles']['energy'], 1, $from, $to);
            return $counter !== null && self::isEnergyUnit($counter['unit']) ? self::kilowattHours($counter) : null;
        });
        $overruns = [];
        foreach ($this->entries as $index => $entry) {
            $own = $tree['own'][$index] ?? null;
            $below = $tree['below'][$index] ?? null;
            if ($entry['Type'] === 'meter' && is_float($own) && $below !== null && $below > 1.05 * $own) {
                $overruns[] = ['room' => $entry['Room'], 'name' => $entry['Name'], 'meter' => $own, 'below' => $below];
            }
        }
        return $overruns;
    }

    /** Ein Monat fällt auf, wenn das Archiv mehr zählt als der Zuwachs des Zählerstands: mindestens so viele kWh … */
    private const JUMP_KWH = 2.0;

    /**
     * … und mindestens dieser Anteil eines üblichen Monats (Median aller Monate). Gemessen am nuc: Die Kühltruhe lag im Juli
     * 2020 nach einer Rücksetzung 4,2 kWh über dem Zuwachs bei 23 kWh im Median, die Wallbox im Mai 2026 27,2 kWh bei 110 kWh.
     */
    private const JUMP_SHARE = 0.2;

    /** … und die Summe des Monats liegt um mindestens diesen Anteil der Abweichung über dem Median. */
    private const JUMP_ABOVE = 0.75;

    /** Ein Zählerstand unter so vielen üblichen Monaten gilt als neu angefangen (Rücksetzung), der Monat als ungeprüft. */
    private const RESTART_MONTHS = 2;

    /**
     * Für den Selbsttest (B78): Zähler der Bilanz und der Geräte, deren Archiv in einem Monat mehr zählt, als der
     * Zählerstand gestiegen ist. Das Archiv summiert nur positive Sprünge (Doku AC_GetAggregatedValues), ein Fehlwert nach
     * oben und zurück zählt also als Verbrauch, ebenso der Zuwachs nach einem fallenden Zählerstand. Anlass: ein ModBus-Fehlwert
     * in einer betreuten Anlage ergab in der Punktwolke 32,8 Mio. kWh. Erst eine Probe über das ganze Archiv (Summe der Jahre
     * gegen den Zuwachs seit dem ersten Satz), nur bei einer Abweichung die Monate. Jede Variable einmal, die der Bilanz zuerst.
     *
     * Wärmezähler ebenso, nach allen Energiezählern (nuc 26.10.2026: ein Fehlwert ergab im Oktober 5,3 Mio. kWh Wärme).
     *
     * @return list<array{variable: int, key: string, label: string, heat: bool, months: array<int, float>}> key ist der Teil
     *         der Bilanz ('' bei Geräten), label der Name der Quelle bzw. „Name (Raum)“ des Geräts, heat ein Wärmezähler,
     *         months Monatsbeginn => kWh zu viel
     */
    public function counterJumps(): array
    {
        $counters = [];
        foreach ($this->balanceVars as $key => $vars) {
            foreach ($vars as $var) {
                $counters[$var['variable']] ??= [$key, $var['name'], false];
            }
        }
        foreach (['energy' => false, 'heat' => true] as $role => $heat) {
            foreach ($this->entries as $entry) {
                $id = $entry['roles'][$role] ?? 0;
                if ($id > 0) {
                    // „Name (Raum)“ wie die Fehler der Liste (B99)
                    $counters[$id] ??= ['', trim($entry['Room']) === '' ? $entry['Name'] : $entry['Name'] . ' (' . trim($entry['Room']) . ')', $heat];
                }
            }
        }
        $jumps = [];
        foreach ($counters as $id => [$key, $label, $heat]) {
            $months = $this->counterExcess($id);
            if ($months !== []) {
                $jumps[] = ['variable' => $id, 'key' => $key, 'label' => $label, 'heat' => $heat, 'months' => $months];
            }
        }
        return $jumps;
    }

    /**
     * Monate, in denen das Archiv eines Zählers mehr zählt als der Zuwachs des Zählerstands, Monatsbeginn => kWh zu viel.
     * Das erste Aggregat trägt den Zeitpunkt des ersten Satzes (siehe counterRows), der Zählerstand davor ist also dieser
     * Satz selbst; deshalb hier die Reihe des Backends unverändert. Ein Monat ohne Zählerstand am Anfang (erster Satz 0 bei
     * „Nullen ignorieren“) bleibt ungeprüft.
     *
     * @return array<int, float>
     */
    private function counterExcess(int $variableId): array
    {
        $years = $this->backend->counterSeries($variableId, 4, 0, 0);
        if ($years === null || $years['rows'] === [] || !self::isEnergyUnit($years['unit'])) {
            return [];
        }
        $kwh = static fn (float $value): float => (float)self::kilowattHours(['sum' => $value, 'unit' => $years['unit']]);
        $first = (int)$years['rows'][0]['time'] + 1;
        $total = $this->backend->counterReadings($variableId, [$first, DeviceBackend::LATEST]);
        $sum = array_sum(array_column($years['rows'], 'sum'));
        if ($total !== null && $total[$first] !== null && $total[DeviceBackend::LATEST] !== null && $kwh($sum - ($total[DeviceBackend::LATEST] - $total[$first])) <= self::JUMP_KWH) {
            return [];
        }
        $rows = $this->backend->counterSeries($variableId, 3, 0, 0)['rows'] ?? [];
        // Mit „Nullen ignorieren“ und einem ersten Satz 0 gibt es vor dem ersten Satz keinen Stand über 0; dann beginnt die
        // Probe mit dem zweiten Monat (den ersten prüft auch die Monatsprüfung nicht). Alter Einspeisezähler einer betreuten
        // Anlage: Seine Sommermonate liegen weit über dem Median, die Monatsprüfung kostete 1,9 s (18.10.2026).
        if ($total !== null && $total[$first] === null && $total[DeviceBackend::LATEST] !== null && count($rows) > 1) {
            $second = (int)$rows[1]['time'];
            $start = $this->backend->counterReadings($variableId, [$second])[$second] ?? null;
            if ($start !== null && $kwh($sum - (float)$rows[0]['sum'] - ($total[DeviceBackend::LATEST] - $start)) <= self::JUMP_KWH) {
                return [];
            }
        }
        $sums = array_map(static fn (array $row): float => $kwh((float)$row['sum']), $rows);
        $sorted = $sums;
        sort($sorted);
        $median = $sorted === [] ? 0.0 : $sorted[intdiv(count($sorted), 2)];
        // Auffallen kann nur ein Monat, dessen Summe um mehr als JUMP_ABOVE mal die Schwelle über dem Median liegt (folgt aus
        // den beiden Bedingungen unten). Nur dessen Grenzen werden abgelesen: In einer betreuten Anlage kostete jede Ablesung
        // bei einem Zähler, der alle paar Sekunden schreibt, bis zu 35 ms, der Selbsttest brauchte 8,2 s (18.10.2026).
        $threshold = max(self::JUMP_KWH, self::JUMP_SHARE * $median);
        $bounds = [];
        foreach ($rows as $i => $row) {
            if ($sums[$i] - $median > self::JUMP_ABOVE * $threshold) {
                $bounds[$i] = [$i === 0 ? (int)$row['time'] + 1 : (int)$row['time'], isset($rows[$i + 1]) ? (int)$rows[$i + 1]['time'] : DeviceBackend::LATEST];
            }
        }
        if ($bounds === []) {
            return [];
        }
        $readings = $this->backend->counterReadings($variableId, array_values(array_unique(array_merge(...array_values($bounds))))) ?? [];
        $months = [];
        foreach ($rows as $i => $row) {
            if (!isset($bounds[$i])) {
                continue;
            }
            $start = $readings[$bounds[$i][0]] ?? null;
            $end = $readings[$bounds[$i][1]] ?? null;
            if ($start === null || $end === null) {
                continue;
            }
            $rise = $kwh($end - $start);
            $excess = $sums[$i] - $rise;
            // Ein Fehlwert hebt die Summe des Monats um etwa die Abweichung über einen üblichen Monat. Eine Rücksetzung
            // (Homematic ENERGY_COUNTER nach einem Stromausfall, Zählertausch) lässt sie normal: Das Archiv zählt dann richtig,
            // nur der Zählerstand fiel (nuc: Kühltruhe 34 Monate mit Rücksetzung, jeder mit 21 bis 27 kWh).
            // Ein Zählerstand unter zwei üblichen Monaten hat kurz vorher neu angefangen; auch dann zählt das Archiv richtig
            // (nuc: Steckdose Fernseher im August 2023, Rücksetzungen am 31.07. und 01.08. bei doppeltem Sommerverbrauch).
            $restarted = min($kwh($start), $kwh($end)) < self::RESTART_MONTHS * $median;
            if (!$restarted && $excess > $threshold && $sums[$i] - $median >= self::JUMP_ABOVE * $excess) {
                $months[self::sectionStart((int)$row['time'], 3)] = $excess;
            }
        }
        return $months;
    }

    /**
     * Ist das Gerät ein Messwert mit Verlauf? Temperatur, Feuchte, Luftqualität und sonstige Messwerte,
     * dazu die Ist-Temperatur eines Thermostats.
     *
     * @param array<string, mixed> $row Zeile der Freigabeliste
     */
    public static function isMeasured(array $row): bool
    {
        $roles = is_array($row['roles'] ?? null) ? $row['roles'] : self::rolesOf($row);
        return in_array((string)($row['Type'] ?? ''), self::HISTORY_TYPES, true) && isset($roles['state']);
    }

    /**
     * Hat das Gerät einen Zustand mit Wörtern (an/aus, offen/zu, erkannt …)? Dann liefert ein Zeitraum eine Zeitleiste
     * (B69). Ein Messwert mit Einträgen (Batteriemodus) zählt auch dazu, das weiß aber erst das Backend (isTimed()).
     *
     * @param array<string, mixed> $row Zeile der Freigabeliste
     */
    public static function hasTimeline(array $row): bool
    {
        $roles = is_array($row['roles'] ?? null) ? $row['roles'] : self::rolesOf($row);
        $type = (string)($row['Type'] ?? '');
        // Ein Hausgerät ohne Steckdose hat den Betriebsstatus als Zustand (Code-Review 05.12.2026, Befund 4)
        return (isset($roles['state']) && (self::TYPES[$type] ?? null) !== null) || self::travelTimed($type, $roles)
            || ($type === 'appliance' && isset($roles['operation']));
    }

    /**
     * Fahrendes Gerät ohne eigenen Zustand (Rollladen, Fenster nur mit Antrieb): Seine Zeitleiste kommt aus der Position
     * (offen, teilweise offen, geschlossen). Ein Fenster mit Kontakt behält die Zeitleiste des Kontakts.
     *
     * @param array<string, mixed> $roles
     */
    private static function travelTimed(string $type, array $roles): bool
    {
        return ($type === 'blind' || $type === 'window') && isset($roles['level']) && !isset($roles['state']);
    }

    /**
     * Fahrendes Gerät, dessen Position kein „offen“ und „geschlossen“ kennt: Lamellen (sie drehen zwischen außen und
     * innen) oder ein unbekannter Bereich. Es hat keine Zeitleiste, auch mit Archiv nicht.
     */
    private function unreadableTravel(array $entry): bool
    {
        return self::travelTimed($entry['Type'], $entry['roles']) && !$this->positionReadable($entry);
    }

    /** Kennt die Position des Geräts „offen“ und „geschlossen“? Lamellen und ein unbekannter Bereich nicht. */
    private function positionReadable(array $entry): bool
    {
        $range = $this->backend->range($entry['roles']['level']);
        return self::travelOf($entry, $range) !== null && ($range['source'] ?? '') !== 'rotation';
    }

    private function isTimed(array $entry): bool
    {
        return self::hasTimeline($entry)
            || ($entry['Type'] === 'measurement' && isset($entry['roles']['state'])
                && ($this->backend->options($entry['roles']['state']) !== null || $this->isStatus($entry['roles']['state'])));
    }

    /**
     * Messwert, dessen Darstellung jeden Wert über Wertebereiche als Text zeigt (Status einer Wärmepumpe): Er bekommt
     * eine Zeitleiste; sein Verlauf als Zahlen („Minimum 0, Maximum 128“) sagte nichts (Heizungsanalyse 15.11.2026).
     */
    private function isStatus(int $variable): bool
    {
        return $this->statusVariables[$variable] ??= $this->backend->statusText($variable, $this->backend->read($variable)['value'] ?? null) !== null;
    }

    /** @var array<int, bool> je Variable gemerkt, ob sie ein Status aus Wertebereichen ist (isTimed fragt mehrmals) */
    private array $statusVariables = [];

    /**
     * Zeitleisten der Geräte, deren Zustand archiviert ist; die anderen fallen weg. Abschnitte gibt es nur bei höchstens
     * TIMELINE_DETAIL Geräten, sonst die Summen mit Anzahl.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array{entry: array<string, mixed>, summary: string, sections: ?string}>
     */
    private function archivedTimelines(array $entries, int $from, int $to): array
    {
        $items = [];
        foreach ($entries as $entry) {
            $timeline = $this->timelineOf($entry, $from, $to);
            if ($timeline !== null) {
                $items[] = ['entry' => $entry] + $timeline;
            }
        }
        if (count($items) > self::TIMELINE_DETAIL) {
            $items = array_map(static fn (array $item): array => ['summary' => $item['brief'], 'sections' => null] + $item, $items);
        }
        return $items;
    }

    /**
     * Bänder fürs Diagramm (show_chart): je Gerät alle Abschnitte, auch wenn der Text nur die Summen nennt. Die Werte gehen
     * nur an die Seite, nicht ans Modell.
     *
     * @param list<array<string, mixed>> $timed Ergebnis von archivedTimelines()
     */
    private function chartBands(array $timed): void
    {
        if ($this->chart === null) {
            return;
        }
        foreach ($timed as $item) {
            // Ohne Wert im Zeitraum gibt es kein Band; ein leerer Eintrag ließe die Seite abbrechen
            if (isset($item['band'])) {
                $this->chart['bands'][] = $item['band'];
            }
        }
    }

    /**
     * Zeilen der Zeitleiste: Kopfzeile, je Gerät die Summen und, wenn es wenige sind, die Abschnitte.
     *
     * @param list<array{entry: array<string, mixed>, summary: string, sections: ?string}> $timed
     * @return list<string>
     */
    private function timelineLines(array $timed, string $filter): array
    {
        $lines = [sprintf($this->t('Timeline of %d device(s) (%s).'), count($timed), $filter)];
        foreach ($timed as $item) {
            $lines[] = $this->line($item['entry'], $item['summary']);
            if ($item['sections'] !== null) {
                $lines[] = $item['sections'];
            }
        }
        return $lines;
    }

    /**
     * Zeitleiste eines Zustands aus den Rohwerten des Archivs: Abschnitte vom Wert vor dem Zeitraum bis zum Ende bzw.
     * bis jetzt, gleiche Zustände zusammengefasst (der Bewegungsmelder schreibt aus und an in derselben Sekunde).
     * Summen je Zustand, bei Wörtern der aktive zuerst, sonst der längste. Einzeln stehen bei Wörtern nur die aktiven
     * Abschnitte („an 07:29-07:35, …“), bei einer Auswahl alle; mehr als TIMELINE_SECTIONS ergeben die Anzahl je
     * Zustand. „brief“ ist die Fassung ohne Abschnitte, für viele Geräte. null = nicht archiviert.
     *
     * „band“ trägt alle Abschnitte fürs Diagramm.
     *
     * @return null|array{summary: string, sections: ?string, brief: string, band: array<string, mixed>}
     */
    private function timelineOf(array $entry, int $from, int $to): ?array
    {
        // Fahrendes Gerät: die Position wird zu offen, teilweise offen und geschlossen, mit denselben Grenzen wie der
        // Zustandstext (levelText). Lamellen und ein unbekannter Bereich haben kein „offen“, also keine Zeitleiste.
        $travel = null;
        $travelLabels = [];
        $series = null;
        $byPosition = self::travelTimed($entry['Type'], $entry['roles']);
        // Hausgerät mit archiviertem Betriebsstatus (B117): Er sagt, wann ein Programm lief; die Steckdose ist meist immer an
        $byOperation = false;
        if (!$byPosition && $entry['Type'] === 'appliance' && isset($entry['roles']['operation'])) {
            $variable = $entry['roles']['operation'];
            $series = $this->backend->stateSeries($variable, $from, $to);
            $byOperation = $series !== null;
        }
        if (!$byPosition && !$byOperation) {
            // Hausgerät ohne Steckdose, dessen Betriebsstatus nicht archiviert ist
            if (!isset($entry['roles']['state'])) {
                return null;
            }
            $variable = $entry['roles']['state'];
            $series = $this->backend->stateSeries($variable, $from, $to);
            // Steht der Betriebsstatus selbst im Schaltzustand (B121), gelten die Texte seiner Einträge, nicht an/aus
            $byOperation = $series !== null && $this->statusAsState($entry);
            // Fenster mit Kontakt und Antrieb: Ist der Kontakt nicht archiviert, zählt die Position (Heizungsanalyse
            // 15.11.2026: „für Zeitleisten die archivierte Variable verwenden“).
            $byPosition = $series === null && $entry['Type'] === 'window' && isset($entry['roles']['level']);
        }
        if ($byPosition) {
            $variable = $entry['roles']['level'];
            $range = $this->backend->range($variable);
            $travel = self::travelOf($entry, $range);
            if ($travel === null || ($range['source'] ?? '') === 'rotation') {
                return null;
            }
            $tilt = $entry['Type'] === 'window' && $entry['Tilt'];
            $travelLabels = [$this->t($tilt ? 'tilted' : 'open'), $this->t($tilt ? 'partly tilted' : 'partly open'), $this->t('closed')];
            $series = $this->backend->stateSeries($variable, $from, $to);
        }
        if ($series === null) {
            return null;
        }
        $words = $travel !== null || $byOperation ? null : (self::TYPES[$entry['Type']] ?? null);
        $options = $words === null && $travel === null ? ($this->backend->options($variable) ?? []) : [];
        $label = function (mixed $value) use ($words, $options, $entry, $travel, $travelLabels, $variable): string {
            if ($travel !== null) {
                if (!is_int($value) && !is_float($value)) {
                    return (string)$value;
                }
                return $travelLabels[self::travelClass(self::travelPercent($travel, $value))];
            }
            if ($words !== null) {
                $active = self::activeValue($entry, $value);
                return $active === null ? (string)$value : $this->t($active ? $words[0] : $words[1]);
            }
            foreach ($options as [$optionValue, $optionCaption]) {
                if ((string)$optionValue === (string)$value) {
                    return $optionCaption;
                }
            }
            // Status aus Wertebereichen: der Text, den Symcon für den Wert zeigt
            return $this->backend->statusText($variable, $value)
                ?? (is_int($value) || is_float($value) ? self::formatNumber((float)$value) : (string)$value);
        };
        // Alle Zustände in fester Reihenfolge: bei Wörtern der aktive zuerst, bei einem Status die Texte seiner
        // Wertebereiche, bei einer Auswahl die Einträge. Der Status geht vor, wenn seine Texte die Einträge umfassen:
        // Umfasst einer seiner Bereiche nur einen Wert, hat die Variable auch einen Eintrag, und die übrigen Zustände
        // bekämen ihre Farbe nach dem Auftreten. Sonst stehen die Einträge vorn und die übrigen Statustexte dahinter:
        // Eine Darstellung trägt Parameter früherer Varianten weiter (Auswahl mit alten Wertebereichen, Status mit alten
        // Einträgen), und welche gilt, sagt die Liste nicht. So hat jeder Text, den label() liefern kann, seine Stelle.
        $captions = array_column($options, 1);
        $status = $travel === null && $words === null ? $this->backend->statusLabels($variable) : [];
        $labels = match (true) {
            $travel !== null => $travelLabels,
            $words !== null  => [$this->t($words[0]), $this->t($words[1])],
            default          => $status !== [] && array_diff($captions, $status) === [] ? $status : array_values(array_unique(array_merge($captions, $status))),
        };
        // „seit“ nennen nur fahrende Geräte: Dort ist der Beginn die Auskunft.
        return $this->sectionsOf($entry, $variable, $series, $label, $labels, $words, $travel !== null, $from, $to);
    }

    /**
     * Kern jeder Zeitleiste: aus den Rohwerten einer Variable die Abschnitte, die Summen je Zustand, das Band fürs
     * Diagramm und den Text. Quelle und Beschriftung wählt der Aufrufer (timelineOf für Zustände und Positionen,
     * setpointLines für den Sollwert).
     *
     * @param array<string, mixed>                                                   $entry       Gerät (Room, Name) fürs Band
     * @param array{start: mixed, since?: ?int, changes: list<array{0: int, 1: mixed}>} $series      Rohwerte aus stateSeries()
     * @param callable(mixed): string                                               $label       Text eines Werts
     * @param list<string>                                                          $labels      alle Zustände in fester Reihenfolge, für die Farbe
     * @param null|array{0: string, 1: string}                                      $words       Wörter für aktiv und nicht aktiv, null ohne
     * @param bool                                                                  $sinceWanted bis jetzt den Beginn des jetzigen Zustands nennen
     *
     * @return array{summary: string, sections: ?string, brief: string, band?: array<string, mixed>}
     */
    private function sectionsOf(array $entry, int $variable, array $series, callable $label, array $labels, ?array $words, bool $sinceWanted, int $from, int $to): array
    {
        $now = $this->backend->timestamp();
        $untilNow = $to === 0 || $to >= $now;
        $end = $untilNow ? $now : $to + 1;
        // Jeder Wert wird nur einmal beschriftet: Ein Status holt seinen Text beim Backend, bei einer Zeitleiste über ein
        // Jahr wären das sonst zwei Kernelaufrufe je Rohwert.
        $texts = [];
        $source = $label;
        $label = static function (mixed $value) use (&$texts, $source): string {
            $key = gettype($value) . ':' . (is_scalar($value) ? (string)$value : serialize($value));
            return $texts[$key] ??= $source($value);
        };
        $sections = [];
        $add = static function (string $state, int $begin, int $finish) use (&$sections): void {
            $last = count($sections) - 1;
            if ($last >= 0 && $sections[$last][0] === $state) {
                $sections[$last][2] = $finish;
            } else {
                $sections[] = [$state, $begin, $finish];
            }
        };
        $known = $series['start'] !== null;
        $value = $series['start'];
        $begin = $from;
        // Seit wann der Zustand am Beginn des Zeitraums gilt: der Wert davor, außer ein Wechsel fällt auf die Sekunde des
        // Beginns (dann gälte der Zeitpunkt des Werts davor für einen anderen Zustand). $sinceBefore: Der Zustand galt
        // schon vor dem Zeitraum, sein Beginn steht in den Rohwerten davor.
        $since = $series['since'] ?? null;
        $sinceBefore = $since !== null;
        foreach ($series['changes'] as [$time, $next]) {
            if ($known && $time > $begin) {
                $add($label($value), $begin, $time);
            }
            if ($sinceWanted && $time <= $from && (!$known || $label($next) !== $label($value))) {
                $since = $time;
                $sinceBefore = false;
            }
            $value = $next;
            $known = true;
            $begin = max($begin, $time);
        }
        if ($known && $end > $begin) {
            $add($label($value), $begin, $end);
        }
        if ($sections === []) {
            return ['summary' => $this->t('no values in this period'), 'sections' => null, 'brief' => $this->t('no values in this period')];
        }

        $active = $words === null ? null : $this->t($words[0]);
        $sums = [];
        $counts = [];
        foreach ($sections as [$state, $b, $e]) {
            $sums[$state] = ($sums[$state] ?? 0) + $e - $b;
            $counts[$state] = ($counts[$state] ?? 0) + 1;
        }
        // Fürs Band: bei Wörtern der aktive Zustand zuerst, bei einer Auswahl die Reihenfolge der Einträge, damit die Farben
        // jeden Tag dieselben sind.
        $present = array_keys($sums);
        $states = array_values(array_unique(array_merge(array_values(array_intersect($labels, $present)), $present)));
        $index = array_flip($states);
        // Im Band stehen nur die vorkommenden Zustände. Die Farbe einer Auswahl und eines fahrenden Geräts hängt an „color“,
        // der Stelle unter allen Zuständen (Einträge der Variable, offen/teilweise/geschlossen): Sonst hätte „geschlossen“
        // oder „Ladesperre“ je Gerät und Tag eine andere Farbe, je nachdem, was davor vorkam.
        $position = array_flip(array_values(array_unique(array_merge($labels, $present))));
        $band = [
            'room'     => $entry['Room'],
            'name'     => $entry['Name'],
            'from'     => $from,
            'to'       => $end,
            'states'   => array_map(fn (string $state): array => ['label' => $state, 'active' => $words === null ? null : $state === $this->t($words[0]), 'color' => $words === null ? $position[$state] : null], $states),
            'sections' => array_map(static fn (array $sec): array => [$index[$sec[0]], $sec[1], $sec[2]], $sections),
        ];
        // Bei Wörtern der aktive Zustand zuerst, sonst der längste; gleich lange in der Reihenfolge des Auftretens.
        $order = array_keys($sums);
        usort($order, static fn (string $x, string $y): int => [$y === $active, $sums[$y]] <=> [$x === $active, $sums[$x]]);
        $listed = $active === null ? $sections : array_values(array_filter($sections, static fn (array $sec): bool => $sec[0] === $active));
        $show = count($sections) > 1 && $end - $from <= 2 * 86400 && count($listed) <= self::TIMELINE_SECTIONS && $listed !== [];
        $summarize = fn (bool $withCount): string => implode(', ', array_map(fn (string $state): string => $state . ' ' . self::duration($sums[$state])
            . ($withCount ? ' (' . sprintf($this->t('%d times'), $counts[$state]) . ')' : ''), $order));
        $brief = $summarize(count($sections) > 1 && $listed !== []);
        // Fahrendes Gerät bis jetzt: seit wann der jetzige Zustand gilt, auch wenn keine Abschnitte dastehen („Wann wurden
        // die Rollläden geschlossen“ für viele Geräte, oder am Morgen danach ohne Änderung im Zeitraum).
        if ($sinceWanted && $untilNow) {
            [$state, $b] = $sections[count($sections) - 1];
            $at = $b > $from ? $b : $since;
            if ($b <= $from && $sinceBefore) {
                // Der Wert davor kann eine Änderung im selben Zustand sein (0 auf 0,002, beides geschlossen): zurück bis
                // zum ersten Satz dieses Zustands. Endet das Archiv vorher, gilt der älteste Satz; reichen SINCE_ROWS
                // Sätze nicht, bleibt das „seit“ weg, statt einen zu späten Zeitpunkt zu nennen.
                $rows = $this->backend->earlier($variable, (int)$since, self::SINCE_ROWS) ?? [];
                $found = count($rows) < self::SINCE_ROWS;
                foreach ($rows as [$time, $earlier]) {
                    if ($label($earlier) !== $state) {
                        $found = true;
                        break;
                    }
                    $at = $time;
                }
                if (!$found) {
                    $at = null;
                }
            }
            if ($at !== null) {
                // Der Beginn kann beliebig weit zurückliegen: aus einem anderen Jahr mit Jahr
                $sinceFormat = date('Y-m-d', $at) === date('Y-m-d', $now) ? 'H:i' : (date('Y', $at) === date('Y', $now) ? 'd.m. H:i' : 'd.m.Y H:i');
                $brief .= ', ' . $state . ' ' . sprintf($this->t('since %s'), date($sinceFormat, $at));
            }
        }
        if (!$show) {
            return ['summary' => $brief, 'sections' => null, 'brief' => $brief, 'band' => $band];
        }
        $format = date('Y-m-d', $from) === date('Y-m-d', $end - 1) ? 'H:i' : 'd.m. H:i';
        $parts = [];
        foreach ($listed as [$state, $b, $e]) {
            $start = date($format, $b);
            if ($untilNow && $e === $end) {
                $span = sprintf($this->t('since %s'), $start);
            } else {
                $stop = $format === 'H:i' && date('H:i', $e) === '00:00' && $e > $b ? '24:00' : date($format, $e);
                $span = $stop === $start ? $start : $start . '-' . $stop;
            }
            $parts[] = ($active === null ? $state . ' ' : '') . $span;
        }
        return ['summary' => $summarize(false), 'sections' => ($active === null ? '' : $active . ' ') . implode(', ', $parts), 'brief' => $brief, 'band' => $band];
    }

    /** Dauer in Stunden und Minuten: „3 h 10 min“, „24 h“, „6 min“, unter einer halben Minute „< 1 min“. */
    private static function duration(int $seconds): string
    {
        $minutes = (int)round($seconds / 60);
        if ($minutes === 0) {
            return '< 1 min';
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        return $hours === 0 ? $rest . ' min' : $hours . ' h' . ($rest === 0 ? '' : ' ' . $rest . ' min');
    }

    /**
     * Verlauf der Messwerte je Stunde, Tag oder Monat aus den Aggregaten des Archivs: Minimum, Mittel
     * und Maximum. Geräte ohne Messwert werden ausgelassen und gezählt.
     *
     * @param list<array<string, mixed>> $matches
     * @return array{text: string, isError: bool}
     */
    private function history(array $matches, int $level, int $from, int $to, string $filter, bool $oneRoom = false, bool $parts = true): array
    {
        // Zustände (an/aus, offen/zu, Auswahl wie der Batteriemodus) bekommen eine Zeitleiste statt Minimum, Mittel und
        // Maximum: „05:00 1 / 1.8 / 2“ sagte niemandem etwas (B69, 13.10.2026).
        // Ein Zustand ohne Archiv wird wie bisher ausgelassen und gezählt.
        // Lamellen und Positionen ohne bekannten Bereich haben keine Zeitleiste; sie als „nicht archiviert“ zu melden,
        // schickte den Anwender zum Logging, das schon läuft.
        $unreadable = count(array_filter($matches, fn (array $e): bool => $this->unreadableTravel($e)));
        $candidates = array_values(array_filter($matches, fn (array $e): bool => $this->isTimed($e) && !$this->unreadableTravel($e)));
        $timed = $this->archivedTimelines($candidates, $from, $to);
        // Ein Thermostat antwortet mit Ist-Temperatur, Sollwert und Ventilen ($parts), auch ohne Ist-Temperatur. Bei
        // type=temperature nicht: Dort ist nach dem Klima des Raums gefragt.
        $measured = array_values(array_filter($matches, fn (array $e): bool => (self::isMeasured($e) || ($parts && $e['Type'] === 'thermostat')) && !$this->isTimed($e)));
        // Ausgelassen: Geräte ohne Messwert und, eigens gezählt und beim Namen genannt, Zustände und Positionen ohne Archiv.
        $archived = array_column($timed, 'entry');
        $missing = array_values(array_filter($candidates, static fn (array $e): bool => !in_array($e, $archived, true)));
        $unarchived = count($missing);
        $skipped = count($matches) - count($measured) - count($candidates) - $unreadable;
        $leftOut = fn (): array => array_merge(
            $skipped > 0 ? [sprintf($this->t('%d device(s) without measured value were left out.'), $skipped)] : [],
            $unarchived > 0 ? [sprintf($this->t('%d device(s) without archived history were left out. Not archived in Symcon: %s.'), $unarchived, $this->unarchivedList($missing))] : [],
            $unreadable > 0 ? [sprintf($this->t('%d device(s) whose position has no open or closed state (slats or unknown range) were left out.'), $unreadable)] : []
        );
        if ($measured === [] && $candidates === [] && $unreadable > 0) {
            return $this->fail(sprintf($this->t('The position of the matching devices has no open or closed state (slats or unknown range), so there is no timeline (%s). Only the current state is known.'), $filter));
        }
        if ($measured === [] && $candidates !== []) {
            if ($timed === []) {
                // Nur fahrende Geräte: Von Energie zu reden wäre bei „wann wurden die Rollläden geschlossen“ falsch, das
                // Modell riet daraus den Grund (Claude-App 10.11.2026).
                if (array_all($candidates, static fn (array $e): bool => self::travelTimed($e['Type'], $e['roles']))) {
                    if ($unreadable > 0) {
                        return $this->fail(sprintf($this->t('%d of the matching devices have no archived position, %d have a position without open or closed state (slats or unknown range), so there is no timeline (%s). Only the current state is known.'), count($candidates), $unreadable, $filter));
                    }
                    return $this->fail(sprintf($this->t('The position of the matching devices is not archived in Symcon, so there is no history (%s). Not archived: %s. Only the current state is known.'), $filter, $this->unarchivedList($missing)));
                }
                return $this->fail(sprintf($this->t('None of the matching devices measures energy or has an archived state (%s).'), $filter) . ' ' . sprintf($this->t('Not archived: %s.'), $this->unarchivedList($missing)));
            }
            $lines = $this->timelineLines($timed, $filter);
            if ($this->chart !== null) {
                $this->chart += ['kind' => 'timeline', 'title' => $lines[0], 'filter' => $filter];
                $this->chartBands($timed);
            }
            return ['text' => implode("\n", array_merge($lines, $leftOut())), 'isError' => false];
        }
        // Liest ein Thermostat den Raumfühler als Ist-Temperatur, wäre derselbe Verlauf zweimal da (nuc,
        // Gästezimmer): Jede Variable kommt nur einmal, unter dem ersten Gerät der Liste.
        // Reihen je Gerät: der Messwert, beim Thermostat dazu Sollwert und Ventile (Heizungsanalyse 15.11.2026: „wann
        // ging das Ventil zu“ ließ sich nicht beantworten). Die Grenze HISTORY_MAX zählt wie bisher die Messwerte.
        $seen = [];
        $rows = [];
        $single = count($measured) === 1;
        foreach ($measured as $e) {
            $thermostat = $parts && $e['Type'] === 'thermostat';
            $wanted = isset($e['roles']['state']) ? [['value', $e['roles']['state'], $thermostat ? $this->t('actual temperature') : '']] : [];
            if ($thermostat) {
                $wanted[] = ['setpoint', $e['roles']['setpoint'] ?? 0, $this->t('setpoint')];
                $valves = array_values(array_intersect_key($e['roles'], ['valve' => true, 'valve2' => true, 'valve3' => true]));
                foreach ($valves as $n => $valve) {
                    $wanted[] = ['valve', $valve, count($valves) > 1 ? sprintf($this->t('valve %d'), $n + 1) : $this->t('valve')];
                }
                // Klimagerät mit Ein-Aus-Variable (B116): wann es lief
                $wanted[] = ['switch', $e['roles']['switch'] ?? 0, $this->t('on/off')];
            }
            foreach ($wanted as [$kind, $id, $label]) {
                if ($id > 0 && !isset($seen[$id])) {
                    $seen[$id] = true;
                    $rows[] = ['entry' => $e, 'kind' => $kind, 'variable' => $id, 'label' => $label];
                }
            }
        }
        // Thermostate nur mit Sollwert: kein Messwert, ihr Sollwert kommt als Zeitleiste
        $setpointOnly = array_values(array_filter(array_column(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'setpoint'), 'entry'),
            static fn (array $e): bool => !isset($e['roles']['state'])));
        $measured = array_column(array_values(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'value')), 'entry');
        if (count($measured) > self::HISTORY_MAX) {
            // „Gib einen Raum oder einen Namen an, höchstens 5 auf einmal“ las ein Modell als fünf Räume in room; die
            // Kommaliste gibt es aber nur bei show_chart (B105, Claude-App 08.11.2026). Für get_state nennt die Absage
            // deshalb den Weg, den es gibt; im Diagramm bleibt der alte Satz. Ist schon ein Raum genannt, hilft „je Raum“
            // nicht, dann nennt sie die Geräte beim Namen (Code-Review 13.11.2026, Befund 5). Ebenso ohne room, wenn alle
            // im selben Raum liegen (gemeinsamer Alias „Heizkreis“, 15.11.2026): „je Raum“ führte in dieselbe Absage.
            // Die Absage verwirft auch die Zeitleisten der Abfrage (Status, Betriebsart) und Thermostate nur mit Sollwert;
            // ohne ihre Namen fragte ein Assistent, der der Liste folgt, sie nicht ab.
            $timelines = array_merge(array_column($timed, 'entry'), $setpointOnly);
            // Stand der Raum nicht im Filter, gilt „selber Raum“ für alles, was die Absage nennt, und sie nennt ihn als
            // Parameter mit: Die Namen sind nur im Raum eindeutig (Code-Review 15.11.2026, Befund 2).
            $rooms = array_values(array_unique(array_map(static fn (array $e): string => self::normalize((string)$e['Room']), array_merge($measured, $timelines))));
            $derived = !$oneRoom && count($rooms) === 1;
            // Auch im Diagramm: Dort ist name ebenso der einzige Weg, „Gib einen Raum an“ führte mit dem Raum in dieselbe
            // Absage (Befund 3). Die Kommaliste von show_chart hilft nur bei mehreren Räumen.
            if ($oneRoom || $derived) {
                $named = static fn (array $entries): array => array_map(static fn (array $e): array => [(string)$e['Name'], (string)$e['Room']], $entries);
                $room = trim((string)$measured[0]['Room']);
                $text = $derived && $room !== ''
                    ? sprintf($this->t('Too many measured values (%d) for a history (%s), at most %d per call. Ask for each device on its own with room=%s and name: %s.'), count($measured), $filter, self::HISTORY_MAX, $room, $this->nameList($named($measured)))
                    : sprintf($this->t('Too many measured values (%d) for a history (%s), at most %d per call. Ask for each device on its own with name: %s.'), count($measured), $filter, self::HISTORY_MAX, $this->nameList($named($measured)));
                return $this->fail($text
                    . ($timelines === [] ? '' : ' ' . sprintf($this->t('%d further device(s) have a timeline, ask for them the same way: %s.'), count($timelines), $this->nameList($named($timelines)))));
            }
            if ($this->chart === null) {
                return $this->fail(sprintf($this->t('Too many measured values (%d) for a history (%s), at most %d per call. room takes a single room, not a list. Make one call per room or give one device in name.'), count($measured), $filter, self::HISTORY_MAX));
            }
            return $this->fail(sprintf($this->t('Too many measured values (%d) for a history (%s). Give a room or a name, at most %d at a time.'), count($measured), $filter, self::HISTORY_MAX));
        }
        [$per, $format] = self::HISTORY_LEVELS[$level];
        $lines = [];
        $counted = 0;
        // Sollwerte sind Zeitleisten: Abschnitte wie dort nur bei höchstens TIMELINE_DETAIL. Mehr werden es nur mit
        // Thermostaten ohne Ist-Temperatur, die anderen begrenzt HISTORY_MAX.
        $setpoints = count(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'setpoint'));
        // Ebenso die Zeitleisten an/aus der Klimageräte; die erste Zeile nennt, wie viele es gibt. Eine Ein-Aus-Variable
        // ohne Archiv zählt weder dort noch für die Kurzfassung mit, eine Schlusszeile nennt sie wie jede Auslassung
        // (Code-Review 15.11.2026, Befund 4; Nachreview Befunde 3 und 4). Deshalb werden die Zeitleisten vorab gelesen.
        $switches = count(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'switch'));
        $switchTimelines = [];
        $unarchivedSwitches = [];
        foreach ($rows as ['entry' => $entry, 'kind' => $kind, 'variable' => $variable]) {
            if ($kind !== 'switch') {
                continue;
            }
            $timeline = $this->timelineOf(['Type' => 'switch', 'roles' => ['state' => $variable], 'Invert' => false] + $entry, $from, $to);
            if ($timeline === null) {
                $unarchivedSwitches[] = $entry;
            } else {
                $switchTimelines[$variable] = $timeline;
            }
        }
        $closing = fn (): array => array_merge($leftOut(), $unarchivedSwitches === [] ? []
            : [sprintf($this->t('%d on/off variable(s) without archive were left out. Not archived in Symcon: %s.'), count($unarchivedSwitches), $this->unarchivedList($unarchivedSwitches, 'switch', $this->t('on/off')))]);
        foreach ($rows as ['entry' => $entry, 'kind' => $kind, 'variable' => $variable, 'label' => $label]) {
            if ($kind === 'setpoint') {
                $lines = array_merge($lines, $this->setpointLines($entry, $variable, $label, $from, $to, $setpoints > self::TIMELINE_DETAIL));
                continue;
            }
            if ($kind === 'switch') {
                if (isset($switchTimelines[$variable])) {
                    $lines = array_merge($lines, $this->switchLines($entry, $label, $switchTimelines[$variable], count($switchTimelines) > self::TIMELINE_DETAIL));
                }
                continue;
            }
            // Die Tabelle je Abschnitt bekommt der Messwert, das Ventil nur bei einem einzigen Gerät (Tokens)
            $history = $this->historyRows($variable, $level, $from, $to);
            // Ein als Zähler archivierter Messwert (Kompressorstarts, Betriebsstunden) hat keinen Verlauf, aber einen Zuwachs
            $counter = $history === null && $kind === 'value' ? $this->counterRows($variable, $level, $from, $to) : null;
            if ($counter !== null) {
                $lines = array_merge($lines, $this->increaseLines($entry, $counter, $format, $label));
                $counted++;
                continue;
            }
            $lines = array_merge($lines, $kind === 'valve'
                ? $this->historyLines($entry, $this->valvePercent($history, $variable), $format, $single, $label, true)
                : $this->historyLines($entry, $history, $format, true, $label));
        }
        $switchNote = $switchTimelines !== [] ? ' ' . sprintf($this->t('%d on/off timeline(s).'), count($switchTimelines)) : '';
        // Sind alle Reihen Zähler, wäre „Minimum / Mittel / Maximum“ in der Kopfzeile falsch
        $values = count($rows) - $setpoints - $switches;
        if ($values === 0 && $setpoints > 0 && $timed !== []) {
            // Nur Sollwerte neben Zeitleisten anderer Geräte: eine Kopfzeile, die die Geräte zählt und die Sollwerte dazu
            // nennt. Zwei Kopfzeilen las ein Modell als „ein Sollwert“ (die erste Zeile nennt die Anzahl).
            $timeline = $this->timelineLines($timed, $filter);
            $timeline[0] .= ' ' . sprintf($this->t('%d setpoint(s) as timeline.'), $setpoints) . $switchNote;
            if ($this->chart !== null) {
                $this->chart += ['kind' => 'timeline', 'title' => $timeline[0], 'filter' => $filter];
                $this->chartBands($timed);
            }
            return ['text' => implode("\n", array_merge($timeline, $lines, $closing())), 'isError' => false];
        }
        if ($values === 0 && $setpoints > 0) {
            // Nur Sollwerte (Thermostat ohne Ist-Temperatur und Ventil): „Verlauf von 0 Messwert(en): Minimum / Mittel /
            // Maximum“ über einer Zeitleiste las sich wie „nichts gefunden“. Im Diagramm eine Zeitleiste, kein Verlauf
            // ohne Reihen.
            $head = sprintf($this->t('Timeline of %d setpoint(s) (%s).'), $setpoints, $filter) . $switchNote;
            if ($this->chart !== null) {
                $this->chart += ['kind' => 'timeline', 'title' => $head, 'filter' => $filter];
            }
        } else {
            $head = $counted > 0 && $counted === $values
                ? sprintf($this->t('Increase of %d counted value(s) (%s), per %s.'), $counted, $filter, $this->t($per))
                : sprintf($this->t('History of %d measured value(s) (%s), per %s: minimum / average / maximum.'), $values, $filter, $this->t($per));
            // Die Sollwerte stehen als Zeitleiste dazwischen; die erste Zeile nennt auch ihre Anzahl
            if ($setpoints > 0) {
                $head .= ' ' . sprintf($this->t('%d setpoint(s) as timeline.'), $setpoints);
            }
            $head .= $switchNote;
            $this->historyChart($head, $per, $filter);
        }
        $lines = array_merge([$head], $lines);
        if ($timed !== []) {
            $lines = array_merge($lines, $this->timelineLines($timed, $filter));
            $this->chartBands($timed);
        }
        return ['text' => implode("\n", array_merge($lines, $closing())), 'isError' => false];
    }

    private function consumption(array $matches, array $bounds, string $filter, bool $wholeHouse = false, int $chartLevel = 1): array
    {
        // Ein Zähler zählt nie in einer Gerätesumme, er hat seine eigene Zeile (B82)
        $meters = array_values(array_filter($matches, static fn (array $entry): bool => $entry['Type'] === 'meter'));
        $matches = self::firstPerVariable(array_values(array_filter($matches, static fn (array $entry): bool => $entry['Type'] !== 'meter')), 'energy');
        $metered = array_values(array_filter($matches, static fn (array $entry): bool => isset($entry['roles']['energy'])));
        // Wärme zählt nie in einer Stromsumme (B83); ein Wärmezähler ohne Stromzähler steht nur mit seiner Wärme da
        $heatOnly = array_values(array_filter($matches, static fn (array $entry): bool => self::hasHeat($entry) && !isset($entry['roles']['energy'])));
        $balance = $wholeHouse ? $this->balance : [];
        if ($metered === [] && $heatOnly === [] && $balance === [] && $meters === []) {
            // Fürs ganze Haus gibt es keinen Verlauf. Haben Geräte einen, nennt die Absage den Weg dorthin, sonst riet das
            // Modell den Grund („wahrscheinlich nicht archiviert“).
            if ($wholeHouse && array_any($matches, fn (array $e): bool => self::isMeasured($e) || $this->isTimed($e))) {
                return $this->fail(sprintf($this->t('No energy is measured for the whole house (%s). For a history or a timeline give a room, a type or a name.'), $filter));
            }
            return $this->fail(sprintf($this->t('None of the matching devices measures energy (%s).'), $filter));
        }
        [$level, $from, $to] = $bounds;
        $tree = $meters === [] && !($wholeHouse && $this->hasMeters()) ? null : $this->meterTree('energy', function (array $entry) use ($level, $from, $to): float|string|null {
            $counter = $this->backend->counterSum($entry['roles']['energy'], $level, $from, $to);
            if ($counter !== null && !self::isEnergyUnit($counter['unit'])) {
                return sprintf($this->t('not an energy meter (unit %s)'), trim($counter['unit']));
            }
            return self::kilowattHours($counter) ?? $this->t('no history archived');
        });
        $kwhText = static fn (float $kwh): string => self::formatNumber($kwh) . ' kWh';
        $meterLines = $tree === null ? [] : array_values(array_filter(array_map(fn (array $meter): ?string => $this->meterLine($meter, $tree, $kwhText), $meters)));
        $total = 0.0;
        $withHistory = 0;
        $rows = [];
        // Ein Gerät mit Zähler und Zustand bekommt beides in einer Zeile: „wann war das Licht an?“ ist keine Frage nach
        // dem Verbrauch (Burkhard 13.10.2026). Fürs ganze Haus nicht, das wären zu viele Zeilen.
        $timed = $wholeHouse ? [] : $this->archivedTimelines(array_values(array_filter($matches, fn (array $e): bool => $this->isTimed($e))), $from, $to);
        $timeOf = [];
        foreach ($timed as $item) {
            $timeOf[self::cardKey($item['entry'])] = ', ' . $item['summary'] . ($item['sections'] === null ? '' : "\n" . $item['sections']);
        }
        $heat = ['devices' => 0, 'heat' => 0.0, 'electricity' => 0.0, 'complete' => true];
        $seenHeat = [];
        foreach ($metered as $entry) {
            $counter = $this->backend->counterSum($entry['roles']['energy'], $level, $from, $to);
            // Ein Wasser- oder Gaszähler ist kein Energiezähler; vorher stand er als kWh in der Summe.
            if ($counter !== null && !self::isEnergyUnit($counter['unit'])) {
                $rows[] = ['line' => $this->line($entry, sprintf($this->t('not an energy meter (unit %s)'), trim($counter['unit']))), 'value' => null];
                continue;
            }
            $kwh = self::kilowattHours($counter);
            if ($kwh === null) {
                $rows[] = ['line' => $this->line($entry, $this->t('no history archived')), 'value' => null];
                continue;
            }
            $total += $kwh;
            $withHistory++;
            $heatOf = $this->heatOf($entry, $level, $from, $to, $kwh, $seenHeat);
            if ($heatOf !== null && $heatOf['heat'] !== null) {
                $heat['devices']++;
                $heat['heat'] += $heatOf['heat'];
                $heat['electricity'] += $heatOf['electricity'] ?? 0.0;
                $heat['complete'] = $heat['complete'] && $heatOf['electricity'] !== null;
            }
            // Ein Block aus den Leistungen steht hinter dem Zähler, der dann „(meter)“ heißt, damit zwei Stromwerte als zwei
            // Messwege erkennbar sind
            $heatSuffix = match (true) {
                $heatOf === null           => '',
                $heatOf['block'] ?? false  => ' ' . $this->t('(meter)') . '; ' . $heatOf['text'],
                default                    => ', ' . $heatOf['text'],
            };
            $rows[] = ['line' => $this->line($entry, self::formatNumber($kwh) . ' kWh' . $heatSuffix) . ($timeOf[self::cardKey($entry)] ?? ''), 'value' => $kwh];
        }
        foreach ($heatOnly as $entry) {
            $heatOf = $this->heatOf($entry, $level, $from, $to, null, $seenHeat);
            if ($heatOf === null) {
                continue;
            }
            if ($heatOf['heat'] !== null) {
                $heat['devices']++;
                $heat['heat'] += $heatOf['heat'];
                $heat['electricity'] += $heatOf['electricity'] ?? 0.0;
                $heat['complete'] = $heat['complete'] && $heatOf['electricity'] !== null;
            }
            $rows[] = ['line' => $this->line($entry, $heatOf['text']) . ($timeOf[self::cardKey($entry)] ?? ''), 'value' => null];
        }
        $lines = $this->rankedLines($rows, $wholeHouse, static fn (float $kwh): string => self::formatNumber($kwh) . ' kWh');
        $unmetered = array_values(array_filter($timed, static fn (array $item): bool => !isset($item['entry']['roles']['energy']) && !self::hasHeat($item['entry'])));
        foreach ($unmetered as $item) {
            $lines[] = $this->line($item['entry'], $item['summary']);
            if ($item['sections'] !== null) {
                $lines[] = $item['sections'];
            }
        }
        $skipped = count($matches) - count($metered) - count($unmetered) - count($heatOnly);
        if ($skipped > 0) {
            $lines[] = sprintf($this->t('%d device(s) without energy meter were left out.'), $skipped);
        }
        // Mehrere Wärmezähler (Heizen und Warmwasser): die Arbeitszahl aller zusammen, gerechnet aus den Summen
        $heatLine = null;
        if ($heat['devices'] > 1) {
            $heatLine = $heat['complete'] && $heat['electricity'] > 0
                ? sprintf($this->t('Heat %s kWh from %s kWh electricity, performance factor %s (%d device(s) with heat measurement).'), self::formatNumber($heat['heat']), self::formatNumber($heat['electricity']), self::formatNumber($heat['heat'] / $heat['electricity']), $heat['devices'])
                : sprintf($this->t('Heat %s kWh (%d device(s) with heat measurement).'), self::formatNumber($heat['heat']), $heat['devices']);
        }
        $head = [sprintf($this->t('%s kWh consumed by %d of %d metered device(s) (%s).'), self::formatNumber($total), $withHistory, count($metered), $filter)];
        if ($metered === [] && $meters !== []) {
            // Nur Zähler: Einer kann den anderen enthalten, eine Summe wäre doppelt
            $head = [sprintf($this->t('%d meter(s) (%s). Meters are not added up, one can contain another.'), count($meters), $filter)];
        }
        if ($balance !== []) {
            $house = $this->houseConsumption($balance, $level, $from, $to, $filter);
            if (is_string($house)) {
                // Ein Teil der Bilanz fehlt: kein Hausverbrauch, die Geräte wie ohne Bilanz.
                $head = array_merge([$house], $metered === [] ? [] : $head);
            } else {
                $head = [sprintf($this->t('House consumption %s kWh (%s): %s kWh.'), self::formatNumber($house['total']), $filter, implode(', ', $house['parts']))];
                $shares = $this->selfSufficiency($house['values'], $house['total']);
                if ($shares !== null) {
                    $head[] = $shares;
                }
                $costs = $this->priceUnitMissing() ? $this->priceUnitText() : $this->costLine($from, $to);
                if ($costs !== null) {
                    $head[] = $costs;
                }
                $topLine = $tree === null ? null : $this->topLevelLine($tree, $house['total'], 'Of this, %s by %d meter(s) and %d device(s) at the top level, %s not metered.', $kwhText);
                if ($topLine !== null) {
                    $head[] = $topLine;
                } elseif ($metered !== []) {
                    $head[] = sprintf($this->t('Of this, %s kWh by %d of %d metered device(s), %s kWh not metered.'), self::formatNumber($total), $withHistory, count($metered), self::formatNumber(max(0.0, $house['total'] - $total)));
                }
                if ($this->chart !== null && !$this->chartByDevice) {
                    $this->houseChart($balance, $chartLevel, $from, $to, $head[0], $filter);
                }
            }
        }
        if ($this->chart !== null && ($this->chartByDevice || !$wholeHouse)) {
            // Mit Zählern (B82 Stufe c): ein einzelner Zähler zeigt, was unter ihm hängt, und den Rest; das Haus die oberste
            // Ebene. Sonst stünden Geräte unter einem Zähler und der Zähler selbst doppelt im Stapel.
            $entryOf = fn (int $index): array => $this->entries[$index];
            if ($tree !== null && $metered === [] && count($meters) === 1) {
                $meter = $meters[0];
                $own = $this->counterRows($meter['roles']['energy'], $chartLevel, $from, $to);
                $total = [];
                foreach ($own === null ? [] : $own['rows'] as $row) {
                    $total[$row['time']] = (float)self::kilowattHours(['sum' => $row['sum'], 'unit' => $own['unit']]);
                }
                $this->deviceChart(array_map($entryOf, $tree['children'][$meter['Index']] ?? []), $chartLevel, $from, $to, $head[0], $filter, [], $total);
            } elseif ($tree !== null && $wholeHouse) {
                $this->deviceChart(array_map($entryOf, $tree['top']), $chartLevel, $from, $to, $head[0], $filter, $balance);
            } else {
                $this->deviceChart($metered, $chartLevel, $from, $to, $head[0], $filter, $balance);
            }
        }
        return ['text' => implode("\n", array_merge($head, $heatLine === null ? [] : [$heatLine], $meterLines, $lines)), 'isError' => false];
    }

    /** Hat das Gerät eine Wärme über Zeiträume, aus einem Wärmezähler oder aus der Wärmeleistung (B83)? */
    private static function hasHeat(array $entry): bool
    {
        return isset($entry['roles']['heat']) || isset($entry['roles']['heatpower']);
    }

    /**
     * Wärme eines Geräts im Zeitraum und der Text dazu (B83). Ein Wärmezähler geht vor. Ohne ihn kommt die Wärme aus den
     * Stundenmitteln der Wärmeleistung, und mit einer Leistung am Gerät auch der Strom der Arbeitszahl: Ein Regler, der
     * seine Zähler erst um Mitternacht für den Vortag bucht, ergäbe gegen Wärme aus der Leistung sonst Unsinn (betreute
     * Anlage 21.10.2026: gestern 15.6 statt 6.9). Jede Variable zählt nur einmal ($seen).
     *
     * Mit „Wärme ist Umweltertrag“ ist die Wärme Ertrag + Strom des Zeitraums (nuc 26.10.2026: Arbeitszahl 3,5 statt 4,5);
     * ohne Strom gibt es dann keine Wärme, nur den Ertrag.
     *
     * @param array<int, true> $seen
     * @return null|array{text: string, heat: ?float, electricity: ?float} electricity = Strom der Arbeitszahl, null = keiner
     */
    private function heatOf(array $entry, int $level, int $from, int $to, ?float $electricityKwh, array &$seen): ?array
    {
        $counter = $entry['roles']['heat'] ?? 0;
        $output = $entry['roles']['heatpower'] ?? 0;
        $id = $counter > 0 ? $counter : $output;
        if ($id === 0 || isset($seen[$id])) {
            return null;
        }
        $seen[$id] = true;
        $yield = $entry['HeatIsYield'] ?? false;
        if ($counter > 0) {
            $heat = $this->heatKilowattHours($counter, $level, $from, $to);
            if (is_string($heat)) {
                return ['text' => sprintf($this->t('heat: %s'), $heat), 'heat' => null, 'electricity' => null];
            }
            if ($yield && $electricityKwh === null) {
                return ['text' => sprintf($this->t('environmental yield %s kWh, no electricity to add'), self::formatNumber($heat)), 'heat' => null, 'electricity' => null];
            }
            return $yield
                ? ['text' => $this->heatText($heat + $electricityKwh, $electricityKwh, false, false, $heat), 'heat' => $heat + $electricityKwh, 'electricity' => $electricityKwh]
                : ['text' => $this->heatText($heat, $electricityKwh, false, false), 'heat' => $heat, 'electricity' => $electricityKwh];
        }
        $heat = $this->powerKilowattHours($output, $from, $to);
        if ($heat === null) {
            return ['text' => sprintf($this->t('heat: %s'), $this->t('no history archived')), 'heat' => null, 'electricity' => null];
        }
        $power = isset($entry['roles']['power']) ? $this->powerKilowattHours($entry['roles']['power'], $from, $to) : null;
        $electricity = $power ?? $electricityKwh;
        if ($yield && $electricity === null) {
            return ['text' => sprintf($this->t('environmental yield %s kWh, no electricity to add'), self::formatNumber($heat)), 'heat' => null, 'electricity' => null];
        }
        $total = $yield ? $heat + $electricity : $heat;
        return ['text' => $this->heatText($total, $electricity, true, $power !== null, $yield ? $heat : null), 'heat' => $total, 'electricity' => $electricity,
            'block' => $power !== null && $power > 0];
    }

    /**
     * Energie aus den Stundenmitteln einer Leistung in kWh, die laufende Stunde bis jetzt; null = nicht archiviert oder
     * keine Leistungseinheit. Das Archiv mittelt zeitgewichtet und schreibt jede Stunde, auch ohne neuen Satz (an drei
     * Stunden gegen die Rohwerte nachgerechnet, 21.10.2026); Mittel × Dauer ist also die Fläche unter der Kurve.
     */
    private function powerKilowattHours(int $variableId, int $from, int $to): ?float
    {
        $history = $this->backend->history($variableId, 0, $from, $to);
        $factor = $history === null ? null : self::powerFactor($history['unit']);
        if ($factor === null) {
            return null;
        }
        $now = $this->backend->timestamp();
        $wattHours = 0.0;
        foreach ($history['rows'] as $row) {
            if ($row['time'] >= $from && ($to === 0 || $row['time'] < $to)) {
                $wattHours += $row['avg'] * $factor * max(0, min(3600, $now - $row['time'])) / 3600;
            }
        }
        return $wattHours / 1000;
    }

    /** Wärme eines Wärmezählers im Zeitraum in kWh, sonst der Grund als Text (B83). */
    private function heatKilowattHours(int $variableId, int $level, int $from, int $to): float|string
    {
        $counter = $this->backend->counterSum($variableId, $level, $from, $to);
        if ($counter !== null && !self::isEnergyUnit($counter['unit'])) {
            return sprintf($this->t('not an energy meter (unit %s)'), trim($counter['unit']));
        }
        return self::kilowattHours($counter) ?? $this->t('no history archived');
    }

    /**
     * „heat 409 kWh, performance factor 14.6“: die Arbeitszahl als Wärme ÷ Strom des Zeitraums, nie als Mittel von
     * Momentanwerten. Ohne Strom (kein Zähler oder 0 kWh, der Regler zählt etwa erst um Mitternacht) keine Arbeitszahl.
     * Kommen Wärme und Strom aus den Leistungen, steht der Strom mit im Text, im Muster der Kopfzeile („from power
     * values: heat 89 kWh from 12.5 kWh electricity, performance factor 7.1“): Stand dort nur die Arbeitszahl neben den
     * 6 kWh des Zählers, rechnete die Claude-App 89 ÷ 6 = 14.8 und hielt den Zähler für gerundet (Hardcopy 21.10.2026).
     */
    private function heatText(float $heatKwh, ?float $electricityKwh, bool $fromOutput, bool $fromPower, ?float $yieldKwh = null): string
    {
        // Ist die Wärme aus dem Umweltertrag gerechnet, steht der Ertrag dahinter, damit der Wert an der Anlage wiederzufinden ist
        $yield = $yieldKwh === null ? '' : sprintf($this->t(' (environmental yield %s kWh plus electricity)'), self::formatNumber($yieldKwh));
        if ($fromPower && $electricityKwh !== null && $electricityKwh > 0) {
            return sprintf($this->t('from power values: heat %s kWh from %s kWh electricity, performance factor %s'), self::formatNumber($heatKwh), self::formatNumber($electricityKwh), self::formatNumber($heatKwh / $electricityKwh)) . $yield;
        }
        $text = sprintf($this->t($fromOutput ? 'heat %s kWh from heat output' : 'heat %s kWh'), self::formatNumber($heatKwh));
        if ($electricityKwh !== null && $electricityKwh > 0) {
            $text .= sprintf($this->t(', performance factor %s'), self::formatNumber($heatKwh / $electricityKwh));
        }
        return $text . $yield;
    }

    /**
     * Zeilen mit „Wärme ist Umweltertrag“, aber ohne Stromzähler und ohne Leistung: Ihnen fehlt der Strom, der zur Wärme
     * gehört (Selbsttest).
     *
     * @param list<array<string, mixed>> $rows Zeilen der Property Devices
     * @return list<int> Stellen in $rows
     */
    public static function yieldWithoutElectricity(array $rows): array
    {
        $found = [];
        foreach ($rows as $index => $row) {
            $roles = self::rolesOf($row);
            if (($row['HeatIsYield'] ?? false) === true && (isset($roles['heat']) || isset($roles['heatpower'])) && !isset($roles['energy']) && !isset($roles['power'])) {
                $found[] = $index;
            }
        }
        return $found;
    }

    /** So viele verschiedene Temperaturen oder Feuchten hat ein Raum höchstens als Klima; darüber fragt der Selbsttest nach. */
    public const ROOM_CLIMATE_MAX = 3;

    /**
     * Räume mit mehr Temperaturen oder Feuchten, als ein Raum als Klima hat (Selbsttest). Die Typen temperature und
     * humidity meinen das Klima des Raums; die Temperatur eines Geräts oder einer Anlage (Vorlauf, Speicher, Kühltruhe)
     * gehört zu measurement. Gezählt wird, was find() bei type=temperature liefert, also auch die Ist-Temperatur eines
     * Thermostats, jede Variable einmal. Ein Raum, dessen Klima die Raumliste nennt, fällt nicht auf: Dort zählt ohnehin
     * nur die genannte Variable.
     *
     * @param list<array<string, mixed>> $rows Zeilen der Property Devices
     * @return list<array{room: string, type: string, count: int}> Raum in der ersten Schreibweise
     */
    public static function crowdedClimate(array $rows, ?RoomIndex $rooms = null): array
    {
        $variables = [];
        $names = [];
        foreach ($rows as $row) {
            $room = self::normalize((string)($row['Room'] ?? ''));
            $state = self::rolesOf($row)['state'] ?? 0;
            $kind = self::climateKindOf($row);
            if ($room === '' || $state <= 0 || $kind === null || ($rooms !== null && $rooms->climateOf($room)[$kind] > 0)) {
                continue;
            }
            $names[$room] ??= trim((string)$row['Room']);
            $variables[$room][$kind][$state] = true;
        }
        $found = [];
        foreach ($variables as $room => $kinds) {
            foreach ($kinds as $kind => $ids) {
                if (count($ids) > self::ROOM_CLIMATE_MAX) {
                    $found[] = ['room' => $names[$room], 'type' => $kind, 'count' => count($ids)];
                }
            }
        }
        return $found;
    }

    /**
     * Stufe der Punkte bzw. Balken eines Diagramms: heute und gestern je Stunde, Jahre je Monat, sonst je Tag; ein
     * freier Zeitraum ($period leer) nach seiner Länge (bis 2 Tage je Stunde, bis 100 Tage je Tag).
     */
    private function chartLevel(string $period, int $from, int $to): int
    {
        if ($this->forceLevel !== null) {
            return $this->forceLevel;
        }
        if ($period === '') {
            $span = ($to === 0 ? $this->backend->timestamp() : $to) - $from;
            return $span <= 2 * 86400 ? 0 : ($span <= 100 * 86400 ? 1 : 3);
        }
        return match ($period) {
            'today', 'yesterday'     => 0,
            'this_year', 'last_year' => 3,
            default                  => 1,
        };
    }

    /**
     * Hausverbrauch als Stapeldiagramm (Burkhard 12.10.2026): je Stunde, Tag oder Monat ein Balken aus Netz, PV direkt
     * (PV − Einspeisung − Batterie geladen) und Batterie (entladen), die Einspeisung darunter. Die Stapel ergeben
     * zusammen genau den Hausverbrauch der Bilanz: Lädt die Batterie aus dem Netz, ist PV direkt 0 und der Rest kommt
     * aus dem Netz (nuc 11.10.2026 14 Uhr). Die Werte gehen nur an die Seite, nicht ans Modell.
     *
     * @param array<string, int> $balance
     */
    private function houseChart(array $balance, int $level, int $from, int $to, string $title, string $filter): void
    {
        if ($this->chartCosts) {
            $this->costChart($level, $from, $to, $title, $filter);
            return;
        }
        $values = $this->balanceParts($balance, $level, $from, $to);
        if ($values === null) {
            return;
        }
        if ($this->chartPart !== '') {
            $key = self::PARTS[$this->chartPart];
            $name = $this->t(self::BALANCE_TERMS[$key][1]);
            [$per] = self::HISTORY_LEVELS[$level];
            $series = [['key' => $this->chartPart, 'name' => $name, 'values' => array_map(static fn (array $parts): float => round($parts[$key] ?? 0.0, 3), array_values($values))]];
            // Mehrere Quellen dieses Teils (B82 Stufe c): eine Reihe je Quelle in Abstufungen der Farbe
            $sources = $this->sourceSeries($key, $level, $from, $to);
            if ($sources !== null && count($sources) > 1) {
                $series = [];
                foreach ($sources as $shade => $source) {
                    $series[] = ['key' => $this->chartPart, 'name' => $source['name'] === '' ? $name : $source['name'], 'source' => $source['name'], 'shade' => $shade,
                        'values' => array_map(static fn (int $time): float => round($source['values'][$time] ?? 0.0, 3), array_keys($values))];
                }
            }
            $this->chart = ['kind' => 'consumption', 'title' => $title, 'per' => $per, 'unit' => 'kWh', 'filter' => $filter, 'times' => array_keys($values),
                'series' => $series, 'labels' => ['per' => $this->t($per), 'total' => $name]];
            return;
        }
        $stacks = ['grid' => [], 'solar' => [], 'battery' => [], 'export' => []];
        foreach ($values as $parts) {
            $house = 0.0;
            foreach (self::BALANCE_TERMS as $key => [$sign]) {
                $house += $sign * ($parts[$key] ?? 0.0);
            }
            $house = max(0.0, $house);
            $solar = isset($balance['solar']) ? max(0.0, min($house, ($parts['solar'] ?? 0.0) - ($parts['export'] ?? 0.0) - ($parts['charge'] ?? 0.0))) : 0.0;
            $battery = isset($balance['discharge']) ? max(0.0, min($house - $solar, $parts['discharge'] ?? 0.0)) : 0.0;
            $export = $parts['export'] ?? 0.0;
            $stacks['grid'][] = round(max(0.0, $house - $solar - $battery), 3);
            $stacks['solar'][] = round($solar, 3);
            $stacks['battery'][] = round($battery, 3);
            $stacks['export'][] = $export > 0 ? -round($export, 3) : 0.0;
        }
        $present = ['grid' => true, 'solar' => isset($balance['solar']), 'battery' => isset($balance['discharge']), 'export' => isset($balance['export'])];
        $names = ['grid' => 'grid', 'solar' => 'solar (used directly)', 'battery' => 'battery', 'export' => 'grid export'];
        // Mehrere PV-Anlagen (B82 Stufe c): PV direkt je Anlage im Verhältnis ihres Ertrags im Abschnitt. Welche Anlage
        // einspeist oder die Batterie lädt, misst niemand.
        $solarSources = $present['solar'] ? $this->sourceSeries('solar', $level, $from, $to) : null;
        $series = [];
        foreach ($stacks as $key => $list) {
            if (!$present[$key]) {
                continue;
            }
            if ($key === 'solar' && $solarSources !== null && count($solarSources) > 1) {
                $times = array_keys($values);
                foreach ($solarSources as $shade => $source) {
                    $split = [];
                    foreach ($times as $i => $time) {
                        $all = array_sum(array_map(static fn (array $s): float => $s['values'][$time] ?? 0.0, $solarSources));
                        $split[] = $all > 0 ? round($list[$i] * ($source['values'][$time] ?? 0.0) / $all, 3) : 0.0;
                    }
                    $series[] = ['key' => 'solar', 'name' => $this->t($names['solar']) . ($source['name'] === '' ? '' : ' · ' . $source['name']), 'source' => $source['name'], 'shade' => $shade, 'values' => $split];
                }
                continue;
            }
            $series[] = ['key' => $key, 'name' => $this->t($names[$key]), 'values' => $list];
        }
        [$per] = self::HISTORY_LEVELS[$level];
        $this->chart = ['kind' => 'consumption', 'title' => $title, 'per' => $per, 'unit' => 'kWh', 'filter' => $filter,
            'times' => array_keys($values), 'series' => $series, 'labels' => ['per' => $this->t($per)]];
        $totals = [];
        foreach ($values as $parts) {
            foreach ($parts as $key => $kwh) {
                $totals[$key] = ($totals[$key] ?? 0.0) + $kwh;
            }
        }
        $rings = $this->shareRings($totals, 'kWh', self::hasBattery($balance));
        if ($rings !== []) {
            $this->chart['rings'] = $rings;
        }
        $this->chartParts = $values;
    }

    /** Hat die Bilanz eine Batterie (Zähler bzw. Leistung für Laden oder Entladen)? */
    private static function hasBattery(array $balance): bool
    {
        return isset($balance['charge']) || isset($balance['discharge']);
    }

    /**
     * Ringe für Autarkie und Eigenverbrauch (Anregung pitti, Forum t/144633, Burkhard 13.10.2026). Autarkie teilt den
     * Hausverbrauch in PV direkt (PV − Einspeisung − Batterie geladen, nicht unter 0), Batterie (entladen) und Netz,
     * Eigenverbrauch teilt die PV in direkt, in die Batterie geladen und eingespeist. Die Zahl in der Mitte rechnet
     * selfSufficiency(), damit Bild und Text des Modells übereinstimmen. Ein Ring fehlt, wenn sich seine Zahl nicht
     * rechnen lässt. Gilt für kWh über einen Zeitraum wie für W jetzt. Ohne Batterie in der Bilanz fehlt ihre Zeile, wie
     * im Stapel (Neustadt 15.10.2026: „Batterie 0 kWh“, der Marstek stand nur als Leistungssensor drin).
     *
     * @param array<string, float> $values Teile der Bilanz je Schlüssel
     * @return list<array<string, mixed>>
     */
    private function shareRings(array $values, string $unit, bool $battery = true): array
    {
        $rings = $this->buildShareRings($values, $unit);
        if (!$battery) {
            foreach ($rings as &$ring) {
                $ring['parts'] = array_values(array_filter($ring['parts'], static fn (array $part): bool => $part['key'] !== 'battery'));
            }
            unset($ring);
        }
        return $rings;
    }

    /**
     * @param array<string, float> $values
     * @return list<array<string, mixed>>
     */
    private function buildShareRings(array $values, string $unit): array
    {
        $house = 0.0;
        foreach (self::BALANCE_TERMS as $key => [$sign]) {
            $house += $sign * ($values[$key] ?? 0.0);
        }
        $house = max(0.0, $house);
        $shares = $this->shares($values, $house);
        $solar = $values['solar'] ?? 0.0;
        $export = $values['export'] ?? 0.0;
        $direct = max(0.0, $solar - $export - ($values['charge'] ?? 0.0));
        $rings = [];
        if ($shares['autarky'] !== null) {
            $battery = min(max(0.0, $house - $direct), $values['discharge'] ?? 0.0);
            $rings[] = ['key' => 'autarky', 'title' => $this->t('Self-sufficiency'), 'label' => $this->t('Self-sufficiency'),
                'share' => $shares['autarky'], 'unit' => $unit, 'total' => round($house, 3), 'parts' => [
                    ['key' => 'solar', 'name' => $this->t('solar (used directly)'), 'value' => round(min($house, $direct), 3)],
                    ['key' => 'battery', 'name' => $this->t('battery'), 'value' => round($battery, 3)],
                    ['key' => 'grid', 'name' => $this->t('grid'), 'value' => round($values['import'] ?? 0.0, 3)],
                ]];
        }
        if ($shares['solar'] !== null) {
            $rings[] = ['key' => 'self_use', 'title' => $this->t('Self-consumption'), 'label' => $this->t('Self-consumption'),
                'share' => $shares['solar'], 'unit' => $unit, 'total' => round($solar, 3), 'parts' => [
                    ['key' => 'solar', 'name' => $this->t('solar (used directly)'), 'value' => round($direct, 3)],
                    ['key' => 'battery', 'name' => $this->t('battery'), 'value' => round(max(0.0, $solar - $export - $direct), 3)],
                    ['key' => 'export', 'name' => $this->t('grid export'), 'value' => round($export, 3)],
                ]];
        }
        return $rings;
    }

    /**
     * Teile der Energiebilanz je Stunde, Tag oder Monat in kWh, aufsteigend nach Zeit; null, wenn ein Zähler keinen
     * Verlauf hat.
     *
     * @param array<string, int> $balance
     * @return null|array<int, array<string, float>>
     */
    private function balanceParts(array $balance, int $level, int $from, int $to): ?array
    {
        $values = [];
        foreach (array_keys(self::BALANCE_TERMS) as $key) {
            if (!isset($balance[$key])) {
                continue;
            }
            // Mehrere Quellen einer Art (B82 Stufe b) zählen je Abschnitt zusammen
            foreach ($this->balanceVars[$key] ?? [['variable' => $balance[$key]]] as $counter) {
                $series = $this->counterRows($counter['variable'], $level, $from, $to);
                if ($series === null) {
                    return null;
                }
                foreach ($series['rows'] as $row) {
                    $values[$row['time']][$key] = ($values[$row['time']][$key] ?? 0.0) + (float)self::kilowattHours(['sum' => $row['sum'], 'unit' => $series['unit']]);
                }
            }
        }
        ksort($values);
        return $values;
    }

    /**
     * Abschnitte eines Zählers wie counterSeries, aber jeder Zeitpunkt auf den Beginn seines Abschnitts gesetzt. Das erste
     * Aggregat trägt den Zeitpunkt des ersten Satzes (Hoymiles: Monat ab 14.09.2025 11:00 statt 01.09.), und mehrere
     * Zähler übereinander bekamen dann eigene Säulen (Hardcopy Burkhard 17.10.2026: 13 Monate, der September geteilt).
     *
     * @return null|array{rows: list<array{time: int, sum: float}>, unit: string}
     */
    private function counterRows(int $variableId, int $level, int $from, int $to): ?array
    {
        $series = $this->backend->counterSeries($variableId, $level, $from, $to);
        if ($series === null) {
            return null;
        }
        $rows = [];
        foreach ($series['rows'] as $row) {
            $time = self::sectionStart((int)$row['time'], $level);
            $rows[$time] = ['time' => $time, 'sum' => ($rows[$time]['sum'] ?? 0.0) + (float)$row['sum']];
        }
        ksort($rows);
        return ['rows' => array_values($rows), 'unit' => $series['unit']];
    }

    /** Art, Titel und Beschriftungen eines Verlaufsdiagramms (Messwerte und Leistung). */
    private function historyChart(string $title, string $per, string $filter): void
    {
        if ($this->chart !== null) {
            $this->chart += ['kind' => 'history', 'title' => $title, 'per' => $per, 'filter' => $filter,
                'labels' => ['minimum' => $this->t('minimum'), 'average' => $this->t('average'), 'maximum' => $this->t('maximum'), 'per' => $this->t($per), 'band' => $this->t('band from minimum to maximum')]];
        }
    }

    /**
     * Zeitleiste an/aus eines Klimageräts aus seiner Ein-Aus-Variable (B116), wie die eines Schalters. Im Diagramm ein
     * Band, das wie das des Sollwerts zum Gerät gehört.
     *
     * @param array<string, mixed> $timeline Zeitleiste der Variable aus timelineOf()
     * @return list<string>
     */
    private function switchLines(array $entry, string $label, array $timeline, bool $brief): array
    {
        if ($this->chart !== null && isset($timeline['band'])) {
            $this->chart['bands'][] = ['name' => $entry['Name'] . ' (' . $label . ')', 'extra' => true] + $timeline['band'];
        }
        $lines = [$this->line($entry, $label . ': ' . ($brief ? $timeline['brief'] : $timeline['summary']))];
        if (!$brief && $timeline['sections'] !== null && $this->chart === null) {
            $lines[] = $timeline['sections'];
        }
        return $lines;
    }

    /**
     * Verlauf des Sollwerts eines Thermostats als Zeitleiste aus den Rohwerten: wie lange welcher Wert galt und wann er
     * geändert wurde. Minimum, Mittel und Maximum taugen dafür nicht, ein Sonderwert (100 = „On“) verzöge sie. Sonderwerte
     * tragen den Text ihres Eintrags wie im Zustand. Im Diagramm ein Band.
     *
     * @return list<string>
     */
    private function setpointLines(array $entry, int $variable, string $label, int $from, int $to, bool $brief): array
    {
        $unit = $this->temperatureUnit($variable, (string)$entry['Type']);
        $range = $this->backend->setpointRange($variable);
        $caption = function (mixed $value) use ($variable, $unit, $range): string {
            if (!is_int($value) && !is_float($value)) {
                return (string)$value;
            }
            $text = self::formatNumber((float)$value) . ' ' . $unit;
            if (!self::outsideRange($range, (float)$value)) {
                return $text;
            }
            $special = $this->specialCaption($variable, (float)$value);
            return $special === null
                ? sprintf($this->t('%s (outside %s to %s)'), $text, self::formatNumber($range['min']), self::formatNumber($range['max']) . ' ' . $unit)
                : sprintf($this->t('“%s” (%s)'), $special, $text);
        };
        // Der Sollwert nennt wie ein fahrendes Gerät den Beginn des jetzigen Werts („seit“)
        $series = $this->backend->stateSeries($variable, $from, $to);
        // Farbe im Band nach dem Wert, der kälteste zuerst: Die Reihenfolge des Auftretens gäbe demselben Sollwert je nach
        // Tagesbeginn eine andere Farbe.
        $values = $series === null ? [] : array_values(array_unique(array_filter(array_merge([$series['start']], array_column($series['changes'], 1)), static fn (mixed $v): bool => is_int($v) || is_float($v))));
        sort($values);
        $labels = array_values(array_unique(array_map($caption, $values)));
        $timeline = $series === null ? null : $this->sectionsOf($entry, $variable, $series, $caption, $labels, null, true, $from, $to);
        if ($timeline === null) {
            return [$this->line($entry, $label . ': ' . $this->t('no history archived'))];
        }
        if ($this->chart !== null && isset($timeline['band'])) {
            // „extra“: Das Band gehört zum Thermostat und zählt wie seine Ventile nicht gegen die Grenze der Zeitleisten
            $this->chart['bands'][] = ['name' => $entry['Name'] . ' (' . $label . ')', 'extra' => true] + $timeline['band'];
        }
        $lines = [$this->line($entry, $label . ': ' . ($brief ? $timeline['brief'] : $timeline['summary']))];
        if (!$brief && $timeline['sections'] !== null && $this->chart === null) {
            $lines[] = $timeline['sections'];
        }
        return $lines;
    }

    /**
     * Zeilen eines als Zähler archivierten Messwerts: der Zuwachs im Zeitraum und je Abschnitt, Abschnitte ohne Zuwachs
     * fallen weg. Im Diagramm eine Reihe mit dem Zuwachs je Abschnitt.
     *
     * @param array{rows: list<array{time: int, sum: float}>, unit: string} $counter
     * @return list<string>
     */
    private function increaseLines(array $entry, array $counter, string $format, string $label): array
    {
        $unit = trim($counter['unit']);
        $suffix = $unit === '' ? '' : ' ' . $unit;
        $lines = [$this->line($entry, ($label === '' ? '' : $label . ': ') . sprintf($this->t('increase %s'), self::formatNumber(array_sum(array_column($counter['rows'], 'sum'))) . $suffix))];
        if ($this->chart !== null) {
            if ($counter['rows'] !== []) {
                $this->chart['series'][] = ['room' => $entry['Room'], 'name' => $entry['Name'] . ($label === '' ? '' : ' (' . $label . ')'), 'unit' => $unit,
                    'points' => array_map(static fn (array $row): array => [$row['time'], $row['sum'], $row['sum'], $row['sum']], $counter['rows'])];
            }
            return $lines;
        }
        foreach ($counter['rows'] as $row) {
            if (self::formatNumber($row['sum']) !== '0') {
                $lines[] = date($format, $row['time']) . ' ' . self::formatNumber($row['sum']);
            }
        }
        return $lines;
    }

    /**
     * Verlauf eines Ventils in Prozent seines Bereichs, wie valveOf() den Zustand rechnet (Homematic IP LEVEL 0 bis 1).
     *
     * @param null|array{rows: list<array<string, mixed>>, unit: string} $history
     * @return null|array{rows: list<array<string, mixed>>, unit: string}
     */
    private function valvePercent(?array $history, int $variable): ?array
    {
        if ($history === null) {
            return null;
        }
        $range = $this->backend->range($variable);
        if ($range !== null && $range['max'] > $range['min'] && ($range['min'] !== 0.0 || $range['max'] !== 100.0)) {
            $percent = static fn (float $value): float => ($value - $range['min']) / ($range['max'] - $range['min']) * 100;
            $history['rows'] = array_map(static fn (array $row): array => ['min' => $percent($row['min']), 'avg' => $percent($row['avg']), 'max' => $percent($row['max'])] + $row, $history['rows']);
            $history['unit'] = '%';
        }
        if (trim($history['unit']) === '') {
            $history['unit'] = '%';
        }
        return $history;
    }

    /**
     * Geräte ohne archivierten Zustand für eine Auslassung oder Absage: Name, aus mehreren Räumen mit Raum, und die
     * Variable, deren Archiv fehlt (Heizungsanalyse 15.11.2026: „5 Gerät(e) ohne archivierten Verlauf“ sagte nicht,
     * dass die Position des Antriebs gemeint war). Ein Fenster mit Kontakt und Antrieb nennt beide. Mit $role geht es um
     * genau diese Variable der Geräte (Ein-Aus-Variable eines Klimageräts), genannt mit $label.
     *
     * @param list<array<string, mixed>> $entries
     */
    private function unarchivedList(array $entries, ?string $role = null, string $label = ''): string
    {
        $oneRoom = count(array_unique(array_map(static fn (array $e): string => self::normalize((string)$e['Room']), $entries))) === 1;
        $items = [];
        foreach ($entries as $e) {
            $travel = $role === null && self::travelTimed($e['Type'], $e['roles']);
            $variables = $role === null ? [] : [$label . ' #' . $e['roles'][$role]];
            if ($role !== null) {
                $items[] = ($oneRoom ? $e['Name'] : $e['Name'] . ' (' . $e['Room'] . ')') . ': ' . implode(', ', $variables);
                continue;
            }
            if (!$travel && isset($e['roles']['state'])) {
                $variables[] = $this->t('state') . ' #' . $e['roles']['state'];
            } elseif (!$travel && isset($e['roles']['operation'])) {
                // Hausgerät ohne Steckdose: Sein Zustand ist der Betriebsstatus
                $variables[] = $this->t('state') . ' #' . $e['roles']['operation'];
            }
            // Neben einem Kontakt zählt die Position nur, wenn sie „offen“ und „geschlossen“ kennt: Sonst hülfe ihr Archiv nicht
            if ($travel || ($e['Type'] === 'window' && isset($e['roles']['level']) && $this->positionReadable($e))) {
                $variables[] = $this->t('position') . ' #' . $e['roles']['level'];
            }
            $items[] = ($oneRoom ? $e['Name'] : $e['Name'] . ' (' . $e['Room'] . ')') . ': ' . implode(', ', $variables);
        }
        $list = implode(', ', array_slice($items, 0, self::NOTE_NAMES_MAX));
        return count($items) > self::NOTE_NAMES_MAX ? sprintf($this->t('%s and %d more'), $list, count($items) - self::NOTE_NAMES_MAX) : $list;
    }

    /**
     * Zeilen eines Verlaufs: Minimum und Maximum über den ganzen Zeitraum mit Zeitpunkt, mit $table dazu die Werte je
     * Abschnitt. Mit Diagramm gehen die Werte an die Seite, nicht ans Modell.
     *
     * @param array<string, mixed> $entry Gerät oder eine Reihe des Hauses (Room, Name, Type)
     * @return list<string>
     */
    private function historyLines(array $entry, ?array $history, string $format, bool $table, string $label = '', bool $extra = false): array
    {
        // $label nennt den Teil des Geräts (Ist-Temperatur, Ventil); $extra: Die Reihe zählt im Diagramm nicht gegen HISTORY_MAX
        $prefix = $label === '' ? '' : $label . ': ';
        if ($history === null) {
            return [$this->line($entry, $prefix . $this->t('no history archived'))];
        }
        $unit = trim($history['unit']);
        $lines = [];
        if ($history['rows'] === []) {
            $lines[] = $this->line($entry, $prefix . ($unit === '' ? '-' : $unit));
            $lines[] = $this->t('no values in this period');
        } else {
            // Minimum und Maximum über den ganzen Zeitraum mit Zeitpunkt, damit das Modell nicht selbst in der
            // Tabelle sucht (Bedienungs-Blindtest 12.10.2026, Leitbild „Das Werkzeug zählt“). Bei gleichen
            // Werten zählt der erste.
            $low = $high = $history['rows'][0];
            foreach ($history['rows'] as $row) {
                $low = $row['min'] < $low['min'] ? $row : $low;
                $high = $row['max'] > $high['max'] ? $row : $high;
            }
            // Der Zeitpunkt aus MinTime/MaxTime der Aggregate (B84), sonst der Beginn des Abschnitts
            $when = static fn (array $row, string $key): string => isset($row[$key]) ? date('Y-m-d H:i', (int)$row[$key]) : date($format, $row['time']);
            $suffix = $unit === '' ? '' : ' ' . $unit;
            $lines[] = $this->line($entry, $prefix . sprintf(
                $this->t('minimum %s (%s), maximum %s (%s)'),
                self::formatNumber($low['min']) . $suffix,
                $when($low, 'minTime'),
                self::formatNumber($high['max']) . $suffix,
                $when($high, 'maxTime')
            ));
        }
        if ($this->chart !== null) {
            if ($history['rows'] !== []) {
                $this->chart['series'][] = ['room' => $entry['Room'], 'name' => $entry['Name'] . ($label === '' ? '' : ' (' . $label . ')'), 'unit' => $unit,
                    'points' => array_map(static fn (array $row): array => [$row['time'], $row['min'], $row['avg'], $row['max']], $history['rows'])] + ($extra ? ['extra' => true] : []);
            }
            return $lines;
        }
        if ($table) {
            foreach ($history['rows'] as $row) {
                $lines[] = date($format, $row['time']) . ' ' . self::formatNumber($row['min']) . ' / ' . self::formatNumber($row['avg']) . ' / ' . self::formatNumber($row['max']);
            }
        }
        return $lines;
    }

    /**
     * get_state mit type=power (B84, Wunsch Micha87 im Forum 17.10.2026: „min und max Werte der Leistung“): ohne Zeitraum
     * die Leistung jetzt, mit Zeitraum der Verlauf der Leistung. Fürs ganze Haus mit Energiebilanz die Hausleistung und
     * die Netzleistung, sonst die Geräte mit Leistung.
     *
     * @param null|array{0: int, 1: int, 2: int} $range
     * @return array{text: string, isError: bool}
     */
    private function powerState(array $matches, bool $wholeHouse, string $filter, ?array $range, string $rangeLabel, int $rangeLevel, string $period): array
    {
        $now = $range === null && ($period === '' || $period === self::NOW);
        $house = $wholeHouse && ($now ? $this->powerBalance !== [] : ($this->balance !== [] || $this->powerVars !== []));
        $matches = array_values(array_filter($matches, static fn (array $entry): bool => isset($entry['roles']['power'])));
        if ($matches === [] && !$house) {
            $this->problem = 'not_understood';
            return $this->fail(sprintf($this->t('None of the matching devices measures power (%s).'), $filter));
        }
        if ($now) {
            return $this->power($matches, $filter . ', period=' . self::NOW, $wholeHouse);
        }
        if ($range !== null) {
            [, $from, $to] = $range;
            return $this->powerHistory($matches, $rangeLevel, $from, $to, $filter . $rangeLabel, $house);
        }
        [, $from, $to] = self::periodBounds($period, $this->backend->timestamp());
        return $this->powerHistory($matches, $this->chartLevel($period, $from, $to), $from, $to, $filter . ', period=' . $period, $house);
    }

    /**
     * Verlauf der Leistung (B84): je Gerät Minimum und Maximum aus den Aggregaten der Leistung, wie beim Messwert, die
     * Tabelle nur bei einer Reihe. Fürs Haus die Hausleistung im Stundenmittel aus den Zählern der Bilanz (gleichzeitige
     * Spitzen mehrerer Sensoren liefert kein Aggregat; 15-Minuten-Aggregate scheiterten am nuc schon über 17 Tage an
     * „Zu viele Werte (>150000)“, der Spezialschalter ArchiveRecordLimit, Standard 50000) und die Netzleistung je Richtung mit dem Zeitpunkt der Rohwerte.
     *
     * @return array{text: string, isError: bool}
     */
    private function powerHistory(array $matches, int $level, int $from, int $to, string $filter, bool $house): array
    {
        [$per, $format] = self::HISTORY_LEVELS[$level];
        $series = [];
        // Die Hausleistung hält jede Stunde aller Zähler der Bilanz: sechs Jahre mit fünf Zählern brauchten 86 MB, eine
        // SymBox hat 64 MB (Review 18.10.2026, H1). Geprüft vor jeder Archivabfrage.
        $part = $this->chartPart;
        if ($house && $part === '' && $this->balance !== [] && $to - $from > self::HOUSE_POWER_DAYS * 86400) {
            return $this->fail(sprintf($this->t('The house power covers at most %d days (%s). Give a shorter period.'), self::HOUSE_POWER_DAYS, $filter));
        }
        if ($house && $part !== '') {
            // Nur die Sensoren dieses Teils (Claude-App 05.11.2026: PV-Leistung von heute), je Quelle eine Linie
            $sensors = $this->partPowerSensors($part);
            $title = sprintf($this->t('%s: power of %d source(s) (%s), per %s: minimum / average / maximum.'), $this->t(self::PART_TITLES[$part]), count($sensors), 'part=' . $part . ', ' . $filter, $this->t($per))
                . ' ' . $this->t('Minimum and maximum are instantaneous values.');
            foreach ($sensors as [$key, $variable]) {
                $series[] = $this->powerSeries($key, $variable, count($sensors) > 1, $level, $from, $to, self::PARTS[$part]);
            }
        } elseif ($house) {
            $title = sprintf($this->t('House power (%s), per %s: minimum / average / maximum.'), $filter, $this->t($per));
            if ($this->balance !== []) {
                $series[] = [['Room' => '', 'Name' => $this->t('house power (hourly mean)'), 'Type' => 'house'], $this->housePowerRows($level, $from, $to)];
            }
            foreach (['import', 'export'] as $key) {
                $variables = $this->powerVars[$key] ?? [];
                foreach ($variables as $variable) {
                    $series[] = $this->powerSeries($key, $variable, count($variables) > 1, $level, $from, $to);
                }
            }
        } else {
            // Teilen sich zwei Geräte eine Leistung (Messsteckdose und Gerät dahinter), zählt sie einmal, unter dem ersten.
            // Gezählt wird vor den Archivabfragen (Review 18.10.2026, M6: vorher 40 Abfragen und dann die Absage).
            $first = [];
            foreach ($matches as $entry) {
                $first[$entry['roles']['power']] ??= $entry;
            }
            if (count($first) > self::POWER_HISTORY_MAX) {
                return $this->fail(sprintf($this->t('Too many devices (%d) for a power history (%s). Give a room or a name, at most %d at a time.'), count($first), $filter, self::POWER_HISTORY_MAX));
            }
            foreach ($first as $variableId => $entry) {
                $series[] = [$entry, $this->historyRows($variableId, $level, $from, $to)];
            }
            $title = sprintf($this->t('Power of %d device(s) (%s), per %s: minimum / average / maximum.'), count($series), $filter, $this->t($per))
                . ' ' . $this->t('Minimum and maximum are instantaneous values.');
        }
        $this->historyChart($title, $per, $filter);
        $lines = [$title];
        foreach ($series as [$entry, $history]) {
            $lines = array_merge($lines, $this->historyLines($entry, $history, $format, count($series) === 1));
            if (($history['inconsistent'] ?? 0) > 0) {
                $lines[] = $this->inconsistentLine($history['inconsistent'], $history['inconsistentDays'] ?? []);
            }
        }
        return ['text' => implode("\n", $lines), 'isError' => false];
    }

    /**
     * Eine Linie aus einem Leistungssensor der Bilanz in kW. Minimum und Maximum einer Leistung sind Rohwerte (Max/Min der
     * Aggregate), die Hausleistung ein Stundenmittel. Ohne den Hinweis sagte ChatGPT auf „höchster 15-Minuten-Wert“ nur
     * „kann ich nicht“, obwohl kein Mittel über der Momentanspitze liegen kann (Micha87 t/144611 #47, 18.10.2026).
     *
     * @param array{variable: int, name: string, signed: ?bool, inverted: bool} $variable
     * @param null|string $only Teil der Bilanz, dessen Richtung gezeigt wird; null zeigt einen Sensor mit Vorzeichen ganz
     * @return array{0: array{Room: string, Name: string, Type: string}, 1: ?array}
     */
    private function powerSeries(string $key, array $variable, bool $named, int $level, int $from, int $to, ?string $only = null): array
    {
        [$signed, $inverted] = $this->signedOf($key, $variable);
        $split = $signed && $only !== null;
        $note = $this->t($signed && !$split ? '(export negative, instantaneous)' : '(instantaneous)');
        $label = $this->t(self::BALANCE_TERMS[$only ?? $key][1]) . ' ' . $note . ($named && $variable['name'] !== '' ? ' ' . $variable['name'] : '');
        $history = $this->historyRows($variable['variable'], $level, $from, $to);
        if ($history !== null && $split) {
            $history = self::directionHistory(self::kilowattHistory($history, $inverted), $only === $key);
            $inverted = false;
        }
        $type = match ($key) {
            'solar'               => 'solar',
            'discharge', 'charge' => 'battery',
            default               => 'grid',
        };
        return [['Room' => '', 'Name' => $label, 'Type' => $type], $history === null ? null : ($split ? $history : self::kilowattHistory($history, $inverted))];
    }

    /**
     * Nur eine Richtung eines Sensors mit Vorzeichen, positiv gezählt (Claude-App 08.11.2026: im Entlade-Diagramm standen
     * mittags −2,5 kW). Die Spitzen je Abschnitt bleiben exakt. Das Mittel ist bei einer Stunde mit beiden Richtungen der
     * Saldo und zählt nur für die Richtung, in die er zeigt; getrennt liefert es das Archiv nicht (an echten Sensoren 3
     * bis 6 von 69 Stunden). Ein auf 0 gekappter Wert hat keinen Zeitpunkt.
     */
    private static function directionHistory(array $history, bool $positive): array
    {
        $history['rows'] = array_map(static function (array $row) use ($positive): array {
            [$low, $lowTime, $high, $highTime] = $positive
                ? [$row['min'], $row['minTime'] ?? null, $row['max'], $row['maxTime'] ?? null]
                : [-$row['max'], $row['maxTime'] ?? null, -$row['min'], $row['minTime'] ?? null];
            return ['time' => $row['time'], 'min' => max(0.0, $low), 'avg' => max(0.0, $positive ? $row['avg'] : -$row['avg']), 'max' => max(0.0, $high)]
                + array_filter(['minTime' => $low >= 0 ? $lowTime : null, 'maxTime' => $high > 0 ? $highTime : null], static fn (?int $time): bool => $time !== null);
        }, $history['rows']);
        return $history;
    }

    /**
     * Die Leistungssensoren eines Teils der Bilanz. Ein Sensor mit Vorzeichen steht nur unter Bezug bzw. Entladen, misst
     * aber auch Einspeisung bzw. Laden und gehört deshalb zu beiden Teilen; powerSeries trennt die Richtung.
     *
     * @return list<array{0: string, 1: array{variable: int, name: string, signed: ?bool, inverted: bool}}>
     */
    private function partPowerSensors(string $part): array
    {
        $key = self::PARTS[$part];
        $sensors = array_map(static fn (array $variable): array => [$key, $variable], $this->powerVars[$key] ?? []);
        $from = array_search($key, self::SIGNED_POWER, true);
        if ($from !== false) {
            foreach ($this->powerVars[$from] ?? [] as $variable) {
                if ($this->signedOf($from, $variable)[0]) {
                    $sensors[] = [$from, $variable];
                }
            }
        }
        return $sensors;
    }

    /**
     * Hausleistung je Abschnitt aus den Zählern der Bilanz: je Stunde der Hausverbrauch in kWh, also das Stundenmittel in
     * kW, je Abschnitt Minimum, Mittel und Maximum mit der Stunde. Die laufende Stunde fehlt, ihr Mittel wäre zu niedrig.
     * Ebenso Stunden mit negativem Hausverbrauch: Dort passen die Zähler nicht zusammen (betreute Anlage, Oktober 2026: an
     * 15 Vormittagen zählte der Ladezähler der Batterie mehr, als PV und Netz lieferten), auf 0 gekappt wären sie eine
     * falsches Minimum. Ihre Anzahl steht in „inconsistent“.
     *
     * @return null|array{rows: list<array{time: int, min: float, avg: float, max: float, minTime: int, maxTime: int}>, unit: string, inconsistent: int}
     */
    private function housePowerRows(int $level, int $from, int $to): ?array
    {
        $parts = $this->balanceParts($this->balance, 0, $from, $to);
        if ($parts === null) {
            return null;
        }
        $now = $this->backend->timestamp();
        $sections = [];
        $inconsistent = 0;
        $days = [];
        foreach ($parts as $time => $part) {
            if ($time + 3600 > $now) {
                continue;
            }
            $value = 0.0;
            foreach (self::BALANCE_TERMS as $key => [$sign]) {
                $value += $sign * ($part[$key] ?? 0.0);
            }
            if ($value < 0) {
                $inconsistent++;
                $days[date('Y-m-d', $time)] = ($days[date('Y-m-d', $time)] ?? 0) + 1;
                continue;
            }
            $sections[self::sectionStart($time, $level)][] = [$time, $value];
        }
        $rows = [];
        foreach ($sections as $start => $hours) {
            $low = $high = $hours[0];
            foreach ($hours as $hour) {
                $low = $hour[1] < $low[1] ? $hour : $low;
                $high = $hour[1] > $high[1] ? $hour : $high;
            }
            $rows[] = ['time' => $start, 'min' => $low[1], 'avg' => array_sum(array_column($hours, 1)) / count($hours), 'max' => $high[1], 'minTime' => $low[0], 'maxTime' => $high[0]];
        }
        return ['rows' => $rows, 'unit' => 'kW', 'inconsistent' => $inconsistent, 'inconsistentDays' => $days];
    }

    /**
     * Hinweis auf Stunden mit negativem Hausverbrauch, mit den Tagen, an denen die meisten lagen (höchstens
     * INCONSISTENT_DAYS, bei Gleichstand der frühere). Dort kann der Anwender nachsehen, welcher Zähler springt
     * (Micha87 t/144611 #47: „42 Stunden ausgelassen“ ohne Hinweis, wo).
     *
     * @param array<string, int> $days Stunden je Tag (Y-m-d)
     */
    private function inconsistentLine(int $hours, array $days): string
    {
        uksort($days, static fn (string $a, string $b): int => [$days[$b], $a] <=> [$days[$a], $b]);
        $named = array_slice($days, 0, self::INCONSISTENT_DAYS, true);
        $list = implode(', ', array_map(static fn (string $day, int $count): string => sprintf('%s (%d h)', $day, $count), array_keys($named), $named));
        if (count($days) > count($named)) {
            $list .= ' ' . sprintf($this->t('and %d more day(s)'), count($days) - count($named));
        }
        return sprintf($this->t('%d hour(s) with inconsistent meters (house consumption below 0) left out: %s.'), $hours, $list);
    }

    /** Verlauf einer Netzleistung in kW (W und MW umgerechnet); umgekehrt gezählt mit gedrehtem Vorzeichen. */
    private static function kilowattHistory(array $history, bool $inverted): array
    {
        // Ohne Einheit gilt W wie überall (powerFactor); ein Sensor ohne Suffix kam sonst mit 2482 „kW“ (nuc 08.11.2026)
        $watts = self::powerFactor($history['unit']);
        $factor = $watts === null ? null : $watts / 1000;
        $sign = $inverted ? -1.0 : 1.0;
        $scale = ($factor ?? 1.0) * $sign;
        $history['rows'] = array_map(static function (array $row) use ($scale, $inverted): array {
            $min = $row['min'] * $scale;
            $max = $row['max'] * $scale;
            $out = ['time' => $row['time'], 'min' => $inverted ? $max : $min, 'avg' => $row['avg'] * $scale, 'max' => $inverted ? $min : $max];
            $minTime = $inverted ? ($row['maxTime'] ?? null) : ($row['minTime'] ?? null);
            $maxTime = $inverted ? ($row['minTime'] ?? null) : ($row['maxTime'] ?? null);
            return $out + array_filter(['minTime' => $minTime, 'maxTime' => $maxTime], static fn (?int $time): bool => $time !== null);
        }, $history['rows']);
        $history['unit'] = $factor === null ? $history['unit'] : 'kW';
        return $history;
    }

    /** Verlauf wie history, die Zeitpunkte auf den Beginn des Abschnitts gesetzt (wie counterRows). */
    private function historyRows(int $variableId, int $level, int $from, int $to): ?array
    {
        $history = $this->backend->history($variableId, $level, $from, $to);
        if ($history === null) {
            return null;
        }
        $rows = [];
        foreach ($history['rows'] as $row) {
            $row['time'] = self::sectionStart((int)$row['time'], $level);
            $rows[$row['time']] = $row;
        }
        ksort($rows);
        $history['rows'] = array_values($rows);
        return $history;
    }

    /**
     * Beginn des Abschnitts (Stunde, Tag, Woche ab Montag, Monat, Jahr) in der Zeitzone der Anlage. Die Stunde rechnet
     * mit dem Versatz zu UTC statt mit mktime(): Am Tag der Umstellung auf Winterzeit gibt es 02:00 zweimal, und mktime()
     * legte die zweite auf die erste (Review 18.10.2026).
     */
    private static function sectionStart(int $time, int $level): int
    {
        [$y, $m, $d, $w] = array_map('intval', explode(' ', date('Y n j N', $time)));
        return match ($level) {
            0       => $time - ($time + (int)date('Z', $time)) % 3600,
            1       => (int)mktime(0, 0, 0, $m, $d, $y),
            2       => (int)mktime(0, 0, 0, $m, $d - $w + 1, $y),
            3       => (int)mktime(0, 0, 0, $m, 1, $y),
            4       => (int)mktime(0, 0, 0, 1, 1, $y),
            default => $time,
        };
    }

    /**
     * kWh je Abschnitt für jede Quelle eines Teils der Bilanz (B82 Stufe c), Quellen mit gleichem Namen zusammen, in der
     * Reihenfolge der Liste; null, wenn ein Zähler keinen Verlauf hat.
     *
     * @return null|list<array{name: string, values: array<int, float>}>
     */
    private function sourceSeries(string $key, int $level, int $from, int $to): ?array
    {
        $sources = [];
        foreach ($this->balanceVars[$key] ?? [] as $counter) {
            $series = $this->counterRows($counter['variable'], $level, $from, $to);
            if ($series === null) {
                return null;
            }
            $name = (string)($counter['name'] ?? '');
            $sources[$name] ??= ['name' => $name, 'values' => []];
            foreach ($series['rows'] as $row) {
                $sources[$name]['values'][$row['time']] = ($sources[$name]['values'][$row['time']] ?? 0.0) + (float)self::kilowattHours(['sum' => $row['sum'], 'unit' => $series['unit']]);
            }
        }
        return array_values($sources);
    }

    /**
     * Verbrauch je Gerät als Stapeldiagramm (Burkhard 12.10.2026): die CHART_DEVICES größten Geräte über den Zeitraum mit
     * eigenem Stapel, der Rest als „übrige Geräte“. Mit Energiebilanz fürs ganze Haus dazu „nicht erfasst“ (Haus minus
     * Geräte je Zeitraum, nicht unter 0). Geräte ohne archivierten Zähler oder mit einem Zähler für Wasser oder Gas
     * fehlen im Diagramm, die Textzeilen nennen sie.
     *
     * Unter einem Zähler (B82 Stufe c) bekommt der Stapel statt der Bilanz den Zähler selbst als Ganzes ($total).
     *
     * @param list<array<string, mixed>> $metered
     * @param array<string, int> $balance leer = kein „nicht erfasst“
     * @param null|array<int, float> $total kWh je Abschnitt des Zählers darüber
     */
    private function deviceChart(array $metered, int $level, int $from, int $to, string $title, string $filter, array $balance, ?array $total = null): void
    {
        $devices = [];
        $times = [];
        foreach ($metered as $entry) {
            $series = $this->counterRows($entry['roles']['energy'], $level, $from, $to);
            if ($series === null || !self::isEnergyUnit($series['unit'])) {
                continue;
            }
            $values = [];
            foreach ($series['rows'] as $row) {
                $values[$row['time']] = (float)self::kilowattHours(['sum' => $row['sum'], 'unit' => $series['unit']]);
                $times[$row['time']] = true;
            }
            // Ein Zähler ohne Raum (Unterverteilung, Haushalt) nur mit Namen
            $devices[] = ['name' => ($entry['Room'] === '' ? '' : $entry['Room'] . ' · ') . $entry['Name'], 'values' => $values, 'total' => array_sum($values)];
        }
        // Die größten zuerst; bei Gleichstand bleibt die Reihenfolge der Liste
        usort($devices, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        $house = [];
        if ($total !== null) {
            $house = $total;
            foreach (array_keys($total) as $time) {
                $times[$time] = true;
            }
        } elseif ($balance !== []) {
            foreach ($this->balanceParts($balance, $level, $from, $to) ?? [] as $time => $parts) {
                $sum = 0.0;
                foreach (self::BALANCE_TERMS as $key => [$sign]) {
                    $sum += $sign * ($parts[$key] ?? 0.0);
                }
                $house[$time] = max(0.0, $sum);
                $times[$time] = true;
            }
        }
        ksort($times);
        $times = array_keys($times);
        $column = static fn (array $values): array => array_map(static fn (int $time): float => round($values[$time] ?? 0.0, 3), $times);
        $series = [];
        foreach (array_slice($devices, 0, self::CHART_DEVICES) as $device) {
            $series[] = ['key' => 'device', 'name' => $device['name'], 'values' => $column($device['values'])];
        }
        $rest = array_slice($devices, self::CHART_DEVICES);
        if ($rest !== []) {
            $other = [];
            foreach ($rest as $device) {
                foreach ($device['values'] as $time => $kwh) {
                    $other[$time] = ($other[$time] ?? 0.0) + $kwh;
                }
            }
            $series[] = ['key' => 'other', 'name' => $this->t('other devices'), 'values' => $column($other)];
        }
        if ($devices === []) {
            return;
        }
        if ($house !== []) {
            $unmetered = [];
            foreach ($house as $time => $kwh) {
                $unmetered[$time] = max(0.0, $kwh - array_sum(array_map(static fn (array $device): float => $device['values'][$time] ?? 0.0, $devices)));
            }
            $series[] = ['key' => 'unmetered', 'name' => $this->t('not metered'), 'values' => $column($unmetered)];
        }
        [$per] = self::HISTORY_LEVELS[$level];
        $this->chart = ['kind' => 'consumption', 'title' => $title, 'per' => $per, 'unit' => 'kWh', 'filter' => $filter,
            'times' => $times, 'series' => $series, 'labels' => ['per' => $this->t($per)]];
    }

    /**
     * Hausverbrauch aus der Energiebilanz, mit den Teilen in Worten. Fehlt einem Zähler der Verlauf
     * oder zählt er keine Energie, kommt die Zeile zurück, die das sagt.
     *
     * @param array<string, int> $balance
     * @return array{total: float, parts: list<string>, values: array<string, float>}|string
     */
    private function houseConsumption(array $balance, int $level, int $from, int $to, string $filter): array|string
    {
        $total = 0.0;
        $parts = [];
        $values = [];
        foreach (self::BALANCE_TERMS as $key => [$sign, $word]) {
            if (!isset($balance[$key])) {
                continue;
            }
            $kwh = 0.0;
            $named = [];
            $counters = $this->balanceVars[$key] ?? [['variable' => $balance[$key], 'name' => '']];
            foreach ($counters as $meter) {
                $counter = $this->backend->counterSum($meter['variable'], $level, $from, $to);
                if ($counter !== null && !self::isEnergyUnit($counter['unit'])) {
                    return sprintf($this->t('House consumption unknown (%s): %s is not an energy counter (unit %s).'), $filter, $this->t($word), trim($counter['unit']));
                }
                $part = self::kilowattHours($counter);
                if ($part === null) {
                    return sprintf($this->t('House consumption unknown (%s): no history archived for %s.'), $filter, $this->t($word));
                }
                $kwh += $part;
                if ($meter['name'] !== '') {
                    $named[$meter['name']] = ($named[$meter['name']] ?? 0.0) + $part;
                }
            }
            $total += $sign * $kwh;
            $values[$key] = $kwh;
            $parts[] = $this->partText($word, $kwh, $named, count($counters), static fn (float $v): string => self::formatNumber($v));
        }
        return ['total' => $total, 'parts' => $parts, 'values' => $values];
    }

    /**
     * Autarkie und Eigenverbrauch der PV wie im Energie-Dashboard von Home Assistant: Autarkie
     * = 1 − Netzbezug / Hausverbrauch (nur mit PV oder Batterie, sonst wäre sie immer 0 %),
     * Eigenverbrauch = (PV − Einspeisung) / PV. null, wenn sich keins von beiden rechnen lässt.
     *
     * @param array<string, float> $values kWh je Schlüssel der Bilanz
     */
    private function selfSufficiency(array $values, float $house): ?string
    {
        ['autarky' => $autarky, 'solar' => $solar] = $this->shares($values, $house);
        return match (true) {
            $autarky !== null && $solar !== null => sprintf($this->t('Self-sufficiency %d %%, self-consumed solar %d %%.'), $autarky, $solar),
            $autarky !== null                    => sprintf($this->t('Self-sufficiency %d %%.'), $autarky),
            $solar !== null                      => sprintf($this->t('Self-consumed solar %d %%.'), $solar),
            default                              => null,
        };
    }

    /**
     * Autarkie und Eigenverbrauch in ganzen Prozent, je null, wenn sie sich nicht rechnen lassen.
     *
     * @param array<string, float> $values
     * @return array{autarky: ?int, solar: ?int}
     */
    private function shares(array $values, float $house): array
    {
        $percent = static fn (float $share): int => (int)round(max(0.0, min(1.0, $share)) * 100);
        return [
            'autarky' => isset($values['import']) && (isset($values['solar']) || isset($values['discharge'])) && $house > 0
                ? $percent(1 - $values['import'] / $house) : null,
            'solar'   => isset($values['solar'], $values['export']) && $values['solar'] > 0
                ? $percent(($values['solar'] - $values['export']) / $values['solar']) : null,
        ];
    }

    /**
     * Gerätezeilen. Fürs ganze Haus nach Wert sortiert, die größten fünf, der Rest in einer Zeile
     * zusammengefasst; Zeilen ohne Wert (kein Verlauf, keine Leistung) stehen danach. Sonst in der
     * Reihenfolge der Liste.
     *
     * @param list<array{line: string, value: ?float}> $rows
     * @param callable(float): string $format
     * @return list<string>
     */
    private function rankedLines(array $rows, bool $wholeHouse, callable $format): array
    {
        if (!$wholeHouse) {
            return array_column($rows, 'line');
        }
        $measured = array_values(array_filter($rows, static fn (array $row): bool => $row['value'] !== null));
        $other = array_values(array_filter($rows, static fn (array $row): bool => $row['value'] === null));
        usort($measured, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        $lines = array_column(array_slice($measured, 0, self::TOP_DEVICES), 'line');
        $rest = array_slice($measured, self::TOP_DEVICES);
        if ($rest !== []) {
            $lines[] = sprintf($this->t('%d more device(s) together %s.'), count($rest), $format(array_sum(array_column($rest, 'value'))));
        }
        return array_merge($lines, array_column($other, 'line'));
    }

    /**
     * Leistung der passenden Geräte jetzt, in W; aufgebaut wie der Verbrauch. Fürs ganze Haus steht
     * davor die Hausleistung aus der Energiebilanz, die Geräte sind ein Teil davon.
     *
     * @param list<array<string, mixed>> $matches
     * @return array{text: string, isError: bool}
     */
    private function power(array $matches, string $filter, bool $wholeHouse): array
    {
        $meters = array_values(array_filter($matches, static fn (array $entry): bool => $entry['Type'] === 'meter'));
        $matches = self::firstPerVariable(array_values(array_filter($matches, static fn (array $entry): bool => $entry['Type'] !== 'meter')), 'power');
        $measured = array_values(array_filter($matches, static fn (array $entry): bool => isset($entry['roles']['power'])));
        $heatOnly = array_values(array_filter($matches, static fn (array $entry): bool => isset($entry['roles']['heatpower']) && !isset($entry['roles']['power'])));
        $balance = $wholeHouse ? $this->powerBalance : [];
        $tree = $meters === [] && !($wholeHouse && $this->hasMeters()) ? null : $this->meterTree('power', function (array $entry): float|string {
            $watts = $this->wattsOf($entry['roles']['power']);
            if (!is_array($watts)) {
                return $watts;
            }
            return $watts['unit'] === null ? sprintf($this->t('not available (variable %d is missing)'), $entry['roles']['power']) : sprintf($this->t('not a power value (unit %s)'), $watts['unit']);
        });
        $wattText = static fn (float $watts): string => self::formatWatts($watts) . ' W';
        $meterLines = $tree === null ? [] : array_values(array_filter(array_map(fn (array $meter): ?string => $this->meterLine($meter, $tree, $wattText), $meters)));
        if ($measured === [] && $heatOnly === [] && $balance === [] && $meterLines === []) {
            return $this->fail(sprintf($this->t('None of the matching devices measures power (%s).'), $filter));
        }
        $total = 0.0;
        $withValue = 0;
        $rows = [];
        foreach ($measured as $entry) {
            $watts = $this->wattsOf($entry['roles']['power']);
            if (is_array($watts)) {
                $rows[] = ['line' => $this->line($entry, $watts['unit'] === null
                    ? sprintf($this->t('not available (variable %d is missing)'), $entry['roles']['power'])
                    : sprintf($this->t('not a power value (unit %s)'), $watts['unit'])), 'value' => null];
                continue;
            }
            $total += $watts;
            $withValue++;
            $heat = isset($entry['roles']['heatpower']) ? ', ' . $this->heatPowerText($entry['roles']['heatpower'], $watts, $entry['HeatIsYield']) : '';
            $rows[] = ['line' => $this->line($entry, self::formatWatts($watts) . ' W' . $heat), 'value' => $watts];
        }
        foreach ($heatOnly as $entry) {
            $rows[] = ['line' => $this->line($entry, $this->heatPowerText($entry['roles']['heatpower'], null, $entry['HeatIsYield'])), 'value' => null];
        }
        $lines = $this->rankedLines($rows, $wholeHouse, static fn (float $watts): string => self::formatWatts($watts) . ' W');
        $skipped = count($matches) - count($measured) - count($heatOnly);
        if ($skipped > 0) {
            $lines[] = sprintf($this->t('%d device(s) without power measurement were left out.'), $skipped);
        }
        $head = [sprintf($this->t('%s W used by %d of %d device(s) with power measurement (%s).'), self::formatWatts($total), $withValue, count($measured), $filter)];
        if ($measured === [] && $meters !== []) {
            $head = [sprintf($this->t('%d meter(s) (%s). Meters are not added up, one can contain another.'), count($meters), $filter)];
        }
        if ($balance !== []) {
            $house = $this->housePower($balance, $filter);
            if (is_string($house)) {
                $head = array_merge([$house], $measured === [] ? [] : $head);
            } else {
                $head = [sprintf($this->t('House power %s W (%s): %s W.'), self::formatWatts(max(0.0, $house['total'])), $filter, implode(', ', $house['parts']))];
                $topLine = $tree === null ? null : $this->topLevelLine($tree, $house['total'], 'Of this, %s by %d meter(s) and %d device(s) at the top level, %s not metered.', $wattText);
                if ($topLine !== null) {
                    $head[] = $topLine;
                } elseif ($measured !== []) {
                    $head[] = sprintf($this->t('Of this, %s W by %d of %d device(s) with power measurement, %s W not metered.'), self::formatWatts($total), $withValue, count($measured), self::formatWatts(max(0.0, $house['total'] - $total)));
                }
            }
        }
        return ['text' => implode("\n", array_merge($head, $meterLines, $lines)), 'isError' => false];
    }

    /**
     * Hausleistung aus der Energiebilanz. Ein Netzsensor mit Vorzeichen ohne eigenes Einspeisefeld
     * zählt negativ als Einspeisung, ein Batteriesensor ohne eigenes Ladefeld negativ als Laden; mit
     * dem Haken „Vorzeichen umkehren“ (setInvertedPower) jeweils positiv.
     *
     * @param array<string, int> $balance
     * @return array{total: float, parts: list<string>}|string
     */
    private function housePower(array $balance, string $filter): array|string
    {
        $values = [];
        $named = [];
        $counts = [];
        foreach (self::BALANCE_TERMS as $key => [, $word]) {
            if (!isset($balance[$key])) {
                continue;
            }
            $values[$key] ??= 0.0;
            foreach ($this->powerVars[$key] ?? [['variable' => $balance[$key], 'name' => '', 'signed' => null, 'inverted' => false]] as $sensor) {
                $watts = $this->wattsOf($sensor['variable']);
                if (is_array($watts)) {
                    return $watts['unit'] === null
                        ? sprintf($this->t('House power unknown (%s): %s is not available.'), $filter, $this->t($word))
                        : sprintf($this->t('House power unknown (%s): %s is not a power value (unit %s).'), $filter, $this->t($word), $watts['unit']);
                }
                // Ein Sensor mit Vorzeichen ohne Gegenfeld: negativ zählt er als Einspeisung bzw. Laden
                [$signed, $inverted] = $this->signedOf($key, $sensor);
                $target = $key;
                if ($signed) {
                    $watts = $inverted ? -$watts : $watts;
                    if ($watts < 0) {
                        $target = self::SIGNED_POWER[$key];
                        $watts = -$watts;
                    }
                }
                $values[$target] = ($values[$target] ?? 0.0) + $watts;
                $counts[$target] = ($counts[$target] ?? 0) + 1;
                if ($sensor['name'] !== '') {
                    $named[$target][$sensor['name']] = ($named[$target][$sensor['name']] ?? 0.0) + $watts;
                }
            }
        }
        $total = 0.0;
        $parts = [];
        foreach (self::BALANCE_TERMS as $key => [$sign, $word]) {
            if (isset($values[$key])) {
                $total += $sign * $values[$key];
                $parts[] = $this->partText($word, $values[$key], $named[$key] ?? [], $counts[$key] ?? 0, static fn (float $v): string => self::formatWatts($v));
            }
        }
        return ['total' => $total, 'parts' => $parts, 'values' => $values];
    }

    /**
     * show_chart mit period=now fürs ganze Haus: Ringe aus den Leistungen der Bilanz, zuerst die Hausleistung aus PV,
     * Batterie (entladen) und Netz auf einer Skala in ganzen kW, dann Autarkie und Eigenverbrauch wie über einen
     * Zeitraum. Das Modell bekommt die Antwort von get_state und die Prozentzahlen.
     *
     * @return array{text: string, isError: bool, structuredContent?: array<string, mixed>}
     */
    private function powerRings(array $arguments): array
    {
        $state = $this->getState($arguments);
        $house = $this->housePower($this->powerBalance, '');
        if ($state['isError'] || is_string($house)) {
            return $state['isError'] ? $state : $this->fail((string)strtok($state['text'], "\n"));
        }
        $values = $house['values'];
        $total = max(0.0, $house['total']);
        $largest = max($total, $values['solar'] ?? 0.0, $values['discharge'] ?? 0.0, $values['import'] ?? 0.0);
        $rings = [['key' => 'power', 'title' => $this->t('Current power'), 'label' => $this->t('house'), 'unit' => 'W',
            'total' => round($total, 1), 'max' => max(1000.0, ceil($largest / 1000) * 1000), 'parts' => [
                // Kurze Namen wie in den Ringen Autarkie und Eigenverbrauch daneben (Layoutvergleich der Diagramme 13.10.2026)
                ['key' => 'solar', 'name' => $this->t('PV'), 'value' => round($values['solar'] ?? 0.0, 1)],
                ['key' => 'battery', 'name' => $this->t('battery'), 'value' => round($values['discharge'] ?? 0.0, 1)],
                ['key' => 'grid', 'name' => $this->t('grid'), 'value' => round($values['import'] ?? 0.0, 1)],
            ]]];
        $battery = self::hasBattery($this->powerBalance);
        if (!$battery) {
            $rings[0]['parts'] = array_values(array_filter($rings[0]['parts'], static fn (array $part): bool => $part['key'] !== 'battery'));
        }
        $rings = array_merge($rings, $this->shareRings($values, 'W', $battery));
        $lines = [$state['text']];
        $shares = $this->selfSufficiency($values, $total);
        if ($shares !== null) {
            $lines[] = $shares;
        }
        $lines[] = $this->t('The chart is shown in the chat.');
        return ['text' => implode("\n", $lines), 'isError' => false,
            'structuredContent' => ['kind' => 'rings', 'title' => (string)strtok($state['text'], "\n"), 'at' => $this->backend->timestamp(), 'rings' => $rings]];
    }

    /**
     * Leistung einer Variable in W. Bei einem Fehler die Einheit, die nicht passt, oder null, wenn
     * die Variable fehlt oder keine Zahl ist.
     *
     * @return float|array{unit: ?string}
     */
    private function wattsOf(int $variableId): float|array
    {
        $reading = $this->backend->read($variableId);
        if ($reading === null || (!is_int($reading['value']) && !is_float($reading['value']))) {
            return ['unit' => null];
        }
        $unit = trim($this->backend->unit($variableId));
        $factor = self::powerFactor($unit);
        return $factor === null ? ['unit' => $unit] : $reading['value'] * $factor;
    }

    /**
     * „heat 4188 W, COP 8.4“: Wärmeleistung und Leistungszahl von jetzt (B83). Die Leistungszahl schwankt mit Vorlauf und
     * Außentemperatur; über einen Zeitraum gilt die Arbeitszahl aus den Zählern.
     */
    private function heatPowerText(int $variableId, ?float $electricWatts, bool $yield = false): string
    {
        $heat = $this->wattsOf($variableId);
        if (is_array($heat)) {
            return sprintf($this->t('heat: %s'), $heat['unit'] === null
                ? sprintf($this->t('not available (variable %d is missing)'), $variableId)
                : sprintf($this->t('not a power value (unit %s)'), $heat['unit']));
        }
        // Ohne Wärme (Stand-by) keine Leistungszahl; mit Haken wäre der Stand-by-Strom sonst Wärme mit COP 1
        if ($heat <= 0) {
            return sprintf($this->t('heat %s W'), self::formatWatts(0.0));
        }
        // Umweltertrag: Wärme = Ertrag + Strom, ohne Strom nur der Ertrag
        if ($yield && $electricWatts === null) {
            return sprintf($this->t('environmental yield %s W, no electricity to add'), self::formatWatts($heat));
        }
        $text = sprintf($this->t('heat %s W'), self::formatWatts($yield ? $heat + $electricWatts : $heat));
        if ($electricWatts !== null && $electricWatts > 0) {
            $text .= sprintf($this->t(', COP %s'), self::formatNumber(($yield ? $heat + $electricWatts : $heat) / $electricWatts));
        }
        return $text . ($yield ? sprintf($this->t(' (environmental yield %s W plus electricity)'), self::formatWatts($heat)) : '');
    }

    /** Zählt eine Variable mit dieser Einheit Leistung (mW, W, kW, MW oder ohne Einheit)? */
    public static function isPowerUnit(string $unit): bool
    {
        return self::powerFactor($unit) !== null;
    }

    /**
     * Faktor einer Leistungseinheit zu W; ohne Einheit gilt W, null = keine Leistung. Die Vorsilbe zählt mit ihrer
     * Schreibweise: „m“ ist milli (Matter meldet mW), „M“ ist Mega; kilo als „k“ oder „K“.
     */
    private static function powerFactor(string $unit): ?float
    {
        $unit = trim($unit);
        if ($unit === '') {
            return 1.0;
        }
        return preg_match('/^([kKmM]?)[wW]$/', $unit, $m) === 1 ? self::prefixFactor($m[1]) : null;
    }

    /** Faktor einer Energieeinheit zu kWh; ohne Einheit gilt kWh, null = keine Energie. Vorsilben wie bei der Leistung. */
    private static function energyFactor(string $unit): ?float
    {
        $unit = trim($unit);
        if ($unit === '') {
            return 1.0;
        }
        return preg_match('/^([kKmM]?)[wW][hH]$/', $unit, $m) === 1 ? self::prefixFactor($m[1]) / 1000 : null;
    }

    private static function prefixFactor(string $prefix): float
    {
        return match ($prefix) {
            'm'      => 0.001,
            'k', 'K' => 1000.0,
            'M'      => 1000000.0,
            default  => 1.0,
        };
    }

    /** Leistung auf ganze W gerundet. */
    private static function formatWatts(float $watts): string
    {
        return (string)(int)round($watts);
    }

    /**
     * Aggregationsstufe und Grenzen eines Zeitraums in der Zeitzone der Anlage. Laufende Zeiträume
     * enden mit 0 („bis jetzt“), damit das Archiv den angefangenen Tag, die Woche usw. mitzählt.
     *
     * @return array{0: int, 1: int, 2: int} Stufe (1 Tag, 2 Woche, 3 Monat, 4 Jahr), Beginn, Ende
     */
    private static function periodBounds(string $period, int $now): array
    {
        $today = (int)strtotime('today', $now);
        $week = (int)strtotime('monday this week', $now);
        $month = (int)strtotime('first day of this month 00:00', $now);
        $year = (int)mktime(0, 0, 0, 1, 1, (int)date('Y', $now));
        return match ($period) {
            'today'      => [1, $today, 0],
            'yesterday'  => [1, (int)strtotime('-1 day', $today), $today - 1],
            'this_week'  => [2, $week, 0],
            'last_week'  => [2, (int)strtotime('-1 week', $week), $week - 1],
            'this_month' => [3, $month, 0],
            'last_month' => [3, (int)strtotime('first day of last month 00:00', $now), $month - 1],
            'this_year'  => [4, $year, 0],
            default      => [4, (int)mktime(0, 0, 0, 1, 1, (int)date('Y', $now) - 1), $year - 1],
        };
    }

    /** Zählt ein Zähler mit dieser Einheit Energie (mWh, Wh, kWh, MWh oder ohne Einheit)? */
    public static function isEnergyUnit(string $unit): bool
    {
        return self::energyFactor($unit) !== null;
    }

    /** Ein Tag als JJJJ-MM-TT, 0 Uhr in der Zeitzone der Anlage; null, wenn es kein gültiges Datum ist. */
    private static function parseDay(string $text): ?int
    {
        $day = DateTime::createFromFormat('!Y-m-d', $text);
        return $day === false || $day->format('Y-m-d') !== $text ? null : $day->getTimestamp();
    }

    /**
     * Tag oder Tag mit Uhrzeit (JJJJ-MM-TT, JJJJ-MM-TT HH:MM, auch mit T und Sekunden). Mit Uhrzeit auf die ganze Stunde:
     * ein Beginn abgerundet, ein Ende ($end) aufgerundet; 24:00 ist der nächste Tag. null, wenn es nichts davon ist.
     *
     * @return null|array{time: int, hourly: bool}
     */
    private static function parseMoment(string $text, bool $end): ?array
    {
        if (preg_match('/^(\d{4}-\d\d-\d\d)(?:[ T](\d\d?):(\d\d)(?::\d\d)?)?$/', $text, $m) !== 1) {
            return null;
        }
        $day = self::parseDay($m[1]);
        if ($day === null) {
            return null;
        }
        if (!isset($m[2])) {
            return ['time' => $day, 'hourly' => false];
        }
        $hour = (int)$m[2];
        $minute = (int)$m[3];
        if ($minute > 59 || $hour > 24 || ($hour === 24 && $minute > 0)) {
            return null;
        }
        if ($end && $minute > 0) {
            $hour++;
        }
        // Über mktime, damit die Umstellung auf Sommer- oder Winterzeit stimmt
        return ['time' => (int)mktime($hour, 0, 0, (int)date('n', $day), (int)date('j', $day), (int)date('Y', $day)), 'hourly' => true];
    }

    /**
     * Stufe und Grenzen eines freien Zeitraums: ganze Jahre aus Jahreswerten, ganze Monate aus
     * Monatswerten, sonst Tage. Reicht er bis heute oder weiter, endet er mit 0 („bis jetzt“).
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function rangeBounds(int $first, int $last, int $now): array
    {
        $level = match (true) {
            date('m-d', $first) === '01-01' && date('m-d', $last) === '12-31' => 4,
            date('d', $first) === '01' && date('d', $last) === date('t', $last) => 3,
            default                                                            => 1,
        };
        $end = (int)strtotime('+1 day', $last) - 1;
        return [$level, $first, $end >= (int)strtotime('today', $now) ? 0 : $end];
    }

    /**
     * Zählersumme in kWh. Homematic zählt in Wh; ohne erkennbare Einheit gilt kWh.
     *
     * @param null|array{sum: float, unit: string} $counter
     */
    private static function kilowattHours(?array $counter): ?float
    {
        if ($counter === null) {
            return null;
        }
        return $counter['sum'] * (self::energyFactor($counter['unit']) ?? 1.0);
    }

    /**
     * Werkzeug „set_state“: schaltet oder stellt die passenden Geräte. Entweder ein Verb (on, off,
     * open, close) oder ein Wert (percent); on darf einen Wert über 0 begleiten. Geräte einer
     * Gruppe, die den Befehl nicht verstehen, werden ausgelassen; ein benanntes Gerät, das ihn
     * nicht versteht, ergibt eine Absage. Ein neues Feld (Uhrzeit, Sollwert, Farbe) kommt als
     * weitere Fähigkeit in abilitiesOf() und als weiterer Zweig hier dazu.
     *
     * @return array{text: string, isError: bool}
     */
    public function setState(array $arguments): array
    {
        $command = trim((string)($arguments['command'] ?? ''));
        $percent = $arguments['percent'] ?? null;
        $temperature = $arguments['temperature'] ?? null;
        $kelvin = $arguments['color_temperature'] ?? null;
        $color = $arguments['color'] ?? null;
        $volume = $arguments['volume'] ?? null;
        $volumeChange = $arguments['volume_change'] ?? null;
        $mute = $arguments['mute'] ?? null;
        if ($volume !== null && ((!is_int($volume) && !is_float($volume)) || $volume < 0 || $volume > 100)) {
            return $this->fail($this->t('Parameter "volume" must be a number from 0 to 100.'));
        }
        if ($volumeChange !== null && ((!is_int($volumeChange) && !is_float($volumeChange)) || $volumeChange < -100 || $volumeChange > 100 || round((float)$volumeChange) == 0)) {
            return $this->fail($this->t('Parameter "volume_change" must be a number from -100 to 100 other than 0.'));
        }
        if ($mute !== null && !is_bool($mute)) {
            return $this->fail($this->t('Parameter "mute" must be true or false.'));
        }
        // Lamellen gehen allein oder mit einer Fahrt („Rollladen zu, Lamellen auf 50 %“ in einem Aufruf, B122).
        $slats = $arguments['slats'] ?? null;
        if ($slats !== null && ((!is_int($slats) && !is_float($slats)) || $slats < 0 || $slats > 100)) {
            return $this->fail($this->t('Parameter "slats" must be a number from 0 to 100.'));
        }
        $others = array_diff_key($arguments, array_flip(['room', 'floor', 'type', 'name', 'slats', 'percent', 'command']));
        if ($slats !== null && (!in_array($command, ['', 'open', 'close'], true) || array_filter($others, static fn (mixed $v): bool => $v !== null) !== [])) {
            return $this->fail($this->t('Nothing was changed. Give slats alone or with percent, open or close.'));
        }
        $sound = array_filter([$volume, $volumeChange, $mute], static fn (mixed $v): bool => $v !== null);
        // Lautstärke darf mit play, pause oder stop kommen: spart dem Sprachmodell eine Runde (Leitbild „schnell vor
        // günstig“, Bedienungs-Blindtest 12.10.2026). Stumm bleibt allein.
        $withPlayback = $sound !== [] && $mute === null && in_array($command, ['play', 'pause', 'stop'], true);
        if ($sound !== [] && (count($sound) > 1 || ($command !== '' && !$withPlayback) || $percent !== null || $temperature !== null || $kelvin !== null || $color !== null)) {
            return $this->fail($this->t('Nothing was changed. Give volume or volume_change alone or with command play, pause or stop, and mute alone.'));
        }
        // Auswahl per Name: Betriebsart und Lüfterstufe, ein Weg für beide (runOption).
        $mode = $arguments['mode'] ?? null;
        $fanSpeed = $arguments['fan_speed'] ?? null;
        foreach (['mode' => $mode, 'fan_speed' => $fanSpeed] as $field => $value) {
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                return $this->fail(sprintf($this->t('Parameter "%s" must be the name of an entry.'), $field));
            }
        }
        $choice = array_filter([$mode, $fanSpeed], static fn (mixed $v): bool => $v !== null);
        $humidity = $arguments['humidity'] ?? null;
        if ($humidity !== null && ((!is_int($humidity) && !is_float($humidity)) || $humidity < 0 || $humidity > 100)) {
            return $this->fail($this->t('Parameter "humidity" must be a number from 0 to 100.'));
        }
        if ($humidity !== null && ($command !== '' || $percent !== null || $temperature !== null || $kelvin !== null || $color !== null || $sound !== [] || $choice !== [])) {
            return $this->fail($this->t('Nothing was changed. Give humidity alone, without command, percent or temperature.'));
        }
        if ($choice !== [] && (count($choice) > 1 || $command !== '' || $percent !== null || $temperature !== null || $kelvin !== null || $color !== null || $sound !== [])) {
            return $this->fail($this->t('Nothing was changed. Give mode or fan_speed alone, without another field.'));
        }
        if ($color !== null) {
            $key = DeviceIndex::normalize((string)$color);
            $key = self::COLOR_WORDS[$key] ?? $key;
            if (!isset(self::COLORS[$key])) {
                return $this->fail(sprintf($this->t('Unknown colour "%s". Allowed: %s.'), (string)$color, implode(', ', array_keys(self::COLORS))));
            }
            if ($command !== '' || $percent !== null || $temperature !== null || $kelvin !== null) {
                return $this->fail($this->t('Nothing was changed. Give color alone, without command, percent, temperature or color_temperature.'));
            }
            $color = $key;
        }
        if ($kelvin !== null && ((!is_int($kelvin) && !is_float($kelvin)) || $kelvin < 1000 || $kelvin > 20000)) {
            return $this->fail($this->t('Parameter "color_temperature" must be a number in Kelvin from 1000 to 20000.'));
        }
        if ($kelvin !== null && ($command !== '' || $percent !== null || $temperature !== null)) {
            return $this->fail($this->t('Nothing was changed. Give color_temperature alone, without command, percent or temperature.'));
        }
        if ($temperature !== null && !is_int($temperature) && !is_float($temperature)) {
            return $this->fail($this->t('Parameter "temperature" must be a number in °C.'));
        }
        if ($temperature !== null && ($command !== '' || $percent !== null)) {
            return $this->fail($this->t('Nothing was changed. Give only one of command, percent and temperature.'));
        }
        if ($command !== '' && !in_array($command, self::COMMANDS, true)) {
            return $this->fail(sprintf($this->t('Unknown command "%s". Allowed: %s.'), $command, implode(', ', self::COMMANDS)));
        }
        if ($percent !== null && ((!is_int($percent) && !is_float($percent)) || $percent < 0 || $percent > 100)) {
            return $this->fail($this->t('Parameter "percent" must be a number from 0 to 100.'));
        }
        if ($command === '' && $percent === null && $temperature === null && $kelvin === null && $color === null && $sound === [] && $humidity === null && $choice === [] && $slats === null) {
            return $this->fail(sprintf($this->t('Nothing was changed: give a command (%s), a percent value or a temperature.'), implode(', ', self::COMMANDS)));
        }
        // open oder close mit einem Wert stellt den Öffnungsgrad: „halb runter“ kam von Qwen3 14B als close mit
        // 50 % (joga1_2000, t/144611 #63, 26.10.2026). Der Befehl wählt nur noch die Geräte, die ihn verstehen.
        // Ganz offen mit close und ganz zu mit open bleiben ein Widerspruch.
        $direction = '';
        if ($percent !== null && ($command === 'close' && (float)$percent < 100.0 || $command === 'open' && (float)$percent > 0.0)) {
            $direction = $command;
            $command = '';
        }
        // Nur „on“ verträgt einen Wert, und dann einen über 0: „an und 0 %“ wäre zugleich aus.
        if ($percent !== null && $command !== '' && ($command !== 'on' || (float)$percent <= 0.0)) {
            return $this->fail(sprintf($this->t('Nothing was changed: command "%s" and percent %s contradict each other. Give only one of them.'), $command, self::formatNumber((float)$percent)));
        }

        // „Weiter“ ohne Raum wie HassMediaUnpause: die Mediaplayer, die in der letzten Stunde per
        // Werkzeug pausiert wurden. Ohne Merker bleibt es bei der Absage ohne Auswahl.
        $selection = $command === 'play' ? $this->recentlyPaused($arguments) : null;
        $selection ??= $this->selectControllable($arguments);
        if (isset($selection['error'])) {
            return $this->fail($selection['error']);
        }
        $filter = $selection['filter'];
        $name = trim((string)($arguments['name'] ?? ''));
        $type = trim((string)($arguments['type'] ?? ''));

        // Was verlangt ist, heißt wie das Feld des Werkzeugs; so kann der Assistent es korrigieren.
        $ability = $slats !== null ? 'slats' : ($mode !== null ? 'mode' : ($fanSpeed !== null ? 'fan_speed' : ($mute !== null ? 'mute' : ($volumeChange !== null ? 'volume_change' : ($volume !== null ? 'volume' : ($color !== null ? 'color' : ($kelvin !== null ? 'color_temperature' : ($humidity !== null ? 'humidity' : ($temperature !== null ? 'temperature' : ($percent !== null ? 'percent' : $command))))))))));
        $understand = array_filter($selection['entries'], static fn (array $e): bool => in_array($ability, self::abilitiesOf($e), true) && (!$withPlayback || in_array($command, self::abilitiesOf($e), true))
            && ($direction === '' || in_array($direction, self::abilitiesOf($e), true)));
        // In Absagen der Befehl, sonst hieße es beim Licht „versteht percent nicht, versteht percent“
        $named = $direction !== '' && $slats === null ? $direction : $ability;
        // „an“ setzt einen Mediaplayer ohne schaltbares Ein/Aus nur mit type=media fort (B86); „Wintergarten an“ soll keine
        // Musik starten (Burkhard 18.10.2026, Review Frage 1).
        $resumeOnly = $command === 'on' && $type !== 'media' ? array_filter($understand, fn (array $e): bool => $this->pausesOnOff($e)) : [];
        $understand = array_diff_key($understand, $resumeOnly);
        // Ein Sonder-Sollwert nur mit type=thermostat oder Namen: „Musikzimmer aus“ meint das Licht, nicht die Heizung auf „Off“.
        $specialOnly = in_array($command, ['on', 'off'], true) && $type !== 'thermostat' && $name === ''
            ? array_filter($understand, static fn (array $e): bool => $e['Type'] === 'thermostat' && ($e['SpecialVia'] ?? []) !== [])
            : [];
        $understand = array_diff_key($understand, $specialOnly);
        // Ein Klimagerät mit Ein-Aus-Variable schaltet „on“ nur mit type=thermostat, Namen oder von seiner Karte ein:
        // „Büro an“ meint das Licht (B116). „off“ nimmt es wie bisher mit, so war es auch über den Modus. Absage und
        // Schlusszeilen nennen nur den Namen als Weg: type=thermostat mit Raum stellt auch einen Heizkörperthermostat
        // desselben Raums auf seinen Sonder-Sollwert „On“ (Code-Review 15.11.2026, Befund 1).
        $switchOnly = $command === 'on' && $type !== 'thermostat' && $name === '' && $this->onlyKey === null
            ? array_filter($understand, static fn (array $e): bool => $e['Type'] === 'thermostat' && isset($e['roles']['switch']))
            : [];
        $understand = array_diff_key($understand, $switchOnly);
        // Ein Hausgerät mit laufendem Programm schaltet „off“ nur mit Namen oder von der Karte aus: Die Steckdose aus wäre
        // ein Stromausfall mitten in der Wäsche, und „Keller aus“ meint das Licht (B117, Burkhard 25.11.2026).
        $runningOnly = $command === 'off' && $name === '' && $this->onlyKey === null
            ? array_filter($understand, fn (array $e): bool => $this->programRunning($e) === true)
            : [];
        $understand = array_diff_key($understand, $runningOnly);
        // „Alles zu, Lamellen auf die Hälfte“ meint auch die Rollläden ohne Lamellen: Sie fahren mit, eine Schlusszeile
        // nennt sie (Code-Review 28.12.2026, Befund 4). Kennt keiner Lamellen, bleibt es bei der Absage.
        $travelWord = $command !== '' ? $command : ($direction !== '' ? $direction : 'percent');
        $withoutSlats = $slats !== null && ($command !== '' || $percent !== null) && $understand !== []
            ? array_filter($selection['entries'], static fn (array $e): bool => $e['Type'] === 'blind' && !in_array('slats', self::abilitiesOf($e), true) && in_array($travelWord, self::abilitiesOf($e), true))
            : [];
        $skipped = count($selection['entries']) - count($understand) - count($withoutSlats) - count($specialOnly) - count($switchOnly) - count($runningOnly) + ($selection['windowsWithoutDrive'] ?? 0);
        if ($understand === [] && $resumeOnly !== []) {
            $this->problem = 'not_understood';
            return $this->fail(sprintf($this->t('Nothing was changed: "on" resumes a media player without power switch only with type=media (%s).'), $filter));
        }
        $namesOf = fn (array $entries, int $max = self::NOTE_NAMES_MAX): string => $this->nameList(array_map(static fn (array $e): array => [(string)$e['Name'], (string)$e['Room']], array_values($entries)), $max);
        if ($understand === [] && $runningOnly !== []) {
            $this->problem = 'not_understood';
            return $this->fail(sprintf($this->t('Nothing was changed: a program is running (%s). "off" switches such a device off only with its name.'), $namesOf($runningOnly, self::CLOSING_NAMES_MAX)));
        }
        // Vor der Absage zum Sonder-Sollwert: Stehen Klimagerät und Heizkörper im selben Raum, ist das Klimagerät gemeint
        if ($understand === [] && $switchOnly !== []) {
            $this->problem = 'not_understood';
            // name nimmt ein einziges Gerät: Bei mehreren sagt die Absage „je Gerät ein Aufruf“, und der Raum in Klammern
            // gehört nach room (Nachreview 15.11.2026, Befund 1).
            $rooms = count(array_unique(array_map(static fn (array $e): string => self::normalize((string)$e['Room']), $switchOnly)));
            // Stand kein Raum im Filter (floor=), nennt sie den Raum als Parameter: Ein Name ist oft nur im Raum eindeutig,
            // wie bei der Absage beim Verlauf (Nachreview von af87f1c, 25.11.2026, Befund 1).
            $room = $rooms === 1 && ($selection['room'] ?? '') === '' ? trim((string)array_values($switchOnly)[0]['Room']) : '';
            $text = match (true) {
                count($switchOnly) === 1 && $room !== '' => sprintf($this->t('Nothing was changed: "on" switches an air conditioner on only with its name (%s). Call again with room=%s and name: %s.'), $filter, $room, $namesOf($switchOnly)),
                count($switchOnly) === 1 => sprintf($this->t('Nothing was changed: "on" switches an air conditioner on only with its name (%s). Call again with name: %s.'), $filter, $namesOf($switchOnly)),
                $room !== ''             => sprintf($this->t('Nothing was changed: "on" switches an air conditioner on only with its name (%s). Make one call per device with room=%s and its name in name: %s.'), $filter, $room, $namesOf($switchOnly)),
                $rooms === 1             => sprintf($this->t('Nothing was changed: "on" switches an air conditioner on only with its name (%s). Make one call per device with its name in name: %s.'), $filter, $namesOf($switchOnly)),
                default                  => sprintf($this->t('Nothing was changed: "on" switches an air conditioner on only with its name (%s). Make one call per device with its name in name and the room in brackets in room: %s.'), $filter, $namesOf($switchOnly)),
            };
            return $this->fail($text);
        }
        if ($understand === [] && $specialOnly !== []) {
            $this->problem = 'not_understood';
            return $this->fail(sprintf($this->t('Nothing was changed: "%s" sets a thermostat to its special setpoint only with type=thermostat or its name (%s).'), $command, $filter));
        }
        if ($understand === []) {
            $this->problem = 'not_understood';
            $known = self::offeredAbilities($selection['entries']);
            $list = $known === [] ? $this->t('(none)') : implode(', ', $known);
            if ($name !== '') {
                $entry = $selection['entries'][0];
                $label = $entry['Name'] . ($entry['Room'] !== '' ? ' (' . $entry['Room'] . ')' : '');
                return $this->fail(sprintf($this->t('Nothing was changed: %s cannot do "%s". It understands: %s.'), $label, $named, $list));
            }
            return $this->fail(sprintf($this->t('Nothing was changed: no device matching %s understands "%s". They understand: %s.'), $filter, $named, $list));
        }
        // „Wohnzimmer auf 50 %“ meint Helligkeit oder Öffnung, nicht beides auf einmal. Rollläden und
        // Fenster zählen beide als Öffnungsgrad und dürfen zusammen gestellt werden.
        if ($percent !== null && $type === '' && $name === '') {
            $types = array_column($understand, 'Type');
            if (in_array('light', $types, true) && in_array('blind', $types, true)) {
                return $this->fail(sprintf($this->t('Nothing was changed: percent would set lights and blinds at once (%s). Give the type.'), $filter));
            }
            if (in_array('light', $types, true) && in_array('window', $types, true)) {
                return $this->fail(sprintf($this->t('Nothing was changed: percent would set lights and windows at once (%s). Give the type.'), $filter));
            }
        }

        $closing = $skipped > 0 ? [sprintf($this->t('%d device(s) of the selection do not understand "%s" and were left out.'), $skipped, $named)] : [];
        if ($skipped > 0) {
            $this->problem = 'left_out';
        }
        if ($specialOnly !== []) {
            // Neben einem ausgelassenen Klimagerät nur der Name: type=thermostat schaltete es mit ein (Nachreview
            // 15.11.2026, Befund 2).
            $closing[] = $switchOnly !== []
                ? sprintf($this->t('%d thermostat(s) left out: "%s" sets a special setpoint only with a name.'), count($specialOnly), $command)
                : sprintf($this->t('%d thermostat(s) left out: "%s" sets a special setpoint only with type=thermostat or a name.'), count($specialOnly), $command);
        }
        if ($switchOnly !== []) {
            $closing[] = sprintf($this->t('%d air conditioner(s) left out: "on" switches one on only with its name (%s).'), count($switchOnly), $namesOf($switchOnly, self::CLOSING_NAMES_MAX));
        }
        if ($runningOnly !== []) {
            $closing[] = sprintf($this->t('%d device(s) left out: a program is running (%s). "off" switches such a device off only with its name.'), count($runningOnly), $namesOf($runningOnly, self::CLOSING_NAMES_MAX));
        }
        // Sollwert, Betriebsart und Lüfterstufe schalten ein ausgeschaltetes Klimagerät nicht ein; die Antwort sagt es,
        // sonst läse ein Modell „auf Kühlen gestellt“ als „kühlt jetzt“ (B116).
        if (in_array($ability, ['temperature', 'mode', 'fan_speed'], true)) {
            $staysOff = array_filter($understand, fn (array $e): bool => $this->switchedOn($e) === false);
            if ($staysOff !== []) {
                $closing[] = sprintf($this->t('%d device(s) are switched off and stay off (%s). Switch one on with command=on and its name.'), count($staysOff), $namesOf($staysOff, self::CLOSING_NAMES_MAX));
            }
        }
        if ($color !== null) {
            $result = $this->runColor($understand, self::COLORS[$color]);
            $value = $this->t($color);
            $head = $result['pending'] > 0
                ? sprintf($this->t('%d of %d devices set to %s, %d not confirmed yet (%s).'), $result['reached'], $result['total'], $value, $result['pending'], $filter)
                : sprintf($this->t('%d of %d devices set to %s (%s).'), $result['reached'], $result['total'], $value, $filter);
            return $this->answer($head, $result, $closing);
        }
        if ($kelvin !== null) {
            return $this->setpointAnswer($this->runColorTemperature($understand, (float)$kelvin), $filter, $closing);
        }
        if ($choice !== []) {
            $result = $this->runOption($understand, $mode !== null ? 'mode' : 'fan', (string)($mode ?? $fanSpeed));
            $head = $result['pending'] > 0
                ? sprintf($this->t('%d of %d devices set to %s, %d not confirmed yet (%s).'), $result['reached'], $result['total'], $result['caption'], $result['pending'], $filter)
                : sprintf($this->t('%d of %d devices set to %s (%s).'), $result['reached'], $result['total'], $result['caption'], $filter);
            return $this->answer($head, $result, $closing);
        }
        if ($humidity !== null) {
            return $this->setpointAnswer($this->runSetpoint($understand, (float)$humidity), $filter, $closing);
        }
        if ($temperature !== null) {
            return $this->setpointAnswer($this->runSetpoint($understand, (float)$temperature), $filter, $closing);
        }
        if ($slats !== null) {
            $slatsWord = sprintf($this->t('slats %s'), self::formatNumber((float)$slats) . ' %');
            // Die Kopfzeile nennt die Lamellen nur, wenn sie für alle gezählten Geräte gelten
            $slatsPart = $withoutSlats === [] ? ', ' . $slatsWord : '';
            if ($withoutSlats !== []) {
                $closing[] = sprintf($this->t('%d blind(s) have no slats and were only moved: %s.'), count($withoutSlats), $namesOf($withoutSlats));
                $understand += $withoutSlats;
                ksort($understand);
            }
            if ($command !== '') {
                $result = $this->runLevel($understand, $command === 'open' ? 100.0 : 0.0, null, (float)$slats);
                return $this->switchAnswer($result, $this->t($command === 'open' ? 'open' : 'closed') . $slatsPart, $filter, $closing);
            }
            $result = $percent !== null ? $this->runLevel($understand, (float)$percent, null, (float)$slats) : $this->runSlats($understand, (float)$slats);
            $value = $percent !== null ? self::formatNumber((float)$percent) . ' %' . $slatsPart : $slatsWord;
            $head = $result['pending'] > 0
                ? sprintf($this->t('%d of %d devices set to %s, %d not confirmed yet (%s).'), $result['reached'], $result['total'], $value, $result['pending'], $filter)
                : sprintf($this->t('%d of %d devices set to %s (%s).'), $result['reached'], $result['total'], $value, $filter);
            return $this->answer($head, $result, $closing);
        }
        if ($percent !== null) {
            return $this->levelAnswer($this->runLevel($understand, (float)$percent), (float)$percent, $filter, $closing);
        }
        if ($mute !== null) {
            return $this->switchAnswer($this->runMute($understand, $mute), $this->t($mute ? 'muted' : 'unmuted'), $filter, $closing);
        }
        if ($withPlayback) {
            // Erst die Lautstärke, damit „leise an“ nicht kurz laut beginnt, dann der Befehl.
            $result = self::combineResults($this->runVolume($understand, $volume, $volumeChange), $this->runPlayback($understand, $command));
            $word = $this->t(['play' => 'playing back', 'pause' => 'paused', 'stop' => 'stopped'][$command]) . ($volume !== null
                ? ' ' . sprintf($this->t('at volume %s'), self::formatNumber(round((float)$volume)) . ' %')
                : ', ' . $this->t($volumeChange > 0 ? 'louder' : 'quieter'));
            return $this->switchAnswer($result, $word, $filter, $closing);
        }
        if ($volume !== null || $volumeChange !== null) {
            $word = $volume !== null
                ? sprintf($this->t('at volume %s'), self::formatNumber(round((float)$volume)) . ' %')
                : $this->t($volumeChange > 0 ? 'louder' : 'quieter');
            return $this->switchAnswer($this->runVolume($understand, $volume, $volumeChange), $word, $filter, $closing);
        }
        if ($command === 'stop') {
            // Rollläden halten an, Mediaplayer beenden die Wiedergabe; beides in einer Antwort.
            $media = array_filter($understand, static fn (array $e): bool => $e['Type'] === 'media');
            $moving = array_diff_key($understand, $media);
            $result = $moving === [] ? null : $this->runStop($moving);
            if ($media !== []) {
                $result = self::mergeResults($result, $this->runPlayback($media, 'stop'));
            }
            return $this->switchAnswer($result, $this->t('stopped'), $filter, $closing);
        }
        if (in_array($command, ['play', 'pause', 'next', 'previous'], true)) {
            $word = ['play' => 'playing back', 'pause' => 'paused', 'next' => 'at the next track', 'previous' => 'at the previous track'][$command];
            return $this->switchAnswer($this->runPlayback($understand, $command), $this->t($word), $filter, $closing);
        }
        if ($command === 'open' || $command === 'close') {
            // Ganz auf und ganz zu als Öffnungsgrad; welchen Rohwert das am Gerät meint, regelt die Richtungserkennung.
            $result = $this->runLevel($understand, $command === 'open' ? 100.0 : 0.0);
            return $this->switchAnswer($result, $this->t($command === 'open' ? 'open' : 'closed'), $filter, $closing);
        }
        // on und off: Geräte mit Schaltzustand werden geschaltet. Ein Licht, das nur eine Stufe
        // hat, geht auf 100 % bzw. 0 %.
        $on = $command === 'on';
        $word = $this->t($on ? 'on' : 'off');
        // Ein Mediaplayer ohne schaltbares Ein/Aus (Wahrheitswert mit Aktion) pausiert bzw. setzt fort (B86).
        $players = array_filter($understand, fn (array $e): bool => $this->pausesOnOff($e));
        $understand = array_diff_key($understand, $players);
        $result = $players === [] ? null : $this->runPlayback($players, $on ? 'play' : 'pause');
        if ($understand === []) {
            return $this->switchAnswer($result, $this->t($on ? 'playing back' : 'paused'), $filter, $closing);
        }
        // Ein Klimagerät geht über den Modus aus; seine Rolle „state“ ist die Ist-Temperatur (Burkhard 13.10.2026). Ein
        // Thermostat ohne Modus geht auf seinen Sonder-Sollwert „On“ bzw. „Off“ (Burkhard 26.10.2026).
        $climate = array_filter($understand, static fn (array $e): bool => $e['Type'] === 'thermostat');
        $understand = array_diff_key($understand, $climate);
        // Mit eigener Ein-Aus-Variable geht beides über sie, die Betriebsart bleibt (B116)
        $switched = array_filter($climate, static fn (array $e): bool => isset($e['roles']['switch']));
        $climate = array_diff_key($climate, $switched);
        if ($switched !== []) {
            $asSwitch = array_map(static fn (array $e): array => ['roles' => ['state' => $e['roles']['switch']], 'Invert' => false] + $e, $switched);
            $result = self::mergeResults($result, $this->runSwitch($asSwitch, $on));
        }
        $specials = array_filter($climate, static fn (array $e): bool => !isset($e['roles']['mode']));
        $climate = array_diff_key($climate, $specials);
        if ($specials !== []) {
            $special = $this->runSpecialSetpoint($specials, $command);
            if ($result === null && $climate === [] && $understand === []) {
                $head = $special['pending'] > 0
                    ? sprintf($this->t('%d of %d devices set to %s, %d not confirmed yet (%s).'), $special['reached'], $special['total'], $special['caption'], $special['pending'], $filter)
                    : sprintf($this->t('%d of %d devices set to %s (%s).'), $special['reached'], $special['total'], $special['caption'], $filter);
                return $this->answer($head, $special, $closing);
            }
            $result = self::mergeResults($result, $special);
        }
        $result = $climate === [] ? $result : self::mergeResults($result, $this->runOption($climate, 'mode', 'off'));
        $withState = array_filter($understand, static fn (array $e): bool => isset($e['roles']['state']));
        $levelOnly = array_diff_key($understand, $withState);
        if ($withState !== []) {
            $result = self::mergeResults($result, $this->runSwitch($withState, $on));
        }
        if ($levelOnly !== []) {
            // Ein Licht ohne Schalter mit Farbe (RGBW-Leiste) leuchtet mit Stufe 0 weiter, solange die
            // Farbe nicht schwarz ist; „aus“ setzt sie deshalb mit auf 0. Erst nach der Stufe: Das
            // IPS-868-Modul schreibt bei jedem Weißbefehl den alten Farbwert mit (nuc, 10.10.2026), ein
            // vorher gesendetes Schwarz wäre wieder weg. Steht die Stufe schon auf 0, geht sie nicht hinaus.
            $colored = [];
            if (!$on) {
                foreach ($levelOnly as $index => $entry) {
                    $rgb = isset($entry['roles']['color']) ? ($this->backend->read($entry['roles']['color'])['value'] ?? null) : null;
                    if (is_int($rgb) && $rgb !== 0 && $this->backend->hasAction($entry['roles']['color'])) {
                        $colored[$index] = $entry;
                    }
                }
            }
            $dark = array_filter($colored, fn (array $e): bool => ($this->backend->read($e['roles']['level'])['value'] ?? null) == 0);
            $withLevel = array_diff_key($levelOnly, $dark);
            if ($withLevel !== []) {
                $result = self::mergeResults($result, $this->runLevel($withLevel, $on ? 100.0 : 0.0, $word));
            }
            if ($colored !== []) {
                // Ein Farbbefehl, der sich nicht auslösen ließ, ist ein Fehlschlag (Code-Review 12.10.2026).
                $errors = [];
                foreach ($colored as $index => $entry) {
                    $error = $this->backend->request($entry['roles']['color'], 0);
                    if ($error !== null) {
                        $errors[$index] = $error;
                    }
                }
                $black = fn (array $e): bool => ($this->backend->read($e['roles']['color'])['value'] ?? null) === 0;
                $this->waitUntil(function () use ($colored, $errors, $black): bool {
                    foreach ($colored as $index => $entry) {
                        if (!isset($errors[$index]) && !$black($entry) && $this->backend->failure($entry['roles']['color']) === null) {
                            return false;
                        }
                    }
                    return true;
                });
                // Aus ist die Leiste erst, wenn Weißkanal und Farbe bestätigt sind: Eine Zeile „aus“ aus
                // runLevel gilt nur, solange die Farbe mitzieht, sonst ersetzt sie die Zeile der Farbe
                // (Code-Review 12.10.2026, vorher meldete „aus“ eine Leiste, die noch farbig leuchtete).
                $lines = ['lines' => [], 'total' => count($dark), 'reached' => 0, 'pending' => 0, 'failed' => 0];
                foreach ($colored as $index => $entry) {
                    $levelStatus = $result['status'][$index] ?? null;
                    if ($levelStatus !== null && $levelStatus !== 'reached') {
                        continue;
                    }
                    $error = $errors[$index] ?? $this->backend->failure($entry['roles']['color']);
                    $done = $error === null && $black($entry);
                    $status = $error !== null ? 'failed' : ($done ? 'reached' : 'pending');
                    $text = $this->stateOf($entry)['text'];
                    $line = $this->line($entry, match ($status) {
                        'failed'  => sprintf($this->t('failed: %s'), $error),
                        'reached' => $text,
                        default   => sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $text),
                    });
                    if ($levelStatus === 'reached') {
                        $result['reached']--;
                        $result[$status]++;
                        $result['status'][$index] = $status;
                        $result['lines'][$index] = $line;
                    } else {
                        $lines[$status]++;
                        $lines['status'][$index] = $status;
                        $lines['lines'][$index] = $line;
                    }
                }
                $result = $result === null ? $lines : self::mergeResults($result, $lines);
            }
        }
        return $this->switchAnswer($result, $word, $filter, $closing);
    }

    /**
     * Was ein Gerät versteht, in den Wörtern des Werkzeugs „set_state“: Verben und „percent“. Es
     * ergibt sich allein aus Typ und Fähigkeiten der Zeile; ob die Variable eine Aktion hat, zeigt
     * erst die Antwort. Ein Gerät mit „nur abfragen“ versteht nichts.
     *
     * @param array<string, mixed> $row Zeile der Freigabeliste
     * @return list<string>
     */
    public static function abilitiesOf(array $row): array
    {
        $type = (string)($row['Type'] ?? '');
        if (($row['ReadOnly'] ?? false) === true) {
            return [];
        }
        $roles = is_array($row['roles'] ?? null) ? $row['roles'] : self::rolesOf($row);
        // Rollläden und Fenster mit Antrieb fahren: ganz auf, ganz zu oder auf einen Öffnungsgrad.
        // Anhalten nur mit einem Stoppweg, den die Freigabeliste als „StopVia“ einträgt.
        if ($type === 'blind' || $type === 'window') {
            if (!isset($roles['level'])) {
                return [];
            }
            return array_merge(($row['StopVia'] ?? '') !== '' ? ['open', 'close', 'stop', 'percent'] : ['open', 'close', 'percent'], isset($roles['slats']) ? ['slats'] : []);
        }
        // Ein Thermostat stellt man auf eine Temperatur; ein Klimagerät hat dazu Modus und Lüfterstufe per Name
        // (B19). „off“ setzt dort den Modus „off“; „on“ gibt es nicht, Heizen, Kühlen und Auto wären alle möglich.
        // Ohne Modus gehen on und off auf die Sonder-Sollwerte „On“ und „Off“, die erst die Anlage kennt (SpecialVia).
        // Mit eigener Ein-Aus-Variable (B116) gehen on und off über sie.
        if ($type === 'thermostat') {
            $specials = is_array($row['SpecialVia'] ?? null) ? array_keys($row['SpecialVia']) : [];
            $power = match (true) {
                isset($roles['switch']) => ['on', 'off'],
                isset($roles['mode'])   => ['off'],
                default                 => $specials,
            };
            return isset($roles['setpoint']) ? array_merge(['temperature'], isset($roles['mode']) ? ['mode'] : [], isset($roles['fan']) ? ['fan_speed'] : [], $power) : [];
        }
        // Ein Luftentfeuchter schaltet und stellt seine Zielfeuchte; eine Lüftung schaltet, Modus und Lüfterstufe
        // gehen bei beiden per Name.
        if ($type === 'humidifier' || $type === 'fan') {
            return array_merge(isset($roles['state']) ? ['on', 'off'] : [], isset($roles['setpoint']) ? ['humidity'] : [], isset($roles['mode']) ? ['mode'] : [], isset($roles['fan']) ? ['fan_speed'] : []);
        }
        // Ein Mediaplayer versteht die Wiedergabebefehle; welche das Gerät kennt, sagt erst sein Profil.
        if ($type === 'media') {
            // Ein/Aus mit Schaltzustand; ohne ihn pausiert off und on setzt fort (B86, Vergleichslauf 18.10.2026:
            // „Musik aus“ am Sonos kostete sonst eine zweite Runde mit stop). Ein Statustext ohne Aktion
            // (HomeAssistant-Modul) wird nie geschaltet.
            return array_merge(
                isset($roles['state']) || isset($roles['playback']) ? ['on', 'off'] : [],
                isset($roles['playback']) ? ['stop', 'play', 'pause', 'next', 'previous'] : [],
                isset($roles['volume']) ? ['volume', 'volume_change'] : [],
                isset($roles['mute']) ? ['mute'] : []
            );
        }
        if (!in_array($type, self::CONTROLLABLE, true)) {
            return [];
        }
        // Ohne Schaltzustand und ohne Stufe (Wärmepumpe nur mit Leistung) gibt es nichts zu schalten.
        if (!isset($roles['state']) && !isset($roles['level'])) {
            return [];
        }
        $abilities = isset($roles['level']) ? ['on', 'off', 'percent'] : ['on', 'off'];
        if ($type === 'light' && isset($roles['colortemp'])) {
            $abilities[] = 'color_temperature';
        }
        if ($type === 'light' && isset($roles['color'])) {
            $abilities[] = 'color';
        }
        return $abilities;
    }

    /**
     * Was die Geräte einer Liste zusammen verstehen, in fester Reihenfolge. Daraus baut das Modul
     * das Schema von „set_state“: angeboten wird nur, was es gibt.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    public static function offeredAbilities(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            $found = array_merge($found, self::abilitiesOf($row));
        }
        return array_values(array_intersect(array_merge(self::COMMANDS, ['percent', 'slats', 'temperature', 'humidity', 'color_temperature', 'color', 'volume', 'volume_change', 'mute', 'mode', 'fan_speed']), $found));
    }

    /**
     * Schaltet die passenden Geräte ein oder aus und meldet je Gerät, was daraus geworden ist. Der
     * Weg hinter „set_state“ mit on und off und die Skriptfunktion HAGT_SwitchDevices. Ein Name
     * muss genau ein Gerät treffen; Gruppen laufen über Raum und Typ.
     *
     * @return array{text: string, isError: bool}
     */
    public function switchDevices(array $arguments): array
    {
        if (!is_bool($arguments['on'] ?? null)) {
            return $this->fail($this->t('Parameter "on" is required: true switches on, false switches off.'));
        }
        // Derselbe Weg wie set_state: Lichter nur mit Stufe gehen auf 100 % bzw. 0 %, Rollläden fallen heraus.
        $command = ['command' => $arguments['on'] ? 'on' : 'off'];
        return $this->setState(array_intersect_key($arguments, array_flip(['room', 'floor', 'type', 'name'])) + $command);
    }

    /**
     * Stellt Helligkeit oder Position in Prozent. 0 % schaltet ein Gerät mit eigenem Schalter aus;
     * ein ausgeschaltetes Gerät wird beim Stellen eingeschaltet. Der Weg hinter „set_state“ mit
     * percent, open und close und die Skriptfunktion HAGT_SetLevel.
     *
     * @return array{text: string, isError: bool}
     */
    public function setLevel(array $arguments): array
    {
        $percent = $arguments['percent'] ?? null;
        if ((!is_int($percent) && !is_float($percent)) || $percent < 0 || $percent > 100) {
            return $this->fail($this->t('Parameter "percent" is required and must be a number from 0 to 100.'));
        }
        $selection = $this->selectControllable($arguments);
        if (isset($selection['error'])) {
            return $this->fail($selection['error']);
        }
        return $this->levelAnswer($this->runLevel($selection['entries'], (float)$percent), (float)$percent, $selection['filter']);
    }

    /**
     * Schaltet die Geräte und wartet gemeinsam auf ihre Rückmeldung.
     *
     * @param array<int, array<string, mixed>> $entries Geräte, die Schlüssel bestimmen die Reihenfolge der Zeilen
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runSwitch(array $entries, bool $on): array
    {
        // Erst alle Aktionen auslösen, dann gemeinsam auf die Rückmeldungen warten. Die Aktionen
        // laufen nebenher; ein Gerät, dessen Aktion lange braucht, hält die Antwort nicht auf.
        $jobs = [];
        foreach ($entries as $index => $entry) {
            // Geschaltet wird die Fähigkeit „state“. Ein Gerät ohne sie (Rollladen, Dimmer nur mit
            // Stufe) ist nicht schaltbar; fehlt seine einzige Variable, wird das gemeldet.
            $state = $entry['roles']['state'] ?? 0;
            $job = ['entry' => $entry, 'variable' => $state, 'target' => $on !== $entry['Invert'], 'note' => null, 'done' => false];
            $current = $this->backend->read($this->mainVariable($entry));
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $this->mainVariable($entry));
            } elseif ($state === 0 || !is_bool($current['value']) || !$this->backend->hasAction($state)) {
                $job['note'] = $this->t('cannot be switched (no switchable state variable)');
            } elseif ($current['value'] === $job['target']) {
                $job['note'] = sprintf($this->t('already %s'), $this->t($on ? 'on' : 'off'));
                $job['done'] = true;
            } else {
                $error = $this->backend->request($state, $job['target']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                }
            }
            $jobs[$index] = $job;
        }

        $this->waitUntil(function () use ($jobs): bool {
            foreach ($jobs as $job) {
                if ($job['note'] === null
                    && ($this->backend->read($job['variable'])['value'] ?? null) !== $job['target']
                    && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                $confirmed = ($this->backend->read($job['variable'])['value'] ?? null) === $job['target'];
                $error = $confirmed ? null : $this->backend->failure($job['variable']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $result['failed']++;
                } else {
                    $job['done'] = $confirmed;
                    $job['note'] = $confirmed ? $this->t($on ? 'on' : 'off') : $this->t('sent, but the device has not confirmed yet');
                    $result['pending'] += $confirmed ? 0 : 1;
                }
            } elseif (!$job['done']) {
                $result['failed']++;
            }
            if ($job['done']) {
                $result['reached']++;
            }
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        return $result;
    }

    /**
     * Stellt die Geräte auf einen Prozentwert und wartet gemeinsam auf ihre Rückmeldung.
     *
     * @param array<int, array<string, mixed>> $entries Geräte, die Schlüssel bestimmen die Reihenfolge der Zeilen
     * @param null|string $reachedWord Wort für ein Gerät am Ziel, wenn nicht die Stufe genannt werden soll („an“, „aus“)
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runLevel(array $entries, float $percent, ?string $reachedWord = null, ?float $slats = null): array
    {
        // Ein ausgeschaltetes Gerät mit eigenem Schalter wird gleich nach dem Stellen eingeschaltet,
        // ohne erst auf die Bestätigung der Stufe zu warten: Manche Dimmer nehmen die Stufe im
        // ausgeschalteten Zustand nicht an, dann gingen sonst 2 s verloren. Die Reihenfolge bleibt
        // erst Stufe, dann Einschalten. Ein Dimmer, der beim Stellen selbst einschaltet, bekommt
        // damit einen zweiten, harmlosen Befehl.
        $jobs = [];
        $switching = [];
        foreach ($entries as $index => $entry) {
            $jobs[$index] = $this->startLevelJob($entry, $percent, $slats);
            if ($jobs[$index]['note'] !== null) {
                continue;
            }
            $state = $this->stateToSwitchOn($jobs[$index]);
            if ($state === 0) {
                continue;
            }
            $error = $this->backend->request($state, !$entry['Invert']);
            if ($error !== null) {
                $jobs[$index]['note'] = sprintf($this->t('failed: %s'), $error);
            } else {
                $switching[$index] = $state;
            }
        }

        // Gemeinsam warten, bis jede Stufe und jedes Einschalten bestätigt oder gescheitert ist. Ein
        // Rollladen, der sichtbar fährt, wird nicht bis zum Ziel abgewartet.
        $this->waitUntil(function () use ($jobs, $switching): bool {
            foreach ($jobs as $index => $job) {
                if ($job['note'] === null && !$this->levelReached($job) && !$this->isMoving($job) && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
                if (isset($switching[$index]) && !$this->isSwitchedOn($job, $switching[$index]) && $this->backend->failure($switching[$index]) === null) {
                    return false;
                }
                if ($job['note'] === null && isset($job['slats']) && $this->levelReached($job) && (!$this->slatsReached($job['entry'], $job['slats']) || $this->statusMoving($job['entry'])) && $this->backend->failure($job['slats']['variable']) === null) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null && self::moves($job['entry'])) {
                // Das Ziel merken, solange die Fahrt läuft: Viele Rollläden melden ihre Position erst
                // am Ende, eine Abfrage zwischendurch soll das Ziel nennen (Befund 4 des Blindtests).
                $underway = !$this->levelReached($job) && $this->backend->failure($job['variable']) === null;
                $this->backend->rememberTravel($job['variable'], $underway ? ['target' => $job['target'], 'since' => $this->backend->now()] : null);
            }
            if ($job['note'] === null) {
                $error = $this->levelReached($job) ? null : $this->backend->failure($job['variable']);
                $switchedOn = !isset($switching[$index]) || $this->isSwitchedOn($job, $switching[$index]);
                if ($error === null && !$switchedOn) {
                    $error = $this->backend->failure($switching[$index]);
                }
                $now = $this->backend->read($job['variable']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $result['failed']++;
                    $result['status'][$index] = 'failed';
                } elseif ($this->levelReached($job) && $switchedOn) {
                    $job['note'] = $job['off'] ? $this->t('off') : ($reachedWord ?? $this->levelText($job['entry'], $now));
                    $result['reached']++;
                    $result['status'][$index] = 'reached';
                } elseif ($this->levelReached($job)) {
                    // Die Stufe stimmt, das Einschalten ist aber noch nicht bestätigt.
                    $result['pending']++;
                    $result['status'][$index] = 'pending';
                    $job['note'] = sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $this->backend->read($switching[$index])['formatted'] ?? '?');
                } else {
                    $result['pending']++;
                    $result['status'][$index] = 'pending';
                    if (self::moves($job['entry'])) {
                        $result['underway'] = ($result['underway'] ?? 0) + 1;
                    }
                    // Viele Rollläden melden ihre Position erst am Ende der Fahrt (Velux KLF200), andere
                    // unterwegs. Beides ist kein Fehlschlag und bekommt deshalb einen eigenen Text. Er nennt das
                    // Ziel und „noch nicht am Ziel“ selbst: HA gibt die instructions nicht ans Modell, und Qwen3
                    // machte aus „Fahrbefehl gesendet … (derzeit geschlossen)“ „halb runter“ (t/144611 #63).
                    $current = $this->levelText($job['entry'], $now, '?');
                    if (!self::moves($job['entry'])) {
                        $job['note'] = sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $current);
                    } else {
                        $target = $this->levelText($job['entry'], ['value' => $job['target'], 'formatted' => '']);
                        $text = $this->isMoving($job) ? 'moving to %s, not there yet (currently %s)' : 'command to %s sent, not there yet (last position %s)';
                        $job['note'] = sprintf($this->t($text), $target, $current);
                    }
                }
                $before = $result['status'][$index];
                if (isset($job['slats']) && $before !== 'failed') {
                    // Solange der Rollladen fährt, zählt auch eine passende Lamelle nicht: Die Fahrt dreht sie noch mit.
                    // Scheitert die Fahrt eines Rollladens, der schon am Ziel stand, gingen die Lamellen nie hinaus.
                    $travelError = $this->backend->failure($job['variable']);
                    [$status, $text] = $travelError !== null
                        ? ['failed', sprintf($this->t('slats failed: %s'), $travelError)]
                        : $this->slatsResult($job['entry'], $job['slats'], $before === 'reached' && !$this->statusMoving($job['entry']));
                    $job['note'] .= ', ' . $text;
                    if ($status !== $before) {
                        $result[$before]--;
                        $result[$status]++;
                        $result['status'][$index] = $status;
                        // Die Lamelle folgt nach der Fahrt, das ist wie ein fahrender Rollladen kein Problem
                        $result['underway'] = ($result['underway'] ?? 0) + ($status === 'pending' ? 1 : ($before === 'pending' ? -1 : 0));
                    }
                }
            } else {
                $result['failed']++;
                $result['status'][$index] = 'failed';
            }
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        return $result;
    }

    /**
     * Stellt nur die Lamellen der Rollläden (B122) und wartet gemeinsam auf die Rückmeldung.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{lines: array<int, string>, status: array<int, string>, total: int, reached: int, pending: int, failed: int, underway: int}
     */
    private function runSlats(array $entries, float $slats): array
    {
        $jobs = [];
        foreach ($entries as $index => $entry) {
            // Eine Fahrt, die schon läuft, wird nicht abgewartet; das Drehen, das ein Aktor selbst als Fahrt meldet, schon
            $job = $this->slatsJob($entry, $slats) + ['underway' => $this->travelling($entry)];
            if ($job['note'] === null) {
                $error = $this->backend->request($job['variable'], $job['target']);
                $job['note'] = $error === null ? null : sprintf($this->t('failed: %s'), $error);
            }
            $jobs[$index] = $job;
        }
        $this->waitUntil(fn (): bool => !array_any($jobs, fn (array $job, int $index): bool => $job['note'] === null && $this->backend->failure($job['variable']) === null
            && (!$this->slatsReached($entries[$index], $job) || (!$job['underway'] && $this->travelling($entries[$index])))));
        $result = ['lines' => [], 'status' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0, 'underway' => 0];
        foreach ($jobs as $index => $job) {
            $status = 'failed';
            $text = $job['note'];
            if ($text === null) {
                // Fährt der Rollladen, dreht er die Lamelle noch mit: Ein passender alter Wert ist dann kein Beleg
                // (Code-Review 28.12.2026, Befund 1). Wie ein fahrender Rollladen kein Problem.
                $moving = $this->travelling($entries[$index]);
                [$status, $slatsText] = $this->slatsResult($entries[$index], $job, !$moving);
                $text = $this->positionText($entries[$index]) . ', ' . $slatsText;
                $result['underway'] += $moving && $status === 'pending' ? 1 : 0;
            }
            $result[$status]++;
            $result['status'][$index] = $status;
            $result['lines'][$index] = $this->line($entries[$index], $text);
        }
        return $result;
    }

    /**
     * Variable und Rohwert für eine Lamellenstellung in Prozent; „note“ nennt, warum sie sich nicht stellen lässt.
     *
     * @return array{variable: int, target: int|float, note: ?string}
     */
    private function slatsJob(array $entry, float $slats): array
    {
        $variable = $entry['roles']['slats'] ?? 0;
        $value = $variable > 0 ? ($this->backend->read($variable)['value'] ?? null) : null;
        if ((!is_int($value) && !is_float($value)) || !$this->backend->hasAction($variable)) {
            return ['variable' => $variable, 'target' => 0, 'note' => $this->t('has no adjustable slats')];
        }
        $travel = self::slatsTravel($this->backend->range($variable), $entry['SlatsInvert'] ?? false);
        if ($travel === null) {
            return ['variable' => $variable, 'target' => 0, 'note' => $this->t('failed: the value range of the slats variable is unknown')];
        }
        $target = $travel['closed'] + ($travel['open'] - $travel['closed']) * $slats / 100.0;
        return ['variable' => $variable, 'target' => is_int($value) ? (int)round($target) : round($target, 2), 'note' => null];
    }

    /**
     * Was aus dem Stellen der Lamellen geworden ist. $settled = false: Der Rollladen fährt noch.
     *
     * @param array{variable: int, target: int|float, note: ?string} $job
     * @return array{0: string, 1: string} Status (reached, pending, failed) und Text
     */
    private function slatsResult(array $entry, array $job, bool $settled): array
    {
        if ($settled && $this->slatsReached($entry, $job)) {
            return ['reached', sprintf($this->t('slats %s'), $this->slatsText($entry))];
        }
        $error = $this->backend->failure($job['variable']);
        if ($error !== null) {
            return ['failed', sprintf($this->t('slats failed: %s'), $error)];
        }
        return ['pending', sprintf($this->t('slats to %s sent, not confirmed yet (currently %s)'), $this->slatsText($entry, $job['target']), $this->slatsText($entry))];
    }

    /**
     * Rohwerte für 0 % („closed“) und 100 % („open“) der Lamellen. Nennt die Anlage eine Richtung (Darstellung
     * „Rollladen“, Profil mit „.Reversed“, Modul), gilt sie, sonst ist der größte Wert 100 %, wie angezeigt. Welche
     * Stellung waagerecht ist, weiß das Modul nicht und fragt auch nicht danach (Burkhard 27.12.2026).
     *
     * @param null|array<string, mixed> $range Ergebnis von DeviceBackend::range()
     * @return null|array{open: float, closed: float}
     */
    public static function slatsTravel(?array $range, bool $invert): ?array
    {
        if ($range !== null && !in_array($range['source'] ?? '', ['presentation', 'rotation', 'reversed', 'module'], true)) {
            $range = ['min' => $range['min'], 'max' => $range['max'], 'open' => $range['max'], 'closed' => $range['min']];
        }
        return self::travel($range, $invert);
    }

    /** Stellung der Lamellen in Prozent, ohne $raw die aktuelle; ohne bekannten Bereich der Text der Anlage. */
    private function slatsText(array $entry, int|float|null $raw = null): string
    {
        $percent = $this->slatsPercent($entry, $raw);
        return $percent === null ? (string)($this->backend->read($entry['roles']['slats'] ?? 0)['formatted'] ?? '?') : $percent . ' %';
    }

    /** Stellung der Lamellen in ganzen Prozent; null, wenn Wert oder Bereich unbekannt sind. */
    private function slatsPercent(array $entry, int|float|null $raw = null): ?int
    {
        $variable = $entry['roles']['slats'] ?? 0;
        $value = $raw ?? ($variable > 0 ? ($this->backend->read($variable)['value'] ?? null) : null);
        $travel = $variable > 0 ? self::slatsTravel($this->backend->range($variable), $entry['SlatsInvert'] ?? false) : null;
        if ($travel === null || (!is_int($value) && !is_float($value))) {
            return null;
        }
        return (int)round(max(0.0, min(100.0, self::travelPercent($travel, $value))));
    }

    /**
     * Steht die Lamelle auf dem Ziel? Verglichen wird in ganzen Prozent, so wie die Zeile sie nennt: Ein Aktor, der 49,8
     * statt 50 meldet, stand sonst als „auf 50 % gesendet … (derzeit 50 %)“ da (Code-Review 28.12.2026, Befund 3).
     *
     * @param array{variable: int, target: int|float} $job
     */
    private function slatsReached(array $entry, array $job): bool
    {
        $now = $this->slatsPercent($entry);
        return $now !== null && $now === $this->slatsPercent($entry, $job['target']);
    }

    /** Fährt der Rollladen gerade, laut Fahrstatus oder gemerktem Ziel (wie in der Zustandszeile)? */
    private function travelling(array $entry): bool
    {
        $this->blindMoving = false;
        $this->positionText($entry);
        return $this->blindMoving;
    }

    /** Meldet der Fahrstatus eine Fahrt? Ohne Fahrstatus false. */
    private function statusMoving(array $entry): bool
    {
        $variable = $entry['roles']['moving'] ?? 0;
        return $variable > 0 && self::reportsMoving($this->backend->read($variable)['value'] ?? null);
    }

    /** Position eines Rollladens in Worten, ohne seine Lamellen. */
    private function positionText(array $entry): string
    {
        $main = $this->backend->read($this->mainVariable($entry));
        return $main === null ? sprintf($this->t('not available (variable %d is missing)'), $this->mainVariable($entry)) : $this->blindText($entry, $main);
    }

    /**
     * Stellt den Sollwert der Thermostate und wartet gemeinsam auf die Rückmeldung. Werte außerhalb
     * des Bereichs gehen nicht hinaus, krumme Werte gehen auf die Schrittweite. Achtung beim
     * Bestätigen: Homematic meldet den neuen Sollwert schon nach rund 0,3 s, das Thermostat selbst
     * übernimmt ihn erst beim nächsten Funkkontakt (HM-CC-TC am nuc, 10.10.2026).
     *
     * @param array<int, array<string, mixed>> $entries Geräte, die Schlüssel bestimmen die Reihenfolge der Zeilen
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int, target: float}
     */
    private function runSetpoint(array $entries, float $temperature, ?array $specials = null): array
    {
        $jobs = [];
        $targets = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['setpoint'];
            $unit = $this->temperatureUnit($variable, $entry['Type']);
            // Ein Sonder-Sollwert (je Gerät sein Wert) liegt außerhalb des Bereichs und geht ungerundet hinaus.
            $special = $specials[$index] ?? null;
            $job = ['entry' => $entry, 'variable' => $variable, 'target' => $special ?? $temperature, 'note' => null, 'done' => false];
            $current = $this->backend->read($variable);
            $range = $special === null ? $this->backend->setpointRange($variable) : null;
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be set (the setpoint has no action)');
            } elseif ($range !== null && ($temperature < $range['min'] - 0.001 || $temperature > $range['max'] + 0.001)) {
                $job['note'] = sprintf($this->t('not set: %s is outside %s to %s'), self::formatNumber($temperature) . ' ' . $unit, self::formatNumber($range['min']), self::formatNumber($range['max']) . ' ' . $unit)
                    . $this->specialHint($entry);
            } else {
                if ($range !== null && $range['step'] > 0) {
                    $job['target'] = round($range['min'] + round(($temperature - $range['min']) / $range['step']) * $range['step'], 3);
                    $job['target'] = min($range['max'], max($range['min'], $job['target']));
                }
                $targets[] = $job['target'];
                if ((is_int($current['value']) || is_float($current['value'])) && abs($current['value'] - $job['target']) < 0.01) {
                    $job['note'] = $special === null ? sprintf($this->t('already set to %s'), self::formatNumber($job['target']) . ' ' . $unit) : $this->mainStateOf($entry)['text'];
                    $job['done'] = true;
                } else {
                    $error = $this->backend->request($variable, (float)$job['target']);
                    if ($error !== null) {
                        $job['note'] = sprintf($this->t('failed: %s'), $error);
                    }
                }
            }
            $jobs[$index] = $job;
        }

        $reached = function (array $job): bool {
            $value = $this->backend->read($job['variable'])['value'] ?? null;
            return (is_int($value) || is_float($value)) && abs($value - $job['target']) < 0.01;
        };
        $this->waitUntil(function () use ($jobs, $reached): bool {
            foreach ($jobs as $job) {
                if ($job['note'] === null && !$reached($job) && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                $error = $reached($job) ? null : $this->backend->failure($job['variable']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $result['failed']++;
                } elseif ($reached($job)) {
                    $job['note'] = $this->mainStateOf($job['entry'])['text'];
                    $result['reached']++;
                } else {
                    $job['note'] = sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $this->setpointText($job['entry']));
                    $result['pending']++;
                }
            } elseif ($job['done']) {
                $result['reached']++;
            } else {
                $result['failed']++;
            }
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        // Die Kopfzeile nennt den gesendeten Wert, wenn er für alle gleich ist, sonst den verlangten.
        $result['target'] = count(array_unique(array_map('strval', $targets))) === 1 ? (float)$targets[0] : $temperature;
        $first = $entries === [] ? null : array_first($entries);
        $result['unit'] = $first === null ? '°C' : $this->temperatureUnit((int)$first['roles']['setpoint'], $first['Type']);
        return $result;
    }

    /**
     * Stellt Thermostate auf ihren Sonder-Sollwert „On“ bzw. „Off“ (SpecialVia), jedes mit seinem Wert: HM-CC-TC 100 und 0,
     * Wandthermostat 30,5 und 4,5 (nuc 26.10.2026). Die Kopfzeile nennt den Text des Eintrags, bei verschiedenen Texten on/off.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int, caption: string}
     */
    private function runSpecialSetpoint(array $entries, string $command): array
    {
        $values = array_map(static fn (array $e): float => $e['SpecialVia'][$command]['value'], $entries);
        $captions = array_values(array_unique(array_map(static fn (array $e): string => $e['SpecialVia'][$command]['caption'], $entries)));
        return $this->runSetpoint($entries, 0.0, $values) + ['caption' => count($captions) === 1 ? $captions[0] : $this->t($command)];
    }

    /** Zusatz zur Absage eines Sollwerts außerhalb des Bereichs: welche Sonder-Sollwerte command on und off setzen. */
    private function specialHint(array $entry): string
    {
        $parts = [];
        foreach ($entry['SpecialVia'] ?? [] as $command => $special) {
            $parts[] = sprintf($this->t('command %s for “%s”'), $command, $special['caption']);
        }
        return $parts === [] ? '' : sprintf($this->t('; special setpoints: %s'), implode(', ', $parts));
    }

    /**
     * Sonder-Sollwerte mit dem Text „On“ oder „Off“ außerhalb des Bereichs (HM-CC-TC 100 und 0 als Intervalle der Darstellung,
     * Wandthermostat 30,5 und 4,5 am Rand), für command on und off; je Befehl zählt der erste Eintrag. Der Wert kommt immer
     * von der Variable, das Modul rät keinen.
     *
     * @return array<string, array{value: float, caption: string}>
     */
    private static function specialSetpoints(DeviceBackend $backend, int $variable): array
    {
        $range = $backend->setpointRange($variable);
        if ($range === null) {
            return [];
        }
        $found = [];
        foreach ($backend->options($variable) ?? [] as [$value, $caption]) {
            $command = self::SPECIAL_WORDS[self::normalize((string)$caption)] ?? null;
            if ($command !== null && !isset($found[$command]) && is_numeric($value) && self::outsideRange($range, (float)$value)) {
                $found[$command] = ['value' => (float)$value, 'caption' => trim((string)$caption)];
            }
        }
        return array_filter(['on' => $found['on'] ?? null, 'off' => $found['off'] ?? null]);
    }

    /**
     * Stellt die Farbtemperatur der Lichter und schaltet ausgeschaltete mit eigenem Schalter ein, wie
     * beim Stellen der Helligkeit. Werte außerhalb des Bereichs gehen auf das nächste Ende. Die
     * Schrittweite der Darstellung ist nur das Raster des Schiebereglers und zählt nicht: Die Hue
     * Aurelle über Matter nahm 250 Mired an, obwohl ihr Regler in Fünfern ab 153 läuft (Testbox,
     * 10.10.2026). Das Matter-Modul setzt die Variable sofort, auch bei ausgeschalteter Lampe.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int, target: float, unit: string}
     */
    private function runColorTemperature(array $entries, float $kelvin): array
    {
        $jobs = [];
        $sent = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['colortemp'];
            $job = ['entry' => $entry, 'variable' => $variable, 'target' => null, 'note' => null];
            $current = $this->backend->read($variable);
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be set (the colour temperature has no action)');
            } else {
                $mired = $this->isMired($variable);
                $raw = $mired ? 1000000 / $kelvin : $kelvin;
                $range = $this->backend->setpointRange($variable);
                if ($range !== null) {
                    $raw = min($range['max'], max($range['min'], $raw));
                }
                $job['target'] = (int)round($raw);
                $sent[] = $this->kelvinOf($variable, $job['target']);
                $error = $this->backend->request($variable, $job['target']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                } elseif (isset($entry['roles']['state']) && ($this->backend->read($entry['roles']['state'])['value'] ?? null) === false) {
                    $this->backend->request($entry['roles']['state'], true);
                }
            }
            $jobs[$index] = $job;
        }

        $reached = fn (array $job): bool => ($this->backend->read($job['variable'])['value'] ?? null) == $job['target'];
        $this->waitUntil(function () use ($jobs, $reached): bool {
            foreach ($jobs as $job) {
                if ($job['note'] === null && !$reached($job) && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                $error = $reached($job) ? null : $this->backend->failure($job['variable']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $result['failed']++;
                } elseif ($reached($job)) {
                    $job['note'] = $this->stateOf($job['entry'])['text'];
                    $result['reached']++;
                } else {
                    $job['note'] = sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $this->stateOf($job['entry'])['text']);
                    $result['pending']++;
                }
            } else {
                $result['failed']++;
            }
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        $result['target'] = count(array_unique($sent)) === 1 ? (float)$sent[0] : $kelvin;
        $result['unit'] = 'K';
        return $result;
    }

    /**
     * Stellt die Farbe der Lichter als RGB-Ganzzahl und schaltet ausgeschaltete mit eigenem Schalter
     * ein. Eine Farbe als Text (Darstellung Farbe mit Kodierung) geht nicht hinaus: Die Doku nennt
     * das Textformat nicht (Doku-Feedback 10.10.2026).
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runColor(array $entries, int $rgb): array
    {
        $jobs = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['color'];
            $job = ['entry' => $entry, 'variable' => $variable, 'note' => null];
            $current = $this->backend->read($variable);
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif (!is_int($current['value'])) {
                $job['note'] = $this->t('not set: colour as text is not supported yet');
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be set (the colour has no action)');
            } else {
                $error = $this->backend->request($variable, $rgb);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                } elseif (isset($entry['roles']['state']) && ($this->backend->read($entry['roles']['state'])['value'] ?? null) === false) {
                    $this->backend->request($entry['roles']['state'], true);
                }
            }
            $jobs[$index] = $job;
        }

        $reached = fn (array $job): bool => ($this->backend->read($job['variable'])['value'] ?? null) === $rgb;
        $this->waitUntil(function () use ($jobs, $reached): bool {
            foreach ($jobs as $job) {
                if ($job['note'] === null && !$reached($job) && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                $error = $reached($job) ? null : $this->backend->failure($job['variable']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $result['failed']++;
                } elseif ($reached($job)) {
                    $job['note'] = $this->stateOf($job['entry'])['text'];
                    $result['reached']++;
                } else {
                    $job['note'] = sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $this->stateOf($job['entry'])['text']);
                    $result['pending']++;
                }
            } else {
                $result['failed']++;
            }
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        return $result;
    }

    /**
     * Name der nächstliegenden Farbe der Liste. Verglichen wird nach Aufhellen auf volle Stärke, so
     * gilt ein dunkles Rot (0x7D0000, WLED an der Testbox) als Rot. Schwarz (0) hat keinen Namen.
     */
    public static function colorName(int $rgb): ?string
    {
        $channels = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        $max = max($channels);
        if ($max === 0) {
            return null;
        }
        $channels = array_map(static fn (int $c): float => $c * 255 / $max, $channels);
        $best = null;
        $bestDistance = INF;
        foreach (self::COLORS as $name => $value) {
            $distance = ($channels[0] - (($value >> 16) & 0xFF)) ** 2 + ($channels[1] - (($value >> 8) & 0xFF)) ** 2 + ($channels[2] - ($value & 0xFF)) ** 2;
            if ($distance < $bestDistance) {
                $best = $name;
                $bestDistance = $distance;
            }
        }
        return $best;
    }

    /** Bereich des Reglers für die Farbtemperatur auf der Karte in Kelvin; ~TWColor reicht von 1000 bis 12000 K. */
    public const CARD_KELVIN = [2000, 6500];

    /**
     * Bedeutung eines Farbmodus (Burkhard 16.10.2026): „temperature“ (weißes Licht), „color“ oder null (unbekannt, etwa
     * HomeAssistant „brightness“ oder leer bei ausgeschaltetem Licht). Gelesen an den Anlagen: Zigbee2MQTT color_mode
     * COLOR_TEMP/XY, HomeAssistant-Modul light_color_mode color_temp/xy, Matter ColorControl_ColorMode 0 Farbton und
     * Sättigung, 1 XY, 2 Farbtemperatur (Matter-Spezifikation, Attribut ColorMode im Cluster Color Control; die Variable
     * des Matter-Moduls hat keine Einträge, gemessen ist nur 2). Alle drei Module zeigen den Modus als Wertanzeige, eine
     * Darstellung „Farbmodus“ gibt es nicht; erkennen lässt er sich nur am Ident.
     */
    public static function colorModeKind(string $ident, mixed $value): ?string
    {
        if (is_int($value)) {
            return stripos($ident, 'ColorControl') === false ? null : match ($value) {
                2       => 'temperature',
                0, 1    => 'color',
                default => null,
            };
        }
        $value = strtolower(trim((string)$value));
        return match (true) {
            in_array($value, ['color_temp', 'colortemp', 'color_temperature'], true) => 'temperature',
            in_array($value, ['xy', 'hs', 'rgb', 'rgbw', 'rgbww'], true)              => 'color',
            default                                                                  => null,
        };
    }

    /** Farbmodus eines Lichts aus der Variable neben Farbe oder Farbtemperatur; null = unbekannt. */
    private function colorModeOf(array $entry): ?string
    {
        foreach (['color', 'colortemp'] as $role) {
            $mode = isset($entry['roles'][$role]) ? $this->backend->colorMode($entry['roles'][$role]) : null;
            if ($mode !== null) {
                return self::colorModeKind($mode['ident'], $mode['value']);
            }
        }
        return null;
    }

    /** Mired statt Kelvin: ein Bereich bis 1000 (Hue über Matter 153 bis 454), ohne Bereich die Einheit. */
    private function isMired(int $variableId): bool
    {
        $range = $this->backend->setpointRange($variableId);
        if ($range !== null && $range['max'] > 0) {
            return $range['max'] <= 1000;
        }
        return stripos($this->backend->unit($variableId), 'mired') !== false;
    }

    /** Ein Rohwert der Farbtemperatur in Kelvin; aus Mired umgerechnet auf 10 K gerundet. */
    private function kelvinOf(int $variableId, float $raw): int
    {
        return $this->isMired($variableId) ? (int)(round(1000000 / $raw / 10) * 10) : (int)round($raw);
    }

    /**
     * Antwort mit der Kopfzeile „… auf 21 °C gestellt“.
     *
     * @param array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int, target: float, unit: string} $result
     * @param list<string> $closing
     * @return array{text: string, isError: bool}
     */
    private function setpointAnswer(array $result, string $filter, array $closing = []): array
    {
        $value = self::formatNumber($result['target']) . ' ' . $result['unit'];
        $head = $result['pending'] > 0
            ? sprintf($this->t('%d of %d devices set to %s, %d not confirmed yet (%s).'), $result['reached'], $result['total'], $value, $result['pending'], $filter)
            : sprintf($this->t('%d of %d devices set to %s (%s).'), $result['reached'], $result['total'], $value, $filter);
        return $this->answer($head, $result, $closing);
    }

    /** Einheit des Sollwerts aus Profil oder Darstellung, ohne Angabe °C, beim Luftentfeuchter %. */
    private function temperatureUnit(int $variableId, string $type = 'thermostat'): string
    {
        $unit = trim($this->backend->unit($variableId));
        return $unit !== '' ? $unit : ($type === 'humidifier' ? '%' : '°C');
    }

    /**
     * „Soll 21 °C“, außerhalb des Bereichs „Sonder-Sollwert 100 °C außerhalb von 6 bis 30 °C“, mit einem Text im Profil
     * „Sonder-Sollwert „On“ (30.5 °C, außerhalb von 6 bis 30 °C)“.
     */
    private function setpointText(array $entry): string
    {
        $variable = $entry['roles']['setpoint'] ?? 0;
        $setpoint = $this->backend->read($variable);
        if ($setpoint === null) {
            return sprintf($this->t('not available (variable %d is missing)'), $variable);
        }
        if (!is_int($setpoint['value']) && !is_float($setpoint['value'])) {
            return sprintf($this->t('setpoint %s'), $setpoint['formatted']);
        }
        $unit = $this->temperatureUnit($variable, (string)$entry['Type']);
        $text = self::formatNumber((float)$setpoint['value']) . ' ' . $unit;
        // Ein Wert außerhalb des Bereichs ist meist ein Sonderwert (HM-CC-TC: 100 = Ventil ganz offen).
        $range = $this->backend->setpointRange($variable);
        if (self::outsideRange($range, (float)$setpoint['value'])) {
            // Der Text des Eintrags sagt, was der Sonderwert bedeutet (betreute Anlage 23.10.2026: 30,5 „On“ bei Homematic IP;
            // mit der Zahl allein musste der Assistent raten). Die Bedeutung erfindet das Modul nicht.
            $caption = $this->specialCaption($variable, (float)$setpoint['value']);
            $outside = [self::formatNumber($range['min']), self::formatNumber($range['max']) . ' ' . $unit];
            return $caption === null
                ? sprintf($this->t('special setpoint %s outside %s to %s'), $text, ...$outside)
                : sprintf($this->t('special setpoint “%s” (%s, outside %s to %s)'), $caption, $text, ...$outside);
        }
        return sprintf($this->t('setpoint %s'), $text);
    }

    /** @param ?array{min: float, max: float} $range */
    private static function outsideRange(?array $range, float $value): bool
    {
        return $range !== null && ($value < $range['min'] - 0.001 || $value > $range['max'] + 0.001);
    }

    /** Steht der Sollwert eines Thermostats auf einem Sonderwert (außerhalb seines Bereichs)? */
    private function isSpecialSetpoint(array $entry): bool
    {
        $variable = $entry['roles']['setpoint'] ?? 0;
        $value = $this->backend->read($variable)['value'] ?? null;
        return (is_int($value) || is_float($value)) && self::outsideRange($this->backend->setpointRange($variable), (float)$value);
    }

    /**
     * Ventile eines Thermostats (B101): die offenste Stellung in Prozent ihres Bereichs (Homematic IP LEVEL 0 bis 1,
     * HM-CC-VD 0 bis 99 %), ohne Bereich der Wert selbst. Fehlende Variablen zählen nicht; null ohne Ventil.
     *
     * @return ?array{percent: ?float, count: int, missing: list<int>}
     */
    private function valveOf(array $entry): ?array
    {
        $variables = array_values(array_intersect_key($entry['roles'], ['valve' => true, 'valve2' => true, 'valve3' => true]));
        if ($variables === []) {
            return null;
        }
        $highest = null;
        $missing = [];
        foreach ($variables as $variable) {
            $value = $this->backend->read($variable)['value'] ?? null;
            if (!is_int($value) && !is_float($value)) {
                $missing[] = $variable;
                continue;
            }
            $range = $this->backend->range($variable);
            $percent = $range !== null && $range['max'] > $range['min'] ? ($value - $range['min']) / ($range['max'] - $range['min']) * 100 : (float)$value;
            $highest = max($highest ?? $percent, $percent);
        }
        return ['percent' => $highest, 'count' => count($variables), 'missing' => $missing];
    }

    /** „Ventil 68 %“, bei mehreren „Ventile bis 98 %“; null ohne Ventil. */
    private function valveText(array $entry): ?string
    {
        $valve = $this->valveOf($entry);
        if ($valve === null) {
            return null;
        }
        if ($valve['percent'] === null) {
            return sprintf($this->t('valve not available (variable %d is missing)'), $valve['missing'][0]);
        }
        $percent = self::formatNumber(round($valve['percent'])) . ' %';
        return sprintf($this->t($valve['count'] > 1 ? 'valves up to %s' : 'valve %s'), $percent);
    }

    /**
     * Heizt das Thermostat? Nur mit Ventil: ein Ventil über 0. Auf einem Sonderwert nie, „Ventil offen“ am HM-CC-TC hält
     * das Ventil fest auf (zwölf Antriebe am nuc ganzjährig auf 98 %, Entscheidung Burkhard 25.10.2026).
     */
    private function heatingActive(array $entry): ?bool
    {
        $valve = $this->valveOf($entry);
        if ($valve === null || $valve['percent'] === null) {
            return null;
        }
        return !$this->isSpecialSetpoint($entry) && $valve['percent'] > 0;
    }

    /** Text des Eintrags zu einem Sonderwert, wie setpointRange() ihn erkennt; null ohne Eintrag oder mit Zahl oder Formatnamen. */
    private function specialCaption(int $variable, float $value): ?string
    {
        foreach ($this->backend->options($variable) ?? [] as [$optionValue, $caption]) {
            $caption = trim($caption);
            if (is_numeric($optionValue) && abs((float)$optionValue - $value) < 0.001
                && $caption !== '' && !str_contains($caption, '%') && !is_numeric(str_replace(',', '.', $caption))) {
                return $caption;
            }
        }
        return null;
    }

    /**
     * Zustand eines Luftentfeuchters: an oder aus, dahinter Ist-Feuchte und Zielfeuchte. Ohne
     * Schaltzustand nur die Werte, dann zählt er bei den aktiven Geräten nicht mit.
     *
     * @return array{text: string, active: ?bool}
     */
    private function humidifierText(array $entry): array
    {
        $roles = $entry['roles'];
        $extras = [];
        if (isset($roles['humidity'])) {
            $current = $this->backend->read($roles['humidity']);
            $extras[] = $current === null ? sprintf($this->t('not available (variable %d is missing)'), $roles['humidity']) : $current['formatted'];
        }
        if (isset($roles['setpoint'])) {
            $extras[] = $this->setpointText($entry);
        }
        if (isset($roles['mode'])) {
            $extras[] = $this->backend->read($roles['mode'])['formatted'] ?? sprintf($this->t('not available (variable %d is missing)'), $roles['mode']);
        }
        if (isset($roles['fan'])) {
            $fan = $this->backend->read($roles['fan']);
            $extras[] = $fan === null ? sprintf($this->t('not available (variable %d is missing)'), $roles['fan']) : sprintf($this->t('fan %s'), $fan['formatted']);
        }
        if (isset($roles['state'])) {
            $power = $this->backend->read($roles['state']);
            if ($power === null) {
                return ['text' => sprintf($this->t('not available (variable %d is missing)'), $roles['state']), 'active' => null];
            }
            if (is_bool($power['value'])) {
                $on = $power['value'] !== $entry['Invert'];
                if (!$on) {
                    return ['text' => $this->t('off'), 'active' => false];
                }
                return ['text' => $this->t('on') . ($extras === [] ? '' : ' (' . implode(', ', $extras) . ')'), 'active' => true];
            }
            array_unshift($extras, $power['formatted']);
        }
        return ['text' => $extras === [] ? '-' : implode(', ', $extras), 'active' => null];
    }

    /**
     * Ist ein Klimagerät mit eigener Ein-Aus-Variable eingeschaltet (B116)? null = keine solche Variable, oder sie ist kein
     * Wahrheitswert; dann gilt wie bisher der Modus.
     */
    private function switchedOn(array $entry): ?bool
    {
        $value = isset($entry['roles']['switch']) ? ($this->backend->read($entry['roles']['switch'])['value'] ?? null) : null;
        return is_bool($value) ? $value : null;
    }

    /** Ist das der Eintrag „Aus“ einer Betriebsart? Der Wert „off“ (HomeAssistant-Modul) oder die Beschriftung „Aus“. */
    private function isOffOption(mixed $value, string $caption): bool
    {
        return self::normalize((string)$value) === 'off' || in_array(self::normalize($caption), ['off', self::normalize($this->t('off'))], true);
    }

    /**
     * Thermostate mit Betriebsart, deren Einträge kein „Aus“ kennen und die keine Ein-Aus-Variable tragen: Ausgeschaltet
     * zeigen sie ihre letzte Betriebsart (B116). Für den Selbsttest; ohne bekannte Einträge wird nicht geraten.
     *
     * @return list<array{0: string, 1: string}> Name und Raum
     */
    public function modesWithoutOff(): array
    {
        $found = [];
        foreach ($this->entries as $entry) {
            if ($entry['Type'] !== 'thermostat' || !isset($entry['roles']['mode']) || isset($entry['roles']['switch'])) {
                continue;
            }
            $options = $this->backend->options($entry['roles']['mode']);
            if ($options !== null && !array_any($options, fn (array $option): bool => $this->isOffOption($option[0], (string)$option[1]))) {
                $found[] = [(string)$entry['Name'], (string)$entry['Room']];
            }
        }
        return $found;
    }

    /** Zustand eines Thermostats: Sollwert, dahinter Ist-Temperatur und Ventil; bei einem Klimagerät Modus und Lüfterstufe. */
    private function thermostatText(array $entry): string
    {
        $roles = $entry['roles'];
        $text = $this->setpointText($entry);
        $current = isset($roles['state']) ? $this->backend->read($roles['state']) : null;
        // Ausgeschaltet über die eigene Ein-Aus-Variable (B116): Betriebsart und Lüfter sagen dann nur, was zuletzt gewählt war
        if ($this->switchedOn($entry) === false) {
            return $this->t('off') . ' (' . $text . ($current === null ? '' : ', ' . sprintf($this->t('currently %s'), $current['formatted'])) . ')';
        }
        $inner = array_values(array_filter([$current === null ? null : sprintf($this->t('currently %s'), $current['formatted']), $this->valveText($entry)]));
        $text = $inner === [] ? $text : $text . ' (' . implode(', ', $inner) . ')';
        if (isset($roles['mode'])) {
            $text .= ', ' . ($this->backend->read($roles['mode'])['formatted'] ?? sprintf($this->t('not available (variable %d is missing)'), $roles['mode']));
        }
        if (isset($roles['fan'])) {
            $fan = $this->backend->read($roles['fan']);
            $text .= ', ' . ($fan === null ? sprintf($this->t('not available (variable %d is missing)'), $roles['fan']) : sprintf($this->t('fan %s'), $fan['formatted']));
        }
        return $text;
    }

    /**
     * Hält Rollläden und Fenster an und wartet gemeinsam auf die Bestätigung. Steht ein Gerät laut
     * Fahrstatus und ist keine Fahrt gemerkt, geht nichts hinaus; ob ein Aktor auf einen Stopp im
     * Stand antwortet, ist nicht gemessen. Der Fahrtmerker fällt in jedem Fall weg.
     *
     * @param array<int, array<string, mixed>> $entries Geräte, die Schlüssel bestimmen die Reihenfolge der Zeilen
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runStop(array $entries): array
    {
        $jobs = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['level'];
            $moving = $entry['roles']['moving'] ?? 0;
            $current = $this->backend->read($variable);
            $job = ['entry' => $entry, 'variable' => $variable, 'moving' => $moving, 'start' => $current['value'] ?? null, 'note' => null, 'done' => false];
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif ($moving > 0 && !self::reportsMoving($this->backend->read($moving)['value'] ?? null) && $this->backend->rememberedTravel($variable) === null) {
                $job['note'] = sprintf($this->t('was not moving (%s)'), $this->levelText($entry, $current));
                $job['done'] = true;
            } else {
                $error = $this->backend->stop($variable, $entry['roles']['stop'] ?? 0);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                }
            }
            $this->backend->rememberTravel($variable, null);
            $jobs[$index] = $job;
        }

        $this->waitUntil(function () use ($jobs): bool {
            foreach ($jobs as $job) {
                if ($job['note'] === null && !$this->stopConfirmed($job) && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                $now = $this->backend->read($job['variable']);
                $error = $this->stopConfirmed($job) ? null : $this->backend->failure($job['variable']);
                if ($this->stopConfirmed($job)) {
                    $job['note'] = sprintf($this->t('stopped (%s)'), $this->levelText($job['entry'], $now));
                    $job['done'] = true;
                } elseif ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $result['failed']++;
                } else {
                    $result['pending']++;
                    $job['note'] = sprintf($this->t('stop sent, not confirmed yet (currently %s)'), $this->levelText($job['entry'], $now, '?'));
                }
            } elseif (!$job['done']) {
                $result['failed']++;
            }
            if ($job['done']) {
                $result['reached']++;
            }
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        return $result;
    }

    /**
     * Bestätigt ist ein Stopp, wenn sich die Position gegenüber dem Stand beim Stopp geändert hat
     * und ein Fahrstatus „steht“ meldet. Eine bloße Aktualisierung reicht nicht: Das
     * HomeAssistant-Modul meldet zuerst den alten Wert, und der Laufstatus des Velux fällt kurz auf
     * „steht“, bevor die Position kommt (Mitschnitte nuc 09.10.2026).
     */
    private function stopConfirmed(array $job): bool
    {
        $now = $this->backend->read($job['variable'])['value'] ?? null;
        $start = $job['start'];
        if ((!is_int($now) && !is_float($now)) || (!is_int($start) && !is_float($start)) || abs($now - $start) < 0.0001) {
            return false;
        }
        return $job['moving'] === 0 || !self::reportsMoving($this->backend->read($job['moving'])['value'] ?? null);
    }

    /**
     * Fasst zwei Ergebnisse zu einem zusammen; die Zeilen stehen in der Reihenfolge der Auswahl.
     *
     * @param null|array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int} $first
     * @param array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int} $second
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    /**
     * Zwei Schritte an denselben Geräten (Lautstärke, dann Wiedergabe): Ein Gerät ist erreicht, wenn beide
     * Schritte es sind. Die Zeile kommt vom zweiten Schritt, außer der erste hat nicht geklappt.
     *
     * @return array{lines: array<int, string>, status: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private static function combineResults(array $first, array $second): array
    {
        $rank = ['reached' => 0, 'pending' => 1, 'failed' => 2];
        $result = ['lines' => [], 'status' => [], 'total' => $second['total'], 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($second['lines'] as $index => $line) {
            $a = $first['status'][$index] ?? 'reached';
            $b = $second['status'][$index] ?? 'reached';
            $status = $rank[$a] >= $rank[$b] ? $a : $b;
            $result['lines'][$index] = $a !== 'reached' ? ($first['lines'][$index] ?? $line) : $line;
            $result['status'][$index] = $status;
            $result[$status]++;
        }
        return $result;
    }

    private static function mergeResults(?array $first, array $second): array
    {
        if ($first === null) {
            return $second;
        }
        $lines = $first['lines'] + $second['lines'];
        ksort($lines);
        return [
            'lines'   => $lines,
            'status'  => ($first['status'] ?? []) + ($second['status'] ?? []),
            'total'   => $first['total'] + $second['total'],
            'reached' => $first['reached'] + $second['reached'],
            'pending' => $first['pending'] + $second['pending'],
            'failed'  => $first['failed'] + $second['failed'],
        ];
    }

    /**
     * Antwort mit der Kopfzeile „… sind jetzt an/aus/offen/geschlossen“.
     *
     * @param array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int} $result
     * @param list<string> $closing Schlusszeilen nach den Gerätezeilen
     * @return array{text: string, isError: bool}
     */
    private function switchAnswer(array $result, string $word, string $filter, array $closing = []): array
    {
        $head = $result['pending'] > 0
            ? sprintf($this->t('%d of %d devices are now %s, %d not confirmed yet (%s).'), $result['reached'], $result['total'], $word, $result['pending'], $filter)
            : sprintf($this->t('%d of %d devices are now %s (%s).'), $result['reached'], $result['total'], $word, $filter);
        return $this->answer($head, $result, $closing);
    }

    /**
     * Antwort mit der Kopfzeile „… auf N % gestellt“.
     *
     * @param array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int} $result
     * @param list<string> $closing Schlusszeilen nach den Gerätezeilen
     * @return array{text: string, isError: bool}
     */
    private function levelAnswer(array $result, float $percent, string $filter, array $closing = []): array
    {
        $head = $result['pending'] > 0
            ? sprintf($this->t('%d of %d devices set to %s %%, %d not confirmed yet (%s).'), $result['reached'], $result['total'], self::formatNumber($percent), $result['pending'], $filter)
            : sprintf($this->t('%d of %d devices set to %s %% (%s).'), $result['reached'], $result['total'], self::formatNumber($percent), $filter);
        return $this->answer($head, $result, $closing);
    }

    /**
     * @param array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int} $result
     * @param list<string> $closing
     * @return array{text: string, isError: bool}
     */
    private function answer(string $head, array $result, array $closing): array
    {
        // Ein Rollladen unterwegs zählt als „noch nicht bestätigt“, ist aber kein Problem.
        if ($result['failed'] > 0) {
            $this->problem = 'failed';
        } elseif ($result['pending'] - ($result['underway'] ?? 0) > 0) {
            $this->problem = 'not_confirmed';
        }
        return [
            'text'    => implode("\n", array_merge([$head], array_values($result['lines']), $closing)),
            'isError' => $result['failed'] > 0 && $result['reached'] === 0 && $result['pending'] === 0,
        ];
    }

    /**
     * Geräte, die zu Raum, Typ, Name und Etage passen. Der Raum darf ein Alias aus der Raumliste
     * sein, die Etage kommt nur aus der Raumliste.
     *
     * @return list<array{Name: string, Aliases: string, Room: string, Type: string, Invert: bool, ReadOnly: bool, roles: array<string, int>}>
     */
    public function find(string $room, string $type, string $name, string $floor = '', ?callable $accept = null): array
    {
        $nameKey = self::normalize($name);
        // Eine Angabe, von der nach dem Normalisieren nichts übrig bleibt („-“, „.“, NBSP), ist
        // kein fehlender Filter: Der Name trifft dann nichts, der Raum nur Geräte ohne Raum.
        if (trim($name) !== '' && $nameKey === '') {
            return [];
        }
        $byQuality = [];
        foreach ($this->entries as $entry) {
            // „Wie warm ist es?“ (type=temperature) findet auch die Ist-Temperatur der Thermostate.
            if ($type !== '' && $entry['Type'] !== $type && !($type === 'temperature' && $entry['Type'] === 'thermostat' && isset($entry['roles']['state']))) {
                continue;
            }
            if (trim($room) !== '' && !$this->rooms->matches($room, $entry['Room'])) {
                continue;
            }
            if ($floor !== '' && !$this->rooms->onFloor($floor, $entry['Room'])) {
                continue;
            }
            // Vor der Trefferstufe: Ein genauer Treffer auf ein ausgeschlossenes Gerät darf den
            // schwächeren auf ein zugelassenes nicht verdecken.
            if ($accept !== null && !$accept($entry)) {
                continue;
            }
            if ($this->onlyKey !== null && self::cardKey($entry) !== $this->onlyKey) {
                continue;
            }
            $quality = $nameKey === '' ? 3 : self::nameMatchQuality($entry['Name'], $entry['Aliases'], $nameKey);
            if ($quality > 0) {
                if ($nameKey !== '') {
                    $entry['MatchedAlias'] = self::matchedAlias($entry['Name'], $entry['Aliases'], $nameKey);
                }
                $byQuality[$quality][] = $entry;
            }
        }
        // Nur die beste Stufe zählt: „Stumme Steckdose“ meint genau dieses Gerät und nicht auch
        // jede andere Steckdose, deren Name in der Anfrage vorkommt.
        return $byQuality === [] ? [] : $byQuality[max(array_keys($byQuality))];
    }

    /** Kleinbuchstaben, Umlaute ausgeschrieben, Satzzeichen und doppelte Leerzeichen weg. */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '-' => ' ', '.' => ' ', '_' => ' ']);
        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Auswahl für schaltende Werkzeuge. Strenger als beim Lesen: ohne Filter passiert nichts,
     * Melder, Messwerte und Geräte mit „nur abfragen“ sind ausgenommen, und ein Name muss genau
     * ein Gerät treffen.
     *
     * @return array{error: string}|array{entries: list<array<string, mixed>>, filter: string}
     */
    private function selectControllable(array $arguments): array
    {
        $room = trim((string)($arguments['room'] ?? ''));
        $floor = trim((string)($arguments['floor'] ?? ''));
        $type = trim((string)($arguments['type'] ?? ''));
        $name = trim((string)($arguments['name'] ?? ''));

        // Geprüft wird, was der Aufrufer angegeben hat. Der Standardraum allein ist keine Auswahl,
        // und „all“ ohne weitere Angabe hieße „alles im Haus“.
        if (($room === '' || self::isAllRooms($room)) && $floor === '' && $type === '' && $name === '') {
            return ['error' => $this->t('Nothing was changed: give at least a room, a floor, a type or a name.')];
        }
        if ($type !== '' && !array_key_exists($type, self::TYPES)) {
            return ['error' => sprintf($this->t('Unknown type "%s". Allowed: %s.'), $type, implode(', ', self::CONTROLLABLE))];
        }
        if ($type !== '' && !in_array($type, self::CONTROLLABLE, true) && !array_any($this->entries, fn (array $e): bool => $e['Type'] === $type && $this->isControllable($e))) {
            return ['error' => sprintf($this->t('Nothing was changed: devices of type %s can only be read. Controllable types: %s.'), $type, implode(', ', self::CONTROLLABLE))];
        }

        if ($floor !== '' && !$this->rooms->knowsFloor($floor)) {
            return ['error' => $this->unknownFloor($floor)];
        }

        $room = $this->effectiveRoom($room, $name, $floor);
        $filter = $this->describeFilter($room, $type, $name, $floor);
        $entries = $this->find($room, $type, $name, $floor, fn (array $e): bool => $this->isControllable($e));
        if ($entries === []) {
            if ($this->find($room, $type, $name, $floor) !== []) {
                $this->problem = 'read_only';
                return ['error' => sprintf($this->t('Nothing was changed: the devices matching %s can only be read.'), $filter)];
            }
            $this->noMatch($room, $name);
            return ['error' => sprintf($this->t('No released device matches %s.'), $filter) . ' ' . $this->knownRoomsAndTypes()];
        }
        if ($name !== '' && count($entries) > 1 && $this->defaultRoom !== '') {
            // Wie der Bereich des sprechenden Geräts bei Home Assistant: Liegt genau ein Kandidat im
            // Standardraum, ist der gemeint.
            $here = array_values(array_filter($entries, fn (array $e): bool => $this->rooms->matches($this->defaultRoom, $e['Room'])));
            if (count($here) === 1) {
                $entries = $here;
            }
        }
        if ($name !== '' && count($entries) > 1) {
            // Mit Zustand wie jede andere Zeile: Der Assistent fragt dann nur nach den Geräten, bei
            // denen der Befehl etwas ändert (Wiederholung des Blindtests 08.10.2026, Befund N2).
            $candidates = array_map(fn (array $e): string => $this->line($e, $this->stateOf($e)['text']), $entries);
            // Den Raum zu nennen hilft nur, wenn die Kandidaten in mehr als einem Raum liegen.
            $text = count(array_unique(array_column($entries, 'Room'))) > 1
                ? 'Nothing was changed: %d devices match %s. Ask which one is meant or add the room:'
                : 'Nothing was changed: %d devices match %s. Ask which one is meant:';
            $this->problem = 'ambiguous';
            return ['error' => sprintf($this->t($text), count($entries), $filter) . "\n" . implode("\n", $candidates)];
        }
        // Sollen Fenster mit Antrieb fahren, gehören die Fenster nur mit Kontakt derselben Auswahl zu
        // den ausgelassenen: „alle Fenster zu“ darf nicht verschweigen, dass eines offen bleiben kann.
        $windowsWithoutDrive = 0;
        if ($name === '' && array_any($entries, static fn (array $e): bool => $e['Type'] === 'window')) {
            $windowsWithoutDrive = count($this->find($room, $type, $name, $floor, static fn (array $e): bool => $e['Type'] === 'window' && !isset($e['roles']['level']) && !$e['ReadOnly']));
        }
        return ['entries' => $entries, 'filter' => $filter, 'room' => $room, 'windowsWithoutDrive' => $windowsWithoutDrive];
    }

    /**
     * Lässt sich das Gerät schalten oder stellen? Ein Fenster nur, wenn es einen Antrieb hat, ein
     * Gerät (appliance) nur mit Schaltzustand; eine Wärmepumpe nur mit Leistung lässt sich abfragen.
     * Ein Text als Schaltzustand (Betriebsstatus eines Kochfelds) lässt sich nur lesen.
     */
    private function isControllable(array $entry): bool
    {
        if ($entry['ReadOnly']) {
            return false;
        }
        if ($entry['Type'] === 'appliance' && (!isset($entry['roles']['state']) || $this->textState($entry))) {
            return false;
        }
        if ($entry['Type'] === 'thermostat' && !isset($entry['roles']['setpoint'])) {
            return false;
        }
        return in_array($entry['Type'], self::CONTROLLABLE, true) || ($entry['Type'] === 'window' && isset($entry['roles']['level']));
    }

    /** Fährt das Gerät (Rollladen, Fenster mit Antrieb)? Dann ist seine Stufe ein Öffnungsgrad. */
    private static function moves(array $entry): bool
    {
        return $entry['Type'] === 'blind' || ($entry['Type'] === 'window' && isset($entry['roles']['level']));
    }

    /**
     * Rohwerte für ganz offen und ganz geschlossen. Beim Rollladen wie bisher (Darstellung, Profil
     * mit „.Reversed“, sonst kleinster Wert offen; der Haken dreht es um). Beim Fenster ist der
     * größte Wert offen, außer die Darstellung Rollladen sagt es ausdrücklich; der Haken gehört dort
     * zum Kontakt.
     *
     * @param null|array<string, mixed> $range
     * @return null|array{open: float, closed: float}
     */
    private static function travelOf(array $entry, ?array $range): ?array
    {
        if ($entry['Type'] === 'blind' || $range === null) {
            return self::travel($range, $entry['Invert']);
        }
        if (in_array($range['source'] ?? '', ['presentation', 'rotation'], true)) {
            return self::travel($range, false);
        }
        return self::travel(['open' => $range['max'], 'closed' => $range['min'], 'min' => $range['min'], 'max' => $range['max']], false);
    }

    /** Öffnungsgrad in Prozent aus dem Rohwert und den Enden aus travel(); ohne Begrenzung auf 0 bis 100. */
    private static function travelPercent(array $travel, int|float $value): float
    {
        return ($value - $travel['closed']) / ($travel['open'] - $travel['closed']) * 100.0;
    }

    /**
     * Klasse eines Öffnungsgrads: 0 offen, 1 teilweise offen, 2 geschlossen. Zustandstext, „aktiv“ und Zeitleiste nehmen
     * dieselben Grenzen, sonst hieße derselbe Stand hier „1 % offen“ und dort „geschlossen“.
     */
    private static function travelClass(float $percent): int
    {
        return $percent > 99.5 ? 0 : ($percent < 0.5 ? 2 : 1);
    }

    /** Öffnungsgrad 0 bis 100 eines fahrenden Geräts; null, wenn der Bereich unbekannt ist. */
    private function openPercent(array $entry, mixed $value): ?float
    {
        $variable = $entry['roles']['level'] ?? 0;
        if ($variable === 0 || (!is_int($value) && !is_float($value))) {
            return null;
        }
        $travel = self::travelOf($entry, $this->backend->range($variable));
        return $travel === null ? null : self::travelPercent($travel, $value);
    }

    /**
     * Löst das Stellen eines Geräts aus.
     *
     * @return array{entry: array<string, mixed>, variable: int, target: bool|int|float, start: int|float, updatedBefore: int, off: bool, note: ?string, slats?: array{variable: int, target: int|float, note: ?string}}
     */
    private function startLevelJob(array $entry, float $percent, ?float $slats = null): array
    {
        $job = ['entry' => $entry, 'variable' => 0, 'target' => 0, 'start' => 0, 'updatedBefore' => 0, 'off' => false, 'note' => null];
        $state = $entry['roles']['state'] ?? 0;
        $levelVariable = $entry['roles']['level'] ?? 0;
        $main = $this->backend->read($this->mainVariable($entry));
        if ($main === null && $this->mainVariable($entry) > 0) {
            $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $this->mainVariable($entry));
            return $job;
        }
        // Einen eigenen Schalter hat ein Gerät, dessen Fähigkeit „state“ ein Wahrheitswert ist.
        $hasSwitch = $state > 0 && $main !== null && is_bool($main['value']);

        // 0 % heißt bei einem Gerät mit eigenem Schalter „aus“. Der kleinste Stufenwert wäre dafür
        // falsch: Ein Matter-Dimmer kennt Stufe 1 bis 254 und leuchtet auf Stufe 1 noch.
        if ($percent <= 0.0 && $hasSwitch) {
            $job['variable'] = $state;
            $job['target'] = $entry['Invert'];
            $job['off'] = true;
            if ($main['value'] !== $job['target']) {
                $error = $this->backend->hasAction($state)
                    ? $this->backend->request($state, $job['target'])
                    : $this->t('cannot be switched (no switchable state variable)');
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                }
            }
            return $job;
        }

        $level = $levelVariable > 0 ? $this->backend->read($levelVariable) : null;
        $range = $levelVariable > 0 ? $this->backend->range($levelVariable) : null;
        if ($level === null || (!is_int($level['value']) && !is_float($level['value'])) || !$this->backend->hasAction($levelVariable)) {
            $job['note'] = $this->t('has no adjustable brightness or position');
            return $job;
        }
        if ($range === null) {
            $job['note'] = $this->t('failed: the value range of the level variable is unknown');
            return $job;
        }

        if (self::moves($entry)) {
            // Nach außen heißt Prozent bei Rollläden und Fenstern „wie weit offen“ (wie Home Assistant,
            // Burkhard 09.10.2026). Welcher Rohwert offen und welcher geschlossen ist, sagt die Anlage.
            $travel = self::travelOf($entry, $range);
            if ($travel === null) {
                $job['note'] = $this->t('failed: the value range of the level variable is unknown');
                return $job;
            }
            $target = $travel['closed'] + ($travel['open'] - $travel['closed']) * $percent / 100.0;
        } else {
            // Bei einem Licht ohne eigenen Schalter dreht „Umgekehrt“ die Richtung der Skala.
            $share = (!$hasSwitch && $entry['Invert'] ? 100.0 - $percent : $percent) / 100.0;
            $target = $range['min'] + ($range['max'] - $range['min']) * $share;
            // Ohne eigenen Schalter ist das Licht nur bei Stufe 0 aus (wie stateOf es liest). Beginnt
            // die Skala über 0 (Matter 1 bis 254), leuchtet die kleinste Stufe noch: nichts senden.
            if ($percent <= 0.0 && !$hasSwitch && $target > 0) {
                $job['note'] = sprintf($this->t('cannot be switched off (smallest level is %s, no switch state)'), self::formatNumber((float)$target));
                return $job;
            }
        }
        $job['variable'] = $levelVariable;
        $job['start'] = $level['value'];
        $job['updatedBefore'] = $this->backend->updated($levelVariable);
        $job['target'] = is_int($level['value']) ? (int)round($target) : round($target, 2);
        if ($slats === null || !isset($entry['roles']['slats'])) {
            $error = $this->backend->request($levelVariable, $job['target']);
        } else {
            // Lassen sich die Lamellen nicht stellen, fährt auch der Rollladen nicht: Ein halber Befehl wäre schwer zu
            // erklären. Sonst erst die Fahrt, dann die Lamellen, denn die Fahrt dreht sie mit (Zeptrion Air).
            $job['slats'] = $this->slatsJob($entry, $slats);
            if ($job['slats']['note'] !== null) {
                $job['note'] = $job['slats']['note'];
                return $job;
            }
            $error = $this->backend->requestInOrder([[$levelVariable, $job['target']], [$job['slats']['variable'], $job['slats']['target']]]);
        }
        if ($error !== null) {
            $job['note'] = sprintf($this->t('failed: %s'), $error);
        }
        return $job;
    }

    private function levelReached(array $job): bool
    {
        $now = $this->backend->read($job['variable'])['value'] ?? null;
        if (is_bool($job['target'])) {
            return $now === $job['target'];
        }
        return (is_int($now) || is_float($now)) && abs($now - $job['target']) < 0.006;
    }

    /**
     * Ein Rollladen fährt, wenn seine Position dem Ziel näher ist als beim Absenden, wenn sein
     * Fahrstatus „fährt“ meldet, oder, ohne Fahrstatus, wenn die Positionsvariable nach dem Befehl
     * aktualisiert wurde. Das Lebenszeichen braucht es für Homematic: Der Aktor meldet beim
     * Losfahren aus einer Endlage den unveränderten Wert (Mitschnitt nuc 08.10.2026).
     */
    private function isMoving(array $job): bool
    {
        if (!self::moves($job['entry']) || is_bool($job['target'])) {
            return false;
        }
        $now = $this->backend->read($job['variable'])['value'] ?? null;
        if ((is_int($now) || is_float($now)) && abs($now - $job['target']) < abs($job['start'] - $job['target'])) {
            return true;
        }
        $moving = $job['entry']['roles']['moving'] ?? 0;
        if ($moving > 0) {
            return self::reportsMoving($this->backend->read($moving)['value'] ?? null);
        }
        return $this->backend->updated($job['variable']) > $job['updatedBefore'];
    }

    /** Meldet ein Fahrstatus „fährt“? Wahrheitswert, Zahl ungleich 0 oder ein Text wie „UP“. */
    private static function reportsMoving(mixed $value): bool
    {
        return match (true) {
            is_bool($value)                  => $value,
            is_int($value), is_float($value) => $value != 0,
            is_string($value)                => !in_array(strtolower(trim($value)), self::NOT_MOVING_TEXTS, true),
            default                          => false,
        };
    }

    /**
     * Zustand eines Rollladens. Läuft eine gemerkte Fahrt noch, nennt er Ziel und Stand. Der Merker
     * fällt weg, wenn das Ziel erreicht ist, nach zwei Minuten, oder wenn der Fahrstatus seit 3 s
     * „steht“ meldet (am Wandtaster angehalten).
     */
    private function blindText(array $entry, array $main): string
    {
        $current = $this->levelText($entry, $main);
        $variable = $entry['roles']['level'] ?? 0;
        $movingVariable = $entry['roles']['moving'] ?? 0;
        $movingNow = $this->statusMoving($entry);
        $travel = $variable > 0 ? $this->backend->rememberedTravel($variable) : null;
        if ($travel !== null) {
            $now = $this->backend->now();
            $value = $main['value'];
            $reached = (is_int($value) || is_float($value)) && abs($value - $travel['target']) < 0.006;
            $expired = $now - $travel['since'] > self::TRAVEL_KEEP_MS;
            $stopped = $movingVariable > 0 && !$movingNow && $now - $travel['since'] > self::TRAVEL_STALE_MS
                && $now - $this->backend->updated($movingVariable) > self::TRAVEL_STALE_MS;
            if (!$reached && !$expired && !$stopped) {
                $this->blindMoving = true;
                return sprintf($this->t('moving to %s (currently %s)'), $this->levelText($entry, ['value' => $travel['target'], 'formatted' => '']), $current);
            }
            $this->backend->rememberTravel($variable, null);
        }
        $this->blindMoving = $movingNow;
        return $movingNow ? sprintf($this->t('moving (currently %s)'), $current) : $current;
    }

    /** @return int Zustandsvariable, die nach dem Stellen noch eingeschaltet werden muss; 0 = nichts zu tun */
    private function stateToSwitchOn(array $job): int
    {
        $entry = $job['entry'];
        $state = $entry['roles']['state'] ?? 0;
        if ($job['off'] || $state === 0) {
            return 0;
        }
        $main = $this->backend->read($state);
        if ($main === null || !is_bool($main['value']) || $main['value'] === !$entry['Invert'] || !$this->backend->hasAction($state)) {
            return 0;
        }
        return $state;
    }

    private function isSwitchedOn(array $job, int $state): bool
    {
        return ($this->backend->read($state)['value'] ?? null) === !$job['entry']['Invert'];
    }

    /** Die Variable, an der sich zeigt, ob es das Gerät gibt: der Zustand, sonst die Stufe (0 = keine). */
    private function mainVariable(array $entry): int
    {
        return $entry['roles']['state'] ?? $entry['roles']['level'] ?? $entry['roles']['playback'] ?? $entry['roles']['volume'] ?? $entry['roles']['energy'] ?? 0;
    }

    /**
     * Zustand eines Mediaplayers: „aus“, sonst Wiedergabe mit Titel und Interpret, dahinter Lautstärke
     * und Stumm („spielt „Titel“ von Interpret (Lautstärke 20 %, stumm)“). Aktiv ist ein Player, der
     * spielt, oder einer, der an ist und keinen Wiedergabezustand meldet. Das HomeAssistant-Modul hat
     * nur eine Befehlsvariable (Wert -1); dann steht kein Zustandswort da, wohl aber der Titel.
     *
     * @return array{text: string, active: ?bool}
     */
    private function mediaText(array $entry): array
    {
        $roles = $entry['roles'];
        $active = null;
        $words = [];
        $playing = $this->playbackPhase($entry);
        if (isset($roles['state'])) {
            $power = $this->backend->read($roles['state']);
            if ($power === null) {
                return ['text' => sprintf($this->t('not available (variable %d is missing)'), $roles['state']), 'active' => null];
            }
            $status = is_string($power['value']) ? (self::MEDIA_STATES[strtolower(trim($power['value']))] ?? null) : null;
            if (is_bool($power['value'])) {
                $active = $power['value'] !== $entry['Invert'];
                if (!$active) {
                    return ['text' => $this->t('off'), 'active' => false];
                }
            } elseif ($status !== null) {
                // Statustext des HomeAssistant-Moduls: playing, paused, idle, off …
                if ($status[2] === 'off') {
                    return ['text' => $this->t('off'), 'active' => false];
                }
                $active = $status[1];
                if ($this->playbackPhase($entry, false) === null) {
                    $words[] = $this->t($status[2]);
                }
            } else {
                // Ein/Aus als Zahl (Sony TV: „Standby“) bleibt der Anzeigetext.
                $words[] = $power['formatted'];
            }
        }
        $fromPlayback = isset($roles['playback']) ? $this->playbackPhase($entry, false) : null;
        if ($fromPlayback !== null) {
            $words[] = $this->t(['play' => 'playing', 'pause' => 'paused', 'stop' => 'stopped'][$fromPlayback]);
            $active = $fromPlayback === 'play';
        }
        $title = isset($roles['title']) ? trim((string)($this->backend->read($roles['title'])['value'] ?? '')) : '';
        $artist = isset($roles['artist']) ? trim((string)($this->backend->read($roles['artist'])['value'] ?? '')) : '';
        if ($title !== '' && $playing !== 'stop' && ($words === [] || $playing !== null)) {
            $words[] = $artist !== '' ? sprintf($this->t('"%s" by %s'), $title, $artist) : sprintf($this->t('"%s"'), $title);
        }
        $extras = [];
        if (isset($roles['volume'])) {
            $volume = $this->backend->read($roles['volume']);
            $range = $this->backend->range($roles['volume']);
            if ($volume !== null && $range !== null && $range['max'] > $range['min'] && (is_int($volume['value']) || is_float($volume['value']))) {
                // Ein Bereich in anderer Einheit (Denon in dB) steht mit dabei, sonst fehlt der Bezug zum Gerät.
                $unit = str_contains($volume['formatted'], '%') ? '' : ' = ' . preg_replace('/\s+/u', ' ', trim($volume['formatted']));
                $extras[] = sprintf($this->t('volume %s'), self::formatNumber(round(($volume['value'] - $range['min']) / ($range['max'] - $range['min']) * 100.0)) . ' %' . $unit);
            } elseif ($volume !== null) {
                $extras[] = sprintf($this->t('volume %s'), $volume['formatted']);
            }
        }
        if (isset($roles['mute']) && ($this->backend->read($roles['mute'])['value'] ?? false) === true) {
            $extras[] = $this->t('muted');
        }
        if ($words === [] && $active === true) {
            $words[] = $this->t('on');
        }
        $text = implode(' ', $words);
        if ($extras !== []) {
            // Hat der Player sonst nichts (Echo nur mit Lautstärke), ist das der Zustand: „(volume 40 %)“ hinter einer
            // leeren Stelle las ein Modell als „hat keinen Status angegeben“ (Vergleichslauf 13.11.2026).
            $text = $text === '' ? implode(', ', $extras) : $text . ' (' . implode(', ', $extras) . ')';
        }
        return ['text' => $text === '' ? '-' : $text, 'active' => $active];
    }

    /**
     * Wiedergabephase eines Mediaplayers: „play“, „pause“, „stop“ oder null. Zuerst der Wert der
     * Wiedergabevariable nach ihrem Profil, sonst der Statustext des HomeAssistant-Moduls (dessen
     * Wiedergabevariable ist nur ein Befehl und steht auf -1).
     */
    private function playbackPhase(array $entry, bool $withStatus = true): ?string
    {
        $roles = $entry['roles'];
        if (isset($roles['playback'])) {
            $value = $this->backend->read($roles['playback'])['value'] ?? null;
            $codes = self::PLAYBACK_CODES[(string)($this->backend->range($roles['playback'])['profile'] ?? '')] ?? [];
            $phase = is_int($value) ? array_search($value, array_intersect_key($codes, ['play' => 0, 'pause' => 0, 'stop' => 0]), true) : false;
            if ($phase !== false) {
                return $phase;
            }
        }
        if ($withStatus && isset($roles['state'])) {
            $value = $this->backend->read($roles['state'])['value'] ?? null;
            return is_string($value) ? (self::MEDIA_STATES[strtolower(trim($value))][0] ?? null) : null;
        }
        return null;
    }

    /** Ein Schaltzustand, den runSwitch schalten kann: Wahrheitswert mit Aktion (wie dort geprüft). */
    private function switchableState(array $entry): bool
    {
        $state = $entry['roles']['state'] ?? 0;
        return $state > 0 && is_bool($this->backend->read($state)['value'] ?? null) && $this->backend->hasAction($state);
    }

    /** Ein Mediaplayer, der bei off pausiert und bei on (mit type=media) fortsetzt: Wiedergabe ohne schaltbares Ein/Aus (B86). */
    public function pausesOnOff(array $entry): bool
    {
        return $entry['Type'] === 'media' && isset($entry['roles']['playback']) && !$this->switchableState($entry);
    }

    /**
     * Wiedergabebefehl an Mediaplayer: Play, Pause und Stop gelten als bestätigt, wenn die Phase
     * stimmt, Weiter und Zurück, wenn sich Wiedergabewert, Titel oder Interpret ändern. Gemessen am
     * nuc (Sonos Wintergarten, 10.10.2026): Sonos-Modul nach 0,1 s, HomeAssistant-Modul nach 0,9 s
     * (Statustext) bzw. 1,6 s (neuer Titel).
     *
     * Ein gemeldeter Fehlschlag geht der Variable vor, und sie zählt frühestens PLAYBACK_SETTLE_MS nach dem Senden
     * (B110): Das Sonos-Modul schreibt den Zielwert schon beim Senden. Lehnt das Gerät ab (leere Warteschlange,
     * UPnP-Fehler 701), stand „Play“ bis zu 4 s in der Variable, und das Werkzeug meldete „spielt“.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runPlayback(array $entries, string $command): array
    {
        $snapshot = function (array $entry): array {
            $roles = $entry['roles'];
            return array_map(fn (int $id): mixed => $this->backend->read($id)['value'] ?? null, array_intersect_key($roles, ['playback' => 0, 'title' => 0, 'artist' => 0]));
        };
        $jobs = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['playback'];
            $job = ['entry' => $entry, 'variable' => $variable, 'note' => null, 'done' => false, 'before' => [], 'sent' => 0];
            $current = $this->backend->read($variable);
            $profile = (string)($this->backend->range($variable)['profile'] ?? '');
            $codes = self::PLAYBACK_CODES[$profile] ?? null;
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif ($codes === null) {
                $job['note'] = sprintf($this->t('cannot be controlled (unknown playback profile %s)'), $profile === '' ? '-' : $profile);
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be controlled (playback has no action)');
            } elseif (!isset($codes[$command])) {
                $job['note'] = sprintf($this->t('does not support "%s"'), $command);
            } elseif (in_array($command, ['play', 'pause', 'stop'], true) && $this->playbackPhase($entry) === $command) {
                $job['note'] = $this->t(['play' => 'already playing', 'pause' => 'already paused', 'stop' => 'already stopped'][$command]);
                $job['done'] = true;
            } else {
                $job['before'] = $snapshot($entry);
                $job['sent'] = $this->backend->now();
                $error = $this->backend->request($variable, $codes[$command]);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                }
            }
            $jobs[$index] = $job;
        }

        if ($command === 'pause') {
            $sent = array_column(array_filter($jobs, static fn (array $job): bool => $job['note'] === null), 'variable');
            if ($sent !== []) {
                $this->backend->rememberPaused($sent);
            }
        }
        $reached = fn (array $job): bool => in_array($command, ['next', 'previous'], true)
            ? $snapshot($job['entry']) !== $job['before']
            : $this->playbackPhase($job['entry']) === $command;
        $this->waitUntil(function () use ($jobs, $reached): bool {
            foreach ($jobs as $job) {
                if ($job['note'] !== null || $this->backend->failure($job['variable']) !== null) {
                    continue;
                }
                if (!$reached($job) || $this->backend->now() - $job['sent'] < self::PLAYBACK_SETTLE_MS) {
                    return false;
                }
            }
            return true;
        });

        $result = ['lines' => [], 'status' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                // Erst der Fehlschlag, dann die Variable: Sie kann den Zielwert zeigen, obwohl das Gerät abgelehnt hat.
                $error = $this->backend->failure($job['variable']);
                $confirmed = $error === null && $reached($job);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $status = 'failed';
                } else {
                    $text = $this->stateOf($job['entry'])['text'];
                    $job['done'] = $confirmed;
                    $job['note'] = $confirmed ? $text : sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $text);
                    $status = $confirmed ? 'reached' : 'pending';
                }
            } else {
                $status = $job['done'] ? 'reached' : 'failed';
            }
            $result[$status]++;
            $result['status'][$index] = $status;
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        return $result;
    }

    /**
     * Fragt in kurzen Schritten nach, bis $done zutrifft oder die Wartezeit um ist.
     *
     * @return int gewartete Millisekunden
     */
    /**
     * Auswahl für „play“ ohne Raum, Etage und Name (Typ höchstens media): die Mediaplayer, die in der
     * letzten Stunde per Werkzeug pausiert wurden. null = keine solche Anfrage oder kein Merker.
     *
     * @return null|array{entries: list<array<string, mixed>>, filter: string}
     */
    private function recentlyPaused(array $arguments): ?array
    {
        foreach (['room', 'floor', 'name'] as $key) {
            if (trim((string)($arguments[$key] ?? '')) !== '') {
                return null;
            }
        }
        if (!in_array(trim((string)($arguments['type'] ?? '')), ['', 'media'], true)) {
            return null;
        }
        $since = $this->backend->now() - self::PAUSE_MEMORY_MS;
        $paused = array_keys(array_filter($this->backend->rememberedPaused(), static fn (int $at): bool => $at >= $since));
        $entries = array_values(array_filter($this->entries, fn (array $e): bool => $e['Type'] === 'media' && $this->isControllable($e) && in_array($e['roles']['playback'] ?? 0, $paused, true)));
        return $entries === [] ? null : ['entries' => $entries, 'filter' => $this->t('paused in the last hour')];
    }

    /**
     * Lautstärke von Mediaplayern in Prozent ihres Bereichs (Sonos-Modul 0 bis 100, HomeAssistant-
     * Modul 0 bis 1), absolut oder um Punkte geändert und an den Enden gekappt. Bestätigt, wenn die
     * Variable den Zielwert zeigt; gemessen am nuc nach 0,06 s (Sonos-Modul) bzw. 0,4 s (HA).
     *
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runVolume(array $entries, int|float|null $absolute, int|float|null $change): array
    {
        $jobs = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['volume'];
            $job = ['entry' => $entry, 'variable' => $variable, 'note' => null, 'done' => false, 'target' => 0.0, 'tolerance' => 0.0];
            $current = $this->backend->read($variable);
            $range = $this->backend->range($variable);
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif ($range === null || $range['max'] <= $range['min'] || (!is_int($current['value']) && !is_float($current['value']))) {
                $job['note'] = $this->t('cannot be set (unknown volume range)');
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be set (the volume has no action)');
            } else {
                $span = $range['max'] - $range['min'];
                $now = round(((float)$current['value'] - $range['min']) / $span * 100.0);
                $percent = $absolute !== null ? round((float)$absolute) : max(0.0, min(100.0, $now + round((float)$change)));
                $raw = $range['min'] + $percent / 100.0 * $span;
                // Im Raster der Variable senden: Das Denon-Modul lehnt -50.6 dB ab und nimmt -50.5 an
                // (Testbox 12.10.2026, Schritt 0.5 aus der Darstellung).
                $step = (float)($range['step'] ?? 0);
                if ($step > 0) {
                    $raw = max($range['min'], min($range['max'], $range['min'] + round(($raw - $range['min']) / $step) * $step));
                }
                $job['target'] = is_int($current['value']) ? (int)round($raw) : round($raw, 4);
                $job['tolerance'] = $span / 200.0;
                if ($percent == $now) {
                    $job['note'] = sprintf($this->t('already set to %s'), sprintf($this->t('volume %s'), self::formatNumber($percent) . ' %'));
                    $job['done'] = true;
                } else {
                    $error = $this->backend->request($variable, $job['target']);
                    if ($error !== null) {
                        $job['note'] = sprintf($this->t('failed: %s'), $error);
                    }
                }
            }
            $jobs[$index] = $job;
        }
        $reached = function (array $job): bool {
            $value = $this->backend->read($job['variable'])['value'] ?? null;
            return (is_int($value) || is_float($value)) && abs((float)$value - (float)$job['target']) < $job['tolerance'];
        };
        return $this->confirmJobs($jobs, $reached);
    }

    /**
     * Stumm ein oder aus. Die Stummvariable ist ein Wahrheitswert (Sonos-Modul „Mute“, HomeAssistant-
     * Modul „Stumm“); gemessen am nuc nach 0,03 s bzw. 0,5 s bestätigt.
     *
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function runMute(array $entries, bool $mute): array
    {
        $jobs = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles']['mute'];
            $job = ['entry' => $entry, 'variable' => $variable, 'note' => null, 'done' => false];
            $current = $this->backend->read($variable);
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif (!is_bool($current['value'])) {
                $job['note'] = $this->t('cannot be set (mute is not a switch)');
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be set (the mute switch has no action)');
            } elseif ($current['value'] === $mute) {
                $job['note'] = sprintf($this->t('already %s'), $this->t($mute ? 'muted' : 'not muted'));
                $job['done'] = true;
            } else {
                $error = $this->backend->request($variable, $mute);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                }
            }
            $jobs[$index] = $job;
        }
        return $this->confirmJobs($jobs, fn (array $job): bool => ($this->backend->read($job['variable'])['value'] ?? null) === $mute);
    }

    /**
     * Setzt einen Eintrag einer Auswahlvariable per Name (Betriebsart „mode“, Lüfterstufe „fan“). Der
     * Name trifft die Beschriftung oder den Wert, ohne Groß- und Kleinschreibung: „Hoch“ und „high“
     * treffen beide `High` des HomeAssistant-Moduls. Steht der Name in der anderen Auswahl des Geräts,
     * geht nichts hinaus, und die Zeile nennt das richtige Feld. Gemessen am Luftentfeuchter des nuc:
     * Lüfterstufe nach 0,5 bis 1,3 s, Modus nach 0,5 bis 0,8 s bestätigt.
     *
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int, caption: string}
     */
    private function runOption(array $entries, string $role, string $name): array
    {
        $other = $role === 'mode' ? 'fan' : 'mode';
        $key = self::normalize($name);
        $find = function (int $variable) use ($key): ?array {
            foreach ($this->backend->options($variable) ?? [] as [$value, $caption]) {
                if (self::normalize($caption) === $key || self::normalize((string)$value) === $key) {
                    return [$value, $caption];
                }
            }
            return null;
        };
        $jobs = [];
        $captions = [];
        foreach ($entries as $index => $entry) {
            $variable = $entry['roles'][$role];
            $job = ['entry' => $entry, 'variable' => $variable, 'note' => null, 'done' => false, 'target' => null];
            $current = $this->backend->read($variable);
            $options = $this->backend->options($variable);
            $hit = $options === null ? null : $find($variable);
            if ($current === null) {
                $job['note'] = sprintf($this->t('not available (variable %d is missing)'), $variable);
            } elseif ($options === null) {
                $job['note'] = $this->t('cannot be set (no entries known)');
            } elseif (!$this->backend->hasAction($variable)) {
                $job['note'] = $this->t('cannot be set (the variable has no action)');
            } elseif ($hit === null) {
                $otherVariable = $entry['roles'][$other] ?? 0;
                $job['note'] = $otherVariable > 0 && $find($otherVariable) !== null
                    ? sprintf($this->t($other === 'mode' ? '"%s" is a mode, give it as mode' : '"%s" is a fan speed, give it as fan_speed'), $name)
                    : sprintf($this->t('unknown entry "%s", known: %s'), $name, implode(', ', array_column($options, 1)));
            } else {
                $job['target'] = $hit[0];
                $captions[] = $hit[1];
                if ((string)$current['value'] === (string)$hit[0]) {
                    $job['note'] = sprintf($this->t('already set to %s'), $hit[1]);
                    $job['done'] = true;
                } else {
                    $error = $this->backend->request($variable, $hit[0]);
                    if ($error !== null) {
                        $job['note'] = sprintf($this->t('failed: %s'), $error);
                    }
                }
            }
            $jobs[$index] = $job;
        }
        $result = $this->confirmJobs($jobs, fn (array $job): bool => (string)($this->backend->read($job['variable'])['value'] ?? '') === (string)$job['target']);
        $result['caption'] = count(array_unique($captions)) === 1 ? $captions[0] : $name;
        return $result;
    }

    /**
     * Wartet gemeinsam auf alle ausgelösten Aufträge und baut die Zeilen: bestätigt mit dem neuen
     * Zustand, sonst „noch nicht bestätigt“ oder der gemeldete Fehlschlag.
     *
     * @param array<int, array<string, mixed>> $jobs je Gerät entry, variable, note (null = gesendet), done
     * @return array{lines: array<int, string>, total: int, reached: int, pending: int, failed: int}
     */
    private function confirmJobs(array $jobs, callable $reached): array
    {
        $this->waitUntil(function () use ($jobs, $reached): bool {
            foreach ($jobs as $job) {
                if ($job['note'] === null && !$reached($job) && $this->backend->failure($job['variable']) === null) {
                    return false;
                }
            }
            return true;
        });
        $result = ['lines' => [], 'status' => [], 'total' => count($jobs), 'reached' => 0, 'pending' => 0, 'failed' => 0];
        foreach ($jobs as $index => $job) {
            if ($job['note'] === null) {
                $confirmed = $reached($job);
                $error = $confirmed ? null : $this->backend->failure($job['variable']);
                if ($error !== null) {
                    $job['note'] = sprintf($this->t('failed: %s'), $error);
                    $status = 'failed';
                } else {
                    $text = $this->stateOf($job['entry'])['text'];
                    $job['done'] = $confirmed;
                    $job['note'] = $confirmed ? $text : sprintf($this->t('sent, but the device has not confirmed yet (currently %s)'), $text);
                    $status = $confirmed ? 'reached' : 'pending';
                }
            } else {
                $status = $job['done'] ? 'reached' : 'failed';
            }
            $result[$status]++;
            $result['status'][$index] = $status;
            $result['lines'][$index] = $this->line($job['entry'], $job['note']);
        }
        return $result;
    }

    private function waitUntil(callable $done, int $budgetMs = self::CONFIRM_TIMEOUT_MS): int
    {
        for ($waited = 0; $waited < $budgetMs && !$done(); $waited += self::CONFIRM_STEP_MS) {
            $this->backend->sleep(self::CONFIRM_STEP_MS);
        }
        return $waited;
    }

    /** 3 = Name oder Alias stimmt genau, 2 = enthält die Anfrage, 1 = kommt in der Anfrage vor, 0 = kein Treffer. */
    public static function nameMatchQuality(string $name, string $aliases, string $nameKey): int
    {
        $best = 0;
        if ($nameKey === '') {
            return 0;
        }
        foreach (array_merge([$name], explode(',', $aliases)) as $candidate) {
            $key = self::normalize($candidate);
            if ($key === '') {
                continue;
            }
            if ($key === $nameKey) {
                return 3;
            }
            if (str_contains($key, $nameKey)) {
                $best = max($best, 2);
            } elseif (preg_match('/(^| )' . preg_quote($key, '/') . '/u', $nameKey) === 1) {
                // Der Name muss in der Anfrage an einem Wortanfang stehen: „Esstischlampe“ trifft
                // „Esstisch“, „Außentemperatur“ trifft „Temperatur“ nicht (nuc, 14 Geräte).
                $best = max($best, 1);
            }
        }
        return $best;
    }

    /**
     * Der Alias, über den ein Gerät gefunden wurde, wenn er besser trifft als der Name selbst; sonst
     * null. „Probelicht“ ergibt „Probelicht“ (Testlampe), „Lampe“ beim Esstisch „Esstischlampe“, bei
     * der Testlampe nichts, weil schon der Name „Lampe“ enthält.
     */
    public static function matchedAlias(string $name, string $aliases, string $nameKey): ?string
    {
        $best = null;
        $bestQuality = self::nameMatchQuality($name, '', $nameKey);
        foreach (explode(',', $aliases) as $alias) {
            $quality = self::nameMatchQuality(trim($alias), '', $nameKey);
            if ($quality > $bestQuality) {
                $best = trim($alias);
                $bestQuality = $quality;
            }
        }
        return $best;
    }

    /** Name für die Antwortzeilen, bei einem Treffer über einen Alias mit diesem in Klammern. */
    private static function displayName(array $entry): string
    {
        $alias = $entry['MatchedAlias'] ?? null;
        if ($alias === null || $alias === '') {
            return $entry['Name'];
        }
        return $entry['Name'] . ' (' . str_replace('|', '/', self::singleLine($alias, self::VALUE_TEXT_LENGTH)) . ')';
    }

    /**
     * Zustand eines Geräts; hat es eine Leistung, steht sie in der Klammer dahinter („an (26.1 W)“,
     * „an (50 %, 12.4 W)“).
     *
     * @return array{text: string, active: ?bool}
     */
    private function stateOf(array $entry): array
    {
        if ($entry['Type'] === 'camera') {
            return ['text' => $this->cameraText($entry), 'active' => null];
        }
        // Ein Gerät nur mit Leistung (Wärmepumpe ohne Schaltzustand): die Leistung ist der Zustand. Ein Klimagerät ohne
        // Ist-Temperatur hat noch den Sollwert (B85), ein Luftentfeuchter die Zielfeuchte.
        $append = static function (array $state, string $text): array {
            $state['text'] = str_ends_with($state['text'], ')')
                ? substr($state['text'], 0, -1) . ', ' . $text . ')'
                : $state['text'] . ' (' . $text . ')';
            return $state;
        };
        // Innentemperatur eines Kühlgeräts: steht hinter Zustand und Leistung. Fehlt die Variable, sperrt
        // das Modul die Zeile schon vorher wie bei jeder Fähigkeit (findProblems); bleibt der Wert trotzdem aus, fehlt nur der Text.
        $inside = isset($entry['roles']['inside']) ? $this->backend->read($entry['roles']['inside']) : null;
        $insideText = $inside === null || $inside['formatted'] === '' ? null : sprintf($this->t('inside %s'), $inside['formatted']);
        if (isset($entry['roles']['power']) && array_diff(array_keys($entry['roles']), ['power', 'energy', 'inside', 'operation', 'remaining']) === []) {
            $power = $this->backend->read($entry['roles']['power']);
            $state = ['text' => $power === null ? sprintf($this->t('not available (variable %d is missing)'), $entry['roles']['power']) : $power['formatted'], 'active' => null];
            // Hausgerät ohne Steckdose: Der Betriebsstatus ist der Zustand, die Leistung steht dahinter, aktiv heißt „ein
            // Programm läuft“. Vorher suchte die Zeile eine Steckdose und meldete „variable 0 is missing“ (Code-Review
            // 05.12.2026, Befund 4). Ohne lesbaren Status bleibt es bei der Leistung.
            $running = $this->programRunning($entry);
            $operation = $power === null ? null : $this->operationText($entry, $running);
            if ($power !== null && $operation !== null) {
                $state = ['text' => $operation, 'active' => $running];
                $state = $power['formatted'] === '' ? $state : $append($state, $power['formatted']);
            }
            return $insideText === null || $power === null ? $state : $append($state, $insideText);
        }
        $state = $this->mainStateOf($entry);
        // Hausgerät mit Betriebsstatus (B117): Bei eingeschalteter Steckdose steht er hinter „on“, solange ein Programm
        // läuft auch die Restlaufzeit. Aktiv heißt dann „ein Programm läuft“, sonst zählte jede Steckdose, die immer an
        // ist. Bei ausgeschalteter Steckdose ist der Status alt. Steht der Status im Schaltzustand (B121), ist er allein
        // der Zustand.
        if ($this->statusAsState($entry)) {
            $running = $this->programRunning($entry);
            $state = ['text' => $this->operationText($entry, $running) ?? $state['text'], 'active' => $running];
        } elseif ($entry['Type'] === 'appliance' && isset($entry['roles']['operation']) && $state['active'] === true) {
            $running = $this->programRunning($entry);
            $operation = $this->operationText($entry, $running);
            if ($operation !== null) {
                $state['text'] .= ', ' . $operation;
                $state['active'] = $running ?? $state['active'];
            }
        }
        // Die Farbtemperatur nur bei eingeschaltetem Licht; ausgeschaltet meldet etwa das
        // HomeAssistant-Modul 0 K. Mit bekanntem Farbmodus nur der gültige Wert: Ein weißes Licht nannte sonst die
        // umgerechnete Farbe („2732 K, gelb“), ein farbiges eine alte Farbtemperatur (betreute Anlage 16.10.2026).
        $colorMode = $state['active'] === true && $entry['Type'] === 'light' ? $this->colorModeOf($entry) : null;
        if ($state['active'] === true && isset($entry['roles']['colortemp']) && $colorMode !== 'color') {
            $raw = $this->backend->read($entry['roles']['colortemp'])['value'] ?? null;
            if ((is_int($raw) || is_float($raw)) && $raw > 0) {
                $state = $append($state, $this->kelvinOf($entry['roles']['colortemp'], (float)$raw) . ' K');
            }
        }
        if ($state['active'] === true && isset($entry['roles']['color']) && $colorMode !== 'temperature') {
            $rgb = $this->backend->read($entry['roles']['color'])['value'] ?? null;
            $name = is_int($rgb) ? self::colorName($rgb) : null;
            if ($name !== null) {
                $state = $append($state, $this->t($name));
            }
        }
        // Fehlt die Hauptvariable, steht das schon im Zustand; ein Klimagerät ohne Ist-Temperatur hat keine (B85).
        // Einmal geprüft, und nur, wenn Leistung oder Innentemperatur dazukommen (Code-Review 13.11.2026, Befund 9).
        $main = $this->mainVariable($entry);
        $mainThere = (isset($entry['roles']['power']) || $insideText !== null) && ($main === 0 || $this->backend->read($main) !== null);
        $power = isset($entry['roles']['power']) && $mainThere ? $this->backend->read($entry['roles']['power']) : null;
        if ($power !== null && $power['formatted'] !== '') {
            $state = $append($state, $power['formatted']);
        }
        return $insideText !== null && $mainThere ? $append($state, $insideText) : $state;
    }

    /**
     * Aktiv (an, offen, erkannt) bei einem Wahrheitswert oder einer Zahl über 0. Der Haken „Umgekehrt“ dreht den
     * Wahrheitswert, bei Zahlen nur an Meldern: Dann ist 0 aktiv (Türstatus von Matter, 0 = Geöffnet). Ein Dimmer
     * ohne Schalter bleibt bei 0 aus. null = weder Wahrheitswert noch Zahl.
     */
    private static function activeValue(array $entry, mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value !== $entry['Invert'];
        }
        if (is_int($value) || is_float($value)) {
            return ($value > 0) !== ($entry['Invert'] && !in_array($entry['Type'], self::CONTROLLABLE, true));
        }
        return null;
    }

    /** Steht im Schaltzustand eines Hausgeräts ein Text? Dann gibt es keinen Schalter. */
    private function textState(array $entry): bool
    {
        return $entry['Type'] === 'appliance' && isset($entry['roles']['state']) && is_string($this->backend->read($entry['roles']['state'])['value'] ?? null);
    }

    /**
     * Ein Text im Schaltzustand eines Hausgeräts ist sein Betriebsstatus (B121, Kochfeld und Backofen ohne Steckdose am
     * nuc), und „aktiv“ heißt „ein Programm läuft“. Nicht, wenn der Betriebsstatus aus einer anderen Variable kommt: Ein
     * Gerät mit Zustand „Off“ und altem „Run“ meldete sonst „Läuft“ (Code-Review 21.12.2026, Befund 1).
     */
    private function statusAsState(array $entry): bool
    {
        return ($entry['roles']['operation'] ?? $entry['roles']['state'] ?? 0) === ($entry['roles']['state'] ?? 0) && $this->textState($entry);
    }

    /** Variable des Betriebsstatus: das eigene Feld, sonst der Schaltzustand, wenn er ein Text ist. null = keine. */
    private function operationVariable(array $entry): ?int
    {
        return $entry['roles']['operation'] ?? ($this->statusAsState($entry) ? $entry['roles']['state'] : null);
    }

    /**
     * Betriebsstatus eines Hausgeräts als Text, bei laufendem Programm ($running) mit der Restlaufzeit („Läuft, 2:50:00
     * left“); die Spülmaschine meldete auf „Bereit“ noch 2:30:00. null = kein Betriebsstatus oder kein Text.
     */
    private function operationText(array $entry, ?bool $running): ?string
    {
        $variable = $this->operationVariable($entry);
        $operation = $variable === null ? null : $this->backend->read($variable);
        if ($operation === null || $operation['formatted'] === '') {
            return null;
        }
        $text = $operation['formatted'];
        $remaining = $running === true && isset($entry['roles']['remaining']) ? $this->backend->read($entry['roles']['remaining']) : null;
        if ($remaining !== null && (is_int($remaining['value']) || is_float($remaining['value'])) && $remaining['value'] > 0 && $remaining['formatted'] !== '') {
            $text .= ', ' . sprintf($this->t('%s left'), $remaining['formatted']);
        }
        return $text;
    }

    /**
     * Läuft an einem Hausgerät ein Programm (B117)? Nur mit Betriebsstatus und, falls es eine Steckdose gibt,
     * eingeschalteter Steckdose. Ein Wahrheitswert gilt direkt, ein Text nach OPERATION_RUNNING und OPERATION_IDLE. null = unbekannt (kein
     * Betriebsstatus, Steckdose aus oder ein Wert, den das Modul nicht kennt); dann gilt der Schutz bei „off“ nicht.
     */
    private function programRunning(array $entry): ?bool
    {
        $variable = $entry['Type'] === 'appliance' ? $this->operationVariable($entry) : null;
        if ($variable === null) {
            return null;
        }
        if (isset($entry['roles']['state']) && !$this->statusAsState($entry) && self::activeValue($entry, $this->backend->read($entry['roles']['state'])['value'] ?? null) !== true) {
            return null;
        }
        $value = $this->backend->read($variable)['value'] ?? null;
        if (is_bool($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $parts = explode('.', $value);
        $word = (string)preg_replace('/[^a-z]/', '', strtolower((string)end($parts)));
        return match (true) {
            in_array($word, self::OPERATION_RUNNING, true) => true,
            in_array($word, self::OPERATION_IDLE, true)    => false,
            default                                        => null,
        };
    }

    /** @return array{text: string, active: ?bool} */
    private function mainStateOf(array $entry): array
    {
        if ($entry['Type'] === 'thermostat') {
            // Mit eigener Ein-Aus-Variable zählt sie (B116), sonst das Ventil
            return ['text' => $this->thermostatText($entry), 'active' => $this->switchedOn($entry) ?? $this->heatingActive($entry)];
        }
        if ($entry['Type'] === 'media') {
            return $this->mediaText($entry);
        }
        // Die Lüftung hat dieselbe Zeile wie der Luftentfeuchter, nur ohne Feuchte.
        if ($entry['Type'] === 'humidifier' || $entry['Type'] === 'fan') {
            return $this->humidifierText($entry);
        }
        $main = $this->backend->read($this->mainVariable($entry));
        if ($main === null) {
            return ['text' => sprintf($this->t('not available (variable %d is missing)'), $this->mainVariable($entry)), 'active' => null];
        }
        $words = self::TYPES[$entry['Type']] ?? null;
        // Die Stufe steht nur dann neben dem Zustand, wenn das Gerät beide Fähigkeiten hat.
        $level = isset($entry['roles']['state'], $entry['roles']['level']) ? $this->backend->read($entry['roles']['level']) : null;

        // Fenster nur mit Antrieb: offen, sobald es nicht ganz geschlossen ist.
        if ($entry['Type'] === 'window' && !isset($entry['roles']['state']) && isset($entry['roles']['level'])) {
            $open = $this->openPercent($entry, $main['value']);
            return ['text' => $this->blindText($entry, $main), 'active' => $open === null ? null : self::travelClass($open) !== 2];
        }
        if ($words !== null && is_bool($main['value'])) {
            $active = $main['value'] !== $entry['Invert'];
            $text = $this->t($active ? $words[0] : $words[1]);
            // Die Stufe nur, wenn sie etwas sagt: „offen (50 % gekippt)“, aber nicht „offen (offen)“.
            $levelText = $active && $level !== null ? $this->levelText($entry, $level) : '';
            if ($levelText !== '' && $levelText !== $text) {
                $text .= ' (' . $levelText . ')';
            }
            return ['text' => $text, 'active' => $active];
        }
        if ($words !== null && (is_int($main['value']) || is_float($main['value']))) {
            // Gerät nur mit Stufe (z. B. Dimmer ohne eigenen Schalter): an, sobald die Stufe über 0 liegt.
            $active = (bool)self::activeValue($entry, $main['value']);
            // Melder mit Einträgen (Türstatus von Matter: 0 Geöffnet, 1 Geschlossen, 5 Angelehnt …): der Eintrag in
            // Klammern, wenn er mehr sagt als das Wort, in beiden Zuständen.
            if (!in_array($entry['Type'], self::CONTROLLABLE, true) && $this->backend->options($this->mainVariable($entry)) !== null) {
                $text = $this->t($active ? $words[0] : $words[1]);
                $caption = trim($main['formatted']);
                $plain = array_merge(self::PLAIN_CAPTIONS[$active ? 0 : 1], [mb_strtolower($text)]);
                return ['text' => $caption === '' || in_array(mb_strtolower($caption), $plain, true) ? $text : $text . ' (' . $caption . ')', 'active' => $active];
            }
            // Eine RGBW-Leiste ohne Schalter leuchtet auch mit Weißkanal 0, wenn ihre Farbe nicht schwarz
            // ist (IPS-868 am nuc nach color=blue: White 0, Color 255, die Zeile sagte „aus“).
            if (!$active && isset($entry['roles']['color'])) {
                $rgb = $this->backend->read($entry['roles']['color'])['value'] ?? null;
                if (is_int($rgb) && self::colorName($rgb) !== null) {
                    return ['text' => $this->t($words[0]), 'active' => true];
                }
            }
            return ['text' => ($active ? $this->t($words[0]) . ' (' . $this->levelText($entry, $main) . ')' : $this->t($words[1])), 'active' => $active];
        }
        if ($entry['Type'] === 'blind') {
            $slats = isset($entry['roles']['slats']) ? ', ' . sprintf($this->t('slats %s'), $this->slatsText($entry)) : '';
            return ['text' => $this->blindText($entry, $main) . $slats, 'active' => null];
        }
        return ['text' => $main['formatted'], 'active' => null];
    }

    /**
     * Rohwerte, zwischen denen ein Rollladen fährt. Der Haken „Umgekehrt“ der Zeile dreht die von
     * der Anlage erkannte Richtung um.
     *
     * @param null|array<string, mixed> $range Ergebnis von DeviceBackend::range()
     * @return null|array{open: float, closed: float}
     */
    public static function travel(?array $range, bool $invert): ?array
    {
        if ($range === null) {
            return null;
        }
        $open = (float)($range['open'] ?? $range['min']);
        $closed = (float)($range['closed'] ?? $range['max']);
        if ($open === $closed) {
            return null;
        }
        return $invert ? ['open' => $closed, 'closed' => $open] : ['open' => $open, 'closed' => $closed];
    }

    /**
     * Stufe in Worten. Ein Rollladen rechnet selbst: „offen“, „geschlossen“ oder „70 % geschlossen“,
     * damit die Antwort zu dem passt, was verlangt wurde. Der Anzeigetext der Anlage taugt dafür
     * nicht, er zählt je Modul anders herum. Ein Licht rechnet ebenfalls selbst und rundet: Symcon
     * schneidet ab (Stufe 84 von 1 bis 254 sind 32,8 %, angezeigt „32 %“), und nach „auf 33 %“
     * stünde sonst „32 %“ in der Antwort. Ohne bekannten Bereich bleibt der Anzeigetext.
     *
     * @param null|array{value: mixed, formatted: string} $reading
     */
    private function levelText(array $entry, ?array $reading, string $unknown = ''): string
    {
        $formatted = $reading['formatted'] ?? $unknown;
        $value = $reading['value'] ?? null;
        $variable = $entry['roles']['level'] ?? 0;
        if ($variable === 0 || (!is_int($value) && !is_float($value))) {
            return $formatted;
        }
        $range = $this->backend->range($variable);
        if (!self::moves($entry)) {
            if ($range === null || $range['max'] <= $range['min']) {
                return $formatted;
            }
            $percent = ($value - $range['min']) / ($range['max'] - $range['min']) * 100.0;
            // Wie beim Stellen: „Umgekehrt“ dreht die Skala nur bei einem Licht ohne eigenen Schalter.
            if (!isset($entry['roles']['state']) && $entry['Invert']) {
                $percent = 100.0 - $percent;
            }
            return self::formatNumber(round(max(0.0, min(100.0, $percent)))) . ' %';
        }
        $travel = self::travelOf($entry, $range);
        if ($travel === null) {
            return $formatted;
        }
        // Öffnungsgrad: dieselbe Zahl, die ein Befehl mit percent nennt.
        $percent = self::travelPercent($travel, $value);
        if (($range['source'] ?? '') === 'rotation') {
            // Lamellen drehen zwischen außen und innen, „offen“ und „geschlossen“ passen dort nicht.
            return self::formatNumber(round($percent)) . ' %';
        }
        $tilt = $entry['Type'] === 'window' && $entry['Tilt'];
        $class = self::travelClass($percent);
        if ($class === 2) {
            return $this->t('closed');
        }
        if ($class === 0) {
            return $this->t($tilt ? 'tilted' : 'open');
        }
        return sprintf($this->t($tilt ? '%s %% tilted' : '%s %% open'), self::formatNumber(round($percent)));
    }

    /**
     * Werkzeug „show_camera“ (B102): das Standbild genau einer Kamera mit seiner Aufnahmezeit. Mehrere Treffer ergeben
     * die Kandidaten zur Rückfrage und kein Bild, damit nie das falsche gezeigt wird. Das Bild kommt, wie es im
     * Medienobjekt liegt, nur verkleinert (CameraImage); „image“ trägt es Base64-kodiert für den Bildblock der Antwort.
     *
     * @return array{text: string, isError: bool, image?: array{data: string, mimeType: string}}
     */
    public function camera(array $arguments): array
    {
        $found = $this->resolveCamera($arguments);
        if (isset($found['outcome'])) {
            return $found['outcome'];
        }
        $entry = $found['entry'];
        $picture = $this->cameraPicture($entry, CameraImage::MAX_WIDTH);
        if (isset($picture['outcome'])) {
            return $picture['outcome'];
        }
        return [
            'text'    => sprintf($this->t('%d device(s) found (%s).'), 1, $found['filter']) . "\n" . $this->line($entry, $this->cameraText($entry)),
            'isError' => false,
            'image'   => ['data' => base64_encode($picture['prepared']['data']), 'mimeType' => $picture['prepared']['mimeType']],
            // Für die Ansicht in der App: welche Kamera, nicht das Bild. Sie holt es über cameraPart() (camera_image).
            'structuredContent' => ['kind' => 'camera', 'images' => [$this->cameraMeta($entry, $picture['taken'])]] + $this->cameraViewTexts(),
        ];
    }

    /** Breite des Bildes für die Ansicht in der App und Länge eines Stücks in Base64-Zeichen. */
    public const CAMERA_VIEW_WIDTH = 960;
    public const CAMERA_PART = 100000;

    /**
     * Werkzeug „camera_image“, nur für die Seite der Ansicht (B102): ein Stück des Bildes einer Kamera als Base64. Ein
     * Werkzeugergebnis über rund 150.000 Zeichen erreicht die Seite bei claude.ai nicht, das Bild für das Modell hat über
     * 400.000; die Seite holt ihr Bild deshalb selbst, CAMERA_VIEW_WIDTH breit und in Stücken von CAMERA_PART Zeichen.
     * „device“ ist der Schlüssel aus show_camera; ohne ihn gelten Name und Raum wie dort (für einen Host, der der
     * Seite nur die Argumente des Aufrufs gibt). Ändert sich das Bild zwischen zwei Stücken, sieht die Seite das an
     * „taken“ und „total“ und beginnt neu.
     *
     * @return array{text: string, isError: bool, structuredContent?: array<string, mixed>}
     */
    public function cameraPart(array $arguments): array
    {
        $key = trim((string)($arguments['device'] ?? ''));
        $offset = max(0, (int)($arguments['offset'] ?? 0));
        if ($key !== '') {
            $entry = array_find($this->entries, static fn (array $e): bool => $e['Type'] === 'camera' && self::cardKey($e) === $key);
            if ($entry === null) {
                $this->problem = 'no_match';
                return $this->fail(sprintf($this->t('No released camera has the key %s.'), self::singleLine($key, 40)));
            }
        } else {
            $found = $this->resolveCamera($arguments);
            if (isset($found['outcome'])) {
                return $found['outcome'];
            }
            $entry = $found['entry'];
        }
        $picture = $this->cameraPicture($entry, self::CAMERA_VIEW_WIDTH);
        if (isset($picture['outcome'])) {
            return $picture['outcome'];
        }
        $data = base64_encode($picture['prepared']['data']);
        $total = strlen($data);
        if ($offset >= $total) {
            $this->problem = 'invalid';
            return $this->fail(sprintf($this->t('The image of camera "%s" has no part at %d.'), $entry['Name'], $offset));
        }
        return [
            'text'    => sprintf($this->t('Image of camera "%s": part %d of %d.'), $entry['Name'], intdiv($offset, self::CAMERA_PART) + 1, (int)ceil($total / self::CAMERA_PART)),
            'isError' => false,
            'structuredContent' => ['kind' => 'camera_part'] + $this->cameraMeta($entry, $picture['taken']) + $this->cameraViewTexts()
                + ['mimeType' => $picture['prepared']['mimeType'], 'total' => $total, 'offset' => $offset, 'data' => substr($data, $offset, self::CAMERA_PART)],
        ];
    }

    /**
     * Die eine Kamera, die Name, Raum und Etage meinen, oder die Absage: keine Kamera, kein Treffer (mit der Liste der
     * Kameras) oder mehrere (mit den Kandidaten zur Rückfrage).
     *
     * @return array{entry: array<string, mixed>, filter: string}|array{outcome: array{text: string, isError: bool}}
     */
    private function resolveCamera(array $arguments): array
    {
        $room = trim((string)($arguments['room'] ?? ''));
        $floor = trim((string)($arguments['floor'] ?? ''));
        $name = trim((string)($arguments['name'] ?? ''));
        $cameras = array_values(array_filter($this->entries, static fn (array $e): bool => $e['Type'] === 'camera'));
        if ($cameras === []) {
            $this->problem = 'no_match';
            return ['outcome' => $this->fail($this->t('No camera is released.'))];
        }
        if ($floor !== '' && !$this->rooms->knowsFloor($floor)) {
            return ['outcome' => $this->fail($this->unknownFloor($floor))];
        }
        $room = $this->effectiveRoom($room, $name, $floor);
        $filter = $this->describeFilter($room, 'camera', $name, $floor);
        $matches = $this->find($room, 'camera', $name, $floor);
        $lines = fn (array $entries): string => implode("\n", array_map(fn (array $e): string => $this->line($e, $this->cameraText($e)), $entries));
        if ($matches === []) {
            $this->noMatch($room, $name);
            return ['outcome' => $this->fail(sprintf($this->t('No released camera matches %s. Cameras:'), $filter) . "\n" . $lines($cameras))];
        }
        if (count($matches) > 1) {
            $this->problem = 'ambiguous';
            return ['outcome' => $this->fail(sprintf($this->t('%d cameras match %s, no image was fetched. Ask which one is meant:'), count($matches), $filter) . "\n" . $lines($matches))];
        }
        return ['entry' => $matches[0], 'filter' => $filter];
    }

    /**
     * Das Bild einer Kamera, höchstens $maxWidth breit, oder die Absage (kein Bild, nicht lesbar, zu groß).
     *
     * @return array{prepared: array{data: string, mimeType: string, width: int, height: int, scaled: bool}, taken: int}|array{outcome: array{text: string, isError: bool}}
     */
    private function cameraPicture(array $entry, int $maxWidth): array
    {
        $id = $entry['roles']['image'] ?? 0;
        $info = $id > 0 ? $this->backend->image($id) : null;
        $this->problem = 'failed'; // bleibt nur, wenn das Bild nicht kommt
        if ($info === null) {
            return ['outcome' => $this->fail(sprintf($this->t('The image of camera "%s" is not available (image %d is missing).'), $entry['Name'], $id))];
        }
        if (!$info['available'] || $info['size'] <= 0 || $info['updated'] <= 0) {
            return ['outcome' => $this->fail(sprintf($this->t('Camera "%s" has no image yet.'), $entry['Name']))];
        }
        $bytes = $this->backend->imageData($id);
        $prepared = $bytes === null ? ['error' => 'unreadable'] : CameraImage::prepare($bytes, null, null, $maxWidth);
        if (isset($prepared['error'])) {
            return ['outcome' => $this->fail(match ($prepared['error']) {
                'too_large' => sprintf($this->t('The image of camera "%s" is too large to be prepared here (%d x %d); choose a smaller image at the camera or its grabber.'), $entry['Name'], $prepared['width'] ?? 0, $prepared['height'] ?? 0),
                'format'    => sprintf($this->t('The image of camera "%s" has a format that cannot be delivered here.'), $entry['Name']),
                default     => sprintf($this->t('The image of camera "%s" could not be read.'), $entry['Name']),
            })];
        }
        $this->problem = null;
        return ['prepared' => $prepared, 'taken' => $info['updated']];
    }

    /**
     * Kamera für die Ansicht: Schlüssel, Raum, Name und Aufnahmezeit als Unix-Zeit (die Seite schreibt sie in der
     * Sprache des Clients).
     *
     * @return array{device: string, room: string, name: string, taken: int}
     */
    private function cameraMeta(array $entry, int $taken): array
    {
        return ['device' => self::cardKey($entry), 'room' => $entry['Room'], 'name' => $entry['Name'], 'taken' => $taken];
    }

    /** @return array{timeZone: string, labels: array<string, string>} Zeitzone der Anlage und die Texte der Ansicht */
    private function cameraViewTexts(): array
    {
        return ['timeZone' => date_default_timezone_get(), 'labels' => [
            'taken'   => $this->t('Image from %s'),
            'loading' => $this->t('Loading the image …'),
            'missing' => $this->t('The image cannot be shown here.'),
        ]];
    }

    /**
     * Zustand einer Kamera (B102): von wann ihr Standbild ist. Das Bild liegt als Medienobjekt in Symcon, wie alt es
     * sein darf, bestimmt der Anwender an der Quelle (Intervall, Ereignis); das Modul holt kein neues. Ohne Bild sagt
     * die Zeile das, statt eine Zeit zu nennen.
     */
    private function cameraText(array $entry): string
    {
        $id = $entry['roles']['image'] ?? 0;
        $image = $id > 0 ? $this->backend->image($id) : null;
        if ($image === null) {
            return sprintf($this->t('not available (image %d is missing)'), $id);
        }
        if (!$image['available'] || $image['size'] <= 0 || $image['updated'] <= 0) {
            return $this->t('no image available');
        }
        return sprintf($this->t('image from %s'), date('Y-m-d H:i', $image['updated']));
    }

    private function line(array $entry, string $text, int $maxLength = self::VALUE_TEXT_LENGTH): string
    {
        if ($entry['Type'] === 'camera') {
            $this->cameraNamed = true;
        }
        // Der Text kommt aus der Anlage (Anzeigetexte, Warnungen von Modulen) und kann von außen
        // gefüllt sein. Er darf das Format „eine Zeile je Gerät“ nicht zerbrechen.
        return ($entry['Room'] !== '' ? $entry['Room'] : '-') . ' | ' . self::displayName($entry) . ' | ' . $entry['Type'] . ' | ' . str_replace('|', '/', self::singleLine($text, $maxLength));
    }

    /** Steuerzeichen werden zu Leerzeichen, mehrere Leerzeichen zu einem; zu lange Texte enden mit „…“. */
    public static function singleLine(string $text, int $maxLength): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        $text = (string)preg_replace('/ {2,}/', ' ', $text);
        return mb_strlen($text) > $maxLength ? rtrim(mb_substr($text, 0, $maxLength - 1)) . '…' : $text;
    }

    /**
     * Fehlertext einer fehlgeschlagenen Aktion für den Assistenten: Von einer Exception eines fremden Moduls („Fatal
     * error: Uncaught Exception: … in <Datei>:<Zeile>“ mit Stacktrace) bleibt die Meldung. Pfade und Quelltextstellen der
     * Anlage gehören ins Log, nicht in die Antwort (Sonos am nuc, 13.11.2026). Jeder andere Text bleibt, wie er ist.
     */
    public static function errorText(string $text): string
    {
        // ohne /u: Ein Text mit ungültigem UTF-8 (CP850 eines Fremdmoduls) soll nicht verloren gehen
        if (preg_match('/^\s*(?:PHP )?Fatal error:\s+Uncaught\s+[\w\\\\]+:\s+(.*)$/s', $text, $found) !== 1) {
            return $text;
        }
        $message = (string)preg_replace('/\s*Stack trace:.*$/s', '', $found[1]);
        // gierig: Es zählt das letzte „ in “, eine Meldung darf selbst eines enthalten
        if (preg_match('/^(.+)\s+in\s+\S.*:\d+\s*$/s', $message, $cut) === 1) {
            $message = $cut[1];
        }
        return trim($message);
    }

    /** Ist die Raumangabe eine der Angaben für „das ganze Haus“? */
    public static function isAllRooms(string $room): bool
    {
        return in_array(self::normalize($room), self::ALL_ROOMS, true);
    }

    /**
     * Die Raumangabe, wie sie gilt: „all“ hebt jede Einschränkung auf; nennt der Aufruf weder
     * Raum noch Name noch Etage, gilt der Standardraum des Zugangs.
     */
    private function effectiveRoom(string $room, string $name, string $floor): string
    {
        if (self::isAllRooms($room)) {
            return '';
        }
        return $room === '' && $name === '' && $floor === '' ? $this->defaultRoom : $room;
    }

    private function unknownFloor(string $floor): string
    {
        $this->problem = 'unknown_floor';
        $floors = $this->rooms->floors();
        return sprintf($this->t('Unknown floor "%s". Known floors: %s.'), $floor, $floors === [] ? $this->t('(none)') : implode(', ', $floors));
    }

    /** Die Filterangabe nennt die Parameternamen des Werkzeugs und bleibt deshalb unübersetzt. */
    private function describeFilter(string $room, string $type, string $name, string $floor = ''): string
    {
        $parts = [];
        foreach (['room' => $room, 'floor' => $floor, 'type' => $type, 'name' => $name] as $key => $value) {
            if ($value !== '') {
                $parts[] = $key . '=' . $value;
            }
        }
        return $parts === [] ? $this->t('all devices') : implode(', ', $parts);
    }

    private function knownRoomsAndTypes(): string
    {
        $rooms = array_values(array_unique(array_filter(array_column($this->entries, 'Room'))));
        $types = array_values(array_unique(array_column($this->entries, 'Type')));
        sort($rooms);
        sort($types);
        $none = $this->t('(none)');
        $known = sprintf(
            $this->t('Known rooms: %s. Existing types: %s.'),
            $rooms === [] ? $none : implode(', ', $rooms),
            $types === [] ? $none : implode(', ', $types)
        );
        $floors = $this->rooms->floors();
        return $floors === [] ? $known : $known . ' ' . sprintf($this->t('Known floors: %s.'), implode(', ', $floors));
    }

    /** @return array{text: string, isError: bool} */
    /** Die letzte Abfrage traf bei gültigem Filter kein Gerät (Auskunft ohne Fehlerkennung). */
    private bool $nothingMatched = false;

    private function fail(string $text): array
    {
        $this->problem ??= 'invalid';
        return ['text' => $text, 'isError' => true];
    }

    /**
     * Was bei der letzten Anfrage nicht geklappt hat, für die Liste im Formular (Burkhard 12.10.2026):
     * unknown_room, unknown_name, unknown_floor, no_match, ambiguous, read_only, not_understood, left_out,
     * not_confirmed, failed, invalid; null, wenn alles erreicht ist. Ein Rollladen, der noch fährt, ist kein
     * Problem.
     */
    public function problem(): ?string
    {
        return $this->problem;
    }

    /**
     * Ob die letzte Anfrage eine Kamera mit ihrem Zustand genannt hat. Das Modul hängt dann für einen Zugang ohne
     * Kamerabilder den Grund an die Antwort, damit der Assistent ihn dem Anwender nennen kann.
     */
    public function namedCamera(): bool
    {
        return $this->cameraNamed;
    }

    /**
     * Werkzeug „show_chart“ (Backlog B63): der Verlauf von Messwerten als Diagramm. Das Modell bekommt die Kurzfassung
     * (Kopfzeile, je Messwert Minimum und Maximum), die Werte je Stunde, Tag oder Monat stehen in structuredContent für
     * die Seite des Diagramms (MCP Apps) und kosten keine Tokens. Ohne Zeitraum gilt heute.
     *
     * @return array{text: string, isError: bool, structuredContent?: array<string, mixed>}
     */
    public function chart(array $arguments): array
    {
        // Die Seite beschriftet Datum und Uhrzeit in der Zeitzone der Anlage; sie rechnet auch die Tagesgrenzen (Review
        // 14.10.2026: unterwegs standen Achsen und Heatmap-Zeilen in der Zone des Browsers)
        $result = $this->chartAny($arguments);
        if (isset($result['structuredContent'])) {
            $result['structuredContent']['timeZone'] = date_default_timezone_get();
        }
        return $result;
    }

    private function chartAny(array $arguments): array
    {
        // Summenkurve (B73): dasselbe Verbrauchsdiagramm je Tag (bis zwei Tage je Stunde), aufaddiert; ohne Zeitraum das
        // laufende Jahr
        $cumulative = ($arguments['cumulative'] ?? false) === true;
        // Der Leistungsverlauf eines Teils ist eine Linie je Sensor; Summen, Heatmap, Kosten und Vergleich rechnen mit Zählern
        if (trim((string)($arguments['part'] ?? '')) !== '' && trim((string)($arguments['type'] ?? '')) === self::POWER_TYPE
            && ($cumulative || ($arguments['heatmap'] ?? false) === true || ($arguments['costs'] ?? false) === true || trim((string)($arguments['compare'] ?? '')) !== '')) {
            return $this->fail($this->t('A power history of a part takes only a period or from and to.'));
        }
        unset($arguments['cumulative']);
        if (!$cumulative) {
            return $this->chartOf($arguments);
        }
        if (trim((string)($arguments['period'] ?? '')) === '' && trim((string)($arguments['from'] ?? '')) === '') {
            $arguments['period'] = 'this_year';
        }
        $span = trim((string)($arguments['period'] ?? '')) === self::NOW ? null : $this->periodSpan($arguments);
        if ($span === null) {
            return $this->fail($this->t('A cumulative chart needs a period or from and to.'));
        }
        $this->forceLevel = $span[1] - $span[0] <= 2 * 86400 ? 0 : 1;
        $basis = null;
        try {
            $result = $this->chartOf($arguments);
            // Für die Hochrechnung eines laufenden Zeitraums derselbe Zeitraum ein Jahr früher (Burkhard 13.10.2026: linear
            // unterschätzt über ein Jahr den Winter); mit compare=year_before steht er schon im Diagramm.
            if (!$result['isError'] && $span[1] > $this->backend->timestamp()) {
                if (trim((string)($arguments['compare'] ?? '')) === 'year_before') {
                    $basis = $result['structuredContent']['compare']['values'] ?? null;
                } else {
                    $before = $this->chartOf(['compare' => 'year_before'] + $arguments);
                    $basis = $before['isError'] ? null : ($before['structuredContent']['compare']['values'] ?? null);
                }
            }
        } finally {
            $this->forceLevel = null;
        }
        return $result['isError'] ? $result : $this->cumulativeOf($result, $span, $basis);
    }

    /**
     * Macht aus einem Verbrauchsdiagramm die Summenkurve: Summe je Abschnitt (alle positiven Teile, wie die Marke des
     * Vergleichs), aufaddiert, künftige Abschnitte leer. Läuft der Zeitraum noch, rechnet das Modul mit dem bisherigen
     * Mittel bis zum Ende hoch; ein Vergleich wird ebenso aufaddiert. Das Modell bekommt Stand, Hochrechnung und den
     * Vergleich zur selben Zeit.
     *
     * @param array{0: int, 1: int} $span
     * @param null|list<float> $basis Summe je Abschnitt desselben Zeitraums ein Jahr früher, für die Hochrechnung
     */
    private function cumulativeOf(array $result, array $span, ?array $basis = null): array
    {
        $chart = $result['structuredContent'] ?? [];
        if (($chart['kind'] ?? '') !== 'consumption') {
            return $this->fail($this->t('A cumulative chart needs a meter or the house consumption.'));
        }
        [$from, $end] = $span;
        $now = $this->backend->timestamp();
        $running = $end > $now;
        $unit = (string)($chart['unit'] ?? 'kWh');
        $format = static fn (float $v): string => $unit === '€' ? number_format($v, 2, '.', '') : self::formatNumber($v);
        $totals = static function (array $series, int $count): array {
            $sums = array_fill(0, $count, 0.0);
            foreach ($series as $s) {
                foreach ($s['values'] as $i => $v) {
                    $sums[$i] += max(0.0, (float)$v);
                }
            }
            return $sums;
        };
        $times = $chart['times'] ?? [];
        $values = [];
        $sum = 0.0;
        $last = -1;
        $sections = $totals($chart['series'] ?? [], count($times));
        foreach ($sections as $i => $v) {
            if ($running && $times[$i] > $now) {
                $values[$i] = null;
                continue;
            }
            $sum += $v;
            $values[$i] = round($sum, 3);
            $last = $i;
        }
        // Hochrechnung: mit dem Verlauf des Vorjahres, wenn es dort für mindestens 80 % der Abschnitte bis heute Werte gibt
        // (Stand × Vorjahr gesamt ÷ Vorjahr bis zur selben Zeit, der laufende Abschnitt anteilig; die Kurve folgt dem
        // Vorjahr), sonst linear mit dem bisherigen Mittel.
        $projection = null;
        $method = null;
        if ($running && $now > $from && $last >= 0) {
            $step = count($times) > 1 ? $times[1] - $times[0] : 86400;
            // Abschnitte ohne Vergleich (null) zählen weder im Vorjahr noch im Stand: Das Verhältnis kommt nur aus
            // Abschnitten, die beide Zeiträume haben (Review 14.10.2026: ein fehlender Tag verschob die Hochrechnung).
            $known = $basis === null ? [] : array_map(static fn (?float $v): bool => $v !== null, $basis);
            $basis = $basis === null ? null : array_map(static fn (?float $v): float => $v ?? 0.0, $basis);
            $covered = $basis === null ? 0 : count(array_filter(array_slice($basis, 0, $last + 1), static fn (float $v): bool => $v > 0));
            if ($basis !== null && $covered >= 0.8 * ($last + 1) && count($basis) >= count($times) - 1) {
                $before = [];
                $acc = 0.0;
                foreach ($basis as $i => $v) {
                    $acc += $v;
                    $before[$i] = $acc;
                }
                $share = min(1.0, max(0.0, ($now - $times[$last]) / $step));
                $then = ($before[$last - 1] ?? 0.0) + ($basis[$last] ?? 0.0) * $share;
                $thenKnown = ($basis[$last] ?? 0.0) * $share;
                $sumKnown = ($known[$last] ?? false) ? $sections[$last] : 0.0;
                for ($i = 0; $i < $last; $i++) {
                    if ($known[$i] ?? false) {
                        $thenKnown += $basis[$i];
                        $sumKnown += $sections[$i];
                    }
                }
                if ($then > 0 && $thenKnown > 0) {
                    $factor = $sumKnown / $thenKnown;
                    $projection = [[$now, round($sum, 3)]];
                    for ($i = $last + 1; $i < count($times) - 1 && $i < count($before); $i++) {
                        $projection[] = [$times[$i] + $step, round($sum + ($before[$i] - $then) * $factor, 3)];
                    }
                    $projection[] = [$end, round($sum + ((float)end($before) - $then) * $factor, 3)];
                    $method = 'year_before';
                }
            }
            if ($projection === null) {
                $projection = [[$now, round($sum, 3)], [$end, round($sum / (($now - $from) / ($end - $from)), 3)]];
                $method = 'linear';
            }
        }
        // Bei Kosten die Vergütung der Einspeisung als zweite Reihe, aufaddiert, mit dem Saldo im Text (Burkhard 13.10.2026)
        $revenue = null;
        $earned = 0.0;
        foreach ($chart['series'] ?? [] as $s) {
            if ($unit === '€' && ($s['key'] ?? '') === 'export') {
                $revenue = [];
                foreach ($s['values'] as $i => $v) {
                    if ($running && $times[$i] > $now) {
                        $revenue[$i] = null;
                        continue;
                    }
                    $earned -= min(0.0, (float)$v);
                    $revenue[$i] = round($earned, 3);
                }
            }
        }
        $total = $projection === null ? 0.0 : (float)end($projection)[1];
        $lines = [match ($method) {
            'year_before' => sprintf($this->t('So far %s %s, projected %s %s for the whole period (after the course of the year before).'), $format($sum), $unit, $format($total), $unit),
            'linear'      => sprintf($this->t('So far %s %s, projected %s %s for the whole period.'), $format($sum), $unit, $format($total), $unit),
            default       => sprintf($this->t('In total %s %s.'), $format($sum), $unit),
        }];
        if ($revenue !== null) {
            $lines[] = sprintf($this->t('Feed-in %s €, net %s €.'), $format($earned), $format($sum - $earned));
        }
        $compare = null;
        if (isset($chart['compare']['values'])) {
            $raw = $chart['compare']['values'];
            while ($raw !== [] && end($raw) === null) {
                array_pop($raw);
            }
            $running2 = 0.0;
            $cumulated = array_map(static function (?float $v) use (&$running2): float {
                $running2 += $v ?? 0.0;
                return round($running2, 3);
            }, $raw);
            $compare = ['label' => $chart['compare']['label'] ?? '', 'range' => $chart['compare']['range'] ?? null, 'values' => $cumulated];
            // Zur selben Zeit: der laufende Abschnitt anteilig wie der Stand (Review 14.10.2026: vorher ganz)
            $then = null;
            if ($last >= 0 && $cumulated !== []) {
                $index = min($last, count($cumulated) - 1);
                $then = $cumulated[$index];
                if ($running && $index === $last) {
                    $next = $times[$last + 1] ?? $end;
                    $then = ($cumulated[$last - 1] ?? 0.0) + (float)($raw[$last] ?? 0.0) * min(1.0, max(0.0, ($now - $times[$last]) / max(1, $next - $times[$last])));
                }
            }
            if ($then !== null && $then > 0) {
                $change = (int)round(($sum - $then) / $then * 100);
                $lines[] = sprintf($this->t('Comparison by the same time %s %s (%s%d %%).'), $format($then), $unit, $change >= 0 ? '+' : '', $change);
            }
        }
        $text = preg_replace('/\n[^\n]*$/', '', $result['text']) . "\n" . implode("\n", $lines) . "\n" . $this->t('The chart is shown in the chat.');
        return ['text' => $text, 'isError' => false, 'structuredContent' => [
            'kind'       => 'cumulative', 'title' => $chart['title'] ?? '', 'per' => $chart['per'] ?? 'day', 'unit' => $unit,
            'range'      => [$from, $end], 'times' => $times, 'values' => $values, 'revenue' => $revenue, 'projection' => $projection, 'projectionMethod' => $method, 'compare' => $compare,
            'labels'     => ($chart['labels'] ?? []) + ['projection' => $this->t('projection'), 'compare' => $this->t('comparison'), 'total' => $this->t($unit === '€' ? 'grid import' : 'cumulative'), 'revenue' => $this->t('grid export')],
        ]];
    }

    /** Überschrift eines Teils der Bilanz in der Summenzeile (B74). */
    private const PART_TITLES = ['grid' => 'Grid import', 'feed_in' => 'Grid export', 'pv' => 'Solar production', 'battery_charge' => 'Battery charge', 'battery_discharge' => 'Battery discharge'];

    /**
     * Prüft part (B74): bekannter Teil, Bilanz mit diesem Zähler, nur fürs ganze Haus, keine Punktwolke. Ohne part: Trifft
     * ein Name kein Gerät, ist aber ein Teil der Bilanz, kommt der Hinweis auf part. null = in Ordnung.
     */
    private function partError(string $part, array $arguments): ?string
    {
        $name = trim((string)($arguments['name'] ?? ''));
        if ($part === '') {
            if ($name === '' || $this->balance === [] || $this->find('', '', $name) !== []) {
                return null;
            }
            foreach (self::PARTS as $candidate => $key) {
                if (!isset($this->balance[$key])) {
                    continue;
                }
                $words = [$candidate, $this->t(self::BALANCE_TERMS[$key][1]), $this->t(self::PART_TITLES[$candidate])];
                if (in_array(mb_strtolower($name), array_map('mb_strtolower', $words), true)) {
                    return sprintf($this->t('"%s" is part of the energy balance, not a device: use part=%s without room, floor or name, as type only power.'), $name, $candidate);
                }
            }
            return null;
        }
        if (!isset(self::PARTS[$part])) {
            return sprintf($this->t('Unknown part "%s". Allowed: %s.'), $part, implode(', ', array_keys(self::PARTS)));
        }
        // type=power nimmt die Leistungssensoren des Teils, sonst gilt der Zähler
        $power = trim((string)($arguments['type'] ?? '')) === self::POWER_TYPE;
        if ($power && $this->partPowerSensors($part) === []) {
            return $this->t('A power history of this part needs a power variable in the energy balance.');
        }
        if (!$power && !isset($this->balance[self::PARTS[$part]])) {
            return $this->t('A part needs the energy balance with this meter.');
        }
        foreach ($power ? ['room', 'floor', 'name'] : ['room', 'floor', 'type', 'name'] as $field) {
            if (trim((string)($arguments[$field] ?? '')) !== '') {
                return $this->t('A part of the energy balance is only available for the whole house, without room, floor or name, as type only power.');
            }
        }
        if (trim((string)($arguments['versus'] ?? '')) !== '') {
            return $this->t('A scatter chart takes no part of the energy balance.');
        }
        return null;
    }

    /** Diagramm ohne Summenkurve. */
    private function chartOf(array $arguments): array
    {
        // Teil der Bilanz (B74): nur fürs ganze Haus. Ein Name, der ein Teil der Bilanz ist, bekommt den Hinweis auf part;
        // die Claude-App holte sich nach name=Einspeisung ohne Treffer 22 Monate einzeln über get_state (13.10.2026).
        $part = trim((string)($arguments['part'] ?? ''));
        unset($arguments['part']);
        $partError = $this->partError($part, $arguments);
        if ($partError !== null) {
            return $this->fail($partError);
        }
        // Kosten in Euro (B72): nur fürs ganze Haus und nur mit Strompreis in der Energiebilanz
        $costs = ($arguments['costs'] ?? false) === true;
        unset($arguments['costs']);
        if ($costs && $part !== '' && !in_array($part, ['grid', 'feed_in'], true)) {
            return $this->fail($this->t('Costs are only available for part=grid and part=feed_in.'));
        }
        if ($costs) {
            if ($this->priceVariable === 0 || $this->balance === []) {
                return $this->fail($this->t('Costs need an electricity price in the energy balance.'));
            }
            if ($this->priceUnitMissing()) {
                return $this->fail($this->priceUnitText());
            }
            foreach (['room', 'floor', 'type', 'name'] as $field) {
                if (trim((string)($arguments[$field] ?? '')) !== '') {
                    return $this->fail($this->t('Costs are only available for the whole house, without room, floor, type or name.'));
                }
            }
        }
        // Punktwolke (B70): versus nennt das Gerät der x-Achse; ohne Zeitraum der letzte Monat
        $versus = trim((string)($arguments['versus'] ?? ''));
        unset($arguments['versus']);
        if ($versus !== '') {
            if (trim((string)($arguments['period'] ?? '')) === '' && trim((string)($arguments['from'] ?? '')) === '') {
                $arguments['period'] = 'last_month';
            }
            return $this->scatter($arguments, $versus);
        }
        // Heatmap (B71): ein Wert je Stunde als Raster; ohne Zeitraum der letzte Monat
        $heatmap = ($arguments['heatmap'] ?? false) === true;
        unset($arguments['heatmap']);
        if ($heatmap) {
            if (trim((string)($arguments['period'] ?? '')) === '' && trim((string)($arguments['from'] ?? '')) === '') {
                $arguments['period'] = 'last_month';
            }
            return $this->heatmap($arguments, $costs, $part);
        }
        $period = trim((string)($arguments['period'] ?? ''));
        if ($period === self::NOW) {
            $filtered = array_filter(['room', 'floor', 'type', 'name'], static fn (string $field): bool => trim((string)($arguments[$field] ?? '')) !== '');
            if ($filtered === [] && $this->powerBalance !== []) {
                return $this->powerRings($arguments);
            }
            return $this->fail($this->t('A chart needs a period or from and to, now has no history.'));
        }
        if ($period === '' && trim((string)($arguments['from'] ?? '')) === '') {
            $arguments['period'] = 'today';
        }
        // Mehrere Räume mit Komma für einen Vergleich in einem Diagramm (Claude-App 12.10.2026 holte sich dafür zwei
        // Tabellen über get_state). Jeder Raum wird wie sonst gesucht; ein unbekannter steht im Text, die anderen werden
        // gezeichnet.
        $rooms = array_values(array_filter(array_map('trim', explode(',', (string)($arguments['room'] ?? ''))), static fn (string $room): bool => $room !== ''));
        // type=energy gibt es nur hier: Verbrauch je Gerät mit Zähler, gleich welchen Typs (Burkhard 12.10.2026)
        $byDevice = trim((string)($arguments['type'] ?? '')) === 'energy';
        if ($byDevice) {
            unset($arguments['type']);
        }
        if ($byDevice && count($rooms) > 1) {
            return $this->fail($this->t('A consumption chart takes one room at a time.'));
        }
        $compare = trim((string)($arguments['compare'] ?? ''));
        unset($arguments['compare']);
        if ($compare !== '' && !in_array($compare, self::COMPARES, true)) {
            return $this->fail(sprintf($this->t('Unknown compare "%s". Allowed: %s.'), $compare, implode(', ', self::COMPARES)));
        }
        if ($compare !== '' && count($rooms) > 1) {
            return $this->fail($this->t('A comparison takes one room at a time.'));
        }
        $this->chartByDevice = $byDevice;
        $this->chartCosts = $costs;
        $this->chartPart = $part;
        $this->chart = ['series' => []];
        $texts = [];
        $failures = [];
        try {
            foreach (count($rooms) > 1 ? $rooms : [null] as $room) {
                $state = $this->getState($room === null ? $arguments : ['room' => $room] + $arguments);
                if ($state['isError']) {
                    $failures[] = $state;
                    continue;
                }
                $texts[] = $state['text'];
            }
            $chart = $this->chart;
        } finally {
            $this->chart = null;
            $this->chartByDevice = false;
            $this->chartCosts = false;
            $this->chartPart = '';
        }
        if ($texts === []) {
            return $failures[0];
        }
        if (($chart['kind'] ?? '') === 'consumption' && count($rooms) > 1) {
            return $this->fail($this->t('A consumption chart takes one room at a time.'));
        }
        // Ventile eines Thermostats („extra“) zählen nicht mit: Sonst lehnte das Diagramm zweier Räume ab, das es vorher gab
        $counted = count(array_filter($chart['series'] ?? [], static fn (array $one): bool => !($one['extra'] ?? false)));
        if (($chart['kind'] ?? '') === 'history' && $counted > self::HISTORY_MAX) {
            return $this->fail(sprintf($this->t('Too many measured values (%d) for a history (%s). Give a room or a name, at most %d at a time.'), $counted, 'room=' . implode(', ', $rooms), self::HISTORY_MAX));
        }
        // Das Band des Sollwerts („extra“) zählt nicht mit und bleibt: Es gehört zu den Linien seines Thermostats
        $droppedBands = count(array_filter($chart['bands'] ?? [], static fn (array $one): bool => !($one['extra'] ?? false)));
        if ($droppedBands > self::TIMELINE_CHART_MAX) {
            if (($chart['series'] ?? []) === [] && $droppedBands === count($chart['bands'])) {
                return $this->fail(sprintf($this->t('Too many devices (%d) for a timeline chart. Give a room or a name, at most %d at a time.'), $droppedBands, self::TIMELINE_CHART_MAX));
            }
            // Neben Linien (Temperaturen einer Etage) oder dem Band eines Sollwerts fallen nur die übrigen Bänder weg: Seit
            // Rollläden eine Zeitleiste haben, wäre sonst das ganze Diagramm einer Etage abgelehnt.
            $chart['bands'] = array_values(array_filter($chart['bands'], static fn (array $one): bool => $one['extra'] ?? false));
            if ($chart['bands'] === []) {
                unset($chart['bands']);
            } elseif (($chart['series'] ?? []) === []) {
                // Übrig sind nur Bänder von Sollwerten: Der Titel zählte sonst die Geräte, deren Zeitleisten eben wegfielen
                // Der Filter stammt vom ersten Raum der Kommaliste, die Bänder aus allen
                $filter = (string)($chart['filter'] ?? '');
                if (count($rooms) > 1) {
                    $filter = (string)preg_replace('/\broom=[^,]*/', 'room=' . implode(', ', $rooms), $filter, 1);
                }
                $chart['title'] = sprintf($this->t('Timeline of %d setpoint(s) (%s).'), count($chart['bands']), $filter);
            }
        } else {
            $droppedBands = 0;
        }
        $result = ['text' => implode("\n", array_merge($texts, array_map(static fn (array $failure): string => (string)strtok($failure['text'], "\n"), $failures))), 'isError' => false];
        if ($droppedBands > 0) {
            $result['text'] .= "\n" . sprintf($this->t('%d timeline(s) are not in the chart, at most %d fit. Give a type or a name for them.'), $droppedBands, self::TIMELINE_CHART_MAX);
        }
        if (($chart['series'] ?? []) === [] && ($chart['bands'] ?? []) === []) {
            $this->problem = 'no_match';
            return $this->fail(sprintf($this->t('None of the matching devices has a history for a chart (%s).'), (string)($chart['filter'] ?? '')));
        }
        unset($chart['filter']);
        // Die Achse zeigt den ganzen Zeitraum, auch wenn er noch läuft; künftige Abschnitte bleiben leer (Layoutvergleich der
        // Diagramme 13.10.2026: „diese Woche“ am Dienstag ergab zwei sehr breite Balken).
        $span = $this->periodSpan($arguments);
        // Jede Art trägt ihren Zeitraum, die Seite schreibt ihn als Titelzeile darüber (Burkhard 13.10.2026 in der
        // Claude-App: „mir fehlt im diagramm das datum“)
        if ($span !== null && in_array($chart['kind'] ?? '', ['history', 'timeline', 'consumption'], true)) {
            $chart['range'] = $span;
        }
        if ($span !== null && ($chart['kind'] ?? '') === 'consumption') {
            self::padTimes($chart, $span[1]);
        }
        if ($part !== '' && ($chart['kind'] ?? '') !== 'history') {
            // Mit mehreren Quellen eine Reihe je Quelle (B82 Stufe c), die Zeile nennt die Summe aller
            $sum = array_sum(array_map(static fn (array $series): float => array_sum(array_map('floatval', $series['values'])), $chart['series'] ?? []));
            $result['text'] .= "\n" . $this->t(self::PART_TITLES[$part]) . ' ' . (($chart['unit'] ?? '') === '€' ? number_format($sum, 2, '.', '') . ' €.' : self::formatNumber($sum) . ' kWh.');
        }
        if ($compare !== '') {
            $result['text'] .= "\n" . $this->compareChart($chart, $arguments, $compare, $byDevice, $costs, $part);
        }
        $result['text'] .= "\n" . $this->t('The chart is shown in the chat.');
        return $result + ['structuredContent' => $chart];
    }

    /**
     * Vergleich zweier Zeiträume (B69): holt dasselbe Diagramm für den Vergleichszeitraum und legt es auf den Zeitraum.
     * Beim Verlauf bekommt jede Reihe „compare“ (Punkte, um den Abstand der Zeiträume verschoben), beim Verbrauch das
     * Diagramm „compare.values“ (Summe je Balken, über die Zeit zugeordnet, null ohne Vergleich; reicht der Vergleich
     * weiter, kommen Balken ohne Werte dazu). Zeitleisten haben keinen Vergleich. Zurück kommt der Text fürs Modell: der Vergleichszeitraum wie in
     * get_state und, solange der Zeitraum noch läuft, der Verbrauch bis zur selben Zeit.
     *
     * @param array<string, mixed> $chart
     */
    private function compareChart(array &$chart, array $arguments, string $compare, bool $byDevice, bool $costs = false, string $part = ''): string
    {
        $kind = (string)($chart['kind'] ?? '');
        if ($kind !== 'history' && $kind !== 'consumption') {
            return $this->t('There is no comparison for timelines.');
        }
        $window = $this->compareWindow($arguments, $compare);
        if ($window === null) {
            return $this->t('A comparison needs a period or whole days in from and to.');
        }
        [$from, $to, $mainFrom, $running, $shift] = $window;
        $label = date('Y-m-d', $from) . (date('Y-m-d', $from) === date('Y-m-d', $to) ? '' : ' – ' . date('Y-m-d', $to));
        $this->chart = ['series' => []];
        $this->chartByDevice = $byDevice;
        $this->chartCosts = $costs;
        $this->chartPart = $part;
        $this->chartParts = null;
        try {
            $state = $this->getState(['from' => date('Y-m-d', $from), 'to' => date('Y-m-d', $to)] + array_diff_key($arguments, ['period' => 0, 'from' => 0, 'to' => 0]));
            $other = $this->chart;
            $otherParts = $this->chartParts;
        } finally {
            $this->chartParts = null;
            $this->chart = null;
            $this->chartByDevice = false;
            $this->chartCosts = false;
            $this->chartPart = '';
        }
        $head = sprintf($this->t('Compared with %s:'), $label);
        if ($state['isError'] || ($other['kind'] ?? '') !== $kind) {
            return $head . "\n" . (string)strtok($state['text'], "\n");
        }
        $offset = $mainFrom - $from;
        $chart['compare'] = ['label' => $label, 'range' => [$from, $to + 1]];
        $chart['labels']['compare'] = $this->t('comparison');
        $text = $head . "\n" . $state['text'];
        if ($kind === 'history') {
            foreach ($chart['series'] as &$series) {
                foreach ($other['series'] ?? [] as $old) {
                    if ($old['room'] === $series['room'] && $old['name'] === $series['name'] && $old['unit'] === $series['unit']) {
                        $series['compare'] = array_map(static fn (array $p): array => [$p[0] + $offset, $p[1], $p[2], $p[3]], $old['points']);
                    }
                }
            }
            unset($series);
            return $text;
        }
        // Verbrauch: Summe je Balken wie im Stapel (alle positiven Teile, die Einspeisung liegt darunter), zugeordnet über
        // die Zeit und nicht über die Position (Review 14.10.2026: Ein Archiv, das erst im Vergleichszeitraum beginnt,
        // schob jeden Wert nach vorn). Ein Abschnitt ohne Vergleich bleibt null.
        $byTime = [];
        foreach ($other['times'] ?? [] as $i => $time) {
            $at = $shift($time);
            $byTime[$at] = $byTime[$at] ?? 0.0;
            foreach ($other['series'] ?? [] as $series) {
                $byTime[$at] += max(0.0, (float)($series['values'][$i] ?? 0));
            }
        }
        // Reicht der Vergleich weiter (ein Monat mit mehr Tagen davor), kommen Balken ohne Werte dazu
        $times = $chart['times'] ?? [];
        $extra = array_diff(array_keys($byTime), $times);
        if ($extra !== []) {
            $all = array_merge($times, $extra);
            sort($all);
            $position = array_flip($times);
            foreach ($chart['series'] as &$series) {
                $series['values'] = array_map(static fn (int $t) => isset($position[$t]) ? ($series['values'][$position[$t]] ?? 0) : 0, $all);
            }
            unset($series);
            $chart['times'] = $times = $all;
        }
        $values = array_map(static fn (int $t): ?float => $byTime[$t] ?? null, $times);
        $chart['compare']['values'] = $values;
        // Anteil eines Abschnitts bis zur selben Zeit: der laufende anteilig, künftige nicht (Review 14.10.2026: vorher
        // ganz, am 12.10. der ganze Oktober des Vorjahres)
        $now = $this->backend->timestamp();
        $last = (int)($chart['range'][1] ?? 0);
        $position = array_flip($times);
        $weight = static function (int $time) use ($running, $now, $last, $times, $position): float {
            if (!$running) {
                return 1.0;
            }
            $next = $times[($position[$time] ?? PHP_INT_MAX) + 1] ?? max($last, $time + 1);
            return $time < $now ? min(1.0, ($now - $time) / max(1, $next - $time)) : 0.0;
        };
        if ($running) {
            $sum = 0.0;
            foreach ($times as $i => $time) {
                if ($values[$i] !== null) {
                    $sum += $values[$i] * $weight($time);
                }
            }
            $text .= "\n" . sprintf($this->t('By the same time: %s %s.'), ($chart['unit'] ?? 'kWh') === '€' ? number_format($sum, 2, '.', '') : self::formatNumber($sum), $chart['unit'] ?? 'kWh');
        }
        // Ringe: Autarkie und Eigenverbrauch des Vergleichszeitraums, bis zur selben Zeit (Hardcopy 15.10.2026: Titel
        // „2026 · Vergleich 2025“, die Ringe zeigten nur 2026)
        if (isset($chart['rings']) && is_array($otherParts)) {
            $totals = [];
            foreach ($otherParts as $time => $parts) {
                $share = $weight($shift($time));
                foreach ($parts as $key => $kwh) {
                    $totals[$key] = ($totals[$key] ?? 0.0) + $kwh * $share;
                }
            }
            $house = 0.0;
            foreach (self::BALANCE_TERMS as $key => [$sign]) {
                $house += $sign * ($totals[$key] ?? 0.0);
            }
            $shares = $this->shares($totals, max(0.0, $house));
            foreach ($chart['rings'] as &$ring) {
                $value = $shares[$ring['key'] === 'autarky' ? 'autarky' : 'solar'] ?? null;
                if ($value !== null) {
                    $ring['compare'] = ['share' => $value];
                }
            }
            unset($ring);
            $line = $this->selfSufficiency($totals, max(0.0, $house));
            if ($running && $line !== null) {
                $text .= "\n" . sprintf($this->t('By the same time: %s'), $line);
            }
        }
        return $text;
    }

    /**
     * Punktwolke (B70, Burkhard 13.10.2026): je Abschnitt ein Punkt aus dem Wert des Geräts „versus“ (x) und dem Wert des
     * Geräts der übrigen Filter (y), ohne Filter dem Hausverbrauch der Bilanz. Abschnitte bis zwei Tage je Stunde, bis 400
     * Tage je Tag, sonst je Monat; stündlich ist eine Wärmepumpe kaum vorherzusagen (am nuc erklärte kein Modell mehr als
     * 13 %), je Tag erklärte der Knick 84 %. Das Modell bekommt den Zusammenhang in Worten, die Seite Punkte, Klassenmittel
     * und die Modellkurve.
     */
    private function scatter(array $arguments, string $versus): array
    {
        if (trim((string)($arguments['compare'] ?? '')) !== '' || str_contains((string)($arguments['room'] ?? ''), ',')) {
            return $this->fail($this->t('A scatter chart takes one room and no comparison.'));
        }
        $period = trim((string)($arguments['period'] ?? ''));
        $span = $period === self::NOW ? null : $this->periodSpan($arguments);
        if ($span === null) {
            return $this->fail($this->t('A scatter chart needs a period or from and to.'));
        }
        [$from, $end] = $span;
        $to = $end > $this->backend->timestamp() ? 0 : $end - 1;
        $level = $end - $from <= 2 * 86400 ? 0 : ($end - $from <= 400 * 86400 ? 1 : 3);
        $room = trim((string)($arguments['room'] ?? ''));
        $floor = trim((string)($arguments['floor'] ?? ''));
        $type = trim((string)($arguments['type'] ?? ''));
        $name = trim((string)($arguments['name'] ?? ''));
        $fromText = trim((string)($arguments['from'] ?? ''));
        $toText = trim((string)($arguments['to'] ?? ''));
        $when = $period !== '' ? ', period=' . $period : ', from=' . $fromText . ($toText === '' ? '' : ', to=' . $toText);

        $xMatches = $this->find('', '', $versus, '');
        if ($xMatches === []) {
            $this->noMatch('', $versus);
            return $this->fail(sprintf($this->t('No released device matches %s.'), 'versus=' . $versus));
        }
        if (count($xMatches) > 1) {
            return $this->scatterAmbiguous('versus=' . $versus, $xMatches);
        }
        if ($room === '' && $floor === '' && $type === '' && $name === '') {
            if ($this->balance === []) {
                return $this->fail($this->t('A scatter chart needs room, type or name for the y axis, or an energy balance for the house.'));
            }
            $filter = 'versus=' . $versus;
            $y = ['label' => $this->t('house consumption'), 'unit' => 'kWh', 'values' => []];
            foreach ($this->balanceParts($this->balance, $level, $from, $to) ?? [] as $time => $parts) {
                $sum = 0.0;
                foreach (self::BALANCE_TERMS as $key => [$sign]) {
                    $sum += $sign * ($parts[$key] ?? 0.0);
                }
                $y['values'][$time] = max(0.0, $sum);
            }
        } else {
            $room = $this->effectiveRoom($room, $name, $floor);
            $filter = $this->describeFilter($room, $type, $name, $floor) . ', versus=' . $versus;
            $yMatches = self::onePerState($this->findForReading($room, $type, $name, $floor));
            if ($yMatches === []) {
                $this->noMatch($room, $name);
                return $this->fail(sprintf($this->t('No released device matches %s.'), $this->describeFilter($room, $type, $name, $floor)));
            }
            if (count($yMatches) > 1) {
                return $this->scatterAmbiguous($this->describeFilter($room, $type, $name, $floor), $yMatches);
            }
            $y = $this->valueSeries($yMatches[0], $level, $from, $to);
            if ($y === null) {
                return $this->fail(sprintf($this->t('%s has no values for a scatter chart (only measured values, meters and power).'), $yMatches[0]['Room'] . ' · ' . $yMatches[0]['Name']));
            }
        }
        $x = $this->valueSeries($xMatches[0], $level, $from, $to);
        if ($x === null) {
            return $this->fail(sprintf($this->t('%s has no values for a scatter chart (only measured values, meters and power).'), $xMatches[0]['Room'] . ' · ' . $xMatches[0]['Name']));
        }

        $points = [];
        foreach ($y['values'] as $time => $value) {
            if (isset($x['values'][$time])) {
                $points[] = [round($x['values'][$time], 6), round($value, 6), $time];
            }
        }
        $per = self::HISTORY_LEVELS[$level][0];
        $head = sprintf($this->t('Scatter chart of %s (%s) against %s (%s) (%s), per %s: %d points.'), $y['label'], $y['unit'], $x['label'], $x['unit'], $filter . $when, $this->t($per), count($points));
        $model = self::scatterModel($points);
        $lines = [$head, $this->scatterSentence($model, $x, $y, count($points))];
        if ($points !== []) {
            $xs = array_column($points, 0);
            $ys = array_column($points, 1);
            $lines[] = sprintf($this->t('%s from %s to %s %s, %s from %s to %s %s.'), $x['label'], self::roughNumber(min($xs)), self::roughNumber(max($xs)), $x['unit'], $y['label'], self::roughNumber(min($ys)), self::roughNumber(max($ys)), $y['unit']);
        }
        $lines[] = $this->t('The chart is shown in the chat.');
        return ['text' => implode("\n", $lines), 'isError' => false, 'structuredContent' => [
            'kind'    => 'scatter', 'title' => $head, 'per' => $per, 'range' => [$from, $end],
            'x'       => ['label' => $x['label'], 'unit' => $x['unit']],
            'y'       => ['label' => $y['label'], 'unit' => $y['unit']],
            'points'  => $points,
            'classes' => self::scatterClasses($points),
            'model'   => $model,
            'labels'  => ['per' => $this->t($per), 'classes' => $this->t('class mean'), 'model' => $this->t('trend'), 'versus' => $this->t('against')],
        ]];
    }

    /**
     * Heatmap (B71, Burkhard 13.10.2026): ein Wert je Stunde als Raster, bis 62 Tage eine Zeile je Tag, darüber sieben Zeilen
     * Montag bis Sonntag mit dem Mittel je Wochentag und Stunde. Ein Gerät wie bei der Punktwolke, ohne Filter der
     * Hausverbrauch. Das Modell bekommt die stärkste und die schwächste Stunde im Mittel und Werktag gegen Wochenende (bei
     * Zählern je Tag summiert, sonst gemittelt), die Seite das Raster.
     */
    private function heatmap(array $arguments, bool $costs = false, string $part = ''): array
    {
        if (trim((string)($arguments['compare'] ?? '')) !== '' || str_contains((string)($arguments['room'] ?? ''), ',')) {
            return $this->fail($this->t('A heatmap takes one room and no comparison.'));
        }
        $period = trim((string)($arguments['period'] ?? ''));
        $span = $period === self::NOW ? null : $this->periodSpan($arguments);
        if ($span === null) {
            return $this->fail($this->t('A heatmap needs a period or from and to.'));
        }
        [$from, $end] = $span;
        $to = $end > $this->backend->timestamp() ? 0 : $end - 1;
        $room = trim((string)($arguments['room'] ?? ''));
        $floor = trim((string)($arguments['floor'] ?? ''));
        $type = trim((string)($arguments['type'] ?? ''));
        $name = trim((string)($arguments['name'] ?? ''));
        $fromText = trim((string)($arguments['from'] ?? ''));
        $toText = trim((string)($arguments['to'] ?? ''));
        $when = $period !== '' ? 'period=' . $period : 'from=' . $fromText . ($toText === '' ? '' : ', to=' . $toText);
        if ($room === '' && $floor === '' && $type === '' && $name === '') {
            if ($this->balance === []) {
                return $this->fail($this->t('A heatmap needs room, type or name, or an energy balance for the house.'));
            }
            $filter = $when;
            $series = ['label' => $this->t('house consumption'), 'unit' => 'kWh', 'values' => [], 'sum' => true];
            if ($costs) {
                $series = ['label' => $this->t('electricity costs'), 'unit' => '€', 'values' => $part === '' ? $this->costValues($from, $to, 'import') : [], 'sum' => true];
            }
            foreach ($costs ? [] : $this->balanceParts($this->balance, 0, $from, $to) ?? [] as $time => $parts) {
                $value = 0.0;
                foreach (self::BALANCE_TERMS as $key => [$sign]) {
                    $value += $sign * ($parts[$key] ?? 0.0);
                }
                $series['values'][$time] = $part === '' ? max(0.0, $value) : ($parts[self::PARTS[$part]] ?? 0.0);
            }
            if ($part !== '') {
                $series['label'] = $this->t(self::BALANCE_TERMS[self::PARTS[$part]][1]);
                if ($costs) {
                    $series['values'] = $this->costValues($from, $to, $part === 'grid' ? 'import' : 'revenue');
                }
            }
        } else {
            $room = $this->effectiveRoom($room, $name, $floor);
            $filter = $this->describeFilter($room, $type, $name, $floor) . ', ' . $when;
            $matches = self::onePerState($this->findForReading($room, $type, $name, $floor));
            if ($matches === []) {
                $this->noMatch($room, $name);
                return $this->fail(sprintf($this->t('No released device matches %s.'), $this->describeFilter($room, $type, $name, $floor)));
            }
            if (count($matches) > 1) {
                $this->problem = 'ambiguous';
                return $this->fail(sprintf($this->t('A heatmap needs exactly one device; %s matches %d: %s.'), $this->describeFilter($room, $type, $name, $floor), count($matches),
                    implode(', ', array_map(static fn (array $e): string => $e['Room'] . ' · ' . $e['Name'], $matches))));
            }
            $series = $this->valueSeries($matches[0], 0, $from, $to);
            if ($series === null) {
                return $this->fail(sprintf($this->t('%s has no values for a heatmap (only measured values, meters and power).'), $matches[0]['Room'] . ' · ' . $matches[0]['Name']));
            }
        }

        $dayCount = (int)round(($end - $from) / 86400);
        $mode = $dayCount <= 62 ? 'days' : 'weekdays';
        $rows = [];
        if ($mode === 'days') {
            for ($day = $from; $day < $end; $day = (int)strtotime('+1 day', $day)) {
                $rows[] = $day;
            }
        } else {
            $rows = [1, 2, 3, 4, 5, 6, 7];
        }
        $rowOf = $mode === 'days' ? array_flip(array_map(static fn (int $day): string => date('Y-m-d', $day), $rows)) : null;
        // Je Kästchen Summe und Anzahl: ein Zähler summiert die doppelte Stunde der Zeitumstellung, sonst gilt das Mittel;
        // im Wochenprofil ist jedes Kästchen ein Mittel.
        $sums = $counts = [];
        $hours = array_fill(0, 24, []);
        $daily = [];
        foreach ($series['values'] as $time => $value) {
            $row = $mode === 'days' ? ($rowOf[date('Y-m-d', $time)] ?? null) : (int)date('N', $time) - 1;
            if ($row === null) {
                continue;
            }
            $hour = (int)date('G', $time);
            $sums[$row][$hour] = ($sums[$row][$hour] ?? 0.0) + $value;
            $counts[$row][$hour] = ($counts[$row][$hour] ?? 0) + 1;
            $hours[$hour][] = $value;
            $daily[date('Y-m-d', $time)][] = $value;
        }
        $cells = [];
        $all = [];
        foreach (array_keys($rows) as $row) {
            $line = [];
            for ($hour = 0; $hour < 24; $hour++) {
                if (!isset($sums[$row][$hour])) {
                    $line[] = null;
                    continue;
                }
                $value = $mode === 'days' && $series['sum'] ? $sums[$row][$hour] : $sums[$row][$hour] / $counts[$row][$hour];
                $line[] = round($value, 6);
                $all[] = $value;
            }
            $cells[] = $line;
        }

        $head = $mode === 'days'
            ? sprintf($this->t('Heatmap of %s (%s) per hour (%s): %d days.'), $series['label'], $series['unit'], $filter, count($rows))
            : sprintf($this->t('Heatmap of %s (%s) per weekday and hour (%s): average over %d days.'), $series['label'], $series['unit'], $filter, $dayCount);
        $lines = [$head];
        $profile = [];
        foreach ($hours as $hour => $values) {
            if ($values !== []) {
                $profile[$hour] = array_sum($values) / count($values);
            }
        }
        if ($profile !== []) {
            $high = array_keys($profile, max($profile))[0];
            $low = array_keys($profile, min($profile))[0];
            $hourText = static fn (int $h): string => sprintf('%02d:00–%02d:00', $h, ($h + 1) % 24);
            $lines[] = sprintf($this->t('On average highest at %s (%s %s), lowest at %s (%s %s).'), $hourText($high), self::roughNumber($profile[$high]), $series['unit'], $hourText($low), self::roughNumber($profile[$low]), $series['unit']);
            // Werktag gegen Wochenende: Zähler je Tag summiert, sonst das Mittel aller Werte
            $weekday = $weekend = [];
            foreach ($daily as $day => $values) {
                $part = $series['sum'] ? [array_sum($values)] : $values;
                if ((int)date('N', (int)strtotime($day)) >= 6) {
                    $weekend = array_merge($weekend, $part);
                } else {
                    $weekday = array_merge($weekday, $part);
                }
            }
            if ($weekday !== [] && $weekend !== []) {
                $lines[] = sprintf($this->t($series['sum'] ? 'Per day on weekdays %s %s, at weekends %s %s.' : 'On weekdays %s %s on average, at weekends %s %s.'),
                    self::roughNumber(array_sum($weekday) / count($weekday)), $series['unit'], self::roughNumber(array_sum($weekend) / count($weekend)), $series['unit']);
            }
        }
        $lines[] = $this->t('The chart is shown in the chat.');
        return ['text' => implode("\n", $lines), 'isError' => false, 'structuredContent' => [
            'kind'   => 'heatmap', 'title' => $head, 'mode' => $mode, 'range' => [$from, $end],
            'label'  => $series['label'], 'unit' => $series['unit'], 'rows' => $rows, 'cells' => $cells,
            'min'    => $all === [] ? null : min($all), 'max' => $all === [] ? null : max($all),
            'scale'  => $series['unit'] === '°C' ? 'diverging' : 'sequential',
            // Farbskala bis zum 95. Perzentil, sonst ließen einzelne Spitzen fast alle Kästchen weiß (Hausverbrauch am nuc)
            'cap'    => $all === [] ? null : self::percentile($all, 0.95),
        ]];
    }

    /** Wert beim Anteil $share der sortierten Werte (0,95 = 95. Perzentil), ohne Zwischenwerte. */
    private static function percentile(array $values, float $share): float
    {
        sort($values);
        return (float)$values[(int)floor($share * (count($values) - 1))];
    }

    /**
     * Treffer, die dieselbe Variable als Zustand lesen, sind für ein Diagramm aus genau einem Gerät eins; der erste der
     * Liste bleibt. Im Keller am nuc lesen Raumfühler und Thermostat #26722, mit dem Klima des Raums lehnten Heatmap und
     * Punktwolke „2 Geräte“ ab (Code-Review 13.11.2026). Geräte ohne Zustand bleiben alle.
     *
     * @param list<array<string, mixed>> $matches
     * @return list<array<string, mixed>>
     */
    private static function onePerState(array $matches): array
    {
        $seen = [];
        return array_values(array_filter($matches, static function (array $entry) use (&$seen): bool {
            $state = $entry['roles']['state'] ?? 0;
            if ($state <= 0) {
                return true;
            }
            if (isset($seen[$state])) {
                return false;
            }
            return $seen[$state] = true;
        }));
    }

    /** Absage, wenn eine Achse mehr als ein Gerät trifft, mit den Kandidaten. */
    private function scatterAmbiguous(string $filter, array $matches): array
    {
        $this->problem = 'ambiguous';
        $names = array_map(static fn (array $e): string => $e['Room'] . ' · ' . $e['Name'], $matches);
        return $this->fail(sprintf($this->t('A scatter chart needs exactly one device per axis; %s matches %d: %s.'), $filter, count($matches), implode(', ', $names)));
    }

    /**
     * Wertereihe eines Geräts für die Punktwolke: Messwert (Mittel des Abschnitts), sonst Zähler (Verbrauch in kWh), sonst
     * Leistung (Mittel). Zustände wie an/aus haben keine. null = keine Werte.
     *
     * @return null|array{label: string, unit: string, values: array<int, float>}
     */
    private function valueSeries(array $entry, int $level, int $from, int $to): ?array
    {
        $roles = $entry['roles'];
        $label = $entry['Room'] . ' · ' . $entry['Name'];
        $average = function (int $variable) use ($label, $level, $from, $to): ?array {
            $history = $this->historyRows($variable, $level, $from, $to);
            if ($history === null) {
                return null;
            }
            $values = [];
            foreach ($history['rows'] as $row) {
                $values[$row['time']] = $row['avg'];
            }
            return ['label' => $label, 'unit' => trim($history['unit']), 'values' => $values, 'sum' => false];
        };
        if (self::isMeasured($entry) && !$this->isTimed($entry)) {
            return $average($roles['state']);
        }
        if (isset($roles['energy'])) {
            $series = $this->counterRows($roles['energy'], $level, $from, $to);
            if ($series === null || !self::isEnergyUnit($series['unit'])) {
                return null;
            }
            $values = [];
            foreach ($series['rows'] as $row) {
                $values[$row['time']] = (float)self::kilowattHours(['sum' => $row['sum'], 'unit' => $series['unit']]);
            }
            return ['label' => $label, 'unit' => 'kWh', 'values' => $values, 'sum' => true];
        }
        if (isset($roles['power'])) {
            return $average($roles['power']);
        }
        return null;
    }

    /**
     * Zusammenhang der Punkte: linear (y = a + b·x) und mit Knick (y = a + b·max(0, c − x) bzw. max(0, x − c)), c im Raster
     * eines Hundertstels der Spanne zwischen dem 10. und 90. Perzentil. Der Knick gilt, wenn er mindestens 5 Prozentpunkte
     * mehr erklärt. Unter 10 Punkten oder ohne Streuung in x gibt es kein Modell.
     *
     * @param list<array{0: float, 1: float, 2: int}> $points
     * @return array{type: string, a?: float, b?: float, c?: float, r2?: float}
     */
    private static function scatterModel(array $points): array
    {
        if (count($points) < 10) {
            return ['type' => 'none'];
        }
        $fit = static function (array $q): ?array {
            $n = count($q);
            $mx = array_sum(array_column($q, 0)) / $n;
            $my = array_sum(array_column($q, 1)) / $n;
            $sxy = $sxx = 0.0;
            foreach ($q as [$x, $y]) {
                $sxy += ($x - $mx) * ($y - $my);
                $sxx += ($x - $mx) ** 2;
            }
            return $sxx > 0 ? [$my - $sxy / $sxx * $mx, $sxy / $sxx] : null;
        };
        $explained = static function (callable $f) use ($points): float {
            $my = array_sum(array_column($points, 1)) / count($points);
            $sse = $sst = 0.0;
            foreach ($points as [$x, $y]) {
                $sse += ($y - $f($x)) ** 2;
                $sst += ($y - $my) ** 2;
            }
            return $sst > 0 ? 1 - $sse / $sst : 0.0;
        };
        $line = $fit($points);
        if ($line === null) {
            return ['type' => 'none'];
        }
        [$a, $b] = $line;
        $best = ['type' => 'linear', 'a' => $a, 'b' => $b, 'r2' => $explained(static fn (float $x): float => $a + $b * $x)];
        $xs = array_column($points, 0);
        sort($xs);
        $step = ($xs[count($xs) - 1] - $xs[0]) / 100;
        $knee = null;
        foreach (['knee_below' => -1, 'knee_above' => 1] as $type => $sign) {
            for ($c = $xs[(int)floor(count($xs) * 0.1)]; $c <= $xs[(int)floor(count($xs) * 0.9)] + 1e-9; $c += $step) {
                $part = $fit(array_map(static fn (array $p): array => [max(0.0, $sign * ($p[0] - $c)), $p[1]], $points));
                if ($part === null) {
                    continue;
                }
                [$ka, $kb] = $part;
                $r2 = $explained(static fn (float $x): float => $ka + $kb * max(0.0, $sign * ($x - $c)));
                if ($knee === null || $r2 > $knee['r2']) {
                    $knee = ['type' => $type, 'a' => $ka, 'b' => $kb, 'c' => $c, 'r2' => $r2];
                }
            }
        }
        return $knee !== null && $knee['r2'] >= $best['r2'] + 0.05 ? $knee : $best;
    }

    /** Der Zusammenhang in Worten fürs Modell. */
    private function scatterSentence(array $model, array $x, array $y, int $count): string
    {
        if ($model['type'] === 'none') {
            return sprintf($this->t('Too few points for a relation (%d).'), $count);
        }
        $share = (int)round($model['r2'] * 100);
        if ($model['r2'] < 0.1) {
            return sprintf($this->t('No clear relation between the two (explains %d %%).'), $share);
        }
        return match ($model['type']) {
            'knee_below' => sprintf($this->t('Below about %s %s, %s rises by about %s %s per %s lower; above it stays at about %s %s (explains %d %%).'),
                self::roughNumber($model['c']), $x['unit'], $y['label'], self::roughNumber($model['b']), $y['unit'], $x['unit'], self::roughNumber($model['a']), $y['unit'], $share),
            'knee_above' => sprintf($this->t('Above about %s %s, %s rises by about %s %s per %s higher; below it stays at about %s %s (explains %d %%).'),
                self::roughNumber($model['c']), $x['unit'], $y['label'], self::roughNumber($model['b']), $y['unit'], $x['unit'], self::roughNumber($model['a']), $y['unit'], $share),
            default => sprintf($this->t('Per %s more, %s changes by about %s %s (explains %d %%).'), $x['unit'], $y['label'], self::roughNumber($model['b']), $y['unit'], $share),
        };
    }

    /**
     * Klassenmittel: y gemittelt je Klasse von x, Breite die nächste runde Zahl (1, 2, 5 × 10ⁿ) über einem Zwölftel der
     * Spanne. Je Klasse [von, bis, Mittel, Anzahl].
     *
     * @return list<array{0: float, 1: float, 2: float, 3: int}>
     */
    private static function scatterClasses(array $points): array
    {
        if ($points === []) {
            return [];
        }
        $xs = array_column($points, 0);
        $raw = (max($xs) - min($xs)) / 12;
        $width = 1.0;
        if ($raw > 0) {
            $power = 10 ** floor(log10($raw));
            $width = (float)($raw <= $power ? $power : ($raw <= 2 * $power ? 2 * $power : ($raw <= 5 * $power ? 5 * $power : 10 * $power)));
        }
        $groups = [];
        foreach ($points as [$x, $y]) {
            $start = floor($x / $width) * $width;
            $groups[(string)$start][] = $y;
        }
        $classes = [];
        foreach ($groups as $start => $ys) {
            $classes[] = [(float)$start, (float)$start + $width, round(array_sum($ys) / count($ys), 6), count($ys)];
        }
        usort($classes, static fn (array $p, array $q): int => $p[0] <=> $q[0]);
        return $classes;
    }

    /** Zahl für Sätze: ab 1 eine Nachkommastelle, darunter zwei. */
    private static function roughNumber(float $value): string
    {
        return abs($value) >= 1 ? self::formatNumber($value) : (string)round($value, 2);
    }

    /**
     * Fehler einer Zeile der Liste „Quellen“ (B82): unbekannte Art, keine Variable, bei PV ein zweiter Zähler bzw. eine
     * zweite Leistung (eine PV-Anlage speist nur ein), oder eine Variable, die schon in einer früheren Zeile oder einem
     * anderen Feld steht (Review 18.10.2026, M4: dieselbe PV zweimal ergab 1231,8 statt 441,1 kWh, ohne Hinweis).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, string> Zeile => unknown_type | empty | solar_out | duplicate
     */
    public static function sourceProblems(array $rows): array
    {
        $problems = [];
        $used = [];
        foreach ($rows as $index => $row) {
            $type = (string)($row['Type'] ?? '');
            $ids = array_map(static fn (string $field): int => (int)($row[$field] ?? 0), ['EnergyIn', 'EnergyOut', 'PowerIn', 'PowerOut']);
            $valid = array_values(array_filter($ids, static fn (int $id): bool => $id > 1));
            if (!isset(self::SOURCE_KEYS[$type])) {
                $problems[$index] = 'unknown_type';
            } elseif (max($ids) <= 1) {
                $problems[$index] = 'empty';
            } elseif ($type === 'solar' && ($ids[1] > 1 || $ids[3] > 1)) {
                $problems[$index] = 'solar_out';
            } elseif (count(array_unique($valid)) < count($valid) || array_intersect_key($used, array_flip($valid)) !== []) {
                $problems[$index] = 'duplicate';
            }
            foreach ($valid as $id) {
                $used[$id] = true;
            }
        }
        return $problems;
    }

    /**
     * Quellen der Bilanz (B82, Wunsch Micha87 17.10.2026: drei PV-Anlagen): Netzanschlüsse, PV-Anlagen und Batterien wie
     * im Energie-Dashboard von Home Assistant, je Art zusammengezählt (das Modul übergibt seit build 192 nur noch die
     * Liste, die Felder des Konstruktors bleiben für die Tests der Bibliothek). Eine Quelle mit nur der ersten Leistung
     * (Netz, Batterie) ist ein Sensor mit Vorzeichen wie das einzelne Feld, „Invert“ dreht ihn um. Zeilen mit Fehlern (sourceProblems) übergeht die Bilanz; das Modul sperrt sie vorher ganz.
     *
     * @param list<array<string, mixed>> $sources Zeilen mit Type, Name, EnergyIn, EnergyOut, PowerIn, PowerOut, Invert
     */
    public function addSources(array $sources): void
    {
        $problems = self::sourceProblems($sources);
        foreach ($sources as $index => $source) {
            if (isset($problems[$index])) {
                continue;
            }
            [$in, $out] = self::SOURCE_KEYS[(string)$source['Type']];
            $name = trim((string)($source['Name'] ?? ''));
            foreach ([[$in, 'EnergyIn'], [$out, 'EnergyOut']] as [$key, $field]) {
                $id = (int)($source[$field] ?? 0);
                if ($key !== null && $id > 1) {
                    $this->balance[$key] ??= $id;
                    $this->balanceVars[$key][] = ['variable' => $id, 'name' => $name];
                }
            }
            $powerOut = (int)($source['PowerOut'] ?? 0);
            foreach ([[$in, 'PowerIn'], [$out, 'PowerOut']] as [$key, $field]) {
                $id = (int)($source[$field] ?? 0);
                if ($key !== null && $id > 1) {
                    $this->powerBalance[$key] ??= $id;
                    $this->powerVars[$key][] = ['variable' => $id, 'name' => $name,
                        'signed' => $field === 'PowerIn' && isset(self::SIGNED_POWER[$key]) && $powerOut <= 1, 'inverted' => (bool)($source['Invert'] ?? false)];
                }
            }
        }
    }

    /** Zählt ein Leistungssensor mit Vorzeichen, und ist er umgekehrt? Felder der Bilanz wie bisher (B77), die Liste je Zeile. */
    private function signedOf(string $key, array $entry): array
    {
        if ($entry['signed'] === null) {
            $signed = isset(self::SIGNED_POWER[$key]) && !isset($this->powerFields[self::SIGNED_POWER[$key]]);
            return [$signed, $signed && in_array($key, $this->invertedPower, true)];
        }
        return [$entry['signed'], $entry['signed'] && $entry['inverted']];
    }

    /**
     * Ein Teil der Bilanz in Worten, mit mehreren Quellen dahinter die benannten: „Netzbezug 0.2 (davon Tibber 0.1)“.
     *
     * @param array<string, float> $named Name => Wert
     */
    private function partText(string $word, float $value, array $named, int $count, callable $format): string
    {
        $text = $this->t($word) . ' ' . $format($value);
        if ($count < 2 || $named === []) {
            return $text;
        }
        $list = implode(', ', array_map(static fn (string $name, float $part): string => $name . ' ' . $format($part), array_keys($named), $named));
        return sprintf($this->t('%s (of this %s)'), $text, $list);
    }

    /**
     * Sensoren der Leistungsbilanz, deren Vorzeichen umgekehrt gilt (B77): 'import' (positiv = Einspeisung) und
     * 'discharge' (positiv = laden, so meldet der Marstek Venus E). Andere Schlüssel haben kein Vorzeichen.
     *
     * @param list<string> $keys
     */
    public function setInvertedPower(array $keys): void
    {
        $this->invertedPower = array_values(array_intersect(array_keys(self::SIGNED_POWER), $keys));
    }

    /**
     * Sensoren mit Vorzeichen der Leistungsbilanz (ohne eigenes Gegenfeld), für den Selbsttest: Rohwert in W und wie
     * er jetzt zählt.
     *
     * @return list<array{key: string, variable: int, raw: float, counted: string, watts: float, inverted: bool}>
     */
    public function signedPowers(): array
    {
        $result = [];
        foreach (self::SIGNED_POWER as $key => $opposite) {
            foreach ($this->powerVars[$key] ?? [] as $sensor) {
                [$signed, $inverted] = $this->signedOf($key, $sensor);
                $raw = $signed ? $this->wattsOf($sensor['variable']) : [];
                if (is_array($raw)) {
                    continue;
                }
                $value = $inverted ? -$raw : $raw;
                $result[] = ['key' => $key, 'variable' => $sensor['variable'], 'raw' => (float)$raw, 'source' => $sensor['name'],
                    'counted' => $value < 0 ? $opposite : $key, 'watts' => abs((float)$value), 'inverted' => $inverted];
            }
        }
        return $result;
    }

    /** Strompreis und Einspeisevergütung (ct/kWh) für die Kosten in Euro (B72); 0 = keine. */
    public function setTariff(int $priceVariable, float $feedInCent): void
    {
        $this->priceVariable = $priceVariable;
        $this->feedIn = max(0.0, $feedInCent);
        $this->priceUnitMissing = null;
    }

    /**
     * Mittlerer Strompreis je Stunde in €/kWh aus dem Archiv. Die Einheit kommt aus der Variable (ct oder Cent, € oder EUR);
     * ohne Angabe gibt es keinen Preis (priceUnitMissing), geraten wird nicht. Gerechnet wird mit Stundenmitteln, weil das
     * Archiv nicht feiner aggregiert; an der Tibber-Rechnung September 2026 lagen die Kosten so 2,6 % höher (1,4 % Menge vom
     * SMA Home Manager, 1,2 % Preis).
     *
     * @return null|array<int, float>
     */
    private function hourlyPrices(int $from, int $to): ?array
    {
        $history = $this->priceVariable > 0 ? $this->historyRows($this->priceVariable, 0, $from, $to) : null;
        if ($history === null || $history['rows'] === []) {
            return null;
        }
        // Eine Einheit, die weder Cent noch Euro ist, kommt hier nicht an (costSlices)
        $cent = self::centUnit($history['unit']) ?? false;
        return array_map(static fn (float $v): float => $cent ? $v / 100 : $v, array_column($history['rows'], 'avg', 'time'));
    }

    /** Absage und Hinweis, wenn die Variable des Strompreises keine Einheit trägt */
    private const NO_PRICE_UNIT = 'No costs: the electricity price has no unit. Its variable needs ct/kWh or €/kWh as suffix in Symcon.';

    /** Dasselbe für eine Einheit, die weder Cent noch Euro ist (Rappen, Öre): „keine Einheit“ stimmte dort nicht */
    private const FOREIGN_PRICE_UNIT = 'No costs: the unit "%s" of the electricity price is neither cents nor euros. Its variable needs ct/kWh or €/kWh as suffix in Symcon.';

    /** Absage und Hinweis zum Strompreis, dessen Einheit fehlt oder weder Cent noch Euro ist */
    private function priceUnitText(): string
    {
        $unit = trim($this->backend->unit($this->priceVariable));
        return $unit === '' ? $this->t(self::NO_PRICE_UNIT) : sprintf($this->t(self::FOREIGN_PRICE_UNIT), $unit);
    }

    /** Nennt die Einheit Cent oder Euro (ct, Cent, €, EUR)? Auch fürs Modul: Schema, Selbsttest und Zustand. */
    public static function priceUnitKnown(string $unit): bool
    {
        return self::centUnit($unit) !== null;
    }

    /**
     * Ist ein Strompreis eingetragen, dessen Variable keine Einheit trägt? Dann gibt es keine Kosten: Bis build 307 galt
     * ohne Einheit ein Mittel über 2 als Cent, ein kurzer Zeitraum mit niedrigen Preisen deshalb als Euro, und die Kosten
     * waren hundertfach (Nachreview 15.11.2026, Befund 2).
     */
    private function priceUnitMissing(): bool
    {
        return $this->priceUnitMissing ??= $this->priceVariable > 0 && $this->balance !== [] && self::centUnit($this->backend->unit($this->priceVariable)) === null;
    }

    private ?bool $priceUnitMissing = null;

    /** Sagt die Einheit, ob ein Preis in Cent (true) oder Euro (false) steht; null = keine Angabe. */
    private static function centUnit(string $unit): ?bool
    {
        $unit = strtolower($unit);
        if (str_contains($unit, 'ct') || str_contains($unit, 'cent')) {
            return true;
        }
        return str_contains($unit, '€') || str_contains($unit, 'eur') ? false : null;
    }

    /**
     * Preisvorschau (B118): $listVariable ist eine Textvariable mit den kommenden Preisen als JSON-Liste, je Eintrag start
     * und end (Unix-Zeit) und price, wie das Tibber-Modul sie schreibt. Die Liste trägt keine Einheit; sie gilt in der des
     * Strompreises ($unitVariable: ct oder Cent, € oder EUR), geraten wird nicht. 0 = keine.
     */
    public function setForecast(int $listVariable, int $unitVariable): void
    {
        $this->forecastVariable = max(0, $listVariable);
        $this->forecastUnitVariable = max(0, $unitVariable);
        $this->forecastList = false;
    }

    private int $forecastVariable = 0;

    /** Wetterinstanz mit der Vorhersage (B21), 0 = keine */
    private int $weatherInstance = 0;

    public function setWeather(int $instanceId): void
    {
        $this->weatherInstance = max(0, $instanceId);
    }

    /**
     * Die kommende Wettervorhersage (type=weather); sie fragt kein Gerät ab. Text und Rechnung stehen in WeatherForecast.
     *
     * @param array<string, mixed> $arguments
     * @return array{text: string, isError: bool}
     */
    private function weather(array $arguments): array
    {
        $given = self::givenFilters($arguments);
        if ($given !== []) {
            return $this->fail(sprintf($this->t('type=weather gives the coming weather, all days in one answer; leave out %s.'), implode(', ', $given)));
        }
        $values = $this->backend->identValues($this->weatherInstance);
        $now = $this->backend->timestamp();
        return match (WeatherForecast::problem($values, $now)) {
            'empty' => $this->fail($this->t('The weather instance holds no forecast.')),
            'stale' => $this->fail(sprintf($this->t('The weather instance holds no coming forecast; its last one ended %s.'), date('Y-m-d H:i', (int)WeatherForecast::end($values)))),
            default => ['text' => WeatherForecast::text(WeatherForecast::slots($values, $now), $now, $this->t(...), WeatherForecast::outdatedSince($values, $now)), 'isError' => false],
        };
    }

    /**
     * Angaben zu Gerät oder Zeitraum, die zu type=price und type=weather nicht passen.
     *
     * @param array<string, mixed> $arguments
     * @return list<string>
     */
    private static function givenFilters(array $arguments): array
    {
        return array_values(array_filter(['room', 'floor', 'name', 'active_only', 'period', 'from', 'to'], static function (string $key) use ($arguments): bool {
            $value = $arguments[$key] ?? null;
            return is_string($value) ? trim($value) !== '' : $value !== null && $value !== false;
        }));
    }

    private int $forecastUnitVariable = 0;

    /** @var null|false|list<array{start: int, end: int, price: float}> false = noch nicht gelesen, null = keine Liste */
    private null|array|false $forecastList = false;

    /** Absage, wenn der Preisvorschau die Einheit fehlt */
    private const NO_FORECAST_UNIT = 'The price forecast is not usable: it takes its unit from the electricity price of the module, and that is missing or has no suffix with ct/kWh or €/kWh.';

    /**
     * Die Einträge der Preisvorschau, aufsteigend; null = die Variable hält keine Liste. Ein Eintrag mit leerem „level“
     * ist ein Platzhalter: Eine ältere Fassung des Tibber-Moduls füllt den noch nicht veröffentlichten Folgetag mit
     * price 0 und level '' (Mitschnitt nuc, Liste vom 21.09.2025).
     *
     * @return null|list<array{start: int, end: int, price: float}>
     */
    private function forecastSlots(): ?array
    {
        if ($this->forecastList !== false) {
            return $this->forecastList;
        }
        $read = $this->backend->read($this->forecastVariable);
        $list = $read !== null && is_string($read['value']) ? json_decode($read['value'], true) : null;
        $slots = [];
        foreach (is_array($list) && array_is_list($list) ? $list : [] as $entry) {
            if (!is_array($entry) || !is_numeric($entry['start'] ?? null) || !is_numeric($entry['end'] ?? null) || !is_numeric($entry['price'] ?? null)
                || ($entry['level'] ?? null) === '' || (int)$entry['end'] <= (int)$entry['start']) {
                continue;
            }
            $slots[] = ['start' => (int)$entry['start'], 'end' => (int)$entry['end'], 'price' => (float)$entry['price']];
        }
        usort($slots, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        return $this->forecastList = $slots === [] ? null : $slots;
    }

    /**
     * Was der Preisvorschau fehlt, für Absage und Selbsttest: „unit“ (der Strompreis fehlt oder trägt keine Einheit in Cent
     * oder Euro), „list“ (keine Liste), „stale“ (kein Eintrag reicht über jetzt hinaus); null = nichts oder keine Vorschau.
     */
    public function forecastProblem(): ?string
    {
        if ($this->forecastVariable === 0) {
            return null;
        }
        if ($this->forecastCent() === null) {
            return 'unit';
        }
        $slots = $this->forecastSlots();
        if ($slots === null) {
            return 'list';
        }
        $now = $this->backend->timestamp();
        return array_any($slots, static fn (array $slot): bool => $slot['end'] > $now) ? null : 'stale';
    }

    /** Ende des letzten Eintrags der Preisvorschau als Unix-Zeit; 0 = keine Liste. */
    public function forecastEnd(): int
    {
        $slots = $this->forecastSlots();
        return $slots === null ? 0 : max(array_column($slots, 'end'));
    }

    /** Steht die Preisvorschau in Cent (true) oder Euro (false)? null = keine Angabe am Strompreis. */
    private function forecastCent(): ?bool
    {
        return $this->forecastUnitVariable > 0 ? self::centUnit($this->backend->unit($this->forecastUnitVariable)) : null;
    }

    /** Mittlerer Preis von $from bis $to, gewichtet mit der Zeit; null, wenn die Einträge das Fenster nicht lückenlos decken. */
    private static function windowAverage(array $slots, int $from, int $to): ?float
    {
        $sum = 0.0;
        $covered = 0;
        foreach ($slots as $slot) {
            $share = min($to, $slot['end']) - max($from, $slot['start']);
            if ($share > 0) {
                $sum += $slot['price'] * $share;
                $covered += $share;
            }
        }
        return $to > $from && $covered === $to - $from ? $sum / ($to - $from) : null;
    }

    /**
     * get_state mit type=price (B118): je Tag die günstigste und teuerste Zeit, das Mittel und die Preise je Stunde, in
     * ct/kWh; mit hours das günstigste zusammenhängende Fenster, das an diesem Tag beginnt. Die laufende Stunde zählt mit
     * allen ihren Einträgen; Minimum, Maximum, Mittel und Fenster zählen ab dem laufenden Eintrag.
     *
     * @return array{text: string, isError: bool}
     */
    private function priceForecast(array $arguments): array
    {
        $given = self::givenFilters($arguments);
        if ($given !== []) {
            return $this->fail(sprintf($this->t('type=price gives the coming electricity prices of the house; leave out %s.'), implode(', ', $given)));
        }
        $hours = $arguments['hours'] ?? null;
        $window = is_int($hours) || is_float($hours) ? (int)round($hours * 3600) : 0;
        if ($hours !== null && ($window < 60 || $window > self::FORECAST_WINDOW_MAX * 3600)) {
            return $this->fail(sprintf($this->t('Parameter "hours" must be a number of hours up to %d.'), self::FORECAST_WINDOW_MAX));
        }
        $problem = $this->forecastProblem();
        if ($problem !== null) {
            return $this->fail(match ($problem) {
                'unit'  => $this->t(self::NO_FORECAST_UNIT),
                'list'  => $this->t('The price forecast holds no list of prices.'),
                default => sprintf($this->t('The price forecast holds no coming prices; its last entry ended %s.'), date('Y-m-d H:i', $this->forecastEnd())),
            });
        }
        $now = $this->backend->timestamp();
        // Ausgegeben wird immer in Cent; eine Liste in Euro rechnet erst die Ausgabe um
        $factor = $this->forecastCent() === false ? 100.0 : 1.0;
        $price = static fn (float $value): string => self::formatNumber($value * $factor);
        $slots = (array)$this->forecastSlots();
        $coming = array_values(array_filter($slots, static fn (array $slot): bool => $slot['end'] > $now));
        // Mittel je Stunde, gewichtet mit der Dauer der Einträge; vergangene Stunden fallen weg
        $hourSum = $hourTime = [];
        foreach ($slots as $slot) {
            $hour = self::sectionStart($slot['start'], 0);
            if ($hour + 3600 <= $now && $slot['end'] <= $now) {
                continue;
            }
            $length = $slot['end'] - $slot['start'];
            $hourSum[$hour] = ($hourSum[$hour] ?? 0.0) + $slot['price'] * $length;
            $hourTime[$hour] = ($hourTime[$hour] ?? 0) + $length;
        }
        ksort($hourSum);
        $perDay = $byDay = [];
        foreach ($hourSum as $hour => $sum) {
            $perDay[date('Y-m-d', $hour)][] = date('H:i', $hour) . ' ' . $price($sum / $hourTime[$hour]);
        }
        foreach ($coming as $slot) {
            $byDay[date('Y-m-d', $slot['start'])][] = $slot;
        }
        $current = $coming[0]['start'] <= $now ? $coming[0] : null;
        $currentDay = $current === null ? '' : date('Y-m-d', $current['start']);
        $today = date('Y-m-d', $now);
        $tomorrow = date('Y-m-d', (int)mktime(12, 0, 0, (int)date('n', $now), (int)date('j', $now) + 1, (int)date('Y', $now)));

        $from = date('Y-m-d H:i', (int)array_key_first($hourSum));
        $to = date('Y-m-d H:i', max(array_column($coming, 'end')));
        $head = $current === null
            ? sprintf($this->t('Electricity price for %d hour(s) from %s to %s, in ct/kWh.'), count($hourSum), $from, $to)
            : sprintf($this->t('Electricity price for %d hour(s) from %s to %s, in ct/kWh, now %s.'), count($hourSum), $from, $to, $price($current['price']));
        $shortest = min(array_map(static fn (array $slot): int => $slot['end'] - $slot['start'], $coming));
        if ($shortest < 3600) {
            $head .= ' ' . sprintf($this->t('The prices change every %d minutes, the hours give their average.'), intdiv($shortest, 60));
        }

        $lines = [];
        $fits = false;
        foreach ($byDay as $day => $daySlots) {
            $day = (string)$day;
            $lowest = $highest = $daySlots[0];
            $sum = $time = 0.0;
            foreach ($daySlots as $slot) {
                $lowest = $slot['price'] < $lowest['price'] ? $slot : $lowest;
                $highest = $slot['price'] > $highest['price'] ? $slot : $highest;
                $sum += $slot['price'] * ($slot['end'] - $slot['start']);
                $time += $slot['end'] - $slot['start'];
            }
            $label = match ($day) {
                $today    => $this->t('Today') . ' (' . $day . ')',
                $tomorrow => $this->t('Tomorrow') . ' (' . $day . ')',
                default   => $day,
            };
            $text = sprintf($this->t('%s: lowest %s at %s, highest %s at %s, average %s.'), $label, $price($lowest['price']), date('H:i', $lowest['start']),
                $price($highest['price']), date('H:i', $highest['start']), $price($sum / $time));
            if ($window > 0) {
                // Beginn jetzt, am Anfang eines kommenden Eintrags dieses Tages oder so, dass das Fenster am Ende eines
                // Eintrags endet: Bei einer Länge, die kein Vielfaches der Einträge ist, liegt das günstigste Fenster oft
                // dort (1,5 Stunden an der Stundenliste ab 22:30 statt ab 12:00, Code-Review 05.12.2026, Befund 2).
                // Aufsteigend, bei gleichem Preis gilt der frühere.
                $starts = array_column(array_filter($daySlots, static fn (array $slot): bool => $slot['start'] > $now), 'start');
                foreach ($coming as $slot) {
                    $start = $slot['end'] - $window;
                    if ($start > $now && date('Y-m-d', $start) === $day) {
                        $starts[] = $start;
                    }
                }
                if ($day === $currentDay) {
                    $starts[] = $now;
                }
                $starts = array_unique($starts);
                sort($starts);
                $best = null;
                foreach ($starts as $start) {
                    $average = self::windowAverage($coming, $start, $start + $window);
                    if ($average !== null && ($best === null || $average < $best[1] - 1e-9)) {
                        $best = [$start, $average];
                    }
                }
                if ($best !== null) {
                    $fits = true;
                    $text .= ' ' . sprintf($this->t('Cheapest %s hour(s): %s to %s, average %s.'), self::formatNumber((float)$hours, 2),
                        $best[0] === $now ? $this->t('now') : date('H:i', $best[0]), date('H:i', $best[0] + $window), $price($best[1]));
                }
            }
            $lines[] = $text . ' ' . sprintf($this->t('Per hour: %s.'), implode(', ', $perDay[$day] ?? []));
        }
        if (!isset($byDay[$tomorrow])) {
            $lines[] = $this->t('No prices for tomorrow yet.');
        }
        if ($window > 0 && !$fits) {
            $lines[] = sprintf($this->t('No window of %s hour(s) fits into the known prices.'), self::formatNumber((float)$hours, 2));
        }
        return ['text' => $head . "\n" . implode("\n", $lines), 'isError' => false];
    }

    /**
     * Ein Zeitraum in Scheiben von einem Kalendermonat, jede als Beginn und Ende; die letzte endet mit $to (0 = bis jetzt).
     *
     * @return Generator<int, array{0: int, 1: int}>
     */
    private function monthSpans(int $from, int $to): Generator
    {
        $end = $to === 0 ? $this->backend->timestamp() : $to;
        $start = $from;
        while ($start <= $end) {
            $next = (int)mktime(0, 0, 0, (int)date('n', $start) + 1, 1, (int)date('Y', $start));
            yield [$start, $next > $end ? $to : $next - 1];
            $start = $next;
        }
    }

    /**
     * Kosten je Stunde: Netzbezug × Preis, Vergütung der Einspeisung, Hausverbrauch × Preis (ohne PV und Batterie). Stunden
     * ohne Preis zählen als fehlend, auch wenn der ganze Zeitraum keinen Preis hat (Preis später archiviert als die
     * Zähler). null = kein Strompreis eingetragen oder keine Bilanz. Die Einheit des Preises prüft costSlices.
     *
     * @return null|array{0: array<int, array{kwh: float, import: float, revenue: float, house: float, price: float}>, 1: int}
     */
    private function hourlyCosts(int $from, int $to): ?array
    {
        if ($this->priceVariable === 0 || $this->balance === []) {
            return null;
        }
        $parts = $this->balanceParts($this->balance, 0, $from, $to);
        if ($parts === null) {
            return null;
        }
        $prices = $this->hourlyPrices($from, $to) ?? [];
        $rows = [];
        $missing = 0;
        foreach ($parts as $time => $part) {
            if (!isset($prices[$time])) {
                $missing++;
                continue;
            }
            $price = $prices[$time];
            $house = 0.0;
            foreach (self::BALANCE_TERMS as $key => [$sign]) {
                $house += $sign * ($part[$key] ?? 0.0);
            }
            $rows[$time] = ['kwh' => $part['import'] ?? 0.0, 'import' => ($part['import'] ?? 0.0) * $price, 'revenue' => ($part['export'] ?? 0.0) * $this->feedIn / 100,
                'house' => max(0.0, $house) * $price, 'price' => $price];
        }
        return [$rows, $missing];
    }

    /**
     * Die Kostenrechnung je Stunde in Scheiben von einem Kalendermonat (B113). Wer über die Scheiben geht, behält nur
     * seine Summen: Eine einzige Stundenabfrage aller Zähler der Bilanz über mehrere Jahre sprengte an einer Anlage mit
     * memory_limit 32M den Speicher, und die Anfrage endete ohne Antwort. $to = 0 heißt bis jetzt.
     *
     * @return Generator<int, array{0: array<int, array{kwh: float, import: float, revenue: float, house: float, price: float}>, 1: int}>
     */
    private function costSlices(int $from, int $to): Generator
    {
        // Ohne Einheit in Cent oder Euro gibt es keine Kosten; das prüft nur diese Stelle, jede Kostenrechnung geht hier durch
        if ($this->priceVariable === 0 || $this->balance === [] || $this->priceUnitMissing()) {
            return;
        }
        // Ohne Beginn (von Anfang an) gibt es keinen ersten Monat; das kommt nur aus eigenen Aufrufen ohne Zeitraum
        if ($from <= 0) {
            $costs = $this->hourlyCosts($from, $to);
            if ($costs !== null) {
                yield $costs;
            }
            return;
        }
        foreach ($this->monthSpans($from, $to) as [$start, $stop]) {
            $costs = $this->hourlyCosts($start, $stop);
            if ($costs !== null) {
                yield $costs;
            }
        }
    }

    /**
     * Ein Feld der Kostenrechnung je Stunde über den ganzen Zeitraum (Heatmap), gelesen in Monatsscheiben.
     *
     * @return array<int, float>
     */
    private function costValues(int $from, int $to, string $field): array
    {
        $values = [];
        foreach ($this->costSlices($from, $to) as [$rows]) {
            foreach ($rows as $time => $row) {
                $values[$time] = $row[$field];
            }
        }
        return $values;
    }

    /** Die Kostenzeile beim Hausverbrauch über einen Zeitraum; null ohne Strompreis. */
    private function costLine(int $from, int $to): ?string
    {
        $import = $kwh = $revenue = $house = $prices = 0.0;
        $hours = $missing = 0;
        foreach ($this->costSlices($from, $to) as [$rows, $without]) {
            $missing += $without;
            foreach ($rows as $row) {
                $import += $row['import'];
                $kwh += $row['kwh'];
                $revenue += $row['revenue'];
                $house += $row['house'];
                $prices += $row['price'];
                $hours++;
            }
        }
        if ($hours === 0) {
            return null;
        }
        $euro = static fn (float $v): string => number_format($v, 2, '.', '');
        $text = sprintf($this->t('Costs %s € for %s kWh grid import (paid on average %s ct/kWh, average price %s ct/kWh).'), $euro($import), self::formatNumber($kwh),
            self::formatNumber($kwh > 0 ? $import / $kwh * 100 : 0.0), self::formatNumber($prices / $hours * 100));
        if ($this->feedIn > 0) {
            $text .= ' ' . sprintf($this->t('Feed-in %s €.'), $euro($revenue));
        }
        $text .= ' ' . sprintf($this->t('Without solar and battery it would have been %s €.'), $euro($house));
        if ($missing > 0) {
            $text .= ' ' . sprintf($this->t('No price for %d hour(s).'), $missing);
        }
        return $text;
    }

    /** Kosten als Stapel je Stunde, Tag oder Monat: Netzbezug in Euro, die Vergütung darunter (B72). */
    private function costChart(int $level, int $from, int $to, string $title, string $filter): void
    {
        $bucket = static fn (int $t): int => match ($level) {
            0       => $t,
            3       => (int)mktime(0, 0, 0, (int)date('n', $t), 1, (int)date('Y', $t)),
            default => (int)mktime(0, 0, 0, (int)date('n', $t), (int)date('j', $t), (int)date('Y', $t)),
        };
        $grid = $export = [];
        foreach ($this->costSlices($from, $to) as [$rows]) {
            foreach ($rows as $time => $row) {
                $b = $bucket($time);
                $grid[$b] = ($grid[$b] ?? 0.0) + $row['import'];
                $export[$b] = ($export[$b] ?? 0.0) - $row['revenue'];
            }
        }
        ksort($grid);
        $times = array_keys($grid);
        $series = [['key' => 'grid', 'name' => $this->t('grid import'), 'values' => array_map(static fn (int $t): float => round($grid[$t], 3), $times)]];
        if ($this->feedIn > 0) {
            $series[] = ['key' => 'export', 'name' => $this->t('grid export'), 'values' => array_map(static fn (int $t): float => round($export[$t], 3), $times)];
        }
        $per = self::HISTORY_LEVELS[$level][0] ?? 'day';
        $labels = ['per' => $this->t($per)];
        // Teil (B74): Netzbezug oder die Vergütung allein, positiv
        if ($this->chartPart !== '') {
            $name = $this->t($this->chartPart === 'grid' ? 'grid import' : 'grid export');
            $series = [['key' => $this->chartPart, 'name' => $name, 'values' => array_map(fn (int $t): float => $this->chartPart === 'grid' ? round($grid[$t], 3) : round(-$export[$t], 3), $times)]];
            $labels['total'] = $name;
        }
        $this->chart = ['kind' => 'consumption', 'title' => $title, 'per' => $per, 'unit' => '€', 'filter' => $filter,
            'times' => $times, 'series' => $series, 'labels' => $labels];
    }

    /** Einheit eines Zeitraums aus period: Tag, Woche, Monat oder Jahr. */
    private static function periodUnit(string $period): string
    {
        return match ($period) {
            'today', 'yesterday'       => 'day',
            'this_week', 'last_week'   => 'week',
            'this_month', 'last_month' => 'month',
            default                    => 'year',
        };
    }

    /**
     * Ganzer Zeitraum eines Diagramms als [Beginn, Ende (ausschließlich)]: bei period bis zu seinem natürlichen Ende, bei
     * from/to ganze Tage bzw. bis zur Endstunde, ohne to bis jetzt. null = nicht zu bestimmen.
     *
     * @return null|array{0: int, 1: int}
     */
    private function periodSpan(array $arguments): ?array
    {
        $now = $this->backend->timestamp();
        $period = trim((string)($arguments['period'] ?? ''));
        if ($period !== '') {
            if (!in_array($period, self::PERIODS, true)) {
                return null;
            }
            [, $from] = self::periodBounds($period, $now);
            return [$from, (int)strtotime('+1 ' . self::periodUnit($period), $from)];
        }
        $first = self::parseMoment(trim((string)($arguments['from'] ?? '')), false);
        $toText = trim((string)($arguments['to'] ?? ''));
        $last = $toText === '' ? null : self::parseMoment($toText, true);
        if ($first === null || ($toText !== '' && $last === null)) {
            return null;
        }
        if (!$first['hourly'] && !($last['hourly'] ?? false)) {
            return [$first['time'], (int)strtotime('+1 day', ($last ?? $first)['time'])];
        }
        $end = $last === null ? $now : ($last['hourly'] ? $last['time'] : (int)strtotime('+1 day', $last['time']));
        return [$first['time'], $end];
    }

    /** Hängt an ein Stapeldiagramm leere Abschnitte bis zum Ende des Zeitraums an. */
    private static function padTimes(array &$chart, int $end): void
    {
        $times = $chart['times'] ?? [];
        if ($times === []) {
            return;
        }
        $step = match ($chart['per'] ?? '') {
            'hour'  => '+1 hour',
            'month' => '+1 month',
            default => '+1 day',
        };
        for ($next = (int)strtotime($step, (int)end($times)); $next < $end; $next = (int)strtotime($step, $next)) {
            $chart['times'][] = $next;
            foreach ($chart['series'] as &$series) {
                $series['values'][] = 0;
            }
            unset($series);
        }
    }

    /**
     * Zeitfenster des Vergleichs: [Beginn, Ende, Beginn des Zeitraums, läuft noch]. „previous“ ist der Zeitraum davor
     * (gestern, letzte Woche, Vormonat, Vorjahr; bei from/to gleich viele Tage davor), „year_before“ derselbe ein Jahr
     * früher. Ein laufender Zeitraum zählt bis zu seinem natürlichen Ende. null = from/to mit Uhrzeit.
     *
     * @return null|array{0: int, 1: int, 2: int, 3: bool}
     */
    private function compareWindow(array $arguments, string $compare): ?array
    {
        $now = $this->backend->timestamp();
        $period = trim((string)($arguments['period'] ?? ''));
        if ($period !== '') {
            [, $from, $to] = self::periodBounds($period, $now);
            $unit = self::periodUnit($period);
            $end = (int)strtotime('+1 ' . $unit, $from) - 1;
            $running = $to === 0;
        } else {
            $first = self::parseMoment(trim((string)($arguments['from'] ?? '')), false);
            $toText = trim((string)($arguments['to'] ?? ''));
            $last = $toText === '' ? null : self::parseMoment($toText, true);
            if ($first === null || $first['hourly'] || ($last['hourly'] ?? false) || ($toText !== '' && $last === null)) {
                return null;
            }
            $from = $first['time'];
            $end = (int)strtotime('+1 day', ($last ?? $first)['time']) - 1;
            $unit = (int)round(($end + 1 - $from) / 86400) . ' days';
            $running = $end >= $now;
        }
        // Fünftes Element: der Schritt vom Vergleichszeitraum zum Zeitraum nach dem Kalender (strtotime), nicht als feste
        // Sekundenzahl; sonst trifft ein Tag zwischen den Zeitumstellungen zweier Jahre den Balken um eine Stunde daneben.
        if ($compare === 'year_before') {
            // Beginnt der Zeitraum am 29.02., ist der Vergleich der 28.02. des Vorjahres und rückt auf den 29.02. (Review
            // 14.10.2026: strtotime machte daraus den 01.03., das Ende des Tages aber den 28.02., Beginn nach dem Ende).
            $leap = date('m-d', $from) === '02-29';
            $start = (int)strtotime('-1 year', $from);
            if ($leap) {
                $start = (int)strtotime('-1 day', $start);
            }
            $shift = static fn (int $time): int => (int)strtotime($leap && date('m-d', $time) === '02-28' ? '+1 year +1 day' : '+1 year', $time);
            return [$start, (int)strtotime('-1 year', $end + 1) - 1, $from, $running, $shift];
        }
        // Bei from/to ist $unit schon eine Anzahl („6 days“); „-1 6 days“ las strtotime als sechs Tage vorwärts (15.10.2026)
        $step = $period !== '' ? '+1 ' . $unit : '+' . $unit;
        $back = $period !== '' ? '-1 ' . $unit : '-' . $unit;
        return [(int)strtotime($back, $from), $from - 1, $from, $running, static fn (int $time): int => (int)strtotime($step, $time)];
    }

    /**
     * Werkzeug „show_devices“ (Gerätekarten, Burkhard 12.10.2026): dieselben Treffer und Zeilen wie get_state, dazu je
     * Gerät eine Karte in structuredContent mit den Bedienelementen, die das Gerät versteht. Ein Nur-Lese-Zugang bekommt
     * Karten ohne Bedienelemente. Zeiträume gibt es hier nicht.
     *
     * @return array{text: string, isError: bool, structuredContent?: array<string, mixed>}
     */
    public function cards(array $arguments, bool $readOnly): array
    {
        $arguments = array_diff_key($arguments, ['period' => 0, 'from' => 0, 'to' => 0]);
        $result = $this->getState($arguments);
        if ($result['isError']) {
            return $result;
        }
        // Kein Treffer bei gültigem Filter: die Auskunft von get_state, ohne Karten und ohne den Satz über Karten
        if ($this->nothingMatched) {
            return $result + ['structuredContent' => ['kind' => 'cards', 'readOnly' => $readOnly, 'cards' => [], 'more' => 0, 'labels' => []]];
        }
        $name = trim((string)($arguments['name'] ?? ''));
        $floor = trim((string)($arguments['floor'] ?? ''));
        $type = trim((string)($arguments['type'] ?? ''));
        $matches = $this->findForReading($this->effectiveRoom(trim((string)($arguments['room'] ?? '')), $name, $floor), $type, $name, $floor);
        if ((bool)($arguments['active_only'] ?? false)) {
            $matches = array_values(array_filter($matches, fn (array $entry): bool => $this->stateOf($entry)['active'] === true));
        }
        $cards = array_map(fn (array $entry): array => $this->cardOf($entry, $readOnly), array_slice($matches, 0, self::CARDS_MAX));
        $result['text'] .= "\n" . $this->t('The devices are shown as cards in the chat.');
        return $result + ['structuredContent' => ['kind' => 'cards', 'readOnly' => $readOnly, 'cards' => $cards,
            'more' => max(0, count($matches) - self::CARDS_MAX), 'labels' => ['more' => $this->t('%d more device(s) not shown'),
                'current' => $this->t('current'), 'shut' => $this->t('shut'),
                'groups' => array_map(fn (string $group): array => [$group, $this->t(self::CARD_GROUP_LABELS[$group])], array_keys(self::CARD_GROUP_LABELS))]]];
    }

    /**
     * Werkzeug „control_device“, nur für die Seite der Karten: ein Gerät per Kartenschlüssel bedienen, über set_state
     * mit derselben Rückmeldung. Dazu die neue Karte, damit die Seite sie ersetzt.
     *
     * @return array{text: string, isError: bool, structuredContent?: array<string, mixed>}
     */
    public function controlDevice(array $arguments): array
    {
        $key = trim((string)($arguments['device'] ?? ''));
        $entry = null;
        foreach ($this->entries as $candidate) {
            if ($key !== '' && self::cardKey($candidate) === $key) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null) {
            $this->problem = 'unknown_name';
            return $this->fail($this->t('This device is not on the release list any more, show the devices again.'));
        }
        // Nur der Schlüssel: die Karte neu, ohne etwas zu schalten. Die Seite fragt so nach, solange ein Gerät fährt
        // oder noch nicht bestätigt ist (Burkhard 13.10.2026: die Karte blieb bei „fährt auf 90 %“ stehen).
        if (array_intersect_key($arguments, array_flip(self::CARD_FIELDS)) === []) {
            $card = $this->cardOf($entry, false);
            return ['text' => $entry['Room'] . ' | ' . $entry['Name'] . ' | ' . $card['text'], 'isError' => false,
                'structuredContent' => ['kind' => 'cards', 'problem' => null, 'cards' => [$card]]];
        }
        $this->onlyKey = $key;
        try {
            $result = $this->setState(['name' => $entry['Name']] + array_intersect_key($arguments, array_flip(self::CARD_FIELDS)));
        } finally {
            $this->onlyKey = null;
        }
        // „problem“ wie in „Was nicht geklappt hat“: Nur dann zeigt die Karte die Antwort, sonst reicht der neue Zustand
        // (Burkhard 12.10.2026: nach dem Schalten stand die ganze Antwort von set_state auf der Karte).
        $card = $this->cardOf($entry, false);
        // Worauf die Seite beim Nachfragen wartet: der Wert, den der Regler am Ziel zeigt. Kennt die Variable weniger als
        // 100 Stufen, ist das nicht der verlangte (Nachreview 28.12.2026: 5 % ergab 4 %, die Seite fragte 90 s nach).
        if (isset($arguments['slats'], $card['controls']['slats']) && !$result['isError']) {
            $card['controls']['slats']['target'] = $this->slatsPercent($entry, $this->slatsJob($entry, (float)$arguments['slats'])['target']);
        }
        return $result + ['structuredContent' => ['kind' => 'cards', 'problem' => $this->problem, 'cards' => [$card]]];
    }

    /** Felder, die eine Karte an control_device schickt; das Schema in module.php nennt dieselben. */
    public const CARD_FIELDS = ['command', 'percent', 'slats', 'temperature', 'humidity', 'volume', 'mode', 'fan_speed', 'color_temperature', 'color'];

    /** Schlüssel einer Karte aus allen Variablen des Geräts; ein Thermostat und sein Raumfühler teilen sich eine. */
    public static function cardKey(array $entry): string
    {
        return implode('.', array_values(is_array($entry['roles'] ?? null) ? $entry['roles'] : self::rolesOf($entry)));
    }

    /**
     * Karte eines Geräts: Zustandstext wie bei get_state und die Bedienelemente aus abilitiesOf().
     *
     * @return array<string, mixed>
     */
    private function cardOf(array $entry, bool $readOnly): array
    {
        $this->blindMoving = false;
        $state = $this->stateOf($entry);
        $moving = $this->blindMoving;
        if ($entry['Type'] === 'camera') {
            $this->cameraNamed = true;
        }
        // Ein Schalter an einem Text wirkte nie (Kochfeld ohne „Nur abfragen“, Code-Review 21.12.2026, Befund 2)
        $abilities = $readOnly || $this->textState($entry) ? [] : self::abilitiesOf($entry);
        $controls = [];
        // Ein Thermostat mit „On“ als Sonder-Sollwert bekommt keinen Schalter: Ein Antippen öffnete das Ventil dauerhaft.
        // Ein Klimagerät mit eigener Ein-Aus-Variable hat ihn (B116).
        if (in_array('on', $abilities, true) && ($entry['Type'] !== 'thermostat' || isset($entry['roles']['switch']))) {
            $controls['switch'] = true;
        }
        if (in_array('open', $abilities, true)) {
            $controls['cover'] = ['stop' => in_array('stop', $abilities, true)];
        }
        if (in_array('percent', $abilities, true)) {
            $controls['percent'] = $this->cardPercent($entry);
        }
        if (in_array('slats', $abilities, true)) {
            $controls['slats'] = ['label' => $this->t('Slats'), 'value' => $this->slatsPercent($entry)];
        }
        foreach (['temperature' => 'temperature', 'humidity' => 'humidity'] as $ability => $field) {
            if (in_array($ability, $abilities, true)) {
                $controls['setpoint'] = $this->cardSetpoint($entry, $field);
            }
        }
        if (in_array('play', $abilities, true)) {
            $controls['playback'] = true;
        }
        if (in_array('volume', $abilities, true)) {
            $controls['volume'] = $this->cardVolume($entry);
        }
        // Farbtemperatur und Farbe (Burkhard 16.10.2026); mit bekanntem Farbmodus ist nur der gültige Teil aktiv
        if (in_array('color_temperature', $abilities, true) || in_array('color', $abilities, true)) {
            $colorMode = $this->colorModeOf($entry);
            if (in_array('color_temperature', $abilities, true)) {
                $controls['colortemp'] = $this->cardKelvin($entry, $colorMode !== 'color');
            }
            if (in_array('color', $abilities, true)) {
                $rgb = $this->backend->read($entry['roles']['color'])['value'] ?? null;
                $controls['color'] = ['label' => $this->t('Colour'), 'active' => $colorMode !== 'temperature',
                    'value' => $colorMode !== 'temperature' && is_int($rgb) ? self::colorName($rgb) : null,
                    'entries' => array_map(fn (string $name, int $value): array => ['name' => $name, 'label' => $this->t($name), 'rgb' => sprintf('#%06x', $value)], array_keys(self::COLORS), self::COLORS)];
            }
        }
        foreach (['mode' => ['mode', 'Mode'], 'fan_speed' => ['fan', 'Fan speed']] as $field => [$role, $label]) {
            $choice = in_array($field, $abilities, true) ? $this->cardChoice($entry['roles'][$role] ?? 0, $field, $label) : null;
            if ($choice !== null) {
                $controls['options'][] = $choice;
            }
        }
        [$figure, $shown] = $this->cardFigure($entry, $state['active']);
        // Die Lamellen zeigt ihr Regler; ohne Bedienung stehen sie im Text (B122)
        $text = isset($controls['slats']) ? str_replace(', ' . sprintf($this->t('slats %s'), $this->slatsText($entry)), '', $state['text']) : $state['text'];
        $status = self::cardStatus($text, $shown);
        // Zeigt die Karte Sollwert oder Auswahl selbst, steht links nur der Modus bzw. beim Luftbe-/entfeuchter und
        // der Lüftung an/aus (Burkhard 13.10.2026: „Soll 24 °C, Aus, Lüfter Auto“ stand neben den Reglern).
        if (isset($controls['setpoint']) || isset($controls['options'])) {
            $mode = null;
            foreach ($controls['options'] ?? [] as $choice) {
                $mode = $choice['field'] === 'mode' ? $choice['value'] : $mode;
            }
            $status = match (true) {
                in_array($entry['Type'], ['humidifier', 'fan'], true) && $state['active'] !== null => $this->t($state['active'] ? 'on' : 'off'),
                $entry['Type'] === 'thermostat' && $this->switchedOn($entry) === false             => $this->t('off'),
                $mode !== null                                                                     => $mode,
                // Ein Heizkörperthermostat zeigt links die Ventilstellung (B101)
                $entry['Type'] === 'thermostat'                                                    => $this->valveText($entry),
                default                                                                            => null,
            };
        }
        // Ein Klimagerät im Modus „off“ ist aus, sonst an; die Karte färbt danach (Layoutvergleich 13.10.2026: „AUS“ stand
        // blau da). Nur für die Karte, get_state zählt Thermostate weiter nicht bei active_only.
        $active = $state['active'];
        // Hausgerät mit Betriebsstatus an einer Steckdose: Die Karte zeigt die Steckdose, ihr Schalter schaltet sie. Mit
        // „aktiv = Programm läuft“ stand er ohne Programm auf „aus“, und ein Antippen sendete „on“ (Code-Review
        // 05.12.2026, Befund 1). get_state und active_only zählen weiter das laufende Programm.
        if ($entry['Type'] === 'appliance' && isset($entry['roles']['operation'], $entry['roles']['state'])) {
            $active = self::activeValue($entry, $this->backend->read($entry['roles']['state'])['value'] ?? null) ?? $active;
        }
        if ($entry['Type'] === 'thermostat' && isset($entry['roles']['mode']) && $this->switchedOn($entry) === null) {
            $current = $this->backend->read($entry['roles']['mode']);
            if ($current !== null) {
                $active = !$this->isOffOption($current['value'], $current['formatted']);
            }
        }
        return ['key' => self::cardKey($entry), 'room' => $entry['Room'], 'name' => $entry['Name'], 'type' => $entry['Type'],
            'group' => self::CARD_GROUPS[$entry['Type']] ?? 'sensor', 'text' => $state['text'], 'active' => $active,
            'figure' => $figure, 'status' => $status, 'moving' => $moving, 'controls' => $controls];
    }

    /**
     * Hauptwert einer Karte, groß rechts: die Stufe eines eingeschalteten Lichts, der Öffnungsgrad, der Messwert, die
     * Ist-Temperatur bzw. Ist-Feuchte, sonst die Leistung. Dazu der Text, wie er im Zustandstext steht.
     *
     * @return array{0: ?array{value: string, unit: string}, 1: ?string}
     */
    private function cardFigure(array $entry, ?bool $active): array
    {
        $roles = $entry['roles'];
        $percent = match (true) {
            in_array($entry['Type'], ['blind', 'window'], true) || ($entry['Type'] === 'light' && $active === true) => $this->cardPercent($entry),
            $entry['Type'] === 'media'                                                                           => $this->cardVolume($entry),
            default                                                                                              => null,
        };
        if ($percent !== null) {
            return [['value' => (string)$percent, 'unit' => '%'], $percent . ' %'];
        }
        $variable = match (true) {
            in_array($entry['Type'], ['temperature', 'humidity', 'air_quality', 'measurement', 'thermostat'], true) => $roles['state'] ?? 0,
            $entry['Type'] === 'humidifier'                                                                     => $roles['humidity'] ?? 0,
            $entry['Type'] === 'meter'                                                                          => $roles['power'] ?? $roles['energy'] ?? 0,
            $entry['Type'] !== 'media'                                                                          => $roles['power'] ?? 0,
            default                                                                                             => 0,
        };
        $formatted = $variable === 0 ? '' : trim((string)($this->backend->read($variable)['formatted'] ?? ''));
        if (preg_match('/^(-?\d+(?:[.,]\d+)?)\s*(\S.*)$/u', $formatted, $m) !== 1) {
            return [null, null];
        }
        return [['value' => $m[1], 'unit' => $m[2]], $formatted];
    }

    /** Zustand ohne den Hauptwert: Teile in Klammern, die auf ihn enden, fallen weg; steht nur er da, bleibt nichts. */
    private static function cardStatus(string $text, ?string $shown): ?string
    {
        if ($shown === null) {
            return $text;
        }
        if ($text === $shown) {
            return null;
        }
        // „90 % offen“ beginnt mit dem Hauptwert (Rollladen zwischen offen und zu)
        if (str_starts_with($text, $shown . ' ')) {
            $text = substr($text, strlen($shown) + 1);
        }
        return (string)preg_replace_callback('/ \(([^()]*)\)/u', static function (array $m) use ($shown): string {
            // „Lautstärke 64 % = -17.5 dB“ nennt den Wert mitten im Teil
            $parts = array_filter(explode(', ', $m[1]), static fn (string $part): bool => $part !== $shown && !str_ends_with($part, ' ' . $shown) && !str_contains($part, ' ' . $shown . ' '));
            return $parts === [] ? '' : ' (' . implode(', ', $parts) . ')';
        }, $text);
    }

    /**
     * Auswahl einer Karte (Modus, Lüfterstufe): die Beschriftungen der Variable und der aktuelle Eintrag. Die Seite
     * schickt die Beschriftung als Name an control_device, runOption() findet den Wert dazu. Ohne Einträge keine Auswahl.
     *
     * @return array{field: string, label: string, value: ?string, entries: array<int, string>}|null
     */
    private function cardChoice(int $variable, string $field, string $label): ?array
    {
        $options = $variable > 0 ? $this->backend->options($variable) : null;
        if ($options === null || $options === []) {
            return null;
        }
        $current = $this->backend->read($variable)['value'] ?? null;
        $value = null;
        foreach ($options as [$optionValue, $caption]) {
            if ($current !== null && (string)$optionValue === (string)$current) {
                $value = (string)$caption;
            }
        }
        return ['field' => $field, 'label' => $this->t($label), 'value' => $value, 'entries' => array_map(static fn (array $o): string => (string)$o[1], $options)];
    }

    /**
     * Regler der Farbtemperatur in Kelvin: Bereich der Variable, gekappt auf CARD_KELVIN, und der Wert (null ohne Wert
     * oder bei 0, das HomeAssistant-Modul meldet ausgeschaltet 0 K). $active: Das Licht leuchtet gerade weiß oder der
     * Farbmodus ist unbekannt.
     *
     * @return array{label: string, value: ?int, min: int, max: int, active: bool}
     */
    private function cardKelvin(array $entry, bool $active): array
    {
        $variable = $entry['roles']['colortemp'];
        [$min, $max] = self::CARD_KELVIN;
        $range = $this->backend->setpointRange($variable);
        if ($range !== null && $range['max'] > $range['min'] && $range['min'] > 0) {
            $ends = [$this->kelvinOf($variable, $range['min']), $this->kelvinOf($variable, $range['max'])];
            $min = max($min, min($ends));
            $max = min($max, max($ends));
            if ($max <= $min) {
                [$min, $max] = self::CARD_KELVIN;
            }
        }
        $raw = $this->backend->read($variable)['value'] ?? null;
        $value = (is_int($raw) || is_float($raw)) && $raw > 0 ? $this->kelvinOf($variable, (float)$raw) : null;
        return ['label' => $this->t('Colour temperature'), 'value' => $value, 'min' => $min, 'max' => $max, 'active' => $active];
    }

    /** Lautstärke in ganzen Prozent des Bereichs wie im Zustandstext; null, wenn Wert oder Bereich unbekannt sind. */
    private function cardVolume(array $entry): ?int
    {
        $variable = $entry['roles']['volume'] ?? 0;
        $value = $variable === 0 ? null : ($this->backend->read($variable)['value'] ?? null);
        $range = $variable === 0 ? null : $this->backend->range($variable);
        if ((!is_int($value) && !is_float($value)) || $range === null || $range['max'] <= $range['min']) {
            return null;
        }
        return (int)round(max(0.0, min(100.0, ($value - $range['min']) / ($range['max'] - $range['min']) * 100.0)));
    }

    /** Stufe bzw. Öffnungsgrad in ganzen Prozent; null, wenn Wert oder Bereich unbekannt sind. */
    private function cardPercent(array $entry): ?int
    {
        $variable = $entry['roles']['level'] ?? 0;
        $value = $variable === 0 ? null : ($this->backend->read($variable)['value'] ?? null);
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        if ($entry['Type'] === 'blind' || $entry['Type'] === 'window') {
            $percent = $this->openPercent($entry, $value);
        } else {
            $range = $this->backend->range($variable);
            $percent = $range === null || $range['max'] <= $range['min'] ? null : ($value - $range['min']) / ($range['max'] - $range['min']) * 100.0;
        }
        return $percent === null ? null : (int)round(max(0.0, min(100.0, $percent)));
    }

    /** @return null|array{field: string, value: ?float, min: ?float, max: ?float, step: ?float, unit: string, label: string, lower: ?float, raise: ?float} */
    private function cardSetpoint(array $entry, string $field): ?array
    {
        $variable = $entry['roles']['setpoint'] ?? 0;
        $value = $this->backend->read($variable)['value'] ?? null;
        $value = is_int($value) || is_float($value) ? (float)$value : null;
        $range = $this->backend->setpointRange($variable);
        $step = $range === null || $range['step'] <= 0 ? null : $range['step'];
        // Ziele der Knöpfe „−“ und „+“: Ein Sonderwert außerhalb des Bereichs zählt vom nächsten Rand (Review 14.10.2026:
        // HM-CC-TC auf 100 = Ventil offen, die Seite rechnete von min aus und „+“ schickte 6.5).
        $base = $value ?? $range['min'] ?? null;
        if ($base !== null && $range !== null) {
            $base = max($range['min'], min($range['max'], $base));
        }
        $target = static function (int $direction) use ($base, $range, $step): ?float {
            if ($base === null) {
                return null;
            }
            $raster = $step ?? 0.5;
            $result = round(($base + $direction * $raster) / $raster) * $raster;
            if ($range !== null) {
                $result = max($range['min'], min($range['max'], $result));
            }
            return round($result, 2);
        };
        $control = ['field' => $field, 'value' => $value,
            'min' => $range['min'] ?? null, 'max' => $range['max'] ?? null, 'step' => $step,
            'unit' => $this->temperatureUnit($variable, (string)$entry['Type']),
            // Beschriftet wie Modus und Lüfterstufe (Layoutvergleich 13.10.2026: „24 °C“ unter „21,0 °C“ ohne Hinweis)
            'label' => $this->t($field === 'humidity' ? 'Target humidity' : 'Setpoint'),
            'lower' => $target(-1), 'raise' => $target(1)];
        // Knöpfe „Off“ und „On“ für die Sonder-Sollwerte, in der Reihenfolge wie −/+ (Burkhard 26.10.2026); auf einem
        // Sonderwert zeigt die Karte dessen Text statt „100 °C“
        if (($entry['SpecialVia'] ?? []) !== []) {
            $control['valueCaption'] = $value !== null && self::outsideRange($range, $value) ? $this->specialCaption($variable, $value) : null;
            $control['specials'] = [];
            foreach (['off', 'on'] as $command) {
                $special = $entry['SpecialVia'][$command] ?? null;
                if ($special !== null) {
                    $control['specials'][] = ['command' => $command, 'caption' => $special['caption'], 'active' => $value !== null && abs($value - $special['value']) < 0.01];
                }
            }
        }
        return $control;
    }

    /** Kein Treffer: Liegt es am Raum, am Namen oder an der Kombination? */
    private function noMatch(string $room, string $name): void
    {
        $this->problem = match (true) {
            $room !== '' && !self::isAllRooms($room) && !$this->rooms->isKnown($room) && $this->find($room, '', '') === [] => 'unknown_room',
            $name !== '' && $this->find('', '', $name) === []                                                                => 'unknown_name',
            default                                                                                                          => 'no_match',
        };
    }

    /** Zahl ohne überflüssige Nullen, auf eine Stelle; mit $decimals 2 für Längen wie 1.25 Stunden. */
    private static function formatNumber(float $value, int $decimals = 1): string
    {
        return rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    }

    private function t(string $text): string
    {
        return $this->backend->translate($text);
    }
}
