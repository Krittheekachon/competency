<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\IdpItemReviewWorkflow;
use App\Services\NotificationService;
use App\Services\ReviewerChainResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IdpApprovalController extends Controller
{
    public function __construct(
        private readonly IdpItemReviewWorkflow $reviewWorkflow,
        private readonly ReviewerChainResolver $reviewerChainResolver,
        private readonly NotificationService $notifications,
    ) {
    }

    public function activityDetail(int $activity): JsonResponse
    {
        $row = DB::table('idp_activities')
            ->join('idp_items', 'idp_activities.idp_item_id', '=', 'idp_items.id')
            ->join('idps', 'idp_items.idp_id', '=', 'idps.id')
            ->where('idp_activities.id', $activity)
            ->select(
                'idp_activities.id',
                'idp_activities.form_code',
                'idp_activities.form_details',
                'idps.user_id',
                'idps.assessment_round_id'
            )
            ->first();

        abort_unless($row, 404);

        $reviewerId = (int) auth()->id();
        $canView = collect($this->reviewerChainResolver->stepsForUser($row, 'idp'))
            ->contains(fn (array $step): bool => (int) $step['reviewer_id'] === $reviewerId);

        abort_unless($canView, 403);

        $formDetails = $row->form_details;
        if (is_string($formDetails)) {
            $formDetails = json_decode($formDetails, true);
        }

        return response()->json([
            'id' => (int) $row->id,
            'formCode' => (string) ($row->form_code ?? ''),
            'formDetails' => is_array($formDetails) ? $formDetails : [],
        ]);
    }

    public function approve(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'idpItemId' => ['required', 'integer'],
            'comment' => ['nullable', 'string'],
        ]);

        $notification = null;

        DB::transaction(function () use ($validated, &$notification): void {
            $item = $this->reviewableItem((int) $validated['idpItemId']);
            $step = (int) $item->current_review_step;
            $now = now();

            $parallel = app(\App\Services\DirectorParallelIdpService::class);
            $attempt = $parallel->attempt('plan', (int) $item->id, (int) $item->submission_version);
            if ($attempt && $parallel->decide($attempt, auth()->user(), 'approved', $validated)) return;

            $this->recordDecision(
                $item,
                $step,
                'approved',
                filled($validated['comment'] ?? null)
                    ? trim($validated['comment'])
                    : null,
                $now
            );

            $nextStep = $attempt ? null : $this->reviewWorkflow->nextStep($item, $step);
            $newStatus = $nextStep
                ? $this->reviewWorkflow->statusForStep($nextStep)
                : 'approved';

            DB::table('idp_items')->where('id', $item->id)->update($nextStep
                ? [
                    'status' => $newStatus,
                    'current_review_step' => $nextStep,
                    'updated_at' => $now,
                ]
                : [
                    'status' => 'approved',
                    'current_review_step' => null,
                    'approved_by' => auth()->id(),
                    'approved_at' => $now,
                    'rejected_by' => null,
                    'rejected_at' => null,
                    'reject_comment' => null,
                    'updated_at' => $now,
                ]);

            $this->reviewWorkflow->syncParentStatus((int) $item->idp_id);

            $notification = [
                'employee_id' => (int) $item->user_id,
                'item_id' => (int) $item->id,
                'status' => $newStatus,
                'next_step' => $nextStep ? (int) $nextStep : null,
            ];
        });

        $this->sendApprovalNotifications($notification);

        return back()->with('success', 'อนุมัติแผนสมรรถนะแล้ว');
    }

    public function reject(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'idpItemId' => ['required', 'integer'],
            'comment' => ['required', 'string'],
        ]);

        $notification = null;

        DB::transaction(function () use ($validated, &$notification): void {
            $item = $this->reviewableItem((int) $validated['idpItemId']);
            $step = (int) $item->current_review_step;
            $comment = trim($validated['comment']);
            $now = now();

            $parallel = app(\App\Services\DirectorParallelIdpService::class);
            $attempt = $parallel->attempt('plan', (int) $item->id, (int) $item->submission_version);
            if ($attempt) $parallel->decide($attempt, auth()->user(), 'rejected', $validated);
            $this->recordDecision($item, $step, 'rejected', $comment, $now);

            DB::table('idp_items')->where('id', $item->id)->update([
                'status' => 'revision_required',
                'current_review_step' => null,
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => auth()->id(),
                'rejected_at' => $now,
                'reject_comment' => $comment,
                'updated_at' => $now,
            ]);

            $this->reviewWorkflow->syncParentStatus((int) $item->idp_id);

            $notification = [
                'employee_id' => (int) $item->user_id,
                'item_id' => (int) $item->id,
                'status' => 'revision_required',
                'reject_comment' => $comment,
            ];
        });

        $this->sendRejectionNotification($notification);

        return back()->with('success', 'ส่งกลับแผนสมรรถนะให้แก้ไขแล้ว');
    }

    private function sendApprovalNotifications(?array $notification): void
    {
        if (! $notification) {
            return;
        }

        $employee = User::find((int) $notification['employee_id']);
        if (! $employee) {
            return;
        }

        $this->notifications->notifyEmployeeIdpStatusUpdate(
            $employee,
            (int) $notification['item_id'],
            (string) $notification['status'],
        );

        if ($notification['next_step']) {
            $this->notifications->notifyIdpReviewerForItem(
                $employee,
                (int) $notification['item_id'],
                (int) $notification['next_step'],
            );
        }
    }

    private function sendRejectionNotification(?array $notification): void
    {
        if (! $notification) {
            return;
        }

        $employee = User::find((int) $notification['employee_id']);
        if (! $employee) {
            return;
        }

        $this->notifications->notifyEmployeeIdpStatusUpdate(
            $employee,
            (int) $notification['item_id'],
            (string) $notification['status'],
            (string) $notification['reject_comment'],
        );
    }

    private function reviewableItem(int $itemId): object
    {
        $item = DB::table('idp_items')
            ->where('idp_items.id', $itemId)
            ->select(
                'idp_items.id',
                'idp_items.idp_id',
                'idp_items.status',
                'idp_items.submission_version',
                'idp_items.current_review_step'
            )
            ->lockForUpdate()
            ->first();

        if (! $item) {
            throw ValidationException::withMessages([
                'idpItemId' => 'ไม่พบแผนสมรรถนะ',
            ]);
        }

        // PostgreSQL cannot apply FOR UPDATE to the nullable side of an outer join.
        // Lock the canonical idp_items row first, then read its immutable review context.
        $context = DB::table('idps')
            ->join('users', 'idps.user_id', '=', 'users.id')
            ->where('idps.id', $item->idp_id)
            ->select(
                'users.id as user_id',
                'idps.assessment_round_id'
            )
            ->first();

        if (! $context) {
            throw ValidationException::withMessages([
                'idpItemId' => 'ไม่พบข้อมูลเจ้าของแผนสมรรถนะ',
            ]);
        }

        $item->user_id = $context->user_id;
        $item->assessment_round_id = $context->assessment_round_id;

        $this->reviewWorkflow->assertCurrentReviewer($item, (int) auth()->id());

        return $item;
    }

    private function recordDecision(
        object $item,
        int $step,
        string $decision,
        ?string $comment,
        $decidedAt
    ): void {
        DB::table('idp_item_reviews')->insert([
            'idp_item_id' => $item->id,
            'submission_version' => $item->submission_version,
            'review_step' => $step,
            'reviewer_id' => auth()->id(),
            'decision' => $decision,
            'comment' => $comment,
            'decided_at' => $decidedAt,
            'created_at' => $decidedAt,
            'updated_at' => $decidedAt,
        ]);
    }
}
