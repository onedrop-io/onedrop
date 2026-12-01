<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What keeps a sandbox awake (SBX-007, SBX-014): when a person last used it, and the work holding it awake (an
     * agent run, a platform job), each until it ends or its safety cap passes. Sandbox::awakeUntil() reads both.
     */
    public function up(): void
    {
        Schema::table('sandboxes', function (Blueprint $table) {
            $table->timestamp('used_at')->nullable()->after('last_active_at');
        });

        Schema::create('sandbox_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sandbox_id')->constrained()->cascadeOnDelete();
            $table->string('reason');
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['sandbox_id', 'reason']);
        });

        // A snapshot's hold on its sandbox does what this did: it sleeps when the snapshot's over, unless used.
        Schema::table('project_snapshots', function (Blueprint $table) {
            $table->dropColumn('suspend_after');
        });
    }

    public function down(): void
    {
        Schema::table('project_snapshots', function (Blueprint $table) {
            $table->boolean('suspend_after')->default(false);
        });

        Schema::dropIfExists('sandbox_holds');

        Schema::table('sandboxes', function (Blueprint $table) {
            $table->dropColumn('used_at');
        });
    }
};
