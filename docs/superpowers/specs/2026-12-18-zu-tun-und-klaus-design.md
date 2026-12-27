# Zu tun, Rückfragen und Klaus: Design

Stand 2026-12-18, im Gespräch mit Rafael erarbeitet. *(Rafael)* heißt: von Rafael entschieden. *(Claude)* heißt: Vorschlag von Claude, mit der Freigabe bestätigt.

## 1. Warum

Bob arbeitet viele Tickets parallel ab. Rafael bekommt dabei nicht mehr mit, wann er selbst der Engpass ist: Ein Ticket hängt, oder ein Agent braucht eine Entscheidung, und beides geht im vollen Board und in der Inbox unter. Die Inbox hat gerade 5 500 ungelesene Meldungen. Den größten Teil davon erzeugen Automatisierungen, etwa `link_references`: Der Rückblick HAUS-23 nennt viele Tickets, daraus werden Relationen, und jedes beobachtete Ticket meldet „Relation geändert“. Die Inbox zählt Ereignisse und keine Aufgaben *(Rafael)*.

Dazu fehlt jemand, der den Betrieb im Blick hält: CI, die wegen GitHub scheitert, ein Trigger, der nicht feuert, ein Backlog, das wächst. Heute macht das Rafael von Hand oder gar nicht. Releases setzt er ebenfalls von Hand.

Erfolg heißt: Rafael öffnet werkbuch und sieht eine kurze Liste „Zu tun“. Ist sie leer, ist nichts von ihm gefragt. Alles Offensichtliche erledigt Klaus, der Manager-Agent, ohne ihn.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**
- „Zu tun“: eine kurze, zustandsbasierte Liste dessen, wo die Person gerade der Engpass ist. Ein Eintrag verschwindet, wenn die Sache erledigt ist, nicht durch Lesen *(Rafael)*.
- Rückfragen: Ein Agent braucht etwas von einer Person. Das kann eine Entscheidung mit Buttons sein oder eine Eingabe, etwa einen Text oder ein Geheimnis. Die Antwort geht an den Agenten *(Rafael)*.
- Ein Dashboard als Startseite zeigt „Zu tun“ und was die Agenten gerade tun *(Rafael)*.
- „Zu tun“ und Rückfragen lassen sich vollständig über REST und MCP lesen und beantworten, für hausshome und Lotse *(Rafael)*.
- Klaus, ein Manager-Agent, der sich klar vom Entwickler-Agenten unterscheidet: Er hält den Betrieb am Laufen und das Backlog leer und bereitet Rafaels Entscheidungen vor *(Rafael)*.
- Releases über Klaus: Er schlägt die Version vor, Rafael gibt mit einem Klick frei, und werkbuch setzt den Tag *(Rafael)*.
- Ein Vorher/Nachher-Block in jedem Rich Text (Beschreibung, Lösung, Kommentare, Wiki) *(Rafael)*.
- werkbuch wird reine Desktop-Anwendung. Die mobile Oberfläche und ihre e2e-Projekte fallen weg *(Rafael)*.

**Nicht-Ziele**
- Mail oder Push für „Zu tun“. Abgerufen wird es über die API, etwa durch hausshome oder Lotse *(Rafael)*.
- Eine native App. Sie kommt später und eigenständig *(Rafael)*.
- Die Inbox abreißen. Sie wird zum ruhigen Verlauf, ein Abriss kann folgen, wenn sie ungenutzt bleibt *(Rafael)*.
- Klaus schreibt keinen Code und öffnet keine PRs. Das bleibt Bobs Arbeit *(Claude)*.
- Mehrere Manager je Organisation *(Claude)*.

**Anti-Ziele**
- Eine „Zu tun“-Liste mit Lärm. Taucht dort etwas auf, das keine Handlung von Rafael braucht, ist sie gescheitert wie die Inbox.
- Ein Klaus, der sich im Kreis dreht oder still Dinge tut, die eine Entscheidung gebraucht hätten.
- Ein Klaus mit veraltetem Wissen über werkbuch. Stößt er nach einer Änderung am Ablauf das Falsche an, ist er schädlich *(Rafael: „wichtig ist, dass er das Wissen hat, wie werkbuch funktioniert“)*.
- Geheimnisse im Klartext in Rückfragen, Kommentaren, Prompts oder im Verlauf.

## 3. Reihenfolge

Fünf Epics in dieser Reihenfolge *(Rafael)*:

1. **Mobile-Abbau** (Abschnitt 5): kommt zuerst, damit keine der neuen Oberflächen noch mobil gebaut wird.
2. **Rückfragen, Zu tun, Dashboard, Verlauf** (Abschnitte 6 und 7): der Baustein, auf dem alles Weitere aufsetzt.
3. **Klaus** (Abschnitt 8).
4. **Releases über Klaus** (Abschnitt 9).
5. **Vorher/Nachher-Block** (Abschnitt 10): hängt an nichts, kann auch zwischen die anderen geschoben werden.

## 4. Ansätze

**Wo lebt eine Rückfrage?**
- **A: Eigene Tabelle am Ticket. Gewählt** *(Rafael)*. Sie hat einen eigenen Lebenslauf (offen, beantwortet, zurückgezogen), Geheimnisse lassen sich an den Projekt-Variablen vorbeileiten, und „Zu tun“ ist eine Abfrage.
- B: Als Kommentar mit Buttons. Verworfen: Eine Antwort ändert einen Kommentar, „offen“ müsste man aus Text lesen, und Geheimnisse lägen neben Klartext.
- C: Als eigenes Ticket vom Typ „Entscheidung“, verknüpft per Relation (Rafaels erste Idee). Verworfen: Es verdoppelt die Tickets, füllt Listen und Backlog und widerspricht Klaus' Ziel, das Backlog leer zu halten.

