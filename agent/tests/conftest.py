"""Đồ dùng chung cho test agent: server giả (giống /api/agent/* của web), bộ bảo vệ token giả, PDF mẫu A4."""
from __future__ import annotations

import hashlib
import io
import json
import re
from dataclasses import dataclass, field
from pathlib import Path

import pytest
from PIL import Image, ImageDraw

from atn_agent.api import Response
from atn_agent.config import ConfigStore
from atn_agent.secret import TokenStore

TOKEN = "atn_" + "ab" * 32
MM = 100 / 25.4  # điểm ảnh mỗi mm của PDF mẫu (100 DPI)


def make_pdf(path: Path | None = None, squares: list[tuple[float, float, float]] | None = None) -> bytes:
    """PDF một trang A4 (100 DPI) có các ô vuông đen (x mm, y mm, cạnh mm) tính từ góc trên trái."""
    img = Image.new("RGB", (round(210 * MM), round(297 * MM)), "white")
    d = ImageDraw.Draw(img)
    for x, y, s in squares or [(50, 60, 10)]:
        d.rectangle([round(x * MM), round(y * MM), round((x + s) * MM) - 1, round((y + s) * MM) - 1], fill="black")
    buf = io.BytesIO()
    img.save(buf, "PDF", resolution=100)
    data = buf.getvalue()
    if path is not None:
        path.write_bytes(data)
    return data


class FakeProtector:
    """Thay DPAPI khi test: đảo byte + tiền tố (đủ để chứng minh token không nằm dạng chữ thường trên đĩa)."""

    def protect(self, data: bytes) -> bytes:
        return b"P1" + bytes(b ^ 0x5A for b in data)

    def unprotect(self, blob: bytes) -> bytes:
        if not blob.startswith(b"P1"):
            raise ValueError("hỏng")
        return bytes(b ^ 0x5A for b in blob[2:])


