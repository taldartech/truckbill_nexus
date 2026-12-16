# ULIP Security & SOP Compliance

**Date:** 2026-12-17  
**Scope:** Foundation + MCA (Internal Team only)

## Controls implemented

| Control                    | Implementation                                                                                              |
| -------------------------- | ----------------------------------------------------------------------------------------------------------- |
| Login-based consumption    | Internal Team session + RBAC `internal.ulip.*`                                                              |
| No Owner/Branch MCA access | Gateway + controller authorization; Feature tests reject customer/branch actors                             |
| Purpose restriction        | `UlipExecutionContext.purpose` + config purpose catalogue; CRM prod gated by `ULIP_MCA_CRM_PURPOSE_ENABLED` |
| No direct upstream URLs    | Registry paths only; adapters cannot invent hosts                                                           |
| Secrets                    | Env/deployment secrets; settings UI exposes “configured” booleans only                                      |
| Tokens                     | Redis only; never logged; never returned to Inertia                                                         |
| Quota                      | Atomic reservation; zero means deny; unset means no business quota at that scope                            |
| Dispatch counting          | Dispatched attempts counted; local rejects not counted; auth tracked separately                             |
| Audit retention            | `ulip_api_requests` metadata; config clamps retention ≥ 365 days                                            |
| Raw response storage       | Not persisted by default                                                                                    |
| Sensitive MCA fields       | MCA_05 permitted fields exclude father name / DOB by default                                                |
| Environment isolation      | Separate env label, Redis prefix, production enable gate                                                    |

## ULIP SOP checklist

| SOP item                                      | Status                                                        |
| --------------------------------------------- | ------------------------------------------------------------- |
| Register / NDA / use-case on goulip.in        | External process (operator)                                   |
| India data-centre + fixed public IP whitelist | **Blocked** — infra (ULIP-CRED)                               |
| Login-based user app                          | Satisfied for Internal Admin                                  |
| Transaction logs ≥ 1 year                     | Schema + retention policy; archival job still operational TBD |
| Annual security audit / VAPT                  | **Not claimed** — Pending                                     |
| Staging test report to ULIP                   | Pending live credentials                                      |
| Production enable after demo                  | Pending authorization                                         |

## Security review notes (implementation)

- Controllers must not call `UlipTransport` directly (gateway only) — enforced by design.
- SSRF: no user-supplied URLs.
- IDOR: lead verify/apply uses CRM authorization + lead id server-side.
- Do not weaken CSRF for ULIP routes.
- Mock transport only in testing/`ULIP_FORCE_MOCK` — production still requires `ULIP_PRODUCTION_ENABLED`.

## Residual risks

1. Live staging/production not exercised in this workspace.
2. Log archival/purge automation below 365 days must never be configured.
3. Future external consumers must receive platform credentials, not ULIP credentials.
