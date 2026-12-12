"""Tự cập nhật (SPEC 12.3): kiểm tra bản mới trên server, tải .exe, kiểm SHA-256, thay thế khi người dùng đồng ý."""
from __future__ import annotations

import os
import re
import subprocess
import sys
from pathlib import Path

from . import APP_NAME, __version__
from .api import ApiClient

VERSION_RE = re.compile(r"^\d{1,3}\.\d{1,3}\.\d{1,3}$")


def parse_version(v: str) -> tuple[int, int, int]:
    if not VERSION_RE.match(v or ""):
        raise ValueError(f"Phiên bản không hợp lệ: {v!r}")
    a, b, c = (int(x) for x in v.split("."))
    return a, b, c


def is_newer(remote: str, local: str = __version__) -> bool:
    try:
        return parse_version(remote) > parse_version(local)
    except ValueError:
        return False


def download(api: ApiClient, info: dict, folder: Path) -> Path:
    """Tải bản mới vào thư mục cập nhật; sai SHA-256 hoặc không phải .exe thì xoá và báo lỗi."""
    version = str(info.get("version", ""))
    parse_version(version)
    sha = str(info.get("sha256", "")).lower()
    if not re.fullmatch(r"[0-9a-f]{64}", sha):
        raise ValueError("Server không công bố SHA-256 hợp lệ.")
    dest = folder / f"{APP_NAME}-{version}.exe"
    api.download("/api/agent/release/file", dest, expect_sha256=sha)
    if dest.read_bytes()[:2] != b"MZ":
        dest.unlink()
        raise ValueError("Tệp tải về không phải chương trình Windows.")
    return dest


def swap_script(new_exe: Path, current_exe: Path, pid: int) -> str:
    """Tệp .cmd: chờ agent cũ thoát, chép đè, chạy bản mới, tự xoá."""
    return "\r\n".join([
        "@echo off",
        "setlocal",
        f':wait\r\ntasklist /FI "PID eq {pid}" | find "{pid}" >nul\r\nif not errorlevel 1 (timeout /t 1 /nobreak >nul & goto wait)',
        f'copy /Y "{new_exe}" "{current_exe}" >nul || (echo Khong thay duoc agent & pause & exit /b 1)',
        f'start "" "{current_exe}"',
        'del "%~f0"',
        "",
    ])


def apply(new_exe: Path) -> bool:  # pragma: no cover - Windows, bản đóng gói
    """Chạy tệp .cmd thay thế rồi trả về True (agent cần thoát ngay). Bản chạy từ mã nguồn thì không thay."""
    if sys.platform != "win32" or not getattr(sys, "frozen", False):
        return False
    current = Path(sys.executable)
    script = new_exe.parent / "cap-nhat.cmd"
    script.write_text(swap_script(new_exe, current, os.getpid()), "utf-8")
    subprocess.Popen(["cmd", "/c", str(script)], creationflags=0x08000000 | 0x00000008, close_fds=True)  # CREATE_NO_WINDOW | DETACHED
    return True
