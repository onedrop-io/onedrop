<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A person's MCP servers in an organization (AGT-021), which their projects' agents reach through OneDrop.
     */
    public function up(): void
    {
        Schema::create('mcp_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->string('url', 2048);
            $table->text('headers')->nullable();
            $table->text('oauth')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->string('status')->default('connected');
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'user_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_servers');
    }
};
