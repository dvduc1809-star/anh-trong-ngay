"""Tự kiểm tra (--self-test): chạy không cần mạng, không cần máy in thật. CI chạy trên tệp .exe vừa build."""
from __future__ import annotations

import sys
import tempfile
import time
from pathlib import Path
from typing import Callable

from . import __version__

Result = tuple[str, str, str]  # (OK | LỖI | BỎ QUA, tên, chi tiết)


def _sample_pdf(path: Path) -> None:
    """A4 100 DPI, ô vuông đen 10 mm tại (50 mm, 60 mm)."""
    from PIL import Image, ImageDraw

    k = 100 / 25.4
    img = Image.new("RGB", (round(210 * k), round(297 * k)), "white")
    ImageDraw.Draw(img).rectangle([round(50 * k), round(60 * k), round(60 * k) - 1, round(70 * k) - 1], fill="black")
    img.save(path, "PDF", resolution=100)


def _black_box(pdf: Path, dpi: int = 100) -> tuple[float, float, float, float]:
    import pypdfium2 as pdfium

    doc = pdfium.PdfDocument(str(pdf))
    img = doc[0].render(scale=dpi / 72).to_pil().convert("L")
    doc.close()
    bbox = img.point(lambda v: 255 if v < 80 else 0).getbbox()
    if bbox is None:
        raise AssertionError("không thấy ô vuông mẫu")
    mm = 25.4 / dpi
    return bbox[0] * mm, bbox[1] * mm, bbox[2] * mm, bbox[3] * mm


def check_geometry() -> str:
    from .placement import Calibration, DeviceCaps, device_rect, rect_size_mm

    for dpi in (300, 360, 600, 720, 1200):
        w, h = round(210 / 25.4 * dpi), round(297 / 25.4 * dpi)
        caps = DeviceCaps(dpi, dpi, w, h, 30, 30, w - 60, h - 60)
        sw, sh = rect_size_mm(device_rect(Calibration.identity(), caps), caps)
        assert abs(sw - 210) <= 25.4 / dpi and abs(sh - 297) <= 25.4 / dpi, (dpi, sw, sh)
    return "khung in A4 đúng 210×297 mm ở 300–1200 DPI"


def check_pdf(tmp: Path) -> str:
    from .pdfcal import check_sheet_pdf, write_calibrated
    from .placement import Calibration

    src = tmp / "mau.pdf"
    _sample_pdf(src)
    check_sheet_pdf(src)
    out = tmp / "mau-in.pdf"
    write_calibrated(src, out, Calibration(1.0, 1.0, 2.0, 1.0))
    x0, y0, x1, _ = _black_box(out)
    assert abs(x0 - 52) < 0.6 and abs(y0 - 61) < 0.6 and abs(x1 - x0 - 10) < 0.6, (x0, y0, x1)
    return "PDFium dựng trang, áp hệ số canh chỉnh đúng"


def check_dpapi() -> str:
    from .secret import DpapiProtector

    p = DpapiProtector()
    blob = p.protect(b"atn_tu-kiem-tra")
    assert b"atn_tu-kiem-tra" not in blob and p.unprotect(blob) == b"atn_tu-kiem-tra"
    return "mã hoá / giải mã token bằng DPAPI"


def check_printers() -> str:
    from .printing import RealWin32

    names = RealWin32().list_printers()
    return f"{len(names)} máy in: " + ", ".join(names[:6])


def check_print_to_pdf(tmp: Path) -> str | None:
    """In thật qua spooler Windows ra "Microsoft Print to PDF" rồi đo lại ô vuông mẫu trong tệp kết quả."""
    from .placement import Calibration
    from .printing import GdiBackend, PrintJob, RealWin32

    win = RealWin32(force_a4=True)  # máy CI mặc định khổ Letter
    name = "Microsoft Print to PDF"
    if name not in win.list_printers():
        return None
    src = tmp / "mau.pdf"
    if not src.exists():
        _sample_pdf(src)
    out = tmp / "ket-qua.pdf"
    b = GdiBackend(win, name, name, render_dpi=300, output_file=str(out), job_timeout=120)
    r = b.print_pdf(src, PrintJob(0, "Tu kiem tra", False, Calibration.identity()))
    if not r.ok:
        raise AssertionError(r.error)
    for _ in range(60):
        if out.exists() and out.stat().st_size > 0:
            break
        time.sleep(0.5)
    time.sleep(1.0)
    x0, y0, x1, y1 = _black_box(out, 200)
    assert abs(x0 - 50) < 0.6 and abs(y0 - 60) < 0.6, f"lệch vị trí: {x0:.2f}, {y0:.2f} mm"
    assert abs(x1 - x0 - 10) < 0.4 and abs(y1 - y0 - 10) < 0.4, f"sai kích thước: {x1 - x0:.2f}×{y1 - y0:.2f} mm"
    return f"in thật qua spooler: ô 10 mm đo được {x1 - x0:.2f}×{y1 - y0:.2f} mm tại ({x0:.2f}; {y0:.2f}) mm — {r.detail.get('dpi')} DPI"


def check_ui() -> str:
    import tkinter  # noqa: F401

    from . import ui  # noqa: F401

    return "giao diện (tkinter) nạp được"


def run(out: Callable[[str], None]) -> int:
    results: list[Result] = [("OK", "Phiên bản", __version__)]
    win = sys.platform == "win32"
    with tempfile.TemporaryDirectory() as d:
        tmp = Path(d)
        checks: list[tuple[str, Callable[[], str | None], bool]] = [
            ("Hình học in", check_geometry, True),
            ("PDF", lambda: check_pdf(tmp), True),
            ("DPAPI", check_dpapi, win),
            ("Máy in Windows", check_printers, win),
            ("In thử Microsoft Print to PDF", lambda: check_print_to_pdf(tmp), win),
            ("Giao diện", check_ui, win),
        ]
        for name, fn, on in checks:
            if not on:
                results.append(("BỎ QUA", name, "chỉ kiểm trên Windows"))
                continue
            try:
                detail = fn()
                results.append(("OK", name, detail) if detail is not None else ("BỎ QUA", name, "không có máy in này"))
            except Exception as e:  # báo lỗi rõ ràng, không dừng các bước khác
                results.append(("LỖI", name, f"{type(e).__name__}: {e}"))
    for status, name, detail in results:
        out(f"[{status}] {name}: {detail}")
    bad = [r for r in results if r[0] == "LỖI"]
    out("Tự kiểm tra: " + ("ĐẠT" if not bad else f"{len(bad)} LỖI"))
    return 1 if bad else 0
