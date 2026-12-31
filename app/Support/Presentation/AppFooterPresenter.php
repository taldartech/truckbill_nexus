<?php

declare(strict_types=1);

namespace App\Support\Presentation;

use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\Request;

final class AppFooterPresenter
{
    /**
     * @return array{
     *     product_name: string,
     *     company_name: string,
     *     company_url: string,
     *     privacy_url: string,
     *     terms_url: string,
     *     copyright_year: int,
     *     version: string,
     *     version_label: string,
     *     help: array{
     *         tickets_url: string
     *     },
     *     contact: array{
     *         subtitle: string,
     *         intro: string,
     *         email: string,
     *         email_subject: string,
     *         phones: list<array{display: string, tel: string}>,
     *         working_hours: string
     *     }
     * }
     */
    public function share(Request $request): array
    {
        $version = ltrim((string) config('app.version', '1.0.0'), 'vV');

        return [
            'product_name' => (string) config('app-footer.product_name', 'TruckBill'),
            'company_name' => (string) config('app-footer.company_name', 'Fleetezee Private Limited'),
            'company_url' => (string) config('app-footer.company_url', 'https://fleetezee.com/'),
            'privacy_url' => (string) config('app-footer.privacy_url'),
            'terms_url' => (string) config('app-footer.terms_url'),
            'copyright_year' => (int) now()->timezone((string) config('app.timezone'))->year,
            'version' => $version,
            'version_label' => 'v'.$version,
            'help' => $this->helpLinks($request),
            'contact' => [
                'subtitle' => (string) config('app-footer.contact.subtitle'),
                'intro' => (string) config('app-footer.contact.intro'),
                'email' => (string) config('app-footer.contact.email'),
                'email_subject' => (string) config('app-footer.contact.email_subject'),
                'phones' => $this->phones(),
                'working_hours' => (string) config('app-footer.contact.working_hours'),
            ],
        ];
    }

    /**
     * @return array{tickets_url: string}
     */
    private function helpLinks(Request $request): array
    {
        $user = $request->user();

        if ($user instanceof User && $user->isInternal()) {
            return [
                'tickets_url' => route('admin.support.tickets.index', absolute: false),
            ];
        }

        if ($user instanceof User && $user->isCustomer() && WorkspaceSession::branchId($request) !== null) {
            return [
                'tickets_url' => route('branch.support.tickets.index', absolute: false),
            ];
        }

        return [
            'tickets_url' => route('owner.support.tickets.index', absolute: false),
        ];
    }

    /**
     * @return list<array{display: string, tel: string}>
     */
    private function phones(): array
    {
        $normalized = [];

        foreach ([
            config('app-footer.contact.primary_phone'),
            config('app-footer.contact.secondary_phone'),
        ] as $phone) {
            $display = trim((string) $phone);
            $tel = (string) preg_replace('/[^\d+]/', '', $display);

            if ($display === '' || $tel === '') {
                continue;
            }

            $normalized[] = [
                'display' => $display,
                'tel' => $tel,
            ];
        }

        return $normalized;
    }
}
