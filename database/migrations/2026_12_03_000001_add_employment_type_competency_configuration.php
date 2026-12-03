<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employment_types', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name_th');
            $table->string('name_en')->nullable();
            $table->boolean('is_active')->default(true);
            $table->smallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('employment_type_id')->nullable()->index();
        });

        Schema::create('employment_type_competencies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('assessment_round_id')->constrained('assessment_rounds')->cascadeOnDelete();
            $table->foreignId('employment_type_id')->constrained('employment_types')->cascadeOnDelete();
            $table->foreignId('competency_id')->constrained('competencies')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['assessment_round_id', 'employment_type_id', 'competency_id'], 'employment_type_competency_unique');
            $table->index('assessment_round_id');
        });

        Schema::table('assessment_rounds', function (Blueprint $table): void {
            // position = existing behaviour; employment_type = bind competencies to the person's type.
            $table->string('competency_assignment_mode', 20)->default('position');
        });

        Schema::table('user_round_profiles', function (Blueprint $table): void {
            // Snapshot at round start so a later type change never rewrites past assessments.
            $table->unsignedBigInteger('employment_type_id')->nullable()->index();
        });

        $now = now();
        DB::table('employment_types')->insertOrIgnore([
            ['key' => 'civil_servant', 'name_th' => 'ข้าราชการ', 'name_en' => 'Civil Servant', 'is_active' => true, 'sort_order' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'university_employee', 'name_th' => 'พนักงานมหาวิทยาลัย', 'name_en' => 'University Employee', 'is_active' => true, 'sort_order' => 20, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'government_employee', 'name_th' => 'พนักงานราชการ', 'name_en' => 'Government Employee', 'is_active' => true, 'sort_order' => 30, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'permanent_employee', 'name_th' => 'ลูกจ้างประจำ', 'name_en' => 'Permanent Employee', 'is_active' => true, 'sort_order' => 40, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'temporary_employee', 'name_th' => 'ลูกจ้างชั่วคราว', 'name_en' => 'Temporary Employee', 'is_active' => true, 'sort_order' => 50, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('user_round_profiles', function (Blueprint $table): void {
            $table->dropColumn('employment_type_id');
        });
        Schema::table('assessment_rounds', function (Blueprint $table): void {
            $table->dropColumn('competency_assignment_mode');
        });
        Schema::dropIfExists('employment_type_competencies');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('employment_type_id');
        });
        Schema::dropIfExists('employment_types');
    }
};
