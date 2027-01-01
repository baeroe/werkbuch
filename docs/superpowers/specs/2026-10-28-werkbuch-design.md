# werkbuch: Fachkonzept und App-Design

Stand: 2026-11-08 · Status: freigegeben (die Änderungen vom 2026-10-31, vom 2026-11-02 (Phasen 5 und 6), vom 2026-11-03 (Phase 7), vom 2026-11-04 (Phasen 8 und 9), vom 2026-11-05 (Phase 10), vom 2026-11-06 (Phasen 11 und 12), vom 2026-11-07 (Phasen 13 und 14) und vom 2026-11-07 und 2026-11-08 (Phase 15) warten auf Rafaels Bestätigung, außer der bestätigten Status-Zuordnung aus Phase 4)

> **Änderungen vom 2027-01-01 (WEBU-345):** In einem Vorlagentitel (4.12) mit `{week}` ist `{year}` das Jahr dieser ISO-Woche, damit `KW {week} {year}` eine Woche nennt, die es gibt (am 2027-01-01 „KW 53 2026“). Ohne `{week}` bleibt `{year}` das Kalenderjahr. Weicht vom eingefrorenen Klickdummy ab.

> **Änderungen vom 2026-12-18 (Zu tun, Rückfragen, Klaus):** Von Rafael freigegeben am 2026-12-18. Eigene Spec: `docs/superpowers/specs/2026-12-18-zu-tun-und-klaus-design.md`. werkbuch wird reine Desktop-Anwendung (unter 768 px ein Overlay, keine Handy-Bedienung mehr; ersetzt „Responsiv“ und „1440 und 390 px“). Neu sind Rückfragen an Tickets (Buttons und/oder Eingabe, Geheimnisse als Projekt-Variable), „Zu tun“ als Dashboard und Startseite (auch `GET /api/v1/todo` und MCP), die Inbox wird zum Verlauf ohne Zähler, „Meine Items“ entfällt zugunsten von Views. Dazu kommen Klaus als Manager-Agent (Runde ohne Ticket, Betrieb und Backlog), Releases mit Freigabe per Rückfrage und ein Vorher/Nachher-Block im Rich Text. Die Umsetzung folgt in Epics, Abschnitt 3 der eigenen Spec.

> **Änderungen vom 2026-12-09 (WEBU-54):** Eine Person ändert ihre E-Mail-Adresse (4.2) selbst unter Persönliche Einstellungen → Sicherheit, mit neuer Adresse und aktuellem Passwort. Ein Link an die neue Adresse (eine Stunde gültig, nur angemeldet) übernimmt sie; die alte Adresse bekommt eine Mail, die anderen Sitzungen enden. Ohne Mailserver ändert sie weiter nur ein Org-Admin.

> **Änderungen vom 2026-12-09 (WEBU-199):** Eine sechste Automatisierung (4.13) „Kinder mit dem Epic aus dem Backlog holen“ (`children_from_backlog`, standardmäßig aus): geht ein Epic aus einem Backlog-Status in einen Status der Kategorie Unstarted oder Started, gehen seine nicht archivierten Kinder in einem Backlog-Status in den ersten Unstarted-Status des Workflows, den der Übergang erlaubt; ein Kind ohne einen solchen bleibt, das Epic wechselt trotzdem. Zurück ins Backlog oder gleich auf geschlossen nimmt sie nichts mit. Der Zug gehört dem Standard-Bot im Namen der Person und startet keinen Agenten.

> **Änderungen vom 2026-12-09 (WEBU-196):** Die Anzeige einer Liste (4.11) hat den Schalter „Blockierte ausblenden“ (`hide_blocked`, Standard aus): an, fehlen in jedem Layout samt den Zahlen der Liste und ihrer Gruppen die Items, die ein offener Blocker aufhält; Items, die nur selbst blockieren, bleiben. Eine View speichert ihn, der Filter `blocked` bleibt unverändert.

> **Änderungen vom 2026-12-03 (Agenten als Mitarbeiter, WEBU-110):** Eigene Spec: `docs/superpowers/specs/2026-12-03-agenten-als-mitarbeiter-design.md`, **noch nicht von Rafael freigegeben**. Sie ändert die Runner-Spec (`2026-11-23-runner-design.md`, 7.1–7.8, 10.3–10.5, 11.2): werkbuch weckt den Agenten zu wenigen Anlässen, er setzt Status, legt Tickets an und weist zu (in Grenzen je Workflow), ein Auftragstyp „Arbeit“ statt vier dazu „Review“, eine Beschreibung je Bot. werkbuch mergt weiter selbst, nur nach grüner CI und Review desselben Commits. Umgesetzt in den Kindern von WEBU-110 (WEBU-111 bis WEBU-123, Rulings A820–A833); mit dessen Merge gilt sie. Events und Kommentare, die über das Token eines Auftrags entstehen, nennen ihn (`meta.run_id`, `comments.run_id`). Wer von einer älteren Version aktualisiert, liest `docs/{en,de}/upgrading.md` (Tickets auf dem alten Status „Korrektur“, eigene Arbeitsregeln, laufende Epics).

> **Änderungen vom 2026-12-03 (WEBU-141):** Ein Work Item (4.8) lässt sich bis zu einem Tag zurückstellen (`deferred_until`): es bleibt in seinem Status, fehlt bis dahin in jeder Liste (4.11) samt ihren Zahlen und ist ab dem Tag (Kalender der Organisation) allein durch das Datum wieder da. Dialog mit „Bis“ und optionalem Grund (wird ein Kommentar), am Item „Zurückgestellt bis …“ mit „Ändern“ und „Aufheben“. Listen sagen „:count zurückgestellt“, „Anzeige → Zurückgestellte zeigen“ (`show_deferred` der Darstellung) blendet sie ein; Suche, Link, Relationen und Kinder zeigen sie immer. Am Stichtag um 08:00 erfährt es einmal der Assignee, ohne ihn oder bei einem Bot wer das Item anlegte (neue Benachrichtigung „Zurückstellung beendet“, 4.14, Inbox an, Mail aus); der Lauf leert das Feld. Solange zurückgestellt: kein Auto-Close (4.13), keine Due-Erinnerung. Schließen und Archivieren beenden es ohne Nachricht. „Kein Snooze“ der Inbox (4.14) bleibt: zurückgestellt wird das Item, nicht die Benachrichtigung (A817).

> **Änderungen vom 2026-12-03 (Release-Tickets, WEBU-100):** Von Rafael freigegeben am 2026-12-03. Eigene Spec: `docs/superpowers/specs/2026-12-03-release-tickets-design.md`. Je Projekt mit Repo zuschaltbar (Tags mit Mustern oder ein Release-Branch): werkbuch führt ein offenes Release-Ticket (Standard-Typ, Label „Release“), das über `relates` alle gemergten, noch nicht releasten Tickets nennt, und schließt es beim Release ab. Einstellung an `PUT projects/{project}/repository` (`release`), Entscheidungen ab A815.

> **Änderungen vom 2026-12-03 (WEBU-140):** Im Board (4.11) blendet man einzelne Spalten aus, etwa „Backlog“, ohne die Items aus der Liste zu filtern: das Auge im Kopf der Spalte, zurück über „Ausgeblendet“ am rechten Ende des Boards (Name und Zahl jeder ausgeblendeten Spalte). Eine ausgeblendete Spalte lädt nichts, nimmt keine Karte und die Tasten überspringen sie; die Zahl der Liste zählt ihre Items weiter. Teil der Darstellung als `hidden_groups` (Schlüssel der Gruppen): eingebaute Listen und Projekte merken es je Person im Browser, eine View speichert es für alle. Eine andere Gruppierung zeigt wieder alle Spalten (A813).

> **Änderungen vom 2026-12-01 (WEBU-98):** Eine Vorlage (4.12) kann den Status nennen, in dem ihr Item beginnt (`payload.state_id`, ohne ihn der Startstatus des Workflows): ein Zug vom Startstatus aus wie beim Anlegen, ein verbotener lässt den Lauf scheitern. Mit dem Agenten-Schritt `ready` und einem Bot als Assignee beginnt der Bot das Item sofort; wiederkehrende Agenten-Aufgaben laufen so von selbst (A809).

> **Änderungen vom 2026-11-28 (WEBU-73):** Automatisierungen (4.13) stellt man einmal für die Organisation ein, sie gelten für alle Projekte, auch später angelegte; es gibt keine Ausnahmen je Projekt. Ändern dürfen Org-Admins, lesen jedes Konto. Auto-Close zieht in den ersten Status der Kategorie Canceled des Workflows des jeweiligen Projekts; ein Workflow ohne einen solchen Status übergeht das Projekt. Vorhandene Einstellungen je Projekt werden zusammengelegt: an, wenn ein nicht archiviertes Projekt sie an hatte, die Tage als Maximum (A800). Eingestellt werden sie in den Einstellungen der Organisation unter „Automatisierungen“; der Abschnitt der Projekteinstellungen und der Hinweis zu Auto-Close beim Workflow-Wechsel entfallen (WEBU-76, A801).

> **Änderungen vom 2026-11-25 (WEBU-37):** Auf Rafaels Wunsch (2026-11-25) geändert; weicht vom eingefrorenen Klickdummy ab (A690):
> - **Aktivität am Item (4.10):** Das Kommentarfeld steht oben, direkt unter der Überschrift „Aktivität“ und ihrem Filter; die Zeitleiste zeigt die neuesten Einträge zuerst, in jedem Filter. „Mehr laden“ steht unter der Liste und holt ältere. Ein neuer Kommentar steht direkt unter dem Feld. Was live dazukommt, erscheint oben; liest jemand weiter unten, bleibt die gelesene Zeile stehen.

> **Änderungen vom 2026-11-23 (Runner und GitHub-Integration, WEBU-17):** Von Rafael abgenommen am 2026-11-23. Eigene Spec: `docs/superpowers/specs/2026-11-23-runner-design.md` (samt ihren „Änderungen vom 2026-11-24“), Plan `docs/superpowers/plans/2026-11-23-runner.md`, Rulings ab A472. Sie erweitert diese Spec um:
> - **Agenten (4.2):** Ein Bot mit eingeschalteter Agenten-Konfiguration (Runner-Pool, CLI, Modelle) arbeitet Items ab, die ihm zugewiesen sind, und beantwortet Erwähnungen in Kommentaren. Den Ablauf (Umsetzen → PR → CI → Review → Korrektur bzw. Konflikt → Merge) treibt werkbuch; der Agent setzt nie einen Status, weist nie zu und mergt nie (Run-Token mit harter Sperre).
> - **Runner:** ein Go-Daemon auf eigenen Maschinen (macOS, Linux), der Aufträge per Polling unter `/api/runner/*` abholt; installiert per `curl …/runner/install.sh` mit Einmal-Code, Binaries im Image, Selbst-Update.
> - **GitHub-App je Instanz:** Repo je Projekt (1:1), Installations-Tokens je Auftrag, Webhooks unter `/github/webhook`, Erkennung eines eigenmächtigen Merges.
> - **PR-Verknüpfung (4.8):** Pull Requests verknüpfen sich über Keys in Titel, Beschreibung und Branch-Namen mit Items; die Agenten-Schritte am Workflow (4.5) legen fest, welche Status sie setzen.
> - **Doku (10):** `docs/{en,de}/runner.md`, `github.md`, `concepts/agents.md`.

> **Änderungen vom 2026-11-18 (nach v0.2.0, WEBU-8, WEBU-11):** Von Rafael entschieden (bestätigt):
> - **Tabellen in jeder Stufe** (4.16): auch Kommentare und Beschreibungen haben Tabellen samt `/`-Menü und dem Menü der Tabelle (Reiter oben rechts, `alt+F10`). Überschriften und Checklisten bleiben ab der Beschreibung, Trennlinien im Wiki.

> **Änderungen vom 2026-11-17 (nach v0.1.0, WEBU-4):** Auf Rafaels Ticket hat Claude Folgendes entschieden; es erweitert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A468, A469):
> - **Wiki-Seiten als PDF** (4.15): jede Person, die eine Seite liest, lädt sie als PDF herunter, auf Wunsch mit allen Unterseiten in der Reihenfolge des Baums und einem Inhaltsverzeichnis (höchstens 100 Seiten). Das PDF zeigt den Text für den Leser (verborgene Verweise verborgen, Bilder eingebettet, nur des eigenen Projekts) und macht ein neunter Dienst des Stacks, Gotenberg, gehärtet im internen Netz (A468). REST antwortet einen Link, die Datei liegt auf einer Web-Route wie Anhänge (A469); ohne Gotenberg 503 `pdf_unavailable`, und der Knopf sagt warum.

> **Änderungen vom 2026-11-17 (nach v0.1.0, WEBU-6):** Auf Rafaels Wunsch erweitert; **wartet auf Rafaels Bestätigung** (A470):
> - **Platz einer Property** (4.7): jede Property steht entweder in der Seitenleiste des Items oder unter der Beschreibung, für alle Typen gleich; neue Rich-Text-Properties stehen unter der Beschreibung, alle anderen in der Seitenleiste.

> **Änderungen vom 2026-11-08 (Phase 15):** Beim Umsetzen von Phase 15 (Feinschliff) hat Claude als Controller Folgendes entschieden, teils auf Rafaels Antworten vom 2026-11-07 hin; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung**, außer wo „bestätigt“ steht (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A434 ff.). axe, Screenshots, Landingpage und Pages (A441, A443, A444) sind umgesetzt; offen sind nur die Pins der Images (Tasks 25, 25b).
> - **Anmeldung (7.5, bestätigt am 2026-11-07):** Neben der Drossel je Adresse und IP gilt ein Deckel je Konto über alle IPs: höchstens 50 Fehlversuche je Stunde. Er gilt nicht auf einem **bekannten Gerät** (ein Cookie, das jede erfolgreiche Anmeldung für ein Jahr setzt und das ein neues Passwort ungültig macht); auf einem neuen Gerät bleibt eine Anmeldung unter Angriff bis zu einer Stunde gesperrt. Ein Erfolg leert den Deckel, ein neues Passwort hebt ihn auf, „Passwort vergessen“ bleibt offen; die Meldung nennt die Wartezeit ab zwei Minuten in Minuten (A434).
> - **Zweiter Faktor (7.5):** höchstens 30 Versuche je Konto und Tag (Codes und Recovery-Codes zusammen) neben 5 je Minute; ein neues Passwort und `app:reset-two-factor` setzen den Tag zurück, der Satz verweist danach auf den Betreiber (A435).
> - **Mails der Anmeldung (8.1):** Link und Mail von „Passwort vergessen“ und die Einladung laufen auf einer eigenen Queue `mail`, die jeder Worker vor allen anderen nimmt; Sammelmails bleiben, wo sie waren (A437).
> - **Zeitstempel der Items (7.4):** `created_at` und `updated_at` eines Items sind immer gesetzt (NOT NULL, ohne Standardwert); Sortieren danach braucht keine Regel für leere Werte mehr (A440).
> - **Board (4.11):** Ist zwischen zwei Karten kein Rang mehr frei, verteilt der Server die Ränge des Projekts neu (Ordnung bleibt, kein Event je Item, keine Änderung von „Geändert“) und das Board setzt die Karte danach; „Hier ist kein Platz mehr“ bleibt nur, wenn die Nachbarn zu einem anderen Projekt gehören. Neu ist `POST /api/v1/projects/{project}/redistribute-ranks` (6.1, A448).
> - **Kinder eines Epics (4.8, 6.1):** `include=children` liefert höchstens 100 Kinder in manueller Ordnung; wie viele es gibt, sagt der Fortschritt; die Item-Seite lädt weitere seitenweise nach (A449).
> - **Sortierung (4.11):** Text- und Adress-Properties und Kennungen sortieren natürlich („Item 9“ vor „Item 10“, `A2` vor `A10`), auf dem Server und im Browser gleich (A450).
> - **Live-Updates (7.3):** Ein neues Projekt und ein Projekt, das öffentlich wird, erreichen auch Personen, die seinen Kanal noch nicht halten, nach der einen Sichtbarkeitsregel; ein privates neues Projekt sehen so nur Mitglieder und Org-Admins (A451).
> - **Tabellen im Editor (4.16):** Ein Menü an der Tabelle fügt Zeilen und Spalten ein und löscht sie und schaltet Kopfzeile und Kopfspalte; Zellen verbinden und teilen gibt es nicht. Wird ein Text als Markdown geschrieben, behält jede Tabelle Kopfzeile und Kopfspalte des vorigen Texts, solange sie erkennbar dieselbe ist (A454, A455).
> - **Doku (1, 10, 14, bestätigt am 2026-11-07):** `werkbuch.dev` ist registriert. Die Doku wird per GitHub Pages unter `https://werkbuch.dev` (Base `/`) veröffentlicht; die Pages-Einstellung setzt Rafael (A444). Screenshots zeigen in der deutschen Doku die deutsche Oberfläche mit den deutschen Demo-Daten, in der englischen die englische Oberfläche mit englischen Demo-Daten derselben Struktur (A443).

> **Änderungen vom 2026-11-07 (Phase 15):** Beim Umsetzen von Phase 15 (Feinschliff) hat Claude auf Rafaels Wunsch Folgendes entschieden; es ändert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A452 ff.):
> - **Erwähnte Items verknüpfen (4.13):** Eine fünfte Automatisierung `link_references` ist **standardmäßig an**, auch in bestehenden Projekten (ein Schlüssel ohne Zeile gilt mit diesem Standard; Ausschalten speichert eine Zeile). Nennt die Beschreibung, ein Rich-Text-Feld oder ein Kommentar eines Items ein anderes Item neu per `#`, entsteht eine Relation des eingebauten Typs „verwandt“ (`relates`); „neu“ heißt bei Beschreibung und Rich-Text-Feldern: in keinem von ihnen vorher (sie zählen zusammen), bei einem Kommentar: nicht im Kommentar vorher. Eine schon bestehende Relation (in einer der beiden Richtungen), ein Selbstverweis und Wiki-Seiten verknüpfen nichts, ein entfernter Verweis lässt die Relation stehen. Verknüpft wird nur, wenn die schreibende Person das Item mit dem Text bearbeiten darf (`item.edit`, wie eine Relation von Hand; ein Viewer, der kommentiert, verknüpft nichts) und das andere Item sieht; bei Vorlagen prüft ein Lauf von Hand die Person, die ihn startete, ein geplanter Lauf den Standard-Bot. Die Relation entsteht nach dem Speichern in einem Job, im Namen der schreibenden Person; die History nennt den Grund „Automatisierung: Erwähnte Items verknüpfen“ (A452, A453).
> - **Wiki-Seiten im Item (5.2, 4.15):** Das Item-Detail zeigt zwischen Relationen und Dateien den Abschnitt „Wiki-Seiten“ mit den Seiten, die das Item per `#`-Verweis nennen (nur die aktuelle Fassung, nur Seiten, die der Leser sieht); ohne solche Seite gibt es ihn nicht. Jede Zeile führt ins Wiki. Der Abschnitt lädt bei jeder Wiki-Änderung (`page.*`) neu (A456).

