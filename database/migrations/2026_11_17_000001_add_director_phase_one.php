<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $role = [
            'key' => 'director', 'name_th' => 'ผู้อำนวยการ', 'name_en' => 'Director',
            'created_at' => now(), 'updated_at' => now(),
        ];
        if (Schema::hasColumn('roles', 'role_key')) {
            $role['role_key'] = 'director';
        }
        if (Schema::hasColumn('roles', 'role_id')) {
            $role['role_id'] = ((int) DB::table('roles')->max('role_id')) + 1;
        }
        DB::table('roles')->insertOrIgnore($role);

        Schema::create('director_view_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('director_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('scope')->default('all_support');
            $table->json('support_unit_ids')->nullable();
            $table->string('detail')->default('competency');
            $table->timestamps();
        });

        Schema::create('director_assessment_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('assessment_id')->constrained('assessments')->restrictOnDelete();
            $table->string('action');
            $table->json('before_values');
            $table->json('after_values');
            $table->timestampTz('occurred_at');
            $table->index(['assessment_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('director_assessment_audits');
        Schema::dropIfExists('director_view_settings');
        DB::table('roles')->where('key', 'director')->whereNotIn('id', DB::table('users')->select('role_id'))->delete();
    }
};
