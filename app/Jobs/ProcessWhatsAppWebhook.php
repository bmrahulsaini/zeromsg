<?php

namespace App\Jobs;

use App\Services\WhatsApp\WebhookHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Queueable;

    // Safe to retry: inbound side effects run once per meta_message_id and statuses only on change.
    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 120;

    // Declared with a default so jobs queued before this property existed still unserialize; null = global trust.
    public ?int $restrictToTenantId = null;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $payload,
        public ?string $tenantToken = null,
        ?int $restrictToTenantId = null,
    ) {
        $this->restrictToTenantId = $restrictToTenantId;
    }

    public function handle(WebhookHandler $handler): void
    {
        $handler->handle($this->payload, $this->restrictToTenantId);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('WhatsApp webhook processing failed', [
            'tenant_token' => WebhookHandler::maskToken($this->tenantToken),
            'restrict_to_tenant_id' => $this->restrictToTenantId,
            'entry_ids' => collect($this->payload['entry'] ?? [])->pluck('id')->filter()->values()->all(),
            'error' => $exception?->getMessage(),
        ]);
    }
}
