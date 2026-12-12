"""Bộ máy agent với server giả: ghép nối, hỏi việc, thuê có hạn, chất liệu, chế độ, báo kết quả, sao lưu, cập nhật."""
import hashlib
import json
from datetime import datetime
from pathlib import Path

import pytest

from atn_agent import __version__
from atn_agent.engine import Engine
from atn_agent.printing import DryRunBackend, PrinterStatus, PrintResult
from tests.conftest import TOKEN, FakeServer

URL = "https://tiem.example"


class FakeBackend:
    name = "giả"

    def __init__(self) -> None:
        self.jobs = []
        self.state = PrinterStatus("ok")
        self.result = PrintResult(True)

    def status(self, borderless=False):
        return self.state

    def print_pdf(self, pdf: Path, job):
        assert pdf.read_bytes().startswith(b"%PDF")
        self.jobs.append(job)
        return self.result


def make_engine(stores, server, backend=None, now=datetime(2026, 12, 10, 10, 0)):
    cfg, tok = stores
    e = Engine(cfg, tok, backend or FakeBackend(), transport=server, now=lambda: now, hostname="QUAY-PC")
    notes = []
    e.notify_cb = lambda title, text: notes.append(text)
    e.popups = notes
    return e


def paired(stores, server, **kw):
    e = make_engine(stores, server, **kw)
    e.pair("abcd-efgh", URL)
    return e


def test_pairing_saves_encrypted_token_and_reloads(stores, server, home):
    e = make_engine(stores, server)
    with pytest.raises(Exception):
        e.pair("ZZZZ-ZZZZ", URL)
    assert e.pair(f"ATN-PAIR|{URL}|ABCD-EFGH") == "Máy quầy"
    raw = (home / "token.bin").read_bytes()
    assert TOKEN.encode() not in raw, "token không lưu dạng chữ thường"
    assert json.loads((home / "config.json").read_text("utf-8"))["server_url"] == URL
    assert TOKEN not in (home / "config.json").read_text("utf-8")
    pair_call = [c for c in server.calls if c[1] == "/api/agent/pair"][-1]
    assert pair_call[2] == {"code": "ABCDEFGH", "version": __version__, "hostname": "QUAY-PC"}
    # khởi động lại: đọc token đã lưu
    e2 = make_engine(stores, server)
    assert e2.state.paired
    assert e2.tick() == "ask"


def test_http_url_refused(stores, server):
    e = make_engine(stores, server)
    with pytest.raises(ValueError, match="HTTPS"):
        e.pair("ABCD-EFGH", "http://tiem.example")


def test_ask_mode_lists_and_prints_selected(stores, server):
    server.add_sheet(11)
    server.add_sheet(12, name="2/2")
    e = paired(stores, server)
    e.set_media(1)
    assert e.tick() == "ask"
    assert [s["id"] for s in e.state.sheets] == [11, 12]
    assert e.backend.jobs == [], "Hỏi trước: không tự in"
    e.print_selected([11])
    assert server.sheets[11]["status"] == "printed"
    assert server.sheets[12]["status"] == "queued"
    job = e.backend.jobs[0]
    assert job.sheet_id == 11 and job.label == "DH001 tờ 1/1" and not job.borderless
    assert job.calibration.scale_x == 1.0
    assert not list((e.work).glob("*.pdf")), "xoá PDF tạm"


def test_auto_mode_prints_in_opening_hours_only(stores, server):
    server.add_sheet(21)
    e = paired(stores, server)
    e.set_media(1)
    e.resume()
    e.tick()
    e.set_mode("auto")
    server.open_now = False
    e.tick()
    assert server.sheets[21]["status"] == "queued", "ngoài giờ mở cửa"
    server.open_now = True
    assert e.tick() == "auto"
    assert server.sheets[21]["status"] == "printed"


def test_auto_needs_calibration(stores, server):
    server.calibrated = False
    server.add_sheet(31)
    e = paired(stores, server)
    e.set_media(1)
    e.tick()
    with pytest.raises(ValueError, match="canh chỉnh"):
        e.set_mode("auto")
    e.settings.mode = "auto"  # cài đặt cũ còn "Tự động" nhưng máy in bị xoá canh chỉnh
    assert e.tick() == "ask"
    assert server.sheets[31]["status"] == "queued"


