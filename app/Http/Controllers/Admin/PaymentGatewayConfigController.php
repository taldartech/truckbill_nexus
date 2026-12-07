<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\RazorpayAdminConfigService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PaymentGatewayConfigController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly RazorpayAdminConfigService $configService,
        private readonly PaymentGatewayAuthorization $paymentAuth,
    ) {}

    public function edit(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SETTINGS_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
        ]);

        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SETTINGS_MANAGE)
            || $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE);

        $row = $this->configService->ensureRow();

        return Inertia::render('admin/payment-gateway/razorpay', [
            'canManage' => $canManage,
            'gateway' => $row->sanitizedSummary(),
            'runtime' => [
                'online_checkout_available' => $this->paymentAuth->isOnlineCheckoutAvailable(),
                'configuration_status' => $this->paymentAuth->configurationStatus(),
                'unavailable_reason' => $this->paymentAuth->isOnlineCheckoutAvailable()
                    ? null
                    : $this->paymentAuth->unavailableReason(),
                'webhook_endpoint_url' => url('/webhooks/razorpay'),
                'webhook_endpoint_enabled' => $this->paymentAuth->isWebhookEndpointEnabled(),
            ],
            'updateUrl' => $canManage ? route('admin.payment-gateway.razorpay.update') : null,
            'healthUrl' => $canManage ? route('admin.payment-gateway.razorpay.health') : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);

        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'key_id' => ['nullable', 'string', 'max:191'],
            'key_secret' => ['nullable', 'string', 'max:512'],
            'webhook_secret' => ['nullable', 'string', 'max:512'],
        ]);

        $this->configService->update($actor, $validated);

        return redirect()
            ->route('admin.payment-gateway.razorpay.edit')
            ->with('success', 'Razorpay configuration saved.');
    }

    public function checkHealth(Request $request): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);

        $row = $this->configService->checkConnection($actor);

        $message = $row->health_status === 'healthy'
            ? 'Razorpay connection succeeded.'
            : (string) ($row->last_health_message ?? 'Razorpay connection failed.');

        return redirect()
            ->route('admin.payment-gateway.razorpay.edit')
            ->with($row->health_status === 'healthy' ? 'success' : 'error', $message);
    }
}
