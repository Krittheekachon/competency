<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DirectorAssessmentAudit
{
    public function decide(Request $request, string $action, callable $decision): mixed
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'competency_id' => ['required', 'integer', 'exists:competencies,id'],
        ]);

        return DB::transaction(function () use ($request, $action, $decision, $data) {
            $employee = User::query()->lockForUpdate()->findOrFail($data['user_id']);
            $round = app(AssessmentRoundWindow::class)->assertSupervisorAssessmentOpen();
            $employee = app(AssessmentRoundSnapshotService::class)->userForRound($employee, (int) $round->id);
            $employee->setAttribute('assessment_round_id', (int) $round->id);
            $assessment = DB::table('assessments')->where('user_id', $employee->id)
                ->where('assessment_round_id', $round->id)->where('competency_id', $data['competency_id'])
                ->lockForUpdate()->firstOrFail();
            abort_unless(app(DirectorAssessmentAccess::class)->canDecide($request->user(), $employee, $assessment->status), 403);
            $gapStatus = DB::table('competency_gaps')->where('assessment_id', $assessment->id)->value('status');
            abort_unless($gapStatus === null || $gapStatus === $assessment->status, 403);
            $before = $this->values((int) $assessment->id);
            $request->attributes->set('director_audit_in_progress', true);
            try {
                $response = $decision();
            } finally {
                $request->attributes->remove('director_audit_in_progress');
            }
            DB::table('director_assessment_audits')->insert([
                'actor_id' => $request->user()->id,
                'assessment_id' => $assessment->id,
                'action' => $action,
                'before_values' => json_encode($before, JSON_THROW_ON_ERROR),
                'after_values' => json_encode($this->values((int) $assessment->id), JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
            ]);

            return $response;
        });
    }

    private function values(int $assessmentId): array
    {
        return [
            'assessment' => DB::table('assessments')->where('id', $assessmentId)->first(),
            'gaps' => DB::table('competency_gaps')->where('assessment_id', $assessmentId)->orderBy('id')->get()->all(),
            'scores' => DB::table('scores')->where('assessment_id', $assessmentId)->orderBy('id')->get()->all(),
            'indicators' => DB::table('assessment_reviewer_indicator_results')->where('assessment_id', $assessmentId)->orderBy('id')->get()->all(),
        ];
    }
}
