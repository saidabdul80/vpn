<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 7 (reduced): Threat Protection, Dedicated IP, Double VPN for the browser proxy. */
return new class extends Migration
{
    public function up(): void
    {
        // Key/value settings edited from the dashboard (also used by billing in Phase 8).
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::table('access_codes', function (Blueprint $table) {
            // User preferences synced across devices, e.g. {"threat_protection": ["malware"]}.
            $table->json('settings')->nullable()->after('features');
        });
        // Until now every code stored "[]" meaning "nothing special". From Phase 7, NULL = plan/default features.
        DB::table('access_codes')->where('features', '[]')->update(['features' => null]);

        Schema::table('servers', function (Blueprint $table) {
            $table->boolean('dedicated')->default(false)->after('proxy_enabled');
            $table->foreignId('dedicated_access_code_id')->nullable()->after('dedicated')
                ->constrained('access_codes')->nullOnDelete();
            $table->timestamp('dedicated_assigned_at')->nullable()->after('dedicated_access_code_id');
            $table->timestamp('dedicated_released_at')->nullable()->after('dedicated_assigned_at');
            // Browsers reach the proxy on tcp/443 (nodes redirect it to the gateway's 8443).
            $table->unsignedInteger('proxy_port')->default(443)->change();
        });

        Schema::create('double_vpn_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignId('exit_server_id')->constrained('servers')->cascadeOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['entry_server_id', 'exit_server_id']);
        });

        Schema::create('blocklists', function (Blueprint $table) {
            $table->id();
            $table->string('category', 32);          // malware | ads
            $table->string('name', 100);
            $table->string('source_url', 500);
            $table->string('format', 16)->default('domains'); // domains | hosts
            $table->string('licence', 64)->nullable();
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('entry_count')->default(0);
            $table->char('content_sha256', 64)->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
            $table->index(['category', 'enabled']);
        });

        $now = now();
        DB::table('blocklists')->insert([
            ['category' => 'malware', 'name' => 'HaGeZi Threat Intelligence Feeds (mini)', 'format' => 'domains', 'licence' => 'GPL-3.0',
                'source_url' => 'https://raw.githubusercontent.com/hagezi/dns-blocklists/main/wildcard/tif.mini-onlydomains.txt',
                'enabled' => true, 'created_at' => $now, 'updated_at' => $now],
            ['category' => 'ads', 'name' => 'HaGeZi Light (ads, tracking, telemetry)', 'format' => 'domains', 'licence' => 'GPL-3.0',
                'source_url' => 'https://raw.githubusercontent.com/hagezi/dns-blocklists/main/wildcard/light-onlydomains.txt',
                'enabled' => true, 'created_at' => $now, 'updated_at' => $now],
            ['category' => 'ads', 'name' => 'StevenBlack unified hosts', 'format' => 'hosts', 'licence' => 'MIT',
                'source_url' => 'https://raw.githubusercontent.com/StevenBlack/hosts/master/hosts',
                'enabled' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('blocklists');
        Schema::dropIfExists('double_vpn_routes');
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dedicated_access_code_id');
            $table->dropColumn(['dedicated', 'dedicated_assigned_at', 'dedicated_released_at']);
            $table->unsignedInteger('proxy_port')->default(8443)->change();
        });
        Schema::table('access_codes', fn (Blueprint $table) => $table->dropColumn('settings'));
        Schema::dropIfExists('settings');
    }
};
