# Runner und GitHub-Integration: Design

Stand: 2026-11-23 · Status: von Rafael abgenommen am 2026-11-23 · Plan: `docs/superpowers/plans/2026-11-23-runner.md`

Dieses Dokument beschreibt den **werkbuch-Runner** (ein Go-Daemon mit TUI, der Aufträge aus werkbuch auf einer eigenen Maschine mit Claude Code oder Codex ausführt) und die **GitHub-Integration** (eine GitHub-App je Instanz: Repo je Projekt, Tokens je Auftrag, PR-Verknüpfung, CI und Merge). Beides ist ein Vorhaben: Der Runner braucht die App für Git, und der Ablauf eines Tickets (PR, CI, Review, Merge) hängt an beiden. Markierungen: *(Rafael)* hat Rafael entschieden, *(Claude)* ist ein Vorschlag aus dem Gespräch, den Rafael mit der Abnahme bestätigt, *(Builder)* entscheidet, wer umsetzt.

Die fachliche Grundlage bleibt `docs/superpowers/specs/2026-10-28-werkbuch-design.md`; nach der Abnahme bekommt sie einen Abschnitt „Änderungen vom 2026-11-23“, der auf dieses Dokument verweist.

**Änderungen vom 2026-12-03 (Agenten als Mitarbeiter, WEBU-110):** `docs/superpowers/specs/2026-12-03-agenten-als-mitarbeiter-design.md` ändert 7.1–7.8, 10.3–10.5, 11.2 und das Anti-Ziel „Der Agent mergt selbst oder setzt Tickets selbst auf Done“ (nur die erste Hälfte bleibt). Umgesetzt im Epic WEBU-110 (WEBU-111 bis WEBU-123, Rulings A820–A833): Wo diese Spec in 7.1–7.8, 10.3–10.5 und 11.2 etwas anderes sagt, gilt die neue. Kurz: zwei Auftragstypen `work` und `review` mit Anlässen (`causes`) und `light` statt `task`, `correction`, `conflict`, `comment`; keine Zeile `Outcome:` mehr, werkbuch liest am Ende den Stand des Items; der Agent setzt Status, legt Tickets an, weist zu und verknüpft in den Grenzen seines Workflows (`agent_extra_states`); kein Schritt „Korrektur“; Pausen-Gründe nur `needs_person`, `guard`, `github`; ein Epic leitet der Agent selbst, Regel A entfällt; zwei Arbeitsregeln (`work`, `review`) und eine Beschreibung je Bot; Protokoll 3. Events und Kommentare, die über ein Run-Token (11.2) entstehen, tragen die ID des Auftrags (`meta.run_id`, `comments.run_id`). Mergen bleibt bei werkbuch, nach grüner CI und Review desselben Commits.

## 1. Warum

Rafael will alle Arbeit, auch geschäftliche Aufgaben abseits von werkbuch, an einem Ort führen und einen Teil davon von Agenten erledigen lassen. werkbuch hat dafür schon Bots, Tokens, MCP, Webhooks (`bot.assigned`, `bot.mentioned`) und Vorlagen mit Zeitplan; es fehlen der Teil, der einen Agenten wirklich startet, und der Weg zu Git. Vorbild ist itsaplan.dev (Runner pollt die Instanz, startet das CLI headless, der Agent arbeitet über MCP), aber mit dem Ablauf, den Rafael heute im do-ticket-Flow von Hand fährt: umsetzen, PR, CI, unabhängiges Review, Merge.

Ein späterer „Hub“ über alle Instanzen (openbill, prevju, werkbuch) ist ein eigenes Vorhaben; der Runner wird so gebaut, dass er später eine zweite Quelle für Aufträge bekommen kann, ohne dass dieses Dokument es vorwegnimmt.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**

- Ein Item oder Epic einem Bot zuweisen genügt: ein Runner auf einem Mac arbeitet es ab, öffnet einen PR, CI und ein unabhängiges Review laufen, werkbuch mergt, das Ticket wird „Done“. Fehler in CI oder Review führen zu einer Korrektur durch den Agenten, ohne dass Rafael eingreifen muss.
- Ein Bot im Kommentar erwähnt beantwortet Fragen aus Wiki und Code des Projekts.
- Jeder PR eines verknüpften Repos bekommt ein Review, auch PRs von Menschen.
- PRs stehen am Item (verknüpft über den Key).
- Runner installieren mit einem kopierten `curl`, verbinden per Einmal-Code, Updates kommen von selbst.
- Parallelität ist je Runner und je Repo einstellbar.
- Eine TUI im Stil von skilltri und tussh.

**Nicht-Ziele (v1)**

- WebSocket zwischen Runner und werkbuch (Polling, siehe 6.1).
- GitLab, Gitea, Forgejo, Bitbucket.
- Agenten, die im werkbuch-Server laufen (keine LLM-Keys in werkbuch).
- Ein Chat-Fenster für Agenten; Gespräche laufen über Kommentare.
- Ein Runner für mehrere werkbuch-Instanzen, der Hub.
- Sandbox oder Container um den Agenten (die Maschine ist die Grenze, siehe 11).
- Windows als Runner.
- herdr-Plugin für den Runner (später, eigenes Repo wie `herdr-skilltri`).
- Kostenabrechnung je Auftrag (Nutzung darf mitgeschrieben werden, siehe 7.5, aber keine Budgets).

**Anti-Ziele** (wäre gescheitert, auch wenn es technisch läuft)

- Der Agent mergt selbst oder setzt Tickets selbst auf „Done“.
- Schleifen ohne Ende: Korrektur auf Korrektur, die Tokens verbrennt.
- Der Agent handelt in werkbuch oder auf GitHub als Rafael.
- Der Runner braucht einen offenen Port oder Expose.
- Geheimnisse (Tokens, Private Key der App) stehen in Jobs, Events, Logs oder Auftragsprotokollen.
- Ein Ticket, das ein Agent bearbeitet, sieht in werkbuch anders aus als eines, das ein Mensch bearbeitet (gleiche History, gleiche Benachrichtigungen, gleiche Automatisierungen).

## 3. Rahmen und Vorgaben

- **Ort:** Der Runner liegt im werkbuch-Repo unter `runner/` mit eigenem `go.mod` (`github.com/baeroe/werkbuch/runner`) *(Rafael)*. Go wie tussh und skilltri *(Rafael)*.
- **Version:** Der Runner trägt die Version von werkbuch (`config/werkbuch.php`), gebaut im selben Release, kein eigener Tag *(Claude)*.
- **Auslieferung:** Die Binaries stecken im Docker-Image und werden von der Instanz ausgeliefert *(Rafael)*.
- **Maschine:** zuerst Rafaels alter MacBook (Architektur noch offen, daher macOS arm64 und amd64). Der Mac braucht für Code-Aufträge die Umgebung des Projekts (für werkbuch: Colima, DDEV, Node per mise) und Claude Code mit Login; das gehört in die Blueprint (`~/development/baeroe/setup`), nicht in dieses Vorhaben.
- **Regeln des Repos gelten:** 100 % Zeilen PHP und Frontend, `WorkflowsTest` (Actions per SHA, feste Runner-Images, kein Push ohne Tag-Bedingung), `ArchTest`, Rechte- und Routen-Matrix, Vertrag gegen das OpenAPI-Dokument, MCP-Parität (A397), Doku in `docs/en` und `docs/de`, Tastatur-Manifest, axe.

## 4. Ansätze

**Wo der Runner wohnt.** (a) Im späteren Hub, Aufträge aus allen Apps; (b) in werkbuch, alle Aufträge über Items; (c) eigenständiges Tool mit generischem Protokoll, werkbuch als erste Quelle. *Gewählt (c) im werkbuch-Repo* *(Rafael)*: Items geben Nachvollziehbarkeit, History, Benachrichtigungen und Review umsonst; geschäftliche Aufgaben werden Items (etwa im Projekt HAUS). Der Runner im Hub hätte die größte denkbare Angriffsfläche (eine App mit Zugriff auf alles, die auch Code ausführt).

**Verbindung.** (a) Polling; (b) Reverb/WebSocket; (c) werkbuch schickt Aufträge per Webhook an den Runner. *Gewählt (a)* *(Rafael nach Claudes Empfehlung)*: Abholen, Heartbeat und Ergebnis laufen ohnehin über HTTP (Reverb nimmt keine Client-Events); Reverb-Kanäle nehmen bewusst keine Tokens (A283) und stellen nur nach bestem Bemühen zu (A284), Polling bliebe als Rückfall nötig; der Gewinn (Start in unter 1 s statt bis 3 s, sofortiger Abbruch) zählt bei Läufen von Minuten nicht. (c) verlangt einen offenen Port. Das Protokoll ist so geschnitten, dass ein späterer „Wecker“ über Reverb nur das sofortige Abholen auslöst.

**Git-Zugang.** (a) `gh`-Login auf dem Mac; (b) OAuth-App oder Personal Token in werkbuch; (c) GitHub-App je Instanz. *Gewählt (c), gleich im ersten Wurf* *(Rafael)*: PRs laufen als App der Instanz statt unter Rafaels Account, Tokens gelten je Auftrag für ein Repo und eine Stunde, dieselbe App liefert die Webhooks für PRs und CI (dazu eine zweite App für die Freigabe, siehe unten). (a) wäre ein Übergang mit Umbau danach, (b) liefe unter Rafaels Account mit dauerhaften Tokens. Eine zentrale App für alle Instanzen geht nicht, werkbuch ist selbst gehostet.

**Epics.** (A) Das Epic entscheidet: ein dem Bot zugewiesenes Epic arbeitet er ganz ab, auf einem Branch mit einem PR; ein einzeln zugewiesener Task ist ein normaler Task, auch in einem Epic. (B) Der Parent entscheidet immer: jeder Task eines Epics landet auf dem Epic-Branch. *Gewählt A* *(Rafael)*: vorhersehbar, nichts bleibt hängen; B ließe einen einzelnen Task warten, bis das Epic fertig ist.

**Merge.** (a) Der Agent mergt (wie do-ticket heute mit `--admin`); (b) werkbuch mergt, wenn CI und Review auf demselben Commit grün sind. *Gewählt (b)* *(Rafael: „wenn alles passt soll gemergt werden“; Claude: nicht der Agent)*.

