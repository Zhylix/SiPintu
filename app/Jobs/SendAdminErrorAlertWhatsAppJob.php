<?php

namespace App\Jobs;

use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendAdminErrorAlertWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 30;

    /**
     * @param  array<int, string>  $phones
     */
    public function __construct(
        public array $phones,
        public string $message
    ) {}

    public function handle(WhatsAppService $whatsAppService): void
    {
        foreach ($this->phones as $phone) {
            try {
                $whatsAppService->sendMessage($phone, $this->message);
            } catch (Throwable $e) {
                Log::warning('[SendAdminErrorAlertWhatsAppJob] Gagal mengirim WhatsApp error alert: '.$e->getMessage());
            }
        }
    }
}
