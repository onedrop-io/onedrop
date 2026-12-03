<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stretches of time a sandbox was estimated to run (USAGE-002).
     */
    public function up(): void
    {
        Schema::create('sandbox_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sandbox_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider');
            $table->timestamp('started_at');
            $table->timestamp('ended_at');

            $table->index(['sandbox_id', 'ended_at']);
            $table->index(['user_id', 'ended_at']);
            $table->index(['organization_id', 'ended_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sandbox_sessions');
    }
};
