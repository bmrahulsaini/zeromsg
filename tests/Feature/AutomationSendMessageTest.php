<?php

use App\Models\AutomationFlow;
use App\Models\Tenant;
use App\Models\WhatsappAccount;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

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

    AutomationFlow::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Price Reply',
        'trigger_keyword' => 'price',
        'trigger_match_type' => 'contains',
        'actions' => [['type' => 'send_message', 'text' => 'The price is $10.']],
        'is_active' => true,
    ]);
});

function postSignedWebhook(string $tenantToken, array $payload)
{
    $body = json_encode($payload);
    $signature = 'sha256='.hash_hmac('sha256', $body, 'test-app-secret');

    return test()->call('POST', "/webhook/whatsapp/{$tenantToken}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $body);
}

function inboundTextPayload(string $phoneNumberId, string $text): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'waba-123',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => $phoneNumberId],
                    'contacts' => [['wa_id' => '15551234567', 'profile' => ['name' => 'Jane']]],
                    'messages' => [[
                        'from' => '15551234567',
                        'id' => 'wamid.inbound-1',
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'text',
                        'text' => ['body' => $text],
                    ]],
                ],
            ]],
        ]],
    ];
}

test('send_message automation replies through the cloud api when keyword matches', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.auto-reply-1']]], 200),
    ]);

    postSignedWebhook($this->tenant->webhook_token, inboundTextPayload('111222333', 'What is the price?'))
        ->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/111222333/messages')
        && $request->hasHeader('Authorization', 'Bearer test-access-token')
        && $request['to'] === '+15551234567'
        && $request['text']['body'] === 'The price is $10.');

    $reply = WhatsappMessage::where('direction', 'outbound')->first();
    expect($reply)->not->toBeNull();
    expect($reply->meta_message_id)->toBe('wamid.auto-reply-1');
    expect($reply->body)->toBe('The price is $10.');
});

test('send_message automation is skipped without crashing when the account has no access token', function () {
    Http::fake();
    $this->account->update(['access_token' => null]);

    postSignedWebhook($this->tenant->webhook_token, inboundTextPayload('111222333', 'price please'))
        ->assertOk();

    Http::assertNothingSent();
});

test('send_message automation failure does not crash the webhook', function () {
    Http::fake([
        'graph.facebook.com/*' => Http::response(['error' => ['message' => 'boom']], 500),
    ]);

    postSignedWebhook($this->tenant->webhook_token, inboundTextPayload('111222333', 'price'))
        ->assertOk();

    expect(WhatsappMessage::where('direction', 'outbound')->count())->toBe(0);
});
