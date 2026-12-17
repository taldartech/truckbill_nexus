<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Gateway;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Authentication\UlipAuthenticationException;
use App\Domains\Ulip\Client\UlipClient;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Registry\UlipApiRegistry;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class UlipGateway
{
    public function __construct(
        private readonly UlipApiRegistry $registry,
        private readonly UlipAccessService $accessService,
        private readonly UlipAuditService $auditService,
        private readonly UlipClient $client,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(UlipExecutionContext $context, string $apiCode, array $input): UlipResult
    {
        $environment = UlipEnvironment::fromApp();
        $attemptId = (string) Str::uuid();

        if (! $this->accessService->moduleEnabled()) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ModuleDisabled,
                'ULIP module is disabled.',
                $attemptId,
            );
        }

        if (! $this->client->credentialsConfigured() && $environment !== UlipEnvironment::Mock) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::AuthenticationFailed,
                'ULIP credentials are not configured.',
                $attemptId,
                'ULIP is unavailable: credentials are not configured.',
            );
        }

        if (! $this->accessService->environmentAllowed($environment)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::EnvironmentBlocked,
                'ULIP production is not enabled.',
                $attemptId,
                'ULIP environment is blocked.',
            );
        }

        $resolved = $this->registry->resolve($apiCode);
        if ($resolved === null) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::NotImplemented,
                'API is not registered.',
                $attemptId,
            );
        }

        /** @var UlipApi $api */
        $api = $resolved['api'];
        $adapter = $resolved['adapter'];

        if ($api->implementation_status !== UlipImplementationStatus::Implemented) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::NotImplemented,
                'API adapter is not implemented.',
                $attemptId,
                'API is not implemented.',
            );
        }

        if (! $api->is_enabled) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ApiDisabled,
                'API is disabled.',
                $attemptId,
            );
        }

        if (! $this->consumerAllowed($context, $api)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::AccessDenied,
                'Consumer type is not approved for this API.',
                $attemptId,
            );
        }

        if (! $this->accessService->canExecute($context->user, $api, $context)) {
            $status = $this->accessService->accessDeniedStatus($context->user);

            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                $status,
                'Access denied.',
                $attemptId,
            );
        }

        if (! $this->accessService->purposeAllowed($context, $api, $environment)) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::PurposeRejected,
                'Purpose is not approved for this API.',
                $attemptId,
                'Purpose is not approved.',
            );
        }

        try {
            $validated = $adapter->validate($input);
        } catch (InvalidArgumentException $e) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ValidationRejected,
                $e->getMessage(),
                $attemptId,
            );
        }

        $maskedIdentifier = $this->maskedIdentifierFromValidated($validated);
        $attempt = $this->auditService->startBusinessAttempt($context, $api, $environment, $maskedIdentifier);
        $attemptId = $attempt->attempt_id;
        $httpStatus = null;
        $started = microtime(true);

        try {
            $token = $this->client->bearerToken($environment);
            $payload = $adapter->buildPayload($validated);
            $path = $api->upstream_path ?: $adapter->endpointPath();

            $httpResponse = $this->dispatch($attempt, $path, $token, $payload);
            $httpStatus = $httpResponse->status;

            if ($httpResponse->status === 401) {
                $this->client->invalidateToken($environment);
                $token = $this->client->bearerToken($environment);
                $retry = $this->auditService->startBusinessAttempt(
                    $context,
                    $api,
                    $environment,
                    $maskedIdentifier,
                    executionId: (string) Str::uuid(),
                    retryOfAttemptId: $attempt->attempt_id,
                );
                $this->auditService->completeBusinessAttempt(
                    $attempt,
                    UlipResultStatus::AuthenticationFailed,
                    401,
                    null,
                    'ULIP returned 401; retrying once with refreshed token.',
                    errorClassification: 'auth_retry',
                    wasDispatched: true,
                    dispatchState: UlipDispatchState::Completed,
                );
                $httpResponse = $this->dispatch($retry, $path, $token, $payload);
                $attempt = $retry;
                $attemptId = $attempt->attempt_id;
                $httpStatus = $httpResponse->status;
            }

            if ($httpResponse->status === 401) {
                $this->client->invalidateToken($environment);
                throw new UlipAuthenticationException('ULIP returned 401 after token refresh.');
            }

            $raw = is_array($httpResponse->json) ? $httpResponse->json : [];
            $adapterResult = $adapter->parseResponse($raw, $httpResponse->status);

            if ($adapterResult->status === UlipResultStatus::Success) {
                $api->forceFill(['last_successful_at' => now()])->save();
            }

            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->auditService->completeBusinessAttempt(
                $attempt,
                $adapterResult->status,
                $httpStatus,
                $durationMs,
                $adapterResult->message,
                $adapterResult->errorClassification,
                wasDispatched: true,
                dispatchState: UlipDispatchState::Completed,
            );

            return new UlipResult(
                status: $adapterResult->status,
                apiCode: $apiCode,
                data: $adapterResult->data,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: $adapterResult->message,
                wasDispatched: true,
            );
        } catch (Throwable $e) {
            return $this->failAfterAttempt(
                $e,
                $context,
                $apiCode,
                $environment,
                $attempt,
                $httpStatus,
                $started,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatch(
        UlipApiRequest $attempt,
        string $path,
        string $token,
        array $payload,
    ): UlipHttpResponse {
        $this->auditService->markDispatchInitiated($attempt);

        return $this->client->request(
            'POST',
            $path,
            [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
            $payload,
        );
    }

    private function failAfterAttempt(
        Throwable $e,
        UlipExecutionContext $context,
        string $apiCode,
        UlipEnvironment $environment,
        UlipApiRequest $attempt,
        ?int $httpStatus,
        float $started,
    ): UlipResult {
        unset($context, $apiCode, $environment);

        $dispatchInitiated = $attempt->dispatch_initiated_at !== null || (bool) $attempt->was_dispatched;
        $status = UlipResultStatus::InternalError;
        $errorClassification = 'execution_failure';
        $finalDispatchState = UlipDispatchState::NotDispatched;
        $wasDispatched = false;

        $resultMessage = 'ULIP execution failed.';

        if ($e instanceof UlipTransportException && $e->isProxyFailure()) {
            // Proxy never reached ULIP — confirmed undispatched even if initiation was marked.
            $status = UlipResultStatus::ProviderFailed;
            $errorClassification = UlipTransportException::CLASSIFICATION_PROXY;
            $finalDispatchState = UlipDispatchState::NotDispatched;
            $wasDispatched = false;
            $resultMessage = $e->getMessage();
        } elseif ($e instanceof UlipAuthenticationException) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
            $finalDispatchState = $dispatchInitiated
                ? UlipDispatchState::Completed
                : UlipDispatchState::NotDispatched;
            $wasDispatched = $dispatchInitiated;
            $previous = $e->getPrevious();
            if ($previous instanceof UlipTransportException && $previous->isProxyFailure()) {
                $errorClassification = UlipTransportException::CLASSIFICATION_PROXY;
                $finalDispatchState = UlipDispatchState::NotDispatched;
                $wasDispatched = false;
                $resultMessage = $previous->getMessage();
            }
        } elseif ($e instanceof UlipTransportException && $dispatchInitiated && $e->isUncertainOutcome()) {
            $status = UlipResultStatus::Uncertain;
            $errorClassification = $e->classification;
            $finalDispatchState = UlipDispatchState::DispatchUncertain;
            $wasDispatched = true;
        } elseif ($e instanceof UlipTransportException && $dispatchInitiated) {
            $status = UlipResultStatus::ProviderFailed;
            $errorClassification = $e->classification;
            $finalDispatchState = UlipDispatchState::Completed;
            $wasDispatched = true;
        } elseif ($dispatchInitiated) {
            $status = UlipResultStatus::Uncertain;
            $errorClassification = 'dispatch_outcome_uncertain';
            $finalDispatchState = UlipDispatchState::DispatchUncertain;
            $wasDispatched = true;
        } elseif ($e instanceof RuntimeException) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $this->auditService->completeBusinessAttempt(
            $attempt,
            $status,
            $httpStatus,
            $durationMs,
            $resultMessage,
            errorClassification: $errorClassification,
            wasDispatched: $wasDispatched,
            dispatchState: $finalDispatchState,
        );

        return new UlipResult(
            status: $status,
            apiCode: $attempt->api_code,
            data: null,
            executionId: $attempt->execution_id,
            attemptId: $attempt->attempt_id,
            message: $resultMessage,
            wasDispatched: $wasDispatched,
        );
    }

    private function consumerAllowed(UlipExecutionContext $context, UlipApi $api): bool
    {
        $allowed = $api->supported_consumer_types;

        return is_array($allowed)
            && $allowed !== []
            && in_array($context->consumerType->value, $allowed, true);
    }

    private function rejectEarly(
        UlipExecutionContext $context,
        string $apiCode,
        UlipEnvironment $environment,
        UlipResultStatus $status,
        string $auditMessage,
        string $attemptId,
        ?string $resultMessage = null,
    ): UlipResult {
        $this->auditService->recordInternalReject($context, $apiCode, $environment, $status, $auditMessage);

        return new UlipResult(
            status: $status,
            apiCode: $apiCode,
            data: null,
            executionId: $context->executionId,
            attemptId: $attemptId,
            message: $resultMessage ?? $auditMessage,
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function maskedIdentifierFromValidated(array $validated): ?string
    {
        if (isset($validated['cin'])) {
            return UlipAuditService::maskIdentifier((string) $validated['cin']);
        }

        if (isset($validated['din'])) {
            return UlipAuditService::maskIdentifier((string) $validated['din']);
        }

        if (isset($validated['gstin'])) {
            return UlipAuditService::maskIdentifier((string) $validated['gstin']);
        }

        return null;
    }
}
