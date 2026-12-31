# HomeAgent: Entwicklung und Begründungen

Das Regelwerk für die Arbeit am Modul ist die `CLAUDE.md`. Hier steht zu jeder Regel, woher sie kommt: Anlass,
Messungen an echten Anlagen, verworfene Wege und Funde aus Reviews. Die Abschnitte folgen der Gliederung der
`CLAUDE.md`. Gelesen wird diese Datei bei Bedarf, etwa bevor eine Regel geändert oder eine verworfene Idee neu
aufgegriffen wird.

Ergänzt wird jeder Eintrag beim Abschnitt seines Themas. Namen aus dem Forum sind die öffentlichen Forennamen,
„betreute Anlage“ steht für Anlagen, die der Entwickler für andere pflegt.

## Protokoll

- Nur POST, Antwort `application/json`, GET 405, kein SSE, keine Sitzung, Benachrichtigungen 202.
- Eingaben sind begrenzt: Körper erst nach der Anmeldung lesen, Stapel höchstens 50 Nachrichten und ein
  `tools/call`, Argumente gegen das `inputSchema` prüfen.
- **Protokoll 2026-07-28 neben den älteren** („dual-era“, Backlog B62): Eine Anfrage mit
  `params._meta['io.modelcontextprotocol/protocolVersion']` geht nach 2026-07-28 (`McpProtocol::handleModern`):
  kein `initialize`, Kopfzeilen `MCP-Protocol-Version`, `Mcp-Method` und bei `tools/call` `Mcp-Name` müssen zum
  Körper passen (400, -32020), unbekannte Version 400 mit -32022 und der Liste, unbekannte Methode 404 (auch `ping`
  und `initialize`), kein Stapel. `server/discover` (auch ohne `_meta`), `resultType: complete` und Serverinfo in
  `_meta` jedes Ergebnisses, `tools/list` und `server/discover` mit `ttlMs` 300000 und `cacheScope: private`.
  Ohne `_meta` bleibt alles wie in 2025-11-25. Das Modul reicht die Kopfzeilen aus `$_SERVER['HTTP_MCP_*']` durch
  (`mcpHeaders`). Claude Code 2.1.296 verbindet so mit 2 statt 5 Anfragen (Mitschnitt
  `claude_code_2026-10-12_mcp_2026-07-28.json`, am nuc belegt 12.10.2026); die Claude-App über claude.ai nutzt weiter
  `initialize`.


## Anmeldung

- `Authorization: Bearer <Token>`, je Assistent ein Zugang (`Accesses`: Name, Token, Standardraum,
  „Nur abfragen“, „Token auch in der Adresse“). Mit `InPath` auch `/hook/homeagent/<InstanzID>/<Token>`
  für Clients ohne Anmeldung (Home Assistant, Claude-App mit „No sign-in“). Ein Header entscheidet allein.
- **Die Adresse geht nie ins Debug oder Log**, sie kann das Token tragen. Tokens unter 24 Zeichen sind
  ein Fehler der Zeile. Nach 20 abgewiesenen Anmeldungen in einer Minute ist der Hook für diesen Absender 60 s zu, nach 100 von allen
  zusammen für alle (`SignInGuard`, je Absender seit build 99, Backlog B60). Über Connect kommt alles von 127.0.0.1;
  `SignInGuard::sender()` nimmt dann den letzten Eintrag aus `X-Forwarded-For`, nur bei 127.0.0.1 oder ::1.
- **Ein unbekannter Standardraum sperrt nichts** (build 242, B96): Bis build 241 war er ein Fehler der Zeile. Bei der
  Durchsicht des Formulars am 24.10.2026 trug Burkhard an einem neuen Zugang den Standardraum „Gast“ ein, bevor es Räume
  gab; der einzige Zugang war gesperrt, der Endpunkt zu (201), und die Überschrift „Die Raumliste ist fehlerhaft oder kein
  Zugang ist fehlerfrei“ ließ raten, was zutraf. Jetzt wirkt der Raum nicht (`defaultRoomOf` gibt leer zurück, weder
  Werkzeuge noch `instructions` nennen ihn), Formular (`DefaultRoomsUnknown`) und Selbsttest nennen ihn, und die
  Überschrift nennt nur, was vorliegt (`closedHeading`). Wie bei Geräten, deren Raum fehlt (`missingRooms()`).
- **Ein fehlerhafter Eintrag sperrt nur sich selbst**: Zugang (`usableAccesses()`), Gerät
  (`usableDevices()`), Szene (`usableScenes()`), Energiebilanz als Ganzes (`usableBalance()`). Geprüft wird
  bei jedem Aufruf, eine gelöschte Variable sperrt ihr Gerät also sofort, ohne Übernehmen. Eine Anfrage
  prüft nur einmal (`checkedOnce` in Hook, Selbsttest und Formular; im Formular erst seit build 175, vorher prüfte die Spalte „Werkzeugliste“ je Zugang erneut, am nuc 523 bis 542 ms je Öffnen, danach 172 bis 260 ms), und Beschriftungen entstehen nur für fehlerhafte
  Zeilen: vorher übersetzte jede der rund zehn Prüfungen je Anfrage über 20 Texte je Gerät, `get_state`
  brauchte am nuc (152 Geräte) 4,5 bis 6,2 s, danach rund 45 ms (build 72). Warnung im Log,
  Überschrift im Formular „Fehlerhafte Einträge sind gesperrt“. Status 104 ohne Zugang mit Token, 201 bei
  Fehlern in der Raumliste oder ohne fehlerfreien Zugang (`endpointClosed()`); beides antwortet mit 503,
  nicht 401 (ein Client wie HA beginnt bei 401 die OAuth-Suche). Anlass: Im Blindtest vom 11.10.2026 zeigte
  das Formular Fehler gelöschter Variablen, der Status blieb 102.
- **Referenzen** wie BlindControl: `registerReferences()` in `ApplyChanges` (erst bei `KR_READY`, sonst über
  `MessageSink`) meldet jede Variable der Geräte und der Bilanz und jedes Szenenskript an, vorher fallen die
  alten weg. Dann nennt Symcon die Instanz beim Löschen einer Variable.
