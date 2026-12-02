<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The home folder that follows its owner into their projects (DRIVE-005): a file's permissions, kept for Home, and
 * what of it each project gets.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('drive_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('mode')->nullable()->after('sha256');
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->string('home_folder')->default('all')->after('track_requirements');
            $table->json('home_items')->nullable()->after('home_folder');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('drive_items', function (Blueprint $table) {
            $table->dropColumn('mode');
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['home_folder', 'home_items']);
        });
    }
};
