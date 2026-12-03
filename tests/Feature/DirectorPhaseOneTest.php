<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AssessmentRoundSnapshotService;
use App\Services\DirectorAssessmentAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class DirectorPhaseOneTest extends TestCase
{
    use BuildsFacultyAssessment;
    use RefreshDatabase;

    private function director(): User
    {
        return User::factory()->create(['role_id' => $this->roleId('director'), 'department' => null]);
    }

    private function reviewFixture(): array
    {
        Mail::fake();
        $round = $this->activeFacultyRound();
        $director = $this->director();
        $employee = User::factory()->create(['role_id' => $this->roleId('employee')]);
        [$competency, $levels] = $this->makeAssessable($employee, $round, 'สายสนับสนุน');
        $this->assignReviewer($employee, $director);
        $assessment = $this->submittedAssessment($employee, $round, $competency, 2);

        return [$director, $employee, $competency, $levels, $assessment, $round];
    }

    public function test_default_scope_exposes_support_scores_without_comments_or_academic_people(): void
    {
        [$director, $employee, $competency, , $assessment] = $this->reviewFixture();
        DB::table('scores')->insert([
            'assessment_id' => $assessment, 'competency_id' => $competency,
            'assessor_id' => $employee->id, 'assessor_role' => 'self', 'score' => 2,
            'comment' => 'PRIVATE COMMENT', 'status' => 'approved',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $academic = User::factory()->create(['workline' => 'สายวิชาการ']);
        $this->submittedAssessment($academic, $this->activeRound(), $competency, 2);
        $response = $this->actingAs($director)->getJson(route('director.results'))
            ->assertOk()->assertJsonPath('detail', 'competency')->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.userId', $employee->id)->assertJsonPath('rows.0.actual', 2)
            ->assertJsonCount(1, 'pendingReviews');
        $this->assertStringNotContainsString('PRIVATE COMMENT', $response->getContent());
        $this->assertArrayNotHasKey('comment', $response->json('rows.0'));
        $this->actingAs($academic)->getJson(route('director.results'))->assertForbidden();
    }

    public function test_scope_and_summary_apply_to_read_and_direct_write_requests(): void
    {
        [$director, $employee, $competency] = $this->reviewFixture();
        DB::table('director_view_settings')->insert([
            'director_id' => $director->id, 'scope' => 'units', 'support_unit_ids' => '[]',
            'detail' => 'summary', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($director)->getJson(route('director.results'))->assertOk()
            ->assertJsonCount(0, 'rows')->assertJsonCount(0, 'summary')->assertJsonCount(0, 'pendingReviews');
        $this->postJson(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []])->assertForbidden();
        $this->postJson(route('assessments.reject'), ['user_id' => $employee->id, 'competency_id' => $competency, 'comment' => 'return'])->assertForbidden();
        $this->assertDatabaseCount('director_assessment_audits', 0);
        DB::table('director_view_settings')->where('director_id', $director->id)->update(['scope' => 'all_support']);
        DB::table('user_reviewer_steps')->where('user_id', $employee->id)->delete();
        $this->getJson(route('director.results'))->assertOk()->assertJsonCount(0, 'rows')
            ->assertJsonCount(1, 'summary')->assertJsonCount(0, 'pendingReviews');
    }

    public function test_unit_scope_uses_the_round_profile_and_excludes_other_units(): void
    {
        [$director, $employee, , , , $round] = $this->reviewFixture();
        $department = DB::table('support_departments')->insertGetId(['name' => 'ฝ่ายทดสอบ']);
        $work = DB::table('support_works')->insertGetId(['support_department_id' => $department, 'name' => 'งานทดสอบ']);
        $unit = DB::table('support_units')->insertGetId(['support_work_id' => $work, 'name' => 'หน่วยทดสอบ']);
        $employee->update(['department' => 'ฝ่ายทดสอบ > งานทดสอบ > หน่วยทดสอบ']);
        app(AssessmentRoundSnapshotService::class)->captureIfMissing($employee, $round);
        $employee->update(['department' => 'another unit', 'workline' => 'สายวิชาการ']);
        DB::table('director_view_settings')->insert([
            'director_id' => $director->id, 'scope' => 'units', 'support_unit_ids' => json_encode([$unit]),
            'detail' => 'competency', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($director)->getJson(route('director.results'))->assertOk()->assertJsonCount(1, 'rows');
        DB::table('director_view_settings')->where('director_id', $director->id)->update(['support_unit_ids' => '[]']);
        $this->getJson(route('director.results'))->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_final_director_scores_and_audits_in_the_same_transaction(): void
    {
        [$director, $employee, $competency, $levels, $assessment] = $this->reviewFixture();
        $checked = ["{$competency}:{$levels[1]}:0"];
        $this->actingAs($director)->post(route('assessments.approve'), [
            'user_id' => $employee->id, 'competency_id' => $competency, 'checked' => $checked,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('competency_gaps', ['assessment_id' => $assessment, 'status' => 'approved', 'actual_level' => 1]);
        $this->assertDatabaseHas('scores', ['assessment_id' => $assessment, 'assessor_id' => $director->id, 'score' => 1]);
        $audit = DB::table('director_assessment_audits')->first();
        $this->assertSame($director->id, $audit->actor_id);
        $this->assertNotNull($audit->occurred_at);
        $this->assertSame('self_submitted', json_decode($audit->before_values, true)['assessment']['status']);
        $this->assertSame('approved', json_decode($audit->after_values, true)['assessment']['status']);
        $this->assertEquals(2, json_decode($audit->before_values, true)['gaps'][0]['actual_level']);
        $this->assertEquals(1, json_decode($audit->after_values, true)['gaps'][0]['actual_level']);
        $this->postJson(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []])->assertForbidden();
        $this->assertDatabaseCount('director_assessment_audits', 1);
    }

    public function test_self_non_final_early_and_unassigned_director_cannot_decide(): void
    {
        [$director, $employee, $competency, , $assessment] = $this->reviewFixture();
        $other = User::factory()->create(['role_id' => $this->roleId('supervisor')]);
        $this->assignReviewer($employee, $other, 2);
        $this->actingAs($director)->postJson(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []])->assertForbidden();
        DB::table('user_reviewer_steps')->where('user_id', $employee->id)->delete();
        $this->assignReviewer($employee, $other, 1);
        $this->assignReviewer($employee, $director, 2);
        $this->postJson(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []])->assertForbidden();
        DB::table('user_reviewer_steps')->where('user_id', $employee->id)->delete();
        $this->postJson(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []])->assertForbidden();
        DB::table('assessments')->where('id', $assessment)->update(['user_id' => $director->id]);
        $this->assignReviewer($director, $director);
        $this->postJson(route('assessments.approve'), ['user_id' => $director->id, 'competency_id' => $competency, 'checked' => []])->assertForbidden();
        $this->assertDatabaseCount('director_assessment_audits', 0);
    }

    public function test_snapshot_assignment_controls_final_permission(): void
    {
        [$director, $employee, $competency, , , $round] = $this->reviewFixture();
        app(AssessmentRoundSnapshotService::class)->captureIfMissing($employee, $round);
        DB::table('assessment_rounds')->where('id', $round)->update(['snapshot_required' => true]);
        DB::table('user_reviewer_steps')->where('user_id', $employee->id)->delete();
        $this->actingAs($director)->post(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('director_assessment_audits', 1);
    }

    public function test_university_round_is_approval_only_and_ignores_forged_score(): void
    {
        [$director, $employee, $competency, , $assessment, $round] = $this->reviewFixture();
        DB::table('assessment_rounds')->where('id', $round)->update(['assessment_method' => 'standard']);
        $this->actingAs($director)->post(route('assessments.approve'), [
            'user_id' => $employee->id, 'competency_id' => $competency, 'score' => 99, 'checked' => ['forged'],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('competency_gaps', ['assessment_id' => $assessment, 'actual_level' => 2, 'status' => 'approved']);
        $this->assertDatabaseCount('assessment_reviewer_indicator_results', 0);
        $this->assertDatabaseCount('director_assessment_audits', 1);
    }

    public function test_repeated_review_appends_old_and_new_values_without_overwriting_history(): void
    {
        [$director, $employee, $competency, , $assessment] = $this->reviewFixture();
        $payload = ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []];
        $this->actingAs($director)->post(route('assessments.reject'), $payload + ['comment' => 'revise'])->assertSessionHasNoErrors();
        $first = DB::table('director_assessment_audits')->first();
        // Simulate the employee's next submission, keeping the same assessment.
        DB::table('assessments')->where('id', $assessment)->update(['status' => 'self_submitted']);
        DB::table('competency_gaps')->where('assessment_id', $assessment)->update(['status' => 'self_submitted']);
        $this->post(route('assessments.approve'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('director_assessment_audits', 2);
        $this->assertSame($first->after_values, DB::table('director_assessment_audits')->where('id', $first->id)->value('after_values'));
        $last = DB::table('director_assessment_audits')->orderByDesc('id')->first();
        $this->assertSame('rejected', json_decode($last->before_values, true)['scores'][0]['status']);
        $this->assertSame('approved', json_decode($last->after_values, true)['scores'][0]['status']);
    }

    public function test_audit_failure_rolls_back_score_indicators_and_status(): void
    {
        [$director, $employee, $competency, , $assessment] = $this->reviewFixture();
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into "director_assessment_audits"')) {
                throw new \RuntimeException('Audit storage unavailable');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($director)->post(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency, 'checked' => []]);
            $this->fail('Audit failure must abort the write');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit storage unavailable', $exception->getMessage());
        }
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'self_submitted']);
        $this->assertDatabaseCount('scores', 0);
        $this->assertDatabaseCount('director_assessment_audits', 0);
        $this->assertDatabaseCount('assessment_reviewer_indicator_results', 0);
        Mail::assertNothingQueued();
    }

    public function test_new_migration_does_not_require_scoring_grant_columns(): void
    {
        $migration = require database_path('migrations/2026_11_17_000001_add_director_phase_one.php');
        $migration->down();
        foreach (['user_reviewer_steps', 'user_round_reviewer_steps', 'reviewer_chain_template_steps'] as $table) {
            \Illuminate\Support\Facades\Schema::table($table, fn ($blueprint) => $blueprint->dropColumn('scoring_types'));
        }
        $migration->up();
        $this->assertDatabaseHas('roles', ['key' => 'director']);
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('director_view_settings'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('director_assessment_audits'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('user_reviewer_steps', 'scoring_types'));
    }

    public function test_invalid_score_payload_does_not_write_audit_or_change_results(): void
    {
        [$director, $employee, $competency, , $assessment] = $this->reviewFixture();
        $this->actingAs($director)->postJson(route('assessments.approve'), [
            'user_id' => $employee->id, 'competency_id' => $competency, 'checked' => ['forged'],
        ])->assertUnprocessable();
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'self_submitted']);
        $this->assertDatabaseCount('director_assessment_audits', 0);
        $this->assertDatabaseCount('scores', 0);
    }

    public function test_admin_saves_director_without_organization_and_existing_chain_stays_configurable(): void
    {
        [$director, , , , , $round] = $this->reviewFixture();
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $workline = DB::table('worklines')->insertGetId(['name' => 'สายบริหาร']);
        $title = DB::table('position_titles')->insertGetId([
            'workline_id' => $workline, 'workline_type' => 'management', 'name' => 'Director', 'normalized_name' => 'director',
        ]);
        DB::table('levels')->insert(['workline_id' => $workline, 'name' => 'Director level', 'expected_level' => 3]);
        $this->actingAs($admin)->post(route('admin.users.store'), [
            'sso' => 'director-new', 'fn' => 'Director', 'ln' => 'Test', 'em' => 'director-new@example.test',
            'username' => 'director-new', 'password' => 'test-password', 'password_confirmation' => 'test-password',
            'r' => 'director', 'w' => 'สายบริหาร', 'd' => '', 'p' => 'Director', 'l' => 'Director level',
            'position_title_id' => $title, 'reviewer_ids' => [$director->id], 'act' => true,
        ])->assertSessionHasNoErrors();
        $user = User::where('sso', 'director-new')->firstOrFail();
        $this->assertNull($user->department);
        $this->assertNull($user->position_id);
        $this->assertSame($title, $user->position_title_id);
        $this->assertDatabaseHas('user_reviewer_steps', ['user_id' => $user->id, 'reviewer_id' => $director->id, 'chain_type' => 'assessment']);
    }

    public function test_director_self_assesses_in_university_round_and_export_remains_own_only(): void
    {
        Mail::fake();
        $round = $this->activeFacultyRound();
        DB::table('assessment_rounds')->where('id', $round)->update(['assessment_method' => 'standard']);
        $director = $this->director();
        [$competency] = $this->makeAssessable($director, $round, 'สายงานบริหาร');
        $workline = DB::table('worklines')->where('name', 'สายงานบริหาร')->value('id');
        DB::table('position_titles')->where('id', $director->position_title_id)->update(['workline_id' => $workline]);
        $director->update(['department' => null, 'position_id' => null, 'position' => 'QA Faculty '.$director->id]);
        $reviewer = User::factory()->create(['role_id' => $this->roleId('deputy_dean')]);
        $this->assignReviewer($director, $reviewer);
        $this->actingAs($director)->post(route('assessments.save'), [
            'competency_id' => $competency, 'checked_indicators' => [], 'score' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessments', ['user_id' => $director->id, 'status' => 'self_submitted']);
        $this->get(route('employee.results.export', ['round' => $round, 'user_id' => $reviewer->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Employee/ResultsExport')
                ->where('exportUser.name', trim(($director->title ?: '').$director->name)));
    }

    public function test_admin_configures_scope_and_director_cannot_change_it(): void
    {
        $director = $this->director();
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $data = ['scope' => 'units', 'support_unit_ids' => [], 'detail' => 'summary'];
        $this->actingAs($director)->putJson(route('admin.director-settings.update', $director), $data)->assertForbidden();
        $this->actingAs($admin)->get(route('admin.director-settings.index'))->assertOk();
        $this->put(route('admin.director-settings.update', $director), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('director_view_settings', ['director_id' => $director->id, 'scope' => 'units', 'detail' => 'summary']);
        $this->putJson(route('admin.director-settings.update', $director), $data + ['unrelated' => true])->assertRedirect();
    }

    public function test_director_without_department_self_assesses_via_existing_form_and_normal_chain(): void
    {
        Mail::fake();
        $round = $this->activeFacultyRound();
        $director = $this->director();
        [$competency] = $this->makeAssessable($director, $round, 'สายงานบริหาร');
        $workline = DB::table('worklines')->where('name', 'สายงานบริหาร')->value('id');
        DB::table('position_titles')->where('id', $director->position_title_id)->update(['workline_id' => $workline]);
        $director->update(['department' => null, 'position_id' => null, 'position' => 'QA Faculty '.$director->id]);
        DB::table('positions')->where('position_title_id', $director->position_title_id)->update(['position_title_id' => null]);
        $reviewer = User::factory()->create(['role_id' => $this->roleId('deputy_dean')]);
        $this->assignReviewer($director, $reviewer);
        $this->assertTrue(app(DirectorAssessmentAccess::class)->organizationReady($director));
        $this->actingAs($director)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Director/Dashboard')->where('roleKey', 'director')->where('currentUser.readiness.key', 'ready')
            ->missing('assessmentApprovalModule')->missing('users')->missing('reviewerTeamUsers'));
        $payload = ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0];
        $this->postJson(route('assessments.draft'), $payload)->assertOk();
        $this->post(route('assessments.save'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessments', ['user_id' => $director->id, 'status' => 'self_submitted']);
        $this->postJson(route('assessments.draft'), $payload)->assertUnprocessable();
        $this->actingAs($reviewer)->post(route('assessments.reject'), ['user_id' => $director->id, 'competency_id' => $competency, 'comment' => 'revise'])->assertSessionHasNoErrors();
        $this->actingAs($director)->postJson(route('assessments.draft'), $payload)->assertOk();
        $this->assertDatabaseCount('director_assessment_audits', 0);
    }

    private function activeRound(): int
    {
        return (int) DB::table('assessment_rounds')->where('is_active', true)->value('id');
    }
}
