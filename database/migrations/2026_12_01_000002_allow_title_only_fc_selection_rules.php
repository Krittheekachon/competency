<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('position_fc_selection_rules', function (Blueprint $table): void {
            $table->unsignedBigInteger('position_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('position_fc_selection_rules')->whereNull('position_id')->exists()) {
            throw new RuntimeException('Cannot roll back while title-only FC selection rules exist.');
        }
        Schema::table('position_fc_selection_rules', function (Blueprint $table): void {
            $table->unsignedBigInteger('position_id')->nullable(false)->change();
        });
    }
};