**„Zu tun“ gespeichert oder abgeleitet?** Abgeleitet *(Claude)*: Es ist eine Abfrage über offene Rückfragen und zurückgegebene Tickets, ohne eigene Tabelle. So kann nichts auseinanderlaufen.

**Woran hängt ein Auftrag von Klaus?**
- **A: Neue Auftragsart `manage` ohne Ticket. Gewählt** *(Rafael)*. Der Runner holt ihn wie jeden anderen Auftrag, mit eigener Positivliste und Lese-Checkouts.
- B: Eine Vorlage legt alle 15 Minuten ein Ticket „Rundgang“ an. Verworfen: knapp 100 Tickets am Tag, gegen das leere Backlog.
- C: Klaus läuft außerhalb von werkbuch (Cron auf dem Worker, nur MCP). Verworfen: keine Rechte-Grenze in werkbuch, keine Anzeige im Dashboard, das Handbuch läge nicht beim Code.

**Wann läuft Klaus?**
- **A: Regelmäßig, standardmäßig alle 15 Minuten. Gewählt** *(Rafael)*, mit einem günstigen Modell.
- B: werkbuch erkennt Auffälligkeiten selbst und weckt Klaus nur dann, dazu ein bis zwei große Runden am Tag. Verworfen *(Rafael)*.

**Vorher/Nachher in Markdown**
- **A: Codeblock mit Info-String `compare`, darin zwei Bildzeilen. Gewählt** *(Rafael)*. commonmark parst ihn ohne eigene Erweiterung, andere Programme zeigen einen Codeblock.
- B: Eigene Container-Syntax `:::compare`. Verworfen: Sie braucht einen eigenen Block-Parser in `App\RichText\Markdown`, der heute schon heikel ist.

## 5. Mobile-Abbau

- Unter 768 px Fensterbreite (Tailwinds `md`, ab dort gilt heute die Desktop-Leiste) deckt ein Overlay jede Seite ab, auch Anmeldung, Einladung und Fehlerseiten. Text sinngemäß: „werkbuch ist für kleine Bildschirme nicht gemacht. Öffne es auf einem Tablet oder Computer.“ Das Overlay lässt sich nicht schließen *(Rafael: Overlay „ab der Tablet-Größe“; Grenze 768 px: Claude)*.
- Von 768 px aufwärts funktioniert alles wie heute am Desktop, ein iPad im Hochformat also auch.
- Code, der nur der Bedienung unter `md` dient, fliegt raus: mobile Navigation, Sheets und Varianten, Klassen mit `max-md:` sowie Zweige über `resources/js/lib/media.ts`, die nur fürs Handy da sind. Grund: Die 100 % Frontend-Abdeckung zählen Vitest und alle Playwright-Projekte zusammen. Code, den nur `phone-*` durchläuft, wäre danach ungedeckt.
- Die Playwright-Projekte `phone-light` und `phone-dark` entfallen. Es bleiben `desktop-light` und `desktop-dark`. Nachzuziehen sind `e2e/playwright.config.ts`, die Matrix und `--expect-shards` in `.github/workflows/tests.yml`, `tests/Unit/WorkflowsTest.php`, die a11y-Regeln („1440 und 390 px“, `rules.md`), das Tastatur-Manifest („alle vier Projekte“) und Handy-Screenshots der Doku, falls es welche gibt.
- In der Haupt-Spec bekommt Abschnitt „Responsiv“ (Zeile „Am Handy (390 px) …“) und die Playwright-Zeile „1440 und 390 px“ einen Eintrag unter „Änderungen vom 2026-12-18“. Ebenso wird `prototypes/clickdummy/DESIGN.md` angepasst. Der Klickdummy selbst bleibt eingefroren.
- Regeln außerhalb des Repos, die „Handy-Breite prüfen“ oder „Nachweis Desktop und Handy“ verlangen, zieht Claude mit: Rafaels `~/.claude/CLAUDE.md`, `~/development/private/CLAUDE.md` und die Arbeitsregeln der Agenten in werkbuch (`resources/agents/rules/*/work.md`, soweit betroffen, sowie die gespeicherten Regeln der Organisation).
- Ein Gewinn für WEBU-217 ist das nicht: Die langen e2e-Läufe dort sind Desktop-Projekte. Der Abbau spart Runner-Zeit und Flakes, löst WEBU-217 aber nicht.

**Abnahme**: Unter 768 px zeigt jede Seite das Overlay (Playwright mit einer schmalen Seite in einem Desktop-Projekt). Die CI läuft mit zwei e2e-Projekten bei 100 % Abdeckung. Keine Doku-Seite spricht mehr von Handy-Bedienung.

## 6. Rückfragen

### 6.1 Was eine Rückfrage ist

