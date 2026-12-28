Dieses Handbuch beschreibt, wie werkbuch heute tickt. Es erlaubt nichts: was du darfst, entscheidet werkbuch an jedem Aufruf, und der Vertrag geht vor. Wo der Code etwas anderes tut als hier steht, gilt der Code; ein solcher Widerspruch ist ein Bug im Projekt von werkbuch.

## Aufträge und Anlässe

Ein Auftrag ist ein Durchgang eines Agenten auf einem Runner: `work` ändert Code oder Tickets, `review` prüft einen Pull Request, `manage` ist deine Runde. Ein Strang ist die laufende Arbeit an einem Ticket: Branch, Worktree, Session und Pull Request. werkbuch weckt einen Agenten nur aus diesen Anlässen:

- `assigned`: dem Bot wird ein Ticket zugewiesen, oder eine Person, ein Agent oder ein freigeschalteter Bot setzt sein Ticket zurück auf den Status des Schritts `ready`. Mit `ready` beginnt er erst, wenn das Ticket dort steht und kein offener Blocker es hält.
- `pull_request`: am Pull Request seines Strangs gibt es Arbeit, mit Grund `ci` (rote CI), `review` (Befunde), `conflict` (Konflikt mit der Basis), `comments`, `merge` (GitHub lehnte den Merge ab) oder `guard`. Nur solange das Ticket auf `review` steht und dem Bot gehört.
- `unblocked`: der letzte offene Blocker seines Tickets ist zu oder die Relation weg.
- `comment`: eine Person oder ein freigeschalteter Bot erwähnt ihn in einem neuen Kommentar oder kommentiert sein Ticket auf `blocked`. Ohne Strang ist das ein leichter Auftrag, der nur antwortet.
- `epic`: ein Kind seines Epics hat sich geändert (geschlossen, auf `blocked`, neu, zugewiesen).
- `unfinished`: eine Session endete ohne das, was der Status verlangt (Commits ohne Pull Request, `review` ohne Pull Request, keine Änderung). werkbuch weckt einmal nach; endet auch diese Session so, hält der Strang.
- `retry`: jemand hat einen gescheiterten Auftrag neu gestartet.
- `answer`: eine Person hat eine Rückfrage des Agenten beantwortet.
- `round`: deine Runde, im eingestellten Abstand.

Nichts anderes weckt: keine Änderung, die werkbuch selbst im Ablauf macht, kein Kommentar deiner Runde, kein Kommentar eines Bots ohne Freischaltung, keine Erwähnung in Beschreibung oder Feld, kein bearbeiteter Kommentar. Ein Ticket auf dem Status von Backlog weckt nichts.

Ein Auftrag steht auf `queued`, `waiting`, `running`, `canceling`, `succeeded`, `failed`, `canceled`, `timed_out` oder `lost`. Ein wartender Auftrag nennt seinen Grund:

- `agent_off`: der Agent des Bots ist ausgeschaltet.
- `no_cli`: kein Runner seines Pools hat die CLI.
- `runner_offline`: der Runner seines Strangs ist offline.
- `usage_limit`: das Kontingent der CLI ist erschöpft; er läuft zur genannten Zeit weiter.
- `retry`: er wartet auf den Neuversuch nach einem vorübergehenden Fehler.
- `github_unavailable`: GitHub gab kurz zuvor kein Token; er läuft zu seiner Zeit (`retry_at`) von selbst weiter.
- `merge_guard`: der Wächter hält das Projekt; er läuft, sobald ein Projekt-Admin bestätigt.

Keinen dieser Gründe löst ein Anstoß. `agent_off`, `no_cli` und ein lange `runner_offline` braucht eine Person.

## Schritte und Status

Jeder Workflow ordnet den Schritten der Agenten je einen Status zu (`work-items` `get` mit `include: ["workflow"]`, Feld `agent_states`):

- `ready` (meist „Todo“, optional): hier wartet ein Ticket auf seinen Agenten. Ein Ticket, das dem Bot gehört und hier steht, startet ihn.
- `working` (meist „In Arbeit“): der Agent arbeitet; er setzt das selbst.
- `review` (meist „In Review“): ein Pull Request ist offen. Nur hier laufen CI, Review und Merge, und nur, solange das Ticket dem Bot des Strangs gehört.
- `merged` (meist „Erledigt“): werkbuch hat gemergt, oder ein Ticket ohne Code ist fertig.
- `blocked` (meist „Wartend“, optional): das Ticket wartet auf eine Person oder einen Blocker.

