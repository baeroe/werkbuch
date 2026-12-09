<?php

namespace Database\Seeders\Demo;

use App\Domain\Automations\AutomationKey;
use App\Models\Automation;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * The automations of the organisation (WEBU-73: one setting for every project). The clickdummy (src/api/seed/config.ts,
 * frozen; `AutomationsSeederTest` reads that file) switches them per project: WEB Auto-Archive and the assignee on start,
 * APP Auto-Close and closing the parent. Merged by the rule of the migration (on when one project had it on), every key
 * is on, with the days the clickdummy starts them with (Auto-Archive 30, Auto-Close 90). `link_references` is not in the
 * file (A446) and is on (A452), neither is `children_from_backlog` (WEBU-199), on like the others. Written directly, without events (A86).
 *
 * Safe to run again (like K13): it creates the rows whose key is missing and never changes one that exists, so what an
 * admin switched stays so. The E2eSeeder switches all but `link_references` off afterwards (K9).
 */
class AutomationsSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        foreach (AutomationKey::cases() as $key) {
            Automation::query()->firstOrCreate(['key' => $key], ['enabled' => true, 'settings' => $key->defaults()]);
        }
    }
}
