<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\AuditLog;
use Illuminate\Database\QueryException;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminApiTest extends TestCase
{
    private function admin(string $role = 'super_admin', bool $mfa = true): AdminUser
    {
        $a = AdminUser::create(['name' => 'A', 'email' => "$role@example.test", 'password' => 'correct horse battery']);
        $a->assignRole($role);
        if ($mfa) {
            $a->forceFill(['mfa_secret' => app(Google2FA::class)->generateSecretKey(32), 'mfa_confirmed_at' => now()])->save();
        }

        return $a;
    }

    private function adminToken(AdminUser $a): string
    {
        $otp = app(Google2FA::class)->getCurrentOtp($a->mfa_secret);

        return $this->postJson('/api/admin/v1/auth/login', ['email' => $a->email, 'password' => 'correct horse battery', 'otp' => $otp])
            ->assertOk()->json('access_token');
    }

    public function test_login_requires_totp(): void
    {
        $a = $this->admin();
        $this->postJson('/api/admin/v1/auth/login', ['email' => $a->email, 'password' => 'correct horse battery'])
            ->assertUnauthorized()->assertJsonPath('mfa_required', true);
        $this->postJson('/api/admin/v1/auth/login', ['email' => $a->email, 'password' => 'correct horse battery', 'otp' => '000000'])
            ->assertUnauthorized();
        $this->adminToken($a);
    }

    public function test_admin_without_mfa_can_only_enrol_mfa(): void
    {
        $a = $this->admin('super_admin', false);
        $token = $this->postJson('/api/admin/v1/auth/login', ['email' => $a->email, 'password' => 'correct horse battery'])
            ->assertOk()->assertJsonPath('mfa_setup_required', true)->json('access_token');
        $this->getJson('/api/admin/v1/access-codes', $this->bearer($token))->assertForbidden();

        $secret = $this->postJson('/api/admin/v1/mfa/setup', [], $this->bearer($token))->assertOk()->json('secret');
        $codes = $this->postJson('/api/admin/v1/mfa/confirm', ['otp' => app(Google2FA::class)->getCurrentOtp($secret)], $this->bearer($token))
            ->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);

        // A recovery code works once.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/admin/v1/auth/login', ['email' => $a->email, 'password' => 'correct horse battery', 'otp' => $codes[0]])->assertOk();
        $this->postJson('/api/admin/v1/auth/login', ['email' => $a->email, 'password' => 'correct horse battery', 'otp' => $codes[0]])->assertUnauthorized();
    }

    public function test_create_and_revoke_access_codes(): void
    {
        $token = $this->adminToken($this->admin());
        $r = $this->postJson('/api/admin/v1/access-codes', ['label' => 'Family', 'device_limit' => 3, 'count' => 2], $this->bearer($token))
            ->assertCreated();
        $this->assertCount(2, $r->json('data'));
        $plain = $r->json('data.0.code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{5}(-[A-Z2-9]{5}){3}$/', $plain);
        $this->getJson('/api/admin/v1/access-codes/'.$r->json('data.0.id'), $this->bearer($token))
            ->assertOk()->assertJsonMissingPath('code')->assertJsonMissingPath('code_hash');

        $this->app['auth']->forgetGuards();
        [$user] = $this->loginWithCode($plain);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/admin/v1/access-codes/'.$r->json('data.0.id').'/revoke', [], $this->bearer($token))->assertOk()
            ->assertJsonPath('status', 'revoked');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', $this->bearer($user['access_token']))->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'access_code.revoke']);
    }

    public function test_roles_limit_what_admins_can_do(): void
    {
        $token = $this->adminToken($this->admin('support'));
        $this->getJson('/api/admin/v1/access-codes', $this->bearer($token))->assertOk();
        $this->getJson('/api/admin/v1/servers', $this->bearer($token))->assertForbidden();
    }

    public function test_server_cannot_go_live_before_it_reports_in(): void
    {
        $token = $this->adminToken($this->admin());
        $r = $this->postJson('/api/admin/v1/servers', ['hostname' => 'gb-lon-01', 'country_code' => 'GB', 'country_name' => 'United Kingdom', 'city' => 'London'],
            $this->bearer($token))->assertCreated();
        $this->assertStringStartsWith('ashe_', $r->json('enrollment_token'));
        $this->postJson('/api/admin/v1/servers/'.$r->json('server.id').'/verify', [], $this->bearer($token))->assertStatus(409);
    }

    public function test_audit_log_is_append_only(): void
    {
        $log = AuditLog::create(['action' => 'test']);
        $this->expectException(QueryException::class);
        AuditLog::whereKey($log->id)->update(['action' => 'tampered']);
    }
}
