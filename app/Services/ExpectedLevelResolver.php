<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ExpectedLevelResolver
{
    public function __construct(private PositionTitleResolver $positionTitles) {}

    private array $expectedLevelCache = [];

    private array $levelIdsCache = [];

    private array $positionIdsCache = [];

    private array $worklineIdCache = [];

    private ?int $activeRoundIdCache = null;

    private ?int $fixedLevelCache = null;

    private bool $activeRoundIdResolved = false;

    public function resetRequestCache(): void
    {
        $this->expectedLevelCache = [];
        $this->levelIdsCache = [];
        $this->positionIdsCache = [];
        $this->worklineIdCache = [];
        $this->activeRoundIdCache = null;
        $this->activeRoundIdResolved = false;
        $this->fixedLevelCache = null;
    }

    /** The round-wide expected level when the active round uses a fixed value, otherwise null. */
    public function fixedLevelForActiveRound(): ?int
    {
        $roundId = $this->activeRoundId();
        if (! $roundId) {
            return null;
        }

        return $this->fixedLevelCache;
    }

    public function forUserCompetency(User $user, int $competencyId): ?int
    {
        return $this->forUserCompetencies($user, [$competencyId])[$competencyId] ?? null;
    }

    public function forUserCompetencies(User $user, iterable $competencyIds): array
    {
        $competencyIds = collect($competencyIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();
        $userCacheKey = $this->userCacheKey($user);
        $resolved = [];
        $unresolvedIds = $competencyIds->filter(function (int $competencyId) use ($userCacheKey, &$resolved): bool {
            $cacheKey = $userCacheKey.':'.$competencyId;

            if (! array_key_exists($cacheKey, $this->expectedLevelCache)) {
                return true;
            }

            $resolved[$competencyId] = $this->expectedLevelCache[$cacheKey];

            return false;
        })->values();

        if ($unresolvedIds->isEmpty()) {
            return $resolved;
        }

        $roundId = $this->activeRoundId();
        $positionTitleId = $this->positionTitles->forUser($user);
        $levelIds = $this->levelIdsForUser($user);
        $positionIds = $positionTitleId
            ? collect($this->positionTitles->positionIds($positionTitleId))
            : $this->positionIdsForUser($user);

        $assignedCompetencyIds = ! $roundId || (! $positionTitleId && $positionIds->isEmpty())
            ? collect()
            : DB::table('position_competencies')
                ->where(function ($query) use ($positionTitleId, $positionIds): void {
                    if ($positionTitleId) {
                        $query->where('position_title_id', $positionTitleId);
                    } else {
                        $query->whereIn('position_id', $positionIds);
                    }
                })
                ->whereIn('competency_id', $unresolvedIds)
                ->where('assessment_round_id', $roundId)
                ->pluck('competency_id')
                ->map(fn ($id): int => (int) $id)
                ->flip();

        // Employment-type overrides are bound outside position_competencies; they still use the
        // person's level expectation, so include them before deciding an expectation exists.
        // put() keeps the competency id as the key; merge() would reindex numeric keys.
        if ($roundId) {
            $typeCompetencyIds = app(EmploymentTypeCompetencyResolver::class)->competencyIds($user, (int) $roundId);
            foreach ($typeCompetencyIds as $typeCompetencyId) {
                $assignedCompetencyIds->put((int) $typeCompetencyId, true);
            }
        }
        $expectedLevel = $this->fixedLevelCache !== null
            ? $this->fixedLevelCache
            : ($levelIds->isEmpty()
            ? null
            : DB::table('levels')
                ->whereIn('id', $levelIds)
                ->whereNotNull('expected_level')
                ->value('expected_level'));
        $expectedLevel = $expectedLevel === null ? null : (int) $expectedLevel;

        foreach ($unresolvedIds as $competencyId) {
            $resolved[$competencyId] = $this->expectedLevelCache[$userCacheKey.':'.$competencyId]
                = $assignedCompetencyIds->has($competencyId) ? $expectedLevel : null;
        }

        return $resolved;
    }

    private function levelIdsForUser(User $user): Collection
    {
        $cacheKey = $this->userCacheKey($user);

        if (isset($this->levelIdsCache[$cacheKey])) {
            return $this->levelIdsCache[$cacheKey];
        }

        $levelIds = collect();
        $worklineId = $this->worklineIdFromUser($user);

        if (! $worklineId) {
            return $this->levelIdsCache[$cacheKey] = $levelIds;
        }

        if ($user->level) {
            $levelIds = DB::table('levels')
                ->where('workline_id', $worklineId)
                ->whereNull('job_family_id')
                ->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [(string) $user->level])
                ->orderBy('id')
                ->limit(1)
                ->pluck('id');
        }

        if ($levelIds->isEmpty() && $user->level_id) {
            $levelIds = DB::table('levels')
                ->where('id', $user->level_id)
                ->where('workline_id', $worklineId)
                ->whereNull('job_family_id')
                ->pluck('id');
        }

        return $this->levelIdsCache[$cacheKey] = $levelIds->filter()->unique()->values();
    }

    private function positionIdsForUser(User $user): Collection
    {
        $cacheKey = $this->userCacheKey($user);

        if (isset($this->positionIdsCache[$cacheKey])) {
            return $this->positionIdsCache[$cacheKey];
        }

        $positionIds = collect();

        if ($user->position_id) {
            $positionIds->push($user->position_id);
        }

        if (! $user->position) {
            return $this->positionIdsCache[$cacheKey] = $positionIds->filter()->unique()->values();
        }

        $worklineId = $this->worklineIdFromUser($user);

        $matchedIds = DB::table('positions')
            ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
            ->where('positions.name', $user->position)
            ->when($worklineId, fn ($query) => $query->where('job_families.workline_id', $worklineId))
            ->when($user->department, function ($query) use ($user) {
                $departmentRoot = trim(explode(' > ', $user->department)[0] ?? $user->department);

                $query->where(function ($nested) use ($user, $departmentRoot) {
                    $nested->where('job_families.name', $user->department)
                        ->orWhere('job_families.name', $departmentRoot);
                });
            })
            ->pluck('positions.id');

        return $this->positionIdsCache[$cacheKey] = $positionIds
            ->merge($matchedIds)
            ->filter()
            ->unique()
            ->values();
    }

    private function worklineIdFromUser(User $user): ?int
    {
        if (! $user->workline) {
            return null;
        }

        $workline = trim($user->workline);

        if (array_key_exists($workline, $this->worklineIdCache)) {
            return $this->worklineIdCache[$workline];
        }

        $withoutPrefix = preg_replace('/^สาย/u', '', $workline) ?: $workline;
        $candidates = collect([
            $workline,
            $withoutPrefix,
            'สาย'.$withoutPrefix,
            'สายงาน'.$withoutPrefix,
        ])->filter()->unique()->values();

        $id = null;
        foreach ($candidates as $candidate) {
            $id = DB::table('worklines')->where('name', $candidate)->value('id');

            if ($id) {
                break;
            }
        }

        return $this->worklineIdCache[$workline] = $id ? (int) $id : null;
    }

    private function userCacheKey(User $user): string
    {
        return (string) ($user->getKey() ?? spl_object_id($user));
    }

    private function activeRoundId(): ?int
    {
        if ($this->activeRoundIdResolved) {
            return $this->activeRoundIdCache;
        }

        $round = DB::table('assessment_rounds')
            ->where('is_active', true)
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->first(['id', 'expected_level_mode', 'expected_level_fixed']);

        $this->activeRoundIdResolved = true;
        $this->fixedLevelCache = $round && $round->expected_level_mode === 'fixed' && $round->expected_level_fixed
            ? (int) $round->expected_level_fixed
            : null;

        return $this->activeRoundIdCache = $round ? (int) $round->id : null;
    }
}
