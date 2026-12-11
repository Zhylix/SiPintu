<?php

namespace Tests\Feature;

use App\Jobs\CheckApplicationHealthJob;
use App\Models\Application;
use App\Models\ApplicationCategory;
use App\Models\ErrorLog;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PerformanceOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private function countSettingsQueries(callable $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '`settings`'))->count();
        DB::disableQueryLog();

        return $count;
    }

    public function test_settings_are_loaded_with_a_single_query_and_then_served_from_cache(): void
    {
        Setting::set('site_logo', 'https://cdn.example.test/logo.png');
        Setting::flushCache();

        $queries = $this->countSettingsQueries(function () {
            for ($i = 0; $i < 10; $i++) {
                Setting::getLogoUrl();
                Setting::getIconUrl();
                Setting::getIconVersion();
                Setting::getLoginBgUrl();
            }
        });

        $this->assertSame(1, $queries, 'Seluruh pembacaan Setting harus hanya memakai 1 query.');
        $this->assertSame('https://cdn.example.test/logo.png', Setting::getLogoUrl());
    }

    public function test_changing_a_setting_invalidates_the_cache_immediately(): void
    {
        Setting::set('pwa_icon_version', '1');
        $this->assertSame('1', Setting::getIconVersion());

        Setting::set('pwa_icon_version', '2');
        $this->assertSame('2', Setting::getIconVersion());
    }

    public function test_unresolved_error_count_is_cached_and_invalidated_on_change(): void
    {
        $this->assertSame(0, ErrorLog::unresolvedCount());

        ErrorLog::create([
            'incident_code' => 'INC-TEST-1',
            'status_code' => 500,
            'error_type' => 'Exception',
            'message' => 'boom',
            'url' => 'http://localhost/x',
            'method' => 'GET',
            'ip_address' => '127.0.0.1',
            'file' => 'x.php',
            'line' => 1,
            'status' => 'unresolved',
            'occurrence_count' => 1,
            'fingerprint' => md5('boom'),
            'last_seen_at' => now(),
        ]);

        $this->assertSame(1, ErrorLog::unresolvedCount());
    }

    public function test_active_categories_are_cached_and_invalidated_on_change(): void
    {
        ApplicationCategory::create(['name' => 'Akademik', 'display_order' => 1, 'is_active' => true]);
        $this->assertCount(1, ApplicationCategory::activeOrdered());

        ApplicationCategory::create(['name' => 'Umum', 'display_order' => 2, 'is_active' => true]);
        $this->assertCount(2, ApplicationCategory::activeOrdered());
    }

    public function test_active_categories_cache_survives_restricted_serializable_classes_and_recovers_from_incomplete_class(): void
    {
        ApplicationCategory::create(['name' => 'Akademik', 'display_order' => 1, 'is_active' => true]);

        // 1. Simulasikan cache lama berisi __PHP_Incomplete_Class (sebelum perbaikan)
        $legacyIncomplete = unserialize(
            serialize(ApplicationCategory::where('is_active', true)->get()),
            ['allowed_classes' => false]
        );
        $this->assertInstanceOf(\__PHP_Incomplete_Class::class, $legacyIncomplete);

        \Illuminate\Support\Facades\Cache::put(ApplicationCategory::ACTIVE_CACHE_KEY, $legacyIncomplete, 600);

        // Harus pulih otomatis dan mengembalikan Eloquent Collection yang valid
        $recovered = ApplicationCategory::activeOrdered();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Collection::class, $recovered);
        $this->assertCount(1, $recovered);
        $this->assertInstanceOf(ApplicationCategory::class, $recovered->first());
        $this->assertSame('Akademik', $recovered->first()->name);

        // 2. Pastikan nilai yang disimpan di cache adalah array mentah yang aman untuk unserialize(['allowed_classes' => false])
        $rawCached = \Illuminate\Support\Facades\Cache::get(ApplicationCategory::ACTIVE_CACHE_KEY);
        $this->assertIsArray($rawCached);
        $roundTripped = unserialize(serialize($rawCached), ['allowed_classes' => false]);
        $this->assertIsArray($roundTripped);
        $this->assertSame('Akademik', $roundTripped[0]['name']);
    }

    public function test_health_check_runs_in_parallel_and_classifies_every_application(): void
    {
        foreach (['ok', 'bad', 'down'] as $slug) {
            Application::create([
                'name' => $slug,
                'slug' => $slug,
                'client_id' => 'c_'.$slug,
                'client_secret' => 'secret_'.$slug.'_1234567890',
                'base_url' => "https://$slug.example.test",
                'redirect_uri' => "https://$slug.example.test/cb",
                'health_check_url' => "https://$slug.example.test/health",
                'status' => 'active',
            ]);
        }

        Http::fake([
            'ok.example.test/*' => Http::response(['ok' => true], 200),
            'bad.example.test/*' => Http::response('err', 500),
            'down.example.test/*' => fn () => throw new ConnectionException('connection refused'),
        ]);

        (new CheckApplicationHealthJob)->handle();

        $this->assertSame('online', Application::where('slug', 'ok')->value('last_health_status'));
        $this->assertSame('warning', Application::where('slug', 'bad')->value('last_health_status'));
        $this->assertSame('offline', Application::where('slug', 'down')->value('last_health_status'));
    }
}
