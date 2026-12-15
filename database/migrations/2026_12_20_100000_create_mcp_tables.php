<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8: the MCP server. Bearer tokens with scopes, the activity log, two-step confirmations,
 * idempotency keys and staged uploads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            // The token acts as this user: the user's role still applies on top of the token's scopes.
            $table->foreignId('user_id')->constrained();
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 12);
            $table->json('scopes');
            $table->json('ip_allowlist')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
        });

        Schema::create('mcp_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_token_id')->nullable()->constrained();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('method', 60);
            $table->string('tool', 80)->nullable();
            $table->string('outcome', 20); // ok, preview, error, denied
            $table->string('summary', 500)->nullable();
            $table->json('request')->nullable();   // arguments, secrets redacted, large blobs elided
            $table->json('response')->nullable();  // structured result, trimmed
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tool', 'created_at']);
        });

        Schema::create('mcp_confirmations', function (Blueprint $table) {
            $table->id();
            $table->char('token', 40)->unique();
            $table->foreignId('api_token_id')->constrained();
            $table->string('tool', 80);
            $table->char('arguments_hash', 64);
            $table->json('preview')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('mcp_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_token_id')->constrained();
            $table->string('key', 120);
            $table->string('tool', 80);
            $table->char('arguments_hash', 64);
            $table->json('response');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['api_token_id', 'key']);
        });

        Schema::create('mcp_uploads', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('api_token_id')->constrained();
            $table->string('purpose', 40);
            $table->string('original_name', 255);
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedBigInteger('expected_size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('path', 255)->nullable();
            $table->string('status', 20)->default('pending'); // pending, received
            $table->foreignId('attachment_id')->nullable()->constrained();
            $table->json('extraction')->nullable();
            $table->timestamps();
            $table->index('sha256');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_uploads');
        Schema::dropIfExists('mcp_idempotency_keys');
        Schema::dropIfExists('mcp_confirmations');
        Schema::dropIfExists('mcp_activity');
        Schema::dropIfExists('api_tokens');
    }
};
