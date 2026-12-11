<?php

namespace App\Services;

use App\Models\BlockedIp;
use App\Models\SecurityLog;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class SecurityService
{
    public const MAX_ATTEMPTS = 15;

    public const WINDOW_MINUTES = 3;

    public const TIMEOUT_MINUTES = 15;

    public const MAX_IP_ATTEMPTS = 15;

    public const BLOCK_MINUTES = 15;

    /**
     * Check if an IP address is whitelisted against automatic IP banning.
     */
    public function isWhitelistedIp(?string $ip = null): bool
    {
        $ip = $ip ?: request()->ip();
        if (! $ip) {
            return false;
        }

        // Local loopback is always safe
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }

        // Configured whitelist from config (comma-separated, supports wildcards e.g. 192.168.*, 10.0.*)
        $configuredWhitelist = array_filter(array_map('trim', explode(',', (string) config('auth.security.ip_whitelist', ''))));
        foreach ($configuredWhitelist as $allowed) {
            if ($ip === $allowed || (str_contains($allowed, '*') && fnmatch($allowed, $ip))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the given IP address is currently blocked (manual admin block) or under temporary timeout.
     */
    public function isIpBlocked(?string $ip = null): bool
    {
        $ip = $ip ?: request()->ip();
        if (! $ip) {
            return false;
        }

        // 1. Manual Block by Administrator in Database
        $activeBlock = BlockedIp::where('ip_address', $ip)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($activeBlock) {
            if ($activeBlock->blocked_by !== null) {
                return true;
            }

            if ($this->isWhitelistedIp($ip)) {
                return false;
            }

            return true;
        }

        // 2. Temporary 15-minute timeout for 15 failures in 3 minutes (in cache, no DB blocking)
        if ($this->isAccountSuspensionEnabled() && Cache::has("security:ip_timeout:{$ip}")) {
            $timeoutExpiry = $this->parseCachedExpiry(Cache::get("security:ip_timeout:{$ip}"));
            if (! $timeoutExpiry || $timeoutExpiry->isPast()) {
                Cache::forget("security:ip_timeout:{$ip}");

                return false;
            }

            return ! $this->isWhitelistedIp($ip);
        }

        return false;
    }

    /**
     * Retrieve active block record for an IP address.
     */
    public function getActiveBlock(?string $ip = null): ?BlockedIp
    {
        $ip = $ip ?: request()->ip();
        if (! $ip) {
            return null;
        }

        $activeBlock = BlockedIp::where('ip_address', $ip)
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($activeBlock) {
            return $activeBlock;
        }

        if (! $this->isAccountSuspensionEnabled()) {
            return null;
        }

        $timeoutExpiryRaw = Cache::get("security:ip_timeout:{$ip}");
        if (empty($timeoutExpiryRaw)) {
            return null;
        }

        $timeoutExpiry = $this->parseCachedExpiry($timeoutExpiryRaw);
        if (! $timeoutExpiry || $timeoutExpiry->isPast()) {
            Cache::forget("security:ip_timeout:{$ip}");

            return null;
        }

        return new BlockedIp([
            'ip_address' => $ip,
            'reason' => 'Time out 15 menit karena terdeteksi 15 kali percobaan login gagal dalam 3 menit.',
            'expires_at' => $timeoutExpiry,
            'is_active' => true,
        ]);
    }

    /**
     * Get remaining timeout minutes for an IP under temporary timeout.
     */
    public function getIpTimeoutRemainingMinutes(?string $ip = null): int
    {
        $ip = $ip ?: (request()->ip() ?: '127.0.0.1');
        $timeoutExpiryRaw = Cache::get("security:ip_timeout:{$ip}");
        $timeoutExpiry = $this->parseCachedExpiry($timeoutExpiryRaw);
        if (! $timeoutExpiry || $timeoutExpiry->isPast()) {
            return 0;
        }

        return max(1, (int) now()->diffInMinutes($timeoutExpiry, false));
    }

    /**
     * Determine whether the automatic account suspension (lockout on failed login) feature is active.
     */
    public function isAccountSuspensionEnabled(): bool
    {
        return Setting::isAccountSuspensionEnabled();
    }

    /**
     * Check if a specific user account is temporarily locked on an IP.
     */
    public function isAccountLocked(?string $identifier, ?string $ip = null): bool
    {
        if (! $this->isAccountSuspensionEnabled() || empty($identifier)) {
            return false;
        }

        $ip = $ip ?: (request()->ip() ?: '127.0.0.1');
        $identifierKey = strtolower(trim((string) $identifier));
        $cacheKey = 'security:account_locked:'.md5($identifierKey.'|'.$ip);

        if (Cache::has($cacheKey)) {
            $lockExpiry = $this->parseCachedExpiry(Cache::get($cacheKey));
            if (! $lockExpiry || $lockExpiry->isPast()) {
                Cache::forget($cacheKey);

                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Get remaining lockout minutes for a locked account.
     */
    public function getAccountLockRemainingMinutes(?string $identifier, ?string $ip = null): int
    {
        if (! $this->isAccountSuspensionEnabled() || empty($identifier)) {
            return 0;
        }

        $ip = $ip ?: (request()->ip() ?: '127.0.0.1');
        $identifierKey = strtolower(trim((string) $identifier));
        $cacheKey = 'security:account_locked:'.md5($identifierKey.'|'.$ip);

        $lockedUntilRaw = Cache::get($cacheKey);
        $lockedUntil = $this->parseCachedExpiry($lockedUntilRaw);
        if (! $lockedUntil || $lockedUntil->isPast()) {
            return 0;
        }

        return max(1, (int) now()->diffInMinutes($lockedUntil, false));
    }

    /**
     * Record a failed login attempt for an IP and identifier.
     * Enforces temporary 15-minute timeout for 15 failed attempts within a fixed 3-minute window (No permanent IP blocking).
     */
    public function recordFailedLogin(?string $ip, ?string $identifier, ?int $userId = null, bool $skipIpTimeout = false): int
    {
        $ip = $ip ?: (request()->ip() ?: '127.0.0.1');
        $identifierKey = strtolower(trim((string) $identifier));

        $maxAttempts = (int) config('auth.security.max_attempts', self::MAX_ATTEMPTS);
        $windowMinutes = (int) config('auth.security.window_minutes', self::WINDOW_MINUTES);
        $timeoutMinutes = (int) config('auth.security.timeout_minutes', self::TIMEOUT_MINUTES);
        $maxIpAttempts = (int) config('auth.security.max_ip_attempts', self::MAX_IP_ATTEMPTS);
        $suspensionEnabled = $this->isAccountSuspensionEnabled();

        // 1. Track cumulative failures for this IP within a fixed 3-minute window (skip for server-to-server calls)
        $ipCacheKey = "security:failed_login_count:{$ip}";
        $ipAttempts = 0;
        if (! $skipIpTimeout) {
            $ipAttempts = $this->incrementFixedWindowCounter($ipCacheKey, $windowMinutes);
        }

        // 2. Track failures specifically for this target account on this IP within a fixed 3-minute window
        $accountCacheKey = 'security:failed_login_account:'.md5($identifierKey.'|'.$ip);
        $accountAttempts = $this->incrementFixedWindowCounter($accountCacheKey, $windowMinutes);

        $isAccountLocked = false;
        if ($suspensionEnabled && ! empty($identifierKey) && $accountAttempts >= $maxAttempts) {
            $lockExpiry = now()->addMinutes($timeoutMinutes);
            Cache::put('security:account_locked:'.md5($identifierKey.'|'.$ip), $lockExpiry->toIso8601String(), $lockExpiry);
            Cache::forget($accountCacheKey);
            $isAccountLocked = true;
        }

        $isIpThresholdReached = ! $skipIpTimeout && $ipAttempts >= $maxIpAttempts;
        $shouldTimeoutIp = $suspensionEnabled && $isIpThresholdReached && ! $this->isWhitelistedIp($ip);

        if ($shouldTimeoutIp) {
            $ipTimeoutExpiry = now()->addMinutes($timeoutMinutes);
            Cache::put("security:ip_timeout:{$ip}", $ipTimeoutExpiry->toIso8601String(), $ipTimeoutExpiry);
            Cache::forget($ipCacheKey);
        }

        SecurityLog::create([
            'user_id' => $userId,
            'target_identifier' => $identifier,
            'event_type' => $isAccountLocked ? 'account_timeout' : 'login_failed',
            'severity' => ($shouldTimeoutIp || $isAccountLocked) ? 'warning' : 'info',
            'ip_address' => $ip,
            'user_agent' => request()->userAgent(),
            'payload' => [
                'account_attempts' => $accountAttempts,
                'ip_total_attempts' => $ipAttempts,
                'max_attempts' => $maxAttempts,
                'window_minutes' => $windowMinutes,
                'timeout_minutes' => $timeoutMinutes,
                'account_timed_out' => $isAccountLocked,
                'ip_timed_out' => $shouldTimeoutIp,
                'skip_ip_timeout' => $skipIpTimeout,
            ],
        ]);

        return $accountAttempts;
    }

    /**
     * Increment a fixed-window counter in cache without extending the window expiry on subsequent failures.
     */
    protected function incrementFixedWindowCounter(string $cacheKey, int $windowMinutes): int
    {
        $cached = Cache::get($cacheKey);
        $windowEndsAt = is_array($cached) ? $this->parseCachedExpiry($cached['window_ends_at'] ?? null) : null;

        if (! is_array($cached) || ! $windowEndsAt || $windowEndsAt->isPast()) {
            $windowEndsAt = now()->addMinutes($windowMinutes);
            $count = 1;
        } else {
            $count = (int) ($cached['count'] ?? 0) + 1;
        }

        Cache::put($cacheKey, [
            'count' => $count,
            'window_ends_at' => $windowEndsAt->toIso8601String(),
        ], $windowEndsAt);

        return $count;
    }

    /**
     * Clear failed attempts when a user successfully logs in.
     * Also decays cumulative IP failure count to prevent background noise from accumulating.
     */
    public function recordSuccessfulLogin(?string $ip, User $user): void
    {
        $ip = $ip ?: request()->ip();
        if ($ip) {
            $identifiersToClear = array_filter(array_unique([
                strtolower(trim((string) $user->email)),
                strtolower(trim((string) $user->username)),
                strtolower(trim((string) $user->external_id)),
                (string) $user->id,
            ]));

            // Clear account failure count and lock state for all identifiers of this user
            foreach ($identifiersToClear as $idKey) {
                Cache::forget('security:failed_login_account:'.md5($idKey.'|'.$ip));
                Cache::forget('security:account_locked:'.md5($idKey.'|'.$ip));
            }

            // Decrement IP failure count on legitimate login so school networks stay healthy
            $ipCacheKey = "security:failed_login_count:{$ip}";
            $cachedIpData = Cache::get($ipCacheKey);
            if (is_array($cachedIpData)) {
                $windowEndsAt = $this->parseCachedExpiry($cachedIpData['window_ends_at'] ?? null);
                $ipAttempts = (int) ($cachedIpData['count'] ?? 0);
                if (! $windowEndsAt || $windowEndsAt->isPast() || $ipAttempts <= 1) {
                    Cache::forget($ipCacheKey);
                } else {
                    Cache::put($ipCacheKey, [
                        'count' => $ipAttempts - 1,
                        'window_ends_at' => $windowEndsAt->toIso8601String(),
                    ], $windowEndsAt);
                }
            } elseif (is_numeric($cachedIpData)) {
                $ipAttempts = (int) $cachedIpData;
                if ($ipAttempts <= 1) {
                    Cache::forget($ipCacheKey);
                } else {
                    $windowMinutes = (int) config('auth.security.window_minutes', self::WINDOW_MINUTES);
                    Cache::put($ipCacheKey, $ipAttempts - 1, now()->addMinutes($windowMinutes));
                }
            }
        }

        SecurityLog::create([
            'user_id' => $user->id,
            'target_identifier' => $user->email ?? $user->username ?? (string) $user->id,
            'event_type' => 'login_success',
            'severity' => 'info',
            'ip_address' => $ip,
            'user_agent' => request()->userAgent(),
            'payload' => [
                'role' => $user->role,
            ],
        ]);
    }

    /**
     * Clear all security caches for an IP.
     */
    public function clearAllIpSecurityCache(string $ip): void
    {
        Cache::forget("security:failed_login_count:{$ip}");
        Cache::forget("security:ip_timeout:{$ip}");
    }

    /**
     * Safely parse a cached expiry value into a Carbon instance.
     * Supports ISO strings, Carbon/DateTime instances, Unix timestamps,
     * and gracefully recovers from __PHP_Incomplete_Class (serialized Carbon objects with restricted classes).
     */
    public function parseCachedExpiry(mixed $value): ?CarbonInterface
    {
        if (empty($value)) {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_numeric($value)) {
            return Carbon::createFromTimestamp((int) $value);
        }

        if (is_string($value)) {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                return null;
            }
        }

        if ($value instanceof \__PHP_Incomplete_Class || is_object($value)) {
            $data = (array) $value;
            if (! empty($data['date']) && is_string($data['date'])) {
                try {
                    $tz = ! empty($data['timezone']) && is_string($data['timezone']) ? $data['timezone'] : null;

                    return Carbon::parse($data['date'], $tz);
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }
}