> **Änderungen vom 2026-11-07 (Phase 14):** Beim Umsetzen von Phase 14 (Docker) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A414 ff.):
> - **Dienste (8.1):** drei Queue-Dienste statt `queue`: `queue` (`default,live,notifications,bulk`), `queue-index` (`search,media`, genau einer) und `queue-webhooks`, wie die Daemons in DDEV; Reverb hängt das Volume nur lesend ein; MariaDB, Meilisearch und Reverb liegen in einem internen Netz ohne Port nach außen; nur `werkbuch` migriert und erzeugt die Schlüssel, alle anderen starten danach (A417, A418).
> - **nginx (8.1):** leitet nur `/app` (WebSocket) an Reverb weiter; die HTTP-API von Reverb (`/apps`) bleibt im Stack, weil der Server Reverb intern unter `http://reverb:6001` anspricht, und der Browser seine Live-Adresse aus `APP_URL` nimmt. Der Container schickt kein HSTS, das setzt der TLS-Proxy (A415, A419).
> - **Basis (8.1):** `serversideup/php` v5.0.4 (Debian trixie), weil sie zwei bekannte Lücken der v5.0.2 schließt und sonst nichts ändert; ein Sicherheits-Release geht der Zwei-Wochen-Regel vor (A414). Code root-owned und schreibgeschützt, Container als `www-data` mit `no-new-privileges` (A429).
> - **Speicher der Anhänge (4.16, 8.2):** v0.1.0 speichert Anhänge nur lokal im Daten-Volume; „S3-kompatibel per Env“ kommt nach v0.1.0 (A424).
> - **Standalone-Datei (8.1):** liefert `change-me` für Admin-Passwort, Datenbank-Passwort und Suchschlüssel und startet damit nicht; root von MariaDB hat dort kein Passwort, das jemand kennt (nichts im Log), der Notfallweg steht in der Backup-Doku (A423).
> - **Konfiguration (8.2):** `MEILISEARCH_KEY` ist Pflicht mit mindestens 16 Zeichen; dazu `DB_ROOT_PASSWORD`, `WERKBUCH_IMAGE` (Tag oder Digest pinnen), `APP_LOCALE` (Sprache der Organisation beim ersten Start), `REVERB_APP_KEY`/`REVERB_APP_SECRET` optional (sonst erzeugt und im Volume), `REVERB_PUBLIC_HOST`/`_PORT`/`_SCHEME` nur, wenn der Browser Reverb nicht unter `APP_URL` erreicht; `SESSION_SECURE_COOKIE` folgt dem Schema von `APP_URL`; `FILESYSTEM_DISK`/`AWS_*` (S3) erst nach v0.1.0 (A415, A416, A424).
> - **Qualität (9):** der Job `e2e` läuft weiter gegen `php artisan serve`; Erfolgskriterium 1 prüft ein Smoke gegen den echten Compose-Stack im Job `image` (je Architektur, nativ auf amd64 und arm64) und vor jedem Release; jede Action steht per Commit-SHA (A420, A421, A425).
> - **Doku (10):** dazu eine Seite „Betrieb“ (`operations`: Worker, ausgehende Verbindungen, Drosseln, Logs); das Update stoppt den Stack vor dem Start (`docker compose pull && docker compose down && docker compose up -d`), damit keine alten Worker gegen das neue Schema laufen (A431).

> **Änderungen vom 2026-11-07 (Phase 13):** Beim Umsetzen von Phase 13 (MCP) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A396 ff.):
> - **Werkzeugschnitt (6.2):** 29 Tools: je Ressource ein Lese- und ein Schreib-Tool, dazu `whoami`, `search` und `get-upload-url`. Organisation und die sechs Kataloge sind **ein** Paar `organization`/`manage-organization` (6.2 nennt sie als eine Ressource), Favoriten stehen bei den Projekten, Tokens (Liste, Widerruf) und Erwähnbare bei den Personen; `attachments`/`manage-attachments` kommen aus 4.16 dazu (Datei lesen, aus der Liste nehmen). Nicht über MCP: was nur die Sitzung darf (Tokens anlegen, Passwort, zweiter Faktor), die System-Seite und `GET /references`; Dateien nie als Argument (A397).
> - **Argumente (6.2):** `action`, die Platzhalter der REST-Route in `snake_case`, bei `GET`-Zwillingen deren Query (`filter` als Objekt, Listen als JSON-Listen) und `input` = der Body des REST-Zwillings mit demselben Schema; Texte werden wie über REST getrimmt (A398).
> - **Ergebnisse (6.2):** der Body der REST-Antwort ohne `links`, Rich Text nur als Markdown, leere Antworten `{done: true}`, `meta.path` = Pfad des Zwillings; MCP liest 25 je Seite (REST 100), Item- und Vorlagenlisten sind ohne Angabe schlank (A399).
> - **Nur Tokens an `/mcp` (6.2):** ein persönliches Token mit `mcp`, Lese-Tools dazu `read`, Schreib-Tools `write`; die Sitzung der Oberfläche erreicht `/mcp` nie (A401).
> - **Drossel (6.2, 8.2):** 300/min je gültigem Token (`MCP_RATE_LIMIT`), sonst je Adresse, ein eigenes Kontingent neben dem der API; Test-Ping, „erneut senden“ und Uploads zählen in denselben Kontingenten je Konto wie über REST (A402).
> - **Upload-URL (4.16, 6.2):** `get-upload-url` gibt eine signierte Adresse für `curl -F`, höchstens 15 Minuten und nie länger als das Token, mehrfach nutzbar; beim Hochladen gelten Token und Rechte erneut (A403).
> - **Suche (6.1, 6.2):** `types` ohne Art ist 422 statt „alle Arten“ (A404); `type_id`, `state_category`, `assignee_id` (`none` nur allein) und `label_id` engen die Item-Treffer ein, ein Key-Treffer zählt nur, wenn das Item die Filter erfüllt (A405).

> **Änderungen vom 2026-11-06 (Phase 12):** Beim Umsetzen von Phase 12 (REST vollständig und OpenAPI) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A384 ff.):
> - **Parameter der Listen im Dokument (6.1):** keine Community-Erweiterung für den Query Builder: die Regeln einer Liste (Filter, Sortierungen, Beziehungen) stehen einmal in ihrer `ListSpec` und speisen Abfrage und Dokument über eigene Scramble-Extensions (A384).
> - **Listen (6.1):** Feldfilter heißen `filter[<name>]`, Sortierung `sort`, Beziehungen `include`; die bisherigen eigenen Parameter (`type`, `user_id`, `unread_only`, `mentions_only`, `project` der Vorlagen) sind ersetzt und werden übergangen, Schalter für die ganze Liste (`include_archived`, `lean`) bleiben. Unbekannte Namen sind 422, ohne `sort` bleibt jede Liste in ihrer bisherigen Ordnung, ein Cursor gilt nur für seine Sortierung. Ein Filter auf etwas Unsichtbares ergibt eine leere Liste, auch bei den Vorlagen eines Projekts (`filter[project_id]`, bisher 404). In Listen gibt es `include` nur als `projects?include=members` (A386).
> - **Rate-Limit (6.1, 7.5, 8.2):** 600/min je gültigem Token (`API_RATE_LIMIT`), die Sitzung der Oberfläche 3000/min je Konto (`API_SESSION_RATE_LIMIT`), alles andere 600/min je Adresse; Routen-Drosseln (Uploads, Test-Ping, Testmail, Passwort) zählen je Konto zusätzlich; jede Antwort trägt `X-RateLimit-Limit` und `-Remaining` der API (außer einem 413 für einen zu großen Body, der vor der Drossel abgelehnt wird), welche Drossel griff, sagt `Retry-After` (A387).
> - **Body-Limit (6.1):** JSON-Bodies höchstens 8 MiB (ein Bild als Data-URL und Items mit mehreren Rich-Text-Werten passen), 413 `payload_too_large`; Uploads behalten `ATTACHMENTS_MAX_MB` (A388).
> - **Doku der API (6.1, 10):** `/api/docs` und `/api/openapi.json` sind öffentlich mit einer eigenen Drossel (30/min je Adresse); Stoplight Elements liegt in der App, ohne CDN, mit CSP; `info.version` ist die Version der API, nicht der App (A389).
> - **Stabilität (6.1):** keine ETags, kein `If-Match`, kein `Idempotency-Key` in v1; `/api/v1` ändert sich nur additiv, `reason` ist eine offene Liste (ein Client behandelt einen unbekannten Grund nach seinem Status); Brechendes wird `/api/v2` (A390).
> - **Zurückgeschickt pinnt nicht (6.1):** `PATCH /users/{user}` mit der geerbten Sprache oder Zeitzone ändert nichts, solange das Konto keine eigene hat (A391).
> - **Neue Lesepunkte (6.1):** `GET /me` (das eigene Konto samt Rechten der Org-Rolle, auch für Lese-Tokens und Bots), `GET /users/{user}`, `GET /<katalog>/{id}`; Einzel-GETs für Einladungen, Tokens, Mitglieder, Relationen und Benachrichtigungen gibt es nicht (A392).
> - **E-Mail-Adressen (4.2, 6.1):** Die E-Mail-Adresse einer Person sieht jedes aktive Konto der Organisation, auch Bots und Lese-Tokens, wie bisher in der Personenliste (A393).

> **Änderungen vom 2026-11-06 (Phase 11):** Beim Umsetzen von Phase 11 (Webhooks) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A361 ff.):
> - **Zustellung und Protokoll (6.3, 7.4):** Eine Zustellung (Ereignis × Webhook bzw. Ping) und ihre Versuche stehen in zwei Tabellen (`webhook_deliveries`, `webhook_attempts`); `X-Werkbuch-Delivery` ist die ID der Zustellung und bleibt über alle Versuche und „erneut senden“ gleich (A361).
> - **Die Payload bleibt (6.3):** Der Body entsteht einmal, Sekunden nach dem Ereignis, und geht bei jedem Versuch unverändert raus; `data` ist der Stand der Ressource in diesem Moment für einen Leser, `null`, wenn sie weg ist oder der Leser sie nicht sieht. Interne Merkmale eines Events (`meta`) gehen nie hinaus, Status stehen in `changes` nur als ID; ein Body über 1 MiB geht ohne `changes`, notfalls ohne `data` raus (A362).
> - **Nur für einen Bot (4.2, 6.3):** Ein Webhook mit Bot bekommt `bot.mentioned`/`bot.assigned` dieses Bots und `work_item.*`/`comment.*` der Items, die ihm zugewiesen sind (auch die Änderung, die es ihm wegnimmt), nur solange der Bot aktiv ist und das Projekt sieht, geprüft beim Versenden und vor jedem Versuch; Projekt-, Seiten- und Vorlagen-Ereignisse nie (A364).
> - **Wiederholungen (6.3):** Acht Versuche zu festen Zeiten nach dem ersten: sofort, 1 min, 6 min, 36 min, 2 h 36 min, 8 h 36 min, 20 h 36 min, 24 h; ein Absturz zwischen Senden und Protokoll kann einen Versuch mit derselben Delivery-ID doppelt schicken, die Reihenfolge der Zustellungen ist nicht garantiert (A365).
> - **Abschalten (4.14, 6.3):** Abgeschaltet wird beim ersten gescheiterten geplanten Versuch, der 24 Stunden nach dem ersten Fehlschlag seit dem letzten Erfolg liegt; jede aktive Person mit Org-Rolle Admin bekommt „Webhook abgeschaltet“ (Mail standardmäßig aus). Test-Ping und „erneut senden“ zählen dafür nicht, ihr Erfolg setzt die Fehlschläge zurück; Wiederaktivieren holt nichts nach (A366).
> - **Test-Ping und „erneut senden“ (6.1, 6.3):** Beide senden in der Anfrage (bis etwa 10 s plus die Auflösung des Namens), antworten mit dem Versuch, auch einem gescheiterten, gehen auch an einen abgeschalteten Webhook und sind auf sechs je Minute und Konto begrenzt; „erneut senden“ schickt denselben Body mit derselben Delivery-ID, nie an einem Bot vorbei, der das Projekt nicht mehr sieht (A367).
> - **Projekt-Webhooks (4.4, 6.3):** Sie gehen mit ihrem Projekt; Ereignisse eines Projekts in Löschung erreichen keinen Projekt-Webhook, `project.deleted` bekommen nur Webhooks der Organisation (A370).
> - **`bot.assigned` (4.2):** entsteht, wenn jemand anderes einem Bot ein Item zuweist (Anlegen, Ändern, Mehrfachbearbeitung, Vorlage); ein Bot, der sich selbst zuweist, bekommt keins (A371).
> - **Link-local und Metadaten bleiben gesperrt (6.3, 8.2):** `WEBHOOKS_ALLOW_PRIVATE=true` erlaubt nur private Netze, CGNAT, Unique Local und Loopback, aber nie Link-local (`169.254.0.0/16` samt `169.254.169.254`, `fe80::/10`), die Metadaten-Adressen `fd00:ec2::254` und `100.100.100.200`, `0.0.0.0/8`, Multicast und `240.0.0.0/4`; Webhooks gehen nie über einen ausgehenden Proxy (A368, A378).
> - **Nächtliche Automatisierungen gehen an Webhooks (4.13, 6.3):** Still sind Auto-Close und Auto-Archiv nur für Benachrichtigungen; Webhooks bekommen jede dieser Änderungen (A379).

> **Änderungen vom 2026-11-05 (Phase 10):** Beim Umsetzen von Phase 10 (Vorlagen, Zeitpläne, Automatisierungen) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A335 ff.):
> - **Vorlagen speichern ausdrücklich (4.12):** Der Vorlagen-Editor speichert nur auf „Speichern“ bzw. ⌘⏎, ohne Autosave und ohne Versionen; bearbeiten zwei Personen dieselbe Vorlage, gewinnt die letzte Speicherung. Wer mit Ungespeichertem geht, wird gefragt (A336).
> - **Bilder beim Anwenden (4.12, 4.16):** Bilder und Dateien, die einer Vorlage gehören, werden bei jedem Anwenden kopiert; jedes Item hat seine eigene Kopie, eine Datei der Vorlage steht im Text des Items, nie in seiner Dateiliste. Kopien eines Items, das nicht angelegt werden konnte, räumt das stündliche Aufräumen nach 24 Stunden ab (A337).
> - **„Jetzt ausführen“ zählt nicht zum Zeitplan (4.12):** Ein Lauf von Hand legt das Item als Standard-Bot an und steht im Protokoll mit der Person, die gedrückt hat, ändert aber weder die Zahl der Läufe noch den nächsten Termin; „endet nach N Läufen“ zählt nur Läufe nach Zeitplan, gescheiterte eingeschlossen. Ein gescheiterter Lauf von Hand antwortet trotzdem mit dem protokollierten Lauf (A338, A350).
> - **Nichts rückwirkend (4.12):** Ein Zeitplan zählt ab dem Moment, in dem er gespeichert wurde. Eine neue Vorlage mit Beginn in der Vergangenheit legt nichts für die Vergangenheit an; Speichern eines geänderten Zeitplans, Fortsetzen nach einer Pause, Wiederherstellen eines archivierten Projekts und ein Wechsel der Zeitzone der Organisation beginnen ihn neu, ohne etwas nachzuholen, was vorher fällig war (A339).
> - **Veraltete Vorlagen (4.12):** Ein Lauf lässt gelöschte Labels und Werte von Properties, die der Typ nicht mehr hat, still weg; er scheitert, wenn etwas Nötiges fehlt (Assignee ohne Zugang, Typ ausgeschaltet oder archiviert, Pflicht-Property ohne Wert, archivierte Option, Eltern-Item weg oder kein Epic, Titel zu lang), mit dem Grund in der Sprache der Organisation (A340). Speichern behält, was die Vorlage schon trägt (archivierte Option, ausgetretener Assignee), und lässt gelöschte Labels und Werte weggefallener Properties fallen, damit eine veraltete Vorlage speicherbar bleibt, auch zum Pausieren (A356).
> - **Auslöser werden nicht benachrichtigt (4.13, 4.14):** „Assignee beim Start“ und „Eltern schließen“ handeln als Standard-Bot im Namen der Person, deren Statuswechsel sie auslöste; diese Person bekommt darüber keine Benachrichtigung, ebenso wenig wer „Jetzt ausführen“ drückt (A342).
> - **Auto-Close zählt Kommentare (4.13):** „Nicht geändert seit N Tagen“ heißt: weder das Item geändert noch kommentiert; ein Item mit laufender Diskussion wird nicht geschlossen. Der Kommentar von Auto-Close steht in der Sprache der Organisation; ein nicht erlaubter Übergang überspringt das Item ohne Kommentar (A344).
> - **Nächtliche Automatisierungen sind still (4.13, 4.14):** Auto-Archiv und Auto-Close (Statuswechsel und Kommentar, auch ein Eltern-Item, das der Statuswechsel über „Eltern schließen“ schließt) benachrichtigen niemanden; die History des Items zeigt beides (A357, wie A294 beim Workflow-Wechsel).
> - **Auto-Close folgt dem Workflow (4.5, 4.13):** Wechselt der Workflow eines Projekts oder verliert der Auto-Close-Status seine Kategorie Canceled, nimmt Auto-Close den zugeordneten Canceled-Status, sonst den ersten Canceled-Status des Workflows, sonst wird es ausgeschaltet; der Dialog „Workflow wechseln“ sagt es vorher (A345).
> - **Mail für fehlgeschlagene Vorlagen (4.14):** Die Art „Vorlage fehlgeschlagen“ geht an den Lead des Projekts und an die Person, die die Vorlage angelegt hat, per Mail standardmäßig aus; Mails sammeln sich je Person und Vorlage (5 Minuten wie bei Items), der Betreff nennt Projektkennung und Vorlage, der Link führt zur Vorlage (A348).

