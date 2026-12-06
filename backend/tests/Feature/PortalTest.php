<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ServerController;
use App\Models\AdminUser;
use App\Models\DeviceLinkToken;
use App\Services\AccessCodes;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PortalTest extends TestCase
{
    private function signIn(string $plain): void
    {
        $this->post('/login', ['code' => $plain])->assertRedirect('/account');
    }

    public function test_landing_page_lists_only_available_locations(): void
    {
        $this->liveServer('gb-lon-01', 'GB', 'London');
        [$down] = ServerController::createServer(['hostname' => 'jp-tyo-01', 'country_code' => 'JP', 'country_name' => 'Japan', 'city' => 'Tokyo']);
        $this->get('/')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Portal/Home')
            ->has('locations', 1)->where('locations.0.code', 'GB')->where('locations.0.cities', ['London'])
            ->missing('locations.0.servers'));
    }

    public function test_sign_in_with_code_does_not_use_a_device_slot(): void
    {
        [$code, $plain] = $this->makeCode(['device_limit' => 1]);
        $this->get('/account')->assertRedirect('/');
        $this->post('/login', ['code' => 'WRONG-WRONG-WRONG-WRONG'])->assertSessionHasErrors('code');
        $this->post('/login', ['code' => strtolower($plain)])->assertRedirect('/account');
        $this->get('/')->assertRedirect('/account');
        $this->get('/account')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Portal/Account')
            ->where('access.hint', $code->code_hint)->has('devices', 0)->missing('access.code_hash'));
        $this->assertSame(0, $code->devices()->count());
        $this->post('/account/logout')->assertRedirect('/');
        $this->get('/account')->assertRedirect('/');
    }

    public function test_inactive_codes_cannot_sign_in_and_sessions_end_when_code_changes(): void
    {
        [$code, $plain] = $this->makeCode();
        $code->forceFill(['status' => 'suspended'])->save();
        $this->post('/login', ['code' => $plain])->assertSessionHasErrors(['code' => 'This access code is suspended.']);
        $code->forceFill(['status' => 'active'])->save();

        $this->signIn($plain);
        app(AccessCodes::class)->regenerate($code); // admin issued a new code
        $this->app['auth']->forgetGuards();
        $this->get('/account')->assertRedirect('/');

        [$c2, $p2] = $this->makeCode();
        $this->signIn($p2);
        $c2->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();
        $this->get('/account')->assertRedirect('/');
    }

    public function test_sign_in_is_rate_limited_per_ip(): void
    {
        foreach (range(1, 5) as $_) {
            $this->post('/login', ['code' => 'WRONG-WRONG-WRONG-WRONG']);
        }
        [, $plain] = $this->makeCode();
        $this->post('/login', ['code' => $plain])->assertSessionHasErrors(['code' => 'Too many attempts. Try again later.']);
    }

    public function test_link_token_signs_the_extension_in_once(): void
    {
        [$code, $plain] = $this->makeCode(['device_limit' => 1]);
        $this->signIn($plain);
        $token = $this->postJson('/account/extension-link')->assertOk()->json('link_token');
        $this->assertStringStartsWith('ashl_', $token);
        $this->assertDatabaseMissing('device_link_tokens', ['token_hash' => $token]);

        $body = ['link_token' => $token, 'device_name' => 'Chrome on Linux', 'platform' => 'chrome'];
        $r = $this->postJson('/api/v1/auth/link', $body)->assertCreated();
        $this->assertSame('chrome', $r->json('device.platform'));
        $this->postJson('/api/v1/auth/link', $body)->assertUnauthorized(); // single use
        $this->getJson('/api/v1/me', $this->bearer($r->json('access_token')))->assertOk()->assertJsonPath('label', 'Test');

        // Device limit still applies.
        $t2 = $this->postJson('/account/extension-link')->json('link_token');
        $this->postJson('/api/v1/auth/link', ['link_token' => $t2] + $body)->assertForbidden();

        // Expired tokens are refused.
        $t3 = DeviceLinkToken::issue($code);
        $this->travel(DeviceLinkToken::TTL_MINUTES + 1)->minutes();
        $this->postJson('/api/v1/auth/link', ['link_token' => $t3] + $body)->assertUnauthorized();
    }

    public function test_link_requires_a_signed_in_session(): void
    {
        $this->postJson('/account/extension-link')->assertUnauthorized();
    }

    public function test_devices_can_be_signed_out_from_the_account_page(): void
    {
        [$code, $plain] = $this->makeCode();
        [, $device] = $this->loginWithCode($plain);
        [, $other] = $this->loginWithCode($this->makeCode()[1]);
        $this->signIn($plain);
        $this->get('/account')->assertInertia(fn (Assert $p) => $p->has('devices', 1)->where('devices.0.id', $device->public_id));
        $this->delete("/account/devices/{$other->public_id}")->assertNotFound(); // not ours
        $this->delete("/account/devices/{$device->public_id}")->assertSessionHas('success');
        $this->assertSame('revoked', $device->fresh()->status);
    }

    public function test_extension_download_requires_sign_in(): void
    {
        $zip = sys_get_temp_dir().'/ashlab-ext-'.uniqid().'.zip';
        File::put($zip, 'PK-test');
        config(['ashlab.extension.zip' => $zip]);
        $this->get('/account/extension/download')->assertRedirect('/');
        [, $plain] = $this->makeCode();
        $this->signIn($plain);
        $this->get('/account')->assertInertia(fn (Assert $p) => $p->where('extension.download', true));
        $r = $this->get('/account/extension/download')->assertOk();
        $this->assertStringContainsString('attachment; filename=ashlab-vpn-chrome-', $r->headers->get('Content-Disposition'));
        File::delete($zip);
    }

    public function test_admin_seeder_creates_the_first_super_admin_once(): void
    {
        putenv('ASHLAB_ADMIN_EMAIL=Owner@Example.test');
        putenv('ASHLAB_ADMIN_NAME=Owner');
        try {
            $this->seed(AdminUserSeeder::class);
            $this->seed(AdminUserSeeder::class);
        } finally {
            putenv('ASHLAB_ADMIN_EMAIL');
            putenv('ASHLAB_ADMIN_NAME');
        }
        $admins = AdminUser::where('email', 'owner@example.test')->get();
        $this->assertCount(1, $admins);
        $this->assertTrue($admins[0]->hasRole('super_admin'));
        $this->assertFalse($admins[0]->hasMfa());
    }
}
