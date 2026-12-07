<?php

namespace App\Domain\Agents;

/**
 * What steers the flow of a run, apart from `context`, which only the prompt reads (WEBU-161). Stored in
 * `agent_runs.flow` under the keys of `toArray()`.
 *
 * - `headNoted`, `startHead`: the head of the strand when a run that changes code was queued (A606, A814); noted without
 *   a head is not the same as never noted (HandleRunResult tells a push from none by it).
 * - `superseded`: a review or correction of a head that a move back to `review` judges anew (HandleCheckResult::recheck).
 * - `person`: a review of the pull request of a person, no agent's strand (PostReviewVerdict, A596).
 * - `pendingCauses`: what waits for the end of a light run without a strand (WakeAgent, spec Agenten 4.2).
 *
 * @phpstan-type PendingCause array{cause: array<string, mixed>, context: array<string, mixed>, by: string, kept?: bool}
 */
final readonly class RunFlow
{
    /**
     * @param  list<PendingCause>  $pendingCauses
     */
    public function __construct(
        public bool $headNoted = false,
        public ?string $startHead = null,
        public bool $superseded = false,
        public bool $person = false,
        public array $pendingCauses = [],
    ) {}

    /**
     * @param  array{start_head?: string|null, superseded?: bool, person?: bool, pending_causes?: list<PendingCause>}  $stored
     */
    public static function from(array $stored): self
    {
        return new self(array_key_exists('start_head', $stored), $stored['start_head'] ?? null, $stored['superseded'] ?? false,
            $stored['person'] ?? false, $stored['pending_causes'] ?? []);
    }

    /**
     * @return array{start_head?: string|null, superseded: bool, person: bool, pending_causes: list<PendingCause>}
     */
    public function toArray(): array
    {
        return [...($this->headNoted ? ['start_head' => $this->startHead] : []), 'superseded' => $this->superseded, 'person' => $this->person,
            'pending_causes' => $this->pendingCauses];
    }

    public function withStartHead(?string $head): self
    {
        return new self(true, $head, $this->superseded, $this->person, $this->pendingCauses);
    }

    public function withSuperseded(): self
    {
        return new self($this->headNoted, $this->startHead, true, $this->person, $this->pendingCauses);
    }

    /**
     * @param  list<PendingCause>  $causes
     */
    public function withPendingCauses(array $causes): self
    {
        return new self($this->headNoted, $this->startHead, $this->superseded, $this->person, $causes);
    }
}