Eine Rückfrage hängt an genau einem Ticket und geht an genau eine Person *(Claude)*. Sie hat:
- **Lage**: ein TL;DR, Klartext, höchstens 500 Zeichen. Dazu optional ein **Hintergrund** als Rich Text, im UI eingeklappt *(Rafael: „Situation als TL;DR“)*.
- **Antwortform**: Buttons (0 bis 6 Optionen mit Beschriftung), ein Eingabefeld oder beides, mindestens aber eins davon *(Rafael)*. Das Eingabefeld hat eine Art: `text` (einzeilig), `textarea` oder `secret`. Beispiel für beides: Optionen plus „Anderes: ___“.
- **Notiz**: Zu jeder Antwort kann die Person eine kurze Notiz mitgeben, auch zu einem Button *(Claude)*.
- **Zustand**: `open` → `answered` oder `withdrawn`. Zurückgezogen wird sie vom Fragenden, oder werkbuch zieht sie zurück, wenn das Ticket geschlossen, archiviert oder gelöscht wird *(Claude)*.
- **Fragender**: ein Bot (über sein Run-Token), eine Person (in der Oberfläche oder über die API) oder werkbuch selbst (ohne Fragenden, etwa bei einem gescheiterten Release, Abschnitt 9) *(Claude)*.
- **Aktion an einer Option** (optional): Eine Option kann eine feste Aktion aus einer kleinen Liste tragen: `close` (Ticket schließen), `retry` (Strang erneut starten), `release` (Abschnitt 9). Wird sie gewählt, führt werkbuch die Aktion selbst aus, im Namen der antwortenden Person und mit deren Rechten (fehlt ein Recht, ist die Option für sie nicht wählbar, und die UI sagt das). Ohne Aktion geht die Antwort an den Fragenden. So stellt Klaus Rückfragen zu Dingen, die sein Token nicht darf, und deine Freigabe führt sie trotzdem in einem Klick aus *(Claude)*.

Beantworten dürfen die adressierte Person und Org-Admins *(Claude)*. Sehen darf sie, wer das Ticket sieht, mit Ausnahme eines Geheimnisses (6.3).

### 6.2 Was nach der Antwort passiert

- Fragt ein Bot an einem Ticket, an dem er einen Strang hat, wartet der Strang: Die Rückfrage hält ihn an (neuer Grund an `pause_reason`, etwa `question`). Das Ticket bleibt dem Bot zugewiesen und auf seinem Status. Es wird nicht wie heute auf „Blocked“ gesetzt und an die Person gegeben *(Claude)*.
- Die Antwort weckt den Bot über die eine Tür, `WakeAgent`, mit dem neuen Anlass `answer` (in `AgentRun::CAUSES`). Im Prompt stehen Frage, gewählte Option, Eingabe und Notiz als Daten, wie heute Befunde und Fragen im `context`.
- Ohne Strang, etwa bei Klaus, weckt die Antwort den Fragenden mit seinem nächsten Auftrag. Bei Klaus ist das die nächste Runde, in der die Antwort in seiner Lage steht (8.4).
- Fragt eine Person oder werkbuch, wird nichts geweckt. Die Antwort steht am Ticket.
- Trägt die gewählte Option eine Aktion (6.1), führt werkbuch sie zuerst aus. Danach geht die Antwort samt Ergebnis an den Fragenden wie oben.
- Der Vertrag der Arbeit (`Contract`, `work`) bekommt die Rückfrage als den Weg, etwas von einer Person zu brauchen. Bisher hieß das „blocked setzen, zuweisen, kommentieren“. Wo heute werkbuch selbst einen Strang an eine Person gibt (`PauseThread` mit `person`), bleibt das unverändert und erscheint in „Zu tun“ als „zurückgegeben“ (7.1) *(Claude)*.

### 6.3 Geheimnisse

- Ein Eingabefeld der Art `secret` nennt beim Fragen den Namen einer Projekt-Variable (WEBU-176), etwa `STRIPE_WEBHOOK_SECRET` *(Rafael)*.
- Die Antwort wird nie in der Rückfrage gespeichert. Sie wird direkt als geheime Variable des Projekts angelegt oder überschrieben, über dieselbe Action wie in den Projekt-Einstellungen. In der Rückfrage steht nur „Variable `X` gesetzt“, und genau das bekommt auch der Agent zu sehen, nie den Wert.
- Wer ein Geheimnis beantworten darf, braucht das Recht, Variablen des Projekts zu setzen. Andernfalls ist die Rückfrage für diese Person nicht beantwortbar, und die UI sagt das.
- Weder Events, Verlauf, Webhooks noch Logs enthalten den Wert.

### 6.4 Daten, REST, MCP

- Tabelle `questions` *(Claude, Details beim Umsetzer)*: ULID, `work_item_id`, `asked_by`, `addressee_id`, optional `run_id`, `summary`, `background` (Rich Text), `options` (JSON: `id`, `label`), `input` (JSON: `kind`, `label`, bei `secret` `variable`), `state`, Antwort (`option_id`, `value` (nie bei `secret`), `note`, `answered_by`, `answered_at`), `withdrawn_at`.
- Events in der Outbox: `question.asked`, `question.answered`, `question.withdrawn`. Damit kommen Live-Updates, Webhooks und Verlauf wie bei anderen Events.
- REST (`/api/v1`, nur additiv): `GET /work-items/{item}/questions`, `POST /work-items/{item}/questions`, `GET /questions/{question}`, `POST /questions/{question}/answer`, `POST /questions/{question}/withdraw`, dazu `GET /todo` (7.4). Alles im OpenAPI-Dokument und im Vertragstest.
- MCP: neue Bereichs-Tools `questions` (lesen) und `manage-questions` (fragen, beantworten, zurückziehen), dazu `todo` (lesen). Parität mit REST wie überall (Matrix in `mcp.md`). Das Run-Token eines Bots darf fragen und zurückziehen, aber nicht beantworten.
- Am Ticket im Browser steht eine offene Rückfrage oben im Detail, über der Beschreibung, mit Buttons, Eingabe und Notiz. Beantwortete Rückfragen stehen in der Aktivität.

