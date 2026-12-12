"""In tờ PDF ra máy in Windows (GDI qua pywin32) hoặc ghi ra thư mục (chạy thử). Xem DECISIONS D-069.

Cách in: PDFium (pypdfium2) dựng trang thành ảnh ở render_dpi, rồi vẽ đúng khung `placement.device_rect` lên DC máy in
(StretchDIBits). Khung tính từ DPI thật của máy in và hệ số canh chỉnh — không còn co giãn nào khác (driver đặt Scale = 100%).
Preset của driver (bình thường / không lề) = hai "máy in" Windows trỏ cùng một máy, mỗi cái đặt Printing Preferences riêng.
"""
from __future__ import annotations

import json
import shutil
import sys
import time
import uuid
from dataclasses import asdict, dataclass, field
from datetime import datetime
from pathlib import Path
from typing import Any, Callable, Protocol

from .pdfcal import check_sheet_pdf, write_calibrated
from .placement import Calibration, DeviceCaps, PlacementError, Rect, device_rect, rect_size_mm

# ---- cờ trạng thái của Windows (winspool.h)
PRINTER_STATUS = {
    0x1: "đang tạm dừng (Paused)", 0x2: "báo lỗi", 0x8: "kẹt giấy", 0x10: "hết giấy", 0x40: "lỗi giấy",
    0x80: "mất kết nối (offline)", 0x800: "khay ra giấy đầy", 0x1000: "không sẵn sàng", 0x40000: "hết mực",
    0x100000: "cần người xử lý", 0x200000: "hết bộ nhớ", 0x400000: "nắp đang mở",
}
PRINTER_STATUS_ERROR_MASK = sum(PRINTER_STATUS)
PRINTER_ATTRIBUTE_WORK_OFFLINE = 0x400
JOB_STATUS = {
    0x1: "lệnh in bị tạm dừng", 0x2: "lỗi", 0x20: "máy in offline", 0x40: "hết giấy",
    0x200: "driver bị chặn", 0x400: "cần người xử lý", 0x4: "đang bị xoá", 0x100: "đã bị xoá",
}
JOB_ERROR_MASK = sum(JOB_STATUS)


@dataclass
class PrinterStatus:
    state: str  # ok | busy | offline | error | unknown (giống Agents::PRINTER_STATES)
    message: str = ""

    def usable(self) -> bool:
        return self.state in ("ok", "busy", "unknown")


@dataclass
class PrintResult:
    ok: bool
    error: str = ""
    sent: bool = True  # False: chưa gửi gì tới máy in → trả tờ lại, không báo lỗi
    detail: dict = field(default_factory=dict)


@dataclass(frozen=True)
class PrintJob:
    sheet_id: int
    label: str  # "DH123 tờ 1/2"
    borderless: bool
    calibration: Calibration


def printer_status_from_flags(status: int, attributes: int = 0, jobs: int = 0) -> PrinterStatus:
    """Hàm thuần: đổi cờ GetPrinter (level 2) thành trạng thái cho người đọc."""
    if attributes & PRINTER_ATTRIBUTE_WORK_OFFLINE or status & 0x80:
        return PrinterStatus("offline", "Máy in đang offline (tắt, rút cáp, hoặc chọn 'Use Printer Offline').")
    errs = [msg for bit, msg in PRINTER_STATUS.items() if status & bit and bit != 0x80]
    if errs:
        return PrinterStatus("error", "Máy in " + ", ".join(errs) + ".")
    if jobs > 0 or status & 0x400:
        return PrinterStatus("busy", f"Đang in ({jobs} lệnh trong hàng đợi).")
    return PrinterStatus("ok", "")


def job_error(status: int) -> str:
    """Hàm thuần: lỗi của một lệnh in (EnumJobs) — rỗng nếu không lỗi."""
    return ", ".join(msg for bit, msg in JOB_STATUS.items() if status & bit)


class Backend(Protocol):
    name: str

    def status(self, borderless: bool = False) -> PrinterStatus: ...
    def print_pdf(self, pdf: Path, job: PrintJob) -> PrintResult: ...


# ---------------------------------------------------------------------------- chạy thử