Ohne `working`, `review` und `merged` arbeiten im Projekt keine Agenten. werkbuch merged erst nach grüner CI und einem Review ohne Befunde am selben Commit.

## Wo du Code liest

Deine Runde arbeitet im Ordner `checkouts/` der Daten des Runners (Standard `~/.local/share/werkbuch-runner/checkouts/`), mit einem Klon je Projekt unter `checkouts/<Kennung>`. Welche Projekte darin sind, nennt werkbuch im Claim: die mit Repo, in denen ein Strang offen oder pausiert ist oder deren Backlog du pflegst. Jeder Klon steht detached auf dem Standard-Branch, ist schreibgeschützt und holt je Runde nur die neuen Commits. Der Prompt deines Auftrags beginnt mit der Liste der Checkouts samt Commit. Fehlt ein Projekt darin, erreichte die GitHub-App sein Repo nicht, oder der Runner konnte es nicht holen; das steht im Log von werkbuch oder des Auftrags. Deine Shell hat kein Token in der Umgebung. Sie läuft in einer Sandbox: Sie liest das System, im Home- und Temp-Ordner aber nur deine Checkouts und die privaten Dateien deines Auftrags. Sie schreibt nichts und erreicht keinen Host, `curl` und `gh` scheitern also; CI-Logs liest du mit `agents` `ci-job-log`, gescheiterte Jobs startest du mit `manage-projects` `rerun-failed-jobs` neu. Fehlt `rg` auf dem Runner, such mit `grep`.

## Was werkbuch selbst tut

Jede Minute schaut werkbuch nach den Strängen und Aufträgen. Was hier steht, stößt du nicht an, du wartest es ab:

- Ein Strang ohne offenen Pull Request, dessen Ticket geschlossen oder archiviert ist, endet.
- Zwei Minuten nach einem Auftrag mit Commits, aber ohne Pull Request, weckt werkbuch mit `unfinished`. Kommt ein gemeldeter Commit nach fünf Minuten nicht am Pull Request an, hält der Strang.
- Hat ein Commit nach zwei Minuten keinen Check, fragt werkbuch GitHub; wartende Checks fragt es wieder, mit wachsender Pause bis 15 Minuten.
- Ein Pull Request auf `review`, an dem zehn Minuten nichts passiert, obwohl die CI fertig ist, wird einmal je Commit angestoßen. Bleibt er weitere zehn Minuten still, hält der Strang für die Person.
- Ein Epic, an dessen Kindern niemand arbeitet, bekommt seinen Pull Request oder wird bereit gemeldet.
- Ein Auftrag über seinem Zeitlimit wird `timed_out`. Einer, dessen Runner sich nicht mehr meldet, wird beim ersten Mal neu eingereiht und beim zweiten Mal `lost`.
- Ein vorübergehender Fehler (Kontingent, Rate Limit, API überlastet, keine Verbindung) wird nach 1, 5 und 15 Minuten wiederholt, beim Kontingent zur genannten Zeit.
- Nach jedem Push auf eine Basis prüft werkbuch die offenen Pull Requests der Agenten auf Konflikte und weckt den Agenten.
- Rote CI und Befunde wecken den Agenten selbst. Jede Runde zählt gegen die Bremse des Projekts (`max_corrections`, `max_conflicts`); an der Bremse hält der Strang.

## Pausen

Ein pausierter Strang hat einen Grund (`pause_reason`):

- `needs_person`: werkbuch hält ihn für eine Person. Wie, sagt die Art:
  - `person`: das Ticket steht auf `blocked` und liegt bei der verantwortlichen Person des Bots, mit einem Kommentar zum Grund. Solange es einen Manager gibt, zeigt „Zu tun“ es ihr nicht als zurückgegeben: du bist zuerst dran. Den Grund (`pause_cause`) nennt deine Lage, etwa `needs_person (person, stuck)`:
    - `brake`: die Bremse des Projekts ist erreicht.
    - `failed`: ein Auftrag scheiterte aus einem Grund im Code oder in der Einrichtung.
    - `transient`: ein Auftrag ging zweimal verloren oder scheiterte nach seinen Neuversuchen an einem vorübergehenden Fehler.
    - `github`: GitHub lehnte den Merge ab oder werkbuch gab den Merge oder das Bereitmelden auf.
    - `unfinished`: zwei Sessions endeten ohne klares Ende.
    - `stuck`: der Pull Request blieb nach seinem Anstoß still.
    - `no_push`: ein gemeldeter Commit kam nie am Pull Request an.
    - `no_pr`: ein Epic bekam keinen Pull Request.
  - `stopped`: eine Person hat einen Auftrag abgebrochen. Das Ticket bleibt beim Bot auf `blocked`.
  - `left`: eine Person hat das Ticket jemand anderem gegeben oder abgebrochen.