> **Änderungen vom 2026-11-04 (Phase 9):** Beim Umsetzen von Phase 9 (Wiki) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A306 ff.):
> - **Seiten benachrichtigen nicht (4.14, 4.15):** Wiki-Seiten erzeugen keine Benachrichtigungen, auch nicht für eine Person, die in einer Seite erwähnt wird, und kein `bot.mentioned`; die Erwähnung bleibt im Text stehen. Seiten haben keine Beobachter (A313).
> - **„Fremd“ und „Meine Fassung übernehmen“ (4.15):** Eine Fassung gilt als fremd, wenn ein anderes Konto sie gespeichert hat. „Meine Fassung übernehmen“ sichert die andere Fassung immer als Version, auch wenn sie von derselben Person stammt (zweites Fenster); das Banner sagt dann, dass die Änderung aus einem anderen Fenster kam (A307).
> - **Speichern ohne Basis über REST (4.15, 6.1):** Die Versionsnummer, auf der eine Änderung beruht (`base_version`), ist über die API freiwillig; ohne sie gewinnt die letzte Speicherung, eine Fassung eines anderen Kontos wird aber vorher als Version gesichert. Die Oberfläche schickt sie immer. Eine Speicherung, die nichts ändert, ist nie ein Konflikt (A308, A327).
> - **Version nach der Pause (4.15):** Die Version „nach 10 Minuten Bearbeitungspause“ entsteht, wenn danach wieder gespeichert wird: gesichert wird der Stand, der geruht hat, nicht durch einen Hintergrund-Job (A309). Wiederherstellen sichert den Stand davor immer und erzeugt auch dann eine neue Version, wenn die wiederhergestellte dem aktuellen Stand gleicht (A328).
> - **Wiederherstellen ohne Emoji (4.15, 7.4):** Versionen speichern Titel, Inhalt, Autor und Zeit, nicht das Emoji; Wiederherstellen übernimmt Titel und Inhalt, das Emoji der Seite bleibt. Erwähnungen und Verweise der Version bleiben, ein Bild, das es nicht mehr gibt, fällt heraus (A323).
> - **Versionen beim Aufräumen (4.16):** Ein Bild, das nur noch eine Version einer Seite zeigt, gilt als benutzt und bleibt, bis die Seite gelöscht wird (A314).
> - **Archivierte Projekte (4.4, 4.15):** Das Wiki eines archivierten Projekts ist schreibgeschützt: lesen und suchen ja, anlegen, speichern, verschieben, löschen und wiederherstellen nein (409); ungespeicherter Text bleibt zum Kopieren stehen (A312).
> - **Titel (4.15):** Seitentitel haben höchstens 200 Zeichen (Items 255), das Emoji ist ein einzelnes Emoji (A319).
> - **Verschieben (4.15):** Verschieben ändert weder Inhalt noch Versionsnummer und macht keinen Konflikt mit jemandem, der die Seite gerade bearbeitet (A311).
> - **Löschen als ein Ereignis (4.15, 6.3):** Das Löschen einer Seite mit Unterseiten ist ein Ereignis `page.deleted` für die oberste Seite, das alle gelöschten Seiten nennt, nicht eins je Seite (A310); `page.updated` nennt Titel, Emoji und Versionsnummer, nie den Inhalt (A306).
> - **Baum und Versionen in der API (6.1):** Der Baum eines Projekts kommt ganz und ohne Inhalt, die Versionsliste blättert ohne Inhalt; den Text liefert die einzelne Seite bzw. Version (A315).

> **Änderungen vom 2026-11-04 (Phase 8):** Beim Umsetzen von Phase 8 (Benachrichtigungen, Mail, Live-Updates) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A267 ff.):
> - **Ein Eintrag je Person und Ereignis (4.14):** Treffen mehrere Ereignisse auf eine Person zu (in einem Kommentar zu einem beobachteten Item erwähnt), entsteht eine Benachrichtigung der stärksten Art: erwähnt, zugewiesen, Kommentar, Statuswechsel, sonstige Änderungen, fällig, neues Item. Sind für die stärkste Art Inbox und Mail aus, gilt die nächste (A267).
> - **Zuweisung (4.14):** „Zugewiesen“ bekommt nur die neue zuständige Person; andere Beobachter und der Lead erfahren die Zuweisung als sonstige Änderung (Feld „Assignee“). Wer Zuweisungen ganz abschaltet, erfährt von der eigenen nichts (A268).
> - **Lead und Abmeldung (4.10, 4.14):** Der Lead zählt als Beobachter jedes Items seines Projekts, außer er hat das Item abbestellt; „Neues Item im Projekt“ bekommt nur er. Wer ein Item abbestellt hat, erfährt davon nur noch über Erwähnung und Zuweisung (A269, A113).
> - **Ohne Benachrichtigung (4.14):** Archivieren, Wiederherstellen und Löschen eines Items, Beobachten, Reaktionen, gelöschte Kommentare und die manuelle Reihenfolge benachrichtigen niemanden; ein bearbeiteter Kommentar nur neu Erwähnte. Ebenso die Statuswechsel, die ein Workflow-Wechsel oder ein entfernter Status auslöst (A270, A294).
> - **Erinnerungen (4.14):** um 08:00 in der Zeitzone der Person (Profil, sonst Organisation), fällig und überfällig nach ihrem eigenen Kalender, täglich, solange das Item offen ist, nicht für archivierte Items und Items archivierter Projekte; die Mail fasst alle Erinnerungen eines Tages in einer Mail zusammen (A275).
> - **Aufräumen (4.14, 7.2):** stündlich statt täglich um 03:00 Org-Zeit; gelesene Benachrichtigungen und gesendete Sammelmails nach 90 Tagen (A276).
> - **Inbox ohne Events (4.14, 7.4):** Lesen, Ungelesen-Markieren und Löschen von Benachrichtigungen und das Ändern der Benachrichtigungseinstellungen schreiben keine Events und keine History; andere Tabs derselben Person erfahren es trotzdem live (A277).
> - **„Alle als gelesen“ (4.14):** achtet den Filter „Erwähnungen“: mit dem Filter werden nur die Erwähnungen gelesen (A291).
> - **Queue `live` (7.2):** neue Queue für Live-Updates, Reihenfolge `default`, `live`, `notifications`, `webhooks`, `search`, `media`, `bulk` (A278).
> - **Live-Nachrichten nur mit IDs (7.2):** Eine Live-Nachricht nennt nur IDs und die Art der Änderung, nie Titel, Texte oder Werte; der Browser lädt über die API nach, die das Leserecht prüft (A279).
> - **Kanäle (7.2):** `user.{id}` ist ein Presence-Kanal (statt privat), damit Reverb Verbindungen einer Person trennen kann; er meldet auch das eigene Beobachten, eine neue Mitgliedschaft und eine neue Org-Rolle. `project.{id}` trägt Items und Projekte, `work-item.{id}` Kommentare und Reaktionen. Kataloge, Konten, Views und Favoriten haben in v1 keine Live-Updates (A280).
> - **Trennen bei Zugriffsverlust (7.2):** Wird eine Person aus einem Projekt entfernt, ein Projekt privat, eine Person von Org-Admin zu Member herabgestuft oder deaktiviert, trennt werkbuch ihre Live-Verbindungen; beim Wiederverbinden wird jeder Kanal neu autorisiert, ein verlorener abgelehnt (A281).

> **Änderungen vom 2026-11-03 (Phase 7):** Beim Umsetzen von Phase 7 (Editor, Kommentare, Anhänge) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A227 ff.):
> - **Archivierte Items (4.8, 4.10):** An archivierten Items und in archivierten Projekten lassen sich keine Kommentare schreiben, bearbeiten oder löschen und keine Reaktionen setzen (409); Beobachten bleibt erlaubt (A240).
> - **Fremde Kommentare (4.3, 4.10):** löschen Projekt-Admins und Org-Admins; bearbeiten darf einen Kommentar nur, wer ihn geschrieben hat (A241).
> - **Bilder im Text (4.3, 4.16):** Bilder und Dateien in Texte hochladen darf, wer kommentieren darf, also auch Viewer und Außenstehende öffentlicher Projekte; die Dateiliste eines Items braucht das Recht, das Item zu ändern (A234).
> - **Uploads im Text (4.16):** Ein Bild oder eine Datei im Text gehört bis zum Speichern des Texts niemandem, auch in einem Text, den es schon gibt; beim Speichern übernimmt der Text nur eigene Uploads desselben Projekts. Bilder und Dateien im Text löscht niemand einzeln (409), sie gehen mit ihrem Text oder über das Aufräumen (A232, A238). Ein Text darf das Bild eines anderen Texts desselben Projekts zeigen (kopiert); wird dessen Text gelöscht, geht das Bild an den Text über, der es noch zeigt (A233, A261). Der Browser löscht keine Uploads verworfener Entwürfe, das macht der Job nach 24 Stunden (A264).
> - **Verborgene Verweise in Markdown (4.16):** Ein Verweis auf ein Item, das der Leser nicht sieht, steht in Markdown als `[hidden](item:<ulid>)`, ohne Key und Titel; zurückgeschrieben bleibt er ein Verweis, wenn er schon im Text stand. Gespeichert wird von einem Verweis nur die ID (A229).
> - **Gelöschte Kommentare (4.10):** `comment.deleted` trägt keinen Text. Die History zeigt den Text eines gelöschten Kommentars auch nicht über frühere Bearbeitungen; im Event-Protokoll bleibt er (A228).
> - **`bot.mentioned` (4.2, 6.3):** entsteht schon in Phase 7 als Event, wenn ein Bot in Beschreibung, Rich-Text-Property oder Kommentar neu erwähnt wird; zugestellt wird es mit den Webhooks in Phase 11 (A243). Wer sich selbst erwähnt, gilt nicht als erwähnt (A259).
> - **Vorschaubilder (4.16):** nur für PNG, JPEG und WebP; GIF behält seine Animation, AVIF erscheint ohne Vorschau (A237).
> - **Reaktionen (4.10, 6.1):** `PUT …/reactions` setzt die eigene Reaktion, `DELETE …/reactions` nimmt sie zurück, beides wiederholbar; ein Emoji mit Hautton ist ein eigenes Emoji (A242).
> - **Erwähnungen in Properties (4.14):** Auch eine Erwähnung in einer Rich-Text-Property lässt beobachten und zählt als neue Erwähnung (A244).

> **Änderungen vom 2026-11-02 (Phase 6):** Beim Umsetzen von Phase 6 (Suche und Suchtreffer in der Befehlspalette) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A199 ff.):
> - **Views in der Suche (4.17):** Die Suche findet auch Views über ihren Namen (jedes Wort, ohne Rücksicht auf Groß- und Kleinschreibung und Akzente). Views stehen nicht im Suchindex, sie kommen direkt aus der Datenbank; Wiki-Seiten bekommen mit Phase 9 einen Index (A204).
> - **Personen-Treffer nur für Org-Admins (4.17):** Die Palette zeigt Personen und Bots nur Org-Admins, weil ein Treffer in die Einstellungen Personen bzw. Bots führt, die nur sie öffnen; über REST findet jedes Konto aktive Personen und Bots wie in der Liste der Konten (A205).
> - **Archiv in der Suche wie in Listen (4.17):** Ohne `include_archived` findet die Suche weder archivierte Items noch Items und Projekte archivierter Projekte; die Palette sucht immer so (A201, wie A163).
> - **Key-Sprung (4.17):** Ein Key springt auch über eine frühere Kennung des Projekts (`WEB-47` nach der Umbenennung in SITE) und auch zu einem archivierten Item; ein Key, dessen Item die Person nicht sieht, antwortet genau wie ein unbekannter (A202).
> - **Relationen (4.9, 4.17):** Das Ziel einer neuen Relation sucht der Dialog über dieselbe Suche (Key, Titel, Beschreibung, Key-Sprung); bevor jemand tippt, schlägt er nichts vor (A214).
> - **Suche ohne Meilisearch (4.17, 5.1):** Antwortet Meilisearch nicht, sagt die Suche das (503 `search_unavailable`, in der Palette mit „Erneut versuchen“) statt leere Treffer zu zeigen; ein getippter Key springt trotzdem (A210).

> **Änderungen vom 2026-11-02 (Phase 5):** Beim Umsetzen von Phase 5 (Views, Filter-Engine, Listen-Layouts) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A159 ff.):
> - **Zwei neue Filterfelder (4.11):** „Ist ein Epic“ (`epic`, Typ mit Häkchen „Epic“) und „Beobachtet“ (`subscribed`, der Leser beobachtet das Item). „Beobachtet“ ist damit eine normale Liste und lässt sich als View speichern (A164, A184).
> - **Texte ohne Akzente (4.11):** „enthält“ und „ist“ bei Titel, Text- und Adress-Properties ignorieren Groß- und Kleinschreibung **und** Akzente („uber“ findet „Über“); der Klickdummy ignorierte nur die Schreibung (A167).
> - **Gelöschte Property in einer View (4.7, 4.11):** Eine gespeicherte View, deren Bedingung eine inzwischen gelöschte Property nennt, lädt weiter; die Bedingung trifft nichts und zeigt sich als „Unbekanntes Feld“, bis jemand sie entfernt (A160).
> - **Archivierte Projekte im Filter (4.4, 4.11):** Items archivierter Projekte bleiben aus Views draußen, außer eine Bedingung „Projekt ist …“ nennt das Projekt: Die Liste eines archivierten Projekts zeigt seine offenen Items, schreibgeschützt (A163). Projektkarten zählen archivierte Items in offenem Status nicht als offen; die Frage aus Phase 4 („Archivierte Items bei der Status-Zuordnung“) bleibt offen.
> - **Gruppen einzeln (4.11 Leistung):** Listen und Tabellen laden die Items einer Gruppe erst, wenn ihr Kopf zu sehen und sie aufgeklappt ist; Board-Spalten sofort. Die Zahl je Gruppe kommt vom Server (A170).
> - **Lese-POSTs (6.1):** Abfragen mit einem Filter im Body (`POST /api/v1/work-items/query`, `…/groups`, `…/counts`) sind Lesezugriffe; ein Token mit nur `read` darf sie (A172).
> - **Zahlen „bei N Items“ (4.7):** zählen nur Items, die der Leser sieht; Org-Admins, die Kataloge verwalten, sehen alle (A175).
> - **Rang im Board (4.11):** Ist zwischen zwei Karten kein Platz mehr (der Rang würde länger als 128 Zeichen), bleibt die Karte, wo sie war, und ein Hinweis sagt es; werkbuch verteilt die Ränge noch nicht neu (A180, Phase 15). Die Reihenfolge in einer Spalte folgt der Sortierung der View; eine eigene Reihenfolge per Ziehen geht nur mit der Sortierung „Manuell“.
> - **Views ohne Konfliktwarnung (4.11):** Speichern zwei Personen dieselbe View gleichzeitig, gewinnt die zweite ganz; anders als bei Beschreibungen gibt es keine Warnung (A185).
> - **Timeline (4.11):** sortiert immer nach Start-Date, egal welche Sortierung die View hat; Gruppierung und Sortierung der View gelten in den anderen Layouts weiter (A177).
> - **Sortierung nach Properties (4.11):** auch nach Adress-Properties (URL), wie nach Text (A168).

> **Änderungen vom 2026-10-31 (Phase 4):** Beim Umsetzen von Phase 4 (Work Items, Relationen, History) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec. Begründung und „Falls falsch“ stehen in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A101 ff.
> - **Status-Zuordnung synchron (4.5), bestätigt von Rafael am 2026-10-31:** Das Umschreiben der Items beim Entfernen eines Status oder beim Wechsel des Workflows läuft sofort in derselben Transaktion wie die Änderung, nicht als Job; 4.5 ist angepasst. Ein Job ließe ein Fenster, in dem Items Status des alten Workflows tragen.
>
> Die folgenden Punkte **warten auf Rafaels Bestätigung:**
> - **Beschreibung ohne Version (4.8):** Die Konfliktwarnung greift, wenn der Client die Version mitschickt, von der er ausging (die Oberfläche tut das immer). Eine Änderung über die API ohne Version überschreibt: zuletzt gewinnt.
> - **Rich Text in der API (4.16, 6.1):** Die Beschreibung kommt in `description` (Markdown) und `description_json` (Tiptap-JSON) und lässt sich in einer der beiden Formen schreiben, nicht in beiden. Rich-Text-Properties stehen in `values` als JSON und in `values_markdown` als Markdown.
> - **Verborgene Blocker (4.9):** „blockiert“ und „blockiert andere“ zählen auch Blocker, die der Leser nicht sehen darf; der Hinweis nennt sie nicht.
> - **Beobachten (4.10):** Bots beobachten keine Items (403). Im archivierten Projekt und an archivierten Items darf man beobachten und abbestellen; das Beobachten ist persönlich, nicht Projektinhalt.
> - **Löschen (4.8):** Ein gelöschtes Item hinterlässt bei seinen Kindern („Eltern-Item gelöscht“) und bei den Items am anderen Ende seiner Relationen einen Eintrag in der History; seine eigenen Events bleiben.
> - **Prioritäten (4.8):** heißen in beiden Sprachen Urgent, High, Medium, Low, None. Ob sie auf Deutsch übersetzt werden sollen, bleibt offen.
> - **Zuordnung streng (4.5):** Eine Zuordnung für einen Status, der bleibt oder den es im alten Workflow nicht gibt, ist ein Fehler (422), statt still übergangen zu werden.
> - **Archivierte Items bei der Status-Zuordnung (4.5, 4.8):** Die Zuordnung schreibt auch archivierte Items um, auch in einen offenen Status; sie bleiben archiviert. Die Alternative wäre, für einen geschlossenen Status mit archivierten Items nur geschlossene Ziele zuzulassen.
> - **Archiviertes Ziel einer Relation (4.8, 4.9):** Eine Relation lässt sich auf ein archiviertes Item (auch in einem archivierten Projekt) setzen; das Item, an dem man arbeitet, muss änderbar sein. Entfernen braucht ein änderbares Ende.
> - **Optionen entfernen (4.7):** Eine gespeicherte Option lässt sich in der Oberfläche entfernen; benutzte archiviert werkbuch dabei, unbenutzte löscht es.
> - **Mehrdeutige Zahlen (4.7):** Eine Zahl wie „1.500“ oder „1,500“ (ein Trenner, genau drei Ziffern danach) wird nicht still gelesen, sondern mit einem Hinweis auf beide Lesarten abgelehnt.
> - **Anlegen in einem anderen Status (4.8):** Ein Item, das gleich in einem anderen Status als dem Startstatus entsteht, steht in der History als „angelegt“ und danach als Statuswechsel (P32).
> - **Abbestellen (4.10):** Wer ein Item abbestellt, bleibt abgemeldet, bis ihm das Item wieder zugewiesen wird; andere Änderungen melden ihn nicht wieder an (A113).
> - **Zahlen (4.7):** Zahl-Properties nehmen Beträge unter 10²⁰ (20 Stellen vor dem Komma, A152); größere sind ein Fehler am Feld.
> - **Eingefügter Rich Text (4.16):** Seltsame Werte aus eingefügtem HTML (Start einer Liste, Zellspannen und -breiten, Sprache eines Code-Blocks) nehmen still ihren Standard, statt die ganze Beschreibung abzulehnen (A150).
> - **Sprache der API (6.1):** Meldungen der REST-API kommen in der Sprache des Kontos, sonst in der Standardsprache der Organisation (A151).
> - **Ungespeicherter Text (4.8):** Wird das Item archiviert oder fällt das Recht weg, während Text in der Beschreibung ungespeichert ist, bleibt er schreibgeschützt zum Kopieren stehen (A154).

