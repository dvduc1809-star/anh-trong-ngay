#!/usr/bin/env python3
"""Dựng phông tự host (giai đoạn 5, SPEC 11). Chỉ chạy lại khi CỐ Ý đổi phông; kết quả được commit.

Trình duyệt (public/assets/fonts/ + public/assets/css/fonts.css), lấy woff2 đã chia nhỏ theo bảng chữ của Fontsource (npm):
  - Be Vietnam Pro 400/500/600 (latin, latin-ext, vietnamese)  — chữ thường
  - Space Grotesk 500/600 (latin, latin-ext, vietnamese)       — tiêu đề
  - JetBrains Mono 400/500/600 (latin, latin-ext, vietnamese, cyrillic) — chữ đơn cách
  - Noto Sans 400/500/600 (cyrillic, cyrillic-ext): gắn vào họ "Be Vietnam Pro" và "Space Grotesk" bằng unicode-range,
    nên chỉ tải khi trang có chữ Nga. Trung/Hàn dùng phông hệ thống (không tải phông CJK cho giao diện).

Máy chủ (resources/fonts/, dùng cho biên nhận PDF và các bản in có chữ), cắt gọn bằng fontTools:
  - text-sans.ttf / text-sans-bold.ttf: Noto Sans Regular/Bold — Latin, tiếng Việt, Cyrillic, dấu câu, ₫
  - text-cjk.otf: Noto Sans CJK SC Regular — Hán giản thể GB2312 (6.763 chữ), Hangul đủ 11.172 âm tiết, kana, dấu câu CJK
  - caption-serif.ttf: Noto Serif Regular — chú thích polaroid / collage kiểu "cổ điển" (Latin, tiếng Việt, Cyrillic)
  - caption-hand.ttf: Pangolin Regular (Google Fonts, OFL) — chú thích kiểu "viết tay" (Latin, tiếng Việt, Cyrillic)
  Chữ Trung/Hàn trong chú thích luôn vẽ bằng text-cjk.otf (TextRender tự đổi phông theo bảng chữ).

Trình duyệt, cho khung xem trước chú thích (giai đoạn 7): public/assets/fonts/caption-{sans,serif,hand}.woff2 — cùng bộ chữ với
bản máy chủ, chỉ tải khi khách mở công cụ polaroid / collage.

Cần: npm, python3 -m pip install fonttools brotli, apt install fonts-noto-core fonts-noto-cjk,
và Pangolin-Regular.ttf + OFL.txt từ https://github.com/google/fonts/tree/main/ofl/pangolin (đặt trong thư mục tạm).
Chạy: python3 scripts/dev/build-fonts.py [thư mục tạm]
"""
import json
import os
import shutil
import subprocess
import sys
import tarfile

from fontTools import subset
from fontTools.ttLib import TTCollection, TTFont

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
TMP = sys.argv[1] if len(sys.argv) > 1 else '/tmp/atn-fontsrc'
WEB = os.path.join(ROOT, 'public/assets/fonts')
RES = os.path.join(ROOT, 'resources/fonts')
VERSION = '5.3.1'

PKGS = ['be-vietnam-pro', 'space-grotesk', 'jetbrains-mono', 'noto-sans']
# (họ CSS, gói, bảng chữ, độ đậm)
FACES = [
    ('Be Vietnam Pro', 'be-vietnam-pro', ['latin', 'latin-ext', 'vietnamese'], [400, 500, 600]),
    ('Be Vietnam Pro', 'noto-sans', ['cyrillic', 'cyrillic-ext'], [400, 500, 600]),
    ('Space Grotesk', 'space-grotesk', ['latin', 'latin-ext', 'vietnamese'], [500, 600]),
    ('Space Grotesk', 'noto-sans', ['cyrillic', 'cyrillic-ext'], [500, 600]),
    ('JetBrains Mono', 'jetbrains-mono', ['latin', 'latin-ext', 'vietnamese', 'cyrillic', 'cyrillic-ext'], [400, 500, 600]),
]


def fetch():
    os.makedirs(TMP, exist_ok=True)
    for p in PKGS:
        dest = os.path.join(TMP, p)
        if os.path.isdir(dest):
            continue
        out = subprocess.check_output(['npm', 'pack', f'@fontsource/{p}@{VERSION}'], cwd=TMP, text=True).strip().splitlines()[-1]
        os.makedirs(dest)
        with tarfile.open(os.path.join(TMP, out)) as t:
            t.extractall(dest)


