<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Activity logs are kept for 6 months; older entries are pruned nightly. */
class PruneActivityLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_keeps_six_months_of_logs()
    {
        $uid = \App\Models\User::factory()->create()->id;
        $old = ActivityLog::create(['user_id' => $uid, 'action' => 'OLD', 'description' => 'seven months ago']);
        $recent = ActivityLog::create(['user_id' => $uid, 'action' => 'RECENT', 'description' => 'five months ago']);
        $week = ActivityLog::create(['user_id' => $uid, 'action' => 'WEEK', 'description' => 'ten days ago']);
        DB::table('activity_logs')->where('id', $old->id)->update(['created_at' => now()->subMonths(7)]);
        DB::table('activity_logs')->where('id', $recent->id)->update(['created_at' => now()->subMonths(5)]);
        DB::table('activity_logs')->where('id', $week->id)->update(['created_at' => now()->subDays(10)]);

        $this->artisan('activitylogs:prune')->assertSuccessful();

        $this->assertSame(['RECENT', 'WEEK'], ActivityLog::orderBy('action')->pluck('action')->all());
    }
}