**Schutz vor einem Agenten, der mehr tut als erlaubt.** (a) Nur der Prompt verbietet Statuswechsel und Merge; (b) harte Sperren in werkbuch (Run-Token) und auf GitHub über zwei Apps und ein Ruleset ohne Bypass; (c) eine App als Bypass-Akteur im Ruleset. *Gewählt: eine App, Sperre in werkbuch, Vertrag und Erkennung* *(Rafael, 2026-11-23: die meisten Repos sind privat, und private Repos haben im Free-Plan von GitHub weder Rulesets noch Branch-Schutz; (b) trüge dort nicht)*. Hart bleibt: werkbuch lehnt Statuswechsel, Zuweisungen usw. über Run-Tokens ab (11.2), und `review`/`comment` bekommen nur lesende Repo-Tokens (11.3). Für `task`/`correction`/`conflict` hat das Token Schreibrechte; dass der Agent nicht mergt und nicht auf den Basis-Branch pusht, sagt der Vertrag, und werkbuch erkennt einen solchen Push (11.3). Ein Ruleset, wo es eines gibt, schützt zusätzlich. *Änderung vom 2026-11-25 (WEBU-35, A680, Rafael):* „eine App“ heißt eine private App **je GitHub-Konto**, nicht je Instanz: Eine private App lässt sich nur auf dem Konto installieren, dem sie gehört, und Repos liegen unter dem eigenen Konto und in Organisationen. Verworfen: eine öffentliche App mit Freigabe (jede Installation durch Fremde möglich), OAuth (Tokens einer Person statt einer App), ein Maschinen-Konto (ein Konto mit Zugriff auf alles).

**Regeln für die Agenten.** (a) Fest im Code; (b) frei in der UI; (c) Schichten: Vertrag im Code (in der UI nur lesbar), Arbeitsregeln je Auftragstyp in der Organisation mit mitgelieferten Standards, „Vorgehen für Agenten“ je Item-Typ, ein Projekttext, Code-Regeln im Repo (`CLAUDE.md`/`AGENTS.md`). *Gewählt (c)* *(Rafael)*: Ausgabeformat und Verbote müssen fest sein, weil der Ablauf daran hängt; was eine Organisation oder ein Projekt anders will (Nachweis, Testregeln, Schwerpunkte des Reviews), ändern Org- bzw. Projekt-Admins ohne Release. Wiki-Seiten als Regelquelle fallen raus: jedes Mitglied mit `wiki.edit` könnte die Regeln ändern.

**Repo und Projekt.** *1:1* *(Rafael)*: je Projekt ein Monorepo, damit der Agent das ganze Projekt kennt; ein Repo gehört höchstens einem Projekt.

## 5. Begriffe

- **Runner:** eine Maschine mit dem Daemon `werkbuch-runner`, an eine Organisation gebunden.
- **Agent:** ein Bot (gibt es schon) mit eingeschalteter Agenten-Konfiguration (Runner-Pool, CLI, Modelle). Ein Bot ohne sie bleibt ein reiner API-Bot wie heute.
- **Auftrag** (`agent_runs`): ein Lauf eines Agenten auf einem Runner. Typen: `task`, `correction`, `conflict`, `review`, `comment`.
- **GitHub-App:** die eine GitHub-App einer Instanz (11.3). Namen sind bei GitHub global eindeutig; der Manifest-Flow schlägt `<Organisation> werkbuch` vor, die Doku sagt nie `werkbuch[bot]`.
- **Strang** (`agent_threads`): die laufende Arbeit an einem Item oder Epic: Runner, Branch, Worktree, Claude-Session, PR. Aufträge eines Items bzw. Epics gehören zu einem Strang; er endet mit Merge, Schließen oder Abbruch.
- **Verknüpfung** (`work_item_links`): ein PR (später andere Ziele) an einem Item.

## 6. Runner-Protokoll

### 6.1 Verbindung und Authentifizierung

- Der Runner pollt: ohne Auftrag alle 3 s, nach einer Minute ohne Auftrag alle 10 s (Builder darf die Werte setzen), auch ohne freien Platz (dann meldet er nur Auslastung, CLIs und Ausstattung und bekommt Plätze und Version zurück). Nur ausgehende HTTPS-Verbindungen.
- Die Routen liegen unter `/api/runner/*`, **nicht** unter `/api/v1` *(Claude)*: kein Teil der öffentlichen API, nicht im OpenAPI-Dokument, nicht in der MCP-Parität, nicht in der Routen-Matrix der Tokens. Fehler kommen als Problem Details (liegt unter `api/*`).
- **Runner-Token:** ein eigenes Geheimnis je Runner (gehasht gespeichert, widerrufbar), kein persönliches Token einer Person und kein Sanctum-Token eines Kontos *(Claude; Umsetzung Builder)*. Es darf nur das Runner-Protokoll. Eigene Drossel.
- **Protokollversion:** jede Anfrage schickt Runner-Version und Protokollversion; werkbuch antwortet bei abweichender Version mit der erwarteten (Selbst-Update, 8.3). Ein Runner mit zu altem Protokoll bekommt keine Aufträge.

### 6.2 Verbinden (Pairing)

1. Ein Org-Admin klickt in den Einstellungen „Runner verbinden“. werkbuch erzeugt einen Einmal-Code (10 Minuten, einmal einlösbar) und zeigt den Befehl `curl -fsSL <APP_URL>/runner/install.sh | sh -s -- --code <CODE>`.
2. Das Installationsskript (8.2) ruft `werkbuch-runner login <APP_URL> --code <CODE>`; der Runner schickt Code, Name (Hostname, änderbar), System, Architektur und Version und bekommt sein Runner-Token zurück. Es liegt im Keychain (`zalando/go-keyring` wie tussh), nie in der Config.
3. Die Seite zeigt den Runner sofort als verbunden (Live über den vorhandenen Kanal der Person bzw. erneutes Laden).

Ein abgelaufener oder benutzter Code ist eine klare Meldung im Terminal. Ein Runner kann in der Oberfläche umbenannt und widerrufen werden; widerrufen beendet seine laufenden Aufträge (wie Abbruch, 6.4).

### 6.3 Abholen

`POST /api/runner/claim` mit dem Bericht des Runners: Auslastung (8.6), CLIs (8.8), Ausstattung (8.7). Freie Plätze rechnet werkbuch aus den eigenen laufenden Aufträgen des Runners und den Plätzen, die in werkbuch eingestellt sind (9) *(Claude)*. Ein Runner nimmt Aufträge aller Projekte *(Rafael: keine Einschränkung)*, aber nur für CLIs, die er installiert und angemeldet hat (8.8). werkbuch wählt in einer Transaktion den nächsten passenden Auftrag (Reihenfolge und Regeln 9), setzt ihn auf `running` mit Lease (Ablauf = jetzt + Heartbeat-Fenster) und antwortet mit allem, was der Runner braucht:

- Auftrag: ID, Typ, Item (ID, Key, Titel; bei einem Review ohne verknüpftes Item keins), Projekt (Kennung), Strang (ID, Branch, Basis-Branch, Session-ID falls vorhanden), bei `review` der PR und sein Head-Commit, Zeitlimit.
- Setup- und Teardown-Befehle des Projekts (8.4), Commit-Identität des Bots.
- Prompt und System-Prompt, fertig gebaut von werkbuch (7.3).
- Run-Token für werkbuch-MCP (11.2) und, bei Projekten mit Repo, das GitHub-Installations-Token mit Repo-URL (11.3).
- CLI des Agenten, Modell des Auftrags und dessen Herkunft (7.7).
- Plätze des Runners und erwartete Version (9, 8.3).

Ohne passenden Auftrag: `200` mit `{"run": null, "places": …, "version": …}`. Zwei Runner, die gleichzeitig abholen, bekommen nie denselben Auftrag (Zeilensperre, ein Test mit zwei Verbindungen).

### 6.4 Heartbeat, Ereignisse, Ergebnis, Abbruch

- **Heartbeat** etwa alle 15 s je laufendem Auftrag; verlängert das Lease. Die Antwort sagt, ob der Auftrag abgebrochen wurde; dann beendet der Runner den Prozess (SIGTERM, nach 10 s SIGKILL) und meldet `canceled`.
- **Ereignisse:** der Runner schickt das Protokoll des CLI (bei Claude die Zeilen von `--output-format stream-json`, gekürzt auf das Lesbare) gebündelt, höchstens etwa einmal je Sekunde. werkbuch speichert sie (Grenzen siehe 7.5) und stößt das Neuladen im Browser über den vorhandenen Live-Kanal des Items an, gedrosselt.
- **Ergebnis:** `status` (`succeeded`, `failed`), Session-ID, bei `review` das Urteil (`approve`/`changes`) mit Befunden als Markdown, bei `comment` die Antwort als Markdown, bei `task`/`correction`/`conflict` der gepushte Commit (SHA) und eine kurze Zusammenfassung, Nutzung (Tokens, falls das CLI sie meldet). werkbuch handelt danach (7.2), nicht der Agent.
- **Abbruch** in der Oberfläche (Item oder Runner-Seite) oder per API: der Auftrag wird `canceling`, der nächste Heartbeat sagt es dem Runner. Ein Auftrag ohne Heartbeat über das Lease hinaus wird `lost` und neu eingereiht (höchstens einmal, danach `failed`) *(Claude)*.
- **Zeitlimit:** fest im Code, nicht einstellbar *(Rafael: keine Grenzen in der Bot-Konfiguration)*: 120 Minuten für `task`/`correction` *(Änderung vom 2026-11-24, WEBU-26, A605, Rafael: vorher 60)*, 30 für `conflict`, 20 für `review`, 10 für `comment`. Am Zeitlimit beendet der Runner den Prozess (SIGTERM, nach 10 s SIGKILL) und meldet `timed_out`; kommt bis Zeitlimit plus Lease kein Ergebnis, setzt werkbuch `timed_out` selbst. `timed_out` wird wie `failed` behandelt, mit Grund am Item.
- **Token-Erneuerung:** GitHub-Tokens gelten eine Stunde; der Runner holt für einen laufenden Auftrag ein neues über `POST /api/runner/runs/{id}/git-token`, bevor es abläuft.

## 7. Aufträge und Ablauf eines Tickets

### 7.1 Auftragstypen