```
┌ Rückfrage von Bob · SCHATZ-81 ───────────────────┐
│ Stripe braucht für Erstattungen einen Webhook.   │
│ Endpoint steht, es fehlt das Signing-Secret.     │
│ ▸ Hintergrund                                    │
│ Signing-Secret: [••••••••••••••••••]             │
│ Notiz (optional): [_____________________]        │
│                                    [Senden]      │
└──────────────────────────────────────────────────┘
```

## 7. Zu tun, Dashboard, Verlauf

### 7.1 Zu tun

„Zu tun“ einer Person ist abgeleitet und hat zwei Arten von Einträgen *(Rafael und Claude)*:
1. **Rückfrage**: offene Rückfragen an diese Person.
2. **Zurückgegeben**: offene Tickets, die ihr zugewiesen sind und deren Agent-Strang mit `needs_person` pausiert (`PauseThread` mit `person`). Gezeigt wird der Grund aus dem Kommentar von werkbuch. Gibt es einen Manager, landet ein angehaltener Strang zuerst bei ihm und nicht hier (8.3); hier erscheint er nur ohne Manager.

Was Klaus nicht selbst lösen kann, kommt als Rückfrage an (8.3). Eine dritte Art „hängt“ braucht es deshalb nicht.

Nicht in „Zu tun“ gehören Änderungen an Status, Feldern oder Relationen, Kommentare ohne Rückfrage und Erwähnungen. Diese stehen im Verlauf.

Sortierung: Rückfragen vor zurückgegebenen Tickets, innerhalb einer Art die älteste zuerst *(Claude)*.

### 7.2 Dashboard

- Neue Startseite unter `/`. Die Umleitung auf `/my-items` entfällt.
- **Block „Zu tun“**: die Einträge aus 7.1. Rückfragen sind direkt dort beantwortbar, ohne das Ticket zu öffnen.
- **Block „Agenten“**: je Bot die laufenden Aufträge (Ticket, Schritt wie Umsetzung, Korrektur, Review oder Merge, Dauer, Runner), die Zahl wartender Aufträge und die Stränge, die auf CI oder Merge warten. Für Klaus: wann die nächste Runde ist und eine Zeile „heute: N angestoßen, M Bugs, K Tickets verteilt“ mit Links.
- Beide Blöcke aktualisieren sich live über die vorhandenen Kanäle.

```
Dashboard
┌ Zu tun · 3 ───────────────────────┐ ┌ Agenten ──────────────────────────┐
│ ◆ WEBU-230 Release 0.11.0?        │ │ Bob    ▶ SCHATZ-81 Umsetzung 12m  │
│   [Freigeben] [Später]            │ │        ▶ WEBU-225  Korrektur   3m │
│ ◆ SCHATZ-81 Signing-Secret fehlt  │ │        ⏸ CHRO-54  wartet auf CI   │
│   [••••••] [Senden]               │ │        2 in der Warteschlange     │
│ ■ CHRO-54 zurückgegeben           │ │ Klaus  ⏲ nächste Runde 14:30      │
└───────────────────────────────────┘ │        heute: 4 angestoßen, 1 Bug │
                                      └───────────────────────────────────┘
```

### 7.3 Seitenleiste, Verlauf, „Meine Items“

- In der Seitenleiste stehen Dashboard (mit der Zahl der Einträge in „Zu tun“, der einzigen Zahl in der Leiste), Verlauf, Views und Projekte.
- **Verlauf** ist die bisherige Inbox: dieselben Daten, aber ohne Zahl, ohne Badge und ohne Hervorhebung von Ungelesenem in der Leiste. `/inbox` leitet auf die neue Adresse um. REST und MCP der Benachrichtigungen bleiben unverändert (`/api/v1` nur additiv). Die Mail-Einstellungen der Personen bleiben, wie sie sind *(Rafael: Verlauf statt Abriss; Mails unverändert: Claude)*.
- **„Meine Items“ entfällt** *(Rafael)*: die Seiten `/my-items`, `/created` und `/subscribed`, ihre Kürzel im Katalog, Einträge in der Palette und Abschnitte der Doku. Die alten Adressen leiten auf `/` um. Views können das schon heute nachbauen: `assignee is me`, `created_by is me`, `subscribed`.
- Beim Update bekommt jede Person (kein Bot) einmal eine persönliche View „Mir zugewiesen“ (`assignee is me`, offen) als Favorit. Sie lässt sich löschen. Grund: werkbuch ist öffentlich, andere Installationen sollen nach dem Update nicht ohne ihre Liste dastehen *(Claude)*.
- Umgesetzt mit WEBU-250: der Verlauf liegt unter `/history` und behält `g i`; die View bekommen die aktiven Personen beim Update, später kommende keine (Rulings WEBU-250, WEBU-250.2).

### 7.4 Zu tun über API und MCP

