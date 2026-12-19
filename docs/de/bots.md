# Bots

Ein Bot ist ein Konto für ein Skript oder einen KI-Agenten. Er hat keine Anmeldung und kein Passwort. Er arbeitet über Tokens, über den [MCP-Server](/de/mcp) und die REST-API. Sonst verhält er sich wie eine Person: Er kann Mitglied von Projekten sein, bekommt Items zugewiesen und steht in der History unter seinem Namen. Die Oberfläche nennt jeden Bot „Bot“, auch wenn er einer Person gehört.

Diese Seite behandelt die Grundlagen, wie ein [Webhook](/de/webhooks#agenten) einen Agenten weckt und wie der Agent dann über [MCP](/de/mcp) arbeitet.

## Bot anlegen

Nur Org-Admins legen Bots an: **Einstellungen → Bots → Bot anlegen**.

- Der **Name** ist das, was Leute sehen.
- Der **Handle** hat 3 bis 32 Zeichen (a–z, 0–9 und Bindestrich) und ist unter allen Konten eindeutig. Leute erwähnen den Bot damit, zum Beispiel `@kira`.
- Die **Beschreibung** sagt, wofür der Bot da ist, damit andere wissen, warum es ihn gibt.
- Die **verantwortliche Person** ist die Ansprechperson, wenn der Bot etwas Unerwartetes tut. Standardmäßig bist du das.

Bots haben keine E-Mail-Adresse und bekommen keine Benachrichtigungen; eine Erwähnung oder Zuweisung schickt stattdessen die Webhook-Ereignisse `bot.mentioned` und `bot.assigned` (siehe unten). Ein Bot kann nicht Lead eines Projekts sein; der Lead ist immer eine Person.

## Zugriff geben

Ein Bot sieht und tut nur, was seine Rollen erlauben, wie eine Person. Die Organisationsrolle eines neuen Bots ist Member. Damit er in Projekten arbeiten kann, nutzt ein Org-Admin **Projekte wählen** an seiner Karte unter Bots: entweder **Alle Projekte, auch künftige**, dann ist er Mitglied in jedem Projekt, das nicht archiviert ist, und in jedem, das später angelegt oder wiederhergestellt wird (ein inzwischen deaktivierter Bot kommt nach dem Reaktivieren in die Projekte, die ihm fehlen), oder die dort angehakten Projekte (ohne Haken in keinem), jeweils mit der dort gewählten Rolle. Abgewählte Projekte verlieren den Bot. Ein Projekt zeigt einen solchen Bot unter seinen Mitgliedern mit einem Hinweis, für Org-Admins mit Link zu dieser Einstellung; einen Bot in allen Projekten entfernt es nicht. Dieselbe Einstellung ist `GET` und `PUT /api/v1/bots/{user}/projects` (`all`, `role`, `project_ids`). Org-Admins ändern die Rolle eines Bots wie die einer Person und können ihn deaktivieren.

## Tokens

Ein Bot arbeitet mit einem Token. Tokens für Bots legen nur Org-Admins an: Öffne den Bot in den Einstellungen und wähle **Token anlegen**. Ein Token hat einen Namen, Fähigkeiten und optional ein Ablaufdatum. werkbuch zeigt es nur einmal, direkt nach dem Anlegen, kopiere es also gleich. Ist es verloren, widerrufe es und lege ein neues an.

Die Fähigkeiten sind `read`, `write` und `mcp`; siehe [Rollen und Rechte](/de/concepts/permissions#tokens). Gib einem Bot nur, was seine Aufgabe braucht, und ein Token je Skript, damit du sie einzeln widerrufen kannst. Tokens lassen sich nur aus der Oberfläche anlegen, nicht mit einem anderen Token.

Deaktivierst du einen Bot, werden alle seine Tokens gelöscht. Beim erneuten Aktivieren kommen sie nicht zurück.

## Einen Agenten wecken

Ein eigener Agent ohne [Runner](/de/runner) erfährt von seiner Arbeit über einen [Webhook](/de/webhooks) mit **Nur für einen Bot**. So ein Webhook bekommt `bot.assigned`, wenn jemand anderes dem Bot ein Item zuweist (ein Bot, der sich ein Item selbst nimmt, bekommt keins), `bot.mentioned`, wenn jemand ihn mit `@handle` erwähnt, und die Änderungen und Kommentare der Items, die ihm zugewiesen sind, jeweils mit dem Item in `data`. Er bekommt sie nur, solange der Bot aktiv ist und das Projekt sieht: entfernst du den Bot aus einem privaten Projekt, hört sein Webhook von dort nichts mehr. Wie alles andere ist `data` für den Bot geschrieben und nennt also nie ein Item, das der Bot nicht sehen darf.

Der Agent arbeitet dann mit einem Token seines Bots über [MCP](/de/mcp#agent-szenario); das Token braucht `mcp`, `read` und, um etwas zu ändern, `write`. `whoami` sagt ihm, zu welchem Konto das Token gehört, `work-items:get` liest das Item (die Beschreibung als Markdown), `manage-comments:add` meldet, was er getan hat, und `manage-work-items:transition` zieht das Item weiter. Jede Änderung steht in der History unter dem Namen des Bots, mit `via: mcp`. Ein Skript ohne MCP-Client macht dasselbe über die [REST-API](/de/api): `GET /api/v1/me`, `GET /api/v1/work-items/{item}`, ein Kommentar und ein Statuswechsel.

## Als Agent arbeiten

Ein Bot kann als Agent arbeiten: Wer ihm ein Item zuweist, startet einen Auftrag auf einem [Runner](/de/runner), einem eigenen Mac oder Linux-Rechner mit Claude Code oder Codex, und werkbuch bringt das Item über Pull Request, CI, Review und Merge. Org-Admins schalten das am Bot ein: **Einstellungen → Bots → Agent einrichten**: an oder aus, der Runner-Pool (keiner angehakt: alle Runner), das CLI mit den Runnern, die es installiert und angemeldet haben, das Standard-Modell und ein Modell je Auftragstyp (Arbeit, Review; „Wie Standard“ nimmt das Standard-Modell) und seine **Beschreibung**: wer der Bot ist und wie er arbeitet, in Markdown, die zweite Schicht jedes seiner Prompts direkt nach dem Vertrag (siehe [Prompt und Regeln](/de/concepts/agents#prompt-und-regeln)). Leer gibt es keine. Die Seite nennt die Projekte, in denen der Bot Mitglied ist, und sagt, wo er nicht arbeitet und warum. Der Standard-Bot und ein Bot ohne verantwortliche Person können keine Agenten sein.

Wie Agenten arbeiten, was sie dürfen und was eine Person dazwischen tut, steht unter [Agenten](/de/concepts/agents); die Maschine unter [Runner](/de/runner), die Repos unter [GitHub](/de/github).

## Agenten starten

Ein Bot mit eigenem Token, etwa ein Skript, das die Arbeit des Teams plant, startet von sich aus keinen Agenten: was er einem Agenten zuweist, bleibt liegen. Org-Admins schalten das am Bot ein: **Einstellungen → Bots → Bearbeiten → Darf Agenten wecken**; die Karte des Bots zeigt **Weckt Agenten**. Über REST und MCP ist es `wakes_agents` von `PATCH /users/{user}` (`manage-people:update-user`), nur bei Bots und nur durch Org-Admins; ein Bot schaltet sich nicht selbst ein.

Ein freigeschalteter Bot startet einen Agenten wie eine Person: er weist ihm ein Item in Todo zu, stellt ein Item des Agenten auf Todo oder legt eins in Todo mit dem Agenten als Assignee an. Ein Item im Backlog oder eins, das blockiert ist, wartet wie bei einer Person. Der Auftrag und die History des Items nennen den Bot. Gegen Schleifen zählt er wie ein Agent: das erste Starten eines Tickets ist frei, erneutes Wecken eines Tickets, an dem schon ein Strang arbeitete, zählt als Runde der [Bremse](/de/concepts/agents#bremsen), und ein Ticket, das werkbuch oder eine Person angehalten hat, startet er nicht neu (`409 agent_needs_person`, auch bei **Erneut starten**). Der Schalter gibt keine Rechte: was der Bot im Projekt nicht darf, darf er auch damit nicht. Tokens von Aufträgen und Vorlagen hängen nicht davon ab. **Erneut starten** an einem angehaltenen Ticket darf kein Bot, ob freigeschaltet oder nicht. Mit Kommentaren fragt, weckt und steuert ein freigeschalteter Bot Agenten ebenfalls, begrenzt je Item, siehe [Kommentare von Bots](/de/concepts/agents#kommentare-von-bots).

## Der Manager

Ein Bot der Organisation kann der Manager sein: Er hält die Agenten am Laufen und das Backlog leer. Org-Admins wählen die Rolle unter **Einstellungen → Bots → Agent einrichten → Rolle**, **Entwickler** (Standard) oder **Manager**. Eine Organisation hat höchstens einen Manager; einen zweiten lehnt werkbuch ab, bis der erste wieder Entwickler ist. Der Manager weckt immer Agenten: Die Rolle schaltet **Darf Agenten wecken** ein, und der Schalter bleibt an, solange der Bot die Rolle hat. Geht die Rolle, bleibt der Schalter, wie er ist. Wird der Manager deaktiviert, ist er wieder Entwickler, und ein anderer Bot kann die Rolle übernehmen. Das Modell wählst du wie bei jedem Agenten, Sonnet, solange du kein anderes wählst.

Zwei Einstellungen der Organisation gehören dazu, unter **Einstellungen → Allgemein → Manager**: **Minuten zwischen zwei Runden** (5 bis 1440, Standard 15) und **Projekt für Bugs an werkbuch**, in dem er einen Bug anlegt, wenn werkbuch selbst hakt (Standard keins). Je Projekt wählen Projekt-Admins unter **Projekteinstellungen → Agenten → Manager**, ob **Der Manager pflegt das Backlog** (Standard aus) und mit wie vielen zugewiesenen, noch nicht begonnenen Tickets ein Entwickler-Bot höchstens wartet (**Wartende Tickets je Entwickler-Bot**, 1 bis 50, Standard 5).

Über REST und MCP sind das `role` von `PUT /bots/{user}/agent` (`manage-agents:save-config`), `manager_interval` und `werkbuch_project_id` von `PATCH /organization` (`manage-organization:update`) sowie `manager_backlog` und `manager_max_waiting` von `PUT /projects/{project}/agents` (`manage-agents:save-project-agents`). Was fehlt, behält seinen Wert.

## Der Standard-Bot

Jede Organisation hat einen Standard-Bot mit dem Namen „Automation“. Automatisierungen und die Zeitpläne von Vorlagen handeln in seinem Namen, ihre Änderungen stehen in der History also unter seinem Namen.

Der Standard-Bot ist **Org-Admin**, und das ist Absicht: Eine Automatisierung muss in jedem Projekt handeln können. Das macht seine Tokens mächtig. Ein Token handelt immer mit den Rechten seines Kontos, also **hat ein Token des Standard-Bots überall Admin-Rechte**. Die Oberfläche warnt dich, wenn du eines anlegst. Lege so ein Token nur an, wenn du es brauchst, und behandle es wie ein Admin-Passwort.

Du kannst den Standard-Bot umbenennen. Seine Rolle bleibt Admin, er bleibt aktiv, und du kannst ihn nicht deaktivieren. Mitglied eines Projekts ist er nur, wenn du ihn ausdrücklich hinzufügst.