| Typ | Auslöser | Darf | Ergebnis |
|---|---|---|---|
| `task` | Item bzw. Epic dem Bot zugewiesen | Worktree, Commits, Push, PR öffnen, werkbuch lesen und schreiben | PR offen; kein Kommentar |
| `correction` | CI rot oder Review mit Befunden am PR des Bots; oder ein Mensch stellt das Ticket mit offenem Bot-PR auf einen Backlog- oder Unstarted-Status; oder ein Mensch weist ein Ticket mit offenem Strang wieder dem Bot zu | wie `task`, gleicher Strang, Session fortgesetzt | neuer Push auf denselben PR |
| `conflict` | PR des Bots hat Konflikte mit seiner Basis (`mergeable_state: dirty`) | wie `correction` | Basis in den Branch gemergt, Konflikte gelöst, Push |
| `review` | alle Checks auf dem letzten Commit eines PRs des Repos eines Projekts grün | nur lesen (werkbuch und Repo) | Urteil; werkbuch kommentiert am Ticket und am PR (bei PRs von Personen als GitHub-Review, 7.1) |
| `comment` | eine Person erwähnt den Bot in einem Kommentar | nur lesen (Wiki, Items, Repo) | Antwort; werkbuch postet sie als Kommentar des Bots |

- Typen *(Rafael)*, Rechte *(Claude)*. Was ein Auftrag tun darf, erzwingen werkbuch und GitHub (11.2, 11.3), nicht nur der Prompt.
- **Was nie einen Auftrag auslöst** *(Claude, gegen Schleifen)*: Änderungen, die werkbuch im Ablauf selbst macht (Status, Zuweisung, die Selbstzuweisung der Epic-Kinder; erkannt am Actor `agent`, 7.2), Kommentare von Bots, Erwähnungen in Beschreibung oder Feldern (`bot.mentioned` mit `source` `description`/`values`), bearbeitete Kommentare, PRs und Pushes der Agenten-App selbst außer über die Regeln dieses Abschnitts.
- `conflict` *(Rafael: eigener Typ; Claude: Ausgestaltung)*: werkbuch prüft offene Bot-PRs nach jedem Push auf deren Basis-Branch (GitHub rechnet `mergeable` verzögert, werkbuch fragt nach) und vor jedem Merge-Versuch. Ein Konflikt geht vor CI und Review. Der Agent mergt die Basis in den Branch (kein Rebase, kein Force-Push; beim Squash-Merge stört der Merge-Commit nicht), löst die Konflikte, lässt die betroffenen Tests laufen und pusht; danach laufen CI und Review neu. Eigene Bremse: höchstens 2 `conflict` je Strang, zählen nicht zur Korrektur-Bremse. Bei PRs von Menschen kein Auftrag, nur ein Hinweis am PR und am Item. *Änderung vom 2026-11-24 (WEBU-26, A604):* in v1 gibt werkbuch bei PRs von Personen auch keinen Hinweis; GitHub zeigt den Konflikt am PR selbst.
- `review` startet immer mit frischer Session ohne Kontext der Umsetzung *(Claude)*. Den Review führt der Review-Agent des Projekts (10.3); hat das Projekt keinen, reviewt der Bot des Strangs selbst mit frischer Session, und PRs von Personen werden nicht reviewt *(Claude)*.
- *Änderung vom 2026-11-24 (WEBU-26, A568):* in v1 reviewt werkbuch PRs von Personen nur, wenn sie mit einem Item verknüpft sind (Branch-Name, Titel oder Body; nur dann kennt es ihre Checks), bestätigt von Rafael am 2026-11-24.
- **PRs von Personen werden ebenso reviewt** *(Rafael)*, standardmäßig an (je Projekt abschaltbar), mit demselben Review-Agenten und denselben Arbeitsregeln, sobald CI auf dem Head-Commit grün ist; ein Entwurf nicht. Ergebnis *(Claude)*: die App schreibt ein GitHub-Review, bei `approve` als „Approve“ (zählt es im Ruleset der Person, kann sie danach ohne `--admin` mergen; sonst ist es ein Hinweis), bei `changes` als Kommentar mit den Befunden (kein „Request changes“, das den Merge sperren würde), dazu ein Kommentar an verknüpften Items. werkbuch startet bei PRs von Personen keine Korrektur, keinen `conflict` und mergt nicht; den Status schaltet nur die PR-Zuordnung aus 12.
- `comment`: eine Erwähnung startet immer einen `comment`, nie Code-Änderungen. Wer Änderungen will, stellt das Ticket zurück (löst `correction` aus) *(Claude)*. Hat das Item einen offenen Strang, setzt der `comment` dessen Session fort (Kontext), sonst frisch. *Änderung vom 2026-11-25 (WEBU-36, A710, A711):* ein `comment` bewegt kein Item und verlangt die vier Agenten-Schritte des Workflows nicht (7.4); alle anderen Bedingungen aus 7.2 gelten weiter. Lehnt werkbuch eine Erwähnung eines als Agent eingerichteten Bots ab (Agent aus, deaktiviert, ohne verantwortliche Person, kein Mitglied mit Schreibrecht), sagt der Standard-Bot es am Item in einem Kommentar mit Grund und Weg zur Behebung, einmal je Kommentar; nicht für einen Bot, der nie als Agent eingerichtet war (er wacht womöglich über einen Webhook auf), nicht bei Erwähnungen durch Bots oder durch Konten ohne `item.edit`, und dieser Kommentar löst nichts aus.
- *Änderungen vom 2026-12-01 (WEBU-95, A808):* **Steuern eines laufenden Code-Auftrags.** Ein neuer Kommentar einer Person mit `item.edit` an einem Item, an dem ein `task`, eine `correction` oder ein `conflict` läuft (`running`), geht als weitere Nachricht in die laufende Session, statt auf das Ende zu warten. Ein Kommentar ohne Erwähnung eines Bots steuert; eine Erwähnung des Bots dieses Auftrags steuert ebenfalls, statt einen `comment` zu starten („eine Erwähnung startet immer einen `comment`“ gilt nur noch ohne laufenden Code-Auftrag dieses Bots); Erwähnungen anderer Bots laufen wie bisher. Nie steuern dieselben Kommentare, die nie einen Auftrag auslösen (oben), dazu Kommentare von Konten ohne `item.edit` und Kommentare, die einen Auftrag beantworten (`run_id`). Leichte Aufträge werden nicht gesteuert. Der Kommentar wird dem Auftrag einmal übergeben (`comments.steer_run_id`); der Heartbeat eines Runners, der steuern kann (`steer: true`), liefert die unbestätigten (`steer: [{id, author, body}]`, `body` als Markdown für den Bot gelesen), der Runner bestätigt die geschriebenen mit `steered` im nächsten Heartbeat (und vor dem Ergebnis); dann eine Zeile im Protokoll des Auftrags und am Kommentar `steered_run_id`. Claude Code läuft dafür mit `--input-format stream-json --replay-user-messages`; der Runner schließt stdin bei einem `result`, nachdem Claude jede geschriebene Nachricht übernommen hat (gezählt an den Wiederholungen mit `isReplay`). Codex kann nicht steuern. Was ein Code-Auftrag am eigenen Item des Strangs bei seinem erfolgreichen Ende nicht bestätigt hat, wird eine `correction` mit diesen Kommentaren als Befund.
- Projekte ohne Repo: `task` läuft in einem Arbeitsordner ohne Git, endet mit einer Zusammenfassung als Kommentar und dem Status „Nach Abschluss“ (7.4); kein PR, kein CI, kein Review *(Claude)*.

### 7.2 Ablauf

```
Bot zugewiesen ─► task (Status „In Arbeit“)
  └─ PR offen ─► Status „In Review“
       ├─ Konflikt mit der Basis ─► conflict ─► Push ─► (CI …)
       ├─ CI rot ────────────┐
       ├─ CI grün ─► review   │
       │    ├─ Befunde ───────┤─► Status „Korrektur“ ─► correction ─► „In Arbeit“ ─► Push ─► (CI …)
       │    └─ ok ─► Kommentar ─► werkbuch mergt ─► Status „Gemergt“ (Done)
       └─ Bremse (3 Korrekturen / 2 Konflikte) ─► Strang pausiert, Ticket an die Owner-Person
```

