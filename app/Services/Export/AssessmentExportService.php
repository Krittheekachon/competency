<?php

namespace App\Services\Export;

use App\Models\User;
use App\Services\ExpectedLevelResolver;
use Illuminate\Support\Facades\DB;

/**
 * Read model for assessment exports: one row per person in a round with the
 * competency columns, their final scores, and the expected level per competency.
 */
class AssessmentExportService
{
    public function __construct(private ExpectedLevelResolver $expectedLevels) {}

    public function round(int $roundId): ?object
    {
        return DB::table('assessment_rounds')
            ->where('id', $roundId)
            ->first(['id', 'name', 'year', 'assessment_method']);
    }

    /** @return array<int, array{id:int, code:string, name:string, type:string}> */
    public function competencies(int $roundId, array $competencyIds = []): array
    {
        $query = DB::table('competencies')
            ->join('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
            ->select('competencies.id', 'competencies.code', 'competencies.name', 'competency_types.code as type')
            ->orderByRaw("case competency_types.code when 'CC' then 1 when 'FC' then 2 when 'FC1' then 2 when 'FC2' then 2 when 'MC' then 3 else 4 end")
            ->orderBy('competencies.code');

        if ($competencyIds !== []) {
            $query->whereIn('competencies.id', $competencyIds);
        }

        return $query->get()->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'type' => (string) $row->type,
        ])->all();
    }

    /** @return array<int, array{user:User, role:string, organization:array}> */
    public function people(int $roundId, array $userIds = []): array
    {
        $query = User::query()
            ->with('role')
            ->where('is_active', true)
            ->whereIn('id', DB::table('assessments')->where('assessment_round_id', $roundId)->select('user_id'));

        if ($userIds !== []) {
            $query->whereIn('id', $userIds);
        }

        return $query->orderBy('workline')->orderBy('department')->orderBy('name')->get()
            ->map(function (User $user): array {
                $parts = array_values(array_filter(array_map('trim', explode('>', (string) $user->department))));

                return [
                    'user' => $user,
                    'role' => (string) ($user->role?->key ?? ''),
                    'organization' => [
                        'workline' => (string) $user->workline,
                        'division' => $parts[0] ?? '',
                        'work' => $parts[1] ?? '',
                        'unit' => $parts[2] ?? '',
                    ],
                ];
            })->all();
    }

    /** @return array<int, array<int, float>> [userId][competencyId] => score */
    public function scores(int $roundId): array
    {
        $scores = [];

        foreach (DB::table('assessments')->where('assessment_round_id', $roundId)
            ->whereNotNull('score')->get(['user_id', 'competency_id', 'score']) as $row) {
            $scores[(int) $row->user_id][(int) $row->competency_id] = (float) $row->score;
        }

        return $scores;
    }

    /** @return array<int, int|null> competencyId => expected level for the exported round */
    public function expected(User $user, array $competencyIds, int $roundId): array
    {
        $round = DB::table('assessment_rounds')
            ->where('id', $roundId)
            ->first(['expected_level_mode', 'expected_level_fixed']);

        if ($round?->expected_level_mode === 'fixed' && $round->expected_level_fixed !== null) {
            return array_fill_keys($competencyIds, (int) $round->expected_level_fixed);
        }

        $level = $user->level_id
            ? DB::table('levels')->where('id', $user->level_id)->value('expected_level')
            : null;
        $level = $level !== null ? (int) $level : null;

        return array_fill_keys($competencyIds, $level);
    }

    public function filename(string $name, ?object $round, string $extension): string
    {
        $safe = preg_replace('/[\\\\\\/\\:*?"<>|]+/u', '', $name) ?: 'ผู้รับการประเมิน';
        $roundLabel = $round?->name ?: ('รอบ '.($round->year ?? ''));

        return "ผลการประเมิน_{$safe}_{$roundLabel}.{$extension}";
    }
}