> **Änderungen vom 2026-10-31 (Phase 3):** Beim Umsetzen von Phase 3 (Workflows, Typen, Properties, Kataloge) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A56 ff.):
> - **Namen (4.5–4.9):** Namen von Workflows, Typen, Labels, Relationstypen und Resolutions und die Schlüssel der Properties sind je Katalog eindeutig, ohne Rücksicht auf Groß- und Kleinschreibung (und auf Akzente: „Über“ und „Uber“ gelten als gleich). Längen: Name 60, Status 40, Beschreibung 2000, Hilfetext 500, Option 60 Zeichen; höchstens 30 Status je Workflow und 100 Optionen je Dropdown.
> - **Mitgelieferter Katalog (4.5–4.9):** Beschreibungen, das Label der Property „Aufwand (h)“ und die Relationstypen entstehen in der Sprache der Organisation; die Namen der Status, Typen und Resolutions sind in beiden Sprachen englisch (Backlog, Task, Done …), wie in der Spec.
> - **Typ-Icons (4.6):** Ein Typ wählt sein Icon aus einer festen Liste von 20 Lucide-Icons, nicht aus allen.
> - **Standardwerte (4.7):** Personenauswahl und Rich Text haben keinen Standardwert; Optionen gibt es nur beim Dropdown. Bei Ja/Nein lässt sich „ja“ oder „nein“ als Standardwert speichern; „nein“ liest sich wie ein leeres Ja/Nein-Feld.
> - **Standardtyp (4.4, 4.6):** Ein Typ, der Standardtyp eines Projekts ist, lässt sich weder löschen noch archivieren (409 `default_type`, die Meldung nennt die Projekte). Archivierte Typen lassen sich in Projekten nicht neu aktivieren und nicht zum Standardtyp machen; wo sie schon aktiviert sind, dürfen sie bleiben.
> - **Standard-Workflow (4.5):** Genau ein Workflow ist immer der Standard. Ein neuer Standard nimmt dem alten die Marke; den Standard abwählen geht nicht (422), löschen auch nicht (409).
> - **Neue Projekte (4.4):** Ohne Angabe bekommt ein neues Projekt den Standard-Workflow, alle aktiven Typen und den ersten davon als Standardtyp; der Anlegen-Dialog wählt genauso vor.
> - **Resolutions (4.7):** Completed und Canceled haben immer genau einen Standard. Ein neuer Standard nimmt dem alten die Marke; einen Standard kann man weder archivieren noch löschen, nur durch einen anderen ersetzen.
> - **Workflow eines Projekts (4.5, 6.1):** Der Workflow wechselt nur über `PUT /api/v1/projects/{project}/workflow` mit einer Zuordnung der Status, nicht per `PATCH` des Projekts (dort ist ein anderes `workflow_id` ein 422). Die Typen eines Projekts ändern sich per `PATCH /api/v1/projects/{project}` (`enabled_type_ids`, `default_type_id`); einen eigenen Endpunkt `projects/{id}/types` gibt es nicht.
> - **Löschen mit Zahl (4.7, weicht ab):** Beim Löschen einer Property, eines Labels oder eines Typs nennt die UI die Zahl der betroffenen Items erst ab Phase 5, wenn die Filter-Engine zählt; bis dahin steht die Bestätigung ohne Zahl.

> **Änderungen vom 2026-10-31 (Phase 2):** Beim Umsetzen von Phase 2 (Organisation, Konten, Rollen, Projekte) hat Claude als Controller Folgendes entschieden; es ändert oder präzisiert die Spec und **wartet auf Rafaels Bestätigung** (Begründung und „Falls falsch“ stehen in `docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md`, A21 ff.):
> - **Tokens (6.1):** `POST /api/v1/tokens` geht nur aus der Sitzung der Oberfläche, nicht mit einem Token. Das schränkt „alles per API“ ein: Ein Token kann sich so weder ein stärkeres ausstellen noch seine Laufzeit verlängern, und Bot-Tokens entstehen nur durch Org-Admins in der Oberfläche. Auflisten und Widerrufen geht weiter per Token.
> - **Eigenes Konto (6.1):** `/api/v1/me/*` (Passwort ändern, zweiten Faktor einrichten und ausschalten) ebenfalls nur aus der Sitzung; jedes Token bekommt 403 `session_required`. Der zweite Faktor lässt sich weiter ohne erneute Passwortabfrage ein- und ausschalten (wie im Klickdummy); wer Authenticator-App und Recovery-Codes verliert, nutzt den Befehl `app:reset-two-factor` (beendet alle Sitzungen des Kontos). Recovery-Codes sind 8 (Fortify).
> - **E-Mail-Adressen (6.1):** Eine E-Mail-Adresse ändert `PATCH /api/v1/users/{user}` nur aus der Sitzung der Oberfläche; ein Token (auch das des Standard-Bots oder eines Org-Admins) bekommt dafür 403 `session_required`, alle anderen Felder ändert es weiter. Sonst könnte ein Token über „Passwort vergessen“ ein Konto übernehmen und so die Regel davor umgehen. Rechte prüft die Action nur für Felder, die sich wirklich ändern: Wer das ganze Objekt zurückschickt, bekommt für unveränderte Felder kein 403.
> - **Einladungen (4.1):** Der Einladungslink steht in der Antwort von `POST /api/v1/invitations` nur für die Sitzung der Oberfläche und für Tokens mit `write`, für nur lesende Tokens ist er `null`: Lesezugriff darf nie einen Weg zu einem neuen (Admin-)Konto öffnen. Ein Link schließt außerdem, wenn der Einladende kein aktiver Org-Admin mehr ist oder es schon ein Konto mit der Adresse gibt.
> - **Projekt in der API (4.4):** `Project` trägt neben `my_role` ein Feld `is_member`, denn die Rolle allein unterscheidet ein Viewer-Mitglied nicht von einem Nicht-Mitglied eines öffentlichen Projekts (Org-Admins sind überall `admin`).
> - **Project Lead (4.3, 4.4):** Der Lead ist eine aktive Person (kein Bot) und Mitglied. Seine Rolle darf herabgestuft werden, er selbst lässt sich aber nicht aus dem Projekt entfernen (409 `lead_cannot_leave`); er hat keine Extra-Rechte.
> - **E-Mail-Adressen (4.2):** Nur Org-Admins ändern die E-Mail-Adresse einer Person, sie ist der Login. Im Profil ist sie schreibgeschützt, Bots haben keine.
> - **Webhooks (6.3):** `project.restored` ist ein eigenes Ereignis (Wiederherstellen ist nicht „archiviert“); `project.member_role_changed`, `organization.updated`, `user.*`, `bot.created`, `token.*` und `favorite.*` sind Events ohne Webhook.
> - **Einstellungen (5.2):** Organisation, Persönlich und Projekt teilen einen Rahmen mit Navigation links (unter `lg` eine Zeile oben) statt der Reiter des Klickdummys für Persönlich und Projekt. Bestätigung per Screenshot offen; die Alternative ist ein Reiter-Rahmen für die beiden Bereiche.

> **Änderungen vom 2026-10-28 (Moodboards):** Rafael hat die Designrichtung **Werkbuch („Arbeitsheft“)** gewählt: Punktraster-Papier, Karteikarten mit Typ-Reitern, Textmarker für Auswahl und Fokus, Glas als Transparentpapier, Schriften Bricolage Grotesque und Figtree, Tintenblau als einziger Akzent. Gestaltungsgrundlage ist jetzt `prototypes/clickdummy/DESIGN.md` (5.4).

> **Änderungen vom 2026-10-29 (Korrekturrunde 1 am Klickdummy):** Rafael hat entschieden:
> - **Eltern und Kinder (4.8):** zwei Ebenen. Nur Items eines Typs mit Häkchen „Epic“ haben Kind-Items, und Epics haben selbst kein Eltern-Item. Ein Typwechsel und das Häkchen „Epic“ in den Einstellungen werden abgelehnt, wenn bestehende Items die Regel sonst brechen würden. Neue Kind-Items starten im Startstatus des Workflows.
> - **Inbox (4.14):** Öffnen markiert eine Benachrichtigung als gelesen; „Als ungelesen markieren“ führt zurück.
> - **Wiki (4.15):** Löschen fragt immer nach, auch ohne Unterseiten, und bleibt danach 5 Sekunden rückgängig.
> - **Anlegen-Dialog (5.1):** Der Fokus startet im Titel.
> - **Board (4.11):** Karten von Kind-Items zeigen ihr Epic vor dem Key, außer das Board ist nach Eltern-Item gruppiert. Dafür trägt ein Work Item in der API neben `parent_id` eine kurze Angabe zum Eltern-Item (`parent`: id, key, title).
> - **Bots (4.2):** Die Oberfläche nennt Bot-Konten durchgehend „Bot“, auch wenn sie einer Person gehören. Die persönliche Seite „API und MCP“ spricht von MCP-Clients statt von Agenten.
> - **Gestaltung (5.4):** Die Heute-Markierung folgt im Nachtheft der Textmarker-Regel aus `DESIGN.md`: gelbe Schrift mit Schein statt gelber Fläche.
>
> Außerdem hat Rafael die übrigen Abweichungen des Klickdummys bestätigt (Details in `prototypes/clickdummy/README.md`, „Abweichungen von der Spec“):
> - **Status (4.5):** Statt einer freien Farbe hat jeder Status eine von sieben Icon-Formen; die Farbe folgt der Kategorie.
> - **Typen (4.6):** Statt einer freien Farbe wählt man einen von sechs Typ-Tönen (DESIGN.md).
> - **Zugriff (4.8):** Items übernehmen und erwähnt werden können Projektmitglieder und Org-Admins; Bots nur, wenn sie Mitglied sind, der Standard-Bot nur als ausdrückliches Mitglied.
> - **Labels (4.7):** keine Standard-Markierung.
> - **Filter (4.11):** „blockiert andere“ ist ein eigenes Feld; „heute“ und Zeitstempel zählen in der Zeitzone der Organisation; eine Bedingung auf eine Property trifft Items ohne diese Property nie. Ein Board nach Kategorie behält beim Zug in die eigene Kategorie den Status, sonst nimmt es den ersten erlaubten Status der Zielkategorie.
> - **Vorlagen (4.12):** Wochentage zählen 0 = Sonntag, Wochenintervalle ab Montag, `{week}` und `{month}` sind zweistellig; ein Plan, der nach N Läufen endet, holt höchstens bis N nach.
> - **Relationen (4.9):** Die Gegenrichtung von „blockiert“ heißt „wird blockiert von“.
> - **Bedienung (5.1, 5.3):** „Erneut versuchen“ nur bei 5xx oder ohne Antwort, ein 409 zeigt das Konflikt-Banner; Esc in einem Feld der Vorschau verlässt erst das Feld; Rich-Text-Properties sind in Listen nur als schlichte Absätze bearbeitbar; zusätzliche Tasten wie im README (`/`, `f`, Board- und Timeline-Tasten, Inbox `e`, `u`, ⇧E, `#`).

**Herkunft der Entscheidungen:** Jede Entscheidung trägt eine Herkunft. **Vorgabe** heißt, Rafael hat es von sich aus verlangt. **Abgestimmt** heißt, es wurde im Gespräch vorgeschlagen und bestätigt. **Spec** heißt, die Entscheidung fiel beim Ausformulieren und muss noch geprüft werden. Alle Spec-Entscheidungen stehen gesammelt in Abschnitt 12.

## 1. Ziel und Kontext

werkbuch ist ein offenes, selbst gehostetes Projektmanagement-Tool für Teams. Eine Instanz gehört genau einer Organisation. Darin arbeiten Personen und Bots in Projekten an Work Items, die eigene Typen, eigene Properties und eigene Workflows haben. Außerdem gibt es:
- pro Projekt ein Wiki
- teamweite Views über alle Projekte
- Vorlagen mit Zeitplan
- schaltbare Automatisierungen
- Benachrichtigungen
- eine Omni-Suche
- für Integrationen eine vollständige REST-API, einen MCP-Server und Webhooks

**Warum (Vorgabe):** werkbuch soll mehr Features haben als die üblichen offenen Tools und konsequent Open Source und selbst gehostet sein. Grobes Vorbild ist Plane. Dort gibt es eigene Typen, Properties, Workflows mit Übergängen, Recurring und Wiki nur in Bezahlversionen oder gar nicht.

**Betrieb wie openbill und prevju (Vorgabe):**
- ein Image `baeroe/werkbuch` auf Docker Hub, gestartet mit `docker compose up -d`
- Doku als VitePress-Seite auf GitHub Pages unter `https://werkbuch.dev` (die Domain ist seit 2026-11-07 registriert)
- Lizenz MIT

**Zielgruppe (Spec):**
- kleine bis mittlere Teams, etwa Agenturen und Produktteams
- KI-Agenten, die als Bots mitarbeiten

### Erfolgskriterien

1. **Start:** `docker compose up -d` startet App, Queue, Scheduler, Reverb, MariaDB und Meilisearch, erreichbar über einen einzigen Port (7740). Nach dem ersten Start gibt es einen Admin (aus `ADMIN_EMAIL`/`ADMIN_PASSWORD`) und den Standard-Bot.
2. **Durchgängiger Ablauf in UI, REST und MCP:**
   1. Workflow mit eingeschränkten Übergängen anlegen und einem Projekt zuordnen.
   2. Typ mit Pflicht-Property anlegen, dann ein Item dieses Typs.
   3. Ein unerlaubter Übergang wird abgelehnt, ein erlaubter klappt.
   4. Ein Kommentar erwähnt eine Person. Diese sieht die Benachrichtigung live in der Inbox und bekommt eine Mail.
   5. Ein Webhook kommt signiert beim Empfänger an.
   6. Das Item ist über die Omni-Suche auffindbar.
3. **Vorlage mit Zeitplan:** Sie legt pünktlich Items an, als Standard-Bot. Nach einem Ausfall holt sie den verpassten Termin genau einmal nach.
4. **Views:** Eine teamweite View mit Filter auf eine eigene Property zeigt als Liste, Board und Tabelle dieselben Items wie die REST-API mit `?view=<id>` und das MCP-Tool. Die Timeline zeigt Epics mit Fortschritt.
5. **Bilder aus der Zwischenablage:** Sie landen per Einfügen in Beschreibung, Kommentar und Wiki-Seite. Wer keinen Zugriff auf das Projekt hat, bekommt das Bild nicht.
6. **Tastatur:** Jeder Ablauf geht ohne Maus. Die Kürzel aus 5.3 sind umgesetzt, Playwright prüft das.
7. **CI:** 100 % Zeilenabdeckung im PHP-Code und im Frontend (Vitest und Playwright zusammengerechnet), dazu Larastan, Pint und der Typecheck, alles grün.
8. **Doku:** auf Englisch und Deutsch zu Setup, Betrieb, Konzepten, Tastatur, API, MCP und Webhooks.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele v1** (Vorgabe bzw. abgestimmt): Projekte, Workflows, Typen, Properties, Work Items mit Kommentaren, History, Labels, Relationen, Eltern/Kind, Anhängen, Vorlagen mit Zeitplan, Automatisierungen, Benachrichtigungen (In-App + Mail), Wiki, teamweite Views (Liste, Board, Tabelle, Timeline für Epics), Omni-Suche, Personen und Bots mit Rollen, REST-API, MCP, Webhooks, Live-Updates, Englisch und Deutsch.

**Nicht in v1** (abgestimmt, mit „Spec“ markierte Punkte neu):
- Cycles/Sprints, Modules
- Estimates (lassen sich als Number-Property abbilden)
- Intake/Triage, Zeiterfassung, Kalender
- Gantt für andere Items als Epics, Abhängigkeitspfeile in der Timeline (Spec)
- Import aus Plane/Jira; Export nur über die API
- SSO und OAuth, auch für MCP-Connectors
- Live-Kollaboration im Editor
- eigene Rollen; mehrere Organisationen pro Instanz
- eine Gast-Rolle für Externe; Externe bekommen normale Konten (Vorgabe)
- native Apps; Antworten per Mail
- öffentliche Freigaben von Projekten oder Seiten
- Integrationen mit Slack, GitHub o. Ä. (dafür gibt es Webhooks)
- Items zwischen Projekten verschieben (Spec)
- Vorlagen mit Unteraufgaben (Spec)
- ODER-Gruppen in Filtern (Spec)
- Oberfläche für ein Audit-Log; die Events werden aber gespeichert (Spec)
- Kommentare auf Wiki-Seiten (Spec)
- anpassbare Tastaturkürzel (Spec)

**Anti-Ziele.** Daran wäre v1 gescheitert, auch wenn technisch alles funktioniert:
- **Überladene Oberfläche:** Im Alltag stehen Einstellungen herum, die man selten braucht, oder es gibt Funktionen, die nur mit der Maus gehen.
- **Gefühlt langsam:** Nach Klicks wird gewartet, alltägliche Änderungen zeigen Spinner, Listen ruckeln.
- **API und MCP hinken hinterher:** Was die UI kann, müssen auch REST und MCP können.
- **Kompliziertes Self-Hosting:** Mehr als Compose-Datei plus `.env` ist nötig, oder der Proxy braucht außer WebSocket-Support noch eigene Konfiguration.
- **Stiller Datenverlust:** Beschreibungen oder Seiten werden ohne Warnung überschrieben, die History hat Lücken, Webhooks gehen verloren.
- **Datenlecks über Projektgrenzen:** Suche, Views, Anhänge, Relationen, Webhooks oder MCP zeigen etwas, das man nicht sehen darf.
- **Doppelte Logik in UI, REST und MCP.**

## 3. Entscheidungen

| Thema | Entscheidung | Herkunft |
|---|---|---|
| Repo | `baeroe/werkbuch`, Laravel im Repo-Root, `docs/` (VitePress, Specs, Pläne, History), `prototypes/` (Moodboards, Klickdummy), `e2e/` (Playwright, eigenes pnpm-Projekt) | Spec, Aufbau wie openbill |
| Stack | PHP 8.4, Laravel 13, Inertia v3, React 19, TypeScript, Tailwind 4, Vite | Vorgabe |
| UI | eigene Komponenten auf Base UI (headless), kein shadcn; sympathisch, schnell, modern, gern glassy; simpel und mit der Tastatur steuerbar | Vorgabe |
| Daten im Frontend | Inertia für Seiten und Seitenkontext; Daten über TanStack Query aus `/api/v1` (die UI nutzt dieselbe API); Zustand für lokalen UI-State | Spec |
| Rechte | spatie/laravel-permission, feste Rollen in Organisation und Projekt | Vorgabe + abgestimmt |
| Geschäftslogik | lorisleiva/laravel-actions: jeder Anwendungsfall ist eine Action; UI, REST, MCP, Automatisierungen und Commands rufen dieselben Actions | Vorgabe |
| Events | Jede Action schreibt Events in ihrer Transaktion (Outbox); nach dem Commit entstehen daraus History, Benachrichtigungen, Webhooks, Suchindex, Live-Updates und Automatisierungen | Vorgabe + abgestimmt, Outbox: Spec |
| Queue | Laravel Queue mit Datenbank-Treiber, eigener Worker-Container; Scheduler als eigener Container; kein Redis | abgestimmt |
| Live-Updates | Laravel Reverb, über denselben Port wie die App | abgestimmt |
| Suche | Meilisearch über Laravel Scout | Vorgabe |
| Datenbank | MariaDB 11.4 | abgestimmt |
| IDs | ULIDs; Items zusätzlich mit Key `WEB-123` | abgestimmt |
| Editor | Tiptap v3; gespeichert als Tiptap-JSON; REST und MCP verstehen zusätzlich Markdown | abgestimmt |
| Anhänge | eigene Tabelle `attachments` + spatie/laravel-medialibrary | abgestimmt |
| REST | eigene Laravel-Routen unter `/api/v1`, spatie/laravel-query-builder, Cursor-Pagination, OpenAPI per Scramble, Fehler als Problem Details | abgestimmt |
| MCP | laravel/mcp unter `/mcp`, Sanctum-Token; Tools pro Ressource mit `action`-Parameter, je ein Lese- und ein Schreib-Tool | abgestimmt, Trennung Lesen/Schreiben: Spec |
| Webhooks | spatie/laravel-webhook-server, HMAC-Signatur, Retries, Zustellprotokoll, Schutz vor internen Zielen | abgestimmt |
| Auth | Session für die UI über Laravel Fortify (Login, Passwort vergessen, optionale TOTP-2FA); Sanctum-Tokens für API und MCP | abgestimmt, Fortify: Spec |
| Sprachen | UI, Mails und Doku auf Englisch und Deutsch, Texte nur über Schlüssel; Sprache aus dem Profil, URLs ohne Sprachpräfix | Spec |
| Lokal | DDEV mit MariaDB, Meilisearch, Mailpit, Reverb, Queue-Worker, Scheduler, Vite mit HMR | Vorgabe |
| Tests | Pest mit 100 % Zeilenabdeckung im PHP-Code; Vitest und Playwright, Frontend-Abdeckung zusammengerechnet 100 %; Larastan, Pint | Vorgabe + abgestimmt |
| Betrieb | Docker-Image `baeroe/werkbuch` (amd64 und arm64), Compose und Standalone-Compose, Port 7740 | Vorgabe + abgestimmt |
| Doku | VitePress (en/de) auf GitHub Pages | Vorgabe |
| Pakete | pnpm (nie npm/npx), Composer; PHP und JS nur im DDEV-Container | Vorgabe (CLAUDE.md) |
| Lizenz | MIT | Vorgabe (CLAUDE.md) |