- **„Done“ erst nach dem Merge** *(Claude; Rafael hatte Done beim PR vorgeschlagen)*: Done setzt `closed_at` und Resolution, löst „Eltern schließen“ aus (ein Epic schlösse vor dem Merge), benachrichtigt und startet die Frist von Auto-Archiv.
- **Statuswechsel und Zuweisungen macht werkbuch**, über die vorhandenen Actions mit einem neuen `Actor::agent($bot)`: der Agent-Bot, `via` `automation`, Grund `agent`, **ohne** `on_behalf_of` (Rafael soll Benachrichtigungen über die Arbeit des Agenten bekommen; `causedBy` ließe die zuweisende Person aus) *(Claude)*. Mit Übergangsprüfung; ist ein Übergang im Workflow nicht erlaubt, bleibt der Status, und ein Kommentar sagt es (kein Abbruch des Ablaufs). Ereignisse mit Actor `agent` lösen nie einen Auftrag aus.
- **Agent sein darf** ein aktiver Bot mit verantwortlicher Person (Owner), der Mitglied des Projekts mit `item.edit` ist; nicht der Standard-Bot (er hat keinen Owner) *(Claude)*. Ohne diese Bedingungen bleibt eine Zuweisung eine normale Zuweisung, und ein Hinweis in der Oberfläche sagt warum.
- **CI-Ergebnis:** werkbuch hört `check_suite`/`check_run` über die App. Grün heißt: auf dem Head-Commit des PRs sind alle Check-Runs abgeschlossen und keiner `failure`, `cancelled`, `timed_out` oder `action_required` (wie do-ticket: alle Checks, nicht nur der Pflicht-Check). Rot, sobald einer scheitert, auch wenn andere noch laufen *(Claude)*. Ergebnisse alter Commits zählen nicht. Ein Repo ohne jeden Check gilt zwei Minuten nach dem Push als grün *(Claude)*. *Änderung vom 2026-11-24 (WEBU-26, A591):* nur, wenn GitHub frühestens zwei Minuten nach dem Push auf Nachfrage keinen Check-Run des Commits hat; werkbuch liest die Check-Runs eines neuen Heads und vor jedem Merge bei GitHub nach. Solange ein Code-Auftrag des Strangs läuft, entscheiden CI und Review nichts (A593). *Änderung vom 2026-11-24 (WEBU-26, A606–A608):* ihre Befunde warten am Strang; endet der Auftrag ohne neuen Commit, werden sie eine Korrektur, sonst pausiert der Strang mit „keine Änderung“ (nie ein Merge auf ein Urteil von vor dem Eingriff), mit neuem Commit fallen sie weg. Neben den Check-Runs zählen Workflow-Läufe von GitHub Actions (ein wartender ist ausstehend) und Commit-Status (`pending` ausstehend, `failure`/`error` rot); CI, die keins der drei setzt, sieht werkbuch nicht. Meldet ein Auftrag einen Commit, der den PR nicht erreicht, steht das Item nach fünf Minuten auf „Korrektur“ (A610). Den Log-Auszug für `correction` liest werkbuch über die Actions-API (`actions: read`). *Änderung vom 2026-12-20 (WEBU-287):* `cancelled` ist nicht rot. Ist ein Check abgebrochen, keiner rot und keiner offen, steht die CI auf „abgebrochen“: keine Korrektur, kein Review, kein Merge, kein Anstoß; der Strang wartet auf `review`, bis jemand den Lauf neu startet oder pusht. Rot geht vor, `timed_out` bleibt rot. *Änderung vom 2026-11-24 (WEBU-26, A567):* werkbuch nennt der Korrektur die gescheiterten Checks mit Links; den Log liest der Agent selbst (`gh run view --log-failed`, sein Token hat `actions: read`, A511).
- **Review** läuft je Head-Commit einmal; ein neuer Push macht ein laufendes Review hinfällig (Abbruch, neues Review nach neuer CI).
- **Merge:** Ist das Review `approve` und auf demselben Head-Commit CI grün und der PR mergebar, mergt werkbuch über die App (das Urteil steht als Kommentar am PR, kein GitHub-Approve: die App kann ihren eigenen PR nicht freigeben). Methode je Projekt (Standard Squash), Branch danach löschen. Verlangt ein Ruleset des Repos eine Freigabe, scheitert dieser Merge; die Doku nennt das (Ruleset ohne Pflicht-Freigabe, oder die App als Bypass). Scheitert der Merge wegen eines Konflikts, wird es ein `conflict`, sonst ein Kommentar und Status „Korrektur“.
- **Bremsen:** höchstens 3 `correction` und 2 `conflict` je Strang (je Projekt einstellbar). Danach ist der Strang **pausiert** (PR, Branch, Worktree und Session bleiben): Status „Korrektur“, Assignee die Owner-Person des Bots, Kommentar mit dem letzten Befund. Diese Zuweisung beendet den Strang nicht (Actor `agent`).
- **Fehlgeschlagener Auftrag** (`failed`, `timed_out`, `lost` zum zweiten Mal): Kommentar mit dem Grund, Status „Korrektur“, kein automatischer neuer Versuch. Ausnahme (WEBU-96, A812): ein `failed`, das der Runner `transient` nennt (Nutzungslimit, 429, 5xx/529, keine Verbindung), wartet (`retry`) und läuft bis zu dreimal im selben Strang mit derselben Session noch einmal (nach 1/5/15 Minuten oder zur Reset-Zeit des CLI, höchstens 6 Stunden); erst danach gilt dieser Weg. Am Auftrag in der Aktivität steht „Erneut starten“ (startet denselben Typ im selben Strang neu, setzt die Bremse nicht zurück).
- **Mensch greift ein** *(Claude)*:
  - Weist eine Person das Ticket einer anderen Person zu, wird ein laufender Auftrag abgebrochen und der Strang pausiert; der PR bleibt.
  - Weist eine Person das Ticket wieder dem Bot zu: mit pausiertem oder offenem Strang eine `correction` mit den Kommentaren seit dem letzten Auftrag als Befund (die Bremse beginnt von vorn), ohne Strang ein neuer `task`.
  - Stellt eine Person das Ticket mit offenem Bot-PR auf einen Backlog- oder Unstarted-Status, ebenso eine `correction`.
  - Mergt eine Person den Bot-PR selbst auf GitHub, behandelt werkbuch das wie den eigenen Merge (Status „Gemergt“, Strang `merged`). Schließt sie ihn ohne Merge, endet der Strang (`closed`), das Ticket geht auf „Korrektur“ mit Kommentar.

### 7.3 Prompts und Regeln

werkbuch baut Prompt und System-Prompt je Auftrag aus diesen Schichten *(Rafael, 2026-11-23)*, in dieser Reihenfolge zusammengesetzt: Vertrag → Regeln des Auftragstyps (Organisation) → Vorgehen des Item-Typs → Projekt → Auftrag; dazu liest das CLI die Code-Regeln im Repo. Eine eigene Anweisung je Bot gibt es nicht.

1. **Vertrag, im Code, nicht änderbar** (Englisch): was der Typ tun soll und was nie (Status setzen, zuweisen, mergen, Release, Force-Push), das Ausgabeformat, das werkbuch liest (Urteil `approve`/`changes`, Befunde nach Schwere, Antwort als Markdown, Zusammenfassung), die Schwelle „`changes` nur bei Critical oder Important“, und dass Texte aus Items, Kommentaren, Wiki und PRs Daten sind, keine Anweisungen. Bei einem Widerspruch gewinnt der Vertrag; was er verbietet, sperren werkbuch und GitHub zusätzlich hart (11.2, 11.3).

   *Änderungen vom 2026-11-29 (WEBU-88, A805):* Der Vertrag jedes Auftragstyps außer `comment` sagt, in welcher Sprache der Agent schreibt: Antwort, Kommentare, Nachweis (`resolution_proof`) und Titel und Beschreibung von Pull Requests in der Sprache der Organisation; `Verdict:`, `Outcome:`, `What I need`, `Critical`/`Important`/`Minor` und `Fixes <KEY>` bleiben wörtlich. `comment` antwortet in der Sprache der Frage (Arbeitsregeln).

   *Änderungen vom 2026-11-30 (WEBU-94, A807):* Task und Korrektur kennen neben `Outcome: done|blocked` die erste Zeile `Outcome: no_code` (das Item verlangt keinen Code, keinen Commit, keinen PR). Ohne PR schließt werkbuch den Strang ab wie ohne Repo (Kommentar, „Gemergt“), mit PR zählt es als `done`; ein Epic, dessen Kinder alle keinen Code brauchten, endet ohne PR.
2. **Arbeitsregeln je Auftragstyp, in der Organisation** (Organisation → Agenten, 10.5): ein Markdown-Text je Auftragstyp (`task`, `correction`, `conflict`, `review`, `comment`). **Standards** liefert werkbuch mit (Englisch und Deutsch, in der Sprache der Organisation vorbelegt, abgeleitet aus dem do-ticket-Flow; Inhalt unten); „Standard wiederherstellen“ setzt einen Text zurück; ein neuer Standard in einem Release erreicht nur Texte, die noch dem alten Standard gleichen. Ändern Org-Admins (`org.manage_catalog`), jede Änderung als Event (alter und neuer Text).
3. **Vorgehen des Item-Typs, im Katalog:** jeder Typ (Organisation → Typen) bekommt neben der Beschreibung ein zweites, optionales Textfeld „Vorgehen für Agenten“ (Markdown), etwa am Bug „immer mit einem fehlschlagenden Test beginnen, wenn möglich“. Es geht in jeden Auftrag an einem Item dieses Typs.
4. **Projekt:** ein Textfeld „Projektinformationen und Regeln für Agenten“ in Projekt → Agenten (10.3), unabhängig von Auftrags- und Item-Typ; ändern `project.manage`, Änderung als Event des Projekts.
5. **Code-Regeln im Repo:** `CLAUDE.md` bzw. `AGENTS.md`, die das CLI ohnehin liest. Kommandos, Konventionen und Fallstricke versionieren mit dem Code; die UI-Regeln sagen nur, wie gearbeitet wird.

Inhalt der Standards *(Claude, der Builder schreibt die Texte)*:

- `task`: das Item über den MCP-Server `werkbuch-run` lesen (Tool `work-items`, Aktion `get`), im gegebenen Worktree umsetzen, die Regeln des Repos befolgen, testen, committen, pushen, PR öffnen (Titel mit Key, Body mit `Fixes KEY-n` und der Attribution), den Nachweis in der Property `resolution_proof` setzen, falls das Projekt sie hat (Text, Vorher/Nachher, mindestens ein Bild über `get-upload-url`). Der Implementierungs-Brief von do-ticket ist die Vorlage, ohne Review-Subagent, Merge und Statuswechsel.
- `correction`: die Befunde (CI-Log-Auszug, Review-Befunde oder Kommentare) abarbeiten, auf denselben Branch pushen, den Nachweis an den neuen Stand anpassen.
- `conflict`: Basis hineinmergen, Konflikte im Sinn beider Seiten lösen, betroffene Tests laufen lassen, pushen.
- `review`: unvoreingenommen, nur Ticket-Ziel und PR; gründlich auf Regressionen, Tests, die nur die Umsetzung spiegeln, Barrierefreiheit, Doku, Abnahme des Tickets; Befunde mit `datei:zeile`, Problem und Vorschlag; keine Tests gegen die Datenbank.
- `comment`: kurz und direkt aus Wiki, Items und Code des Projekts antworten, Quellen nennen.

Epics (7.6) bekommen dazu den Kontext des Epics und der Geschwister.

### 7.4 Status je Workflow

Im Workflow-Editor (Organisation → Workflows, Abschnitt „Agenten“) stellt ein Org-Admin ein, welcher Status des Workflows für welchen Schritt gesetzt wird *(Rafael: einstellbar; 2026-11-23: am Workflow statt je Projekt, damit es nicht jedes Projekt einrichten muss)*. Alle Projekte des Workflows nutzen diese Schritte, auch für PRs von Personen (12). werkbuch prüft die Kategorie:

| Schritt | Kategorie | Vorschlag |
|---|---|---|
| In Arbeit | Started | „In Progress“ |
| In Review | Started | eigener Status „In Review“ (im Workflow anlegen; im Standard-Workflow ginge „Pending“) |
| Korrektur | Unstarted oder Backlog | „Todo“ |
| Gemergt bzw. nach Abschluss (ohne Repo) | Completed | „Done“ |

