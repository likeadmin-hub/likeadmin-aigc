"""Prepare the Noto font files expected by the A+ renderer in its Docker image."""

import os
from pathlib import Path

from fontTools.ttLib import TTCollection
from PIL import features


if not features.check_feature("raqm"):
    raise RuntimeError("A+ rendering requires Pillow with RAQM for complex scripts")

system_fonts = Path("/usr/share/fonts")
output = Path(os.environ["AIGC_PRODUCT_DETAIL_FONTS"])
output.mkdir(parents=True, exist_ok=True)

for weight in ("Regular", "Bold"):
    collection = TTCollection(system_fonts / "opentype/noto" / f"NotoSansCJK-{weight}.ttc")
    try:
        faces = {font["name"].getDebugName(6): font for font in collection.fonts}
        for locale in ("sc", "tc", "jp", "kr"):
            name = f"NotoSansCJK{locale}-{weight}"
            faces[name].save(output / f"{name}.otf")
    finally:
        collection.close()

    for family in ("NotoSans", "NotoSansArabic", "NotoSansDevanagari", "NotoSansThai"):
        name = f"{family}-{weight}.ttf"
        source = system_fonts / "truetype/noto" / name
        if not source.is_file():
            raise FileNotFoundError(source)
        (output / name).symlink_to(source)
