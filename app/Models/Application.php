<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Application extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'category_id',
        'description',
        'base_url',
        'icon',
        'logo',
        'client_id',
        'client_secret',
        'redirect_uri',
        'logout_uri',
        'scopes',
        'allow_password_sync',
        'status',
        'health_check_url',
        'last_health_status',
        'last_health_check_at',
        'last_health_latency_ms',
        'last_health_message',
        'last_connected_at',
        'last_connected_ip',
        'connection_status',
        'total_api_requests',
        'wa_session_id',
        'wa_phone_number',
        'wa_status',
        'wa_auto_fallback',
    ];

    protected $hidden = [
        'client_secret',
    ];

    protected $casts = [
        'last_health_check_at' => 'datetime',
        'last_connected_at' => 'datetime',
        'total_api_requests' => 'integer',
        'wa_auto_fallback' => 'boolean',
        'allow_password_sync' => 'boolean',
    ];

    /**
     * Get accessible URL for the application logo
     */
    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo) {
            return null;
        }

        if (str_starts_with($this->logo, 'http://') || str_starts_with($this->logo, 'https://') || str_starts_with($this->logo, 'data:')) {
            return $this->logo;
        }

        if (Storage::disk('public')->exists($this->logo)) {
            return '/storage/'.ltrim($this->logo, '/');
        }

        return null;
    }

    /**
     * Record API connection event from downstream application
     */
    public function recordApiConnection(?string $ipAddress = null): void
    {
        $this->update([
            'last_connected_at' => now(),
            'last_connected_ip' => $ipAddress ?: request()?->ip(),
            'connection_status' => 'connected',
            'total_api_requests' => $this->total_api_requests + 1,
        ]);
    }

    /**
     * Get real-time connection status (Connected if accessed in last 15 minutes)
     */
    public function getRealtimeConnectionStatusAttribute(): string
    {
        if (! $this->last_connected_at) {
            return 'never_connected';
        }

        return $this->last_connected_at->diffInMinutes(now()) <= 15 ? 'connected' : 'disconnected';
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ApplicationCategory::class, 'category_id');
    }

    public function favoritedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_favorite_applications')->withTimestamps();
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'application_role');
    }

    public function accessTokens(): HasMany
    {
        return $this->hasMany(OAuthAccessToken::class, 'application_id');
    }

    public function isRoleAllowed(Role|string $role): bool
    {
        $roleSlug = is_string($role) ? $role : ($role->slug ?? $role->name);

        return $this->roles()->where(function ($query) use ($roleSlug) {
            $query->where('roles.slug', $roleSlug)
                ->orWhere('roles.name', $roleSlug);
        })->exists();
    }

    public function whatsAppLogs(): HasMany
    {
        return $this->hasMany(WhatsAppLog::class, 'application_id');
    }

    /**
     * Get or generate the WhatsApp session identifier for this application.
     */
    public function getEffectiveWaSessionId(): string
    {
        if (! empty($this->wa_session_id)) {
            return $this->wa_session_id;
        }

        return 'app_'.$this->slug;
    }
}
