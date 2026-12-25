# Changelog

## 1.0.0 — 2026-12-25

- Native DSN-based transport for Symfony Mailer: `dashamail://` and `dashamail+api://`.
- Symfony bundle with a configurable, autowired `DashaMailClient` service.
- All 177 REST API v2 operations, generated from the published OpenAPI 3.1 contract.
- Typed envelopes, structured API errors, safe read-only retries and image upload helpers.
- Support for text and HTML bodies, Cc, Bcc, Reply-To, attachments, inline images and custom headers.
- DashaMail-specific send options through `X-Dashamail-*` message headers.
- Optional transactional webhook parser and Symfony RemoteEvent converter.
- Raw CSV exports for site leads and visitors, plus multipart import of subscriber files.
- JSON encoding of the documented array forms for campaign list IDs, A/B variants and test recipients.
- Context-limited template substitution: values are replaced only in HTML text nodes.
- API key is hidden from `var_dump()` and `var_export()`; payload errors participate in Symfony Mailer failover.
- Offline test suite covering every operation, payload conversion, errors, retries and bundle wiring.