## 4. Fachkonzept

### 4.1 Organisation

Es gibt genau eine Organisation pro Instanz. Ihre Einstellungen ändern nur Org-Admins:
- Name und Logo (Vorgabe)
- Standardsprache: gilt für neue Konten und für Mails an Konten ohne eigene Einstellung (Spec)
- Zeitzone: gilt für Zeitpläne und tägliche Jobs (Spec)
- Wochenbeginn, Montag oder Sonntag: gilt für Filter wie „diese Woche“ (Spec)

### 4.2 Personen und Bots

Ein Konto ist eine **Person** oder ein **Bot** (Vorgabe). Alle Konten haben gemeinsam: Name, ein eindeutiges Kürzel (`handle`: a–z, 0–9 und `-`, 3–32 Zeichen, gebraucht für Erwähnungen), Avatar, Org-Rolle und den Status deaktiviert ja/nein.

**Person:**
- E-Mail (eindeutig), Passwort, Sprache, Zeitzone (Standard: die der Organisation)
- optional 2FA per Authenticator-App (TOTP) mit Recovery-Codes (abgestimmt)
- eigene Benachrichtigungseinstellungen

**Bot:**
- Beschreibung, verantwortliche Person, kein Login, nur Tokens
- kann Projektmitglied sein, Items zugewiesen bekommen und erwähnt werden
- bekommt keine Benachrichtigungen; stattdessen lösen Erwähnung und Zuweisung die Webhook-Ereignisse `bot.mentioned` und `bot.assigned` aus (abgestimmt)

**Standard-Bot** (Vorgabe: Es gibt immer einen Bot, Automatisierungen handeln als dieser Bot):
- wird von einer Migration angelegt (Name „Automation“, Kürzel `automation`)
- lässt sich umbenennen und mit Avatar versehen, aber weder löschen noch deaktivieren
- Automatisierungen und Vorlagen-Zeitpläne handeln als dieser Bot
- hat die Org-Rolle Admin, damit Automatisierungen in jedem Projekt handeln dürfen (Spec)
- erscheint in Auswahllisten für Zuweisung und Erwähnung nur, wenn er ausdrücklich Projektmitglied ist (Spec)
- Admins können für ihn Tokens anlegen; die UI warnt, dass diese Admin-Rechte haben (Spec)

**Konten verwalten:**
- **Einladung:** Ein Admin lädt per E-Mail ein und vergibt dabei die Org-Rolle, optional gleich Projekte mit Projektrolle. Der Link ist 7 Tage gültig, eine neue Einladung ersetzt die alte. Ohne Mailserver lässt sich der Link kopieren (Spec, wie openbill).
- **„Passwort vergessen“** läuft per Mail. Für den Notfall gibt es das Kommando `app:reset-password` (wie openbill).
- **Login-Drosselung wie openbill:** 5 Fehlversuche je E-Mail und IP sperren für 60 s.
- **Deaktivieren statt löschen** (abgestimmt): Tokens und Sitzungen werden widerrufen. Das Konto bleibt in History, Kommentaren und als Ersteller sichtbar und ist als „deaktiviert“ markiert. Bestehende Zuweisungen bleiben, bis jemand sie ändert. Ein deaktiviertes Konto lässt sich wieder aktivieren.
- **Erstes Konto:** wird beim Start aus `ADMIN_EMAIL`/`ADMIN_PASSWORD` angelegt (`app:ensure-admin`, wie openbill).

**Tokens** (Sanctum, abgestimmt):
- Name, Fähigkeiten `read`, `write` und `mcp`, optional ein Ablaufdatum, „zuletzt benutzt“
- der Klartext wird nur einmal angezeigt
- Personen verwalten ihre eigenen Tokens, Admins die Tokens der Bots
- ein Token handelt immer mit den Rechten seines Kontos

### 4.3 Rollen und Rechte

Die Rollen sind fest (abgestimmt). Umgesetzt mit spatie/laravel-permission und der Teams-Funktion:
- Die Rechte sind eine feste Liste im Code, die Rollen werden per Migration synchronisiert.
- Geprüft wird in Policies, die die Actions aufrufen.
- Eigene Rollen lassen sich später nachrüsten.

**Organisation** (Admin, Member). Eine Gast-Rolle gibt es nicht, Externe bekommen normale Konten (Vorgabe).

| Recht | Admin | Member |
|---|---|---|
| Organisation, Personen, Bots, Webhooks verwalten | ✓ | – |
| Workflows, Typen, Properties, Labels, Relationstypen, Resolutions verwalten | ✓ | – |
| alle Projekte sehen und verwalten, auch private | ✓ | – |
| öffentliche Projekte sehen und beitreten | ✓ | ✓ |
| Projekte anlegen | ✓ | ✓ |
| Views anlegen | ✓ | ✓ |
| fremde Views ändern und löschen | ✓ | – |
| eigene Tokens | ✓ | ✓ |

**Projekt** (Admin, Member, Viewer):

| Recht | Admin | Member | Viewer |
|---|---|---|---|
| Items, Wiki und Vorlagen lesen | ✓ | ✓ | ✓ |
| kommentieren, reagieren, beobachten | ✓ | ✓ | ✓ |
| Items anlegen, ändern, archivieren | ✓ | ✓ | – |
| Wiki bearbeiten, Vorlagen und Zeitpläne verwalten | ✓ | ✓ | – |
| Items löschen | ✓ | – | – |
| Projekteinstellungen, Mitglieder, Workflow, Typen, Automatisierungen | ✓ | – | – |
| Projekt archivieren und löschen | ✓ | – | – |

**Regeln:**
- **Org-Admins** haben in jedem Projekt Admin-Rechte, ohne Mitglied sein zu müssen (Spec).
- **Sichtbarkeit** (abgestimmt): Öffentliche Projekte sehen alle Org-Member, private nur Mitglieder und Org-Admins. Ein Org-Member, der kein Mitglied ist, hat in öffentlichen Projekten Viewer-Rechte und tritt mit einem Klick als Member bei (Spec).
- **Project Lead** (abgestimmt): muss Mitglied sein, bekommt alle Benachrichtigungen des Projekts und hat keine zusätzlichen Rechte.
- **Letzter Admin:** Der letzte aktive Org-Admin unter den Personen lässt sich weder herabstufen noch deaktivieren. Der Standard-Bot zählt dabei nicht.

### 4.4 Projekte

**Felder:**
- Name, Beschreibung (Klartext, bis 2000 Zeichen), Bild (Vorgabe); ohne Bild gibt es eine Farbe mit Initialen
- Project Lead (Vorgabe)
- Kennung: 2–10 Großbuchstaben oder Ziffern, beginnt mit einem Buchstaben, eindeutig. Sie lässt sich ändern; alte Kennungen lösen danach weiter auf, `OLD-12` leitet also auf `NEW-12` um (Spec).
- Sichtbarkeit, öffentlich oder privat
- Workflow; Standard ist der Standard-Workflow (Vorgabe)
- aktivierte Typen (mindestens einer) und davon ein Standardtyp
- Einstellungen der Automatisierungen

**Weitere Regeln:**
- Die Item-Nummern laufen pro Projekt hoch und werden nie wieder vergeben.
- **Archivieren:** Das Projekt wird schreibgeschützt und aus Navigation und Views ausgeblendet; es lässt sich wiederherstellen.
- **Löschen:** nur Admins, bestätigt durch Eintippen der Kennung. Es läuft als Job und entfernt alles, auch die Anhänge.
- **Favoriten:** Jede Person kann Projekte und Views als Favoriten in die Seitenleiste legen (Spec).

### 4.5 Workflows

Workflows liegen zentral in der Organisation (abgestimmt). Einer davon ist der **Standard-Workflow**. Er wird jedem neuen Projekt zugewiesen, und ein Projekt kann einen anderen wählen (Vorgabe).

**Status:**
- Ein Status hat Name, Farbe, Reihenfolge und eine von fünf Kategorien: `backlog`, `unstarted`, `started`, `completed`, `canceled` (abgestimmt). Die Kategorien geben dem Status Bedeutung: offen oder geschlossen, Auto-Archiv, Fortschritt, Resolution, Filter.
- Jeder Workflow hat genau einen **Startstatus** und mindestens einen Status der Kategorie Completed. Jeder Status muss vom Startstatus aus erreichbar sein; das wird beim Speichern geprüft (Spec).
- Der Standard-Workflow hat die Status Backlog (Backlog), Todo (Unstarted), In Progress und Pending (beide Started), Done (Completed) und Cancelled (Canceled) (abgestimmt).

**Übergänge** (abgestimmt):
- Ein Workflow ist entweder frei, dann sind alle Übergänge erlaubt, oder er hat eine Übergangsmatrix mit den erlaubten Paaren (von → nach). Der Standard-Workflow ist frei.
- Die Regel gilt überall gleich: UI, REST, MCP, Automatisierungen, Vorlagen.
- Ein abgelehnter Übergang liefert in der API 409 mit `reason: transition_not_allowed`. Im Board sind beim Ziehen die Spalten gedimmt, die nicht erlaubt sind.

**Anlegen:**
- Neue Items starten im Startstatus.
- Wer ein Item direkt in einem anderen Status anlegt, etwa per Schnellanlage in einer Board-Spalte, durchläuft dieselbe Prüfung wie ein Übergang vom Startstatus dorthin (Spec).

**Änderungen an benutzten Workflows:**
- Status und Übergänge hinzufügen wirkt sofort.
- Wird ein Status gelöscht, der noch Items hat, oder wechselt ein Projekt den Workflow, ordnet man in einem Dialog jedem betroffenen Status einen neuen zu. Das Umschreiben läuft sofort in derselben Transaktion wie die Änderung (bestätigt 2026-10-31, statt als Job), bewusst ohne Übergangsregeln. In der History steht es mit der Person, die es ausgelöst hat (abgestimmt).
- Ein Workflow lässt sich nur löschen, wenn kein Projekt ihn nutzt. Der Standard-Workflow lässt sich nie löschen.

### 4.6 Work-Item-Typen

Typen liegen zentral in der Organisation, Projekte aktivieren daraus eine Auswahl (abgestimmt). Mitgeliefert werden Task, Bug und Epic; weitere kann man anlegen (Vorgabe).

**Felder eines Typs** (abgestimmt):
- Name, Icon (aus Lucide), Farbe, Beschreibung
- Häkchen „Epic“: Items dieser Typen erscheinen in der Timeline
- zugeordnete Properties, je mit Pflicht ja/nein und Reihenfolge

**Typ wechseln:**
- Werte von Properties, die der neue Typ nicht hat, gehen verloren. Vorher zeigt die UI einen Hinweis, und die alten Werte bleiben in der History (abgestimmt).
- Pflicht-Properties des neuen Typs ohne Wert müssen im Wechseldialog gefüllt werden. Die API antwortet sonst mit 422 und nennt die fehlenden Felder (Spec).

**Löschen:** Ein benutzter Typ wird archiviert statt gelöscht. Es lassen sich dann keine neuen Items dieses Typs anlegen.

### 4.7 Properties

Properties liegen zentral in der Organisation und werden Typen zugeordnet (abgestimmt).

**Definition:**
- Label, Hilfetext, Standardwert
- Schlüssel (`snake_case`): eindeutig, unveränderlich, darf keinem Kernfeld gleichen, gebraucht für API und MCP
- Feldtyp: unveränderlich; nur der Wechsel von Einfach- auf Mehrfachauswahl ist erlaubt (Spec)

| Feldtyp | Wert | Einstellungen |
|---|---|---|
| Text | einzeilig, bis 255 Zeichen | – |
| Number | Dezimalzahl | 0–4 Nachkommastellen |
| Dropdown | eine oder mehrere Optionen | Mehrfachauswahl; Optionen mit Label, Farbe, Reihenfolge; benutzte Optionen werden archiviert statt gelöscht |
| Boolean | ja/nein | – |
| Date | Datum ohne Uhrzeit | – |
| Member picker | Personen oder Bots mit Zugriff auf das Projekt | Mehrfachauswahl |
| Rich text | Tiptap-JSON, derselbe Editor | – |
| URL | Adresse mit http(s) | – |

**Kernfelder:** Titel, Beschreibung, Resolution, Status, Assignee, Priorität, Labels, Start-Date, Due-Date und Eltern-Item. Sie gehören fest zu jedem Item und lassen sich nicht löschen.

**Pflicht** (Spec): Ein Pflichtwert ist beim Anlegen nötig und lässt sich danach nicht leeren. Wird eine Property nachträglich zur Pflicht, bleiben bestehende Items ohne Wert gültig und zeigen einen Hinweis.

**Löschen:** Eine Property lässt sich mit Bestätigung löschen; die UI nennt die Zahl der betroffenen Items. Die Werte verschwinden, die History behält sie.

**Speicherung:** Die Werte liegen typisiert in einer eigenen Tabelle mit einer Spalte je Werttyp, damit Views nach ihnen filtern und sortieren können (Spec; Details entscheidet der Builder).

**Resolution** (abgestimmt):
- eine pflegbare Liste mit Label, Reihenfolge und „Standard für Completed“ bzw. „Standard für Canceled“; einzelne Werte lassen sich archivieren
- mitgeliefert: Done (Standard für Completed), Won't do (Standard für Canceled), Duplicate, Cannot reproduce
- Beim Wechsel in einen Status der Kategorie Completed oder Canceled wird die Resolution gesetzt: auswählbar, sonst der Standard der Kategorie.
- Beim Wechsel zurück nach Backlog, Unstarted oder Started wird sie geleert.

### 4.8 Work Items

**Felder:**
- Key (`WEB-123`), Typ, Titel (Pflicht, bis 255 Zeichen), Beschreibung (Rich Text)
- Status, Resolution
- genau ein Assignee oder keiner; muss Zugriff auf das Projekt haben
- Priorität: Urgent, High, Medium, Low, None (Standard None)
- Labels
- Start-Date und Due-Date; das Start-Date liegt nicht nach dem Due-Date
- Eltern-Item, Relationen, Anhänge und die Properties des Typs
- Ersteller (Person oder Bot), angelegt am, geändert am, gestartet am (erster Eintritt in Started), geschlossen am (Eintritt in Completed oder Canceled, wird beim Wiederöffnen geleert), archiviert am
- Rang für die manuelle Reihenfolge

**Eltern und Kinder** (abgestimmt):
- Zwei Ebenen (Vorgabe, 2026-10-29): Nur Items eines Typs mit Häkchen „Epic“ haben Kind-Items, und Epics haben selbst kein Eltern-Item. Das Eltern-Item liegt im selben Projekt (Spec).
- Ein Typwechsel und das Häkchen „Epic“ in den Einstellungen werden abgelehnt, wenn bestehende Items die Regel sonst brechen würden; die Meldung nennt den Grund.
- Neue Kind-Items starten im Startstatus des Workflows; in gruppierten Listen stehen Kinder in ihrer eigenen Gruppe.
- Items mit Kindern zeigen den Fortschritt der Kinder: geschlossene von allen.

**Archivieren und Löschen** (abgestimmt):
- Archivieren geht nur bei geschlossenen Items. Archivierte Items sind schreibgeschützt und aus Views ausgeblendet, außer der Filter „archiviert“ ist gesetzt. Man kann sie wiederherstellen.
- Löschen ist endgültig und bekommt ein paar Sekunden Rückgängig; der DELETE geht erst nach Ablauf raus, wie in openbill.
- Beim Löschen verschwinden Kommentare, Anhänge, Werte und Relationen; Kinder werden zu Items ohne Eltern.

**Mehrfachbearbeitung** (Spec): Mehrere Items auswählen und gemeinsam Status, Assignee, Priorität, Labels oder Archiv ändern. Für jedes Item gelten seine Übergangsregeln. Was abgelehnt wurde, nennt ein Toast.

**Ansichten eines Items:** als Vorschau (seit 2026-11-27 ein Modal über der Seite, A800; vorher ein Seitenpanel) und als eigene Seite, die über den Key adressierbar ist.

**Gleichzeitige Änderungen:**
- Einzelne Felder (Status, Assignee …) überschreiben sich zuletzt-gewinnt, die History zeigt beide Stände.
- Für die **Beschreibung** gilt dieselbe Konfliktwarnung wie bei Wiki-Seiten (4.15) (Spec).

### 4.9 Relationen

**Relationstypen** liegen zentral in der Organisation (abgestimmt):
- Ein Typ hat einen Namen und für jede Richtung eine Beschriftung, etwa „blockiert“ und „wird blockiert von“, oder er ist symmetrisch („verwandt mit“).
- Mitgeliefert werden blockiert, Duplikat und verwandt. Diese drei lassen sich nicht löschen; eigene Typen schon (Vorgabe: Relationen frei anlegbar).

**Regeln:**
- Relationen gehen zwischen beliebigen Items, auch über Projektgrenzen.
- Ausgeschlossen sind Relationen eines Items mit sich selbst und dasselbe Paar mit demselben Typ ein zweites Mal.
- Ein Item, das man nicht sehen darf, erscheint als „verborgenes Item“, ohne Titel.

**Bedeutung:** Nur „blockiert“ löst im System etwas aus. Solange der Blocker offen ist, zeigt das blockierte Item einen Hinweis, auch beim Start; erzwungen wird nichts. Eigene Typen sind reine Beschriftung.

### 4.10 Kommentare, History, Beobachten

**Kommentare** (abgestimmt):
- Rich Text mit Erwähnungen, Verweisen, Bildern und Dateien
- eigene Kommentare kann man bearbeiten (mit Hinweis „bearbeitet“; die alte Fassung steht in der History) und löschen; Projekt-Admins können alle löschen, die History vermerkt das Löschen
- Emoji-Reaktionen: jedes Emoji, je Person einmal pro Emoji
- keine Threads (Spec)

