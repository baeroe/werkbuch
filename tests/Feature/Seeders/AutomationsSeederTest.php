<?php

use App\Domain\Automations\AutomationKey;
use App\Models\Automation;
use App\Models\Event;
use Database\Seeders\Demo\AutomationsSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// the demo files of the AttachmentsSeeder land on the disk `local`
beforeEach(fn () => Storage::fake('local'));

/**
 * The automations of the clickdummy (src/api/seed/config.ts), parsed from the file: the keys any project switches on
 * and the days the two nightly ones start with.
 *
 * @return array{on: list<string>, days: array<string, int>}
 */
$clickdummy = function (): array {
    $source = (string) file_get_contents(repo_path('prototypes/clickdummy/src/api/seed/config.ts'));
    preg_match_all("/\\.\\.\\.automations\\('p_(\\w+)', '\\w+', \\{([^}]*)\\}, '(\\w+)'\\)/", $source, $calls, PREG_SET_ORDER);
    preg_match_all("/key: '(\\w+)', enabled: [^,]+, settings: \\{ days: (\\d+)/", $source, $days, PREG_SET_ORDER);

    $on = [];
    foreach ($calls as [, , $enabled]) {
        preg_match_all('/(\w+): true/', $enabled, $keys);
        $on = [...$on, ...$keys[1]];
    }

    return ['on' => array_values(array_unique($on)), 'days' => collect($days)->mapWithKeys(fn (array $row) => [$row[1] => (int) $row[2]])->all()];
};

$snapshot = fn (): array => DB::table('automations')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();

it('seeds one automation per key, on when a project of the clickdummy has it on (WEBU-73)', function () use ($clickdummy) {
    $this->seed(DemoSeeder::class);
    ['on' => $on, 'days' => $days] = $clickdummy();

    // the four keys of the clickdummy are each on in some project; link_references is not in the file (A446), on (A452)
    expect($on)->toEqualCanonicalizing(['auto_archive', 'auto_close', 'close_parent', 'assign_on_start'])
        ->and($days)->toBe(['auto_archive' => 30, 'auto_close' => 90])
        ->and(Event::query()->where('type', 'like', 'automation.%')->count())->toBe(0)
        ->and(Automation::query()->get()->mapWithKeys(fn (Automation $a) => [$a->key->value => [$a->enabled, $a->settings]])->all())->toEqual([
            'auto_archive' => [true, ['days' => $days['auto_archive']]],
            'auto_close' => [true, ['days' => $days['auto_close']]],
            'close_parent' => [true, []],
            'assign_on_start' => [true, []],
            'link_references' => [true, []],
            'children_from_backlog' => [true, []],
        ]);
});

it('changes nothing on a second run and keeps what an admin switched', function () use ($snapshot) {
    $this->seed(DemoSeeder::class);
    $before = $snapshot();

    (new AutomationsSeeder)->run();
    expect($snapshot())->toBe($before);

    // switched off by an admin: stays off; a row that is gone comes back
    Automation::query()->where('key', AutomationKey::AutoArchive)->update(['enabled' => false]);
    Automation::query()->where('key', AutomationKey::AssignOnStart)->delete();

    (new AutomationsSeeder)->run();

    expect(Automation::query()->where('key', AutomationKey::AutoArchive)->value('enabled'))->toBeFalse()
        ->and(Automation::query()->where('key', AutomationKey::AssignOnStart)->value('enabled'))->toBeTrue();
});
