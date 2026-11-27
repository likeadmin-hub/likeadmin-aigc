"""Render a trusted product detail layout from locally staged assets."""

import argparse
import hashlib
import json
import os
import re
import shutil
import struct
import tempfile
import unicodedata
from dataclasses import dataclass
from io import BytesIO
from pathlib import Path

from fontTools.ttLib import TTFont
from PIL import Image, ImageCms, ImageDraw, ImageFont, ImageOps, __version__, features

WIDTH = 1080
HEIGHT = 1350
MAX_IMAGE_PIXELS = 24_000_000
MAX_IMAGE_BYTES = 20 * 1024 * 1024
TEMPLATE = "clean_tech_v1"
PROFILE = "detail_1080_v1"
IMAGE_FORMATS = ("JPEG", "PNG", "WEBP")
SAFE_ID = re.compile(r"[a-z][a-z0-9_-]{0,31}")
SAFE_IMAGE = re.compile(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,95}")
TEXT_PARTS = re.compile(r"[\u3400-\u9fff]|[^\S\n]+|[^\s\u3400-\u9fff]+")
SRGB = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB"))
# LittleCMS generates a profile with the current creation time. Fix that
# metadata so identical pixels and inputs give identical output files.
SRGB_BYTES = SRGB.tobytes()
SRGB_BYTES = SRGB_BYTES[:24] + struct.pack(">6H", 2000, 1, 1, 0, 0, 0) + SRGB_BYTES[36:]
Image.MAX_IMAGE_PIXELS = MAX_IMAGE_PIXELS


class LayoutError(ValueError):
    pass


@dataclass(frozen=True)
class Box:
    x: int
    y: int
    width: int
    height: int

    @property
    def bounds(self):
        return self.x, self.y, self.x + self.width, self.y + self.height


@dataclass(frozen=True)
class Theme:
    background: str
    foreground: str
    muted: str
    accent: str
    surface: str
    line: str