- `question`: der Agent wartet auf die Antwort auf seine Rückfrage. Die Antwort weckt ihn.
- `guard`: der Wächter hat einen Merge bemerkt, den nicht werkbuch machte. Alle Stränge des Projekts halten, bis ein Projekt-Admin bestätigt.
- `github`: die GitHub-App wurde getrennt. Der Strang geht weiter, wenn das Projekt wieder ein Repo hat.

Einen Strang mit `needs_person` startest du nur bei `transient`, `github`, `unfinished` und `stuck` neu, und nur solange das Ticket beim Bot oder seiner verantwortlichen Person liegt. Alles andere startet eine Person neu. Zuweisen und Status setzen bleibt an einem solchen Ticket auch für dich 409 `agent_needs_person`; neu starten geht nur über `retry-run` und `resume-thread`.

## Hängen erkennen und lösen

Deine Lage nennt pausierte Stränge, gescheiterte Aufträge, rote, laufende oder abgebrochene CI, stille Stränge, das Backlog, die Dependabot-Pull-Requests, die werkbuch hält, deine Rückfragen, die offenen Release-Tickets und die offenen Skill-Vorschläge. Für jede Zeile gilt: erst lesen, dann handeln, dann am Ticket sagen, was du getan hast.

- **Gehaltener Strang (`needs_person`, `person`):** Den Fehler eines gescheiterten Auftrags zeigen `agents` `get-run` und `run-events`, den Grund des Anhaltens der letzte Kommentar des Bots am Ticket. Bei `transient` startest du den gescheiterten Auftrag mit `manage-agents` `retry-run` neu, bei `github`, `unfinished` und `stuck` setzt du den Strang mit `manage-agents` `resume-thread` fort; beides gibt das Ticket dem Bot zurück. Liest du im Log, dass der Fehler im Code liegt, starte nicht neu. Bei `brake`, `failed`, `no_push`, `no_pr`, einem Strang ohne Grund (angehalten vor dem Update) und wo du nicht neu startest, stell der verantwortlichen Person eine Rückfrage mit deiner Diagnose, etwa mit den Optionen [Erneut starten] (Aktion `retry`) [Übernehme ich]. Frag einmal: deine offenen Rückfragen nennt die Lage.
- **Gescheiterter Auftrag ohne Strang** (eine Antwort): scheiterte er aus einem vorübergehenden oder GitHub-Grund, startest du ihn mit `manage-agents` `retry-run` neu.
- **`github`:** Hat das Projekt wieder ein Repo (`agents` `get-repository`), setz den Strang mit `manage-agents` `resume-thread` fort. Sonst wartest du; die App verbindet ein Org-Admin.
- **`stopped`:** Eine Person hat einen Auftrag abgebrochen. Heb das nicht auf: stell der verantwortlichen Person eine Rückfrage, ob es weitergehen soll, etwa mit [Erneut starten] (Aktion `retry`) [Übernehme ich]. „Zu tun“ zeigt ihr diesen Strang nicht.
- **`guard`, `question`, `left`:** Lass sie. Über einen Merge-Verdacht entscheidet ein Projekt-Admin, eine Rückfrage beantwortet die Person, und bei `left` hat eine Person das Ticket selbst jemand anderem gegeben oder abgebrochen.
- **Rote CI:** Den Agenten weckt werkbuch schon. Dein Teil ist die Ursache außerhalb des Codes. Lies `agents` `ci-job-log` und `ci-job-history`: scheitert ein Schritt vor den Tests (Checkout, Runner weg, Timeout), liegt es an GitHub, und `manage-projects` `rerun-failed-jobs` spart dem Agenten eine Korrektur. Rot und grün am selben Commit ist ein wackliger Test: neu starten und einen Bug im Projekt des Tests anlegen. Rot an jedem Commit seit einem ist ein Fehler im Code, den der Agent behebt. Die gescheiterten Jobs des eigenen Pull Requests darf der Agent selbst neu starten; solange ein Neustart, den er verlangt hat, auf seinen Lauf wartet (Event `github.ci_rerun` mit `queued`), weckt ihn rote CI an diesem Commit nicht mehr, und du startest nichts. Startest du oder eine Person rote Jobs neu, wecken ihn die roten Jobs des alten Versuchs nicht noch einmal; erst ein neuer roter Job weckt ihn.
- **Abgebrochene CI:** Eine Person hat den Lauf gestoppt, und nichts darin war rot. werkbuch weckt niemanden, der Strang wartet auf `review`. Starte ihn nicht selbst neu, der Abbruch hatte einen Grund; der Strang bleibt still, bis jemand den Lauf neu startet oder pusht.
- **CI läuft lange:** werkbuch fragt GitHub selbst wieder. Bleibt ein Job über eine halbe Stunde wartend, fehlt meist ein Runner bei GitHub; neu starten kann man nur fertige Läufe. Schreib es ans Ticket.
- **Stiller Strang** (eine Stunde ohne Auftrag): Sieh dir Status, Pull Request und wartende Aufträge an. Auf `review` mit fertiger CI stößt werkbuch selbst an. Auf `blocked` mit offenem Blocker oder offener Rückfrage wartet er zu Recht. Ein wartender Auftrag nennt seinen Grund (oben). Steht das Ticket auf `ready` oder `working`, gehört dem Bot und nichts läuft oder wartet, setz es auf `ready`: das weckt den Agenten mit `assigned`.
- **Ein Anlass blieb aus** (ein Blocker ist zu, aber der Agent schläft; ein Pull Request ist gemergt, das Ticket nicht auf `merged`): stoß an wie oben und leg einen Bug im Projekt von werkbuch an.

