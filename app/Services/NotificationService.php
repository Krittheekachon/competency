<?php

namespace App\Services;

use App\Mail\AssessmentStatusUpdateMail;
use App\Mail\AssessmentSubmittedMail;
use App\Mail\FcTopicSelectionStatusUpdateMail;
use App\Mail\FcTopicSelectionSubmittedMail;
use App\Mail\IdpProgressApprovedMail;
use App\Mail\IdpProgressReturnedMail;
use App\Mail\IdpProgressSubmittedMail;
use App\Mail\IdpStatusUpdateMail;
use App\Mail\IdpSubmittedMail;
use App\Mail\ReminderAssessMail;
use App\Mail\RoleNotificationMail;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

class NotificationService
{
    public function notifyDirectorIdpActors(User $director, array $reviewerIds): void
    {
        foreach (User::whereIn('id', $reviewerIds)->where('is_active', true)->get() as $reviewer) {
            $this->sendToUser($reviewer, new IdpSubmittedMail($director, 'IDP ของ ผอ.', route('director-idp.review')));
        }
    }
    public function notifyDirectorParallelReview(User $director, array $reviewerIds): void
    {
        foreach (User::query()->whereIn('id', array_unique($reviewerIds))->where('is_active', true)->get() as $reviewer) {
            $this->sendToUser($reviewer, new AssessmentSubmittedMail($director, 'ผลประเมินของ ผอ.', route('director-parallel.review')));
        }
    }

    public function __construct(
        private NotificationDigestService $digest,
        private ReviewerChainResolver $reviewerChainResolver,
        private PositionTitleResolver $positionTitles,
        private NotificationRecipientResolver $recipientResolver,
    ) {}

    public function notifyFirstReviewerOnSubmit(User $employee, string $competencyName): void
    {
        $reviewer = $this->reviewerForAssessmentStep($employee, 1);

        $this->sendToUser(
            $reviewer,
            new AssessmentSubmittedMail($employee, $competencyName, $this->dashboardUrl()),
        );
    }

    public function notifyNextReviewerForAssessment(User $employee, string $competencyName, string $pendingStatus): void
    {
        $reviewer = $this->reviewerForAssessmentStatus($employee, $pendingStatus);

        $this->sendToUser(
            $reviewer,
            new AssessmentSubmittedMail($employee, $competencyName, $this->dashboardUrl()),
        );
    }

    private function reviewerForAssessmentStatus(User $employee, string $pendingStatus): ?User
    {
        $step = match (true) {
            $pendingStatus === 'self_submitted' => 1,
            $pendingStatus === 'unit_evaluated' => 2,
            $pendingStatus === 'dept_evaluated' => 3,
            (bool) preg_match('/^review_step_(\d+)$/', $pendingStatus, $matches) => (int) $matches[1],
            default => null,
        };

        return $step ? $this->reviewerForAssessmentStep($employee, $step) : null;
    }

    private function reviewerForAssessmentStep(User $employee, int $step): ?User
    {
        $reviewerId = collect($this->reviewerChainResolver->stepsForUser($employee))
            ->first(fn (array $item): bool => (int) $item['step'] === $step)['reviewer_id'] ?? null;

        return $reviewerId ? User::find((int) $reviewerId) : null;
    }

    private function reviewerForIdpStep(User $employee, int $step): ?User
    {
        $reviewerId = collect($this->reviewerChainResolver->stepsForUser($employee, 'idp'))
            ->first(fn (array $item): bool => (int) $item['step'] === $step)['reviewer_id'] ?? null;

        return $reviewerId ? User::find((int) $reviewerId) : null;
    }

    private function idpItemNotificationContext(int $idpItemId): ?object
    {
        return DB::table('idp_items')
            ->leftJoin('competency_gaps', 'idp_items.competency_gap_id', '=', 'competency_gaps.id')
            ->leftJoin('competencies', 'competency_gaps.competency_id', '=', 'competencies.id')
            ->where('idp_items.id', $idpItemId)
            ->select(
                'idp_items.id',
                'idp_items.current_review_step',
                'idp_items.status',
                DB::raw("CASE WHEN idp_items.behavior_key = '".FacultyIdpPlanService::BEHAVIOR_KEY."' THEN 'แผนพัฒนารายบุคคล' ELSE competencies.name END as competency_name"),
            )
            ->first();
    }

