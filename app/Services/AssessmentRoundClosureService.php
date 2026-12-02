<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AssessmentRoundClosureService
{
    public function closeExpired(): int
    {
        $now = CarbonImmutable::now(config('app.timezone'));

        // The reviewer deadline is inclusive; self-assessment may end earlier.
        // A single conditional update also remains safe if HR extends the deadline concurrently.
        return DB::table('assessment_rounds')
            ->where('is_active', true)
            ->whereNotNull('supervisor_assess_end')
            ->where('supervisor_assess_end', '<', $now->toDateString())
            ->update([
                'is_active' => false,
                'closed_at' => $now,
                'closed_by' => null,
                'updated_at' => $now,
            ]);
    }
}