- `GET /api/v1/todo` liefert die Einträge aus 7.1 für den Leser, je Eintrag mit Art, Ticket (Key, Titel, Projekt), bei einer Rückfrage dazu Lage, Antwortform und ID, bei „zurückgegeben“ der Grund *(Rafael: „das muss einfach per Endpunkt abrufbar sein“)*.
- Beantwortet wird über `POST /questions/{question}/answer`. So kann etwa Lotse „gib das Release frei“ ausführen *(Claude)*.
- Ein Token mit `read` darf lesen, beantworten braucht `write`. Bots haben kein „Zu tun“ (leere Liste), wie heute eine leere Inbox.

**Abnahme 6 und 7**: Bob stellt in einem Auftrag eine Rückfrage. Sie steht im Dashboard und unter `GET /todo`. Eine Antwort über MCP weckt Bob mit Anlass `answer`, und der Eintrag verschwindet. Ein Geheimnis landet als Variable, und weder Rückfrage, Prompt, Event noch Webhook enthält den Wert. Ein geschlossenes Ticket zieht seine offene Rückfrage zurück. Die alten Adressen leiten um, und jede Person hat ihre View „Mir zugewiesen“.

## 8. Klaus

### 8.1 Wer Klaus ist

- Ein Bot mit der Rolle **Manager**. Die Rolle steht an seiner Agent-Konfiguration, je Organisation gibt es höchstens einen. Name und Avatar wählt der Admin, bei Rafael heißt er Klaus *(Rafael; Rolle als Eigenschaft: Claude)*.
- Die Rolle schließt den bestehenden Schalter „darf Agenten starten“ (`users.wakes_agents`, WEBU-187) ein: Setzt man sie, wird der Schalter gesetzt und lässt sich nicht abschalten, solange die Rolle besteht. Weist Klaus Bob ein Ticket zu, zählt das also wie heute bei einem freigeschalteten Bot, auch für die Bremse gegen Ping-Pong. Andere Bots mit dem Schalter bleiben, wie sie sind *(Claude)*.
- Er schreibt keinen Code, öffnet keine PRs und hat keinen Schreibplatz.
- Das Modell ist frei wählbar wie bei jedem Bot. Standard ist Sonnet, umstellbar auf Haiku oder jedes andere Modell der Modellwahl *(Rafael: „jedes Model auswählen können“, „Haiku oder Sonnet reicht“; Standard Sonnet: Claude, weil CI-Logs zu lesen ist)*.

### 8.2 Die Runde

- Neue Auftragsart `manage` (`RunType`) ohne Ticket (`work_item_id` leer). Der Runner holt sie wie andere Aufträge über den Pool des Bots *(Rafael: Ansatz A)*.
- Der Scheduler reiht die Runde in einem einstellbaren Abstand ein (Einstellung der Organisation, Standard 15 Minuten), solange noch keine Runde wartet oder läuft *(Rafael: alle 15 Minuten)*.
- Zeitlimit: fest wie bei den anderen Arten (`RunType::timeoutMinutes`), Vorschlag 15 Minuten *(Claude)*.
- **Code** *(Rafael: „muss auf jeden Code zugreifen und das checken können“; Ausgestaltung Claude, von Rafael bestätigt)*: Die Runde bekommt Lese-Checkouts aller Projekte mit Repo, in denen Agenten arbeiten oder Klaus das Backlog pflegt, auch über mehrere GitHub-Apps. Der Runner hält sie vor und holt nur neue Commits nach, statt jede Runde neu zu klonen.
- **Umgebung**: eine Shell ohne Zugangsdaten (kein Git- oder GitHub-Token, kein `gh` mit Token), für `git log`, Suchen und Lesen. CI-Logs lesen und CI-Jobs neu starten geht nur über neue werkbuch-Tools (MCP), die werkbuch über die GitHub-App ausführt. Klaus führt keine Tests aus. Einen wackligen Test erkennt er an der Historie der CI (derselbe Test mal rot, mal grün).
- Heute verlangt ein Auftrag ein Projekt (`agent_runs.project_id`) und bekommt genau ein Repo. Die Auftragsart `manage` hebt beides auf, das braucht Änderungen am Runner-Protokoll und am Go-Runner.

### 8.3 Was Klaus darf

**Ohne Rückfrage** *(Rafael: „Sachen, die keine wirklichen Entscheidungen sind“)*:
- Fehlgeschlagene CI-Jobs neu starten, wenn die Ursache außerhalb des Codes liegt (GitHub-Ausfall, Runner weg, Timeout beim Checkout). Dafür braucht die GitHub-App `actions: write` statt heute `read` (`App\GitHub\Manifest::PERMISSIONS`). Bestehende Installationen müssen die neue Berechtigung auf GitHub bestätigen.
- Einen pausierten oder stillen Strang anstoßen, einen gescheiterten Auftrag neu starten (`RetryRun`) und Checks neu laden.
- **Angehaltene Stränge** *(Rafael)*: Heute startet einen Strang, den werkbuch angehalten hat (`needs_person`), nur eine Person neu; Bots bekommen `409 agent_needs_person` (WEBU-191, `checkHeld`). Gibt es einen Manager, gilt neu: Ein angehaltener Strang geht zuerst an Klaus und nicht in „Zu tun“. Klaus darf ihn neu starten bei Scheitern aus vorübergehenden oder GitHub-Gründen, bei `unfinished` und bei `stuck` (still hängen geblieben). Nicht darf er eine Bremse zurücksetzen (`max_corrections`, `max_conflicts`) und einen Abbruch durch eine Person aufheben; beides wird eine Rückfrage an die verantwortliche Person, etwa mit [Erneut starten] (Aktion `retry`) [Übernehme ich]. Ohne Manager bleibt alles wie heute. Die Doku `docs/{en,de}/concepts/agents.md` („No loops“, „Start again“) wird entsprechend angepasst.
- Einen Bug anlegen, nachdem er nach einem bestehenden gesucht hat. Ein Trigger von werkbuch, der nicht feuert, wird ein Bug im Projekt von werkbuch (bei Rafael WEBU). Welches Projekt das ist, ist eine Einstellung der Organisation. Ein wackliger Test wird ein Bug im Projekt des Tests. Ein reiner GitHub-Ausfall braucht nur einen Kommentar *(Claude)*.
- Tickets zuweisen, Status setzen (nicht auf geschlossen oder abgebrochen), zurückstellen, Relationen „blockiert von“ setzen (8.5).
- Kommentieren, was er getan hat und warum.
- Rückfragen stellen und zurückziehen.