    private function fcTopicSelectionNotificationContext(int $selectionId): ?object
    {
        $selection = DB::table('fc_topic_selections')
            ->where('id', $selectionId)
            ->first(['id', 'submitted_to', 'status']);

        if (! $selection) {
            return null;
        }

        $selection->topic_names = DB::table('fc_topic_selection_items')
            ->join('competencies', 'fc_topic_selection_items.competency_id', '=', 'competencies.id')
            ->where('fc_topic_selection_items.fc_topic_selection_id', $selectionId)
            ->orderBy('competencies.code')
            ->pluck('competencies.name')
            ->filter()
            ->values()
            ->all();

        return $selection;
    }

    public function notifyAdminIncompleteUser(User $user): void
    {
        if (! $this->isNotificationEnabled()) {
            return;
        }

        $this->digest->queueIncompleteUser($user);
    }

    public function notifyAdminNewUser(User $user): void
    {
        if (! $this->isNotificationEnabled()) {
            return;
        }

        $this->digest->queueIncompleteUser($user);

        if ($this->hasUnmappedPositionCompetency($user)) {
            $this->digest->queueUserWithUnmappedPosition($user);
        }

        return;

        $this->sendToUsers(
            $this->usersWithRole('admin')->get(),
            fn () => new RoleNotificationMail(
                'มีผู้ใช้งานใหม่ในระบบ',
                'มีผู้ใช้งานใหม่',
                "{$user->name} ถูกเพิ่มเข้าสู่ระบบแล้ว กรุณาตรวจสอบข้อมูลผู้ใช้งานและสิทธิ์การใช้งานให้ถูกต้อง",
                'เปิดหน้าจัดการผู้ใช้งาน',
                $this->dashboardUrl(),
            ),
        );
    }

    public function notifyAdminMissingExpectation(string $groupName): void
    {
        $this->sendToUsers(
            $this->usersWithRole('admin')->get(),
            fn () => new RoleNotificationMail(
                'มีกลุ่มงานที่ยังไม่ได้กำหนดค่าความคาดหวัง',
                'กลุ่มงานยังไม่ได้กำหนดค่าความคาดหวัง',
                "กลุ่มงาน {$groupName} ยังไม่มีการกำหนดค่าความคาดหวัง กรุณาตรวจสอบการตั้งค่าก่อนเปิดรอบการประเมิน",
                'เปิดหน้าตั้งค่า',
                $this->dashboardUrl(),
            ),
        );
    }

    public function notifyHrUnmappedPosition(string $positionName): void
    {
        if (! $this->isNotificationEnabled()) {
            return;
        }

        $this->digest->queueUnmappedPosition($positionName);
    }

    public function notifyHrUserWithUnmappedPosition(User $user): void
    {
        if (! $this->isNotificationEnabled()) {
            return;
        }

        $this->digest->queueUserWithUnmappedPosition($user);
    }

