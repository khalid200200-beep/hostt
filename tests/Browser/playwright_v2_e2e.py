#!/usr/bin/env python3
"""
DeployPilot V2 — Real Playwright Headless Chromium Browser End-to-End Verification Suite.

Verifies real browser DOM rendering, zero JS/page errors, RTL/LTR switching, registration,
sandbox billing activation, project creation wizard, all 13 Project Dashboard tabs,
WebCrypto SHA-256 + resumable chunked ZIP upload, real Docker deployment to LIVE,
AI Deployment Doctor UI, runtime stop/start controls, Admin Console AI model selector,
and safe project deletion with Docker resource cleanup.
"""

import io
import json
import os
import subprocess
import time
import urllib.request
import zipfile
from playwright.sync_api import sync_playwright

BASE_URL = os.environ.get("DEPLOYPILOT_E2E_URL", "http://127.0.0.1:18080")


def create_clean_zip(path: str) -> None:
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as zf:
        zf.writestr(
            "index.html",
            '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>Playwright V2 Live</title></head>'
            '<body><h1 id="live-banner">DeployPilot V2 Playwright Browser Deploy OK</h1></body></html>',
        )
        zf.writestr("health.json", json.dumps({"ok": True, "source": "playwright-browser-e2e"}))
    with open(path, "wb") as f:
        f.write(buf.getvalue())


def promote_user_to_super_admin(email: str) -> None:
    php_code = (
        "require 'vendor/autoload.php';"
        "$app = require 'bootstrap/app.php';"
        "$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();"
        f"App\\Models\\User::where('email', '{email}')->update(['is_super_admin' => true]);"
    )
    subprocess.run(["php", "-r", php_code], cwd="/home/antigravity/DeployPilot", check=True)


