#!/usr/bin/env python3
"""Locate candidate client builds and summarize captured routes without certifying them."""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path
import re
import sys

ROUTES = ("restoregjitems", "rategjlevel")
NAMES = {"restoregjitems": "restoreGJItems.php", "rategjlevel": "rateGJLevel.php"}
CHUNK_SIZE = 1024 * 1024
TRACE_LINE_MAX = 128 * 1024
RESULT_KINDS = {"data", "rejected", "no_results", "empty", "http_error"}
SAFE_FIELD = re.compile(r"[A-Za-z][A-Za-z0-9_]{0,63}\Z")
ROUTE_PATH = re.compile(r"/(?:(?:a|database|accounts|api)/)*(restoregjitems|rategjlevel)(?:\.php)?/?\Z", re.I)


def candidate(path: Path) -> dict:
    if not path.is_file() or path.suffix.lower() != ".exe":
        raise ValueError("Provide existing client EXE files, not directories.")
    needles = {
        (route, encoding): NAMES[route].lower().encode(encoding)
        for route in ROUTES for encoding in ("ascii", "utf-16le")
    }
    longest = max(map(len, needles.values()))
    sha = hashlib.sha256()
    matches = {route: set() for route in ROUTES}
    tail = b""
    with path.open("rb") as stream:
        if stream.read(2) != b"MZ":
            raise ValueError("Client candidate is not an MZ executable.")
        stream.seek(0)
        while chunk := stream.read(CHUNK_SIZE):
            sha.update(chunk)
            window = (tail + chunk).lower()
            for (route, encoding), needle in needles.items():
                if needle in window:
                    matches[route].add(encoding)
            tail = window[-(longest - 1):]
    return {
        "filename": path.name,
        "sha256": sha.hexdigest(),
        "route_strings": {route: sorted(matches[route]) for route in ROUTES},
        "native_client_acceptance_certified": False,
    }


def summarize(stream, route: str, game: int, binary: int) -> dict:
    counts = {kind: 0 for kind in sorted(RESULT_KINDS)}
    fields = set()
    observed = 0
    other_version = 0
    while line := stream.readline(TRACE_LINE_MAX + 1):
        if len(line) > TRACE_LINE_MAX:
            raise ValueError("Oversized trace line.")
        if not line.strip():
            continue
        row = json.loads(line)
        if not isinstance(row, dict):
            raise ValueError("Trace entries must be JSON objects.")
        route_path = row.get("path")
        match = ROUTE_PATH.fullmatch(route_path) if isinstance(route_path, str) else None
        if not match or match.group(1).lower() != route or row.get("method") != "POST":
            continue
        if (type(row.get("game_version")) is not int or type(row.get("binary_version")) is not int
                or row["game_version"] != game or row["binary_version"] != binary):
            other_version += 1
            continue
        status = row.get("status")
        result = row.get("result_kind")
        if type(status) is not int or not 100 <= status <= 599 or result not in RESULT_KINDS:
            raise ValueError("Matching trace entry lacks valid response metadata.")
        if (status >= 400) != (result == "http_error"):
            raise ValueError("Matching trace entry has contradictory response metadata.")
        observed += 1
        counts[result] += 1
        keys = row.get("post_keys", [])
        if not isinstance(keys, list):
            raise ValueError("Matching trace entry has invalid field metadata.")
        fields.update(key for key in keys if isinstance(key, str) and SAFE_FIELD.fullmatch(key))
    return {
        "canonical_path": "/" + route,
        "game_version": game,
        "binary_version": binary,
        "requests_observed": observed,
        "other_version_requests": other_version,
        "response_kinds": counts,
        "post_field_names": sorted(fields),
        "native_client_acceptance_certified": False,
        "stable_release_certified": False,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    inspect = commands.add_parser("inspect", help="Find route strings in explicitly supplied EXEs.")
    inspect.add_argument("exes", type=Path, nargs="+")
    trace = commands.add_parser("trace", help="Summarize one route in a sanitized ClientTrace NDJSON file.")
    trace.add_argument("--input", type=Path, required=True)
    trace.add_argument("--route", choices=ROUTES, required=True)
    trace.add_argument("--game-version", type=int, required=True)
    trace.add_argument("--binary-version", type=int, required=True)
    args = parser.parse_args()
    try:
        if args.command == "inspect":
            report = {"scope": "static string observations only", "candidates": [candidate(exe) for exe in args.exes]}
            status = 0
        else:
            if args.game_version <= 0 or args.binary_version < 0:
                raise ValueError("Specify a positive gameVersion and nonnegative binaryVersion.")
            with args.input.open("rb") as stream:
                report = summarize(stream, args.route, args.game_version, args.binary_version)
            status = 0 if report["requests_observed"] else 1
    except (OSError, ValueError, TypeError) as exc:
        # Never echo raw trace content or filesystem paths in a diagnostic.
        print("Evidence preparation failed: " + type(exc).__name__, file=sys.stderr)
        return 2
    print(json.dumps(report, indent=2, ensure_ascii=False))
    return status


if __name__ == "__main__":
    raise SystemExit(main())
