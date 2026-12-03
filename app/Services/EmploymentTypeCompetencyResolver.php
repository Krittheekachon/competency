<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves whether a round binds competencies by position (existing behaviour) or by the
 * person's employment type. Employment-type rounds fall back to the position mapping when the
 * type has no configuration yet, so a half-configured round never leaves people without topics.
 */
class EmploymentTypeCompetencyResolver
{
    public const MODE_POSITION = 'position';
    public const MODE_EMPLOYMENT_TYPE = 'employment_type';

    public function mode(?int $roundId): string
    {
        if (! $roundId || ! Schema::hasColumn('assessment_rounds', 'competency_assignment_mode')) {
            return self::MODE_POSITION;
        }

        $mode = DB::table('assessment_rounds')->where('id', $roundId)->value('competency_assignment_mode');

        return $mode === self::MODE_EMPLOYMENT_TYPE ? self::MODE_EMPLOYMENT_TYPE : self::MODE_POSITION;
    }

    public function appliesTo(?int $roundId): bool
    {
        return $this->mode($roundId) === self::MODE_EMPLOYMENT_TYPE;
    }

    public function typeIdFor(User $user): ?int
    {
        return $user->employment_type_id ? (int) $user->employment_type_id : null;
    }

    /** @return Collection<int, int> configured competency ids for this person's type in the round */
    public function competencyIds(User $user, int $roundId): Collection
    {
        $typeId = $this->typeIdFor($user);

        if (! $typeId || $roundId <= 0 || ! Schema::hasTable('employment_type_competencies')) {
            return collect();
        }

        return DB::table('employment_type_competencies')
            ->where('assessment_round_id', $roundId)
            ->where('employment_type_id', $typeId)
            ->pluck('competency_id')
            ->map(fn ($id): int => (int) $id)
            ->values();
    }
}
