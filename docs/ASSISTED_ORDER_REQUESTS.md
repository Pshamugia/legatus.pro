# Assisted order requests

This is a customer-confirmed request for **manual processing**, not a website order, reservation, payment, or delivery promise. It does not mutate a connected storefront. Existing order tracking still uses the established operator route.

## Activation

Deploy the migration before enabling the feature:

```bash
php artisan migrate --force
php artisan optimize:clear
php artisan queue:restart
```

In **Settings**, enable **Assisted order requests** and enter **Order request recipient**. The setting is tenant-scoped, disabled by default, and recipient selection never comes from the language model or customer. Existing owner/admin settings authorization applies.

For an administrator using the terminal, use an exact agent ID or slug:

```bash
php artisan legatus:order-intake AGENT_ID --enable --email=orders@example.com
```

Alternatively, `--use-owner-email` selects the business's registered owner email only when there is exactly one owner. No credentials or `.env` changes are needed. `--disable` stops new intake but does not discard already confirmed queued requests.

## Workflow and boundaries

- A new buying intention receives the verified product page first. Checkout difficulties or an explicit request for order assistance enter intake.
- Candidates come only from that conversation's server-recorded tenant catalog products; no model-supplied price, URL, recipient, or foreign product can create a request.
- Contact values must be literal spans of the current customer message. They can arrive in multiple turns. Draft contact data is encrypted at rest. Extracted names and addresses are removed from the stored customer message; existing email/phone redaction remains intact.
- The customer sees products, quantities, subtotal, and an explicit statement that delivery, payment terms and final total require operator verification. A numbered summary revision binds the next confirmation to the current request.
- A separate semantic confirmation with a verbatim current-message evidence span, a persisted preceding summary, unchanged contact/product/price snapshot, unexpired draft, and AI-owned conversation is required before queueing.
- No public comment intake, autonomous order placement, inventory decrement, payment collection, or invented public profile URL. The email includes the actual channel-scoped identifier, customer display name, request/confirmation message IDs, and tenant-authorized Inbox link.
- The conversation becomes human-owned on submission. A replay cannot create a second request or email.

## Delivery and recovery

The existing `channels` queue sends the email. The scheduler runs `legatus:order-intake --dispatch` every minute to recover queued rows and expire sensitive data.

Statuses: `draft`, `awaiting_confirmation`, `queued`, `sending`, `sent`, `unknown`, `cancelled`, `expired`. `sent` means the configured mail transport accepted the send, not that the recipient opened or received the email.

An SMTP exception may occur after acceptance. Such a row becomes `unknown` and is **not automatically retried**. A worker crash left in `sending` becomes `unknown` after ten minutes. The original confirmed request remains visible in Inbox for manual processing and checking the business mailbox. Do not blindly resend uncertain deliveries.

Draft payloads expire after 24 hours. Confirmed payloads expire after 90 days. Cancellation clears an unsent payload immediately. Encrypted payloads never enter queue serialization, provider telemetry, public history, or error logs.

## Verification

`php artisan test --filter=AssistedOrderTest` covers confirmation, literal contact validation, separate turns, revised pricing/contact data, cancellation, unavailable stock, public comments, tenant isolation, engine replay, email contents/deduplication, uncertain delivery, configuration, and expiry.

Production acceptance additionally requires a consenting test customer, a configured real recipient, one confirmed request appearing in Inbox, and exactly one real email containing the correct products/contact/source. Local mocks do not prove live model interpretation, email delivery, or production behavior.
