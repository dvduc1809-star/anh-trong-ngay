"""Đọc / kiểm PDF tờ in và tạo bản PDF đã áp hệ số canh chỉnh (chế độ chạy thử, để xem trước đúng như khi in)."""
from __future__ import annotations

from pathlib import Path

from pypdf import PdfReader, PdfWriter, Transformation

from .placement import A4_H_MM, A4_W_MM, PT_PER_MM, Calibration, pdf_matrix

A4_PT = (A4_W_MM * PT_PER_MM, A4_H_MM * PT_PER_MM)
SIZE_TOLERANCE_PT = 1.0


class PdfError(ValueError):
    pass


def page_sizes_pt(path: Path) -> list[tuple[float, float]]:
    reader = PdfReader(str(path))
    return [(float(p.mediabox.width), float(p.mediabox.height)) for p in reader.pages]


def check_sheet_pdf(path: Path) -> int:
    """Tờ in từ web: PDF hợp lệ, mọi trang đúng A4 210×297 mm. Trả về số trang."""
    head = path.read_bytes()[:5]
    if head != b"%PDF-":
        raise PdfError("Tệp tải về không phải PDF.")
    sizes = page_sizes_pt(path)
    if not sizes:
        raise PdfError("PDF không có trang nào.")
    for w, h in sizes:
        if abs(w - A4_PT[0]) > SIZE_TOLERANCE_PT or abs(h - A4_PT[1]) > SIZE_TOLERANCE_PT:
            raise PdfError(f"Trang PDF {w / PT_PER_MM:.1f}×{h / PT_PER_MM:.1f} mm, không phải A4.")
    return len(sizes)


def write_calibrated(src: Path, dest: Path, cal: Calibration) -> None:
    """Ghi bản PDF trong đó nội dung mỗi trang đã được dời / co giãn đúng như agent sẽ in (trang vẫn là A4)."""
    writer = PdfWriter(clone_from=str(src))
    m = pdf_matrix(cal)
    for page in writer.pages:
        page.add_transformation(Transformation(ctm=m), expand=False)
    with open(dest, "wb") as fh:
        writer.write(fh)
