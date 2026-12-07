<?php

use Symfony\Component\Finder\Finder;
use Tests\Support\RepoFiles;

/** The longest line a paragraph of the internal docs may have: one sentence per line keeps a diff readable. */
$maxLine = 400;

$rulings = 'docs/superpowers/plans/2026-10-30-werkbuch-app-rulings.md';

/** The heading after which rulings are named by their ticket; everything above it keeps its numbers (WEBU-163). */
$byTicketHeading = '## Ab WEBU-163: Rulings je Ticket';

/** @return list<string> */
$longLines = function (string $path, string $text) use ($maxLine): array {
    $long = [];
    foreach (explode("\n", $text) as $index => $line) {
        if (mb_strlen($line) > $maxLine) {
            $long[] = $path.':'.($index + 1).' has '.mb_strlen($line).' characters';
        }
    }

    return $long;
};

it('keeps every line of the architecture files short enough to review in a diff', function () use ($longLines, $maxLine) {
    $files = iterator_to_array(Finder::create()->files()->in(repo_path('docs/superpowers/architecture'))->name('*.md'), false);
    expect(count($files))->toBeGreaterThan(20);

    $long = [];
    foreach ($files as $file) {
        $long = [...$long, ...$longLines('docs/superpowers/architecture/'.$file->getFilename(), $file->getContents())];
    }

    expect($long)->toBe([], 'one sentence per line, at most '.$maxLine.' characters');
});

it('keeps CLAUDE.md an index under 60 KB', function () {
    expect(strlen(RepoFiles::text('CLAUDE.md')))->toBeLessThan(60 * 1024);
});

it('names new rulings by their ticket, so parallel pull requests cannot take the same number', function () use ($longLines, $rulings, $byTicketHeading) {
    $parts = explode("\n".$byTicketHeading."\n", RepoFiles::text($rulings), 2);
    expect($parts)->toHaveCount(2, $rulings.' has no heading '.$byTicketHeading);
    [$numbered, $byTicket] = $parts;

    preg_match_all('/^- \*\*A(\d+) · /m', $numbered, $numbers);
    // the numbers end with A846 (A845, A846 were taken on main while this rule was written); A800 was taken twice and keeps both
    expect(max([0, ...array_map(intval(...), $numbers[1])]))->toBe(846)
        ->and(array_keys(array_filter(array_count_values($numbers[1]), fn (int $count): bool => $count > 1)))->toBe([800])
        ->and(preg_match('/^- \*\*A\d+ · /m', $byTicket))->toBe(0, 'a new ruling is named by its ticket, not A<number>');

    preg_match_all('/^- \*\*(\S+) · /m', $byTicket, $ids);
    expect($ids[1])->not->toBeEmpty();
    foreach ($ids[1] as $id) {
        expect($id)->toMatch('/^[A-Z]+-\d+(\.\d+)?$/', "ruling {$id}: the key of its ticket, a second one of the same ticket with .2");
    }
    expect(array_unique($ids[1]))->toBe($ids[1])
        ->and($longLines($rulings, $byTicket))->toBe([]);
});