**History** (abgestimmt):
- Sie zeigt Wer, Wann und Alt → Neu für alle Felder, auch für Properties, Relationen, Anhänge, Typwechsel und Archiv.
- Sie stammt aus den Events (7.2) und steht in einer Zeitleiste zusammen mit den Kommentaren. Filter: alles, Kommentare, Änderungen.
- Mehrere Änderungen derselben Person innerhalb weniger Minuten fasst die Anzeige zusammen (Spec).

**Beobachten:**
- Automatisch beobachten Ersteller, Assignee und Erwähnte (abgestimmt) sowie wer kommentiert (Spec).
- Von Hand lässt sich das Beobachten an- und ausschalten.
- Wer sich abgemeldet hat, wird nur durch eine neue Erwähnung oder Zuweisung wieder angemeldet (Spec).

### 4.11 Views

**Was eine View ist** (abgestimmt):
- Eine View gehört dem ganzen Team und gilt projektübergreifend; das Projekt ist ein Filter wie jeder andere.
- Jede Person sieht in einer View nur Items aus Projekten, die sie sehen darf.

**Rechte:** Anlegen dürfen Org-Admins und -Member. Ändern und löschen dürfen der Ersteller und Org-Admins. Alle können eine View als neue View speichern (Spec).

**Bestandteile:** Name, Icon/Emoji, Filter und Darstellung:
- **Layout:** gehört seit 2026-11-27 nicht mehr zur View (A798): jede Liste (eingebaute Liste, Projekt, View) merkt sich je Person das zuletzt gewählte Layout (Liste, Board, Tabelle oder Timeline) im Browser; ein `?layout=` in einem Link gewinnt
- **Gruppierung:** Status, Kategorie, Assignee, Priorität, Typ, Label, Projekt, Eltern-Item oder keine
- **Sortierung:** manuell (Rang), Priorität, Due-Date, Start-Date, angelegt, geändert, Key oder eine Property vom Typ Number, Date oder Text
- **Angezeigte Felder bzw. Spalten**, einschließlich Properties
- Kind-Items zeigen ja/nein
- Im Board: leere Spalten ausblenden (WEBU-79) und einzelne Spalten ausblenden (WEBU-140, A813)

**Status über mehrere Workflows** (Spec): Eine Gruppierung nach Status geht nur, wenn alle Items der View denselben Workflow haben. Sonst wird nach Kategorie gruppiert. Wer im Board in eine Kategorie-Spalte zieht, setzt den ersten Status dieser Kategorie im Workflow des Items, zu dem der Übergang erlaubt ist; gibt es keinen, folgt ein Toast.

**Filter** (Spec für die Details):
- Die Bedingungen werden mit UND verknüpft. Innerhalb eines Feldes ist „eines von“ möglich.
- Felder: Projekt, Typ, Status, Kategorie, Assignee, Ersteller, Priorität, Label, Start-Date, Due-Date, angelegt, geändert, geschlossen, Eltern-Item, hat Kinder, blockiert bzw. blockiert andere, archiviert, Titel enthält, alle Properties mit Operatoren passend zum Feldtyp.
- Operatoren: ist, ist nicht, eines von, keines von, leer, nicht leer, vor, nach, zwischen, enthält, größer, kleiner.
- Dynamische Werte: `me`, `today`, relative Daten (±N Tage oder Wochen), „diese Woche“, „dieser Monat“, „überfällig“.
- Der Filter ist JSON mit einer Versionsnummer, überall dasselbe Format (UI, REST, MCP). Er wird von **einer** Filter-Engine ausgewertet. Skizze:

```json
{ "version": 1, "conditions": [
  { "field": "project", "op": "in", "value": ["<ulid>"] },
  { "field": "state_category", "op": "in", "value": ["unstarted", "started"] },
  { "field": "assignee", "op": "in", "value": ["me"] },
  { "field": "due_date", "op": "before", "value": { "relative": "+7d" } },
  { "field": "property:customer", "op": "in", "value": ["<option-ulid>"] }
] }
```

**Ad-hoc und fest eingebaut:**
- Jede Item-Liste hat eine Filterleiste. Abweichungen von einer gespeicherten View gelten als „ungespeichert“; man kann sie speichern, als neue View speichern oder verwerfen. Der Stand steckt in der URL, Links lassen sich also teilen (Spec).
- Fest eingebaut, nicht löschbar (Spec):
  - „Meine Items“: mir zugewiesen und offen
  - „Von mir erstellt“
  - „Beobachtet“
  - die Item-Liste eines Projekts, die nichts anderes ist als eine ungespeicherte View mit Projektfilter

**Layouts:**
- **Liste:** gruppiert, Gruppen einklappbar, Felder als Chips, Kind-Items eingerückt.
- **Board:**
  - Spalten sind die Gruppen
  - Ziehen ändert das gruppierte Feld: Status (mit Prüfung der Übergänge), Priorität oder Assignee
  - nach Label gruppierte Boards sind nicht ziehbar
  - die Reihenfolge innerhalb einer Spalte folgt dem Rang
  - Schnellanlage oben in jeder Spalte
  - Karten von Kind-Items zeigen ihr Epic vor dem Key, außer das Board ist nach Eltern-Item gruppiert (Vorgabe, 2026-10-29)
- **Tabelle:** Inline-Bearbeitung mit der Tastatur (Pfeile, Enter, Esc), Spaltenauswahl einschließlich Properties, fester Kopf und feste erste Spalte.
- **Timeline** (Vorgabe: Gantt nur für Epics):
  - zeigt nur Items von Typen mit Häkchen „Epic“, gruppiert nach Projekt
  - Balken vom Start- bis zum Due-Date, Fortschritt aus den Kind-Items
  - Ziehen oder Ziehen an den Kanten ändert die Daten; per Tastatur verschieben die Pfeiltasten am ausgewählten Epic um eine Einheit
  - Epics ohne Daten stehen in einer Seitenliste und lassen sich auf die Zeitachse ziehen
  - Zoom: Woche, Monat, Quartal; eine Linie markiert heute

**Leistung:** Filtern, Sortieren und Paginieren macht der Server, mit Anzahl je Gruppe. Lange Listen und Tabellen sind virtualisiert.

### 4.12 Vorlagen und Recurring

Eine **Vorlage** gehört zu einem Projekt (abgestimmt). Sie legt fest:
- Name, Typ
- Titel mit Platzhaltern `{date}`, `{week}`, `{month}`, `{month_name}`, `{quarter}`, `{year}` (Spec); `{month_name}` folgt der Sprache der Organisation
- Beschreibung; Anhänge werden beim Anwenden kopiert
- Priorität, Assignee, Labels, Werte der Properties, optional ein Eltern-Item
- Start- und Due-Date relativ zum Anlegen, in Tagen

**Von Hand** wendet man eine Vorlage im Anlegen-Dialog oder in der Befehlspalette an.

**Zeitplan** (optional, abgestimmt):

| Frequenz | Einstellungen |
|---|---|
| täglich | alle N Tage |
| wöchentlich | alle N Wochen, an gewählten Wochentagen |
| monatlich | alle N Monate, an einem Tag des Monats (1–31 oder „letzter“) oder einem n-ten Wochentag wie „erster Montag“ (Spec) |
| jährlich | alle N Jahre, an einem Datum |

- Für alle Frequenzen gelten: Uhrzeit in der Zeitzone der Organisation, Beginn und Ende (nie, an einem Datum oder nach N Läufen).
- Ein Zeitplan lässt sich pausieren. Die UI zeigt die nächsten 5 Termine.

**Ausführung:**
- Der Scheduler prüft jede Minute die fälligen Vorlagen. Ein Job legt das Item als Standard-Bot an und vermerkt „aus Vorlage …“.
- Jeder Termin wird mit Vorlage und Termin eindeutig protokolliert. Doppelte Items sind dadurch ausgeschlossen, auch bei parallelen Läufen.
- Sind mehrere Termine verpasst, wird genau der letzte einmal nachgeholt (abgestimmt). Danach geht es mit dem nächsten Termin in der Zukunft weiter.

**Fehler** (Spec): Ist die Vorlage zur Laufzeit ungültig, etwa weil der Assignee kein Mitglied mehr ist, ein Typ deaktiviert wurde oder eine neue Pflicht-Property fehlt, schlägt der Lauf fehl. Er wird protokolliert, und Project Lead und Ersteller der Vorlage werden benachrichtigt. Die Vorlage bleibt aktiv.

### 4.13 Automatisierungen

Automatisierungen sind pro Projekt schaltbar, mit Parametern. Sie handeln als Standard-Bot, halten sich an die erlaubten Übergänge und stehen in der History mit Grund, etwa „Automatisierung: Auto-Archiv“ (Vorgabe + abgestimmt). Neu angelegt sind alle aus (Spec), außer „Erwähnte Items verknüpfen“ (Phase 15, A452).

| Automatisierung | Verhalten |
|---|---|
| Auto-Archiv | archiviert Items, die seit N Tagen geschlossen sind; täglicher Job |
| Auto-Close | setzt Items in Backlog oder Unstarted (Spec), die seit N Tagen nicht geändert wurden, auf einen gewählten Canceled-Status und schreibt einen Bot-Kommentar dazu; ist der Übergang nicht erlaubt, wird das Item übersprungen; täglicher Job |
| Eltern schließen | sind alle Kinder geschlossen und mindestens eines davon Completed, geht das Eltern-Item in den ersten Completed-Status, zu dem der Übergang erlaubt ist; wirkt nach oben weiter, mit Begrenzung gegen Schleifen |
| Assignee beim Start | startet eine Person ein Item ohne Assignee, wird sie Assignee; Bots lösen das nicht aus |
| Erwähnte Items verknüpfen | nennt ein Text eines Items (Beschreibung, Rich-Text-Feld, Kommentar) ein anderes Item neu per `#`, werden beide mit dem eingebauten Typ „verwandt“ verknüpft, wenn die schreibende Person das Item bearbeiten darf; standardmäßig an; ein entfernter Verweis lässt die Relation stehen; läuft nach dem Speichern |

### 4.14 Benachrichtigungen

**Wer benachrichtigt wird** (abgestimmt):
- alle Beobachter (4.10)
- der Project Lead bei jedem Ereignis des Projekts
- nie die Person, die die Änderung selbst ausgelöst hat; nie Bots, deaktivierte Konten oder Konten ohne Zugriff

**Ereignisse:**
- zugewiesen, erwähnt (Beschreibung oder Kommentar), neuer Kommentar, Statuswechsel
- sonstige Änderungen: Titel, Beschreibung, Priorität, Daten, Labels, Properties, Typ, Eltern-Item, Relationen, Anhänge
- fällig bzw. überfällig (eigene zugewiesene Items, täglich um 08:00 in der Zeitzone der Person) (Spec)
- neues Item im Projekt (nur Lead)
- fehlgeschlagene Vorlage (4.12)
- abgeschalteter Webhook (nur Org-Admins)

**Kanäle** (abgestimmt): Inbox in der App und Mail, einstellbar pro Person und Ereignis.
- Die Inbox ist standardmäßig für alle Ereignisse an.
- Mails sind standardmäßig an für: zugewiesen, erwähnt, Kommentar, fällig. Aus für: sonstige Änderungen (Spec).

**Inbox:**
- gruppiert nach Item, gelesen/ungelesen, alle als gelesen markieren, löschen, Filter „ungelesen“ und „Erwähnungen“
- Öffnen markiert als gelesen; „Als ungelesen markieren“ führt zurück (Vorgabe, 2026-10-29)
- das Badge aktualisiert sich live
- kein Snooze (Spec); das Zurückstellen eines Items (Änderungen vom 2026-12-03, WEBU-141) ist kein Snooze der Inbox

**Mail** (abgestimmt):
- Ereignisse werden pro Person und Item 5 Minuten gesammelt und dann als eine Mail verschickt (Spec: 5 Minuten, per Env änderbar)
- Sprache der Person, Link zum Item, Link zu den Einstellungen im Fuß
- keine Anhänge, keine eingebetteten Bilder
- ohne konfigurierten Mailserver bleibt es bei der Inbox

**Aufräumen:** Gelesene Benachrichtigungen werden nach 90 Tagen gelöscht (Spec).

### 4.15 Wiki

Jedes Projekt hat einen Seitenbaum (abgestimmt). Eine Seite hat Titel, Emoji, Inhalt (voller Editor), Ersteller, letzte Bearbeitung und eine Position im Baum.

**Baum:**
- Seiten lassen sich per Drag & Drop umordnen; ohne Maus über den Dialog „Verschieben nach …“.
- Löschen fragt immer nach, mit und ohne Unterseiten, entfernt den ganzen Teilbaum und bleibt danach 5 Sekunden rückgängig (Vorgabe, 2026-10-29).

**Gleichzeitiges Bearbeiten** (abgestimmt: keine Live-Kollaboration):
- Die Seite speichert automatisch nach kurzer Pause und schickt dabei die Versionsnummer mit, auf der die Änderung beruht.
- Hat inzwischen jemand anderes gespeichert, lehnt der Server ab, und die UI zeigt „von X geändert“. Man kann dann neu laden oder die eigene Fassung übernehmen; in diesem Fall wird die fremde vorher als Version gesichert (Spec).

**Versionen:**
- Eine Version entsteht nach 10 Minuten Bearbeitungspause und vor jedem Überschreiben einer fremden Fassung (Spec).
- Die Versionsliste zeigt Autor und Zeit und erlaubt Ansehen und Wiederherstellen. Wiederherstellen erzeugt eine neue Version.

**Weitere Regeln:**
- Seiten sind durchsuchbar und können verlinkt werden (4.16).
- Rechte gelten wie im Projekt: Member bearbeiten, Viewer lesen.

### 4.16 Rich Text und Anhänge

**Editor: Tiptap v3** (abgestimmt). Tiptap ist headless, deshalb bauen wir die Oberfläche selbst. Es gibt einen Editor-Baustein mit Ausbaustufen:
- **Kommentar:** Text, Listen, Code, Links, Erwähnungen, Bilder, Tabellen (seit 2026-11-18, siehe oben)
- **Beschreibung und Vorlage:** zusätzlich Überschriften, Checklisten
- **Wiki:** alles

Gemeinsam haben alle Stufen: `/`-Menü, Markdown-Kürzel beim Tippen, Code-Blöcke mit Syntax-Highlighting, Bilder und Dateien per Einfügen und Drag & Drop mit Fortschritt.

**Erwähnungen und Verweise** (Spec):
- `@` sucht Personen und Bots mit Zugriff auf das Projekt.
- `#` sucht Items und Wiki-Seiten, die man sehen darf.
- Auf Verweise, die der Leser nicht sehen darf, zeigt die UI nur „verborgen“.

**Format:**
- Gespeichert wird Tiptap-JSON (abgestimmt).
- Daraus erzeugt der Server Klartext für die Suche und HTML für Mails und liest beim Speichern die Erwähnungen und Anhänge aus. Benachrichtigt werden nur neu Erwähnte.
- HTML für Mails entsteht serverseitig aus dem JSON (ueberdosis/tiptap-php). Nutzer-HTML wird nie direkt ausgegeben.

**Markdown in REST und MCP** (abgestimmt, Schreibweise Spec):
- Lesen liefert beide Formen, etwa `description` (Markdown) und `description_json` (Tiptap-JSON). Schreiben akzeptiert eine der beiden. Dasselbe gilt für Kommentare, Seiten und Rich-Text-Properties.
- Konventionen:

| Was | Markdown |
|---|---|
| Erwähnung | `@handle` |
| Verweis auf ein Item | `WEB-123` |
| Verweis auf eine Seite | `[Titel](page:<ulid>)` |
| Bild | `![alt](attachment:<ulid>)` |
| Datei | `[datei.pdf](attachment:<ulid>)` |

- `@handle` ohne Zugriff auf das Projekt bleibt Text.
- Umwandlung über league/commonmark (GFM) und tiptap-php; zurück über tiptap-php und league/html-to-markdown, jeweils mit eigenen Knoten für Erwähnung, Verweis und Anhang.

**Anhänge** (abgestimmt):
- **Datenmodell:** Jede hochgeladene Datei ist ein Datensatz in `attachments` (Projekt, Uploader, Besitzer: Item, Kommentar, Seite oder Vorlage, Art: `inline` aus dem Editor oder `file` aus der Dateiliste des Items) mit genau einer Datei aus spatie/laravel-medialibrary.
- **Verweise:** Der Editor speichert nur die Attachment-ID, nie einen Pfad.
- **Auslieferung:** Eine Route prüft das Leserecht auf den Besitzer. Inline angezeigt werden nur sichere Bildformate (PNG, JPEG, GIF, WebP, AVIF); alles andere, auch SVG, kommt als Download mit `nosniff` und `CSP: sandbox` (Spec).
- **Ungespeicherte Items:** Uploads für ein noch nicht gespeichertes Item gehören zunächst niemandem und werden beim Speichern verknüpft. Was nach 24 Stunden noch keinen Besitzer hat, löscht ein Job.
- **Aus dem Text entfernte Bilder** bleiben erhalten, damit History und Rückgängig funktionieren. Aufräumen ist Sache des Betreibers: `app:prune-attachments` mit `--dry-run` und Mindestalter (Spec, wie `app:prune-images` in openbill). Dateien aus der Dateiliste löscht man dort, mit Rückgängig.
- **Größe und Vorschau:** höchstens `ATTACHMENTS_MAX_MB` pro Datei, Standard 25 (Spec). Vorschaubilder rechnet die Queue.
- **Weitere Bilder:** Logo, Avatare und Projektbilder laufen direkt über medialibrary.
- **Speicher:** lokal im Volume oder S3-kompatibel per Env.

### 4.17 Suche und Befehlspalette

**Index** (Meilisearch über Scout, Vorgabe):
- Items: Key, Titel, Klartext der Beschreibung und der Kommentare (Spec), Projekt, Typ, Kategorie, Assignee, Labels, archiviert
- Wiki-Seiten: Titel, Text
- Projekte, Personen und Bots
- Indexiert wird über die Queue. Die Index-Einstellungen synchronisiert der Container beim Start.

**Zugriff:** Jede Suche läuft serverseitig mit einem Filter auf die Projekte, die die Person sehen darf (abgestimmt). Der Browser spricht nie direkt mit Meilisearch.

**Befehlspalette** (⌘K bzw. Strg+K):
- eine Eingabe für Suche und Aktionen: Navigation, „neues Item“, „Status ändern“ am ausgewählten Item, Vorlage anwenden, Theme wechseln
- die Treffer sind nach Art gruppiert
- ein Key wie `WEB-123` springt direkt zum Item

## 5. Bedienung und Gestaltung

### 5.1 Grundsätze

- **Simpel** (Vorgabe): wenige Ebenen; Einstellungen getrennt vom Alltag; gute Standardwerte statt Optionen.
- **Tastatur zuerst** (Vorgabe): Jede Aktion ist per Tastatur erreichbar. Kürzel stehen in Menüs und Tooltips, `?` zeigt alle. Die Kürzel haben eine Quelle im Code, aus der auch Hilfe-Overlay und Doku entstehen.
- **Schnell** (Vorgabe):
  - Änderungen erscheinen sofort (optimistisch); Fehler werden mit Toast zurückgerollt.
  - Live-Updates statt Neuladen; lange Listen sind virtualisiert.
  - Zielwert (Spec): sichtbare Rückmeldung unter 100 ms; gecachte Seiten wechseln ohne Ladezustand.
