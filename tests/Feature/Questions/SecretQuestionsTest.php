<?php

use App\Access\ProjectRole;
use App\Events\EventType;
use App\Jobs\DeliverWebhook;
use App\Models\Project;
use App\Models\ProjectVariable;
use App\Models\Question;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkItem;
use App\Webhooks\WebhookConsumer;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/*
 * Questions with a secret (WEBU-245, spec Zu tun 6.3): the answer becomes a variable of the project and is stored, sent
 * and logged nowhere else. WEB (private) with Mara as its admin (may set variables) and Lene as a member (may not).
 */

beforeEach(function () {
    consumers(WebhookConsumer::class);
    Queue::fake([DeliverWebhook::class]);
});

$world = function (): array {
    $mara = User::factory()->create(['name' => 'Mara', 'handle' => 'mara']);
    $web = Project::factory()->identifier('WEB')->private()->member($mara, ProjectRole::Admin)->create(['lead_id' => $mara->id]);
    $lene = memberOf($web, ProjectRole::Member, ['name' => 'Lene', 'handle' => 'lene']);
    $item = WorkItem::factory()->for($web)->create(['created_by' => $mara->id]);

    return [$web, $mara, $lene, $item];
};

$secret = fn (User $to, string $variable = 'STRIPE_WEBHOOK_SECRET'): array => [
    'addressee_id' => $to->id, 'summary' => 'Stripe braucht das Signing-Secret.',
    'input' => ['kind' => 'secret', 'label' => 'Signing-Secret', 'variable' => $variable],
];

it('puts the answer to a secret into a project variable and nowhere else', function () use ($world, $secret) {
    [$web, $mara, $lene] = $world();
    $logged = [];
    Events::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
        $logged[] = $message->message.json_encode($message->context);
    });
    Webhook::factory()->create(['events' => ['question.*', 'project.*']]);

    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $secret($mara))->assertCreated()
        ->assertJsonPath('data.input', ['kind' => 'secret', 'label' => 'Signing-Secret', 'variable' => 'STRIPE_WEBHOOK_SECRET'])
        ->json('data.id');
    $answer = $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => 'whsec_Marker4711', 'note' => 'Aus dem Dashboard.'])->assertOk()
        ->assertJsonPath('data.state', 'answered')
        ->assertJsonPath('data.value', null)
        ->assertJsonPath('data.note', 'Aus dem Dashboard.');

    $everything = collect(Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false))
        ->reject(fn (string $table) => $table === 'project_variables')
        ->map(fn (string $table) => json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        ->implode("\n");
    expect(ProjectVariable::query()->where('project_id', $web->id)->sole()->only(['name', 'value']))->toBe(['name' => 'STRIPE_WEBHOOK_SECRET', 'value' => 'whsec_Marker4711'])
        ->and(eventsOf(EventType::ProjectVariablesUpdated)->sole()->meta)->toMatchArray(['added' => ['STRIPE_WEBHOOK_SECRET'], 'replaced' => [], 'removed' => []])
        // the deliveries are there and carry the question, only without the value
        ->and(WebhookDelivery::query()->pluck('event')->all())->toContain('question.answered')
        ->and($everything)->toContain($id)
        ->and($everything)->not->toContain('Marker4711')
        ->and((string) $answer->getContent())->not->toContain('Marker4711')
        ->and(implode("\n", $logged))->not->toContain('Marker4711');

    // a second question overwrites the variable
    $again = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $secret($mara))->json('data.id');
    $this->actingAs($mara)->postJson("/api/v1/questions/{$again}/answer", ['value' => 'whsec_Neu0815'])->assertOk();
    expect(ProjectVariable::query()->where('project_id', $web->id)->sole()->value)->toBe('whsec_Neu0815')
        ->and(eventsOf(EventType::ProjectVariablesUpdated)->last()?->meta)->toMatchArray(['added' => [], 'replaced' => ['STRIPE_WEBHOOK_SECRET']]);
});