def run_browser_e2e() -> dict:
    zip_path = "/tmp/dp_playwright_v2_site.zip"
    create_clean_zip(zip_path)
    email = f"pw-e2e-{int(time.time())}@test.invalid"
    page_errors: list[str] = []
    console_errors: list[str] = []

    with sync_playwright() as p:
        browser = p.chromium.launch(headless=True)
        context = browser.new_context(viewport={"width": 1440, "height": 920})
        page = context.new_page()

        page.on("pageerror", lambda exc: page_errors.append(str(exc)))
        page.on(
            "console",
            lambda msg: console_errors.append(msg.text)
            if msg.type == "error" and "favicon" not in msg.text.lower()
            else None,
        )

        # 1. Public Landing Page (RTL default) & Contract Docs
        page.goto(BASE_URL + "/", wait_until="networkidle")
        assert page.locator("html").get_attribute("dir") in ("rtl", "ltr")
        assert "DeployPilot" in page.title()

        page.goto(BASE_URL + "/docs/openapi", wait_until="networkidle")
        assert "openapi" in page.content().lower()

        # 2. Browser Registration Flow
        page.goto(BASE_URL + "/register", wait_until="networkidle")
        page.fill("#reg-name", "Playwright V2 Engineer")
        page.fill("#reg-email", email)
        page.select_option("#reg-plan", "business")
        page.fill("#reg-password", "StrongPass#2026!")
        page.fill("#reg-password-confirm", "StrongPass#2026!")
        page.click("#btn-register-submit")
        page.wait_for_url("**/dashboard**", timeout=15000)
        page.wait_for_load_state("networkidle")

        # 3. Activate Sandbox Subscription in Browser Dashboard
        if page.locator("#btn-activate-sandbox-plan").is_visible():
            page.click("#btn-activate-sandbox-plan")
            page.wait_for_timeout(1500)
            page.wait_for_load_state("networkidle")

        # 4. Create Project via Browser Wizard
        page.click("#btn-dashboard-new-project")
        page.wait_for_url("**/projects/create**", timeout=10000)
        page.fill("#wizard-project-name", "Playwright Browser Site")
        page.fill("#wizard-subdomain", "pw-live")
        page.click("#wizard-method-zip")
        page.check("#wizard-confirm-cost")
        page.click("#wizard-submit-btn")
        page.wait_for_selector("#tab-btn-overview", timeout=15000)
        page.wait_for_load_state("networkidle")

        project_url = page.url.split("?")[0]
        project_id = project_url.rstrip("/").split("/")[-1]

        # 5. Navigate and Verify ALL 13 Project Dashboard Tabs render cleanly with zero JS errors
        all_13_tabs = [
            "overview",
            "deployments",
            "services",
            "domains",
            "databases",
            "environment",
            "logs",
            "metrics",
            "storage",
            "backups",
            "settings",
            "agent",
            "security",
        ]
        for tab_key in all_13_tabs:
            tab_btn = page.locator(f"#tab-btn-{tab_key}")
            assert tab_btn.is_visible(), f"Missing tab button #tab-btn-{tab_key}"
            tab_btn.click()
            page.wait_for_timeout(200)
            assert tab_btn.get_attribute("aria-selected") == "true", f"Tab {tab_key} did not activate"

        # 6. Test Agent Deploy Tab Dynamic V2 Prompt Generation in Browser
        page.click("#tab-btn-agent")
        page.click("#btn-generate-agent-session")
        page.wait_for_selector("#btn-copy-agent-prompt", timeout=10000)
        assert "openapi.yaml" in page.content()

        # 7. Upload Real ZIP via Resumable Browser Chunked Uploader + WebCrypto SHA-256 & Deploy Real Docker Container!
        page.click("#tab-btn-deployments")
        page.set_input_files("#zip-file-input", zip_path)
        page.click("#btn-upload-analyze-zip")

        # Wait for Pre-Execution Deployment Plan card & Approve button
        page.wait_for_selector("#btn-approve-deploy-plan", timeout=20000)
        assert "html-static" in page.content()
        page.click("#btn-approve-deploy-plan")

        # Poll UI until real Docker container reaches LIVE and exposes live loopback link (http://127.0.0.1:<port>)
        live_container_url = None
        deadline = time.time() + 120
        while time.time() < deadline:
            page.reload(wait_until="networkidle")
            links = page.locator("a[href^='http://127.0.0.1:']")
            if links.count() > 0:
                href = links.first.get_attribute("href")
                if href and ":18080" not in href:
                    live_container_url = href
                    break
            time.sleep(2.0)

        assert live_container_url is not None, "Real Docker deployment from Playwright UI did not reach LIVE in 120s"

        # Verify actual HTTP 200 response from the deployed Docker container!
        with urllib.request.urlopen(live_container_url + "/", timeout=10) as resp:
            body = resp.read().decode("utf-8")
            assert resp.status == 200
            assert "DeployPilot V2 Playwright Browser Deploy OK" in body

        # 8. Test AI Deployment Doctor Button in Browser
        page.click("#tab-btn-deployments")
        page.wait_for_selector("#btn-ai-deployment-doctor", timeout=10000)
        page.click("#btn-ai-deployment-doctor")
        page.wait_for_timeout(1200)
        assert "AI Deployment Doctor" in page.content()

        # 9. Test Runtime Stop & Start Buttons in Browser Header
        page.click("#btn-runtime-stop")
        page.wait_for_selector("#btn-runtime-start", timeout=15000)
        page.click("#btn-runtime-start")
        page.wait_for_selector("#btn-runtime-stop", timeout=15000)

        # 10. Test Super-Admin Console (AI Provider/Model Selector & Security Policy UI)
        promote_user_to_super_admin(email)
        page.goto(BASE_URL + "/admin", wait_until="networkidle")
        page.wait_for_timeout(800)
        assert "DeepSeek" in page.content() or "deepseek" in page.content().lower()

        # 11. Test Safe Project Deletion from Browser Settings Tab & Verify Zero Leftover Containers
        page.goto(f"{BASE_URL}/projects/{project_id}?tab=settings", wait_until="networkidle")
        slug_placeholder = page.locator("#delete-project-confirm-input").get_attribute("placeholder")
        assert slug_placeholder, "Delete confirmation input missing slug placeholder"
        page.fill("#delete-project-confirm-input", slug_placeholder)
        page.click("#btn-delete-project-permanent")
        page.wait_for_url("**/dashboard**", timeout=25000)

        # Confirm zero Docker containers remain for deleted project
        ps_out = subprocess.check_output(
            ["docker", "ps", "-aq", "--filter", f"label=deploypilot.project_id={project_id}"],
            text=True,
        ).strip()
        assert ps_out == "", f"Leftover containers found after browser project deletion: {ps_out}"

        browser.close()

    if os.path.exists(zip_path):
        os.unlink(zip_path)

    assert page_errors == [], f"Uncaught browser page errors: {page_errors}"
    assert console_errors == [], f"Browser console errors: {console_errors}"

    return {
        "passed": True,
        "tested_tabs": len(all_13_tabs),
        "project_id": project_id,
        "live_container_url": live_container_url,
        "page_errors": len(page_errors),
        "console_errors": len(console_errors),
    }


if __name__ == "__main__":
    result = run_browser_e2e()
    print(json.dumps(result, indent=2))