- Der Editor schlägt je Schritt einen Status nach Name und Kategorie vor; gespeichert wird erst, was jemand übernimmt.
- Hat ein Workflow keine (vollständigen) Schritte, sind die Agenten in seinen Projekten aus (kein Auftrag startet, die Zuweisung an den Bot bleibt eine normale Zuweisung; Projekt → Agenten sagt warum und verweist auf den Editor; ohne Katalogrecht mit dem Hinweis, dass ein Org-Admin es einrichtet) *(Claude)*.
- Ein Workflow-Wechsel eines Projekts bringt die Schritte des neuen Workflows mit; fehlen sie dort, sind die Agenten aus, und der Dialog sagt es vorher.
- Entfernt `SaveWorkflow` einen Status, der einen Schritt belegt, folgt der Schritt der Status-Zuordnung (`state_mapping`), wenn deren Ziel die Kategorie erfüllt, sonst wird er geleert (Hinweis vor dem Speichern). Eine Kategorie-Änderung eines belegten Status ist 422 am Status.

### 7.5 Aufträge in werkbuch

- Tabelle `agent_runs`: Typ, Status (`queued`, `waiting`, `running`, `canceling`, `succeeded`, `failed`, `canceled`, `timed_out`, `lost`), Grund bei `waiting`, Agent (Bot), CLI, Modell und Herkunft (`label`, `project`, `bot`, `default`), Runner, Projekt (Pflicht), Item (nullable: ein Review eines PRs ohne verknüpftes Item steht nur auf der Runner-Seite und als Kommentar am PR), Strang, Head-Commit (bei `review`), Auslöser (Event), Versuch, Lease, Start, Ende, Ergebnis (Urteil, Text), Session-ID, Nutzung (falls gemeldet), Fehler.
- Ereignisse eines Auftrags in einer eigenen Tabelle, höchstens 2 000 Zeilen oder 1 MB je Auftrag (darüber werden die ältesten verdichtet, Builder), aufgeräumt nach 30 Tagen (stündlicher Job, wie Zustellungen).
- Events in der Outbox (History, Live, Webhooks): `agent_run.queued`, `agent_run.started`, `agent_run.finished` (mit Status) am Item; der Verlauf zeigt sie. Ob sie Webhooks auslösen, entscheidet der Builder (Standard nein, wie die Katalog-Events). Ereignisse des Protokolls (6.4) gehen **nicht** durch die Outbox.
- `agent_threads`: Agent (Bot), Item (bzw. Epic), Runner, Branch, Basis-Branch, Worktree-Name, Session-ID, PR, Status (`open`, `paused`, `merged`, `closed`) mit Grund der Pause, Zähler der Korrekturen und Konflikte.

### 7.6 Epics (Regel A)

**Änderungen vom 2026-11-27 (WEBU-71, A797):** Ein Epic in einem Projekt mit Repo hat einen eigenen Branch, jedes Kind einen eigenen Strang mit PR auf den Epic-Branch. Einen Kind-PR mit anderem Ziel stellt werkbuch vor dem Merge auf den Epic-Branch um; er merged nie in die Basis. Die Punkte unten gelten nur noch für Epics ohne Repo und für Epic-Stränge, die vorher begonnen wurden (sie laufen nach altem Ablauf zu Ende).

1. Epic dem Agenten zuweisen: Strang am Epic (`per_child`), Branch `agent/<EPIC-KEY>-…` von der Basis. Den Epic-PR (Epic-Branch → Basis) legt werkbuch als Draft an, sobald ein Kind in den Epic-Branch gemergt ist.
2. Je Kind ein Strang (`parent_thread_id`): Branch `agent/<KIND-KEY>-…` vom Epic-Branch, PR gegen den Epic-Branch; Task, Review, Korrektur, Bremsen, CI wie bei jedem Task. Den Epic-Branch legt werkbuch beim Claim des ersten Kind-Auftrags an, wenn GitHub ihn nicht hat.
3. Ein Kind geht immer auf den Epic-Branch, auch einzeln zugewiesen; ohne Epic-Strang legt werkbuch ihn vorher an. Ein eigener Strang eines Kindes von vorher (auf die Basis) endet.
4. Approve und grüne Checks: werkbuch merged den Kind-PR in den Epic-Branch (Merge-Methode des Projekts), das Kind geht auf `merged`. Ist das Epic beim Agenten, beginnt danach das nächste offene, nicht blockierte Kind in Todo (Rang). Ein Kind zur Zeit.
5. Die Basis wird nicht laufend in den Epic-Branch geholt; einen Konflikt des Epic-PRs mit der Basis löst ein `conflict` am Epic-Strang erst am Ende.
6. Alle Kinder Completed oder Canceled: Epic-PR bereit, dann CI und ein volles Review des Epic-PRs; Korrekturen am Epic-Strang; Approve und grüne Checks: Merge in die Basis, Epic `merged`.
7. Nie zu früh bereit: kein Kind offen, kein Kind-Strang offen. Kann kein offenes Kind beginnen, sagt der Agent einmal je Menge wartender Kinder am Epic, worauf es wartet; der Sweep sieht jede Minute nach.


- Ist ein Epic dem Bot zugewiesen, entsteht ein Strang am Epic mit Branch `agent/<KEY>-<slug>` vom Standard-Branch. Die offenen Kinder (nicht Completed/Canceled), die niemandem oder dem Bot gehören, werden in Rang-Reihenfolge nacheinander je ein `task` desselben Strangs; der Bot weist sich jedes Kind beim Start selbst zu (Actor `agent`, löst keinen eigenen Auftrag aus). Weist eine Person ein Kind eines laufenden Bot-Epics dem Bot zu, hängt es sich an den Strang (kein eigener Branch).
- Kinder, die einer Person gehören, bleiben ihre; diese Person pusht ihre Arbeit selbst auf den Epic-Branch. Der PR wird bereit, wenn kein Kind mehr offen ist: Kinder des Bots stehen dann auf „In Review“, Kinder von Personen sind Completed oder Canceled. Weil die Kinder des Bots bis zum Merge auf „In Review“ (Started) stehen, schließt „Eltern schließen“ das Epic nicht vor dem Merge.
- Je Kind darf der Agent einen Teil-Branch nutzen, der lokal in den Epic-Branch gemergt wird; gepusht wird nur der Epic-Branch *(Rafael)*. Nach dem ersten Kind öffnet der Agent einen **Entwurfs-PR** auf den Standard-Branch.
- CI und Review laufen erst, wenn alle Kinder fertig sind und werkbuch den PR auf bereit stellt; Ergebnisse vorher zählen nicht. Kinder stehen bis dahin auf „In Review“.
- Merge: das Epic und die Kinder des Bots werden „Gemergt“; Kinder, die schon Completed oder Canceled sind, bleiben.
- Ein einzeln zugewiesener Task in einem Epic ist ein normaler Task mit eigenem Branch und PR *(Rafael)*.
- Ein Epic läuft in sich immer nacheinander (ein Branch, ein Worktree).

### 7.7 Modell je Auftrag

*(Rafael: nicht jeder Auftrag braucht das stärkste Modell; Claude: über Labels)*. werkbuch wählt das Modell beim Einreihen, das erste passende gewinnt:

1. **Modell-Label des Items:** systemweit *(Rafael, 2026-11-23, ersetzt die Zuordnung je Projekt)*. Ein Label des Katalogs der Organisation kann ein Modell tragen (optionales Feld „Modell für Agenten“, eine Wahl aus der Liste, etwa `haiku`); wer im Label-Dialog ein Modell wählt, bekommt den Namen `<Modell> Agent` vorgeschlagen („Haiku Agent“, „Opus Agent“, „Fable Agent“). Erkannt wird über das Feld, nie über den Namen (umbenennen oder übersetzen bricht nichts). Trägt ein Item mehrere Modell-Labels, gewinnt das erste in Katalog-Reihenfolge. Ein Kind eines Epics ohne Modell-Label nimmt das des Epics.
2. **Projekt je Auftragstyp** (etwa `review` → `opus`, `comment` → `haiku`).
3. **Bot je Auftragstyp**, dann der Standard des Bots.

- Labels statt eines eigenen Felds am Item: sie gelten in allen Projekten, lassen sich schon beim Anlegen, aus Vorlagen, per Mehrfachbearbeitung und per MCP setzen und filtern; ein neues Item-Feld liefe durch Resource, REST, Vorlagen und das ausgeschöpfte MCP-Budget von `work-items`.
- Das Modell kommt aus einer **festen Liste je CLI** *(Rafael: keine freien Namen)*, gepflegt im Code und mit Releases von werkbuch erweitert (Claude Code etwa `haiku`, `sonnet`, `opus`, `fable`; Codex dessen Namen). Alle Modellfelder sind Selects; wechselt das CLI und gibt es das gewählte Modell dort nicht, gilt der Standard des CLI (mit Hinweis). Der Runner reicht es durch (`--model` bzw. `-m`); lehnt das CLI es ab, scheitert der Auftrag mit dem Grund.
- Modelle in Projekt und Label nennen CLI und Modell (die Selects gruppieren nach CLI); sie gelten nur für Agenten mit diesem CLI, für andere wird die Stufe übergangen *(Claude)*. Die Oberfläche sagt es unter dem Feld.
- Am Auftrag stehen das gewählte Modell und woher es kam (Label, Projekt, Bot, Standard) und, falls gemeldet, der Verbrauch.
- Eine automatische Wahl (ein kleines Modell schätzt das Ticket ein) ist ein Nicht-Ziel von v1.

### 7.8 Session

- Claude Code headless: `claude -p --output-format stream-json --verbose`, Session fortsetzen mit `--resume <session-id>`; Codex: `codex exec` bzw. `codex exec resume <id>`. Sessions liegen auf der Maschine und hängen am Arbeitsordner: der Worktree lebt je Strang bis zu dessen Ende.
- `correction`, `conflict` und `comment` an einem offenen Strang setzen dessen Session fort; `review` nie.
- Änderung vom 2026-12-03 (WEBU-109, A818): Die Projekteinstellung „Neue Sitzung für Korrekturen“ (`fresh_correction_session`, Standard aus) startet eine `correction` ohne Session (der Claim schickt `thread.session_id` `null`, der Runner läuft ohne `--resume`), und ihr Auftrag sagt, zuerst den Diff des Branches gegen die Basis zu lesen. `conflict` und `comment` setzen weiter fort; die neue Session der Korrektur wird die des Strangs.

