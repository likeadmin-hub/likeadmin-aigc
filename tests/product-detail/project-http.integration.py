"""Validate the public A+ HTTP controllers with isolated, short-lived local users."""
import json
from io import BytesIO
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
from zipfile import ZipFile

from PIL import Image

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
        "product_name": "Raspberry Pi 4 Model B", "language": "en", "section_count": 3,
        "images": [{"uri": uri}], "facts": [{"label": "Type", "value": "Single-board computer"}],
    })
    params = {"project_id": draft["id"]}
    assert api("project/detail", query=params, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    plan = api("plan/save", payload={
        **params, "expected_revision": draft["revision"],
        "sections": [
            {"role": "hero", "kind": "photo", "label": "Product",
             "title": "Raspberry Pi 4", "title_options": ["Raspberry Pi Model B"], "fact_ids": ["f01"]},
            {"role": "benefits", "kind": "cards", "label": "Benefits", "title": "Key features", "fact_ids": ["f01"]},
            {"role": "details", "kind": "photo", "label": "Details", "title": "Board details", "fact_ids": ["f01"]},
        ],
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
    assert card["cover_hash"] == ready["render_hash"] and card["section_count"] == 3
    assert [output["key"] for output in card["outputs"]] == ["s01", "s02", "s03"]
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

    revised = api("project/detail", query=params)
    current = {**params, "render_hash": revised["render_hash"]}
    originals = {}
    for section in ("s01", "s02", "s03"):
        panel_query = {**current, "section": section}
        panel_headers, originals[section] = request(PREFIX + "project/preview", tokens[0], panel_query)
        assert panel_headers["Content-Type"] == "image/png"
        assert api("project/preview", query=panel_query, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    remove_payload = {**current, "expected_revision": revised["revision"], "section": "s02",
                      "idempotency_key": "http-remove-middle"}
    assert api("project/removeSection", payload=remove_payload, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    removed = api("project/removeSection", payload=remove_payload)
    competing = api("project/removeSection", payload={
        **remove_payload, "section": "s01", "idempotency_key": "http-competing-remove",
    })
    assert api("project/removeSection", payload=remove_payload)["job_id"] == removed["job_id"]
    assert fixture("work", removed["job_id"]) == "worked"
    deletion = {**params, "job_id": removed["job_id"]}
    assert api("project/removal", query=deletion, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    assert api("project/removal", query=deletion)["state"] == "success"
    assert fixture("work", competing["job_id"]) == "worked"
    assert api("project/removal", query={**params, "job_id": competing["job_id"]})["state"] == "canceled"
    assert api("project/removeSection", payload=remove_payload)["job_id"] == removed["job_id"]
    pruned = api("project/detail", query=params)
    assert pruned["revision"] == revised["revision"] + 1 and pruned["profile"] == revised["profile"]
    assert pruned["sections"] == revised["sections"]
    assert pruned["long_height"] == 2700 and [output["key"] for output in pruned["outputs"]] == ["s01", "s03"]
    assert api("project/preview", query={**current, "section": "s01"}, success=False)["error_code"] == "EXPORT_STALE"
    current["render_hash"] = pruned["render_hash"]
    assert api("project/preview", query={**current, "section": "s02"}, success=False)["error_code"] == "INPUT_INVALID"
    for section in ("s01", "s03"):
        _, panel = request(PREFIX + "project/preview", tokens[0], {**current, "section": section})
        assert panel == originals[section]
    _, long_png = request(PREFIX + "project/preview", tokens[0], current)
    with Image.open(BytesIO(long_png)) as long:
        assert long.size == (1080, 2700)
        for i, section in enumerate(("s01", "s03")):
            with Image.open(BytesIO(originals[section])) as panel:
                assert long.crop((0, i * 1350, 1080, (i + 1) * 1350)).tobytes() == panel.tobytes()
    export = api("export/create", payload={
        **current, "expected_revision": pruned["revision"], "format": "screens", "idempotency_key": "http-screen-archive",
    })
    assert fixture("work", export["job_id"]) == "worked"
    headers, archive = request(PREFIX + "export/download", tokens[0], {**params, "job_id": export["job_id"]})
    assert headers["Content-Type"] == "application/zip" and "-screens.zip" in headers["Content-Disposition"]
    with ZipFile(BytesIO(archive)) as bundle:
        assert bundle.namelist() == ["01-s01.png", "02-s03.png"]
        assert [bundle.read(name) for name in bundle.namelist()] == [originals["s01"], originals["s03"]]

    remove_first = api("project/removeSection", payload={
        **current, "expected_revision": pruned["revision"], "section": "s01", "idempotency_key": "http-remove-first",
    })
    assert fixture("work", remove_first["job_id"]) == "worked"
    single = api("project/detail", query=params)
    assert [output["key"] for output in single["outputs"]] == ["s03"]
    assert api("project/removeSection", payload={
        **params, "expected_revision": single["revision"], "render_hash": single["render_hash"],
        "section": "s03", "idempotency_key": "http-remove-last",
    })["state"] == "success"
    assert api("project/detail", query=params, success=False)["error_code"] == "INPUT_INVALID"
    assert all(item["id"] != draft["id"] for item in api("project/lists")["items"])
    disposable = api("project/save", payload={
        "product_name": "Disposable project", "language": "en", "section_count": 1,
        "images": [{"uri": uri}], "facts": [{"label": "Type", "value": "Single-board computer"}],
    })
    api("project/delete", payload={"project_id": disposable["id"], "expected_revision": disposable["revision"]})
    assert all(item["id"] != disposable["id"] for item in api("project/lists")["items"])

    print("PASS real HTTP generation, ordered private panels, immutable retained PNGs, recomposed long PNG, screens-only ZIP and last-panel deletion")

    api("generate/pricing", token="", success=False)
    direct_input = {
        "product_name": "Raspberry Pi 4 · direct creation", "language": "en", "section_count": 6,
        "images": [{"uri": uri}], "facts": [{"label": "Type", "value": "Single-board computer"}],
        "idempotency_key": "http-direct-create",
    }
    api("generate/start", payload=direct_input, token="", success=False)
    queued = api("generate/start", payload=direct_input)
    assert queued["status"] == "planning" and queued["job"]["state"] == "pending"
    assert queued["section_count"] == 6 and [slot["status"] for slot in queued["outputs"]] == ["pending"] * 6
    pending_card = next(item for item in api("project/lists")["items"] if item["id"] == queued["id"])
    assert pending_card["outputs"] == queued["outputs"]
    assert api("generate/start", payload=direct_input)["id"] == queued["id"]
    assert api("generate/start", payload={**direct_input, "section_count": 4}, success=False)["error_code"] == "IDEMPOTENCY_CONFLICT"
    task_query = {"project_id": queued["id"]}
    assert api("project/detail", query=task_query, token=tokens[1], success=False)["error_code"] == "INPUT_INVALID"
    assert fixture("work", queued["job"]["job_id"]) == "worked"
    rendering = api("project/detail", query=task_query)
    assert rendering["status"] == "generating" and rendering["job"]["phase"] == "generate"
    assert len(rendering["sections"]) == 6
    assert rendering["confirmed_plan_hash"] == rendering["plan_hash"] and rendering["plan_hash"]
    assert fixture("work", rendering["job"]["job_id"]) == "worked"
    completed = api("project/detail", query=task_query)
    assert completed["status"] == "ready" and completed["section_count"] == 6
    assert api("generate/start", payload=direct_input)["render_hash"] == completed["render_hash"]
    assert len([item for item in api("project/lists")["items"] if item["title"] == direct_input["product_name"]]) == 1

    cancel_input = {**direct_input, "product_name": "Cancel before background planning", "idempotency_key": "http-direct-cancel"}
    queued = api("generate/start", payload=cancel_input)
    stopped = api("project/cancel", payload={"project_id": queued["id"], "expected_revision": queued["revision"]})
    assert stopped["status"] == stopped["job"]["state"] == "canceled"
    assert api("generate/start", payload=cancel_input)["status"] == "canceled"
    print("PASS single-submit six-panel creation across independent worker processes, deduplication, ownership and cancellation")

    creation = {
        "product_name": "Raspberry Pi 4", "selling_points": "双屏输出、千兆以太网\n内存：2 GB",
        "section_count": 4, "aspect_ratio": "16:9", "scene_mode": "original",
        "modules": ["brand", "hero", "details", "scene"],
    }
    pricing = api("generate/pricing", query={"aspect_ratio": "16:9", "scene_mode": "original"})
    assert pricing["planning"] is None and pricing["background"] is None
    for ratio, count in (("16:9", 4), ("9:16", 2)):
        queued = api("generate/start", payload={
            "idempotency_key": "http-modular-" + ratio.replace(":", "_"),
            "creation": {**creation, "aspect_ratio": ratio, "section_count": count},
            "images": [{"uri": uri}],
        })
        assert fixture("work", queued["job"]["job_id"]) == "worked"
        task_query = {"project_id": queued["id"]}
        rendering = api("project/detail", query=task_query)
        assert rendering["status"] == "generating"
        assert fixture("work", rendering["job"]["job_id"]) == "worked"
        output = api("project/detail", query=task_query)
        assert output["status"] == "ready", output["error_code"]
        assert output["result"]["template"] == "aplus_modular_v2" and not output["result"]["background_resource"]
        panels = output["result"]["sections"]
        assert {module for panel in panels for module in panel["modules"]} == set(creation["modules"])
        assert panels[0]["photo"]["source_crop_px"][0:2] == [0, 0]
        assert len({panel["sha256"] for panel in panels}) == count
        assert [line for panel in output["sections"] for block in panel["blocks"] for line in block["copy"]] == ["双屏输出", "千兆以太网"]
        assert len([panel for panel in panels if panel["scene_source"] == "original"]) == 1
        assert panels[0]["photo"]["output_box_px"][0] > 420 if ratio == "16:9" else panels[0]["photo"]["output_box_px"][1] < 500
        _, long_png = request(PREFIX + "project/preview", tokens[0], {**task_query, "render_hash": output["render_hash"]})
        with Image.open(BytesIO(long_png)) as image:
            assert image.size == ((1072, 2412) if ratio == "16:9" else (1080, 3840))
    spec_error = api("generate/start", payload={
        "idempotency_key": "http-missing-spec",
        "creation": {**creation, "selling_points": "千兆以太网", "modules": ["specification"]},
        "images": [{"uri": uri}],
    }, success=False)
    assert spec_error["error_code"] == "INPUT_INVALID"
    print("PASS modular creation at zero points, selected-module coverage across 4 or 2 screens, original photo, source copy and native aspect ratios")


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