def captions_web():
    """Phông xem trước chú thích (woff2), dựng từ chính bản máy chủ để chữ trên màn hình giống bản in."""
    for name, src in (('sans', 'text-sans.ttf'), ('serif', 'caption-serif.ttf'), ('hand', 'caption-hand.ttf')):
        f = TTFont(os.path.join(RES, src))
        f.flavor = 'woff2'
        f.save(os.path.join(WEB, f'caption-{name}.woff2'))
    for lic in ('LICENSE-Noto.txt', 'LICENSE-Pangolin.txt'):
        shutil.copy(os.path.join(RES, lic), os.path.join(WEB, lic))


def web():
    if os.path.isdir(WEB):
        shutil.rmtree(WEB)
    os.makedirs(WEB)
    css = ['/* Phông tự host — sinh bởi scripts/dev/build-fonts.py, không sửa tay. Giấy phép: SIL OFL 1.1 (xem LICENSE-*.txt). */']
    for family, pkg, scripts, weights in FACES:
        base = os.path.join(TMP, pkg, 'package')
        ranges = json.load(open(os.path.join(base, 'unicode.json')))
        for sc in scripts:
            for w in weights:
                name = f'{pkg}-{sc}-{w}-normal.woff2'
                shutil.copy(os.path.join(base, 'files', name), os.path.join(WEB, name))
                css.append(
                    "@font-face{font-family:'%s';font-style:normal;font-display:swap;font-weight:%d;"
                    "src:url(../fonts/%s) format('woff2');unicode-range:%s}" % (family, w, name, ranges[sc]))
        lic = os.path.join(WEB, f'LICENSE-{pkg}.txt')
        if not os.path.exists(lic):
            shutil.copy(os.path.join(base, 'LICENSE'), lic)
    with open(os.path.join(ROOT, 'public/assets/css/fonts.css'), 'w') as f:
        f.write('\n'.join(css) + '\n')


LATIN = list(range(0x20, 0x7F)) + list(range(0xA0, 0x250)) + list(range(0x300, 0x370)) + list(range(0x1E00, 0x1F00)) \
    + list(range(0x400, 0x530)) + list(range(0x2000, 0x2070)) + [0x20AB, 0x20AC, 0x20BD, 0x20A9, 0x2116, 0x2122, 0x2212, 0x25CF, 0x2713]


def gb2312():
    out = []
    for cp in range(0x4E00, 0xA000):
        try:
            chr(cp).encode('gb2312')
            out.append(cp)
        except UnicodeEncodeError:
            pass
    return out


CJK = gb2312() + list(range(0xAC00, 0xD7A4)) + list(range(0x3130, 0x3190)) + list(range(0x1100, 0x1200)) \
    + list(range(0x3000, 0x3100)) + list(range(0xFF00, 0xFFF0)) + list(range(0x20, 0x7F)) + [0xB7, 0x20AB, 0x2026, 0x2014, 0x201C, 0x201D]


def cut(font, codepoints, out):
    opts = subset.Options()
    opts.layout_features = ['kern', 'liga', 'ccmp', 'locl', 'mark', 'mkmk', 'calt']
    opts.name_IDs = ['*']
    opts.notdef_outline = True
    opts.hinting = False
    s = subset.Subsetter(opts)
    s.populate(unicodes=codepoints)
    s.subset(font)
    font.save(out)


def server():
    noto = '/usr/share/fonts/truetype/noto/'
    cut(TTFont(noto + 'NotoSans-Regular.ttf'), LATIN, os.path.join(RES, 'text-sans.ttf'))
    cut(TTFont(noto + 'NotoSans-Bold.ttf'), LATIN, os.path.join(RES, 'text-sans-bold.ttf'))
    coll = TTCollection('/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc')
    sc = next(f for f in coll.fonts if 'SC' in f['name'].getDebugName(1))
    cut(sc, CJK, os.path.join(RES, 'text-cjk.otf'))
    cut(TTFont(noto + 'NotoSerif-Regular.ttf'), LATIN, os.path.join(RES, 'caption-serif.ttf'))
    cut(TTFont(os.path.join(TMP, 'Pangolin-Regular.ttf')), LATIN, os.path.join(RES, 'caption-hand.ttf'))
    shutil.copy(os.path.join(TMP, 'OFL-pangolin.txt'), os.path.join(RES, 'LICENSE-Pangolin.txt'))
    with open(os.path.join(RES, 'LICENSE-Noto.txt'), 'w') as f:
        f.write('Noto Sans, Noto Serif, Noto Sans CJK — Copyright Google LLC / Adobe. SIL Open Font License 1.1.\n'
                'https://openfontlicense.org — bản cắt gọn (subset) dựng bởi scripts/dev/build-fonts.py.\n')


if __name__ == '__main__':
    fetch()
    web()
    server()
    captions_web()
    for d in (WEB, RES):
        total = sum(os.path.getsize(os.path.join(d, f)) for f in os.listdir(d))
        print(f'{d}: {len(os.listdir(d))} tệp, {total // 1024} KB')
