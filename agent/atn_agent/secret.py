"""Lưu token agent bằng Windows DPAPI (CryptProtectData), không bao giờ lưu dạng chữ thường (SPEC 12.2).

Trên máy không phải Windows (chỉ dùng khi phát triển / test) phải truyền bộ bảo vệ riêng — không có cách lưu "tạm" không mã hoá.
"""
from __future__ import annotations

import os
import sys
from pathlib import Path
from typing import Protocol

DESCRIPTION = "AnhTrongNgayAgent token"
ENTROPY = b"anh-trong-ngay-agent/v1"


class Protector(Protocol):
    def protect(self, data: bytes) -> bytes: ...
    def unprotect(self, blob: bytes) -> bytes: ...


class SecretError(RuntimeError):
    pass


class DpapiProtector:
    """Mã hoá theo tài khoản Windows hiện tại: chép tệp sang máy / tài khoản khác thì không giải mã được."""

    def __init__(self) -> None:
        if sys.platform != "win32":
            raise SecretError("DPAPI chỉ có trên Windows.")
        import win32crypt  # pywin32

        self._c = win32crypt

    def protect(self, data: bytes) -> bytes:
        return self._c.CryptProtectData(data, DESCRIPTION, ENTROPY, None, None, 0)

    def unprotect(self, blob: bytes) -> bytes:
        return self._c.CryptUnprotectData(blob, ENTROPY, None, None, 0)[1]


def default_protector() -> Protector:
    return DpapiProtector()


class TokenStore:
    def __init__(self, base: Path, protector: Protector | None = None) -> None:
        self.path = Path(base) / "token.bin"
        self._protector = protector

    @property
    def protector(self) -> Protector:
        if self._protector is None:
            self._protector = default_protector()
        return self._protector

    def save(self, token: str) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        blob = self.protector.protect(token.encode("utf-8"))
        if token.encode("utf-8") in blob:
            raise SecretError("Bộ bảo vệ không mã hoá token.")
        tmp = self.path.with_suffix(".tmp")
        tmp.write_bytes(blob)
        os.replace(tmp, self.path)

    def load(self) -> str | None:
        if not self.path.exists():
            return None
        try:
            return self.protector.unprotect(self.path.read_bytes()).decode("utf-8")
        except Exception as e:  # tệp hỏng / chép từ máy khác
            raise SecretError("Không đọc được token đã lưu (tệp hỏng hoặc chép từ máy khác). Ghép nối lại.") from e

    def clear(self) -> None:
        try:
            self.path.unlink()
        except FileNotFoundError:
            pass
