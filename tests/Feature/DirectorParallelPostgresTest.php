<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DirectorParallelAssessmentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

/** Opt in explicitly; only a newly created, uniquely named empty database is migrated. */
class DirectorParallelPostgresTest extends TestCase
{
    use BuildsFacultyAssessment;

    private ?string $testDatabase = null;

    protected function tearDown(): void
    {
        try {
            if ($this->testDatabase !== null) {
                DB::purge('parallel_pg_test');
                if (! preg_match('/^enidp_parallel_test_[a-f0-9]{12}$/D', $this->testDatabase)) {
                    throw new \LogicException('Unsafe test database name');
                }
                DB::connection('parallel_pg_admin')->unprepared('DROP DATABASE "'.$this->testDatabase.'"');
            }
            DB::purge('parallel_pg_admin');
        } finally {
            parent::tearDown();
        }
    }

    public function test_four_contending_reviewers_preserve_all_results_and_gate_the_dean(): void
    {
        if (getenv('DIRECTOR_PARALLEL_PG_TEST') !== '1') {
            $this->markTestSkipped('Opt-in isolated PostgreSQL concurrency test');
        }
        $connection = config('database.connections.pgsql');
        $connection['url'] = null;
        $connection['database'] = 'postgres';
        config(['database.connections.parallel_pg_admin' => $connection]);
        $name = 'enidp_parallel_test_'.bin2hex(random_bytes(6));
        $this->assertMatchesRegularExpression('/^enidp_parallel_test_[a-f0-9]{12}$/D', $name);
        DB::connection('parallel_pg_admin')->unprepared('CREATE DATABASE "'.$name.'"');
        $this->testDatabase = $name;
        $connection['database'] = $name;
        config(['database.connections.parallel_pg_test' => $connection, 'database.default' => 'parallel_pg_test', 'director_parallel_assessment.enabled' => true]);
        $this->assertSame($name, DB::selectOne('select current_database() as name')->name);
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'parallel_pg_test', '--force' => true]));
        Mail::fake();
        $round = $this->activeFacultyRound();
        $director = User::factory()->create(['is_active' => true, 'role_id' => $this->roleId('director')]);
        [$competency] = $this->makeAssessable($director, $round, 'Parallel PostgreSQL test');
        $admin = User::factory()->create(['is_active' => true, 'role_id' => $this->roleId('admin')]);
        $dean = User::factory()->create(['is_active' => true, 'role_id' => $this->roleId('dean')]);
        $reviewers = User::factory()->count(4)->create(['is_active' => true, 'role_id' => $this->roleId('supervisor')]);
        $service = app(DirectorParallelAssessmentService::class);
        $start = function (int $roundId) use ($service, $admin, $director, $reviewers, $dean, $competency): array {
            $service->configure($admin, $director->id, $roundId, $reviewers->modelKeys(), $dean->id, true);
            $service->captureRoute($director, $roundId);
            $assessment = $this->submittedAssessment($director, $roundId, $competency, 3);
            $service->submitSelf($director, $roundId);
            $batch = (int) DB::table('director_parallel_batches')->where('assessment_round_id', $roundId)->value('id');

            return [$batch, [['assessment_id' => $assessment, 'checked' => [], 'comment' => 'Independent review']]];
        };
        [$batch, $items] = $start($round);
        foreach ($reviewers->take(3) as $reviewer) {
            $service->saveReview($reviewer, $batch, $items, true);
        }
        $deanView = $service->inbox($dean, $round)['items'][0];
        $this->assertSame(3, $deanView['progress']['completed']);
        $this->assertFalse($deanView['canFinalize']);
        try {
            $service->finalize($dean, $batch, $items);
            $this->fail('Dean finalized only three complete reviews');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('assessment', $error->errors());
        }
        $this->assertDatabaseHas('director_parallel_batches', ['id' => $batch, 'status' => 'parallel_pending']);

        // A separate active round exercises four genuinely simultaneous submissions.
        DB::table('assessment_rounds')->where('id', $round)->update(['is_active' => false]);
        $round = $this->activeFacultyRound();
        DB::table('position_competencies')->insert(['position_title_id' => $director->position_title_id, 'position_id' => $director->position_id, 'assessment_round_id' => $round, 'competency_id' => $competency, 'created_at' => now(), 'updated_at' => now()]);
        [$batch, $items] = $start($round);
        $worker = <<<'PHP'
        require getcwd().'/vendor/autoload.php';
        $app = require getcwd().'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if (!preg_match('/^enidp_parallel_test_[a-f0-9]{12}$/D', $input['connection']['database'])) exit(90);
        config(['database.connections.parallel_pg_test' => $input['connection'], 'database.default' => 'parallel_pg_test', 'director_parallel_assessment.enabled' => true]);
        Illuminate\Support\Facades\Mail::fake();
        Illuminate\Support\Facades\DB::statement("SET application_name = 'enidp_parallel_worker'");
        Illuminate\Support\Facades\DB::statement("SET statement_timeout = '20s'");
        echo "READY\n"; fflush(STDOUT);
        app(App\Services\DirectorParallelAssessmentService::class)->saveReview(App\Models\User::findOrFail($input['actor']), $input['batch'], $input['items'], true);
        echo json_encode(['result' => 'saved']);
        PHP;
        $processes = [];
        DB::beginTransaction();
        DB::table('users')->where('id', $director->id)->lockForUpdate()->first();
        try {
            foreach ($reviewers as $reviewer) {
                $process = proc_open([PHP_BINARY, '-r', $worker], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), null, ['bypass_shell' => true]);
                $this->assertIsResource($process);
                $processes[] = [$process, $pipes];
                fwrite($pipes[0], json_encode(['connection' => $connection, 'actor' => $reviewer->id, 'batch' => $batch, 'items' => $items], JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 25);
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $deadline = microtime(true) + 10;
            do {
                $waiting = (int) DB::connection('parallel_pg_admin')->selectOne("select count(*) as n from pg_stat_activity where datname = ? and application_name = 'enidp_parallel_worker' and wait_event_type = 'Lock'", [$name])->n;
                if ($waiting === 4) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertSame(4, $waiting, 'All four independent PostgreSQL sessions must contend before release');
            DB::commit();
            foreach ($processes as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                $this->assertSame('', stream_get_contents($pipes[2]));
                $this->assertSame(['result' => 'saved'], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            if (DB::transactionLevel()) {
                DB::rollBack();
            }
            foreach ($processes as [$process, $pipes]) {
                foreach ([$pipes[1], $pipes[2]] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
        }
        $this->assertSame(4, DB::table('director_parallel_reviews')->where('batch_id', $batch)->where('decision', 'submitted')->whereNotNull('submitted_at')->count());
        $this->assertSame(4, DB::table('director_parallel_reviews')->where('batch_id', $batch)->distinct()->count('reviewer_id'));
        $this->assertSame(1, DB::table('director_parallel_batches')->where('id', $batch)->where('status', 'dean_pending')->count());
        $this->assertSame(4, DB::table('director_parallel_audits')->where('batch_id', $batch)->where('action', 'review_submitted')->count());
        try {
            $service->saveReview($reviewers[0], $batch, $items, true);
            $this->fail('A submitted review was accepted twice');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('assessment', $error->errors());
        }
        $own = $service->inbox($reviewers[0], $round)['items'][0];
        $this->assertNotNull($own['items'][0]['ownReview']);
        $this->assertArrayNotHasKey('reviewerResults', $own['items'][0]);
        $outsider = User::factory()->create(['is_active' => true, 'role_id' => $this->roleId('supervisor')]);
        $this->assertSame([], $service->inbox($outsider, $round)['items']);
        $deanView = $service->inbox($dean, $round)['items'][0];
        $this->assertTrue($deanView['canFinalize']);
        $this->assertCount(4, $deanView['items'][0]['reviewerResults']);
        try {
            $service->finalize($dean, $batch, []);
            $this->fail('Dean finalized an incomplete form');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('assessment', $error->errors());
        }
        $service->finalize($dean, $batch, $items);
        $this->assertDatabaseHas('director_parallel_batches', ['id' => $batch, 'status' => 'approved']);
        $this->assertDatabaseHas('assessments', ['id' => $items[0]['assessment_id'], 'status' => 'approved']);
    }
}
