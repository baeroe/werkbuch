# GitHub

[Agenten](/de/concepts/agents) erreichen ihre Repos über GitHub-Apps, eine private App je GitHub-Konto: dein eigenes Konto, eine Organisation oder mehrere davon. Die App pusht und öffnet Pull Requests für die Agenten, nie eine Person; werkbuch schreibt mit ihr Reviews und Kommentare, liest die Checks und mergt, sobald CI grün ist und das Review keine Befunde hat. GitHub meldet werkbuch Pushes, Pull Requests und Checks über den Webhook der App.

Jede Instanz legt ihre eigenen Apps an: werkbuch ist selbst gehostet, eine gemeinsame App gibt es nicht. Nur GitHub.com; GitHub Enterprise Server, GitLab, Gitea, Forgejo und Bitbucket gehen nicht.

## Bevor du verbindest

- `APP_URL` muss für `POST /github/webhook` per HTTPS aus dem Internet erreichbar sein: Dorthin liefert GitHub seine Webhooks (siehe [den Webhook hinter dem Proxy](#der-webhook-hinter-dem-proxy)). Alles andere des Ablaufs läuft in deinem Browser.
- Du bist Owner der GitHub-Organisation, der die App gehören soll, oder sie gehört deinem eigenen Konto und du bist mit ihm bei GitHub angemeldet.
- Sichere `storage/app/.app-key` (siehe [Sicherung](/de/backup)): Er verschlüsselt die Private Keys und die Webhook-Secrets der Apps.

## Eine App je Konto

Eine private GitHub-App lässt sich nur auf dem Konto installieren, dem sie gehört. Darum hält werkbuch eine App je GitHub-Konto: Repos deines eigenen Kontos brauchen die App deines Kontos, Repos einer Organisation die App dieser Organisation. Jede App hat ihre eigenen Installationen, Tokens, ihr Webhook-Secret und ihr Bot-Konto (`<slug>[bot]`); ein Repo nutzt die App, deren Installation es erreicht. Ein Konto hat in einer Instanz höchstens eine App.

## Verbinden

1. **Einstellungen → GitHub → Mit GitHub verbinden** (Org-Admins), oder **Weitere App hinzufügen**, sobald die erste da ist. Wähle **Mein GitHub-Konto** oder **Eine GitHub-Organisation** und gib den Login ein. werkbuch schlägt den Login mit ` werkbuch` dahinter als Namen vor (Namen sind bei GitHub eindeutig; ändern kannst du ihn dort). Ein Konto, das seine App schon hat, wird abgelehnt.
2. GitHub zeigt die App mit Berechtigungen, Webhook-Adresse und Rückweg vorbelegt. Leg sie an. GitHub führt zurück zu werkbuch, das die App speichert (ID, Private Key und Webhook-Secret, verschlüsselt).
3. GitHub fragt, wo die App installiert wird: Wähl die Repos, an denen die Agenten arbeiten sollen. Es führt wieder zurück zu werkbuch.

Die Seite zeigt danach jede App mit ihren Installationen und ihren freigegebenen Repos, jeweils mit Projekt und ob ein Ruleset den Basis-Branch schützt. **Repos bei GitHub ändern** einer App nimmt ihre Repos bei GitHub dazu oder heraus; werkbuch hört es über den Webhook, und **Neu einlesen** holt die Listen aller Apps von Hand.

## Berechtigungen

| Berechtigung | Zugriff | Wofür |
|---|---|---|
| Contents | write | klonen, die Branches der Agenten pushen, mergen, gemergte Branches löschen |
| Pull requests | write | Pull Requests öffnen, Reviews und Kommentare schreiben, einen Entwurf bereit stellen |
| Checks | read | die Check-Runs eines Commits |
| Actions | write | Workflow-Läufe und das Log gescheiterter Checks; gescheiterte CI-Jobs neu starten (erst, wenn die Installation das Recht hat, siehe [CI über werkbuch](#ci-uber-werkbuch)) |
| Commit statuses | read | Status, die eine CI ohne Check-Runs setzt |
| Metadata | read | verlangt GitHub immer |
| Workflows | write | Agenten ändern Dateien unter `.github/workflows/`, werkbuch mergt solche Pull Requests (erst, wenn die Installation das Recht hat) |
| Environments | read | die Namen der Secrets und Variablen eines Environments, siehe [CI über werkbuch](#ci-uber-werkbuch) (erst, wenn die Installation das Recht hat) |

Die App hört `pull_request`, `push`, `check_suite` und `check_run`, und GitHub schickt ihr immer die Ereignisse ihrer Installationen. Braucht eine neue Version von werkbuch eine Berechtigung, die eine bestehende App nicht hat, fügst du sie selbst hinzu: bei GitHub unter **Developer settings → GitHub Apps → \<App\> → Permissions & events**, dann nimmst du die neue Berechtigung auf jeder Installation der App an (GitHub fragt den Owner jeder Installation). Bis beides erledigt ist, lehnt GitHub jedes Token ab, das werkbuch mit der fehlenden Berechtigung anfragt: Lesen der CI und Merge scheitern.

## Tokens je Auftrag

werkbuch gibt den Private Key nie heraus. Jeder Auftrag bekommt ein Installations-Token für das eine Repo seines Projekts, eine Stunde gültig und vom Runner erneuert, solange der Auftrag läuft:

| Auftrag | Contents | Pull requests | Checks, Actions | Workflows |
|---|---|---|---|---|
| Arbeit mit Schreibplatz | write | write | read | write, wenn die Installation es hat |
| Review, leichte Arbeit | read | read | – | – |

Reviews und leichte Arbeit (eine Frage an einem Item ohne Strang, die Planung am Epic) bekommen im Auftrag gar kein Token: Der Runner klont damit und gibt dem Agenten Diff und gescheiterte Checks als Dateien. Merges, Reviews, Kommentare an Pull Requests und das Lesen der Checks macht werkbuch selbst, mit eigenen Tokens.

Gibt das Projekt [weitere Repos zum Lesen](#ein-repo-fur-ein-projekt) frei, bekommt jeder Auftrag dazu ein zweites Token nur für diese Repos, mit **Contents** und **Metadata** *read*. Damit klont der Runner sie vor dem Auftrag in einen eigenen Ordner und nennt sie im Prompt; der Agent sieht das Token nie. Ein Push von dort geht mit dem Token des eigenen Repos hinaus, und GitHub lehnt ihn ab.

**Workflows** fragt werkbuch nur an, wenn die Installation das Recht hat: Die Rechte jeder Installation liest werkbuch bei GitHub, sobald GitHub eine Änderung meldet (und bei **Neu einlesen**). Eine App ohne das Recht arbeitet wie bisher; nur einen Push oder Merge, der `.github/workflows/` ändert, lehnt GitHub ab.

## CI über werkbuch

Die CI des Repos eines Projekts lässt sich über werkbuch lesen und neu starten, über REST und MCP, ohne eigenes GitHub-Token: werkbuch fragt GitHub mit der App. Ein Job heißt nach seiner ID bei GitHub, derselben wie die seines Check-Runs.

- **Log eines Jobs** (`GET /api/v1/projects/{project}/ci/jobs/{job}/log`, MCP `agents` `ci-job-log`): der Job mit seinen gescheiterten Schritten und dem Ende seines Logs, höchstens 16 000 Bytes ab einem Zeilenanfang, nie das ganze Log. Scheitert ein Schritt der Vorbereitung (Checkout, ein Runner, der weg ist, ein Timeout vor den Tests), liegt es an GitHub, scheitert ein Test, am Code.
- **Historie eines Jobs** (`…/ci/jobs/{job}/history`, MCP `agents` `ci-job-history`): der Job gleichen Namens in den neuesten 10 Läufen seines Workflows an seinem Branch, jeder Versuch eine Zeile mit Commit und Ergebnis, die neuesten zuerst. Rot und grün am selben Commit ist ein wackliger Test; rot an jedem Commit seit einem ist ein Fehler, den dieser Commit brachte.
- **Gescheiterte Jobs neu starten** (`POST /api/v1/projects/{project}/ci/runs/{workflowRun}/rerun-failed-jobs`, MCP `manage-projects` `rerun-failed-jobs`): ein neuer Versuch eines fertigen Workflow-Laufs bei GitHub, für alle, die die Items des Projekts ändern dürfen, und Org-Admins, dazu die [Runde des Managers](/de/bots#der-manager). Ein Agent darf es aus einem Auftrag, der Code ändert, nur für Läufe am Branch seines eigenen Strangs; ist der Lauf noch nicht fertig, antwortet werkbuch `queued` und startet die Jobs, sobald der Lauf fertig ist ([rote CI ohne Bezug zum Pull Request](/de/concepts/agents#der-ablauf)). Andere Aufträge bekommen `403`. Es braucht **Actions** *Read and write* an der Installation; ohne das ist die Antwort `409 github_permission_missing`, und **Einstellungen → GitHub** nennt an jeder Installation die Berechtigungen, die sie noch nicht bestätigt hat.

- **Keys eines Environments** (`GET /api/v1/projects/{project}/ci/environments/{environment}`, MCP `agents` `ci-environment`): die Namen der Secrets und Variablen eines Environments wie `production`, damit ein Agent zeigen kann, welche Keys ein Release braucht und noch fehlen. werkbuch antwortet nur Namen, nie einen Wert; es liest sie mit einem eigenen Token, weil die Berechtigung **Environments** auch die Werte von Variablen liest, und kein Auftrag bekommt diese Berechtigung. Es braucht **Environments** *Read-only* an der Installation; ohne das ist die Antwort `503` mit einem Satz, der die Berechtigung nennt. Ein Environment, das GitHub nicht kennt, ist `404`.

Lesen darf, wer das Projekt sieht.

## Ein Repo für ein Projekt

Jedes Projekt hat höchstens ein Repo, und ein Repo gehört höchstens einem Projekt. Projekt-Admins wählen es unter **Projekteinstellungen → Agenten** aus den Repos, auf denen die Apps installiert sind (nach App gruppiert):

- **Basis-Branch:** wohin Pull Requests gehen und worein werkbuch mergt; leer ist der Standard-Branch des Repos.
- **Weitere Repos zum Lesen:** andere Repos derselben Installation, die jeder Auftrag des Projekts klonen und lesen darf, etwa ein Schwester-Repo mit einem Muster; pushen, Pull Requests anlegen oder Issues schreiben kann er dort nicht. Ein anderes Repo des Projekts beginnt ohne.
- **Merge-Methode:** Squash (Standard: ein Commit je Pull Request), Merge-Commit oder Rebase.
- **Nur aktuelle PRs mergen:** Vor dem Merge holt werkbuch einen neueren Basis-Branch in den Branch des Pull Requests und wartet die CI dieses Commits ab, je Repo und Basis-Branch immer nur für einen Pull Request, die übrigen warten in einer Merge-Schlange (Standard an, siehe [Der Ablauf](/de/concepts/agents#der-ablauf)). Aus mergt werkbuch auf die CI des Head-Commits, auch wenn der Basis-Branch inzwischen weiter ist. Ändert die Basis Dateien unter `.github/workflows/`, braucht das das Recht **Workflows** (siehe oben).
- **Dependabot-PRs mergen:** werkbuch mergt Patch- und Minor-Updates von Dependabot bei grüner CI, ohne Agent und ohne Item (Standard aus, siehe [Dependabot](#dependabot)).
- **Ticket bei roter CI auf dem Basis-Branch:** rote CI auf dem neuesten Commit des Basis-Branches wird ein Bug-Ticket für den Agenten des Projekts (Standard aus, siehe [Rote CI auf dem Basis-Branch](#rote-ci-auf-dem-basis-branch)).
- **Kommentar am PR:** Bei einer neuen Verknüpfung schreibt die App einen Kommentar am Pull Request mit Links auf die Items und hält ihn aktuell (Standard an).
- **PRs von Personen reviewen:** siehe [Pull Requests von Personen](/de/concepts/agents#pull-requests-von-personen).
- **Release-Tickets:** aus, Tags oder Branches, siehe [Release-Tickets](#release-tickets).

Ohne Repo arbeiten Agenten in einem eigenen Ordner und enden mit einer Zusammenfassung als Kommentar.

## Rulesets

Ein Ruleset auf dem Basis-Branch ist optional, und private Repos haben im kostenlosen Plan von GitHub keins. Wo du kannst, setz eins: Pull Request nötig, der CI-Check grün. werkbuch mergt über den Pull Request und braucht keinen Bypass, solange das Ruleset keine Freigabe verlangt. Die Seite der Instanz zeigt je Repo, ob ein Ruleset den Basis-Branch schützt, nur als Hinweis.

### Freigabe verlangt

Die App öffnet den Pull Request eines Agenten und schreibt das Urteil ihres Reviews selbst, und GitHub lässt niemanden den eigenen Pull Request freigeben. Ein Ruleset, das eine Freigabe verlangt (`required_approving_review_count` 1 oder mehr), blockiert den Merge von werkbuch dauerhaft. Trag dann die App in die Bypass-Liste des Rulesets ein, nur für Pull Requests:

- **Auf GitHub:** **Settings → Rules → Rulesets →** das Ruleset des Basis-Branchs **→ Bypass list → Add bypass**, die App wählen und **For pull requests only** einstellen.
- **Mit `gh`:** mit Besitzer und Name des Repos, dem Namen des Rulesets (hier `main`) und der ID der App: `app_id` in `GET /api/v1/github` oder über MCP `agents:get-github`, oder bei GitHub in den Einstellungen der App unter **App ID**:

```sh
id=$(gh api repos/OWNER/REPO/rulesets --jq '.[] | select(.name=="main" and .source_type=="Repository") | .id')
gh api repos/OWNER/REPO/rulesets/$id > ruleset.json
jq --argjson app APP_ID '{name, target, enforcement, conditions, rules, bypass_actors: ((.bypass_actors // []) + [{actor_id: $app, actor_type: "Integration", bypass_mode: "pull_request"}] | unique)}' ruleset.json \
  | gh api -X PUT repos/OWNER/REPO/rulesets/$id --input -
```

Der Bypass deckt auch **Require branches to be up to date before merging** ab. Der Preis: Über einen Pull Request könnte die App an allen Regeln dieses Rulesets vorbei mergen, ohne Freigabe, mit roter CI oder mit einem veralteten Branch. Direkt auf den Basis-Branch pushen kann sie nicht. werkbuch mergt nur nach grüner CI und einem Review ohne Befunde; Personen brauchen die Freigabe weiterhin.

Mit oder ohne Ruleset beobachtet werkbuch den Basis-Branch, siehe [eigenmächtiger Merge](#eigenmachtiger-merge).

## Pull Requests verknüpfen

Ein Pull Request im Repo eines Projekts verknüpft sich mit den Items, die er nennt: in Titel, Beschreibung (nicht in Code) oder Branch-Namen. Es zählen nur Keys dieses Projekts, auch frühere Kennungen, groß oder klein:

| Im Pull Request | Wirkung |
|---|---|
| `fix`, `fixes`, `fixed`, `fixing`, `close`, `closes`, `closed`, `closing`, `resolve`, `resolves`, `resolved`, `resolving` vor Keys | verknüpft und schließt beim Merge |
| `ref`, `refs`, `references`, `part of`, `relates to`, `related to` vor Keys | verknüpft, schließt nie |
| ein Key ohne Wort, im Text oder im Branch-Namen | verknüpft, schließt nie |
| `skip` oder `ignore` vor Keys | nimmt die Verknüpfung zurück |

Ein Wort darf einen Doppelpunkt tragen, mehrere Keys trennen Komma oder `and`: `Fixes: WEB-12, WEB-13 and WEB-14`. Ein Key, der aus Titel, Beschreibung und Branch verschwindet, behält seine Verknüpfung; nur `skip` nimmt sie zurück. Pull Requests der Agenten tragen `Fixes <KEY>` und sind über ihren Strang ohnehin verknüpft.

Was eine Verknüpfung bewegt, legt der Workflow fest: [Schritte der Agenten](/de/concepts/workflows#schritte-der-agenten) und [Pull Requests](/de/concepts/workflows#pull-requests). Kurz: Ein Entwurf bewegt nichts; ein offener Pull Request bringt seine Items aus Backlog oder Unstarted auf **In Review**; in den Basis-Branch gemergt bringt er die Items, die er schließt, auf **Gemergt**, außer am Item ist noch ein anderer Pull Request offen. Der Abschnitt **Pull Requests** des Items zeigt jede Verknüpfung mit Zustand, den Checks des Head-Commits und dem Urteil des Reviews.

## Dependabot

Mit **Projekteinstellungen → Agenten → Dependabot-PRs mergen** führt werkbuch jeden offenen Pull Request von Dependabot in den Basis-Branch ohne Item: Ein Pull Request, den werkbuch mergt, steht in keiner Liste. Erst wenn werkbuch ihn hält (siehe unten), wird er ein Item des Standardtyps mit dem Titel des Pull Requests, angelegt vom Standard-Bot und verknüpft als Pull Request, der es schließt. Kein Agent arbeitet daran, und kein Review-Agent reviewt ihn.

werkbuch mergt je Repo einen Dependabot-Pull-Request zur Zeit, den ältesten zuerst, sobald die CI seines Head-Commits grün ist:

- Nur Patch- und Minor-Updates werden gemergt. Dependabot nennt die Art jedes Updates in seiner Commit-Nachricht (`update-type`); ein Major-Update, auch in einem gruppierten Pull Request, oder ein Commit ohne Art (den jemand anderes gepusht hat) wird nie gemergt.
- Liegt der Pull Request hinter dem Basis-Branch (inzwischen wurde ein anderer gemergt), holt werkbuch zuerst die Basis mit einem Merge-Commit in seinen Branch, markiert mit `[dependabot skip]`, damit Dependabot ihn weiter rebasen darf, und wartet die CI dieses Commits ab. Mit **Nur aktuelle PRs mergen** teilen sich die Pull Requests der Agenten diese Reihe: Solange einer von ihnen die Basis bekommt oder darauf wartet, wartet der Dependabot-Pull-Request, und ein Pull Request eines Agenten wartet hinter einem Dependabot-Pull-Request, der die Basis bekommen hat.
- Der Merge läuft mit der Merge-Methode des Projekts und zählt als eigener Merge von werkbuch: der [Wächter](#eigenmachtiger-merge) schlägt nicht an. Solange der Wächter das Projekt hält, wird nichts gemergt. Das [Release-Ticket](#release-tickets) nennt den Pull Request in einem Kommentar von werkbuch; ein Pull Request mit Item geht auf **Gemergt** und steht wie jedes gemergte Item im nächsten Release.

Ein Major-Update, rote CI, ein Konflikt oder ein Merge, den GitHub ablehnt, geht an den Lead des Projekts, mit einem Kommentar, der den Grund nennt; bei einem Major-Update zitiert der Kommentar dazu, was die Commits von Dependabot sagen: jedes Paket mit alter und neuer Version und den Links zu den Release-Notes. Mit einem [Manager](/de/bots#der-manager) geht der Pull Request stattdessen an ihn, wenn er Mitglied des Projekts ist und der Workflow den [Schritt](/de/concepts/workflows#schritte-der-agenten) `ready` hat (ohne ihn würde die Zuweisung seine Arbeit am Item starten): Seine Runde sieht jeden gehaltenen Pull Request mit Grund, seit wann, den roten Jobs und wer ihn hat, legt ein Ticket für den Entwickler-Bot an, wenn das Update Code bricht, wartet bei einem Konflikt, dass Dependabot rebased, und fragt bei einem abgelehnten Merge die Lead-Person. Bei einem Major-Update fragt er die Lead-Person einmal mit drei Optionen: **Umstellen** macht ein Ticket für den Entwickler-Bot, das die neue Hauptversion einbaut; **Ignorieren** macht ein Ticket für den Entwickler-Bot, das eine `ignore`-Regel für diese Hauptversion in `.github/dependabot.yml` einträgt und den Pull Request schließt; **Später** lässt ihn, bis Dependabot neuere Versionen vorschlägt, dann fragt der Manager neu. Ein Rebase mit denselben Versionen hält den Pull Request weiter, ohne neuen Kommentar. Abgebrochene CI (ein Check abgebrochen, keiner rot) ist kein Grund: werkbuch wartet wie bei laufender CI, bis jemand den Lauf neu startet. Jeder Grund gilt nur für diesen Head-Commit: rebased Dependabot den Pull Request und ist seine CI grün, mergt werkbuch ihn doch, außer er enthält weiter ein Major-Update. Ein Pull Request, der ohne Merge geschlossen wird (Dependabot hat ihn ersetzt, oder jemand hat ihn geschlossen), storniert sein Item, wenn er eins hat, außer eine Person hat das Item vorher geschlossen. Aus lässt werkbuch Pull Requests von Dependabot in Ruhe, wie ohne die Einstellung.

## Rote CI auf dem Basis-Branch

Mit **Projekteinstellungen → Agenten → Ticket bei roter CI auf dem Basis-Branch** sieht sich werkbuch die CI des Basis-Branches jedes Mal an, wenn dort eine Check-Suite eines Commits endet. Ist der Commit noch der neueste des Branches und endete seine CI rot, legt werkbuch ein Ticket vom Typ Bug an (vom Standardtyp, wenn das Projekt keinen Bug hat oder Bug ein Pflichtfeld verlangt, das werkbuch nicht füllen kann), mit hoher Priorität, angelegt vom Standard-Bot. Es nennt den Branch, den Commit, den Pull Request, aus dessen Merge der Commit kam, und jeden gescheiterten Check mit Link. Dem Agenten sagt es, dass er zuerst prüft, ob der neueste Commit noch rot ist, und dann die Ursache behebt, statt einen Test abzuschwächen.

- Hat das Projekt genau einen eingeschalteten Agenten, gehört ihm das Ticket im Status für **Bereit**, und er beginnt sofort. Bei mehreren zählt der Review-Agent des Projekts nicht mit; bleibt keiner oder bleiben mehrere, geht das Ticket an den Lead des Projekts. Hält der [Wächter](#eigenmachtiger-merge) das Projekt, entsteht das Ticket trotzdem, aber sein Auftrag wartet.
- Solange so ein Ticket offen ist, legt werkbuch kein zweites an: ein späterer roter Commit kommt als Kommentar an das offene Ticket, einmal je Commit.
- Ist der rote Commit der Merge eines Pull Requests, der mit einem früheren solchen Ticket verknüpft ist (die Korrektur hat den Branch nicht grün gemacht), geht das neue Ticket an den Lead statt an den Agenten und nennt das frühere.

Was als rot zählt:

- Nur Checks, die ein Push auf den Basis-Branch oder ein Zeitplan gestartet hat: Workflow-Läufe von GitHub Actions mit dem Event `push` oder `schedule` auf diesem Branch und ihre Jobs; je Workflow nur sein neuester Lauf. Läufe durch einen Tag oder ein Release, einen Handstart und die Läufe von Dependabot selbst zählen nicht. Check-Runs anderer Apps zählen immer, weil werkbuch nicht erkennen kann, was sie gestartet hat. Commit-Status zählen nicht.
- Nur der neueste Versuch jedes Checks. Läuft oder wartet ein Check oder Workflow-Lauf, der zählt, noch, passiert nichts; das Ende seiner Suite sieht wieder nach. Ein Lauf, der auf die Freigabe einer Umgebung wartet, hält das Urteil auf, bis er endet.
- Rot sind `failure`, `timed_out` und `startup_failure`. Ein abgebrochener Lauf allein ist nicht rot.
- Gibt es inzwischen einen neueren Commit auf dem Branch, zählt nur dessen CI.

Eine neue Sicherheitsmeldung zu einem Paket, das schon im Lockfile steht, macht das Audit ohne Push rot. Damit sie ein Ticket wird, bevor ein Pull Request daran rot wird, lass das Audit auf dem Basis-Branch zusätzlich nach Zeitplan laufen, etwa einmal am Tag:

```yaml
on:
  push:
    branches: [main]
  schedule:
    - cron: '17 5 * * *'
```

GitHub startet geplante Workflows nur auf dem Standard-Branch des Repos. Solange das Ticket eines Commits offen ist, fügt ein rotes Audit an den Folgetagen nichts hinzu. Ist es geschlossen, bekommt derselbe Commit nur für einen Check ein neues Ticket, der nach dem Schließen rot endete, etwa das Audit eine Woche später; was beim Schließen schon rot war, macht keins.

Einschalten legt kein Ticket für ältere Commits an; es gilt ab dem nächsten Ergebnis der CI. werkbuch urteilt am Ende jeder Check-Suite: verliert GitHub die Zustellung der letzten Suite, die endet, entsteht für diesen Commit kein Ticket, und der nächste Push sieht wieder nach. Die CI von Pull Requests behandelt werkbuch wie bisher.

## Release-Tickets

„Done“ heißt gemergt, nicht released. Mit Release-Tickets führt werkbuch je Projekt ein offenes Ticket, das alle Items nennt, die in den Basis-Branch gemergt, aber noch nicht released sind. Projekt-Admins schalten es unter **Projekteinstellungen → Agenten → Release-Tickets** ein; es braucht das Repo des Projekts und ist standardmäßig aus.

Das Ticket ist ein Item vom Standard-Typ des Projekts mit dem Label **Release** und heißt **Nächstes Release**; es ist der Lead-Person des Projekts zugewiesen. Es nennt seine Items über die Relation **relates**; ihr Status bleibt, wie er ist. werkbuch nimmt ein Item auf, wenn ein Commit seinen Key nennt (irgendwo in der Nachricht, außer nach `skip`) oder aus einem Pull Request kommt, der mit ihm verknüpft ist; ein per Squash gemergtes Epic mit eigenem Branch bringt seine Kinder mit. Ein Commit ohne Key und ohne verknüpften Pull Request erscheint nirgends. Relationen von Hand bleiben; werkbuch entfernt nur seine eigenen. Einen [Dependabot](#dependabot)-Pull-Request, den werkbuch ohne Item gemergt hat, nennt ein Kommentar von werkbuch am Ticket mit Titel und Link; werkbuch schreibt diesen Kommentar neu, wenn sich die Liste ändert.

Beim Release behält das offene Ticket genau, was released wurde, wird umbenannt (**Release v0.5.0** oder **Release 2026-12-03**) und geht auf den Schritt **Gemergt** des Workflows, sonst auf den ersten Status der Kategorie Completed. Was übrig ist, kommt sofort in ein neues Ticket. werkbuch weist die Lead-Person nur beim Anlegen zu: ein geänderter oder entfernter Assignee bleibt, und eine neue Lead-Person bekommt das nächste neue Ticket. Ein Release ohne Items und ohne Dependabot-Updates macht kein Ticket. Niemand bekommt davon eine Benachrichtigung; die History zeigt die Änderungen mit dem Grund **Release**. Ein Pull Request am offenen Ticket (etwa um die Version vorzubereiten) schließt es mit seinem Merge nicht.

Es gibt zwei Arten:

- **Tags:** Ein Tag, das ganz auf eines der Muster passt, ist ein Release. Eins bis zehn Muster, eins je Zeile, jedes mit mindestens einem Platzhalter: `{major}`, `{minor}`, `{patch}`, `{year}` (vier Ziffern), `{month}`, `{day}` und `{n}` (laufende Nummer); jeder steht für Ziffern. Standard sind `v{major}.{minor}.{patch}` und `v{major}.{minor}.{patch}-rc.{n}`. Releases nach Datum nehmen `v{year}.{month}.{day}` und `v{year}.{month}.{day}.{n}`. Es zählt das höchste Tag, verglichen ab dem ersten Platzhalter: `v0.5.0-rc.1` kommt vor `v0.5.0`. Jeder Release-Kandidat ist ein eigenes Release, und `v0.5.0` enthält nur, was nach dem letzten kam; ohne ein Muster mit `-rc` zählen sie nicht. Ein Tag unter dem letzten (ein Backport) ändert nichts. Dasselbe Tag noch einmal auf einem anderen Commit ist dasselbe Release: sein Ticket wird ergänzt, ein zweites entsteht nicht.
- **Branches:** Released ist, was im Release-Branch liegt, etwa `main`, während Agenten nach `develop` (dem Basis-Branch) mergen. Der Release-Branch ist Pflicht und ein anderer als der Basis-Branch. Ein Merge des Basis-Branches dorthin schließt das offene Ticket; ein Hotfix direkt auf dem Release-Branch schließt nur sich selbst ab.

werkbuch vergleicht die Commits über GitHub nach jedem Push, der zählt (Basis-Branch, Release-Branch, ein passendes Tag, auch dessen Löschen), und nach dem Speichern der Einstellung. Beim Einschalten übernimmt es den aktuellen Stand ohne Ticket für das Vergangene; im Tag-Modus ohne passendes Tag gilt der Kopf des Basis-Branches als Anfang. Ein Wechsel der Art, der Muster, des Release-Branches oder des Basis-Branches ist nie ein Release: das offene Ticket bleibt und wird neu abgeglichen. Die Einstellungen zeigen, wann werkbuch zuletzt aktualisiert hat, das letzte Release und einen Link zum offenen Ticket. Antwortet GitHub nicht, unvollständig oder kennt es das letzte Release nicht mehr, ändert werkbuch nichts, zeigt den Grund und versucht es erneut; Aus- und wieder Einschalten beginnt neu beim aktuellen Stand. Ausschalten oder das Repo trennen lässt die Tickets stehen; ein anderes Repo beginnt mit Release-Tickets aus.

Bekannte Grenzen:

- **Der Branch-Modus braucht echte Merges.** Squash oder Rebase vom Basis-Branch in den Release-Branch macht neue Commits, die alten bleiben offen.
- Ein Cherry-Pick ist ein anderer Commit: sein Item steht im Release und bleibt als offen gelistet, bis der Basis-Branch released ist.
- Ein gelöschtes Tag, dem kein neues folgt, nimmt sein Release nicht zurück.
- Mehrere unabhängige Versionsstränge in einem Repo (`app-v…` und `api-v…`) zählen als einer.
- Ein Revert nennt den Key und zählt das Item mit, ebenso ein Key, den eine Nachricht nur beiläufig erwähnt.
- GitHub schickt kein Push-Ereignis, wenn mehr als drei Tags auf einmal kommen; das holt der nächste Push nach.

### Release aus werkbuch freigeben

Im Modus **Tags** kann eine Rückfrage am Release-Ticket releasen. Eine Option mit der Aktion `release` nennt ihr Tag (`v0.5.0`, `v0.5.0-rc.1`), ein einzeiliges Eingabefeld mit dieser Aktion nimmt ein anderes (**Andere Version**, nur ohne Release-PR: mit **Release-PR** steht die Version im Pull Request, und werkbuch lehnt eine getippte ab), und jedes muss zu einem Muster des Projekts passen, sonst lehnt werkbuch die Rückfrage oder die Antwort ab. Wählt sie eine Person, die die Agenten des Projekts einrichten darf, setzt werkbuch das Tag über die App auf den Kopf des Basis-Branches, und das offene Ticket schließt wie oben. Mitglieder ohne dieses Recht sehen, warum sie nicht wählen können. Lehnt GitHub das Tag ab, fragt werkbuch selbst die Lead-Person des Projekts am selben Ticket, mit dem Fehler und den Optionen **Erneut versuchen** und **Übernehme ich**.

**Vor dem Tag** wählt, was ein Release zuerst braucht: **Nichts** oder einen **Release-PR** für Projekte, die Version oder Upgrade-Notizen in den Code schreiben.

Mit **Release-PR** ist der Release-PR der Pull Request des Items, das das offene Release-Ticket **blockiert**. werkbuch mergt ihn nicht von selbst, so grün und freigegeben er auch ist; die Freigabe mergt ihn wie jeden Pull Request eines Agenten und setzt das Tag auf den Merge. Sind seit dem Kopf dieses Pull Requests Tickets auf dem Basis-Branch gelandet, tut die Freigabe nichts: werkbuch sagt es am Release-Ticket, der Agent aktualisiert den Pull Request, und das Release wird neu erfragt. Solange GitHub den Pull Request noch berechnet oder eine CI läuft, wartet die Freigabe wie jeder Merge eines Agenten; ein Merge, der scheitert oder nach dem letzten Versuch noch wartet, wird eine Rückfrage an die Lead-Person wie ein abgelehntes Tag.

Mit einem [Manager](/de/bots#der-manager) kommt das Release von selbst zu dir. Hat das offene Release-Ticket ein Ticket und ist an ihm keine Rückfrage offen, schlägt der Manager die Version aus den Commits seit dem letzten Release vor (`feat` eine Minor-, ein Breaking Change eine Major-Version, vor 1.0 eine Minor-, alles andere eine Patch-Version). Mit **Release-PR** gibt er zuerst ein Item „Release vX.Y.Z vorbereiten“ an den Entwickler-Bot und fragt erst, wenn dessen Pull Request grün ist. Er fragt die Lead-Person am Release-Ticket mit der Version, einer kurzen Zusammenfassung der Änderungen, **Release vX.Y.Z**, **Erst RC** (nur wenn ein Muster einen RC kennt), **Später** und, ohne Release-PR, **Andere Version**. Mit **Release-PR** kommt die Version aus dem Pull Request; eine andere (etwa ein Major-Release) schreibst du als Notiz zu **Später** oder als Kommentar ans Release-Ticket, und der Manager lässt den Pull Request ändern und fragt neu. Nach **Später** (die Option mit der ID `later`) lehnt werkbuch 24 Stunden lang eine weitere Release-Rückfrage an diesem Ticket ab (`409 question_release_later`), außer ein neues Ticket kommt zum Release. Kommen Tickets dazu, während die Rückfrage offen ist, zieht der Manager sie zurück und fragt neu. Der Manager selbst setzt nie ein Tag und mergt nie.

Ein Ruleset, das Tags schützt (etwa `release-tags` auf `refs/tags/v*`), lehnt das Tag der App ab, bis die App in seiner Bypass-Liste steht. Trag sie ein wie beim Basis-Branch, aber mit **Always** statt **For pull requests only** (mit `gh`: der Name `release-tags` und `bypass_mode: "always"`). Ob das Tag der App einen Workflow auf `push: tags` startet (ein Deploy), ist an einem echten Repo noch zu prüfen: Tokens einer Installation starten Workflows, das `GITHUB_TOKEN` eines Workflows nicht.

## Eigenmächtiger Merge

werkbuch kennt seine eigenen Merges. Pusht die App des Repos auf den Basis-Branch eines Projekts und erklärt das kein Merge von werkbuch (ein direkter Push oder ein Merge über die API mit dem Token eines Auftrags), dann

- pausiert werkbuch alle Stränge des Projekts und bricht ihre laufenden Aufträge ab,
- kommentiert an den Items, deren Aufträge gepusht haben, soweit es das erkennt,
- benachrichtigt die Org-Admins und zeigt ein Banner unter **Projekteinstellungen → Agenten**.

Ein Projekt-Admin prüft den Commit bei GitHub, nimmt ihn bei Bedarf zurück und wählt **Bestätigen und fortsetzen**; die Stränge werden wieder geweckt. Ein Ruleset (Pull Request nötig, ohne Bypass) hält solche Pushes vorher fern.

## Trennen

**Trennen** an einer App lässt werkbuch diese App vergessen: Die Projekte mit einem ihrer Repos verlieren es, ihre offenen Stränge pausieren, ihre laufenden und wartenden Aufträge werden abgebrochen; die anderen Apps und ihre Projekte bleiben, wie sie sind. Pull Requests und Branches bleiben bei GitHub, die App ebenso, bis du sie dort löschst (**Settings → Developer settings → GitHub Apps** des Kontos oder der Organisation). Um das Konto wieder zu verbinden, legst du eine neue App an. Hat ein Projekt sein Repo wieder, weckt **Weitermachen** an einem Item den Agenten seines Strangs wieder.

## Der Webhook hinter dem Proxy

GitHub schickt jedes Ereignis als `POST APP_URL/github/webhook`:

- Er muss aus dem Internet erreichbar sein, auch wenn der Rest von werkbuch nur über ein VPN oder hinter einer Anmeldung des Proxys erreichbar ist. Lass diesen einen Pfad ohne zusätzliche Anmeldung durch. Er ist eine Adresse für alle Apps: werkbuch findet die App über `X-GitHub-Hook-Installation-Target-ID`, prüft die Signatur (`X-Hub-Signature-256`) mit dem Secret dieser App und antwortet `401` auf alles Unsignierte oder auf eine App, die es nicht kennt.
- Bodies reichen bis 25 MB. nginx im Image nimmt 32 MB; erlaube am Proxy mindestens so viel (`client_max_body_size 32m` bei nginx).
- Eine Adresse, die in einer Minute 60 unsignierte Anfragen schickt, bekommt `429`, bevor werkbuch den Body liest. GitHub selbst zählt nie mit.
- werkbuch antwortet sofort mit `202` und arbeitet die Zustellung in der Queue ab; eine Zustellung, die GitHub erneut schickt, zählt einmal.

GitHub hält die letzten Zustellungen der App mit ihren Antworten: **Settings → Developer settings → GitHub Apps → \<App\> → Advanced**. Dort schaust du zuerst, wenn nichts ankommt.

## Fehlersuche

- **„Das GitHub-Konto hat seine App schon“ nach dem Anlegen:** Du warst bei GitHub mit einem Konto angemeldet, das in werkbuch schon seine App hat (oder mit einem anderen als angegeben). GitHub hat die App trotzdem angelegt; werkbuch nennt ihren Slug. Lösche sie bei GitHub unter **Settings → Developer settings → GitHub Apps**, melde dich mit dem richtigen Konto an und verbinde erneut.
- **„GitHub hat beim Anlegen der App nicht geantwortet“:** Auf dem Rückweg von GitHub macht werkbuch aus dem Code, den GitHub schickt, die App und wartet darauf bis zu 30 Sekunden; GitHub beendet eine Anfrage selbst nach 10 Sekunden. Die Meldung kommt, wenn GitHub keine Antwort oder einen Serverfehler geschickt hat, meist, während GitHub Probleme hat (siehe [githubstatus.com](https://www.githubstatus.com)). Der Code gilt nur einmal: Verbinde GitHub gleich noch einmal. Hat GitHub die App trotzdem angelegt, nennt die Meldung sie (`<login> werkbuch` oder den Namen, den du bei GitHub vergeben hast) und verlinkt die Liste der Apps des Kontos, auch als Hinweis auf der GitHub-Seite; lösche sie dort vorher (warst du bei GitHub mit einem anderen Konto angemeldet, liegt die App unter diesem Konto). Hat GitHub die App angelegt, aber unvollständig geantwortet, sagt die Meldung das: Lösche sie bei GitHub und verbinde neu.
- **„Neu einlesen“ nennt ein Konto:** GitHub hat für die App dieses Kontos nicht geantwortet; die anderen Apps sind eingelesen. Prüf die App bei GitHub (ausgesetzt, gelöscht) und lies erneut ein.
- **Ein Repo fehlt in der Liste:** Unter **Repos bei GitHub ändern** hinzufügen, dann **Neu einlesen**.
- **Pull Requests verknüpfen sich nicht:** Der Key gehört zu einem anderen Projekt, steht nur in Code, oder die Zustellung kam nicht an (siehe die letzten Zustellungen).
- **CI wird nicht gesehen:** werkbuch liest Check-Runs, Workflow-Läufe von GitHub Actions und Commit-Status des Head-Commits. Eine CI, die keins der drei setzt, bleibt unsichtbar, und eine fehlende Berechtigung (siehe [Berechtigungen](#berechtigungen)) verbirgt, was sie abdeckt.
- **Der Merge scheitert:** Ein Ruleset verlangt eine Freigabe, und die App steht nicht in seiner Bypass-Liste ([Freigabe verlangt](#freigabe-verlangt)), oder der Basis-Branch ist weitergegangen und der Pull Request hat einen Konflikt (werkbuch startet dann einen Konflikt-Auftrag).
