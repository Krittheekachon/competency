<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Director-only IDP routing; normal IDP chains and decision tables retain their semantics. */
class DirectorParallelIdpService
{
    public function context(int $itemId): ?object
    {
        return DB::table('idp_items')->join('idps', 'idps.id', '=', 'idp_items.idp_id')
            ->where('idp_items.id', $itemId)->first(['idp_items.*', 'idps.user_id', 'idps.assessment_round_id']);
    }

    public function navigation(User $actor): ?string
    {
        if (! $actor->is_active) {
            return null;
        }
        $configured = DB::table('director_idp_routes')->where('enabled', true)->where(function ($q) use ($actor) {
            $q->where('user_id', $actor->id)->orWhereIn('id', DB::table('director_idp_route_members')->where('reviewer_id', $actor->id)->select('route_id'));
            $q->orWhere('dean_id', $actor->id);
        })->exists();
        $frozen = DB::table('director_idp_attempts')->where(function ($q) use ($actor) {
            $q->where('user_id', $actor->id)->orWhereJsonContains('snapshot->reviewerIds', $actor->id);
            $q->orWhere('snapshot->deanId', $actor->id);
        })->exists();

        return $configured || $frozen ? route('director-idp.review') : null;
    }

    public function configured(object $owner): bool
    {
        if (! $owner instanceof User && empty($owner->user_id) && empty($owner->assessment_round_id)) {
            return false;
        }
        $user = $owner instanceof User ? $owner : User::find((int) ($owner->user_id ?? $owner->id ?? 0));
        if (! $user?->hasRole('director')) {
            return false;
        }
        $round = (int) ($owner->assessment_round_id ?? DB::table('assessment_rounds')->where('is_active', true)->orderByDesc('id')->value('id'));

        return DB::table('director_idp_routes')->where('user_id', $user->id)->where('assessment_round_id', $round)->where('enabled', true)->exists()
            || DB::table('director_idp_attempts')->where('user_id', $user->id)->where('assessment_round_id', $round)->exists();
    }

    private function routing(int $userId, int $round): array
    {
        $first = DB::table('director_idp_attempts')->where('user_id', $userId)->where('assessment_round_id', $round)->orderBy('id')->first();
        if ($first) {
            return json_decode($first->snapshot, true);
        }
        $route = DB::table('director_idp_routes')->where('user_id', $userId)->where('assessment_round_id', $round)->where('enabled', true)->first();
        if (! $route) {
            $this->invalid('ยังไม่ได้กำหนดผู้ประเมิน IDP ของ ผอ. สำหรับรอบนี้');
        }

        return ['reviewerIds' => DB::table('director_idp_route_members')->where('route_id', $route->id)->orderBy('id')->pluck('reviewer_id')->map(fn ($id) => (int) $id)->all(), 'deanId' => (int) $route->dean_id];
    }

    private function validRouting(array $s): bool
    {
        $ids = $s['reviewerIds'] ?? null;

        return is_array($ids) && array_is_list($ids) && count($ids) >= 2
            && collect($ids)->every(fn ($id) => is_int($id) && $id > 0)
            && count(array_unique($ids)) === count($ids) && is_int($s['deanId'] ?? null) && $s['deanId'] > 0
            && ! in_array($s['deanId'], $ids, true);
    }

    public function steps(object $owner): array
    {
        if (! $this->configured($owner)) {
            return [];
        }
        $s = $this->routing((int) ($owner->user_id ?? $owner->id), (int) ($owner->assessment_round_id ?? DB::table('assessment_rounds')->where('is_active', true)->orderByDesc('id')->value('id')));
        if (! $this->validRouting($s)) {
            return [];
        }

        return collect([...$s['reviewerIds'], $s['deanId']])->map(function ($id) use ($s) {
            $user = User::find($id);
            $step = $id === $s['deanId'] ? 2 : 1;

            return ['id' => $id, 'reviewer_id' => $id, 'reviewerId' => $id, 'step' => $step, 'stepOrder' => $step, 'name' => $user?->name, 'position' => $user?->position, 'parallel' => $step === 1];
        })->all();
    }

