"""Bộ máy của agent (không có giao diện, test được): hỏi việc, nhận tờ, in, báo kết quả, sao lưu, cập nhật.

Quy tắc (SPEC 12.3):
- Hỏi server mỗi 10 giây. 3 chế độ: Tự động (chỉ trong giờ mở cửa), Hỏi trước (người vận hành chọn tờ rồi bấm In), Tạm dừng.
  Tự động chỉ bật được khi máy in đã canh chỉnh; chưa canh chỉnh thì chạy như Hỏi trước.
- Chỉ in tờ đúng chất liệu đang nạp. Đổi chất liệu thì phải bấm "Tiếp tục" (xác nhận đã nạp giấy) chế độ Tự động mới in tiếp.
- Tờ "có thể đã in một phần" không bao giờ được in tự động; chỉ in khi người vận hành xác nhận.
- Lỗi trước khi gửi tới máy in (máy in offline, PDF hỏng…) → trả tờ lại (không tính là lỗi). Đã gửi mà lỗi → báo "lỗi".
- Kết quả in chưa báo được (mất mạng) được giữ lại và báo ở lần sau — không bao giờ mất.
"""
from __future__ import annotations

import logging
import queue
import socket
import threading
import time
from dataclasses import dataclass, field
from datetime import datetime
from pathlib import Path
from typing import Any, Callable

from . import __version__
from . import backup as backup_mod
from . import update as update_mod
from .api import ApiClient, ApiError, parse_pairing
from .config import MODES, ConfigStore, Settings
from .placement import Calibration
from .printing import Backend, PrinterStatus, PrintJob
from .secret import SecretError, TokenStore

log = logging.getLogger("atn")

MAX_CLAIM = 5
CONFIG_REFRESH = 600.0
BACKOFF_MAX = 60.0
BACKUP_FROM_HOUR = 3  # web sao lưu sau 02:00

REJECT_LABEL = {
    "taken": "tờ đã được nhận ở nơi khác", "wrong_media": "sai chất liệu", "needs_check": "cần kiểm tra trước khi in lại",
    "not_available": "tờ không còn chờ in",
}
CLAIM_ERROR = {
    "media_mismatch": "Chất liệu trên agent khác với chất liệu đã báo server — chờ vài giây rồi thử lại.",
    "not_calibrated": "Máy in chưa canh chỉnh: chế độ Tự động chưa dùng được.",
    "closed": "Ngoài giờ mở cửa: chế độ Tự động không in.",
    "paused": "Agent đang Tạm dừng.",
}


@dataclass
class Notice:
    at: str
    text: str
    level: str = "info"  # info | warn | error


@dataclass
class State:
    paired: bool = False
    connected: bool = False
    agent_name: str = ""
    last_error: str = ""
    last_poll: str = ""
    sheets: list[dict] = field(default_factory=list)
    other_media: list[dict] = field(default_factory=list)
    calibrated: bool = False
    open_now: bool = False
    printer: PrinterStatus = field(default_factory=lambda: PrinterStatus("unknown"))
    busy: str = ""
    media_confirmed: bool = True
    update: dict | None = None
    update_file: str = ""
    notices: list[Notice] = field(default_factory=list)


