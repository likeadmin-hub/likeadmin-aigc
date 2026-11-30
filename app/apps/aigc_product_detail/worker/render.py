"""Render a trusted product detail layout from locally staged assets."""

import argparse
import hashlib
import json
import os
import re
import shutil
import struct
import subprocess
import tempfile
import unicodedata
from dataclasses import dataclass
from io import BytesIO
from pathlib import Path

from fontTools.ttLib import TTFont
from PIL import Image, ImageCms, ImageDraw, ImageFont, ImageOps, ImageStat, __version__, features

WIDTH = 1080
HEIGHT = 1350
MAX_IMAGE_PIXELS = 24_000_000
MAX_IMAGE_BYTES = 20 * 1024 * 1024
TEMPLATE = "clean_tech_v1"
MODULAR = "aplus_modular_v2"
GENERATED = "aplus_generated_v3"
MODULES = {"brand", "hero", "details", "scene", "specification"}
PROFILE = "detail_1080_v1"
RATIOS = {"1:1", "2:3", "3:2", "3:4", "4:3", "4:5", "5:4", "9:16", "16:9", "21:9", "9:21", "1:2", "2:1"}
FONT_FAMILIES = {"ar": "NotoSansArabic", "hi": "NotoSansDevanagari", "th": "NotoSansThai",
                 "ja": "NotoSansCJKjp", "ko": "NotoSansCJKkr", "zh-Hant": "NotoSansCJKtc",
                 "ru": "NotoSans", "tr": "NotoSans", "id": "NotoSans", "vi": "NotoSans"}
IMAGE_FORMATS = ("JPEG", "PNG", "WEBP")
SAFE_ID = re.compile(r"[a-z][a-z0-9_-]{0,31}")
SAFE_IMAGE = re.compile(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,95}")
TEXT_PARTS = re.compile(r"[\u3400-\u9fff]|[^\S\n]+|[^\s\u3400-\u9fff]+")
OCR_LANGUAGES = {"zh": "chi_sim", "zh-Hant": "chi_tra", "ja": "jpn", "ko": "kor",
                 "ru": "rus", "ar": "ara", "hi": "hin", "th": "tha"}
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
    object_fields(document, ("schema_version", "template", "output_profile", "sections"),
                  ("aspect_ratio", "language", "logos", "background", "background_section", "generated", "reference_panels"))
    template = document["template"]
    modular = template in (MODULAR, GENERATED)
    if (type(document["schema_version"]) is not int or document["schema_version"] !=
        (3 if template == GENERATED else 2 if modular else 1)
        or template not in (TEMPLATE, MODULAR, GENERATED) or document["output_profile"] != PROFILE):
        raise LayoutError("不支持的模板或尺寸")
    ratio = document.get("aspect_ratio", "4:5")
    if not isinstance(ratio, str) or ratio not in RATIOS:
        raise LayoutError("不支持的画面比例")
    logos = document.get("logos", [])
    if not isinstance(logos, list) or len(logos) > 5 or any(
        not isinstance(name, str) or not re.fullmatch(r"logo-[1-5]\.img", name) for name in logos
    ) or len(logos) != len(set(logos)):
        raise LayoutError("品牌 Logo 引用无效")
    if document.get("background", "background.img") != "background.img":
        raise LayoutError("背景素材引用无效")
    sections = document["sections"]
    if not isinstance(sections, list) or not 1 <= len(sections) <= 10:
        raise LayoutError("每套需要 1 至 10 屏")
    keys = set()
    normalized = []
    for section in sections:
        optional = ("photo", "composition", "blocks") if modular else ("photo", "rows")
        if template == GENERATED:
            optional += ("direction", "style")
        object_fields(section, ("key", "kind", "label", "title", "body"), optional)
        key = section["key"]
        if not isinstance(key, str) or not SAFE_ID.fullmatch(key) or key in keys:
            raise LayoutError("分屏标识无效或重复")
        keys.add(key)
        kind = section["kind"]
        if kind not in (("photo",) if modular else ("photo", "cards", "table")):
            raise LayoutError(f"{key} 的版式未受支持")
        expected = "photo" if kind == "photo" else "rows"
        if set(section) & {"photo", "rows"} != {expected}:
            raise LayoutError(f"{key} 的素材与版式不一致")
        normalized_section = {"key": key, "kind": kind}
        for field, limit in (("label", 28), ("title", 100), ("body", 2100 if modular else 180)):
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
        if modular:
            composition = section.get("composition")
            blocks = section.get("blocks")
            if not isinstance(blocks, list) or not 1 <= len(blocks) <= len(MODULES):
                raise LayoutError(f"{key} 的内容模块无效")
            modules = set()
            normalized_blocks = []
            for block in blocks:
                object_fields(block, ("module", "label", "copy"))
                module = block["module"]
                if not isinstance(module, str) or module not in MODULES or module in modules:
                    raise LayoutError(f"{key} 的模块无效或重复")
                modules.add(module)
                copy = block["copy"]
                if not isinstance(copy, list) or len(copy) > 4:
                    raise LayoutError(f"{key} 的模块文案无效")
                normalized_blocks.append({"module": module, "label": text_value(block["label"], 28),
                                          "copy": [text_value(line, 1000) for line in copy]})
            if composition != ("cover" if not normalized else blocks[0]["module"]):
                raise LayoutError(f"{key} 的构图无效")
            normalized_section.update(composition=composition, blocks=normalized_blocks)
        normalized.append(normalized_section)
    if modular and ("background" in document or "background_section" in document):
        target = next((panel for panel in normalized if panel["key"] == document.get("background_section")), None)
        if "background" not in document or not target or not any(block["module"] == "scene" for block in target["blocks"]):
            raise LayoutError("场景背景必须绑定到一张使用场景分屏")
    if not modular and "background_section" in document:
        raise LayoutError("背景归属与模板不匹配")
    if template == GENERATED:
        generated = document.get("generated")
        reference_panels = document.get("reference_panels", [])
        if (not isinstance(generated, dict) or set(generated) != keys
            or any(filename != f"generated-{key}.img" for key, filename in generated.items())
            or "background" in document or not isinstance(reference_panels, list)
            or any(not isinstance(key, str) or key not in keys for key in reference_panels)):
            raise LayoutError("必须为每一屏提供一张独立生图结果")
    elif "generated" in document or "reference_panels" in document:
        raise LayoutError("生图结果与模板不匹配")
    return {**document, "sections": normalized}