**Nur über eine Rückfrage**: mergen, Tickets schließen oder abbrechen, Titel, Beschreibung oder Umfang ändern, Tags setzen, Einstellungen ändern, löschen. Das Run-Token kann das gar nicht erst, die Grenze liegt also in werkbuch und nicht im Prompt (eigene Positivliste in `RunTokenGuard` für `manage`) *(Claude)*.

**Bremse** *(Claude)*: Stößt Klaus dasselbe Ticket am selben Tag zum dritten Mal an (Neustart, Anstoßen oder CI neu starten), lehnt werkbuch den vierten Versuch ab. Klaus stellt dann eine Rückfrage mit seiner Diagnose, etwa mit den Optionen [Erneut starten] [Übernehme ich]. Gezählt wird in werkbuch, nicht im Prompt.

### 8.4 Lage und Handbuch

- **Lage im Prompt**: werkbuch stellt für jede Runde zusammen, was Klaus braucht. Dazu gehören pausierte Stränge und ihr Grund, gescheiterte Aufträge seit der letzten Runde, rote oder hängende Checks offener Stränge, stille Stränge, Backlog-Tickets der eingeschalteten Projekte, seine offenen Rückfragen, Antworten auf seine Rückfragen seit der letzten Runde und die Release-Tickets (Abschnitt 9). Lesen kann er darüber hinaus alles über MCP. So spart jede Runde Suchen *(Claude)*.
- **Handbuch**: Wie werkbuch tickt, steht in `resources/agents/manager/{de,en}.md` neben Bobs Regeln. Hinein gehört, welche Anlässe einen Agenten wecken, welche Schritte und Status es gibt, was der Sweep selbst tut, was „pausiert“ heißt und wie man welches Hängen erkennt und löst. Grundlage ist der Skill `werkbuch:manage` *(Rafael: „er muss das Wissen haben, wie werkbuch funktioniert“)*.
- **Aktuell halten**: Jede Änderung am Ablauf der Agenten passt das Handbuch im selben PR an. Das steht als Regel in `CLAUDE.md` und `rules.md`. Ein Test prüft, dass das Handbuch jeden Anlass (`AgentRun::CAUSES`), jeden Pausengrund und jeden Schritt (`AgentFlow::steps`) nennt *(Claude)*.

### 8.5 Backlog-Pflege

Ziel: Das Backlog ist leer *(Rafael)*. „Backlog“ heißt offene Tickets mit Status der Kategorie `backlog` (`StateCategory::Backlog`), die nicht zurückgestellt sind.

- Je Projekt einschaltbar in den Agenten-Einstellungen: „Klaus pflegt das Backlog“, Standard aus *(Claude)*.
- Jedes Ticket im Backlog landet nach einer Runde an genau einer Stelle *(Rafael)*:
  - **bei Bob** (oder dem Entwickler-Bot des Projekts), wenn es umsetzbar ist: zuweisen und auf den Status des Schritts `ready`
  - **bei der Lead-Person**, wenn nur ein Mensch es erledigen kann, etwa Abnahmen am laufenden System oder Arbeit an Maschinen und Konten
  - **als Rückfrage**, wenn es unklar ist oder Code und Ticket sich widersprechen. Solange sie offen ist, bleibt das Ticket im Backlog, und Klaus fasst es nicht noch einmal an.
  - **zurückgestellt** (`deferred_until`) bis zu einem Datum, mit einem Kommentar zum Grund, wenn es erst später relevant ist. Danach taucht es wieder auf, und Klaus schaut erneut. Hängt es an einem anderen Ticket statt an einem Datum, setzt er „blockiert von“, und werkbuch weckt über `unblocked`.
  - **als Rückfrage „schließen?“**, wenn es erledigt oder überholt ist, etwa: „WEBU-12 ist seit PR #200 erledigt, schließen? [Schließen] [Behalten]“
- **Kein Fluten** *(Claude)*: Klaus weist nach Priorität zu und hält je Entwickler-Bot höchstens eine einstellbare Zahl zugewiesener, noch nicht begonnener Tickets vor (Projekt-Einstellung, Standard 5). Was darüber liegt, bleibt im Backlog bis zur nächsten Runde.

### 8.6 Sichtbarkeit

- Alles, was Klaus tut, sind Events mit `Actor::agent(Klaus)`. Es steht im Verlauf der Beobachter, in der Aktivität der Tickets und in der Zeile des Dashboards.
- Seine Runden sind Aufträge wie andere und erscheinen in den Einstellungen unter Runner und Aufträge, samt Verbrauch.

