<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * OneDrop's copy of the MCP Registry's servers that have an address (AGT-021), for searching in Settings.
     */
    public function up(): void
    {
        Schema::create('mcp_registry_servers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('url', 2048);
            $table->string('website_url', 2048)->nullable();
            $table->string('icon_url', 2048)->nullable();
            $table->text('headers')->nullable();
            $table->timestamp('registry_updated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_registry_servers');
    }
};