it('refuses the answer to a secret without the right to set variables, and says so at the question', function () use ($world, $secret) {
    [$web, $mara, $lene] = $world();
    $id = $this->actingAs($mara)->postJson('/api/v1/work-items/WEB-1/questions', $secret($lene))->assertCreated()->json('data.id');

    $this->actingAs($lene)->getJson("/api/v1/questions/{$id}")->assertOk()->assertJsonPath('data.answer_refusal', 'question_secret_forbidden');
    $this->actingAs($mara)->getJson("/api/v1/questions/{$id}")->assertOk()->assertJsonPath('data.answer_refusal', 'question_addressee_only');
    $this->actingAs($lene)->postJson("/api/v1/questions/{$id}/answer", ['value' => 'whsec_Marker4711'])->assertForbidden()
        ->assertJsonPath('reason', 'question_secret_forbidden')
        ->assertJsonPath('detail', __('problem.detail.question_secret_forbidden', ['variable' => 'STRIPE_WEBHOOK_SECRET']));

    expect(Question::query()->findOrFail($id)->state)->toBe('open')
        ->and(ProjectVariable::query()->where('project_id', $web->id)->count())->toBe(0);

    // an org admin may set the variables of every project
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->getJson("/api/v1/questions/{$id}")->assertOk()->assertJsonPath('data.answer_refusal', null);
    $this->actingAs($admin)->postJson("/api/v1/questions/{$id}/answer", ['value' => 'whsec_Marker4711'])->assertOk();
});

it('refuses a secret without a valid variable', function (array $input, string $field) use ($world) {
    [, $mara, $lene] = $world();

    $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', ['addressee_id' => $mara->id, 'summary' => 'Token?', 'input' => ['label' => 'Token', ...$input]])
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(Question::query()->count())->toBe(0);
})->with([
    'no variable' => [['kind' => 'secret'], 'input.variable'],
    'a name with a dash' => [['kind' => 'secret', 'variable' => 'STRIPE-SECRET'], 'input.variable'],
    'a name of the runner' => [['kind' => 'secret', 'variable' => 'git_token'], 'input.variable'],
    'a variable on a text' => [['kind' => 'text', 'variable' => 'STRIPE_SECRET'], 'input.variable'],
]);

it('takes a secret only without options, so an answered secret is always a variable set', function () use ($world, $secret) {
    [$web, $mara, $lene] = $world();

    $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', [...$secret($mara), 'options' => [['id' => 'none', 'label' => 'Kein Zugang']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['options' => __('field.question.secret_alone')]);
    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', [...$secret($mara), 'options' => []])->assertCreated()->json('data.id');

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['note' => 'Ich habe keinen Zugang.'])->assertUnprocessable()
        ->assertJsonValidationErrors(['value' => __('field.question.answer_required')]);
    expect(Question::query()->findOrFail($id)->state)->toBe('open')
        ->and(ProjectVariable::query()->where('project_id', $web->id)->count())->toBe(0);
});

it('refuses a secret the variables cannot take', function () use ($world, $secret) {
    [$web, $mara, $lene] = $world();
    $ask = fn (): string => $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $secret($mara))->json('data.id');
    $id = $ask();

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => str_repeat('a', 8001)])->assertUnprocessable()->assertJsonValidationErrors(['value']);
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => "whsec\0x"])->assertUnprocessable()->assertJsonValidationErrors(['value']);
    foreach (range(1, 30) as $n) {
        ProjectVariable::query()->create(['project_id' => $web->id, 'name' => "VAR_{$n}", 'value' => 'x']);
    }
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => 'whsec_Marker4711'])->assertUnprocessable()
        ->assertJsonValidationErrors(['value' => __('field.variables.invalid', ['max' => 30])]);
    expect(Question::query()->findOrFail($id)->state)->toBe('open');

    // the same value again changes no variable and records no event, the question is answered all the same
    ProjectVariable::query()->where('name', 'VAR_30')->update(['name' => 'STRIPE_WEBHOOK_SECRET']);
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => 'x'])->assertOk()->assertJsonPath('data.state', 'answered');
    expect(eventsOf(EventType::ProjectVariablesUpdated))->toHaveCount(0);
});
