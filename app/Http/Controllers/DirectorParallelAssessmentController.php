<?php

namespace App\Http\Controllers;

use App\Services\DirectorParallelAssessmentService;
use Illuminate\Http\Request;

class DirectorParallelAssessmentController extends Controller
{
    private function enabled(): void
    {
        abort_unless(config('director_parallel_assessment.enabled', false), 404);
    }

    public function review(Request $request, DirectorParallelAssessmentService $service)
    {
        $this->enabled();

        $page = match ($request->user()->role?->key) {
            'admin' => 'admin-assessment-review',
            'hr' => 'hr-assessment-review',
            'employee' => 'emp-assessment-review',
            'dean', 'manager' => 'manager-assessment-approval',
            'director' => $service->approvalModule($request->user())['enabled'] ? 'review' : 'own-results',
            default => 'dh-assess',
        };

        return redirect()->route('dashboard', ['page' => $page]);
    }

    public function inbox(Request $request, DirectorParallelAssessmentService $service)
    {
        $this->enabled();

        return response()->json($service->inbox($request->user()));
    }

    public function settings(Request $request, DirectorParallelAssessmentService $service)
    {
        $this->enabled();
        abort_unless($request->user()->hasRole('admin'), 403);

        return response()->json($service->configPayload());
    }

    public function configure(Request $request, int $director, DirectorParallelAssessmentService $service)
    {
        $this->enabled();
        abort_unless($request->user()->hasRole('admin'), 403);
        $data = $request->validate([
            'assessment_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'reviewer_ids' => ['required', 'array', 'min:2'],
            'reviewer_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'dean_id' => ['required', 'integer', 'exists:users,id'],
            'enabled' => ['required', 'boolean'],
        ], ['reviewer_ids.min' => 'กรุณาเลือกผู้ประเมินอย่างน้อย 2 คน', 'reviewer_ids.*.distinct' => 'ไม่สามารถเลือกผู้ประเมินซ้ำกันได้']);
        $service->configure($request->user(), $director, (int) $data['assessment_round_id'],
            $data['reviewer_ids'], (int) $data['dean_id'], $data['enabled']);

        return response()->json(['message' => 'บันทึกสายประเมิน ผอ. เรียบร้อยแล้ว']);
    }

    private function reviewItems(Request $request): array
    {
        return $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.assessment_id' => ['required', 'integer', 'distinct', 'exists:assessments,id'],
            'items.*.checked' => ['sometimes', 'array'],
            'items.*.checked.*' => ['string'],
            'items.*.comment' => ['nullable', 'string', 'max:5000'],
        ])['items'];
    }

    public function saveReview(Request $request, int $batch, DirectorParallelAssessmentService $service)
    {
        $this->enabled();
        $submit = $request->validate(['submit' => ['required', 'boolean']])['submit'];
        $service->saveReview($request->user(), $batch, $this->reviewItems($request), $submit);

        return response()->json(['message' => $submit ? 'ส่งผลประเมินหัวข้อนี้แล้ว' : 'บันทึกฉบับร่างแล้ว']);
    }

    public function returnForRevision(Request $request, int $batch, DirectorParallelAssessmentService $service)
    {
        $this->enabled();
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:5000'], 'evidence' => ['sometimes', 'boolean'],
        ], ['reason.required' => 'กรุณาระบุเหตุผล']);
        $service->returnForRevision($request->user(), $batch, $data['reason'], $data['evidence'] ?? false);

        return response()->json(['message' => 'ส่งกลับหัวข้อนี้ให้ ผอ. แล้ว']);
    }

    public function finalize(Request $request, int $batch, DirectorParallelAssessmentService $service)
    {
        $this->enabled();
        $service->finalize($request->user(), $batch, $this->reviewItems($request));

        return response()->json(['message' => 'บันทึกผลประเมินสุดท้ายของหัวข้อนี้เรียบร้อยแล้ว']);
    }
}
