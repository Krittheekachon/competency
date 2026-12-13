<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_rounds', function (Blueprint $table): void {
            $table->string('idp_fill_mode', 10)->default('form')->after('competency_assignment_mode');
        });

        // The mode used to be one system-wide setting. Carry it into every existing round
        // so nothing changes for rounds that are already running.
        $legacy = Schema::hasTable('system_settings')
            ? DB::table('system_settings')->where('key', 'idp_fill_mode')->value('value')
            : null;
        if (in_array($legacy, ['quick', 'form'], true)) {
            DB::table('assessment_rounds')->update(['idp_fill_mode' => $legacy]);
        }
    }

    public function down(): void
    {
        Schema::table('assessment_rounds', function (Blueprint $table): void {
            $table->dropColumn('idp_fill_mode');
        });
    }
};
