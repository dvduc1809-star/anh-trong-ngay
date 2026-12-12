"""Cài đặt của agent (tệp config.json trong thư mục dữ liệu của người dùng). Token KHÔNG nằm ở đây (xem secret.py)."""
from __future__ import annotations

import json
import os
import sys
from dataclasses import asdict, dataclass, field, fields
from pathlib import Path

from . import APP_NAME

MODES = ("auto", "ask", "paused")
MODE_LABEL = {"auto": "Tự động", "ask": "Hỏi trước", "paused": "Tạm dừng"}


def home_dir() -> Path:
    """%APPDATA%\\AnhTrongNgayAgent trên Windows; ~/.config/anh-trong-ngay-agent nơi khác. Đổi bằng biến ATN_AGENT_HOME."""
    env = os.environ.get("ATN_AGENT_HOME")
    if env:
        return Path(env)
    if sys.platform == "win32" and os.environ.get("APPDATA"):
        return Path(os.environ["APPDATA"]) / APP_NAME
    return Path.home() / ".config" / "anh-trong-ngay-agent"


@dataclass
class Settings:
    server_url: str = ""
    mode: str = "ask"  # SPEC 12.3: mặc định Hỏi trước cho tới khi máy in đã canh chỉnh
    media_id: int | None = None
    printer_normal: str = ""  # tên máy in Windows dùng preset "bình thường"
    printer_borderless: str = ""  # tên máy in Windows (bản sao) dùng preset "không lề"
    dry_run_dir: str = ""  # có giá trị = chạy thử: ghi PDF ra thư mục thay vì in
    render_dpi: int = 300
    autostart: bool = False
    backup_dir: str = ""
    backup_keep: int = 30
    last_backup_day: str = ""
    declined_version: str = ""
    extra: dict = field(default_factory=dict)

    def normalized(self) -> "Settings":
        if self.mode not in MODES:
            self.mode = "ask"
        self.render_dpi = max(150, min(600, int(self.render_dpi or 300)))
        self.backup_keep = max(1, min(365, int(self.backup_keep or 30)))
        self.server_url = self.server_url.strip().rstrip("/")
        return self


class ConfigStore:
    def __init__(self, base: Path | None = None) -> None:
        self.base = Path(base) if base else home_dir()
        self.path = self.base / "config.json"

    def ensure(self) -> Path:
        self.base.mkdir(parents=True, exist_ok=True)
        return self.base

    def load(self) -> Settings:
        if not self.path.exists():
            return Settings().normalized()
        try:
            data = json.loads(self.path.read_text("utf-8"))
        except (OSError, ValueError):
            return Settings().normalized()
        known = {f.name for f in fields(Settings)}
        return Settings(**{k: v for k, v in data.items() if k in known}).normalized()

    def save(self, s: Settings) -> None:
        self.ensure()
        tmp = self.path.with_suffix(".tmp")
        tmp.write_text(json.dumps(asdict(s.normalized()), ensure_ascii=False, indent=2), "utf-8")
        os.replace(tmp, self.path)

    def default_backup_dir(self) -> Path:
        return self.base / "sao-luu"

    def updates_dir(self) -> Path:
        return self.base / "cap-nhat"

    def log_path(self) -> Path:
        return self.base / "agent.log"
