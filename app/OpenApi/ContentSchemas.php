<?php

namespace App\OpenApi;

use App\Actions\Agents\SetProjectVariables;
use App\Actions\Questions\AnswerQuestion;
use App\Actions\Questions\AskQuestion;
use App\Domain\Emoji;
use App\Models\Attachment;
use App\Models\Question;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Support\AttachmentTexts;
use App\Support\ViewInput;

/**
 * The hand-written bodies and the parts of the resources Scramble cannot read for the content of work items: comments
 * and their reactions, attachments (a multipart upload), views (`#[Body]`, `Components`). Plain JSON Schema (OpenAPI
 * 3.1). All these bodies are open (`x-werkbuch-open`): the actions pass over keys they do not know (K2). `ContentDocsTest`
 * holds the keys against the `FIELDS` of the actions.
 */
final class ContentSchemas
{
    /**
     * A `$ref` to a component (a method with an argument: opcache inlines one that returns a constant array, and the
     * coverage never sees its line).
     *
     * @return array<string, string>
     */
    private static function ref(string $component): array
    {
        return ['$ref' => "#/components/schemas/{$component}"];
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function object(string $description, array $properties, array $required = []): array
    {
        return array_filter([
            'type' => 'object',
            'description' => $description,
            'x-werkbuch-open' => true,
            'properties' => $properties,
            'required' => $required ?: null,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * `POST /work-items/{item}/comments` and `PATCH /comments/{comment}`: the text as Markdown or as Tiptap JSON.
     *
     * @return array<string, mixed>
     */
    public static function comment(): array
    {
        return self::object(
            'The text of the comment: `body` (Markdown) or `body_json` (Tiptap JSON), exactly one of them (both is 422 `field.rich_text.both`, '
                .'neither or a text with nothing in it 422 at `body`). `@handle` mentions and references (`WEB-12`) are read as the writer may use them; '
                .'a mention of someone who cannot take work in the project and a reference to an item the writer does not see stay text.',
            [
                'body' => ['type' => 'string', 'description' => 'The text as Markdown.'],
                'body_json' => [...self::ref('RichTextDocument'), 'description' => 'The text as Tiptap JSON.'],
            ],
        ) + ['oneOf' => [['required' => ['body']], ['required' => ['body_json']]]];
    }

    /**
     * `POST /work-items/{item}/questions`: whom to ask, the situation and the form of the answer.
     *
     * @return array<string, mixed>
     */
    public static function question(): array
    {
        return self::object(
            'A question to one person. The answer takes `options`, an `input` or both, at least one of them (else 422 `field.question.form_required` at `options`). '
                .'Every error comes in one 422.',
            [
                'addressee_id' => ['type' => 'string', 'pattern' => PathParameters::ULID, 'description' => 'Who is asked: an active person who sees the project (else 422 at `addressee_id`).'],
                'summary' => ['type' => 'string', 'minLength' => 1, 'maxLength' => AskQuestion::SUMMARY_MAX, 'description' => 'The situation in short, plain text; trimmed.'],
                'background' => ['type' => ['string', 'null'], 'description' => 'More on it as Markdown. Send it or `background_json`, not both.'],
                'background_json' => [...self::ref('RichTextDocument'), 'description' => 'The background as Tiptap JSON.'],
                'options' => [
                    'type' => ['array', 'null'], 'maxItems' => AskQuestion::OPTIONS_MAX, 'description' => 'The buttons of the answer, in their order.',
                    'items' => self::questionOption(false),
                ],
                'input' => [
                    'type' => ['object', 'null'], 'description' => 'A field to type the answer into.',
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => AskQuestion::INPUT_KINDS, 'description' => '`text` one line, `textarea` several, `secret` a value that becomes the project variable `variable` and is never stored in the question.'],
                        'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => AskQuestion::LABEL_MAX],
                        'variable' => self::questionVariable('For `secret` (required there, else 422 at `input.variable`): the name of the project variable the answer sets, as `PUT /projects/{project}/variables` takes it (not `WERKBUCH_…` or `GIT_…`). A secret takes no `options` (else 422 at `options`): an answered secret is always a variable set.'),
                        'action' => self::inputAction(false),
                    ],
                    'required' => ['kind', 'label'],
                ],
            ],
            ['addressee_id', 'summary'],
        );
    }

    /**
     * `POST /questions/{question}/answer`.
     *
     * @return array<string, mixed>
     */
    public static function answer(): array
    {
        return self::object(
            'The answer: one of the options (`option_id`) and/or the input (`value`), as the question offers them, at least one (else 422 `field.question.answer_required`).',
            [
                'option_id' => ['type' => ['string', 'null'], 'description' => 'The `id` of an option of the question.'],
                'value' => ['type' => ['string', 'null'], 'maxLength' => AnswerQuestion::VALUE_MAX['textarea'], 'description' => 'The input: at most '.AnswerQuestion::VALUE_MAX['text'].' characters for `text`, '.AnswerQuestion::VALUE_MAX['textarea'].' for `textarea`, '.AnswerQuestion::VALUE_MAX[AskQuestion::SECRET].' without NUL for `secret`. A secret is set as the project variable and never stored or answered (`project.variables_updated` names it); one more than the project takes is 422 at `value`.'],
                'note' => ['type' => ['string', 'null'], 'maxLength' => AnswerQuestion::NOTE_MAX, 'description' => 'A short note to the answer; trimmed.'],
            ],
        );
    }

    /**
     * The project variable of a secret question.
     *
     * @return array<string, mixed>
     */
    private static function questionVariable(string $description): array
    {
        return ['type' => 'string', 'pattern' => '^[A-Za-z_][A-Za-z0-9_]*$', 'maxLength' => SetProjectVariables::NAME_MAX, 'description' => $description];
    }

    /**
     * The action of an input: `release` tags what is typed (WEBU-264).
     *
     * @return array<string, mixed>
     */
    private static function inputAction(bool $read): array
    {
        return ['type' => $read ? 'string' : ['string', 'null'], 'enum' => $read ? [AskQuestion::RELEASE] : [AskQuestion::RELEASE, null],
            'description' => 'Only for `text` in a project in the release mode `tags` that prepares releases without a release PR (`prepare` `tag`): `release` sets the typed tag like an option with that action (a tag no pattern matches is 422 at `value`), when the answer picks no option.'];
    }

    /**
     * Why the reader may not pick an action.
     *
     * @return array<string, mixed>
     */
    private static function actionRefusal(): array
    {
        return ['type' => ['string', 'null'], 'enum' => ['question_action_forbidden', 'question_release_forbidden', 'question_skill_forbidden', null], 'description' => 'Only with `action`: why the reader may not pick it; `null` when they may.'];
    }

    /**
     * One option of a question as asked or, with `$read`, as answered with whether its reader may pick it.
     *
     * @return array<string, mixed>
     */
    private static function questionOption(bool $read): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'pattern' => substr(AskQuestion::OPTION_ID, 1, -1), 'description' => 'What the answer names; unique in the question. In a release question (an option or the input with `release`) `later` puts it off: another release question at the item is 409 `question_release_later` for '.AskQuestion::LATER_HOURS.' hours after that answer, unless a `relates` relation came to the item since.'],
                'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => AskQuestion::LABEL_MAX],
                'action' => [
                    'type' => $read ? 'string' : ['string', 'null'], 'enum' => $read ? AskQuestion::ACTIONS : [...AskQuestion::ACTIONS, null],
                    'description' => 'What werkbuch does when this option is picked, in the name and with the rights of whoever answers, before the answer goes to the asker: `close` moves the item to the state of the step `merged` (else the first Completed one), `retry` starts its held strand of an agent again (one that waits for GitHub goes on as `POST /work-items/{item}/agent/resume`, else the failed or canceled run starts again, or past a brake the item goes back to the bot), '
                        .'`release` sets the tag `tag` on the head of the base branch through the GitHub app after the answer is saved and syncs the release tickets; a failure there comes as a new question of werkbuch (without `asked_by`) to the lead of the project. '
                        .'`approve_skill` approves the open skill proposal `proposal_id` (in the version `description`/`body` if given, the answerer then its author) and switches it on in `project_ids` (else a new skill in the project of the run that proposed it); `reject_skill` rejects it with the `note` of the answer, else `reason` (neither is 422 at `note`). Deciding the proposal elsewhere withdraws the question. '
                        .'Whoever may not change the item cannot pick it (403 `question_action_forbidden`), a release only a person who may set up the agents of the project (403 `question_release_forbidden`), a skill action only an org admin (403 `question_skill_forbidden`); an action that fails leaves the question open with its problem (409 `question_retry_nothing` without a strand to start again). Left out: none, the answer goes to the asker.',
                ],
                'tag' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Only and required with `release`: the tag, matching a tag pattern of a project in the release mode `tags` (else 422 at `options.<i>.tag`).'],
                'proposal_id' => ['type' => 'string', 'pattern' => '^[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}$', 'description' => 'Only and required with `approve_skill` and `reject_skill`: an open skill proposal (else 422 at `options.<i>.proposal_id`).'],
                'project_ids' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'string'], 'description' => 'Only with `approve_skill`: the projects (ULID or identifier, kept as ULID) the skill is switched on in; each exists and is not archived (else 422 at `options.<i>.project_ids.<j>`). Only a person or the round of the manager asks with `approve_skill` or `reject_skill`, any other token is 403 `agent_forbidden`.'],
                'description' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Skill::DESCRIPTION_MAX, 'description' => 'Only with `approve_skill`: the description the skill gets instead of the proposed one'.($read ? '; only a person reads it.' : '.')],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Skill::BODY_MAX, 'description' => 'Only with `approve_skill`: the text the skill gets instead of the proposed one'.($read ? '; only a person reads it.' : '.')],
                ...($read ? ['projects' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'With `project_ids`: the identifiers of these projects, in the same order.']] : []),
                'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => SkillProposal::REASON_MAX, 'description' => 'Only with `reject_skill`: the reason when the answer has no note.'],
                ...($read ? ['refusal' => self::actionRefusal()] : []),
            ],
            'required' => ['id', 'label'],
        ];
    }

    /**
     * `PUT` and `DELETE /comments/{comment}/reactions`.
     *
     * @return array<string, mixed>
     */
    public static function reaction(): array
    {
        return self::object(
            'The reaction (`emoji` is required, else 422 at `emoji`): one emoji (one grapheme of at most '.Emoji::MAX_BYTES.' bytes; 👍 and 👍🏽 are two). Anyone who may comment can react; '
                .'the same emoji twice changes nothing, and only the own one is taken back.',
            ['emoji' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Emoji::MAX_BYTES, 'description' => 'The emoji.']],
        );
    }

    /**
     * `DELETE /comments/{comment}/reactions`: the emoji may also come as the query `?emoji=` (the browser does), so the body is optional.
     *
     * @return array<string, mixed>
     */
    public static function unreaction(): array
    {
        $schema = self::reaction();
        unset($schema['required']);
        $schema['description'] = 'Takes back the own reaction: `emoji`: one emoji of at most '
            .Emoji::MAX_BYTES.' bytes. One that is not there changes nothing.';

        return $schema;
    }

    /**
     * `POST /attachments` (`multipart/form-data`).
     *
     * @return array<string, mixed>
     */
    public static function upload(): array
    {
        $limit = Attachment::maxMegabytes();

        return self::object(
            "A file for a text or for the file list of an item. Larger than {$limit} MB (`ATTACHMENTS_MAX_MB`) is 413 `payload_too_large` "
                .'(the answer names the limit). Whoever sees the project and may comment can upload; a file of the list needs the right to change the item. '
                .'The type is read from the content. An image or a file for a text belongs to nobody until a saved text names it; unclaimed uploads are removed after a day.',
            [
                'project_id' => ['type' => 'string', 'description' => 'The project: ULID, identifier or a former identifier.'],
                'kind' => ['type' => 'string', 'enum' => Attachment::KINDS, 'description' => '`inline` for a picture or file in a text, `file` for the file list of an item (needs `work_item_id`).'],
                'work_item_id' => ['type' => 'string', 'description' => 'For `file`: the item of the same project, ULID or key.'],
                'file' => ['type' => 'string', 'format' => 'binary', 'description' => 'The file.'],
            ],
            ['project_id', 'kind', 'file'],
        );
    }

    /**
     * `POST /views` and `PUT /views/{view}`: a view is replaced as a whole.
     *
     * @return array<string, mixed>
     */
    public static function view(): array
    {
        return self::object(
            'All four keys are required, also on `PUT`, which replaces the view as a whole; the keys of an answer sent back (`id`, `created_by`, the times) are passed over. '
                .'Every error comes in one 422, the ones of the filter and the display at their paths (`filter.conditions.0.op`).',
            [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => ViewInput::NAME_MAX, 'description' => 'Trimmed.'],
                'icon' => [
                    'anyOf' => [['type' => 'string', 'enum' => ViewInput::ICONS], ['type' => 'string', 'minLength' => 1, 'maxLength' => ViewInput::ICON_MAX_BYTES]],
                    'description' => 'The name of an icon, or one emoji of at most '.ViewInput::ICON_MAX_BYTES.' bytes.',
                ],
                'filter' => [...self::ref('Filter'), 'description' => 'Which items the view shows.'],
                'display' => [...self::ref('Display'), 'description' => 'How it shows them.'],
                ...array_map(
                    fn (string|array $type) => ['type' => $type, 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
                    ['id' => 'string', 'created_by' => 'string', 'created_at' => 'string', 'updated_at' => 'string'],
                ),
            ],
            ViewInput::FIELDS,
        );
    }

    /**
     * What Scramble cannot read of the resources, resource → property → schema.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function patches(): array
    {
        $time = ['type' => 'string', 'format' => 'date-time'];

        return [
            'CommentResource' => [
                'body' => ['type' => 'string', 'description' => 'The text as Markdown for the reader: current handles, keys of the items they see, `[hidden](item:<ulid>)` for any other.'],
                'body_json' => [...self::ref('RichTextDocument'), 'description' => 'The text as stored; references only by ID.'],
                'run_id' => ['type' => ['string', 'null'], 'description' => 'The run of an agent this comment of its bot comes from (`GET /runs/{run}`); `null` for any other comment, and once the run is gone.'],
                'steered_run_id' => ['type' => ['string', 'null'], 'description' => 'The running run of an agent this comment of a person was handed to and that took it (`GET /runs/{run}`); `null` for any other comment, and once the run is gone.'],
                'created_at' => $time,
                'edited_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When it was last edited; `null` if never.'],
                'reactions' => [
                    'type' => 'array',
                    'description' => 'Grouped by emoji in the order of the first reaction of each; the people in the order they reacted.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'emoji' => ['type' => 'string'],
                            'user_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['emoji', 'user_ids'],
                    ],
                ],
            ],
            'QuestionResource' => [
                'asked_by' => ['type' => ['string', 'null'], 'description' => 'Who asked; `null` when werkbuch itself asked.'],
                'run_id' => ['type' => ['string', 'null'], 'description' => 'The run of an agent whose token asked (`GET /runs/{run}`); else `null`, and once the run is gone.'],
                'background' => ['type' => ['string', 'null'], 'description' => 'The background as Markdown for the reader; `null` without one.'],
                'background_json' => ['anyOf' => [self::ref('RichTextDocument'), ['type' => 'null']], 'description' => 'The background as stored.'],
                'options' => ['type' => 'array', 'items' => self::questionOption(true)],
                'input' => ['type' => ['object', 'null'], 'properties' => ['kind' => ['type' => 'string', 'enum' => AskQuestion::INPUT_KINDS], 'label' => ['type' => 'string'], 'variable' => self::questionVariable('Only for `secret`: the project variable its answer sets.'),
                    'action' => self::inputAction(true), 'refusal' => self::actionRefusal()], 'required' => ['kind', 'label']],
                'state' => ['type' => 'string', 'enum' => Question::STATES],
                'option_id' => ['type' => ['string', 'null'], 'description' => 'The option chosen in the answer.'],
                'value' => ['type' => ['string', 'null'], 'description' => 'The input of the answer; always `null` for a `secret` (the answer set the variable `input.variable`).'],
                'note' => ['type' => ['string', 'null']],
                'answered_by' => ['type' => ['string', 'null']],
                'answer_refusal' => ['type' => ['string', 'null'], 'enum' => ['question_addressee_only', 'question_secret_forbidden', null], 'description' => 'Why the reader may not answer it, the reason a `POST /questions/{question}/answer` would get: asked of somebody else, or a `secret` without the right to set the variables of the project; `null` when they may (whether it is still open says `state`).'],
                'answered_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'withdrawn_at' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When its asker or werkbuch (the item closed, was archived or deleted) withdrew it.'],
                'created_at' => $time,
            ],
            'TodoEntryResource' => [
                'reason_json' => ['anyOf' => [self::ref('RichTextDocument'), ['type' => 'null']], 'description' => 'The reason as stored, the comment of the agent; `null` for a question and without a comment.'],
            ],
            'AttachmentResource' => [
                'owner' => [
                    'type' => ['object', 'null'],
                    'description' => 'What names it: the item (file list, or a text), a comment, a page or a template; `null` while nobody does.',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => AttachmentTexts::OWNERS],
                        'id' => ['type' => 'string'],
                    ],
                    'required' => ['type', 'id'],
                ],
                'kind' => ['type' => 'string', 'enum' => Attachment::KINDS],
                'size' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Bytes.'],
                'url' => ['type' => 'string', 'format' => 'uri-reference', 'description' => 'The file, outside `/api/v1`: `GET /attachments/{id}` (add `?download=1` to download it). A bearer token with `read` is enough.'],
                'preview_url' => ['type' => ['string', 'null'], 'format' => 'uri-reference', 'description' => 'A smaller picture, once one was made (PNG, JPEG, WebP).'],
                'created_at' => $time,
            ],
            'ViewResource' => [
                'filter' => [...self::ref('Filter'), 'description' => 'As stored; a condition on a property that is gone stays as it was saved.'],
                'display' => self::ref('Display'),
                'created_at' => $time,
                'updated_at' => $time,
            ],
            'SearchResultsResource' => [
                'key_match' => ['type' => ['string', 'null'], 'pattern' => PathParameters::ULID, 'description' => 'The ULID of the item a typed key names (also a former key), when the account sees it; it also stands first in `items`.'],
            ],
        ];
    }

    /**
     * The answer of `GET /references`.
     *
     * @return array<string, mixed>
     */
    public static function references(): array
    {
        return [
            'type' => 'object',
            'properties' => ['data' => [
                'type' => 'object',
                'description' => 'Lean items and pages, in the order asked for; one the account does not see or that does not exist is left out, without a count and without a 404.',
                'properties' => [
                    'items' => ['type' => 'array', 'items' => self::ref('WorkItemResource')],
                    'pages' => ['type' => 'array', 'items' => self::ref('PageResource')],
                ],
                'required' => ['items', 'pages'],
            ]],
            'required' => ['data'],
        ];
    }
}
