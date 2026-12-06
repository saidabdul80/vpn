<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Core Ashlab VPN schema (MariaDB). See docs/architecture/03-database-schema.md.
 * IP addresses are stored as strings (MariaDB has no INET type).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_codes', function (Blueprint $table) {
            $table->id();
            $table->string('label');
            $table->char('code_hash', 64)->unique();      // HMAC-SHA256(pepper, normalised code)
            $table->string('code_hint', 8);                 // last 4 characters, for admins
            $table->unsignedSmallInteger('device_limit')->default(5);
            $table->json('features')->nullable();
            $table->string('status', 16)->default('active'); // active|suspended|revoked|expired
            $table->string('source', 16)->default('admin');  // admin|purchase
            $table->boolean('is_complimentary')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->char('code', 2)->primary();
            $table->string('name');
        });

        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->char('country_code', 2);
            $table->foreign('country_code')->references('code')->on('countries');
            $table->string('name');
            $table->decimal('lat', 8, 5)->nullable();
            $table->decimal('lng', 8, 5)->nullable();
            $table->unique(['country_code', 'name']);
        });

        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('hostname', 32)->unique();       // e.g. gb-lon-01 = agent cert CN = token audience
            $table->foreignId('city_id')->constrained('cities');
            $table->string('provider', 16)->default('lightsail');
            $table->string('provider_region', 32)->nullable();
            $table->string('ipv4', 15)->nullable();
            $table->string('status', 16)->default('provisioning');
            // provisioning|verifying|active|degraded|maintenance|disabled|decommissioned
            $table->string('wg_public_key', 44)->nullable()->unique();
            $table->unsignedInteger('wg_port')->default(51820);
            $table->string('wg_address', 18)->default('10.8.0.1/16'); // gateway/prefix
            $table->unsignedInteger('proxy_port')->default(8443);
            $table->boolean('proxy_enabled')->default(true);
            $table->unsignedInteger('capacity_peers')->default(500);
            $table->json('features')->nullable();
            $table->unsignedBigInteger('desired_revision')->default(1);
            $table->unsignedBigInteger('applied_revision')->default(0);
            $table->char('agent_cert_fingerprint', 64)->nullable()->unique(); // sha256 of DER
            $table->timestamp('agent_cert_expires_at')->nullable();
            $table->string('agent_version', 32)->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->json('last_health')->nullable();
            $table->unsignedInteger('peers_active')->default(0);
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('server_enrollment_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();            // proxy token "sub"
            $table->foreignId('access_code_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            $table->string('platform', 16);                 // android|ios|windows|macos|linux|chrome
            $table->string('app_version', 32)->nullable();
            $table->string('wg_public_key', 44)->nullable()->unique();
            $table->string('status', 16)->default('active'); // active|revoked
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['access_code_id', 'status']);
        });

        Schema::create('connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('protocol', 16)->default('wireguard');
            $table->string('tunnel_ipv4', 15);
            $table->string('status', 16)->default('active'); // active|closed
            // Only active rows hold an address; closed rows set this to NULL so the IP can be reused.
            $table->string('active_ip_key', 48)->nullable()->unique(); // "<server_id>:<ip>"
            $table->unsignedBigInteger('last_rx_bytes')->default(0);
            $table->unsignedBigInteger('last_tx_bytes')->default(0);
            $table->timestamp('last_handshake_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['server_id', 'status']);
            $table->index(['device_id', 'status']);
        });

        Schema::create('proxy_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('jti', 40)->unique();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('access_code_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->char('family', 26)->index();            // rotation family (ULID)
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('usage_daily', function (Blueprint $table) {
            $table->foreignId('access_code_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedBigInteger('rx_bytes')->default(0);
            $table->unsignedBigInteger('tx_bytes')->default(0);
            $table->primary(['access_code_id', 'date']);
        });

        Schema::create('server_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at');
            $table->float('cpu_percent');
            $table->float('memory_percent');
            $table->float('load1');
            $table->unsignedInteger('peers_total');
            $table->unsignedInteger('peers_active');
            $table->unsignedBigInteger('rx_bytes');
            $table->unsignedBigInteger('tx_bytes');
            $table->index(['server_id', 'recorded_at']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 48);
            $table->string('severity', 16)->default('medium');
            $table->foreignId('access_code_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->json('details')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['security_events', 'audit_logs', 'server_metrics', 'usage_daily', 'refresh_tokens', 'proxy_tokens',
            'connections', 'devices', 'server_enrollment_tokens', 'servers', 'cities', 'countries', 'access_codes'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
