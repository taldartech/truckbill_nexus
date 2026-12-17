# ULIP MCA Integration

Implemented APIs: **MCA_03** (company), **MCA_04** (directors by CIN), **MCA_05** (director by DIN).

## Internal MCA Search

- **Company Search** — CIN → MCA_03. Then optional **Fetch Directors** (MCA_04) and **Add to Lead / Open Existing**.
- **Director Search** — DIN → MCA_05.

Authorization: Super Admin and Internal Team users with MCA search/execute permissions. No Company Owner / Branch User access.

## CRM

- Optional CIN on leads; duplicate CIN prevention.
- Manual review before save; selective field application.
- Lead source `ulip_mca` / channel `ULIP-MCA`.
- Production lead actions blocked until `ULIP_MCA_CRM_PURPOSE_ENABLED=true`.

Do not permanently store director personal identifiers beyond permitted display fields, or complete MCA financial records.
