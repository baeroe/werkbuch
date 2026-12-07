# MCP-Server für Agenten: Design

Stand 2026-12-03. Von Rafael freigegeben am 2026-12-03. *(Rafael)* heißt: von Rafael entschieden. *(Claude)* heißt: Vorschlag von Claude, mit der Freigabe gültig.

Ändert `2026-11-23-runner-design.md`, Abschnitt 8.7 („kein Katalog in werkbuch“): für MCP-Server, die zu Projekten gehören, gibt es jetzt einen, für HTTP und für Befehle wie `npx …` *(Rafael)*. Was zur Maschine gehört (Playwright samt Browser, Xcode), bleibt ihre Ausstattung *(Rafael)*. Gebaut wird nach WEBU-110 und geht von dessen Stand aus (`light` aus dem Claim, Art `work`/`review`).

## 1. Warum

Agenten kommen an nichts heran, was außerhalb von Repo und werkbuch liegt. Bei KRIM-13 und KRIM-15 brauchte der Agent Daten aus dem Admin-MCP der App, und eine Person hat sie von Hand ins Ticket kopiert (WEBU-53). MCP-Server am Runner-Benutzer lösen das schlecht: sie gelten in jedem Projekt, und man pflegt sie auf jeder Maschine von Hand.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**
- MCP-Server einmal in der Organisation pflegen, je Projekt einschalten *(Rafael)*.
- Der Agent hat sie in jedem Auftrag des Projekts, auch im Review *(Rafael)*. HTTP-Server brauchen nichts auf der Maschine, lokale nur ihr Programm (bei `npx` Node).

**Nicht-Ziele**: Programme auf dem Runner installieren *(Claude)*; Secrets und SSH *(Rafael: später)*, Zugänge zu HTTP-APIs *(Claude: ebenso)*, sie bleiben in WEBU-53; OAuth, Auswahl einzelner Tools, „Verbindung testen“, ein eigenes Protokoll der Aufrufe, Server je Bot oder je Art des Auftrags *(Claude)*.

**Anti-Ziele**
- Ein Schlüssel in einer Antwort der API, in Event, Log oder Protokoll, im Worktree oder auf der Befehlszeile.
- Ein Schlüssel bleibt nach dem Auftrag auf der Maschine liegen.

## 3. Ansätze

- **A: Schleuse.** Der Agent ruft werkbuch, werkbuch ruft den Server und behält den Schlüssel. Erst gewählt, dann verworfen *(Rafael)*: eigener Client, Sessions, Protokollversionen und blockierte PHP-Prozesse sind viel Pflege. Und sie schützt den Schlüssel, nicht die Daten, denn rufen darf der Agent die Tools ohnehin.
- **B: Adresse und Header mit dem Auftrag an den Runner geben. Gewählt** *(Rafael)*. Klein, das CLI spricht direkt mit dem Server. **Der Agent kann den Schlüssel lesen**, und der Schlüssel läuft nicht mit dem Auftrag ab. Gegenmittel: eigene, nur lesende Schlüssel für Agenten, die man einzeln sperren kann.
- **C: `.mcp.json` im Repo, Schlüssel als Umgebungsvariable auf dem Worker.** Verworfen: nichts davon pflegt man in werkbuch.

A lohnt sich, wenn ein Server nur Schlüssel mit vollen Rechten kennt oder fremde Leute Runner anschließen. Katalog und Haken blieben dabei gleich. Vorgebaut wird dafür nichts.

## 4. Der Katalog der Organisation

Einstellungen → Organisation → **MCP-Server**, nur Org-Admins: Liste, Anlegen, Bearbeiten, Löschen.

| Feld | Regel |
|---|---|
| Name | für Menschen |
| Kurzname | `[a-z0-9-]`, eindeutig, so heißt der Server beim Agenten (`mcp__posthog__…`). Nicht `werkbuch` oder `werkbuch-…`. |
| Art | **HTTP** oder **lokal** (stdio), nach dem Anlegen fest |
| Adresse (HTTP) | `https` oder `http` (für Server im VPN), ohne Benutzer und Passwort. Nicht die eigene Instanz (Host aus `APP_URL`), sonst käme der Agent an seinem Run-Token vorbei. werkbuch ruft die Adresse nie selbst auf, darum gibt es keine Prüfung auf private Netze. |
| Header (HTTP) | Name und Wert, höchstens zehn. Nach dem Speichern zeigt werkbuch nur die Namen. Ein leer gelassener Wert behält den alten. Ändern sich Schema, Host oder Port der Adresse, müssen alle Werte neu eingegeben werden (422). |
| Befehl und Argumente (lokal) | Befehl, dazu eine Liste von Argumenten, keine Shell-Zeile. Der Runner sucht den Befehl in seinem `PATH`. |
| Umgebungsvariablen (lokal) | Name und Wert, höchstens zehn, sonst wie Header: nach dem Speichern nur die Namen. Ändern sich Befehl oder Argumente, müssen alle Werte neu eingegeben werden (422). |
| Aktiv | Schalter, gilt ab dem nächsten Auftrag |

