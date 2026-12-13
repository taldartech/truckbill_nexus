# Global Page UI/UX Improvement Register

**Assignment:** Complete page-by-page UI/UX and responsive design  
**Phase 11:** Not started  
**Push:** None

Shared design system, shell, form controls, registers, and dialogs were tightened first so later page work inherits one compact ERP language (Poppins, brand green/blue, no decorative gradients).

Status values: **In progress** · **Verified — No Changes Required** · **Improved** · **Pending**

| Screen                    | Route                             | UI Issues                                   | UX Issues             | Corrections                                      | Browser Verified   | Responsive Verified | Status   |
| ------------------------- | --------------------------------- | ------------------------------------------- | --------------------- | ------------------------------------------------ | ------------------ | ------------------- | -------- |
| Login                     | `/login`                          | Loose card padding; oversized heading stack | Long description      | Compact auth card, shorter copy                  | Yes (desktop)      | Pending             | Improved |
| Branch Dashboard          | `/operations`                     | Oversized KPI cards; decorative gradients   | Extra vertical space  | Compact MetricCard + section spacing             | Yes (desktop)      | Pending             | Improved |
| Owner home                | `/management`                     | Large metric grid gaps                      | Long intro            | Compact MetricCard + shorter copy                | Yes (desktop)      | Pending             | Improved |
| Owner company dashboard   | `/management/companies/{company}` | Large metric grid gaps                      | Same                  | Tighter grid                                     | Pending            | Pending             | Improved |
| Bilty register            | `/lorry-receipts`                 | Loose cells; rigid date min-width           | Filter wrap/overflow  | Inherited tighter table + fluid dates            | Yes (desktop)      | Pending             | Improved |
| All PageShell pages       | (shared)                          | Gradient pill header; large padding         | Title too large       | Left accent bar; denser padding                  | Partial            | Pending             | Improved |
| All FormSection           | (shared)                          | Gradient section headers                    | Extra chrome          | Muted header; shared component                   | Pending            | Pending             | Improved |
| All AppIndex registers    | (shared)                          | Loose table cells; 14rem date min-width     | Filter overflow       | Tighter cells; fluid dates                       | Partial            | Pending             | Improved |
| Dialogs                   | (shared)                          | Tall padding; possible viewport overflow    | —                     | `max-h` + denser padding                         | Yes (Enter Branch) | Pending             | Improved |
| Bilty create              | `/lorry-receipts/create`          | Gradient LRF section heads; large padding   | Full-page Back reload | Solid section heads; Inertia Back; denser LRF    | Yes (desktop)      | Pending             | Improved |
| Lorry Hire register       | `/broker/lorry-hires`             | Inherited register chrome                   | —                     | Inherited compact table/filters                  | Yes (desktop)      | Pending             | Improved |
| Partload Bilty register   | `/partload/bilties`               | Inherited register chrome                   | —                     | Inherited compact table/filters                  | Yes (desktop)      | Pending             | Improved |
| Day Book                  | `/accounting/vouchers`            | Inherited register chrome                   | —                     | Inherited compact table/filters                  | Yes (desktop)      | Pending             | Improved |
| Remaining product screens | —                                 | —                                           | —                     | Inherit shared system; page-level pass continues | Pending            | Pending             | Pending  |
