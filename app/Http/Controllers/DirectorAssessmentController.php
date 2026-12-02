<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AssessmentMethodResolver;
use App\Services\AssessmentRoundSnapshotService;
use App\Services\DirectorAssessmentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DirectorAssessmentController extends Controller
{
    public function results(Request $request, DirectorAssessmentAccess $access)
    {
        abort_unless($request->user()->hasRole('director'), 403);
        $data = $request->validate(['round' => ['nullable', 'integer', 'exists:assessment_rounds,id']]);
        $activeId = (int) DB::table('assessment_rounds')->where('is_active', true)->orderByDesc('id')->value('id');
        $roundId = (int) ($data['round'] ?? $activeId);
        $settings = $access->settings($request->user());
        $users = User::query()->where('is_active', true)->get()->keyBy('id');
        $rows = DB::table('assessments')
            ->join('competencies', 'assessments.competency_id', '=', 'competencies.id')
            ->leftJoin('competency_gaps', function ($join): void {
                $join->on('competency_gaps.assessment_id', '=', 'assessments.id')
                    ->on('competency_gaps.competency_id', '=', 'assessments.competency_id');
            })
            ->where('assessments.assessment_round_id', $roundId)
            ->whereNotIn('assessments.status', ['draft'])
            ->orderBy('assessments.user_id')->orderBy('assessments.id')
            ->get(['assessments.id', 'assessments.user_id', 'assessments.competency_id', 'assessments.status',
                'assessments.score', 'competencies.name as competency_name',
                'competency_gaps.expected_level', 'competency_gaps.actual_level', 'competency_gaps.gap']);
        $results = [];
        $pending = [];
        foreach ($rows as $row) {
            $employee = $users->get($row->user_id);
            if (! $employee) {
                continue;
            }
            $employee = app(AssessmentRoundSnapshotService::class)->userForRound($employee, $roundId);
            $employee->setAttribute('assessment_round_id', $roundId);
            if (! $access->canView($request->user(), $employee)) {
                continue;
            }
            $result = [
                'assessmentId' => (int) $row->id,
                'userId' => (int) $row->user_id,
                'name' => trim(($employee->title ?: '').$employee->name),
                'competencyId' => (int) $row->competency_id,
                'competencyName' => $row->competency_name,
                'expected' => $row->expected_level === null ? null : (float) $row->expected_level,
                'actual' => (float) ($row->actual_level ?? $row->score),
                'gap' => $row->gap === null ? null : (float) $row->gap,
                'status' => $row->status,
            ];
            $results[] = $result;
            if ($roundId === $activeId && $access->canDecide($request->user(), $employee, $row->status)) {
                $method = app(AssessmentMethodResolver::class)->methodForCompetency($roundId, (int) $row->competency_id);
                $levels = DB::table('competency_levels')->where('competency_id', $row->competency_id)
                    ->orderBy('level')->get(['id', 'level', 'description']);
                $result['canScore'] = $method === AssessmentMethodResolver::FACULTY;
                $latestScorer = DB::table('scores')->where('assessment_id', $row->id)
                    ->where('status', 'approved')->whereNotNull('score')
                    ->where('assessor_role', 'like', 'supervisor_%')
                    ->orderByDesc('submitted_at')->orderByDesc('id')->value('assessor_id');
                $result['checked'] = $latestScorer
                    ? DB::table('assessment_reviewer_indicator_results')->where('assessment_id', $row->id)
                        ->where('reviewer_id', $latestScorer)->where('is_checked', true)->pluck('indicator_key')->all()
                    : DB::table('assessment_indicator_results')->where('assessment_id', $row->id)
                        ->where('is_checked', true)->pluck('indicator_key')->all();
                $result['levels'] = $result['canScore'] ? $levels->whereIn('level', [1, 3, 5])->map(function ($level) use ($row): array {
                    return [
                        'level' => (int) $level->level,
                        'indicators' => DB::table('comp_level_indicators')->where('competency_level_id', $level->id)
                            ->orderBy('id')->get(['description'])->map(fn ($indicator, $index): array => [
                                'key' => $row->competency_id.':'.$level->id.':'.$index,
                                'description' => $indicator->description,
                            ])->all(),
                    ];
                })->values()->all() : [];
                $pending[] = $result;
            }
        }
        $summary = collect($results)->groupBy('userId')->map(fn ($items): array => [
            'userId' => $items->first()['userId'], 'name' => $items->first()['name'],
            'competencyCount' => $items->count(),
            'approvedCount' => $items->whereIn('status', ['approved', 'dean_approved'])->count(),
        ])->values()->all();

        return response()->json([
            'detail' => $settings['detail'],
            'rows' => $settings['detail'] === 'competency' ? $results : [],
            'summary' => $summary,
            'pendingReviews' => $pending,
        ]);
    }
}
