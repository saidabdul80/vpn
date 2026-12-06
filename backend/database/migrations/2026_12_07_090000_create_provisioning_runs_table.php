<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 4: provisioning runs (Terraform + Ansible) triggered from the dashboard, and resolved security events. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('provider_zone', 32)->nullable()->after('provider_region');
            $table->string('bundle_id', 32)->nullable()->after('provider_zone');
        });

        Schema::create('provisioning_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);                       // provision|destroy
            $table->string('status', 16)->default('queued');  // queued|running|succeeded|failed
            $table->foreignId('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->longText('output')->nullable();
            $table->integer('exit_code')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['server_id', 'status']);
        });

        Schema::table('security_events', function (Blueprint $table) {
            $table->foreignId('resolved_by')->nullable()->after('resolved_at')->constrained('admin_users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('security_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('resolved_by');
        });
        Schema::dropIfExists('provisioning_runs');
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['provider_zone', 'bundle_id']);
        });
    }
};