class DryRunBackend:
    """Ghi PDF ra thư mục thay vì in (SPEC 12.3): bản gốc tải về, bản đã áp canh chỉnh, và tệp .json mô tả lệnh in."""

    name = "chạy thử"

    def __init__(self, folder: Path, normal: str = "", borderless: str = "", now: Callable[[], datetime] = datetime.now) -> None:
        self.folder = Path(folder)
        self.normal = normal
        self.borderless = borderless
        self.now = now

    def status(self, borderless: bool = False) -> PrinterStatus:
        try:
            self.folder.mkdir(parents=True, exist_ok=True)
        except OSError as e:
            return PrinterStatus("error", f"Không ghi được thư mục chạy thử: {e}")
        return PrinterStatus("ok", f"Chạy thử: ghi PDF vào {self.folder}")

    def print_pdf(self, pdf: Path, job: PrintJob) -> PrintResult:
        try:
            pages = check_sheet_pdf(pdf)
            job.calibration.validate()
        except (ValueError, OSError) as e:
            return PrintResult(False, str(e), sent=False)
        self.folder.mkdir(parents=True, exist_ok=True)
        stem = f"{self.now():%Y%m%d-%H%M%S}-to{job.sheet_id}"
        raw = self.folder / f"{stem}-goc.pdf"
        out = self.folder / f"{stem}-in.pdf"
        shutil.copyfile(pdf, raw)
        write_calibrated(pdf, out, job.calibration)
        # mô phỏng một máy in 300 DPI không lề cứng: khung đặt ảnh để đối chiếu
        caps = DeviceCaps(300, 300, 2480, 3508, 0, 0, 2480, 3508)
        rect = device_rect(job.calibration, caps)
        plan = {
            "sheet_id": job.sheet_id, "label": job.label, "pages": pages,
            "printer": (self.borderless if job.borderless else self.normal) or ("(máy in không lề)" if job.borderless else "(máy in thường)"),
            "borderless": job.borderless, "calibration": asdict(job.calibration),
            "rect_300dpi": rect.as_tuple(), "size_mm": [round(v, 3) for v in rect_size_mm(rect, caps)],
            "files": {"original": raw.name, "calibrated": out.name},
        }
        (self.folder / f"{stem}.json").write_text(json.dumps(plan, ensure_ascii=False, indent=2), "utf-8")
        return PrintResult(True, detail=plan)


# ---------------------------------------------------------------------------- Windows GDI


def render_pdf(pdf: Path, dpi: int) -> list[Any]:
    """Dựng mọi trang PDF thành ảnh PIL RGB ở `dpi` (PDFium)."""
    import pypdfium2 as pdfium

    doc = pdfium.PdfDocument(str(pdf))
    try:
        out = []
        for i in range(len(doc)):
            page = doc[i]
            bmp = page.render(scale=dpi / 72.0)
            out.append(bmp.to_pil().convert("RGB"))
            page.close()
        return out
    finally:
        doc.close()


class PrinterDC(Protocol):
    caps: DeviceCaps

    def start_doc(self, title: str, output: str | None = None) -> None: ...
    def start_page(self) -> None: ...
    def draw(self, image: Any, rect: Rect) -> None: ...
    def end_page(self) -> None: ...
    def end_doc(self) -> None: ...
    def abort(self) -> None: ...
    def close(self) -> None: ...


class Win32(Protocol):
    def list_printers(self) -> list[str]: ...
    def printer_flags(self, name: str) -> tuple[int, int, int]: ...
    def create_dc(self, name: str) -> PrinterDC: ...
    def job_status(self, name: str, title: str) -> int | None: ...


