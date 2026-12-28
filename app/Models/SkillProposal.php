<?php

namespace App\Models;

use Database\Factories\SkillProposalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A skill an agent proposed in a run of the kind work (WEBU-168, spec Skills 5): a new one (`skill_id` null, `name`)
 * or a new description and text of an existing one, with the reason, the run and the item it came from. Nothing reads
 * it for a run; an org admin approves it (it becomes a version) or rejects it with a reason. At most one is open per
 * skill or new name: a new one replaces it.
 *
 * @property string $id
 * @property string|null $skill_id
 * @property string $name
 * @property string $description
 * @property string $body
 * @property string $reason
 * @property string $status
 * @property string|null $agent_run_id
 * @property string|null $work_item_id
 * @property string|null $project_id
 * @property string $proposed_by
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkItem|null $workItem
 * @property-read Skill|null $skill
 * @property-read Project|null $project
 */
#[Fillable(['skill_id', 'name', 'description', 'body', 'reason', 'status', 'agent_run_id', 'work_item_id', 'project_id', 'proposed_by', 'decided_by', 'decided_at', 'decision_reason'])]
final class SkillProposal extends Model
{
    /** @use HasFactory<SkillProposalFactory> */
    use HasFactory, HasUlids;

    public const OPEN = 'open';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const REPLACED = 'replaced';

    public const STATUSES = [self::OPEN, self::APPROVED, self::REJECTED, self::REPLACED];

    public const REASON_MAX = 1000;

    /** Set by the actions that answer one proposal, never stored: whether SkillProposalResource carries the text. */
    public bool $with_body = false;

    /** Set by ListSkillProposals for a run token, never stored: SkillProposalResource carries only name, skill and status. */
    public bool $names_only = false;

    /**
     * @return BelongsTo<WorkItem, $this>
     */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /**
     * @return BelongsTo<Skill, $this>
     */
    public function skill(): BelongsTo
    {
        return $this->belongsTo(Skill::class);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }
}
