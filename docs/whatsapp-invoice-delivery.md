# MSG91 invoice delivery release notes

SalonOS keeps its existing invoice PDF generator and storage. A completed bill receives one random 256-bit invoice token. The SHA-256 digest is used for lookup and the token is stored encrypted so billing screens, notification retries and manual resends can reproduce the same URL. The public route checks the digest, expiry and revocation state; it streams the saved PDF and does not expose a storage path.

The MSG91 job is created only after the billing transaction commits, the PDF exists, the secure URL has been issued, and the customer's invoice WhatsApp opt-in is active. A unique automatic notification key prevents duplicate automatic jobs. The worker does not automatically resubmit ambiguous provider outcomes. Manual resend is admin-only, requires confirmation and a reason, and creates a separate notification and audit event.

## Provider configuration

The production provider is configured as MSG91, but URL-based invoice sends stay blocked until MSG91 approves the modified template and confirms the account-specific send payload. Configure these values through the approved secret manager:

- `MSG91_AUTH_KEY`
- `WHATSAPP_BILLING_PROVIDER=msg91`
- `MSG91_WHATSAPP_API_URL` (configurable; retain the account-generated URL until MSG91 confirms otherwise)
- `MSG91_WHATSAPP_INVOICE_TEMPLATE=salon_billing_booking`
- `MSG91_WHATSAPP_INVOICE_TEMPLATE_ID=635594` (account metadata; send selects by name)
- `MSG91_WHATSAPP_INVOICE_LANGUAGE=en`
- `MSG91_WHATSAPP_INVOICE_NAMESPACE=9e4f0796_3b7e_48fb_82a7_fea43b258eac`
- `MSG91_WHATSAPP_INVOICE_URL_PREFIX=https://5star.sushako.in/invoices/`
- `MSG91_WHATSAPP_INVOICE_URL_BUTTON_APPROVED=false` until approval and payload confirmation

The account's approved English UTILITY template has five positional body variables, in this order: customer name, invoice number, invoice date, total amount, and payment status. It currently has a fixed booking URL in the body and no URL button. SalonOS preserves the five mappings and never puts the invoice link in a body variable.

The official MSG91 edit-template API documents URL buttons, but its edit request failed for this account with `Template not found, sync the template first and then try editing it again`. The template remained approved and unchanged after that response. Sync the existing template in the MSG91 account before retrying the documented edit. Do not create a duplicate template. The proposed button uses the existing invoice route and a dynamic 64-character token; it must be submitted for approval. MSG91 must also provide an account-generated send cURL showing the exact button component fields. Until both approval and payload confirmation are available, the application hard-blocks the send and does not submit an invoice-less message.

MSG91's published send API lists `control.msg91.com`; the existing account-generated cURL uses `api.msg91.com`. Keep the send endpoint configurable and use the account-generated value until MSG91 confirms the account's supported host. The logs endpoint remains independently configurable.

## Delivery reconciliation

No webhook is configured. The app uses MSG91's documented WhatsApp logs endpoint (`/api/v5/report/logs/wa`) every 15 minutes, matches request IDs, and advances delivery status monotonically. This endpoint supports a maximum three-day query window, so the scheduler and worker must remain available. Provider acceptance is recorded as `accepted`, never as `delivered`.

## Queue and deployment

The app uses the existing MySQL `jobs` and `failed_jobs` tables and Supervisor queue and scheduler processes. The consent migration is additive: it adds audited consent fields and an event table, preserves active legacy opt-ins without fabricating consent dates, and records the import time as migration provenance. Run only reviewed release migrations; do not run unrelated pending migrations.
