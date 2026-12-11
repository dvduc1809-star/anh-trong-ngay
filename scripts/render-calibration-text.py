#!/usr/bin/env python3
"""Dựng khối chữ hướng dẫn 5 ngôn ngữ của trang canh chỉnh (SPEC 8.4) thành ảnh xám.

Chạy trên máy phát triển (không chạy trên hosting) mỗi khi sửa resources/calibration/instructions.json:
    python3 scripts/render-calibration-text.py

Ra 3 tệp trong resources/calibration/ (commit cả ba):
    instructions.png         để người xem lại
    instructions.gray.zlib   điểm ảnh xám 8 bit nén zlib — PHP nhúng thẳng vào PDF (FlateDecode), không cần phông trên server
    instructions.meta.json   kích thước ảnh (điểm ảnh) và khổ đặt trên trang (mm)

Cần Pillow và phông DejaVu Sans + Noto Sans CJK (Ubuntu: apt install fonts-dejavu-core fonts-noto-cjk).
Lý do dựng sẵn thành ảnh: xem docs/DECISIONS.md D-024.
"""
import json
import pathlib
import zlib

from PIL import Image, ImageDraw, ImageFont

ROOT = pathlib.Path(__file__).resolve().parent.parent
OUT = ROOT / "resources" / "calibration"
DPI = 200
W_MM, H_MM = 150.0, 205.0
LATIN = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"
LATIN_BOLD = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"
CJK = "/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc"
CJK_BOLD = "/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc"


def px(mm: float) -> int:
    return round(mm / 25.4 * DPI)


def cjk_font(path: str, size: int, want: str) -> ImageFont.FreeTypeFont:
    for i in range(10):
        f = ImageFont.truetype(path, size, index=i)
        if want in " ".join(f.getname()):
            return f
    raise SystemExit(f"thiếu phông {want} trong {path}")


def wrap(draw: ImageDraw.ImageDraw, text: str, font: ImageFont.FreeTypeFont, width: int, cjk: bool) -> list[str]:
    units = list(text) if cjk else text.split(" ")
    sep = "" if cjk else " "
    lines, cur = [], ""
    for u in units:
        trial = (cur + sep + u) if cur else u
        if draw.textlength(trial, font=font) <= width:
            cur = trial
        else:
            lines.append(cur)
            cur = u.lstrip() if cjk else u
    if cur:
        lines.append(cur)
    return lines


def main() -> None:
    data = json.loads((OUT / "instructions.json").read_text(encoding="utf-8"))
    W, H = px(W_MM), px(H_MM)
    img = Image.new("L", (W, H), 255)
    d = ImageDraw.Draw(img)
    size, head = px(2.9), px(3.4)  # ~8 pt chữ thường, ~9.5 pt tiêu đề
    y = 0
    for lang in ["vi", "en", "zh", "ru", "ko"]:
        block = data[lang]
        cjk = lang in ("zh", "ko")
        if cjk:
            want = "SC" if lang == "zh" else "KR"
            body, bold = cjk_font(CJK, size, want), cjk_font(CJK_BOLD if pathlib.Path(CJK_BOLD).exists() else CJK, head, want)
        else:
            body, bold = ImageFont.truetype(LATIN, size), ImageFont.truetype(LATIN_BOLD, head)
        d.text((0, y), block["title"], font=bold, fill=0)
        y += round(head * 1.45)
        for line in block["lines"]:
            for part in wrap(d, line, body, W - px(2), cjk):
                d.text((px(2), y), part, font=body, fill=0)
                y += round(size * 1.42)
        y += round(size * 0.9)
        d.line([(0, y - round(size * 0.45)), (W, y - round(size * 0.45))], fill=170, width=1)
    if y > H:
        raise SystemExit(f"chữ dài quá khung: cần {y}px, có {H}px — rút gọn hướng dẫn")
    img = img.crop((0, 0, W, y))
    img.save(OUT / "instructions.png", optimize=True)
    (OUT / "instructions.gray.zlib").write_bytes(zlib.compress(img.tobytes(), 9))
    meta = {"px_w": img.width, "px_h": img.height, "mm_w": W_MM, "mm_h": round(img.height / DPI * 25.4, 2), "dpi": DPI}
    (OUT / "instructions.meta.json").write_text(json.dumps(meta, indent=2) + "\n", encoding="utf-8")
    print("đã dựng", meta)


if __name__ == "__main__":
    main()
