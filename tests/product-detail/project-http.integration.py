"""Validate the public A+ HTTP controllers with isolated, short-lived local users."""
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import sys
import tempfile
import time
from urllib.error import URLError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[2]
PHP = os.environ.get("AIGC_PRODUCT_DETAIL_TEST_PHP", "php")
PREFIX = "/api/app.aigc_product_detail."
SAMPLE = Path(sys.argv[1]).resolve()
MARKER = "a-plus-test-" + secrets.token_hex(8)


def fixture(action, *args):
    return subprocess.run(
        [PHP, "tests/product-detail/http-fixture.php", action, MARKER, *map(str, args)],
        cwd=ROOT, check=True, stdout=subprocess.PIPE, text=True, timeout=120
    ).stdout.strip()


def run(port, tenant, tokens):
    origin = f"http://127.0.0.1:{port}"

    def request(path, token, query=None, payload=None, multipart=None):
        headers = {"tenant-id": str(tenant)}
        if token:
            headers["token"] = token
        if payload is not None:
            headers["Content-Type"] = "application/json"
            payload = json.dumps(payload).encode()
        elif multipart:
            boundary = "aplus_" + secrets.token_hex(8)
            headers["Content-Type"] = "multipart/form-data; boundary=" + boundary
            payload = (
                f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="sample.jpg"\r\n'
                'Content-Type: image/jpeg\r\n\r\n'
            ).encode() + multipart + f'\r\n--{boundary}--\r\n'.encode()
        url = origin + path + ("?" + urlencode(query) if query else "")
        with urlopen(Request(url, payload, headers), timeout=20) as response:
            return response.headers, response.read()

    def api(action, query=None, payload=None, token=tokens[0], success=True):
        _, data = request(PREFIX + action, token, query, payload)
        response = json.loads(data)
        assert (response.get("code") == 1) is success, (action, response.get("msg"), response.get("code"))
        return response["data"]

    api("config/detail", token="", success=False)
    assert "png" in api("config/detail")["export_formats"]
    _, uploaded = request("/api/upload/image", tokens[0], multipart=SAMPLE.read_bytes())
    receipt = json.loads(uploaded)
    assert receipt.get("code") == 1, receipt.get("msg")
    uri = receipt["data"]["url"]
    draft = api("project/save", payload={
        "product_name": "Raspberry Pi 4 Model B", "language": "en", "section_count": 1,
        "images": [{"uri": uri}], "facts": [{"label": "Type", "value": "Single-board computer"}],
    })
    params = {"project_id": draft["id"]}
    assert api("project/detail", query=params, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    plan = api("plan/save", payload={
        **params, "expected_revision": draft["revision"],
        "sections": [{"role": "hero", "kind": "photo", "label": "Product",
                      "title": "Raspberry Pi 4", "title_options": ["Raspberry Pi Model B"], "fact_ids": ["f01"]}],
    })
    confirmed = api("plan/confirm", payload={
        **params, "expected_revision": plan["revision"], "profile_hash": plan["profile_hash"], "plan_hash": plan["plan_hash"],
    })
    job = api("generate/index", payload={
        **params, "expected_revision": confirmed["revision"], "plan_hash": plan["plan_hash"],
        "idempotency_key": "http-first-render",
    })
    assert fixture("work", job["job_id"]) == "worked"
    ready = api("project/detail", query=params)
    assert ready["status"] == "ready", ready["error_code"]
    query = {**params, "render_hash": ready["render_hash"]}
    headers, preview = request(PREFIX + "project/preview", tokens[0], query)
    assert headers["Content-Type"] == "image/png" and headers["Cache-Control"] == "private, no-store", (
        headers["Content-Type"], headers["Cache-Control"]
    )
    assert preview.startswith(bytes.fromhex("89504e470d0a1a0a"))
    assert api("project/preview", query=query, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    history = api("project/lists")["items"]
    card = next(item for item in history if item["id"] == draft["id"])
    assert card["cover_hash"] == ready["render_hash"] and card["section_count"] == 1
    cover_query = {**query, "view": "cover"}
    cover_headers, cover = request(PREFIX + "project/preview", tokens[0], cover_query)
    assert cover_headers["Cache-Control"] == "private, no-store"
    assert cover.startswith(bytes.fromhex("89504e470d0a1a0a"))
    assert api("project/preview", query=cover_query, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    export = api("export/create", payload={
        **query, "expected_revision": ready["revision"], "format": "png", "idempotency_key": "http-first-export",
    })
    assert fixture("work", export["job_id"]) == "worked"
    exported = {**params, "job_id": export["job_id"]}
    headers, download = request(PREFIX + "export/download", tokens[0], exported)
    assert headers["Cache-Control"] == "private, no-store"
    assert headers["Content-Disposition"].startswith("attachment") and download == preview
    hero = ready["sections"][0]
    changed = api("layout/save", payload={
        **params, "section_id": hero["id"], "expected_revision": hero["revision"],
        "patch": {"title": "Raspberry Pi Model B"},
    })
    assert fixture("work", changed["job_id"]) == "worked"
    assert api("export/download", query=exported, success=False)["error_code"] == "EXPORT_STALE"
    assert api("project/preview", query=cover_query, success=False)["error_code"] == "EXPORT_STALE"
    print("PASS real HTTP session, upload, draft/planning, generation, private PNG and stale download rejection")


def main():
    if os.environ.get("AIGC_PRODUCT_DETAIL_LOCAL_TEST") != "x_cn":
        raise RuntimeError("Requires local x_cn")
    with socket.socket() as selected:
        selected.bind(("127.0.0.1", 0))
        port = selected.getsockname()[1]
    try:
        info = json.loads(fixture("create"))
        with tempfile.TemporaryFile() as log:
            server = subprocess.Popen(
                [PHP, "-d", "upload_max_filesize=12M", "-d", "post_max_size=15M",
                 "-S", f"127.0.0.1:{port}", "-t", ".", "index.php"],
                cwd=ROOT / "public", stdout=log, stderr=log,
            )
            try:
                for _ in range(40):
                    try:
                        with socket.create_connection(("127.0.0.1", port), timeout=0.25):
                            break
                    except OSError:
                        if server.poll() is not None:
                            raise RuntimeError("Local PHP server did not start")
                        time.sleep(0.10)
                run(port, info["tenant"], info["tokens"])
            finally:
                server.terminate()
                server.wait(timeout=5)
    finally:
        fixture("cleanup")


if __name__ == "__main__":
    main()
