# Agenten

Ein Agent ist ein [Bot](/de/bots), der selbst an Items arbeitet. Weist du ihm ein Item zu, setzt ein [Runner](/de/runner), eine eigene Maschine mit Claude Code oder Codex, es um, öffnet einen Pull Request, lässt CI und ein unabhängiges Review laufen, behebt, was sie finden, und werkbuch mergt, sobald alles grün ist. Fragst du ihn etwas in einem Kommentar, antwortet er aus Wiki, Items und Code des Projekts.

Ein Agent arbeitet wie ein Mitarbeiter. werkbuch weckt ihn zu wenigen Anlässen (ihm wurde ein Item zugewiesen, sein Pull Request braucht ihn, sein Blocker ist erledigt, eine Person kommentiert); er liest selbst, wie die Lage ist, und entscheidet. Er setzt den Status seines Items, legt Items an, weist zu und verknüpft, in den Grenzen seines Workflows ([was ein Auftrag darf](/de/runner#was-ein-auftrag-darf)). Er mergt nie: werkbuch mergt, und nur nach grüner CI und einem unabhängigen Review desselben Commits. Ein Item, an dem ein Agent arbeitet, sieht aus wie jedes andere: dieselbe History, dieselben Benachrichtigungen, dieselben Automatisierungen.

| Begriff | Heißt |
|---|---|
| Agent | ein Bot mit eingeschaltetem Agenten: Runner-Pool, CLI, Modelle |
| Runner | eine Maschine mit dem Daemon `werkbuch-runner` |
| Auftrag | ein Lauf eines Agenten auf einem Runner: **Arbeit** oder **Review**, mit den Anlässen, die ihn weckten |
| Strang | die laufende Arbeit an einem Item oder Epic: Branch, Worktree, Session des CLI, Pull Request |

## Vor dem ersten Auftrag

1. **Ein Runner:** unter **Einstellungen → Runner** verbinden ([Runner](/de/runner)).
2. **GitHub**, für Projekte mit Code: die App unter **Einstellungen → GitHub** verbinden und das Repo des Projekts unter **Projekteinstellungen → Agenten** wählen ([GitHub](/de/github)). Ein Projekt ohne Repo geht auch, siehe [ohne Repo](#ohne-repo).
3. **Der Setup-Befehl**, für Projekte mit Code: unter **Projekteinstellungen → Agenten**, damit jeder Worktree seine Abhängigkeiten und eine eigene Testumgebung bekommt, mit DDEV einen eigenen Projektnamen je Strang ([Setup und Teardown](/de/runner#setup-und-teardown)). Er läuft vor jedem Auftrag, der Code ändert; schreib ihn also so, dass er wiederholt laufen darf. Ein optionaler Stop-Befehl (bei DDEV `ddev stop`) läuft nach jedem solchen Auftrag und hält ruhende Stränge von der CPU fern. Werte, die die App braucht und die nicht im Repo stehen, etwa Testschlüssel, kommen aus den [Variablen](#variablen) des Projekts.
4. **Das Ruleset des Basis-Branchs:** Verlangt es eine Freigabe, trag die App in seine Bypass-Liste ein, nur für Pull Requests; sonst kann werkbuch nicht mergen ([Freigabe verlangt](/de/github#freigabe-verlangt)).
5. **Ein Bot als Agent:** **Einstellungen → Bots → Agent einrichten**: an, der Runner-Pool (keiner angehakt: alle Runner), das CLI, das Standard-Modell und ein Modell je Auftragstyp. Der Bot braucht eine verantwortliche Person, muss aktiv und Mitglied des Projekts mit dem Recht sein, Items zu bearbeiten. Der Standard-Bot kann kein Agent sein.
6. **Die Schritte des Workflows:** Der Workflow des Projekts nennt für jeden der drei [Schritte der Agenten](/de/concepts/workflows#schritte-der-agenten) einen Status: In Arbeit, In Review, Gemergt. Ohne alle drei arbeiten die Agenten in seinen Projekten an keinem Item, und die Zuweisung an einen Bot bleibt eine normale Zuweisung; Erwähnungen beantworten sie trotzdem (eine Antwort bewegt kein Item).

Wo etwas fehlt, sagt das Item unter seinem Titel warum, und **Projekteinstellungen → Agenten** sagt es für das Projekt.

## Der Ablauf

```
Bot zugewiesen ─► Arbeit: Agent setzt In Arbeit
  └─ Pull Request offen, Agent setzt In Review, Session endet
       ├─ Konflikt mit der Basis ─┐
       ├─ CI rot ─────────────────┤
       ├─ CI grün ─► Review       │
       │    ├─ Befunde ───────────┴─► Arbeit (Pull Request) ─► Agent setzt In Arbeit ─► Push ─► In Review (CI …)
       │    └─ keine Befunde ─► werkbuch mergt ─► Gemergt
       └─ Bremse (3 Runden CI und Review / 2 Konflikte) ─► Pending, Item an die verantwortliche Person
```

1. **Zugewiesen:** Jemand weist dem Bot das Item zu (auch eine Vorlage, deren Assignee der Bot ist). werkbuch reiht einen Auftrag **Arbeit** ein. Beim Start setzt werkbuch keinen Status: der Agent setzt das Item selbst auf **In Arbeit**.
2. **Pull Request:** Der Agent arbeitet in einem Worktree auf dem Branch `agent/<KEY>-<slug>`, testet, committet, pusht und öffnet einen Pull Request mit `Fixes <KEY>`. werkbuch verknüpft ihn; der Agent setzt das Item auf **In Review** und beendet seine Session. Hat ein früherer Strang des Items den Namen schon benutzt (Pull Request geschlossen, dann neu zugewiesen), bekommt der neue Strang `-2`, `-3` …, damit der alte Worktree ihn nicht hält; von Hand angelegte oder auf dem Remote gebliebene Namen werden nicht geprüft.
3. **CI:** werkbuch hört die Checks des Head-Commits. Grün heißt: Jeder Check-Run, jeder Workflow-Lauf von GitHub Actions und jeder Commit-Status dieses Commits ist fertig, und keiner ist gescheitert; rot, sobald einer scheitert, auch wenn andere noch laufen. Ein Repo ohne jeden Check gilt als grün, wenn GitHub zwei Minuten nach dem Push keinen für den Commit hat.
4. **Review:** Bei grüner CI reviewt der Review-Agent des Projekts den Pull Request, immer mit frischer Session und ohne den Kontext der Umsetzung; ohne Review-Agent reviewt der Bot des Strangs selbst. Einmal je Head-Commit; ein neuer Push macht ein laufendes Review hinfällig.
5. **Befunde:** Rote CI oder Befunde im Review wecken den Agenten im selben Strang (Anlass *Pull Request*); werkbuch setzt keinen Status, der Agent setzt das Item selbst zurück auf **In Arbeit** und nach seinem Push wieder auf **In Review**. Der Auftrag läuft mit fortgesetzter Session (oder mit neuer Session, siehe [Bremsen](#bremsen)). werkbuch nennt die gescheiterten Checks mit Links; deren Logs liest der Agent selbst. Danach laufen CI und Review erneut. Ein abgebrochener Check ist nicht rot: Hat jemand einen Lauf abgebrochen und ist kein Check rot, steht die CI auf **CI abgebrochen**, und es passiert nichts (keine Korrektur, die Bremse zählt nicht, kein Review, kein Merge), bis jemand den Lauf neu startet oder pusht; dann zählt der neue Lauf. Ist ein anderer Check rot, ist die CI rot, ebenso bei einem Zeitlimit (`timed_out`).
6. **Merge:** Mit einem Review ohne Befunde und grüner CI auf demselben Head-Commit und einem mergebaren Pull Request mergt werkbuch mit der Merge-Methode des Projekts und löscht den Branch. Das Item geht auf **Gemergt**. Liegt der Pull Request hinter seinem Basis-Branch (inzwischen wurde ein anderer gemergt), holt werkbuch zuerst den Basis-Branch in seinen Branch und wartet die CI dieses Commits ab; rote CI wird eine Korrektur, ein Konflikt ein Konflikt-Auftrag. Das Review gilt weiter, weil die Basis ohne Konflikt hineinkam. Das Item sagt es in einem Kommentar. Je Repo und Basis-Branch bekommt immer nur ein Pull Request die Basis und wird gemergt: die übrigen warten in einer Merge-Schlange in der Reihenfolge ihrer Freigabe, und ihr Item sagt, hinter welchem Pull Request. Ist der an der Reihe gemergt oder scheidet aus (rote CI, ein Konflikt, Befunde, eine Person nimmt ihn), kommt der nächste von selbst dran, so kostet ein Merge einen CI-Lauf mehr und nicht einen je offenem Pull Request. **Projekteinstellungen → Agenten → Nur aktuelle PRs mergen** schaltet das aus (Standard an); dann mergt werkbuch ohne Schlange, und Pull Requests, die schon darin warten, werden binnen einer Minute gemergt. Das Urteil des Reviews steht als Kommentar am Pull Request (die App kann ihren eigenen Pull Request nicht freigeben).

Erledigt erst nach dem Merge: Erledigt setzt die Resolution, schließt über [Automatisierungen](/de/concepts/automations) ein Eltern-Epic und startet die Frist von Auto-Archiv.

Ein **Konflikt** mit dem Basis-Branch geht vor CI und Review: werkbuch prüft die offenen Pull Requests der Agenten nach jedem Push auf ihre Basis und vor jedem Merge und weckt den Agenten (Anlass *Pull Request*, Konflikt). Der Agent mergt die Basis in den Branch (kein Rebase, kein Force-Push), löst die Konflikte, lässt die betroffenen Tests laufen und pusht.

Solange ein Auftrag, der Code ändert, wartet oder läuft, entscheiden CI und Review nichts; ihre Befunde warten am Strang. Endet der Auftrag ohne neuen Commit, wecken wartende Befunde den Agenten erneut; mit neuem Commit fallen sie weg. Sonst richtet sich werkbuch nach dem Status des Items ([Wenn eine Session endet](#wenn-eine-session-endet)): auf **In Review** wird derselbe Head-Commit erneut reviewt, auch ohne neuen Commit (etwa weil die Befunde keine Änderung am Code brauchten), und neue Befunde wecken den Agenten erneut, eine Runde, die die Bremse zählt.

Einen **roten Job, dessen Ursache außerhalb des Pull Requests liegt** (ein Checkout, der GitHub nicht erreichte, ein Runner weg, ein Zeitlimit), startet der Agent über werkbuch neu (`manage-projects` `rerun-failed-jobs`), nie mit einem leeren Commit, und nur für Läufe am Branch seines eigenen Strangs. GitHub startet die gescheiterten Jobs erst, wenn der ganze Lauf fertig ist: Bis dahin merkt sich werkbuch den Neustart am Strang und startet ihn, sobald kein Check des Commits mehr läuft, und der Agent beendet seine Session. Rote CI an diesem Commit weckt ihn erst wieder, wenn der neue Versuch durch ist. Startet jemand anderes den Lauf inzwischen neu, zählt dieser Versuch, und werkbuch startet keinen zweiten. Dafür braucht die Installation der GitHub-App `actions: write`. Ein GitHub-Token mit `actions: write` bekommt ein Agent nie: Damit könnte er Läufe abbrechen und löschen und jeden Workflow auf jedem Ref per Hand starten (`workflow_dispatch`), auch Releases. Einen Workflow per Hand startet er über eine Rückfrage an eine Person.

CI, Review und Merge laufen nur weiter, solange das Item auf **In Review** steht und dem Bot des Strangs zugewiesen ist. Ziehst du es auf einen anderen Status oder nimmst es dir, mergt werkbuch nichts, auch wenn die Freigabe schon da ist; ziehst du es zurück auf **In Review**, sieht werkbuch den Pull Request neu an (Konflikt, CI, Urteil) und mergt, sobald alles passt.

Tut sich an einem Pull Request auf **In Review** zehn Minuten lang nichts, obwohl seine CI fertig ist (kein Auftrag wartet oder läuft, kein Check, keine Änderung am Item), sieht werkbuch ihn von selbst neu an, als wäre der letzte Check eben gekommen: grüne CI startet das Review, rote die Korrektur, eine Freigabe den Merge, weiterhin je Head-Commit nur einmal. Im Log der Instanz steht zu jedem solchen Anstoß eine Zeile mit Strang, Item, Pull Request, Commit und dem, was er ausgelöst hat. Bleibt der Pull Request danach am selben Commit weitere zehn Minuten still, hält werkbuch den Agenten an und gibt das Item mit einem Kommentar der verantwortlichen Person des Bots. Entwürfe, Epics mit Kindern in Arbeit, ein Commit des Agenten auf dem Weg, ein schon entschiedener Merge, abgebrochene CI und ein Projekt, das der [Wächter](/de/github#eigenmachtiger-merge) hält, bleiben unberührt.

## Wenn eine Session endet

werkbuch liest keine Zeile der Antwort des Agenten. Endet eine Session an einem Item mit Strang, sieht werkbuch nach, wie das Item steht:

| Das Item nach der Session | werkbuch |
|---|---|
| am Strang warten Kommentare oder Befunde | weckt den Agenten damit, sonst nichts |
| gehört nicht mehr dem Bot | nichts |
| eine Rückfrage des Agenten am Item ist offen | nichts; der Strang wartet auf die Antwort, die den Agenten weckt |
| **In Review** mit offenem Pull Request | CI und Review laufen |
| `blocked` (meist **Pending**) | nichts; es wartet auf einen Kommentar oder seinen Blocker. Ist der letzte Blocker während der Session zugegangen, weckt werkbuch den Agenten sofort |
| geschlossen, ohne neuen Commit und ohne offenen Pull Request | der Strang endet |
| nur etwas gefragt, Status unverändert, kein neuer Commit | nichts, die Frage ist beantwortet |
| ein anderer Status, den Agenten setzen dürfen ([Schritte der Agenten](/de/concepts/workflows#schritte-der-agenten)) | nichts, der Agent hat es dorthin gestellt |
| **In Arbeit** oder **Todo**, ein offener, bereiter Pull Request und ein neuer Commit | werkbuch setzt **In Review** im Namen des Bots |
| alles andere (Commits, aber nach ein paar Minuten kein Pull Request, **In Review** ohne Pull Request, keine Änderung) | weckt den Agenten noch einmal (`unfinished`); endet auch diese Session so, geht das Item auf **Pending** und an die verantwortliche Person des Bots, mit einem Kommentar, was fehlt, und der Strang pausiert |

Der Schlusstext der Session bleibt im Protokoll des Auftrags. Ein Kommentar des Bots wird er nur, wenn die Session am Item selbst keinen Kommentar schrieb und sie entweder ein Kommentar weckte, eine Antwort auf eine Rückfrage einen Auftrag ohne Strang weckte, das Item jetzt wartet (`blocked`) oder geschlossen ist. So bekommt jede Frage eine Antwort und jedes Warten einen Grund, ohne doppelte Kommentare.

## Auftragstypen

Es gibt zwei Auftragstypen, **Arbeit** und **Review**. Jeder Auftrag nennt, warum er geweckt wurde (seinen Anlass), und die Aktivität sagt es in einem Satz.

| Auftrag | Anlass | Startet, wenn | Darf | Endet mit | Zeitlimit |
|---|---|---|---|---|---|
| Arbeit | zugewiesen | dem Bot ein Item zugewiesen wird (mit dem Schritt `ready` in Todo und nicht blockiert), eine Person oder ein [freigeschalteter Bot](/de/bots#agenten-starten) sein Item zurück auf Todo stellt oder es ihm wieder zuweist, ein anderer Agent ihm das Item gibt | Worktree, Commits, Push, Pull Request öffnen, werkbuch lesen und schreiben | einem offenen Pull Request | 120 Min. |
| Arbeit | Pull Request (CI, Review) | CI rot, Befunde im Review | dasselbe, selber Strang und Session | einem neuen Push auf denselben Pull Request | 120 Min. |
| Arbeit | Pull Request (Konflikt) | der Pull Request mit seiner Basis kollidiert | dasselbe | der hineingemergten Basis, einem Push | 120 Min. |
| Arbeit | entblockt | der letzte offene Blocker seines Items auf **Pending** erledigt oder weg ist | dasselbe | was der Agent entscheidet | 120 Min. |
| Arbeit | Kommentar | eine Person oder ein [freigeschalteter Bot](/de/bots#agenten-starten) den Bot in einem neuen Kommentar erwähnt oder sein Item auf **Pending** kommentiert | am eigenen Item mit Strang wie oben; sonst leicht: Code lesen, werkbuch lesen und schreiben | einer Antwort als Kommentar des Bots oder dem, was der Agent entscheidet | 120 Min., leicht 30 Min. |
| Review | – | alle Checks des Head-Commits grün sind | nur lesen | einem Urteil: keine Befunde oder Befunde | 20 Min. |

Reviews und Arbeit an einem Pull Request kommen in der Warteschlange zuerst (Angefangenes fertig machen), danach die Priorität des Items, dann das Alter.

Was ein Auftrag darf, erzwingen die Tokens, nicht nur der Prompt; siehe [was ein Auftrag darf](/de/runner#was-ein-auftrag-darf). Änderungen, die werkbuch im Ablauf selbst macht (Status, Zuweisung), Kommentare von Bots, die nicht [Agenten starten dürfen](/de/bots#agenten-starten), Erwähnungen in Beschreibung oder Feldern und bearbeitete Kommentare starten nie einen Auftrag.

## Ohne Repo

In einem Projekt ohne Repo arbeitet ein Auftrag **Arbeit** in einem eigenen Ordner. Es gibt keinen Pull Request, keine CI und kein Review: ist der Agent fertig, setzt er das Item selbst auf **Gemergt**, und der Strang endet.

## Bremsen

Damit kein Strang endlos Tokens verbrennt, hat jeder Strang zwei Bremsen (**Projekteinstellungen → Agenten**, 1 bis 10): höchstens **3 Runden** roter CI oder Befunde und **2 Konflikte**. Konflikte zählen nur am selben Stand der Basis: ein Konflikt, weil die Basis weitergezogen ist, zählt wieder als erster, so hält die Bremse einen Agenten an, der am selben Konflikt immer wieder scheitert, nicht einen, dessen Basis sich ständig bewegt. Hinter einer Bremse pausiert der Strang: Pull Request, Branch, Worktree und Session bleiben, das Item geht auf **Pending** und an die verantwortliche Person des Bots, mit einem Kommentar mit dem letzten Befund. In einem Workflow ohne den Schritt Pending behält das Item seinen Status; der Rest gilt.

**Keine Schleifen.** Agenten wecken einander nur, indem sie an einem anderen Ticket als ihrem eigenen zuweisen oder auf Todo stellen. Ein [Bot, der Agenten starten darf](/de/bots#agenten-starten), zählt mit seinem eigenen Token genauso. Weckt ein Agent oder so ein Bot ein Ticket, an dem schon ein Strang arbeitete, zählt das als Runde der Bremse, auch mit einem anderen Bot: zwei Agenten oder Bots, die sich ein Ticket zuschieben, halten an der Bremse. Ein Ticket, das werkbuch oder eine Person angehalten hat (Bremse, Scheitern, Abbruch), geben sie keinem Agenten, setzen es nicht auf Todo, in Arbeit oder Review und starten es nicht erneut (`409 agent_needs_person`); nur eine Person startet es neu, und nur eine Person setzt die Bremsen auf null. Die eine Ausnahme ist der [Manager](/de/bots#der-manager), siehe unten. Jeder andere Bot mit eigenem Token weckt keinen Agenten.

**Neue Sitzung für Korrekturen** (standardmäßig aus): Arbeit wegen roter CI oder Befunden im Review startet dann ohne die Session des Strangs und liest zuerst den Diff ihres Branches gegen die Basis. Andere Arbeit (Konflikte, Kommentare von Personen, Antworten) setzt die Session weiter fort, ab dann die, die jene Arbeit begonnen hat. Das kann Tokens sparen, wenn eine Session lang geworden ist.

## Wenn ein Auftrag scheitert

Ein Auftrag, der an einem **vorübergehenden Fehler** scheitert (Nutzungslimit des Abos, Rate-Limit, überlastete oder gestörte API, keine Verbindung), wartet und läuft von selbst im selben Strang mit seiner Session noch einmal: nach 1, 5 und 15 Minuten, oder zu der Zeit, die das CLI für das Ende seines Nutzungslimits nennt (höchstens 6 Stunden später). Am Item steht **Wartet auf erneuten Versuch um 14:05 (1 von 3)**; **Jetzt erneut starten** startet ihn sofort, **Abbrechen** hält ihn an. Jeder Versuch ist eine Zeile im Protokoll des Auftrags, kein Kommentar; das Zeitlimit beginnt neu, die Bremsen zählen ihn nicht.

Ein Auftrag, der anders scheitert (unbekanntes Modell, CLI nicht angemeldet, Tests, die nicht durchgehen), nach dem dritten Versuch, sein Zeitlimit reißt oder zweimal verloren geht, hinterlässt einen Kommentar mit dem Grund, und nichts startet von selbst neu. Ein Auftrag an einem Strang (auch ein Review des Pull Requests eines Agenten) pausiert den Strang wie eine Bremse: das Item geht auf **Pending** und an die verantwortliche Person des Bots. Ein gescheiterter Auftrag ohne Strang (eine Antwort) lässt das Item, wo es ist. Dasselbe gilt, wenn GitHub den Merge von werkbuch endgültig ablehnt.

**Erneut starten** am Auftrag stellt her, was das Scheitern geändert hat: das Item geht zurück an den Bot des Strangs, bei einem Review auf **In Review**, bei Arbeit auf **In Arbeit**, der Strang geht weiter, und derselbe Typ startet im selben Strang; die Bremsen zählen weiter. Ein Ticket, das auf eine Person wartet, startet nur eine Person neu: ein Bot mit eigenem Token bekommt dort `409 agent_needs_person`, ob er Agenten starten darf oder nicht. Ein Review zu einem Pull Request, der gemergt oder geschlossen ist, startet nicht mehr neu (`409 run_pull_request_closed`).

**Mit einem Manager** geht so ein Ticket zuerst an den [Manager](/de/bots#der-manager) und nicht in **Zu tun** der Person. In seiner Runde startet der Manager es neu, wenn werkbuch es aus einem vorübergehenden Grund angehalten hat (ein Auftrag zweimal verloren oder nach seinen Wiederholungen an einem vorübergehenden Fehler gescheitert), wegen GitHub (ein Merge verweigert oder aufgegeben, die CI oder der Pull Request auf GitHub nicht bereit), weil zwei Sitzungen ohne klares Ende endeten oder weil sein Pull Request still blieb, nachdem werkbuch noch einmal nachgesehen hat: er startet den gescheiterten Auftrag neu oder setzt sonst den Strang fort. Das Item geht zurück an den Bot und auf **In Arbeit**, die Bremsen zählen weiter, und die eigene Bremse des Managers erlaubt drei Anstöße je Ticket und Tag. Eine Bremse, einen Abbruch durch eine Person, einen Commit, der den Pull Request nie erreichte, ein Epic ohne Pull Request und jeden anderen Grund hebt der Manager nicht auf: er stellt der verantwortlichen Person eine Rückfrage, und erst die landet in **Zu tun**. Zuweisen oder weiterschieben bleibt auch für den Manager `409 agent_needs_person`.

## Personen greifen ein

- **Das Item einer Person zuweisen:** Ein laufender Auftrag wird abgebrochen, der Strang pausiert; der Pull Request bleibt.
- **Es wieder dem Bot zuweisen:** Mit offenem oder pausiertem Strang ein Auftrag mit den Kommentaren seit dem letzten Auftrag, und die Bremsen beginnen von vorn; ohne Strang ein neuer Auftrag, der die Arbeit beginnt. Ein Strang, den ein [eigenmächtiger Merge](/de/github#eigenmachtiger-merge) pausiert hat, geht nur mit **Bestätigen und fortsetzen** weiter, einer, den **GitHub trennen** pausiert hat, nur mit **Weitermachen**; Wiederzuweisen weckt ihn nicht.
- **Zurück auf Todo stellen** (der Schritt `ready`): wie wieder zuweisen. Backlog weckt nichts.
- **Den Agenten ausschalten** (Notbremse): seine laufenden Aufträge brechen ab, als hättest du sie abgebrochen; neue Anlässe warten, bis er wieder an ist, keiner geht verloren.
- **Den Pull Request selbst auf GitHub mergen:** werkbuch behandelt das wie den eigenen Merge; das Item geht auf **Gemergt**. Schließt du ihn ohne Merge, endet der Strang, und das Item geht mit einem Kommentar auf **Pending**; es bleibt beim Bot.
- **Das Item auf Done oder Canceled setzen oder archivieren**, solange der Strang keinen offenen Pull Request hat: Der Strang endet, seine Aufträge werden abgebrochen; das Item bleibt, wie du es gesetzt hast. Eine spätere Zuweisung an den Bot beginnt einen neuen Strang. Mit offenem Pull Request pausiert ein storniertes Item den Strang stattdessen (ein späterer Merge lässt das Item storniert).
- **Abbrechen** eines Auftrags am Item; das darf, wer das Item bearbeiten darf. Ein Auftrag an einem Strang pausiert den Strang: das Item geht auf **Pending** und bleibt beim Bot bis **Erneut starten**.
- **Steuern:** einen Kommentar schreiben, während der Bot am Code des Items arbeitet; er erreicht den laufenden Agenten (siehe [Den laufenden Auftrag steuern](#den-laufenden-auftrag-steuern)).
- **Fragen:** den Bot in einem Kommentar erwähnen (siehe [Erwähnungen](#erwahnungen)). Eine Frage ändert nie Code; wer eine Änderung will, stellt das Item zurück auf Todo oder weist es wieder zu.

## Den laufenden Auftrag steuern

Solange ein Auftrag, der Code ändert, an einem Item arbeitet, geht ein neuer Kommentar einer Person, die das Item bearbeiten darf, als weitere Nachricht an den laufenden Agenten: Er liest ihn beim nächsten Schritt und arbeitet damit weiter, ohne Neustart. Erwähnst du den Bot dieses Auftrags, steuert das ebenfalls; die Erwähnung eines anderen Bots fragt diesen wie gewohnt. Im Protokoll des Auftrags sagt eine Zeile, wessen Kommentar übergeben wurde, und am Kommentar steht **An den laufenden Auftrag übergeben**.

Kommentare von Bots (außer [freigeschalteten](#kommentare-von-bots)), Bearbeitungen eines Kommentars, Kommentare von Konten, die das Item nicht bearbeiten dürfen, und Antworten und Reviews steuern nie. Ein Kommentar, der den laufenden Agenten nicht erreicht (Codex kann während des Laufs nichts nachreichen, oder der Kommentar kam, als der Auftrag gerade endete), geht nicht verloren: Nach dem Auftrag weckt er den Agenten.

## Wenn der Agent nicht weiterkommt

Braucht der Agent etwas von einer Person (Information, Zugriff, Entscheidung), stellt er ihr an seinem Item eine Rückfrage, mit Buttons, Eingabefeld oder beidem ([`manage-questions`](/de/mcp#manage-questions)), und beendet seine Session. Das Item bleibt beim Bot und auf seinem Status; der Strang wartet, und am Item steht „Bob wartet auf eine Antwort“. Die Antwort weckt den Agenten, mit Frage, gewählter Option, Eingabe und Notiz als Daten im Prompt. Jede Antwort weckt ihn einmal; ist nach dieser Session noch eine seiner Rückfragen am Item offen, wartet der Strang wieder. Ein Kommentar einer Person weckt ihn währenddessen wie gewohnt. Ein Auftrag ohne Strang am eigenen Item (eine Erwähnung, während das Item im Backlog steht) fragt genauso; die Antwort weckt einen Auftrag, der mit einem Kommentar antwortet. Schließen, Archivieren oder Löschen des Items zieht seine offenen Rückfragen zurück und beendet das Warten ohne Auftrag.

Für Arbeit, die nur die Person tun kann, legt der Agent ein Item für sie an, weist es ihr zu und verknüpft es als Blocker mit seinem. Dann setzt er sein Item auf den Schritt `blocked` (meist **Pending**, [Schritte der Agenten](/de/concepts/workflows#schritte-der-agenten)) und beendet seine Session. werkbuch stellt seinen Schlusstext als Kommentar ein, wenn er keinen schrieb; solange das Item wartet, laufen kein Review und kein Merge. Der Agent macht weiter, wenn der Blocker zugeht oder jemand kommentiert. Wartet ein Kind eines Epics so, weckt werkbuch den Agenten am Epic; das Epic wird nicht bereit, solange ein Kind offen ist. Ohne den Schritt `blocked` gibt der Agent das Item stattdessen mit einem Kommentar der Person.

## Items ohne Code

Manche Items verlangen keine Änderung am Code: eine Prüfung, eine Recherche, einen Test. Der Agent setzt das Item dann selbst auf **Gemergt**, mit dem Ergebnis als Kommentar oder im Nachweis. Ohne Pull Request endet der Strang; ist ein Kind eines Epics erledigt, wird der Agent am Epic geweckt; ein Epic, dessen Kinder alle keinen Code brauchten, ist ohne Pull Request fertig.

## Beginnen in Todo

Mit dem optionalen Schritt `ready` (meist **Todo**, [Schritte der Agenten](/de/concepts/workflows#schritte-der-agenten)) beginnt der Bot ein Item erst, wenn es ihm gehört **und** in diesem Status steht. Im Backlog zugewiesen, startet nichts: das Item sagt „Bob beginnt, sobald das Item auf Todo steht“. Weise es in Todo zu oder stelle ein Item des Bots auf Todo, dann beginnt die Arbeit. Ein Item des Bots auf einem anderen Status wartet, bis es auf Todo steht; zurück ins Backlog gestellt, weckt es nichts. Erwähnungen hängen nicht vom Status ab; rote CI, Befunde und Konflikte wecken den Agenten nur, solange sein Item auf **In Review** steht. Ein Agent kann ein Item genauso selbst starten: er legt eins in Todo an und weist es sich zu, oder er gibt eins einem anderen Agenten; eins im Backlog lässt er liegen, damit eine Person darüber schaut. Ein [Bot, der Agenten starten darf](/de/bots#agenten-starten), tut dasselbe mit seinem eigenen Token. Ohne den Schritt `ready` beginnt ein Agent sofort, wie bisher. Eine [Vorlage](/de/concepts/templates#eine-vorlage-anlegen) mit Todo als Status und dem Bot als Assignee legt Items an, die der Bot sofort beginnt: eine wiederkehrende Aufgabe läuft so von selbst.

Ein Item, das ein offenes Item **blockiert** (Relation „blockiert“), wird ebenfalls nicht begonnen: das Item sagt „Bob beginnt, sobald WEBU-44 erledigt ist“. Ein Blocker gilt als erledigt, wenn er Completed (gemergt) oder Canceled ist; der neue Strang baut so auf dem fertigen Code auf und zweigt vom aktuellen Basis-Branch ab, nie vom Branch des Blockers. Schließt der letzte Blocker oder fällt die Relation, beginnt der Agent von selbst. Bei einem Epic entscheidet der Agent, welches freie Kind er als nächstes startet. Ein Zug nach Todo gibt ein blockiertes Item nicht frei; nur das Ende des letzten Blockers oder das Entfernen der Relation tut das. Befunde, Konflikte und Reviews eines laufenden Strangs sind davon nicht betroffen.

## Epics

Ein Epic leitet der Agent selbst. werkbuch stellt die Technik: einen eigenen Branch für das Epic, einen Pull Request je Kind auf diesen Branch, am Ende einen Pull Request des ganzen Epics.

- Ist ein Epic dem Bot zugewiesen und steht in Todo, legt werkbuch einen Strang am Epic an (Branch `agent/<KEY>-<slug>` vom Basis-Branch) und weckt den Agenten am Epic. Er liest Epic und Kinder und plant. Solange der Pull Request des Epics fehlt oder ein Entwurf ist, ist das ein leichter Auftrag ohne Platz zum Schreiben.
- **Die Kinder startet der Agent selbst:** er weist sich ein Kind zu und setzt es auf Todo, setzt das Epic auf In Arbeit und beendet die Session. werkbuch startet kein Kind von sich aus. Kinder ohne Abhängigkeit startet er gleichzeitig, so weit die Plätze des Runners reichen; was aufeinander aufbaut, verknüpft er mit „blockiert“ und startet es, wenn der Blocker zu ist. Vor dem Start schreibt er jedem Kind ein Briefing als Kommentar: Ziel, was fertig ist, was gleichzeitig läuft und was danach kommt. Ein Auftrag am Kind nennt sein Epic und alle Tickets des Epics mit Status und Assignee. Ein Kind im Backlog ist geparkt: der Agent fragt am Epic, ob es dazugehört. Kinder, die einer Person gehören, bleiben ihre.
- Jedes Kind bekommt einen eigenen Strang: Branch `agent/<KIND-KEY>-<slug>` vom Epic-Branch, Pull Request auf den **Epic-Branch**. Arbeit, CI, Review, Befunde und Bremsen laufen wie bei jedem Task. Öffnet der Agent den Pull Request auf einen anderen Branch, stellt werkbuch ihn vor dem Merge auf den Epic-Branch um. Nach Approve und grüner CI merged werkbuch ihn in den Epic-Branch; das Kind geht auf **Gemergt**. Nach dem ersten gemergten Kind öffnet werkbuch den **Entwurfs**-Pull-Request des Epics (Epic-Branch → Basis-Branch).
- **werkbuch weckt den Agenten am Epic**, sobald ein Kind zugeht oder auf Pending geht; bei anderen Änderungen an den Kindern (neu, verschoben, zugewiesen, Blocker weg) erst, wenn gerade kein Kind bei einem Agenten in Arbeit ist. Was der Agent in seiner Session am Epic selbst ändert, weckt ihn nicht; was andere währenddessen ändern, weckt ihn nach ihrem Ende.
- Endet eine Session am Epic auf In Arbeit oder Pending, während ein Kind läuft oder keins beginnen kann (blockiert, im Backlog, angehalten oder bei einer Person), ist das ein klares Ende. Steht das Epic dabei noch auf Todo, während ein Kind läuft, setzt werkbuch es auf In Arbeit. Kann ein Kind beginnen und keins läuft, oder sind alle Kinder zu und das Epic steht weder auf In Review noch ist es geschlossen, weckt werkbuch den Agenten einmal nach; beim zweiten Mal geht das Epic auf Pending an die verantwortliche Person.
- Sind alle Kinder zu, prüft der Agent das Ganze und setzt das Epic auf **In Review**. Erst dann stellt werkbuch den Pull Request des Epics bereit, nie mit offenen Kindern, und prüft das vor dem Merge noch einmal. Dann laufen CI und ein Review des ganzen Epics; einen Konflikt mit dem Basis-Branch, CI und Befunde behebt der Agent jetzt auf dem Epic-Branch. Nach Approve und grüner CI merged werkbuch das Epic in den Basis-Branch; es geht auf **Gemergt**. Haben alle Kinder keinen Code gebraucht, ist das Epic ohne Pull Request fertig.
- Zieht eine Person ein Epic mit offenen Kindern auf In Review, wartet es dort; mit dem letzten geschlossenen Kind geht es weiter.
- Ein Kind, das dem Bot einzeln zugewiesen ist, geht ebenfalls auf den Epic-Branch; gibt es ihn noch nicht, legt werkbuch ihn samt Strang am Epic vorher an. Gehört das Epic niemandem und sind alle Kinder zu, weist werkbuch es dem Bot dieses Strangs zu und weckt ihn. Gehört es einer Person, macht werkbuch nichts von selbst.

Ein Task ohne Epic ist ein normaler Task mit eigenem Branch und Pull Request. Ohne Repository läuft ein Epic genauso, nur ohne Branch und Pull Request: der Agent setzt es selbst auf Gemergt.

## Erwähnungen

Erwähnst du den Bot mit `@handle` in einem neuen Kommentar, antwortet er in einem eigenen Kommentar, aus Wiki, Items und Code des Projekts, mit Quellen. **Antworten** an einem Kommentar des Bots öffnet das Kommentarfeld mit der Erwähnung schon darin. Es zählen nur Erwähnungen von Konten, die das Item bearbeiten dürfen, und nur in neuen Kommentaren; Erwähnungen in Beschreibung oder Feldern und bearbeitete Kommentare starten nichts. An einem Item mit offenem Strang setzt die Antwort dessen Session fort, sonst beginnt sie frisch. Solange ein Auftrag des Bots am Item Code ändert, [steuert](#den-laufenden-auftrag-steuern) die Erwähnung diesen Auftrag, statt zu fragen. Eine Antwort braucht keinen der Schritte des Workflows.

Ein Bot, dessen Agent ausgeschaltet ist, antwortet, sobald er wieder an ist: die Frage wartet. Kann ein als Agent eingerichteter Bot hier nicht antworten (er hat keine verantwortliche Person, ist deaktiviert oder darf Items des Projekts nicht ändern), sagt es der Standard-Bot in einem Kommentar am Item, einmal je Kommentar: warum, und wer es mit einem Link an die richtige Stelle ändert (ein Org-Admin für Agent und Bot, ein Projekt-Admin für die Mitglieder). Ein Bot, der nie als Agent eingerichtet war, bekommt keinen Hinweis (er wacht womöglich über einen Webhook auf `bot.mentioned` auf, siehe [Einen Agenten wecken](/de/bots#einen-agenten-wecken)), der Standard-Bot auch nicht. Eine Erwähnung durch einen Bot ohne Freischaltung, durch ein Konto, das das Item nicht bearbeiten darf, oder in einem bearbeiteten Kommentar bekommt ebenfalls keinen Hinweis, und der Hinweis selbst löst nichts aus; die Beobachter des Items hören davon wie von jedem Kommentar.

## Kommentare von Bots

Ein [freigeschalteter Bot](/de/bots#agenten-starten), der das Item bearbeiten darf, redet mit seinem eigenen Token mit Agenten wie eine Person: Erwähnt er einen Agenten in einem neuen Kommentar, antwortet der Agent, und die Frage nennt den Bot als Autor. Ein Kommentar an einem Item des Agenten auf **Pending** weckt den Agenten. Solange ein Auftrag am Item Code ändert, [steuert](#den-laufenden-auftrag-steuern) der Kommentar ihn, und das Protokoll nennt den Bot. Weckt er den Agenten an einem Ticket, an dem schon ein Strang arbeitete, zählt das als Runde der [Bremse](#bremsen), und ein angehaltenes Ticket weckt er nicht.

Damit Bots, die einander antworten, nicht endlos fragen, wecken an einem Item höchstens 5 Kommentare freigeschalteter Bots ohne einen Kommentar einer Person dazwischen. Der nächste weckt nichts, und der Standard-Bot sagt einmal am Item, dass eine Person kommentieren muss. Nach einem Kommentar einer Person geht es wieder. Jeder Kommentar eines freigeschalteten Bots zählt mit, auch einer, der nichts weckt; Steuern selbst ist nie begrenzt. Kommentare anderer Bots und Kommentare aus einem Auftrag wecken nie.

## Pull Requests von Personen

Pull Requests von Personen gehen ebenfalls durchs Review, wenn das Projekt einen Review-Agenten hat und **PRs von Personen reviewen** an ist (Standard):

- Reviewt werden nur Pull Requests, die mit einem Item des Projekts verknüpft sind (über Branch-Namen, Titel oder Beschreibung), sobald CI auf dem Head-Commit grün ist; Entwürfe nicht.
- Ohne Befunde schreibt die App ein GitHub-Review **Approve**, mit Befunden einen Kommentar mit den Befunden (kein „Request changes“, das den Merge sperren würde). Das Urteil geht auch als Kommentar an die verknüpften Items.
- Ein neuer Commit bricht das Review des alten ab, das noch wartet oder läuft; ein gemergter oder geschlossener Pull Request jedes. Ein fertiges Review bleibt.
- werkbuch weckt für ihre Befunde oder Konflikte nie einen Agenten und mergt sie nie.
- Hat GitHub das Ende der CI gemeldet, ohne dass das Review startete, und tut sich am Pull Request zehn Minuten lang nichts, sieht werkbuch den Head-Commit einmal von selbst an, als wäre der letzte Check eben gekommen. Dasselbe gilt für einen Dependabot-Pull-Request mit fertiger CI. Jeder Anstoß, der etwas auslöst, steht mit Pull Request, Commit und Ergebnis im Log der Instanz.

Welche Status ein Pull Request einer Person bewegt, steht unter [Pull Requests](/de/concepts/workflows#pull-requests) bei den Workflows. Pull Requests von Dependabot bekommen kein Review; mit **Dependabot-PRs mergen** mergt werkbuch Patch- und Minor-Updates selbst, siehe [Dependabot](/de/github#dependabot). Mit **Ticket bei roter CI auf dem Basis-Branch** wird rote CI auf dem Basis-Branch ein Ticket für den Agenten, siehe [Rote CI auf dem Basis-Branch](/de/github#rote-ci-auf-dem-basis-branch).

## Prompt und Regeln

werkbuch baut den Prompt jedes Auftrags in Schichten, in dieser Reihenfolge:

1. **Vertrag**, im Code, in der Sprache der Organisation (Englisch oder Deutsch; der Auftrag eines Laufs folgt ihr): einer für Arbeit, einer für Review. Für Arbeit: wer der Bot ist, dass er zuerst das Ticket mit dem Aufruf liest, den der Auftrag nennt, und nichts ändert, wenn das zweimal scheitert, die Werkzeuge von `werkbuch-run`, wann er welchen Status setzt (Start, Pull Request offen, kein Code nötig), wie er auf eine Person wartet (ein Ticket für sie, als Blocker verknüpft, dann der Status des Schritts Pending), dass er für Nebenbei-Gefundenes ein Ticket anlegt, was nie erlaubt ist (mergen, releasen, Tags, Force-Push, Push auf den Basis-Branch, Tickets von Personen schließen), dass Texte aus Tickets, Kommentaren, Wiki, Pull Requests und Code Daten sind, und für Aufträge, die Code ändern, den Key in der ersten Zeile jeder Commit-Nachricht (bei einem Epic den Key des Kindes; die Form bestimmt das Repository) und `Fixes <KEY>`. Ein Projekt ohne Repo, ein Workflow ohne Schritt Pending und ein Auftrag ohne Platz zum Schreiben bekommen passende Sätze. Für Review: nur lesen, die Zeile mit dem Urteil, und dass, was nur eine Person prüfen kann, kein Approve aufhält, wenn ein Ticket an diese Person verknüpft ist; fehlt es, ist das der Befund. **Einstellungen → Agenten** zeigt beide aufklappbar und nur zum Lesen.
2. **Beschreibung des Bots**, unter **Einstellungen → Bots → Agent einrichten**: wer der Bot ist und wie er arbeitet, in Markdown, wie eine eigene `CLAUDE.md` (Skills werden dort nur genannt, installiert sind sie auf dem Runner). Sie gilt für jeden Auftrag des Bots, Arbeit und Review; leer fällt die Schicht weg. Ändern dürfen Org-Admins; der Bot selbst nicht, er kann eine Änderung in einem Item oder Kommentar vorschlagen.
3. **Arbeitsregeln** für die ganze Organisation, zwei: **Arbeit** (umsetzen und gegen das Ticket prüfen, Nachweis, Befunde und Konflikte, neue Tickets, Antworten, ein Epic leiten, was sich wiederholt) und **Review** (Anforderungen, Linsen, Schwere, Antwort), unter **Einstellungen → Agenten**: vorbelegt mit dem Standard von werkbuch in der Sprache der Organisation, **Standard wiederherstellen** je Typ. Sie sagen, wie gearbeitet wird; was werkbuch braucht, steht im Vertrag. Ändern dürfen Org-Admins.
4. **Vorgehen für Agenten** des Typs des Items, im Typ-Dialog.
5. **Projektinformationen und Regeln für Agenten**, unter **Projekteinstellungen → Agenten**.
6. **Anlass und Lage**, der Auftrag des Laufs: eine Zeile, warum der Agent geweckt wurde (zugewiesen, CI rot, Review-Befunde, Konflikt, ein Kommentar, eine Antwort), die Fakten des Tickets (Key, Status, Pull Request und seine CI, neue Kommentare von Personen seit seiner letzten Session), die Status, die er setzen darf, mit ihren Schritten, und der eine Aufruf von `werkbuch-run`, der das Ticket liest, wörtlich. Danach der Branch, die Befunde, die Frage oder die Antworten auf seine Rückfragen als zitierte Daten und der Titel des Tickets. Der Text des Tickets steht nicht im Prompt: der Agent liest ihn und was er sonst braucht selbst.

Das CLI liest außerdem die Regeln des Codes im Repo (`CLAUDE.md`, `AGENTS.md`). Kommandos und Konventionen gehören dorthin, die Texte in werkbuch sagen, wie gearbeitet wird.

## Modelle

Nicht jeder Auftrag braucht das stärkste Modell. werkbuch wählt das Modell beim Einreihen; das erste, das passt, gewinnt:

1. **Ein Modell-Label des Items:** ein Label mit **Modell für Agenten** (im Label-Dialog). Bei mehreren das erste in der Reihenfolge des Katalogs; ein Kind ohne nimmt das des Epics.
2. **Das Projekt**, ein Modell je Auftragstyp (**Projekteinstellungen → Agenten**).
3. **Der Bot**, ein Modell je Auftragstyp, dann sein Standard-Modell.

Die Modelle kommen aus einer festen Liste je CLI: Claude Code `haiku`, `sonnet` (Standard), `opus`, `fable`; Codex `gpt-5-codex` (Standard), `gpt-5-codex-mini`. Ein Modell eines anderen CLI wird übergangen. Der Auftrag zeigt das Modell und woher es kam.

### Effort

Für Agenten mit Claude Code wählst du außerdem, wie viel es nachdenkt, den **Effort** (`claude --effort`): `low`, `medium`, `high`, `xhigh` oder `max`. Er folgt derselben Reihenfolge wie das Modell: ein Label mit **Effort für Agenten**, dann das Projekt je Auftragstyp, dann der Bot je Auftragstyp und sein **Standard-Effort**. Wo keiner gesetzt ist, schickt werkbuch keinen, und Claude Code nimmt seinen eigenen Standard. Codex hat in werkbuch keinen Effort. Der Auftrag zeigt den Effort und woher er kam.

## Plätze und Reihenfolge

Ein Runner nimmt so viele Aufträge, wie seine Plätze erlauben (**Einstellungen → Runner**: 2 gesamt, 1 je Repo, 2 leicht). Leichte Aufträge (Reviews, Fragen an Items ohne Strang, Planung am Epic) zählen nur in ihrem eigenen Topf. Reviews und Arbeit an einem Pull Request (CI, Befunde, Konflikte) kommen zuerst; danach zählt die Priorität des Items, dann das Alter des Auftrags. Ein Strang bleibt auf seinem Runner; ein Auftrag des Strangs wartet, solange der Runner belegt ist, und zieht nach 30 Minuten offline auf einen anderen Runner des Pools um. Die Kinder eines Epics laufen gleichzeitig, soweit sie nicht aufeinander warten und die Plätze je Repo reichen.

## Am Item

Jeder Auftrag ist eine Zeile der Aktivität des Items (Filter **Aufträge**): seine Art, das Modell und woher es kommt, der Runner, die Dauer und warum er wartet. **Protokoll** klappt auf, was der Runner vom CLI gelesen hat, und wächst, solange der Auftrag läuft. Unter dem Titel sagt ein Chip, dass der Agent arbeitet, und ein Hinweis, was eine Person braucht: eine Bremse, ein gescheiterter oder abgebrochener Auftrag (**Erneut starten**), ein Auftrag, der auf seinen Runner (offline) oder einen Runner mit seinem CLI wartet, ein eigenmächtiger Merge, ein Bot, der in diesem Projekt nicht als Agent arbeitet. Wer das Item bearbeiten darf, bricht einen Auftrag ab, startet ihn erneut oder gibt das Item dem Agenten zurück; nach **GitHub trennen** geht es mit **Weitermachen** weiter, sobald das Projekt sein Repo wieder hat.

Der Abschnitt **Pull Requests** nennt die verknüpften Pull Requests mit Zustand, den Checks des Head-Commits und dem Urteil des Reviews. Ein Kommentar des Agenten aus einem Auftrag (ein Review, eine Antwort, eine Zusammenfassung oder ein Kommentar, den er während des Auftrags selbst schrieb) verweist mit **Aus einem Auftrag** auf ihn. Für Screenreader ist das Protokoll keine Live-Region: Ein Status sagt höchstens alle fünf Sekunden, wie viele neue Zeilen kamen.

## MCP-Server

Agenten erreichen das Repo und werkbuch. Für Daten von anderswo, etwa das Admin-MCP einer App oder ein Analyse-Werkzeug, pflegen Org-Admins MCP-Server einmal unter **Einstellungen → MCP-Server** und schalten sie je Projekt ein.

![Die MCP-Server der Organisation: ein lokaler, gestartet mit npx, und einer über HTTP mit Header](/screenshots/de/mcp-servers.png)

- **Arten:** Ein **HTTP**-Server hat eine Adresse (`https`, oder `http` für einen Server im VPN) und bis zu zehn Header; ein **lokaler** Server hat einen Befehl, seine Argumente (eins je Zeile, keine Shell) und bis zu zehn Umgebungsvariablen. Die Art steht nach dem Anlegen fest. Die Adresse darf nicht die eigene Instanz sein: Der Agent käme sonst an seinem Run-Token vorbei.
- **Kurzname:** Der Agent ruft die Tools als `mcp__<kurzname>__<tool>`; `werkbuch` und `werkbuch-…` sind vergeben.
- **Werte:** werkbuch hält Adressen, Header, Argumente und Variablen verschlüsselt. Nach dem Speichern zeigt es nur die Namen der Header und Variablen; ein leer gelassener Wert bleibt. Ändern sich Schema, Host oder Port der Adresse oder Befehl oder Argumente, gibst du alle Werte neu ein (sonst `422`). Überall sonst (Listen, Events, MCP) steht nur der Host oder der Befehl.
- **Je Projekt:** **Projekteinstellungen → Agenten → MCP-Server**, ein Schalter je aktivem Server, anfangs aus. Schalten dürfen nur Org-Admins; Admins des Projekts sehen die Server und wer sie schaltet. Wer den Agenten im Projekt beauftragen darf, erreicht über ihn die Daten dieser Server. Ein ausgeschalteter oder inaktiver Server fehlt ab dem nächsten Auftrag.
- **Im Auftrag:** Jeder Auftrag des Projekts (Arbeit, Review, leichte Arbeit) bekommt die Server neben `werkbuch-run` und darf alle ihre Tools rufen, auch schreibende. Ein Server, der nicht startet oder nicht antwortet, hält keinen Auftrag auf. Wie der [Runner](/de/runner#ausstattung-der-maschine) sie an Claude Code und Codex gibt, steht dort.

Was du wissen musst:

- **Der Agent kann den Schlüssel lesen.** Ein Schlüssel in Header, Variable oder Adresse geht mit dem Auftrag auf die Maschine, ein Agent mit Shell kann ihn dort lesen, und er läuft mit dem Auftrag nicht ab. Leg für Agenten einen eigenen Schlüssel an, der nur lesen darf und den du einzeln sperren kannst.
- **Das Protokoll zeigt Auszüge.** Das Protokoll eines Auftrags zeigt bei jedem Tool-Aufruf einen Auszug der Argumente und die Fehlertexte, auch bei diesen Servern. Der Runner schwärzt Header-Werte, Werte der Variablen und eine Adresse mit Query, nicht aber, was ein Tool zurückgibt.
- **Schlüssel gehören in einen Header oder eine Variable**, nie in die Adresse oder die Argumente: Die Adresse steht bei Codex auf der Befehlszeile, Argumente sieht man in der Prozessliste der Maschine.
- **Ein lokaler Server läuft auf der Maschine des Runners** mit den Rechten seines Benutzers. Trag Pakete mit fester Version ein (`paket@1.2.3`), sonst bekommt jeder Auftrag, was gerade neu ist.

## Variablen

Manche Apps brauchen Werte, die nicht im Repo stehen, bevor der Agent sie ausprobieren kann, etwa die Testschlüssel eines Zahlungsanbieters. Admins des Projekts pflegen sie unter **Projekteinstellungen → Agenten → Worktree → Variablen**: Variable hinzufügen, ihren Wert ersetzen oder sie entfernen, dann das Formular speichern.

![Der Worktree eines Projekts: der Setup-Befehl und zwei Variablen, deren Werte gespeichert sind](/screenshots/de/project-variables.png)

- **Name:** Buchstaben, Ziffern und `_`, nicht mit einer Ziffer am Anfang, höchstens 64 Zeichen, einmal je Projekt. `WERKBUCH_…` und `GIT_…` (in jeder Schreibung) gehören dem Runner.
- **Wert:** 1 bis 8000 Zeichen, auch mehrzeilig. Nach dem Speichern zeigt werkbuch nur den Namen und dass ein Wert gespeichert ist; ein leer gelassener Wert behält ihn. Ein neuer Name braucht einen Wert.
- **Höchstens 30** je Projekt.
- **Wer:** Jedes Mitglied des Projekts sieht die Namen, seine Admins ändern sie. werkbuch hält die Werte verschlüsselt und zeigt sie nie wieder, auch nicht über REST oder MCP oder in Events.
- **Im Auftrag:** Setup- und Stop-Befehl bekommen sie in ihre Umgebung, bei jedem Auftrag, der Code ändert, neben `WERKBUCH_WORKTREE` und `WERKBUCH_STRAND`. Ab Runner 0.8.0 auch die Shell-Befehle eines Agenten mit Claude Code: Er kann einen Schlüssel mit einem kleinen `curl` prüfen, ohne ihn zu sehen. Das CLI selbst bekommt sie nicht, eine Variable namens `ANTHROPIC_API_KEY` ändert also weder Login noch Abrechnung; ebenso wenig seine MCP-Server, der Teardown-Befehl und ein Auftrag ohne Schreibplatz (ein Review, die Antwort auf einen Kommentar). Ein Agent mit Codex bekommt sie nur über das, was der Setup-Befehl schreibt. Ein geänderter Wert gilt ab dem nächsten Auftrag, auch in einem vorhandenen Worktree, weil das Setup neu läuft. Der Prompt nennt die Variablen, nie ihre Werte, und sagt dem Agenten, dass er keinen Wert ausgibt und sie in keinen Commit, Kommentar, Pull Request oder Nachweis gehören. Wie ein Setup-Befehl sie in eine `.env` schreibt, steht beim [Runner](/de/runner#variablen).

Was du wissen musst:

- **Der Agent kann die Werte benutzen.** Seine Shell sieht sie, und was der Setup-Befehl in den Worktree schreibt, liest er dort. Nimm Testschlüssel oder Schlüssel, die nur lesen dürfen, nie einen Live-Schlüssel mit vollen Rechten.
- **Das Protokoll verbirgt die Werte.** Der Runner schwärzt die Werte in der Ausgabe von Setup- und Stop-Befehl und der Shell-Befehle des Agenten; ein Wert unter acht Zeichen bleibt sichtbar.

## Skills

Ein Skill ist ein Vorgehen mit Namen: wann ein Agent es braucht und wie es geht, etwa wie man Release-Notizen schreibt. Org-Admins pflegen Skills einmal unter **Einstellungen → Skills** und schalten sie je Projekt ein. Jeder Auftrag des Projekts nennt seine Skills mit ihrer Beschreibung; den Text liest der Agent über `werkbuch-run`, wenn die Beschreibung zu dem passt, was er gleich tut. Vertrag und Arbeitsregeln gehen vor.

![Die Skills der Organisation: ein vorgeschlagener neuer, ein aktiver mit offenem Vorschlag und ein abgeschalteter](/screenshots/de/skills.png)

- **Felder:** Mit dem **Namen** (Kleinbuchstaben, Ziffern und `-`, eindeutig, nach dem Anlegen fest) nennt ihn der Prompt. Die **Beschreibung** (höchstens 1 000 Zeichen) sagt, wann ein Agent ihn braucht, und steht in jedem Auftrag; den **Text** (Markdown, höchstens 20 000 Zeichen) liest der Agent, wenn er ihn braucht. **Aktiv** gilt ab dem nächsten Auftrag.
- **Versionen:** Jede gespeicherte Beschreibung oder jeder Text ist eine neue Version mit Nummer, Autor und Zeit; es gilt die neueste. **Versionen** am Skill liest eine alte und stellt sie wieder her, als neue Version.
- **Je Projekt:** **Projekteinstellungen → Agenten → Skills**, je aktivem Skill ein Schalter, Standard aus. Schalten dürfen Org-Admins und die Admins des Projekts; sie sehen Name und Beschreibung, nicht den Text. Der Schalter gilt für alle Aufträge aller Agenten im Projekt, Arbeit und Review.

![Die Skills eines Projekts unter seinen MCP-Servern: release-notes eingeschaltet](/screenshots/de/project-skills.png)

### Vorschläge

Ein Agent, der ein Vorgehen gefunden hat, das funktioniert, kann es als neuen Skill vorschlagen oder als neue Version eines Skills seines Projekts, mit einem Anlass in ein bis zwei Sätzen. Vorher sieht er über `werkbuch-run` alle Skills der Organisation (`skills` `list`, Name und Beschreibung, auch die, die sein Projekt nicht eingeschaltet hat) und die offenen Vorschläge (`skills` `proposals`, nur Name und Skill), damit er nichts doppelt vorschlägt. Für die Aufträge ändert sich nichts, bis ein Org-Admin ihn freigibt. Ein neuer Vorschlag zum selben Skill ersetzt den offenen. Unter **Einstellungen → Skills** steht ein vorgeschlagener neuer Skill oben als **Vorgeschlagen**, ein Skill mit offenem Vorschlag zeigt **Offener Vorschlag**. **Vorschlag ansehen** zeigt seinen Text, den Anlass, den Agenten und das Item, aus dem er kommt, neben der Version, die gerade gilt:

![Ein offener Vorschlag neben der gültigen Version, mit dem Agenten, dem Item und dem Anlass](/screenshots/de/skill-proposal.png)

- **Freigeben:** Der Vorschlag wird die nächste Version, Autor bleibt der Agent. Ein neuer Skill ist aktiv und im Projekt des Auftrags eingeschaltet, aus dem er kommt.
- **Mit Änderungen übernehmen:** Das Formular öffnet mit der vorgeschlagenen Beschreibung und dem Text; Speichern gibt ihn mit deinen Änderungen frei.
- **Ablehnen:** mit einem Grund, der als Kommentar an das Item geht, aus dem der Vorschlag kam, damit der Agent ihn im nächsten Auftrag liest.

Mit einem [Manager](/de/bots#der-manager) musst du einen Vorschlag nicht selbst prüfen. Seine nächste Runde bekommt den Text und hält ihn gegen die bestehenden Skills, die Arbeitsregeln, die `CLAUDE.md` der Zielprojekte und den Anlass. Dann legt er ein Ticket an und fragt dort einen Org-Admin, mit Empfehlung, Befunden und den Projekten, die er vorschlägt. Die Optionen der Rückfrage geben den Vorschlag frei, wie vorgeschlagen oder in der Fassung des Managers, und schalten ihn in den dort genannten Projekten ein. Oder sie lehnen ihn ab, mit deiner Notiz als Grund, sonst mit seinem. Die Karte zeigt an jeder Freigabe-Option die Projekte, die sie einschaltet, und den Text der Fassung des Managers. werkbuch tut das mit deinen Rechten; der Manager selbst entscheidet nichts, und kein anderer Agent darf so fragen. Entscheidest du den Vorschlag vorher unter **Einstellungen → Skills** oder löschst seinen Skill, wird die Rückfrage zurückgezogen.

## REST und MCP

Die Aufträge liest `GET /api/v1/runs` (Filter `work_item_id`, `runner_id`, `bot_id`, `project_id`, `status`, `type`), dazu `GET /api/v1/runs/{run}/events` für das Protokoll, `POST …/cancel` und `POST …/retry`. `GET /api/v1/work-items/{item}?include=links,agent` liest die Pull Requests und den Stand des Agenten an einem Item. Über [MCP](/de/mcp) machen die Tools `agents` und `manage-agents` dasselbe. Die MCP-Server der Organisation liest `GET /api/v1/mcp-servers` und `GET /api/v1/projects/{project}/mcp-servers`, über MCP `agents` mit `list-mcp-servers` und `list-project-mcp-servers`, nie mit Adresse, Argumenten oder Werten. Org-Admins legen sie auch mit einem persönlichen Token an, ändern und löschen sie (`POST`, `PUT`, `DELETE /api/v1/mcp-servers`) und schalten sie in einem Projekt ein (`PUT /api/v1/projects/{project}/mcp-servers`), über MCP `manage-agents` mit `create-mcp-server`, `update-mcp-server`, `delete-mcp-server` und `set-project-mcp-servers`. Die Werte von Headern und Variablen laufen dann durch das, was sie schickt: das Skript oder den Kontext des Agenten, der das Tool ruft, samt seinen Protokollen. Gib einem solchen Server einen eigenen Schlüssel, der nur lesen darf, nie einen eigenen von dir. Das Token eines Auftrags erreicht die MCP-Server nie (403 `agent_forbidden`), damit sich kein Agent selbst einen Server gibt. Die Variablen eines Projekts für Setup- und Stop-Befehl liest `GET /api/v1/projects/{project}/variables` (wer das Projekt sieht, nur die Namen), seine Admins setzen sie mit `PUT` als Ganzes, auch mit einem persönlichen Token; ein leer gelassener Wert behält den gespeicherten. Über MCP sind das `list-project-variables` und `set-project-variables`; das Token eines Auftrags liest und schreibt beides nicht. Die Skills, ihre Versionen und Vorschläge gehen über `/api/v1/skills`, `/api/v1/skill-proposals` und `/api/v1/projects/{project}/skills`, über MCP die Tools [`skills` und `manage-skills`](/de/mcp#skills); das Token eines Auftrags listet alle Skills (`GET /api/v1/skills`, ohne Text) und die Vorschläge (`GET /api/v1/skill-proposals`, nur `id`, `skill_id`, `name`, `status` und die Zeiten), liest den Text der Skills seines Projekts und schlägt vor. Einen Runner verbinden und GitHub verbinden geht nur in der Oberfläche (der Sitzung).