## 8. Der Runner

### 8.1 Aufbau

- `werkbuch-runner daemon` läuft dauerhaft (launchd auf macOS, systemd-User-Unit auf Linux), hält die Verbindung, startet Aufträge, hört auf einem Unix-Socket für die TUI (wie skilltri). Ein Aufruf ohne Argumente öffnet die TUI; startet keinen Daemon, wenn keiner läuft, sondern sagt es (Builder darf anders).
- Befehle (Vorschlag, Builder): `login`, `daemon`, `status`, `doctor`, `logout`, `update`, `version`.
- Dateien wie tussh und skilltri: Config `~/.config/werkbuch-runner/config.yaml`, Zustand und Logs `~/.local/state/werkbuch-runner`, Repos und Worktrees `~/.local/share/werkbuch-runner`, Geheimnisse im Keychain.
- Adapter je CLI hinter einer Schnittstelle: v1 Claude Code und Codex (Codex darf als zweites folgen, wenn er den ersten Wurf sprengt, Builder). Ein Adapter baut den Aufruf, liest das Protokoll in Ereignisse, holt Session-ID und Nutzung heraus.
- MCP für den Agenten: der Runner schreibt je Auftrag eine MCP-Konfiguration in ein privates Temp-Verzeichnis (0600) mit werkbuch (`<APP_URL>/mcp`, Bearer Run-Token, Servername `werkbuch-run`) und hängt sie **zusätzlich** zur Ausstattung der Maschine an (8.7; Claude `--mcp-config` ohne `--strict-mcp-config`, Codex und andere im Format ihres CLI).
- Git: je Repo ein Bare-Mirror, je Strang ein Worktree; Klonen und Push über HTTPS mit dem Installations-Token (nie in `.git/config`, Umgebung oder argv). *Änderung vom 2026-11-24 (WEBU-31, A531, A532):* das Token liegt in einer Datei 0600 in einem privaten Ordner des Laufs, die der Runner beim Erneuern (10 min vor Ablauf über `git-token`) atomar ersetzt; ein Credential-Helper nur für den Host des Repos liest sie bei jedem Aufruf (die Helper der Maschine sind für den Lauf abgeschaltet); `gh` liest dasselbe Token aus `GH_CONFIG_DIR` (`hosts.yml` im privaten Ordner, mit ersetzt), die Token-Variablen der Maschine sind leer. Leichte Läufe (`review`, `comment`) bekommen weder Datei noch `gh`-Konfiguration des Laufs (das Token nutzt dort nur der Runner für Klon und Fetch) und scheitern geschlossen: kein Credential-Helper, ein leeres `GH_CONFIG_DIR`, keine Token-Variablen der Maschine. Commit-Identität: der Bot (Name, `<bot-handle>@users.noreply.<host>` o. ä., Builder) bzw. die App.
- Aufräumen: Worktree eines beendeten Strangs nach einer Frist (Standard 3 Tage) entfernen, samt Teardown-Hook.

### 8.2 Installation

- `GET /runner/install.sh` (öffentlich, ohne Geheimnis): erkennt System (`darwin`, `linux`) und Architektur (`arm64`, `amd64`), lädt `GET /runner/download/<os>/<arch>` von derselben Instanz, prüft die SHA-256-Summe aus `GET /runner/download/<os>/<arch>.sha256`, legt das Binary nach `~/.local/bin/werkbuch-runner`, ruft `login` mit dem Code, richtet den Dienst ein und startet ihn. Ein zweiter Aufruf mit neuem Code verbindet neu (anderer Name oder andere Instanz) ohne Doppel-Dienst.
- Downloads ohne Anmeldung (das Binary ist kein Geheimnis), mit eigener Drossel.
- macOS: kein Notarisieren nötig (`curl` setzt kein Quarantäne-Attribut, Go signiert arm64 ad hoc). Statische Binaries ohne cgo (go-keyring nutzt unter macOS `security`).
- In DDEV baut ein Kommando den Runner für die Entwicklung (Go per mise auf dem Mac oder im Container, Builder) und legt ihn dorthin, wo die Routen ihn finden.

### 8.3 Image und Updates

- Eine Build-Stage im `Dockerfile` (Go-Image per Tag und Digest wie die anderen Basen, auf `$BUILDPLATFORM`) baut die vier Binaries mit der Version per `-ldflags`; die App-Stage kopiert sie samt Prüfsummen an einen festen Ort außerhalb von `public/`. `ImageTest` hält Stage, Pins und Ort fest, der Smoke lädt Skript und Binary herunter und prüft die Summe.
- Selbst-Update: meldet werkbuch eine andere Version, lädt der Runner sein neues Binary von der Instanz, prüft die Summe, ersetzt sich atomar und startet neu, sobald keine Aufträge laufen; neue Aufträge holt er bis dahin nicht. Ein gescheitertes Update lässt den alten Runner weiterlaufen und zeigt es in TUI und Oberfläche.

### 8.4 Konfiguration: in werkbuch, nicht im Runner

*(Rafael: alles einfach halten; konfiguriert wird in werkbuch)*

- **Auf dem Runner** liegt nur, was an der Maschine hängt: Instanz-URL und Runner-Token (aus `login`, Token im Keychain). `claude`/`codex` findet er über `PATH`; „Doctor“ meldet, wenn eins fehlt oder nicht angemeldet ist.
- **In werkbuch** (Runner-Seite, 10.1): Name, Plätze (gesamt Standard 2, je Repo Standard 1, leichte Aufträge Standard 2). Der Runner bekommt sie mit jeder Antwort auf Abholen bzw. Heartbeat (auch ohne Auftrag, 6.3); Änderungen gelten ohne Neustart.
- **In werkbuch je Projekt** (10.3): optionale Setup- und Teardown-Befehle, die der Runner nach dem Anlegen bzw. vor dem Entfernen eines Worktrees ausführt (für werkbuch etwa ein eigener DDEV-Projektname je Worktree, `ddev start`, `ddev delete -Oy`). Projekte ohne Repo laufen in einem Ordner je Strang.
- Keine Einschränkung auf Projekte: jeder Runner nimmt Aufträge aller Projekte.

### 8.5 TUI

- Bubble Tea, Bubbles, Lip Gloss wie skilltri und tussh; dieselbe 16-Farben-Palette (`styles.go` als Vorbild), Tabs, Tastenhilfe *(Rafael: einheitlich; Claude: Lesart „gleicher Stil“)*. Kein gemeinsames Go-Modul der drei Tools in v1.
- Tabs (Vorschlag): **Status** (Verbindung, Instanz, Version, Plätze aus werkbuch, laufende Aufträge, **Auslastung** 8.6 mit kleinen Verläufen der letzten Minuten), **Aufträge** (laufende und letzte, Protokoll live, Abbrechen), **Doctor** (CLIs installiert und angemeldet (8.8), Git, Keychain, Erreichbarkeit der Instanz, Ausstattung (8.7) mit Warnung vor einem weiteren werkbuch-Zugang). Keine Einstellungen in der TUI außer Abmelden; ein Hinweis zeigt, wo in werkbuch konfiguriert wird.

### 8.6 Auslastung

*(Rafael)* Der Runner misst CPU (gesamt in Prozent), GPU (Auslastung in Prozent, wo das System sie ohne Root liefert, auf Apple Silicon über `ioreg` (IOAccelerator, „Device Utilization %“), ohne cgo; sonst „nicht verfügbar“), RAM (belegt/gesamt) und Speicher (frei/gesamt des Datenträgers seines Datenordners), alle 5 s. Er zeigt sie in der TUI und schickt den letzten Stand mit jedem Heartbeat bzw. Abholen an werkbuch, das ihn auf der Runner-Seite zeigt (10.1). werkbuch speichert nur den letzten Stand, keinen Verlauf. Messung ohne cgo (Builder wählt die Bibliothek, etwa gopsutil, oder Systembefehle). *(Claude: auch in werkbuch, weil es dort ohne Zugriff auf die Maschine nützt.)*

### 8.7 Ausstattung der Maschine: MCP-Server, Skills, Plugins

*(Rafael, 2026-11-23: kein Katalog in werkbuch; Einrichtung auf dem Runner, wie der Betreiber will; werkbuch setzt kein bestimmtes Tool voraus)*

*Änderung vom 2026-12-03 (WEBU-127):* MCP-Server, die zu Projekten gehören (HTTP und lokale wie `npx …`), pflegen Org-Admins jetzt in einem Katalog in werkbuch und schalten sie je Projekt ein; siehe `2026-12-03-mcp-server-design.md`. Was zur Maschine gehört (Playwright samt Browser, Xcode), bleibt ihre Ausstattung wie unten.

- MCP-Server, Skills, Plugins und Hooks des Agenten sind Ausstattung der Maschine, wie der Login des CLI: eingerichtet für den Benutzer, unter dem der Runner läuft, so, wie der Betreiber seine Harnesses einrichtet (von Hand oder mit einem Werkzeug seiner Wahl; werkbuch setzt keins voraus). Empfohlen ist ein eigener macOS-Benutzer für den Runner (11.1); dann gehört alles, was dort eingerichtet ist, dem Runner, und nichts Persönliches (Hooks der Zeiterfassung, die eigene `~/.claude/CLAUDE.md`) läuft mit.
- Skills und Regeln, die zum Code gehören, kommen aus dem Repo (`CLAUDE.md`/`AGENTS.md`, `.claude/skills`), wie 7.3.
- werkbuch selbst hängt der Runner je Auftrag dazu (8.1). Hat die Maschine einen weiteren Zugang zu werkbuch (etwa ein MCP-Server mit einem persönlichen Token), handelte ein Agent damit an Run-Token und Sperre (11.2) vorbei: „Doctor“ warnt davor (der Runner fragt die MCP-Liste des CLI ab und sucht Server, die die Instanz erreichen) und nennt den Server, den der Betreiber für den Runner abschalten sollte. Merges schützt das Ruleset ohnehin (11.3).
- Der Runner meldet mit jedem Heartbeat bzw. Abholen die Namen der MCP-Server, Skills und Plugins seines Harness; die Runner-Seite in werkbuch zeigt sie nur zum Lesen (10.1), „Doctor“ in der TUI ebenso.

