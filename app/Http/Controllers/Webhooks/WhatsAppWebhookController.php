<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Domains\WhatsApp\WhatsAppWebhookProcessor;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class WhatsAppWebhookController extends Controller
{
    /**
     * Meta's one-time ownership check when the webhook URL is saved.
     */
    public function verify(Request $request): Response
    {
        $expectedToken = (string) config('whatsapp.webhook_verify_token');
        $providedToken = $request->query('hub_verify_token');

        abort_unless(
            $expectedToken !== ''
                && $request->query('hub_mode') === 'subscribe'
                && is_string($providedToken)
                && hash_equals($expectedToken, $providedToken),
            403,
        );

        $challenge = $request->query('hub_challenge');

        return response(is_string($challenge) ? $challenge : '', 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, WhatsAppWebhookProcessor $processor): JsonResponse
    {
        $secret = (string) config('whatsapp.app_secret');
        $expectedSignature = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        abort_unless(
            $secret !== '' && hash_equals($expectedSignature, (string) $request->header('X-Hub-Signature-256')),
            401,
        );

        $payload = json_decode($request->getContent(), true);
        abort_unless(is_array($payload), 400);

        // Meta redelivers the whole batch on a non-200 response; repeated events are ignored.
        return $processor->process($payload)
            ? response()->json(['status' => 'ok'])
            : response()->json(['status' => 'retry'], 503);
    }
}
