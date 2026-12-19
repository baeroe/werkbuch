<?php

namespace App\Providers;

use App\Models\AgentRun;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\GitHubApp;
use App\Models\McpServer;
use App\Models\Notification;
use App\Models\Page;
use App\Models\PageVersion;
use App\Models\Question;
use App\Models\Runner;
use App\Models\RunnerPairingCode;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Models\SkillVersion;
use App\Models\Template;
use App\Models\View;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkItemRelation;
use App\Support\References;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Binds the route parameters of the REST API and the web routes (`{item}`, `{project}`, ...). They live in a provider and
 * not in routes/api.php because `php artisan optimize` caches the routes: with cached routes Laravel loads no file under
 * routes/, and a `Route::bind` there would never run. `{item}` and `{project}` would then bind by primary key (404 for
 * keys and identifiers, no 301 for former ones).
 */
final class RouteBindingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // a project by its ULID, identifier or a former identifier; whether the account sees it, the action decides
        Route::bind('project', fn (string $ref) => References::project($ref));
        // a work item by its ULID or key (`WEB-12`, any case, also with a former identifier); whether the account sees it, the
        // action decides
        Route::bind('item', fn (string $ref) => References::item($ref));
        // a relation by its ULID (any case; anything else is no relation); whether the account sees an end, the action decides
        Route::bind('relation', fn (string $ref) => References::ulid(WorkItemRelation::class, $ref));
        // a view by its ULID (any case; anything else is no view); web routes name their parameter `{viewId}`, this binding is
        // global
        Route::bind('view', fn (string $ref) => References::ulid(View::class, $ref));
        // a comment by its ULID (any case; anything else is no comment); whether the account sees its item, the action decides
        Route::bind('comment', fn (string $ref) => References::ulid(Comment::class, $ref));
        // a question by its ULID (any case); whether the account sees its item, the action decides
        Route::bind('question', fn (string $ref) => References::ulid(Question::class, $ref));
        // an attachment by its ULID (any case; anything else is no attachment), also for the file route of routes/web.php;
        // whether the account may read it, the action decides
        Route::bind('attachment', fn (string $ref) => References::ulid(Attachment::class, $ref));
        // a notification by its ULID (any case; anything else is no notification); whether it is the account's and still
        // visible to it, the action decides
        Route::bind('notification', fn (string $ref) => References::ulid(Notification::class, $ref));
        // a page of a wiki by its ULID (any case; anything else is no page); whether the account sees its project, the action
        // decides. The web route of the wiki names its parameter `{pageId}`, this binding is global
        Route::bind('page', fn (string $ref) => References::ulid(Page::class, $ref));
        // a kept version of a page by its ULID (any case; anything else is no version); whether it belongs to the page of the
        // route and the account sees it, the action decides
        Route::bind('pageVersion', fn (string $ref) => References::ulid(PageVersion::class, $ref));
        // a template by its ULID (any case; anything else is no template); whether the account sees its project, the action
        // decides. The web route of the templates names its parameter `{templateId}`, this binding is global
        Route::bind('template', fn (string $ref) => References::ulid(Template::class, $ref));
        // a webhook by its ULID (any case; anything else is no webhook); who may read it, the action decides
        Route::bind('webhook', fn (string $ref) => References::ulid(Webhook::class, $ref));

        // a delivery of a webhook by its ULID (any case; anything else is none); whether it belongs to the webhook of the route,
        // the action decides
        // runners, their pairing codes and runs of agents by ULID only (WEBU-20); the protocol under /api/runner names its run
        // `{runId}` and resolves it itself
        Route::bind('runner', fn (string $ref) => References::ulid(Runner::class, $ref));
        Route::bind('pairing', fn (string $ref) => References::ulid(RunnerPairingCode::class, $ref));
        Route::bind('run', fn (string $ref) => References::ulid(AgentRun::class, $ref));
        Route::bind('delivery', fn (string $ref) => References::ulid(WebhookDelivery::class, $ref));
        // a GitHub app of the instance by its ULID only (WEBU-35)
        // an MCP server of the organization by its ULID only (WEBU-129)
        Route::bind('mcpServer', fn (string $ref) => References::ulid(McpServer::class, $ref));
        // a skill and its versions by ULID only (WEBU-166); whether a version belongs to the skill, the action decides
        Route::bind('skill', fn (string $ref) => References::ulid(Skill::class, $ref));
        Route::bind('skillVersion', fn (string $ref) => References::ulid(SkillVersion::class, $ref));
        Route::bind('skillProposal', fn (string $ref) => References::ulid(SkillProposal::class, $ref));
        Route::bind('githubApp', fn (string $ref) => References::ulid(GitHubApp::class, $ref));
    }
}
