<?php

namespace App\Jobs;

use App\Models\Application;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CheckApplicationHealthJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        //
    }

    public function handle(): void
    {
        $applications = Application::whereNotNull('health_check_url')
            ->where('health_check_url', '!=', '')
            ->get();

        if ($applications->isEmpty()) {
            return;
        }

        // Kirim seluruh request health check secara paralel: total waktu = aplikasi terlambat,
        // bukan jumlah seluruh timeout (sebelumnya berurutan, 5 detik x jumlah aplikasi yang mati).
        $responses = Http::pool(function ($pool) use ($applications) {
            foreach ($applications as $app) {
                $pool->as((string) $app->id)->timeout(5)->connectTimeout(3)->get($app->health_check_url);
            }
        });

        foreach ($applications as $app) {
            $response = $responses[(string) $app->id] ?? null;

            if ($response instanceof \Illuminate\Http\Client\Response) {
                $status = $response->successful() ? 'online' : 'warning';
            } else {
                $status = 'offline';
                $reason = $response instanceof \Throwable ? $response->getMessage() : 'no response';
                Log::warning("Health check failed for application {$app->name}: ".$reason);
            }

            $app->update([
                'last_health_status' => $status,
                'last_health_check_at' => now(),
            ]);
        }
    }
}
