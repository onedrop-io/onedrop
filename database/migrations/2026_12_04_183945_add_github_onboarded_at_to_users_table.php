<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When someone connected GitHub or skipped it after signing up (GIT-032). People who signed up before the step
 * existed count as done, so only new sign-ups are asked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('github_onboarded_at')->nullable();
        });

        DB::table('users')->update(['github_onboarded_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('github_onboarded_at');
        });
    }
};
