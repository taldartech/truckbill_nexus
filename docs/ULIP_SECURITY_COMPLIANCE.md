# ULIP Security & SOP Compliance

**Date:** 2026-12-17  
**Scope:** Foundation + MCA (Internal Team only)  
**Hardening baseline:** post-`0e177063` (dispatch / quota / purpose / transport / retention)

## Controls implemented

| Control                    | Implementation                                                                                                |
| -------------------------- | ------------------------------------------------------------------------------------------------------------- |
| Login-based consumption    | Internal Team session + RBAC `internal.ulip.*`                                                                |
| No Owner/Branch MCA access | Gateway + controller authorization; Feature tests reject customer/branch actors                               |
| Purpose restriction        | Fail-closed: missing/empty/unknown denied; exact purpose IDs; staging purposes blocked in production          |
| API-specific ACL           | `ulip_api_permissions` global/company/user `is_allowed` cannot be overridden by broad MCA category permission |
| No direct upstream URLs    | Registry paths only; HTTPS host allowlist; redirects disabled                                                 |
| Secrets                    | Env/deployment secrets; settings UI exposes “configured” booleans only                                        |
| Tokens                     | Redis only; never logged; never returned to Inertia; lock outlives HTTP timeout                               |
| Quota                      | Always-increment Redis usage; atomic PG upserts; zero means deny; unset unlimited but still tracked           |
| Dispatch counting          | Marked at dispatch initiation; uncertain timeouts retained; local rejects not counted                         |
| Audit retention            | Config clamps ≥ 365 days; scheduled `ulip:archive-audit-logs`; purge refuses in-window rows                   |
| Raw response storage       | Not persisted by default                                                                                      |
| Sensitive MCA fields       | MCA_05 permitted fields exclude father name / DOB by default                                                  |
| Environment isolation      | Separate env label, Redis prefix, production enable gate; production rejects `ULIP_FORCE_MOCK` outside tests  |
| Mock isolation             | Live transport refuses mock env; production cannot use mock as genuine verification                           |

## ULIP SOP checklist

| SOP item                                      | Status                                              |
| --------------------------------------------- | --------------------------------------------------- |
| Register / NDA / use-case on goulip.in        | External process (operator)                         |
| India data-centre + fixed public IP whitelist | **Blocked** — infra (ULIP-CRED)                     |
| Login-based user app                          | Satisfied for Internal Admin                        |
| Transaction logs ≥ 1 year                     | Schema + clamped config + scheduled archive command |
| Annual security audit / VAPT                  | **Not claimed** — Pending                           |
| Staging test report to ULIP                   | Pending live credentials                            |
| Production enable after demo                  | Pending authorization                               |

## Security review notes (implementation)

- Controllers must not call `UlipTransport` directly (gateway only) — enforced by design.
- SSRF: no user-supplied URLs; host allowlist from `ULIP_BASE_URL` / `ULIP_LOGIN_URL` / `ULIP_ALLOWED_HOSTS`.
- IDOR: lead verify/apply uses CRM authorization + lead id server-side.
- Do not weaken CSRF for ULIP routes.
- Mock transport only in testing/`ULIP_FORCE_MOCK` — production still requires `ULIP_PRODUCTION_ENABLED`.
- Logging failure before dispatch refuses unaudited provider activity.

## Residual risks

1. Live staging/production not exercised in this workspace.
2. Log hard-purge must only run with `--purge-archived` after retention floor.
3. Future external consumers must receive platform credentials, not ULIP credentials.
4. Staging hostname discrepancy remains unresolved pending ULIP evidence.
