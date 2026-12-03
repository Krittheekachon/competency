<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CompetencyLifecycleService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

/** Opt in: creates and drops its own empty PostgreSQL database, never migrates an existing DB. */
class CompetencyLifecyclePostgresTest extends TestCase
{
    use BuildsFacultyAssessment;

    private ?string $testDatabase = null;

    protected function tearDown(): void
    {
        try {
            if ($this->testDatabase !== null) {
                DB::purge('lifecycle_pg_test');
                if (! preg_match('/^enidp_lifecycle_test_[a-f0-9]{12}$/D', $this->testDatabase)) {
                    throw new \LogicException('Unsafe test database name');
                }
                DB::connection('lifecycle_pg_admin')->unprepared('DROP DATABASE "'.$this->testDatabase.'"');
            }
            DB::purge('lifecycle_pg_admin');
        } finally {
            parent::tearDown();
        }
    }

    public function test_postgres_append_only_and_two_simultaneous_confirmations(): void
    {
        if (getenv('COMPETENCY_LIFECYCLE_PG_TEST') !== '1') {
            $this->markTestSkipped('Opt-in isolated PostgreSQL database test');
        }
        $connection = config('database.connections.pgsql');
        $connection['url'] = null;
        $connection['database'] = 'postgres';
        config(['database.connections.lifecycle_pg_admin' => $connection]);
        $name = 'enidp_lifecycle_test_'.bin2hex(random_bytes(6));
        DB::connection('lifecycle_pg_admin')->unprepared('CREATE DATABASE "'.$name.'"');
        $this->testDatabase = $name;
        $connection['database'] = $name;
        config(['database.connections.lifecycle_pg_test' => $connection, 'database.default' => 'lifecycle_pg_test']);
        $this->assertSame($name, DB::selectOne('select current_database() as name')->name);
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'lifecycle_pg_test', '--force' => true]));
        config(['competency_lifecycle.enabled' => true]);
        $round = $this->activeFacultyRound();
        $employee = User::factory()->create(['role_id' => $this->roleId('employee')]);
        [$competency] = $this->makeAssessable($employee, $round, 'Lifecycle PostgreSQL test');
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $preview = app(CompetencyLifecycleService::class)->preview($admin, $competency, $round, 'retire');

        // Both processes reach the same real row lock before either may commit.
        $worker = <<<'PHP'
        require getcwd().'/vendor/autoload.php';
        $app = require getcwd().'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        if (!preg_match('/^enidp_lifecycle_test_[a-f0-9]{12}$/D', $input['connection']['database'])) exit(90);
        config(['database.connections.lifecycle_pg_test' => $input['connection'], 'database.default' => 'lifecycle_pg_test', 'competency_lifecycle.enabled' => true]);
        Illuminate\Support\Facades\DB::statement("SET application_name = 'enidp_lifecycle_worker'");
        echo "READY\n"; fflush(STDOUT);
        try {
            app(App\Services\CompetencyLifecycleService::class)->change(App\Models\User::findOrFail($input['actor']), $input['competency'], $input['round'], 'retire', 'Concurrent confirmation', $input['token'], true);
            echo json_encode(['result' => 'saved']);
        } catch (Illuminate\Validation\ValidationException $error) {
            echo json_encode(['result' => 'stale', 'fields' => array_keys($error->errors())]);
        }
        PHP;
        $processes = [];
        DB::beginTransaction();
        DB::table('competencies')->where('id', $competency)->lockForUpdate()->first();
        try {
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open([PHP_BINARY, '-r', $worker], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path(), null, ['bypass_shell' => true]);
                $this->assertIsResource($process);
                $processes[] = [$process, $pipes];
                fwrite($pipes[0], json_encode(['connection' => $connection, 'actor' => $admin->id, 'competency' => $competency, 'round' => $round, 'token' => $preview['impactToken']], JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 10);
                $this->assertSame("READY\n", fgets($pipes[1]));
            }
            $deadline = microtime(true) + 10;
            do {
                $waiting = (int) DB::connection('lifecycle_pg_admin')->selectOne("select count(*) as n from pg_stat_activity where datname = ? and application_name = 'enidp_lifecycle_worker' and wait_event_type = 'Lock'", [$name])->n;
                if ($waiting === 2) break;
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertSame(2, $waiting, 'Both independent connections must contend on the row lock');
            DB::commit();
            $results = [];
            foreach ($processes as [$process, $pipes]) {
                $result = json_decode(stream_get_contents($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('', stream_get_contents($pipes[2]));
                $results[] = $result['result'];
                if ($result['result'] === 'stale') $this->assertContains('impact_token', $result['fields']);
            }
            sort($results);
            $this->assertSame(['saved', 'stale'], $results);
        } finally {
            if (DB::transactionLevel()) DB::rollBack();
            foreach ($processes as [$process, $pipes]) {
                foreach ([$pipes[1], $pipes[2]] as $pipe) if (is_resource($pipe)) fclose($pipe);
                if (proc_get_status($process)['running']) proc_terminate($process);
                proc_close($process);
            }
        }
        $this->assertDatabaseCount('competency_status_events', 1);
        foreach (["UPDATE competency_status_events SET reason = 'overwrite'", 'DELETE FROM competency_status_events', 'TRUNCATE competency_status_events'] as $sql) {
            try {
                DB::statement($sql);
                $this->fail('DB accepted a mutation of append-only events');
            } catch (QueryException $error) {
                $this->assertStringContainsString('append-only', $error->getMessage());
            }
        }
        $this->assertDatabaseCount('competency_status_events', 1);
    }
}
