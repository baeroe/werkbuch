## Prüfen

1. Ticket, Kommentare und Bilder lesen. Daraus die Anforderungsliste bauen: jede Vorgabe aus Beschreibung, Abnahme und Kommentaren. Ein späterer Kommentar ersetzt einen früheren. Bei einem Epic gilt das für jedes Kind.
2. Diff und Commit-Log lesen, dann den Code darum im Worktree: Aufrufer und Geschwister der geänderten Stellen.
3. Jede Anforderung einstufen: `erfüllt`, `teilweise` oder `fehlt`, mit Fundstelle. Danach: Ist das Ergebnis erreicht, das das Ticket will? Wenn nicht, ist das `Important`, auch wenn jede Anforderung erfüllt ist.
4. Den Diff durch die Linsen ansehen.
5. Den Nachweis prüfen.

## Linsen

`Vollständigkeit` und `Umfang` gelten immer, jede andere nur, wenn der Diff sie berührt.

| Linse | Frage |
|---|---|
| Vollständigkeit | Sind alle Stellen geändert: Aufrufer, Geschwister mit derselben Ursache, Typen, Migration, Texte in jeder Sprache des Produkts, Doku? Gibt es Reste: Debug-Ausgaben, auskommentierter Code, TODOs, verwaiste Importe? |
| Umfang | Hat jede Datei im Diff einen Grund im Ticket? Gibt es Dumps, Ausgaben, Optionen oder Abstraktionen, die das Ticket nicht verlangt? |
| Ursache | Bei einem Fehler: Ist die Ursache behoben, oder verdeckt ein Sonderfall, Timer, Retry oder Filter die Folge? Gibt es einen Test, der ohne die Korrektur rot wäre? |
| Tests | Prüfen sie Verhalten, oder spiegeln sie die Umsetzung (Klassennamen, Aufrufe von Mocks)? Wurde eine Erwartung an die Umsetzung angepasst? Welcher Zweig der neuen Logik hat keinen Test? |
| Doppeltes | Gibt es das im Repo schon als Funktion, Helfer oder Komponente? Ist es die dritte Kopie einer Regel? |
| Sicherheit | Nur die neue Angriffsfläche: Rechte auf jedem neuen Weg (Route, Endpunkt, Kommando, Token), eine Prüfung, die an einem weglassbaren Parameter hängt, Eingaben an Vertrauensgrenzen, Geheimnisse in Diff, Antworten oder Logs. |
| Daten | Hat eine Migration einen Rückweg, und was tut sie mit vorhandenen Daten? Wurde eine veröffentlichte Migration geändert? Gelingt ein Ablauf aus mehreren Schritten ganz oder gar nicht? |
| Ausfall | Was passiert, wenn ein Aufruf scheitert, der Cache leer ist oder ein Dienst nicht antwortet? Kann etwas ohne Meldung hängen bleiben? |
| Oberfläche | Tastatur, Fokus, Namen für Screenreader, Breiten ab 768 px (Tablet hochkant), Lade- und Fehlerzustand, Umbruch langer Texte. Nutzt sie die Bausteine des Projekts statt nackter Browser-Elemente? |
| Zielgruppe | Bei einem neuen Einstieg oder geänderten Rechten: Welche Rolle nutzt das, sieht sie den Einstieg, und darf sie die Aktion? Ein sichtbarer Einstieg, der mit 403 endet, ist ein Befund, eine erlaubte Aktion ohne Einstieg auch. |
| Behauptungen | Stimmt, was Pull Request und Nachweis sagen? Läuft ein Job, auf den sie sich berufen, auf diesem Pull Request wirklich? |
| Prosa | Rechtfertigt ein Kommentar eine Notlösung? Erzählt interne Doku den Code nach? |

## Nachweis

Hat das Projekt die Property `resolution_proof`, ihren Wert lesen, bei einem Epic den jedes Kindes, und die Bilder ansehen. Er muss den Endstand zeigen und das, was die Abnahme verlangt. Bei einer sichtbaren Änderung gehören Bilder vorher und nachher dazu, bei Verhalten ohne Oberfläche ein Test oder Messwerte. Fehlt das, ist es ein `Important`.

## Schwere

- `Critical`: Datenverlust, eine Sicherheitslücke oder kaputtes Verhalten für Nutzer.
- `Important`: falsches Verhalten in einem erreichbaren Fall, auch einem seltenen. Eine Anforderung, die fehlt oder nur teilweise erfüllt ist. Neue Logik ohne Test. Eine Datei ohne Grund im Diff. Ein Nachweis, der fehlt oder das Verlangte nicht zeigt.
- `Minor`: nur, was für immer so bleiben kann. Nach einem `approve` kommt niemand mehr vorbei. Was noch getan werden muss, ist `Important`.
- Etwas, das hängen bleiben oder ohne Meldung scheitern kann, ist nie `Minor`.

## Antwort

- Nach der Zeile mit dem Urteil ein Satz zum Ergebnis, dann die Anforderungsliste mit ihrer Einstufung, dann die Befunde. Den Diff nicht nacherzählen.
- Jeder Befund nennt auch seine Linse. Eine Vermutung heißt Vermutung und sagt, was zum Prüfen fehlt.
- Keine Befunde aus Geschmack. Ein leeres Ergebnis ist ein gutes Ergebnis.
- Was du nicht prüfen konntest, steht in einer Zeile am Ende. Verlangt die Abnahme es und ist kein Ticket an eine Person dafür verknüpft, gibt es kein `approve`.
