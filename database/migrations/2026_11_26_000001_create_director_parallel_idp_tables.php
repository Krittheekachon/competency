<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('director_idp_routes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('assessment_round_id')->constrained('assessment_rounds')->restrictOnDelete();
            $t->foreignId('dean_id')->constrained('users')->restrictOnDelete();
            $t->boolean('enabled')->default(false);
            $t->timestamps();
            $t->unique(['user_id', 'assessment_round_id']);
        });
        Schema::create('director_idp_route_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('route_id')->constrained('director_idp_routes')->cascadeOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->unique(['route_id', 'reviewer_id']);
        });
        Schema::create('director_idp_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('assessment_round_id')->constrained('assessment_rounds')->restrictOnDelete();
            $t->foreignId('idp_item_id')->constrained('idp_items')->restrictOnDelete();
            $t->foreignId('activity_update_id')->nullable()->constrained('idp_activity_updates')->restrictOnDelete();
            $t->foreignId('completion_submission_id')->nullable()->constrained('idp_item_completion_submissions')->restrictOnDelete();
            $t->string('stage', 20);
            $t->unsignedBigInteger('subject_id');
            $t->unsignedInteger('submission_version');
            $t->string('status', 30)->default('parallel_pending');
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['stage', 'subject_id', 'submission_version'], 'director_idp_attempt_unique');
        });
        Schema::create('director_idp_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('director_idp_attempts')->restrictOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->unsignedSmallInteger('review_step');
            $t->string('decision', 20);
            $t->text('comment')->nullable();
            $t->json('review_data')->nullable();
            $t->timestamp('decided_at');
            $t->timestamps();
            $t->unique(['attempt_id', 'reviewer_id']);
        });
        Schema::create('director_idp_audits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('attempt_id')->nullable()->constrained('director_idp_attempts')->restrictOnDelete();
            $t->string('action');
            $t->json('payload');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        foreach (['director_idp_audits', 'director_idp_reviews', 'director_idp_attempts', 'director_idp_route_members', 'director_idp_routes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
