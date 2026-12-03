<?php

use App\Domain\Agents\RunUsage;

it('takes the earlier runs out of a total, key by key and never below 0', function () {
    expect(RunUsage::since(['input' => 1000, 'output' => 10, 'cache_read' => 900], [['input' => 300, 'output' => 20, 'cache_read' => 200], ['input' => 100, 'cache_write' => 7]]))
        ->toBe(['input' => 600, 'output' => 0, 'cache_read' => 700])
        ->and(RunUsage::since(['input' => 5, 'output' => 1], []))->toBe(['input' => 5, 'output' => 1]);
});
