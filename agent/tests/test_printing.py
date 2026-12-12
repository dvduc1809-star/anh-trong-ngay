"""In qua GDI với lớp pywin32 giả: kiểm đúng tham số dựng lệnh in (khung vẽ, máy in, tỉ lệ), lỗi máy in, theo dõi hàng đợi."""
from pathlib import Path

import pytest

from atn_agent.placement import Calibration, DeviceCaps, Rect, rect_size_mm
from atn_agent.printing import GdiBackend, PrintJob, job_error, printer_status_from_flags
from tests.conftest import make_pdf

A4_600 = DeviceCaps(600, 600, 4961, 7016, 50, 50, 4861, 6916)


class FakeDC:
    def __init__(self, caps, log, fail_at=None):
        self.caps = caps
        self.log = log
        self.fail_at = fail_at

    def _do(self, name, *a):
        self.log.append((name, *a))
        if name == self.fail_at:
            raise OSError("spooler lỗi")

    def start_doc(self, title, output=None):
        self._do("start_doc", title, output)

    def start_page(self):
        self._do("start_page")

    def draw(self, image, rect):
        self._do("draw", image.size, rect)

    def end_page(self):
        self._do("end_page")

    def end_doc(self):
        self._do("end_doc")

    def abort(self):
        self._do("abort")

    def close(self):
        self._do("close")


class FakeWin:
    def __init__(self, caps=A4_600, flags=(0, 0, 0), job_statuses=(None,), fail_at=None):
        self.caps = caps
        self.flags = flags
        self.log = []
        self.job_statuses = list(job_statuses)
        self.fail_at = fail_at
        self.opened = []

    def list_printers(self):
        return ["Epson L8050", "Epson L8050 Khong le", "Microsoft Print to PDF"]

    def printer_flags(self, name):
        return self.flags

    def create_dc(self, name):
        self.opened.append(name)
        return FakeDC(self.caps, self.log, self.fail_at)

    def job_status(self, name, title):
        return self.job_statuses.pop(0) if len(self.job_statuses) > 1 else self.job_statuses[0]


def backend(win, **kw):
    t = [0.0]

    def sleep(s):
        t[0] += s

    return GdiBackend(win, "Epson L8050", "Epson L8050 Khong le", render_dpi=72, sleep=sleep, clock=lambda: t[0], **kw)


@pytest.fixture
def pdf(tmp_path) -> Path:
    p = tmp_path / "to.pdf"
    make_pdf(p)
    return p


def test_status_flags():
    assert printer_status_from_flags(0).state == "ok"
    assert printer_status_from_flags(0, 0x400).state == "offline"  # Use Printer Offline
    assert printer_status_from_flags(0x80).state == "offline"
    s = printer_status_from_flags(0x10 | 0x8)
    assert s.state == "error" and "hết giấy" in s.message and "kẹt giấy" in s.message
    assert printer_status_from_flags(0, 0, 2).state == "busy"
    assert job_error(0) == "" and "hết giấy" in job_error(0x40) and job_error(0x10 | 0x8) == ""


def test_draws_exact_a4_rect_on_right_queue(pdf):
    win = FakeWin()
    r = backend(win).print_pdf(pdf, PrintJob(5, "DH1 tờ 1/1", False, Calibration.identity()))
    assert r.ok, r.error
    assert win.opened == ["Epson L8050"]
    names = [x[0] for x in win.log]
    assert names == ["start_doc", "start_page", "draw", "end_page", "end_doc", "close"]
    rect: Rect = [x for x in win.log if x[0] == "draw"][0][2]
    assert rect.as_tuple() == (-50, -50, 4961 - 50, 7016 - 50), "đúng cả tờ, gốc tại mép giấy"
    w, h = rect_size_mm(rect, A4_600)
    assert abs(w - 210) < 0.05 and abs(h - 297) < 0.05
    assert r.detail["size_mm"] == [round(w, 2), round(h, 2)]
    assert "DH1 tờ 1/1" in [x for x in win.log if x[0] == "start_doc"][0][1]


def test_borderless_sheet_uses_borderless_queue_and_calibration(pdf):
    win = FakeWin(caps=DeviceCaps(600, 600, 4961, 7016, 0, 0, 4961, 7016))
    cal = Calibration(0.99, 1.01, 0.5, -0.4)
    r = backend(win).print_pdf(pdf, PrintJob(6, "DH1 tờ 2/2", True, cal))
    assert r.ok
    assert win.opened == ["Epson L8050 Khong le"]
    rect = [x for x in win.log if x[0] == "draw"][0][2]
    k = 600 / 25.4
    assert rect.as_tuple() == (round(0.5 * k), round(-0.4 * k), round((0.5 + 210 * 0.99) * k), round((-0.4 + 297 * 1.01) * k))


def test_not_sent_when_printer_offline_or_preset_not_a4(pdf):
    r = backend(FakeWin(flags=(0x80, 0, 0))).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.ok and not r.sent and "offline" in r.error
    letter = DeviceCaps(600, 600, 5100, 6600, 0, 0, 5100, 6600)
    win = FakeWin(caps=letter)
    r = backend(win).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.ok and not r.sent and "không phải A4" in r.error
    assert "start_doc" not in [x[0] for x in win.log], "không gửi gì tới máy in"
    b = GdiBackend(FakeWin(), "Epson L8050", "")
    r = b.print_pdf(pdf, PrintJob(1, "x", True, Calibration.identity()))
    assert not r.sent and "không lề" in r.error
    r = GdiBackend(FakeWin(), "May khong co", "").print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.sent and "Không thấy máy in" in r.error


def test_error_during_spooling_is_failed_not_released(pdf):
    win = FakeWin(fail_at="draw")
    r = backend(win).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.ok and r.sent, "đã bắt đầu gửi: báo lỗi, không tự in lại"
    assert "abort" in [x[0] for x in win.log]
    win = FakeWin(fail_at="start_doc")
    r = backend(win).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.ok and not r.sent


def test_job_monitoring(pdf):
    # lệnh còn trong hàng đợi vài giây rồi rời hàng đợi → đã in
    r = backend(FakeWin(job_statuses=(0x8, 0x10, 0x10, None))).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert r.ok
    # hết giấy kéo dài → lỗi
    r = backend(FakeWin(job_statuses=(0x40,)), error_grace=30).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.ok and r.sent and "hết giấy" in r.error
    # lỗi thoáng qua rồi in tiếp → đã in
    r = backend(FakeWin(job_statuses=(0x40, 0x40, 0x10, None))).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert r.ok
    # treo quá lâu → lỗi (không coi là đã in)
    r = backend(FakeWin(job_statuses=(0x10,)), job_timeout=60).print_pdf(pdf, PrintJob(1, "x", False, Calibration.identity()))
    assert not r.ok and "thời gian chờ" in r.error
