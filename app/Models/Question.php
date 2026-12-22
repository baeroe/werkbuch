<?php

namespace App\Models;

use App\RichText\RichTextNames;
use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A question at a work item to one person (WEBU-244, spec Zu tun 6.1): the situation in short (`summary`), an optional
 * background (Tiptap JSON), and the form of the answer, options and/or one input. `open` until the addressee or an org
 * admin answers it or it is withdrawn (by its asker, or by werkbuch when the item closes, is archived or deleted). Its
 * events hang on the item (`meta.question_id`), as those of comments do.
 *
 * @property string $id
 * @property string $work_item_id
 * @property string|null $asked_by null when werkbuch itself asks
 * @property string $addressee_id
 * @property string|null $run_id the run of an agent whose token asked
 * @property string $summary
 * @property array<string, mixed>|null $background
 * @property list<array{id: string, label: string, action?: string, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}>|null $options
 * @property array{kind: string, label: string, variable?: string, action?: string}|null $input
 * @property string $state
 * @property string|null $option_id
 * @property string|null $value
 * @property string|null $note
 * @property string|null $answered_by
 * @property Carbon|null $answered_at
 * @property Carbon|null $withdrawn_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkItem $workItem
 */
#[Fillable(['work_item_id', 'asked_by', 'addressee_id', 'run_id', 'summary', 'background', 'options', 'input', 'state'])]
final class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory, HasUlids;

    /** With microseconds, as comments: the activity mixes questions and events by their moment. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    public const OPEN = 'open';

    public const ANSWERED = 'answered';

    public const WITHDRAWN = 'withdrawn';

    public const STATES = [self::OPEN, self::ANSWERED, self::WITHDRAWN];

    /** Set by GetQuestion::loaded(), never stored: what its reader may see of the mentions and references of the background. */
    public ?RichTextNames $rich_names = null;

    /** Set by GetQuestion::loaded(), never stored: why its reader may not answer it (the reason of the 403), `null` when they may. */
    public ?string $answer_refusal = null;

    /** Set by GetQuestion::loaded(), never stored: why its reader may not pick an option with an action (WEBU-258), `null` when they may. */
    public ?string $action_refusal = null;

    /**
     * Set by GetQuestion::loaded(), never stored: the identifiers of the projects an `approve_skill` option names, by ULID (WEBU-311).
     *
     * @var array<string, string>
     */
    public array $skill_projects = [];

    /** Set by GetQuestion::loaded(), never stored: whether its reader is a person, who alone reads the version of an `approve_skill` option (WEBU-311). */
    public bool $skill_texts = false;

    /**
     * The option the answer picked, `null` without one.
     *
     * @return array{id: string, label: string, action?: string}|null
     */
    public function chosenOption(): ?array
    {
        return collect($this->options ?? [])->firstWhere('id', $this->option_id);
    }

    /**
     * The open questions to a person, oldest first: what waits for them (Zu tun, WEBU-248). Whether the person still
     * sees the item, the caller decides.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpenFor(Builder $query, User $user): Builder
    {
        return $query->where('addressee_id', $user->id)->where('state', self::OPEN)->orderBy('created_at')->orderBy('id');
    }

    /**
     * @return BelongsTo<WorkItem, $this>
     */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['background' => 'array', 'options' => 'array', 'input' => 'array', 'answered_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }
}
