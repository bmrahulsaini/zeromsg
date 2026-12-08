<?php

use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\AutomationFlow;
use App\Models\Campaign;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChat;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['whatsapp.app_secret' => 'global-app-secret']);

    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.reply-'.uniqid()]]], 200),
    ]);

    $this->tenantA = Tenant::create(['name' => 'Tenant A', 'email' => 'a@test.com', 'status' => 'active']);
    $this->tenantB = Tenant::create(['name' => 'Tenant B', 'email' => 'b@test.com', 'status' => 'active']);

    $this->accountA = WhatsappAccount::create([
        'tenant_id' => $this->tenantA->id,
        'waba_id' => 'waba-a',
        'phone_number_id' => 'pnid-a',
        'phone_number' => '+15550001',
        'access_token' => 'token-a',
        'app_secret' => 'tenant-a-secret',
        'status' => 'active',
    ]);

    $this->accountB = WhatsappAccount::create([
        'tenant_id' => $this->tenantB->id,
        'waba_id' => 'waba-b',
        'phone_number_id' => 'pnid-b',
        'phone_number' => '+15550002',
        'access_token' => 'token-b',
        'status' => 'active',
    ]);
});

function postSignedBy(string $secret, array $payload, ?string $tenantToken = null)
{
    $body = json_encode($payload);
    $url = $tenantToken ? "/webhook/whatsapp/{$tenantToken}" : '/webhook/whatsapp';

    return test()->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], $body);
}

function tenantMessagesPayload(string $phoneNumberId, array $value): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'waba',
            'changes' => [[
                'field' => 'messages',
                'value' => array_merge([
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => $phoneNumberId],
                ], $value),
            ]],
        ]],
    ];
}

function tenantInboundPayload(string $phoneNumberId, string $messageId, string $text): array
{
    return tenantMessagesPayload($phoneNumberId, [
        'contacts' => [['wa_id' => '15559998888', 'profile' => ['name' => 'Spoofed']]],
        'messages' => [[
            'from' => '15559998888',
            'id' => $messageId,
            'timestamp' => (string) now()->timestamp,
            'type' => 'text',
            'text' => ['body' => $text],
        ]],
    ]);
}

test('a tenant-signed payload cannot inject messages into another tenant', function () {
    AutomationFlow::create([
        'tenant_id' => $this->tenantB->id,
        'name' => 'B Auto Reply',
        'trigger_keyword' => 'hello',
        'trigger_match_type' => 'contains',
        'actions' => [['type' => 'send_message', 'text' => 'Hi from B']],
        'is_active' => true,
    ]);

    postSignedBy('tenant-a-secret', tenantInboundPayload('pnid-b', 'wamid.spoof-1', 'hello'), $this->tenantA->webhook_token)
        ->assertOk();

    expect(WhatsappChat::count())->toBe(0);
    expect(WhatsappMessage::count())->toBe(0);
    Http::assertNothingSent();
});

test('a tenant-signed payload cannot change another tenant\'s statuses', function () {
    $campaign = Campaign::create([
        'tenant_id' => $this->tenantB->id,
        'whatsapp_account_id' => $this->accountB->id,
        'message_type' => 'direct',
        'direct_message_body' => 'Hello',
        'name' => 'B Promo',
        'status' => 'processing',
        'total_recipients' => 1,
        'sent_count' => 1,
    ]);
    $recipient = $campaign->recipients()->create([
        'phone_number' => '+15559998888',
        'status' => 'sent',
        'whatsapp_message_id' => 'wamid.b-campaign',
    ]);

    $chat = WhatsappChat::create([
        'tenant_id' => $this->tenantB->id,
        'whatsapp_account_id' => $this->accountB->id,
        'customer_phone' => '+15559998888',
    ]);
    $inboxMessage = $chat->messages()->create([
        'direction' => 'outbound',
        'message_type' => 'text',
        'body' => 'B reply',
        'meta_message_id' => 'wamid.b-inbox',
        'status' => 'sent',
    ]);

    $payload = tenantMessagesPayload('pnid-a', [
        'statuses' => [
            ['id' => 'wamid.b-campaign', 'status' => 'failed', 'timestamp' => (string) now()->timestamp],
            ['id' => 'wamid.b-inbox', 'status' => 'read', 'timestamp' => (string) now()->timestamp],
        ],
    ]);

    postSignedBy('tenant-a-secret', $payload, $this->tenantA->webhook_token)->assertOk();

    expect($recipient->fresh()->status)->toBe('sent');
    expect($campaign->fresh()->failed_count)->toBe(0);
    expect($inboxMessage->fresh()->status)->toBe('sent');
});

test('payloads signed with any of a tenant\'s app secrets are accepted for that tenant', function () {
    WhatsappAccount::create([
        'tenant_id' => $this->tenantA->id,
        'waba_id' => 'waba-a2',
        'phone_number_id' => 'pnid-a2',
        'phone_number' => '+15550003',
        'access_token' => 'token-a2',
        'app_secret' => 'tenant-a-second-secret',
        'status' => 'active',
    ]);

    postSignedBy('tenant-a-secret', tenantInboundPayload('pnid-a', 'wamid.a-1', 'first'), $this->tenantA->webhook_token)
        ->assertOk();
    postSignedBy('tenant-a-second-secret', tenantInboundPayload('pnid-a2', 'wamid.a2-1', 'second'), $this->tenantA->webhook_token)
        ->assertOk();

    expect(WhatsappMessage::where('meta_message_id', 'wamid.a-1')->first()->chat->tenant_id)->toBe($this->tenantA->id);
    expect(WhatsappMessage::where('meta_message_id', 'wamid.a2-1')->first()->chat->tenant_id)->toBe($this->tenantA->id);
});

test('a globally signed payload without a tenant token is routed by phone number id', function () {
    postSignedBy('global-app-secret', tenantInboundPayload('pnid-b', 'wamid.global-1', 'hello B'))
        ->assertOk();

    $message = WhatsappMessage::where('meta_message_id', 'wamid.global-1')->first();
    expect($message)->not->toBeNull();
    expect($message->chat->tenant_id)->toBe($this->tenantB->id);
    expect($message->chat->whatsapp_account_id)->toBe($this->accountB->id);
});

test('a payload with the wrong secret is rejected and not queued', function () {
    Queue::fake();

    postSignedBy('not-a-real-secret', tenantInboundPayload('pnid-a', 'wamid.bad-1', 'hi'), $this->tenantA->webhook_token)
        ->assertForbidden();

    Queue::assertNotPushed(ProcessWhatsAppWebhook::class);
});

test('the controller queues tenant-signed payloads with the tenant restriction', function () {
    Queue::fake();

    postSignedBy('tenant-a-secret', tenantInboundPayload('pnid-a', 'wamid.a-q', 'hi'), $this->tenantA->webhook_token)
        ->assertOk();
    postSignedBy('global-app-secret', tenantInboundPayload('pnid-a', 'wamid.g-q', 'hi'), $this->tenantA->webhook_token)
        ->assertOk();

    Queue::assertPushed(ProcessWhatsAppWebhook::class, fn (ProcessWhatsAppWebhook $job): bool => $job->restrictToTenantId === $this->tenantA->id);
    Queue::assertPushed(ProcessWhatsAppWebhook::class, fn (ProcessWhatsAppWebhook $job): bool => $job->restrictToTenantId === null);
});
