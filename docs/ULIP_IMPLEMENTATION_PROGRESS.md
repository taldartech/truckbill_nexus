# ULIP Implementation Progress

**Updated:** 2026-12-17 (foundation hardening / pre-handover)

| Phase | Description                                         | Status                                           |
| ----- | --------------------------------------------------- | ------------------------------------------------ |
| 1     | Architecture, catalogue design, migrations, config  | Complete (foundation)                            |
| 2     | Authentication, Redis token management, HTTP client | Complete + hardened                              |
| 3     | Registry, adapter contracts, gateway                | Complete + dispatch lifecycle hardened           |
| 4     | Permissions, purpose, quotas, audit                 | Complete + fail-closed purpose / ACL / retention |
| 5     | Internal Admin ULIP UI                              | Complete; browser re-verified                    |
| 6     | MCA_03 / MCA_04 / MCA_05 + MCA Search               | Complete (mock + admin UI)                       |
| 7     | CRM CIN + lead workflows (prod gated)               | Complete (config-gated prod)                     |
| 8     | Security review, automated + browser verification   | Hardening Complete (mock); live Pending          |
| 9     | Developer handover + certification evidence         | Mock handover Ready; live cert Pending           |

## Blockers

| ID           | Blocker                                                                                    | Impact                                                                     |
| ------------ | ------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------- |
| ULIP-CRED    | Staging/production credentials + India egress IP whitelist not available in this workspace | Live staging verification Pending; mock transport used for automated tests |
| ULIP-PURPOSE | Production MCA CRM use-case / NDA evidence not attached in-repo                            | Production CRM actions remain config-gated off                             |

## Hardening corrections (this batch)

| Issue                                  | Severity | Root cause                                | Fix                                      |
| -------------------------------------- | -------- | ----------------------------------------- | ---------------------------------------- |
| Dispatch flag only after HTTP response | Critical | `$wasDispatched` set post-response        | Mark initiation pre-transport; uncertain |
| Daily usage `firstOrNew` RMW           | High     | Concurrent insert / lost increments       | PostgreSQL upsert                        |
| Unlimited scopes skipped Redis incr    | High     | Mid-period limits reset remaining         | Always incr + durable seed               |
| Empty purposes fell back to all        | Critical | Allow-all fallback                        | Fail closed                              |
| Auth lock 15s vs 30s HTTP timeout      | High     | Fixed short lock                          | Lock ≥ connect+request+buffer            |
| Retention config-only                  | Medium   | No scheduled enforcement                  | `ulip:archive-audit-logs` daily          |
| Coarse MCA-only permission check       | High     | Category permission ignored API deny rows | API-specific ACL                         |

## Commit log

| Milestone                               | SHA                                    |
| --------------------------------------- | -------------------------------------- |
| Domain foundation (prior)               | c8eb6ef0, b1f9d43c, 7756663d, cad079e8 |
| Admin UI + MCA search                   | 930ab963                               |
| Tests + handover docs                   | 3376109c                               |
| CRM CIN + MCA integration               | 31bbbc04                               |
| Security/test report + browser evidence | 9a6f7da9                               |
| Prior mock certification hash           | 0e177063                               |
| Dispatch lifecycle fix                  | 6fe449e2                               |
| Usage/quota concurrency + mid-period    | d50c0391                               |
| Purpose + API-specific ACL              | 2c0e10d3                               |
| Token lock + auth audit                 | 3e8969f3                               |
| Transport / env isolation               | 01a8628e                               |
| Audit retention controls                | a66dfc9d                               |
| Hardening regression tests              | 81201b28                               |
| PHPStan cleanups on hardened paths      | 75d0d236                               |
| Handover docs + browser screenshots     | 57f0c96b                               |
