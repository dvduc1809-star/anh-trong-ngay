"""Mỗi ngày tải bản sao lưu CSDL mới nhất về máy Windows, giữ N bản (SPEC 12.3) — một bản sao lưu nằm ngoài server."""
from __future__ import annotations

import re
from pathlib import Path

from .api import ApiClient

NAME_RE = re.compile(r"^db-\d{8}-\d{6}\.sql\.gz$")


def prune(folder: Path, keep: int) -> list[str]:
    """Xoá bản cũ, giữ `keep` bản mới nhất (theo tên — tên chứa ngày giờ). Trả về tên đã xoá."""
    files = sorted(p for p in folder.glob("db-*.sql.gz") if NAME_RE.match(p.name))
    removed = []
    for p in files[: max(0, len(files) - keep)]:
        p.unlink()
        removed.append(p.name)
    return removed


def pull(api: ApiClient, folder: Path, keep: int = 30) -> str | None:
    """Tải bản mới nhất nếu chưa có. Trả về tên tệp vừa tải (None nếu đã có / server chưa có bản nào)."""
    info = api.backup_info()
    if not info:
        return None
    name = str(info.get("name", ""))
    if not NAME_RE.match(name):
        raise ValueError("Tên bản sao lưu không hợp lệ.")
    folder.mkdir(parents=True, exist_ok=True)
    dest = folder / name
    if dest.exists():
        prune(folder, keep)
        return None
    api.download(f"/api/agent/backup/{name}", dest, expect_sha256=str(info.get("sha256") or "") or None)
    prune(folder, keep)
    return name
