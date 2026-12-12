"""Biểu tượng khay hệ thống (Windows) viết bằng pywin32 (Shell_NotifyIcon) — không thêm thư viện ngoài.

Menu: Mở cửa sổ · Tự động / Hỏi trước / Tạm dừng · Tiếp tục (đã đổi giấy) · Thoát. Bấm đúp: mở cửa sổ.
Thông báo dạng bong bóng: "Có 3 tờ Decal chờ — đổi giấy rồi bấm Tiếp tục".
"""
from __future__ import annotations  # pragma: no cover - chỉ chạy trên Windows

import sys
import threading
from pathlib import Path
from typing import Callable

from . import APP_TITLE

WM_TRAY = 0x0400 + 20  # WM_USER + 20
IDS = {1001: "show", 1002: "auto", 1003: "ask", 1004: "paused", 1005: "resume", 1009: "exit"}


class Tray:  # pragma: no cover - Windows
    def __init__(self, on_show: Callable[[], None], on_exit: Callable[[], None], on_mode: Callable[[str], None], on_resume: Callable[[], None]) -> None:
        import win32con
        import win32gui

        self.gui = win32gui
        self.con = win32con
        self.on_show, self.on_exit, self.on_mode, self.on_resume = on_show, on_exit, on_mode, on_resume
        self.hwnd = 0
        self._ready = threading.Event()
        self._thread = threading.Thread(target=self._loop, daemon=True, name="tray")

    def start(self) -> None:
        self._thread.start()
        if not self._ready.wait(5):
            raise RuntimeError("khay hệ thống không phản hồi")
        if not self.hwnd:
            raise RuntimeError("không tạo được cửa sổ khay")

    def _icon(self) -> int:
        g, c = self.gui, self.con
        base = Path(getattr(sys, "_MEIPASS", Path(__file__).resolve().parent.parent))
        ico = base / "assets" / "icon.ico"
        if ico.exists():
            try:
                return g.LoadImage(0, str(ico), c.IMAGE_ICON, 0, 0, c.LR_LOADFROMFILE | c.LR_DEFAULTSIZE)
            except Exception:
                pass
        return g.LoadIcon(0, c.IDI_APPLICATION)

    def _loop(self) -> None:
        g, c = self.gui, self.con
        try:
            wc = g.WNDCLASS()
            wc.hInstance = g.GetModuleHandle(None)
            wc.lpszClassName = "AnhTrongNgayAgentTray"
            wc.lpfnWndProc = {WM_TRAY: self._on_tray, c.WM_COMMAND: self._on_command, c.WM_DESTROY: self._on_destroy}
            cls = g.RegisterClass(wc)
            self.hwnd = g.CreateWindow(cls, APP_TITLE, 0, 0, 0, 0, 0, 0, 0, wc.hInstance, None)
            self.hicon = self._icon()
            g.Shell_NotifyIcon(g.NIM_ADD, (self.hwnd, 0, g.NIF_ICON | g.NIF_MESSAGE | g.NIF_TIP, WM_TRAY, self.hicon, APP_TITLE))
        except Exception:
            self.hwnd = 0
            self._ready.set()
            return
        self._ready.set()
        g.PumpMessages()

    def _on_tray(self, hwnd, msg, wparam, lparam):
        c = self.con
        if lparam == c.WM_LBUTTONDBLCLK:
            self.on_show()
        elif lparam == c.WM_RBUTTONUP:
            self._menu()
        return 0

    def _menu(self) -> None:
        g, c = self.gui, self.con
        m = g.CreatePopupMenu()
        g.AppendMenu(m, c.MF_STRING, 1001, "Mở cửa sổ agent")
        g.AppendMenu(m, c.MF_SEPARATOR, 0, "")
        g.AppendMenu(m, c.MF_STRING, 1002, "Chế độ: Tự động")
        g.AppendMenu(m, c.MF_STRING, 1003, "Chế độ: Hỏi trước")
        g.AppendMenu(m, c.MF_STRING, 1004, "Chế độ: Tạm dừng")
        g.AppendMenu(m, c.MF_STRING, 1005, "Tiếp tục (đã đổi giấy)")
        g.AppendMenu(m, c.MF_SEPARATOR, 0, "")
        g.AppendMenu(m, c.MF_STRING, 1009, "Thoát agent")
        x, y = g.GetCursorPos()
        g.SetForegroundWindow(self.hwnd)
        g.TrackPopupMenu(m, c.TPM_LEFTALIGN, x, y, 0, self.hwnd, None)
        g.PostMessage(self.hwnd, c.WM_NULL, 0, 0)

    def _on_command(self, hwnd, msg, wparam, lparam):
        act = IDS.get(wparam & 0xFFFF)
        if act == "show":
            self.on_show()
        elif act in ("auto", "ask", "paused"):
            self.on_mode(act)
        elif act == "resume":
            self.on_resume()
        elif act == "exit":
            self.on_exit()
        return 0

    def _on_destroy(self, hwnd, msg, wparam, lparam):
        try:
            self.gui.Shell_NotifyIcon(self.gui.NIM_DELETE, (self.hwnd, 0))
        except Exception:
            pass
        self.gui.PostQuitMessage(0)
        return 0

    def notify(self, title: str, text: str) -> None:
        g = self.gui
        if not self.hwnd:
            return
        try:
            g.Shell_NotifyIcon(g.NIM_MODIFY, (self.hwnd, 0, g.NIF_INFO, WM_TRAY, self.hicon, APP_TITLE, text[:255], 10, title[:63], g.NIIF_INFO))
        except Exception:
            pass

    def stop(self) -> None:
        if self.hwnd:
            try:
                self.gui.PostMessage(self.hwnd, self.con.WM_CLOSE, 0, 0)
            except Exception:
                pass
