<?php

use App\Jobs\SendOutgoingWebhook;
use App\Models\AutomationFlow;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChat;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['whatsapp.app_secret' => 'test-app-secret']);

    Queue::fake([SendOutgoingWebhook::class]);
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.reply-'.uniqid()]]], 200),
    ]);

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

    $this->tenant->outgoingWebhooks()->create([
        'url' => 'https://example.com/hook',
        'secret_token' => 'whsec_test',
        'is_active' => true,
    ]);
});

function postSignedPayload(string $tenantToken, array $payload)
{
    $body = json_encode($payload);

    return test()->call('POST', "/webhook/whatsapp/{$tenantToken}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'test-app-secret'),
    ], $body);
}

function webhookPayload(array $value): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'waba-123',
            'changes' => [[
                'field' => 'messages',
                'value' => array_merge([
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => '111222333'],
                ], $value),
            ]],
        ]],
    ];
}

function inboundMessagePayload(string $messageId, string $text): array
{
    return webhookPayload([
        'contacts' => [['wa_id' => '15551234567', 'profile' => ['name' => 'Jane']]],
        'messages' => [[
            'from' => '15551234567',
            'id' => $messageId,
            'timestamp' => (string) now()->timestamp,
            'type' => 'text',
            'text' => ['body' => $text],
        ]],
    ]);
}

function statusPayload(string $messageId, string $status, int $timestamp): array
{
    return webhookPayload([
        'statuses' => [[
            'id' => $messageId,
            'status' => $status,
            'timestamp' => (string) $timestamp,
            'recipient_id' => '15551234567',
        ]],
    ]);
}

test('a repeated inbound message runs its side effects only once', function () {
    AutomationFlow::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Price Reply',
        'trigger_keyword' => 'price',
        'trigger_match_type' => 'contains',
        'actions' => [['type' => 'send_message', 'text' => 'The price is $10.']],
        'is_active' => true,
    ]);

    $payload = inboundMessagePayload('wamid.inbound-dup', 'price?');

    postSignedPayload($this->tenant->webhook_token, $payload)->assertOk();
    $chat = WhatsappChat::first();
    $lastMessageAt = $chat->last_message_at;

    $this->travel(5)->minutes();

    postSignedPayload($this->tenant->webhook_token, $payload)->assertOk();

    expect(WhatsappMessage::where('meta_message_id', 'wamid.inbound-dup')->count())->toBe(1);
    expect(WhatsappMessage::where('direction', 'outbound')->count())->toBe(1);
    expect($chat->fresh()->last_message_at->equalTo($lastMessageAt))->toBeTrue();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/111222333/messages'));
    Queue::assertPushed(SendOutgoingWebhook::class, 1);
});

test('a repeated status event is applied only once', function () {
    $campaign = Campaign::create([
        'tenant_id' => $this->tenant->id,
        'whatsapp_account_id' => $this->account->id,
        'message_type' => 'direct',
        'direct_message_body' => 'Hello',
        'name' => 'Promo',
        'status' => 'processing',
        'total_recipients' => 2,
        'sent_count' => 1,
    ]);

    $recipient = $campaign->recipients()->create([
        'phone_number' => '+15551234567',
        'status' => 'sent',
        'whatsapp_message_id' => 'wamid.campaign-1',
    ]);

    $firstDeliveredAt = now()->subMinutes(10)->startOfSecond();

    postSignedPayload($this->tenant->webhook_token, statusPayload('wamid.campaign-1', 'delivered', $firstDeliveredAt->timestamp))
        ->assertOk();

    postSignedPayload($this->tenant->webhook_token, statusPayload('wamid.campaign-1', 'delivered', now()->timestamp))
        ->assertOk();

    $recipient->refresh();
    expect($recipient->status)->toBe('delivered');
    expect($recipient->delivered_at->timestamp)->toBe($firstDeliveredAt->timestamp);
    expect($campaign->fresh()->delivered_count)->toBe(1);

    // Status events do not emit outgoing webhooks today.
    Queue::assertNotPushed(SendOutgoingWebhook::class);
});

test('a failing automation action does not break the job or the remaining actions', function () {
    AutomationFlow::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Broken Group Flow',
        'trigger_keyword' => 'join',
        'trigger_match_type' => 'contains',
        'actions' => [
            ['type' => 'add_to_group', 'group_id' => 999999],
            ['type' => 'send_message', 'text' => 'Welcome aboard!'],
        ],
        'is_active' => true,
    ]);

    postSignedPayload($this->tenant->webhook_token, inboundMessagePayload('wamid.join-1', 'join please'))
        ->assertOk();

    expect(WhatsappMessage::where('meta_message_id', 'wamid.join-1')->exists())->toBeTrue();
    expect(Contact::where('phone', '+15551234567')->exists())->toBeTrue();
    expect(DB::table('contact_group_memberships')->count())->toBe(0);

    Http::assertSent(fn (Request $request): bool => $request['text']['body'] === 'Welcome aboard!');
    Queue::assertPushed(SendOutgoingWebhook::class, 1);
});
