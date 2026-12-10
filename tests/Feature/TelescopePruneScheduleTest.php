<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class TelescopePruneScheduleTest extends TestCase
{
    // Telescope never deletes its own records, so without this daily prune
    // telescope_entries grows for as long as the app runs.
    public function test_telescope_records_older_than_two_days_are_pruned_daily(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'telescope:prune'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--hours=48', $event->command);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
