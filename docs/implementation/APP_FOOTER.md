# Application Footer

**Status:** Implemented locally  
**Date:** 29 December 2026

## Purpose

TruckBill Nexus uses one shared footer for branding, policy links, Help & Support, Contact Us, copyright and application version. Pages do not implement their own footer. The footer sits on the bottom edge of the layout. When branding, links and version fit, they share one row. When only branding and version fit together, the footer uses two rows: links, then branding with copyright. Narrow screens use three rows. Labels stay on one line.

## Central source

| Concern                                     | Source                                                             |
| ------------------------------------------- | ------------------------------------------------------------------ |
| Branding, links, Help & Support, Contact Us | `config/app-footer.php`                                            |
| Application version                         | `config/app.php` `version` (`APP_VERSION`)                         |
| Copyright year                              | `App\Support\Presentation\AppFooterPresenter` using `app.timezone` |
| Help ticket URLs                            | `AppFooterPresenter` from the active panel                         |
| Inertia share                               | `HandleInertiaRequests` key `appFooter`                            |
| UI                                          | `resources/js/components/app-footer/app-footer.tsx`                |

Layouts that render the footer:

- `resources/js/layouts/app/app-sidebar-layout.tsx`
- `resources/js/layouts/app/app-header-layout.tsx`
- `resources/js/layouts/auth/auth-simple-layout.tsx`

Print layouts remain footer-free.

## Content

- Branding: **TruckBill — A Product of Fleetezee Private Limited**
- Privacy Policy: `https://www.truckbill.in/policies/privacy-policy.html`
- Terms & Conditions: `https://www.truckbill.in/policies/terms-and-conditions.html`
- Help & Support: shown on authenticated layouts only when the destination ticket page can be opened
    - Owner outside a branch session: `/help/tickets`
    - Branch: `/support/tickets` only with `platform.support` and `support.view`
    - Internal: `/admin/support/tickets` only with `internal.support.view`
- Contact Us: in-app modal with `SUPPORT_EMAIL`, primary phone `APP_FOOTER_PRIMARY_PHONE`, secondary phone `APP_FOOTER_SECONDARY_PHONE`, Mon – Sat 10:00 AM – 7:00 PM IST, and Product by Fleetezee Private Limited. The modal closes with the Close button.
- Copyright: `© [current year] TruckBill. All rights reserved.`
- Version: `v` plus the configured application version

Change branding, policy URLs, support email and contact phones in `.env`. Remaining Contact Us copy stays in `config/app-footer.php`.
