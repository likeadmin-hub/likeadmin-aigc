"""Run the product detail render milestone on a licensed, real product photograph."""

import argparse
import copy
import hashlib
import json
import subprocess
import sys
from pathlib import Path

from PIL import Image, ImageChops, ImageCms, ImageOps
from io import BytesIO

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "app/apps/aigc_product_detail/worker"))

from render import LayoutError, has_readable_text, read_export, render


def check(condition, message):
    if not condition:
        raise AssertionError(message)


def same_pixels(first, second):
    return first.size == second.size and ImageChops.difference(first, second).getbbox() is None


def row(label, value):
    return {"label": label, "value": value}


def check_art_ocr():
    def word(line, left, top, width, height, confidence, text):
        return "\t".join(map(str, (5, 1, 1, 1, line, 1, left, top, width, height, confidence, text)))

    texture = [word(1, 50, 80, 20, 18, 86, "wh"), word(2, 350, 460, 14, 15, 90, "if"),
               word(3, 210, 400, 40, 15, 57, "NESS"), word(3, 440, 400, 24, 17, 91, "it")]
    check(not has_readable_text(texture, 12), "Knit texture fragments must not discard marketplace artwork")
    check(has_readable_text([word(1, 90, 40, 142, 26, 96, "Comforter")], 12), "Readable marketplace copy must still be blocked")
    grouped = [word(1, 100, 50, 20, 24, 77, "12"), word(1, 133, 51, 30, 23, 76, "kg")]
    check(has_readable_text(grouped, 12), "Adjacent words with a readable numeric claim must still be blocked")


def layout_from_sample(sample):
    source = sample["photo"]["file"]
    facts = sample["facts"]
    layouts = [
        ("photo", "商品概览", {"photo": {"file": source}}),
        ("cards", "双屏连接", {"rows": [row("主屏", "工作区"), row("副屏", "参考资料")]}),
        ("photo", "板载细节", {"photo": {"file": source, "crop": [361, 593, 745, 892]}}),
        ("cards", "网络连接", {"rows": [row("有线", "千兆以太网"), row("无线", "双频无线网络")]}),
        ("table", "规格参数", {"rows": [row("处理器", facts["cpu"]["value"]), row("内存", facts["memory"]["value"]), row("USB", facts["usb"]["value"])]}),
        ("table", "使用准备", {"rows": [row("供电", "USB-C 电源"), row("系统", "装有 Raspberry Pi OS 的 microSD 卡"), row("操控", "键盘与鼠标"), row("显示", "micro HDMI 线缆")]}),
    ]
    sections = []
    for source_section, (kind, label, fields) in zip(sample["sections"], layouts, strict=True):
        sections.append({"key": source_section["id"], "kind": kind, "label": label,
                         "title": source_section["title"], "body": source_section["body"], **fields})
    # The supplied photo shows the underside. Describe the visible slot, and keep
    # the independently sourced USB counts for the specification table.
    sections[2]["title"] = "看清 microSD 卡槽"
    sections[2]["body"] = "主板背面设有 microSD 卡槽。图片为商品原图裁切。"
    return {"schema_version": 1, "template": "clean_tech_v1", "output_profile": "detail_1080_v1", "sections": sections}


def inspect_output(directory, original, source_sha):
    manifest = json.loads((directory / "manifest.json").read_bytes())
    long_path = read_export(directory, directory.name)
    with Image.open(long_path) as long_image:
        check(long_image.size == (1080, 8100) and long_image.format == "PNG", "Long image dimensions or format")
        records = manifest["sections"]
        check([item["key"] for item in records] == [f"s{i:02d}" for i in range(1, 7)], "Wrong screen order")
        for i, section in enumerate(records):
            path = directory / section["file"]
            check(hashlib.sha256(path.read_bytes()).hexdigest() == section["sha256"], "Section checksum changed")
            with Image.open(path) as image:
                check(image.size == (1080, 1350) and image.format == "PNG", "Section dimensions or format")
                check(same_pixels(image, long_image.crop((0, i * 1350, 1080, (i + 1) * 1350))),
                      f"{section['key']} does not match the long image")
                photo = section["photo"]
                if photo:
                    check(photo["source_sha256"] == source_sha, "Photo identity changed")
                    left, top, right, bottom = photo["output_box_px"]
                    size = (right - left, bottom - top)
                    expected = original.crop(photo["source_crop_px"]).resize(size, Image.Resampling.LANCZOS)
                    check(same_pixels(expected, image.crop(photo["output_box_px"])), "Product was altered or covered")
        return manifest


