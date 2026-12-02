<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competency_status_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('competency_id')->constrained('competencies')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('effective_round_id')->constrained('assessment_rounds')->restrictOnDelete();
            $table->date('effective_starts_on');
            $table->timestamp('effective_round_created_at')->nullable();
            // Lifecycle ordering is immutable even if HR later reschedules a round.
            $table->json('round_keys');
            $table->enum('from_status', ['active', 'retired']);
            $table->enum('to_status', ['active', 'retired']);
            $table->text('reason');
            $table->timestampTz('recorded_at');
            $table->index(['competency_id', 'effective_starts_on', 'id']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE FUNCTION reject_competency_status_event_mutation() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'competency_status_events is append-only'; END; $$");
            DB::unprepared('CREATE TRIGGER competency_status_events_immutable BEFORE UPDATE OR DELETE ON competency_status_events FOR EACH ROW EXECUTE FUNCTION reject_competency_status_event_mutation()');
            DB::unprepared('CREATE TRIGGER competency_status_events_no_truncate BEFORE TRUNCATE ON competency_status_events FOR EACH STATEMENT EXECUTE FUNCTION reject_competency_status_event_mutation()');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER competency_status_events_no_update BEFORE UPDATE ON competency_status_events BEGIN SELECT RAISE(ABORT, 'competency_status_events is append-only'); END");
            DB::unprepared("CREATE TRIGGER competency_status_events_no_delete BEFORE DELETE ON competency_status_events BEGIN SELECT RAISE(ABORT, 'competency_status_events is append-only'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('competency_status_events');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS reject_competency_status_event_mutation()');
        }
    }
};