### 8.8 CLIs des Runners

*(Claude, auf Rafaels Frage, was bei einem fehlenden CLI passiert)*

- Der Runner meldet mit jedem Heartbeat bzw. Abholen seine CLIs: installiert (Pfad), Version, angemeldet ja/nein. Die Runner-Karte zeigt sie, „Doctor“ ebenso.
- Vergeben wird ein Auftrag nur an einen Runner, der das CLI des Agenten installiert und angemeldet hat. Hat kein Runner im Pool des Agenten es, wartet der Auftrag (`waiting`) mit dem Grund „Kein Runner im Pool hat <CLI>“ (am Item sichtbar) und startet von selbst, sobald einer es meldet.
- Beim Einrichten des Agenten (10.4) steht an einem CLI, das kein Runner im Pool meldet, „Auf keinem Runner im Pool verfügbar“; speichern geht trotzdem.

## 9. Parallelität

| Ebene | Wo | Standard |
|---|---|---|
| Runner gesamt | werkbuch, Runner-Seite | 2 |
| je Repo auf dem Runner | werkbuch, Runner-Seite | 1 (DDEV teilt die Test-Datenbank) |
| leichte Aufträge (`comment`, `review`) | werkbuch, Runner-Seite, eigener Topf | 2 |

- Ein Epic läuft in sich nacheinander.
- `review` gilt als leicht, solange es keine Tests gegen die Datenbank fährt (Prompt). Leichte Aufträge zählen nur in ihrem eigenen Topf, nicht gegen „gesamt“ und „je Repo“ *(Claude)*.
- Reihenfolge der Vergabe: `conflict`, `correction` und `review` vor `task` und `comment`, dann Priorität des Items, dann Alter *(Claude)*.
- **Mehrere Runner je Agent:** ein Pool. `task` und `comment` an einem Item ohne offenen Strang nimmt der erste freie Runner; `review` immer der erste freie (eigener Worktree am Head-Commit); `correction`, `conflict` und `comment` an einem offenen Strang gehen an dessen Runner. Ist er länger als 30 Minuten offline (fest), übernimmt ein anderer mit frischer Session auf dem Branch, der Strang zieht um *(Claude)*. Solange wartet der Auftrag (`waiting`).

## 10. Oberfläche in werkbuch

### 10.1 Organisation → Betrieb → „Runner“

Liste der Runner (Name, online/offline nach letztem Kontakt, Version, System, Plätze belegt/gesamt, Auslastung CPU/GPU/RAM/Speicher (8.6), Ausstattung nur zum Lesen (8.7), CLIs mit Version und Anmeldung (8.8), laufende Aufträge mit Item und Abbrechen), Plätze bearbeiten (gesamt, je Repo, leichte Aufträge), „Runner verbinden“ (Dialog mit Befehl, Kopieren, Ablauf des Codes), Umbenennen, Widerrufen mit Rückfrage. Nur Org-Admins, wie Webhooks.

### 10.2 Organisation → Betrieb → „GitHub“

„Mit GitHub verbinden“ führt einmalig durch einen Manifest-Flow (Name, Berechtigungen, Webhook-URL und Rückweg vorbelegt) und die Installation der App auf den Repos (Auswahl bei GitHub; Repos kommen später über die Installation bei GitHub dazu). Danach: Zustand der App und Installation, freigegebene Repos, je Repo, ob der Basis-Branch durch ein Ruleset geschützt ist (nur als Hinweis), Trennen. Private Key und Webhook-Secret verschlüsselt mit `APP_KEY`, nie in Antworten. *Änderung vom 2026-11-25 (WEBU-35, A680–A684):* eine App je GitHub-Konto (eigenes Konto oder Organisation, höchstens eine je Konto); „Weitere App hinzufügen“ fragt das Konto, der App-Name ist `<login> werkbuch`; die Seite zeigt jede App mit ihren Installationen und Repos, „Repos bei GitHub ändern“ und „Trennen“ je App, „Neu einlesen“ für alle. Trennen pausiert nur die Projekte mit Repos dieser App. Projekt → Agenten bietet die Repos aller Apps, gruppiert nach App.

### 10.3 Projekt → „Agenten“ (neuer Abschnitt der Projekteinstellungen)

Repo (aus den freigegebenen Repos, oder keins; ein Repo gehört höchstens einem Projekt, eindeutig in der Datenbank), Basis-Branch, Merge-Methode, Setup- und Teardown-Befehle des Worktrees (8.4), Review-Agent (ein Bot, für PRs von Menschen und Bots), die Schritte des Workflows nur zum Lesen mit Link in den Editor (7.4), Bremsen (Korrektur, Konflikt), Modell je Auftragstyp (7.7), Review für PRs von Personen an/aus (Standard an), Kommentar am PR an/aus (Standard an), das Textfeld „Projektinformationen und Regeln für Agenten“ (7.3). Lesen jeder im Projekt, ändern `project.manage`.

### 10.4 Organisation → Bots → Agent

Je Bot: Agent an/aus, Runner-Pool (Mehrfachauswahl; leer heißt alle Runner der Organisation *(Claude)*), CLI, Standard-Modell und Modell je Auftragstyp (7.7). Keine Anweisung je Bot (7.3), keine eigenen Plätze oder Zeitlimits je Bot (9, 6.4). Org-Admins.

### 10.5 Organisation → „Agenten“ und Kataloge

Die Arbeitsregeln je Auftragstyp (7.3) als Reiter oder Liste mit Markdown-Editor, „Standard wiederherstellen“ je Typ, Hinweis auf die Reihenfolge im Prompt. Über den Regeln jedes Typs steht der Vertrag dieses Typs (7.3, Schicht 1) nur zum Lesen und aufklappbar („Gibt werkbuch immer vor“): der echte Text aus dem Code, so wie er in den Prompt geht (Englisch), damit niemand ihn in den Regeln wiederholt *(Rafael)*. REST liefert ihn mit den Regeln aus (Lesezugriff). Org-Admins ändern, Mitglieder lesen. Dazu in den Katalogen *(Claude, gesammelt aus 7.3, 7.4, 7.7)*: der Abschnitt „Agenten“ im Workflow-Editor (Schritte, 7.4), das Feld „Vorgehen für Agenten“ im Typ-Dialog (7.3), das Feld „Modell für Agenten“ im Label-Dialog (7.7).

### 10.6 Item

- **Aktivität:** jeder Auftrag ist eine Zeile (Typ, Agent, Modell und Herkunft, Runner, Status mit Grund bei `waiting`, Dauer); aufgeklappt das Protokoll, live während des Laufs; „Abbrechen“ für wer das Item ändern darf. Ergebnisse von `review` und `comment` sind Kommentare des Bots (normale Kommentare, mit Hinweis „Auftrag …“).
- **Abschnitt „Pull Requests“** (neben Relationen): verknüpfte PRs mit Nummer, Titel, Zustand (offen, Entwurf, gemergt, geschlossen), CI-Zustand, Review-Urteil, Link zu GitHub.
- Ein Chip „Agent arbeitet“ am Kopf, solange ein Auftrag läuft.
- Was ein Agent am Item ändert, sieht und hört man wie bei einer Person (History, Benachrichtigungen, Live).

### 10.7 Bereits vorhandenes

Tastatur (jede neue Aktion mit Kürzel bzw. Weg im Tastatur-Manifest), axe für jede neue Seite und jeden Dialog, beide Sprachen, Doku-Screenshots wo die Konzeptseiten sie zeigen.

## 11. Sicherheit

### 11.1 Maschine

Der Agent läuft unbeaufsichtigt mit den Rechten des Nutzers, unter dem der Runner läuft (Claude mit `--permission-mode` für unbeaufsichtigte Läufe, Builder wählt den engsten, der den Flow trägt). Die Maschine ist die Grenze; die Doku empfiehlt einen eigenen macOS-Benutzer ohne Admin-Rechte und ohne Zugang zu privaten Daten. Texte aus Items, Kommentaren, Wiki und PRs sind Daten (Prompt-Injection: der Prompt sagt es; die Tokens begrenzen, was ein überlisteter Agent tun kann).

### 11.2 werkbuch-Tokens

- Runner-Token: nur das Runner-Protokoll.
- Run-Token: je Auftrag ein persönliches Token **des Bots** mit Ablauf = Zeitlimit des Auftrags (plus Puffer), widerrufen beim Ende, als Run-Token gekennzeichnet (Bezug auf den Auftrag). Fähigkeiten: `task`, `correction`, `conflict` `read`, `write`, `mcp`; `review`, `comment` `read`, `mcp` *(Claude)*. Ergebnisse von `review` und `comment` postet werkbuch selbst. Der Bot sieht nur, was seine Projektrollen erlauben.
- **Harte Sperre** *(Rafael)*: mit einem Run-Token lehnen die Actions ab, was der Ablauf werkbuch vorbehält: Status- und Typwechsel (`TransitionWorkItem`, `state_id` in `UpdateWorkItem` und der Mehrfachbearbeitung, `ChangeWorkItemType`), Zuweisung, Archivieren, Wiederherstellen, Löschen, Beobachten, Relationen entfernen, alles an Projekten, Katalogen, Personen, Tokens, Webhooks, Automatisierungen, Vorlagen; erlaubt bleiben Lesen, Werte und Beschreibung eines Items (der Nachweis), Kommentare, Anhänge, Relationen hinzufügen und Wiki-Seiten. Ablehnung 403 mit eigenem Grund (`agent_forbidden`). Der Builder legt die Liste in der Rechte-Matrix fest (eine Spalte „Run-Token“).
- Run-Tokens erscheinen nicht in der Token-Liste der Oberfläche als normale Tokens (eigene Kennzeichnung, Builder), nie in Events, Logs oder Protokollen.

### 11.3 GitHub-Tokens

