#!/usr/bin/env python3
"""Synthetic unit fixtures only; this suite is not client certification."""
import hashlib
from importlib.util import module_from_spec, spec_from_file_location
import io
import json
from pathlib import Path
import tempfile
import unittest

SOURCE = Path(__file__).resolve().parents[2] / "tools/client/pending-route-evidence.py"
spec = spec_from_file_location("pending_route_evidence", SOURCE)
audit = module_from_spec(spec)
spec.loader.exec_module(audit)


def row(path="/database/restoreGJItems.php", **changes):
    return dict({
        "method": "POST", "path": path, "game_version": 22, "binary_version": 51,
        "status": 200, "result_kind": "data", "post_keys": ["accountID", "gjp2"],
    }, **changes)


def stream(*rows):
    return io.BytesIO(b"".join(json.dumps(item).encode() + b"\n" for item in rows))


class PendingRouteEvidenceTest(unittest.TestCase):
    def test_static_unicode_and_split_boundary(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "fixture.exe"
            data = (b"MZ" + b"\0" * (audit.CHUNK_SIZE - 6)
                    + b"restoreGJItems.php" + "rateGJLevel.php".encode("utf-16le"))
            path.write_bytes(data)
            result = audit.candidate(path)
            self.assertEqual(result["sha256"], hashlib.sha256(data).hexdigest())
            self.assertEqual(result["route_strings"]["restoregjitems"], ["ascii"])
            self.assertEqual(result["route_strings"]["rategjlevel"], ["utf-16le"])
            self.assertFalse(result["native_client_acceptance_certified"])

    def test_wrong_version_wrong_route_and_rejected_request(self):
        result = audit.summarize(stream(
            row(binary_version=50), row("/rateGJLevel.php"),
            row(method="GET"), row(result_kind="rejected"),
            row("/a/database/restoreGJItems.php"), row("/database/restoreGJItems.php?secret=private"),
        ), "restoregjitems", 22, 51)
        self.assertEqual(result["requests_observed"], 2)
        self.assertEqual(result["other_version_requests"], 1)
        self.assertEqual(result["response_kinds"]["rejected"], 1)
        self.assertEqual(result["response_kinds"]["data"], 1)
        self.assertFalse(result["native_client_acceptance_certified"])
        self.assertNotIn("private", json.dumps(result))

    def test_zero_binary_legacy_and_no_value_leak(self):
        result = audit.summarize(stream(row(
            "/rateGJLevel.php", game_version=1, binary_version=0,
            post_keys=["rating", "levelID", "not a field=secret"],
            request_body="secret", response_body="secret", request_id="secret",
        )), "rategjlevel", 1, 0)
        self.assertEqual(result["requests_observed"], 1)
        self.assertEqual(result["post_field_names"], ["levelID", "rating"])
        self.assertNotIn("secret", json.dumps(result))
        self.assertFalse(result["stable_release_certified"])

    def test_malformed_and_oversized_trace(self):
        for source in (stream(row(status=500)), stream(row(status=True)),
                       io.BytesIO(b"x" * (audit.TRACE_LINE_MAX + 1))):
            with self.assertRaises(ValueError):
                audit.summarize(source, "restoregjitems", 22, 51)

    def test_no_capture_is_not_evidence(self):
        result = audit.summarize(stream(row("/health")), "restoregjitems", 22, 51)
        self.assertEqual(result["requests_observed"], 0)
        self.assertFalse(result["native_client_acceptance_certified"])


if __name__ == "__main__":
    unittest.main()
