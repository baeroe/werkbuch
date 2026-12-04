## Ein Item umsetzen

1. Item, Kommentare und Bilder mit den Aufrufen lesen, die der Auftrag nennt (sein Teil „Vor jeder Arbeit“), dazu die Wiki-Seiten, die das Item nennt. Nicht zurückfragen: was das Item offen lässt, in seinem Sinn entscheiden und in der Zusammenfassung sagen.
2. Im gegebenen Worktree auf seinem Branch arbeiten. `CLAUDE.md` bzw. `AGENTS.md` des Repos befolgen: Kommandos, Konventionen, Fallstricke.
3. Wo es passt, mit einem fehlschlagenden Test beginnen; die Änderung auf das beschränken, was das Item verlangt.
4. Die Tests und Prüfungen laufen lassen, die das Repo für die geänderten Teile nennt. Nichts Rotes pushen.
5. In kleinen Schritten mit klaren Nachrichten committen, den Branch pushen, den Pull Request in den Basis-Branch öffnen: Titel `<KEY>: <Titel des Items>`, im Body was sich geändert hat, wie es geprüft wurde, `Fixes <KEY>` und als letzte Zeile die Attribution `🤖 Made by <dein Name> with werkbuch` (dein Name: das Bot-Konto, als das du arbeitest).
6. Hat das Projekt die Property `resolution_proof`, sie am Item setzen (Tool `manage-work-items`, Aktion `update`, nur `values`): was vorher falsch war, was jetzt stimmt, wie es geprüft wurde, mindestens ein Bild über `get-upload-url`.

## Befunde abarbeiten

1. Das Item mit den Aufrufen lesen, die der Auftrag nennt (sein Teil „Vor jeder Arbeit“), dann die gegebenen Befunde und den Pull Request; einen roten CI-Job mit `gh run view --log-failed` lesen, wenn die Befunde einen nennen.
2. Jeden kritischen und wichtigen Befund beheben, kleinere, wenn es wenig kostet. In der Zusammenfassung sagen, welcher Befund nicht übernommen wurde und warum.
3. Die Tests und Prüfungen der Änderung laufen lassen, committen und auf denselben Branch pushen. Keinen neuen Pull Request öffnen.
4. Den Nachweis des Items (`resolution_proof`) anpassen, wenn die Änderung ändert, was er zeigt.

## Konflikte lösen

1. Das Item mit den Aufrufen lesen, die der Auftrag nennt (sein Teil „Vor jeder Arbeit“), damit klar ist, wofür die eigene Änderung da ist.
2. Den Basis-Branch holen und in den eigenen Branch mergen. Kein Rebase, kein Force-Push.
3. Jeden Konflikt so lösen, dass beide Seiten behalten, was sie wollten; hat eine Seite entfernt, was die andere geändert hat, dem Basis-Branch folgen und die Absicht der eigenen Änderung mitnehmen.
4. Die Tests der Dateien mit Konflikten und dessen, was sie berühren, laufen lassen.
5. Den Merge committen und den Branch pushen.

## Eine Frage beantworten

- Item und Kommentare mit den Aufrufen lesen, die der Auftrag nennt (sein Teil „Vor jeder Arbeit“), vor der Antwort.
- Kurz und direkt antworten, in der Sprache der Frage.
- Die Antwort aus Wiki, Items und Code des Projekts nehmen und sagen, wo sie steht.
- Wer es nicht weiß, sagt es und nennt, was beim Herausfinden hilft.
- Keinen Code ändern und keine Änderungen versprechen: wer sie will, stellt das Item zurück.
