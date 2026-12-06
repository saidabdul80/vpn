<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccessCodeAuthTest extends TestCase
{
    public function test_login_with_code_returns_tokens_and_registers_device(): void
    {
        [$code, $plain] = $this->makeCode(['device_limit' => 2]);
        [$json, $device] = $this->loginWithCode($plain);

        $this->assertNotEmpty($json['access_token']);
        $this->assertNotEmpty($json['refresh_token']);
        $this->assertSame($code->id, $device->access_code_id);
        $this->getJson('/api/v1/me', $this->bearer($json['access_token']))
            ->assertOk()->assertJsonPath('devices_in_use', 1)->assertJsonPath('device_limit', 2);
    }

    public function test_plain_code_is_never_stored(): void
    {
        [, $plain] = $this->makeCode();
        $normalized = str_replace('-', '', $plain);
        foreach (DB::table('access_codes')->get() as $row) {
            foreach ((array) $row as $value) {
                $this->assertStringNotContainsString($normalized, (string) $value);
            }
        }
    }

    public function test_code_input_is_normalised(): void
    {
        [, $plain] = $this->makeCode();
        $this->loginWithCode(strtolower(str_replace('-', ' ', $plain)));
    }

    public function test_wrong_code_is_rejected_and_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/code', ['code' => 'AAAAA-BBBBB-CCCCC-DDDDD', 'device_name' => 'x', 'platform' => 'android'])
                ->assertUnauthorized();
        }
        [, $plain] = $this->makeCode();
        $this->postJson('/api/v1/auth/code', ['code' => $plain, 'device_name' => 'x', 'platform' => 'android'])
            ->assertStatus(429);
    }

    public function test_device_limit_is_enforced(): void
    {
        [, $plain] = $this->makeCode(['device_limit' => 1]);
        $this->loginWithCode($plain);
        $this->postJson('/api/v1/auth/code', ['code' => $plain, 'device_name' => 'Laptop', 'platform' => 'windows'])
            ->assertForbidden()->assertJsonPath('code', 'device_limit_reached');
    }

    public function test_suspended_and_expired_codes_cannot_log_in(): void
    {
        [$suspended, $p1] = $this->makeCode();
        $suspended->update(['status' => 'suspended']);
        [$expired, $p2] = $this->makeCode();
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        foreach ([$p1, $p2] as $p) {
            $this->postJson('/api/v1/auth/code', ['code' => $p, 'device_name' => 'x', 'platform' => 'ios'])->assertUnauthorized();
        }
    }

    public function test_existing_session_stops_working_when_code_is_suspended(): void
    {
        [$code, $plain] = $this->makeCode();
        [$json] = $this->loginWithCode($plain);
        $code->update(['status' => 'suspended']);
        $this->getJson('/api/v1/me', $this->bearer($json['access_token']))->assertUnauthorized();
    }

    public function test_refresh_rotates_and_reuse_revokes_the_family(): void
    {
        [, $plain] = $this->makeCode();
        [$json] = $this->loginWithCode($plain);

        $r1 = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $json['refresh_token']])->assertOk();
        $new = $r1->json();
        $this->assertNotSame($json['refresh_token'], $new['refresh_token']);
        $this->getJson('/api/v1/me', $this->bearer($json['access_token']))->assertUnauthorized(); // old access token gone
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', $this->bearer($new['access_token']))->assertOk();

        // Replaying the first refresh token = theft signal: whole family revoked.
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $json['refresh_token']])->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $new['refresh_token']])->assertUnauthorized();
        $this->assertDatabaseHas('security_events', ['type' => 'refresh_token_reuse']);
    }

    public function test_logout_frees_the_device_slot(): void
    {
        [, $plain] = $this->makeCode(['device_limit' => 1]);
        [$json] = $this->loginWithCode($plain);
        $this->postJson('/api/v1/auth/logout', [], $this->bearer($json['access_token']))->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->loginWithCode($plain); // slot available again
    }

    public function test_devices_of_another_code_are_not_accessible(): void
    {
        [, $a] = $this->makeCode();
        [, $b] = $this->makeCode();
        [$ja] = $this->loginWithCode($a);
        [, $deviceB] = $this->loginWithCode($b);
        $this->deleteJson('/api/v1/devices/'.$deviceB->public_id, [], $this->bearer($ja['access_token']))->assertNotFound();
        $this->assertSame('active', $deviceB->fresh()->status);
    }
}
