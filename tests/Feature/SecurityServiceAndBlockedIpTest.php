<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckBlockedIp;
use App\Models\BlockedIp;
use App\Models\Setting;
use App\Models\User;
use App\Services\SecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityServiceAndBlockedIpTest extends TestCase
{
    use RefreshDatabase;

    protected SecurityService $securityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->securityService = app(SecurityService::class);
        Cache::flush();
    }

    public function test_temporary_timeout_stores_string_and_does_not_crash_on_get_active_block(): void
    {
        $testIp = '203.0.113.42';

        // Record failed logins up to limit
        for ($i = 0; $i < SecurityService::MAX_IP_ATTEMPTS; $i++) {
            $this->securityService->recordFailedLogin($testIp, 'attacker@example.com');
        }

        $this->assertTrue($this->securityService->isIpBlocked($testIp));

        $block = $this->securityService->getActiveBlock($testIp);
        $this->assertNotNull($block);
        $this->assertInstanceOf(BlockedIp::class, $block);
        $this->assertInstanceOf(\DateTimeInterface::class, $block->expires_at);
        $this->assertTrue($block->expires_at->isFuture());
    }

    public function test_get_active_block_handles_incomplete_class_gracefully(): void
    {
        $testIp = '203.0.113.99';

        // Simulate legacy cache entry serialized before the fix with restricted allowed_classes
        $serialized = serialize(Carbon::now()->addMinutes(15));
        $incompleteClass = unserialize($serialized, ['allowed_classes' => false]);
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $incompleteClass);

        Cache::put("security:ip_timeout:{$testIp}", $incompleteClass, 900);

        // Must not throw TypeError: preg_match(): Argument #2 ($subject) must be of type string, __PHP_Incomplete_Class given
        $block = $this->securityService->getActiveBlock($testIp);

        $this->assertNotNull($block);
        $this->assertInstanceOf(BlockedIp::class, $block);
        $this->assertInstanceOf(\DateTimeInterface::class, $block->expires_at);
    }

    public function test_blocked_ip_model_mutator_safely_handles_incomplete_class(): void
    {
        $serialized = serialize(Carbon::now()->addMinutes(10));
        $incompleteClass = unserialize($serialized, ['allowed_classes' => false]);

        $model = new BlockedIp([
            'ip_address' => '198.51.100.1',
            'reason' => 'Test timeout',
            'expires_at' => $incompleteClass,
            'is_active' => true,
        ]);

        $this->assertNotNull($model->expires_at);
        $this->assertInstanceOf(\DateTimeInterface::class, $model->expires_at);
    }

    public function test_check_blocked_ip_middleware_returns_403_for_timed_out_ip(): void
    {
        $testIp = '203.0.113.50';

        // Set timeout
        Cache::put("security:ip_timeout:{$testIp}", Carbon::now()->addMinutes(15)->toIso8601String(), 900);

        // Non-login unauthenticated routes must still be blocked with 403
        $request = Request::create('/forgot-password', 'GET', server: ['REMOTE_ADDR' => $testIp]);

        $middleware = app(CheckBlockedIp::class);
        $response = $middleware->handle($request, function () {
            return response('OK', 200);
        });

        $this->assertEquals(403, $response->getStatusCode());

        // Login route passes through so an unauthenticated Administrator can still sign in
        $loginRequest = Request::create('/login', 'GET', server: ['REMOTE_ADDR' => $testIp]);
        $loginResponse = $middleware->handle($loginRequest, function () {
            return response('OK', 200);
        });

        $this->assertEquals(200, $loginResponse->getStatusCode());
    }

    public function test_admin_can_still_login_from_timed_out_or_blocked_ip_while_non_admin_is_blocked(): void
    {
        $testIp = '203.0.113.66';

        $admin = User::factory()->create([
            'username' => 'admin_recovery',
            'email' => 'admin_recovery@smkn1bangsri.sch.id',
            'role' => 'admin',
            'status' => 'active',
            'password' => Hash::make('AdminSecret123!'),
        ]);

        $student = User::factory()->create([
            'username' => '998877',
            'email' => '998877@smkn1bangsri.sch.id',
            'role' => 'student',
            'status' => 'active',
            'password' => Hash::make('StudentSecret123!'),
        ]);

        // Put IP under temporary timeout AND lock admin account on this IP
        Cache::put("security:ip_timeout:{$testIp}", Carbon::now()->addMinutes(15)->toIso8601String(), 900);
        Cache::put(
            'security:account_locked:'.md5('admin_recovery|'.$testIp),
            Carbon::now()->addMinutes(15)->toIso8601String(),
            900
        );

        // 1. Non-admin with valid credentials must still be blocked
        $studentResponse = $this->withServerVariables(['REMOTE_ADDR' => $testIp])
            ->post('/login', [
                'account_type' => 'siswa',
                'nis' => '998877',
                'password' => 'StudentSecret123!',
            ]);
        $studentResponse->assertSessionHasErrors('nis');
        $this->assertGuest();

        // 2. Admin with WRONG password must still be blocked
        $wrongAdminResponse = $this->withServerVariables(['REMOTE_ADDR' => $testIp])
            ->post('/login', [
                'account_type' => 'admin',
                'identity' => 'admin_recovery',
                'password' => 'WrongPassword!',
            ]);
        $wrongAdminResponse->assertSessionHasErrors('identity');
        $this->assertGuest();

        // 3. Active Admin with VALID password MUST be able to sign in and recover
        $adminResponse = $this->withServerVariables(['REMOTE_ADDR' => $testIp])
            ->post('/login', [
                'account_type' => 'admin',
                'identity' => 'admin_recovery',
                'password' => 'AdminSecret123!',
            ]);
        $adminResponse->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_expired_timeout_is_cleaned_up_automatically(): void
    {
        $testIp = '203.0.113.77';

        // Put an already expired timestamp
        Cache::put("security:ip_timeout:{$testIp}", Carbon::now()->subMinutes(5)->toIso8601String(), 900);

        $this->assertFalse($this->securityService->isIpBlocked($testIp));
        $this->assertNull($this->securityService->getActiveBlock($testIp));
        $this->assertEquals(0, $this->securityService->getIpTimeoutRemainingMinutes($testIp));
    }

    public function test_account_suspension_can_be_disabled_and_prevents_account_lockout(): void
    {
        $testIp = '203.0.113.88';
        $targetUser = 'student_test_'.rand(100, 999);

        // 1. By default, account suspension is enabled
        $this->assertTrue(Setting::isAccountSuspensionEnabled());
        $this->assertTrue($this->securityService->isAccountSuspensionEnabled());

        // 2. Disable account suspension via Setting
        Setting::set('security_account_suspension_enabled', '0');
        $this->assertFalse(Setting::isAccountSuspensionEnabled());
        $this->assertFalse($this->securityService->isAccountSuspensionEnabled());

        // 3. Trigger 20 failed login attempts for this target account
        for ($i = 0; $i < 20; $i++) {
            $this->securityService->recordFailedLogin($testIp, $targetUser);
        }

        // Account must NOT be locked
        $this->assertFalse($this->securityService->isAccountLocked($targetUser, $testIp));
        $this->assertEquals(0, $this->securityService->getAccountLockRemainingMinutes($targetUser, $testIp));

        // 4. Re-enable account suspension
        Setting::set('security_account_suspension_enabled', '1');
        $this->assertTrue($this->securityService->isAccountSuspensionEnabled());
    }

    public function test_admin_can_toggle_account_suspension_via_route(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
            'password' => Hash::make('password'),
        ]);

        Setting::set('security_account_suspension_enabled', '1');
        $this->assertTrue(Setting::isAccountSuspensionEnabled());

        // Toggle OFF
        $response = $this->actingAs($admin)
            ->post(route('admin.monitoring.toggle-account-suspension'));

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertFalse(Setting::isAccountSuspensionEnabled());

        // Toggle back ON
        $response2 = $this->actingAs($admin)
            ->post(route('admin.monitoring.toggle-account-suspension'));

        $response2->assertRedirect();
        $response2->assertSessionHas('success');
        $this->assertTrue(Setting::isAccountSuspensionEnabled());

        $admin->delete();
    }

    public function test_fixed_window_counter_expires_without_sliding_extension(): void
    {
        $testIp = '203.0.113.101';

        try {
            // 10 failures at T=0
            for ($i = 0; $i < 10; $i++) {
                $this->securityService->recordFailedLogin($testIp, "user_{$i}@example.com");
            }
            $this->assertFalse($this->securityService->isIpBlocked($testIp));

            // Advance 2 minutes (still inside 3-minute fixed window) -> 4 more failures (total 14)
            $this->travel(2)->minutes();
            for ($i = 10; $i < 14; $i++) {
                $this->securityService->recordFailedLogin($testIp, "user_{$i}@example.com");
            }
            $this->assertFalse($this->securityService->isIpBlocked($testIp));

            // Advance 2 more minutes (T=4 min, past original 3-minute fixed window) -> window must have reset
            $this->travel(2)->minutes();
            $this->securityService->recordFailedLogin($testIp, 'user_15@example.com');

            $this->assertFalse($this->securityService->isIpBlocked($testIp));
        } finally {
            $this->travelBack();
        }
    }

    public function test_disabling_account_suspension_also_disables_automatic_ip_timeout_but_keeps_manual_block(): void
    {
        $testIp = '203.0.113.102';
        Setting::set('security_account_suspension_enabled', '0');

        for ($i = 0; $i < SecurityService::MAX_IP_ATTEMPTS + 5; $i++) {
            $this->securityService->recordFailedLogin($testIp, "user_{$i}@example.com");
        }

        // Automatic IP timeout must NOT trigger when suspension is disabled
        $this->assertFalse($this->securityService->isIpBlocked($testIp));
        $this->assertNull($this->securityService->getActiveBlock($testIp));

        // Manual block by Admin in database must still be enforced
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        BlockedIp::create([
            'ip_address' => $testIp,
            'blocked_by' => $admin->id,
            'reason' => 'Manual block test',
            'is_active' => true,
        ]);

        $this->assertTrue($this->securityService->isIpBlocked($testIp));

        Setting::set('security_account_suspension_enabled', '1');
    }

    public function test_downstream_server_to_server_failed_logins_do_not_ban_downstream_ip(): void
    {
        $downstreamServerIp = '198.51.100.25';

        for ($i = 0; $i < SecurityService::MAX_IP_ATTEMPTS + 5; $i++) {
            $this->securityService->recordFailedLogin($downstreamServerIp, "student_{$i}", null, skipIpTimeout: true);
        }

        // Downstream server IP must NOT be timed out
        $this->assertFalse($this->securityService->isIpBlocked($downstreamServerIp));
    }

    public function test_corrupt_cache_entries_do_not_falsely_block_ip_or_lock_account(): void
    {
        $testIp = '203.0.113.103';
        $identifier = 'innocent_user';
        $accountLockKey = 'security:account_locked:'.md5($identifier.'|'.$testIp);

        Cache::put("security:ip_timeout:{$testIp}", 'not-a-valid-date-corrupt', 900);
        Cache::put($accountLockKey, ['corrupt' => true], 900);

        $this->assertFalse($this->securityService->isIpBlocked($testIp));
        $this->assertFalse(Cache::has("security:ip_timeout:{$testIp}"));

        $this->assertFalse($this->securityService->isAccountLocked($identifier, $testIp));
        $this->assertFalse(Cache::has($accountLockKey));
    }

    public function test_trusted_proxies_resolves_real_client_ip_from_forwarded_header(): void
    {
        $realClientIp = '198.51.100.77';
        $proxyIp = '10.0.0.5';

        // Block only the proxy IP, NOT the real client IP
        Cache::put("security:ip_timeout:{$proxyIp}", Carbon::now()->addMinutes(15)->toIso8601String(), 900);

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => $proxyIp,
            'HTTP_X_FORWARDED_FOR' => $realClientIp,
        ])->get('/forgot-password');

        // Real client IP is not blocked, so request must NOT get 403
        $this->assertNotEquals(403, $response->getStatusCode());
    }
}
