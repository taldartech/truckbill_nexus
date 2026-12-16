<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Gateway;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Authentication\UlipAuthenticationException;
use App\Domains\Ulip\Authentication\UlipAuthenticationService;
use App\Domains\Ulip\Authentication\UlipTokenManager;
use App\Domains\Ulip\Client\UlipTransportException;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Registry\UlipApiRegistry;
use App\Domains\Ulip\Usage\UlipQuotaExceededException;
use App\Domains\Ulip\Usage\UlipUsageService;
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
        private readonly UlipUsageService $usageService,
        private readonly UlipAuditService $auditService,
        private readonly UlipAuthenticationService $authenticationService,
        private readonly UlipTokenManager $tokenManager,
        private readonly UlipTransport $transport,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(UlipExecutionContext $context, string $apiCode, array $input): UlipResult
    {
        $environment = UlipEnvironment::fromConfig(config('ulip.environment'));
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

        try {
            $this->usageService->reserve($context, $api, $environment);
        } catch (UlipQuotaExceededException $e) {
            return $this->rejectEarly(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::QuotaExceeded,
                $e->getMessage(),
                $attemptId,
            );
        }

        $attempt = $this->auditService->startBusinessAttempt($context, $api, $environment, $maskedIdentifier);
        $attemptId = $attempt->attempt_id;

        $dispatchState = UlipDispatchState::QuotaReserved;
        $httpStatus = null;
        $started = microtime(true);
        $authRetriesUsed = 0;
        $maxAuthRetries = max(0, (int) config('ulip.retry.max_auth_retries', 1));

        try {
            $token = $this->authenticationService->resolveBearerToken($environment);
            $payload = $adapter->buildPayload($validated);
            $path = $api->upstream_path ?: $adapter->endpointPath();

            $httpResponse = $this->dispatchBusinessRequest(
                $attempt,
                $path,
                $token,
                $payload,
            );
            $dispatchState = UlipDispatchState::ResponseReceived;
            $httpStatus = $httpResponse->status;

            if ($httpResponse->status === 401 && $authRetriesUsed < $maxAuthRetries) {
                $this->authenticationService->invalidate($environment);
                $authRetriesUsed++;
                $token = $this->authenticationService->resolveBearerToken($environment);

                $retryAttempt = $this->startRetryAttempt($context, $api, $environment, $maskedIdentifier, $attempt);
                $httpResponse = $this->dispatchBusinessRequest(
                    $retryAttempt,
                    $path,
                    $token,
                    $payload,
                );
                $this->finalizeRetryAttempt(
                    $retryAttempt,
                    $httpResponse,
                    $started,
                );
                $attempt = $retryAttempt;
                $attemptId = $attempt->attempt_id;
                $dispatchState = UlipDispatchState::ResponseReceived;
                $httpStatus = $httpResponse->status;
            }

            if ($httpResponse->status === 401) {
                $this->authenticationService->invalidate($environment);
                throw new UlipAuthenticationException('ULIP returned 401 after authentication retry budget.');
            }

            $this->tokenManager->refreshTtl($environment);

            $raw = is_array($httpResponse->json) ? $httpResponse->json : [];
            $adapterResult = $adapter->parseResponse($raw, $httpResponse->status);

            $this->usageService->commit($context->executionId);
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
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, $adapterResult->status, true);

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
            return $this->failAfterReservation(
                $e,
                $context,
                $apiCode,
                $environment,
                $attempt,
                $dispatchState,
                $httpStatus,
                $started,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function dispatchBusinessRequest(
        UlipApiRequest $attempt,
        string $path,
        string $token,
        array $payload,
    ): UlipHttpResponse {
        $this->auditService->markDispatchInitiated($attempt);

        return $this->transport->request(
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

    private function failAfterReservation(
        Throwable $e,
        UlipExecutionContext $context,
        string $apiCode,
        UlipEnvironment $environment,
        UlipApiRequest $attempt,
        UlipDispatchState $dispatchState,
        ?int $httpStatus,
        float $started,
    ): UlipResult {
        $dispatchInitiated = $attempt->dispatch_initiated_at !== null
            || $dispatchState === UlipDispatchState::DispatchInitiated
            || $dispatchState === UlipDispatchState::ResponseReceived
            || (bool) $attempt->was_dispatched;

        $status = UlipResultStatus::InternalError;
        $errorClassification = 'execution_failure';
        $finalDispatchState = UlipDispatchState::NotDispatched;
        $retainQuota = false;

        if ($e instanceof UlipAuthenticationException && ! $dispatchInitiated) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
            $finalDispatchState = UlipDispatchState::NotDispatched;
            $retainQuota = false;
        } elseif ($e instanceof UlipAuthenticationException && $dispatchInitiated) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
            $finalDispatchState = UlipDispatchState::Completed;
            $retainQuota = true;
        } elseif ($e instanceof UlipTransportException && $dispatchInitiated && $e->isUncertainOutcome()) {
            $status = UlipResultStatus::Uncertain;
            $errorClassification = $e->classification;
            $finalDispatchState = UlipDispatchState::DispatchUncertain;
            $retainQuota = true;
        } elseif ($e instanceof UlipTransportException && $dispatchInitiated) {
            $status = UlipResultStatus::ProviderFailed;
            $errorClassification = $e->classification;
            $finalDispatchState = UlipDispatchState::Completed;
            $retainQuota = true;
        } elseif ($dispatchInitiated) {
            // Response may have left our process without a confirmed outcome.
            $status = UlipResultStatus::Uncertain;
            $errorClassification = 'dispatch_outcome_uncertain';
            $finalDispatchState = UlipDispatchState::DispatchUncertain;
            $retainQuota = true;
        } elseif ($e instanceof UlipAuthenticationException || $e instanceof RuntimeException) {
            $status = UlipResultStatus::AuthenticationFailed;
            $errorClassification = 'authentication_failed';
            $finalDispatchState = UlipDispatchState::NotDispatched;
            $retainQuota = false;
        }

        if ($retainQuota) {
            $this->usageService->commit($context->executionId);
        } else {
            $this->usageService->releaseByExecutionId($context->executionId);
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $wasDispatched = $finalDispatchState->countsAsDispatchedAttempt()
            || $finalDispatchState === UlipDispatchState::DispatchUncertain
            || $retainQuota;

        if ($finalDispatchState === UlipDispatchState::DispatchUncertain) {
            $wasDispatched = true;
        }

        $this->auditService->completeBusinessAttempt(
            $attempt,
            $status,
            $httpStatus,
            $durationMs,
            'ULIP execution failed.',
            errorClassification: $errorClassification,
            wasDispatched: $wasDispatched,
            dispatchState: $finalDispatchState === UlipDispatchState::NotDispatched
                ? UlipDispatchState::NotDispatched
                : ($finalDispatchState === UlipDispatchState::DispatchUncertain
                    ? UlipDispatchState::DispatchUncertain
                    : UlipDispatchState::Completed),
        );
        $this->usageService->recordDailyUsage($context, $apiCode, $environment, $status, $wasDispatched);

        return new UlipResult(
            status: $status,
            apiCode: $apiCode,
            data: null,
            executionId: $context->executionId,
            attemptId: $attempt->attempt_id,
            message: 'ULIP execution failed.',
            wasDispatched: $wasDispatched,
        );
    }

    private function startRetryAttempt(
        UlipExecutionContext $context,
        UlipApi $api,
        UlipEnvironment $environment,
        ?string $maskedIdentifier,
        UlipApiRequest $original,
    ): UlipApiRequest {
        $this->auditService->completeBusinessAttempt(
            $original,
            UlipResultStatus::AuthenticationFailed,
            401,
            null,
            'ULIP returned 401; retrying with refreshed token.',
            errorClassification: 'auth_retry',
            wasDispatched: true,
            dispatchState: UlipDispatchState::Completed,
        );
        $this->usageService->recordDailyUsage(
            $context,
            $api->code,
            $environment,
            UlipResultStatus::AuthenticationFailed,
            true,
        );

        return $this->auditService->startBusinessAttempt(
            $context,
            $api,
            $environment,
            $maskedIdentifier,
            executionId: (string) Str::uuid(),
            retryOfAttemptId: $original->attempt_id,
        );
    }

    private function finalizeRetryAttempt(
        UlipApiRequest $retryAttempt,
        UlipHttpResponse $httpResponse,
        float $started,
    ): void {
        // Timestamps for the retry attempt are finalized by the success/failure path.
        unset($retryAttempt, $httpResponse, $started);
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
        $this->usageService->recordDailyUsage($context, $apiCode, $environment, $status, false);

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

        return null;
    }
}