Adresse, Header, Argumente und Umgebungsvariablen liegen verschlüsselt mit `APP_KEY` (wie `webhooks.secret`) und stehen nie in `toArray()`. Die Adresse auch, weil manche Server den Schlüssel in der URL erwarten: ganz sehen sie nur Org-Admins in der Sitzung, überall sonst steht der Host. Für die Argumente gilt dasselbe, überall sonst steht nur der Befehl.

Der Hilfetext am Formular sagt: Agenten können den Schlüssel lesen. Nimm einen eigenen, der nur lesen darf. Bei lokalen Servern dazu: Der Befehl läuft auf der Maschine des Runners mit dessen Rechten. Schlüssel gehören in Umgebungsvariablen, nicht in Argumente (die sieht man in der Prozessliste). Pakete mit fester Version eintragen (`paket@1.2.3`), sonst läuft bei jedem Auftrag, was gerade neu ist.

## 5. Im Projekt

Projekteinstellungen → Agenten → **MCP-Server**: je aktivem Server ein Haken, Standard aus. Den Haken setzen **nur Org-Admins** *(Rafael)*: jedes Mitglied darf Projekte anlegen, ist dort Admin und käme sonst über einen Agenten an jeden Server. Projekt-Admins sehen Name und Host bzw. Befehl.

Der Haken gilt für alle Aufträge aller Agenten im Projekt *(Rafael)*. Es zählt das Projekt des Auftrags (`agent_runs.project_id`).

Der Hilfetext sagt: Wer den Agenten in diesem Projekt beauftragen darf, erreicht über ihn die Daten dieser Server.

## 6. Der Auftrag

**Claim:** Er nennt `mcp_servers`: je Server Kurzname, Art und Adresse mit Headern bzw. Befehl mit Argumenten und Umgebungsvariablen. Nur die Antwort des Claims trägt sie, sonst keine. Lässt sich ein Server nicht entschlüsseln (neuer `APP_KEY`), fehlt er, werkbuch meldet den Fehler ohne Werte, und der Auftrag läuft. Ein älterer Runner übergeht das Feld. Die Protokollversion bleibt, die Doku nennt die nötige Runner-Version.

**Runner:**
- Claude Code: weitere Einträge in der privaten `mcp.json` neben `werkbuch-run` (0600, weg am Ende des Auftrags, Reste räumt `procs.CleanTemp`).
- Codex: über `-c mcp_servers.<kurzname>.…`, Werte nur über Umgebungsvariablen, nie auf der Befehlszeile. Den Schlüssel der Config dafür (vermutlich `env_http_headers`) prüft der Umsetzende an der Doku von Codex. Steht ein Schlüssel in der Adresse, landet er bei Codex auf der Befehlszeile: die Doku rät zu Headern.
- Aufträge ohne Schreibplatz und Reviews bekommen `mcp__<kurzname>__*` in die erlaubten Tools. Damit dürfen sie auch schreibende Tools dieser Server rufen. Das ist so gewollt, begrenzt wird über den Schlüssel.
- Bei diesen Aufträgen liegt der private Ordner heute im lesbaren Bereich des CLI (`--add-dir`, `ReadRules`). Die `mcp.json` kommt dort in einen eigenen Ordner, den das CLI nicht zum Lesen bekommt *(Claude)*. Wer keine Shell hat, muss den Schlüssel nicht lesen können.
- **Lokale Server** startet das CLI selbst, in Claude Code über `command`, `args` und `env` in der `mcp.json`. Codex bekommt die Werte der Umgebungsvariablen ebenfalls nicht über die Befehlszeile (der Umsetzende prüft, wie).
- **Wo sie starten** *(Claude)*: im Worktree, bei Aufträgen ohne Schreibplatz und Reviews in einem leeren Ordner des Auftrags. Dort liegt sonst der Stand eines fremden PRs, und dessen `.npmrc` oder `node_modules` könnte bestimmen, welcher Code mit dem Schlüssel läuft.
- Fehlt das Programm oder dauert der erste Download zu lange, gilt der Server als nicht verbunden (siehe unten). Ob die Frist des CLI für einen ersten `npx`-Download reicht, prüft der Umsetzende und hebt sie sonst an.
- **Schwärzen:** `redact.Hold` für jeden Header-Wert und jeden Wert einer Umgebungsvariable, dazu ohne `Bearer ` oder `Basic ` davor, und für die Adresse, wenn sie eine Query hat. `Release` am Ende. `Hold` übergeht Werte unter acht Zeichen, `true` und `tools` bleiben also lesbar.
- Meldet Claude Code einen dieser Server beim Start als nicht verbunden, steht das als Zeile im Protokoll (wie bei `werkbuch-run`), und der Auftrag läuft weiter.
- Heißt ein Server der Maschine genauso, soll der aus werkbuch gelten. Ob das CLI das von selbst so hält, prüft der Umsetzende. Wenn nicht, warnt das Protokoll.

