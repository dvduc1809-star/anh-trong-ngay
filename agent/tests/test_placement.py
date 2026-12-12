"""Hình học in: không có co giãn ngoài ý muốn (SPEC 12.3 — test ở mức dựng tham số in)."""
import pytest

from atn_agent.placement import (A4_H_MM, A4_W_MM, Calibration, DeviceCaps, PlacementError, check_paper, device_rect, pdf_matrix,
                                 rect_size_mm)


def caps(dpi: int, off: int = 0, dpi_y: int | None = None) -> DeviceCaps:
    dy = dpi_y or dpi
    w, h = round(A4_W_MM / 25.4 * dpi), round(A4_H_MM / 25.4 * dy)
    return DeviceCaps(dpi, dy, w, h, off, off, w - 2 * off, h - 2 * off)


@pytest.mark.parametrize("dpi,off", [(300, 0), (360, 42), (600, 71), (720, 85), (1200, 141), (5760, 0)])
def test_identity_prints_exactly_a4(dpi, off):
    c = caps(dpi, off)
    r = device_rect(Calibration.identity(), c)
    w, h = rect_size_mm(r, c)
    # sai số làm tròn ≤ 1 điểm ảnh thiết bị (≤ 0,085 mm ở 300 DPI)
    assert abs(w - 210) <= 25.4 / dpi + 1e-9
    assert abs(h - 297) <= 25.4 / dpi + 1e-9
    # góc trang nằm đúng góc tờ giấy: lệch đúng bằng phần lề cứng của máy in
    assert (r.left, r.top) == (-off, -off)


def test_non_square_dpi():
    c = caps(720, 0, dpi_y=360)
    w, h = rect_size_mm(device_rect(Calibration.identity(), c), c)
    assert abs(w - 210) < 0.05 and abs(h - 297) < 0.1


def test_calibration_applied_like_php():
    # máy in "to hơn 1%" ngang, "nhỏ hơn 0,5%" dọc, lệch 1 mm phải / 0,6 mm lên (đo A=101, B=99.5, C=16.15, D=14.3)
    a, b, cc, d = 101.0, 99.5, 16.15, 14.3
    kx, ky = a / 100, b / 100
    cal = Calibration(1 / kx, 1 / ky, -(cc - kx * 15) / kx, -(d - ky * 15) / ky)
    c = caps(1200, 0)
    r = device_rect(cal, c)
    w, h = rect_size_mm(r, c)
    assert abs(w - 210 / kx) < 0.03
    assert abs(h - 297 / ky) < 0.03
    # sau khi máy in co giãn + lệch (vị trí thật = k·p + c), tâm chữ thập trên-trái phải rơi đúng 15 mm
    x_file, y_file = cal.apply(15, 15)
    assert abs(kx * x_file + (cc - kx * 15) - 15) < 1e-9
    assert abs(ky * y_file + (d - ky * 15) - 15) < 1e-9


def test_rejects_unsafe_calibration_and_non_a4_preset():
    with pytest.raises(PlacementError):
        device_rect(Calibration(1.2, 1.0, 0, 0), caps(300))
    with pytest.raises(PlacementError):
        device_rect(Calibration(1.0, 1.0, 40, 0), caps(300))
    letter = DeviceCaps(600, 600, 5100, 6600, 0, 0, 5100, 6600)  # 8,5×11 inch
    with pytest.raises(PlacementError, match="không phải A4"):
        check_paper(letter)
    landscape = DeviceCaps(300, 300, 3508, 2480, 0, 0, 3508, 2480)
    with pytest.raises(PlacementError):
        device_rect(Calibration.identity(), landscape)


def test_pdf_matrix_matches_paper_model():
    cal = Calibration(0.99, 1.005, 0.8, -0.6)
    a, b, c, d, e, f = pdf_matrix(cal)
    pt = 72 / 25.4
    H = 297 * pt
    for x_mm, y_mm in [(0, 0), (15, 15), (195, 282), (105, 148.5)]:
        X, Y = x_mm * pt, H - y_mm * pt  # điểm PDF (gốc dưới trái)
        X2, Y2 = a * X + c * Y + e, b * X + d * Y + f
        ex, ey = cal.apply(x_mm, y_mm)
        assert abs(X2 / pt - ex) < 1e-9
        assert abs((H - Y2) / pt - ey) < 1e-9