    public function configure(User $admin, int $directorId, array $data): void
    {
        abort_unless($admin->isAdmin(), 403);
        Validator::make($data, ['assessment_round_id' => 'required|integer|exists:assessment_rounds,id', 'reviewer_ids' => 'required|array|min:2', 'reviewer_ids.*' => 'required|integer|distinct|exists:users,id', 'dean_id' => 'required|integer|exists:users,id', 'enabled' => 'required|boolean'], ['reviewer_ids.min' => 'กรุณาเลือกผู้ประเมินอย่างน้อย 2 คน'])->validate();
        $director = User::findOrFail($directorId);
        $ids = array_values(array_map('intval', $data['reviewer_ids']));
        $dean = User::findOrFail($data['dean_id']);
        if (! $director->hasRole('director') || ! $director->is_active || ! $dean->is_active || $director->id === $dean->id || in_array($directorId, $ids, true) || in_array($dean->id, $ids, true) || User::whereIn('id', $ids)->where('is_active', true)->count() !== count($ids)) {
            $this->invalid('ผู้ประเมินต้องเปิดใช้งาน ไม่ซ้ำกัน และไม่ใช่ ผอ. หรือผู้อนุมัติสุดท้ายที่เลือก');
        }
        DB::transaction(function () use ($admin, $directorId, $data, $ids, $dean) {
            DB::table('users')->where('id', $directorId)->lockForUpdate()->first();
            if (DB::table('director_idp_attempts')->where('user_id', $directorId)->where('assessment_round_id', $data['assessment_round_id'])->exists()
                || DB::table('idp_items')->join('idps', 'idps.id', '=', 'idp_items.idp_id')->where('idps.user_id', $directorId)->where('idps.assessment_round_id', $data['assessment_round_id'])->where('idp_items.submission_version', '>', 0)->exists()) {
                $this->invalid('เริ่มส่ง IDP แล้ว ไม่สามารถเปลี่ยนรายชื่อหรือรูปแบบของรอบนี้ได้');
            }
            DB::table('director_idp_routes')->updateOrInsert(['user_id' => $directorId, 'assessment_round_id' => $data['assessment_round_id']], ['dean_id' => $dean->id, 'enabled' => $data['enabled'], 'created_at' => now(), 'updated_at' => now()]);
            $route = DB::table('director_idp_routes')->where('user_id', $directorId)->where('assessment_round_id', $data['assessment_round_id'])->first();
            DB::table('director_idp_route_members')->where('route_id', $route->id)->delete();
            foreach ($ids as $id) {
                DB::table('director_idp_route_members')->insert(['route_id' => $route->id, 'reviewer_id' => $id]);
            }
            $this->audit($directorId, $admin->id, null, 'configured', $data);
        });
    }

