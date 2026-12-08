<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Services\WhatsApp\WebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    /**
     * Verify the webhook subscription (GET request from Meta).
     */
    public function verify(Request $request, WebhookHandler $handler, ?string $tenant_token = null): Response
    {
        $result = $handler->verifySubscription($request, $tenant_token);

        if ($result['verified']) {
            return response($result['challenge'], 200);
        }

        return response('Forbidden', 403);
    }

    /**
     * Handle incoming webhook events (POST request from Meta).
     */
    public function handle(Request $request, WebhookHandler $handler, ?string $tenant_token = null): JsonResponse
    {

        $signatureSource = $handler->matchSignature($request, $tenant_token);

        if ($signatureSource === null) {
            \Illuminate\Support\Facades\Log::warning('WhatsApp Webhook signature verification failed', [
                'tenant_token' => WebhookHandler::maskToken($tenant_token),
                'signature_header' => $request->header('X-Hub-Signature-256'),
            ]);
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $restrictToTenantId = $signatureSource === WebhookHandler::GLOBAL_SIGNATURE ? null : $signatureSource;

        ProcessWhatsAppWebhook::dispatch($request->all(), $tenant_token, $restrictToTenantId);

        return response()->json(['status' => 'ok']);
    }
}