def main():
    check_art_ocr()
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("sample", "fonts", "output"):
        parser.add_argument(f"--{name}", type=Path, required=True)
    args = parser.parse_args()
    sample = json.loads((args.sample / "sample-input.json").read_bytes())
    source_path = args.sample / sample["photo"]["file"]
    source_sha = hashlib.sha256(source_path.read_bytes()).hexdigest()
    check(source_sha == sample["photo"]["sha256"], "Fixture source checksum mismatch")
    with Image.open(source_path) as jpeg:
        original = ImageOps.exif_transpose(jpeg)
        profile = original.info.get("icc_profile")
        if profile:
            original = ImageCms.profileToProfile(original, BytesIO(profile), ImageCms.createProfile("sRGB"), outputMode="RGB")
        else:
            original = original.convert("RGB")

    layout = layout_from_sample(sample)
    first = render(layout, args.sample, args.fonts, args.output)
    baseline = inspect_output(first, original, source_sha)
    # Edit copy on a photo screen, and also run the original fixture's edit case.
    edited = copy.deepcopy(layout)
    edited["sections"][0]["body"] = "面向日常桌面项目的单板计算机。"
    edit_case = sample["edit_case"]
    section = next(section for section in edited["sections"] if section["key"] == edit_case["section"])
    check(section[edit_case["field"]] == edit_case["before"], "Unexpected starting copy")
    section[edit_case["field"]] = edit_case["after"]
    second = render(edited, args.sample, args.fonts, args.output)
    revised = inspect_output(second, original, source_sha)
    check(first != second, "Edited text kept the old render version")
    check(baseline["long_image"]["sha256"] != revised["long_image"]["sha256"], "Long image did not change")
    for old, new in zip(baseline["sections"], revised["sections"], strict=True):
        check((old["sha256"] != new["sha256"]) == (old["key"] in {"s01", "s02"}), "Edit affected unexpected screens")

    try:
        read_export(first, second.name)
    except LayoutError:
        pass
    else:
        raise AssertionError("Old export was accepted for the current render")

    reject = copy.deepcopy(edited)
    reject["sections"][0]["title"] = "超长标题" * 24
    before_files = set(args.output.iterdir())
    try:
        render(reject, args.sample, args.fonts, args.output)
    except LayoutError as error:
        check("s01" in str(error) and "超出" in str(error), "Wrong overflow error")
    else:
        raise AssertionError("Overflow reached export")
    check(set(args.output.iterdir()) == before_files, "Failed render published files")
    check(render(edited, args.sample, args.fonts, args.output) == second, "Identical edit rendered a second version")

    preview = Image.new("RGB", (1080, 900), "#101a24")
    for i, section in enumerate(revised["sections"]):
        with Image.open(second / section["file"]) as panel:
            preview.paste(panel.resize((360, 450), Image.Resampling.LANCZOS), (360 * (i % 3), 450 * (i // 3)))
    preview.save(args.output / "preview.jpg", quality=92)
    result = {
        "verified_commit": subprocess.check_output(["git", "-C", str(ROOT), "rev-parse", "HEAD"], text=True).strip(),
        "source_sha256": source_sha, "original_version": first.name, "edited_version": second.name,
        "verified": ["原图归属及商品区域像素", "两处编辑带来新的排版", "其余分屏保持一致",
                     "逐屏像素与长图拼接一致", "拒绝用旧导出满足当前版本", "文字溢出阻断", "相同输入复用"],
    }
    (args.output / "acceptance.json").write_text(json.dumps(result, ensure_ascii=False, indent=2) + "\n")
    print(json.dumps(result, ensure_ascii=False))


if __name__ == "__main__":
    main()
