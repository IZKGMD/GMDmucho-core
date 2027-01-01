#!/usr/bin/env python3
"""Check links in the curated repository navigation, without external traffic."""
from pathlib import Path
import re
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[2]
PAGES = (
    "README.md", "docs/README.md", "src/README.md", "bin/README.md",
    "compat/php7/README.md", "tools/README.md",
)
LINK = re.compile(r"\]\(([^)\s]+)\)")


def main():
    failures = []
    count = 0
    for name in PAGES:
        source = ROOT / name
        for match in LINK.finditer(source.read_text(encoding="utf-8")):
            url = urlsplit(match.group(1))
            if url.scheme or url.netloc or not url.path:
                continue
            target = (source.parent / unquote(url.path)).resolve()
            if not target.is_relative_to(ROOT) or not target.exists():
                failures.append(f"{name}: {match.group(1)}")
            count += 1
    if failures:
        raise SystemExit("Broken local navigation:\n" + "\n".join(failures))
    print(f"REPOSITORY_NAVIGATION_OK pages={len(PAGES)} links={count}")


if __name__ == "__main__":
    main()
