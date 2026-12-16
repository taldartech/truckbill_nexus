<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Gateway;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Audit\UlipAuditService;
use App\Domains\Ulip\Authentication\UlipAuthenticationService;
use App\Domains\Ulip\Authentication\UlipTokenManager;
use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Registry\UlipApiRegistry;
use App\Domains\Ulip\Usage\UlipQuotaExceededException;
use App\Domains\Ulip\Usage\UlipUsageService;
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
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ModuleDisabled,
                'ULIP module is disabled.',
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::ModuleDisabled, false);

            return new UlipResult(
                status: UlipResultStatus::ModuleDisabled,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'ULIP module is disabled.',
            );
        }

        if (! $this->accessService->environmentAllowed($environment)) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::EnvironmentBlocked,
                'ULIP production is not enabled.',
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::EnvironmentBlocked, false);

            return new UlipResult(
                status: UlipResultStatus::EnvironmentBlocked,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'ULIP environment is blocked.',
            );
        }

        $resolved = $this->registry->resolve($apiCode);
        if ($resolved === null) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::NotImplemented,
                'API is not registered.',
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::NotImplemented, false);

            return new UlipResult(
                status: UlipResultStatus::NotImplemented,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'API is not registered.',
            );
        }

        $api = $resolved['api'];
        $adapter = $resolved['adapter'];

        if ($api->implementation_status !== UlipImplementationStatus::Implemented) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::NotImplemented,
                'API adapter is not implemented.',
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::NotImplemented, false);

            return new UlipResult(
                status: UlipResultStatus::NotImplemented,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'API is not implemented.',
            );
        }

        if (! $api->is_enabled) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ApiDisabled,
                'API is disabled.',
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::ApiDisabled, false);

            return new UlipResult(
                status: UlipResultStatus::ApiDisabled,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'API is disabled.',
            );
        }

        if (! $this->accessService->canExecute($context->user, $apiCode)) {
            $status = $this->accessService->accessDeniedStatus($context->user);
            $this->auditService->recordInternalReject($context, $apiCode, $environment, $status, 'Access denied.');
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, $status, false);

            return new UlipResult(
                status: $status,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'Access denied.',
            );
        }

        if (! $this->accessService->purposeAllowed($context, $api)) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::PurposeRejected,
                'Purpose is not approved for this API.',
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::PurposeRejected, false);

            return new UlipResult(
                status: UlipResultStatus::PurposeRejected,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'Purpose is not approved.',
            );
        }

        try {
            $validated = $adapter->validate($input);
        } catch (InvalidArgumentException $e) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::ValidationRejected,
                $e->getMessage(),
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::ValidationRejected, false);

            return new UlipResult(
                status: UlipResultStatus::ValidationRejected,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: $e->getMessage(),
            );
        }

        $maskedIdentifier = $this->maskedIdentifierFromValidated($validated);

        try {
            $this->usageService->reserve($context, $api, $environment);
        } catch (UlipQuotaExceededException $e) {
            $this->auditService->recordInternalReject(
                $context,
                $apiCode,
                $environment,
                UlipResultStatus::QuotaExceeded,
                $e->getMessage(),
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, UlipResultStatus::QuotaExceeded, false);

            return new UlipResult(
                status: UlipResultStatus::QuotaExceeded,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: $e->getMessage(),
            );
        }

        $attempt = $this->auditService->startBusinessAttempt($context, $api, $environment, $maskedIdentifier);
        $attemptId = $attempt->attempt_id;

        $wasDispatched = false;
        $httpStatus = null;
        $started = microtime(true);

        try {
            $token = $this->authenticationService->resolveBearerToken($environment);
            $payload = $adapter->buildPayload($validated);
            $path = $api->upstream_path ?: $adapter->endpointPath();

            $httpResponse = $this->transport->request(
                'POST',
                $path,
                [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer '.$token,
                ],
                $payload,
            );

            $wasDispatched = true;
            $httpStatus = $httpResponse->status;
            $attempt->dispatched_at = now();
            $attempt->save();

            if ($httpResponse->status === 401) {
                $this->authenticationService->invalidate($environment);
                throw new RuntimeException('ULIP returned 401; token invalidated.');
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
            if ($wasDispatched) {
                $this->usageService->commit($context->executionId);
            } else {
                $this->usageService->releaseByExecutionId($context->executionId);
            }

            $status = $wasDispatched ? UlipResultStatus::ProviderFailed : UlipResultStatus::AuthenticationFailed;
            if ($e instanceof RuntimeException && str_contains($e->getMessage(), '401')) {
                $status = UlipResultStatus::AuthenticationFailed;
            }

            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $this->auditService->completeBusinessAttempt(
                $attempt,
                $status,
                $httpStatus,
                $durationMs,
                'ULIP execution failed.',
                errorClassification: 'execution_failure',
                wasDispatched: $wasDispatched,
            );
            $this->usageService->recordDailyUsage($context, $apiCode, $environment, $status, $wasDispatched);

            return new UlipResult(
                status: $status,
                apiCode: $apiCode,
                data: null,
                executionId: $context->executionId,
                attemptId: $attemptId,
                message: 'ULIP execution failed.',
                wasDispatched: $wasDispatched,
            );
        }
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