class Fonts:
    def __init__(self, directory, language="zh"):
        self.paths = {
            "regular": directory / "NotoSansCJKsc-Regular.otf",
            "bold": directory / "NotoSansCJKsc-Bold.otf",
        }
        self.rtl = language == "ar"
        self.engine = ImageFont.Layout.BASIC
        family = FONT_FAMILIES.get(language)
        if family:
            for weight, suffix in (("regular", "Regular"), ("bold", "Bold")):
                for extension in ("otf", "ttf"):
                    alternative = directory / f"{family}-{suffix}.{extension}"
                    if alternative.is_file():
                        self.paths[weight] = alternative
                        break
        if language in ("ar", "hi", "th"):
            if not features.check_feature("raqm"):
                raise LayoutError("当前语言需要支持复杂文字排版的渲染环境")
            self.engine = ImageFont.Layout.RAQM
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
                self.paths[weight], size, layout_engine=self.engine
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
                right = font.getbbox(line)[2]
                x = box.x + box.width - right if self.rtl else box.x - left
                draw.text((x, box.y + i * spacing - top), line, font=font, fill=color)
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


def put_photo(canvas, photo, source, source_hash, stage=Box(76, 534, 928, 672), upscale=False):
    crop = [value * side // 1000 for value, side in zip(photo["crop"], [source.width, source.height] * 2)]
    if crop[0] >= crop[2] or crop[1] >= crop[3]:
        raise LayoutError("商品裁切区域太小")
    sample = source.crop(crop)
    if upscale or sample.width > stage.width or sample.height > stage.height:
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


def render_section(section, fonts, sources, index, brand, background):
    theme = DARK if index % 2 == 1 else LIGHT
    canvas = Image.new("RGB", (WIDTH, HEIGHT), theme.background)
    if background is not None:
        surface = ImageOps.fit(background.convert("RGB"), canvas.size, Image.Resampling.LANCZOS)
        canvas = Image.blend(canvas, surface, .19)
    draw = ImageDraw.Draw(canvas)
    for position, image in enumerate(brand):
        scaled = ImageOps.contain(image, (124, 42), Image.Resampling.LANCZOS)
        x = 1004 - position * 140 - scaled.width
        canvas.paste(scaled, (x, 30), scaled.getchannel("A") if scaled.mode == "RGBA" else None)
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


MODULAR_THEMES = {
    "cover": Theme("#181b20", "#fbf5ee", "#d2c7bd", "#ffbd8a", "#292e35", "#4c4b4c"),
    "brand": Theme("#181b20", "#fbf5ee", "#d2c7bd", "#ffbd8a", "#292e35", "#4c4b4c"),
    "hero": Theme("#f5eee6", "#251c19", "#615046", "#a94429", "#fcf8f1", "#d9c6b6"),
    "details": Theme("#22252a", "#fbf5ee", "#cbc4bd", "#fac195", "#32363d", "#555257"),
    "scene": Theme("#ede3d5", "#251c19", "#5d4c42", "#a94429", "#f6efe4", "#ccbbab"),
    "specification": Theme("#eceae5", "#28211e", "#655953", "#8b472f", "#f8f6f2", "#d7cbc2"),
}


def inset(box, size):
    return Box(box.x + size, box.y + size, box.width - size * 2, box.height - size * 2)


def draw_feature_mark(draw, x, y, size, color, text):
    weight = max(1, size // 12)
    mid = y + size // 2
    if re.search(r"降噪|降躁|noise|ruido|bruit|geräusch|ノイズ|소음", text, re.I):
        trace = (.55, .20, .83, .28, .70, .44, .59, .49, .53)
        points = [(x + i * size // (len(trace) - 1), y + round(value * size)) for i, value in enumerate(trace)]
        draw.line(points, fill=color, width=weight, joint="curve")
    elif re.search(r"环绕|環繞|立体声|立體聲|surround|stereo|stéréo|サラウンド|서라운드", text, re.I):
        for offset in (0, size // 5):
            draw.arc((x + offset, y + offset, x + size - offset, y + size - offset), 18, 343,
                     fill=color, width=weight)
        dot = max(1, size // 10)
        draw.ellipse((x + size // 2 - dot, mid - dot, x + size // 2 + dot, mid + dot), fill=color)
    else:
        draw.polygon([(x, mid), (x + size // 2, y), (x + size, mid), (x + size // 2, y + size)], outline=color, width=weight)


def render_modular(section, dimensions, fonts, sources, brand, background):
    width, height = dimensions
    theme = MODULAR_THEMES[section["composition"]]
    canvas = Image.new("RGB", dimensions, theme.background)
    unit = min(width, height)
    padding = max(16, round(unit * .060))
    gutter = max(12, round(unit * .043))
    wide = width / height >= 1.1
    if wide:
        copy_width = round(width * .40) - padding
        copy = Box(padding, padding, copy_width, height - 2 * padding)
        start = copy.x + copy.width + gutter
        visual = Box(start, padding, width - start - padding, height - 2 * padding)
    else:
        visual = Box(padding, padding, width - 2 * padding, round(height * .54) - padding)
        start = visual.y + visual.height + gutter
        copy = Box(padding, start, width - 2 * padding, height - start - padding)

    modules = {block["module"] for block in section["blocks"]}
    treatment = section["composition"]
    draw = ImageDraw.Draw(canvas)
    stage_radius = max(12, round(unit * .038))
    if treatment != "hero":
        draw.rounded_rectangle(visual.bounds, stage_radius, fill=theme.surface, outline=theme.line, width=2)
    scene = inset(visual, max(4, gutter // 4))
    if background is not None:
        environment = ImageOps.fit(background.convert("RGB"), (scene.width, scene.height), Image.Resampling.LANCZOS)
        mask = Image.new("L", environment.size)
        ImageDraw.Draw(mask).rounded_rectangle((0, 0, environment.width, environment.height), stage_radius - 3, fill=255)
        canvas.paste(environment, (scene.x, scene.y), mask)
    elif "scene" in modules:
        # A quiet tabletop setting made from simple shapes. The original product is placed above it.
        top = scene.y + round(scene.height * .66)
        draw.rounded_rectangle((scene.x, top, scene.x + scene.width, scene.y + scene.height), stage_radius - 3, fill="#bca58f")
        draw.line((scene.x + gutter, top, scene.x + scene.width - gutter, top), fill="#826e5b", width=2)
        lx = scene.x + round(scene.width * .14)
        ly = scene.y + round(scene.height * .24)
        draw.line((lx, ly, lx, top), fill="#8e7865", width=max(3, gutter // 5))
        draw.line((lx - gutter, top, lx + gutter, top), fill="#8e7865", width=max(3, gutter // 5))
        draw.polygon([(lx - gutter, ly), (lx + gutter, ly), (lx + 2 * gutter, ly + gutter), (lx - 2 * gutter, ly + gutter)],
                     fill="#c19773")
    elif "hero" in modules and treatment == "hero":
        # These arcs are a graphic motif. They carry no measurement or direction labels.
        for offset in (1, 2, 3):
            edge = inset(scene, offset * max(4, gutter // 2))
            draw.arc(edge.bounds, 186, 354, fill=theme.line, width=max(1, gutter // 7))
    elif treatment in ("brand", "cover"):
        accent = inset(scene, max(8, gutter))
        draw.rounded_rectangle(accent.bounds, stage_radius, outline=theme.line, width=2)

    photo = section["photo"]
    product = inset(visual, max(13, round(unit * .067)))
    detail = None
    if treatment == "details":
        if wide:
            extent = round(product.width * .56)
            detail = Box(product.x + extent + gutter // 2, product.y, product.width - extent - gutter // 2, product.height)
            product = Box(product.x, product.y, extent, product.height)
        else:
            extent = round(product.height * .56)
            detail = Box(product.x, product.y + extent + gutter // 2, product.width, product.height - extent - gutter // 2)
            product = Box(product.x, product.y, product.width, extent)
    elif "details" in modules:
        edge = min(product.width, product.height) // 4
        detail = Box(visual.x + visual.width - edge - gutter // 2, visual.y + visual.height - edge - gutter // 2, edge, edge)
        product = Box(product.x, product.y, product.width, min(product.height, detail.y - product.y - 4))
    elif "scene" in modules:
        # Leave the environment readable alongside an opaque product photograph.
        offset = round(product.width * .22)
        product = Box(product.x + offset, product.y, product.width - offset, product.height)
    projection = put_photo(canvas, photo, *sources[photo["file"]], stage=product, upscale=True)
    if detail is not None:
        draw.rounded_rectangle(detail.bounds, max(4, stage_radius // 3), fill=theme.surface, outline=theme.accent, width=2)
        put_photo(canvas, {**photo, "crop": [180, 390, 930, 975]}, *sources[photo["file"]], stage=inset(detail, 5), upscale=True)

    # A localized kicker introduces the cover. On other screens the module is the headline.
    y = copy.y + (round(copy.height * .23) if wide and treatment == "cover" and len(modules) == 1 else 0)
    kicker_size = max(14, round(unit * .033))
    if section["composition"] == "cover":
        fonts.draw(draw, section["label"], Box(copy.x, y, copy.width, kicker_size * 2), "bold",
                   range(kicker_size, 9, -1), theme.accent, 2)
        y += kicker_size * 2
    title_height = round(copy.height * (.25 if len(section["title"]) <= 14 else .35))
    title_size = max(24, round(unit * .086))
    draw_modular_copy(fonts, draw, section["title"], Box(copy.x, y, copy.width, title_height),
                      "bold", title_size, theme.foreground, 3)
    y += title_height
    draw.rectangle((copy.x, y, copy.x + min(copy.width, gutter * 3), y + max(2, gutter // 5)), fill=theme.accent)
    y += max(8, gutter // 2)

    lines = []
    for i, block in enumerate(section["blocks"]):
        if i:
            lines.append((block["label"], "bold", None))
        lines.extend((line, "regular", block["module"]) for line in block["copy"])
    if not lines and section["composition"] != "cover":
        lines.append((section["body"], "regular", None))
    logo_height = 0
    if "brand" in modules and brand:
        logo_height = max(18, round(unit * .06))
        size = min(copy.width // len(brand), round(unit * .23))
        for index, image in enumerate(brand):
            logo = ImageOps.contain(image, (size - 4, logo_height), Image.Resampling.LANCZOS)
            x = copy.x + index * size
            canvas.paste(logo, (x, copy.y + copy.height - logo_height),
                         logo.getchannel("A") if logo.mode == "RGBA" else None)
    available = copy.y + copy.height - y - (logo_height + 3 if logo_height else 0)
    if lines and available > 0:
        line_height = min(available // len(lines), max(48, round(unit * .145)))
        for line, weight, module in lines:
            size = min(max(15, round(unit * .054)), max(9, round(line_height * .50)))
            if line_height >= 14:
                label = Box(copy.x, y + 1, copy.width, line_height - 2)
                if module == "hero" and line_height >= 42:
                    margin = max(8, gutter // 2)
                    tile = Box(copy.x, y, copy.width, line_height - max(6, margin // 2))
                    draw.rounded_rectangle(tile.bounds, margin, fill=theme.surface, outline=theme.line, width=2)
                    mark = min(30, tile.height // 2)
                    mark_x = tile.x + margin
                    mark_y = tile.y + (tile.height - mark) // 2
                    draw_feature_mark(draw, mark_x, mark_y, mark, theme.accent, line)
                    offset = mark_x + mark + margin - tile.x
                    label = Box(tile.x + offset, tile.y + margin, tile.width - offset - margin, tile.height - margin * 2)
                    weight = "bold"
                draw_modular_copy(fonts, draw, line, label,
                                  weight, size, theme.accent if weight == "bold" else theme.foreground, 3)
            y += line_height
    return canvas, projection


def draw_modular_copy(fonts, draw, text, box, weight, size, color, max_lines):
    sizes = tuple(range(size, 8, -1))
    try:
        fonts.draw(draw, text, box, weight, sizes, color, max_lines)
    except LayoutError as error:
        if not str(error).startswith("文字超出"):
            raise
        # Long source passages stay in the download copy. Fit a visible excerpt in the artwork.
        font = fonts.get(weight, sizes[-1])
        length = min(len(text) - 1, box.width * max_lines // 6)
        while length > 0:
            excerpt = text[:length].rstrip() + "…"
            if wrap_lines(excerpt, font, box.width, max_lines):
                try:
                    fonts.draw(draw, excerpt, box, weight, sizes[-1:], color, max_lines)
                    return
                except LayoutError as fit_error:
                    if not str(fit_error).startswith("文字超出"):
                        raise
            length -= 1
        raise error


def output_dimensions(ratio):
    x, y = (int(value) for value in ratio.split(":"))
    scale = min(WIDTH // x, 1920 // y)
    return x * scale, y * scale


def fit_section(raster, dimensions, projection):
    if raster.size == dimensions:
        return raster
    content = ImageOps.contain(raster, dimensions, Image.Resampling.LANCZOS)
    x = (dimensions[0] - content.width) // 2
    y = (dimensions[1] - content.height) // 2
    canvas = Image.new("RGB", dimensions, raster.getpixel((0, 25)))
    canvas.paste(content, (x, y))
    if projection:
        projection["output_box_px"] = [
            origin + round(value * size / baseline)
            for value, origin, size, baseline in zip(
                projection["output_box_px"], (x, y) * 2, content.size * 2, raster.size * 2
            )
        ]
    return canvas


def read_export(directory, expected_hash):
    """Resolve the long image only for the render version requested by the caller."""
    report = json.loads((directory / "manifest.json").read_bytes())
    if report["render_hash"] != expected_hash:
        raise LayoutError("导出版本已过期")
    path = directory / "long-image.png"
    if sha256(path.read_bytes()) != report["long_image"]["sha256"]:
        raise LayoutError("长图文件校验失败")
    return path


def fit_generated(source, dimensions):
    return ImageOps.fit(source.convert("RGB"), dimensions, Image.Resampling.LANCZOS)


def art_contains_text(image, language):
    tool = os.environ.get("AIGC_PRODUCT_DETAIL_TESSERACT") or shutil.which("tesseract")
    if not tool:
        return None
    languages = ["eng"]
    if language in OCR_LANGUAGES:
        languages.append(OCR_LANGUAGES[language])
    scan = ImageOps.contain(image.convert("L"), (1500, 1500), Image.Resampling.LANCZOS)
    encoded = BytesIO()
    scan.save(encoded, format="PNG")
    try:
        available = subprocess.run([tool, "--list-langs"], check=True, capture_output=True, text=True, timeout=3)
        if not set(languages).issubset(available.stdout.splitlines()):
            return None
        result = subprocess.run([tool, "stdin", "stdout", "-l", "+".join(languages), "--psm", "11", "tsv"],
                                input=encoded.getvalue(), check=True, capture_output=True, timeout=12)
    except (OSError, subprocess.SubprocessError):
        return None
    rows = result.stdout.decode("utf-8", errors="replace").splitlines()
    if not rows or not rows[0].startswith("level\tpage_num\t"):
        return None
    return has_readable_text(rows[1:], max(10, round(scan.height * 0.008)))


def has_readable_text(rows, min_height):
    lines = {}
    for row in rows:
        fields = row.split("\t", 11)
        if len(fields) != 12 or fields[0] != "5":
            continue
        confidence = float(fields[10])
        left, top, width, height = map(int, fields[6:10])
        if confidence < 72 or height < min_height or width < 4:
            continue
        text = ''.join(char for char in fields[11] if char.isalnum())
        if not text:
            continue
        cjk = re.findall(r"[\u3400-\u9fff\u3040-\u30ff\uac00-\ud7af]", text)
        # Isolated two-letter detections are common in fabric, grass and other textured surfaces.
        if confidence >= 82 and (len(text) >= 4 or len(cjk) >= 3):
            return True
        lines.setdefault(tuple(fields[1:5]), []).append((left, top, width, height, text))
    for words in lines.values():
        words.sort()
        for first, second in zip(words, words[1:]):
            x, y, w, h, a = first
            xx, yy, _, hh, b = second
            size = max(h, hh)
            if (len(a + b) >= 4 and min(h, hh) >= size * 0.6
                    and abs((y + h / 2) - (yy + hh / 2)) <= size * 0.45
                    and -size * 0.25 <= xx - (x + w) <= size * 2):
                return True
    return False


def art_copy_background(canvas, region, wide):
    box = (0, 0, region.width, region.height)
    light = ImageStat.Stat(canvas.crop(box).convert("L")).median[0] >= 145
    tint = "#fffaf2" if light else "#181614"
    foreground, muted = ("#25201d", "#4b4139") if light else ("#fffaf4", "#f4ece3")
    length = region.width if wide else region.height
    mask = Image.new("L", (length, 1) if wide else (1, length))
    mask.putdata([round(240 * (1 - (position / max(1, length - 1)) ** 1.55)) for position in range(length)])
    canvas.paste(tint, box, mask.resize((region.width, region.height)))
    return foreground, muted


def prepare_panel(root, source, ratio, layout, fonts_directory, trusted_photo):
    if not re.fullmatch(r"[a-f0-9]{64}", source) or ratio not in RATIOS:
        raise LayoutError("分屏图片或比例无效")
    original, checksum = read_source(root, f"background-{source}.img")
    if checksum != source:
        raise LayoutError("分屏来源校验失败")
    object_fields(layout, ("title", "copy", "language"))
    title = text_value(layout["title"], 100)
    copy = text_value(layout["copy"], 360) if layout["copy"] else ""
    language = layout["language"]
    if not trusted_photo and art_contains_text(original, language) is not False:
        return "reference"

    width, height = output_dimensions(ratio)
    wide = width / height > 1.25
    margin = round(min(width, height) * 0.065)
    if wide:
        boundary = round(width * 0.35)
        art = Box(boundary, 0, width - boundary, height)
        text = Box(margin, height // 5, boundary - 2 * margin, height * 3 // 5)
    else:
        boundary = round(height * (0.26 if copy else 0.18))
        art = Box(0, boundary, width, height - boundary)
        text = Box(margin, margin, width - 2 * margin, boundary - 2 * margin)
    if trusted_photo:
        canvas = Image.new("RGB", (width, height), "#f4f0e9")
        artwork = ImageOps.contain(original.convert("RGBA"), (art.width, art.height), Image.Resampling.LANCZOS)
        canvas.paste(artwork, (art.x + (art.width - artwork.width) // 2, art.y + (art.height - artwork.height) // 2), artwork)
        foreground, muted = "#25201d", "#4b4139"
    else:
        canvas = fit_generated(original, (width, height))
        gradient = Box(0, 0, round(width * 0.54), height) if wide else Box(0, 0, width, boundary + margin * 2)
        foreground, muted = art_copy_background(canvas, gradient, wide)
    fonts = Fonts(fonts_directory, language)
    draw = ImageDraw.Draw(canvas)
    title_height = text.height if not copy else round(text.height * 0.54)
    draw_modular_copy(fonts, draw, title, Box(text.x, text.y, text.width, title_height), "bold",
                      max(18, round(min(width, height) * 0.062)), foreground, 3)
    if copy:
        gap = max(4, margin // 5)
        draw_modular_copy(fonts, draw, copy, Box(text.x, text.y + title_height + gap, text.width,
                                               text.height - title_height - gap), "regular",
                          max(14, round(min(width, height) * 0.032)), muted, 3)

    with tempfile.NamedTemporaryFile(prefix=".panel-", dir=root) as work:
        canvas.save(work, format="PNG", icc_profile=SRGB_BYTES)
        work.flush()
        digest = sha256(Path(work.name).read_bytes())
        path = root / f"background-{digest}.img"
        try:
            os.link(work.name, path)
        except FileExistsError:
            pass
    return digest


def publish_panel(root, source, ratio):
    if not re.fullmatch(r"[a-f0-9]{64}", source) or ratio not in RATIOS:
        raise LayoutError("分屏图片或比例无效")
    image, checksum = read_source(root, f"background-{source}.img")
    if checksum != source:
        raise LayoutError("分屏来源校验失败")
    path = root / f"preview-{source}-{ratio.replace(':', 'x')}.png"
    with tempfile.NamedTemporaryFile(prefix=".preview-", dir=root) as work:
        fit_generated(image, output_dimensions(ratio)).save(work, format="PNG", icc_profile=SRGB_BYTES)
        work.flush()
        # The destination is independent of the temporary file's lifetime.
        try:
            os.link(work.name, path)
        except FileExistsError:
            pass
    return path


def render(document, assets, fonts_directory, output):
    layout = load_layout(document)
    generated = layout.get("generated", {})
    fonts = None if generated else Fonts(fonts_directory, layout.get("language", "zh"))
    dimensions = output_dimensions(layout.get("aspect_ratio", "4:5"))
    filenames = {section["photo"]["file"] for section in layout["sections"] if "photo" in section}
    if generated:
        filenames = set(generated.values())
    elif len(filenames) > 5:
        raise LayoutError("每套最多使用 5 张商品图")
    sources = {name: read_source(assets, name) for name in sorted(filenames)}
    logos = [] if generated else layout.get("logos", [])
    brand = {name: read_source(assets, name) for name in logos}
    background = {layout["background"]: read_source(assets, layout["background"])} if "background" in layout else {}
    identity = {
        "layout": layout,
        "assets": {name: source_hash for name, (_, source_hash) in {**sources, **brand, **background}.items()},
        "fonts": fonts.hashes if fonts else {},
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
        long_image = Image.new("RGB", (dimensions[0], dimensions[1] * len(layout["sections"])))
        manifest = {"render_hash": render_hash, "sections": [], "profile": PROFILE, "template": layout["template"],
                    "aspect_ratio": layout.get("aspect_ratio", "4:5")}
        for index, section in enumerate(layout["sections"], 1):
            try:
                brand_images = [brand[name][0] for name in logos]
                background_image = next(iter(background.values()))[0] if background else None
                if generated:
                    source, _ = sources[generated[section["key"]]]
                    raster = fit_generated(source, dimensions)
                    photo = None
                elif layout["template"] == MODULAR:
                    scene_image = background_image if layout.get("background_section") == section["key"] else None
                    raster, photo = render_modular(section, dimensions, fonts, sources, brand_images, scene_image)
                else:
                    raster, photo = render_section(section, fonts, sources, index, brand_images, background_image)
                    raster = fit_section(raster, dimensions, photo)
            except LayoutError as error:
                raise LayoutError(f"{section['key']}: {error}") from error
            name = f"{index:02d}-{section['key']}.png"
            path = work / name
            raster.save(path, icc_profile=SRGB_BYTES)
            with Image.open(path, formats=("PNG",)) as saved:
                saved.load()
                if saved.size != dimensions:
                    raise LayoutError(f"{section['key']}: 分屏文件尺寸异常")
                long_image.paste(saved, (0, (index - 1) * dimensions[1]))
            manifest["sections"].append({
                "key": section["key"], "file": name, "sha256": sha256(path.read_bytes()),
                "width": dimensions[0], "height": dimensions[1], "photo": photo,
            })
            if layout["template"] in (MODULAR, GENERATED):
                if section["key"] in layout.get("reference_panels", []):
                    scene_source = "original"
                elif generated or layout.get("background_section") == section["key"]:
                    scene_source = "market"
                else:
                    scene_source = "original" if any(block["module"] == "scene" for block in section["blocks"]) else None
                manifest["sections"][-1].update(
                    modules=[block["module"] for block in section["blocks"]],
                    composition=section["composition"],
                    scene_source=scene_source,
                )
                if generated:
                    manifest["sections"][-1]["generated_sha256"] = sources[generated[section["key"]]][1]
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


def without_section(output, source_hash, omitted):
    if not re.fullmatch(r"[a-f0-9]{64}", source_hash) or not SAFE_ID.fullmatch(omitted):
        raise LayoutError("无效的分屏版本或编号")
    source = output / source_hash
    manifest = json.loads((source / "manifest.json").read_bytes())
    remaining = [section for section in manifest["sections"] if section["key"] != omitted]
    if not remaining or len(remaining) != len(manifest["sections"]) - 1:
        raise LayoutError("无法删除指定分屏")
    render_hash = sha256(canonical(["omit-section-v1", source_hash, omitted]))
    result = output / render_hash
    if result.is_dir():
        read_export(result, render_hash)
        return result

    layout = json.loads((source / "copy.json").read_bytes())
    layout["sections"] = [section for section in layout["sections"] if section["key"] != omitted]
    if "generated" in layout:
        layout["generated"].pop(omitted, None)
    if omitted in layout.get("reference_panels", []):
        layout["reference_panels"].remove(omitted)
    with tempfile.TemporaryDirectory(prefix=".remove-", dir=output) as work_path:
        work = Path(work_path)
        width, height = remaining[0]["width"], remaining[0]["height"]
        long_image = Image.new("RGB", (width, height * len(remaining)))
        for index, section in enumerate(remaining, 1):
            name = f"{index:02d}-{section['key']}.png"
            path = work / name
            shutil.copyfile(source / section["file"], path)
            with Image.open(path, formats=("PNG",)) as raster:
                long_image.paste(raster, (0, (index - 1) * height))
            section["file"] = name
        path = work / "long-image.png"
        long_image.save(path, icc_profile=SRGB_BYTES)
        manifest.update(render_hash=render_hash, sections=remaining, long_image={
            "file": path.name, "sha256": sha256(path.read_bytes()), "width": width, "height": long_image.height,
        })
        (work / "copy.json").write_bytes(canonical(layout))
        (work / "manifest.json").write_bytes(canonical(manifest))
        try:
            os.rename(work, result)
        except OSError:
            if not result.is_dir():
                raise
            read_export(result, render_hash)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, required=True)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--layout", type=Path)
    mode.add_argument("--omit-section")
    mode.add_argument("--panel-preview")
    mode.add_argument("--prepare-panel", type=Path)
    parser.add_argument("--assets", type=Path)
    parser.add_argument("--fonts", type=Path)
    parser.add_argument("--source")
    parser.add_argument("--ratio")
    parser.add_argument("--trusted-photo", action="store_true")
    args = parser.parse_args()
    try:
        if args.prepare_panel is not None:
            if args.source is None or args.fonts is None:
                parser.error("--prepare-panel requires --source and --fonts")
            result = prepare_panel(args.output, args.source, args.ratio, json.loads(args.prepare_panel.read_bytes()),
                                   args.fonts, args.trusted_photo)
        elif args.panel_preview is not None:
            result = publish_panel(args.output, args.panel_preview, args.ratio)
        elif args.omit_section is not None:
            if args.source is None:
                parser.error("--omit-section requires --source")
            result = without_section(args.output, args.source, args.omit_section)
        else:
            if args.assets is None or args.fonts is None:
                parser.error("--layout requires --assets and --fonts")
            result = render(json.loads(args.layout.read_bytes()), args.assets, args.fonts, args.output)
        print(result)
    except (LayoutError, OSError, ValueError, KeyError, ImageCms.PyCMSError, Image.DecompressionBombError) as error:
        parser.exit(1, f"渲染失败：{error}\n")


if __name__ == "__main__":
    main()
