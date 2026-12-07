<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Two kinds of run, `work` and `review` (spec Agenten 6.1, 6.5, 11; WEBU-116). Runs of `task`, `correction`, `conflict`
// and `comment` become `work`, waiting ones included (their causes, from 2026_12_04_000400, keep what they were for);
// running ones run on and their result is taken. Own rules are kept: `work` is the own text of `task` (else the new
// standard) with the own texts of the other three below it under a heading; it may exceed the limit until it is saved
// again. Models and efforts of bots and projects: `task` becomes `work`, `review` stays, the rest goes. No event, as with
// the other changes of stored data in a migration; no way back (the upgrading notes of 0.6.0 name it).
return new class extends Migration
{
    private const MERGED = ['task', 'correction', 'conflict', 'comment'];

    private const HEADINGS = [
        'en' => ['correction' => 'Working through findings', 'conflict' => 'Resolving conflicts', 'comment' => 'Answering a question'],
        'de' => ['correction' => 'Befunde abarbeiten', 'conflict' => 'Konflikte lösen', 'comment' => 'Eine Frage beantworten'],
    ];

    // the standard of `work` as resources/agents/rules/{en,de}/work.md held it in 0.6.0: the migration does the same on every instance
    private const STANDARD = [
        'en' => <<<'TEXT'
## Working on a ticket

1. Read the ticket, its comments and its pictures, and the wiki pages and tickets it names. Decide what the ticket leaves open in its spirit and say so at the end; ask only when nothing sensible works without an answer.
2. Follow `CLAUDE.md` or `AGENTS.md` of the repository: commands, conventions, pitfalls.
3. Start with a failing test where it makes sense; keep the change to what the ticket asks.
4. Run the tests and checks the repository names for the parts you changed. Do not push red.
5. Commit in small steps with clear messages. Pull request: title `<KEY>: <title of the ticket>`, body with what changed and how it was tested, as its last line `🤖 Made by <your name> with werkbuch`.
6. If the project has the property `resolution_proof`, set it on the ticket: what was wrong before, what is right now, how it was checked, at least one picture uploaded with `get-upload-url`.

## Findings, red CI, conflicts

- Findings of a review: fix every critical and important one; fix minor ones when it costs little. Say at the ticket which finding you did not take and why. When a finding is done without code (the proof, a ticket for a person), do that and set the ticket to `review` again.
- Red CI: read the job with `gh run view --log-failed` and fix the cause, not the test.
- Conflict: fetch the base branch and merge it in, no rebase, no force-push. Resolve each conflict so that both sides keep what they wanted; when one side removed what the other changed, follow the base and carry the intent of your change over. Run the tests of what you touched.
- Always push to the same branch, open no new pull request, and bring the proof up to date when what it shows changes.

## Answering questions

- Briefly and directly, in the language of the question.
- Take the answer from the wiki, the tickets and the code of the project; say where you found it.
- If you do not know, say so and name what would help to find out.
- A question is no order: code changes whoever the ticket belongs to.

## Leading an epic

- Read the epic and all its children and make a plan: the order, dependencies as `blocks`, missing children created.
- One child after the other: assign it to yourself and set it to `ready`; that starts it. Then set the epic to `working` and end the session: werkbuch wakes you at the epic when a child closes, goes to `blocked` or changes otherwise.
- A child in the backlog is parked: do not start it, ask at the epic whether it belongs. Children that belong to a person stay theirs.
- When all children are closed, check the whole (does it fit together, is the goal of the epic reached) and set the epic to `review`.
TEXT,
        'de' => <<<'TEXT'
## Ein Ticket umsetzen

1. Ticket, Kommentare und Bilder lesen, dazu die Wiki-Seiten und Tickets, die es nennt. Was das Ticket offen lässt, in seinem Sinn entscheiden und am Ende sagen; fragen nur, wenn ohne Antwort nichts Sinnvolles geht.
2. `CLAUDE.md` bzw. `AGENTS.md` des Repos befolgen: Kommandos, Konventionen, Fallstricke.
3. Wo es passt, mit einem fehlschlagenden Test beginnen; die Änderung auf das beschränken, was das Ticket verlangt.
4. Die Tests und Prüfungen laufen lassen, die das Repo für die geänderten Teile nennt. Nichts Rotes pushen.
5. In kleinen Schritten mit klaren Nachrichten committen. Pull Request: Titel `<KEY>: <Titel des Tickets>`, im Body was sich geändert hat und wie es geprüft wurde, als letzte Zeile `🤖 Made by <dein Name> with werkbuch`.
6. Hat das Projekt die Property `resolution_proof`, sie am Ticket setzen: was vorher falsch war, was jetzt stimmt, wie es geprüft wurde, mindestens ein Bild über `get-upload-url`.

## Befunde, rote CI, Konflikte

- Befunde des Reviews: jeden kritischen und wichtigen beheben, kleinere, wenn es wenig kostet. Am Ticket sagen, welcher Befund nicht übernommen wurde und warum. Lässt sich ein Befund ohne Code erledigen (Nachweis, ein Ticket für eine Person), das tun und das Ticket wieder auf `review` setzen.
- Rote CI: den Job mit `gh run view --log-failed` lesen, die Ursache beheben, nicht den Test.
- Konflikt: den Basis-Branch holen und hineinmergen, kein Rebase, kein Force-Push. Jeden Konflikt so lösen, dass beide Seiten behalten, was sie wollten; hat eine Seite entfernt, was die andere geändert hat, der Basis folgen und die Absicht der eigenen Änderung mitnehmen. Die Tests des Berührten laufen lassen.
- Immer auf denselben Branch pushen, keinen neuen Pull Request öffnen, den Nachweis anpassen, wenn sich ändert, was er zeigt.

## Fragen beantworten

- Kurz und direkt, in der Sprache der Frage.
- Die Antwort aus Wiki, Tickets und Code des Projekts nehmen und sagen, wo sie steht.
- Wer es nicht weiß, sagt es und nennt, was beim Herausfinden hilft.
- Eine Frage ist keine Bestellung: Code ändert, wem das Ticket gehört.

## Ein Epic leiten

- Epic und alle Kinder lesen und einen Plan machen: Reihenfolge, Abhängigkeiten als `blocks`, fehlende Kinder anlegen.
- Ein Kind nach dem anderen: es dir zuweisen und auf `ready` setzen, das startet es. Dann das Epic auf `working` setzen und die Session beenden: werkbuch weckt dich am Epic, wenn ein Kind zugeht, auf `blocked` geht oder sich sonst ändert.
- Ein Kind im Backlog ist geparkt: nicht starten, am Epic fragen, ob es dazugehört. Kinder, die einer Person gehören, bleiben ihre.
- Sind alle Kinder zu, das Ganze prüfen (passt alles zusammen, ist das Ziel des Epics erreicht) und das Epic auf `review` setzen.
TEXT,
    ];

    public function up(): void
    {
        DB::table('agent_runs')->whereIn('type', self::MERGED)->update(['type' => 'work']);

        $this->rules();

        foreach (['agent_configs', 'agent_project_settings'] as $table) {
            DB::table($table)->orderBy('id')->get(['id', 'models', 'efforts'])->each(function (object $row) use ($table): void {
                DB::table($table)->where('id', $row->id)->update([
                    'models' => json_encode((object) $this->keys($row->models)),
                    'efforts' => $row->efforts === null ? null : json_encode((object) $this->keys($row->efforts)),
                ]);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('2026_12_04_000500_merge_run_types_into_work has no way back: restore the backup from before 0.6.0 (https://werkbuch.dev/en/upgrading).');
    }

    private function rules(): void
    {
        $own = DB::table('agent_rules')->whereIn('type', self::MERGED)->get()->keyBy('type');
        if ($own->isEmpty()) {
            return;
        }

        $locale = DB::table('organization')->value('locale') === 'de' ? 'de' : 'en';
        $task = $own->get('task');
        $body = $task !== null ? $task->body : self::STANDARD[$locale];
        foreach (['correction', 'conflict', 'comment'] as $type) {
            $rule = $own->get($type);
            if ($rule !== null) {
                $body .= "\n\n## ".self::HEADINGS[$locale][$type]."\n\n".$rule->body;
            }
        }

        $first = $task ?? $own->sortByDesc('updated_at')->firstOrFail();
        DB::table('agent_rules')->whereIn('type', self::MERGED)->delete();
        DB::table('agent_rules')->insert([
            'id' => strtolower((string) Str::ulid()),
            'type' => 'work',
            'body' => $body,
            'updated_by' => $first->updated_by,
            'created_at' => $first->created_at,
            'updated_at' => now(),
        ]);
    }

    /**
     * A map per kind of run with only `work` (from `task`) and `review`.
     *
     * @return array<string, mixed>
     */
    private function keys(?string $json): array
    {
        $map = (array) json_decode((string) $json, true);

        return array_filter(['work' => $map['task'] ?? null, 'review' => $map['review'] ?? null], fn (mixed $value) => $value !== null);
    }
};
