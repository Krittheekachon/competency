<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assessment_review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_id')->constrained('assessments')->cascadeOnDelete();
            $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->unsignedTinyInteger('review_step')->nullable();
            $table->string('decision', 30);
            $table->text('comment')->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->timestamp('decided_at');
            $table->timestamps();

            $table->index(['assessment_id', 'competency_id', 'decided_at'], 'assessment_review_events_lookup_index');
        });

        // Existing reviewer scores hold only the latest decision per reviewer; keep them as the first log entries.
        DB::table('scores')
            ->where('assessor_role', 'like', 'supervisor_%')
            ->whereIn('status', ['approved', 'rejected', 'evidence_requested'])
            ->orderBy('id')
            ->each(function (object $score): void {
                preg_match('/^supervisor_(\d+)$/', (string) $score->assessor_role, $matches);
                $at = $score->submitted_at ?? $score->updated_at ?? now();

                DB::table('assessment_review_events')->insert([
                    'assessment_id' => $score->assessment_id,
                    'competency_id' => $score->competency_id,
                    'reviewer_id' => $score->assessor_id,
                    'review_step' => isset($matches[1]) ? (int) $matches[1] : null,
                    'decision' => $score->status,
                    'comment' => $score->comment,
                    'score' => $score->score,
                    'decided_at' => $at,
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('assessment_review_events');
    }
};
