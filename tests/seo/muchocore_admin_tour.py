#!/usr/bin/env python3
"""Exercise the actual tour markup and styles at desktop and mobile widths."""
from functools import partial
from http.server import ThreadingHTTPServer
import re
import shutil
import threading
from playwright.sync_api import sync_playwright
from muchocore_workspace_visual import PUBLIC, OUTPUT, Quiet, admin


def fixture(base):
    markup = (PUBLIC / "admin/core/admin-tour.php").read_text(encoding="utf-8")
    markup = markup[markup.index("<dialog"):]
    markup = re.sub(r"<\?=h\(\$adminTourKey\)\?>", "visual-fixture", markup)
    html = admin(base)
    html = html.replace("</head>", f'<link rel="stylesheet" href="{base}/admin/admin-tour.css"></head>')
    for name, slug in [("Overview", "dashboard"), ("Players", "players"), ("Levels", "levels"), ("Settings", "settings")]:
        html = html.replace(f'href="#">{name}</a>', f'href="/admin/?page={slug}">{name}</a>')
    html = html.replace('<div class="mc-view-popover"></div>',
        '<div class="mc-view-popover"><button type="button" class="mc-tour-replay" data-admin-tour-replay hidden>Replay introduction</button></div>')
    html = html.replace("</details></div></header>", '</details><button id="commandLauncher" type="button">Quick navigation</button></div></header>')
    return html.replace("</body>", markup + f'<script src="{base}/admin/admin-tour.js"></script></body>')


def main():
    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(Quiet, directory=str(PUBLIC)))
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    base = f"http://127.0.0.1:{server.server_port}"
    try:
        with sync_playwright() as playwright:
            executable = shutil.which("google-chrome") or shutil.which("chromium")
            browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])
            try:
                for width, height in [(1440, 900), (390, 844)]:
                    context = browser.new_context(viewport={"width": width, "height": height}, reduced_motion="reduce")
                    page = context.new_page()
                    errors = []
                    page.on("pageerror", lambda error: errors.append(str(error)))
                    page.route(base + "/tour-fixture", lambda route: route.fulfill(content_type="text/html", body=fixture(base)))
                    page.goto(base + "/tour-fixture")
                    dialog = page.locator("#adminTour")
                    dialog.wait_for(state="visible")
                    page.screenshot(path=str(OUTPUT / f"muchocore-tour-welcome-{width}.jpg"), type="jpeg", quality=85)
                    page.get_by_role("button", name="Start tour").click()
                    page.get_by_role("button", name="Next", exact=True).click()
                    page.locator(".mc-tour-focus").wait_for(state="visible")
                    panel = page.locator(".mc-tour-panel").bounding_box()
                    assert panel and panel["x"] >= 0 and panel["y"] >= 0
                    assert panel["x"] + panel["width"] <= width and panel["y"] + panel["height"] <= height
                    page.screenshot(path=str(OUTPUT / f"muchocore-tour-highlight-{width}.jpg"), type="jpeg", quality=85)
                    page.get_by_role("button", name="Skip tour").click()
                    dialog.wait_for(state="hidden")
                    page.reload()
                    page.wait_for_function("document.querySelector('[data-admin-tour-replay]').hidden === false")
                    assert not dialog.is_visible(), "skip must persist after reload"
                    page.locator(".mc-view-menu > summary").click()
                    page.get_by_role("button", name="Replay introduction").click()
                    dialog.wait_for(state="visible")
                    page.keyboard.press("Escape")
                    dialog.wait_for(state="hidden")
                    assert not errors, errors
                    context.close()
                    print(f"PASS tour {width}x{height}: skip, replay, highlight and keyboard")
            finally:
                browser.close()
    finally:
        server.shutdown()
        server.server_close()


if __name__ == "__main__":
    main()