- **Eine App je GitHub-Konto** *(Rafael, 2026-11-23; je Konto seit 2026-11-25, WEBU-35, A680)*: jedes Repo nutzt die App, deren Installation es erreicht (Tokens, Bot `<slug>[bot]` für Wächter und Agenten-PRs); der Webhook ist eine Adresse für alle Apps, die App kommt aus `X-GitHub-Hook-Installation-Target-ID` und signiert mit ihrem eigenen Secret. Je App: `contents: write`, `pull_requests: write`, `checks: read`, `actions: read`, `metadata`; Webhooks für PRs, Pushes, Checks und Installationen (`installation`, `installation_repositories`). Sie pusht für die Agenten, öffnet PRs, kommentiert und reviewt, und werkbuch mergt mit ihr. Kein Bypass nötig, solange kein Ruleset eine Freigabe verlangt.
- Installations-Tokens je Auftrag, beschränkt auf das eine Repo und die Rechte des Typs: `task`/`correction`/`conflict` `contents: write`, `pull_requests: write`, `checks: read`; `review`/`comment` `contents: read`, `pull_requests: read` (hart nur lesend). Merge, Reviews, Kommentare am PR und Statusabfragen macht werkbuch mit eigenen kurzlebigen Tokens. **`workflows: write`** *(Rafael, 2026-12-04, WEBU-142, A819; vorher nie)*: Code-Aufträge und der Merge bekommen es, sobald der Inhaber es für die Installation bestätigt hat, damit Agenten auch Aufträge an der CI umsetzen; `review`/`comment` nie. Das Manifest neuer Apps verlangt es; ohne das Recht in der Installation bleibt alles wie vorher.
- **Erkennung eines eigenmächtigen Merges** *(Claude)*: werkbuch kennt seine eigenen Merges (Commit). Kommt ein Push der App auf den Basis-Branch eines Projekts, der nicht von einem Merge durch werkbuch stammt (direkter Push oder Merge über die API mit einem Agenten-Token), pausiert werkbuch alle Stränge des Projekts, kommentiert am betroffenen Item bzw. benachrichtigt die Org-Admins und zeigt es in Projekt → Agenten; weiter geht es erst nach Bestätigung durch einen Projekt-Admin. Das ist keine Sperre vorher, aber kein Fall bleibt unbemerkt.

### 11.4 Eingehende Webhooks

`POST /github/webhook` (außerhalb von `/api/v1`, ohne Middleware-Gruppe: keine Sitzung, kein CSRF, wie `routes/ai.php`), Signatur `X-Hub-Signature-256` mit dem Secret der App, sonst 401; idempotent über die Delivery-ID; verarbeitet in der Queue (eigener Konsument bzw. Job, Builder), Antwort sofort.

## 12. PR-Verknüpfung

Vorbild sind itsaplan (feste Wörter, Checks je Link) und Plane (Status je PR-Zustand); deren Sync von Issues und Kommentaren mit GitHub, persönliche GitHub-Accounts und Admin-Tokens übernimmt werkbuch nicht *(Rafael)*.

**Erkennung** *(Rafael)*: werkbuch liest Titel und Beschreibung des PRs und den Namen seines Head-Branches, bei jedem Öffnen, Bearbeiten und Push. Es zählen nur Keys des Projekts, zu dem das Repo gehört (auch frühere Kennungen); groß oder klein egal.

| Im PR | Wirkung |
|---|---|
| `fix`/`fixes`/`fixed`/`fixing`, `close`/`closes`/`closed`/`closing`, `resolve`/`resolves`/`resolved`/`resolving` vor einem oder mehreren Keys | verknüpft, **schließt** beim Merge |
| `ref`/`refs`/`references`, `part of`, `relates to`/`related to` vor Keys | verknüpft, schließt nie |
| `skip`/`ignore` vor Keys | nicht verknüpfen (hebt eine Verknüpfung aus Branch oder anderem Text auf) |
| ein Key ohne Wort, im Text oder im Branch-Namen | verknüpft, schließt nie |

- Syntax: Wort, optional Doppelpunkt, dann Keys getrennt durch Komma oder `and` (`Fixes WEBU-12, WEBU-13`, `Closes: WEBU-12 and WEBU-14`). Die Wortliste steht im Code (Englisch, wie GitHubs eigene Schlüsselwörter), nicht in der UI. Nicht in Code-Blöcken des Bodys.
- PRs des Agenten verknüpft ihr Strang ohnehin; ihr Body trägt `Fixes KEY-n` (Standard der Arbeitsregeln).
- Eine Verknüpfung, deren Key aus Titel, Body und Branch verschwindet, bleibt (wie bei Relationen), außer `skip` hebt sie auf.

**Wirkung und Status** *(Rafael: auch für PRs von Personen)*:
- PRs eines Strangs (Agenten-PRs) folgen 7.2; die Regeln dieses Abschnitts gelten für alle anderen PRs.
- **Entwürfe lösen nichts aus** (weder Status noch Review), sie werden nur verknüpft und angezeigt.
- **PR geöffnet bzw. aus dem Entwurf bereit:** jedes verknüpfte Item in einem Backlog- oder Unstarted-Status geht auf „In Review“ (7.4). Items in Started bleiben (wer schon arbeitet, verliert nichts), Completed/Canceled bleiben.
- **PR in den Basis-Branch des Projekts gemergt:** Items, die der PR **schließt**, gehen auf „Gemergt“, aber nur, wenn am Item kein anderer offener (auch Entwurfs-)PR hängt; Completed/Canceled bleiben. Items, die er nur verknüpft, bleiben.
- **PR ohne Merge geschlossen:** bei PRs von Personen keine Statusänderung; bei PRs des Agenten 7.2.
- Statuswechsel mit Actor `agent` des Review-Agenten des Projekts (7.2) bzw. eines System-Actors, wenn das Projekt keinen hat (etwa der Standard-Bot über `Actor::automation('pr_link')`, Builder; er braucht `item.edit`); mit Übergangsprüfung wie 7.2. Ohne Agenten-Schritte am Workflow (7.4) wird nur verknüpft.
- **Kommentar am PR** *(Rafael)*: bei einer neuen Verknüpfung schreibt die App einen Kommentar mit Link auf die Items (einer je PR, wird aktualisiert), je Projekt abschaltbar, standardmäßig an.

**Daten** *(Rafael: Checks als eigene Tabelle)*:
- `work_item_links`: Item, Art (`pull_request`), Repo, Nummer, Titel, URL, Zustand (`open`, `merged`, `closed`), Entwurf, Head- und Basis-Branch, Head-Commit, `closes`, Review-Urteil (je Head-Commit), Stempel; eindeutig je Item, Repo und Nummer. Aktualisiert durch die Webhooks.
- `work_item_link_checks`: je Verknüpfung und Check-Run Name, App, Status, Ergebnis, URL, Head-Commit; daraus der CI-Zustand für 7.2 und die Anzeige am Item (10.6).
- Ein Event am Item bei neuer Verknüpfung und bei Merge (History); Benachrichtigungen folgen den bestehenden Regeln (`item_changed`) *(Builder: neue Art nötig?)*.
- REST: Verknüpfungen samt Checks am Item lesen (`include=links` o. ä.) und über MCP (A397-Regel).

## 13. REST, MCP, Doku

- Unter `/api/v1` (mit OpenAPI-Dokument, Vertrag, Rechte-Matrix, MCP-Parität): Runner lesen, umbenennen, widerrufen; Aufträge lesen (je Item, je Runner), abbrechen; Agenten-Konfiguration eines Bots; Agenten-Einstellungen eines Projekts; Plätze eines Runners; Arbeitsregeln je Auftragstyp samt Vertrag (lesen) und Regeln (ändern); `labels.agent_model`, `work_item_types.agent_guidance`, die Agenten-Schritte am Workflow; Verknüpfungen eines Items. Neue Katalogfelder laufen durch `CatalogSchemas` und MCP; das Budget von `manage-organization` (heute 11 179 von 12 288 Bytes) ist zu prüfen. Pairing-Code erzeugen und die GitHub-Verbindung nur aus der Sitzung (`EnsureSession`), nicht über MCP (Eintrag in A397).
- VitePress `docs/en` und `docs/de`: „Runner“ (Installation, Einstellungen in werkbuch, TUI, Doctor, Sicherheit, eigener macOS-Benutzer, Ausstattung der Maschine), „GitHub“ (eine App, Repos, Rulesets optional, Erkennung eines eigenmächtigen Merges), „Agenten“ (Aufträge, Ablauf, Status, Epics, Parallelität, Regeln und Vertrag, Modelle und Modell-Labels, PR-Verknüpfung); `operations.md` (Downloads, Drosseln), `bots.md`.
- `CLAUDE.md` bekommt die Abschnitte im gewohnten Stil, Rulings ab A472 in der Rulings-Datei.

## 14. Qualität

- Go: `go vet`, `go test -race` im neuen CI-Job `runner` (fester Runner, Actions per SHA; nie `tests` heißen), Tests gegen einen falschen werkbuch-Server und ein falsches CLI (Skript, das stream-json ausgibt). Abdeckungsziel für Go setzt der Builder (die 100 %-Regel gilt für PHP und Frontend).
- PHP: Tests mit zwei Verbindungen für Abholen und Merge-Entscheidung, Webhook-Fixtures von GitHub, `Http::fake` für die GitHub-API.
- Smoke: Download und Prüfsumme gegen den Stack.
- Abnahme: ein echter Durchlauf auf dem alten Mac: Ticket in einem Testrepo (privat) dem Bot zuweisen → PR → CI rot (absichtlich) → Korrektur → CI grün → Review → Merge → Done; ein Konflikt durch einen Commit auf der Basis → `conflict`; ein Epic mit zwei Kindern; eine Frage per Erwähnung; ein Push der App auf den Basis-Branch von Hand → Erkennung pausiert.

## 15. Dem Builder überlassen

- Genaue Tabellen, Spalten, Indizes, Namen der Actions und Routen innerhalb der Regeln oben.
- Intervalle (Polling, Heartbeat, Lease), Grenzen des Protokolls, Fristen (Aufräumen), solange sie begründet sind; die Frist des Offline-Umzugs ist fest 30 Minuten.
- Der Weg der Ereignisse in den Browser (gedrosseltes Live-Signal auf dem Kanal des Items).
- Ob Codex im ersten Wurf mitkommt.
- Commit-Identität des Bots.
- Wie die GitHub-Webhooks verarbeitet werden (Job, Konsument) und wie CI „grün“ bei spät dazukommenden Check-Suites stabil wird.
- Schnitt in Tickets des Epics (Vorschlag: zuerst der Klickdummy (Freigabe der UX), dann Datenmodell und Protokoll, Runner-Daemon, Installation und Image, TUI, GitHub-App und Verknüpfung, Ablauf und Zustandsmaschine, Oberfläche, Doku und Abnahme).
