"""Hình học khi in (hàm thuần, có test): đặt trang A4 lên máy in đúng kích thước thật, áp hệ số canh chỉnh.

Mô hình canh chỉnh giống web (src/Calibration.php → Calibration::apply):
    vị trí agent phải vẽ  p' = p × scale + offset   (mm, tính từ góc trên trái tờ)
Vì cả trang là một ảnh, chỉ cần đặt khung trang: góc (0, 0) → (offset_x, offset_y),
cỡ 210 × 297 mm → (210 × scale_x) × (297 × scale_y).

Toạ độ máy in Windows (GDI) tính từ góc trên trái VÙNG IN ĐƯỢC, đơn vị điểm ảnh thiết bị:
    px = mm × LOGPIXELS / 25,4 − PHYSICALOFFSET
"""
from __future__ import annotations

from dataclasses import dataclass

A4_W_MM = 210.0
A4_H_MM = 297.0
MM_PER_INCH = 25.4
PT_PER_MM = 72.0 / MM_PER_INCH
# Hệ số canh chỉnh hợp lệ: web chỉ nhận số đo thước 95–105 mm (Calibration::RANGE_AB) → scale trong ~0,95–1,053
SCALE_RANGE = (0.94, 1.06)
OFFSET_MAX_MM = 15.0
# Khổ giấy của preset phải là A4 (sai số do driver làm tròn)
PAPER_TOLERANCE_MM = 3.0


class PlacementError(ValueError):
    """Thông số không an toàn để in (sẽ in sai kích thước)."""


@dataclass(frozen=True)
class Calibration:
    scale_x: float = 1.0
    scale_y: float = 1.0
    offset_x_mm: float = 0.0
    offset_y_mm: float = 0.0

    @classmethod
    def identity(cls) -> "Calibration":
        return cls()

    @classmethod
    def from_printer(cls, p: dict | None) -> "Calibration":
        """Từ khối "printer" trong cấu hình server (GET /api/agent/config)."""
        if not p or not p.get("calibrated"):
            return cls()
        return cls(float(p["scale_x"]), float(p["scale_y"]), float(p["offset_x_mm"]), float(p["offset_y_mm"]))

    def validate(self) -> None:
        lo, hi = SCALE_RANGE
        for name, v in (("scale_x", self.scale_x), ("scale_y", self.scale_y)):
            if not (lo <= v <= hi):
                raise PlacementError(f"Hệ số canh chỉnh {name} = {v} ngoài khoảng an toàn {lo}–{hi}: đo lại trang canh chỉnh.")
        for name, v in (("offset_x_mm", self.offset_x_mm), ("offset_y_mm", self.offset_y_mm)):
            if abs(v) > OFFSET_MAX_MM:
                raise PlacementError(f"Độ lệch {name} = {v} mm quá lớn: đo lại trang canh chỉnh.")

    def apply(self, x_mm: float, y_mm: float) -> tuple[float, float]:
        """Giống Calibration::apply (PHP)."""
        return x_mm * self.scale_x + self.offset_x_mm, y_mm * self.scale_y + self.offset_y_mm


@dataclass(frozen=True)
class DeviceCaps:
    """Thông số GetDeviceCaps của DC máy in."""

    dpi_x: int  # LOGPIXELSX
    dpi_y: int  # LOGPIXELSY
    phys_w: int  # PHYSICALWIDTH (điểm ảnh)
    phys_h: int  # PHYSICALHEIGHT
    off_x: int  # PHYSICALOFFSETX
    off_y: int  # PHYSICALOFFSETY
    horz_res: int  # HORZRES (vùng in được)
    vert_res: int  # VERTRES

    def paper_mm(self) -> tuple[float, float]:
        return self.phys_w * MM_PER_INCH / self.dpi_x, self.phys_h * MM_PER_INCH / self.dpi_y


@dataclass(frozen=True)
class Rect:
    left: int
    top: int
    right: int
    bottom: int

    @property
    def width(self) -> int:
        return self.right - self.left

    @property
    def height(self) -> int:
        return self.bottom - self.top

    def as_tuple(self) -> tuple[int, int, int, int]:
        return self.left, self.top, self.right, self.bottom


def check_paper(caps: DeviceCaps) -> None:
    """Preset của driver phải là khổ A4 dọc; khác thì dừng (in sẽ sai kích thước hoặc bị driver co giãn)."""
    if caps.dpi_x <= 0 or caps.dpi_y <= 0:
        raise PlacementError("Máy in báo độ phân giải không hợp lệ.")
    w, h = caps.paper_mm()
    if abs(w - A4_W_MM) > PAPER_TOLERANCE_MM or abs(h - A4_H_MM) > PAPER_TOLERANCE_MM:
        raise PlacementError(
            f"Khổ giấy trong cài đặt máy in là {w:.0f}×{h:.0f} mm, không phải A4 dọc 210×297 mm. "
            "Sửa preset (Printing Preferences) của máy in này về A4, hướng dọc."
        )


def device_rect(cal: Calibration, caps: DeviceCaps, page_w_mm: float = A4_W_MM, page_h_mm: float = A4_H_MM) -> Rect:
    """Khung (điểm ảnh thiết bị, gốc là góc vùng in được) để vẽ cả trang PDF.

    Không có bất kỳ co giãn nào khác ngoài hệ số canh chỉnh: cỡ khung = cỡ trang × scale, đổi sang điểm ảnh theo đúng DPI máy in.
    """
    cal.validate()
    check_paper(caps)
    kx = caps.dpi_x / MM_PER_INCH
    ky = caps.dpi_y / MM_PER_INCH
    x0, y0 = cal.apply(0.0, 0.0)
    x1, y1 = cal.apply(page_w_mm, page_h_mm)
    return Rect(
        round(x0 * kx) - caps.off_x,
        round(y0 * ky) - caps.off_y,
        round(x1 * kx) - caps.off_x,
        round(y1 * ky) - caps.off_y,
    )


def rect_size_mm(r: Rect, caps: DeviceCaps) -> tuple[float, float]:
    """Cỡ thật (mm) của khung khi in — để test và để ghi nhật ký."""
    return r.width * MM_PER_INCH / caps.dpi_x, r.height * MM_PER_INCH / caps.dpi_y


def pdf_matrix(cal: Calibration, page_h_mm: float = A4_H_MM) -> tuple[float, float, float, float, float, float]:
    """Ma trận PDF (a b c d e f, đơn vị điểm PDF, gốc dưới trái) tương đương hệ số canh chỉnh.

    Trên giấy (gốc trên trái, y hướng xuống): x' = x·sx + ox ; y'_top = y_top·sy + oy.
    Đổi sang hệ PDF (Y = H − y_top): X' = X·sx + ox ; Y' = Y·sy + H·(1 − sy) − oy.
    """
    cal.validate()
    h_pt = page_h_mm * PT_PER_MM
    return (cal.scale_x, 0.0, 0.0, cal.scale_y, cal.offset_x_mm * PT_PER_MM, h_pt * (1 - cal.scale_y) - cal.offset_y_mm * PT_PER_MM)