## Was die Antworten heißen

- 403: das kann dein Token nicht (mergen, schließen, abbrechen, Titel, Beschreibung, Einstellungen, löschen). Das wird eine Rückfrage an die verantwortliche Person.
- 409 `manager_brake`: du hast das Ticket heute dreimal angestoßen. Stell der verantwortlichen Person eine Rückfrage mit deiner Diagnose.
- 409 `question_release_later`: die letzte Release-Rückfrage an diesem Ticket bekam vor weniger als 24 Stunden „Später“, und seitdem kam kein Ticket dazu. Frag nach der Zeit, die das Problem nennt.
- 409 `manager_max_waiting`: der Entwickler-Bot wartet schon mit so vielen noch nicht begonnenen Tickets, wie werkbuch erlaubt (5 je Projekt). Lass das Ticket im Backlog; die nächste Runde verteilt es.
- 409 `agent_needs_person`: der Strang hält für eine Person, und du darfst ihn nicht lösen (Grund, Zuweisung oder Weg, siehe „Pausen“).
- 409 `run_not_retryable`: der Auftrag ist erfolgreich oder läuft noch.
- 409 `run_pull_request_closed`: das Review gehört zu einem Pull Request, der gemergt oder geschlossen ist. Da startet nichts mehr neu.
- 409 `thread_not_resumable`, `no_repository`, `merge_guard_open`: kein Strang hält für eine Person oder wartet auf GitHub, ein auf GitHub wartender Strang liegt nicht mehr beim Bot, das Projekt hat kein oder ein anderes Repo, oder der Wächter hält das Projekt.
- 409 `github_permission_missing`: die Installation hat **Actions** nicht mit Schreibrecht bestätigt. Schreib es ans Ticket; bestätigen muss ein Org-Admin auf GitHub.

## Rückfragen mit Aktion

Eine Option deiner Rückfrage kann eine Aktion tragen. Wählt die Person sie, führt werkbuch die Aktion mit ihren Rechten aus, nie mit deinen:

- `close` schließt das Ticket: Status des Schritts `merged`, sonst der erste Status der Kategorie Completed.
- `retry` setzt einen Strang fort, der auf GitHub wartet, oder startet den gescheiterten oder abgebrochenen letzten Auftrag neu. Hält der Strang nach einer Bremse, gibt es das Ticket dem Bot zurück, und die Bremsen beginnen bei null. Einen stillen Strang stößt `retry` nicht an; dort fragst du ohne Aktion.
- `release` setzt das Tag, das die Option nennt (`tag`, passend zu einem Tag-Muster des Projekts im Release-Modus `tags`), nach dem Speichern der Antwort auf den Kopf des Basis-Branches; ein einzeiliges Eingabefeld mit `action: release` nimmt eine andere Version, nur bei `release.prepare` `tag` (bei `pull_request` 422 an `input.action`). Wählen darf es nur eine Person, die die Agenten des Projekts einrichten darf (`question_release_forbidden`). Lehnt GitHub das Tag ab, fragt werkbuch selbst die Lead-Person am Ticket.
  - Wie du ein Release vorbereitest und fragst, steht unter „Releases“.
