<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('director_parallel_routes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('assessment_round_id')->constrained('assessment_rounds')->restrictOnDelete();
            $t->foreignId('dean_id')->constrained('users')->restrictOnDelete();
            $t->boolean('enabled')->default(false);
            $t->timestamps();
            $t->unique(['user_id', 'assessment_round_id'], 'director_parallel_route_scope');
        });
        Schema::create('director_parallel_route_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('route_id')->constrained('director_parallel_routes')->cascadeOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->unique(['route_id', 'reviewer_id'], 'director_parallel_route_member');
        });
        Schema::create('director_parallel_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('assessment_round_id')->constrained('assessment_rounds')->restrictOnDelete();
            $t->unsignedInteger('attempt');
            $t->string('status');
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['user_id', 'assessment_round_id', 'attempt'], 'director_parallel_attempt');
        });
        Schema::create('director_parallel_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('batch_id')->constrained('director_parallel_batches')->restrictOnDelete();
            $t->foreignId('assessment_id')->constrained('assessments')->restrictOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->string('decision')->default('draft');
            $t->decimal('score', 5, 2)->nullable();
            $t->json('checked');
            $t->text('comment')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->timestamps();
            $t->unique(['batch_id', 'assessment_id', 'reviewer_id'], 'director_parallel_review_scope');
        });
        Schema::create('director_parallel_audits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('batch_id')->constrained('director_parallel_batches')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('action');
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->timestamp('occurred_at');
        });
    }

    public function down(): void
    {
        foreach (['director_parallel_audits', 'director_parallel_reviews', 'director_parallel_batches', 'director_parallel_route_members', 'director_parallel_routes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