@dataclass
class FakeServer:
    """Mô phỏng hành vi API agent của web (src/Agents.php) đủ cho test bộ máy."""

    code: str = "ABCDEFGH"
    token: str = TOKEN
    revoked: bool = False
    calibrated: bool = True
    open_now: bool = True
    backup_allowed: bool = True
    online: bool = True
    sheets: dict[int, dict] = field(default_factory=dict)
    calls: list[tuple[str, str, dict | None]] = field(default_factory=list)
    printer: dict = field(default_factory=lambda: {"id": 1, "name": "Epson L8050", "borderless": True, "calibrated": True,
                                                    "scale_x": 1.0, "scale_y": 1.0, "offset_x_mm": 0.0, "offset_y_mm": 0.0})
    media_id: int | None = None
    release: dict | None = None
    release_bytes: bytes = b""
    backups: dict[str, bytes] = field(default_factory=dict)
    pdf: bytes = field(default_factory=make_pdf)
    fail_results: int = 0

    def add_sheet(self, sid: int, media: int = 1, needs_check: bool = False, borderless: bool = False, order: str = "DH001", name: str = "1/1") -> None:
        self.sheets[sid] = {"id": sid, "order": order, "name": name, "media_id": media, "media": "Giấy ảnh bóng" if media == 1 else "Decal",
                            "borderless": borderless, "needs_check": needs_check, "status": "queued", "agent": None}

    # ---- transport
    def __call__(self, method: str, url: str, headers: dict, body: bytes | None, timeout: int) -> Response:
        path = url.split("://", 1)[1].split("/", 1)[1]
        path = "/" + path
        data = json.loads(body.decode()) if body else None
        self.calls.append((method, path, data))
        if not self.online:
            from atn_agent.api import ApiError

            raise ApiError(0, "network", "mất mạng")
        if path == "/api/agent/pair":
            if data and data.get("code") == self.code:
                return self._json({"ok": True, "token": self.token, "config": self._config()})
            return self._json({"ok": False, "error": "bad_code"}, 400)
        if headers.get("Authorization") != "Bearer " + self.token or self.revoked:
            return self._json({"ok": False, "error": "revoked" if self.revoked else "bad_token"}, 401)
        if path == "/api/agent/config":
            return self._json({"ok": True, **self._config()})
        if path == "/api/agent/poll":
            self.media_id = data.get("media_id")
            mine = [self._public(s) for s in self.sheets.values() if s["status"] == "queued" and s["media_id"] == self.media_id]
            others: dict[int, int] = {}
            for s in self.sheets.values():
                if s["status"] == "queued" and s["media_id"] != self.media_id:
                    others[s["media_id"]] = others.get(s["media_id"], 0) + 1
            return self._json({"ok": True, "sheets": mine, "other_media": [{"id": k, "name": "Decal" if k == 2 else "Giấy ảnh bóng", "n": n} for k, n in others.items()],
                               "open_now": self.open_now, "calibrated": self.calibrated, "mode": data.get("mode"), "release": self.release, "poll_seconds": 10})
        if path == "/api/agent/claim":
            if data["media_id"] != self.media_id:
                return self._json({"ok": False, "error": "media_mismatch"}, 409)
            if data["mode"] == "auto" and not self.calibrated:
                return self._json({"ok": False, "error": "not_calibrated"}, 409)
            if data["mode"] == "auto" and not self.open_now:
                return self._json({"ok": False, "error": "closed"}, 409)
            got, rej = [], {}
            for sid in data["sheet_ids"]:
                s = self.sheets.get(sid)
                if s is None or s["status"] != "queued":
                    rej[str(sid)] = "taken"
                elif s["media_id"] != data["media_id"]:
                    rej[str(sid)] = "wrong_media"
                elif s["needs_check"] and (data["mode"] == "auto" or not data.get("confirm_partial")):
                    rej[str(sid)] = "needs_check"
                else:
                    s.update(status="printing", agent="me", needs_check=False)
                    got.append(self._public(s) | {"pdf": f"/api/agent/sheets/{sid}.pdf"})
            return self._json({"ok": True, "sheets": got, "rejected": rej, "lease_until": "2026-12-10 10:10:00"})
        m = re.fullmatch(r"/api/agent/sheets/(\d+)\.pdf", path)
        if m:
            s = self.sheets.get(int(m[1]))
            if not s or s["status"] != "printing":
                return self._json({"ok": False, "error": "not_leased"}, 409)
            return Response(200, {"content-type": "application/pdf"}, self.pdf)
        m = re.fullmatch(r"/api/agent/sheets/(\d+)/(result|release)", path)
        if m:
            s = self.sheets.get(int(m[1]))
            if not s or s["status"] != "printing":
                return self._json({"ok": False, "error": "not_leased"}, 409)
            if m[2] == "release":
                s["status"] = "queued"
            else:
                if self.fail_results > 0:
                    self.fail_results -= 1
                    return self._json({"ok": False, "error": "server"}, 503)
                s["status"] = data["status"]
                s["error"] = data.get("error", "")
            return self._json({"ok": True})
        if path == "/api/agent/calibration.pdf":
            return Response(200, {}, self.pdf)
        if path == "/api/agent/backup":
            if not self.backup_allowed:
                return self._json({"ok": False, "error": "backup_disabled"}, 403)
            if not self.backups:
                return self._json({"ok": True, "backup": None})
            name = sorted(self.backups)[-1]
            return self._json({"ok": True, "backup": {"name": name, "size": len(self.backups[name]), "sha256": hashlib.sha256(self.backups[name]).hexdigest()}})
        m = re.fullmatch(r"/api/agent/backup/(db-\d{8}-\d{6}\.sql\.gz)", path)
        if m and m[1] in self.backups:
            b = self.backups[m[1]]
            return Response(200, {"x-checksum-sha256": hashlib.sha256(b).hexdigest()}, b)
        if path == "/api/agent/release":
            return self._json({"ok": True, "release": self.release})
        if path == "/api/agent/release/file" and self.release:
            return Response(200, {"x-checksum-sha256": self.release["sha256"]}, self.release_bytes)
        return self._json({"ok": False, "error": "not_found"}, 404)

    def _public(self, s: dict) -> dict:
        return {k: v for k, v in s.items() if k not in ("status", "agent", "error")}

    def _config(self) -> dict:
        return {"agent": {"id": 1, "name": "Máy quầy", "backup": self.backup_allowed}, "shop": {"name": "Ảnh Trong Ngày", "open_now": self.open_now},
                "printer": self.printer | {"calibrated": self.calibrated}, "media": [{"id": 1, "name": "Giấy ảnh bóng"}, {"id": 2, "name": "Decal"}],
                "poll_seconds": 10, "lease_minutes": 10, "release": self.release}

    @staticmethod
    def _json(d: dict, status: int = 200) -> Response:
        return Response(status, {"content-type": "application/json"}, json.dumps(d).encode())


@pytest.fixture
def server() -> FakeServer:
    return FakeServer()


@pytest.fixture
def home(tmp_path: Path) -> Path:
    return tmp_path / "home"


@pytest.fixture
def stores(home: Path) -> tuple[ConfigStore, TokenStore]:
    return ConfigStore(home), TokenStore(home, FakeProtector())
