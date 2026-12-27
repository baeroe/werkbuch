<?php

namespace App\Exceptions;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * A refusal the API explains: rendered as application/problem+json on /api (App\Http\Api\ProblemResponse).
 * It is an HttpExceptionInterface, so a web route answers with its status instead of a 500.
 */
final class Problem extends RuntimeException implements HttpExceptionInterface
{
    /** @var list<string> */
    public const REASONS = [
        'transition_not_allowed', 'not_closed', 'not_archived', 'archived', 'project_archived', 'forbidden', 'not_found',
        'validation_failed', 'description_conflict', 'page_conflict', 'parent_not_epic', 'epic_has_no_parent', 'last_admin',
        'in_use', 'unauthenticated', 'too_many_requests', 'bad_request', 'method_not_allowed', 'payload_too_large',
        'csrf_token_mismatch', 'conflict', 'server_error', 'service_unavailable', 'http_error', 'default_bot', 'already_member',
        'lead_cannot_leave', 'bot_all_projects', 'session_required', 'two_factor_enabled', 'two_factor_not_pending', 'two_factor_disabled',
        'invalid_workflow', 'default_workflow', 'default_type', 'built_in', 'is_default', 'state_in_use', 'search_unavailable', 'pdf_unavailable',
        'attachment_inline', 'mail_not_configured', 'mail_failed', 'template_changed',
        'webhook_not_logged', 'token_required', 'unsupported_media_type',
        'agent_forbidden', 'agent_needs_person', 'agent_off', 'agent_state_not_allowed', 'agent_open_pull_request', 'agent_open_children', 'run_finished', 'run_not_retryable', 'run_pull_request_closed', 'run_replaced',
        'skill_proposal_closed', 'item_closed', 'question_not_open', 'question_addressee_only', 'question_secret_forbidden', 'question_action_forbidden', 'question_release_forbidden', 'question_skill_forbidden', 'question_release_later', 'question_retry_nothing',
        'github_connected', 'github_not_connected', 'github_unavailable', 'repository_unavailable', 'merge_guard_open',
        'github_permission_missing', 'ci_run_not_finished', 'ci_rerun_refused', 'manager_brake', 'manager_max_waiting',
        'nothing_to_confirm', 'no_repository', 'run_canceling', 'thread_not_resumable', 'disabled', 'no_owner', 'no_steps', 'not_member',
    ];

    /**
     * @param  array<string, list<string>>  $errors  messages per field path
     * @param  array<string, mixed>  $extensions  extra members of the problem body
     */
    public function __construct(
        public readonly int $status,
        public readonly string $reason,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
        public readonly array $extensions = [],
    ) {
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException("Unknown problem reason [{$reason}]: add it to Problem::REASONS and the translations.");
        }

        parent::__construct($detail ?? $reason);
    }

    /** A refusal with the sentence of the rule; a reason of its own where the client reacts to it (`session_required`). */
    public static function forbidden(?string $detail = null, string $reason = 'forbidden'): self
    {
        return new self(403, $reason, $detail);
    }

    /** A 404 never carries a detail, so nothing leaks about resources the caller must not see. */
    public static function notFound(): self
    {
        return new self(404, 'not_found');
    }

    /**
     * A conflict with the current state; without a detail the text of the reason explains it.
     *
     * @param  array<string, mixed>  $extensions
     */
    public static function conflict(string $reason, array $extensions = [], ?string $detail = null): self
    {
        return new self(409, $reason, $detail, extensions: $extensions);
    }

    /** @param  array<string, list<string>>  $errors */
    public static function invalid(array $errors): self
    {
        return new self(422, 'validation_failed', errors: $errors);
    }

    /**
     * A 422 with a reason of its own (`invalid_workflow`): the client reacts to the reason, the errors name the fields or
     * findings, the extensions carry what it needs to point at them.
     *
     * @param  array<string, list<string>>  $errors
     * @param  array<string, mixed>  $extensions
     */
    public static function unprocessable(string $reason, array $errors, array $extensions = [], ?string $detail = null): self
    {
        return new self(422, $reason, $detail, $errors, $extensions);
    }

    /** A request or file above the limit (`payload_too_large`); the detail names the limit. */
    public static function tooLarge(string $detail): self
    {
        return new self(413, 'payload_too_large', $detail);
    }

    /** A body that is no JSON where only JSON is taken (/mcp): 415, the text of the reason explains it. */
    public static function unsupportedMediaType(): self
    {
        return new self(415, 'unsupported_media_type');
    }

    public static function locked(string $reason): self
    {
        return new self(409, $reason);
    }

    /** A service the request needs does not answer (`search_unavailable`, `mail_failed`): 503, the text of the reason explains it. */
    public static function unavailable(string $reason, ?string $detail = null): self
    {
        return new self(503, $reason, $detail);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return [];
    }
}
