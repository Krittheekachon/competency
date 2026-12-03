<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class ManagementExpectedLevelPolicy
{
    public function allowsMissingLevel(User $user): bool
    {
        return app(SsoWorklineNormalizer::class)->structureType($user->workline) === 'management'
            && blank($user->level_id) && blank($user->level)
            && app(ExpectedLevelResolver::class)->fixedLevelForActiveRound() !== null;
    }

    /** Advisory only: do not block unrelated staff from opening/using a round. */
    public function missingLevelsForRound(int $roundId): array
    {
        if (DB::table('assessment_rounds')->where('id', $roundId)->value('expected_level_mode') !== 'by_level') {
            return [];
        }
        $profiles = DB::table('user_round_profiles')->where('assessment_round_id', $roundId)->get()->keyBy('user_id');
        $levels = DB::table('levels')->whereNull('job_family_id')->get()->keyBy('id');
        $worklines = DB::table('worklines')->pluck('id', 'name');

        return User::query()->where('is_active', true)->orderBy('id')->get(['id', 'name', 'workline', 'level', 'level_id'])
            ->filter(function (User $user) use ($profiles, $levels, $worklines): bool {
                $profile = $profiles->get($user->id);
                $workline = $profile ? $profile->workline : $user->workline;
                if (app(SsoWorklineNormalizer::class)->structureType($workline) !== 'management') {
                    return false;
                }
                $level = $levels->get($profile ? $profile->level_id : $user->level_id);

                return ! $level || $level->name !== ($profile ? $profile->level : $user->level)
                    || (int) $level->workline_id !== (int) $worklines->get($workline)
                    || $level->expected_level === null;
            })->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])->values()->all();
    }
}
