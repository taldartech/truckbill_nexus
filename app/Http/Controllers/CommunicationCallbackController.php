<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Communications\Webhooks\CommunicationCallbackAuthenticator;
use App\Domains\Communications\Webhooks\CommunicationCallbackProcessor;
use App\Models\CommunicationWebhookReceipt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Authenticated provider callback ingress with signature, timestamp,
 * provider/account/company isolation, replay guard, and state-machine enforcement.
 */
final class CommunicationCallbackController extends Controller
{
    public function __construct(
        private readonly CommunicationCallbackAuthenticator $authenticator = new CommunicationCallbackAuthenticator,
        private readonly CommunicationCallbackProcessor $processor = new CommunicationCallbackProcessor,
    ) {}

    public function handle(Request $request, string $provider): JsonResponse
    {
        $auth = $this->authenticator->authenticateAndParse($request, $provider);

        if (! $auth['ok']) {
            if ($auth['http_status'] === 401 || $auth['http_status'] === 422) {
                CommunicationWebhookReceipt::query()->create([
                    'id' => (string) Str::uuid(),
                    'provider_key' => strtolower(trim($provider)),
                    'provider_account_ref' => null,
                    'provider_event_id' => 'rejected:'.Str::uuid()->toString(),
                    'provider_reference' => null,
                    'delivery_request_id' => null,
                    'company_id' => null,
                    'signature_status' => $auth['signature_status'],
                    'processing_status' => 'rejected',
                    'reported_status' => null,
                    'event_timestamp' => now(),
                    'payload_hash' => hash('sha256', $request->getContent()),
                    'payload' => null,
                    'rejection_reason' => $auth['reason'],
                    'received_at' => now(),
                ]);
            }

            return response()->json([
                'accepted' => false,
                'reason' => $auth['reason'],
            ], $auth['http_status']);
        }

        $result = $this->processor->process($auth);

        return response()->json($result['body'], $result['http_status']);
    }
}
