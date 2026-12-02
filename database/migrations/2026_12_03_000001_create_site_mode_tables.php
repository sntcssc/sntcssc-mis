<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_mode_policies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('mode', 32)->index(); // production | demo | beta | testing
            $table->string('name', 150);
            $table->string('slug', 160)->unique();
            $table->boolean('is_active')->default(false)->index();
            $table->string('access_level', 40)->default('public_with_warning');
            $table->string('warning_title', 200)->nullable();
            $table->text('warning_message');
            $table->string('warning_severity', 20)->default('warning'); // info | warning | danger | amber
            $table->string('banner_position', 20)->default('top'); // top | bottom | floating
            $table->boolean('is_dismissible')->default(false);
            $table->boolean('show_environment_badge')->default(true);
            $table->boolean('block_writes_in_demo')->default(false);
            $table->boolean('restrict_api')->default(false);
            $table->json('allowed_roles')->nullable();
            $table->json('allowed_ips')->nullable();
            $table->json('allowed_routes')->nullable();
            $table->json('restricted_routes')->nullable();
            $table->string('bypass_token_hash')->nullable();
            $table->string('bypass_token_hint', 32)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['mode', 'is_active']);
        });

        Schema::create('site_mode_access_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_id')->constrained('site_mode_policies')->cascadeOnDelete();
            $table->string('rule_type', 32)->index(); // ip | email | domain | invite_code | user
            $table->string('rule_value', 255)->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 150)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['policy_id', 'rule_type', 'is_active']);
        });

        Schema::create('site_mode_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_id')->nullable()->constrained('site_mode_policies')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 50)->index();
            $table->string('mode', 32)->index();
            $table->string('ip_address', 45)->nullable()->index();
            $table->text('user_agent')->nullable();
            $table->string('request_path', 500)->nullable();
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_mode_logs');
        Schema::dropIfExists('site_mode_access_rules');
        Schema::dropIfExists('site_mode_policies');
    }
};