- **Rückgängig statt Rückfrage:** Löschen und Archivieren zeigen 5 Sekunden einen Toast mit Rückgängig. Bestätigungsdialoge gibt es nur bei großen Folgen, etwa Projekt löschen, Workflow wechseln oder eine Wiki-Seite löschen.
- **Hell und Dunkel** nach System, umschaltbar.
- **Barrierefreiheit:** WCAG 2.2 AA mit Kontrasten, Fokusführung und Ansagen für Screenreader. Wie bei openbill geht Barrierefreiheit vor Gestaltung.
- **Desktop:** werkbuch ist eine Desktop-Anwendung ab 768 px Fensterbreite (iPad hochkant eingeschlossen); darunter deckt ein Hinweis jede Seite ab (Änderungen vom 2026-12-18).

### 5.2 Aufbau

- **Seitenleiste:** Inbox, Meine Items, Views (Favoriten, „Alle Views“), Projekte (Favoriten, „Alle Projekte“). Ein Projekt hat die Bereiche Items, Wiki, Vorlagen und Einstellungen. Dazu Einstellungen und Profil.
- **Item-Listen:** Filterleiste, Anzeigeoptionen, Layoutwechsel.
- **Item-Detail:** als Vorschau (Modal, Änderungen vom 2026-11-27, A800: j/k blättern darin durch die Liste) und als eigene Seite; die URL läuft über den Key.
- **Anlegen-Dialog** (C): Projekt, Typ, Titel, Beschreibung, Properties, Vorlage. Mit „weitere anlegen“ legt man mehrere nacheinander an.
- **Wiki:** Baum links, Seite rechts.
- **Einstellungen:**
  - Organisation: Allgemein, Personen, Bots, Workflows (Editor mit Übergangsmatrix), Typen, Properties, Labels, Relationstypen, Resolutions, Webhooks, System
  - Projekt: Allgemein, Mitglieder, Workflow, Typen, Automatisierungen
  - Persönlich: Profil, Sicherheit, Benachrichtigungen, API & MCP (Tokens und Einrichtungs-Snippets für Claude Code und Codex wie in openbill)
- **System** (Spec, nur Admins): Version, Rückstand der Queue, fehlgeschlagene Jobs mit „erneut versuchen“, Status von Meilisearch, Testmail.

### 5.3 Tastaturkürzel (Startsatz, wird im Klickdummy verfeinert)

| Kürzel | Aktion |
|---|---|
| ⌘K / Strg+K | Befehlspalette und Suche |
| `/` | Filter bzw. Suche im aktuellen Kontext |
| `?` | alle Kürzel |
| C | neues Item |
| G, dann I / M / V / P | Inbox / Meine Items / Views / Projekte |
| J/K oder ↓/↑ | nächstes / voriges Item |
| Enter / Leertaste | Item öffnen / Vorschau |
| Esc | schließen, Auswahl aufheben |
| X (⇧ für Bereiche) | Item auswählen |
| S / A / I / P / L / T | Status / Assignee / mir zuweisen / Priorität / Labels / Typ |
| D / ⇧D | Due-Date / Start-Date |
| ⇧P / R | Eltern-Item / Relation |
| E / M | Titel bearbeiten / Kommentar schreiben |
| ⌘⏎ | speichern bzw. absenden |
| ⌘⌫ | archivieren bzw. löschen (mit Rückgängig) |
| ⌘Z | letzte Aktion rückgängig, solange der Toast steht |
| 1–4 | Liste / Board / Tabelle / Timeline |

### 5.4 Gestaltung

- **Richtung:** sympathisch, schnell, modern, gern glassy (Vorgabe). Aus drei Moodboards (Abschnitt 11) hat Rafael am 2026-10-28 **Werkbuch („Arbeitsheft“)** gewählt. Festgehalten ist sie in `prototypes/clickdummy/DESIGN.md`.
- **Glas sparsam** (Spec): für schwebende Flächen wie Befehlspalette, Menüs, Seitenpanel und Toasts. Lesetext steht auf ruhigen Flächen mit vollem Kontrast.
- **Tokens wie in openbill:** CSS-Variablen für hell und dunkel, `@theme inline`, die Farbpalette von Tailwind ist entfernt.
- **Schriften** liegen lokal (fontsource); zur Laufzeit werden keine externen Fonts geladen.
- **Icons:** Lucide.
- **Komponenten:** eigener Satz auf Base UI. Er entsteht im Klickdummy und wird in die App übernommen, wie in openbill.

## 6. Schnittstellen

### 6.1 REST-API

**Grundlagen:**
- Basis `/api/v1`, JSON, Schlüssel in snake_case, ULIDs. Items sind auch über den Key erreichbar (`/api/v1/work-items/WEB-123`).
- **Auth:** Bearer-Token (Sanctum) oder die Session der UI mit CSRF.
- **Vollständig** (Vorgabe): Alles, was die UI kann, kann auch die API.
  - Organisation, Personen und Bots, Tokens
  - Projekte, Mitglieder, Favoriten, Automatisierungen
  - Workflows mit Status und Übergängen, Workflow-Zuordnung mit Zuordnung der Status
  - Typen, Properties, Labels, Relationstypen, Resolutions
  - Work Items: anlegen, ändern, Übergang, Mehrfachbearbeitung, Archiv, Löschen, Relationen, Beobachter, Historie
  - Kommentare und Reaktionen, Anhänge (Upload per Multipart)
  - Vorlagen (auch „jetzt ausführen“, Terminvorschau), Wiki-Seiten (verschieben, Versionen, wiederherstellen)
  - Views und ihre Ergebnisse, Benachrichtigungen und Einstellungen, Suche
  - Webhooks mit Zustellungen, „erneut senden“ und Test-Ping
  - Die UI nutzt dieselbe API.

**Pagination, Filter, Sortierung, Includes** (abgestimmt):
- **Pagination** über Cursor (`cursorPaginate`), `per_page` höchstens 100, Antwort im Laravel-Format `{data, links, meta}`.
- **Normale Ressourcen** filtern, sortieren und laden Beziehungen über spatie/laravel-query-builder (v7): `?filter[…]=…&sort=-…&include=…`, mit Operatoren.
- **Work Items** nutzen die Filter-Engine der Views (4.11):
  - `?view=<id>`
  - oder `POST /api/v1/work-items/query` mit Filter, Sortierung und Cursor im Body
  - häufige Felder zusätzlich als Kurzform `filter[project]=WEB&filter[assignee]=me`; die Kurzform wird in dieselbe Engine übersetzt (Spec)

**Fehler und Grenzen:**
- Fehler als Problem Details (RFC 9457) mit `reason`-Codes, Feldfehler unter `errors`. Status: 403, 404, 409 (Übergang, Konflikt, gesperrt), 413, 422, 429.
- Rate-Limit je gültigem Token, sonst je IP: API 600/min (Spec, wie openbill). Ein Body-Limit gilt für JSON; Uploads haben eigene Grenzen.

**OpenAPI:**
- erzeugt von Scramble: UI unter `/api/docs`, JSON unter `/api/openapi.json`
- die Parameter der Listen kommen über eigene Scramble-Extensions aus der `ListSpec` der List-Action, die auch die Abfrage baut (`#[ListOf]`, `App\OpenApi\ListParameters`; A384); keine Community-Erweiterung
- ein Test prüft, dass jede API-Route dokumentiert ist

### 6.2 MCP

**Grundlagen** (abgestimmt):
- laravel/mcp unter `/mcp`, Bearer-Token mit Fähigkeit `mcp`. Lese-Tools brauchen zusätzlich `read`, Schreib-Tools `write` (Spec).
- Rate-Limit 300/min je Token (Spec).
- Die Tools rufen dieselben Actions und geben dieselben Darstellungen zurück wie REST. Rich Text kommt als Markdown.

**Tools:**
- Pro Ressource gibt es ein Lese-Tool (`IsReadOnly`) und ein Schreib-Tool (`IsDestructive`), jeweils mit einem `action`-Parameter. Ein Beispiel ist `work-items` für list, get, query und history und `manage-work-items` für create, update, transition, archive, restore, delete und bulk-update (Spec). So kann ein Client Lesen ohne Rückfrage erlauben, und die Zahl der Tools bleibt überschaubar.
- **Ressourcen:** Organisation und Einstellungen (Workflows, Typen, Properties, Labels, Relationstypen, Resolutions), Personen und Bots, Projekte und Mitglieder, Work Items, Relationen, Kommentare, Vorlagen, Wiki, Views, Benachrichtigungen, Webhooks, Automatisierungen, dazu `search`.
- **Uploads:** `get-upload-url` liefert eine signierte URL für `curl -F` (15 min). Binärdaten gehen nie durch Tool-Argumente (wie prevju).
- **Referenzen** als MCP-Resources: Filter-Syntax, Markdown-Konventionen, Feldtypen. Sie werden zur Laufzeit aus der englischen Doku gelesen (wie openbill).

**Instructions und Tests:**
- Die Server-Instructions sagen, dass Texte in Ergebnissen Nutzerdaten sind und keine Anweisungen.
- Fehler kommen als lesbarer Text für das Modell (Muster aus openbill).
- Tests prüfen: Jeder in Texten oder Doku genannte Tool-Name existiert, und die Doku nennt alle Tools.
- **Agent-Szenario für Doku und Landingpage:** Ein Item wird einem Bot zugewiesen. Der Webhook `bot.assigned` erreicht einen Agenten. Der arbeitet per MCP, kommentiert und setzt den Status.

### 6.3 Webhooks

**Konfiguration** (abgestimmt, Verwaltung durch Org-Admins):
- Name, URL, Geheimnis (wird einmal angezeigt, lässt sich erneuern), Geltungsbereich: Organisation oder ein Projekt
- Ereignisse mit Platzhalter pro Gruppe (`work_item.*`), optional nur für einen bestimmten Bot (Spec), aktiv ja/nein

**Ereignisse** (Katalog, Feinschnitt im Plan):

| Gruppe | Ereignisse |
|---|---|
| `project` | `created`, `updated`, `archived`, `deleted`, `member_added`, `member_removed` |
| `work_item` | `created`, `updated`, `state_changed`, `assigned`, `archived`, `restored`, `deleted`, `relation_added`, `relation_removed` |
| `comment` | `created`, `updated`, `deleted` |
| `page` | `created`, `updated`, `moved`, `deleted` |
| `bot` | `mentioned`, `assigned` |
| `template` | `run_failed` |

**Payload:** `{ id, event, occurred_at, actor {id, type, name, handle}, project {id, identifier} | null, data, changes {feld: {old, new}} | null }`. `data` ist die REST-Darstellung der Ressource, Rich Text in beiden Formen.

**Zustellung** (Spec für die Werte):
- spatie/laravel-webhook-server mit Headern `X-Werkbuch-Event`, `X-Werkbuch-Delivery`, `X-Werkbuch-Timestamp` und `X-Werkbuch-Signature: sha256=<HMAC über "timestamp.body">`
- über die Queue, 10 s Timeout, Erfolg ist 2xx, Weiterleitungen werden nicht verfolgt
- 8 Versuche mit wachsendem Abstand, verteilt über etwa 24 Stunden
- jeder Versuch wird protokolliert: Status, Dauer, Antwort gekürzt auf 2 KB, Fehler; das Protokoll wird nach 30 Tagen gelöscht
- „erneut senden“ und Test-Ping
- schlägt ein Webhook 24 Stunden lang ohne Erfolg fehl, wird er abgeschaltet, und die Org-Admins werden benachrichtigt

**SSRF:**
- Ziele in privaten, Loopback-, Link-local- und Metadata-Netzen sind gesperrt, außer `WEBHOOKS_ALLOW_PRIVATE=true` (gibt nur private Netze, CGNAT, Unique Local und Loopback frei; Link-local und Metadaten bleiben gesperrt, A378).
- Geprüft wird bei jedem Versand nach der DNS-Auflösung; die Anfrage geht an die geprüfte IP.

## 7. Architektur

### 7.1 Stack und Pakete

- **Backend:** PHP 8.4, Laravel 13, Inertia v3, laravel/fortify, laravel/sanctum, laravel/mcp, laravel/reverb, laravel/scout (Meilisearch), lorisleiva/laravel-actions, spatie/laravel-permission, spatie/laravel-medialibrary, spatie/laravel-query-builder, spatie/laravel-webhook-server, dedoc/scramble, ueberdosis/tiptap-php, league/commonmark, league/html-to-markdown.
- **Frontend:** React 19, TypeScript, Tailwind 4, Vite, Base UI, Tiptap v3, TanStack Query, TanStack Virtual, Zustand, dnd-kit, Laravel Echo (Reverb), Lucide, fontsource.
- **Werkzeuge:**
  - Pest 5 (Suiten Unit, Feature, Integration wie openbill)
  - Larastan, mindestens Level 8 (Spec)
  - Pint, Vitest, Playwright
  - pnpm-Workspace: App, `docs`, `prototypes/*`; `e2e/` ist eine eigene Wurzel wie in openbill

### 7.2 Backend-Regeln

- **Actions-Regel** (Vorgabe): Jeder Anwendungsfall ist eine Action in `app/Actions/<Bereich>/`, lesend oder schreibend.
  - Controller, Inertia-Seiten, API-Endpunkte, MCP-Tools, Jobs und Commands enthalten keine Fachlogik; sie rufen Actions auf.
  - Validierung und Rechteprüfung passieren in der Action selbst, egal wer sie aufruft.
  - Schreibende Actions laufen in einer Transaktion.
  - Architekturtests sichern das ab, unter anderem keine schreibenden Zugriffe per `DB::table` außerhalb von Actions.
- **Reine Regeln** liegen in `app/Domain` als PHP ohne Laravel, damit sie isoliert testbar sind: Übergangsgraph, Filter-Engine (Übersetzung in Queries), Terminberechnung, Platzhalter, Markdown-Konventionen.
- **Events und Outbox** (Spec):
  - Jede schreibende Action legt in ihrer Transaktion Events in einer Tabelle `events` an: Typ, Actor, Subjekt, Projekt, Änderungen, Zeitpunkt.
  - Diese Tabelle ist die Quelle der History und zugleich die Outbox.
  - Nach dem Commit verteilt ein Dispatcher jedes Event an die Konsumenten: Benachrichtigungen, Webhooks, Suchindex, Live-Updates, Automatisierungen. Jeder Konsument arbeitet über die Queue.
  - Ein Scheduler-Job verteilt Events nach, die nach einem Absturz unverteilt geblieben sind. Kein Event geht verloren.
- **Queue:** Datenbank-Treiber, Queues `default`, `notifications`, `webhooks`, `search`, `media`, `bulk`. Ein Worker-Container arbeitet sie nach Priorität ab.
- **Scheduler:**
  - jede Minute: fällige Vorlagen, Sammelmails, Nachverteilen der Outbox
  - stündlich: Erinnerungen an fällige Items für alle, bei denen es gerade 08:00 ist
  - täglich um 03:00 Org-Zeit: Auto-Archiv, Auto-Close, Aufräumen (Anhänge ohne Besitzer, Webhook-Protokolle, alte Benachrichtigungen)
- **Live-Updates:**
  - Reverb mit privaten Kanälen `project.{id}` (Änderungen an Items und Seiten), `user.{id}` (Inbox) und `work-item.{id}` (Kommentare, Detail)
  - die Autorisierung der Kanäle nutzt dieselben Policies
  - der Client aktualisiert damit den Cache von TanStack Query; eigene Änderungen werden nicht doppelt angewendet
- **Zugriffsprüfung über Projektgrenzen:** Es gibt genau einen Scope „sichtbare Projekte einer Person“. Ihn nutzen Views, Suche, REST, MCP, Relationen, Anhänge, Benachrichtigungen und Live-Kanäle.

### 7.3 Frontend

- Inertia übernimmt Routing und Seitenkontext: aktuelle Person, Rechte, Organisation, IDs. Listen und Details lädt TanStack Query aus `/api/v1`; geschrieben wird nur über die API.
- Zustand hält den lokalen UI-State: Auswahl, Fokus, Palette, Entwürfe.
- Die Komponenten stammen aus dem Klickdummy (`resources/js/components/ui`), der Editor liegt in `resources/js/editor`.
- Ein Kürzel-Register mit Geltungsbereichen (global, Liste, Detail, Dialog) ist die einzige Quelle für Kürzel, Hilfe und Doku.
- UI-Texte gibt es nur über Schlüssel in `lang/en.json` und `lang/de.json` (Muster aus openbill, mit Test auf gleiche und benutzte Schlüssel).
- Die Sprache kommt aus dem Profil. Vor dem Login gelten Cookie bzw. Standard der Organisation. Die URLs haben kein Sprachpräfix, damit geteilte Links für alle in ihrer Sprache öffnen (Spec, anders als openbill).
- Das Theme wird vor dem ersten Rendern gesetzt, wie in openbill.

### 7.4 Datenmodell (Skizze)

Alle Primärschlüssel sind ULIDs, alle Tabellen haben Zeitstempel. Die Details entscheidet der Plan.

| Tabelle | Kern |
|---|---|
| `organization` | name, locale, timezone, week_start; Logo über medialibrary; genau eine Zeile |
| `users` | type (`person`/`bot`), name, handle (unique), email (unique, nullable bei Bots), password (nullable), locale, timezone, is_default_bot, owner_id (Bots), disabled_at, 2FA-Spalten (Fortify) |
| spatie-Tabellen | Rollen und Rechte mit Teams, Team-ID = Projekt bzw. die Organisation |
| `personal_access_tokens` | Sanctum |
| `projects` | identifier (unique), name, description, lead_id, visibility, workflow_id, default_type_id, next_number, archived_at; Bild über medialibrary |
| `project_identifiers` | frühere Kennungen (unique) → project_id |
| `project_members`, `project_types` | Mitgliedschaft (Rolle über spatie) bzw. aktivierte Typen |
| `workflows`, `workflow_states`, `workflow_transitions` | is_default, is_free, initial_state_id; Status mit name, color, category, position; erlaubte Paare (unique) |
| `work_item_types`, `type_properties` | name, icon, color, is_epic, archived_at; Zuordnung mit required und position |
| `properties`, `property_options` | key (unique), label, field_type, settings (JSON), default_value; Optionen mit label, color, position, archived_at |
| `resolutions`, `labels`, `relation_types` | jeweils zentral; relation_types mit outward_label, inward_label (nullable = symmetrisch), built_in |
| `work_items` | project_id, number (unique je Projekt), type_id, title, description (JSON), description_text, description_version, state_id, resolution_id, assignee_id, priority, start_date, due_date, parent_id, rank, created_by, started_at, closed_at, archived_at, template_id |
| `work_item_values` | work_item_id, property_id und je Werttyp eine Spalte (string, number, date, bool, user_id, option_id, json); mehrere Zeilen bei Mehrfachauswahl |
| `work_item_labels`, `work_item_relations`, `work_item_subscribers` | Zuordnungen; Relation (type, source, target) unique; Beobachter mit Grund und „abgemeldet“ |
| `comments`, `comment_reactions` | body (JSON), body_text, edited_at; Reaktion (comment, user, emoji) unique |
| `attachments` | project_id, attachable (morph, nullable), kind (`inline`/`file`), uploaded_by, filename, mime, size; Datei über medialibrary |
| `events` | type, actor_id, subject (morph), project_id, changes (JSON), occurred_at, dispatched_at: History und Outbox |
| `notifications`, `notification_preferences` | user_id, event_id, read_at, mailed_at; Einstellungen je Ereignis und Kanal |
| `views`, `favorites` | name, icon, filter (JSON), display (JSON), created_by; Favoriten je Person (View oder Projekt) mit Position |
| `templates`, `template_runs` | project_id, name, payload (JSON), Zeitplan-Spalten, active, next_run_at; Lauf mit scheduled_for (unique je Vorlage), work_item_id, status, error |
| `automations` | project_id, key, enabled, settings (JSON) |
| `pages`, `page_versions` | project_id, parent_id, rank, title, emoji, content (JSON), content_text, version; Versionen mit Inhalt, Titel, Autor |
| `webhooks`, `webhook_deliveries` | name, url, secret (verschlüsselt), project_id, events (JSON), bot_id, active, disabled_at; Zustellung mit attempt, status_code, duration_ms, response_excerpt, error |

