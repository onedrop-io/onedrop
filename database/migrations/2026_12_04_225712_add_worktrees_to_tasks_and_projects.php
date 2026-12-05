<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Worktrees from a developer's computer (WT-001..010): a task can follow a git worktree on one computer, and a linked
 * project can keep to that computer only, or take its Main from the repository's main checkout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // The computer (a desktop or `onedrop` sign-in) and the engine's own key for the worktree it follows.
            $table->unsignedBigInteger('worktree_device_id')->nullable();
            $table->string('worktree_key', 120)->nullable();
            $table->string('worktree_path')->nullable();
            $table->string('worktree_branch')->nullable();
            $table->string('worktree_head', 64)->nullable();
            $table->boolean('worktree_pushed')->default(false);
            $table->string('worktree_sync_state', 20)->nullable();
            $table->timestamp('worktree_synced_at')->nullable();
            $table->text('worktree_sync_error')->nullable();
            // Over the project's task-copy limit since then; served in this order when a copy frees up.
            $table->timestamp('worktree_waiting_since')->nullable();
            // Woke just now: its address says "Starting…" until the computer sends what's pending, or until then.
            $table->timestamp('worktree_flush_until')->nullable();

            $table->unique(['project_id', 'worktree_device_id', 'worktree_key']);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('local_only')->default(false);
            $table->boolean('main_checkout')->default(false);
            // The computer whose `onedrop link` made or linked it; the main checkout there is Main's when main_checkout.
            $table->unsignedBigInteger('linked_device_id')->nullable();
            // The main checkout's sync into Main, as the computer last reported it.
            $table->string('main_sync_state', 20)->nullable();
            $table->timestamp('main_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropUnique(['project_id', 'worktree_device_id', 'worktree_key']);
            $table->dropColumn(['worktree_device_id', 'worktree_key', 'worktree_path', 'worktree_branch', 'worktree_head', 'worktree_pushed', 'worktree_sync_state', 'worktree_synced_at', 'worktree_sync_error', 'worktree_waiting_since', 'worktree_flush_until']);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['local_only', 'main_checkout', 'linked_device_id', 'main_sync_state', 'main_synced_at']);
        });
    }
};
