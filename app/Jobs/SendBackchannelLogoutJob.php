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

class SendBackchannelLogoutJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 20;

    public function __construct(
        public int $userId
    ) {}

    public function handle(): void
    {
        $appsWithLogout = Application::whereNotNull('logout_uri')
            ->where('logout_uri', '!=', '')
            ->where('status', 'active')
            ->get();

        if ($appsWithLogout->isEmpty()) {
            return;
        }

        $timestamp = now()->toIso8601String();

        // Kirim notifikasi logout secara paralel agar satu aplikasi yang lambat tidak menghambat aplikasi lain
        $responses = Http::pool(function ($pool) use ($appsWithLogout, $timestamp) {
            foreach ($appsWithLogout as $app) {
                $payload = [
                    'event' => 'user_logout',
                    'user_id' => $this->userId,
                    'client_id' => $app->client_id,
                    'timestamp' => $timestamp,
                ];

                $headers = [];
                if (! empty($app->client_secret)) {
                    $jsonBody = json_encode($payload) ?: '{}';
                    $headers['X-SiPintu-Signature'] = hash_hmac('sha256', $jsonBody, (string) $app->client_secret);
                }

                $pool->as((string) $app->id)
                    ->timeout(3)
                    ->connectTimeout(2)
                    ->withHeaders($headers)
                    ->post($app->logout_uri, $payload);
            }
        });

        foreach ($appsWithLogout as $app) {
            $response = $responses[(string) $app->id] ?? null;
            if ($response instanceof \Throwable) {
                Log::debug("Backchannel logout notice to {$app->name} skipped: ".$response->getMessage());
            }
        }
    }
}
