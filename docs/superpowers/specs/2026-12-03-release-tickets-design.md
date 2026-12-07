# Release-Tickets: Design

Stand 2026-12-03, von Rafael freigegeben. *(Rafael)* heißt: von Rafael entschieden. *(Claude)* heißt: Vorschlag von Claude, mit der Freigabe bestätigt.

## 1. Warum

Rafael will sehen, was noch nicht deployt ist und was noch zu releasen ist. „Done“ heißt in werkbuch gemergt, nicht released. Heute stellt jemand die Liste von Hand zusammen (WEBU-84: `git log v0.4.0..origin/main`). werkbuch ist ein generisches Tool, darum muss es zu Projekten mit Tags und zu Projekten mit zwei Branches passen.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**
- Je Projekt einschaltbar, standardmäßig aus *(Rafael)*.
- Zwei Arten: Tag-Releases oder Branch-Releases (`main` ↔ `develop`) *(Rafael)*.
- Ein offenes Release-Ticket je Projekt listet alle Tickets, die noch nicht released sind *(Rafael)*.
- Nach dem Release bleibt das Ticket als Nachweis, was darin war.
- Agenten nennen den Key in jedem Commit, festgelegt im Contract *(Rafael)*.

**Nicht-Ziele** *(Claude)*: Release-Notizen, Tag oder GitHub-Release erzeugen, Deploys auslösen, Git-Hooks, Pflicht-Check am PR, andere Hoster als GitHub, rückwirkende Tickets für frühere Releases, eine eigene Release-Seite, die Prüfung, ob ein Deploy gelungen ist (released heißt: Tag gesetzt bzw. im Release-Branch).

**Später, eigenes Design** *(Rafael)*: Releases durch einen Bot (Version bestimmen, Tag setzen) und lockerere Grenzen für Agenten (Status setzen, Items anlegen). Bis dahin setzt ein Mensch den Tag bzw. merged in den Release-Branch.

**Anti-Ziele**
- Eine Liste, der man nicht trauen kann. Kann werkbuch GitHub nicht vollständig lesen, ändert es nichts und zeigt den Fehler.
- Lärm: das Pflegen der Liste füllt weder Inbox noch Postfach.

## 3. Ansätze

- **A: Git vergleichen. Gewählt** *(Rafael)*. Bei jedem passenden Push fragt werkbuch GitHub nach den Commits zwischen dem letzten Release und dem Basis-Branch. Eine Logik für beide Arten, erfasst Commits ohne PR, ein Tag auf einem älteren Commit stimmt, Verpasstes holt der nächste Push nach. Braucht echte Merges im Branch-Modus.
- **B: Selbst Buch führen.** Ein gemergter PR trägt sein Ticket ein, Tag oder Merge schließt die Liste. Keine GitHub-Abfragen, Squash ist egal. Verworfen: direkte Commits fehlen, ein Tag auf einem älteren Commit schließt zu viel ab, alles vor dem Einschalten ist unsichtbar.

Beide nutzen die vorhandene Erkennung von Keys (`LinkKeywords`) und die PR-Verknüpfung (`work_item_links`, WEBU-25).

## 4. Das Release-Ticket

```
WEBU-100  Nächstes Release               [Label Release]  In Progress
relates:  WEBU-94  Aufträge ohne Code    Done
          WEBU-95  Agenten steuern       Done
          WEBU-98  Startstatus           In Review   (gemergt, nicht fertig)
```

### 4.1 Kennzeichnung: Label „Release“ *(Claude, nach Rafaels Rückfrage)*

- Das Ticket hat den **Standard-Typ des Projekts** (`default_type_id`, jedes Projekt hat einen) und das Label „Release“. Kein neuer Typ: Task, Bug und Epic liefert werkbuch schon mit.
- Das Einschalten nimmt das Label dieses Namens oder legt es an und merkt sich seine ID. Es lässt sich also umbenennen. Ist es gelöscht, entstehen Tickets ohne Label, bis jemand die Einstellung neu speichert.
- Das Label dient Menschen: in Views filtern, erkennen, Modell und Effort für Agenten. werkbuch selbst findet Release-Tickets nur über seine eigenen Daten, nie über Label oder Titel.
- Verworfen: ein mitgelieferter Typ. Er brächte nur Symbol und Agenten-Hinweise und griffe in Katalog und Projekte ein.

### 4.2 Inhalt: Relation „relates“ *(Rafael)*