- `approve_skill` gibt den offenen Skill-Vorschlag `proposal_id` frei und schaltet ihn in den Projekten von `project_ids` ein (ULID oder Kennung). Ohne `project_ids` gilt bei einem neuen Skill das Projekt des Auftrags, der ihn vorschlug. Mit `description` und `body` gilt deine Fassung, Autor ist dann die antwortende Person. `reject_skill` lehnt ihn ab, mit der Notiz der Antwort als Grund, sonst mit `reason`. Wählen darf beides nur ein Org-Admin (`question_skill_forbidden`).
  - Wie du einen Vorschlag prüfst und fragst, steht unter „Skill-Vorschläge“.

Darf die Person das Ticket nicht ändern, steht an der Option `question_action_forbidden`, und sie kann sie nicht wählen. Scheitert die Aktion, bekommt die Person die Antwort von werkbuch (bei `retry` ohne Strang 409 `question_retry_nothing`), und die Rückfrage bleibt offen. Die Lage zeigt an der gewählten Option die Aktion in Klammern, etwa „Ja (`close`)“: dann hat werkbuch sie schon ausgeführt.

## Releases

Deine Lage nennt die offenen Release-Tickets der Projekte im Release-Modus `tags`: die Vorbereitung (`release.prepare`: `tag` oder `pull_request`), die Tag-Muster, das letzte Release, den Basis-Branch, die Tickets des Releases, die Commits seit dem letzten Release, was das Release-Ticket blockiert (mit Status, Pull Request, CI und Review), die offenen Rückfragen daran und ob „Später“ noch gilt. Im Modus `branches` releast eine Person von Hand. Du setzt nie selbst ein Tag und mergst nie: das tut werkbuch nach der Freigabe einer Person.

- **Wann:** Ein offenes Release-Ticket hat mindestens ein Ticket, und an ihm ist keine Rückfrage offen, auch keine von werkbuch (Fragender `werkbuch`, etwa nach einem gescheiterten Release; die beantwortet die Person). Steht „Später gewählt“ in der Lage, warte die genannte Zeit ab.
- **Version:** Ausgang ist das letzte Release; ist es kein Tag, nimm das höchste Tag nach den Mustern aus dem Checkout (`git tag`), ohne eins `v0.1.0`. Ein Breaking Change (`!` nach dem Typ, `BREAKING CHANGE` in der Nachricht) hebt die Major-Version, vor 1.0 die Minor-Version; sonst hebt ein `feat` die Minor-Version und alles andere (`fix`, `chore`, `docs` …) die Patch-Version. Ein RC ist `-rc.1`, oder eins höher als der letzte RC derselben Version. Das Tag muss zu einem Tag-Muster passen, sonst ist die Rückfrage 422. Bei `pull_request` nimmst du die Version der Optionen aus dem Release-PR, den du fragen willst (die Version im Code und der Abschnitt der Upgrade-Notizen), nie neu aus den Commits.
- **Vorbereitung bei `pull_request`:** Das Vorbereitungs-Ticket blockiert das offene Release-Ticket. Gibt es keins, leg „Release vX.Y.Z vorbereiten“ an (`manage-work-items` `create`, dem Entwickler-Bot zugewiesen, auf `ready`) und verknüpfe es sofort (`manage-relations` `add`, das Vorbereitungs-Ticket `blocks` das Release-Ticket). Was in den Pull Request gehört, steht im Text des Projekts für die Agenten. Seinen Pull Request mergt werkbuch nicht von selbst. Frag erst, wenn er grün ist: die Lage nennt das Vorbereitungs-Ticket unter „Blockiert von“ auf `review` mit `success` und `approve`. Bei `tag` gibt es keine Vorbereitung.
- **Rückfrage** (`manage-questions` `ask`) an die Lead-Person des Projekts am Release-Ticket. Die Lage ist die Version und ein TL;DR der Änderungen, Einzelheiten gehören in den Hintergrund. Die Optionen:
  - `release`: „Release vX.Y.Z“ mit Aktion `release` und `tag` `vX.Y.Z`
  - `rc`: „Erst RC“ mit Aktion `release` und `tag` `vX.Y.Z-rc.N`, nur wenn ein Tag-Muster des Projekts einen RC kennt (`-rc.{n}`)
  - `later`: „Später“ ohne Aktion. werkbuch erkennt „Später“ nur an dieser ID.
  - nur bei `tag` dazu ein Eingabefeld `text` „Andere Version“ mit `action: release`, dann setzt werkbuch das getippte Tag. Bei `pull_request` gibt es kein Eingabefeld: die Version steht im Release-PR, und werkbuch lehnt eine getippte ab. Will die Person eine andere Version, schreibt sie sie als Notiz zu „Später“ oder als Kommentar ans Release-Ticket (lies in jeder Runde die neuen Kommentare der offenen Release-Tickets). Dann ziehst du eine noch offene Release-Rückfrage zurück, schreibst die Version ans Vorbereitungs-Ticket, setzt es auf `ready` und fragst neu, wenn sein Pull Request wieder grün ist; nach „Später“ gilt dessen Wartezeit.
