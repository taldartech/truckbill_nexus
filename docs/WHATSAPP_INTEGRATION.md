# WhatsApp Integration

TruckBill sends transactional documents and notifications through Meta's official WhatsApp Business Cloud API. All messages go out from one TruckBill number. The integration is off by default.

Meta details in this document were checked against the official documentation on 30 December 2026.

## Decision needed before customer messages go live

There are two kinds of message:

| Message                                                                           | Sender and recipient                             | Status                             |
| --------------------------------------------------------------------------------- | ------------------------------------------------ | ---------------------------------- |
| Alerts, subscription, payment and support messages                                | TruckBill to its own customer                    | Can go live once templates approve |
| Bilty, invoice and other documents, delivery confirmations, and payment reminders | TruckBill to the contacts of a transport company | Confirm with Meta first            |

The WhatsApp Business Solution Terms (section 4.1) do not allow a business to "distribute, sell, resell, or rent" the platform to third parties. Meta's partner documentation connects each client business through its own WhatsApp account. TruckBill sending on behalf of transport companies from one number may fall under this rule.

`WHATSAPP_CUSTOMER_MESSAGES_ENABLED` keeps the second kind off separately. Turn it on in production only after Meta, or a Meta partner, confirms this use in writing. If Meta does not allow it, each company will need its own number (Phase 5, Embedded Signup).

## Meta Business prerequisites

1. A Meta Business portfolio for TruckBill, with business verification completed.
2. A WhatsApp Business Account (WABA) in that portfolio.
3. A phone number that is not in use on the WhatsApp or WhatsApp Business app, and that can receive an SMS or call.
4. A display name that Meta has approved.
5. A payment method on the WhatsApp account. Meta charges for messages directly.

## Developer App

