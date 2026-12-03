<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\OrganizationChartService;
use App\Services\OrganizationReviewerDefaults;
use App\Services\PositionTitleResolver;
use App\Services\ReviewerChainResolver;
use App\Services\ReviewerChainWriter;
use App\Services\ReviewerTemplateResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function __construct(
        private NotificationService $notifications,
        private ReviewerTemplateResolver $reviewerTemplateResolver,
        private PositionTitleResolver $positionTitles,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $user = null;

        DB::transaction(function () use ($data, &$user): void {
            $user = User::create([
                ...$this->userAttributes($data),
                'password' => Hash::make($data['password']),
            ]);

            $this->syncReviewerSteps($user, $data['reviewer_ids'] ?? [], 'assessment', $data['reviewer_scoring'] ?? $this->templateScoring($data['reviewer_template_id'] ?? null));
            $this->syncReviewerSteps($user, $data['idp_reviewer_ids'] ?? [], 'idp');
        });

        $this->notifications->notifyAdminNewUser($user);

        return back()->with('success', 'บันทึกผู้ใช้เรียบร้อยแล้ว');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $usernameProvided = $request->exists('username');
        $data = $this->validatedData($request, $user);

        DB::transaction(function () use ($user, $data, $usernameProvided): void {
            $attributes = $this->userAttributes($data);
            if (! $usernameProvided) {
                unset($attributes['username']);
            }
            if (filled($data['password'] ?? null)) {
                $attributes['password'] = Hash::make($data['password']);
            }
            $user->update($attributes);
            $this->syncReviewerSteps($user, $data['reviewer_ids'] ?? [], 'assessment', $data['reviewer_scoring'] ?? $this->templateScoring($data['reviewer_template_id'] ?? null));
            $this->syncReviewerSteps($user, $data['idp_reviewer_ids'] ?? [], 'idp');

            if (! ($data['preserve_existing_structure'] ?? false)) {
                DB::table('sso_profile_changes')
                    ->where('user_id', $user->id)
                    ->where('status', 'restructure')
                    ->update([
                        'status' => 'applied',
                        'resolution_note' => 'จัดโครงสร้างใหม่เรียบร้อยแล้ว',
                        'resolved_at' => now(),
                        'updated_at' => now(),
                    ]);
            }
        });

        return back()->with('success', 'อัปเดตผู้ใช้เรียบร้อยแล้ว');
    }

    public function updateStatus(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'act' => ['required', 'boolean'],
        ]);

        if ($request->user()?->is($user) && $data['act'] === false) {
            throw ValidationException::withMessages([
                'act' => 'ไม่สามารถระงับบัญชีที่กำลังใช้งานอยู่ได้',
            ]);
        }

        $roleKey = $this->normalizeRoleKey((string) DB::table('roles')->where('id', $user->role_id)->value('key'));
        if ($roleKey === 'admin' && $data['act'] === false) {
            throw ValidationException::withMessages([
                'act' => 'ไม่สามารถระงับบัญชีผู้ดูแลระบบได้',
            ]);
        }

        $user->update([
            'is_active' => $data['act'],
        ]);

        return back()->with('success', 'อัปเดตสถานะผู้ใช้เรียบร้อยแล้ว');
    }

    private function validatedData(Request $request, ?User $user = null): array
    {
        $preserveExistingStructure = $user && $request->boolean('preserve_existing_structure');
        $request->merge([
            'r' => $this->normalizeRoleKey((string) $request->input('r', '')),
            'username' => Str::lower(trim((string) $request->input('username', ''))),
            ...($preserveExistingStructure ? [
                'w' => $user->workline,
                'd' => $user->department,
                'p' => $user->position,
                'l' => $user->level,
            ] : []),
        ]);

        $roleKeys = DB::table('roles')->pluck('key')->all();

        $data = $request->validate([
            'sso' => [
                'required',
                'string',
                'max:50',
                Rule::unique('users', 'sso')->ignore($user?->id),
            ],
            't' => ['nullable', 'string', 'max:30'],
            'fn' => ['required', 'string', 'max:120'],
            'ln' => ['required', 'string', 'max:120'],
            'fe' => ['nullable', 'string', 'max:120'],
            'le' => ['nullable', 'string', 'max:120'],
            'em' => [
                'required',
                'email',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                    $query = DB::table('users')->whereRaw('LOWER(email) = ?', [Str::lower((string) $value)]);
                    if ($user) {
                        $query->where('id', '!=', $user->id);
                    }
                    if ($query->exists()) {
                        $fail('อีเมลนี้ถูกใช้งานแล้ว');
                    }
                },
            ],
            'username' => [
                Rule::requiredIf(fn (): bool => ! $user),
                'nullable',
                'string',
                'min:3',
                'max:50',
                'regex:/^[a-z0-9._-]+$/',
                Rule::unique('users', 'username')->ignore($user?->id),
            ],
            'password' => [
                Rule::requiredIf(fn (): bool => ! $user),
                'nullable',
                'confirmed',
                Password::min(8),
            ],
            'ph' => ['nullable', 'regex:/^0\d{2}-\d{3}-\d{4}$/'],
            'w' => [Rule::excludeIf($preserveExistingStructure), Rule::requiredIf(fn () => $request->input('r') !== 'dean'), 'nullable', 'string', 'max:120'],
            'd' => [Rule::excludeIf($preserveExistingStructure), Rule::requiredIf(fn () => ! in_array($this->normalizeRoleKey((string) $request->input('r')), ['dean', 'director'], true) && ! $this->isManagementExecutive($request->input('r'), $request->input('w'))), 'nullable', 'string', 'max:255'],
            'position_title_id' => ['nullable', 'integer', 'exists:position_titles,id'],
            'p' => [Rule::excludeIf($preserveExistingStructure), Rule::requiredIf(fn () => $this->normalizeRoleKey((string) $request->input('r')) !== 'dean' && ($this->isManagementExecutive($request->input('r'), $request->input('w')) || ! $this->allowsMissingPositionFields($request))), 'nullable', 'string', 'max:120'],
            'l' => [Rule::excludeIf($preserveExistingStructure), Rule::requiredIf(fn () => ! $this->allowsMissingPositionFields($request)
                && app(\App\Services\SsoWorklineNormalizer::class)->structureType($request->input('w')) !== 'management'), 'nullable', 'string', 'max:120'],
            'r' => ['required', Rule::in($roleKeys)],
            'preserve_existing_structure' => ['sometimes', 'boolean'],
            'reviewer_ids' => ['nullable', 'array'],
            'reviewer_ids.*' => ['nullable', 'integer', 'exists:users,id'],
            'reviewer_template_id' => ['nullable', 'integer'],
            'reviewer_scoring' => ['nullable', 'array'],
            'reviewer_scoring.*' => ['nullable', 'array'],
            'reviewer_scoring.*.*' => ['string', Rule::in(['CC', 'FC', 'MC'])],
            'idp_reviewer_ids' => ['nullable', 'array'],
            'idp_reviewer_ids.*' => ['nullable', 'integer', 'exists:users,id'],
            'idp_reviewer_template_id' => ['nullable', 'integer'],
            'act' => ['boolean'],
            'employment_type_id' => ['nullable', 'integer', 'exists:employment_types,id'],
        ], [
            'ph.regex' => 'กรุณากรอกเบอร์โทรศัพท์ในรูปแบบ 0xx-xxx-xxxx',
        ]);

        $this->assertReviewerTemplateIsValid($data['reviewer_template_id'] ?? null, 'assessment', 'reviewer_template_id');
        $this->assertReviewerTemplateIsValid($data['idp_reviewer_template_id'] ?? null, 'idp', 'idp_reviewer_template_id');

        if ($preserveExistingStructure) {
            $data['w'] = $user->workline;
            $data['d'] = $user->department;
            $data['p'] = $user->position;
            $data['l'] = $user->level;
            $data['_position_id'] = $user->position_id;
            $data['_position_title_id'] = $user->position_title_id;
            $data['_level_id'] = $this->canonicalLevelIdForUser($user) ?? $user->level_id;
        } else {
            $data = $this->validatedStructureData($data);
        }
        if ($data['r'] === 'director') {
            $data['d'] = null;
            $data['_position_id'] = null;
        }
        $data['reviewer_ids'] = $this->normalizeReviewerIds($data, $user, 'reviewer_ids', 'reviewer_template_id', 'assessment');
        if ($data['reviewer_ids'] === [] && blank($data['reviewer_template_id'] ?? null)) {
            $organizationUser = $user ?: new User([
                'workline' => $data['w'] ?? '',
                'department' => $data['d'] ?? '',
                'position' => $data['p'] ?? '',
                'position_id' => $data['_position_id'] ?? null,
            ]);
            $defaults = app(OrganizationReviewerDefaults::class)->forUser(
                $organizationUser,
                app(OrganizationChartService::class)->payload(),
            );
            $data['reviewer_ids'] = $defaults['reviewerIds'];
        }
        if ($data['r'] === 'director') {
            $data['reviewer_scoring'] = array_fill_keys($data['reviewer_ids'], ['CC', 'FC', 'MC']);
        }
        $data['idp_reviewer_ids'] = $this->normalizeReviewerIds($data, $user, 'idp_reviewer_ids', 'idp_reviewer_template_id', 'idp');
        if ($data['idp_reviewer_ids'] === [] && blank($data['idp_reviewer_template_id'] ?? null)) {
            $data['idp_reviewer_ids'] = $data['reviewer_ids'];
        }

        return $data;
    }

    private function isManagementExecutive(?string $role, ?string $workline): bool
    {
        return $role === 'director' || (
            in_array($this->normalizeRoleKey((string) $role), ['dean', 'deputy_dean', 'assistant_dean'], true)
            && app(\App\Services\SsoWorklineNormalizer::class)->structureType($workline) === 'management'
        );
    }

    private function allowsMissingPositionFields(Request $request): bool
    {
        $roleKey = $this->normalizeRoleKey((string) $request->input('r', ''));
        if ($roleKey === 'dean') return true;
        if ($this->isManagementExecutive($roleKey, $request->input('w'))) return true;

        // Every support-line user, whatever the role, sits at ฝ่าย > งาน > หน่วย with a position and level.
        return false;
    }

    private function assertReviewerTemplateIsValid(mixed $templateId, string $chainType, string $field): void
    {
        if (! filled($templateId)) {
            return;
        }

        if (! Schema::hasTable('reviewer_chain_templates')) {
            throw ValidationException::withMessages([
                $field => 'กรุณาเลือก template ลำดับที่เปิดใช้งานอยู่',
            ]);
        }

        $query = DB::table('reviewer_chain_templates')
            ->where('id', $templateId)
            ->where('is_active', true);

        if (Schema::hasColumn('reviewer_chain_templates', 'chain_type')) {
            $query->where('chain_type', $chainType);
        }

        if (! $query->exists()) {
            throw ValidationException::withMessages([
                $field => 'กรุณาเลือก template ลำดับที่เปิดใช้งานอยู่',
            ]);
        }
    }

    private function userAttributes(array $data): array
    {
        $roleKey = $this->normalizeRoleKey($data['r']);
        $roleKeyColumn = $this->roleKeyColumn();
        $role = DB::table('roles')->where('key', $roleKey)->first(['id', 'key', $roleKeyColumn]);

        if (! $role) {
            throw ValidationException::withMessages([
                'r' => 'กรุณาเลือกบทบาทในระบบที่กำหนดไว้',
            ]);
        }

        $name = trim($data['fn'].' '.$data['ln']);
        $attributes = [
            'sso' => $data['sso'],
            'username' => $data['username'] ?: null,
            'name' => $name,
            'title' => $data['t'] ?? null,
            'first_name_th' => $data['fn'],
            'last_name_th' => $data['ln'],
            'first_name_en' => $data['fe'] ?? null,
            'last_name_en' => $data['le'] ?? null,
            'email' => $data['em'],
            'phone' => $data['ph'] ?? null,
            'workline' => $data['w'] ?? null,
            'department' => $data['d'] ?? null,
            'position' => $data['p'] ?? null,
            'level' => $data['l'] ?? null,
            'position_id' => $data['_position_id'],
            'position_title_id' => $data['_position_title_id'] ?? ($data['_position_id']
                ? $this->positionTitles->forPositionId((int) $data['_position_id'])
                : null),
            'level_id' => $data['_level_id'],
            'role_id' => $role->id,
            'reviewer_template_id' => $data['reviewer_template_id'] ?? null,
            'is_active' => $data['act'] ?? true,
        ];

        if (Schema::hasColumn('users', 'employment_type_id') && array_key_exists('employment_type_id', $data)) {
            $attributes['employment_type_id'] = $data['employment_type_id'] ?: null;
        }
        if (Schema::hasColumn('users', 'idp_reviewer_template_id')) {
            $attributes['idp_reviewer_template_id'] = $data['idp_reviewer_template_id'] ?? null;
        }

        if (Schema::hasColumn('users', 'role_key')) {
            $attributes['role_key'] = $roleKey;
        }

        return $attributes;
    }

    private function validatedStructureData(array $data): array
    {
        $roleKey = $this->normalizeRoleKey($data['r']);

        if (in_array($roleKey, ['deputy_dean', 'assistant_dean'], true)
            && ! in_array(app(\App\Services\SsoWorklineNormalizer::class)->structureType($data['w'] ?? null), ['academic', 'management'], true)) {
            throw ValidationException::withMessages([
                'w' => 'รองคณบดีและผู้ช่วยคณบดีต้องอยู่ในสายวิชาการหรือสายบริหาร',
            ]);
        }

        if ($roleKey === 'dean' && ! filled($data['w'] ?? null)) {
            $data['w'] = null;
            $data['d'] = null;
            $data['p'] = null;
            $data['l'] = null;
            $data['_position_id'] = null;
            $data['_position_title_id'] = null;
            $data['_level_id'] = null;
            return $data;
        }

        $worklineId = DB::table('worklines')->where('name', $data['w'])->value('id');

        if (! $worklineId) {
            throw ValidationException::withMessages([
                'w' => 'กรุณาเลือกสายงานที่กำหนดไว้ในระบบ',
            ]);
        }

        if ($roleKey === 'dean' && (! $this->isManagementExecutive($roleKey, $data['w']) || blank($data['p'] ?? null))) {
            if (filled($data['w'] ?? null) && ! DB::table('worklines')->where('name', $data['w'])->exists()) {
                throw ValidationException::withMessages(['w' => 'กรุณาเลือกสายงานที่กำหนดไว้ในระบบ']);
            }
            $data['w'] = filled($data['w'] ?? null) ? $data['w'] : null;
            $data['d'] = null;
            $data['p'] = null;
            $data['l'] = null;
            $data['_position_id'] = null;
            $data['_position_title_id'] = null;
            $data['_level_id'] = null;
            return $data;
        }

        if ($this->isManagementExecutive($roleKey, $data['w'])) {
            $titleQuery = DB::table('position_titles')->where('workline_id', $worklineId);
            if (filled($data['position_title_id'] ?? null)) {
                $titleQuery->where('id', $data['position_title_id']);
            } else {
                $titleQuery->where('name', $data['p'] ?? '');
            }
            $titles = $titleQuery->get(['id', 'name']);
            if ($titles->count() !== 1) {
                throw ValidationException::withMessages(['p' => 'กรุณาเลือกตำแหน่งจากทะเบียนของสายบริหารที่เลือก']);
            }
            // An executive keeps the academic department they belong to (optional).
            $homeDepartment = $roleKey === 'director' ? '' : trim((string) ($data['d'] ?? ''));
            if ($homeDepartment !== '' && ! DB::table('job_families')
                ->join('worklines', 'job_families.workline_id', '=', 'worklines.id')
                ->whereIn('worklines.name', ['สายวิชาการ', 'สายงานวิชาการ', 'วิชาการ'])
                ->where('job_families.name', $homeDepartment)
                ->exists()) {
                throw ValidationException::withMessages(['d' => 'กรุณาเลือกภาควิชาที่สังกัดจากสายวิชาการ']);
            }
            $data['d'] = $homeDepartment !== '' ? $homeDepartment : null;
            $data['p'] = $titles->first()->name;
            $data['_position_id'] = null;
            $data['_position_title_id'] = $titles->first()->id;
            $data['_level_id'] = filled($data['l'] ?? null) ? $this->levelIdForWorkline($worklineId, $data['l']) : null;
            $data['l'] = $data['_level_id'] ? $data['l'] : null;
            return $data;
        }

        $departmentPath = array_values(array_filter(array_map('trim', explode(' > ', $data['d']))));
        $usesSupportHierarchy = in_array($data['w'], ['สายสนับสนุน', 'สายงานสนับสนุน'], true)
            && (
                count($departmentPath) === 3
                || DB::table('support_departments')->where('name', $departmentPath[0] ?? '')->exists()
            );

        if ($usesSupportHierarchy) {
            return $this->validatedSupportStructureData($data, (int) $worklineId);
        }

        $jobFamilyName = $this->jobFamilyNameFromDepartment($data['d']);
        $jobFamily = $jobFamilyName
            ? DB::table('job_families')
                ->where('workline_id', $worklineId)
                ->where('name', $jobFamilyName)
                ->first(['id'])
            : null;

        if (! $jobFamily) {
            throw ValidationException::withMessages([
                'd' => 'กรุณาเลือกกลุ่มงานที่กำหนดไว้ในสายงานนี้',
            ]);
        }

        if ($this->normalizeRoleKey($data['r']) === 'dean' && trim((string) ($data['p'] ?? '')) === '') {
            $data['p'] = $jobFamilyName;
        }

        $positionId = $this->positionIdForJobFamily((int) $jobFamily->id, (string) ($data['p'] ?? ''));
        $usesJobFamilyAsPosition = $this->normalizeRoleKey($data['r']) === 'dean'
            && trim((string) ($data['p'] ?? '')) === $jobFamilyName;

        if (! $positionId && ! $usesJobFamilyAsPosition) {
            throw ValidationException::withMessages([
                'p' => 'กรุณาเลือกตำแหน่งที่กำหนดไว้ในกลุ่มงานนี้',
            ]);
        }

        $data['l'] ??= null;
        $levelId = DB::table('levels')
            ->where('workline_id', $worklineId)
            ->where('name', $data['l'])
            ->whereNull('job_family_id')
            ->value('id');

        if (! $levelId && ! (blank($data['l']) && app(\App\Services\SsoWorklineNormalizer::class)->structureType($data['w']) === 'management')) {
            throw ValidationException::withMessages([
                'l' => 'กรุณาเลือกระดับตำแหน่งที่กำหนดไว้ในสายงานนี้',
            ]);
        }

        $data['_position_id'] = $positionId;
        $data['_level_id'] = $levelId;

        return $data;
    }

    private function validatedSupportStructureData(array $data, int $worklineId): array
    {
        // Everyone sits at ฝ่าย > งาน > หน่วย; only a head of งาน (supervisor) stops at ฝ่าย > งาน.
        $path = array_values(array_filter(array_map('trim', explode(' > ', $data['d']))));
        $isWorkHead = in_array($data['r'] ?? null, \App\Services\SupportUnitResolver::WORK_LEVEL_ROLES, true);
        if (count($path) !== 3 && ! ($isWorkHead && count($path) === 2)) {
            throw ValidationException::withMessages(['d' => $isWorkHead
                ? 'กรุณาเลือกฝ่ายและงานที่ดูแล'
                : 'กรุณาเลือกฝ่าย งาน และหน่วยให้ครบถ้วน']);
        }

        $divisionName = $path[0];
        $workName = $path[1];
        $unitName = $path[2] ?? null;
        if (! app(\App\Services\SupportUnitResolver::class)->isPlaced($data['d'], $data['r'] ?? null)) {
            throw ValidationException::withMessages(['d' => $unitName === null
                ? 'กรุณาเลือกงานที่กำหนดไว้ในฝ่ายนี้'
                : 'กรุณาเลือกหน่วยที่กำหนดไว้ในฝ่ายและงานนี้']);
        }

        [$positionId, $levelId] = $this->validatePositionAndLevelForSupportWork($data, $worklineId, $divisionName, $workName, $unitName);

        $data['_position_id'] = $positionId;
        $data['_level_id'] = $levelId;

        return $data;
    }

    private function validatePositionAndLevelForSupportWork(array $data, int $worklineId, string $divisionName, string $workName, ?string $unitName = null): array
    {
        $positionId = $this->positionIdForSupportWork($worklineId, $divisionName, $workName, (string) ($data['p'] ?? ''), $unitName);
        if (! $positionId) {
            throw ValidationException::withMessages(['p' => 'กรุณาเลือกตำแหน่งที่กำหนดไว้ในงานนี้']);
        }

        $levelId = $this->levelIdForWorkline($worklineId, (string) ($data['l'] ?? ''));

        return [(int) $positionId, (int) $levelId];
    }

    private function levelIdForWorkline(int $worklineId, string $levelName): int
    {
        $levelId = DB::table('levels')
            ->where('workline_id', $worklineId)
            ->whereNull('job_family_id')
            ->where('name', $levelName)
            ->value('id');

        if (! $levelId) {
            throw ValidationException::withMessages(['l' => 'กรุณาเลือกระดับตำแหน่งที่กำหนดไว้ในสายงานนี้']);
        }

        return (int) $levelId;
    }

    private function canonicalLevelIdForUser(User $user): ?int
    {
        if (blank($user->workline) || blank($user->level)) {
            return null;
        }

        $worklineId = DB::table('worklines')->where('name', trim((string) $user->workline))->value('id');
        if (! $worklineId) {
            return null;
        }

        return DB::table('levels')
            ->where('workline_id', $worklineId)
            ->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [(string) $user->level])
            ->whereNull('job_family_id')
            ->orderBy('id')
            ->value('id');
    }

    private function positionIdForJobFamily(int $jobFamilyId, string $positionName): ?int
    {
        $positionId = DB::table('positions')
            ->where('job_family_id', $jobFamilyId)
            ->where('name', $positionName)
            ->orderBy('id')
            ->value('id');

        return $positionId ? (int) $positionId : null;
    }

    /**
     * Support positions are global; the user's unit is stored in users.department. A legacy
     * unit-scoped position is used only when no global one exists, and then from the user's own unit.
     */
    private function positionIdForSupportWork(int $worklineId, string $divisionName, string $workName, string $positionName, ?string $unitName = null): ?int
    {
        $globalPositionId = DB::table('positions')
            ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
            ->where('job_families.workline_id', $worklineId)
            ->whereNull('positions.support_unit_id')
            ->where('positions.name', $positionName)
            ->orderBy('positions.id')
            ->value('positions.id');

        if ($globalPositionId) {
            return (int) $globalPositionId;
        }

        $positionId = DB::table('positions')
            ->join('support_units', 'positions.support_unit_id', '=', 'support_units.id')
            ->join('support_works', 'support_units.support_work_id', '=', 'support_works.id')
            ->join('support_departments', 'support_works.support_department_id', '=', 'support_departments.id')
            ->where('support_departments.name', $divisionName)
            ->where('support_works.name', $workName)
            ->when($unitName !== null, fn ($query) => $query->where('support_units.name', $unitName))
            ->where('positions.name', $positionName)
            ->orderBy('positions.id')
            ->value('positions.id');

        return $positionId ? (int) $positionId : null;
    }

    private function normalizeReviewerIds(array $data, ?User $user, string $idsKey, string $templateKey, string $chainType): array
    {
        $rawReviewerIds = $data[$idsKey] ?? [];

        $reviewerIds = collect($rawReviewerIds)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($reviewerIds->isEmpty() && filled($data[$templateKey] ?? null)) {
            $reviewerIds = collect($this->reviewerTemplateResolver->resolveReviewerIdsForUser((object) [
                'id' => $user?->id,
                'workline' => $data['w'] ?? '',
                'department' => $data['d'] ?? '',
                'position' => $data['p'] ?? '',
            ], (int) $data[$templateKey], $chainType))->values();
        }

        if ($user && $reviewerIds->contains((int) $user->id)) {
            throw ValidationException::withMessages([
                $idsKey => 'ไม่สามารถเลือกผู้ใช้นี้เป็นผู้ประเมินของตัวเองได้',
            ]);
        }

        if ($reviewerIds->isEmpty()) {
            return [];
        }

        $validCount = User::query()
            ->whereIn('id', $reviewerIds)
            ->where('is_active', true)
            ->count();

        if ($validCount !== $reviewerIds->count()) {
            throw ValidationException::withMessages([
                $idsKey => 'กรุณาเลือกผู้ประเมินจากผู้ใช้งานที่เปิดใช้งานอยู่',
            ]);
        }

        return $reviewerIds->all();
    }

    /**
     * Scoring grants come from the preset chain the admin picked (reviewer_id => types). Without a preset the
     * grants already stored for the same reviewers are kept (null).
     *
     * @return array<int, array<int, string>>|null
     */
    private function templateScoring(mixed $templateId): ?array
    {
        if (blank($templateId) || ! is_numeric($templateId)) {
            return null;
        }

        return DB::table('reviewer_chain_template_steps')
            ->where('template_id', (int) $templateId)
            ->whereNotNull('reviewer_id')
            ->pluck('scoring_types', 'reviewer_id')
            ->map(fn ($value): array => ReviewerChainResolver::parseScoringTypes($value))
            ->all();
    }

    private function syncReviewerSteps(User $user, array $reviewerIds, string $chainType, ?array $scoring = null): void
    {
        app(ReviewerChainWriter::class)->sync($user, $reviewerIds, $chainType, $scoring);
    }

    private function jobFamilyNameFromDepartment(string $department): string
    {
        return trim(explode(' > ', $department)[0] ?? '');
    }

    private function normalizeRoleKey(string $roleKey): string
    {
        return match ($roleKey) {
            'manager' => 'dean',
            'manager_dept' => 'dept_head',
            default => $roleKey,
        };
    }

    private function roleKeyColumn(): string
    {
        return Schema::hasColumn('roles', 'role_key') ? 'role_key' : 'key';
    }

    private function roleIdColumn(): string
    {
        return Schema::hasColumn('roles', 'role_id') ? 'role_id' : 'id';
    }
}
