<?php

namespace App\Domain\Agents;

/**
 * Why a strand holds for the responsible person of its bot (PauseThread with Pause::Person, WEBU-257): a brake, a
 * failed run (`transient` when it was lost, or its last attempt failed transiently (`error_kind`)), GitHub refused or gave up, two sessions
 * without a clear end, a PR quiet after its nudge, a commit that never reached the PR, an epic without a PR.
 */
enum Hold: string
{
    case Brake = 'brake';
    case Failed = 'failed';
    case Transient = 'transient';
    case GitHub = 'github';
    case Unfinished = 'unfinished';
    case Stuck = 'stuck';
    case NoPush = 'no_push';
    case NoPr = 'no_pr';

    /** Whether the manager may start the strand again (spec Klaus 8.3); a brake and anything else stay for a person. */
    public function restartable(): bool
    {
        return in_array($this, [self::Transient, self::GitHub, self::Unfinished, self::Stuck], true);
    }
}