def test_only_loaded_media_and_change_paper_notice(stores, server):
    server.add_sheet(41, media=2)
    e = paired(stores, server)
    e.set_media(1)
    e.resume()
    e.tick()
    e.set_mode("auto")
    e.tick()
    assert server.sheets[41]["status"] == "queued", "không in tờ decal khi đang nạp giấy ảnh"
    assert any("1 tờ Decal" in t and "đổi giấy" in t for t in e.popups)
    n = len(e.popups)
    e.tick()
    assert len(e.popups) == n, "không báo lại mỗi 10 giây"
    # đổi chất liệu: chưa bấm Tiếp tục thì chưa in
    e.set_media(2)
    e.tick()
    assert server.sheets[41]["status"] == "queued"
    e.resume()
    e.tick()
    assert server.sheets[41]["status"] == "printed"


def test_partial_sheet_never_auto_reprinted(stores, server):
    server.add_sheet(51, needs_check=True)
    e = paired(stores, server)
    e.set_media(1)
    e.resume()
    e.tick()
    e.set_mode("auto")
    e.tick()
    assert server.sheets[51]["status"] == "queued"
    assert not [c for c in server.calls if c[1] == "/api/agent/claim"], "Tự động không nhận tờ cần kiểm tra"
    e.set_mode("ask")
    e.print_selected([51])
    assert server.sheets[51]["status"] == "queued", "chưa xác nhận"
    e.print_selected([51], confirm_partial=True)
    assert server.sheets[51]["status"] == "printed"


def test_printer_not_ready_gives_sheets_back(stores, server):
    for i in (61, 62, 63):
        server.add_sheet(i)
    b = FakeBackend()
    b.result = PrintResult(False, "Máy in đang offline", sent=False)
    e = paired(stores, server, backend=b)
    e.set_media(1)
    e.tick()
    e.print_selected([61, 62, 63])
    assert [server.sheets[i]["status"] for i in (61, 62, 63)] == ["queued"] * 3, "trả lại, không báo lỗi"
    assert len(b.jobs) == 1, "dừng sau tờ đầu tiên"
    assert e.state.printer.state == "error"


def test_failed_after_sending_reports_failed(stores, server):
    server.add_sheet(71)
    b = FakeBackend()
    b.result = PrintResult(False, "Lệnh in báo: hết giấy", sent=True)
    e = paired(stores, server, backend=b)
    e.set_media(1)
    e.tick()
    e.print_selected([71])
    assert server.sheets[71]["status"] == "failed"
    assert server.sheets[71]["error"] == "Lệnh in báo: hết giấy"


def test_result_kept_when_server_unreachable(stores, server):
    server.add_sheet(81)
    server.fail_results = 1
    e = paired(stores, server)
    e.set_media(1)
    e.tick()
    e.print_selected([81])
    assert server.sheets[81]["status"] == "printing"
    assert e.unreported == [(81, "printed", "")]
    e.tick()
    assert server.sheets[81]["status"] == "printed"
    assert e.unreported == []


def test_network_down_backoff_and_revoked_unpairs(stores, server, home):
    e = paired(stores, server)
    server.online = False
    assert e.tick() == "offline"
    assert not e.state.connected and e.poll_interval() >= 10
    e.tick()
    assert e.poll_interval() >= 20
    server.online = True
    e.tick()
    assert e.state.connected and e.poll_interval() == 10
    server.revoked = True
    assert e.tick() == "revoked"
    assert not e.state.paired
    assert not (home / "token.bin").exists()
    assert e.tick() == "unpaired"


def test_poll_sends_status(stores, server):
    b = FakeBackend()
    b.state = PrinterStatus("offline", "Máy in đang offline")
    e = paired(stores, server, backend=b)
    e.set_media(2)
    e.tick()
    poll = [c for c in server.calls if c[1] == "/api/agent/poll"][-1][2]
    assert poll == {"mode": "ask", "media_id": 2, "version": __version__, "hostname": "QUAY-PC",
                    "printer": {"state": "offline", "message": "Máy in đang offline"}}


