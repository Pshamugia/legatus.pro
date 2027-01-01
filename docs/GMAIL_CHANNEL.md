# Gmail customer conversations

## Status and boundaries

Opt-in Gmail channel using Google's Gmail MCP server, delegated OAuth, the existing ConversationEngine and tenant Inbox. This is **not** SMTP order-notification mail. External setup evidence and remaining live acceptance checks are recorded below.

Operator evidence on January 1, 2027 confirms a connected test mailbox and a successful read-only `search_threads` diagnostic (HTTP 200, `resultType: complete`) after adding the required MCP HTTP headers. The previous HTTP 400 / JSON-RPC -32020 was reproduced as `HeaderMismatch`. Every runtime call now mirrors its protocol version, method and tool name into `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name`, including approval replays. This does not yet verify scheduled sync or actual email replies. Deploy this fix and inspect Gmail settings before testing real incoming mail; do not disconnect the mailbox or automatically replay uncertain sends.

- One dedicated Gmail/Google Workspace mailbox per business; the same Google identity cannot connect to two tenants.
- Only mail received after connection is eligible. Subject and body enter the same verified business/catalog runtime as other channels. Mail content cannot select a recipient, API endpoint, or MCP tool.
- Responses use Google's `reply` tool against the original message ID, with only the verified sender as recipient, never reply-all. Group messages, attachments, mailing lists, automated mail, non-DMARC-authenticated mail, and more than ten daily thread replies are routed to manual review. This initial release processes text-only individual correspondence.
- Native Gmail sent messages are imported as human replies and keep that thread paused until explicitly resumed. Legatus-generated message IDs are excluded from this detection. A fresh thread check after model generation and before submission suppresses stale responses. Already in-flight network sends cannot be recalled.
- Inbox displays imported conversation history and a delivery summary. For this release operators reply **in Gmail**, using the original-thread link; the Legatus composer does not send Gmail mail.
- Queue replay and repeated polling cannot automatically duplicate a confirmed or uncertain reply. An ambiguous send is shown in Gmail settings and must be checked in the real mailbox, not blindly retried.
- Gmail polling runs once a minute through `legatus:sync-gmail`, one paginated batch per mailbox. Unchanged latest message IDs skip full thread reads. This is polling, not instant push delivery. Google quotas, worker backlog and permissions affect latency.
- Google permissions are not silently accepted. Server-returned approval forms appear under Gmail settings. The owner/admin can choose only options actually offered by Google. If Google offers and the owner chooses a persistent approval, matching future calls may run automatically; otherwise further approval may be needed. A policy block is never bypassed through another protocol.
- Tokens, pending Google arguments, approval state and unsent mail are encrypted at rest and excluded from queue payloads and provider exception logs. Conversation text uses existing privacy redaction and tenant authorization. Inactive conversation history and calls are cleaned after thirty days, including dependent leads and AI traces; a minimal human-takeover marker survives history cleanup so AI never silently resumes. Disconnect removes imported history and takeover markers. Google-side/provider retention must also be reviewed before public launch.

## Google setup (platform operator, not every business)

1. Create/select the Legatus Google Cloud project. Enable **Gmail API** and **Gmail MCP API**.
2. Configure Google Auth Platform branding, authorized `legatus.pro` domain, support contact, privacy policy, audience and test users. Legatus is a multi-business external application, not a personal-only OAuth application.
3. Create a **Web application** OAuth client with **Use this client for an AI-powered agent** enabled. Add the exact HTTPS callback `https://legatus.pro/auth/gmail/callback` (adjust only if the actual deployment host differs).
4. Request `openid`, `email`, `gmail.readonly` and `gmail.send`. Do not request full mailbox deletion or settings access. Restricted-scope verification/security assessment requirements must be completed for public release where applicable.
5. Privately configure these server environment variables. Never paste actual secrets into chat or commit them:

```dotenv
GMAIL_ENABLED=true
GMAIL_CLIENT_ID=your-google-oauth-client-id
GMAIL_CLIENT_SECRET=your-google-oauth-client-secret
GMAIL_REDIRECT_URI=https://legatus.pro/auth/gmail/callback
```

6. Deploy the Gmail migration, clear/cache configuration, restart workers, and verify that the existing scheduler and `channels` queue run.
7. In business setup open **Gmail customer email → Connect Gmail**. Use a dedicated business mailbox, consent to read/send/offline access, then inspect **Gmail settings and approvals** for any Google permission prompts.

No `.env` file is changed by this implementation. Without platform configuration the UI explicitly says setup is pending and automation stays off.

## Launch acceptance (not yet performed)

Use consenting test accounts and a non-production customer mailbox. Verify OAuth callback and token refresh; one incoming text-only customer message; the correct verified tenant answer in the exact Gmail thread; exactly one send; the same history in Inbox; native human reply followed by a customer message with no AI response; pause during generation; automatic/list mail; cancelled Google consent; connection removal; and an approval-required action where denying does not send. Check real reply tool results and RAW email headers, not only local fixtures. Test mobile/desktop UI with a real browser. Only then enable public access.

The Google Cloud project, OAuth verification, permissions, live MCP response compatibility, actual message delivery, Google-side/provider data handling, and browser acceptance remain external release gates.

## Local release commands

These commands stage only the Gmail implementation; unrelated font files are excluded. The final handoff records the resulting SHA. Do not repeat the commit when it already exists.

```powershell
git add -- app/Services/GmailClient.php tests/Feature/GmailChannelTest.php docs/GMAIL_CHANNEL.md
git commit -m "Fix Gmail MCP request headers and cover approval replays"
git push origin main
git rev-parse --short HEAD
```

## Official references checked January 1, 2027

- https://developers.google.com/workspace/gmail/api/guides/configure-mcp-server
- https://developers.google.com/workspace/gmail/api/reference/mcp/tools_list/reply
- https://developers.google.com/workspace/guides/mcp-elicitation
- https://developers.google.com/workspace/gmail/api/auth/scopes
- https://developers.google.com/workspace/gmail/release-notes

Google announces the MCP/CLI requirement for external AI access from February 1, 2027. This implementation uses MCP already; it does not implement a REST-mail fallback to bypass Google approvals.