    public function remindPendingEmployees(): void
    {
        $employees = $this->usersWithAnyRole(['employee', 'hr', 'supervisor', 'dept_head', 'division_head', 'academic_department_head', 'deputy_dean', 'assistant_dean'])
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('assessments')
                    ->whereColumn('assessments.user_id', 'users.id')
                    ->where('assessments.status', '!=', 'draft');
            })
            ->get();

        $this->sendToUsers(
            $employees,
            fn (User $employee) => new ReminderAssessMail($employee, $this->dashboardUrl()),
        );
    }

    public function notifyEmployeeStatusUpdate(User $employee, string $status, string $rejectComment = ''): void
    {
        $this->sendToUser(
            $employee,
            new AssessmentStatusUpdateMail($employee, $status, $this->dashboardUrl(), $rejectComment),
        );
    }

    public function notifyFcTopicSelectionSubmitted(User $employee, int $selectionId): void
    {
        $context = $this->fcTopicSelectionNotificationContext($selectionId);
        $reviewer = $context?->submitted_to ? User::find((int) $context->submitted_to) : null;

        $this->sendToUser(
            $reviewer,
            new FcTopicSelectionSubmittedMail(
                $employee,
                $context?->topic_names ?? [],
                $this->dashboardUrl(),
            ),
        );
    }

    public function notifyEmployeeFcTopicSelectionStatusUpdate(User $employee, int $selectionId, string $status, string $comment = ''): void
    {
        $context = $this->fcTopicSelectionNotificationContext($selectionId);

        $this->sendToUser(
            $employee,
            new FcTopicSelectionStatusUpdateMail(
                $employee,
                $context?->topic_names ?? [],
                $status,
                $this->dashboardUrl(),
                $comment,
            ),
        );
    }

    public function notifyIdpReviewerForItem(User $employee, int $idpItemId, ?int $reviewStep = null): void
    {
        if ($employee->hasRole('director')) {
            $itemVersion = (int) DB::table('idp_items')->where('id', $idpItemId)->value('submission_version');
            if (app(DirectorParallelIdpService::class)->attempt('plan', $idpItemId, $itemVersion)) return;
        }
        $item = $this->idpItemNotificationContext($idpItemId);
        $step = $reviewStep ?? (int) ($item?->current_review_step ?? 0);

        if (! $item || $step < 1) {
            return;
        }

        $reviewer = $this->reviewerForIdpStep($employee, $step);

        $this->sendToUser(
            $reviewer,
            new IdpSubmittedMail($employee, $item->competency_name ?: 'แผน IDP', $this->dashboardUrl()),
        );
    }

    public function notifyIdpReviewerOfProgressSubmission(User $employee, int $idpItemId): void
    {
        if ($employee->hasRole('director')) {
            $completion = DB::table('idp_item_completion_submissions')->where('idp_item_id', $idpItemId)->first();
            if ($completion && app(DirectorParallelIdpService::class)->attempt('completion', $completion->id, $completion->submission_version)) return;
        }
        $item = DB::table('idp_items')
            ->leftJoin('competency_gaps', 'idp_items.competency_gap_id', '=', 'competency_gaps.id')
            ->leftJoin('competencies', 'competency_gaps.competency_id', '=', 'competencies.id')
            ->where('idp_items.id', $idpItemId)
            ->select(
                DB::raw("CASE WHEN idp_items.behavior_key = '".FacultyIdpPlanService::BEHAVIOR_KEY."' THEN 'แผนพัฒนารายบุคคล' ELSE competencies.name END as competency_name"),
            )
            ->first();

        if (! $item) {
            return;
        }

        $reviewer = $this->reviewerForIdpStep($employee, 1);
        $this->sendToUser(
            $reviewer,
            new IdpProgressSubmittedMail(
                $employee,
                $item->competency_name ?: 'แผน IDP',
                $this->dashboardUrl(),
            ),
        );
    }

    public function notifyEmployeeIdpProgressReturned(User $employee, int $idpItemId, string $comment): void
    {
        $item = $this->idpItemNotificationContext($idpItemId);

        $this->sendToUser(
            $employee,
            new IdpProgressReturnedMail(
                $employee,
                $item?->competency_name ?: 'แผน IDP',
                $comment,
                $this->dashboardUrl(),
            ),
        );
    }

    public function notifyEmployeeIdpProgressApproved(
        User $employee,
        int $idpItemId,
        string $achievementStatus,
        string $comment = '',
    ): void {
        $item = $this->idpItemNotificationContext($idpItemId);

        $this->sendToUser(
            $employee,
            new IdpProgressApprovedMail(
                $employee,
                $item?->competency_name ?: 'แผน IDP',
                $achievementStatus,
                $comment,
                $this->dashboardUrl(),
            ),
        );
    }

    public function notifyEmployeeIdpStatusUpdate(User $employee, int $idpItemId, string $status, string $rejectComment = ''): void
    {
        $item = $this->idpItemNotificationContext($idpItemId);

        $this->sendToUser(
            $employee,
            new IdpStatusUpdateMail(
                $employee,
                $item?->competency_name ?: 'แผน IDP',
                $status,
                $this->dashboardUrl(),
                $rejectComment,
            ),
        );
    }

    public function isNotificationEnabled(): bool
    {
        if (! config('mail.notifications_enabled', false)) {
            return false;
        }

        return ! app()->environment('local') || Cache::get('dev_notifications_enabled', true) !== false;
    }

    private function dashboardUrl(): string
    {
        return route('dashboard');
    }

    private function usersWithRole(string $roleKey): Builder
    {
        return User::query()->where(function (Builder $query) use ($roleKey): void {
            if (Schema::hasColumn('users', 'role_key')) {
                $query->where('role_key', $roleKey);
            }

            $query->orWhereHas('role', function (Builder $roleQuery) use ($roleKey): void {
                $roleQuery->where(function (Builder $columnQuery) use ($roleKey): void {
                    if (Schema::hasColumn('roles', 'key')) {
                        $columnQuery->orWhere('key', $roleKey);
                    }

                    if (Schema::hasColumn('roles', 'role_key')) {
                        $columnQuery->orWhere('role_key', $roleKey);
                    }
                });
            });
        });
    }

    private function usersWithAnyRole(array $roleKeys): Builder
    {
        return User::query()->where(function (Builder $query) use ($roleKeys): void {
            if (Schema::hasColumn('users', 'role_key')) {
                $query->whereIn('role_key', $roleKeys);
            }

            $query->orWhereHas('role', function (Builder $roleQuery) use ($roleKeys): void {
                $roleQuery->where(function (Builder $columnQuery) use ($roleKeys): void {
                    if (Schema::hasColumn('roles', 'key')) {
                        $columnQuery->orWhereIn('key', $roleKeys);
                    }

                    if (Schema::hasColumn('roles', 'role_key')) {
                        $columnQuery->orWhereIn('role_key', $roleKeys);
                    }
                });
            });
        });
    }

    private function hasUnmappedPositionCompetency(User $user): bool
    {
        if (! Schema::hasTable('position_competencies')) {
            return false;
        }

        $roundId = DB::table('assessment_rounds')
            ->where('is_active', true)
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->value('id');

        if (! $roundId) {
            return false;
        }

        if ($positionTitleId = $this->positionTitles->forUser($user)) {
            return ! DB::table('position_competencies')
                ->where('assessment_round_id', $roundId)
                ->where('position_title_id', $positionTitleId)
                ->exists();
        }

        if (! $user->position || ! Schema::hasTable('positions')) {
            return false;
        }

        $positionId = DB::table('positions')
            ->where('name', $user->position)
            ->value('id');

        return $positionId
            ? ! DB::table('position_competencies')
                ->where('assessment_round_id', $roundId)
                ->where('position_id', $positionId)
                ->exists()
            : false;
    }

    private function sendToUsers(Collection $users, callable $mailableFactory): void
    {
        if (! $this->isNotificationEnabled()) {
            return;
        }

        $users->each(function (User $user) use ($mailableFactory): void {
            $this->sendToUser($user, $mailableFactory($user));
        });
    }

    private function sendToUser(?User $user, $mailable): void
    {
        if (request()->attributes->get('director_audit_in_progress') && DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->sendToUser($user, $mailable));

            return;
        }
        if (! $this->isNotificationEnabled()) {
            return;
        }

        if (! $user) {
            Log::info('Skipped notification email because recipient user is missing.', [
                'mail' => $mailable::class,
            ]);

            return;
        }

        $resolvedRecipient = $this->recipientResolver->recipientsFor($user);
        if (! $resolvedRecipient) {
            Log::info('Skipped notification email because recipient email is missing.', [
                'user_id' => $user->id,
                'intended_recipient' => $user->email,
                'mail' => $mailable::class,
            ]);

            return;
        }

        try {
            Mail::to($resolvedRecipient)->queue($mailable);
            Log::info('Queued notification email.', [
                'user_id' => $user->id,
                'recipient' => $this->recipientResolver->recipientLabelFor($user),
                'intended_recipient' => $user->email,
                'mail' => $mailable::class,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Unable to queue notification email.', [
                'user_id' => $user->id,
                'recipient' => $this->recipientResolver->recipientLabelFor($user),
                'intended_recipient' => $user->email,
                'mail' => $mailable::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
