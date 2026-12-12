"""PDF chạy thử: bản "đã áp canh chỉnh" dời / co giãn nội dung đúng như khi in, trang vẫn A4."""
import pypdfium2 as pdfium
import pytest

from atn_agent.pdfcal import PdfError, check_sheet_pdf, page_sizes_pt, write_calibrated
from atn_agent.placement import Calibration
from tests.conftest import make_pdf


def black_box(pdf_path, dpi=100):
    doc = pdfium.PdfDocument(str(pdf_path))
    img = doc[0].render(scale=dpi / 72).to_pil().convert("L")
    doc.close()
    w, h = img.size
    px = img.load()
    xs = [x for x in range(w) for y in range(0, h, 2) if px[x, y] < 80]
    ys = [y for y in range(h) for x in range(0, w, 2) if px[x, y] < 80]
    mm = 25.4 / dpi
    return min(xs) * mm, min(ys) * mm, (max(xs) + 1) * mm, (max(ys) + 1) * mm


def test_check_sheet_pdf(tmp_path):
    p = tmp_path / "a.pdf"
    make_pdf(p)
    assert check_sheet_pdf(p) == 1
    bad = tmp_path / "b.pdf"
    bad.write_bytes(b"<html>")
    with pytest.raises(PdfError):
        check_sheet_pdf(bad)


def test_calibrated_pdf_moves_content(tmp_path):
    src = tmp_path / "src.pdf"
    make_pdf(src, [(50, 60, 10)])
    out = tmp_path / "out.pdf"
    write_calibrated(src, out, Calibration(1.0, 1.0, 2.0, -1.5))
    w, h = page_sizes_pt(out)[0]
    assert abs(w - 595.28) < 1 and abs(h - 841.89) < 1, "trang vẫn là A4"
    x0, y0, x1, y1 = black_box(out)
    assert abs(x0 - 52) < 0.6 and abs(y0 - 58.5) < 0.6
    assert abs((x1 - x0) - 10) < 0.6, "không co giãn khi scale = 1"


def test_calibrated_pdf_scales_from_top_left(tmp_path):
    src = tmp_path / "src.pdf"
    make_pdf(src, [(100, 200, 20)])
    out = tmp_path / "out.pdf"
    cal = Calibration(0.98, 1.02, 0.0, 0.0)
    write_calibrated(src, out, cal)
    x0, y0, x1, y1 = black_box(out, dpi=200)
    assert abs(x0 - 98) < 0.4 and abs(y0 - 204) < 0.4
    assert abs((x1 - x0) - 19.6) < 0.4 and abs((y1 - y0) - 20.4) < 0.4