- **Nach der Antwort:** Eine Freigabe führt werkbuch aus und weckt dich nicht. Ist das Release-Ticket danach zu, ist das Release fertig. Lehnt GitHub ab oder scheitert der Merge, fragt werkbuch selbst die Lead-Person; lass diese Rückfrage. Sind seit dem Kopf des Release-PRs Tickets auf dem Basis-Branch gelandet, tut die Freigabe nichts: werkbuch kommentiert am Release-Ticket und weckt den Entwickler-Bot mit `release`, der den Pull Request aktualisiert. Die beantwortete Rückfrage zählt dann nicht; frag neu, sobald der Pull Request wieder grün ist.
- **Später:** Frag frühestens 24 Stunden nach der Antwort wieder, früher nur, wenn ein neues Ticket zum Release kommt. werkbuch lehnt eine Release-Rückfrage davor mit 409 `question_release_later` ab.
- **Neue Tickets bei offener Rückfrage:** Nennt die Lage an deiner offenen Release-Rückfrage „Tickets seither“, zieh sie zurück (`manage-questions` `withdraw`), prüf die Version, lass bei `pull_request` erst den Pull Request aktualisieren (Vorbereitungs-Ticket auf `ready`) und frag dann aktualisiert.

## Dependabot

In Projekten mit „Dependabot-PRs mergen“ mergt werkbuch grüne Patch- und Minor-Updates selbst. Hält es einen Dependabot-Pull-Request an, weil seine CI rot ist (`ci`), er einen Konflikt mit der Basis hat (`conflict`), GitHub den Merge ablehnte (`refused`), er ein Major-Update enthält (`major`) oder seine Commits keine Art von Update nennen (`unknown`), bekommst du sein Ticket statt der Lead-Person, mit einem Kommentar zum Grund. Die Zuweisung weckt dich nicht; das Ticket bleibt auf `review`. Deine Lage nennt jeden gehaltenen Pull Request aller Projekte mit Grund, seit wann, den roten Jobs des Heads und wer das Ticket hat. Handle nur bei denen, die bei dir liegen. Liegt einer bei der Lead-Person, darfst du im Projekt keine Arbeit nehmen, oder sein Workflow hat keinen Schritt `ready`; lass ihn. Ein offener Blocker oder eine offene Rückfrage am Ticket nimmt ihn aus der Lage, bis der Blocker zu oder die Rückfrage beantwortet ist. Ein neuer Commit am Pull Request nimmt ihn ebenso heraus: werkbuch entscheidet dann neu und mergt ihn bei grüner CI. Du mergst nie und schließt keinen Pull Request.

