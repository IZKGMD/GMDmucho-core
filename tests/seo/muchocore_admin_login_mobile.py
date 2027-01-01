#!/usr/bin/env python3
"""Exercise the actual login emblem markup and responsive CSS without credentials."""
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import shutil
import threading
from playwright.sync_api import sync_playwright

PUBLIC = Path(__file__).resolve().parents[2] / "public"
SOURCE = (PUBLIC / "admin/index.php").read_text(encoding="utf-8")
start = SOURCE.index('<section class="prism"')
end = SOURCE.index('  <?php endif; ?>\n  <div class="entry">', start)
prism = SOURCE[start:end]
fixture = """<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/muchocore-theme.css">
<link rel="stylesheet" href="/admin/access.css">
<script defer src="/admin/core-model.js"></script>
</head><body class="admin-login mc-workspace" id="access"><main class="admin-auth-card">""" + prism + """
<div class="entry"><header><span class="admin-brand"><img src="/assets/muchocore-icon.png" alt="">
<span class="admin-brand-copy"><strong>MuchoCore</strong><br><small>GDPS Administration</small></span></span></header>
<h1>Sign in</h1><form><div class="admin-login-methods"><button type="button" aria-pressed="true">Password</button>
<button type="button" aria-pressed="false">Passkey</button></div><p class="admin-auth-field">
<label for="adminUsername">Username</label><input id="adminUsername" autocomplete="username"></p>
<p class="admin-auth-field"><label>Password</label><input type="password"></p>
<p class="admin-auth-field"><label>2FA or recovery code</label><input></p>
<button type="button" id="normalSignInButton">Sign in</button></form></div></main></body></html>"""


class Handler(SimpleHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def do_GET(self):
        if self.path == "/mobile-login-fixture":
            content = fixture.encode()
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(content)))
            self.end_headers()
            self.wfile.write(content)
        else:
            super().do_GET()


def main():
    server = ThreadingHTTPServer(("127.0.0.1", 0), partial(Handler, directory=PUBLIC))
    threading.Thread(target=server.serve_forever, daemon=True).start()
    url = f"http://127.0.0.1:{server.server_port}/mobile-login-fixture"
    output = Path("/tmp/muchocore-ui-preview")
    output.mkdir(parents=True, exist_ok=True)
    with sync_playwright() as playwright:
        chrome = shutil.which("google-chrome") or shutil.which("chromium")
        browser = playwright.chromium.launch(executable_path=chrome, args=[
            "--no-sandbox", "--use-gl=angle", "--use-angle=swiftshader", "--enable-unsafe-swiftshader"
        ])
        for width, height in [(320, 700), (390, 844), (768, 1024), (844, 390), (1440, 900)]:
            mobile = width < 1000
            context = browser.new_context(viewport={"width": width, "height": height},
                                          device_scale_factor=2 if mobile else 1,
                                          is_mobile=mobile, has_touch=mobile)
            page = context.new_page()
            page.add_init_script("""(() => {
                const proto=WebGLRenderingContext.prototype;
                const stats=window.__emblemStats={uploads:0,dynamic:0,draws:0};
                const upload=proto.bufferData,sub=proto.bufferSubData,draw=proto.drawArrays;
                proto.bufferData=function(target,data,usage){
                    stats.uploads++;if(usage!==this.STATIC_DRAW)stats.dynamic++;
                    return upload.call(this,target,data,usage);
                };
                proto.bufferSubData=function(...args){stats.dynamic++;return sub.apply(this,args);};
                proto.drawArrays=function(...args){stats.draws++;return draw.apply(this,args);};
            })();""")
            errors = []
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.goto(url)
            canvas = page.locator("canvas:not([hidden])")
            canvas.wait_for()
            metrics = canvas.evaluate("""c=>({viewport:document.documentElement.clientWidth,
                scroll:document.documentElement.scrollWidth,res:c.width,css:c.clientWidth})""")
            assert metrics["scroll"] <= metrics["viewport"] + 1, metrics
            assert 0 < metrics["res"] <= (480 if mobile else 768), metrics
            page.wait_for_function("window.__emblemStats.draws > 0")
            assert page.evaluate("window.__emblemStats.uploads") == 1, "mesh must upload exactly once"
            if not mobile:
                page.wait_for_timeout(200)
                idle_draws = page.evaluate("window.__emblemStats.draws")
                page.wait_for_timeout(250)
                assert page.evaluate("window.__emblemStats.draws") <= idle_draws + 1, "idle emblem should not redraw"
            box = canvas.bounding_box()
            assert box and box["width"] > 100, box
            if mobile:
                client = context.new_cdp_session(page)
                x, y = box["x"] + box["width"] / 2, box["y"] + box["height"] / 2
                client.send("Input.dispatchTouchEvent", {"type": "touchStart", "touchPoints": [{"x": x, "y": y}]})
                client.send("Input.dispatchTouchEvent", {"type": "touchMove", "touchPoints": [{"x": x + 36, "y": y + 12}]})
                client.send("Input.dispatchTouchEvent", {"type": "touchEnd", "touchPoints": []})
                assert not page.locator(".explore").evaluate("e=>e.open"), "drag unexpectedly opened features"
            page.locator(".mc-prompt").click()
            assert page.locator(".explore").evaluate("e=>e.open")
            previous = page.evaluate("window.__emblemStats.draws")
            page.wait_for_function("n=>window.__emblemStats.draws>=n+8", arg=previous)
            stats = page.evaluate("window.__emblemStats")
            assert stats["uploads"] == 1 and stats["dynamic"] == 0, stats
            page.locator(".feature").nth(1).click()
            assert page.locator(".feature").nth(1).get_attribute("aria-pressed") == "true"
            page.locator(".mc-prompt").click()
            assert not page.locator(".explore").evaluate("e=>e.open")
            page.locator("#adminUsername").fill("fixture")
            assert page.locator("#adminUsername").input_value() == "fixture"
            assert not errors, errors
            if width == 390:
                page.screenshot(path=str(output / "admin-login-mobile.jpg"), full_page=True)
            print("PASS login emblem", width, height, metrics, stats)
            context.close()
        context = browser.new_context(viewport={"width": 390, "height": 844}, has_touch=True, is_mobile=True)
        page = context.new_page()
        page.add_init_script("""const original=HTMLCanvasElement.prototype.getContext;
            HTMLCanvasElement.prototype.getContext=function(type,...args){
                return type==='webgl'?null:original.call(this,type,...args);
            };""")
        page.goto(url)
        canvas = page.locator("canvas:not([hidden])")
        canvas.wait_for()
        assert canvas.evaluate("c=>!!c.getContext('2d')")
        page.locator(".mc-prompt").tap()
        assert page.locator(".explore").evaluate("e=>e.open")
        print("PASS canvas fallback without WebGL")
        context.close()
        browser.close()
    server.shutdown()


if __name__ == "__main__":
    main()