    public function settings(): array
    {
        $users = User::where('is_active', true)->with('role')->get()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'roleKey' => $u->role?->key ?: $u->role_key])->all();
        $base = ['enabled' => true, 'users' => $users, 'reviewers' => $users,
            'directors' => array_values(array_filter($users, fn ($u) => $u['roleKey'] === 'director')),
            'deans' => $users,
            'rounds' => DB::table('assessment_rounds')->orderByDesc('id')->get(['id', 'name', 'is_active'])->all()];
        $base['routes'] = DB::table('director_idp_routes')->get()->map(fn ($r) => ['directorId' => $r->user_id, 'roundId' => $r->assessment_round_id, 'deanId' => $r->dean_id, 'enabled' => (bool) $r->enabled, 'locked' => DB::table('director_idp_attempts')->where('user_id', $r->user_id)->where('assessment_round_id', $r->assessment_round_id)->exists(), 'reviewerIds' => DB::table('director_idp_route_members')->where('route_id', $r->id)->orderBy('id')->pluck('reviewer_id')->all()])->all();

        return $base;
    }

    public function attempt(string $stage, int $subject, int $version): ?object
    {
        return DB::table('director_idp_attempts')->where('stage', $stage)->where('subject_id', $subject)->where('submission_version', $version)->first();
    }

    /** Called inside the owner's existing submission transaction, after activities/evidence are persisted. */
    public function capture(string $stage, int $subject, int $itemId, int $version): void
    {
        $owner = $this->context($itemId);
        if (! $owner || ! $this->configured($owner)) {
            return;
        }
        DB::table('users')->where('id', $owner->user_id)->lockForUpdate()->first();
        if ($this->attempt($stage, $subject, $version)) {
            return;
        }
        $s = $this->routing($owner->user_id, $owner->assessment_round_id);
        if (! $this->validRouting($s) || in_array((int) $owner->user_id, [...$s['reviewerIds'], $s['deanId']], true)) {
            $this->invalid('ข้อมูลผู้ประเมิน IDP ไม่ถูกต้อง');
        }
        // Preserve actor IDs across all stages and resubmissions; capture this stage's content independently.
        $s = ['reviewerIds' => $s['reviewerIds'], 'deanId' => $s['deanId'], 'goal' => $owner->goal, 'successCriteria' => $owner->success_criteria,
            'activities' => DB::table('idp_activities')->where('idp_item_id', $itemId)->get()->all()];
        if ($stage === 'progress') {
            $s['progress'] = DB::table('idp_activity_updates')->where('id', $subject)->first();
        }
        if ($stage === 'completion') {
            $s['updates'] = DB::table('idp_activity_updates')->join('idp_activities', 'idp_activities.id', '=', 'idp_activity_updates.activity_id')
                ->where('idp_activities.idp_item_id', $itemId)->where('idp_activity_updates.status', 'submitted')->get(['idp_activity_updates.*'])->all();
        }
        $id = DB::table('director_idp_attempts')->insertGetId(['user_id' => $owner->user_id, 'assessment_round_id' => $owner->assessment_round_id, 'idp_item_id' => $itemId,
            'stage' => $stage, 'subject_id' => $subject, 'submission_version' => $version,
            'activity_update_id' => $stage === 'progress' ? $subject : null, 'completion_submission_id' => $stage === 'completion' ? $subject : null,
            'snapshot' => json_encode($s), 'status' => 'parallel_pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($owner->user_id, $owner->user_id, $id, 'submitted', $s);
        DB::afterCommit(fn () => app(NotificationService::class)->notifyDirectorIdpActors(User::findOrFail($owner->user_id), $s['reviewerIds']));
    }

    public function assertActor(object $a, User $actor): array
    {
        $s = json_decode($a->snapshot, true);
        if (! $actor->is_active || ! is_array($s) || ! $this->validRouting($s)) {
            $this->invalid('ไม่มีสิทธิ์ตรวจรายการ IDP นี้');
        }
        $dean = $actor->id === $s['deanId'];
        $complete = DB::table('director_idp_reviews')->where('attempt_id', $a->id)->whereIn('reviewer_id', $s['reviewerIds'])->where('review_step', 1)->where('decision', 'approved')->count() === count($s['reviewerIds']);
        if (($dean && ($a->status !== 'dean_pending' || ! $complete))
            || (! $dean && (! in_array($actor->id, $s['reviewerIds'], true) || $a->status !== 'parallel_pending'))
            || DB::table('director_idp_reviews')->where('attempt_id', $a->id)->where('reviewer_id', $actor->id)->exists()) {
            $this->invalid('รายการไม่ได้อยู่ในขั้นตอนของคุณ หรือคุณส่งผลแล้ว');
        }

        return $s;
    }

    /** Returns true for a reviewer approval that must wait; false lets the existing controller finalize canonically. */
    public function decide(object $a, User $actor, string $decision, array $data): bool
    {
        $a = DB::table('director_idp_attempts')->where('id', $a->id)->lockForUpdate()->first();
        $s = $this->assertActor($a, $actor);
        if ($decision === 'rejected' && blank($data['comment'] ?? null)) {
            $this->invalid('กรุณาระบุเหตุผลที่ส่งกลับ');
        }
        $dean = $actor->id === $s['deanId'];
        DB::table('director_idp_reviews')->insert(['attempt_id' => $a->id, 'reviewer_id' => $actor->id, 'review_step' => $dean ? 2 : 1,
            'decision' => $decision, 'comment' => $data['comment'] ?? null, 'review_data' => json_encode($data), 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $complete = DB::table('director_idp_reviews')->where('attempt_id', $a->id)->whereIn('reviewer_id', $s['reviewerIds'])->where('review_step', 1)->where('decision', 'approved')->count() === count($s['reviewerIds']);
        $status = $decision === 'rejected' ? 'revision_required' : ($dean ? 'approved' : ($complete ? 'dean_pending' : 'parallel_pending'));
        DB::table('director_idp_attempts')->where('id', $a->id)->update(['status' => $status, 'updated_at' => now()]);
        if ($a->stage === 'plan' && $status === 'dean_pending') {
            DB::table('idp_items')->where('id', $a->idp_item_id)->update(['status' => 'review_step_2', 'current_review_step' => 2, 'updated_at' => now()]);
        }
        if ($a->stage === 'completion' && $status === 'dean_pending') {
            DB::table('idp_item_completion_submissions')->where('id', $a->subject_id)->update(['status' => 'review_step_2', 'current_review_step' => 2, 'updated_at' => now()]);
        }
        $this->audit($a->user_id, $actor->id, $a->id, $decision, $data);
        if ($status === 'dean_pending') {
            DB::afterCommit(fn () => app(NotificationService::class)->notifyDirectorIdpActors(User::findOrFail($a->user_id), [$s['deanId']]));
        }

        return ! $dean && $decision === 'approved';
    }

    public function reviewProgress(int $attemptId, User $actor, string $decision, array $data): void
    {
        DB::transaction(function () use ($attemptId, $actor, $decision, $data) {
            $a = DB::table('director_idp_attempts')->where('id', $attemptId)->first();
            abort_unless($a && $a->stage === 'progress', 404);
            $update = DB::table('idp_activity_updates')->where('id', $a->subject_id)->lockForUpdate()->first();
            if (! $update || (int) $update->submission_version !== (int) $a->submission_version || $update->status !== 'submitted') {
                $this->invalid('รายการความก้าวหน้านี้ไม่ใช่รอบส่งปัจจุบัน');
            }
            $pending = $this->decide($a, $actor, $decision, $data);
            if ($decision === 'rejected') {
                DB::table('idp_activity_updates')->where('id', $update->id)->update(['status' => 'draft', 'approved_at' => null, 'updated_at' => now()]);
                DB::afterCommit(fn () => app(NotificationService::class)->notifyEmployeeIdpProgressReturned(User::findOrFail($a->user_id), $a->idp_item_id, $data['comment']));
            } elseif (! $pending) {
                DB::table('idp_activity_updates')->where('id', $update->id)->update(['approved_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    public function assertProgressApproved(int $itemId): void
    {
        $owner = $this->context($itemId);
        if (! $this->configured($owner)) {
            return;
        }
        $updates = DB::table('idp_activity_updates')->join('idp_activities', 'idp_activities.id', '=', 'idp_activity_updates.activity_id')
            ->where('idp_activities.idp_item_id', $itemId)->where('idp_activity_updates.status', 'submitted')->get(['idp_activity_updates.id', 'idp_activity_updates.submission_version']);
        foreach ($updates as $u) {
            if ($this->attempt('progress', $u->id, $u->submission_version)?->status !== 'approved') {
                $this->invalid('ต้องรออนุมัติความก้าวหน้าครบทุกคนและผู้อนุมัติสุดท้ายก่อนส่งปิดแผน');
            }
        }
    }

    public function canViewUpdate(User $actor, int $updateId, int $version): bool
    {
        $attempt = $this->attempt('progress', $updateId, $version);
        if (! $attempt || ! $actor->is_active) {
            return false;
        }
        if ((int) $attempt->user_id === $actor->id) {
            return true;
        }
        $s = json_decode($attempt->snapshot, true);
        if (! is_array($s) || ! $this->validRouting($s)) {
            return false;
        }
        if (in_array($actor->id, $s['reviewerIds'], true)) {
            return true;
        }

        return $actor->id === $s['deanId']
            && DB::table('director_idp_reviews')->where('attempt_id', $attempt->id)->where('review_step', 1)->where('decision', 'approved')->whereIn('reviewer_id', $s['reviewerIds'])->count() === count($s['reviewerIds']);
    }

    public function inbox(User $actor): array
    {
        if (! $actor->is_active) {
            return [];
        }
        $items = [];
        foreach (DB::table('director_idp_attempts')->orderByDesc('id')->get() as $a) {
            $s = json_decode($a->snapshot, true);
            if (! is_array($s) || ! $this->validRouting($s)) {
                continue;
            }
            $isDean = $actor->id === $s['deanId'];
            $isReviewer = in_array($actor->id, $s['reviewerIds'], true);
            if (! $isDean && ! $isReviewer && $actor->id !== (int) $a->user_id) {
                continue;
            }
            $reviews = DB::table('director_idp_reviews')->where('attempt_id', $a->id)->get();
            $completed = $reviews->where('review_step', 1)->where('decision', 'approved')->whereIn('reviewer_id', $s['reviewerIds'])->pluck('reviewer_id')->all();
            $all = count($completed) === count($s['reviewerIds']);
            $names = User::whereIn('id', [...$s['reviewerIds'], $s['deanId']])->pluck('name', 'id');
            $visible = $isReviewer || ($isDean && $all);
            $updateIds = $a->stage === 'progress' ? [$a->subject_id] : array_column($s['updates'] ?? [], 'id');
            $evidences = $visible ? DB::table('idp_activity_update_evidences')->whereIn('activity_update_id', $updateIds)->get()->map(fn ($e) => ['id' => $e->public_id, 'name' => $e->original_name ?: ($e->description ?: 'หลักฐานประกอบ'), 'url' => $e->kind === 'link' ? $e->url : route('idp-progress.evidence.show', $e->public_id)])->all() : [];
            $completion = $a->stage === 'completion' ? DB::table('idp_item_completion_submissions')->where('id', $a->subject_id)->first() : null;
            $items[] = ['id' => $a->id, 'stage' => $a->stage, 'status' => $a->status, 'itemId' => $a->idp_item_id, 'completionPublicId' => $completion?->public_id,
                'directorName' => User::find($a->user_id)?->name, 'roundName' => DB::table('assessment_rounds')->where('id', $a->assessment_round_id)->value('name'),
                'version' => $a->submission_version, 'actorRole' => $isDean ? 'dean' : ($isReviewer ? 'reviewer' : 'director'),
                'evidences' => $evidences,
                'returnReason' => (int) $a->user_id === $actor->id ? $reviews->firstWhere('decision', 'rejected')?->comment : null,
                'completedCount' => count($completed), 'totalCount' => count($s['reviewerIds']),
                'reviewerProgress' => collect($s['reviewerIds'])->map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? '', 'submitted' => in_array($id, $completed)])->all(),
                'canReview' => ($isDean ? $a->status === 'dean_pending' && $all : $isReviewer && $a->status === 'parallel_pending') && ! $reviews->contains('reviewer_id', $actor->id),
                'content' => $visible ? collect($s)->except(['reviewerIds', 'deanId'])->all() : null,
                'results' => $isDean && $all ? $reviews->map(fn ($r) => ['name' => $names[$r->reviewer_id] ?? '', 'decision' => $r->decision, 'comment' => $r->comment, 'reviewData' => json_decode($r->review_data, true)])->all() : [],
            ];
        }

        return $items;
    }

    private function audit(int $user, int $actor, ?int $attempt, string $action, array $payload): void
    {
        DB::table('director_idp_audits')->insert(['user_id' => $user, 'actor_id' => $actor, 'attempt_id' => $attempt, 'action' => $action, 'payload' => json_encode($payload), 'created_at' => now()]);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['item' => $message]);
    }
}
