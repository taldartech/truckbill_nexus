# Phase 9 implementation matrix

**Baseline:** remote `9bb8b51` + Stage 10 Phase 9 completion pass.

| Requirement                     | Status                 | Evidence                                                                                                                              |
| ------------------------------- | ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| Notification DB foundation      | Implemented & verified | Migrations `2026_12_02_174505_*`, `2026_12_04_170000_complete_phase9_communications`                                                  |
| In-app centre                   | Implemented & verified | `NotificationCentreController` (with action links), `notifications/index.tsx`, `InAppNotificationCentreTest`                          |
| Notification bell (all shells)  | Implemented & verified | `notification-bell.tsx`, shared `notifications` props                                                                                 |
| After-commit dispatch           | Implemented & verified | `CommunicationEventDispatcher` (`DB::afterCommit` + non-blocking failure isolation)                                                   |
| Operational in-app events       | Implemented & verified | Full §50 catalog in `CommunicationEventCatalog` + `OperationalNotificationBridge` wired across Enquiry/Broker/OwnFleet/Partload/Admin |
| Template management (Internal)  | Implemented & verified | `CommunicationTemplateController` + `admin/communication-templates/index.tsx` (`en`/`hi`, tokens, preview, versioning, syntax guard)  |
| Owner communication settings    | Implemented & verified | `OwnerCommunicationSettingsController` + `owner/communication-settings/index.tsx` (company + branch overrides, credits, retry)        |
| Email / SMS / WhatsApp adapters | Implemented & verified | `EmailCommunicationProvider`, `HttpSmsCommunicationProvider`, `MetaWhatsAppCommunicationProvider`; env-safe fail-closed prod          |
| Credit ledger + reserve         | Implemented & verified | `CommunicationCreditService` (atomic reserve/consume/release + low-threshold alert)                                                   |
| Consent enforcement             | Implemented & verified | `CommunicationConsentService` checked at queue and job dispatch; `CommunicationConsentEnforcementTest`                                |
| Manual document share           | Implemented & verified | `DocumentCommunicationController`, `DocumentShareDialog`, mounted on all 11 operational document detail views                         |
| Communication history on views  | Implemented & verified | `DocumentCommunicationSummaryService` + `DocumentCommunicationHistory` across all 11 document views (confidential blocked)            |
| Admin delivery & usage ledger   | Implemented & verified | `CommunicationDeliveryController` + `admin/communication-deliveries/index.tsx` (status/usage/reconciliation)                          |
| Provider callbacks              | Implemented & verified | `CommunicationCallbackController` + HMAC/token verification + state machine (`CommunicationCallbackSecurityTest`)                     |
| Parallel focused testing        | Implemented            | `CertificationFocused` suite + `composer test:certification-focused`                                                                  |
