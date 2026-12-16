# ULIP MCA CRM Integration

Internal MCA company search can create or open CRM leads when:

- Actor has `internal.ulip.mca.execute` and `internal.crm.create`
- `ULIP_MCA_CRM_PURPOSE_ENABLED=true` when `ULIP_ENVIRONMENT=production` (mock/staging unaffected)

## Lead fields

- `crm_leads.cin` (nullable, partial unique among non-deleted rows)
- `LeadSource::UlipMca` with `source_channel` `ULIP-MCA`

## Admin flows

1. **MCA Search** — `POST /admin/ulip/mca/company` then **Add to lead** when verification succeeds.
2. **Lead show** — Verify CIN (MCA_03) and apply selected fields (`company_name`, `city`, `state`, `cin`).

Director DOB / father name are never copied into CRM.

## Mock identifiers (tests)

- CIN `U01100AP2018PTC107442`
- DIN `09597232`