**Abnahme 8**: Ein Auftrag scheitert mit einem GitHub-Fehler, und Klaus startet ihn in der nächsten Runde neu und kommentiert. Ein vierter Anstoß am selben Tag wird abgelehnt und wird zur Rückfrage. Ein Run-Token `manage` bekommt bei Merge, Schließen und Tag 403. Ein Backlog mit fünf Tickets (umsetzbar, nur für Menschen, unklar, Zukunft, erledigt) ist nach einer Runde leer bzw. hat zwei offene Rückfragen. Der Test zum Handbuch scheitert, wenn ein neuer Anlass fehlt.

## 9. Releases über Klaus

Grundlage ist die vorhandene Erkennung der Release-Tickets (Spec `2026-12-03-release-tickets-design.md`). Sie nannte „Releases durch einen Bot“ ausdrücklich als späteres eigenes Design. Das ist es.

Nur für Projekte im Release-Modus `tags`. Im Modus `branches` bleibt das Release Handarbeit; alle Projekte von Rafael releasen per Tag *(Claude)*.

- Hat ein Projekt ein offenes Release-Ticket mit mindestens einem Ticket und gibt es noch keine offene Release-Rückfrage, bereitet Klaus ein Release vor *(Rafael)*.
- **Version**: Klaus schlägt sie aus den gemergten Tickets und Commits vor: `feat` → minor, `fix` und anderes → patch, ein Breaking Change → major (vor 1.0 minor). Das Ergebnis muss zu den `tag_patterns` des Projekts passen *(Claude)*.
- **Vorbereitung je Projekt** *(Rafael für werkbuch, Einstellung: Claude)*: Eine neue Release-Einstellung `prepare` mit den Werten `tag` oder `pull_request`.
  - `tag` (etwa Websites): keine Vorbereitung.
  - `pull_request` (etwa werkbuch: Version in `config/werkbuch.php`, Abschnitt in `upgrading.md`): Klaus legt ein Kind-Ticket „Release vX.Y.Z vorbereiten“ unter dem Release-Ticket an und gibt es Bob. Was in den PR gehört, steht im Text des Projekts für die Agenten. Klaus fragt erst, wenn der PR grün ist.
  - Der Strang dieses Kind-Tickets ist vom automatischen Merge ausgenommen, bis die Freigabe kommt (Merkmal am Strang, gesetzt beim Anlegen durch Klaus). Bei der Freigabe prüft werkbuch, ob seit dem Kopf des PRs weitere Tickets auf dem Basis-Branch gelandet sind. Wenn ja, führt es nichts aus: Bob aktualisiert den PR (Basis hineinmergen, Notizen ergänzen), und Klaus fragt erneut *(Claude)*.
- **Rückfrage** an die Lead-Person am Release-Ticket: Lage mit Version und TL;DR der Änderungen, Optionen **[Release vX.Y.Z] [Erst RC]** (nur wenn die Muster des Projekts einen RC kennen) **[Später]**, dazu ein Eingabefeld „Andere Version“.
- **Freigabe**: Die Antwort weckt nicht Klaus. werkbuch selbst führt sie aus, Schritt für Schritt nachvollziehbar *(Claude)*:
  1. bei `pull_request`: den Release-PR mergen wie jeden anderen Strang
  2. den Tag `vX.Y.Z` (bzw. `vX.Y.Z-rc.N`) über die GitHub-App auf den Kopf des Release-Branchs setzen
  3. Scheitert ein Schritt, stellt werkbuch selbst eine Rückfrage an die Lead-Person mit dem Fehler und den Optionen [Erneut versuchen] (Aktion `release`) [Übernehme ich] *(Claude)*
- **Andere Version**: bei `tag` direkt mit dieser Version. Bei `pull_request` passt Bob den PR an, und Klaus fragt danach erneut.
- **Später**: Die Rückfrage gilt als beantwortet. Klaus fragt frühestens 24 Stunden später erneut, früher nur, wenn neue Tickets dazukommen *(Claude)*.
- **GitHub**: Die App braucht im Ruleset `release-tags` einen Bypass (wie im Ruleset `main` für das Mergen). Dass ein Tag-Push der App den Workflow `deploy.yml` auslöst, ist zu prüfen: Installations-Tokens lösen Workflows aus, `GITHUB_TOKEN` nicht.
- **Regel**: Aus „Tags setzt nur Rafael“ wird „Tags nur nach Rafaels Freigabe in werkbuch“. Das ist nachzuziehen in `~/development/private/CLAUDE.md` und in `CLAUDE.md` des Repos („nur mit Rafaels Freigabe“).

**Abnahme 9**: Mit `FakeGitHub` gilt für ein Projekt mit `tag`: Rückfrage → Freigabe → Tag gesetzt → Release-Ticket abgeschlossen durch den vorhandenen Abgleich. Für ein Projekt mit `pull_request`: Kind-Ticket an Bob, Rückfrage erst bei grünem PR, Freigabe merged und taggt. Ein Merge-Fehler wird eine Rückfrage von werkbuch.

## 10. Vorher/Nachher-Block