def test_dry_run_writes_pdfs_with_calibration(stores, server, tmp_path):
    server.printer.update(scale_x=0.99, scale_y=1.01, offset_x_mm=0.5, offset_y_mm=-0.5)
    server.add_sheet(91, borderless=True)
    out = tmp_path / "in-thu"
    e = paired(stores, server, backend=DryRunBackend(out, "Epson L8050", "Epson L8050 Khong le", now=lambda: datetime(2026, 12, 10, 10, 0)))
    e.set_media(1)
    e.tick()
    e.print_selected([91])
    assert server.sheets[91]["status"] == "printed"
    files = sorted(p.name for p in out.iterdir())
    assert files == ["20261210-100000-to91-goc.pdf", "20261210-100000-to91-in.pdf", "20261210-100000-to91.json"]
    plan = json.loads((out / "20261210-100000-to91.json").read_text("utf-8"))
    assert plan["printer"] == "Epson L8050 Khong le" and plan["borderless"]
    assert plan["calibration"] == {"scale_x": 0.99, "scale_y": 1.01, "offset_x_mm": 0.5, "offset_y_mm": -0.5}
    assert abs(plan["size_mm"][0] - 210 * 0.99) < 0.1 and abs(plan["size_mm"][1] - 297 * 1.01) < 0.1


def test_calibration_page_printed_raw(stores, server):
    server.printer.update(scale_x=0.98)
    e = paired(stores, server)
    e.tick()
    e.print_calibration()
    job = e.backend.jobs[0]
    assert job.calibration.scale_x == 1.0 and job.calibration.offset_x_mm == 0, "trang canh chỉnh in thô"
    assert any("Đã in trang canh chỉnh" in t for t in e.popups)


def test_daily_backup_keep_30(stores, server, tmp_path):
    folder = tmp_path / "sao-luu"
    folder.mkdir()
    for d in range(1, 31):
        (folder / f"db-202611{d:02d}-020000.sql.gz").write_bytes(b"old")
    server.backups = {"db-20261210-020000.sql.gz": b"\x1f\x8b backup moi"}
    e = paired(stores, server, now=datetime(2026, 12, 10, 2, 30))
    e.settings.backup_dir = str(folder)
    e.tick()
    assert not (folder / "db-20261210-020000.sql.gz").exists(), "trước 03:00 chưa tải"
    e.now = lambda: datetime(2026, 12, 10, 9, 0)
    e.tick()
    assert (folder / "db-20261210-020000.sql.gz").read_bytes() == b"\x1f\x8b backup moi"
    names = sorted(p.name for p in folder.glob("db-*.sql.gz"))
    assert len(names) == 30 and names[0] == "db-20261102-020000.sql.gz"
    assert e.settings.last_backup_day == "2026-12-10"
    n = len([c for c in server.calls if c[1].startswith("/api/agent/backup")])
    e.tick()
    assert len([c for c in server.calls if c[1].startswith("/api/agent/backup")]) == n, "mỗi ngày một lần"


def test_backup_checksum_mismatch_rejected(stores, server, tmp_path):
    from atn_agent import backup
    from atn_agent.api import ApiClient, ApiError

    server.backups = {"db-20261210-020000.sql.gz": b"abc"}
    api = ApiClient(URL, TOKEN, server)
    orig = server.__call__

    def tamper(method, url, headers, body, timeout):
        r = orig(method, url, headers, body, timeout)
        if url.endswith(".sql.gz"):
            r.body = b"bi thay doi"
        return r

    api.transport = tamper
    with pytest.raises(ApiError, match="SHA-256"):
        backup.pull(api, tmp_path / "b")
    assert not list((tmp_path / "b").glob("*.gz"))


def test_update_check_download_verify_decline(stores, server):
    exe = b"MZ" + b"\0" * 64
    server.release = {"version": "9.0.0", "sha256": hashlib.sha256(exe).hexdigest(), "size": len(exe), "file": "x.exe"}
    server.release_bytes = exe
    e = paired(stores, server)
    e.tick()
    assert e.state.update["version"] == "9.0.0"
    path = e.download_update()
    assert path.read_bytes() == exe and path.name == "AnhTrongNgayAgent-9.0.0.exe"
    # sai SHA-256 → không nhận
    server.release_bytes = b"MZ khac"
    e.state.update_file = ""
    with pytest.raises(Exception, match="SHA-256"):
        e.download_update()
    e.decline_update()
    e.tick()
    assert e.state.update is None, "đã từ chối bản này"
    server.release = {"version": "0.0.1", "sha256": "0" * 64}
    e.tick()
    assert e.state.update is None, "bản cũ hơn"
