# MSG91 invoice delivery release notes

SalonOS keeps its existing invoice PDF generator and storage. A completed bill receives one random 256-bit invoice token. The SHA-256 digest is used for lookup and the token is stored encrypted so billing screens, notification retries and manual resends can reproduce the same URL. The public route checks the digest, expiry and revocation state; it streams the saved PDF and does not expose a storage path.

The MSG91 job is created only after the billing transaction commits, the PDF exists, the secure URL has been issued, and the customer's invoice WhatsApp opt-in is active. A unique automatic notification key prevents duplicate automatic jobs. The worker does not automatically resubmit ambiguous provider outcomes. Manual resend is admin-only, requires confirmation and a reason, and creates a separate notification and audit event.

## Provider configuration

Set `WHATSAPP_BILLING_PROVIDER=msg91` only after the project owner verifies and provisions all settings through the approved secret manager:

- `MSG91_AUTH_KEY`
- `MSG91_WHATSAPP_NUMBER`
- `MSG91_WHATSAPP_INVOICE_TEMPLATE`
- `MSG91_WHATSAPP_INVOICE_TEMPLATE_ID` (verified account metadata; MSG91's outbound send endpoint selects by template name)
- `MSG91_WHATSAPP_INVOICE_LANGUAGE`
- `MSG91_WHATSAPP_INVOICE_NAMESPACE` when required by that template
- `MSG91_WHATSAPP_INVOICE_URL_PREFIX`

The current sender supports a template with four body variables (customer name, invoice number, invoice date, total amount) and a URL button. The button's approved fixed prefix must exactly match `MSG91_WHATSAPP_INVOICE_URL_PREFIX`; the sender supplies the secure 64-character token as the dynamic URL value. MSG91 documents this as `button_1` with `subtype: url`, `type: text`, and the dynamic value. The displayed invoice URL and composed button destination must be identical.

Reuse the existing approved account template if its approved components can carry this URL and its variables map correctly. Before enabling the provider, inspect the template in MSG91 and verify its exact name, ID, approval status, language, category, namespace, body variables, and URL component. Do not repurpose an unrelated variable or assume a body variable supports a link. No template is created or modified automatically by SalonOS. If the existing approved template cannot carry the secure URL, stop invoice sends and ask the owner to approve the smallest compatible template change.

## Delivery reconciliation

No webhook is configured. The app uses MSG91's documented WhatsApp logs endpoint (`/api/v5/report/logs/wa`) every 15 minutes, matches request IDs, and advances delivery status monotonically. This endpoint supports a maximum three-day query window, so the scheduler and worker must remain available. Provider acceptance is recorded as `accepted`, never as `delivered`.

## Queue and deployment

The app uses the existing MySQL `jobs` and `failed_jobs` tables and a Supervisor `queue:work database` process. The release migration is additive: one encrypted token column and two notification/event tables. Do not run unrelated pending migrations as part of this release. Run the WhatsApp migrations explicitly after reviewing production migration status and before recreating the app image.
