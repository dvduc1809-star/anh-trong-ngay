"""Tự chạy khi Windows khởi động (tuỳ chọn): khoá HKCU\\...\\Run của tài khoản hiện tại."""
from __future__ import annotations

import sys

from . import APP_NAME

RUN_KEY = r"Software\Microsoft\Windows\CurrentVersion\Run"


def command() -> str:
    exe = sys.executable if getattr(sys, "frozen", False) else f'{sys.executable}" -m "atn_agent'
    return f'"{exe}" --minimized'


def set_enabled(on: bool) -> None:  # pragma: no cover - Windows
    if sys.platform != "win32":
        return
    import winreg

    with winreg.OpenKey(winreg.HKEY_CURRENT_USER, RUN_KEY, 0, winreg.KEY_SET_VALUE) as k:
        if on:
            winreg.SetValueEx(k, APP_NAME, 0, winreg.REG_SZ, command())
        else:
            try:
                winreg.DeleteValue(k, APP_NAME)
            except FileNotFoundError:
                pass


def is_enabled() -> bool:  # pragma: no cover - Windows
    if sys.platform != "win32":
        return False
    import winreg

    try:
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, RUN_KEY) as k:
            winreg.QueryValueEx(k, APP_NAME)
            return True
    except FileNotFoundError:
        return False