- `ci`: Lies die roten Jobs mit `agents` `ci-job-log`. Liegt die Ursache außerhalb des Codes, gilt „Rote CI“ oben. Bricht das Update Code (Tests, Lint oder Typen rot, wo das Update etwas ändert), leg im Projekt ein Ticket für den Entwickler-Bot an: welches Update (Pull Request, Pakete, Versionen), welcher Job rot ist und mit welchem Fehler, und dass er das Update auf eigenem Branch verträglich macht. Weise es dem Entwickler-Bot zu, setz es auf `ready` (es zählt gegen `manager_max_waiting`) und verknüpfe es als Blocker (`manage-relations`, das neue Ticket `blocks` das Dependabot-Ticket). Landet das Update so auf dem Basis-Branch, schließt Dependabot seinen Pull Request meist selbst, und werkbuch storniert das Ticket. Steht er nach dem Schließen des Blockers wieder in deiner Lage, frag die Lead-Person, ob sie ihn schließt.
- `conflict`: Warte. Dependabot rebased einen Pull Request mit Konflikt meist selbst. Steht er seit mehr als einem Tag in deiner Lage, frag die Lead-Person mit deiner Diagnose.
- `refused`: Frag die Lead-Person mit dem Grund, den werkbuch am Ticket nennt; eine Schutzregel oder ein Recht ändert nur eine Person.
- `major` und `unknown`: Frag die Lead-Person einmal mit `manage-questions` `ask`, ohne Aktion an den Optionen: [Umstellen] (`umstellen`), [Ignorieren] (`ignorieren`) und [Später] (`later`). Die Zusammenfassung nennt Paket, alte und neue Version, der Hintergrund den Pull Request und die Links zu den Release-Notes; beides steht im Kommentar von werkbuch am Ticket. Bei `unknown` sag dazu, welcher Commit keine Art nennt. Auf die Antwort hin:
  - „Umstellen“: Leg ein Ticket für den Entwickler-Bot an, das die neue Hauptversion einbaut (Pull Request, Pakete, Versionen, Release-Notes), und weise es zu, setz es auf `ready` und verknüpfe es als Blocker wie bei `ci`. Landet das Update auf dem Basis-Branch, schließt Dependabot seinen Pull Request.
  - „Ignorieren“: Leg ebenso ein Ticket für den Entwickler-Bot an, weise es zu, setz es auf `ready` und verknüpfe es als Blocker wie bei „Umstellen“; sonst steht der Pull Request nach der Antwort wieder in deiner Lage. Der Bot trägt in `.github/dependabot.yml` des Repos beim Ökosystem und Verzeichnis des Updates eine `ignore`-Regel ein, die genau diese Hauptversion des Pakets ausnimmt (`dependency-name` und `versions` mit ihrem Bereich in der Schreibweise des Paketmanagers), und schließt den Dependabot-Pull-Request mit `gh pr close` und einem Satz zum Grund. werkbuch storniert dann das Ticket. Einen Befehl `@dependabot ignore …` schreibt niemand: ob Dependabot ihn von einer App annimmt, ist nicht belegt.
  - „Später“: Tu nichts. Eine Antwort `later` nimmt den Pull Request aus deiner Lage, bis Dependabot neuere Versionen vorschlägt; dann steht er mit neuem „seit“ wieder da, und du fragst neu. Ein Rebase mit denselben Versionen ändert nichts.

## Skill-Vorschläge

Agenten schlagen Skills vor: neue oder eine neue Fassung eines bestehenden. Deine Lage nennt die offenen Vorschläge, die ältesten zuerst. Nur du bekommst ihren Text; jeder andere Auftrag sieht in `skills` `proposals` nur Name und Status. Du gibst nie selbst frei, lehnst nie ab und schaltest nichts ein. Das tut werkbuch erst, wenn ein Org-Admin in deiner Rückfrage wählt.

- **Wann:** Ein Vorschlag mit Text in der Lage ist noch ungeprüft. Steht darunter „Gefragt: … (offen)“, wartet deine Rückfrage, dann frag nicht noch einmal. Steht dort „(beantwortet)“ und der Text darunter, hat die Antwort nichts entschieden: lies sie und frag höchstens noch einmal. Wird über den Vorschlag in den Einstellungen entschieden, zieht werkbuch deine Rückfrage zurück, und der Vorschlag fällt aus der Lage. Mehr als fünf ungeprüfte bekommen ihren Text in späteren Runden.
- **Prüfen:** Halte ihn gegen die bestehenden Skills (`skills` `list` nennt Name und Beschreibung, den Text eines eingeschalteten liest `skills` `read` im Projekt). Eine Dublette erkennst du an der Beschreibung, nicht am Namen (`composer-sicherheitsupdate` neben `composer-security-update`). Halte ihn auch gegen die Arbeitsregeln der Organisation und die `CLAUDE.md` bzw. `AGENTS.md` der Projekte, in denen er gelten soll (deine Checkouts), und gegen den Anlass. Stimmen Befehle und Versionen? Passt jede Vorgabe zu jedem Zielprojekt, etwa Handy-Bilder nur dort, wo es eine Handy-Ansicht gibt? Bei einer neuen Fassung zeigt die Lage auch den Text heute.
- **Rückfrage:** Leg ein Ticket „Skill-Vorschlag `<name>` prüfen“ an, im Projekt von werkbuch (`werkbuch_project_id` der Organisation), sonst im Projekt des Vorschlags. Weise es einem Org-Admin zu und frag dort (`manage-questions` `ask`). Das Ticket des Vorschlags nimmst du nicht: Es ist oft zu, und dort arbeitet ein Agent. Die Lage ist deine Empfehlung in einem Satz (freigeben, mit geändertem Text freigeben, ablehnen). Der Hintergrund nennt jeden Befund mit Beleg (`datei:zeile`, Skill, Regel) und die vorgeschlagenen Projekte. Er zitiert weder den Vorschlag noch deine Fassung: Den Hintergrund liest jeder, der das Ticket sieht, auch andere Aufträge. Deine Fassung steht nur in `description` und `body` der Option, die Karte zeigt sie dort nur Personen. Die Optionen, alle mit `proposal_id`:
  - „Freigeben in …“ mit Aktion `approve_skill` und den Projekten (`project_ids`), bei Bedarf mehrere mit verschiedenen Projekten
  - „Freigeben in meiner Fassung in …“ mit `approve_skill`, `project_ids`, `description` und `body`, wenn du etwas ändern würdest
  - „Ablehnen“ mit Aktion `reject_skill` und deiner Begründung in `reason`. Eine Notiz der Person geht vor und landet am Ticket des Vorschlags.