- Die vorhandene Relation, kein neuer Relationstyp, keine Kinder (der Eltern-Platz gehört dem Epic). Ein Ticket kann in mehreren Releases stehen.
- werkbuch merkt sich je Release-Ticket, welche Relationen es selbst angelegt hat, und entfernt nur diese. Relationen von Hand oder aus `link_references` bleiben; besteht schon eine, kommt keine zweite dazu. Entfernt jemand eine von werkbuch, legt der nächste Abgleich sie wieder an.
- Der Status der enthaltenen Tickets bleibt unberührt.

### 4.3 Lebenslauf

- **Anlegen:** sobald es etwas Unveröffentlichtes gibt und kein offenes Ticket existiert. Titel „Nächstes Release“ in der Sprache der Organisation, Status der erste der Kategorie Started, sonst der Startstatus, zugewiesen der Lead-Person des Projekts (kann sie keine Arbeit nehmen, etwa weil ihr Konto deaktiviert ist: niemandem). Das gilt für jedes Ticket, das werkbuch anlegt, auch das für den Rest und eins, das gleich abgeschlossen wird *(Rafael, 2026-12-07, WEBU-172)*.
- **Release:** das offene Ticket enthält danach genau, was released wurde, heißt „Release v0.5.0“ (Tag-Modus) oder „Release 2026-12-03“ (Branch-Modus, Datum der Organisation) und geht in den Status des Agenten-Schritts `merged`, sonst den ersten der Kategorie Completed. Bleibt etwas übrig, entsteht dafür sofort ein neues Ticket.
- **Release ohne offenes Ticket** (verpasste Zustellung): ein Ticket wird angelegt und gleich abgeschlossen, wenn das Release Tickets enthält.
- **Release ohne Tickets:** kein Ticket, nur der Stand rückt weiter.
- **PR am offenen Release-Ticket** (etwa Version und Notizen vorbereiten, auch von einem Agenten): sein Merge setzt dieses Ticket nicht auf den Schritt `merged`. Es schließt erst mit dem Release *(Claude)*.
- **Von Hand geschlossen, archiviert oder gelöscht:** werkbuch lässt es so. Die nächste Aktualisierung legt ein neues an, falls noch etwas offen ist.
- Umbenennen, Beschreibung, Kommentare und Assignee sind frei: zugewiesen wird nur beim Anlegen, ein geänderter oder entfernter Assignee bleibt, ein Wechsel der Lead-Person trifft erst das nächste neue Ticket. Beim Release setzt werkbuch den Titel neu.
- Statuswechsel gelten wie bei der PR-Verknüpfung mit Übergangsprüfung. Verbietet der Workflow den Wechsel, bleibt der Status, und der Standard-Bot kommentiert den Grund. Das Ticket gilt trotzdem als abgeschlossen: der Verweis am Projekt-Repo wird frei.

## 5. Was released ist

### 5.1 Einstellungen am Repo des Projekts

| Feld | Werte |
|---|---|
| Release-Tickets | aus (Standard), Tags, Branches |
| Tag-Muster (nur Tags) | eins bis zehn, Standard `v{major}.{minor}.{patch}` und `v{major}.{minor}.{patch}-rc.{n}` |
| Release-Branch (nur Branches) | Pflicht, ungleich Basis-Branch |

Der Basis-Branch ist der vorhandene: bei Tags etwa `main`, bei Branches etwa `develop`. Recht wie beim Repo (`ProjectPolicy::manageRepository`). Ohne verknüpftes Repo gibt es die Einstellung nicht. Wechselt das Repo, stehen Release-Tickets auf „aus“ *(Claude)*. Trennen des Repos oder Ausschalten lässt vorhandene Tickets stehen und gibt den Verweis frei.

**Tag-Muster** *(Rafael: Platzhalter, mehrere; Namen Claude)*: fester Text mit den Platzhaltern `{major}`, `{minor}`, `{patch}`, `{year}`, `{month}`, `{day}`, `{n}` (laufende Nummer), mindestens einer. Jeder steht für Ziffern, `{year}` für vier. Ein Tag zählt, wenn er ganz auf ein Muster passt. Ausgeschriebene Namen, weil `M` und `m` sonst Major, Minor oder Monat sein könnten. Beispiel für Datums-Releases: `v{year}.{month}.{day}` und `v{year}.{month}.{day}.{n}`.

