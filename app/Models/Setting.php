<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * Kunci cache untuk seluruh pengaturan (satu query untuk semua key).
     */
    public const CACHE_KEY = 'settings.all';

    /**
     * Memo per-request untuk hasil pengecekan file di disk (menghindari Storage::exists berulang).
     *
     * @var array<string, string|null>
     */
    protected static array $resolvedUrlMemo = [];

    protected static function booted(): void
    {
        // Setiap perubahan pengaturan langsung membuang cache agar nilai baru segera berlaku
        static::saved(fn () => static::flushCache());
        static::deleted(fn () => static::flushCache());
    }

    /**
     * Hapus cache pengaturan.
     */
    public static function flushCache(): void
    {
        static::$resolvedUrlMemo = [];

        try {
            Cache::forget(static::CACHE_KEY);
        } catch (\Throwable $e) {
            // abaikan: cache tidak tersedia
        }
    }

    /**
     * Ambil seluruh pengaturan sebagai array key => value (di-cache).
     *
     * @return array<string, mixed>
     */
    protected static function allCached(): array
    {
        return Cache::remember(static::CACHE_KEY, 3600, function () {
            return static::query()->pluck('value', 'key')->all();
        });
    }

    /**
     * Get a setting value by key.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            $all = static::allCached();
            $value = $all[$key] ?? null;

            return ! is_null($value) ? $value : $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * Terjemahkan path setting menjadi URL publik; hasil pengecekan disk di-memo per request.
     */
    protected static function resolvePublicUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, 'data:')) {
            return $path;
        }

        if (! array_key_exists($path, static::$resolvedUrlMemo)) {
            static::$resolvedUrlMemo[$path] = Storage::disk('public')->exists($path)
                ? '/storage/'.ltrim($path, '/')
                : null;
        }

        return static::$resolvedUrlMemo[$path];
    }

    /**
     * Set or update a setting by key.
     */
    public static function set(string $key, mixed $value): static
    {
        return static::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );
    }

    /**
     * Get the accessible public URL for the Website Logo.
     */
    public static function getLogoUrl(): string
    {
        return static::resolvePublicUrl(static::get('site_logo')) ?? '/images/logo-smkn1bangsri.png';
    }

    /**
     * Get the accessible public URL for the Login Background Image.
     * Defaults to logo-smkn1bangsri.png if no custom background image is uploaded.
     */
    public static function getLoginBgUrl(): string
    {
        return static::resolvePublicUrl(static::get('login_background')) ?? '/images/logo-smkn1bangsri.png';
    }

    /**
     * Get the accessible public URL for the Website / PWA Icon (Favicon & App Icon).
     * If a separate custom icon is set ('site_icon'), use it.
     * Otherwise, directly connect & fallback to the Website Logo ('site_logo').
     */
    public static function getIconUrl(): string
    {
        return static::resolvePublicUrl(static::get('site_icon')) ?? static::getLogoUrl();
    }

    /**
     * Check if the PWA Icon is connected directly with the Website Logo.
     */
    public static function isIconConnectedToLogo(): bool
    {
        $customIcon = static::get('site_icon');

        return empty($customIcon) || static::resolvePublicUrl($customIcon) === null;
    }

    /**
     * Get the current PWA Icon version timestamp for cache-busting.
     */
    public static function getIconVersion(): string
    {
        return (string) (static::get('pwa_icon_version') ?? '1');
    }

    /**
     * Check if automatic account suspension/lockout upon multiple failed logins is enabled.
     * Defaults to true if not explicitly set.
     */
    public static function isAccountSuspensionEnabled(): bool
    {
        $val = static::get('security_account_suspension_enabled');
        if ($val === null) {
            return (bool) config('auth.security.account_suspension_enabled', true);
        }

        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }
}