- **OAuth (angeboten, sobald Connect aktiv ist; den Schalter `OAuthEnabled` gibt es seit build 80 nicht mehr):** Autorisierungsserver und
  Ressource sind der Endpunkt selbst, der Issuer liegt unter dem Hook. Die Wurzel des Webservers
  (`/.well-known/…`) erreicht ein Modul nicht; Claude findet die Metadaten über
  `<Endpunkt>/.well-known/openid-configuration` (Mitschnitt 11.10.2026, `tests/fixtures/oauth_claude_2026-10-11.json`).
  Basis ist die Connect-Adresse (`CC_GetConnectURL`), nicht der Host der Anfrage; ohne aktives
  Connect gibt es die reservierten Pfade nicht (404). Sie gelten nie als Token in der
  Adresse und zählen nie als Fehlversuch. Über Connect kommt jede Anfrage von 127.0.0.1, der Absender
  steht nur in `X-Forwarded-For`. Die Anmeldeseite (`oauth/authorize`) kann zweimal kommen, der Service
  Worker der Kachel-Visu auf demselben Host ruft sie nach; ein GET darf nichts verbrauchen.
  Clients melden sich über ihr Client ID Metadata Document (CIMD, `client_id` ist eine HTTPS-Adresse):
  Das Modul holt es selbst (`fetchClientDocument`, nur HTTPS auf Port 443, 5 KB, 5 s, keine Weiterleitung;
  curl löst den Namen selbst auf, damit gilt das Zeitlimit auch für DNS, und `CURLOPT_PREREQFUNCTION` bricht vor der
  Anfrage ab, wenn die Adresse nicht öffentlich ist; ein nicht lesbares Dokument wird 60 s gemerkt, Code-Review 12.10.2026) und hält es eine Stunde im Buffer `OAuthClients`.
  Gekoppelt wird mit einem Kopplungscode je Zugang (`HAGT_CreatePairingCode`, 6 Ziffern, 10 min,
  einmal, nach 5 Fehleingaben verfallen, jede zählt auch im `SignInGuard`); der Client erbt den Zugang,
  gemerkt als SHA-256 seines Tokens. Wer das Token eines Zugangs ändert, trennt damit dessen
  OAuth-Clients. Kopplungs- und Autorisierungscodes liegen nur als Hash in den Buffern
  `OAuthPairings` und `OAuthCodes`. Fehler vor geprüfter Rücksprungadresse ergeben eine Fehlerseite
  (keine offene Weiterleitung), danach eine Weiterleitung mit `error`, `state` und `iss`.
  Der Token-Endpunkt (`oauth/token`, nur POST, Formular) löst den Code einmal ein (danach verbraucht,
  auch bei falschem `code_verifier`, sonst ließe sich der Prüfwert raten) und gibt ein Zugriffstoken für
  1 h aus, mit `offline_access` auch ein Erneuerungstoken. Erneuerungstokens rotieren und gelten 90 Tage
  ab der letzten Erneuerung; ein schon verbrauchtes widerruft die ganze Familie (Kopplung eines Clients
  mit einem Zugang, Attribut `OAuthGrants`, überlebt einen Neustart). Ausnahme ist das unmittelbar vorige
  Erneuerungstoken (`previous`), solange die letzte Erneuerung unbenutzt ist (`pending`, `OAuthServer::confirm` in
  `oauthAccess` löscht beides beim ersten Zugriffstoken ab dieser Erneuerung), höchstens `PREVIOUS_SECONDS` (7 Tage)
  ab der ersten unbestätigten Erneuerung (`since`; vorher ab der letzten, alle sechs Tage eingelöst galt es beliebig lange,
  Review 18.10.2026, N1):
  Es bekommt ein neues Paar, das nie zugestellte Token gilt als verbraucht und widerruft, falls es doch noch kommt.
  Anlass (betreute Anlage 16.10.2026, Fixture `oauth_betreut_2026-10-16_antwort_verloren.json`): Die Antwort auf eine
  Erneuerung kam wegen des Connect-Tageslimits nie an, claude.ai erneuerte 3 h 38 min später mit dem alten Token, und die
  Kopplung fiel. Eine Frist von Sekunden hätte nicht gereicht, der Client erneuert erst, wenn er den Endpunkt wieder
  braucht; ein gestohlenes voriges Token nützt nur bis zur ersten Benutzung der Erneuerung. Test `check-oauth-verloren.php`. Zugriffstokens liegen nur im
  Buffer `OAuthTokens`; nach einem Neustart erneuert der Client. Abgelaufene bleiben dort `EXPIRED_KEEP_SECONDS`
  (1 Tag), damit ein Client mit altem Token als „abgelaufen“ gilt und nicht als Fehlversuch (am 16.10.2026 zählten
  acht solche Anfragen im `SignInGuard`). Ein ungültiger Code oder ein ungültiges
  Erneuerungstoken zählt im `SignInGuard`. Am Hook gilt ein Bearer-Token, das kein festes Token ist, als
  OAuth-Zugriffstoken (`oauthAccess`, nur im Header): nicht abgelaufen, Familie vorhanden, der Zugang
  benutzbar und mit demselben Token. Der Client bekommt Werkzeuge, Rechte und Standardraum dieses
  Zugangs. Jede Kopplung hat eine Familie, auch ohne `offline_access`, damit sie sich widerrufen lässt.
  Kam ein Token mit und gilt nicht, sagt der 401 zusätzlich `error="invalid_token"` (RFC 6750).
  Aus dem Code-Review vom 11.10.2026 (build 78): Als Fehlversuch zählt nur ein Token, das nicht gilt
  (auch in der Adresse), ein falscher Kopplungscode und ein ungültiger Code bzw. ein ungültiges
  Erneuerungstoken; eine Anfrage ohne Anmeldung und ein bekanntes, abgelaufenes Zugriffstoken gehören zum
  normalen Ablauf. Erneuert wird nur für einen benutzbaren Zugang, sonst bleibt die Familie unverändert.
  Speicher ändert nur `changeStored` unter einer Sperre; ohne Sperre gibt es 503 statt Tokens, die nie
  gespeichert wurden. Körper an `oauth/authorize` und `oauth/token` höchstens 8 KB (413). Das CIMD wird
  nur von global erreichbaren Adressen geholt (`FILTER_FLAG_GLOBAL_RANGE`, also nicht aus 100.64.0.0/10).
  Security-Review vom 24.10.2026 vor der ersten öffentlichen Beta: `filter_var` hält die NAT64-Präfixe 64:ff9b::/96 und
  64:ff9b:1::/48 für global, über ein NAT64-Gateway erreichten sie aber auch private IPv4-Adressen; `publicAddress`
  lehnt beide ab. Mit wechselnder `client_id` löste außerdem jede Anfrage an `oauth/authorize` ohne Anmeldung einen
  Abruf aus, der einen PHP-Thread der Anlage bis zu 5 s belegt (die Skripte der Anlage teilen diese Threads), und der
  Merker für Fehlschläge griff nur je `client_id`. Seitdem zählt eine angegebene, nicht lesbare `client_id` im
  `SignInGuard` (ohne `client_id` wird nichts abgerufen, das bleibt kein Fehlversuch), und das Modul holt höchstens
  `CLIENT_DOCUMENT_FETCHES` (10) neue Dokumente je Minute über alle Absender (Buffer `OAuthFetches`); darüber gilt das
  Dokument als nicht lesbar. Claudes Dokument liegt eine Stunde im Zwischenspeicher, die Grenze trifft echte Clients nicht.
  Die Einwilligungsseite nennt in der Überschrift den Host der `client_id`, den Namen wählt der Client
  selbst. Bei mehr als 50 Kopplungen fallen die am längsten nicht erneuerten heraus. **Zuletzt benutzt** (`lastUse` je
  Familie, `OAuthServer::markUsed` in `oauthAccess`, höchstens alle `USE_STEP` = 600 s ins Attribut, sonst schriebe jede
  Anfrage; ohne gemerkten Wert gilt Kopplung bzw. letzte Erneuerung): claude.ai legt bei jedem neuen Hinzufügen des
  Connectors eine neue Kopplung an und lässt die alte stehen (nuc 12.10.2026: drei Zeilen „Claude-App“). Die Liste
  steht nach letzter Nutzung, neueste zuerst. Ein automatisches Ersetzen gleicher Clients am selben Zugang (Idee a)
  ist zurückgestellt: zwei Claude-Konten an einem Zugang würden sich gegenseitig abmelden.
  Ende zu Ende mit der Claude-App erprobt am 11.10.2026 (Connector mit „Jetzt anmelden“ und CIMD,
  Kopplungscode, danach `get_state`); die Token-Anfrage steht als Mitschnitt in der Fixture.
  ChatGPT (Forum t/144611 #90, 09.12.2026, gemeldet mit 1.5 build 316): Die Anmeldung endete mit „client document not
  usable“. Das Dokument unter `https://chatgpt.com/oauth/client.json` nennt im Einzelfeld `token_endpoint_auth_method`
  `private_key_jwt` und in der Liste `token_endpoint_auth_methods_supported` `none` und `private_key_jwt`. Laut
  OpenAI-Doku (developers.openai.com/plugins/build/auth) wählt ChatGPT aus der Schnittmenge dieser Liste mit der des
  Servers und nimmt das Einzelfeld nur, wenn es darin liegt. `clientFromDocument` nimmt ein Dokument deshalb auch an,
  wenn `none` in seiner Liste steht (1.6 build 322, Fixture `oauth_chatgpt_cimd_2026-12-09.json`, das Dokument
  unverändert). Verworfen: `private_key_jwt` selbst prüfen (zweiter Abruf für `jwks_uri`, RS256, Schutz gegen
  Wiederholung); neben PKCE, fester Rücksprungadresse und Kopplungscode ist es für die Kopplung nicht nötig. Der
  Tausch des Codes klappt: Zwei Anwender haben ChatGPT gekoppelt (t/144611 #92 und #96, Plus und Pro, 12/2026); eine
  mitgeschickte Client Assertion bliebe ungeprüft. Die Schritte in der README stammen aus #98. Auch mit
  `mcp` als einzigem Standard-Scope hält die Kopplung über die Stunde des Zugriffstokens hinaus: gekoppelt um 14:05,
  erfolgreiche Abfrage um 16:23 (#100). ChatGPT übernimmt `offline_access` aus den ermittelten OIDC-Scopes; die
  OpenAI-Doku sagt dazu nichts (gelesen 20.12.2026).


## Werkzeuge

- **`get_state`** filtert nach Raum, Etage, Typ und Name, `active_only` zählt nur Geräte mit an/aus und
  nennt die übrigen in einer Schlusszeile. Kennt keins der Geräte an/aus, gilt `active_only` nicht, dann kommen alle
  mit Zustand (joga1_2000 26.10.2026 mit Qwen3 14B über HA: „Ist der Rollladen offen?“ als `type=blind` mit
  `active_only` ergab „0 von 0 geprüften Geräten aktiv“ und die Schlusszeile, Qwen antwortete „nicht offen“, obwohl er
  offen war; Claude fragte in diesem Fall von sich aus ohne `active_only` nach). Rollläden zählen weiter nicht als
  aktiv (Entscheidung 08.10.2026), gemischte Treffer bleiben bei der Schlusszeile. Verworfen: die nicht gezählten
  Geräte immer mit Zustand nennen (fürs ganze Haus gut 100 Zeilen). `period` bzw. `from`/`to` liefern den Verbrauch aus den
  Archiv-Aggregaten, `period=now` die Leistung; fürs ganze Haus aus der Energiebilanz (Bezug + PV +
  Batterie entladen − Einspeisung − Batterie geladen), mit Autarkie und den fünf größten Geräten.
  Ein einzelner Netz- bzw. Batteriesensor mit Vorzeichen zählt wie bei Home Assistant (negativ = Einspeisung bzw.
  laden); der Haken „Vorzeichen umkehren“ der Zeile dreht das um (B77, `Invert` in `Sources`, nur ohne eigenes Gegenfeld;
  bis build 191 `InvertGridPower`/`InvertBatteryPower`, in der Bibliothek weiter `DeviceIndex::setInvertedPower`). Anlass: Der Marstek Venus E meldet positiv = laden; die Hausleistung lag damit um das
  Doppelte der Ladeleistung zu hoch. Der Selbsttest nennt je Sensor mit Vorzeichen Rohwert und Zählweise
  (`signedPowers`). Test `check-vorzeichen.php`, Orakel ist der Verbrauch aus einem Skript des Anwenders. Seit B77
  gibt es die Hausleistung jetzt auch ohne freigegebene Geräte (`houseOnly` mit `period=now`).
  Für Messwerte (Temperatur, Feuchte, Luftqualität, Messwert, Ist-Temperatur des Thermostats) liefern
  dieselben Zeiträume den Verlauf (Minimum / Mittel / Maximum je Stunde, Tag oder Monat).
- **`set_state`** mit `command` (`on`, `off`, `open`, `close`, `stop`), `percent` oder `temperature`;
  Widersprüche werden abgewiesen. `percent` ist bei Rollläden und Fenstern der Öffnungsgrad (0 zu,
  100 offen). `open` oder `close` mit `percent` gilt seit 27.10.2026 als `percent` (joga1_2000, Qwen3 14B über HA:
  „mache Rollladen halb runter“ kam als `close` mit 50 %, die Absage kostete eine Runde); der Befehl wählt dann nur
  Geräte, die ihn verstehen, ein Licht bekommt also nichts. `close` mit 100 und `open` mit 0 bleiben Widersprüche.
  Offen bleibt, dass ein Modell `close` mit 80 als „80 % zu“ meinen könnte; die Beschreibung von `percent` nennt den
  Öffnungsgrad. Ohne Raum, Etage, Typ oder Name passiert nichts; ein Name muss genau ein Gerät treffen,
  sonst kommt die Kandidatenliste mit Zustand. Geräte einer Gruppe, die den Befehl nicht verstehen,
  werden ausgelassen und gezählt.
- **`run_scene`** startet ein freigegebenes Skript; die Szenennamen stehen in der Beschreibung.
- **Aktionen laufen in einem eigenen Skript** (`IPS_RunScriptTextEx`), nie im Thread der Anfrage;
  manche Aktoren blockieren `RequestAction` bis zum Ziel. Fehlschläge meldet das Skript per
  `IPS_RequestAction(<Instanz>, 'ActionFailed', …)` zurück.
- **Rückmeldung:** erst alle Aktionen auslösen, dann gemeinsam bis 2 s auf die Variablen warten.
  Rollläden gelten als „fährt“, sobald Position, Fahrstatus oder ein Lebenszeichen (Aktualisierung nach
  dem Befehl) es zeigen; das Ziel einer Fahrt merkt sich der Buffer `Travels`. Seit 27.10.2026 nennt die Zeile von
  `set_state` dabei Ziel und „noch nicht am Ziel“ („fährt auf 50 % offen, noch nicht am Ziel (derzeit offen)“,
  „Fahrbefehl auf … gesendet, noch nicht am Ziel (letzte Position …)“). Anlass joga1_2000 (t/144611 #63): Qwen3 14B
  über HA meldete „halb runter“, Home Agent hatte „Fahrbefehl gesendet, noch keine Positionsmeldung (derzeit
  geschlossen)“ geantwortet. Der Satz der `instructions` zu „fährt“ kam dort nie an, weil die MCP-Integration von HA
  nur „The following tools are available from a remote server named …“ in den Prompt setzt
  (`components/mcp/__init__.py`); die Spezifikation stellt das frei („MAY be added to the system prompt“). Verworfen:
  den Satz zusätzlich in die Beschreibung von `set_state` (rund 25 Tokens je Anfrage für alle Clients).
- **Datum und Uhrzeit** hängt das Modul an jede Antwort von `get_state` (`withNow()` in `module.php`, nicht in
  `DeviceIndex`, damit Skriptfunktionen und Bibliothekstests ohne sie bleiben). In Anleitung oder Werkzeugliste
  veraltete sie, weil Claude-App und HA beides lange zwischenspeichern.
- **Genannte Geräte gehören in `name`** (B87): Die Beschreibung von `type` in `get_state` und `set_state` sagt es. „Ist die
  Fußbodenheizung an?“ ergab vorher in 2 von 13 Läufen `type=thermostat` und „keine Fußbodenheizung“ (die Geräte sind Schalter).
- **Ein neues Feld** von `set_state` kostet: eine Fähigkeit in `ROLES`/`TYPE_ROLES`, einen Eintrag in
  `abilitiesOf()`, einen Zweig in `setState()`, eine Eigenschaft im Schema und ein Dialogfeld.

- **Namenssuche** in Stufen: genauer Name oder Alias, dann die Anfrage als Teil des Namens, dann der
  Name in der Anfrage, aber nur an einem Wortanfang („Esstischlampe“ trifft „Esstisch“,
  „Außentemperatur“ trifft „Temperatur“ nicht). Nur die beste Stufe zählt.
- **Kein Treffer ist eine Auskunft** (Claude-App 10.11.2026: „Gibt es eine Kamera?“ ergab die richtige Antwort „Nein“, die
  App zeigte darüber „Fehlgeschlagen“ mit Warndreieck, weil `get_state` die Zeile „Kein freigegebenes Gerät passt zu …“
  mit `isError` lieferte). Mittelweg (Burkhard 10.11.2026): Ist der Filter in sich gültig (`unknown_name`, `no_match`),
  kommt dieselbe Zeile ohne Fehlerkennung; bei unbekanntem Raum (`unknown_room`) und unbekannter Etage bleibt sie ein
  Fehler, weil das Fehlersignal dort den zweiten Versuch mit der Raumliste anstößt. Dass schwächere Modelle ohne das Signal
  nicht nachbessern, ist eine Annahme, gemessen ist es nicht. `set_state`, `control_device` und `run_scene` bleiben Fehler
  (es wurde nichts geschaltet), `show_chart` auch (kein Diagramm). `show_devices` liefert die Auskunft mit leerer
  Kartenliste und ohne den Satz über gezeigte Karten. Die Liste „Was nicht geklappt hat“ führt den Aufruf weiter, sie hängt
  an `problem()`, nicht an `isError`. Test `check-kein-treffer.php`.
- **Räume als Vokabular:** Die Beschreibung von `room` nennt die Räume der Geräte und der Raumliste
  („Known rooms: …“), sonst kürzt ein Modell „Bad oben“ zu `room=Bad`.
- **Nur-Lese-Zugang:** `instructions` und die Beschreibung von `get_state` sagen dem Assistenten, dass
  der Zugang nicht schalten kann, damit er eine Absage richtig begründet.
- **Hinweistext für Skripte und KI-Assistenten** (Label im Formular): Ein Agent hat damit allein, ohne weitere
  Doku, eine Instanz eingerichtet (Blindtest 11.10.2026). Was er dort nicht fand (Clients
  mit Token in der Adresse, Connect-Adresse, Token erzeugen, Raumnamen, Felder je Typ, Richtung prüfen),
  steht seitdem drin; neue Felder und Typen gehören auch dorthin. Nach dem Prompttest vom 13.10.2026 nennt er die
  Claude-App mit OAuth und Kopplungscode statt mit dem Token in der Adresse, `show_chart` und `show_devices`, die weiteren
  Felder von `set_state` und die Properties der Energiebilanz.
  Prompttest über JSON-RPC an der Testbox (22.10.2026, builds 227 und 228): Der Agent rief `HAGT_UIDeviceForm` und
  `HAGT_UISourceForm` mit den zwei Parametern aus dem Hinweistext auf und bekam „Wrong parameter count“. Symcon
  verlangt jeden Parameter einer Modulfunktion, auch wenn er in PHP einen Vorgabewert hat. Seitdem nennt der Text die
  volle Signatur, dazu dass die Feldnamen aus `HAGT_UIDeviceForm` die Schlüssel in `Devices` sind, die Grenze zwischen
  `air_quality` und `measurement` und die Einheiten von Wärmeleistung und Wärmezähler. Der Auftrag für Assistenten steht
  seitdem öffentlich in `EINRICHTUNG.md`, mit `curl` und einer Konfigurationsdatei, damit das Kennwort weder im Befehl
  noch im Chat steht. Gemessen dabei: Eine Anlage ohne Fernzugriff-Kennwort nimmt JSON-RPC im lokalen Netz ohne
  Anmeldung an (Testbox), mit Kennwort antwortet sie mit HTTP 401 und -41001 (nuc).
  Prompttest eines Anwenders mit Codex (09. und 10.12.2026, Anlage mit 1700 Instanzen und 6500 Variablen): Der Auftrag
  lief durch, der Assistent nannte zehn Stellen, an denen er raten oder fragen musste. Seit build 324 steht im
  Hinweistext, dass 0 oder 1 bei jedem Variablenfeld „nicht gesetzt“ heißt (stand nur bei den Geräten, er las es aus dem
  Export ab) und dass Zeilen derselben Art in `Sources` zusammenzählen, ein Netzzähler mit zwei Tarifregistern also zwei
  Zeilen bekommt. Im Auftrag: Der Alexa-Name ist nur ein Anhalt (eine Steckdose hieß dort „Fernseher“), ein vorhandener
  Eintrag, dessen Name dem Objektpfad seiner Variable widerspricht, wird offene Frage, je Verbraucher eine Zeile (bei
  Homematic IP der erste Kanal mit Aktion; „Test“ im Namen entschied nichts, ein so benanntes Skript war aktiv),
  getrennte Soll- und Istposition eines Rollladens als offene Frage, und Hinweise des Selbsttests halten bei OK nicht
  auf (er meldete OK und sieben Abweichungen in alten Zählerdaten). Unverändert: Räume auf mehreren Etagen behalten den
  gemeinsamen Alias, Richtung und Stellung bestätigt der Anwender. Zwei Tarifregister sind an keiner eigenen Anlage
  gemessen; dass gleiche Zeilen zusammenzählen, prüft `check-quellen.php` an zwei Netzzeilen eines Mitschnitts.

- **Ablaufpläne als Szenen** (build 243, B98): Der Szenendialog bot Ablaufpläne schon an (Durchsicht 24.10.2026). Am nuc
  belegt: `IPS_RunScript` auf einen Ablaufplan mit einem Schritt „Warten“ liefert `true`, die Ablaufplan-Statistik zeigt
  den Durchlauf mit Status 2 „Erfolgreich beendet“. Ein leerer Ablaufplan startet nicht (`false`, Warnung „Kann
  Ablaufplan nicht starten, sofern keine Aktionen definiert wurden“); das Modul meldet dann den Fehlschlag.

## Geräte und Typen

- **Melder mit einer Zahl** (Fenster, Tür, Präsenz, Wasser): aktiv über 0, mit dem Haken „Umgekehrt“ nur bei 0
  (`activeValue`, auch in der Zeitleiste; an schaltbaren Geräten dreht der Haken keine Zahl, ein Dimmer auf 0 bleibt aus).
  Hat die Variable Einträge, steht der Eintrag in Klammern, außer er ist nur ein anderes Wort für den gezählten Zustand
  (`PLAIN_CAPTIONS`); ohne Haken bleibt so „offen (Geschlossen)“ sichtbar. Anlass Forum 14.10.2026: Fenstergriffe über
  Matter melden den Türstatus (0 Geöffnet, 1 Geschlossen, 2 Blockiert, 3 Gewaltsam geöffnet, 4 Unbekannter Fehler,
  5 Angelehnt), die Claude-App sagte „offen (Geschlossen)“, und der Haken wirkte nur auf Wahrheitswerte. Home Assistant
  übersetzt das Attribut in der Matter-Integration fest (0, 2, 3 offen, 1 zu, 4 und 5 unbekannt); das Modul sieht nur
  die Variable. Test `check-ganzzahl-melder.php`.
- **Richtung eines Rollladens** aus der Darstellung „Rollladen“, sonst aus einem Profil mit `.Reversed`,
  sonst aus dem Modul des Geräts (`SymconDeviceBackend::OPEN_AT_MAX_MODULES`: HomeAssistant-Modul, Ident
  `cover_…`, 100 offen), sonst ist der kleinste Wert offen; der Haken „Richtung umkehren“ dreht es um.
  Anlass: Im Blindtest vom 11.10.2026 fuhren HA-Rollläden (Schieberegler 0 bis 100 %) falsch herum.
- **Stopp:** über eine Stoppvariable (Wahrheitswert oder Eintrag „Stop“), sonst über das Modul des
  Geräts (`SymconDeviceBackend::STOP_MODULES`, Homematic und Velux KLF200).
- **Lamellen (B122, 27.12.2026):** Wunsch eines Anwenders im Vorstellungsthema (Zeptrion Air, eigenes Modul mit Position
  und Drehgrad als zwei Variablen). Kein eigener Typ, sondern die wahlweise Rolle `slats` am `blind`, wie `SlatsLevelID` in
  BlindControl. Nur Prozent: Welche Stellung waagerecht ist, kennt das Modul nicht und fragt nicht danach (Burkhard: „bei
  einem Rollladen kenne ich den halb geöffnet wert auch nicht“).
  - Richtung: Mit der Darstellung „Rollladen“ ist außen 100 %, sonst der größte Wert (die angezeigte Zahl). Der Haken
    `SlatsInvert` ist unabhängig von „Richtung umkehren“: Am Screenshot des Anwenders steht innen auf 100, der
    Entwicklungszweig desselben Moduls legt es umgekehrt an.
  - Reihenfolge: Laut Quelltext jenes Moduls dreht eine Fahrt die Lamelle auf 0 bzw. 100, und ein Lamellenbefehl während
    der Fahrt wird gepuffert. Käme die Lamelle zuerst an, wäre sie nach der Fahrt weg. `request()` startet je Aktion ein
    eigenes Skript, die Reihenfolge wäre Zufall; deshalb `requestInOrder` mit beiden Aktionen in einem Skript. Scheitert
    die Fahrt, entfällt die Lamelle. Lässt sich die Lamelle nicht stellen, fährt auch der Rollladen nicht.
  - Solange der Rollladen fährt, gilt die Lamelle als nicht bestätigt, auch wenn ihr Wert schon passt. Das zählt wie ein
    fahrender Rollladen nicht als Problem (`underway`).
  - Code-Review von build 329 (28.12.2026), behoben in build 330: (1) `slats` allein galt während einer Fahrt sofort als
    gestellt, wenn der alte Wert passte; jetzt zählt die Fahrt laut Fahrstatus oder gemerktem Ziel (`travelling`). Ohne
    Fahrstatus und mit einer Position, die sofort auf dem Ziel steht (Zeptrion Air), bleibt die Fahrt unsichtbar.
    (2) Die Karte fragte nur 6 s nach; jetzt, bis der Regler den verlangten Wert zeigt, höchstens 90 s. (3) Verglichen
    wird in ganzen Prozent (`slatsReached`), weil 49,8 als „auf 50 % gesendet … (derzeit 50 %)“ dastand. Für die Position
    gilt weiter die Toleranz von 0,006. (4) `close` mit `slats` für einen Raum ließ Rollläden ohne Lamellen offen;
    jetzt fahren sie mit (`$withoutSlats`), Fenster mit Antrieb nicht. Beim Namen bleibt es bei der Absage.
  - Nachreview von build 330 (28.12.2026), behoben in build 331: Die Karte verglich ihren Regler mit dem verlangten Wert.
    Eine Ganzzahl mit weniger als 100 Stufen trifft ihn oft nicht (0 bis 90: 5 % ergibt 4 %), die Seite fragte dann 90 s
    nach und behielt den Hinweis. Jetzt nennt `control_device` das gerundete Ziel (`controls.slats.target`).
  - Erprobt am 28.12.2026 von einem Anwender mit Zeptrion Air (build 330, „Rollladen zu, Lamellen auf 50 %“). Offen: Bei Aktoren, die eine Lamelle während der Fahrt annehmen und die Fahrt dann abbrechen,
    wäre ein Warten auf das Ende der Fahrt nötig.
- **Fahrstatus:** `reportsMoving` liest einen Wahrheitswert, eine Zahl ungleich 0 oder einen Text außer leer, stop,
  stopped und idle als „fährt“. Anlass 09.12.2026: Der Assistent eines Anwenders fand beim Einrichtungsauftrag
  `MovingVariableID` nur als Feldname im Formular und wusste nicht, ob Homematic IP `ACTIVITY_STATE` passt; der
  Hinweistext nannte weder Fahrstatus noch Stopp. Die Wertelisten von der Zentrale (`getParamsetDescription` am
  Rollladenkanal): `PROCESS` STABLE 0, NOT_STABLE 1; `ACTIVITY_STATE` UNKNOWN 0, UP 1, DOWN 2, STABLE 3. Mit
  `ACTIVITY_STATE` als Fahrstatus hieße der Zustand dauernd „fährt“, und `set_state` bestätigte die Fahrt ohne Beleg.
  Verworfen: ein Sonderfall für `ACTIVITY_STATE` im Code (zu speziell, andere Aktoren bringen andere Aufzählungen)
  und vorerst eine Prüfung im Selbsttest auf einen Fahrstatus, der im Stillstand „fährt“ meldet. Seit build 323 steht
  die Regel im Hinweistext und in der README; nicht gemessen ist `PROCESS` während einer Fahrt.
- **Fenster mit Antrieb** tragen in `get_state` den Zusatz „with drive“, sofern `set_state` sie fahren kann
  (nicht bei „nur abfragen“); die Beschreibung von `get_state` erklärt ihn. Anlass: Die Claude-App konnte
  „Welche Fenster kannst du öffnen?“ nicht beantworten. Antworten von `set_state` bleiben ohne Zusatz.
  Bei gemischten Treffern zählt eine Schlusszeile die Fenster mit Antrieb (build 68): die Claude-App verzählte
  sich zweimal („fünf“, dann sechs aufgezählt).
- **Prozent beim Licht rechnet das Modul selbst**; der Anzeigetext von Symcon schneidet ab.
- **Farbtemperatur** (`colortemp`, Feld `color_temperature` in Kelvin): Ein Bereich bis 1000 heißt Mired,
  umgerechnet wird im Modul. Die Schrittweite der Darstellung zählt nicht (nur Raster des Reglers), ein
  Wert außerhalb geht aufs nächste Ende, ein ausgeschaltetes Licht wird eingeschaltet. Farbe geht
  als Ganzzahl (`color`, Feld `color` mit fester Liste `DeviceIndex::COLORS`), Farbe als Text noch nicht:
  die Doku beschreibt das Textformat nicht (Doku-Feedback 10.10.2026), und das HomeAssistant-Modul
  schreibt RGB als `{"r":…}`, xy und HS aber als Liste. Die Abfrage nennt die nächstliegende Farbe.
  Ein Licht ohne Schaltzustand gilt als an, solange die Farbe nicht schwarz ist; `off` setzt sie auf 0,
  und zwar erst nach der bestätigten Stufe. Als „aus“ gemeldet wird sie erst, wenn auch die Farbe schwarz ist (`status` je
  Gerät aus `runLevel`), ein nicht ausgelöster Farbbefehl ist ein Fehlschlag (Code-Review 12.10.2026). (IPS-868 schreibt bei jedem Weißbefehl den alten Farbwert mit;
  `FakeBackend` bildet das über `schreibtAltwert` nach).
- **Sollwert:** Bereich und Schrittweite aus Darstellung oder Profil, Sonderwerte mit Text am Rand
  („On“; nicht ein Eintrag ohne Text oder mit Formatnamen wie „%d“, Review 18.10.2026, N7) zählen nicht dazu, bei einem Profil ohne Schrittweite um 0,5 (das Raster der Karte; Homematic-IP-Profil
  einer betreuten Anlage mit Einträgen 15 bis 24 und „On“ bei 30,5, vorher bis 30,5, 16.10.2026). Dasselbe gilt für die
  Darstellung „Wert“ (Schieberegler) mit Intervallen, die genau einen Wert durch einen festen Text ersetzen (`intervalEntries`):
  Nach der Umstellung der Homematic-IP-Sollwerte von Profil auf Darstellung 4,5 bis 30,5 mit „Off“ und „On“ (25.10.2026)
  meldete die betreute Anlage „Soll 30.5 °C“ statt des Sonderwerts, weil nur der Profilzweig die Ränder prüfte und die
  Einträge nur `OPTIONS` lasen. Batteriegeräte melden den neuen Sollwert oft schon über die Zentrale,
  bevor das Gerät ihn übernimmt. Hat das Profil keine Schrittweite, gilt der kleinste Abstand seiner Einträge mit Zahlen
  (B81, 18.10.2026: dasselbe Homematic-IP-Profil hat Einträge im Abstand von 0,5; der Selbsttest meldete „in Schritten
  von 0“, `set_state` rundete nicht). Das gilt nur für dichte Einträge (`associationStep`: mindestens drei Abstände, jeder
  ein Vielfaches des kleinsten, höchstens 1; Review 18.10.2026, M2: zwei Zahlen an den Rändern ergaben Schrittweite 24, und
  21 °C wurde 30 °C). Sonst bleibt sie 0, der Selbsttest sagt „ohne feste Schrittweite“.
- **Sonder-Sollwert per Befehl** (26.10.2026): Claude sollte die Heizung im Musikzimmer auf „On“ stellen, bekam für
  30,5 °C die Absage „außerhalb von 6 bis 30 °C“ und meldete, „On“ gehe über die Schnittstelle nicht. Das Thermostat ist
  ein HM-CC-TC mit „On“ bei 100 und „Off“ bei 0 (Intervalle der Darstellung), 30,5 hatte das Modell vom Wandthermostat
  geraten. Seitdem gehen `on` und `off` beim Thermostat ohne Modus auf den Sonderwert mit diesem Text (`specialSetpoints`
  im Konstruktor wie `StopVia`, `runSpecialSetpoint` über `runSetpoint` mit dem Wert je Gerät, ein gemeinsames Warten),
  und die Absage einer Temperatur außerhalb des Bereichs nennt sie (`specialHint`). Nur mit `type=thermostat` oder
  Namen, weil „Musikzimmer aus“ das Licht meint und „Off“ beim HM-CC-TC das Ventil schließt. Keine Bedeutung im Text
  (Regel „erfindet das Modul nicht“), keine Karte mit Schalter: „On“ heißt beim HM-CC-TC Ventil dauerhaft offen, ein
  Antippen sollte das nicht auslösen (Burkhard: on und off beide). Mitschnitt `nuc_2026-10-26_sonderwert_befehl.json`.
  Am selben Tag wollte Burkhard „On“ und „Off“ doch auf der Kachel: als Knopfleiste rechts in der Sollwertzeile (wie eine
  Auswahl, gewählt in der Farbe der Art), nicht als Schalter; ein Sonderwert zeigt dort seinen Text statt „100 °C“.
- **Luftbe-/entfeuchter** (Typ `humidifier`): `state` (Ein/Aus), `humidity` (Ist-Feuchte), `setpoint`
  (Zielfeuchte, Feld `humidity` von `set_state` über `runSetpoint`, Einheit ohne Angabe %). Gemessen am
  Luftentfeuchter über das HomeAssistant-Modul: Die Darstellung nennt 35 bis 85 in Einerschritten, das Gerät
  nimmt aber nur Fünferschritte; 56 kam nie an, die Antwort sagt dann „noch nicht bestätigt“. 60 brauchte
  1,7 bis 2,3 s. Modus (`mode`) und Lüfterstufe (`fan`) sind **Auswahl per Name** (`runOption`, Felder `mode`
  und `fan_speed`): Treffer auf Beschriftung oder Wert aus `DeviceBackend::options()` (Darstellung `OPTIONS`,
  sonst Profilzuordnungen), Name in der anderen Auswahl ergibt einen Hinweis, die Einträge der freigegebenen
  Geräte stehen als Vokabular in der Beschreibung (kein `enum`; aus `$row['roles']` der aufbereiteten Einträge, bis build 99 blieb
  die Liste leer, gefunden im Bedienungs-Blindtest 12.10.2026). Die Rollen sind nicht an den Typ gebunden;
  Lüftung, Thermostat-Betriebsart und Radiosender sollen denselben Weg nehmen. Befehle kurz hintereinander
  brauchten am Entfeuchter über 2 s (gemessen 11.10.2026), die Antwort sagt dann „noch nicht bestätigt“.
- **Klimagerät** (B19, 13.10.2026): Typ `thermostat` mit den wahlweisen Rollen `mode` und `fan`, Felder `mode` und
  `fan_speed` wie beim Luftentfeuchter (`runOption`), Zeile „Soll 24 °C (derzeit 20.0 °C), Aus, Lüfter Auto“. Ein/Aus geht über
  den Modus, kein eigener Schaltzustand (die Rolle `state` ist beim Thermostat die Ist-Temperatur). Leistung und Zähler
  wahlweise wie beim AV-Receiver (Typ `media`, B85, 18.10.2026); die Karte behält die Ist-Temperatur bzw. die Lautstärke als
  Hauptwert, und die Leistung allein ist nur dann der Zustand, wenn ein Gerät sonst nichts hat (`stateOf`; vorher verdrängte
  sie den Sollwert eines Klimageräts ohne Ist-Temperatur). Test `check-leistung-typen.php`. `command=off` setzt
  den Eintrag `off` (Wert oder Beschriftung) über `runOption`, ohne diesen Eintrag nennt die Zeile die Einträge; `on` gibt es
  nicht, Heizen, Kühlen und Auto wären alle möglich (Burkhard 13.10.2026). Die Karte hat deshalb keinen Schalter. Gemessen an einem
  Panasonic-Klimagerät über das HomeAssistant-Modul: Modus nach 1,2 bis 1,5 s bestätigt, Lüfterstufe erst nach 2,7 bis 3,2 s
  (nach der Wartezeit, also „noch nicht bestätigt“); Test `check-klima.php`. Homematic-Wandthermostate haben an
  `CONTROL_MODE` keine Aktion (Modus über `AUTO_MODE`, `MANU_MODE` …), das geht so nicht.
- **Klimagerät mit eigener Ein-Aus-Variable** (B116, build 314, 15.11.2026): Das Modul Panasonic ComfortCloud führt
  an/aus in „Betrieb“ (Ident `Operate`, Wahrheitswert mit Aktion) und die Betriebsart ohne „Aus“; sie behält die zuletzt
  gewählte Art. An einer betreuten Anlage erschienen fünf seit Wochen ausgeschaltete Geräte deshalb als „Heizen“ bzw.
  „Kühlen“, und `active_only` meldete „keins kennt an/aus“. Neu ist die wahlweise Rolle `switch` (`SwitchVariableID`) am
  `thermostat`. Entscheidungen:
  - Ausgeschaltet lautet die Zeile „off (setpoint 24 °C, currently 17.0 °C)“ ohne Betriebsart, Lüfter und Ventil.
    Eingeschaltet bleibt sie, wie sie war.
  - `on` schaltet nur mit `type=thermostat`, mit Namen oder von der Karte ein: „Büro an“ meint das Licht (wie bei der
    Musik, B86). `off` nimmt das Klimagerät wie bisher mit, so war es auch über den Modus.
  - Absage und Schlusszeilen nennen nur den Namen als Weg, nie `type=thermostat` (build 315, Code-Review 15.11.2026,
    Befund 1): Der Aufruf mit Raum und Typ stellt auch einen Heizkörperthermostat desselben Raums auf „On“. Die
    Beschreibung von `command` sagt es ebenfalls (Befund 6). Die Absage zum Klimagerät kommt vor der zum Sonder-Sollwert.
  - Die erste Zeile eines Verlaufs zählt nur Zeitleisten an/aus mit Archiv (Befund 4, Mitschnitt: drei von fünf
    „Betrieb“ ohne Verlauf). Seit build 316 (Nachreview von 59d89be, Befunde 3 und 4) entscheidet auch die Kurzfassung
    nur nach den archivierten, und die übrigen stehen wie jede Auslassung in einer Schlusszeile über `unarchivedList`
    (mit Rolle `switch`), nicht mehr als Gerätezeile zwischen den Verläufen.
  - Nachreview von 59d89be, build 316: Bei mehreren Klimageräten sagt die Absage „je Gerät ein Aufruf“, aus mehreren
    Räumen mit dem Raum aus der Klammer in `room` („Call again with name: A, B“ war kein gültiger `name`, Befund 1).
    Neben einem Klimagerät nennen Schlusszeile und Beschreibung von `command` beim Sonder-Sollwert für `on` nur den
    Namen, weil `type=thermostat` das Klimagerät mit einschaltet (Befund 2). Schlusszeilen von `set_state` nennen
    höchstens `CLOSING_NAMES_MAX` (5) Namen, sie hängen an jeder Antwort (Befund 5).
  - Nachreview von af87f1c, build 317 (25.11.2026): Ohne Raum im Filter (`floor=`) nennt die Absage zu `on` den Raum als
    `room=`, wenn alle ausgelassenen Klimageräte in einem Raum stehen (Befund 1, am Mitschnitt nachgestellt: alle fünf
    Geräte heißen „Klimaanlage“, `name` allein ergab eine Kandidatenliste; Vorbild ist die Absage beim Verlauf). Die
    Beschreibung von `command` sagte „on … only with its name“ und gleich danach, dass `type=thermostat` es auch
    einschaltet. Jetzt nennt sie beide Wege und rät neben einem Sonder-Sollwert zum Namen (Befund 4).
  - Sollwert, Betriebsart und Lüfterstufe schalten ein ausgeschaltetes Gerät nicht ein, eine Schlusszeile sagt es.
    Home Assistant schaltet beim Moduswechsel ein; verworfen, weil „stell auf Kühlen“ im Winter sonst ein Gerät startet.
  - Mit der Variable entscheidet sie allein über an/aus, auch wenn die Betriebsart zusätzlich „Aus“ kennt. Die
    Sonder-Sollwerte „On“/„Off“ gelten dann nicht.
  - Verlauf mit Typ oder Namen: Zeitleiste an/aus neben Ist-Temperatur, Sollwert und Ventilen, im Diagramm ein Band, das
    wie das des Sollwerts nicht gegen `TIMELINE_CHART_MAX` zählt. Bei `type=temperature` nicht.
  - Selbsttest: Hinweis bei Betriebsart ohne Eintrag „Aus“ und ohne Ein-Aus-Variable (`modesWithoutOff`). Sind die
    Einträge unbekannt, kommt kein Hinweis.
  - „Umgekehrt“ gibt es am Thermostat nicht, `true` heißt an.
  Fixture `betreut_2026-11-15_klima_ein_aus.json` aus einem lesenden Mitschnitt aller fünf Geräte (alle aus). Echt sind
  Werte, Texte, Aktion ja/nein, Archivstatus und der Verlauf von „Betrieb“ zweier Geräte. Angenommen und im Test so
  markiert: ein eingeschaltetes Gerät, die sofortige Rückmeldung nach dem Schalten, eine Aktion an Sollwert und
  Betriebsart (im Mitschnitt hat nur „Betrieb“ eine) und die Einträge der Betriebsart (Profile nicht mitgeschnitten).
  Noch nicht: ein Mitschnitt mit Schaltvorgang, die Karte im Bild geprüft (`devices.html` ist unverändert, der Schalter
  ist der vorhandene), „Öko-Modus“ des Geräts.
- **Lüftung** (Typ `fan`, build 90): `state`, `mode`, `fan`, wahlweise `power`/`energy`; Pflicht Ein/Aus oder
  Lüfterstufe. Zeile und Befehle wie beim Luftbe-/entfeuchter (`humidifierText`, `runOption`), hier mit Ganzzahlwerten aus
  den Profilzuordnungen. Gemessen an einer Ambientika (12.10.2026): `RequestAction` blockiert 2,2 bis 2,4 s, das Modul
  setzt den Wert vorher selbst; Test `check-lueftung.php`.
- **Mediaplayer** (Typ `media`): Fähigkeiten `state` (Ein/Aus), `playback`, `volume`,
  `mute`, `title`, `artist`, wie sie Symcon in der Darstellung „Media Player“ zusammenfasst. Die Werte der
  Wiedergabe hängen am Profil (`DeviceIndex::PLAYBACK_CODES`, an der Anlage gelesen): `~Playback…` zählt
  0 Zurück, 1 Stop, 2 Play, 3 Pause, 4 Weiter, der eingebaute Media Player (`~PlayerStatus`) 1 Play, 2 Pause,
  3 Stop. Das HomeAssistant-Modul hat nur eine Befehlsvariable (Wert -1); als `state` darf dort sein
  Statustext stehen (`MEDIA_STATES`: playing, paused, idle, buffering, standby, on, off), die Phase kommt
  dann daraus (`playbackPhase`). Aktiv ist, was spielt oder an ist ohne Wiedergabezustand.
  `play`, `pause`, `stop`, `next`, `previous` (`runPlayback`): gesendet wird der Wert aus dem Profil, ein
  fremdes Profil wird abgewiesen, ein Player in der Zielphase bekommt nichts. Play/Pause/Stop sind bestätigt,
  wenn die Phase stimmt, Weiter/Zurück, wenn sich Wiedergabewert, Titel oder Interpret ändern. Das
  Sonos-Modul meldet „Weiter“ teils nach 0,2 s (Status -1), teils erst nach 4,5 s mit dem neuen Titel;
  über das HomeAssistant-Modul kam „paused“ in 3 s nie. Dann bleibt es bei „noch nicht bestätigt“, die
  Wartezeit bleibt 2 s. `stop` teilt sich in Rollläden (`runStop`) und Mediaplayer.
  Ein gemeldeter Fehlschlag geht der Variable vor (B110, 13.11.2026): Im Vergleichslauf über HA Assist meldete
  `set_state` bei „Spiel die Musik im Wintergarten weiter“ dreimal „spielt“, das Sonos blieb still. Die Warteschlange
  war leer, das Sonos lehnte mit UPnP-Fehler 701 ab. Das Sonos-Modul schreibt den Zielwert aber schon beim Senden in die
  Variable (gemessen nach 12 bis 24 ms), der Fehlschlag der Aktion stand nach 31 bis 47 ms fest, und die Variable fiel
  erst mit der nächsten Abfrage des Moduls zurück (nach 0,15 bis 4 s). Das Werkzeug sah den Zielwert, hörte auf zu
  warten und sah den Fehlschlag nicht mehr an; er stand nur im Log. Jetzt zählt die Variable frühestens
  `PLAYBACK_SETTLE_MS` (200 ms) nach dem Senden, und ein Fehlschlag gilt auch dann, wenn sie den Zielwert zeigt. Kostet
  am Sonos-Modul rund 0,1 s je Befehl, über das HomeAssistant-Modul nichts (der Statustext kommt später). Eine Abfrage
  gleich danach kann noch „spielt“ zeigen, bis das Sonos-Modul die Variable berichtigt. Nur für Wiedergabebefehle:
  Bei den übrigen Aktionen ist kein Fall gemessen, in dem ein Modul trotz gemeldetem Fehlschlag den Zielwert hält.
  Der Fehlertext dazu lautete „Fatal error: Uncaught Exception: Error during Soap Call: UPnPError s:Client 701 (…) in
  C:\ProgramData\Symcon\modules\Sonos\libs\sonosAccess.php:812 Stack trace: #0 …“, bis 300 Zeichen in der Zeile des
  Geräts. Pfade der Anlage und Quelltextstellen helfen dem Assistenten nicht und gehören nicht in seine Antwort. Seit
  build 299 bleibt von einer Exception die Meldung (`DeviceIndex::errorText`: Vorsatz und Klasse weg, Schnitt am letzten
  „ in <Datei>:<Zeile>“), das Log der Instanz behält den ganzen Text. Texte ohne diesen Rahmen („HomeMatic Fehler:
  Failure“, „No valid action available“) bleiben unverändert. Gemessen ist nur der Windows-Pfad; der Fall mit
  Schrägstrichen steht im Test als angenommen.
  `volume` (Prozent), `volume_change` (Punkte, gekappt bei 0 und 100) und `mute` stehen je allein
  (`runVolume`, `runMute`, gemeinsames Warten in `confirmJobs`). `volume` oder `volume_change` dürfen mit `play`,
  `pause` oder `stop` kommen (erst Lautstärke, dann Befehl, `combineResults` über den Status je Gerät aus
  `confirmJobs`); das spart eine Runde (Bedienungs-Blindtest 12.10.2026, Leitbild „schnell vor günstig“). Die Lautstärke zählt in Prozent des
  Bereichs: Sonos-Modul `~Volume` 0 bis 100 (Ganzzahl), HomeAssistant-Modul Kommazahl 0 bis 1 aus der
  Darstellung (ein Befehl 25 wird dort 1 = 100 %, gemessen). Gesendet wird auf ganze Prozent gerundet.
  Gesendet wird im Raster der Variable (`range()['step']`, Darstellung `STEP_SIZE` oder Profil `StepSize`): Das
  Denon-Modul (DenonAVRTelnet, -80 bis 18 dB, Schritt 0.5) lehnt -50.6 ab und nimmt -50.5 an, gemessen 12.10.2026
  (`check-lautstaerke-db.php`). Ein Bereich in anderer Einheit steht in der Abfrage dabei („64 % = -17.5 dB“).
  Mit `volume_change` ist `set_state` nicht mehr idempotent (`idempotentHint`). `play` ohne Raum,
  Etage und Name (Typ höchstens `media`) setzt fort, was in der letzten Stunde per Werkzeug pausiert
  wurde (`recentlyPaused`, Merker über `DeviceBackend::rememberPaused`, im Modul Buffer `Paused`, unter einer Sperre wie alle Buffer, die gleichzeitige Anfragen ändern).
  Noch offen: Ein/Aus; das Sonos-Modul hat an `Volume` teils keine Aktion (dann „nicht stellbar“).
  Ein Player nur mit Lautstärke (13.11.2026): Der Einrichtungsauftrag hatte an einem Echo nur die Lautstärke eingetragen,
  die Zeile lautete „Bad | Echo | media | (Lautstärke 40 %)“. Bei „Was läuft im Bad?“ brauchte das Modell zweimal von
  drei eine zweite Runde und sagte einmal „der Echo hat keinen Status angegeben“. Jetzt ist die Lautstärke dort der
  Zustand („Lautstärke 40 %“), so wie die Leistung bei einem Gerät, das nur sie hat. Ein Wort wie „Wiedergabe unbekannt“
  kommt nicht dazu: Das Modul weiß bei so einer Zeile nichts über die Wiedergabe und erfindet nichts.
- **Mediaplayer ein/aus** über den Schaltzustand, wenn er ein Wahrheitswert mit Aktion ist (Denon-Receiver am nuc:
  an nach 0,5 s, aus nach 0,1 s); der Statustext des HomeAssistant-Moduls wird nie geschaltet. Ohne solchen Schaltzustand,
  aber mit Wiedergabe pausiert `off` und `on` mit `type=media` setzt fort (`pausesOnOff`, `runPlayback`; B86): Im Vergleichslauf gegen HA
  (18.10.2026) wies `set_state` „Musik im Wintergarten aus“ am Sonos ab, das Modell brauchte dreimal von drei eine zweite
  Runde mit `stop`. Pause statt Stopp, damit `play` ohne Raum ihn wiederfindet (Burkhard). Die Beschreibung von `command`
  nennt das nur, wenn es so einen Player gibt (dieselbe Prüfung `pausesOnOff`, auch ein Statustext ohne Aktion). Ohne
  `type=media` lässt `on` solche Player aus und zählt sie, „Wintergarten an“ startet keine Musik (Burkhard 18.10.2026 nach
  dem Review); trifft `on` nur solche Player, nennt die Absage `type=media`. Test `check-musik-aus.php`.

- **Ventile** (B101, Burkhard 25.10.2026: „ventilstellungen der heizkörper auch abfragen“). Home Assistant kennt am
  Thermostat nur `hvac_action`; die Stellung legen Integrationen als eigenen Sensor je Ventil an, ohne Bezug zum Thermostat,
  und „welche Heizkörper heizen“ muss das Sprachmodell selbst zusammensuchen. Hier ist das Ventil eine Fähigkeit des
  Thermostats. Drei feste Felder nebeneinander statt einer Unterliste (Burkhard: am nuc haben Wohnzimmer, Schlafen und Bad
  je zwei Antriebe), gezeigt und gewertet wird das offenste. Schwelle: Im Archiv des nuc (Winter 01-03/2026) gehen die
  geregelten HM-CC-VD auf 0, ein Ruhewert ist nicht zu sehen, 1 bis 3 % kommen höchstens 6 % der Zeit vor; deshalb „über 0“.
  Zwölf Antriebe stehen dort bei „Ventil offen“ (Sonder-Sollwert 100 bzw. 30,5) ganzjährig auf 97 bis 98 %; sie zählen
  nie als heizend (Entscheidung Burkhard), das setzte build 246 voraus (fester Text am Rand einer Darstellung). Erkennen
  lässt sich ein Ventil nicht: `~Valve` und `~Valve.F` hängen am nuc an CPU-Last und Wirkungsgrad, an keinem Ventil. Falle
  bei Homematic IP: `VALVE_STATE` (Profil `HM.ValveState`) ist der Adaptionsstatus, die Stellung steht in `LEVEL` (0 bis 1);
  der Selbsttest nennt Ventilvariablen, deren Einträge nur Namen tragen. HmIP-`LEVEL` ist am nuc nicht archiviert, der
  Verlauf ist deshalb zurückgestellt.

- **Kamera** (B102, Anlass Claude-App 10.11.2026: „Gibt es eine Kamera?“, Antwort „kennt keinen Gerätetyp für Kameras“).
  Eine Kamera ist ein Gerät mit einem Standbild, einem Medienobjekt vom Typ Bild (`MEDIATYPE_IMAGE`); den Inhalt liefert
  `IPS_GetMediaContent`, das Alter `MediaUpdated` aus `IPS_GetMedia`. Für Streams (`MEDIATYPE_STREAM`) nennt die Doku keine
  Standbildfunktion, und ihre Adresse trägt die Zugangsdaten der Kamera, deshalb zählt ein Stream als Fehler der Zeile.
  Entscheidungen Burkhard 10.11.2026: (1) Das Modul frischt nichts auf („es könnte ja zum beispiel das letzte erfasste
  bewegungsbild der kamera gewünscht sein“); wie aktuell das Bild ist, bestimmt die Quelle, die Zeile nennt die
  Aufnahmezeit. Ein Auffrischen wäre zudem ein Aufruf an einer fremden Instanz je Grabber-Modul (`IG_UpdateImage`,
  `ONVIF_UpdateImage`). (2) Das Bild kommt über ein eigenes Werkzeug `show_camera`, nicht in `get_state`: Die Frage „Gibt
  es eine Kamera?“ soll kein Bild mit einigen hundert KB auslösen. (3) Bilder nur für Zugänge mit dem Haken
  „Kamerabilder“, Standard aus; `get_state` nennt die Kamera trotzdem. Der erste Build bringt nur Typ, Dialogfeld,
  Selbsttest und die Textzeile.
  Home Assistant zum Vergleich (core `dev`, 10.11.2026): Im Gespräch sieht dort kein Modell ein Kamerabild, es gibt weder
  Intent noch Werkzeug, eine freigegebene Kamera steht nur mit dem Zustand `idle` im Prompt; ein Bild bekommt ein Modell
  nur über `ai_task.generate_data` aus einer Automation, in voller Größe. Die Entität `image` trägt als Zustand den
  Zeitstempel der letzten Änderung, daher hier die Aufnahmezeit als Zustand. Der MCP-Client von HA reicht einen Bildblock
  als JSON-Text ans Modell (`mcp/coordinator.py`), ein Kamerabild käme dort als Base64-Text an.
  Gemessen: Das Bild einer 4K-Kamera hat 2 MB und entpackt rund 33 MB, das `memory_limit` der Anlagen liegt zwischen 32
  und 128 MB; GD ist überall da. Die Fähigkeit `image` ist die einzige ohne Variable. Sie steht trotzdem in `ROLES`, damit
  Dialog, Spaltentext, Referenzen und Kartenschlüssel ohne zweiten Weg auskommen; wer Fähigkeiten als Variablen liest
  (`validateLists`, `deviceLabels`, `registerReferences`), unterscheidet sie dort.
  `show_camera` (build 279): Das echte 4K-Bild des nuc (2,0 MB) wird im eingebetteten PHP in 0,65 s zu 1280 x 720 und
  318 KB (424 KB als Base64), Speicherspitze 43,8 MB bei geschätzten 43,2 MB (`memoryNeeded`: vier Byte je Pixel für
  Bild und Ergebnis plus 8 MB Reserve). An einer Anlage mit 32 MB `memory_limit` käme deshalb die Absage. Ein Bild bis
  1280 Pixel und 1 MB geht unverändert durch, BMP und andere Formate werden zu JPEG. Der Haken `Images` am Zugang ist
  bewusst kein Parameter von `HAGT_AddAccess`: Ein Einrichtungsagent soll sich das Recht nicht selbst geben, und die
  Signatur bleibt für vorhandene Skripte gleich. Build 2 und 3 des Plans sind ein Build geworden, weil der Arbeitsbaum
  des Entwicklers live läuft und es `show_camera` nie ohne das Recht geben sollte. Der Test lädt GD selbst nach
  (`-d extension=gd`), die CI lädt es über `extensions: gd`. An Home Assistant belegt (2026.9.4, Assist-Pipeline mit
  Claude Haiku, 10.11.2026, Haken nur für den Versuch gesetzt): HA ruft `show_camera` auf und legt das Ergebnis samt
  Bildblock als Daten ins Gespräch, 424.574 Zeichen; das Modell nennt die Aufnahmezeit, kann den Inhalt aber nicht
  beschreiben, und die Antwort braucht 18,5 s statt 4,6 s. Ohne Haken sagt es richtig, dass Bilder für den Zugang nicht
  freigegeben sind. Der Client von HA meldet sich als „mcp 0.1.0“, dem Namen des Python-SDK; am Namen lässt er sich
  deshalb nicht erkennen, und ein Ausblenden von `show_camera` je Client wurde verworfen. Es bleibt beim Hinweis am Haken.
  Satz in der Antwort (build 282): Ein Tester legte am 10.11.2026 acht Kameras an, sein Zugang hatte den Haken nicht.
  Sein Assistent rief `show_devices` auf, bekam die Karte mit der Aufnahmezeit und meldete, die Schnittstelle schicke
  nur die Zeitangabe; den Grund kannte er nicht, denn er stand nur in der Beschreibung von `get_state`. Seitdem hängt
  das Modul den Satz mit dem Namen des Hakens an jede Antwort von `get_state` und `show_devices`, die eine Kamera nennt.
  Ansicht in der App (build 280): In der Claude-App rief das Modell am 10.11.2026 `show_camera` auf und beschrieb das
  Bild richtig, der Anwender sah davon nur eine winzige Vorschau neben der Werkzeugzeile („Ich sehe das Bild nicht“);
  erst danach teilte Claude es als Datei. Das Bild in der Gerätekarte wurde verworfen: Das Modell sähe es dort nicht,
  jede Raumübersicht würde groß, und eine Kamera braucht später mehr als eine Karte (neu laden, mehrere Bilder,
  Ereignisse). Stattdessen trägt `show_camera` mit Apps eine eigene Seite. Aus der Spezifikation der MCP Apps (Entwurf
  und 2026-01-26) und der Doku der Connectors von Claude, gelesen 10.11.2026: Die Seite bekommt das ganze
  Werkzeugergebnis samt `content`; die Standard-CSP erlaubt `img-src 'self' data:`, eine Deklaration braucht ein
  eingebettetes Bild nicht; claude.ai schreibt ein Ergebnis über rund 150.000 Zeichen in die Sandbox, die Seite bekommt
  dann nur einen Verweis und füllt sich nie. Das Bild für das Modell hat als Base64 über 400.000 Zeichen. Die Seite holt
  ihr Bild deshalb selbst über ein Werkzeug, das nur sie sieht, in Stücken von 100.000 Zeichen und 960 Pixel breit (am
  nuc drei Stücke, zusammen 1,4 bis 2,5 s, weil jedes Stück neu verkleinert; ein Zwischenspeicher im Buffer wurde wegen
  der Grenze von 512 KB zurückgestellt). Drei Wege, alle mit dem echten Bild gerendert (`dev/camera_render.php`): das
  Ergebnis kommt mit Bildblock an (die Seite nimmt ihn), es kommt nur `structuredContent` an (sie lädt über den
  Schlüssel), es kommen nur die Argumente an (sie lädt nach vier Sekunden mit Name und Raum, `camera_image` sucht dann
  wie `show_camera`). Ändert sich das Bild zwischen zwei Stücken, beginnt die Seite neu. Die Seite zeichnet eine Liste
  von Bildern, auch wenn es heute genau eines ist. Ein Verweis auf eine MCP-Resource statt des Bildblocks wäre der
  sauberere Weg, die Clients unterstützen ihn aber noch uneinheitlich. Ob claude.ai die Seite bei einem Ergebnis mit
  Bildblock überhaupt füllt, zeigte erst der Versuch in der App (10.11.2026): Die Seite erscheint mit Bild. Laut Protokoll
  kam das Ergebnis über vier Sekunden nach dem Aufruf bei ihr an, ohne Bildblock, und löste ein zweites Laden neben dem
  aus den Argumenten aus (sechs Aufrufe statt drei). Seitdem beginnt die Seite gleich mit den Argumenten, ein laufendes
  Laden wird nicht wiederholt, und die Stücke nach dem ersten kommen gleichzeitig. Scheitert das Laden aus den
  Argumenten (keine oder mehrere Kameras), bleibt die Ansicht leer, die Absage steht im Text der Antwort.
- **Raumklima** (13.11.2026, erste von drei Stufen): Anlass war der Lauf des Einrichtungsauftrags an einer Anlage mit
  225 Geräten am 12.11.2026. Der Auftrag aus den Builds 283 bis 285 legte elf Messwerte der Heizung, acht Fühler an den
  Heizsträngen und die Innentemperaturen von drei Kühlgeräten als `temperature` in den Raum des Wärmeerzeugers. Die
  Frage nach der Temperatur im Keller (`room=Keller, type=temperature`) lieferte danach 17 Zeilen statt 3, darunter
  33 °C am Vorlauf und −21 °C in der Kühltruhe. Im Code meinte `temperature` schon vorher das Raumklima: `find()` nimmt
  bei `type=temperature` die Ist-Temperatur der Thermostate mit, und die Karten ordnen den Typ unter „climate“ ein,
  `measurement` unter „measure“. Die Regel stand nur nirgends. Verworfen wurde ein Haken „technischer Messwert“ am
  Gerät: Er wäre eine Ausnahme an einem Filter für zwei Typen gewesen, und dasselbe hätte sich auf zwei Arten eintragen
  lassen (`temperature` mit Haken oder `measurement`). Home Assistant benennt am Bereich je einen Temperatur- und
  Feuchtesensor, der für ihn steht; das ist als zweite Stufe vorgesehen (Variablen an der Raumliste, ein Raum ohne
  Angabe antwortet wie bisher), als dritte die Innentemperatur als Fähigkeit eines Geräts. Diese Stufe ändert keine
  Antwort: Hinweistext, Typauswahl („Raumtemperatur“, „Raumluftfeuchte“), README und Auftrag sagen die Bedeutung, und
  der Selbsttest nennt einen Raum mit mehr als drei verschiedenen Temperaturen oder Feuchten. Die Grenze drei kommt aus
  der Anlage: Ein Raum mit Raumfühler, Fühler am Heizkörper und Thermostat hat zwei verschiedene Variablen, ein Raum
  mit zwei Thermostaten und einem Fühler drei. Auf eine Prüfung des Werts (etwa unter −10 °C) wurde verzichtet, ein
  Außenfühler im Winter hätte sie ausgelöst. Offen bis zur zweiten Stufe: Ein Warmwasserspeicher als `thermostat`
  erscheint weiter unter `type=temperature` seines Raums.
- **Klima am Raum** (13.11.2026, zweite Stufe): Die Raumliste nennt je Raum die Variable für Temperatur und
  Luftfeuchte. Der Verweis geht über die Variable wie bei `MeteredBy`, nicht über den Namen einer Gerätezeile, der
  beim Umbenennen bräche. Gewählt wurde die Angabe am Raum und nicht am Gerät, weil die Frage „wie warm ist es dort“
  dem Raum gilt und ein Raum dann genau eine Antwort hat, auch mit zwei echten Raumfühlern. Am Mitschnitt des Kellers
  (17 Zeilen unter `type=temperature`) bleiben mit der Angabe zwei: Raumfühler und Raumthermostat tragen dieselbe
  Variable, die Schlusszeile zählt die übrigen 15, darunter den Warmwasserspeicher. Der Filter greift nur beim Lesen
  (`get_state`, Verlauf, Diagramme, Karten) und nie mit Namen; `set_state` weist `type=temperature` ohnehin ab. Ein
  Thermostat, dessen Ist-Temperatur eine andere Variable ist als der Fühler des Raums, fällt unter `type=temperature`
  damit ebenfalls weg und bleibt über `type=thermostat` oder seinen Namen erreichbar. Steht die Variable in keiner
  Gerätezeile des Raums, hängt der Konstruktor eine gedachte Zeile an (Name „Temperatur“ bzw. „Luftfeuchte“ in der
  Sprache der Anlage, nur abfragen); so arbeiten Verlauf, Diagramm und Karte ohne eigenen Zweig. Eine Migration gibt
  es nicht: Ein Raum ohne Angabe antwortet wie vorher, und ein Raum mit einem Fühler hat ohnehin eine Antwort. Eine
  Variable, die es nicht mehr gibt, sperrt die Raumliste nicht, sie wirkt nur nicht, wie ein unbekannter Standardraum.
  Der Selbsttest lässt Räume mit Angabe beim Hinweis auf viele Temperaturen aus.
  Seit build 293 nennt die Schlusszeile die übrigen Werte beim Namen (Code-Review vom 13.11.2026). Vorher hieß es nur
  „mit name abfragen“; ein Modell, das daraufhin `name=Temperatur` riet, bekam wieder nur den Raumwert, weil der genaue
  Treffer die Teiltreffer verdeckt (Regel vom 08.10.). Die gedachte Zeile war daran unschuldig, am nuc heißt die
  eingetragene Zeile genauso. Alle Namen statt der ersten fünf, weil eine Kürzung gerade den gesuchten Strang abschneiden
  kann und eine zweite Runde mehr kostet als rund 60 Tokens für 15 Namen; ab 20 Namen folgt nur die Anzahl. Aus mehreren
  Räumen trägt jeder Name seinen Raum.
- **Hausgerät mit Betriebsstatus** (B117 Stufe 0, build 318, 25.11.2026): Anlass „starte die waschmaschine im programm
  baumwolle“ (Burkhard); am nuc hingen Waschmaschine, Trockner und Spülmaschine nur als Homematic-Steckdosen mit Leistung
  in der Liste, der Betriebsstatus von Home Connect stand daneben als Messwert. Stufe 0 bringt die wahlweisen Rollen
  `operation` und `remaining` am `appliance`, Programmwahl und Start folgen in Stufe 1 (Material, Gerätevergleich und
  Entscheidungen beim Entwickler). Entscheidungen:
  - Der Status steht nur bei eingeschalteter Steckdose; ausgeschaltet ist er alt. Die Restlaufzeit nur, solange ein
    Programm läuft: Die Spülmaschine meldete im Mitschnitt auf „Bereit“ noch 2:30:00.
  - Laufend sind Run, Pause, DelayedStart, ActionRequired und Aborting (letztes Glied des Werts, `OPERATION_RUNNING`),
    nicht laufend Ready, Finished, Inactive, Error. Ein Wahrheitswert gilt direkt. Ein unbekannter Wert ergibt null:
    kein Schutz, „aktiv“ wie bisher nach der Steckdose.
  - Aktiv heißt „ein Programm läuft“; die Steckdosen sind fast immer an, „Was läuft noch?“ zählte sonst alle drei.
  - `off` ohne Namen oder Karte lässt ein Gerät mit laufendem Programm aus, wie `on` beim Klimagerät (B116): „Keller
    aus“ meint das Licht, die Steckdose aus wäre ein Stromausfall mitten im Programm.
  - Die Zeitleiste kommt aus dem archivierten Status, sonst wie bisher aus der Steckdose (am nuc ist die Steckdose der
    Waschmaschine nicht archiviert, der Status schon).
  - Nachtrag (Code-Review 05.12.2026, Befund 1, build 321): Auf der Karte gilt „aktiv“ weiter als Stellung des Schalters,
    also die Steckdose. Mit „Programm läuft“ stand der Schalter von Trockner, Waschmaschine und Spülmaschine am nuc ohne
    Programm auf „aus“, ein Antippen sendete `on` und bekam „already on“; ausschalten ging von der Karte nicht.
    `cardOf` liest dafür die Steckdose selbst, `get_state` und `active_only` (auch in `show_devices`) zählen weiter das
    laufende Programm.
  - Nachtrag (Befund 4, build 321): Ein Hausgerät ohne Steckdose, nur mit Leistung und Betriebsstatus, lief in den Zweig
    für Geräte mit Schaltzustand und meldete „not available (variable 0 is missing)“. Jetzt ist der Status sein Zustand
    („Läuft, 2:50:00 left (4.7 W)“, `operationText`), aktiv nach `programRunning`, die Zeitleiste kommt aus dem
    archivierten Status (`hasTimeline`), ohne Archiv nennt die Antwort dessen Variable. Die Zeilen ohne Steckdose sind im
    Test angenommen, an keiner Anlage gab es sie.
  Fixture `nuc_2026-11-25_hausgeraete.json` aus einem lesenden Mitschnitt über das echte Backend (Waschmaschine lief).
  Angenommen und im Test so markiert: die Zeilen der Freigabeliste und die ausgeschaltete Steckdose des Trockners.
  Noch nicht: Programm wählen, Start/Pause/Stop, Optionen, Startzeit, Karte mit Programmauswahl, Hinweis im Selbsttest
  bei unbekannten Statuswerten.
- **Betriebsstatus als Schaltzustand** (B121, build 325, 12.12.2026): Kochfeld und Backofen am nuc haben keine Steckdose
  und keine Leistung, ihr Betriebsstatus (Text, Home Connect) steht in `StateVariableID`. Die Zeitleiste nannte
  „BSH.Common.EnumType.OperationState.Run 1 h 35 min“, weil ohne `operation` die Wörter an/aus galten, und `active_only`
  zählte beide nie, auch das laufende Kochfeld nicht. Jetzt gilt ein Text als Zustand eines `appliance` wie der
  Betriebsstatus. Verworfen: `operation` allein als Pflichtfähigkeit. Das hätte jede Anlage zum Umtragen gezwungen.
  - Entscheidend ist der Wert (ein Text), nicht, ob die Variable Einträge hat. Ein unbekannter Text zählt weiter nicht
    als an oder aus.
  - Steht der Status in beiden Feldern, zählt er einmal. Kommt der Betriebsstatus aus einer anderen Variable, bleibt der
    Text der Zustand: Bis build 327 verdrängte ihn der Betriebsstatus, und „Off“ mit einem alten „Run“ daneben hieß „Läuft“
    und zählte als aktiv (Code-Review 21.12.2026, angenommene Konfiguration, in der Beta davor richtig).
  - Das Gerät lässt sich nur abfragen, auch ohne den Haken (build 328): Bis dahin zeigte die Karte einen Schalter, der nie
    wirkte, und „Küche aus“ meldete das Kochfeld als gescheitert („cannot be switched“). Jetzt lässt `isControllable` es
    aus wie jedes Gerät mit „Nur abfragen“. Verworfen: nur den Haken in der README zu verlangen, den übersieht man.
  - Fixture `nuc_2026-12-12_betriebsstatus.json`. Beim Mitschnitt war das Kochfeld inaktiv; für „Läuft“ steht die Uhr des
    Tests auf einem Zeitpunkt, zu dem das Archiv „Run“ zeigt.
- **Innentemperatur am Gerät** (13.11.2026, dritte Stufe): Der Fühler in Kühlschrank oder Kühltruhe gehört zum Gerät,
  so wie Leistung und Zähler. An der Anlage des Anlasses stehen drei Kühlgeräte als Messsteckdosen im Keller, ihre
  1-Wire-Fühler standen daneben als eigene Zeilen. Mit `InsideVariableID` lautet die Zeile „off (0.0 W, inside
  -19.0 °C)“. Die Fähigkeit gibt es nur an `switch`, `socket` und `appliance`; ein Gerät nur mit Leistung und Fühler
  behält die Leistung als Zustand. Eine fehlende Variable sperrt die Zeile wie jede andere Fähigkeit. Bewusst klein
  gehalten: kein Verlauf, kein Diagramm und keine zweite Zahl auf der Karte (`devices.html` bleibt unverändert, der
  Text der Karte trägt den Wert). Wer den Verlauf braucht, lässt den Fühler als `measurement` eingetragen.
  Seit build 301 gibt es den Verlauf doch (Burkhard 13.11.2026): Gerade bei Kühlgeräten liegt die Frage nahe, ob die
  Truhe über Nacht zu warm war, und ohne Verlauf hätte der Fühler an der Anlage des Anlasses eine eigene Zeile behalten
  müssen. Verworfen: die Innentemperatur in die Verbrauchszeile hängen (kein Diagramm, keine Heatmap) und ein eigener
  Parameter. Gebaut: Wird ein Gerät mit Fühler beim Namen und mit `type=temperature` oder `type=measurement` gefragt und
  passt keine eingetragene Zeile, antwortet es mit einer gedachten Messwertzeile („Keller | Kühltruhe | measurement |
  -19.0 °C“), nur beim Lesen. Zustand, Verlauf, Diagramm, Heatmap und Punktwolke laufen damit über die Wege der
  Messwerte, ohne eigenen Code je Weg. Ohne Namen nie, sonst stünde der Fühler wieder unter den Temperaturen des Raums.
  Ein Zeitraum ohne Typ liefert weiter Verbrauch und Zeitleiste des Geräts und nennt den Weg in einer Schlusszeile, weil
  Home Assistant die Anleitung des Servers nicht ans Modell gibt.

## Energie

- **Dieselbe Leistung oder derselbe Zähler an zwei Geräten** (Messsteckdose und Gerät dahinter) zählt in
  `consumption()` und `power()` nur einmal, unter dem ersten Gerät der Liste (`firstPerVariable`, wie der Verlauf);
  der Selbsttest nennt solche Variablen. Anlass: Luftentfeuchter im Keller und Steckdose „Entfeuchter“ (build 69).
- **Zähler mit „gemessen von“** (Typ `meter`, B82, Wunsch Micha87 im Forum 16./17.10.2026: Unterverteilungen, Kinderzimmer
  mit Terrarium dahinter): Rollen `energy` (Pflicht) und `power`, Raum wahlweise. Ein Zähler zählt nie in einer
  Gerätesumme; `consumption()` und `power()` nehmen ihn aus den Treffern und geben ihm eine eigene Zeile (`meterLine`).
  Jede Zeile kann über `MeteredBy` (Energievariable des Zählers darüber, 0 = keiner) an einem Zähler hängen, beliebig tief.
  `meterTree` baut je Rolle den Baum über alle Einträge (jede Variable einmal wie `firstPerVariable`; die Variable eines Zählers zählt bei ihm, nie zusätzlich an einem Gerät, in jeder Reihenfolge, Review 18.10.2026, M3): je Knoten eigener
  Wert, Summe der direkten Kinder und der Wert, mit dem er oben zählt (ohne eigenen Wert die Summe darunter, etwa ein
  Haushaltszähler ohne Leistung bei `period=now`). Die Zeile nennt den Rest „nicht erfasst“ nur, wenn er positiv ist.
  Fürs Haus zählt mit Zählern die oberste Ebene (`topLevelLine`), ohne Zähler bleibt der alte Satz mit der Gerätesumme.
  Nur Zähler unter den Treffern: keine Summe, einer kann den anderen enthalten. Vorbild ist `included_in_stat` von Home
  Assistant (core `energy/data.py`, frontend `common/sankey.ts`, 17.10.2026); anders als dort sperren ein Verweis ins Leere
  und ein Kreis die Zeile (`DeviceIndex::meterProblems`, geprüft in `findProblems`), und der Selbsttest meldet Zähler, unter
  denen in den letzten 30 Tagen mehr als 105 % gemessen ist (`meterOverruns`). Der Dialog hat die Auswahl `MeteredBy` mit
  „-“ und den Zählern der gespeicherten Liste (wie der Raum: ein unbekannter Wert bekommt einen eigenen Eintrag). Nur Typen mit Energie oder Leistung haben
  „gemessen von“ (`meteredByOf`); `UIDeviceChanged` leert das Feld beim Ausblenden (Review 18.10.2026, M5: ein alter Wert
  aus der Zeit als Steckdose sperrte eine Tür, das Feld war unsichtbar). Diagramme
  (Stufe c): Ein einzelner Zähler unter den Treffern zeigt in `deviceChart` seine direkten Kinder (`meterTree` liefert
  `children`) und als `unmetered` sich selbst minus die Kinder (Parameter `$total`), das Haus je Gerät mit Zählern die
  oberste Ebene gegen die Bilanz; vorher stand der Rest gegen alle Geräte, Geräte unter einem Zähler zählten doppelt. Das Verworfene unter „Teil der Bilanz“ (Zähler der
  Bilanz als Geräte) bleibt verworfen: Erzeugung gehört in die Bilanz, ein `meter` misst nur Verbrauch. Test
  `check-zaehler.php` mit `nuc_2026-10-17_zaehler.json` (Werte echt, Verschachtelung angenommen, rechnerisch belegt).
- **Quellen der Bilanz** (B82 Stufe b, Micha87 17.10.2026: drei PV-Anlagen mit je einem Zähler): Property
  `Sources` (Liste mit Type grid/solar/battery, Name, EnergyIn, EnergyOut, PowerIn, PowerOut, Invert), an den Index über
  `DeviceIndex::addSources`, Zuordnung zu den Schlüsseln in `SOURCE_KEYS`. Seit build 192 ist sie der einzige Ort der
  Bilanz (Burkhard 17.10.2026 zu build 191 mit Liste neben den Feldern: „Ist das nicht verwirrend“). Die alten Properties
  (`DeviceIndex::BALANCE`, `BALANCE_POWER`, `InvertGridPower`, `InvertBatteryPower`) bleiben registriert:
  `legacySources()` macht daraus je Art eine Zeile mit dem Namen der Art (ein einzelnes Leistungsfeld ohne Gegenfeld
  ist wie eine Zeile mit PowerIn ohne PowerOut ein Sensor mit Vorzeichen, also dieselbe Rechnung), `sources()` rechnet
  sie mit, und `ApplyChanges` schreibt sie vor die Liste, leert die Felder und übernimmt über den einmaligen Timer
  erneut (auch ein Skript, das noch die alten Properties setzt, landet so in der Liste). Test in `check-module.php`:
  Orakel ist die Rechnung der Bibliothek mit den Feldern im Konstruktor. **Seit build 268** übernimmt `Migrate()` die
  Felder: Symcon ruft es beim Start und nach einem Modul-Update mit der gespeicherten Konfiguration auf, auch mit nicht
  mehr registrierten Properties. Die alten Felder sind nicht mehr registriert, `legacySources()` und der Timer sind weg.
  Anlass Store-Richtlinie 13 (kein `IPS_SetProperty`), Prüfung der Beta 19641 am 28.10.2026. Abgewogen gegen das
  ersatzlose Streichen (Burkhard 28.10.2026): Tester aus dem Testing-Kanal ab build 183 könnten noch unter build 192
  stehen, `Migrate` kostet kaum Code. Der Kernel-Stub bildet den Aufruf mit `IPS\InstanceManager::migrateInstance` nach. Der Dialog entsteht je Art über
  `UISourceForm`/`UISourceChanged` wie der Gerätedialog (bei PV werden zweiter Zähler, zweite Leistung und Umkehr
  geleert, mit zweiter Leistung auch die Umkehr, die dann nichts dreht; ein unbekannter Typ bekommt in der Auswahl einen
  eigenen Eintrag, sonst verweigert die Konsole das Übernehmen; Review 18.10.2026, N9 und N10), sichtbar sind die Textspalten `EnergyLabel` und `PowerLabel` (`sourceLabels`; eine Leistung allein im ersten Feld steht dort als „… (mit Vorzeichen)“
  statt „… / -“, das nach einem fehlenden Feld aussah, Burkhard 17.10.2026). Das Modul übergibt dem
  Index keine Felder mehr. Intern zählen `balanceVars`/`powerVars` je Schlüssel alle Variablen,
  `$this->balance` bleibt die Anwesenheit (das Feld oder die erste Zeile), damit Diagramme, Kosten, Teile und Ringe
  unverändert über `balanceParts`/`houseConsumption`/`housePower` laufen. `partText` nennt bei mehreren Variablen die
  benannten („Netzbezug 0.2 (davon Tibber 0.1)“). Vorzeichen: Eine Zeile mit PowerIn ohne PowerOut ist ein Sensor mit
  Vorzeichen, Invert je Zeile (`signedOf`; Felder im Konstruktor der Bibliothek wie bis build 191 über `powerFields`);
  `signedPowers` nennt `source`. Fehler (`sourceProblems`: unknown_type, empty, solar_out, duplicate für eine Variable, die schon in einer früheren Zeile oder einem anderen Feld steht (Review 18.10.2026, M4), dazu fehlende Variablen mit
  dem Teil der Bilanz) sperren die ganze Bilanz (`sourcesUsable`), Anwesenheit im Modul über `balanceKeys`. Test
  `check-quellen.php`: Orakel „ein Eintrag in der Liste statt im Feld ändert nichts“ (nuc, betreute Anlage), zwei
  Netzanschlüsse mit dem Tibber Pulse (Werte echt, Anordnung angenommen), dazu `betreut_2026-10-17_quellen.json` mit
  echter Anordnung: zwei Wechselrichter, ein ausgebauter und ein neuer Netzzähler nacheinander, eine Batterie (die
  Archive waren vorher repariert, siehe `_quelle`). **Diagramme (Stufe c):** `sourceSeries` liefert je Quelle eines
  Teils die Abschnitte. Im Stapel des Hauses teilt `houseChart` PV direkt auf die Anlagen im Verhältnis ihres Ertrags je
  Abschnitt (wer einspeist oder lädt, misst niemand), mit `part` bekommt jede Quelle eine Reihe; Reihen tragen `source`
  und `shade`, die Seite färbt nach `SOURCE_SHADES` (`DESIGN.md`). Die Ringe bleiben je Art.
  **Das erste Aggregat eines Zählers trägt den Zeitpunkt seines ersten Satzes** (`AC_GetAggregatedValues`, auf jeder
  Stufe: Hoymiles Monat ab 14.09.2025 11:00, Batterie Tag ab 20.05.2026 15:45). Mehrere Zähler übereinander bekamen
  dadurch eine eigene Säule (Hardcopy Burkhard 17.10.2026: 13 Monate, „Warum fehlt hier der Septemberwert für
  Huawei?“). Deshalb liest `DeviceIndex` Reihen nur über `counterRows` und `historyRows`, die jeden Zeitpunkt auf den
  Beginn seines Abschnitts setzen (`sectionStart`), nie direkt über `counterSeries`/`history` des Backends. Die Stunde
  rechnet `sectionStart` mit dem Versatz zu UTC (`date('Z')`), nicht mit `mktime()`: Am Tag der Umstellung auf Winterzeit
  liefert das Archiv 02:00 zweimal, und `mktime()` legte die zweite auf die erste (Review 18.10.2026, Mitschnitt vom
  26.10.2025, Test `check-zeitumstellung.php`).
- **Wärmepumpe** (B83, Nachfrage aus einer betreuten Anlage 21.10.2026: „mein Claude hat keinen Zugriff auf den
  Wärmemengenzähler“): Rollen `heat` (Wärmezähler, als Zähler archiviert) und `heatpower` (Wärmeleistung), nur beim Typ
  `appliance`. Beide zählen nie in einer Stromsumme. `consumption()` hängt an die Zeile „heat … kWh, performance factor …“
  (Wärme ÷ Strom des Zeitraums, `heatText`; ohne Strom keine Arbeitszahl, nie als Mittel der Leistungszahl), bei mehr als
  einem Wärmezähler steht die Arbeitszahl aller unter der Kopfzeile; ein Wärmezähler ohne Stromzähler hat nur seine Wärme.
  `power()` hängt „heat … W, COP …“ an (`heatPowerText`). Die Beschreibung von `get_state` nennt ein Beispiel nur, wenn ein
  Gerät einen Wärmezähler hat; der Selbsttest meldet einen, der nicht als Zähler archiviert ist. Noch nicht: Diagramme,
  `type=power`, die Zählerprüfung aus B78. Gemessen an einer Stiebel Eltron über ModBus (Fixture
  `betreut_2026-10-21_waermepumpe.json`): Wärme- und Stromzähler des Reglers springen nur um 0 Uhr und zählen dann den
  Vortag, der Strom ist der des Verdichters, und seit Juni 2026 liegt der Wärmezähler beim 2- bis 2,4-Fachen der aus dem
  Volumenstrom gerechneten Wärmeleistung (im Winter 1 bis 4 %). Im Oktober ergaben die Zähler eine Arbeitszahl von 14,8,
  am 21.10. bis 19 Uhr der Regler 25,7 (über der Carnot-Grenze von rund 10 bis 12), Wärmeleistung und Inverter 7,3. Der
  „Wärmezähler“ dort ist eine virtuelle Variable des ModBus-Geräts aus den Registern des Reglers, also eine Schätzung.
  Deshalb **ohne Wärmezähler die Wärme aus der Wärmeleistung** (`heatOf`, `powerKilowattHours`): Stundenmittel × Dauer, die
  laufende Stunde bis jetzt. Das Archiv mittelt zeitgewichtet und schreibt jede Stunde, auch ohne neuen Satz (21.10.2026 an
  drei Stunden gegen die Rohwerte nachgerechnet, auf vier Stellen gleich; drei Tage im Juni: 72 Stundenaggregate ohne einen
  Rohsatz). Mit Leistung am Gerät kommt dann auch der Strom der Arbeitszahl aus der Leistung: Gegen den Stromzähler des
  Reglers, der erst um Mitternacht für den Vortag bucht, ergab „gestern“ 15,6 statt 6,9. Dieser Strom steht als eigener
  Block in der Zeile, im Muster der Kopfzeile („6 kWh (meter); from power values: heat 93.7 kWh from 13.6 kWh electricity,
  performance factor 6.9“, `heatOf` mit `block`): Mit nur der Arbeitszahl neben den 6 kWh des Zählers rechnete die
  Claude-App 89 ÷ 6 = 14,8 und hielt den Zähler für gerundet (Hardcopy 21.10.2026). Der Verbrauch bleibt der Zähler. Ein
  Wärmezähler geht vor; der Selbsttest meldet eine nicht archivierte Wärmeleistung nur ohne Wärmezähler.
  Test `check-waermepumpe.php`.
- **Umweltertrag** (Burkhard 26.10.2026: „die Arbeitszahl kommt mir zu niedrig vor“): Am nuc (Vaillant aroTHERM über
  ebusd) meldete Home Agent für September 173 kWh Wärme aus 50 kWh Strom, also 3,5. „Energieertrag gesamt Heizen“ und
  „Ertragsleistung“ der HMU sind aber der Umweltertrag ohne den Strom: Heizen + Warmwasser + Kühlen der HMU ergaben
  94452 kWh gegen 94417 kWh „Umweltertrag gesamt“ des Reglers 700; die Arbeitszahl Warmwasser der HMU (2,8) kommt nur mit
  dem Strom heraus ((4782 + 2602) ÷ 2602); um 13:55 lieferte der Heizkreis 1205 l/h × 3,5 K = 4,9 kW bei 3,9 kW
  Ertragsleistung und 1,0 kW Strom. Seitdem der Haken `HeatIsYield` an der Zeile (Weg 1, Burkhard): Wärme = Ertrag + Strom
  des Zeitraums (Zähler oder Leistung, wie die Arbeitszahl), jetzt Ertragsleistung + Leistung; der Ertrag steht in
  Klammern dahinter, damit der Wert an der Anlage wiederzufinden ist. Ohne Strom keine Wärme, nur der Ertrag. Verworfen:
  eine berechnete Wärmevariable auf der Anlage (Archiv per `AC_AddLoggedValues` nachbauen, hilft nur einer Anlage).
  Mitschnitt `nuc_2026-10-26_umweltertrag.json`; darin auch ein Sprung von #56021 im Oktober (Monatssumme 5,3 Mio. kWh,
  ein Satz am 17.10. um 12:34:52, mit OK von Burkhard gelöscht). Der Selbsttest sagte nichts, weil `counterJumps` nur
  Energiezähler prüfte; seitdem auch Wärmezähler, mit eigenem Text („zählt als Wärme“). Eine Variable, die Energie- und
  Wärmezähler zugleich ist, zählt einmal als Energiezähler.
- **Kosten in Euro** (B72, Burkhard 13.10.2026): Properties `PriceVariableID` (archivierte Variable in ct/kWh oder €/kWh,
  Einheit aus dem Suffix; ohne ct, Cent, € oder EUR darin gibt es seit build 308 keine Kosten, bis dahin galten ohne
  Suffix Werte über 2 als Cent) und `FeedInTariff` (ct/kWh), an den Index über
  `setTariff`; nur mit Bilanz. `hourlyCosts` rechnet je Stunde Netzbezug × Stundenmittel, Einspeisung × Vergütung und
  Hausverbrauch × Preis (ohne PV und Batterie), `costLine` hängt die Zeile an den Hausverbrauch von get_state, show_chart
  mit `costs=true` zeichnet den Stapel in Euro (`costChart`, auch mit Vergleich) bzw. die Heatmap der Kosten; nur fürs
  ganze Haus, ohne Grundgebühr. Am Tibber-Preis (`act_price` = API `total`, brutto) gegen eine Monatsrechnung
  geprüft: Archiv 2,6 % über der Rechnung (1,4 % Menge vom eigenen Zähler, 1,2 % Preis aus Stundenmitteln).
  Test `check-kosten.php`.
- **Wettervorhersage** (B21, 28.12.2026, Leser und Feld in build 332, Antwort in build 333): Anlass war
  die Frage eines Anwenders im Vorstellungsthema. Ausgewählt wird die ganze Instanz, denn OpenWeatherData verteilt die
  Vorhersage auf bis zu 40 Abschnitte mit je rund zehn Variablen; die HTML-Zusammenfassung taugt nicht als Messwert.
  - Gelesen wird über die Idents statt über `OpenWeatherData_GetRawData`: Die Rohdaten tragen andere Einheiten (Wind in m/s)
    und hängen am Präfix des Moduls. OpenWeatherOneCall hat andere Felder (`Rain_1h`, `Temperature`, dazu Tage) und braucht
    einen eigenen Leser und einen Mitschnitt.
  - Zeitraum: Das Wettermodul nennt den Zeitpunkt „Beginn des Vorhersage-Zeitraumes“. OpenWeatherMap gibt den Regen „for last
    3 hours“ an, und die Liste enthält nur kommende Zeitpunkte (28.12.2026: um 19:08 stand 19:00 vorn, um 19:13 war es
    22:00). Wäre der Zeitpunkt der Beginn, fehlte der laufende Abschnitt fast immer. Also ist er das Ende; ausdrücklich
    sagt die Doku es nicht.
  - Einen Abschnitt ohne Daten schreibt das Wettermodul mit Zeitpunkt 0 und Werten 0, er fällt weg.
  - Antwort: Der Anwender fragt meist nach „morgen“ oder „den nächsten drei Tagen“, deshalb je Tag eine Zeile. Die Abschnitte
    dazu nur für 48 Stunden, fünf Tage mit allen Abschnitten wären doppelt so lang. Ein Abschnitt zählt zu dem Tag, in dem
    seine Mitte liegt. Ein nicht ganz bekannter Tag nennt „ab“ oder „bis“, sonst gälte ein halber Tag als trocken.
  - Regen unter 0,05 mm steht als 0,1 mm da, nicht als 0; ohne die Variable fehlt der Regen, statt „kein Regen“ zu heißen.
  - Raum, Name und Zeitraum werden abgewiesen wie bei `type=price`. Vergangenes Wetter liefert die Vorhersage nicht.
  - **Review 28.12.2026** (build 334, Befunde aus builds 332 und 333):
    - Scheitert der Abruf, lässt OpenWeatherData die alten Variablen stehen, die Vorhersage galt dann bis zu fünf Tage als aktuell.
      `outdatedSince` misst am ersten gespeicherten Abschnitt: Ein Abruf liefert nur kommende, ist er mehr als drei Stunden vorbei,
      kam seitdem keiner mehr. Die Vorhersage kommt weiter, mit Hinweis unter der Kopfzeile, weil sie für die späteren Tage noch
      etwas sagt. `VariableUpdated` bräuchte eine weitere Methode am Backend.
    - Regen über 24 Stunden heißt „ganztägig“ statt „01:00-01:00“.
    - Das Wettermodul schreibt die Abschnitte nacheinander; ein beim Weiterrücken doppelter Zeitpunkt zählt einmal, der vordere gilt.
    - Kurz nach Mitternacht heißt der laufende Abschnitt des Vortags „Jetzt bis 01:00“, sein Wochentag klang wie ein kommender.
  - **OpenWeatherOneCall, je Tag** (build 336, 30.12.2026): Mitschnitt eines Anwenders mit sieben Tagen, ohne Stunden. Erkannt wird
    das Wettermodul an den Idents (`DailyForecast…`, `Rain_1h`), nicht an der GUID. Der Zeitpunkt eines Tages ist 12:00
    Ortszeit (Quelltext des Wettermoduls), ein Abschnitt reicht hier von Mitternacht bis Mitternacht.
    - Regen und Schnee sind Tagessummen, die Antwort nennt deshalb keine Zeiten, auch nicht „ganztägig“, und die Kopfzeile sagt es.
    - Die Wahrscheinlichkeit heißt „Niederschlagswahrscheinlichkeit“: Am Schneetag des Mitschnitts stand 0 mm Regen neben 100 %.
    - Veraltet ist die Vorhersage, wenn der erste Tag nicht mehr der heutige ist, mit drei Stunden Spielraum nach Mitternacht.
      `LastMeasurement` taugt nicht: Es gilt dem aktuellen Wetter, und ein gescheiterter Abruf nur der Tage ändert es trotzdem.
    - `DailyForecastWindGust` wird nicht gelesen, sie steht in m/s: Dieselbe Böe war als Tageswert 16,47 und als Stundenwert
      59,29 km/h (Mitschnitt vom 30.12.2026).
  - **OpenWeatherOneCall, je Stunde** (build 337, 30.12.2026): Mitschnitt desselben Anwenders mit sechs Stunden, ohne
    Niederschlag; Regen, Schnee und Wahrscheinlichkeit je Stunde sind im Test angenommen.
    - Der Zeitpunkt ist der Beginn der Stunde: Um 18:54 stand 18:00 vorn, abgerufen um 18:45. Bei OpenWeatherData ist es das Ende.
    - Tage und Stunden zusammen: Die Tageszeile kommt aus der Tagesvorhersage. Sie gilt für den ganzen Tag, auch für den schon
      vergangenen Teil, das sagt die Kopfzeile. Fehlt die Tagesvorhersage für einen Tag, entsteht die Zeile aus den Stunden.
    - 48 einzelne Stunden wären rund dreimal so lang. Zusammengefasst wird zu drei Stunden der Uhr, Regen und Schnee nennen
      darin die genaue Stunde; „0 %“ entfällt im Abschnitt.
    - Unter der API 4.0 ruft das Wettermodul Tage und Stunden getrennt ab, mit eigenen Intervallen. `outdated` nennt deshalb,
      welcher Teil alt ist (`days`, `steps`, `all`).
    - Review 30.12.2026 (build 338): Auch die Kopfzeile nur mit Tagen sagt, dass „heute“ die vergangenen Stunden enthält. Ist kein
      gespeicherter Tag mehr übrig, kommen die Tageszeilen aus frischen Stunden; „veraltet“ meldet dann nur der Selbsttest.
  - Die Beschreibung sagt ausdrücklich, dass das Modell nicht im Web suchen soll: Der Assistent des Anwenders tat das an einem
    anderen MCP-Server immer. Die Verbindung mit Fenstern oder Strompreis stellt das Modell her, das Modul rechnet nichts dazu.
- **Preisvorschau** (B118, 05.12.2026): Anlass war der Wunsch, auch die kommenden Preise eines dynamischen Tarifs
  abzufragen. Das Tibber-Modul (da8ter) hält sie als Textvariable mit einer JSON-Liste, je Eintrag `start`, `end`
  (Unix-Zeit), `price` und `level`, eine Liste je Stunde und eine je Viertelstunde; beide beginnen mit der laufenden
  Stunde (im Mitschnitt zur vollen Stunde geschrieben). Als Messwert freigegeben käme die Liste roh mit Unix-Zeiten an und wäre
  mit den Preisen für morgen länger als `FULL_TEXT_LENGTH`; die Einzelvariablen je Stunde und Viertelstunde (240 Stück)
  taugen nicht für die Geräteliste, die für „morgen“ tragen bis zur Veröffentlichung alte Werte oder 0. Deshalb ein
  eigenes Feld `PriceForecastVariableID` und `type=price` in `get_state` (kein Gerätetyp, wie `type=power`; den Typ gibt
  es im Schema nur mit Vorschau samt Einheit). Entscheidungen:
  - Die Liste trägt keine Einheit. Sie gilt in der des Strompreises (`PriceVariableID`, auch ohne Energiebilanz), am
    Mitschnitt belegt: Der laufende Eintrag der Viertelstundenliste ist der Wert der Preisvariable (48,52). Ohne Einheit
    gibt es keine Preise, wie bei den Kosten. Verworfen: ein eigenes Auswahlfeld für Cent oder Euro (ein Feld mehr, und
    ein falscher Standard ergäbe hundertfache Preise).
  - Ausgabe je Stunde als Mittel der Einträge, gewichtet mit ihrer Dauer. Die Stundenliste des Tibber-Moduls ist das
    auf zwei Stellen gerundete Mittel der Viertelstunden (im Test gegengeprüft); auf eine Stelle kann eine Stunde
    deshalb um 0,1 abweichen, je nachdem, welche Liste eingetragen ist (06.12.2026 04:00: Mittel 43,8475, Stundenliste
    43,85, also 43,9 gegen 43,8). Viertelstunden einzeln wären mit den Preisen für morgen 136 Werte.
    Günstigste und teuerste Zeit, Mittel und Fenster rechnen mit den Einträgen selbst, ab dem laufenden.
  - `hours` sucht je Tag das günstigste zusammenhängende Fenster, das an diesem Tag beginnt (Beginn jetzt oder am
    Anfang eines Eintrags), nur über lückenlos bekannte Preise (`windowAverage`). Je Tag, weil „morgen am günstigsten“
    sonst ein Fenster von heute nennen könnte. Das Fenster darf in den Folgetag reichen, sobald dessen Preise bekannt
    sind (am zweiten Mitschnitt heute „23:45 bis 02:45“); die Zeile nennt dann nur die Uhrzeiten.
  - Nachtrag (Code-Review 05.12.2026, Befunde 2 und 3, build 321): Als Beginn zählt auch die Stelle, mit der das Fenster
    am Ende eines Eintrags endet. Bei einer Länge, die kein Vielfaches der Einträge ist, liegt das günstigste Fenster
    oft dort: An der Stundenliste des ersten Mitschnitts sind 1,5 Stunden ab 22:30 (im Mittel 47,96) günstiger als jedes
    Fenster ab einer vollen Stunde (12:00, 48,5). Der Test prüft das Minute für Minute gegen alle Fenster des Tages.
    Für ein Fenster von heute, das in den Folgetag reicht, taugt diese Gegenprobe nicht (ein Beginn um 23:59 läge fast
    ganz in den günstigen Morgenstunden); gemeint bleiben Fenster an einer Preisgrenze. Die Länge steht mit bis zu zwei
    Stellen in der Antwort, 1,25 Stunden hießen vorher „1.3 hour(s)“.
  - Ein Eintrag mit leerem `level` ist ein Platzhalter: Eine ältere Fassung des Tibber-Moduls füllte den noch nicht
    veröffentlichten Folgetag mit `price` 0 und `level` '' (Liste vom 21.09.2025 im Mitschnitt). Ohne die Regel wäre 0
    der günstigste Preis.
  - Mit Raum, Etage, Name, `active_only` oder Zeitraum wird abgewiesen, die Absage nennt, was wegfallen muss. Vergangene
    Preise liefert die Vorschau nicht.
  - Der Selbsttest nennt eine Vorschau ohne Einheit, ohne Liste oder ohne kommende Preise (`forecastProblem`).
  Mitschnitte `nuc_2026-12-05_preisvorschau.json` (vormittags, nur heute) und `nuc_2026-12-05_preisvorschau-morgen.json`
  (nachmittags mit den Preisen für morgen: zwei Tageszeilen, ein Fenster je Tag, nach Mitternacht wird der zweite Tag
  „heute“; der Code blieb dabei unverändert). Angenommen sind im Test nur eine Liste in Euro und eine abgeschnittene
  Liste. Noch nicht: Diagramm der Preise in `show_chart`, die Stufe (`level`) des Tibber-Moduls, vergangene Preise aus
  dem Archiv des Strompreises über `type=price`. Tests `check-preisvorschau.php`, `check-module.php`.
- **Kosten in Monatsscheiben, Nachtrag** (Code-Review 15.11.2026, Befunde 1 und 4): Mit den Scheiben fielen Monate ganz
  ohne Preis still weg (Preis später archiviert als die Zähler), ihre Stunden fehlten in „No price for %d hour(s)“; und
  die Entscheidung Cent oder Euro bei einer Preisvariable ohne Einheit fiel je Scheibe, ein einzelner Tag mit Preisen
  unter 2 ct am Monatsanfang galt als Euro. Jetzt zählt `hourlyCosts()` die Stunden einer Scheibe ohne Preis als fehlend,
  und `priceInCent()` entscheidet einmal für den ganzen Zeitraum: nach der Einheit, sonst nach dem Mittel aller
  Stundenpreise, je Monat gelesen (`monthSpans`), behalten werden Summe und Anzahl. Das kostet ohne Einheit eine zweite
  Stundenabfrage des Preises je Monat; an einer Anlage nicht gemessen. Test `check-kosten-zeitraum.php`: echt sind Zähler
  und Preise des Septembers, angenommen ein August ohne Preis und ein Tag mit Preisen um 1,4 ct ohne Einheit (37,04 €
  statt 41,85 €).
- **Kosten in Monatsscheiben** (B113, 14.11.2026): An einer betreuten Anlage (Symcon 9.0, `memory_limit` 32M) endete
  `show_chart from=2023-10-01 to=2026-11-14 part=pv` ohne Antwort, über Connect als 502, ohne Zeile im Protokoll;
  einzelne Jahre gingen in 2,5 bis 3,4 s. Mit einem Strompreis hängt jeder Hausverbrauch die Kostenzeile an, und
  `hourlyCosts` las dafür alle Zähler der Bilanz und den Preis je Stunde in einer Abfrage über den ganzen Zeitraum, auch
  wenn das Diagramm je Monat rechnet. Gegenprobe an der Anlage ohne Modul: acht Zähler im Stundenraster über 27 Monate
  enden mit „Allowed memory size of 33554432 bytes exhausted“, im Tagesraster nicht. Jetzt geht `costSlices` Monat für
  Monat durch `hourlyCosts`, `costLine` und `costChart` behalten nur Summen, die Heatmap der Kosten nur einen Wert je
  Stunde (`costValues`). Die Zahl der Archivabfragen wächst mit den Monaten (Zähler + Preis je Monat): am System des Entwicklers über 73 Monate 584 statt 32 Abfragen für dieselben 281.000 Datensätze, 2,2 statt 1,0 s; der ganze Aufruf braucht dort 7,6 s. Nicht gebaut:
  die Kostenzeile bei `part` weglassen (ändert den Text des Werkzeugs) und eine Absage vor dem Lesen nach freiem
  Speicher. Offen bleiben die anderen Stundenwege über mehrere Jahre (Heatmap und Punktwolke des Hausverbrauchs über
  `balanceParts` mit Stufe 0), sie behalten ihre Werte je Stunde. Test `check-kosten-zeitraum.php`: Der Mitschnitt ist
  echt (ein Monat), der lange Zeitraum angenommen; geprüft wird, dass keine Stundenabfrage über einen Monat hinausgeht.
- **Plausibilität der Energiezähler im Selbsttest** (B78, Burkhard 14.10.2026; Anlass ein ModBus-Fehlwert in einer betreuten
  Anlage, der in der Punktwolke 32,8 Mio. kWh ergab): `DeviceIndex::counterJumps` prüft jeden Zähler der Bilanz und der Geräte
  einmal (die der Bilanz zuerst). Das Archiv summiert nur positive Sprünge, ein Fehlwert nach oben und zurück zählt also als
  Verbrauch. Erst die Probe übers ganze Archiv (Summe der Jahre gegen den Zuwachs seit dem ersten Satz), nur bei mehr als
  `JUMP_KWH` Abweichung je Monat Summe gegen Zuwachs des Zählerstands (`DeviceBackend::counterReadings`: letzter Rohwert über
  0 vor jeder Grenze; das erste Aggregat trägt den ersten Satz, deshalb hier die Reihe des Backends ohne `counterRows`).
  Ein Monat fällt auf, wenn die Abweichung über 2 kWh und über einem Fünftel des Medians aller Monate liegt, die Summe des
  Monats um mindestens drei Viertel der Abweichung über dem Median liegt (bei einer Rücksetzung oder einem Zählertausch
  bleibt die Summe normal, das Archiv zählt richtig) und der Zählerstand an beiden Grenzen über zwei Medianen liegt (sonst
  hat er kurz vorher neu angefangen). Die Schwellen sind an echten Fällen gemessen (Test `check-zaehlerstand.php`, Fixture
  `mix_2026-10-17_zaehlerstand.json`): Homematic-`ENERGY_COUNTER` setzen nach Stromausfällen auf 0 zurück (am nuc eine
  Kühltruhe in 34 Monaten, eine Fernsehsteckdose im Sommer 2023 mit doppeltem Verbrauch), die Wallbox sprang an einem Tag
  41-mal hin und her, die Wärmepumpe lieferte Milliarden kWh. Nicht erkannt wird ein dauerhafter Sprung nach oben (der Zähler
  geht dann auf). Laufzeit (betreute Anlage, 18.10.2026: Selbsttest 8,2 s, davon 5,5 s in `counterReadings`): Eine Ablesung
  kurz vor jetzt kostete bei Netzzählern, die alle paar Sekunden schreiben, 0,9 bis 1,4 s, eine an einer alten Monatsgrenze
  2 bis 100 ms; die Startzeit der Abfrage ändert daran nichts. Deshalb ist der Stand nach jetzt der Wert der Variable, wenn
  sie im letzten Tag aktualisiert wurde (`DeviceBackend::LATEST` als Zeitpunkt, nicht die Uhrzeit + 1, sonst fiel eine Sekunde später
  der Satz wieder teuer aus dem Archiv, Review 18.10.2026, N3; `FRESH_SECONDS`; ein stillgelegter Zähler kann nach einer Reparatur neuere Sätze im
  Archiv haben, so der alte Netzzähler dort nach dem Auffüllen vom 12. bis 14.05.), die Monatsprüfung liest nur die Grenzen
  der Monate, die überhaupt auffallen können (Summe um mehr als `JUMP_ABOVE` mal die Schwelle über dem Median, folgt aus den
  Bedingungen), und fehlt mit „Nullen ignorieren“ der Stand vor dem ersten Satz, beginnt die Gesamtprobe mit dem zweiten
  Monat. Die Zählerprüfung dort danach 1,3 bis 1,6 s statt 5,1 bis 7,2 s, gleicher Befund.

## Verlauf und Diagramme

- **Verlauf statt Verbrauch** (`DeviceIndex::history`), wenn nach einem Typ aus `HISTORY_TYPES` gefragt
  wird oder kein Treffer einen Zähler hat, nie fürs ganze Haus. Stufe aus dem Zeitraum (heute und
  gestern stündlich, Wochen und Monate täglich, Jahre monatlich; `from`/`to` bis 2 Tage stündlich, bis
  100 Tage täglich; mit Uhrzeit immer stündlich), höchstens `HISTORY_MAX` Messwerte, jede Variable nur einmal (ein Thermostat kann
  den Raumfühler als Ist-Temperatur lesen). Als Zähler aggregierte Variablen haben keinen Verlauf.
  Die Gerätezeile nennt Minimum und Maximum über den ganzen Zeitraum mit Zeitpunkt (bei Gleichstand der erste), damit
  das Modell nicht selbst in der Tabelle sucht (Bedienungs-Blindtest 12.10.2026); das Mittel bewusst nicht (Tokens,
  über ungleich lange Abschnitte nur ungefähr).
- **Verlauf der Leistung** (B84, Micha87 im Forum 17.10.2026: „min und max Werte der Leistung“ für Oktober, ChatGPT bekam
  nur kWh): `type=power` (`DeviceIndex::POWER_TYPE`) ist kein Gerätetyp, wie `type=energy` beim Diagramm. `powerState`
  nimmt die Treffer mit Rolle `power` (auch Zähler); ohne Zeitraum oder mit `period=now` die Leistung jetzt (`power()`),
  sonst `powerHistory`: je Leistung einmal (wie `firstPerVariable`) dieselben Zeilen wie beim Messwert (`historyLines`),
  die Tabelle nur bei einer Reihe, bis `POWER_HISTORY_MAX` (20) Geräte. Fürs ganze Haus mit Bilanz die Hausleistung im
  Stundenmittel (`housePowerRows`: je Stunde der Hausverbrauch aus `balanceParts`, die laufende Stunde fehlt, ihr Mittel
  wäre ein falsches Minimum; ebenso Stunden mit negativem Hausverbrauch, gezählt in `inconsistent` und in der Antwort
  genannt: in der betreuten Anlage zählte der Ladezähler der Batterie an 15 Vormittagen im Oktober mehr, als PV und Netz
  lieferten, gekappt stand dort „Minimum 0 kW“, Fixture `betreut_2026-10-18_hausleistung.json`) und je Netzleistung eine Reihe in kW (`kilowattHistory`, umgekehrte Sensoren gedreht).
  Gleichzeitige Spitzen mehrerer Sensoren gibt kein Aggregat her; 15-Minuten-Aggregate (Stufe 8, laut Doku aus Rohdaten)
  scheiterten am nuc schon über 17 Tage an „Zu viele Werte (>150000)“: Rohwerte liest das Archiv dafür höchstens bis zum
  Spezialschalter `ArchiveRecordLimit` (Standard 50000, am nuc 150000, in der betreuten Anlage 50000). Minimum und
  Maximum tragen seitdem den Zeitpunkt aus `MinTime`/`MaxTime` der Aggregate (Doku AC_GetAggregatedValues), auch bei
  Messwerten; Backends ohne diese Felder behalten den Beginn des Abschnitts. Am nuc gemessen: das Monatsaggregat der
  Netzleistung in 1 ms, sein Maximum gleich dem der Rohwerte (Test `check-leistungsverlauf.php`, Fixture
  `nuc_2026-10-18_leistung.json`). Die Beschreibung von `get_state` nennt dafür ein Beispiel fürs Haus („Minimum and maximum
  power in October?“) und die von `period` den Hinweis auf `type=power`: Die Claude-App holte am 18.10.2026 die neue
  Werkzeugliste, beantwortete Micha87s Satz aber mit 17 Abfragen je Tag und nannte Tagesverbräuche in kWh als Minimum und
  Maximum. Minimum und Maximum von Geräten und Netzleistung heißen in der Antwort Momentanwerte (Kopfzeile bzw.
  „(instantaneous)“ an der Zeile), die Hausleistung Stundenmittel; der Hinweis auf unstimmige Stunden nennt bis zu
  `INCONSISTENT_DAYS` (5) Tage mit den meisten (`inconsistentLine`). Anlass Micha87 #47 (18.10.2026): ChatGPT antwortete
  auf „höchster 15-Minuten-Wert“ nur „kann ich nicht“, obwohl kein 15-Minuten-Mittel über der Momentanspitze liegt, und
  „42 Stunden ausgelassen“ sagte nicht, wo. 15-Minuten-Mittel selbst (Stufe 8, aus Rohdaten) sind zurückgestellt: am nuc
  0,14 bis 0,55 s, in der betreuten Anlage 2,5 bis 5,8 s je Sensor und Tag. Die Hausleistung umfasst höchstens
  `HOUSE_POWER_DAYS` (400) Tage, geprüft vor den Archivabfragen: `housePowerRows` hält jede Stunde aller Zähler der
  Bilanz, sechs Jahre mit fünf Zählern brauchten 86 MB (Review 18.10.2026, H1). Ebenso zählt die Gerätegrenze
  `POWER_HISTORY_MAX` die Leistungen vor den Abfragen (M6).
- **`part` mit `type=power`** (`partPowerSensors`, `powerSeries`): Anlass waren am 05.11.2026 zwei abgewiesene Aufrufe der
  Claude-App für die PV-Leistung von heute (`name=PV type=power`, dann `part=pv type=power`). Die Zähler als Balken gab es
  schon, die Sensoren kannte das Modul nur für `period=now`. Ein Sensor mit Vorzeichen steht nur unter Bezug bzw. Entladen,
  gehört aber zu beiden Teilen, sonst wäre `part=battery_charge` an der betreuten Anlage leer. Summenkurve, Heatmap, Kosten
  und Vergleich rechnen mit Zählern und werden abgewiesen. Die Grenze `HOUSE_POWER_DAYS` gilt hier nicht, sie schützt nur
  `housePowerRows`. Der erste Live-Aufruf am nuc zeigte, dass `kilowattHistory` einen Sensor ohne Suffix (#14525) als kW
  las, während `powerFactor` und das Formular W sagen; seither gilt W auch im Verlauf. Build 272 zeigte einen Sensor mit
  Vorzeichen in beiden Teilen ungetrennt; die Claude-App bemängelte am 08.11.2026 −2,5 kW im Entlade-Diagramm. Seither
  zeigt jeder Teil nur seine Richtung, positiv (`directionHistory`). Das Mittel einer Stunde mit beiden Richtungen bleibt
  der Saldo (an den Mitschnitten 6 bzw. 3 von 69 Stunden über 50 W). Über die getrennten Zähler ginge es genauer, das
  kostet zusätzliche Abfragen und einen zweiten Rechenweg und hilft nur Quellen mit beiden Zählern.
- **Uhrzeit in `from`/`to`** (`parseMoment`, Burkhard 12.10.2026: „nicht stundengenau“): JJJJ-MM-TT HH:MM, auch mit T
  oder Sekunden. Ganze Stunden aus den Stundenaggregaten (Stufe 0 auch für Zähler): `from` abgerundet, `to` aufgerundet
  und das Ende (13:00 bis 15:00 sind zwei Stunden), ein `to` ohne Uhrzeit zählt den ganzen Tag, ohne `to` bis jetzt.
  Höchstens 48 Stunden, sonst würde die Tabelle des Verlaufs zu lang. Die Kopfzeile nennt die gerechneten Stunden.
- **Zeitleiste für Zustände** (B69, Burkhard 13.10.2026: „was hat es mit der Zeitleiste auf sich?“): Zustände (`hasTimeline`:
  Typ mit Wörtern in `TYPES` und Rolle `state`; dazu `measurement` mit Einträgen, `isTimed`, etwa ein Batteriemodus) bekommen
  mit Zeitraum Abschnitte aus den Rohwerten (`DeviceBackend::stateSeries`: letzter Wert vor dem Zeitraum, dann die Änderungen;
  laut Doku `AC_GetLoggedValues` neueste zuerst, höchstens 10000 je Abfrage, nur Änderungen; `SymconDeviceBackend::allRows` holt in Scheiben bis vor den ältesten erhaltenen Datensatz, höchstens zehn, ebenso alle Aggregate: vorher rechneten Kosten über from=2025-01-01 nur mit den neuesten 10000 Stunden, Review 14.10.2026). Gleiche Zustände werden zusammengefasst
  (der Bewegungsmelder schreibt aus und an in derselben Sekunde). Summen je Zustand, bei Wörtern der aktive zuerst, sonst
  der längste; einzeln bei Wörtern nur die aktiven Abschnitte, bei einer Auswahl alle, bis `TIMELINE_SECTIONS` (12), bis
  zwei Tage und bis `TIMELINE_DETAIL` (5) Geräte, sonst die Anzahl je Zustand. Ein Gerät mit Zähler bekommt Verbrauch
  und Zeiten in einer Zeile (Burkhard: Verbrauch auf „wann war das Licht an?“ wäre falsch), nicht fürs ganze Haus. Ein
  Zustand ohne Archiv wird ausgelassen und gezählt; bleibt nichts, sagt die Absage „misst keine Energie oder hat keinen
  archivierten Zustand“. Am nuc waren am 13.10.2026 rund 40 von 120 Zuständen archiviert (Türen, Schalter, Präsenz, wenige
  Lichter). Test `check-zeitleiste.php`. In `show_chart` werden Zustände Bänder
  (`chartBands`, `structuredContent.bands`: Raum, Name, `from`, `to`, `states` mit `label` und `active`, `sections` als
  `[Zustand, Beginn, Ende]`, alle Abschnitte, auch wenn der Text nur Summen nennt); nur Zustände ergeben `kind: timeline`,
  mit Messwerten bleibt es `history` mit Bändern darunter. `states` kommen in fester Reihenfolge (bei Wörtern der aktive
  zuerst, bei einer Auswahl die der Einträge), damit die Seite jeden Tag dieselben Farben vergibt. Höchstens
  `TIMELINE_CHART_MAX` (10) Bänder. Die Achse zeigt immer den ganzen Zeitraum (`periodSpan`; Verlauf und Zeitleiste über
  `range`, Stapel mit leeren Abschnitten bis zum Ende, `padTimes`). Jede Art liefert ihren Zeitraum (`range`, beim Vergleich
  `compare.range`, bei „Leistung jetzt“ `at`) für die Titelzeile der Seite (Burkhard 13.10.2026 in der Claude-App: „mir fehlt
  im diagramm das datum“; der Assistent bot an, das Diagramm selbst zu zeichnen). Dazu nennt jedes Diagramm die Zeitzone
  der Anlage (`timeZone`, `DeviceIndex::chart`), und `chart.html` beschriftet Titel, Achsen und Heatmap-Zeilen darin
  (`wall`/`unwall`, nur UTC-Methoden auf diesen Daten); vorher in der Zone des Browsers, unterwegs stand eine Heatmap-Zeile
  auf dem Vortag (Review 14.10.2026). Geprüft mit einem Chrome-Prüfstand, der per CDP die Zone auf America/New_York stellt
  (nicht im Repo): vorher 4 von 6 Prüfungen rot, danach 6 grün.
- **Zeitleiste fahrender Geräte** (Claude-App 10.11.2026: „Wann wurden die Rollläden geschlossen“ ergab zwei
  fehlgeschlagene Aufrufe und die Antwort „wahrscheinlich nicht archiviert“). Rollläden haben nur die Rolle `level`, keinen
  Zustand; `type=blind` mit Zeitraum lief deshalb in die Verbrauchsabfrage und endete mit „Keines der passenden Geräte
  misst Energie“. Jetzt zählt `hasTimeline` auch fahrende Geräte ohne eigenen Zustand (`travelTimed`: `blind`, `window` mit
  `level` und ohne `state`; ein Fenster mit Kontakt behält die Zeitleiste des Kontakts). `timelineOf` rechnet die Position
  mit `travelOf` in den Öffnungsgrad und daraus drei Zustände mit den Grenzen von `levelText` (unter 0,5 % geschlossen, über
  99,5 % offen, beim Kippfenster gekippt, sonst teilweise). Den Öffnungsgrad selbst nennt die Zeitleiste nicht: Aktoren mit
  Zwischenständen während der Fahrt ergäben je Stand einen Abschnitt. Alle Abschnitte stehen einzeln da wie bei einer
  Auswahl, weil die Frage meist dem Schließen gilt. Reicht der Zeitraum bis jetzt und stehen keine Abschnitte da (ein
  einziger Abschnitt, viele Geräte), nennt die Zeile, seit wann der jetzige Zustand gilt; dafür liefert `stateSeries` den
  Zeitpunkt des Werts vor dem Zeitraum (`since`). Nur bei fahrenden Geräten, bei den übrigen Zuständen bleibt die Zeile, wie
  sie war. Lamellen (`rotation`) und ein unbekannter Bereich bekommen keine Zeitleiste. Ohne Archiv: eigene Absage („Die
  Position … ist in Symcon nicht archiviert“); ausgelassene Geräte zählt die Schlusszeile getrennt nach „ohne Messwert“ und
  „ohne archivierten Verlauf“ (vorher hieß ein Fenster ohne Archiv „ohne Messwert“). Am nuc war am 10.11.2026 keine der
  zwölf Rollladenpositionen archiviert, nur die Position eines Fensters mit Antrieb; dessen Rohwerte vom 09.11. sind der
  Mitschnitt, die Rohwerte der Rollläden im Test sind angenommen (Zeitpunkte vom Fenster, Werte im echten Bereich).
  Test `check-fahrzeitleiste.php`.
  **Review vom 10.11.2026 (build 276)**, acht Funde an build 274:
  - „seit“ nannte den Zeitpunkt des letzten Rohwerts vor dem Zeitraum. Fiel ein Wechsel auf die Sekunde des Beginns,
    gehörte dieser Zeitpunkt zu einem anderen Zustand („closed since 08.11. 23:21“, da war der Rollladen offen). Schrieb
    der Aktor vor dem Zeitraum noch einen Wert im selben Zustand (0 auf 0,002), kam dessen Zeit statt der des Schließens.
    Jetzt liest `timelineOf` über `DeviceBackend::earlier()` die Rohwerte davor und geht bis zum ersten Satz des Zustands
    zurück. Endet das Archiv vorher, gilt der älteste Satz. Mehr als `SINCE_ROWS` (500, gesetzt, nicht gemessen) Sätze
    im selben Zustand: kein „seit“, statt eines zu späten. Aus einem anderen Jahr steht das Jahr dabei.
  - Lamellen und ein unbekannter Bereich liefen als „nicht archiviert“, die Absage schickte den Anwender zum Logging, das
    schon lief. `unreadableTravel()` nimmt sie vorab heraus: eigene Absage, bei gemischten Treffern eine eigene
    Schlusszeile, zusammen mit Geräten ohne Archiv eine Absage mit beiden Anzahlen (Burkhard: „die absage soll beide
    gründe nennen“).
  - Ohne Wert im Zeitraum lieferte `timelineOf` kein `band`; `chartBands` schrieb `null` ins Diagramm, die Seite brach
    ab. Betraf auch die Zustände seit B69. Solche Geräte bekommen kein Band, ohne jedes Band lehnt `show_chart` ab.
  - Das Band nannte nur vorkommende Zustände, die Seite färbt nach der Stelle in der Liste: „geschlossen“ hatte je
    Rollladen und Tag eine andere Farbe. In build 276 nannten fahrende Geräte deshalb immer alle drei. Seit build 277
    trägt jeder Zustand `color`, seine Stelle unter allen Zuständen (Einträge der Variable bzw. offen, teilweise,
    geschlossen), und `chart.html` färbt danach; im Band und in der Legende steht wieder nur, was vorkommt. Das behebt
    denselben Mangel bei einer Auswahl: Am Batteriemodus rückte „Ladesperre“ auf die Farbe von „Laden“, wenn „Laden“
    fehlte. Der andere Weg, immer alle Einträge zu nennen, gäbe einer Variable mit vielen Einträgen eine lange Legende.
    Eine ältere, gespeicherte Seite kennt `color` nicht und färbt wie vorher nach der Stelle im Band. Gerendert am nuc
    hell und dunkel (Batteriemodus 09. und 10.11., Flurfenster 09.11.).
  - Mehr als `TIMELINE_CHART_MAX` Bänder lehnten das ganze Diagramm ab, auch die Linien eines Raums oder einer Etage.
    Mit Rollläden ist die Grenze schnell erreicht. Neben Linien fallen jetzt alle Bänder weg und der Text nennt es; die
    ersten zehn zu zeigen sähe vollständig aus, ohne es zu sein. Nachgestellt am Mitschnitt vom 13.10. mit elf
    angenommenen Rollläden im Dachboden, an keiner Anlage messbar.
  - Fürs ganze Haus ohne Bilanz und Zähler blieb „misst Energie“. Die Absage nennt jetzt den Ausweg (Raum, Typ oder Name),
    wenn Geräte einen Verlauf oder eine Zeitleiste haben. Einen Verlauf fürs Haus gibt es weiter nicht.
  - Öffnungsgrad und Grenzen standen an vier Stellen, jetzt in `travelPercent()` und `travelClass()`. Nicht umgebaut:
    die `$travel`-Abfragen in `timelineOf`.
  Die Rohwerte aller neuen Fälle sind angenommen und im Test so gekennzeichnet, echt ist der Fall ohne Wert im Zeitraum
  (Flurfenster, Abfrage vor Beginn des Archivs).
- **Diagramm als MCP App** (`show_chart`, Backlog B63): nur für Clients, die `io.modelcontextprotocol/ui` mit
  `text/html;profile=mcp-app` anmelden (nach 2026-07-28 in jeder Anfrage, `McpProtocol::showsApps`; gemessen: Claude-App ja,
  Claude Code und HA nein) und nur mit einem Gerät mit Verlauf. Clients von Anthropic (`clientInfo.name` „Anthropic/…“)
  bekommen es immer: claude.ai holt die Liste für den Chat als „Anthropic/Toolbox“ ohne Apps-Fähigkeit (nuc, 12.10.2026,
  danach stand in claude.ai nur „Get state“). Am 26.10.2026 fehlten `show_chart` und `show_devices` im Chat auf nuc und
  betreuter Anlage zugleich: Eine Claude-Code-Sitzung hatte sich um 11:45 über die claude.ai-Connectors (dieselbe
  OAuth-Kopplung, client_id des Connectors von claude.ai) als `claude-code 2.1.310` ohne Apps-Fähigkeit die Liste geholt,
  und claude.ai merkt sie je Konto (`cacheScope: private`). Seitdem bekommt jede Anfrage mit einem Zugriffstoken dieses
  Clients die Liste mit Apps (`OAuthServer::sharesToolList`, Burkhard: Weg 2). Verworfen: nur `claude-code` als
  Anthropic-Client zählen (bricht beim nächsten Client, einen „claude-ai 0.1.0“ gab es am selben Tag schon). Claude Code
  mit eigener Kopplung (eigene client_id) bleibt bei der Regel nach Fähigkeit. claude.ai beachtet `ttlMs` nicht: Am 13.10.2026 holte es die
  Werkzeugliste nach rund 75 min wieder (10:28, dann 11:45 beim Öffnen eines neuen Chats), sofort nur nach neuem
  Hinzufügen des Connectors. Das Werkzeug trägt `_meta.ui.resourceUri`
  `ui://homeagent/chart/<8 Zeichen SHA-256 der Seite>` (`resourceUri`: claude.ai nahm am 13.10.2026 eine über eine halbe Stunde alte Seite aus dem Zwischenspeicher, ohne `resources/read`, trotz `ttlMs`; eine geänderte Seite bekommt so eine neue Adresse, sobald der Client die Werkzeugliste neu holt; `readResource` liefert auch zu alten Prüfsummen und ohne Prüfsumme die heutige Seite, bei den Karten ebenso), die Seite liefert `resources/read` aus `HomeAgent/chart.html` (ohne Bibliotheken, die CSP der
  Apps erlaubt nichts Fremdes; Handshake `ui/initialize`, Werte über `ui/notifications/tool-result`). `DeviceIndex::chart()`
  gibt dem Modell nur Kopfzeile und Minimum/Maximum, die Werte stehen in `structuredContent`. `room` darf mehrere Räume mit Komma
  enthalten (Vergleich in einem Diagramm, höchstens `HISTORY_MAX` Reihen insgesamt; ein unbekannter Raum steht im Text, die
  anderen werden gezeichnet). Das Band von Minimum bis Maximum zeigt die Seite nur, wenn jedes Diagramm eine Reihe hat; ein
  Haken darunter schaltet es um, ein Feld im Werkzeug gibt es dafür nicht (Tokens; Burkhard 12.10.2026: „das band ist nicht
  immer gewollt“). Mit Energiebilanz gibt es `show_chart` auch ohne Messwert: ohne Raum, Etage, Typ und Name kommt der
  Hausverbrauch als Stapel (`kind: consumption`, `houseChart`, Werte aus `DeviceBackend::counterSeries`): Netz, PV direkt
  = PV − Einspeisung − Batterie geladen (gekappt auf 0 und den Hausverbrauch), Batterie entladen, der Rest Netz, die
  Einspeisung negativ. Dazu die Ringe Autarkie und Eigenverbrauch (`rings`, `shareRings`, Anregung pitti im Forum,
  13.10.2026): Autarkie teilt den Hausverbrauch über den ganzen Zeitraum in PV direkt, Batterie und Netz, Eigenverbrauch
  die PV in direkt, geladen und eingespeist; die Zahl in der Mitte rechnet `shares()` wie die Textzeile des Modells.
  Ohne Batterie in der Bilanz (`hasBattery`) fehlt ihre Zeile in allen Ringen, wie im Stapel (betreute Anlage 15.10.2026:
  „Batterie 0 kWh“, eingetragen war nur ein Leistungssensor). Mit `compare` trägt jeder Ring `compare.share`, gerechnet
  in `compareChart` aus den Teilen des Vergleichs (`chartParts`), solange der Zeitraum läuft bis zur selben Zeit wie
  „By the same time“; das Modell bekommt dieselben Anteile als Zeile. Die Seite zeigt sie rechts in der Kopfzeile der
  Ringkarte (Hardcopy 15.10.2026: Titel „2026 · Vergleich 2025“, die Ringe zeigten nur 2026).
  `show_chart` mit `period=now` ohne Filter gibt es nur mit Leistungsbilanz (`powerRings`, `kind: rings`): Hausleistung
  auf einer Skala in ganzen kW, dann dieselben Ringe aus den Leistungen. Wie Ringe und Stapel gezeichnet werden, steht in `DESIGN.md`. Jeder Balken ist der Hausverbrauch der Bilanz; am nuc lud die Batterie am 11.10.2026 um 14 Uhr
  aus dem Netz (Fixture `nuc_2026-10-12_verbrauch.json`, Burkhard 12.10.2026: „verbrauchsdiagramme, also
  stapeldiagramme“). Stufe wie beim Verlauf (`chartLevel`). Verbrauch je Gerät (`deviceChart`): `type=energy` gibt es nur
  bei `show_chart` (kein Gerätetyp, `chart()` nimmt es heraus und setzt `chartByDevice`), oder automatisch, wenn die Treffer
  Zähler und keinen Messwert haben. `CHART_DEVICES` (5) größte Geräte, der Rest „other“, mit Bilanz fürs ganze Haus
  „unmetered“ (Haus minus Geräte je Zeitraum, nicht unter 0). Nur ein Raum je Verbrauchsdiagramm, `HISTORY_MAX` gilt nur
  für den Verlauf. Ein Zähler, der nur einmal am Tag weiterzählt (gemessen an einem eBUS-Zähler einer Wärmepumpe), steht
  im Stundendiagramm mit dem ganzen Tag in einer Stunde; ausgeglichen wird das nicht. Anlass: Die Claude-App holte sich für einen Vergleich zweier Räume zwei Tabellen über `get_state`. Resources gibt es nur, wenn
  der Aufrufer `$readResource` übergibt; `resources/read` und `resources/list` tragen wie `tools/list` `ttlMs` und
  `cacheScope` (Pflicht in 2026-07-28, ohne meldete claude.ai „kann nicht erreicht werden“).
- **Vergleich zweier Zeiträume** (B69, `show_chart` mit `compare`: `previous` oder `year_before`, `DeviceIndex::COMPARES`):
  `compareWindow` bestimmt den Vergleichszeitraum (der davor in der Einheit des Zeitraums, bei from/to gleich viele Tage
  davor; nur ganze Tage), `compareChart` holt dasselbe Diagramm über from/to und legt es um den Abstand verschoben
  darüber: Verlauf je Reihe `compare`, Verbrauch `compare.values` als Summe der positiven Teile je Balken
  über die Zeit: Jeder Abschnitt des Vergleichs geht um einen Kalenderschritt (`strtotime`, Funktion im fünften Element
  von `compareWindow`; beginnt der Zeitraum am 29.02., ist der Vergleich der 28.02. des Vorjahres und rückt auf den 29.02.) weiter, ein Balken ohne Vergleich bekommt null; reicht der Vergleich weiter, kommen Balken ohne Werte
  dazu. Bis build 167 nach Position: Ein Archiv, das erst im Vergleichszeitraum beginnt, schob jeden Wert nach vorn, und
  eine feste Sekundenzahl träfe Tage zwischen den Zeitumstellungen zweier Jahre um eine Stunde daneben (Review 14.10.2026).
  Das Modell bekommt den Text des Vergleichszeitraums wie aus get_state und, solange der Zeitraum läuft, den Verbrauch bis
  zur selben Zeit, der laufende Abschnitt anteilig (vorher ganz: am 12.10. der ganze Oktober des Vorjahres, 6 % zu viel).
  Die Summenkurve trägt die Summe über Lücken weiter und rechnet die Hochrechnung nur aus Abschnitten, die beide Zeiträume
  haben. Nur ein Raum, keine Zeitleiste. Test `check-vergleich.php` (Orakel: das Diagramm des Vergleichszeitraums selbst).
- **Punktwolke** (B70, Burkhard 13.10.2026, `show_chart` mit `versus`, `DeviceIndex::scatter`): `versus` ist das Gerät der
  x-Achse, die übrigen Filter das der y-Achse, ohne Filter der Hausverbrauch der Bilanz; jede Achse genau ein Gerät, sonst
  Absage mit Kandidaten. Werte je Abschnitt aus `valueSeries`: Messwert (Mittel), sonst Zähler (kWh), sonst Leistung
  (Mittel); Zustände haben keine. Raster bis zwei Tage je Stunde, bis 400 Tage je Tag, sonst Monat, ohne Zeitraum der
  letzte Monat: am nuc erklärte stündlich kein Modell mehr als 13 % (die Wärmepumpe taktet), je Tag der Knick 84 %, die
  Gerade 63 %. `scatterModel` rechnet linear und mit Knick (`knee_below`/`knee_above`, c im Raster eines Hundertstels der
  Spanne zwischen 10. und 90. Perzentil, rund 100 Grenzen × Punkte, wenige Millisekunden) und nimmt den Knick bei
  mindestens 5 Prozentpunkten mehr; quadratisch bewusst nicht (die Parabel stieg über 20 °C wieder an). Unter 10
  Punkten kein Modell, unter 10 % „kein klarer Zusammenhang“. Klassenmittel je runder Breite über einem Zwölftel der
  Spanne (`scatterClasses`). Test `check-punktwolke.php` rechnet die Kennzahlen selbst aus der Fixture nach.
- **Heatmap** (B71, Burkhard 13.10.2026, `show_chart` mit `heatmap=true`, `DeviceIndex::heatmap`): ein Gerät wie bei der
  Punktwolke (`valueSeries`, je Stunde), ohne Filter der Hausverbrauch; bis 62 Tage eine Zeile je Tag (`rows` mit dem
  Tagesbeginn), darüber `mode: weekdays` mit sieben Zeilen und dem Mittel je Wochentag und Stunde. Zähler werden in einem
  Kästchen summiert (doppelte Stunde der Zeitumstellung), sonst gemittelt. Text: stärkste und schwächste Stunde im Mittel,
  Werktag gegen Wochenende (Zähler je Tag summiert). `cap` ist das 95. Perzentil für die Farbskala: im September am nuc
  reichte der Hausverbrauch bis 9,5 kWh je Stunde, fast alle Kästchen waren sonst blass. Test `check-heatmap.php`
  (Fixture kompakt, Zähler im September, Temperatur ab August).
- **Summenkurve** (B73, Burkhard 13.10.2026, `show_chart` mit `cumulative=true`): `chart()` setzt `forceLevel` (bis zwei Tage
  Stunde, sonst Tag; ohne das gäbe ein Jahr nur zwölf Stufen), holt über `chartOf` das Verbrauchsdiagramm (Haus, Gerät mit
  Zähler oder Kosten) samt Vergleich und macht in `cumulativeOf` daraus die Summenkurve: Summe der positiven Teile je
  Abschnitt, aufaddiert, künftige Abschnitte `null`, der Vergleich aufaddiert. Ohne Zeitraum das laufende Jahr. Hochrechnung
  (`projection`, Punkte von jetzt bis zum Ende, `projectionMethod`): mit dem Verlauf desselben Zeitraums ein Jahr früher
  (eigener `chartOf`-Aufruf mit `compare=year_before`, außer er steht schon im Diagramm): Stand × Vorjahr gesamt ÷ Vorjahr bis
  zur selben Zeit, der laufende Abschnitt anteilig, die Kurve folgt dem Vorjahr; nur wenn das Vorjahr für mindestens 80 % der
  Abschnitte bis heute Werte hat, sonst linear. Anlass Burkhard 13.10.2026: linear ergab am nuc für 2026 1632 € Kosten,
  nach dem Vorjahr 2120 € (Ende Dezember 2025 bis 129 kWh am Tag). Ein Jahr mit Kosten braucht am nuc rund 1 s.
  Test `check-summenkurve.php`. Der Hausverbrauch über einen Zeitraum geht seitdem auch ohne freigegebene Geräte (`houseOnly`).
- **Teil der Bilanz** (B74, Burkhard 13.10.2026, `show_chart` mit `part`, `DeviceIndex::PARTS`): `grid`, `feed_in`, `pv`,
  `battery_charge`, `battery_discharge`, im Schema nur die eingetragenen Zähler. Nur fürs ganze Haus, nicht mit `versus`;
  `chartPart` lässt `houseChart` bzw. `costChart` eine Reihe mit dem Schlüssel des Teils zeichnen (Farbe wie im Stapel,
  `STACK_COLORS` in `chart.html`), `labels.total` benennt die Summenkurve. `costs` nur bei `grid` (Netzbezug × Preis) und
  `feed_in` (Vergütung, positiv, ohne Saldo-Linie). Die Heatmap nimmt den Zähler je Stunde. Die Summe steht als eigene
  Zeile unter dem Text des Hausverbrauchs. Trifft `name` kein Gerät, ist aber ein Teil der Bilanz („Einspeisung“,
  „Netzbezug“, „PV-Ertrag“ …), sagt die Absage `part=…` (`partError`). Anlass: Die Claude-App fragte nach der
  Einspeisevergütung als Summenkurve gegen das Vorjahr, versuchte `name=Einspeisung` und holte sich danach 22 Monate
  einzeln über `get_state`, ohne Diagramm. Verworfen: die Zähler der Bilanz als Geräte (Typ `meter`): Ausnahmen in allen
  Gerätesummen, Unterzähler doppelt, Zähler ohne Freigabe sichtbar (Burkhard: „riskant“). Test `check-teil.php`.
  Bei Kosten liefert `cumulativeOf` die aufaddierte Vergütung als `revenue` und den Saldo im Text (Burkhard 13.10.2026).
- **Karten und Diagramme in ChatGPT** (Forum t/144611 #94, 11.12.2026): Ein Anwender hat `show_devices` und `show_chart`
  in ChatGPT unter 9.1 mit Screenshots belegt, samt Bedienung über `control_device`. Die README nannte bis build 325 nur
  die Claude-App und riet auf der Anmeldeseite zum Ablehnen, sobald etwas anderes als claude.ai dasteht; bei ChatGPT
  steht dort chatgpt.com. Nicht erprobt sind dort die Ansicht des Kamerabilds und die Vorlagen.
- **Gerätekarten als MCP App** (B63, Burkhard 12.10.2026): `show_devices` (für das Modell, Filter wie `get_state` ohne
  Zeitraum, `DeviceIndex::cards`) liefert die Zeilen von `get_state` und je Gerät eine Karte (`cardOf`: Zustandstext,
  `controls` aus `abilitiesOf`: `switch`, `percent`, `cover` mit `stop`, `setpoint` mit Bereich, `playback`), höchstens
  `CARDS_MAX`. Die Ziele der Knöpfe „−“ und „+“ rechnet das Modul (`setpoint.lower`/`raise`, `cardSetpoint`), ein
  Sonderwert außerhalb des Bereichs zählt vom nächsten Rand: Das HM-CC-TC auf 100 („Ventil offen“, Bereich 6 bis 30) fiel
  vorher bei „+“ auf 6,5 (Review 14.10.2026). Das Schema von `control_device` nennt jedes Feld, das die Karte schickt
  (`volume` fehlte bei `additionalProperties: false`; das Modul selbst prüft keine Zusatzfelder). Seite `ui://homeagent/devices` (`HomeAgent/devices.html`). Bedient wird über `control_device`
  (`_meta.ui.visibility: ["app"]`, der Host zeigt es dem Modell nicht; nur ohne „Nur abfragen“; aufrufen lassen sich die App-Werkzeuge auch ohne angemeldete Apps, denn claude.ai schickte den Aufruf von der Karte am 13.10.2026 ohne Client und Fähigkeiten, Ergebnis „Tool call failed“): Kartenschlüssel
  (`cardKey`, alle Variablen des Geräts, weil Thermostat und Raumfühler eine teilen) und Befehl, intern `setState` mit
  `onlyKey` in `find()`, also dieselbe Rückmeldung; zurück kommt die neue Karte und `problem` wie in „Was nicht geklappt hat“; die Karte zeigt die Antwort nur bei einem Problem, sonst den neuen Zustand (Burkhard 12.10.2026). Die Seite meldet die letzten fünf
  Bedienungen über `ui/update-model-context` (jede Meldung ersetzt die vorige). Am nuc 12.10.2026: Karte in 69 ms,
  `control_device` 68 ms. Modus und Lüfterstufe stehen als Auswahl auf der Karte (`controls.options`, `cardChoice`: Beschriftungen aus
  `DeviceBackend::options()` und der aktuelle Eintrag); die Seite schickt die Beschriftung als `mode` bzw. `fan_speed`, `runOption`
  sucht den Wert dazu (13.10.2026).
  **Farbe auf der Karte** (Burkhard 16.10.2026, Hardcopy aus der Claude-App: „Gibt es noch keine Möglichkeit, Farbe
  einzustellen?“): `controls.colortemp` (`cardKelvin`, Bereich der Variable gekappt auf `CARD_KELVIN` 2000 bis 6500 K,
  `~TWColor` reicht von 1000 bis 12000) und `controls.color` (Tupfer aus `COLORS` mit Name, Beschriftung und `rgb`),
  geschickt als `color_temperature` bzw. `color` (`CARD_FIELDS`, dieselben im Schema von `control_device`). Der
  **Farbmodus** kommt aus einer Variable neben Farbe oder Farbtemperatur, deren Ident auf `color_mode` endet
  (`DeviceBackend::colorMode`, Bedeutung in `colorModeKind`): Zigbee2MQTT `color_mode` COLOR_TEMP/XY, HomeAssistant-Modul
  `light_color_mode` (auch `light_<entität>_color_mode`) color_temp/xy, Matter `ColorControl_ColorMode` 0/1 Farbe, 2
  Farbtemperatur (Werte nach der Matter-Spezifikation, die Variable hat keine Einträge). Alle drei zeigen den Modus als
  Wertanzeige ohne eigene Darstellung, deshalb der Ident (geprüft an drei Anlagen, 17.10.2026). Mit bekanntem Modus nennen Zustand (`stateOf`, also auch get_state) und Karte nur den gültigen Wert,
  der andere Teil der Bedienung ist blass (`active`). Anlass an einer betreuten Anlage: Ein weißes Licht hieß „2732 K,
  gelb“ (Zigbee2MQTT rechnet die Farbtemperatur in RGB um), ein rotes „4739 K, rot“. Bewusst keine Rolle „Farbmodus“
  im Dialog, solange alle bekannten Module die Variable so nennen. Test `check-farbmodus.php`.
  **Daten der Karten** (Gestaltung nach pitti, die Regeln stehen in `DESIGN.md`): Jede Karte trägt `group` (`CARD_GROUPS`,
  Überschriften in fester Reihenfolge aus `labels.groups`; `measurement` bildet die Gruppe `measure`), `figure` (Hauptwert
  als Zahl und Einheit, `cardFigure`: Stufe eines eingeschalteten Lichts, Öffnungsgrad, Messwert, Ist-Temperatur bzw.
  Ist-Feuchte, sonst Leistung; beim Mediaplayer die Lautstärke, `cardVolume` und `controls.volume`), `status` (`cardStatus`:
  der Zustandstext ohne den Hauptwert, null bei reinen Messwerten) und `active` (ein Klimagerät im Modus „off“ ist nur auf
  der Karte nicht aktiv, `cardOf`; `get_state` zählt Thermostate bei `active_only` weiter nicht). Beschriftungen kommen aus
  `labels` (`current` bei Messwerten, `shut` für das Schild am geschlossenen Fenster) und `controls.setpoint.label`.
  Zeigt die Karte Sollwert oder Auswahl selbst, steht links nur der Modus, beim Luftbe-/entfeuchter und der Lüftung an/aus,
  sonst „aktuell“ (Nur-Lese-Zugang behält den ganzen Text); ein Zustand, der mit dem Hauptwert beginnt („90 % offen“), verliert ihn.
  **Nachführen:** `moving` (aus `blindText`) sagt, dass eine Fahrt läuft; `control_device` nur mit dem Schlüssel liefert die
  Karte neu, ohne zu schalten. Die Seite fragt so alle 3 s nach, solange `moving` gilt oder ein Befehl `not_confirmed` war
  (ohne Fahrt zweimal, höchstens 90 s). Anlass Burkhard 13.10.2026: die Karte blieb bei „fährt auf 90 % offen“ stehen.
  Eine Antwort zeichnet nur ihre eigene Karte neu (`redraw`, `data-key`), die Sperre hängt am Schlüssel (`busy`), und eine
  Karte, die gerade bedient wird (Zeiger gedrückt, Auswahl im Fokus, `inUse`), wartet bis zum Loslassen. Vorher baute jede
  Nachfrage alle Karten neu: Ein gezogener Regler schickte den Zwischenwert (61 statt 94 %), eine offene Auswahl klappte
  zu, ein zweiter Klick während der Sperre ging durch (Review 14.10.2026). Geprüft mit einem Chrome-Prüfstand über CDP mit
  echter Maus (nicht im Repo, die CI führt kein JavaScript aus): vorher 4 von 6 Prüfungen rot, danach 6 grün.
  Mit Karten verweist die Beschreibung von `get_state` fürs Zeigen („show me …“) auf `show_devices` (`$hasCards`): Die
  Claude-App beantwortete „Zeig mir die Lichter im Wohnzimmer“ sonst mit einer Tabelle über `get_state` (12.10.2026).
  Ebenso verweist sie für Diagramme auf `show_chart` (`$hasChart`): „Hausverbrauch von gestern als Diagramm“ ergab
  `get_state` und eine SVG-Datei, die das Modell selbst zeichnete. Der Verweis nennt Heatmap, Summenkurve und Punktwolke beim
  Namen: „Hausverbrauch vom letzten Monat als Heatmap“ ergab am 14.10.2026 ohne „Nutze Home Agent“ 32 Aufrufe von
  `get_state`, je Tag einer, und eine selbst gezeichnete Heatmap aus Tageswerten.
- **Vorlagen (Prompts, B63):** `libs/PromptCatalog.php` baut „Haus verlassen“, „Gute Nacht“ (Fenster, Türen, Licht,
  Mediaplayer, je nach Freigabeliste, `active_only=true`) und „Energiebericht“ (nur mit Bilanz oder Zähler); ein
  Nur-Lese-Zugang bekommt keine Frage nach dem Schalten. `prompts/list` und `prompts/get` gibt es nur, wenn der
  Aufrufer `$prompts` übergibt (`promptsFor`), sonst -32601.

- **`DESIGN.md` ist das Regelwerk für Gerätekarten und Diagramme** (Farben je Art und Zustand, Tokens für hell und dunkel,
  Aufbau der Karten, Bedienelemente, Achsen, Legenden, Ringe; Linien und Band des Verlaufs als monotone Kurve
  `smoothPath`, die nie über einen Messwert hinausschießt; die Schrift der Zeichnungen wächst auf schmalen Bildschirmen
  mit, `axisScale`; Ersatzwerte für Text und Hintergrund aus den Themes der Kachel-Visu, Hinweis pitti 14.10.2026). Jede Änderung an `devices.html` oder `chart.html` hält sich
  daran oder ändert zuerst das Regelwerk (Burkhard 13.10.2026). Vor dem Commit hell und dunkel mit echten Daten rendern
  (`dev/showcase.php`, `dev/devices_render.php`, `dev/chart_render2.php`; `dev/` ist nicht im Repo) und neue Abweichungen
  unter „Bekannte Abweichungen“ eintragen. Tooltips (SVG-`title`) zeigt kein Screenshot; ihre Texte liest man aus der
  Ausgabe von Chrome mit `--headless=new --dump-dom` auf dieselbe gerenderte Seite. Die Prüfung der Seiten in `check-module.php` verbietet jedes Nachladen (Skript,
  Stylesheet, `@import`, Bilder über http, `fetch`); die Größe ist nur eine Bremse bei 100 KB gegen eine eingebettete Bibliothek.
  Vorher wuchs die Grenze mit jeder Diagrammart mit (20 bis 50 KB) und prüfte nichts mehr (Burkhard 13.10.2026).
  

- **Verlauf des Thermostats und fehlendes Archiv beim Namen** (Heizungsanalyse am System des Entwicklers, 15.11.2026):
  Drei Lücken. Erstens kam bei `type=window` mit Zeitraum für fünf Fenster mit Antrieb nur „5 Gerät(e) ohne
  archivierten Verlauf wurden ausgelassen“. Die Zeilen tragen nur die Position des Antriebs (`LEVEL`), und die ist dort
  nicht geloggt; geloggt ist eine selbst angelegte Variable „Status“ unter demselben Aktor, die in keiner Zeile steht.
  Der Code las also die richtige Variable, sagte aber nicht, welche fehlt. Jetzt nennt `unarchivedList` Gerät und
  Variable (Zustand oder Position, mit ID), in der Auslassung und in beiden Absagen. Ein Fenster mit Kontakt und Antrieb
  nahm immer den Kontakt; ist der nicht geloggt, nimmt `timelineOf` jetzt die Position. Zweitens lieferte der Verlauf
  eines Thermostats nur die Rolle `state`, obwohl Sollwert und Ventile an allen 15 Thermostaten geloggt sind; „wann ging
  das Ventil zu“ ließ sich nicht beantworten. Drittens stand nicht dabei, dass es die Ist-Temperatur ist. Jetzt baut
  `history()` je Thermostat Reihen: Ist-Temperatur und jedes Ventil aus den Aggregaten (Ventil in Prozent des Bereichs
  wie `valveOf`, die Tabelle je Stunde nur bei einem einzelnen Gerät), den Sollwert aus den Rohwerten als Zeitleiste
  (`setpointLines` über `timelineOf` mit eigener Beschriftung und „seit“). Verworfen für den Sollwert: Minimum, Mittel
  und Maximum, weil ein Sonderwert (100 = „On“ am HM-CC-TC) jedes Mittel verzieht und eine Stunde zwei Werte mischen
  kann. `HISTORY_MAX` zählt weiter nur die Ist-Temperaturen, damit Abfragen, die vorher gingen, nicht an den Ventilen
  scheitern; im Diagramm tragen Ventilreihen `extra` und zählen nicht mit. Bei `type=temperature` bleibt es bei der
  Temperatur (Raumklima). Am Mitschnitt belegt: Ventil im Musikzimmer am 14.11. um 11:04 und am 15.11. um 08:04 auf
  0 %, Sollwert seit 08.11. unverändert auf „On“. Noch nicht: Sollwert als Linie im Diagramm (er ist ein Band), der
  Verlauf des Sollwerts bei Luftentfeuchtern. Test `check-thermostat-verlauf.php`; echt sind die Werte, angenommen sind
  ein geänderter Sollwert, ein Ventil mit Bereich 0 bis 1 und ein Fenster mit Kontakt und Antrieb in einer Zeile.
- **Zähler und Status eines Heizungsreglers** (Heizungsanalyse am System des Entwicklers, 15.11.2026): Zwei Fragen
  gingen nicht. „Wie oft ist die Wärmepumpe gestern gestartet, wie lange lief sie“: Kompressorstarts und Betriebsstunden
  sind Messwerte, die Symcon als Zähler archiviert; `history()` fragte nur Minimum, Mittel und Maximum ab und meldete
  „kein Verlauf archiviert“. Jetzt nimmt es für solche Reihen `counterRows` und nennt den Zuwachs, je Abschnitt nur,
  wo etwas dazukam (`increaseLines`). Der Status der Wärmepumpe ist eine Ganzzahl, deren Darstellung jeden Wert über
  Wertebereiche als Text zeigt (0 bis 8 „Standby“, 8 bis 11 „Heizbetrieb“, 128 bis 130 „Warmwasserbereitung“);
  `options()` kennt nur Einträge auf einem Wert, also kam ein Zahlenverlauf („Minimum 0, Maximum 128“). Der Wert 8 liegt
  auf der Grenze zweier Bereiche und zeigt „Heizbetrieb“. Deshalb legt das Modul die Bereiche nicht selbst aus:
  `statusText` erkennt nur, dass die Darstellung ausschließlich Bereiche mit festem Text hat (mindestens zwei, einer
  davon ein echter Bereich, damit Sonder-Sollwerte am Rand nicht dazuzählen), und holt den Text mit
  `GetValueFormattedEx` (laut `IPS_GetFunction` auf 9.0 C++ und 9.1 Rust vorhanden). Verworfen: ein eigener Gerätetyp
  „Heizkreis“. Home Assistant führt die Werte einer Heizungsanlage ebenfalls als einzelne Sensoren; die Abfrage aller
  Werte in einem Aufruf geht über einen gemeinsamen Alias der Zeilen (am Mitschnitt belegt, die Namenssuche liefert
  alle Zeilen mit genau diesem Alias). Mit Zeitraum scheitert das an `HISTORY_MAX` (14 Messwerte am System des
  Entwicklers). Die Absage riet bis build 311 „je Raum einmal“, obwohl alle Zeilen im selben Raum liegen, und der Weg
  führte in dieselbe Absage. Seit build 312 nennt sie die Namen, sobald alle Messwerte im selben Raum liegen, auch ohne
  `room` (ebenso bei einer Etage mit einem einzigen Raum). Die Zeilen mit Zeitleiste (Status, Betriebsart) zählen nicht
  als Messwert, die Absage verwirft sie aber mit; ein zweiter Satz nennt deshalb auch ihre Namen. Noch nicht: Zuwachs als Balken im Diagramm (er ist eine Linie), ein Zeitprogramm.
  Test `check-heizungsregler.php`, alle Werte echt, nur der Zähler ohne Archiv ist angenommen.
- **Code-Review der Builds 302 bis 304** (15.11.2026, zehn Befunde, neun behoben in build 306, der Umbau davor in 305):
  - Umbau: `timelineOf()` hatte mit dem Sollwert eine vierte Betriebsart über eine gedachte Zeile und fünf Abfragen auf
    `$caption`. Jetzt wählt es nur Quelle und Beschriftung, `sectionsOf()` rechnet Abschnitte, Summen, Band und Text, der
    Sollwert ruft den Kern direkt auf. Zurückgestellt: `unarchivedList()` an `nameList()` anzugleichen (die Einträge sind
    verschieden, das Vereinen wäre mehr Code als die Doppelung).
  - Befund 2 und 3: Ein Thermostat ohne Ist-Temperatur kam mit Namen und Zeitraum nicht in den Verlauf („None of the
    matching devices measures energy“), mit `type=thermostat` hieß die Kopfzeile „History of 0 measured value(s)“ über einer
    Zeitleiste. Die Weiche in `getState()` kennt den Thermostat jetzt, die Kopfzeile zählt die Sollwerte, nur Sollwerte sind
    eine Zeitleiste (auch im Diagramm, `chart.html` zeichnet ohne Reihen nur die Bänder).
  - Befund 5: Die Zeitleiste eines Status holte den Text je Rohwert beim Backend (am Mitschnitt 13 Aufrufe für drei
    verschiedene Werte, an der Anlage je zwei Kernelaufrufe). `sectionsOf()` merkt sich den Text je Wert, `isStatus()` das
    Ergebnis je Variable; am Mitschnitt noch 4 Aufrufe.
  - Befund 6: Das Band des Sollwerts zählte gegen `TIMELINE_CHART_MAX`; ein Raum mit zehn Zeitleisten und einem Thermostat
    verlor im Diagramm alle Bänder, die er vor build 303 hatte. Es trägt jetzt `extra` wie die Ventilreihen und bleibt auch,
    wenn die Zeitleisten wegfallen.
  - Befund 7: Ein Fenster mit nicht archiviertem Kontakt nannte auch eine Position ohne lesbaren Bereich als „nicht
    archiviert“. Verworfen: es zu den Geräten ohne offen und geschlossen zu zählen, denn das Archiv des Kontakts hilft
    dem Anwender. Genannt wird jetzt nur der Kontakt.
  - Befund 8: Status und Sollwert bekamen ihre Farbe nach der Reihenfolge des Auftretens. Der Status nimmt die Reihenfolge
    der Wertebereiche (`DeviceBackend::statusLabels`, an der Anlage gegengeprüft: die Texte der Bereiche sind die von
    `GetValueFormattedEx`). Für den Sollwert gibt es keine endliche Liste: Er wird nach dem Wert geordnet, der kälteste
    zuerst. Verworfen: die Stelle im Raster des Sollwerts, weil bei fünf Farben Werte im Abstand von 2,5 °C dieselbe Farbe
    bekämen (16 und 21 °C). Eine feste Farbe je Temperatur bräuchte eine Farbskala (`DESIGN.md`, Bekannte Abweichungen).
  - Befund 9: `$brief` in `setpointLines()` war nie wahr (mehr als `TIMELINE_DETAIL` Ist-Temperaturen lehnt `HISTORY_MAX`
    vorher ab). Jetzt zählt die Zahl der Sollwert-Reihen. Offen: Thermostate ohne Ist-Temperatur zählen nicht gegen
    `HISTORY_MAX`; wer sie mitzählt, macht `$brief` wieder tot. Offen auch: Bei einem Diagramm über mehrere Räume gewinnt
    die Art des ersten Raums (`$this->chart +=`), das gab es am Zeitleistenzweig schon vorher.
  - Tests `check-zeitleiste-quellen.php`, `check-thermostat-verlauf.php`; angenommen sind der Thermostat ohne
    Ist-Temperatur (echte Zeile ohne `StateVariableID`), zehn Fenster im Raum eines Thermostats (Kopien einer echten
    Zeile), geänderte Sollwerte und die Position ohne Bereich.
- **Nachreview der Builds 305 und 306** (15.11.2026, neun Befunde, 1, 3 und 4 behoben in build 307, 2 in build 308):
  - Befund 1: Umfasst ein Wertebereich eines Status nur einen Wert, liefert `options()` ihn auch als Eintrag
    (`intervalEntries`). `timelineOf()` nahm dann die Einträge als Farbfolge und fragte `statusLabels()` nie, die übrigen
    Zustände bekamen ihre Farbe wieder nach dem Auftreten. Jetzt gehen die Wertebereiche den Einträgen vor.
  - Befund 3: Ein Diagramm ohne Linien mit mehr als `TIMELINE_CHART_MAX` Zeitleisten wurde ganz abgelehnt, auch mit dem
    Band eines Sollwerts (Thermostat ohne Ist-Temperatur). Abgelehnt wird nur noch, wenn sonst nichts übrig bliebe.
  - Befund 4: Nur Sollwerte neben Zeitleisten anderer Geräte ergaben zwei Kopfzeilen, die erste zählte nur die Sollwerte.
    Jetzt steht die Kopfzeile der Zeitleisten vorn und nennt die Sollwerte dazu, im Diagramm als Titel.
  - Befund 2 (build 308): Ohne Einheit an der Preisvariable entschied das Mittel der Preise des abgefragten Zeitraums
    über Cent oder Euro. Ein einzelner billiger Tag galt als Euro; am Mitschnitt (Preise des 30.09. durch 25 geteilt,
    ohne Einheit) nannte die Zeile 4,86 € für 3,5 kWh, „im Mittel 140,5 ct/kWh bezahlt“. Entschieden (Burkhard
    15.11.2026): Es zählt nur die Einheit der Variable (ct, Cent, € oder EUR). Ohne sie gibt es keine Kosten;
    `get_state` und `show_chart` sagen es, der Selbsttest und die Zeile zur Bilanz ebenso, `costs` fehlt im Schema.
    `priceInCent()` ist damit weg, die Befunde 5 und 6 (stiller Rückfall, zweite Preisabfrage) sind gegenstandslos.
    Verworfen: eine Auswahl der Einheit im Formular (neue Property für etwas, das an der Variable steht) und ein festes
    Fenster der letzten 30 Tage als Maßstab (riete weiter). Tests `check-kosten-zeitraum.php`, `check-module.php`.
  - Liegen geblieben: 7 und 8 (doppelte Abfragen), 9 (Länge zweier Einträge der `CLAUDE.md`).
  - Test `check-nachreview-zeitleiste.php`; angenommen sind der Einzelwert-Bereich (Eintrag am echten Status
    nachgetragen) und der Thermostat nur mit Sollwert neben Kopien eines echten Fensters.
- **Nachreview der Builds 307 und 308** (15.11.2026, zehn Befunde, 1, 2, 3 und 10 behoben in build 309):
  - Befund 1: `unitOf()` nahm den Suffix des Profils, sobald die Variable eines hatte, und sah die Darstellung dann nicht
    an. Seit build 308 hieß das: Profil ohne Suffix und „ct/kWh“ in einer eigenen Darstellung ergab keine Kosten, obwohl
    der Selbsttest diesen Weg nennt. Am nuc belegt, dass Symcon die Darstellung zeigt (#10320: Profil „Liter“,
    Darstellung „m³“, angezeigt „358.926 m³“; Mitschnitt `nuc_2026-11-15_profil-und-darstellung.json`). Derselbe
    Mitschnitt zeigt die Grenze: Seine Wertebereiche rechnen mit 1000 um, die Rohwerte bleiben Liter. Deshalb geht der
    Suffix der Darstellung nur vor, wenn kein Wertebereich umrechnet oder einen eigenen Suffix trägt
    (`convertingIntervals`), sonst bleibt es beim Profil. Ohne Profil gilt der Suffix der Darstellung wie bisher, auch
    mit Umrechnung (nicht angefasst, an keiner Anlage gesehen). Angenommen ist im Test das Profil ohne Suffix.
  - Befund 2: Ein Preis in Rappen oder Öre bekam „hat keine Einheit“. Jetzt nennt die Absage die Einheit („weder Cent
    noch Euro“), in `get_state`, `show_chart`, Selbsttest und Zustand. Verworfen: weitere Währungen aufnehmen (die Kosten
    heißen überall Euro).
  - Befund 3: Die Beschreibungen von `part` und `cumulative` nannten `costs`, auch wenn das Feld im Schema fehlte (ohne
    Strompreis schon vor build 308). Jetzt nur noch mit dem Feld (`$hasCosts`).
  - Befunde 8 und 9 (build 310, Umbau ohne Verhaltensänderung): Die Einheit des Strompreises prüft nur noch
    `costSlices`, das Modul fragt sie je Aufruf einmal (`priceUnitProblem`).
  - Befund 4 (build 311): Die Texte der Wertebereiche gingen bei jeder Zeitleiste den Einträgen vor. Trägt die
    Darstellung einer Auswahl noch Wertebereiche einer früheren Variante, kämen ihre Farben wieder nach dem Auftreten.
    Jetzt geht der Status nur vor, wenn seine Texte alle Einträge umfassen (der Fall des Einzelwert-Bereichs). An keiner
    Anlage gefunden, im Test angenommen (Batteriemodus mit zwei erfundenen Bereichen).
  - Befund 5 (build 311): Fallen im Diagramm alle Zeitleisten weg und bleibt nur das Band eines Sollwerts, zählte der
    Titel weiter die weggefallenen Geräte. Er nennt jetzt die Sollwerte.
  - Befund 7 (build 311): `setTariff` setzt die gemerkte Auskunft zur Einheit zurück.
  - Befund 6, kein Fix: Der Hinweis „keine Kosten“ steht nur dort, wo sonst die Kostenzeile stünde, auch im Text zum
    Diagramm des Hausverbrauchs (der trägt die Kostenzeile ebenfalls). Die Annahme des Reviews, dort käme nie eine
    Kostenzeile, stimmte nicht; `check-kosten-zeitraum.php` hält es fest.
- **Code-Review der Builds 310 bis 312** (15.11.2026, zehn Befunde, die ersten fünf behoben in build 313):
  - Befund 1: Seit build 311 ging der Status nur vor, wenn seine Texte alle Einträge umfassten. Ein echter Status,
    dessen Darstellung noch Einträge einer früheren Variante trägt, fiel damit auf die Einträge zurück, und seine Farben
    kamen wieder nach dem Auftreten. Jetzt ist die feste Liste in diesem Fall „Einträge, dahinter die übrigen
    Statustexte“: Jeder Text, den die Beschriftung liefern kann, hat eine Stelle, beim Status um die alten Einträge
    versetzt. Verworfen: die gültige Variante im Backend an der Art der Darstellung festmachen. Welche Darstellungen
    Wertebereiche tragen, ist nicht dokumentiert, und der Mitschnitt kennt die Art nicht. Beide Fälle sind an keiner
    Anlage gefunden, im Test angenommen.
  - Befund 2: Stand der Raum nicht im Filter (gemeinsamer Alias, Etage mit einem Raum), nannte die Absage Namen, die nur
    im Raum eindeutig sind; `name=Vorlauf` hätte ein gleichnamiges Gerät aus einem anderen Raum mitgebracht. Sie nennt
    jetzt `room=` mit. „Selber Raum“ gilt dabei für alles, was sie nennt, auch die Zeitleisten; sonst bleibt „je Raum“.
  - Befund 3: Über `show_chart` blieb der Satz „Give a room or a name“, und der Raum führte in dieselbe Absage. Die
    Namen kommen jetzt auch dort; der alte Satz bleibt für Treffer aus mehreren Räumen (Kommaliste).
  - Befund 4: Ein Thermostat nur mit Sollwert stand in keiner der beiden Listen der Absage. Sein Sollwert käme als
    Zeitleiste, also steht er im zweiten Satz.
  - Befund 5: Der Titel „Timeline of %d setpoint(s)“ über Bändern aus mehreren Räumen nannte nur den ersten Raum
    (der Filter stammt vom ersten Aufruf). Er nennt jetzt die Kommaliste.
  - Liegen geblieben: 7 (Zeitleisten werden vor der Absage gelesen), 8 („selber Raum“ dreifach), 9 (Einheit des
    Strompreises in Modul und Bibliothek). 6 (README) und 10 (Testtitel) sind mit erledigt.

## Formular und Diagnose

- **Ausgabe von Selbsttest und Zustand** (build 243, B99): Beide Knöpfe gaben per `echo` ins Meldungsfenster aus, das
  bei der Durchsicht am 24.10.2026 zu schmal war (Zeilen umbrochen). Dazu „Thermostat Gast Thermostat Gästezimmer“ (Raum
  und Name ohne Grenze), „0.5“ im deutschen Text, „Gerät(e)“, und ohne Problem sagte der Selbsttest nichts zur Bilanz,
  „keine“ und „in Ordnung“ sahen gleich aus. Jetzt eigenes Fenster mit einer Zeile je Befund, „Name (Raum)“ wie die
  Fehler der Liste, Dezimalzeichen aus der Übersetzung, Einzahl und Mehrzahl als eigene Schlüssel, Schlusszeile zur
  Bilanz. Der Zustand bleibt der Text von `get_state` (für den Assistenten, mit Punkt und englischen Typen).
- Bereiche „Endpunkt und Zugänge“, „Räume“, „Geräte“, „Szenen“ und „Energiebilanz“ als
  `ExpansionPanel`, in „Endpunkt und Zugänge“ dazu drei Unterbereiche (`PanelClaude`, `PanelHA`, `PanelOther`);
  der Zustand aller steht im Attribut `ExpandedPanels` (`UITogglePanel`, Namen in `PANELS`).
- **Raum im Gerätedialog als Auswahl** (B75, Wunsch doctee 13.10.2026; Burkhard: „nur einen angelegten oder keinen“): Das
  Dialogfeld `Room` ist ein Select mit „-“ (Wert "") und den Räumen der Raumliste, sortiert. Die Konsole füllt die Felder
  des Dialogs mit den Werten der Zeile, nicht mit `value` aus dem Formular (Testbox 13.10.2026). Ein Wert, der nicht
  wörtlich in der Raumliste steht, bekommt deshalb einen eigenen Eintrag, ein Alias als „Bad_DG (Bad oben)“, ein fehlender
  Raum als „… (nicht in der Raumliste)“; ein Wert ohne Eintrag sperrt das Übernehmen. Fehlende Räume (auch als Alias nicht
  bekannt) nennt über der Liste das Label `RoomsMissing` (`missingRooms()`), gesperrt wird nichts. Ein neuer Raum braucht
  erst die Raumliste und Übernehmen. Verworfen: Textfeld plus Hilfsauswahl der benutzten Räume (zwei Felder, unsichtbare
  Spalte mit `"save": false`). Ladezeit des Dialogs am nuc 0,44 bis 0,52 s, gleich bei 1 und 6 sichtbaren Variablenauswahlen.
- Der Bearbeitungsdialog einer Geräte-Zeile entsteht je Typ über `UIDeviceForm`; sichtbare Spalten sind
  Textspalten mit dem Namen der Variable, die IDs stehen in unsichtbaren Spalten.
- „Geräte aus Alexa vorschlagen“ öffnet ein `PopupAlert` mit Haken und bearbeitbarem Raum je Vorschlag;
  „Ausgewählte freigeben“ speicherte bis build 265 direkt (`IPS_SetProperty`, `IPS_ApplyChanges`). Seit build 266 trägt
  es per `UpdateFormField` in die Listen `Devices` und `Rooms` des Formulars ein, gespeichert wird mit „Übernehmen“:
  Store-Richtlinie 13 (Properties gehören dem Anwender), Prüfung der Beta 19641 über den Store-MCP am 28.10.2026.
  Beim Füllen per `UpdateFormField` ergänzt die Konsole nichts aus der Property, deshalb gehen ganze Zeilen samt
  Beschriftung und `rowColor` hin (`listValues`). Eingetragenes merkt der Buffer `AlexaPending` bis zum Übernehmen oder
  neuen Öffnen des Formulars: Ein zweiter Vorschlag zählt es als freigegeben, sein Freigeben behält das erste. Der Test
  spielt das Übernehmen der Konsole nach (Spalten ohne `edit` fallen weg, Doku List). Ein Knopf in `popup.buttons`
  zeigt jede Ausgabe rot im Popup, außer sie beginnt mit `MESSAGE:`.
- **Raumvorschlag beim Alexa-Import** (`AlexaImport::proposeRooms`), nur wenn die Raumliste nichts
  weiß: erste Kategorie im eigenen Pfad (ohne Instanz und Variable), die ein Wort mit dem Alexa-Namen
  teilt, sonst ein Wort des Namens, das bei einem anderen Vorschlag Kategorie ist. Kategorien aus
  höchstens zwei Buchstaben sind die Etage; verschiedene Etagen in einem Raum ergeben je Etage einen
  Raum mit dem gemeinsamen Namen als Alias. Die neuen Räume liefert `propose()` in `rooms`, das Modul
  hält sie im Buffer `AlexaRooms` und legt sie beim Freigeben mit Etage und Alias an. Test `check-raumvorschlag.php` mit den Mitschnitten aus
  einer betreuten Anlage (anonymisiert) und vom nuc ohne Raumliste.
- Fehlerhafte Zeilen sind rot (`rowColor`), die Meldungen stehen oben im Formular.
- **Jede Auswahl trägt einen Wert aus ihren Einträgen.** Sonst lehnt die Konsole das Übernehmen ab („Aktueller Wert ""
  ist nicht verfügbar“). Die Auswahlen der Zugänge (`PairingAccess`, `AddressAccess`, `TokenAccess`) bekommen ohne
  benutzbaren Zugang den Eintrag „-“. Anlass loerdy im Forum (13.10.2026): Ein neuer Zugang hat bis zum Übernehmen kein
  Token, das Übernehmen scheiterte, und das Token entstand nie.
- **Bereich „Endpunkt und Zugänge“ für Einsteiger** (build 80, Burkhard 12.10.2026: „für einsteiger wirkt es
  kompliziert“): Die Zugangsliste (3 bis 5 Zeilen hoch, darüber mit Scrollbalken) zeigt Name, Nur abfragen, Standardraum und die
  Textspalte `Connection`
  (`connectionOf`: per OAuth angemeldet mit dem Namen aus `clientLabel`, Claude-App und Claude Code wie die Unterbereiche, sonst Name und Host, Adresse mit Token oder Token im Header; nur diese Spalte kommt in
  `values`, die Tokens nicht). Token und `InPath` sind unsichtbare Spalten mit `save: true`, bearbeitet im eigenen
  `form` der Liste (Doku List, Beispiel 1). Das Token steht dort nur als unsichtbares Feld. Bis build 266 bekam ein
  Zugang ohne Token in `ApplyChanges` eines (Property setzen, über einen einmaligen Timer erneut übernehmen, weil die
  Rust-Edition einen Selbstaufruf ablehnt, Blindtest 12.10.2026), und **Neues Token** leerte das Feld nur. Das
  verstößt gegen Store-Richtlinie 13 (Prüfung der Beta 19641 über den Store-MCP am 28.10.2026). Seit build 267 setzt
  `configurationForm()` ein frisches Token als Startwert (`add`) der Spalte, `onAdd` (`UIAccessAdded`) setzt danach
  per `UpdateFormField('Accesses', 'columns.<n>.add', …)` einen neuen, damit zwei neue Zeilen vor dem Übernehmen nicht
  dasselbe bekommen, und **Neues Token** (`UIGenerateToken`, mit Rückfrage) schreibt ein neues ins Feld. Gespeichert
  wird mit „Übernehmen“. Eine leer gespeicherte Zeile bleibt rot, bis der Anwender „Neues Token“ drückt. Der Startwert
  per `add`-Strategie `random-string` wäre sauberer, braucht aber 9.1 (verworfen 06.10.2026). Sichtbar wird ein Token
  erst auf Knopfdruck, und nur wo es
  gebraucht wird: **Token anzeigen** (`UIShowToken`, Auswahl `TokenAccess`) für Clients mit Header, **Adresse
  anzeigen** für Home Assistant; bei OAuth nie. Anlass (Burkhard 12.10.2026, build 81 bis 83): Im Kennwortfeld sah
  man das erzeugte Token nicht, als Textfeld stand es offen da, und gebraucht wird es fast nie.
  Darunter je Assistent ein aufklappbarer Unterbereich (Burkhard 12.10.2026: „das funktioniert“, verschachtelte
  ExpansionPanels): Claude-App mit Connect-Adresse, Auswahl `PairingAccess` direkt am Knopf Kopplungscode
  (vorausgewählt ein Zugang, an dem schon ein Claude-Connector hängt), Liste `OAuthClients` nur mit Einträgen und
  „✖ widerrufen“ als Spalte „Aktion“ (sonst als Aktion nicht zu erkennen, Spalten-`onClick` wählt laut Doku die Zeile aus, mit `confirm`), ohne Connect-Instanz nur `ClaudeNoConnect`, mit eingerichtetem, aber getrenntem Connect `ClaudeConnectDown` (`connectConfigured`; Anlass ein Verbindungsabbruch am nuc 12.10.2026); Home Assistant mit Auswahl `AddressAccess` (nur Zugänge mit
  `InPath`) und **Adresse anzeigen** (`UIShowAddress`, Token erst auf Knopfdruck; Adresse und Token stehen im Fenster
  `SecretPopup` in einem breiten Textfeld, `showSecret`: als Ausgabe eines Knopfs öffnete die Konsole eine Adresse im
  Browser, und ein Token passte nicht ins Meldungsfenster); andere Assistenten mit dem
  Endpunkt im Heimnetz (`HAGT_GetAddresses` nennt dieselben Adressen für Skripte und KI-Assistenten, das Token
  nur als `<token>`, Blindtest 12.10.2026; `localEndpoint`: erste private IPv4 aus `Sys_GetNetworkInfo`, Port 3777: laut Doku
  der feste Grundport; weitere Ports kommen nur über eigene WebServer-Instanzen, die bewusst nicht angezeigt werden,
  Burkhard 12.10.2026).

- **`HAGT_ExportConfiguration` und `HAGT_AddAccess`** (Review des Einrichtungsauftrags 22.10.2026, aus Sicht eines
  Agenten): Der Auftrag verlangte eine Sicherung „mit Tokens als <token>“ und die Prüfung, dass jeder Zugang ein Token
  hat, ohne es auszugeben. Beides ging nur über `IPS_GetProperty` oder `IPS_GetConfiguration`, und deren Antwort steht
  mit den Tokens in der curl-Ausgabe im Chat. Der Export liefert alle Properties, Listen als Liste, Tokens als
  `<token>`, ein leeres bleibt leer (daran sieht der Agent ein fehlendes). Schreibt der Agent die Liste Accesses aus dem
  Export zurück, ersetzt `<token>` die echten Tokens; deshalb `HAGT_AddAccess`, das an die gespeicherte Liste anhängt
  (seit build 267 gleich mit Token) und über den einmaligen Timer `ApplyTokens` übernimmt. Es schreibt die Property
  selbst, eine offene Frage zu Store-Richtlinie 13 (ein Skript kann nichts im Formular bestätigen). Verworfen: Filterbefehl im Auftrag (hängt an der Shell des
  Assistenten), `<token>` in `ApplyChanges` auf das alte Token zurückführen (das alte ist nach `IPS_SetProperty` nicht
  mehr lesbar, eine Kopie im Attribut wäre ein zweiter Speicher für Geheimnisse).
  Im selben Review: Rauchmelder ohne ReadOnly (das Feld gibt es bei `measurement` nicht, auch nicht im Dialog), Modul-ID
  und Speichern mit `IPS_SetProperty`/`IPS_ApplyChanges` im Auftrag, Schritt 3 gegliedert nach Aufnehmen, Nur abfragen,
  Nicht aufnehmen und Offene Frage; Schlösser, Tore und Alarmanlage auch nicht zum Abfragen.

- **Spalte „Werkzeugliste“** (Burkhard 12.10.2026: „Kann man dem Anwender signalisieren, ob sich die Werkzeugliste beim
  Speichern verändert hat?“): Holt ein Assistent `tools/list`, merkt sich das Modul im Attribut `ToolLists` je Zugang
  (SHA-256 des Tokens) den Fingerabdruck (`McpProtocol::toolsFingerprint`, ohne Datumsangaben, die Beschreibungen nennen das
  heutige Datum), ob mit Apps, und die Zeit; geschrieben nur bei Änderung oder nach 10 min. `toolListStatus` vergleicht
  beim Öffnen des Formulars mit der heutigen Liste. So sieht man auch, ob claude.ai die Liste nach `ttlMs` (5 min) selbst
  nachholt.
- **Was nicht geklappt hat und Protokoll** (Burkhard 12.10.2026): `DeviceIndex::problem()` und
  `SceneIndex::problem()` nennen die Art (`unknown_room`, `unknown_name`, `ambiguous`, `not_understood`, `left_out`,
  `not_confirmed`, `failed` …; ein fahrender Rollladen zählt nicht, `underway` in `runLevel`). `logged()` merkt
  Aufrufe eines Zugangs mit Problem im Attribut `Problems` (50, neueste zuerst angezeigt, Hinweis je Art aus
  `PROBLEM_HINTS`), abgewiesene Anmeldungen je Absender zehn Minuten zusammengefasst; Skriptfunktionen nicht.
  Kein Knopf „Als Alias übernehmen“: dann bräuchten alle Arten etwas Ähnliches (Burkhard). Das Protokoll
  (`LogEnabled`, standardmäßig aus, `LogLines` 5000) schreibt `writeLog()` unter einer Sperre nach
  `IPS_GetLogDir()/homeagent_<ID>.log`, gewechselt nach 24 h oder `LogLines` zur `.old.log`; Zustand im Buffer
  `LogState`, nach einem Neustart aus der Datei (gezählt, nicht mit `file()` eingelesen; Anzeige und Download nehmen je Datei höchstens `LOG_TAIL_BYTES` = 3 MB vom Ende, `logText`: vorher sprengte der Download mit 5000 vollen Zeilen die 64 MB der SymBox, Review 14.10.2026). Leere Felder fallen in der Zeile weg (`initialize` ohne Argumente). Bei `initialize` und `server/discover` steht der Client mit Name, Version und Fähigkeiten in der Zeile (`McpProtocol::clientLabel`, B63). Ein Werkzeugaufruf nach 2026-07-28 nennt Name und Version des Clients (`McpProtocol::callerOf`, drittes Argument von `$callTool`): Ein Chat in der Claude-App lief am 12.10.2026 über „claude-code“ ohne Apps, zu sehen war das vorher nur am `server/discover` Sekunden davor. Weist schon das Protokoll einen Werkzeugaufruf ab (unbekanntes Werkzeug, Kopfzeilen passen nicht), steht er mit Client, Status und Fehler als `tools/call` im Protokoll (13.10.2026: Die Karten meldeten „Tool call failed“, im Protokoll war nichts zu sehen). Zeilen ohne Anmeldung (abgewiesene Origin, Anmeldung, `oauth/authorize` und `oauth/token`) schreibt `writeAnonymousLog`: je Absender höchstens 10 in 10 Minuten, alle zusammen 100, beim Erreichen einmal ein Hinweis (Buffer `LogQuiet`); Abrufe der OAuth-Metadaten und erlaubte Origins kommen nicht hinein. Vorher ließen sich mit solchen Zeilen die echten aus beiden Dateien verdrängen (Review 14.10.2026). **Origin-Prüfung** (MCP, DNS-Rebinding, build 107): Eine `Origin` muss ohne Port auf einen eigenen Namen zeigen (`originAllowed`: IP-Adressen aus `Sys_GetNetworkInfo`, localhost, Rechnername auch mit `LOCAL_SUFFIXES`, Connect-Adresse; bis build 171 der Host der Anfrage, der bei DNS-Rebinding aber denselben fremden Namen trägt, Review 14.10.2026), sonst 403 vor der Anmeldung, kein Fehlversuch; die OAuth-Pfade sind ausgenommen. Gemessen am nuc 12.10.2026: Claude Code, Home Assistant und die Claude-App über claude.ai schicken keine `Origin`. Die Claude-App spricht seitdem 2026-07-28 (`server/discover`). Herunterladen über den Button-Parameter `download` (Data-URL, beide
  Dateien, die alte zuerst). Tokens, Adressen und Kopplungscodes übergibt kein Aufrufer.

