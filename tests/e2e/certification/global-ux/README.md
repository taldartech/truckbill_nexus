# Global UX certification (Playwright)

Reusable responsive layout certification for branch operational surfaces.

## Prerequisites

```bash
npx playwright install chromium
# Demo workspace + broker journey fixture:
E2E_REQUIRE_DEMO=1 E2E_USER_PASSWORD="$LOCAL_DEMO_PASSWORD" npm run test:e2e:global-ux:inventory
E2E_REQUIRE_DEMO=1 E2E_USER_PASSWORD="$LOCAL_DEMO_PASSWORD" npm run test:e2e:global-ux
```

## Layout

| Path                                            | Purpose                                                      |
| ----------------------------------------------- | ------------------------------------------------------------ |
| `viewports.ts`                                  | Full PO matrix + route-sweep subset                          |
| `layout-assertions.ts`                          | Shared overflow, nav, table, Quick Add checks                |
| `evidence.ts`                                   | Screenshots under `storage/app/e2e/global-ux-certification/` |
| `results-writer.ts`                             | Machine-readable JSON in `.../results/latest.json`           |
| `route-inventory.json`                          | Generated GET route inventory                                |
| `product-screen-inventory.json`                 | **215** product screen ledger with per-screen review status  |
| `scripts/generate-product-screen-inventory.mjs` | Regenerate ledger after page/route changes                   |
| `global-ux-high-frequency.spec.ts`              | Full matrix on dashboard, bilty, challan, invoice, masters   |
| `global-ux-route-sweep.spec.ts`                 | Representative viewports on branch-static GET routes         |
| `global-ux-panel-sweep.spec.ts`                 | Admin-static routes + owner panel leaves (demo login)        |
| `certify-route.ts`                              | Shared layout certification helper                           |
| `screen-inventory-summary.json`                 | Machine-readable page / route counts                         |

Evidence paths: `storage/app/e2e/global-ux-certification/{module}/{screen}/{viewport}/layout.png`