1. In [Meta for Developers](https://developers.facebook.com/apps/), create a **Business** app and link it to the TruckBill portfolio.
2. Add the **WhatsApp** product and connect the WABA.
3. Copy the **App Secret** from App settings > Basic.
4. Switch the app to **Live** before production use.

## Access token and permissions

Temporary tokens from the dashboard expire within a day. For production, use a system user token:

1. In Business settings > Users > System users, create a system user.
2. Assign it the app and the WhatsApp account.
3. Generate a token with `whatsapp_business_messaging` and `whatsapp_business_management`.

Store the token only in the server environment. To rotate it, generate a new token, update the environment, reload the configuration, press **Test connection**, then revoke the old token.

## Phone number

1. In WhatsApp Manager, add and verify the number, then register it for the Cloud API.
2. Copy the **Phone number ID** and **WhatsApp Business Account ID** from the API setup page. These are IDs, not the phone number itself.

## Environment

| Variable                             | Purpose                                                  |
| ------------------------------------ | -------------------------------------------------------- |
| `WHATSAPP_ENABLED`                   | Main switch. Default `false`                             |
| `WHATSAPP_CUSTOMER_MESSAGES_ENABLED` | Messages to companies' own contacts. Default `false`     |
| `WHATSAPP_GRAPH_VERSION`             | Leave empty to use the tested version, `v27.0`           |
| `WHATSAPP_ACCESS_TOKEN`              | System user token                                        |
| `WHATSAPP_BUSINESS_ACCOUNT_ID`       | WABA ID                                                  |
| `WHATSAPP_PHONE_NUMBER_ID`           | Sender's phone number ID                                 |
| `WHATSAPP_WEBHOOK_VERIFY_TOKEN`      | A long random value of your choice, also entered in Meta |
| `WHATSAPP_APP_SECRET`                | Used to verify webhook signatures                        |

Credentials are read only from the environment. They are not stored in the database or sent to the browser. WhatsApp credentials saved earlier under Communications > Providers are no longer used.

When `WHATSAPP_ENABLED` is `false`, all WhatsApp pages, buttons, routes and jobs are unavailable, and the webhook does not accept events.

## Webhook

- Callback URL: `https://<your-domain>/api/webhooks/whatsapp`
- Verify token: the value of `WHATSAPP_WEBHOOK_VERIFY_TOKEN`
- Fields to subscribe to: `messages`, `message_template_status_update`, `template_category_update`

Set these in the App Dashboard under WhatsApp > Configuration. The URL needs a valid HTTPS certificate, and `WHATSAPP_ENABLED` must be `true` while Meta verifies it.

Each event is checked against `X-Hub-Signature-256` using the raw request body and the App Secret. Duplicate events have no extra effect, and a late event never moves a message back to an earlier status.

Incoming messages are stored with the sender and text encrypted. There is no inbox, chatbot or reply feature. `STOP` opts a number out of every message from the TruckBill number, and `START` opts it back in.

## Templates

WhatsApp only allows approved templates outside a 24-hour reply window. TruckBill always uses templates, even inside that window.

1. Create each template in WhatsApp Manager > Message templates with category **Utility** and language **English (`en`)**.
2. Choose **named** variables and use the names below. Meta rejects a body that starts or ends with a variable.
3. For documents, add a **Document** header and upload a sample PDF without real customer data.
4. After approval, open Communications > WhatsApp Templates in the Internal Portal and press **Synchronize from Meta**.
5. Choose the template for each message.

Rules TruckBill applies:

- Only templates that are approved and in the Utility category can be used. If Meta pauses a template or changes its category, sending stops.
- Every template sent to a company's contacts must include `{{company_name}}`.
- Templates may leave out other variables, but may not use names that are not listed.
- To add Hindi or another language, create the template under the same name in that language, synchronize, and choose it. The send dialog then offers a language choice. Automatic messages use English.
- Do not add offers or promotional text. Meta would reclassify the template as Marketing and TruckBill would stop using it.

### Suggested texts

These are proposals. None of them has been submitted to Meta.

From TruckBill to its customers:

| Template                       | Suggested body                                                                                                                                    |
| ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| `welcome_message`              | Hello {{recipient_name}}, WhatsApp alerts from TruckBill are now on for {{company_name}}. Reply STOP to turn them off.                            |
| `trial_expiry_reminder`        | The TruckBill trial for {{company_name}} has {{days_left}} day(s) left and ends on {{ends_on}}. Log in to TruckBill to choose a plan.             |
| `subscription_activation`      | The TruckBill subscription for {{company_name}} is active until {{ends_on}}. You can view it in the Owner Panel.                                  |
| `subscription_expiry_reminder` | The TruckBill subscription for {{company_name}} is {{subscription_status}}. Relevant date: {{effective_on}}. Log in to TruckBill to renew.        |
| `subscription_invoice`         | Hello {{company_name}}, your TruckBill invoice {{invoice_number}} for {{amount}} is attached. _(document header)_                                 |
| `payment_confirmation`         | Hello {{company_name}}, we received your TruckBill payment {{payment_reference}} of {{amount}}. Thank you.                                        |
| `support_ticket_update`        | Support ticket {{ticket_number}} for {{company_name}} was updated: {{ticket_status}}. Log in to TruckBill to view it.                             |
| `vehicle_document_expiry`      | Reminder for {{company_name}}: vehicle {{vehicle_number}}, {{document_type}}, expiry date {{expiry_date}}. Please renew it on time.               |
| `driver_document_expiry`       | Reminder for {{company_name}}: driver {{driver_name}}, {{document_type}}, expiry date {{expiry_date}}. Please renew it on time.                   |
| `eway_bill_expiry`             | Reminder for {{company_name}}: E-Way Bill {{eway_bill_number}} for Bilty {{lr_number}} is valid until {{expiry_date}}. Please check the delivery. |
| `pending_pod_reminder`         | Reminder for {{company_name}}: the POD for Bilty {{lr_number}}, delivered on {{delivered_on}}, is still pending. Please record it in TruckBill.   |
| `maintenance_reminder`         | Reminder for {{company_name}}: vehicle {{vehicle_number}} needs {{schedule_title}}. Due: {{due_on}}. Please plan the service.                     |

To a transport company's contacts. The first seven need a document header:

| Template                       | Suggested body                                                                                                                                                                                                                                                        |
| ------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `bilty_document`               | Hello {{recipient_name}}, {{document_label}} from {{company_name}} is attached. Reply STOP to stop these messages.                                                                                                                                                    |
| `lorry_hire_document`          | Same body as `bilty_document`                                                                                                                                                                                                                                         |
| `challan_document`             | Same body as `bilty_document`                                                                                                                                                                                                                                         |
| `delivery_document`            | Same body as `bilty_document` (Memo/POD and Delivery Receipt)                                                                                                                                                                                                         |
| `transport_invoice`            | Same body as `bilty_document`                                                                                                                                                                                                                                         |
| `payment_voucher`              | Same body as `bilty_document`                                                                                                                                                                                                                                         |
| `payment_receipt`              | Same body as `bilty_document`                                                                                                                                                                                                                                         |
| `delivery_confirmation`        | Hello {{recipient_name}}, the consignment under Bilty {{lr_number}} has been delivered by {{company_name}}. Reply STOP to stop these messages.                                                                                                                        |
| `outstanding_payment_reminder` | Hello {{recipient_name}}, invoice {{invoice_number}} from {{company_name}} has {{amount}} outstanding. It was due on {{due_date}}. Please ignore this if you have already paid.                                                                                       |
| `quotation_request`            | Quotation request from {{company_name}} for enquiry {{enquiry_number}} from {{from_station}} to {{to_station}}. Vehicle: {{vehicle_type}}. Goods: {{goods_description}}. Weight: {{weight_mt}} MT. Loading: {{loading_date}}. Contact {{company_contact}} to respond. |
| `booking_details_request`      | Details needed by {{company_name}} for enquiry {{enquiry_number}}, route {{route}}: {{requested_details}}. Contact {{company_contact}} to share them.                                                                                                                 |

Before submitting, check that `WhatsAppMessagePurpose::variables()` still matches these names.

## Architecture

| Part                             | Responsibility                                                                   |
| -------------------------------- | -------------------------------------------------------------------------------- |
| `WhatsAppService`                | The only class that calls Meta: messages, media, templates and phone numbers     |
| `WhatsAppAccountResolver`        | Returns the TruckBill account. Customer accounts can be added here later         |
| `WhatsAppMessagePurpose`         | The list of messages, with their variables and events                            |
| `WhatsAppTemplateService`        | Template synchronization, mapping, eligibility and preview                       |
| `WhatsAppDeliveryGate`           | Decides whether a message may be sent. Runs when queued and again before sending |
| `WhatsAppDocumentService`        | Send via WhatsApp for documents                                                  |
| `WhatsAppNotificationService`    | Automatic messages                                                               |
| `WhatsAppReminderDispatcher`     | Daily reminders                                                                  |
| `WhatsAppCompanySettingsService` | The owner's settings                                                             |
| `WhatsAppWebhookProcessor`       | Delivery updates, incoming messages and template updates                         |

Messages use the existing communications queue, delivery records and attempts. Business actions such as creating a Bilty never wait for WhatsApp and never fail because of it.

### Status and retries

Queued > Accepted > Sent > Delivered > Read. Failed, cancelled and uncertain results are stored separately. Accepted means Meta took the request, not that it arrived.

- Rate limits and temporary Meta errors are retried up to three attempts in total, with increasing delays.
- Errors such as an invalid number or a rejected template are not retried.
- If the connection drops after the message was submitted, the result is **uncertain** and the message is not sent again. A later webhook can settle it.

### Checks before every send

The integration is on, the company allows this message, the sender is authorized and still has permission, the recipient has consented and not opted out, and the template is still approved. If any of these changed while the message was waiting, it is cancelled.

## Permissions and settings

| Permission                        | Allows                                                   | Default roles                        |
| --------------------------------- | -------------------------------------------------------- | ------------------------------------ |
| `communications.whatsapp.send`    | Sending documents, if the owner also authorized the user | Admin, Operator, No-Freight Operator |
| `communications.whatsapp.history` | WhatsApp history on documents in the branch              | All default customer roles           |
| `internal.whatsapp.manage`        | Internal Settings and Templates pages                    | Super Admin                          |
| `internal.whatsapp.history`       | Internal Message History                                 | Super Admin, Internal Admin          |
| `internal.whatsapp.usage`         | Internal Usage                                           | Super Admin, Internal Admin          |

The company owner manages Owner Panel > Configuration > WhatsApp: the alert number, automatic messages, available messages, authorized users, usage this month and history. Everything starts off.

Users in No-Freight roles can send a Bilty only without freight amounts. They cannot send invoices, Lorry Hire, payment vouchers or payment receipts.

## Documents

**Send via WhatsApp** appears on document and print pages. The dialog shows the recipient, number, PDF and message, and nothing is sent until the user confirms.

| Document                                | Modules                    | Possible recipients           |
| --------------------------------------- | -------------------------- | ----------------------------- |
| Bilty                                   | Broker, Partload, OwnFleet | Parties named on the Bilty    |
| Lorry Hire, Payment Voucher             | Where the document exists  | Transporter only              |
| Challan, Main Challan, Delivery Receipt | Partload                   | Parties named on the document |
| Memo/POD                                | Bilties with a Lorry Hire  | Parties named on the document |
| Invoice, Payment Receipt                | Broker, Partload, OwnFleet | Billing customer              |

- The PDF is the configured print template. It is uploaded privately to Meta and never placed on a public link.
- Numbers come from the party record. A different number cannot be typed in the dialog.
- The sender confirms consent the first time. It can be withdrawn on the party page.
- **Not available:** Account Statement and Trip Summary, because neither has a print template yet. Memo/POD without a Lorry Hire is also unavailable, because the existing print needs one.

## Notifications

| Message                               | When                                                                    | Recipient                             |
| ------------------------------------- | ----------------------------------------------------------------------- | ------------------------------------- |
| Vehicle document, maintenance         | With the existing in-app reminder                                       | Alert number                          |
| Trial, subscription, invoice, payment | With the existing subscription event                                    | Alert number                          |
| Support ticket                        | Support replies, resolves or closes the ticket                          | Alert number                          |
| Driver licence expiry                 | 15 days before expiry                                                   | Alert number                          |
| E-Way Bill expiry                     | Valid until today or tomorrow, and the Bilty is not delivered           | Alert number                          |
| Pending POD                           | 3 days after a broker delivery                                          | Alert number                          |
| Delivery confirmation                 | On delivery                                                             | Billing customer, otherwise consignor |
| Outstanding payment                   | After the invoice due date, or 30 days after the invoice if none is set | Billing customer                      |

- The four reminders for driver licence, E-Way Bill, pending POD and outstanding payment exist only on WhatsApp.
- `whatsapp:dispatch-reminders` runs daily at 10:00 Asia/Kolkata. Each record is reminded once.
- Pending POD and payment reminders ignore records that became due more than 7 days earlier, so switching them on does not message old records.
- Messages triggered before 09:00 company time wait until 09:00.
- Paid subscriptions have no reminder before expiry, because the reminder days have not been decided. Messages go out when the grace period, restriction or expiry starts.

## Usage

Every message stores the company, branch, category, template, recipient, sender, document, Meta message ID, status times and Meta's billable flag. The Internal Usage page groups these by company and date. TruckBill does not calculate prices.

Documents and notifications do not use communication credits. Enquiry messages keep their existing credit behaviour. Credits or paid allowances can later be added through the subscription catalogue using these records. Repeated webhook events never count twice.

## Testing without real messages

Automated tests use fake Meta responses and block any other outgoing request:

```bash
php artisan test --parallel tests/Feature/WhatsApp
```

To test with Meta's sandbox, use the test number from the app's API setup page and add your own phone as an allowed recipient. Point the webhook to an HTTPS tunnel, set the variables in your local `.env`, and use a company whose contacts have only your own number.

Demo seeders never send messages, and WhatsApp stays off for demo companies. Demo party numbers are invented and could belong to real people, so do not enable live credentials on a database with demo data.

## Production deployment

1. Deploy with `WHATSAPP_ENABLED=false`.
2. Run `php artisan migrate --force`.
3. Run `php artisan db:seed --class=RbacSeeder --force` and `php artisan db:seed --class=CommunicationFoundationSeeder --force`.
4. Run `php artisan rbac:upgrade-default-roles` to preview role changes, then again with `--apply`.
5. Set the environment variables. Keep `WHATSAPP_CUSTOMER_MESSAGES_ENABLED=false`.
6. Set `WHATSAPP_ENABLED=true`, then run `php artisan config:cache`, `php artisan route:cache` and `php artisan queue:restart`.
7. Confirm the queue worker and the scheduler are running.
8. Set up the webhook in Meta.
9. In the Internal Portal, press **Test connection**, synchronize templates and choose one for each message.
10. With approval, send one message to a designated test number and confirm it reaches **Delivered**.
11. Turn on customer messages only after the Meta confirmation described above.

To stop all WhatsApp activity, set `WHATSAPP_ENABLED=false`, then run `php artisan config:cache` and `php artisan queue:restart`. Waiting messages are not sent.

Keep `APP_KEY` unchanged. Opt-outs are matched with a hash based on it, so changing it would lose them.

## Troubleshooting

| Problem                                     | Check                                                                                                    |
| ------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| WhatsApp pages return 404                   | `WHATSAPP_ENABLED`, then rebuild the config and route caches                                             |
| Test connection fails with an access error  | Token expired or revoked, or a missing permission or asset assignment                                    |
| Phone number does not belong to the account | `WHATSAPP_PHONE_NUMBER_ID` and `WHATSAPP_BUSINESS_ACCOUNT_ID` are from different accounts                |
| Meta cannot verify the webhook              | Verify token, HTTPS certificate, and that the integration is enabled                                     |
| Webhook returns 401                         | `WHATSAPP_APP_SECRET` belongs to a different app, or a proxy changes the request body                    |
| Messages stay at Accepted                   | The `messages` webhook field is not subscribed, or the app is not Live                                   |
| Messages stay at Queued                     | The queue worker is not running, or the message is waiting until 09:00                                   |
| Send button is missing                      | Customer messages switch, owner settings, authorized users, role permission and document type            |
| A template cannot be chosen                 | It is not approved, not Utility, has an unknown variable, or lacks `company_name` or the document header |
| Automatic message did not go out            | It is not switched on, consent is missing, or the template is unavailable. The log shows the reason      |
| Result is uncertain                         | Ask the recipient before sending again. The message may have arrived                                     |

## Later phases

Not built: credits and paid add-ons (Phase 4), and customer-owned numbers with Embedded Signup (Phase 5).
