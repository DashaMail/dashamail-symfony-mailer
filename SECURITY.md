# Security policy

Please report suspected vulnerabilities privately to [support@dashamail.ru](mailto:support@dashamail.ru). Include the package version, a minimal reproduction and the affected API operation or transport path. Do not include real API keys, recipient addresses or message bodies in the report.

No credentials are bundled with this package. Keep `DASHAMAIL_API_KEY` and `DASHAMAIL_WEBHOOK_SECRET` in server-side environment variables. Use a dedicated API key with only the permissions the application needs. Do not log request bodies, response data, webhook payloads or signing secrets.

The DashaMail webhook signature is `md5(email . message_id . webhook_key)` as defined by the provider. It authenticates the recipient and message identifier, but not the event type or event time. Accept webhooks only over HTTPS, keep the signing key secret and make handlers idempotent.
