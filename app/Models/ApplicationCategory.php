<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ApplicationCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'icon',
        'description',
        'display_order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'display_order' => 'integer',
    ];

    public static function boot()
    {
        parent::boot();

        // Daftar kategori aktif di-cache; buang cache setiap ada perubahan
        static::saved(fn () => static::flushActiveCache());
        static::deleted(fn () => static::flushActiveCache());

        static::creating(function ($category) {
            if (empty($category->slug)) {
                $category->slug = Str::slug($category->name);
            }
        });
    }

    public const ACTIVE_CACHE_KEY = 'application_categories.active';

    /**
     * Kategori aktif terurut berdasarkan display_order (di-cache sebagai array atribut
     * agar aman terhadap pembatasan cache.serializable_classes, lalu di-hydrate ke Eloquent Collection).
     */
    public static function activeOrdered(): \Illuminate\Database\Eloquent\Collection
    {
        $cached = Cache::get(static::ACTIVE_CACHE_KEY);
        $isValidCache = is_array($cached) && ($cached === [] || is_array(reset($cached)));

        if (! $isValidCache) {
            $cached = static::where('is_active', true)
                ->orderBy('display_order')
                ->get()
                ->map(fn (self $category): array => $category->getAttributes())
                ->all();

            Cache::put(static::ACTIVE_CACHE_KEY, $cached, 600);
        }

        return static::hydrate($cached);
    }

    public static function flushActiveCache(): void
    {
        Cache::forget(static::ACTIVE_CACHE_KEY);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class, 'category_id')->orderBy('name');
    }
}