DARK = Theme("#101a24", "#f3f7f6", "#bac9d2", "#aeeacc", "#1b2a36", "#354957")
LIGHT = Theme("#edf1ef", "#142420", "#435b55", "#23624e", "#f8faf8", "#c3d6cc")


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def canonical(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def object_fields(value, required, optional=()):
    if not isinstance(value, dict) or not set(required) <= value.keys() <= set(required) | set(optional):
        raise LayoutError("布局字段不完整或含有未支持的字段")


def text_value(value, limit):
    if not isinstance(value, str) or not value.strip() or len(value) > limit:
        raise LayoutError(f"文字不能为空或超过 {limit} 个字符")
    if any(c != "\n" and unicodedata.category(c).startswith("C") for c in value):
        raise LayoutError("文字包含不可见控制字符")
    return unicodedata.normalize("NFC", value.strip())


def load_layout(document):
    object_fields(document, ("schema_version", "template", "output_profile", "sections"))
    if type(document["schema_version"]) is not int or document["schema_version"] != 1:
        raise LayoutError("不支持的布局版本")
    if document["template"] != TEMPLATE or document["output_profile"] != PROFILE:
        raise LayoutError("不支持的模板或尺寸")
    sections = document["sections"]
    if not isinstance(sections, list) or not 1 <= len(sections) <= 10:
        raise LayoutError("每套需要 1 至 10 屏")
    keys = set()
    normalized = []
    for section in sections:
        object_fields(section, ("key", "kind", "label", "title", "body"), ("photo", "rows"))
        key = section["key"]
        if not isinstance(key, str) or not SAFE_ID.fullmatch(key) or key in keys:
            raise LayoutError("分屏标识无效或重复")
        keys.add(key)
        kind = section["kind"]
        if kind not in ("photo", "cards", "table"):
            raise LayoutError(f"{key} 的版式未受支持")
        expected = "photo" if kind == "photo" else "rows"
        if set(section) & {"photo", "rows"} != {expected}:
            raise LayoutError(f"{key} 的素材与版式不一致")
        normalized_section = {"key": key, "kind": kind}
        for field, limit in (("label", 28), ("title", 100), ("body", 180)):
            normalized_section[field] = text_value(section[field], limit)
        if kind == "photo":
            photo = section["photo"]
            object_fields(photo, ("file",), ("crop",))
            filename = photo["file"]
            if not isinstance(filename, str) or not SAFE_IMAGE.fullmatch(filename):
                raise LayoutError(f"{key} 的素材文件名无效")
            crop = photo.get("crop", [0, 0, 1000, 1000])
            if not isinstance(crop, list) or len(crop) != 4 or any(type(v) is not int for v in crop):
                raise LayoutError(f"{key} 的裁切区域无效")
            if not (0 <= crop[0] < crop[2] <= 1000 and 0 <= crop[1] < crop[3] <= 1000):
                raise LayoutError(f"{key} 的裁切区域越界")
            normalized_section["photo"] = {"file": filename, "crop": crop}
        else:
            rows = section["rows"]
            limit = 2 if kind == "cards" else 4
            if not isinstance(rows, list) or not 1 <= len(rows) <= limit:
                raise LayoutError(f"{key} 的文案条目数量无效")
            for row in rows:
                object_fields(row, ("label", "value"))
            normalized_section["rows"] = [
                {"label": text_value(row["label"], 24), "value": text_value(row["value"], 72)}
                for row in rows
            ]
        normalized.append(normalized_section)
    return {**document, "sections": normalized}


class Fonts:
    def __init__(self, directory):
        self.paths = {
            "regular": directory / "NotoSansCJKsc-Regular.otf",
            "bold": directory / "NotoSansCJKsc-Bold.otf",
        }
        self.hashes = {}
        self.cmaps = {}
        self.instances = {}
        for weight, path in self.paths.items():
            self.hashes[weight] = sha256(path.read_bytes())
            with TTFont(path, lazy=True) as font:
                self.cmaps[weight] = set(font.getBestCmap())

    def get(self, weight, size):
        key = weight, size
        if key not in self.instances:
            self.instances[key] = ImageFont.truetype(
                self.paths[weight], size, layout_engine=ImageFont.Layout.BASIC
            )
        return self.instances[key]

    def draw(self, draw, text, box, weight, sizes, color, max_lines):
        missing = next((char for char in text if not char.isspace() and ord(char) not in self.cmaps[weight]), None)
        if missing:
            raise LayoutError(f"固定字体缺少字形 U+{ord(missing):04X}")
        for size in sizes:
            font = self.get(weight, size)
            lines = wrap_lines(text, font, box.width, max_lines)
            if not lines:
                continue
            spacing = round(size * 1.36)
            heights = []
            for line in lines:
                left, top, right, bottom = font.getbbox(line)
                heights.append(bottom - top)
            if any(i * spacing + height > box.height for i, height in enumerate(heights)):
                continue
            for i, line in enumerate(lines):
                left, top, _, _ = font.getbbox(line)
                draw.text((box.x - left, box.y + i * spacing - top), line, font=font, fill=color)
            return
        raise LayoutError("文字超出模板安全区域，请缩短文案")


def wrap_lines(text, font, width, max_lines):
    lines = []
    for paragraph in text.split("\n"):
        line = ""
        for chunk in TEXT_PARTS.findall(paragraph):
            if not line and chunk.isspace():
                continue
            candidate = (line + chunk).rstrip()
            left, _, right, _ = font.getbbox(candidate)
            if right - left <= width:
                line += chunk
                continue
            left, _, right, _ = font.getbbox(chunk)
            if not line.strip() or right - left > width:
                return []
            lines.append(line.rstrip())
            line = chunk
        lines.append(line.rstrip())
        if len(lines) > max_lines:
            return []
    return lines


def read_source(directory, filename):
    root = directory.resolve(strict=True)
    path = root / filename
    if path.is_symlink() or not path.is_file() or path.stat().st_size > MAX_IMAGE_BYTES:
        raise LayoutError("商品素材不可用或超出大小限制")
    raw = path.read_bytes()
    if len(raw) > MAX_IMAGE_BYTES:
        raise LayoutError("商品素材超出大小限制")
    with Image.open(BytesIO(raw), formats=IMAGE_FORMATS) as decoded:
        if decoded.width * decoded.height > MAX_IMAGE_PIXELS or getattr(decoded, "n_frames", 1) != 1:
            raise LayoutError("需要静态商品图，且像素量不得超过 2400 万")
        image = ImageOps.exif_transpose(decoded)
        # Preserve source color under the declared profile, and alpha where present.
        alpha = image.convert("RGBA").getchannel("A") if image.has_transparency_data else None
        profile = image.info.get("icc_profile")
        if profile:
            input_image = image if image.mode in ("RGB", "CMYK", "LAB", "L") else image.convert("RGB")
            image = ImageCms.profileToProfile(input_image, BytesIO(profile), SRGB, outputMode="RGB")
        elif image.mode == "CMYK":
            raise LayoutError("CMYK 素材缺少色彩配置")
        else:
            image = image.convert("RGB")
        if alpha is not None:
            image.putalpha(alpha)
        return image, sha256(raw)


def put_photo(canvas, photo, source, source_hash):
    stage = Box(76, 534, 928, 672)
    crop = [value * side // 1000 for value, side in zip(photo["crop"], [source.width, source.height] * 2)]
    if crop[0] >= crop[2] or crop[1] >= crop[3]:
        raise LayoutError("商品裁切区域太小")
    sample = source.crop(crop)
    if sample.width > stage.width or sample.height > stage.height:
        sample = ImageOps.contain(sample, (stage.width, stage.height), Image.Resampling.LANCZOS)
    x = stage.x + (stage.width - sample.width) // 2
    y = stage.y + (stage.height - sample.height) // 2
    if sample.mode == "RGBA":
        canvas.paste(sample, (x, y), sample.getchannel("A"))
    else:
        canvas.paste(sample, (x, y))
    return {
        "source_sha256": source_hash,
        "source_crop_px": crop,
        "output_box_px": [x, y, x + sample.width, y + sample.height],
        "composition": "original_rgb_with_alpha" if sample.mode == "RGBA" else "original_rgb",
    }


def render_section(section, fonts, sources, index):
    theme = DARK if index % 2 == 1 else LIGHT
    canvas = Image.new("RGB", (WIDTH, HEIGHT), theme.background)
    draw = ImageDraw.Draw(canvas)
    draw.rectangle((0, 0, WIDTH, 12), fill=theme.accent)
    draw.line((76, 1246, 1004, 1246), fill=theme.line, width=2)
    fonts.draw(draw, section["label"], Box(76, 86, 928, 55), "bold", (36,), theme.accent, 1)
    fonts.draw(draw, section["title"], Box(76, 170, 928, 177), "bold", (78, 72, 66, 60), theme.foreground, 2)
    fonts.draw(draw, section["body"], Box(76, 373, 928, 150), "regular", (42, 38, 36), theme.muted, 3)
    if section["kind"] == "photo":
        draw.rectangle(Box(68, 526, 944, 688).bounds, fill=theme.surface, outline=theme.line, width=2)
        photo = section["photo"]
        projection = put_photo(canvas, photo, *sources[photo["file"]])
        return canvas, projection
    rows = section["rows"]
    if section["kind"] == "cards":
        gap = 24
        width = (928 - gap) // 2 if len(rows) == 2 else 928
        for i, row in enumerate(rows):
            x = 76 + i * (width + gap)
            draw.rounded_rectangle((x, 568, x + width, 1176), 30, fill=theme.surface, outline=theme.line, width=2)
            for offset in (0, 72, 144):
                draw.line((x + 40, 718 + offset, x + width - 40, 718 + offset), fill=theme.line, width=2)
            draw.rectangle((x + 40, 657, x + 126, 671), fill=theme.accent)
            fonts.draw(draw, row["label"], Box(x + 40, 892, width - 80, 115), "bold", (48, 44, 40), theme.foreground, 2)
            fonts.draw(draw, row["value"], Box(x + 40, 1015, width - 80, 131), "regular", (38, 36), theme.muted, 3)
    else:
        draw.rounded_rectangle((76, 568, 1004, 1176), 30, fill=theme.surface, outline=theme.line, width=2)
        for i, row in enumerate(rows):
            y = 602 + i * 140
            if i:
                draw.line((112, y - 12, 968, y - 12), fill=theme.line, width=2)
            fonts.draw(draw, row["label"], Box(112, y + 18, 208, 104), "bold", (40, 36), theme.accent, 2)
            fonts.draw(draw, row["value"], Box(345, y + 18, 623, 104), "regular", (40, 36), theme.foreground, 2)
    return canvas, None


def read_export(directory, expected_hash):
    """Resolve the long image only for the render version requested by the caller."""
    report = json.loads((directory / "manifest.json").read_bytes())
    if report["render_hash"] != expected_hash:
        raise LayoutError("导出版本已过期")
    path = directory / "long-image.png"
    if sha256(path.read_bytes()) != report["long_image"]["sha256"]:
        raise LayoutError("长图文件校验失败")
    return path


def render(document, assets, fonts_directory, output):
    layout = load_layout(document)
    fonts = Fonts(fonts_directory)
    filenames = {section["photo"]["file"] for section in layout["sections"] if "photo" in section}
    if len(filenames) > 5:
        raise LayoutError("每套最多使用 5 张商品图")
    sources = {name: read_source(assets, name) for name in sorted(filenames)}
    identity = {
        "layout": layout,
        "assets": {name: source_hash for name, (_, source_hash) in sources.items()},
        "fonts": fonts.hashes,
        "renderer": sha256(Path(__file__).read_bytes()),
        "pillow": __version__,
        "freetype": features.version_module("freetype2"),
        "littlecms": features.version_module("littlecms2"),
        "jpeg": features.version_codec("jpg"),
        "zlib": features.version_codec("zlib"),
    }
    render_hash = sha256(canonical(identity))
    output.mkdir(parents=True, exist_ok=True)
    result = output / render_hash
    if result.is_dir():
        read_export(result, render_hash)
        return result

    work = Path(tempfile.mkdtemp(prefix=".render-", dir=output))
    try:
        long_image = Image.new("RGB", (WIDTH, HEIGHT * len(layout["sections"])))
        manifest = {"render_hash": render_hash, "sections": [], "profile": PROFILE, "template": TEMPLATE}
        for index, section in enumerate(layout["sections"], 1):
            try:
                raster, photo = render_section(section, fonts, sources, index)
            except LayoutError as error:
                raise LayoutError(f"{section['key']}: {error}") from error
            name = f"{index:02d}-{section['key']}.png"
            path = work / name
            raster.save(path, icc_profile=SRGB_BYTES)
            with Image.open(path, formats=("PNG",)) as saved:
                saved.load()
                if saved.size != (WIDTH, HEIGHT):
                    raise LayoutError(f"{section['key']}: 分屏文件尺寸异常")
                long_image.paste(saved, (0, (index - 1) * HEIGHT))
            manifest["sections"].append({
                "key": section["key"], "file": name, "sha256": sha256(path.read_bytes()),
                "width": WIDTH, "height": HEIGHT, "photo": photo,
            })
        path = work / "long-image.png"
        long_image.save(path, icc_profile=SRGB_BYTES)
        manifest["long_image"] = {"file": path.name, "sha256": sha256(path.read_bytes()),
                                  "width": long_image.width, "height": long_image.height}
        (work / "copy.json").write_bytes(canonical(layout))
        (work / "manifest.json").write_bytes(canonical(manifest))
        try:
            os.rename(work, result)
        except OSError:
            if not result.is_dir():
                raise
            read_export(result, render_hash)
        return result
    finally:
        if work.is_dir():
            shutil.rmtree(work)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("layout", "assets", "fonts", "output"):
        parser.add_argument(f"--{name}", type=Path, required=True)
    args = parser.parse_args()
    try:
        result = render(json.loads(args.layout.read_bytes()), args.assets, args.fonts, args.output)
        print(result)
    except (LayoutError, OSError, ValueError, KeyError, ImageCms.PyCMSError, Image.DecompressionBombError) as error:
        parser.exit(1, f"渲染失败：{error}\n")


if __name__ == "__main__":
    main()
