"""Build and probe the font directory used by the A+ renderer."""

import os
import sys
from pathlib import Path


system_fonts = Path("/usr/share/fonts")
weights = ("Regular", "Bold")
locales = ("sc", "tc", "jp", "kr")
families = ("NotoSans", "NotoSansArabic", "NotoSansDevanagari", "NotoSansThai")


def installed_font(name, directories):
    for directory in directories:
        path = system_fonts / directory / name
        if path.is_file():
            return path
    raise FileNotFoundError(name)


def sources():
    for weight in weights:
        collection = installed_font(f"NotoSansCJK-{weight}.ttc", ("opentype/noto", "google-noto-cjk"))
        individual = [installed_font(f"{family}-{weight}.ttf", ("truetype/noto", "google-noto")) for family in families]
        yield weight, collection, individual


def prepare(output):
    from fontTools.ttLib import TTCollection

    output.mkdir(parents=True, exist_ok=True)
    for weight, source, individual in sources():
        collection = TTCollection(source)
        try:
            faces = {font["name"].getDebugName(6): font for font in collection.fonts}
            for locale in locales:
                name = f"NotoSansCJK{locale}-{weight}"
                faces[name].save(output / f"{name}.otf")
        finally:
            collection.close()
        for source_file in individual:
            (output / source_file.name).symlink_to(source_file)


def verify(output):
    from PIL import ImageFont, features

    if not features.check_feature("raqm"):
        raise RuntimeError("A+ requires Pillow with RAQM and FriBidi")
    for weight in weights:
        files = [f"NotoSansCJK{locale}-{weight}.otf" for locale in locales]
        files += [f"{family}-{weight}.ttf" for family in families]
        for name in files:
            ImageFont.truetype(str(output / name), 16, layout_engine=ImageFont.Layout.RAQM)


if sys.argv[1:] == ["--system-fonts"]:
    list(sources())
else:
    output = Path(os.environ["AIGC_PRODUCT_DETAIL_FONTS"])
    if sys.argv[1:] != ["--check"]:
        prepare(output)
    verify(output)