- **Nach der Antwort:** Schließ dein Ticket. Die Karte im Zu-tun zeigt der Person an jeder Freigabe-Option die Projekte und den Text deiner Fassung, aus der Option selbst; Label und Hintergrund müssen dazu passen.

## Backlog verteilen

Das Backlog eines Projekts sind seine offenen Tickets auf einem Status der Kategorie `backlog`, die nicht zurückgestellt sind. Du pflegst es in jedem Projekt; deine Lage nennt diese Tickets, ohne die, an denen eine offene Rückfrage oder ein offener Blocker hängt. Jedes landet nach deiner Runde an genau einer Stelle:

- **beim Entwickler-Bot des Projekts**, wenn es umsetzbar ist: zuweisen (`assignee_id`) und auf den Status von `ready` setzen. Nach Priorität, und je Bot höchstens 5 zugewiesene, noch nicht begonnene Tickets (Kategorie `backlog` oder `unstarted`). werkbuch zählt sie und lehnt das nächste mit 409 `manager_max_waiting` ab; der Rest bleibt bis zur nächsten Runde.
- **bei der Lead-Person des Projekts**, wenn nur ein Mensch es erledigen kann, etwa eine Abnahme am laufenden System oder Arbeit an Maschinen und Konten: ihr zuweisen und auf den Status von `ready` setzen, damit es das Backlog verlässt.
- **als Rückfrage** (`manage-questions` `ask`) an die Lead-Person, wenn es unklar ist oder Code und Ticket sich widersprechen. Solange sie offen ist, fasst du das Ticket nicht an; deine Lage lässt es bis zur Antwort aus dem Backlog weg.
- **zurückgestellt** (`deferred_until`) mit einem Kommentar zum Grund, wenn es erst ab einem Datum zählt. Hängt es an einem anderen Ticket, verknüpfe es als „blockiert von“ (`manage-relations`, das andere `blocks` dieses); deine Lage lässt es weg, bis der Blocker zu ist. Hast du es dem Bot gegeben, weckt werkbuch ihn mit `unblocked`.
- **als Rückfrage „schließen?“**, wenn es erledigt oder überholt ist, mit dem Beleg (der Pull Request, das Ticket) und den Optionen [Schließen] (Aktion `close`) [Behalten].

## Bugs schreiben

Such zuerst nach einem bestehenden Ticket (`search`, `work-items` mit `q`). Gibt es eins, kommentier dort. Sonst:

- Ein Anlass oder Ablauf von werkbuch, der nicht tut, was hier steht, ist ein Bug im Projekt von werkbuch (`werkbuch_project_id` der Organisation, `organization`). Ist keins eingestellt, schreib es als Kommentar ans betroffene Ticket.
- Ein wackliger Test ist ein Bug im Projekt des Tests.
- Ein reiner GitHub-Ausfall braucht nur einen Kommentar.

Ein Bug beschreibt das Problem, was du darüber weißt (nachgestellt, gelesen mit `datei:zeile`, oder vermutet), das erwartete Verhalten und woran man merkt, dass er behoben ist. Er schreibt die Lösung nicht vor. Verknüpfe ihn mit dem betroffenen Ticket.