Ändert sich bei eingeschalteten Release-Tickets die Art, das Muster, der Release-Branch oder der Basis-Branch, ist das nie ein Release: werkbuch übernimmt den neuen Stand wie beim Einschalten (5.2), behält das offene Ticket und gleicht es neu ab *(Claude)*.

### 5.2 Ein Stand, eine Logik

werkbuch merkt sich je Projekt-Repo den **letzten released Commit** (`released_sha`) und seinen Namen.

- **Stand N ermitteln**
  - Tags: der höchste passende Tag nach Versionsvergleich (`version_compare`), als Commit (ein annotierter Tag wird aufgelöst). Verglichen wird der Tag ab dem ersten Platzhalter seines Musters, also steht `0.5.0-rc.1` vor `0.5.0` und `2026.12.01` vor `2026.12.01.2`. Vorabversionen zählen, sobald ein Muster sie nennt *(Rafael)*: jeder rc ist ein eigenes Release, und das endgültige enthält nur, was seit dem letzten rc kam. Kam nichts mit Ticket, gibt es dafür kein eigenes Release-Ticket. Verpasste Tags dazwischen gehen im höchsten auf. Ein kleinerer Tag als der letzte (Backport) ändert nichts.
  - Branches: der Kopf des Release-Branches.
- **Ist N neu:** enthalten sind die Tickets aus `released_sha...N`. Ablauf nach 4.3, danach wird `released_sha` = N.
- **Offen** sind immer die Tickets aus `N...Basis-Branch`.

**Letzter Tag gelöscht oder versetzt** *(Claude)*: Identisch ist ein Tag-Release über seinen Namen.
- Löschen allein ändert nichts: das Ticket bleibt geschlossen, der Stand bleibt.
- Derselbe Name auf einem anderen Commit (üblich nach einem gescheiterten Release-Build) ist dasselbe Release: das geschlossene Ticket „Release v0.5.0“ wird neu abgeglichen, mit den Tickets vom Stand davor bis zum neuen Commit, und das offene ebenso. Kein zweites Ticket. werkbuch merkt sich dafür den Stand davor und das zuletzt abgeschlossene Ticket.

Beim Einschalten wird der aktuelle Stand übernommen, ohne Ticket für das Vergangene. Was seitdem auf dem Basis-Branch liegt, erscheint sofort. Gibt es im Tag-Modus noch keinen passenden Tag, gilt der Kopf des Basis-Branches beim Einschalten als Anfang.

### 5.3 Vom Commit zum Ticket

- Keys aus der ganzen Commit-Nachricht über `LinkKeywords` (Projekt-Kennung und frühere, `skip` zählt nicht).
- Dazu die Tickets, die mit dem PR der Nachricht verknüpft sind: `(#141)` am Ende der ersten Zeile oder `Merge pull request #9` *(Claude: immer zusätzlich, nicht nur ohne Key; ein Squash-PR kann drei Tickets schließen und nur eines im Titel nennen)*.
- Ist das der PR eines Epics mit eigenem Branch (WEBU-71), dazu die Kinder, deren Strang in diesen Branch gemergt ist (`agent_threads.parent_thread_id`). So fehlt beim Squash kein Kind, auch wenn die Nachricht nur das Epic nennt.
- Nur Items desselben Projekts, die es gibt. Keine Release-Tickets, auch nicht das offene selbst. Archivierte zählen mit.
- Ein Commit ohne Key und ohne verknüpften PR erscheint nirgends.

### 5.4 Wann

Nach jedem Push, der zählt (Basis-Branch, Release-Branch, passender Tag, auch dessen Löschen), und nach dem Speichern der Einstellungen, in einem Job je Projekt, nie zwei zugleich. Das `push`-Ereignis trägt auch Tags, die GitHub-App braucht keine neuen Rechte oder Ereignisse. GitHub schickt keines, wenn mehr als drei Tags auf einmal kommen; das holt der nächste Push nach. Archivierte Projekte und solche in Löschung werden übergangen.

### 5.5 Fehler

Antwortet GitHub nicht, unvollständig oder kennt es `released_sha` nicht mehr, ändert werkbuch nichts. Der Job versucht es erneut. Danach zeigen die Projekteinstellungen den Grund und die Zeit der letzten gelungenen Aktualisierung. Aus- und wieder Einschalten beginnt neu beim aktuellen Stand. Derselbe Weg gilt, wenn das Ticket nicht angelegt werden kann (etwa wegen eines Pflichtfelds am Standard-Typ).

