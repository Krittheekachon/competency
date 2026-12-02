<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompetencyLifecycleService
{
    public function enabled(): bool
    {
        return (bool) config('competency_lifecycle.enabled', false);
    }

    /** Opened means the explicit is_active flag, independent of expired assessment windows. */
    public function openedRound(): ?object
    {
        $rounds = DB::table('assessment_rounds')->where('is_active', true)->get();
        if ($rounds->count() > 1) {
            throw ValidationException::withMessages(['effective_round_id' => 'มีรอบเปิดอยู่มากกว่าหนึ่งรอบ กรุณาตรวจสอบการตั้งค่ารอบ']);
        }

        return $rounds->first();
    }

    /** Dates define chronology. Creation time distinguishes same-day rounds, never IDs. */
    public static function roundKey(object $round): string
    {
        return substr((string) ($round->self_assess_start ?? ''), 0, 10).'|'.($round->created_at ?? '');
    }

    public function statusForRound(int $competencyId, int $roundId): string
    {
        return in_array($competencyId, $this->retiredIds($roundId, [$competencyId]), true) ? 'retired' : 'active';
    }

    public function retiredIds(int $roundId, ?array $competencyIds = null): array
    {
        if (! $this->enabled() || $roundId <= 0 || $competencyIds === []) {
            return [];
        }
        $round = DB::table('assessment_rounds')->where('id', $roundId)->first();
        if (! $round) {
            return [];
        }
        $events = DB::table('competency_status_events')
            ->when($competencyIds !== null, fn ($query) => $query->whereIn('competency_id', $competencyIds))
            ->orderBy('effective_starts_on')->orderBy('effective_round_created_at')->orderBy('id')->get();
        $statuses = [];
        $keysByCompetency = [];
        foreach ($events as $event) {
            foreach (json_decode($event->round_keys, true, flags: JSON_THROW_ON_ERROR) as $id => $key) {
                $keysByCompetency[$event->competency_id][$id] ??= $key;
            }
        }
        foreach ($events as $event) {
            $key = $event->effective_starts_on.'|'.($event->effective_round_created_at ?? '');
            $targetKey = $keysByCompetency[$event->competency_id][$roundId] ?? self::roundKey($round);
            if ((int) $event->effective_round_id === $roundId || $key <= $targetKey) {
                $statuses[(int) $event->competency_id] = $event->to_status;
            }
        }

        return array_keys(array_filter($statuses, fn ($status) => $status === 'retired'));
    }

    private function roundKeys(int $competencyId): array
    {
        $keys = [];
        foreach (DB::table('competency_status_events')->where('competency_id', $competencyId)->orderBy('id')->pluck('round_keys') as $context) {
            foreach (json_decode($context, true, flags: JSON_THROW_ON_ERROR) as $id => $key) {
                $keys[$id] ??= $key;
            }
        }
        foreach (DB::table('assessment_rounds')->get(['id', 'self_assess_start', 'created_at']) as $round) {
            if ($round->self_assess_start) {
                $keys[$round->id] ??= self::roundKey($round);
            }
        }
        ksort($keys, SORT_NUMERIC);

        return $keys;
    }

    /** Retained submitted topics still need their existing evidence/read-only UI. */
    public function hiddenSelfAssessmentIds(int $userId, int $roundId): array
    {
        $ids = $this->retiredIds($roundId);
        if ($ids === []) {
            return [];
        }
        $retained = DB::table('assessments')->where('user_id', $userId)->where('assessment_round_id', $roundId)
            ->whereIn('competency_id', $ids)->get(['competency_id', 'status'])
            ->filter(fn ($assessment) => app(RetiredAssessmentPolicy::class)->canReview($assessment->status))
            ->pluck('competency_id')->all();

        return array_values(array_diff($ids, $retained));
    }

    public function hasEvents(int $competencyId): bool
    {
        return $this->enabled() && DB::table('competency_status_events')->where('competency_id', $competencyId)->exists();
    }

    public function assertAssignable(array $competencyIds, int $roundId): void
    {
        if ($this->retiredIds($roundId, $competencyIds) !== []) {
            throw ValidationException::withMessages(['competency_id' => 'หัวข้อที่เลือกมีสมรรถนะเลิกใช้ในรอบนี้ กรุณาเลือกหัวข้อที่เปิดใช้งาน']);
        }
    }

    public function assertCopyRoundDated(int $roundId, array $competencyIds, string $field): void
    {
        if ($this->enabled() && $competencyIds !== []
            && ! DB::table('assessment_rounds')->where('id', $roundId)->value('self_assess_start')
            && DB::table('competency_status_events')->whereIn('competency_id', $competencyIds)->exists()) {
            throw ValidationException::withMessages([$field => 'กรุณากำหนดวันเริ่มของรอบปลายทางก่อนคัดลอก เพื่อระบุสถานะสมรรถนะตามรอบได้']);
        }
    }

    /** Call inside the writer's transaction; shares retirement's serialization lock. */
    public function lockCompetencies(array $competencyIds): void
    {
        if ($this->enabled() && $competencyIds !== []) {
            DB::table('competencies')->whereIn('id', $competencyIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    public function assertSelfAssessmentAllowed(int $competencyId, int $roundId): void
    {
        if ($this->statusForRound($competencyId, $roundId) === 'retired') {
            throw ValidationException::withMessages(['assessment' => 'หัวข้อนี้เลิกใช้ในรอบนี้แล้ว ไม่สามารถบันทึกหรือส่งการประเมินได้']);
        }
    }

    private function targetRound(int $roundId, string $action, int $competencyId): object
    {
        $round = DB::table('assessment_rounds')->where('id', $roundId)->first();
        $opened = $this->openedRound();
        $isOpened = $round && $opened && (int) $round->id === (int) $opened->id;
        $future = $round && ! $round->is_active && ! $round->closed_at
            && $round->self_assess_start && substr($round->self_assess_start, 0, 10) > now()->toDateString();
        if (! $round || (! $isOpened && ! $future) || ($action === 'retire' && $opened && ! $isOpened)) {
            throw ValidationException::withMessages(['effective_round_id' => 'กรุณาเลือกรอบที่เริ่มมีผล หากไม่มีรอบอนาคตให้ HR สร้างรอบก่อน']);
        }
        if (! $round->self_assess_start) {
            throw ValidationException::withMessages(['effective_round_id' => 'กรุณาให้ HR กำหนดวันเริ่มของรอบก่อน']);
        }
        if ($action === 'reactivate' && $isOpened && app(CompetencyRetirementImpactService::class)->forRound($competencyId, $round)['requiresAcknowledgement']) {
            throw ValidationException::withMessages(['effective_round_id' => 'หัวข้อนี้มีผู้เริ่มประเมินแล้ว กรุณาเลือกรอบอนาคต']);
        }

        return $round;
    }

    private function authorize(User $actor, string $action): void
    {
        abort_unless($this->enabled(), 404);
        abort_unless(in_array($action, ['retire', 'reactivate'], true), 422);
        abort_unless($actor->hasRole($action === 'retire' ? 'admin' : 'hr'), 403);
    }

    public function preview(User $actor, int $competencyId, int $roundId, string $action): array
    {
        $this->authorize($actor, $action);
        $competency = DB::table('competencies')->where('id', $competencyId)->firstOrFail();
        $round = $this->targetRound($roundId, $action, $competencyId);
        $status = $this->statusForRound($competencyId, $roundId);
        $impact = app(CompetencyRetirementImpactService::class)->forRound($competencyId, $round);
        $lastEvent = DB::table('competency_status_events')->where('competency_id', $competencyId)->max('id');
        $token = hash_hmac('sha256', json_encode([$competencyId, $roundId, $action, $status, $lastEvent, $impact['revision'], $competency, $round, $this->roundKeys($competencyId)], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return [
            'competency' => ['id' => $competencyId, 'name' => $competency->name],
            'round' => ['id' => (int) $round->id, 'name' => $round->name],
            'status' => $status, 'impact' => $impact['impact'],
            'requiresAcknowledgement' => $impact['requiresAcknowledgement'], 'impactToken' => $token,
        ];
    }

    public function change(User $actor, int $competencyId, int $roundId, string $action, string $reason, string $token, bool $acknowledged): object
    {
        $this->authorize($actor, $action);

        return DB::transaction(function () use ($actor, $competencyId, $roundId, $action, $reason, $token, $acknowledged) {
            DB::table('competencies')->where('id', $competencyId)->lockForUpdate()->firstOrFail();
            DB::table('assessment_rounds')->where('id', $roundId)->lockForUpdate()->firstOrFail();
            $preview = $this->preview($actor, $competencyId, $roundId, $action);
            if (! hash_equals($preview['impactToken'], $token)) {
                throw ValidationException::withMessages(['impact_token' => 'ข้อมูลผลกระทบเปลี่ยนแล้ว กรุณาตรวจข้อมูลล่าสุดและยืนยันอีกครั้ง']);
            }
            if (trim($reason) === '') {
                throw ValidationException::withMessages(['reason' => 'กรุณาระบุเหตุผล']);
            }
            if ($preview['requiresAcknowledgement'] && ! $acknowledged) {
                throw ValidationException::withMessages(['acknowledge_in_progress' => 'กรุณายืนยันว่าเข้าใจผลกระทบต่อรอบที่กำลังดำเนินการ']);
            }
            $next = $action === 'retire' ? 'retired' : 'active';
            if ($next === $preview['status']) {
                throw ValidationException::withMessages(['status' => 'สถานะนี้ถูกบันทึกแล้ว กรุณาโหลดข้อมูลใหม่']);
            }
            $round = $this->targetRound($roundId, $action, $competencyId);
            $keys = $this->roundKeys($competencyId);
            [$startsOn, $createdAt] = explode('|', $keys[$roundId], 2);
            $id = DB::table('competency_status_events')->insertGetId([
                'competency_id' => $competencyId, 'actor_id' => $actor->id,
                'effective_round_id' => $roundId, 'effective_starts_on' => $startsOn,
                'effective_round_created_at' => $createdAt ?: null, 'round_keys' => json_encode($keys, JSON_THROW_ON_ERROR),
                'from_status' => $preview['status'], 'to_status' => $next,
                'reason' => trim($reason), 'recorded_at' => now(),
            ]);

            return DB::table('competency_status_events')->where('id', $id)->first();
        });
    }

    public function dashboardPayload(User $actor): array
    {
        $rounds = DB::table('assessment_rounds')->orderBy('self_assess_start')->orderBy('created_at')->get();

        return [
            'enabled' => true, 'role' => $actor->hasRole('admin') ? 'admin' : 'hr',
            'openedRoundId' => $this->openedRound()?->id,
            'rounds' => $rounds->filter(fn ($round) => $round->is_active || (! $round->closed_at && $round->self_assess_start > now()->toDateString()))
                ->map(fn ($round) => ['id' => (int) $round->id, 'name' => $round->name])->values()->all(),
            'retiredIdsByRound' => $rounds->mapWithKeys(fn ($round) => [(int) $round->id => $this->retiredIds((int) $round->id)])->all(),
        ];
    }
}
