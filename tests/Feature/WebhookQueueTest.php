<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WebhookHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['whatsapp.app_secret' => 'test-app-secret']);

    $this->tenant = Tenant::create([
        'name' => 'Test Tenant',
        'email' => 'tenant@test.com',
        'status' => 'active',
    ]);

    $this->account = WhatsappAccount::create([
        'tenant_id' => $this->tenant->id,
        'waba_id' => 'waba-123',
        'phone_number_id' => '111222333',
        'phone_number' => '+15550100',
        'access_token' => 'test-access-token',
        'status' => 'active',
    ]);

    $this->payload = [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'waba-123',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => '111222333'],
                    'contacts' => [['wa_id' => '15551234567', 'profile' => ['name' => 'Jane']]],
                    'messages' => [[
                        'from' => '15551234567',
                        'id' => 'wamid.queued-1',
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'text',
                        'text' => ['body' => 'Hello there'],
                    ]],
                ],
            ]],
        ]],
    ];
});

function postWebhookWithSignature(string $tenantToken, array $payload, string $secret)
{
    $body = json_encode($payload);

    return test()->call('POST', "/webhook/whatsapp/{$tenantToken}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

test('a validly signed webhook is queued and answered immediately', function () {
    Queue::fake();

    postWebhookWithSignature($this->tenant->webhook_token, $this->payload, 'test-app-secret')
        ->assertOk()
        ->assertJson(['status' => 'ok']);

    Queue::assertPushed(ProcessWhatsAppWebhook::class, 1);
    Queue::assertPushed(ProcessWhatsAppWebhook::class, fn (ProcessWhatsAppWebhook $job): bool => $job->payload === $this->payload
        && $job->tenantToken === $this->tenant->webhook_token);

    expect(WhatsappMessage::count())->toBe(0);
});

test('a webhook with an invalid signature is rejected and not queued', function () {
    Queue::fake();

    postWebhookWithSignature($this->tenant->webhook_token, $this->payload, 'wrong-secret')
        ->assertForbidden();

    Queue::assertNothingPushed();
});

test('the webhook job passes the payload to the handler', function () {
    (new ProcessWhatsAppWebhook($this->payload, $this->tenant->webhook_token))->handle(app(WebhookHandler::class));

    $message = WhatsappMessage::where('meta_message_id', 'wamid.queued-1')->first();
    expect($message)->not->toBeNull();
    expect($message->direction)->toBe('inbound');
    expect($message->body)->toBe('Hello there');
});
