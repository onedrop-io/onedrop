<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When someone chose to start on AI credits instead of connecting their own AI after signing up (AI-001, CREDIT-001).
 * People who signed up before the step was asked on credit installs count as done.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('ai_onboarded_at')->nullable();
        });

        DB::table('users')->update(['ai_onboarded_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ai_onboarded_at');
        });
    }
};
