# Enquiry Quotation Request Page

**Status:** Implemented (local)

## Change

Replaced the nested-scroll **Request Quotations** modal with a dedicated full-page Inertia screen.

## Route

`GET /enquiries/{enquiry}/request-quotations`  
Named: `branch.enquiries.quotation-requests.create`  
Controller: `EnquiryController::createQuotationRequest`

Page: `resources/js/pages/branch/enquiries/request-quotations.tsx`

## Behaviour

- Single page-level vertical scroll (no nested scroll panels).
- Transporter search remains server-side (`branch.enquiries.transporters`).
- Channel selection, eligibility, credit summary, and message preview reuse existing communication infrastructure.
- Submit redirects to Enquiry Detail with queued count success message (not “delivered”).
- Enquiry show **Request Quotations** action navigates to the dedicated page.

## Tests

`tests/Feature/Branch/EnquiryQuotationRequestPageTest.php` — authorized page open; outsider forbidden.