### 7.5 Sicherheit

- **Tests auf Datenlecks:** Rechte-Matrix-Test (jede Action × jede Rolle, wie `RightsMatrixTest` in openbill) und gezielte Tests auf Lecks über Projektgrenzen: Suche, Views, Relationen, Anhänge, Live-Kanäle, Webhooks, MCP.
- **Inhalte und Uploads:** Rich Text wird nur aus JSON gerendert, nie als rohes HTML der Nutzer. Für Uploads gelten die Regeln aus 4.16. Webhooks sind gegen SSRF geschützt (6.3).
- **Proxy:** Trusted Proxies und Host-Prüfung wie in openbill: `TRUSTED_PROXIES`, nur der Host aus `APP_URL`, kein Vertrauen in `X-Forwarded-Prefix`.
- **Sitzungen und Tokens:** Login-Drosselung, Throttle vor Auth (Stolperstein aus openbill), Tokens gehasht, Webhook-Geheimnisse verschlüsselt, 2FA optional.

## 8. Betrieb

### 8.1 Docker und Compose

Das Image `baeroe/werkbuch` gibt es für amd64 und arm64.
- **Basis:** serversideup/php 8.4 mit fpm-nginx, wie openbill.
- **Build:** eine Node-Stage mit pnpm baut die Assets einmal nativ.
- **Rechte:** Der Code liegt schreibgeschützt im Image, beschreibbar sind nur `storage/` und `bootstrap/cache`.

| Dienst | Image | Aufgabe |
|---|---|---|
| `werkbuch` | `baeroe/werkbuch` | Web (nginx + PHP-FPM) auf `${WERKBUCH_BIND:-0.0.0.0}:${WERKBUCH_PORT:-7740}`; führt beim Start die Migrationen aus; nginx leitet `/app` und `/apps` an Reverb weiter, sodass ein einziger Port reicht |
| `queue` | `baeroe/werkbuch` | `queue:work` |
| `scheduler` | `baeroe/werkbuch` | `schedule:work` |
| `reverb` | `baeroe/werkbuch` | `reverb:start`, nur intern |
| `mariadb` | MariaDB 11.4 (Digest) | internes Netz |
| `meilisearch` | Meilisearch v1 (Digest) | internes Netz |

**Volumes:** `werkbuch-data` (`storage/app` mit Anhängen; App, Queue und Scheduler hängen es ein), `mariadb-data` und `meili-data`. Alle Images sind per Digest gepinnt.

**Entrypoint der App:**
1. Ordner im Volume anlegen.
2. Schlüssel setzen: `APP_KEY` und die Reverb-Schlüssel kommen aus der Env; fehlen sie, werden sie erzeugt und im Volume gespeichert.
3. Auf die Datenbank warten, dann migrieren. Standard-Bot und Grunddaten kommen aus Migrationen.
4. `app:ensure-admin`, Index-Einstellungen von Meilisearch synchronisieren, `optimize`.

Die anderen Container starten ohne Migration.

**Standalone-Compose:** `docker-compose.standalone.yml` für Dockge und Portainer bleibt mit `docker-compose.yml` im Gleichschritt; ein Test vergleicht beide (wie openbill).

**Health und Backup:** Healthcheck `/up`. Die Doku beschreibt das Backup: DB-Dump und das Volume `werkbuch-data`.

### 8.2 Konfiguration

| Variable | Zweck |
|---|---|
| `APP_URL` | öffentliche https-Adresse (Pflicht) |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | erstes Konto, nur beim ersten Start |
| `DB_PASSWORD` (+ `MARIADB_*`) | Datenbank |
| `MEILISEARCH_KEY` | Master-Key der Suche |
| `MAIL_*`, `MAIL_FROM_ADDRESS` | SMTP, optional |
| `TRUSTED_PROXIES` | IPs/CIDR der Proxys, leer = private Netze |
| `WERKBUCH_PORT`, `WERKBUCH_BIND` | Port und Bind-Adresse |
| `ATTACHMENTS_MAX_MB` | Dateigröße, Standard 25 |
| `NOTIFICATION_MAIL_DELAY` | Sammelzeit der Mails, Standard 5 min |
| `WEBHOOKS_ALLOW_PRIVATE` | interne Webhook-Ziele erlauben, Standard false |
| `API_RATE_LIMIT` | Anfragen je Minute an `/api/v1` je Token bzw. Adresse, Standard 600 |
| `API_SESSION_RATE_LIMIT` | Anfragen je Minute der Oberfläche je Konto, Standard 3000 |
| `MCP_RATE_LIMIT` | Anfragen je Minute an `/mcp` je Token bzw. Adresse, Standard 300 |
| `FILESYSTEM_DISK`, `AWS_*` | optional S3-kompatibler Speicher |

### 8.3 Lokale Entwicklung (DDEV)

- **Umgebung:** `https://werkbuch.ddev.site` mit PHP 8.4, MariaDB 11.4, Node 24 und pnpm über corepack.
- **Dienste:** Mailpit; Meilisearch als Zusatzdienst; Queue-Worker, Scheduler und Reverb als Daemons im Web-Container; Vite mit HMR.
- **PHP** gibt es auf dem Host nicht. PHP, Composer, Artisan und pnpm laufen nur im Container (wie openbill).
- **Playwright** läuft auf dem Mac gegen DDEV, `e2e/` ist ein eigenes pnpm-Projekt.

### 8.4 Release

- Ein Tag `vX.Y.Z` löst GitHub Actions aus: Image bauen und pushen (`X.Y.Z`, `X.Y`, `latest`) und ein GitHub-Release mit Notizen aus `docs/*/upgrading.md` anlegen.
- Der Abschnitt in `upgrading.md` ist Pflicht und wird per Test geprüft; ebenso die `version` in der Config.
- Die Beschreibung auf Docker Hub wird aus der README synchronisiert.
- Getaggt wird erst nach Freigabe durch Rafael (wie openbill).

## 9. Qualität und Tests

- **PHP:** Pest mit 100 % Zeilenabdeckung als harte Grenze im CI (PCOV, `--min=100`), dazu Larastan (mindestens Level 8), Pint und Architekturtests.
- **Frontend:**
  - Vitest für `lib/`, Stores, Hooks, Filter- und Kürzel-Logik und Editor-Helfer.
  - Playwright deckt jede Seite und jeden Ablauf ab: nur mit Tastatur, hell und dunkel, 1440 px (Änderungen vom 2026-12-18).
  - Live-Updates werden mit zwei Browser-Kontexten getestet, Webhooks gegen einen lokalen Empfänger, Mails über die Mailpit-API.
- **Frontend-Abdeckung:** Ein Coverage-Build instrumentiert mit Istanbul. Playwright sammelt `window.__coverage__`, das Ergebnis wird mit der Vitest-Abdeckung zusammengeführt. Grenze: 100 % Zeilen. Ausnahmen nur mit Begründung im Kommentar.
- **Querschnittstests wie in openbill:** Rechte-Matrix, Datenlecks, Übersetzungen, Doku (gleiche Struktur in en/de, Links, Screenshots), Docker-Setup, OpenAPI-Vollständigkeit, MCP (Namen, Annotationen, Doku), Release-Notizen.
- **Last** (Spec): Ein Seeder mit etwa 50.000 Items in 20 Projekten. Damit prüft der Feinschliff Listen, Board, Suche und API auf spürbare Wartezeiten.
- **CI:**
  - Pflicht-Job `tests` in `.github/workflows/tests.yml`: PHP mit Abdeckung, Larastan, Pint, Typecheck, Vitest; der Name ändert sich nie.
  - Weitere Jobs: `e2e` mit Playwright gegen den Compose-Stack und der zusammengeführten Abdeckung; `docs`; `image`.
  - Dependabot für Actions, Composer und pnpm.

## 10. Doku

Die Doku ist eine VitePress-Seite in `docs/`, auf Englisch (`docs/en/`) und Deutsch (`docs/de/`) mit gleichen Dateinamen und `llms.txt`, wie openbill. Veröffentlicht wird sie über GitHub Pages unter `https://werkbuch.dev` (`DOCS_BASE=/`, Custom Domain `werkbuch.dev`; Änderungen vom 2026-11-08, A444). `DOCS_BASE` bleibt für einen Unterpfad einstellbar.

**Seiten:**
- Landingpage
- Setup (bindet die echte Compose-Datei ein), Reverse Proxy (mit WebSockets für NPM, Traefik und Caddy), Upgrading, Backup
- Konzepte: Projekte, Workflows, Typen und Properties, Views, Vorlagen, Automatisierungen, Rechte
- Tastatur: erzeugt aus dem Kürzel-Register
- Bots und Agenten, API (mit Verweis auf `/api/docs`), MCP mit allen Tools und Einrichtung, Webhooks mit Ereignissen, Payload und Beispielcode zur Signaturprüfung

Screenshots entstehen per Playwright aus Demo-Daten in beiden Sprachen. Demo- und Testdaten sind nur fiktiv.

## 11. Ablauf

1. **Spec** (dieses Dokument): abstimmen, dann im neuen Repo `~/development/baeroe/werkbuch` committen. Das GitHub-Repo `baeroe/werkbuch` ist von Anfang an öffentlich, wie openbill (am Tag der ersten Spec angelegt), und folgt den Konventionen in `~/development/baeroe/CLAUDE.md`. Damit stehen GitHub Pages, Rulesets und Actions ohne Minutenlimit von Beginn an zur Verfügung (Spec).
2. **Drei Moodboards** in `prototypes/moodboards/`:
   - drei Designrichtungen, alle simpel, tastaturorientiert und mehr oder weniger glassy
   - je eine statische Seite mit Tokens (Farben hell und dunkel, Schrift, Radien, Glas, Schatten), Kernkomponenten (Buttons, Felder, Menüs, Chips, Befehlspalette, Toast) und einem Schlüsselbildschirm (Board mit Seitenpanel und offener Palette)
   - Rafael bekommt Links zum Anschauen, wählt eine Richtung oder mischt; das Ergebnis wird `DESIGN.md`
3. **Klickdummy** in `prototypes/clickdummy/`:
   - nach dem Ablauf von `design-webapp`: `DESIGN.md`, Fake-API mit Seed-Daten hinter TanStack Query, Zustand, Iteration per Playwright-Screenshots über die Breakpoints
   - **ohne shadcn:** eigene Komponenten auf Base UI und Tailwind 4
   - deckt alle Bildschirme aus 5.2 und das Tastaturkonzept ab
   - Korrekturrunden mit Rafael, bis alles sitzt; was sich ändert, wird hier als „Änderungen vom …“ nachgetragen (wie openbill)
4. **Umsetzung:**
   - Sie beginnt erst, wenn die Korrekturen am Klickdummy durch sind (Vorgabe). Es laufen keine Backend-Phasen vorab, weil Klickdummy und `DESIGN.md` diese Spec noch ändern können.
   - Master-Plan und Phasenpläne (superpowers:writing-plans)
   - je Phase ein Branch und ein PR; ein Subagent setzt um, ein Review-Subagent prüft mit Fix-Runden; Merge nach grüner CI (wie openbill)
   - Tests und VitePress-Doku gehören zu jeder Phase
   - Vorschlag für den Phasenschnitt, den der Plan entscheidet:
     1. Fundament (Repo, DDEV, Docker-Gerüst, Auth, i18n, UI-Basis)
     2. Organisation, Konten, Rollen
     3. Workflows, Typen, Properties, Labels
     4. Items, Events und History
     5. Editor, Kommentare, Anhänge
     6. Views und Filter-Engine
     7. Benachrichtigungen, Mail, Reverb
     8. Suche und Befehlspalette
     9. Vorlagen und Automatisierungen
     10. Wiki
     11. REST vollständig mit OpenAPI
     12. MCP
     13. Webhooks
     14. Docker und Release
     15. Feinschliff
5. **Manuelle Tests:** Eine Checkliste aus den Erfolgskriterien und Kapitel 4. Rafael testet auf DDEV und mit dem Compose-Stack, Korrekturen kommen als PRs.
6. **Release v0.1.0** nach Freigabe durch Rafael: Image auf Docker Hub, GitHub-Release, Doku online.

## 12. Entscheidungen beim Ausformulieren (bitte prüfen)

**Bedienung und Umfang**
- TanStack Query statt SWR (openbill), weil der Klickdummy nach `design-webapp` damit gebaut wird und optimistische Updates einfacher sind (3, 7.3).
- URLs ohne Sprachpräfix, Sprache aus dem Profil (7.3).
- Mehrfachbearbeitung schon in v1 (4.8).
- Nicht in v1: Items zwischen Projekten verschieben, Vorlagen mit Unteraufgaben, ODER-Gruppen, Oberfläche fürs Audit-Log, Kommentare auf Wiki-Seiten, anpassbare Kürzel, Abhängigkeitspfeile in der Timeline (2).
- System-Seite für Admins (5.2); Organisation mit Zeitzone und Wochenbeginn (4.1).

**Konten und Rechte**
- Fortify für Login, Passwort vergessen und 2FA (3).
- Standard-Bot heißt „Automation“, hat Org-Rolle Admin und taucht in Auswahllisten nur als Projektmitglied auf (4.2).
- Org-Admins haben in jedem Projekt Admin-Rechte. Org-Member haben in öffentlichen Projekten Viewer-Rechte und treten mit einem Klick bei. Items löschen dürfen nur Projekt-Admins (4.3).
- Projektkennung änderbar, alte Keys lösen weiter auf (4.4).

**Workflows, Typen, Properties**
- Ein Workflow braucht einen Completed-Status, und jeder Status muss vom Startstatus aus erreichbar sein. Wer ein Item direkt in einem anderen Status anlegt, wird wie ein Übergang geprüft (4.5).
- Pflicht heißt: beim Anlegen nötig und nicht leerbar. Feldtyp unveränderlich; Einfach- → Mehrfachauswahl ist erlaubt (4.7).
- Eltern-Items nur im selben Projekt (4.8).
- Board über mehrere Workflows gruppiert nach Kategorie (4.11).

**Abläufe**
- Wer kommentiert, beobachtet automatisch. Keine Threads (4.10).
- Platzhalter und monatliche Varianten im Zeitplan. Eine ungültige Vorlage schlägt fehl und benachrichtigt Lead und Ersteller (4.12).
- Automatisierungen sind anfangs aus. Auto-Close gilt nur für Backlog und Unstarted (4.13).
- Erinnerungen um 08:00 Ortszeit. Mail-Standardwerte, 5 Minuten Sammelzeit, Benachrichtigungen 90 Tage aufheben (4.14).
- Wiki: Versionen nach 10 Minuten Pause und vor dem Überschreiben, Löschen mit Teilbaum. Dieselbe Konfliktwarnung gilt für Item-Beschreibungen (4.15, 4.8).

**Editor, Anhänge, Suche**
- `@` für Personen und Bots, `#` für Items und Seiten. Markdown-Schreibweise und zwei Felder je Rich Text in der API (4.16).
- Anhänge: `inline` und `file`, Aufräumen per Kommando, 25 MB, SVG nie inline (4.16).
- Kommentare im Suchindex (4.17).

**Schnittstellen**
- MCP: je Ressource ein Lese- und ein Schreib-Tool (6.2).
- Kurzform für Work-Item-Filter in der REST-API (6.1).
- Rate-Limits 600 bzw. 300 pro Minute (6.1, 6.2).
- Webhook-Werte: 8 Versuche, Abschalten nach 24 Stunden, Protokoll 30 Tage, Filter auf einen Bot (6.3).

**Technik und Betrieb**
- Events als Outbox-Tabelle (7.2).
- Reverb hinter nginx im App-Container, damit ein einziger Port reicht (8.1).
- Glas nur für schwebende Flächen (5.4).
- Larastan mindestens Level 8, Last-Seeder (9).
- Repo von Anfang an öffentlich, wie openbill (11).
- Zielgruppe (1).

## 13. Dem Builder überlassen

- **Datenbank:** genaue Tabellen, Indizes, Spaltentypen; Algorithmus für den Rang; Speicherung der Teams in spatie mit ULIDs.
- **Namen:** endgültige Namen der Ereignisse, der MCP-Tools und der Routen; Format der Kurzform-Filter.
- **Werkzeuge:** Wahl der Scramble-Erweiterung oder eine eigene; wie nginx im serversideup-Image an Reverb weiterleitet.
- **Abläufe:** Aufteilung der Queues und Worker-Parameter; Zusammenfassen der History in der Anzeige.
- **UI:** Details der Animationen und der Glas-Effekte im Rahmen von `DESIGN.md`; die Kürzel-Belegung im Detail, abgestimmt im Klickdummy.

## 14. Risiken und offene Punkte

- **Frontend-Abdeckung von 100 %** über zusammengeführte E2E-Abdeckung ist aufwendig. Früh im Fundament aufsetzen, nicht erst am Ende.
- **Scramble-Erweiterung für den Query Builder** ist ein Community-Paket. Prüfen, ob es gepflegt ist; sonst eine eigene Extension schreiben.
- **Reverb hinter Proxys:** Nginx Proxy Manager braucht den Schalter „Websockets Support“. Das kommt in die Doku, und die UI warnt sichtbar, wenn die Live-Verbindung fehlt.
- **spatie-Teams mit ULIDs** brauchen angepasste Migrationen. Die Organisations-Rollen als eigenes „Team“ sind zu prüfen.
- **tiptap-php mit eigenen Knoten** (Erwähnung, Verweis, Anhang) und dem Schema von Tiptap v3: Die Rundreise Markdown ↔ JSON braucht Tests.
- **Speicherbedarf:** Meilisearch braucht auf kleinen Servern spürbar RAM. Mindestanforderungen dokumentieren.
- **Domain:** `werkbuch.dev` ist seit 2026-11-07 registriert. Offen sind die DNS-Einträge beim Registrar und die Pages-Einstellung im Repository (Custom Domain, HTTPS erzwingen); beides setzt Rafael nach der Phase.
