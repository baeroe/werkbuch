<?php

namespace App\Exceptions;

use App\Http\Api\ApiPaths;
use App\Http\Api\ProblemResponse;
use App\Models\Attachment;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * How exceptions become answers: Problem Details under /api and at /mcp (ApiPaths), Inertia error pages in the browser
 * app. Lives in app/ so the coverage (PCOV measures app/ only) sees it; bootstrap/app.php only calls register().
 */
final class Rendering
{
    /**
     * The sentence of a limit: the wait in seconds, from two minutes on in minutes (rounded up; the cap per account of
     * the sign-in lasts up to an hour, A434).
     */
    public static function throttleMessage(int $seconds): string
    {
        return $seconds >= 120
            ? __('auth.throttle_minutes', ['minutes' => (int) ceil($seconds / 60)])
            : __('auth.throttle', ['seconds' => $seconds]);
    }

    /** The wait at the second factor: a minute's limit names seconds, the limit of the day names hours (A435). */
    public static function twoFactorMessage(int $seconds): string
    {
        return $seconds > 60
            ? __('two_factor_challenge.locked', ['hours' => max(1, (int) ceil($seconds / 3600))])
            : self::throttleMessage($seconds);
    }

    public static function register(Exceptions $exceptions): void
    {
        // refusals below 500 are expected answers, not errors; a search engine that does not answer and a mail server
        // that refuses the test mail are reported once, by QuerySearch and SendTestMail with their cause, not a second
        // time as the 503 that tells the client
        $exceptions->dontReportWhen(fn (Throwable $e): bool => $e instanceof Problem
            && ($e->status < 500 || in_array($e->reason, ['search_unavailable', 'mail_failed', 'webhook_not_logged'], true)));

        // changing the own password or address: the limit shows at the current password, which it protects from guessing
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->is('api/v1/me/password', 'api/v1/me/email')
            ? ProblemResponse::from(new Problem(429, 'too_many_requests', errors: [
                'current_password' => [self::throttleMessage((int) ($e->getHeaders()['Retry-After'] ?? 60))],
            ]), false)->withHeaders($e->getHeaders())
            : null);

        // a body above `post_max_size` (ValidatePostSize, before any route): the 413 of an upload above the limit, which
        // names the limit
        $exceptions->render(fn (PostTooLargeException $e, Request $request) => ApiPaths::problems($request)
            ? ProblemResponse::from(Attachment::tooLarge(), false)
            : null);

        // every /api route answers with Problem Details; a response an exception already carries stays as it is
        $exceptions->render(fn (Throwable $e, Request $request) => ApiPaths::problems($request) && ! $e instanceof HttpResponseException
            ? ProblemResponse::from($e, (bool) config('app.debug'))
            : null);

        // the limits per IP of the sign-in, of the reset links and of the new passwords show at the email field (like the
        // lock per address), instead of a 429 page
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->routeIs('login.store', 'password.email', 'password.update')
            ? back()->withErrors(['email' => self::throttleMessage((int) ($e->getHeaders()['Retry-After'] ?? 60))])->onlyInput('email')
            : null);

        // the two-factor challenge: the limit shows at the field in use, like a wrong code
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->routeIs('two-factor.login.store')
            ? back()->withErrors([$request->filled('recovery_code') ? 'recovery_code' : 'code' => self::twoFactorMessage((int) ($e->getHeaders()['Retry-After'] ?? 60))])
            : null);

        // accepting an invitation: the limit shows at the page's own error, which also names a link that no longer works
        $exceptions->render(fn (ThrottleRequestsException $e, Request $request) => $request->routeIs('invitations.accept')
            ? back()->withErrors(['invitation' => self::throttleMessage((int) ($e->getHeaders()['Retry-After'] ?? 60))])
            : null);

        // an expired session (CSRF token mismatch; Laravel has already turned it into a 419) leads back with a message:
        // guests to the sign-in (the page they came from would send them there and lose the message), signed-in people
        // to the page they came from
        $exceptions->render(fn (HttpExceptionInterface $e, Request $request) => $e->getStatusCode() === 419 && ! ApiPaths::problems($request)
            ? ($request->user() === null ? redirect()->route('login', status: 303) : redirect()->back(303))->with('error', __('errors.page_expired'))
            : null);

        // the browser app shows a refusal (403), an unknown page (404), a failure (500) and an outage (503) as an Inertia page
        // in the shell (the status stays); /api keeps its problem documents, and in debug mode a 500 stays Laravel's own page.
        // Where the web group did not run (maintenance mode, an untrusted host), the page would lack its shared props:
        // Laravel's own page stays. A request that expects JSON (a fetch with Accept: application/json, like the channel
        // authorization of the live updates) keeps the JSON answer (shouldRenderJsonWhen below); Inertia's own visits
        // ask for HTML.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();

            if (ApiPaths::problems($request)
                || $request->expectsJson()
                || ! in_array($status, [403, 404, 500, 503], true)
                || ($status === 500 && config('app.debug'))
                || Inertia::getShared('locale') === null) {
                return $response;
            }

            return Inertia::render($status === 404 ? 'Errors/NotFound' : 'Errors/Error', ['status' => $status])
                ->toResponse($request)->setStatusCode($status);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => ApiPaths::problems($request) || $request->expectsJson(),
        );
    }
}