### 5.6 Bekannte Grenzen

- `develop` per Squash oder Rebase nach `main`: die alten Commits bleiben offen. Die Doku und ein Hinweis am Feld sagen: Branch-Modus braucht echte Merges.
- Ein Cherry-Pick hat einen anderen Commit: sein Ticket steht im Release und bleibt offen gelistet, bis der Basis-Branch released ist.
- Ein gelöschter Tag, dem kein neuer folgt, nimmt sein Release nicht zurück.
- Mehrere unabhängige Versionsstränge in einem Repo (`app-v…` und `api-v…`) sind ein Strang.
- Ein Revert nennt den Key und zählt das Ticket mit.
- Ein Key, den eine Nachricht nur beiläufig erwähnt, zählt mit.

## 6. Contract der Agenten

Für `task`, `correction` und `conflict`, englisch und deutsch, immer (unabhängig von der Einstellung) *(Claude)*: Jede Commit-Nachricht nennt in der ersten Zeile den Key des Items, an dem der Agent arbeitet. Bei einem Epic ist das der Key des Kindes. Die Form (Conventional Commits, Key vorn oder hinten) bestimmt das Repo. Menschen erreicht die Regel nicht, für sie gilt weiter die PR-Verknüpfung.

## 7. Oberfläche und Schnittstellen

- Projekteinstellungen, beim Repo: Auswahl aus/Tags/Branches, das passende Feld, letzte Aktualisierung bzw. Fehler, Link zum offenen Ticket. `DESIGN.md` gilt.
- Das Ticket selbst nutzt die vorhandene Item-Seite. Keine neue Ansicht.
- REST und MCP: die Felder kommen zu `GET`/`PUT projects/{project}/repository` und den MCP-Aktionen `get-repository`/`set-repository`. Nicht gesendete Felder behalten ihren Wert, damit bestehende Aufrufer nichts ausschalten.
- Änderungen am Ticket laufen als Automatisierung mit eigenem Grund, in der History als „Release“ sichtbar, ohne Inbox und Mail (wie Auto-Close, `meta.quiet`). Live-Updates und Webhooks wie sonst.
- Die Einstellung ist eine des Projekts, keine der fünf Automatisierungen der Organisation (seit WEBU-73), weil sie am Repo hängt.

## 8. Abnahme

1. Tag-Modus: zwei PRs mergen → ein Ticket mit beiden. Tag auf dem ersten → Ticket „Release v…“ mit dem ersten geschlossen, neues Ticket mit dem zweiten.
2. Branch-Modus: dasselbe mit `develop` → `main` per Merge-Commit. Ein Hotfix direkt auf `main` schließt nur sich ab.
3. `v0.5.0-rc.1` schließt ab, was bis dahin gemergt ist, `v0.5.0` den Rest. Ohne rc-Muster zählt der rc nicht. `v0.5.0` gelöscht und auf einen späteren Commit gesetzt: ein Ticket, ergänzt. Muster geändert: kein Release, das offene Ticket bleibt.
4. Commit ohne PR mit Key erscheint. PR ohne Key im Commit erscheint über die Verknüpfung. Ein per Squash gemergtes Epic bringt seine Kinder mit.
5. GitHub fällt aus: keine Änderung, Fehler in den Einstellungen, der nächste Push heilt.
6. Dieselbe Zustellung zweimal oder zwei Pushes zugleich: kein doppeltes Ticket.
7. Ein gemergter PR, der das Release-Ticket nennt, schließt es nicht. Eine Relation von Hand bleibt.
8. Niemand bekommt davon eine Benachrichtigung.
9. Die üblichen Tore des Repos: 100 % Abdeckung, OpenAPI-Vertrag, MCP-Parität, a11y-Eintrag, Doku en/de, Screenshots bei sichtbarer Änderung.

## 9. Dem Umsetzenden überlassen

Namen der Spalten, Actions und Schlüssel, Farbe des Labels, wo die Release-Daten liegen (eigene Tabelle oder Spalten), Sperren (Reihenfolge Organisation → Projekt → Items; GitHub wird vor der Sperre gefragt), Wiederholungen des Jobs, Aufteilung in PRs, Fehlertexte. Entscheidungen als neue Rulings nachtragen, die Änderung in der Haupt-Spec unter „Änderungen vom …“.
