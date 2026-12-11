#!/usr/bin/env python3
"""Sinh tài nguyên & ảnh mẫu cho giai đoạn 4 (chạy lại khi cần, kết quả đã commit):
  resources/icc/sRGB.icc            hồ sơ sRGB (Little CMS dựng, không có bản quyền bên thứ ba)
  tests/fixtures/color/display-p3.icc  hồ sơ Display P3 (ma trận + đường cong, tự dựng theo thông số công bố)
  tests/fixtures/color/p3.jpg       ảnh mẫu Display P3 (4 ô màu) + expected.json (giá trị sRGB đúng, tính bằng Little CMS)
  tests/fixtures/faces/*.jpg        ảnh mẫu có người: ảnh "Astronaut" (Eileen Collins, NASA — public domain, lấy từ scikit-image)
  resources/fonts/date-stamp.ttf    DejaVu Sans Mono Bold rút gọn chỉ còn chữ số, dấu ' và khoảng trắng (giấy phép: LICENSE-DejaVu.txt)
Cần: pip install pillow numpy fonttools; ảnh astronaut.png và DejaVuSansMono-Bold.ttf đặt ở /tmp (xem docs/DECISIONS.md D-031…).
"""
import io, json, struct, sys
import numpy as np
from PIL import Image, ImageCms

ROOT = __import__('pathlib').Path(__file__).resolve().parents[2]

def s15(v):
    return struct.pack('>i', int(round(v * 65536)))

def tag_xyz(x, y, z):
    return b'XYZ ' + b'\0' * 4 + s15(x) + s15(y) + s15(z)

def tag_desc(text):
    t = text.encode('ascii') + b'\0'
    return b'desc' + b'\0' * 4 + struct.pack('>I', len(t)) + t + b'\0' * 4 + b'\0' * 4 + b'\0' * 2 + b'\0' + b'\0' * 67

def tag_text(text):
    return b'text' + b'\0' * 4 + text.encode('ascii') + b'\0'

def srgb_eotf(v):
    return np.where(v <= 0.04045, v / 12.92, ((v + 0.055) / 1.055) ** 2.4)

def tag_curv():
    xs = np.linspace(0, 1, 1024)
    ys = np.clip(np.round(srgb_eotf(xs) * 65535), 0, 65535).astype('>u2')
    return b'curv' + b'\0' * 4 + struct.pack('>I', 1024) + ys.tobytes()

def pad4(b):
    return b + b'\0' * (-len(b) % 4)

def icc_profile(desc, rgb_to_xyz_d50):
    tags = [(b'desc', tag_desc(desc)), (b'cprt', tag_text('Public domain')), (b'wtpt', tag_xyz(0.9642, 1.0, 0.8249))]
    for i, name in enumerate([b'rXYZ', b'gXYZ', b'bXYZ']):
        tags.append((name, tag_xyz(*rgb_to_xyz_d50[:, i])))
    curv = tag_curv()
    tags += [(b'rTRC', curv), (b'gTRC', curv), (b'bTRC', curv)]
    n = len(tags)
    offset = 128 + 4 + 12 * n
    table, data, seen = b'', b'', {}
    for name, body in tags:
        if body in seen:
            off, ln = seen[body]
        else:
            off, ln = offset + len(data), len(body)
            seen[body] = (off, ln)
            data += pad4(body)
        table += name + struct.pack('>II', off, ln)
    size = offset + len(data)
    hdr = struct.pack('>I', size) + b'lcms' + struct.pack('>I', 0x02100000) + b'mntr' + b'RGB ' + b'XYZ '
    hdr += struct.pack('>6H', 2026, 1, 1, 0, 0, 0) + b'acsp' + b'\0' * 4 + b'\0' * 4 + b'\0' * 8 + b'\0' * 8 + b'\0' * 4
    hdr += s15(0.9642) + s15(1.0) + s15(0.8249) + b'\0' * 4 + b'\0' * 16 + b'\0' * 28
    assert len(hdr) == 128, len(hdr)
    return hdr + struct.pack('>I', n) + table + data

def primaries_matrix(xy, white):
    M = []
    for x, y in xy:
        M.append([x / y, 1.0, (1 - x - y) / y])
    M = np.array(M).T
    W = np.array([white[0] / white[1], 1.0, (1 - white[0] - white[1]) / white[1]])
    S = np.linalg.solve(M, W)
    return M * S

def bradford(src_xy, dst_xyz):
    B = np.array([[0.8951, 0.2664, -0.1614], [-0.7502, 1.7135, 0.0367], [0.0389, -0.0685, 1.0296]])
    src = np.array([src_xy[0] / src_xy[1], 1.0, (1 - src_xy[0] - src_xy[1]) / src_xy[1]])
    s, d = B @ src, B @ np.array(dst_xyz)
    return np.linalg.inv(B) @ np.diag(d / s) @ B

D65 = (0.3127, 0.3290)
p3 = primaries_matrix([(0.680, 0.320), (0.265, 0.690), (0.150, 0.060)], D65)
p3_d50 = bradford(D65, (0.9642, 1.0, 0.8249)) @ p3
p3_icc = icc_profile('Display P3', p3_d50)
(ROOT / 'tests/fixtures/color/display-p3.icc').write_bytes(p3_icc)

srgb = ImageCms.ImageCmsProfile(ImageCms.createProfile('sRGB'))
(ROOT / 'resources/icc/sRGB.icc').write_bytes(srgb.tobytes())

patches = [(200, 60, 60), (60, 180, 90), (70, 90, 200), (128, 128, 128)]
im = Image.new('RGB', (800, 200))
for i, c in enumerate(patches):
    im.paste(c, (i * 200, 0, i * 200 + 200, 200))
im.save(ROOT / 'tests/fixtures/color/p3.jpg', quality=97, subsampling=0, icc_profile=p3_icc)
conv = ImageCms.profileToProfile(im, ImageCms.ImageCmsProfile(io.BytesIO(p3_icc)), srgb, renderingIntent=0)
expected = [list(conv.getpixel((i * 200 + 100, 100))) for i in range(4)]
(ROOT / 'tests/fixtures/color/expected.json').write_text(json.dumps({
    '_note': 'Màu sRGB đúng của 4 ô trong p3.jpg (Little CMS, ý định Perceptual). Sinh bằng scripts/dev/make-color-fixtures.py',
    'points': [[i * 200 + 100, 100] for i in range(4)], 'p3_input': [list(c) for c in patches], 'srgb': expected}, indent=1) + '\n')

a = Image.open('/tmp/astronaut.png').convert('RGB')
a.save(ROOT / 'tests/fixtures/faces/astronaut.jpg', quality=88)
wide = Image.new('RGB', (1800, 700), (96, 120, 148))
wide.paste(a.crop((120, 0, 400, 280)).resize((600, 600)), (40, 50))  # cận mặt: khuôn mặt chiếm ~1/3 chiều ngang ảnh nhỏ
wide.save(ROOT / 'tests/fixtures/faces/wide-left.jpg', quality=85)

from fontTools import subset
opts = subset.Options(); opts.name_IDs = ['*']; opts.notdef_outline = True
font = subset.load_font('/tmp/dvsmb.ttf', opts)
sub = subset.Subsetter(opts); sub.populate(text="0123456789' .-/"); sub.subset(font)
subset.save_font(font, str(ROOT / 'resources/fonts/date-stamp.ttf'), opts)
print('ok', expected)
