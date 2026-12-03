<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AssessmentReadinessService;
use App\Services\AssessmentRoundSnapshotService;
use App\Services\ExpectedLevelResolver;
use App\Services\ManagementExpectedLevelPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class ManagementExpectedLevelTest extends TestCase
{
    use BuildsFacultyAssessment;
    use RefreshDatabase;

    private function fixture(string $role = 'deputy_dean', string $mode = 'fixed'): array
    {
        Mail::fake();
        $round = $this->activeFacultyRound();
        DB::table('assessment_rounds')->where('id', $round)->update([
            'expected_level_mode' => $mode, 'expected_level_fixed' => $mode === 'fixed' ? 4 : null,
        ]);
        $user = User::factory()->create(['role_id' => $this->roleId($role)]);
        [$competency] = $this->makeAssessable($user, $round, 'สายบริหาร');
        $level = ['level_id' => $user->level_id, 'level' => $user->level];
        $workline = DB::table('worklines')->where('name', $user->workline)->value('id');
        DB::table('position_titles')->where('id', $user->position_title_id)->update(['workline_id' => $workline, 'workline_type' => 'management']);
        if ($role !== 'employee') {
            $user->forceFill(['department' => null, 'position_id' => null,
                'position' => DB::table('position_titles')->where('id', $user->position_title_id)->value('name')])->save();
        }
        $user->forceFill(['level_id' => null, 'level' => null])->save();
        DB::table('competencies')->where('id', $competency)->update(['assessment_method' => 'faculty']);
        $reviewer = User::factory()->create(['role_id' => $this->roleId('supervisor')]);
        $this->assignReviewer($user, $reviewer);
        DB::table('user_reviewer_steps')->insert([
            'user_id' => $user->id, 'reviewer_id' => $reviewer->id, 'chain_type' => 'idp', 'step_order' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$round, $user, $competency, $level, $reviewer];
    }

    public static function managementRoles(): array
    {
        return array_map(fn ($role) => [$role], ['dean', 'deputy_dean', 'assistant_dean', 'director', 'employee']);
    }

    #[DataProvider('managementRoles')]
    public function test_fixed_round_allows_management_without_a_level_through_existing_form_and_chain(string $role): void
    {
        [$round, $user, $competency, , $reviewer] = $this->fixture($role);
        $this->assertTrue(app(AssessmentReadinessService::class)->organizationReady($user));
        $this->assertSame(4, app(ExpectedLevelResolver::class)->forUserCompetency($user, $competency));
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('currentUser.readiness.key', 'ready')->where('currentUser.structureIssues', []));
        $payload = ['competency_id' => $competency, 'score' => 0, 'checked_indicators' => []];
        $this->postJson(route('assessments.draft'), $payload)->assertOk();
        $this->post(route('assessments.save'), $payload)->assertSessionHasNoErrors();
        $assessment = DB::table('assessments')->where('user_id', $user->id)->where('assessment_round_id', $round)->first();
        $this->assertSame('self_submitted', $assessment->status);
        $this->assertDatabaseHas('competency_gaps', ['assessment_id' => $assessment->id, 'expected_level' => 4]);
        $this->assertDatabaseHas('user_round_profiles', ['user_id' => $user->id, 'assessment_round_id' => $round, 'level_id' => null, 'level' => null]);
        $reviewPayload = ['user_id' => $user->id, 'competency_id' => $competency];
        if ($role === 'director') {
            $reviewPayload['checked'] = [];
        }
        $this->actingAs($reviewer)->post(route('assessments.approve'), $reviewPayload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'status' => 'approved']);
    }

    #[DataProvider('managementRoles')]
    public function test_level_based_round_still_blocks_management_until_a_valid_level_is_supplied(string $role): void
    {
        [, $user, $competency, $level] = $this->fixture($role, 'by_level');
        $payload = ['competency_id' => $competency, 'score' => 0, 'checked_indicators' => []];
        $this->actingAs($user)->postJson(route('assessments.draft'), $payload)->assertUnprocessable();
        $this->postJson(route('assessments.save'), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('user_round_profiles', 0);
        $user->forceFill($level)->save();
        app(ExpectedLevelResolver::class)->resetRequestCache();
        $this->actingAs($user->fresh());
        // Feature requests reuse route controllers; emulate a fresh request's resolver cache.
        $this->app['router']->getRoutes()->getByName('assessments.draft')->flushController();
        $this->postJson(route('assessments.draft'), $payload)->assertOk();
        $this->assertDatabaseHas('competency_gaps', ['competency_id' => $competency, 'expected_level' => 3]);
    }

    public static function otherWorklines(): array
    {
        return [['สายวิชาการ'], ['สายสนับสนุน']];
    }

    #[DataProvider('otherWorklines')]
    public function test_fixed_does_not_relax_academic_or_support_structure_requirements(string $workline): void
    {
        [, $user, $competency] = $this->fixture('employee');
        DB::table('worklines')->insert(['name' => $workline]);
        $user->forceFill(['workline' => $workline])->save();
        $this->assertFalse(app(AssessmentReadinessService::class)->organizationReady($user));
        $this->actingAs($user)->postJson(route('assessments.draft'), ['competency_id' => $competency, 'score' => 0, 'checked_indicators' => []])->assertUnprocessable();
    }

    public function test_optional_level_does_not_allow_missing_position_or_invalid_provided_level(): void
    {
        [, $user] = $this->fixture();
        $user->level = 'Unregistered level';
        $this->assertFalse(app(AssessmentReadinessService::class)->organizationReady($user));
        $user->level = null;
        $user->position_title_id = null;
        $this->assertFalse(app(AssessmentReadinessService::class)->organizationReady($user));
    }

    public function test_admin_can_save_a_placed_management_user_without_a_level_but_not_other_worklines(): void
    {
        [, $user] = $this->fixture('employee', 'by_level');
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $payload = [
            'sso' => 'management-no-level', 'username' => 'management.no.level', 'password' => 'password-test',
            'password_confirmation' => 'password-test', 'fn' => 'Management', 'ln' => 'No level',
            'em' => 'management.no.level@example.test', 'w' => $user->workline, 'd' => $user->department,
            'p' => $user->position, 'r' => 'employee', 'act' => true,
        ];
        $this->actingAs($admin)->post(route('admin.users.store'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['username' => $payload['username'], 'level' => null, 'level_id' => null]);
        $payload['w'] = 'สายวิชาการ';
        $payload['sso'] = 'academic-no-level';
        $payload['username'] = 'academic.no.level';
        $payload['em'] = 'academic.no.level@example.test';
        $this->post(route('admin.users.store'), $payload)->assertSessionHasErrors('l');
    }

    public function test_hr_warning_uses_selected_round_and_its_profile_without_changing_snapshots(): void
    {
        [$fixed, $user, , $level] = $this->fixture();
        $levelRound = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Future level-based round', 'year' => 2570, 'assessment_method' => 'standard',
            'expected_level_mode' => 'by_level', 'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $policy = app(ManagementExpectedLevelPolicy::class);
        $this->assertSame([], $policy->missingLevelsForRound($fixed));
        $this->assertSame([$user->id], array_column($policy->missingLevelsForRound($levelRound), 'id'));
        $user->forceFill($level)->save();
        app(AssessmentRoundSnapshotService::class)->captureIfMissing($user, $levelRound);
        $before = DB::table('user_round_profiles')->get()->toJson();
        $user->forceFill(['level_id' => null, 'level' => null])->save();
        $this->assertSame([], $policy->missingLevelsForRound($levelRound));
        $this->assertSame($before, DB::table('user_round_profiles')->get()->toJson());
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $this->actingAs($hr)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('assessmentRounds', fn ($rounds) => collect($rounds)->every(fn ($round) => array_key_exists('managementLevelWarnings', $round))));
    }

    public function test_new_fixed_round_does_not_change_historical_expected_level_gap_export_or_snapshot(): void
    {
        [$current, $user, $competency, $level] = $this->fixture();
        $old = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Historical approved round', 'year' => 2568, 'assessment_method' => 'faculty',
            'expected_level_mode' => 'by_level', 'is_active' => false, 'created_at' => now()->subYear(), 'updated_at' => now(),
        ]);
        $user->forceFill($level)->save();
        app(AssessmentRoundSnapshotService::class)->captureIfMissing($user, $old);
        $assessment = $this->submittedAssessment($user, $old, $competency, 2);
        DB::table('assessments')->where('id', $assessment)->update(['status' => 'approved']);
        DB::table('competency_gaps')->where('assessment_id', $assessment)->update(['status' => 'approved']);
        $profile = DB::table('user_round_profiles')->where('assessment_round_id', $old)->first();
        $gap = DB::table('competency_gaps')->where('assessment_id', $assessment)->first();
        $user->forceFill(['level_id' => null, 'level' => null])->save();
        $this->actingAs($user)->postJson(route('assessments.draft'), ['competency_id' => $competency, 'score' => 0, 'checked_indicators' => []])->assertOk();
        $this->assertDatabaseHas('competency_gaps', [
            'assessment_id' => DB::table('assessments')->where('user_id', $user->id)->where('assessment_round_id', $current)->value('id'),
            'expected_level' => 4,
        ]);
        $this->assertEquals($profile, DB::table('user_round_profiles')->where('assessment_round_id', $old)->first());
        $this->assertEquals($gap, DB::table('competency_gaps')->where('assessment_id', $assessment)->first());
        $this->get(route('employee.results.export', ['round' => $old]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('exportRows.0.expected', 3)->where('exportRows.0.gap', -1));
    }
}
