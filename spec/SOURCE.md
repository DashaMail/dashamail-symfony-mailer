# OpenAPI snapshot

- Source: https://dashamail.ru/api/collections/dashamail-api-v2.openapi.json
- Retrieved: 2026-12-25.
- OpenAPI 3.1.0, DashaMail REST API 2.0.0, 134 paths, 177 operations.
- SHA-256: `7c300f60c62ba1b79742a7c8e32e8177d1d0e6e4fffc5bebc8ff0fb37b0108b7`.
- The generated resource methods live in `src/Api/Operations.php`; route metadata is in `src/Api/Routes.php`.

The published OpenAPI document describes successful responses with examples
rather than complete schemas. `DashaMailClient` therefore returns a generic
`Response` object with the documented envelope (`data`, `meta`, `raw`) without
inventing response models for individual endpoints.

Regenerate after updating the snapshot:

```sh
python3 scripts/generate.py --source spec/openapi.json
python3 scripts/generate.py --check
python3 scripts/audit_contract.py
```

`scripts/generate.py --source` recomputes `spec/operations.json`,
`src/Api/Operations.php`, `src/Api/Routes.php` and `ENDPOINTS.md`. Review the
diff before committing because a new operation may use a new serialization form
or HTTP status.
