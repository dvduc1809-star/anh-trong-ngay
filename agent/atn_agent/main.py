"""Điểm vào của agent: giao diện (mặc định), hoặc dòng lệnh (--version, --self-test, --headless, --pair, --dry-run)."""
from __future__ import annotations

import argparse
import io
import logging
import os
import sys
import threading
from pathlib import Path

from . import APP_TITLE, __version__
from .config import ConfigStore
from .engine import Engine
from .printing import Backend, DryRunBackend, GdiBackend, RealWin32
from .secret import TokenStore

log = logging.getLogger("atn")


def _console() -> io.TextIOBase | None:
    """Bản .exe không có cửa sổ dòng lệnh: gắn vào cửa sổ dòng lệnh đã gọi nó (nếu có) để in --version / --self-test."""
    if sys.stdout is not None:
        return sys.stdout  # type: ignore[return-value]
    if sys.platform == "win32":  # pragma: no cover - Windows
        import ctypes

        if ctypes.windll.kernel32.AttachConsole(-1):
            return open("CONOUT$", "w", encoding="utf-8", errors="replace")
    return None


class Output:
    def __init__(self, report: str | None) -> None:
        # có --report (CI, tác vụ tự động): chỉ ghi tệp, không gắn vào cửa sổ dòng lệnh của tiến trình cha
        self.stream = sys.stdout if report else _console()
        self.file = open(report, "w", encoding="utf-8") if report else None

    def __call__(self, line: str) -> None:
        for s in (self.stream, self.file):
            if s is not None:
                s.write(line + "\n")
                s.flush()

    def close(self) -> None:
        if self.file:
            self.file.close()


def make_backend(store: ConfigStore, dry_run: str | None) -> Backend:
    s = store.load()
    folder = dry_run or s.dry_run_dir
    if folder:
        return DryRunBackend(Path(folder), s.printer_normal, s.printer_borderless)
    if sys.platform == "win32":  # pragma: no cover - Windows
        return GdiBackend(RealWin32(), s.printer_normal, s.printer_borderless, s.render_dpi)
    return DryRunBackend(store.base / "in-thu", s.printer_normal, s.printer_borderless)


def build_engine(args: argparse.Namespace, notify=None) -> Engine:
    store = ConfigStore(Path(args.config_dir) if args.config_dir else None)
    store.ensure()
    from . import logs

    logs.setup(store.log_path())
    return Engine(store, TokenStore(store.base), make_backend(store, args.dry_run), notify=notify)


def parse(argv: list[str] | None) -> argparse.Namespace:
    p = argparse.ArgumentParser(prog="AnhTrongNgayAgent", description=APP_TITLE)
    p.add_argument("--version", action="store_true", help="in số phiên bản rồi thoát")
    p.add_argument("--self-test", action="store_true", help="tự kiểm tra (không cần mạng, không cần máy in)")
    p.add_argument("--report", help="ghi kết quả --version / --self-test ra tệp")
    p.add_argument("--headless", action="store_true", help="chạy không giao diện (nhật ký ra màn hình)")
    p.add_argument("--pair", metavar="MA", help="ghép nối bằng mã hoặc chuỗi ATN-PAIR|…|… rồi thoát")
    p.add_argument("--url", default="", help="địa chỉ web (đi kèm --pair khi chỉ nhập mã)")
    p.add_argument("--dry-run", metavar="THU_MUC", help="chạy thử: ghi PDF ra thư mục thay vì in")
    p.add_argument("--config-dir", help="thư mục dữ liệu (mặc định %%APPDATA%%\\AnhTrongNgayAgent)")
    p.add_argument("--minimized", action="store_true", help="mở thu nhỏ xuống khay hệ thống (khi tự chạy cùng Windows)")
    return p.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse(argv)
    if args.version or args.self_test:
        out = Output(args.report)
        try:
            if args.version:
                out(f"AnhTrongNgayAgent {__version__}")
                return 0
            from . import selftest

            return selftest.run(out)
        finally:
            out.close()
    if args.pair:
        out = Output(args.report)
        try:
            e = build_engine(args)
            name = e.pair(args.pair, args.url)
            out(f'Đã ghép nối: thiết bị "{name}" — {e.settings.server_url}')
            return 0
        except Exception as ex:
            out(f"Ghép nối không được: {ex}")
            return 2
        finally:
            out.close()
    if args.headless:
        if sys.stdout is not None:
            h = logging.StreamHandler(sys.stdout)
            h.setFormatter(logging.Formatter("%(asctime)s %(message)s", "%H:%M:%S"))
            logging.getLogger("atn").addHandler(h)
        e = build_engine(args)
        if not e.state.paired:
            log.error("Chưa ghép nối: chạy với --pair MA --url https://… trước.")
            return 2
        stop = threading.Event()
        try:
            e.run(stop)
        except KeyboardInterrupt:
            stop.set()
        return 0
    from . import ui  # tkinter chỉ nạp khi có giao diện

    return ui.run(args, build_engine)


if __name__ == "__main__":  # pragma: no cover
    raise SystemExit(main())