class GdiBackend:
    """In thật qua spooler Windows. `win` là lớp bọc pywin32 (thay bằng bản giả khi test)."""

    name = "máy in Windows"

    def __init__(self, win: Win32, normal: str, borderless: str, render_dpi: int = 300, renderer: Callable[[Path, int], list[Any]] = render_pdf,
                 sleep: Callable[[float], None] = time.sleep, clock: Callable[[], float] = time.monotonic,
                 job_timeout: float = 480.0, error_grace: float = 45.0, output_file: str | None = None) -> None:
        self.win = win
        self.normal = normal
        self.borderless = borderless
        self.render_dpi = render_dpi
        self.renderer = renderer
        self.sleep = sleep
        self.clock = clock
        self.job_timeout = job_timeout
        self.error_grace = error_grace
        self.output_file = output_file  # chỉ dùng khi tự kiểm tra với "Microsoft Print to PDF"

    def queue(self, borderless: bool) -> str:
        return self.borderless if borderless else self.normal

    def status(self, borderless: bool = False) -> PrinterStatus:
        q = self.queue(borderless)
        if not q:
            return PrinterStatus("error", "Chưa chọn máy in " + ("không lề" if borderless else "bình thường") + " trong Cài đặt của agent.")
        try:
            if q not in self.win.list_printers():
                return PrinterStatus("error", f'Không thấy máy in "{q}" trong Windows.')
            return printer_status_from_flags(*self.win.printer_flags(q))
        except Exception as e:  # pywin32 ném pywintypes.error
            return PrinterStatus("unknown", f"Không đọc được trạng thái máy in: {e}")

    def print_pdf(self, pdf: Path, job: PrintJob) -> PrintResult:
        q = self.queue(job.borderless)
        st = self.status(job.borderless)
        if not st.usable():
            return PrintResult(False, st.message, sent=False)
        try:
            check_sheet_pdf(pdf)
            images = self.renderer(pdf, self.render_dpi)
        except Exception as e:
            return PrintResult(False, f"Không đọc được PDF tờ in: {e}", sent=False)
        try:
            dc = self.win.create_dc(q)
        except Exception as e:
            return PrintResult(False, f'Không mở được máy in "{q}": {e}', sent=False)
        title = f"AnhTrongNgay {job.label} #{uuid.uuid4().hex[:8]}"
        try:
            try:
                rect = device_rect(job.calibration, dc.caps)
            except PlacementError as e:
                return PrintResult(False, str(e), sent=False)
            started = False
            try:
                dc.start_doc(title, self.output_file)
                started = True
                for img in images:
                    dc.start_page()
                    dc.draw(img, rect)
                    dc.end_page()
                dc.end_doc()
            except Exception as e:
                if started:
                    try:
                        dc.abort()
                    except Exception:
                        pass
                # đã bắt đầu gửi: có thể đã in một phần → báo lỗi, không trả tờ lại để tự in lại
                return PrintResult(False, f"Lệnh in bị lỗi khi gửi tới máy in: {e}", sent=started)
        finally:
            dc.close()
        detail = {"printer": q, "rect": rect.as_tuple(), "dpi": [dc.caps.dpi_x, dc.caps.dpi_y], "size_mm": [round(v, 2) for v in rect_size_mm(rect, dc.caps)]}
        return self._wait(q, title, detail)

    def _wait(self, q: str, title: str, detail: dict) -> PrintResult:
        """Theo dõi lệnh trong hàng đợi Windows tới khi rời hàng đợi (đã gửi xong tới máy in) hoặc báo lỗi."""
        t0 = self.clock()
        err_since: float | None = None
        while True:
            try:
                st = self.win.job_status(q, title)
            except Exception:
                st = None
            if st is None:
                return PrintResult(True, detail=detail)
            err = job_error(st)
            now = self.clock()
            if err:
                err_since = err_since if err_since is not None else now
                if now - err_since >= self.error_grace:
                    return PrintResult(False, f"Lệnh in báo: {err}. Lệnh vẫn nằm trong hàng đợi Windows — kiểm tra máy in.", detail=detail)
            else:
                err_since = None
            if now - t0 >= self.job_timeout:
                return PrintResult(False, "Lệnh in chưa xong sau thời gian chờ — kiểm tra máy in và hàng đợi Windows.", detail=detail)
            self.sleep(1.0)


# ---------------------------------------------------------------------------- pywin32 thật


