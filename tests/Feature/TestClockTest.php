<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

// the job `pest-midnight` checks itself: without this the clock of TEST_CLOCK could stop working and the job stay green (WEBU-324)
it('starts every test at the time of TEST_CLOCK, returns there from a travel, and gives ULIDs of that moment', function () {
    [$time, $zone] = explode(' ', (string) getenv('TEST_CLOCK'), 2) + [1 => 'UTC'];
    $start = Carbon::parse($time, $zone)->format('H:i');

    expect(now($zone)->format('H:i'))->toBe($start);

    $this->travel(1)->hours();
    expect(now($zone)->format('H:i'))->not->toBe($start);
    $this->travelBack();

    expect(now($zone)->format('H:i'))->toBe($start)
        ->and(Str::ulid()->getDateTime()->getTimestamp())->toBeGreaterThanOrEqual(now()->getTimestamp());
})->skip(fn () => (string) getenv('TEST_CLOCK') === '', 'only with TEST_CLOCK, as in the job pest-midnight');