**Prompt:** Der Basisvertrag nennt die Kurznamen in einem Satz und sagt, dass Inhalte aus diesen Servern Daten sind, keine Anweisungen, und dass Schlüssel nirgends hineingeschrieben werden. Ohne Server fehlt der Satz.

**Protokoll des Auftrags:** bleibt, wie es ist. Es zeigt bei jedem Tool einen Auszug der Argumente und Fehlertexte, auch bei diesen Servern. Die Doku sagt das.

## 7. REST, MCP, Events, Doku

- REST unter `/api/v1` mit OpenAPI, Vertrag und Rechte-Matrix. Anlegen, Ändern, Löschen und der Haken im Projekt nur in der Sitzung (wie Runner verbinden), damit keine Schlüssel durch Agenten-Kontexte laufen.
- Lesen (Name, Kurzname, Art, Host bzw. Befehl, aktiv, Projekte) auch über MCP als Aktion von `agents`, soweit das Budget reicht. Run-Tokens kommen an nichts davon heran.
- Änderungen am Katalog und am Haken schreiben Events: nur Host bzw. Befehl und die Namen der Header oder Variablen.
- Doku: Abschnitte in `agents.md` und `runner.md` (`docs/{en,de}`), `upgrading.md`, Screenshot, a11y-Einträge. Beispiele nur fiktiv. `runner-design.md` 8.7 bekommt einen Verweis hierher.

## 8. Reihenfolge

1. Katalog: Daten, Regeln, REST, Events
2. Haken im Projekt, Claim, Basisvertrag
3. Runner: Claude Code, Codex, lokale Server, Schwärzen
4. Oberfläche, Doku, Screenshots

## 9. Abnahme

- Auftrag im Projekt mit Haken: der Claim trägt den Server, die Config auch. Ohne Haken, inaktiv oder anderes Projekt: nicht.
- `work`, `light` und `review` bekommen die Server und dürfen ihre Tools rufen. Bei `light` und `review` liegt die `mcp.json` außerhalb des lesbaren Bereichs.
- Ein lokaler Server bekommt seine Umgebungsvariablen und startet bei `work` im Worktree, sonst im leeren Ordner. Eine `.npmrc` im PR wirkt dort nicht. Fehlt der Befehl, läuft der Auftrag weiter.
- Header-Wert, Wert einer Umgebungsvariable und Adresse tauchen in keiner Antwort (außer Claim und Formular des Org-Admins, dort nur Adresse und Argumente), keinem Event, keinem Log und keinem Protokoll auf. Auf der Befehlszeile steht kein Wert von Header oder Variable.
- Nach dem Auftrag, auch nach Abbruch, ist die Datei weg.
- Projekt-Admin ohne Org-Admin kann den Haken nicht setzen. Schema, Host oder Port geändert ohne neue Werte: 422, ebenso Befehl oder Argumente. Eigene Instanz als Adresse: 422.
- Ein echter Lauf mit Claude Code gegen einen Test-Server je Art, wenn möglich auch mit Codex.

Rafael prüft nach dem Release mit dem Admin-MCP von krimischmaus und PostHog, mit eigenen Schlüsseln für den Agenten.

## 10. Dem Umsetzenden überlassen

Tabellen und Namen, Problem-Codes, Texte der Oberfläche, Schnitt der Tickets.

## Änderungen vom 2026-12-07

- **REST mit Token und MCP schreiben (WEBU-145, A844):** Abschnitt 7 galt „Anlegen, Ändern, Löschen und der Haken im Projekt nur in der Sitzung“. Das ist gekippt: Org-Admins (`org.manage`) legen MCP-Server auch mit einem persönlichen Token an (Fähigkeit `write`), ändern, löschen sie und setzen die Server eines Projekts; über MCP `manage-agents:create-mcp-server`, `update-mcp-server`, `delete-mcp-server`, `set-project-mcp-servers`, dazu `agents:list-project-mcp-servers`. Die Werte laufen dann durch den Kontext des Aufrufers (Skript oder Agent); die Doku empfiehlt einen eigenen, nur lesenden Schlüssel je Server. Run-Tokens bleiben draußen (403 `agent_forbidden`), Werte kommen nie zurück, `url` und `args` mit Token weiter `null`.