class RealWin32:  # pragma: no cover - chỉ chạy trên Windows (CI windows-latest tự kiểm qua --self-test)
    """force_a4: chỉ dùng khi tự kiểm tra với "Microsoft Print to PDF" (máy chưa cài đặt sẵn A4). Khi in thật, khổ giấy
    lấy đúng preset của chủ tiệm và được kiểm là A4 (placement.check_paper) — không ép để khỏi làm hỏng preset không lề."""

    def __init__(self, force_a4: bool = False) -> None:
        self.force_a4 = force_a4
        if sys.platform != "win32":
            raise RuntimeError("Chỉ chạy trên Windows.")
        import win32con
        import win32print

        self.win32print = win32print
        self.win32con = win32con

    def list_printers(self) -> list[str]:
        p = self.win32print
        flags = p.PRINTER_ENUM_LOCAL | p.PRINTER_ENUM_CONNECTIONS
        return [x[2] for x in p.EnumPrinters(flags, None, 1)]

    def printer_flags(self, name: str) -> tuple[int, int, int]:
        h = self.win32print.OpenPrinter(name)
        try:
            info = self.win32print.GetPrinter(h, 2)
            return int(info["Status"]), int(info["Attributes"]), int(info["cJobs"])
        finally:
            self.win32print.ClosePrinter(h)

    def create_dc(self, name: str) -> PrinterDC:
        return _RealDC(name, self.win32print, self.win32con, self.force_a4)

    def job_status(self, name: str, title: str) -> int | None:
        h = self.win32print.OpenPrinter(name)
        try:
            for j in self.win32print.EnumJobs(h, 0, 999, 1):
                if j.get("pDocument") == title:
                    return int(j.get("Status") or 0)
            return None
        finally:
            self.win32print.ClosePrinter(h)


class _RealDC:  # pragma: no cover - Windows
    DM_ORIENTATION = 0x1
    DM_PAPERSIZE = 0x2
    DMPAPER_A4 = 9
    DM_SCALE = 0x10
    DM_IN_BUFFER = 8
    DM_OUT_BUFFER = 2

    def __init__(self, name: str, win32print: Any, win32con: Any, force_a4: bool = False) -> None:
        import win32gui
        import win32ui

        devmode = None
        h = win32print.OpenPrinter(name)
        try:
            devmode = win32print.GetPrinter(h, 2)["pDevMode"]
            if devmode is not None:
                # lấy Printing Preferences của người dùng (preset), chỉ ép hướng dọc và tỉ lệ 100%
                win32print.DocumentProperties(0, h, name, devmode, None, self.DM_OUT_BUFFER)
                devmode.Orientation = 1
                devmode.Scale = 100
                devmode.Fields = devmode.Fields | self.DM_ORIENTATION | self.DM_SCALE
                if force_a4:
                    devmode.PaperSize = self.DMPAPER_A4
                    devmode.Fields = devmode.Fields | self.DM_PAPERSIZE
                win32print.DocumentProperties(0, h, name, devmode, devmode, self.DM_IN_BUFFER | self.DM_OUT_BUFFER)
        finally:
            win32print.ClosePrinter(h)
        hdc = win32gui.CreateDC("WINSPOOL", name, devmode)
        self.dc = win32ui.CreateDCFromHandle(hdc)
        g = self.dc.GetDeviceCaps
        c = win32con
        self.caps = DeviceCaps(g(c.LOGPIXELSX), g(c.LOGPIXELSY), g(c.PHYSICALWIDTH), g(c.PHYSICALHEIGHT),
                               g(c.PHYSICALOFFSETX), g(c.PHYSICALOFFSETY), g(c.HORZRES), g(c.VERTRES))
        try:
            self.dc.SetStretchBltMode(c.HALFTONE)
        except Exception:
            pass

    def start_doc(self, title: str, output: str | None = None) -> None:
        if output:
            self.dc.StartDoc(title, output)
        else:
            self.dc.StartDoc(title)

    def start_page(self) -> None:
        self.dc.StartPage()

    def draw(self, image: Any, rect: Rect) -> None:
        from PIL import ImageWin

        ImageWin.Dib(image).draw(self.dc.GetHandleOutput(), rect.as_tuple())

    def end_page(self) -> None:
        self.dc.EndPage()

    def end_doc(self) -> None:
        self.dc.EndDoc()

    def abort(self) -> None:
        self.dc.AbortDoc()

    def close(self) -> None:
        self.dc.DeleteDC()
