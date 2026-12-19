<?php

use App\Http\Controllers\AttachmentFileController;
use App\Http\Controllers\ChannelBatchController;
use App\Http\Controllers\DashboardPageController;
use App\Http\Controllers\EmailChangePageController;
use App\Http\Controllers\GitHubPageController;
use App\Http\Controllers\ItemPageController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PagePdfController;
use App\Http\Controllers\ProjectItemsPageController;
use App\Http\Controllers\ProjectSettingsPageController;
use App\Http\Controllers\TemplatesPageController;
use App\Http\Controllers\ViewPageController;
use App\Http\Controllers\WikiPageController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureTokenAbility;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession as SanctumAuthenticateSession;

require __DIR__.'/auth.php';

Route::middleware('auth')->group(function () {
    // the dashboard (WEBU-249): „Zu tun“ and what the agents do
    Route::get('/', DashboardPageController::class)->name('dashboard');
    // the history of the notifications (WEBU-250, before the inbox at /inbox)
    Route::inertia('/history', 'Inbox/Index')->name('history');
    // with its filters (`?unread=1&mentions=1`): an old bookmark keeps them
    Route::get('/inbox', fn (Request $request) => redirect()->to('/history'.($request->getQueryString() === null ? '' : '?'.$request->getQueryString())));
    // the former lists of "Meine Items" (WEBU-250): views do what they did, the dashboard is the start
    Route::redirect('/my-items', '/');
    Route::redirect('/created', '/');
    Route::redirect('/subscribed', '/');
    // the settings of the organization, one address per section; an unknown section is the page's business (it says so
    // and keeps the list)
    Route::redirect('/settings', '/settings/general');
    Route::get('/settings/{section}', fn (string $section) => Inertia::render('Settings/Organization', ['section' => $section]))
        ->name('settings');
    // the link of the mail that confirms a new own address (WEBU-54); signed, checked by the controller
    Route::get('/email/confirm', EmailChangePageController::class)->name('email.confirm');
    // the own settings: profile, security, API and MCP; the profile without a section (spec 5.2)
    Route::get('/me/{section?}', fn (string $section = 'profile') => Inertia::render('Settings/Personal', ['section' => $section]))
        ->name('me');
    // all projects; `?create=1` (the sidebar's "Create project") opens the dialog once
    Route::get('/projects', fn (Request $request) => Inertia::render('Projects/Index', ['create' => $request->query('create') === '1']))
        ->name('projects');
    // never `{project}`: the binding of routes/api.php would resolve it and hide a former identifier from GetProject
    // the items of a project; never `{project}` (see below)
    Route::get('/projects/{identifier}', ProjectItemsPageController::class)->name('projects.show');
    Route::get('/projects/{identifier}/settings/{section?}', ProjectSettingsPageController::class)->name('projects.settings');
    // the wiki of a project and one of its pages (the target of the links in mails); never `{page}`: the binding of
    // routes/api.php would answer an unknown id with the 404 page, where the wiki says the page does not exist (A322)
    Route::get('/projects/{identifier}/wiki/{pageId?}', WikiPageController::class)->name('projects.wiki');
    // the templates of a project and one of them (the target of the links in the mails of failed runs); never
    // `{template}`: the binding of routes/api.php would answer an unknown id with the 404 page
    Route::get('/projects/{identifier}/templates/{templateId?}', TemplatesPageController::class)->name('projects.templates');
    // the page of an item by its key; never `{item}`: the binding of routes/api.php would resolve it and hide a former key
    Route::get('/items/{key}', ItemPageController::class)->name('items.show');
    // all team views; `?create=1` (the sidebar's "View anlegen") opens the dialog "Neue View" once
    Route::get('/views', fn (Request $request) => Inertia::render('Views/Index', ['create' => $request->query('create') === '1']))
        ->name('views');
    // the items of a saved view; never `{view}`: the binding of routes/api.php would answer an unknown id before the page
    Route::get('/views/{viewId}', ViewPageController::class)->name('views.show');
    // the one GitHub app (WEBU-24): its screen is Settings → GitHub (WEBU-27, `/github` an old address of it), the two
    // ways back from GitHub (after registering, after installing) and the way to the installation with a state
    Route::redirect('/github', '/settings/github')->name('github');
    Route::get('/github/manifest', [GitHubPageController::class, 'manifest'])->name('github.manifest');
    Route::get('/github/setup', [GitHubPageController::class, 'setup'])->name('github.setup');
    Route::get('/github/install', [GitHubPageController::class, 'install'])->name('github.install');
    // the live channels of a tab in one request (A305), next to Laravel's /broadcasting/auth for one channel
    Route::post('/broadcasting/batch', ChannelBatchController::class)->name('broadcasting.batch');
});

// pictures (logo, avatars, project pictures) from the private disk, for the session and for tokens that may read (P15);
// Sanctum's own AuthenticateSession instead of the framework's, which only knows session guards and fails on Sanctum's
Route::middleware(['auth:sanctum', SanctumAuthenticateSession::class, EnsureAccountIsActive::class, EnsureTokenAbility::class])
    ->withoutMiddleware(AuthenticateSession::class)
    ->get('/media/{media:uuid}', [MediaController::class, 'show'])->name('media.show');

// the files of attachments (A235), for their readers with the session or a token that may read, like the pictures above;
// `{attachment}` is bound by ULID in routes/api.php
Route::middleware(['auth:sanctum', SanctumAuthenticateSession::class, EnsureAccountIsActive::class, EnsureTokenAbility::class])
    ->withoutMiddleware(AuthenticateSession::class)
    ->group(function () {
        Route::get('/attachments/{attachment}', [AttachmentFileController::class, 'show'])->name('attachments.show');
        Route::get('/attachments/{attachment}/preview', [AttachmentFileController::class, 'preview'])->name('attachments.preview');
        // a wiki page as PDF (WEBU-4): Gotenberg starts a Chromium for each, so a drossel per account
        Route::get('/pages/{page}/pdf', PagePdfController::class)->middleware('throttle:pdf')->name('pages.pdf');
    });

// Every unknown path of the browser app is the Inertia 404 page for signed-in people (the status stays 404) and the
// sign-in for guests: no auth middleware here, because the fallback also catches unknown /api and /runner paths, and
// those stay an ordinary 404 that bootstrap/app.php answers as Problem Details, for guests as well (A520). Guests go to
// the sign-in without the path being remembered: the browser's background requests (favicon, apple-touch-icon, devtools
// JSON) would replace the intended page, and the sign-in would end on a 404.
Route::fallback(function (Request $request) {
    abort_if($request->is('api/*', 'runner/*'), 404);

    if ($request->user() === null) {
        return redirect()->route('login');
    }

    return Inertia::render('Errors/NotFound')->toResponse($request)->setStatusCode(404);
});
