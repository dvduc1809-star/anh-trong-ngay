"""Gọi API /api/agent/* của web (SPEC 12.2): chỉ HTTPS, Bearer token, JSON."""
from __future__ import annotations

import hashlib
import json
import os
import socket
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass
from pathlib import Path
from typing import Callable

from . import APP_NAME, __version__

LOCAL_HOSTS = {"localhost", "127.0.0.1", "::1"}
TIMEOUT = 30
DOWNLOAD_TIMEOUT = 120


class ApiError(Exception):
    """Lỗi server trả về (status HTTP + mã lỗi) hoặc lỗi mạng (status 0)."""

    def __init__(self, status: int, code: str, message: str = "") -> None:
        super().__init__(message or f"{status} {code}")
        self.status = status
        self.code = code

    @property
    def unauthorized(self) -> bool:
        return self.status == 401

    @property
    def network(self) -> bool:
        return self.status == 0


@dataclass
class Response:
    status: int
    headers: dict[str, str]
    body: bytes

    def json(self) -> dict:
        try:
            d = json.loads(self.body.decode("utf-8"))
        except (UnicodeDecodeError, ValueError) as e:
            raise ApiError(self.status, "bad_response", "Server trả về dữ liệu không đọc được.") from e
        if not isinstance(d, dict):
            raise ApiError(self.status, "bad_response")
        return d


Transport = Callable[[str, str, dict[str, str], bytes | None, int], Response]


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):  # noqa: D401
        raise urllib.error.HTTPError(req.full_url, code, f"redirect to {newurl}", headers, fp)


def urllib_transport(method: str, url: str, headers: dict[str, str], body: bytes | None, timeout: int) -> Response:
    """Không theo chuyển hướng (tránh POST bị đổi thành GET, tránh rò token sang địa chỉ khác)."""
    opener = urllib.request.build_opener(_NoRedirect())
    req = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with opener.open(req, timeout=timeout) as r:
            return Response(r.status, {k.lower(): v for k, v in r.headers.items()}, r.read())
    except urllib.error.HTTPError as e:
        data = e.read() if e.fp else b""
        return Response(e.code, {k.lower(): v for k, v in (e.headers or {}).items()}, data)
    except (urllib.error.URLError, socket.timeout, TimeoutError, ConnectionError, OSError) as e:
        raise ApiError(0, "network", f"Không kết nối được tới web: {getattr(e, 'reason', e)}") from e


def check_url(url: str) -> str:
    """Địa chỉ web phải là https:// (cho phép http://localhost khi phát triển, hoặc ATN_ALLOW_HTTP=1)."""
    url = url.strip().rstrip("/")
    p = urllib.parse.urlparse(url)
    if p.scheme not in ("https", "http") or not p.hostname:
        raise ValueError("Nhập địa chỉ web dạng https://ten-mien.vn")
    if p.scheme == "http" and p.hostname not in LOCAL_HOSTS and os.environ.get("ATN_ALLOW_HTTP") != "1":
        raise ValueError("Agent chỉ kết nối qua HTTPS (địa chỉ phải bắt đầu bằng https://).")
    if p.path not in ("", "/") or p.query or p.fragment:
        raise ValueError("Chỉ nhập địa chỉ trang chủ, vd https://anhtrongngay.vn")
    return f"{p.scheme}://{p.netloc}"


def parse_pairing(text: str, url: str = "") -> tuple[str, str]:
    """Nhận mã "ABCD-EFGH" (kèm địa chỉ web nhập riêng) hoặc chuỗi ghép nối "ATN-PAIR|https://…|ABCD-EFGH" (mã QR)."""
    t = text.strip()
    if t.upper().startswith("ATN-PAIR|"):
        parts = t.split("|")
        if len(parts) != 3:
            raise ValueError("Chuỗi ghép nối không đúng.")
        url, t = parts[1], parts[2]
    code = "".join(ch for ch in t.upper() if ch.isalnum())
    if len(code) != 8:
        raise ValueError("Mã ghép nối gồm 8 chữ và số, vd ABCD-EFGH.")
    return check_url(url), code


class ApiClient:
    def __init__(self, base_url: str, token: str | None = None, transport: Transport | None = None) -> None:
        self.base = check_url(base_url)
        self.token = token
        self.transport = transport or urllib_transport

    def _headers(self, extra: dict[str, str] | None = None) -> dict[str, str]:
        h = {"User-Agent": f"{APP_NAME}/{__version__}", "Accept": "application/json"}
        if self.token:
            h["Authorization"] = "Bearer " + self.token
        return h | (extra or {})

    def request(self, method: str, path: str, data: dict | None = None, timeout: int = TIMEOUT) -> Response:
        body = None
        headers = self._headers()
        if data is not None:
            body = json.dumps(data, ensure_ascii=False).encode("utf-8")
            headers["Content-Type"] = "application/json"
        r = self.transport(method, self.base + path, headers, body, timeout)
        if r.status >= 300:
            code = "http_" + str(r.status)
            try:
                code = str(json.loads(r.body.decode("utf-8")).get("error") or code)
            except (UnicodeDecodeError, ValueError, AttributeError):
                pass
            raise ApiError(r.status, code)
        return r

    def json(self, method: str, path: str, data: dict | None = None) -> dict:
        return self.request(method, path, data).json()

    # ---- API
    def pair(self, code: str, hostname: str) -> dict:
        return self.json("POST", "/api/agent/pair", {"code": code, "version": __version__, "hostname": hostname})

    def config(self) -> dict:
        return self.json("GET", "/api/agent/config")

    def poll(self, state: dict) -> dict:
        return self.json("POST", "/api/agent/poll", state)

    def claim(self, ids: list[int], media_id: int, mode: str, confirm_partial: bool = False) -> dict:
        return self.json("POST", "/api/agent/claim", {"sheet_ids": ids, "media_id": media_id, "mode": mode, "confirm_partial": confirm_partial})

    def result(self, sheet_id: int, status: str, error: str = "") -> dict:
        return self.json("POST", f"/api/agent/sheets/{int(sheet_id)}/result", {"status": status, "error": error[:300]})

    def release(self, sheet_id: int, reason: str) -> dict:
        return self.json("POST", f"/api/agent/sheets/{int(sheet_id)}/release", {"reason": reason[:200]})

    def backup_info(self) -> dict | None:
        return self.json("GET", "/api/agent/backup").get("backup")

    def release_info(self) -> dict | None:
        return self.json("GET", "/api/agent/release").get("release")

    def download(self, path: str, dest: Path, expect_sha256: str | None = None) -> str:
        """Tải về tệp tạm rồi đổi tên; kiểm SHA-256 nếu có (từ tham số hoặc header X-Checksum-Sha256). Trả về SHA-256."""
        r = self.request("GET", path, timeout=DOWNLOAD_TIMEOUT)
        digest = hashlib.sha256(r.body).hexdigest()
        want = (expect_sha256 or r.headers.get("x-checksum-sha256") or "").lower()
        if want and digest != want:
            raise ApiError(r.status, "checksum", "Tệp tải về sai mã kiểm tra SHA-256 (hỏng khi tải hoặc bị thay đổi).")
        dest.parent.mkdir(parents=True, exist_ok=True)
        tmp = dest.with_name(dest.name + ".part")
        tmp.write_bytes(r.body)
        os.replace(tmp, dest)
        return digest
