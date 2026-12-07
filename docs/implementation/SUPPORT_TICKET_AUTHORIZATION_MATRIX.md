# Support Ticket Authorization Matrix

| Capability                  | Owner                  | Branch (own)           | Branch (broader) | Support Executive | Support Manager | Super Admin |
| --------------------------- | ---------------------- | ---------------------- | ---------------- | ----------------- | --------------- | ----------- |
| Raise ticket                | Yes                    | Yes                    | Yes              | On behalf         | On behalf       | On behalf   |
| View own tickets            | Yes                    | Yes                    | Yes              | Queue             | Queue           | Queue       |
| View company/branch tickets | Owner scope            | Permission             | Permission       | Internal queue    | Internal queue  | All         |
| Reply (customer-visible)    | Own tickets            | Own tickets            | Authorized       | Yes               | Yes             | Yes         |
| Internal note               | No                     | No                     | No               | Yes               | Yes             | Yes         |
| Assign / reassign           | No                     | No                     | No               | Limited           | Yes             | Yes         |
| Resolve / close / reopen    | Customer reopen policy | Customer reopen policy | —                | Yes               | Yes             | Yes         |
| Configure categories / SLA  | No                     | No                     | No               | No                | Yes             | Yes         |
| Reports / export            | No                     | No                     | No               | View              | View/export     | All         |

Tenant isolation: every ticket, message, and attachment operation validates user, owner/company/branch, and ticket ownership. Knowing a ticket number alone does not grant access.
