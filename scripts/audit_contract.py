#!/usr/bin/env python3
"""Independent consistency checks for the pinned DashaMail REST API v2 contract."""

from __future__ import annotations

import hashlib
import json
import re
import sys
from pathlib import Path

BASE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(BASE / "scripts"))
from generate import camel, project  # noqa: E402


def main() -> None:
    spec_raw = (BASE / "spec/openapi.json").read_bytes()
    operations_raw = (BASE / "spec/operations.json").read_bytes()
    operations = json.loads(operations_raw)
    spec = json.loads(spec_raw)

    digest = hashlib.sha256(spec_raw).hexdigest()
    assert operations["sha256"] == digest, "operations.json has a stale OpenAPI hash"
    assert operations["version"] == spec["info"]["version"], "OpenAPI version mismatch"
    assert operations == project(spec_raw), "operations.json does not match the OpenAPI snapshot"
    assert len(operations["operations"]) == 177

    route_text = (BASE / "src/Api/Routes.php").read_text()
    routes = re.findall(r"^        '([^']+)' => \[$", route_text, flags=re.MULTILINE)
    expected = [operation["id"] for operation in operations["operations"]]
    assert len(routes) == 177 and routes == expected, "Routes.php is out of sync"

    method_text = (BASE / "src/Api/Operations.php").read_text()
    methods = re.findall(r"^    public function (\w+)\(", method_text, flags=re.MULTILINE)
    assert len(methods) == 177 and len(set(methods)) == 177, "duplicate or missing generated methods"
    assert methods == [camel(operation_id) for operation_id in expected], "Operations.php is out of sync"

    docs = (BASE / "ENDPOINTS.md").read_text()
    rows = [line for line in docs.splitlines() if line.startswith("| ") and not line.startswith(("| HTTP ", "| ---"))]
    assert len(rows) == 177, "ENDPOINTS.md must contain 177 operation rows"

    http_methods = {operation["verb"] for operation in operations["operations"]}
    assert http_methods <= {"GET", "POST", "PUT", "PATCH", "DELETE"}
    assert any(op["status"] == 204 for op in operations["operations"])
    assert any(op["id"] == "send-message" for op in operations["operations"])

    print(
        f"Contract audit passed: {len(methods)} methods, {len(routes)} routes, "
        f"OpenAPI {operations['version']}, SHA-256 {digest}."
    )


if __name__ == "__main__":
    main()
