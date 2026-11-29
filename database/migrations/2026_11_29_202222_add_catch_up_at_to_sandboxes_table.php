<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a change meant for every running sandbox (organization secrets, the project's remote) passed this one by
     * because its provider had paused it: it's brought up to date on its next use instead of being woken (SBX-014).
     */
    public function up(): void
    {
        Schema::table('sandboxes', function (Blueprint $table) {
            $table->timestamp('catch_up_at')->nullable()->after('stopped_at');
        });
    }

    public function down(): void
    {
        Schema::table('sandboxes', function (Blueprint $table) {
            $table->dropColumn('catch_up_at');
        });
    }
};