- Ein neuer Block-Knoten `compare` in jedem Rich Text (Beschreibung, Lösung, Kommentare, Wiki) mit zwei Bildern (Anhänge) und je einer Beschriftung, standardmäßig „Vorher“ und „Nachher“ (Schlüssel in `lang/*.json`) *(Rafael)*.
- **Ansehen**: Standard ist ein Schieberegler, mit dem man die Bilder per Trennlinie vergleicht. Der Betrachter kann auf „Umschalten per Klick“ wechseln. Der Autor legt sich nicht fest *(Rafael: Divider oder Klick; Wahl beim Betrachter: Claude)*. Per Tastatur: Pfeiltasten bewegen den Regler, Leertaste schaltet um. Das steht im Kürzel-Katalog bzw. `widgets.ts` und bekommt Tastatur-Tests.
- **Bearbeiten**: Einfügen über die Werkzeugleiste und das Slash-Menü, danach je Seite ein Bild wählen oder hineinziehen. Ein Block braucht beide Bilder. Ein halber Block lässt sich nicht speichern (Feldfehler) *(Claude)*.
- **Markdown** (MCP, REST, Export), wie in Ansatz A:

  ````
  ```compare
  ![Vorher](attachment:01ABC…)
  ![Nachher](attachment:01DEF…)
  ```
  ````

  Lesen und Schreiben ergeben genau diese Form (`App\RichText\Markdown`). Ein `compare`-Block mit etwas anderem als genau zwei Bildzeilen bleibt ein gewöhnlicher Codeblock.
- **PDF des Wikis**: beide Bilder nebeneinander mit Beschriftung.
- **Agenten**: Der Vertrag und Bobs Regeln für den Nachweis nennen den Block für Screenshots vorher/nachher.
- Barrierefreiheit: Der Block kommt in `e2e/a11y-pages.ts`. Beide Bilder haben ihren Alt-Text, der Regler ist ein `slider` mit Namen.

**Abnahme 10**: Ein Agent schreibt den Block per MCP in die Lösung, er erscheint im Browser als Regler, lässt sich umschalten und ist im PDF zu sehen. Markdown → JSON → Markdown ergibt denselben Text.

## 11. Was dem Umsetzer bleibt

- Tabellen- und Spaltennamen, Migrationen, Namen der Actions, Jobs und Komponenten, solange die Architekturregeln gelten (Actions mit `Actor`, Events nur in Transaktionen, Sperr-Reihenfolge).
- Genaue Texte (Schlüssel in `lang/*.json`), Layout im Rahmen von `DESIGN.md`.
- Wie die Lage von Klaus aufgebaut und gekürzt wird, solange sie die Punkte aus 8.4 enthält.
- Rulings je Ticket für Entscheidungen mit echter Alternative, Architektur-Dateien (`agents.md`, `notifications-live.md`, `rich-text.md`, `frontend.md` und eine neue für Rückfragen) und die Doku in `docs/{en,de}` im selben PR.
- Eintrag „Änderungen vom 2026-12-18“ in der Haupt-Spec mit Verweis hierher.

## Änderungen vom 2026-12-20

- Abschnitt 9, `pull_request` (WEBU-265, Ruling WEBU-265): Das Vorbereitungs-Ticket ist kein Kind des Release-Tickets (das ist kein Epic), sondern blockiert es per `blocks`. Daraus liest werkbuch das Merkmal, das den Strang vom automatischen Merge ausnimmt.
- Abschnitt 9, „Später“ (WEBU-266, Ruling WEBU-266): „Später“ ist die Option mit der ID `later`. werkbuch lehnt danach 24 Stunden lang eine weitere Release-Rückfrage am Ticket mit 409 `question_release_later` ab, außer seitdem kam ein Ticket per `relates` dazu; nur die zuletzt beantwortete Release-Rückfrage zählt.
- Abschnitt 9, „Andere Version“ (WEBU-289): Bei `pull_request` gibt es kein Eingabefeld „Andere Version“ mit Aktion; werkbuch lehnt eine getippte Version beim Fragen, beim Antworten und vor dem Tag ab, weil sie nicht im Code des Release-PRs steht. Klaus nimmt die Version der Optionen aus dem Release-PR. Eine andere Version schreibt die Person als Kommentar ans Release-Ticket oder als Notiz zu „Später“; Klaus lässt den PR neu bauen und fragt danach neu.

## Änderungen vom 2026-12-22

- Abschnitt 8.4, Lage: Die Lage nennt auch die offenen Skill-Vorschläge, älteste zuerst. Von bis zu fünf, zu denen noch keine Rückfrage besteht, kommt der Text mit, die übrigen stehen als eine Zeile da. Klaus prüft jeden einmal und fragt einen Org-Admin mit Empfehlung, Befunden und vorgeschlagenen Projekten an einem eigenen Ticket (WEBU-311, Spec Skills 5).
- Abschnitt 6.1, Aktionen: Neben `close`, `retry` und `release` gibt es `approve_skill` und `reject_skill` für einen Skill-Vorschlag (`proposal_id`; bei der Freigabe `project_ids` und die Fassung von Klaus, bei der Ablehnung sein `reason`). Wählen darf sie nur ein Org-Admin (`question_skill_forbidden`), und eine Entscheidung anderswo zieht die Rückfrage zurück (WEBU-311).

## Änderungen vom 2026-12-27

- Abschnitt 8.5 (WEBU-328, entschieden von Rafael): Klaus pflegt das Backlog jedes Projekts, das nicht archiviert ist; der Schalter „Klaus pflegt das Backlog“ entfällt, weil er anfangs aus war und Backlogs wochenlang liegen blieben. Die Zahl der wartenden Tickets je Entwickler-Bot ist keine Einstellung mehr, sondern fest 5. Die Lage nennt das Backlog aller Projekte, die Runde liest die Repos aller Projekte mit Repo.
