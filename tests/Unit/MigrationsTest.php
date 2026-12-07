<?php

/*
 * Every migration says whether it rolls back (WEBU-158): its down() undoes it, says in a comment why there is nothing to
 * undo, or throws, and then the upgrading notes (en and de) name it under the same version. No migration reads a file
 * while it runs: a file changed later would make the same migration do something else on a new instance.
 */

/** The tokens of the body of down() without whitespace, or null without a down(). */
$downBody = function (string $code): ?array {
    $tokens = array_values(array_filter(token_get_all($code), fn ($token) => ! is_array($token) || $token[0] !== T_WHITESPACE));
    foreach ($tokens as $index => $token) {
        if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'down' || ($tokens[$index - 1][0] ?? null) !== T_FUNCTION) {
            continue;
        }

        $body = [];
        $depth = 0;
        for ($at = $index + 1; $at < count($tokens); $at++) {
            $text = is_array($tokens[$at]) ? $tokens[$at][1] : $tokens[$at];
            $depth += match ($text) {
                '{', '${' => 1,
                '}' => -1,
                default => 0,
            };
            if ($depth === 0 && $text === '}') {
                return $body;
            }
            if ($depth > 1 || ($depth === 1 && $text !== '{')) {
                $body[] = $tokens[$at];
            }
        }
    }

    return null;
};

/** The version of the section `### <version>` of the notes that names the migration, or null. */
$namedIn = function (string $notes, string $migration): ?string {
    $sections = preg_split('/^### (\S+)$/m', $notes, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    for ($at = 1; $at < count($sections) - 1; $at += 2) {
        if (str_contains($sections[$at + 1], $migration)) {
            return $sections[$at];
        }
    }

    return null;
};

/** What is wrong with a migration, empty when nothing. */
$problems = function (string $name, string $code, string $notesEn, string $notesDe) use ($downBody, $namedIn): array {
    $problems = [];
    $body = $downBody($code);
    $statements = array_values(array_filter($body ?? [], fn ($token) => ! is_array($token) || ! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)));
    if ($body === null || $body === []) {
        $problems[] = "{$name}: down() does nothing and says nothing; undo the migration, say in a comment why there is nothing to undo, or throw and name it in docs/{en,de}/upgrading.md";
    } elseif (is_array($statements[0] ?? null) && $statements[0][0] === T_THROW) {
        $en = $namedIn($notesEn, $name);
        if ($en === null || $en !== $namedIn($notesDe, $name)) {
            $problems[] = "{$name}: down() has no way back; docs/en/upgrading.md and docs/de/upgrading.md name it under the same version";
        }
    }
    if (preg_match('/(?<![>:$\w])(resource_path|base_path|lang_path|storage_path|database_path|public_path|app_path|file_get_contents|file|fopen|glob|scandir|require|require_once|include|include_once)\s*\(/', $code, $match) === 1) {
        $problems[] = "{$name}: reads a file while it runs ({$match[1]}); keep what it needs in the migration";
    }

    return $problems;
};

it('finds a down() without a way back that nothing names, an empty one and a file read', function () use ($problems) {
    $notes = "### 0.6.0\n\n- `2026_12_04_000200_x`\n\n### 0.5.0\n";
    $migration = fn (string $down, string $up = '') => "<?php return new class { public function up(): void { {$up} } public function down(): void { {$down} } };";

    expect($problems('2026_12_04_000200_x', $migration("Schema::drop('a');"), '', ''))->toBe([])
        ->and($problems('2026_12_04_000200_x', $migration("// the rows go with the table\n"), '', ''))->toBe([])
        ->and($problems('2026_12_04_000200_x', $migration("throw new RuntimeException('no way back');"), $notes, $notes))->toBe([])
        ->and($problems('2026_12_04_000200_x', $migration("if (\$a) { throw new RuntimeException('x'); } Schema::drop('a');"), '', ''))->toBe([])
        ->and($problems('2026_12_04_000200_x', $migration(''), $notes, $notes))->toHaveCount(1)
        ->and($problems('2026_12_04_000200_x', '<?php return new class { public function up(): void {} };', '', ''))->toHaveCount(1)
        ->and($problems('2026_12_04_000200_x', $migration("throw new RuntimeException('no way back');"), $notes, ''))->toHaveCount(1)
        ->and($problems('2026_12_04_000200_x', $migration("throw new RuntimeException('no way back');"), $notes, "### 0.5.0\n\n- `2026_12_04_000200_x`\n"))->toHaveCount(1)
        ->and($problems('2026_12_04_000200_x', $migration("Schema::drop('a');", "\$t = file_get_contents(resource_path('a.md'));"), '', ''))->toHaveCount(1)
        ->and($problems('2026_12_04_000200_x', $migration("Schema::drop('a');", "\$table->file('a');"), '', ''))->toBe([]);
});

it('knows for every migration whether it rolls back, and none reads a file', function () use ($problems) {
    $notesEn = (string) file_get_contents(repo_path('docs/en/upgrading.md'));
    $notesDe = (string) file_get_contents(repo_path('docs/de/upgrading.md'));

    $found = [];
    foreach (glob(repo_path('database/migrations/*.php')) ?: [] as $file) {
        array_push($found, ...$problems(basename($file, '.php'), (string) file_get_contents($file), $notesEn, $notesDe));
    }

    expect($found)->toBe([]);
});