class Engine:
    def __init__(self, store: ConfigStore, tokens: TokenStore, backend: Backend, *,
                 transport: Any = None, notify: Callable[[str, str], None] | None = None,
                 now: Callable[[], datetime] = datetime.now, hostname: str | None = None) -> None:
        self.store = store
        self.tokens = tokens
        self.backend = backend
        self.transport = transport
        self.notify_cb = notify or (lambda title, text: None)
        self.now = now
        self.hostname = (hostname or socket.gethostname())[:60]
        self.settings: Settings = store.load()
        self.state = State()
        self.server_config: dict = {}
        self._config_at = 0.0
        self.api: ApiClient | None = None
        self.unreported: list[tuple[int, str, str]] = []
        self._lock = threading.RLock()
        self._actions: queue.Queue[Callable[[], None]] = queue.Queue()
        self._backoff = 0.0
        self._media_notice_key: tuple | None = None
        self._backup_try_hour = ""
        self.work = store.ensure() / "tam"
        self._load_token()

    # ------------------------------------------------------------------ tiện ích
    def _note(self, text: str, level: str = "info", popup: bool = False) -> None:
        log.log(logging.ERROR if level == "error" else logging.WARNING if level == "warn" else logging.INFO, text)
        with self._lock:
            self.state.notices.append(Notice(self.now().strftime("%H:%M:%S"), text, level))
            del self.state.notices[:-50]
        if popup:
            self.notify_cb("Ảnh Trong Ngày", text)

    def _save(self) -> None:
        self.store.save(self.settings)

    def _load_token(self) -> None:
        if not self.settings.server_url:
            return
        try:
            tok = self.tokens.load()
        except SecretError as e:
            self._note(str(e), "error")
            tok = None
        if tok:
            self.api = ApiClient(self.settings.server_url, tok, self.transport)
            self.state.paired = True

    def calibration(self) -> Calibration:
        return Calibration.from_printer(self.server_config.get("printer"))

    def media(self) -> list[dict]:
        return list(self.server_config.get("media") or [])

    def media_name(self, mid: int | None) -> str:
        for m in self.media():
            if int(m["id"]) == mid:
                return str(m["name"])
        return "—" if mid is None else f"chất liệu #{mid}"

    def effective_mode(self) -> str:
        m = self.settings.mode
        if m == "auto" and not self.state.calibrated:
            return "ask"
        return m

    # ------------------------------------------------------------------ ghép nối
    def pair(self, text: str, url: str = "") -> str:
        base, code = parse_pairing(text, url)
        client = ApiClient(base, None, self.transport)
        r = client.pair(code, self.hostname)
        token = str(r["token"])
        self.tokens.save(token)
        with self._lock:
            self.settings.server_url = base
            self._save()
            self.api = ApiClient(base, token, self.transport)
            self.server_config = dict(r.get("config") or {})
            self._config_at = time.monotonic()
            self.state.paired = True
            self.state.agent_name = str((self.server_config.get("agent") or {}).get("name", ""))
            self.state.last_error = ""
        self._note(f'Đã ghép nối với {base} (thiết bị "{self.state.agent_name}").', popup=True)
        return self.state.agent_name

    def unpair(self, reason: str) -> None:
        with self._lock:
            self.tokens.clear()
            self.api = None
            self.state.paired = False
            self.state.connected = False
            self.state.sheets = []
            self.state.last_error = reason
        self._note(reason, "error", popup=True)

    # ------------------------------------------------------------------ thao tác người dùng
    def set_mode(self, mode: str) -> str:
        if mode not in MODES:
            raise ValueError("Chế độ không hợp lệ.")
        if mode == "auto" and not self.state.calibrated:
            raise ValueError("Máy in chưa canh chỉnh: in trang canh chỉnh, đo và nhập số đo trong trang Máy in của web trước khi bật Tự động.")
        with self._lock:
            self.settings.mode = mode
            self._save()
        self._note(f"Chế độ: {dict(auto='Tự động', ask='Hỏi trước', paused='Tạm dừng')[mode]}.")
        return mode

    def set_media(self, media_id: int) -> None:
        with self._lock:
            changed = self.settings.media_id != media_id
            self.settings.media_id = media_id
            self._save()
            if changed:
                self.state.media_confirmed = False
                self.state.sheets = []
        if changed:
            self._note(f"Đã chọn chất liệu: {self.media_name(media_id)}. Nạp đúng giấy rồi bấm Tiếp tục.")

    def resume(self) -> None:
        with self._lock:
            self.state.media_confirmed = True
        self._note(f"Tiếp tục in trên {self.media_name(self.settings.media_id)}.")

    def submit(self, fn: Callable[[], None]) -> None:
        """Việc của giao diện (in, canh chỉnh, cập nhật) chạy trong luồng của bộ máy để không gọi API song song."""
        self._actions.put(fn)

    # ------------------------------------------------------------------ vòng lặp
    def run(self, stop: threading.Event) -> None:  # pragma: no cover - vòng lặp thật; test gọi tick()
        next_tick = 0.0
        while not stop.is_set():
            timeout = max(0.0, next_tick - time.monotonic())
            try:
                fn = self._actions.get(timeout=min(timeout, 1.0))
            except queue.Empty:
                fn = None
            if fn is not None:
                try:
                    fn()
                except Exception as e:
                    self._note(f"Lỗi: {e}", "error")
                continue
            if time.monotonic() >= next_tick:
                try:
                    self.tick()
                except Exception as e:
                    log.exception("tick")
                    self._note(f"Lỗi không mong đợi: {e}", "error")
                next_tick = time.monotonic() + self.poll_interval()

    def poll_interval(self) -> float:
        base = float(self.server_config.get("poll_seconds") or 10)
        return max(base, self._backoff)

    def drain(self) -> None:
        """Chạy hết việc đang chờ (dùng trong test)."""
        while True:
            try:
                fn = self._actions.get_nowait()
            except queue.Empty:
                return
            fn()

    def tick(self) -> str:
        if self.api is None:
            return "unpaired"
        try:
            self._flush_unreported()
            if not self.server_config or time.monotonic() - self._config_at > CONFIG_REFRESH:
                self.server_config = self.api.config()
                self._config_at = time.monotonic()
                self.state.agent_name = str((self.server_config.get("agent") or {}).get("name", ""))
            pst = self.backend.status(False)
            p = self.api.poll({
                "mode": self.settings.mode, "media_id": self.settings.media_id, "version": __version__, "hostname": self.hostname,
                "printer": {"state": pst.state, "message": pst.message},
            })
        except ApiError as e:
            return self._api_failed(e)
        with self._lock:
            self._backoff = 0.0
            self.state.connected = True
            self.state.last_error = ""
            self.state.last_poll = self.now().strftime("%H:%M:%S")
            self.state.printer = pst
            self.state.sheets = list(p.get("sheets") or [])
            self.state.other_media = list(p.get("other_media") or [])
            self.state.calibrated = bool(p.get("calibrated"))
            self.state.open_now = bool(p.get("open_now"))
        self._media_notice()
        self._check_update(p.get("release"))
        mode = self.effective_mode()
        if mode == "auto" and self.state.open_now and self.state.media_confirmed and self.settings.media_id is not None:
            todo = [int(s["id"]) for s in self.state.sheets if not s.get("needs_check")][:MAX_CLAIM]
            if todo and pst.usable():
                self._claim_and_print(todo, "auto", False)
            elif todo:
                self._note(f"Có {len(todo)} tờ chờ nhưng máy in chưa sẵn sàng: {pst.message}", "warn")
        self._daily_backup()
        return mode

    def _api_failed(self, e: ApiError) -> str:
        if e.unauthorized:
            self.unpair("Server từ chối agent (thiết bị đã bị thu hồi hoặc ghép nối lại ở máy khác). Ghép nối lại bằng mã mới.")
            return "revoked"
        with self._lock:
            self.state.connected = False
            self.state.last_error = str(e) if e.network else f"Server báo lỗi: {e.code}"
            self._backoff = min(BACKOFF_MAX, max(10.0, self._backoff * 2 or 10.0))
        log.warning("poll failed: %s", e)
        return "offline"

    def _media_notice(self) -> None:
        others = self.state.other_media if not self.state.sheets else []
        key = tuple((int(o["id"]), int(o["n"])) for o in others)
        if key and key != self._media_notice_key:
            parts = ", ".join(f"{o['n']} tờ {o['name']}" for o in others)
            self._note(f"Có {parts} chờ — đổi giấy rồi chọn chất liệu và bấm Tiếp tục.", "warn", popup=True)
        self._media_notice_key = key or None

    # ------------------------------------------------------------------ in
    def print_selected(self, ids: list[int], confirm_partial: bool = False) -> None:
        """Hỏi trước: người vận hành chọn tờ và bấm In."""
        if self.api is None:
            raise ValueError("Chưa ghép nối.")
        if self.settings.media_id is None:
            raise ValueError("Chọn chất liệu đang nạp trước.")
        if self.settings.mode == "paused":
            raise ValueError("Agent đang Tạm dừng.")
        self.state.media_confirmed = True
        for i in range(0, len(ids), MAX_CLAIM):
            self._claim_and_print(ids[i:i + MAX_CLAIM], "ask", confirm_partial)

    def _claim_and_print(self, ids: list[int], mode: str, confirm: bool) -> None:
        assert self.api is not None and self.settings.media_id is not None
        try:
            r = self.api.claim(ids, int(self.settings.media_id), mode, confirm)
        except ApiError as e:
            if e.unauthorized:
                self._api_failed(e)
                return
            self._note(CLAIM_ERROR.get(e.code, f"Không nhận được tờ: {e.code}"), "warn")
            return
        for sid, why in (r.get("rejected") or {}).items():
            self._note(f"Tờ #{sid}: {REJECT_LABEL.get(why, why)}.", "warn")
        for s in r.get("sheets") or []:
            if not self._print_one(s):
                # máy in không sẵn sàng: trả các tờ còn lại, chờ lượt sau
                for rest in (r.get("sheets") or [])[(r["sheets"].index(s) + 1):]:
                    self._safe_release(int(rest["id"]), "Máy in chưa sẵn sàng")
                break

    def _print_one(self, s: dict) -> bool:
        """In một tờ đã nhận. False nếu máy in không sẵn sàng (các tờ sau nên chờ)."""
        assert self.api is not None
        sid = int(s["id"])
        label = f"{s.get('order', '')} tờ {s.get('name', '')}".strip()
        self.state.busy = f"Đang in {label}"
        self.work.mkdir(parents=True, exist_ok=True)
        pdf = self.work / f"to-{sid}.pdf"
        try:
            try:
                self.api.download(str(s.get("pdf") or f"/api/agent/sheets/{sid}.pdf"), pdf)
            except ApiError as e:
                if e.code != "not_leased":
                    self._safe_release(sid, f"Không tải được PDF ({e.code})")
                self._note(f"{label}: không tải được PDF ({e.code}).", "warn")
                return e.network is False
            job = PrintJob(sid, label, bool(s.get("borderless")), self.calibration())
            res = self.backend.print_pdf(pdf, job)
            if res.ok:
                self._report(sid, "printed", "")
                self._note(f"Đã in {label}.")
                return True
            if not res.sent:
                self._safe_release(sid, res.error)
                self._note(f"{label}: chưa in — {res.error}", "warn", popup=True)
                with self._lock:
                    self.state.printer = PrinterStatus("error", res.error)
                return False
            self._report(sid, "failed", res.error)
            self._note(f"{label}: lỗi in — {res.error}", "error", popup=True)
            return True
        finally:
            self.state.busy = ""
            try:
                pdf.unlink()
            except FileNotFoundError:
                pass

    def _safe_release(self, sid: int, reason: str) -> None:
        self._report(sid, "release", reason)

    def _report(self, sid: int, status: str, error: str) -> None:
        """Báo kết quả (printed | failed) hoặc trả tờ (release). Mất mạng → giữ lại, báo ở lượt sau."""
        try:
            assert self.api is not None
            if status == "release":
                self.api.release(sid, error)
            else:
                self.api.result(sid, status, error)
        except ApiError as e:
            if e.network or e.status >= 500:
                self.unreported.append((sid, status, error))  # báo lại ở lượt sau
            else:
                self._note(f"Không báo được kết quả tờ #{sid}: {e.code}", "warn")

    def _flush_unreported(self) -> None:
        pending, self.unreported = self.unreported, []
        for sid, status, error in pending:
            self._report(sid, status, error)
        if self.unreported:
            raise ApiError(0, "network", "Chưa báo được kết quả in — đang thử lại.")

    def print_calibration(self) -> None:
        """In trang canh chỉnh của máy in gắn với thiết bị: in "thô", không áp hệ số (để đo)."""
        if self.api is None:
            raise ValueError("Chưa ghép nối.")
        self.work.mkdir(parents=True, exist_ok=True)
        pdf = self.work / "canh-chinh.pdf"
        self.api.download("/api/agent/calibration.pdf", pdf)
        res = self.backend.print_pdf(pdf, PrintJob(0, "Trang canh chỉnh", False, Calibration.identity()))
        if res.ok:
            self._note("Đã in trang canh chỉnh. Đo A, B, C, D bằng thước rồi nhập ở Admin › Máy in.", popup=True)
        else:
            self._note(f"Không in được trang canh chỉnh: {res.error}", "error", popup=True)

    # ------------------------------------------------------------------ sao lưu, cập nhật
    def _daily_backup(self) -> None:
        if not (self.server_config.get("agent") or {}).get("backup"):
            return
        now = self.now()
        today = now.strftime("%Y-%m-%d")
        hour_key = now.strftime("%Y-%m-%d %H")
        if self.settings.last_backup_day == today or now.hour < BACKUP_FROM_HOUR or self._backup_try_hour == hour_key:
            return
        self._backup_try_hour = hour_key  # lỗi thì thử lại giờ sau
        folder = Path(self.settings.backup_dir) if self.settings.backup_dir else self.store.default_backup_dir()
        try:
            assert self.api is not None
            name = backup_mod.pull(self.api, folder, self.settings.backup_keep)
        except (ApiError, ValueError, OSError) as e:
            self._note(f"Tải bản sao lưu lỗi: {e}", "warn")
            return
        self.settings.last_backup_day = today
        self._save()
        if name:
            self._note(f"Đã tải bản sao lưu {name} vào {folder}.")

    def _check_update(self, info: Any) -> None:
        if not isinstance(info, dict) or not update_mod.is_newer(str(info.get("version", ""))):
            self.state.update = None
            return
        if info.get("version") == self.settings.declined_version or self.state.update_file:
            return
        if self.state.update is None or self.state.update.get("version") != info.get("version"):
            self.state.update = info
            self._note(f"Có bản agent mới {info['version']} (đang dùng {__version__}).", popup=True)

    def download_update(self) -> Path:
        if self.api is None or not self.state.update:
            raise ValueError("Không có bản cập nhật.")
        path = update_mod.download(self.api, self.state.update, self.store.updates_dir())
        self.state.update_file = str(path)
        self._note(f"Đã tải bản {self.state.update['version']}, mã SHA-256 khớp.")
        return path

    def decline_update(self) -> None:
        if self.state.update:
            self.settings.declined_version = str(self.state.update.get("version"))
            self._save()
            self.state.update = None
