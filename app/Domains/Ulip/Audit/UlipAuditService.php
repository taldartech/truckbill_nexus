<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Audit;

use App\Domains\Ulip\DTOs\UlipExecutionContext;
use App\Domains\Ulip\Enums\UlipDispatchState;
use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use Illuminate\Support\Str;
use RuntimeException;

final class UlipAuditService
{
    public function startBusinessAttempt(
        UlipExecutionContext $context,
        UlipApi $api,
        UlipEnvironment $environment,
        ?string $requestIdentifierMasked,
        ?string $executionId = null,
        ?string $retryOfAttemptId = null,
    ): UlipApiRequest {
        try {
            return UlipApiRequest::query()->create([
                'execution_id' => $executionId ?? $context->executionId,
                'attempt_id' => (string) Str::uuid(),
                'ulip_api_id' => $api->id,
                'api_code' => $api->code,
                'environment' => $environment->value,
                'consumer_type' => $context->consumerType->value,
                'user_id' => $context->user->id,
                'company_id' => $context->companyId,
                'branch_id' => $context->branchId,
                'lead_id' => $context->leadId,
                'operational_reference' => $context->operationalReference,
                'purpose' => $context->purpose,
                'correlation_id' => $context->correlationId,
                'request_identifier_masked' => $requestIdentifierMasked,
                'requested_at' => now(),
                'was_dispatched' => false,
                'dispatch_state' => UlipDispatchState::QuotaReserved->value,
                'result_status' => UlipResultStatus::InternalError->value,
                'retry_of_attempt_id' => $retryOfAttemptId,
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('ULIP audit persistence failed; refusing unaudited execution.', 0, $e);
        }
    }

    public function markDispatchInitiated(UlipApiRequest $attempt): void
    {
        $now = now();
        $attempt->fill([
            'dispatch_state' => UlipDispatchState::DispatchInitiated->value,
            'dispatch_initiated_at' => $now,
            'dispatched_at' => $now,
            'was_dispatched' => true,
        ])->save();
    }

    public function completeBusinessAttempt(
        UlipApiRequest $attempt,
        UlipResultStatus $status,
        ?int $httpStatus,
        ?int $durationMs,
        ?string $sanitizedMessage,
        ?string $errorClassification = null,
        bool $wasDispatched = false,
        UlipDispatchState $dispatchState = UlipDispatchState::NotDispatched,
    ): void {
        $attempt->fill([
            'completed_at' => now(),
            'dispatched_at' => $wasDispatched ? ($attempt->dispatched_at ?? now()) : $attempt->dispatched_at,
            'was_dispatched' => $wasDispatched,
            'dispatch_state' => $dispatchState->value,
            'http_status' => $httpStatus,
            'result_status' => $status->value,
            'duration_ms' => $durationMs,
            'sanitized_message' => $sanitizedMessage,
            'error_classification' => $errorClassification,
        ])->save();
    }

    public function recordInternalReject(
        UlipExecutionContext $context,
        string $apiCode,
        UlipEnvironment $environment,
        UlipResultStatus $status,
        ?string $message = null,
    ): UlipApiRequest {
        try {
            return UlipApiRequest::query()->create([
                'execution_id' => $context->executionId,
                'attempt_id' => (string) Str::uuid(),
                'ulip_api_id' => null,
                'api_code' => $apiCode,
                'environment' => $environment->value,
                'consumer_type' => $context->consumerType->value,
                'user_id' => $context->user->id,
                'company_id' => $context->companyId,
                'branch_id' => $context->branchId,
                'lead_id' => $context->leadId,
                'operational_reference' => $context->operationalReference,
                'purpose' => $context->purpose,
                'correlation_id' => $context->correlationId,
                'request_identifier_masked' => null,
                'requested_at' => now(),
                'completed_at' => now(),
                'was_dispatched' => false,
                'dispatch_state' => UlipDispatchState::NotDispatched->value,
                'result_status' => $status->value,
                'sanitized_message' => $message,
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('ULIP audit persistence failed; refusing unaudited execution.', 0, $e);
        }
    }

    public function recordAuthenticationAttempt(
        UlipEnvironment $environment,
        ?int $httpStatus,
        int $durationMs,
        UlipResultStatus $resultStatus,
        ?string $message = null,
        ?string $errorClassification = null,
        bool $wasDispatched = true,
    ): void {
        UlipApiRequest::query()->create([
            'execution_id' => (string) Str::uuid(),
            'attempt_id' => (string) Str::uuid(),
            'ulip_api_id' => null,
            'api_code' => 'AUTH_LOGIN',
            'environment' => $environment->value,
            'consumer_type' => 'system',
            'user_id' => null,
            'purpose' => 'internal_staging_test',
            'correlation_id' => 'auth:'.Str::uuid(),
            'requested_at' => now(),
            'completed_at' => now(),
            'dispatched_at' => $wasDispatched ? now() : null,
            'dispatch_initiated_at' => $wasDispatched ? now() : null,
            'was_dispatched' => $wasDispatched,
            'dispatch_state' => $wasDispatched
                ? UlipDispatchState::Completed->value
                : UlipDispatchState::NotDispatched->value,
            'http_status' => $httpStatus,
            'result_status' => $resultStatus->value,
            'duration_ms' => $durationMs,
            'is_authentication_call' => true,
            'error_classification' => $errorClassification,
            'sanitized_message' => $message,
        ]);
    }

    public static function maskIdentifier(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $length = strlen($value);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return substr($value, 0, 2).str_repeat('*', max(2, $length - 4)).substr($value, -2);
    }
}
