"""Cửa sổ agent (tkinter, tiếng Việt): trạng thái, chế độ, chất liệu, tờ chờ in, nhật ký, ghép nối, cài đặt."""
from __future__ import annotations

import logging
import os
import sys
import threading
import tkinter as tk
from pathlib import Path
from tkinter import filedialog, messagebox, ttk
from typing import Callable

from . import APP_TITLE, __version__
from . import autostart, update
from .config import MODE_LABEL
from .engine import Engine

log = logging.getLogger("atn")
PRINTER_LABEL = {"ok": "Sẵn sàng", "busy": "Đang in", "offline": "Mất kết nối", "error": "Lỗi", "unknown": "Chưa rõ"}


def installed_printers() -> list[str]:
    if sys.platform != "win32":
        return []
    try:  # pragma: no cover - Windows
        from .printing import RealWin32

        return RealWin32().list_printers()
    except Exception:
        return []


class PairDialog(tk.Toplevel):
    def __init__(self, master: "App") -> None:
        super().__init__(master)
        self.app = master
        self.title("Ghép nối với web")
        self.resizable(False, False)
        f = ttk.Frame(self, padding=14)
        f.pack(fill="both")
        ttk.Label(f, text="Trên web: Quản lý › Thiết bị in › Tạo thiết bị (hoặc Ghép nối lại).", wraplength=380).grid(row=0, column=0, columnspan=2, sticky="w")
        ttk.Label(f, text="Địa chỉ web").grid(row=1, column=0, sticky="w", pady=(10, 2))
        self.url = ttk.Entry(f, width=42)
        self.url.insert(0, master.engine.settings.server_url or "https://")
        self.url.grid(row=2, column=0, columnspan=2, sticky="we")
        ttk.Label(f, text="Mã ghép nối (hoặc dán cả chuỗi ATN-PAIR|…)").grid(row=3, column=0, sticky="w", pady=(10, 2))
        self.code = ttk.Entry(f, width=42, font=("Consolas", 14))
        self.code.grid(row=4, column=0, columnspan=2, sticky="we")
        self.msg = ttk.Label(f, text="", foreground="#b42318", wraplength=380)
        self.msg.grid(row=5, column=0, columnspan=2, sticky="w", pady=6)
        ttk.Button(f, text="Ghép nối", command=self.submit).grid(row=6, column=0, sticky="w")
        ttk.Button(f, text="Huỷ", command=self.destroy).grid(row=6, column=1, sticky="e")
        self.code.focus_set()
        self.bind("<Return>", lambda e: self.submit())
        self.transient(master)
        self.grab_set()

    def submit(self) -> None:
        url, code = self.url.get().strip(), self.code.get().strip()
        self.msg.config(text="Đang ghép nối…")

        def work() -> None:
            try:
                name = self.app.engine.pair(code, url)
            except Exception as e:  # lỗi mã, mạng, địa chỉ
                text = str(e)
                if getattr(e, "code", "") == "bad_code":
                    text = "Mã sai, đã dùng hoặc đã hết hạn (10 phút). Tạo mã mới trên web."
                self.app.after(0, lambda: self.msg.config(text=text))
                return
            self.app.after(0, lambda: (self.destroy(), messagebox.showinfo(APP_TITLE, f'Đã ghép nối thiết bị "{name}".')))

        self.app.engine.submit(work)


class SettingsDialog(tk.Toplevel):
    def __init__(self, master: "App") -> None:
        super().__init__(master)
        self.app = master
        s = master.engine.settings
        self.title("Cài đặt agent")
        self.resizable(False, False)
        f = ttk.Frame(self, padding=14)
        f.pack(fill="both")
        printers = installed_printers()
        r = 0
        ttk.Label(f, text="Máy in Windows cho tờ thường (preset bình thường, A4)").grid(row=r, column=0, columnspan=3, sticky="w")
        self.normal = ttk.Combobox(f, values=printers, width=44)
        self.normal.set(s.printer_normal)
        self.normal.grid(row=r + 1, column=0, columnspan=3, sticky="we")
        r += 2
        ttk.Label(f, text="Máy in Windows cho tờ không lề (bản sao của máy in, preset không lề, A4)").grid(row=r, column=0, columnspan=3, sticky="w", pady=(10, 0))
        self.borderless = ttk.Combobox(f, values=printers, width=44)
        self.borderless.set(s.printer_borderless)
        self.borderless.grid(row=r + 1, column=0, columnspan=3, sticky="we")
        r += 2
        self.dry = tk.BooleanVar(value=bool(s.dry_run_dir))
        ttk.Checkbutton(f, text="Chạy thử: ghi PDF ra thư mục thay vì in", variable=self.dry).grid(row=r, column=0, columnspan=3, sticky="w", pady=(10, 0))
        self.dry_dir = ttk.Entry(f, width=36)
        self.dry_dir.insert(0, s.dry_run_dir or str(master.engine.store.base / "in-thu"))
        self.dry_dir.grid(row=r + 1, column=0, columnspan=2, sticky="we")
        ttk.Button(f, text="Chọn…", command=lambda: self._pick(self.dry_dir)).grid(row=r + 1, column=2)
        r += 2
        ttk.Label(f, text="Thư mục lưu bản sao lưu CSDL (giữ 30 bản)").grid(row=r, column=0, columnspan=3, sticky="w", pady=(10, 0))
        self.backup = ttk.Entry(f, width=36)
        self.backup.insert(0, s.backup_dir or str(master.engine.store.default_backup_dir()))
        self.backup.grid(row=r + 1, column=0, columnspan=2, sticky="we")
        ttk.Button(f, text="Chọn…", command=lambda: self._pick(self.backup)).grid(row=r + 1, column=2)
        r += 2
        self.auto = tk.BooleanVar(value=autostart.is_enabled())
        ttk.Checkbutton(f, text="Tự chạy khi Windows khởi động", variable=self.auto).grid(row=r, column=0, columnspan=3, sticky="w", pady=(10, 0))
        r += 1
        ttk.Button(f, text="Lưu", command=self.save).grid(row=r, column=0, sticky="w", pady=(12, 0))
        ttk.Button(f, text="Huỷ", command=self.destroy).grid(row=r, column=2, sticky="e", pady=(12, 0))
        self.transient(master)
        self.grab_set()

    def _pick(self, entry: ttk.Entry) -> None:
        d = filedialog.askdirectory(parent=self, initialdir=entry.get() or None)
        if d:
            entry.delete(0, "end")
            entry.insert(0, d)

    def save(self) -> None:
        e = self.app.engine
        s = e.settings
        s.printer_normal = self.normal.get().strip()
        s.printer_borderless = self.borderless.get().strip()
        s.dry_run_dir = self.dry_dir.get().strip() if self.dry.get() else ""
        s.backup_dir = self.backup.get().strip()
        e.store.save(s)
        try:
            autostart.set_enabled(self.auto.get())
        except OSError as ex:
            messagebox.showerror(APP_TITLE, f"Không đặt được tự chạy: {ex}", parent=self)
        self.app.rebuild_backend()
        self.destroy()


class App(tk.Tk):
    def __init__(self, engine: Engine, make_backend: Callable[[], object], start_hidden: bool = False) -> None:
        super().__init__()
        self.engine = engine
        self.make_backend = make_backend
        self.tray = None
        self.title(f"{APP_TITLE} {__version__}")
        self.geometry("880x620")
        self.minsize(640, 480)
        self.protocol("WM_DELETE_WINDOW", self.hide)
        icon = Path(getattr(sys, "_MEIPASS", Path(__file__).resolve().parent.parent)) / "assets" / "icon.ico"
        if sys.platform == "win32" and icon.exists():  # pragma: no cover - Windows
            try:
                self.iconbitmap(str(icon))
            except tk.TclError:
                pass
        self._build()
        self._asked_update = ""
        self.after(500, self.refresh)
        if start_hidden:
            self.withdraw()

    # ------------------------------------------------------------------ dựng giao diện
    def _build(self) -> None:
        root = ttk.Frame(self, padding=12)
        root.pack(fill="both", expand=True)
        self.status = ttk.Label(root, text="", font=("Segoe UI", 10, "bold"))
        self.status.pack(anchor="w")
        self.sub = ttk.Label(root, text="", foreground="#555")
        self.sub.pack(anchor="w", pady=(2, 8))

        row = ttk.Frame(root)
        row.pack(fill="x")
        ttk.Label(row, text="Chế độ:").pack(side="left")
        self.mode = tk.StringVar(value=self.engine.settings.mode)
        self.mode_buttons = {}
        for m in ("auto", "ask", "paused"):
            b = ttk.Radiobutton(row, text=MODE_LABEL[m], value=m, variable=self.mode, command=self.on_mode)
            b.pack(side="left", padx=6)
            self.mode_buttons[m] = b
        ttk.Label(row, text="   Chất liệu đang nạp:").pack(side="left")
        self.media = ttk.Combobox(row, state="readonly", width=22)
        self.media.pack(side="left", padx=6)
        self.media.bind("<<ComboboxSelected>>", self.on_media)
        self.resume_btn = ttk.Button(row, text="Tiếp tục", command=self.on_resume)
        self.resume_btn.pack(side="left")

        self.notice = ttk.Label(root, text="", foreground="#9a5b00", wraplength=820)
        self.notice.pack(anchor="w", pady=(8, 4))

        self.update_bar = ttk.Frame(root)
        self.update_lbl = ttk.Label(self.update_bar, text="", foreground="#1d4ed8")
        self.update_lbl.pack(side="left")
        ttk.Button(self.update_bar, text="Cập nhật", command=self.on_update).pack(side="left", padx=6)
        ttk.Button(self.update_bar, text="Bỏ qua bản này", command=self.on_decline).pack(side="left")

        cols = ("order", "sheet", "media", "slot", "note")
        self.tree = ttk.Treeview(root, columns=cols, show="headings", height=10, selectmode="extended")
        for c, t, w in zip(cols, ("Đơn", "Tờ", "Chất liệu", "Hẹn trả", "Ghi chú"), (110, 90, 140, 120, 360)):
            self.tree.heading(c, text=t)
            self.tree.column(c, width=w, anchor="w")
        self.tree.tag_configure("check", foreground="#b42318")
        self.tree.tag_configure("urgent", foreground="#9a5b00")
        self.tree.pack(fill="both", expand=True, pady=(4, 6))
        self.empty = ttk.Label(root, text="", foreground="#555")
        self.empty.pack(anchor="w")

        btns = ttk.Frame(root)
        btns.pack(fill="x", pady=(4, 6))
        ttk.Button(btns, text="In tờ đã chọn", command=self.on_print_selected).pack(side="left")
        ttk.Button(btns, text="In tất cả", command=self.on_print_all).pack(side="left", padx=6)
        ttk.Button(btns, text="In trang canh chỉnh", command=self.on_calibration).pack(side="left", padx=6)
        ttk.Button(btns, text="Cài đặt…", command=lambda: SettingsDialog(self)).pack(side="right")
        ttk.Button(btns, text="Ghép nối…", command=lambda: PairDialog(self)).pack(side="right", padx=6)
        ttk.Button(btns, text="Thư mục sao lưu", command=self.open_backup_dir).pack(side="right")

        ttk.Label(root, text="Nhật ký").pack(anchor="w")
        self.log = tk.Text(root, height=8, wrap="word", state="disabled", font=("Consolas", 9))
        self.log.pack(fill="both", expand=False)
        self._log_count = 0

    # ------------------------------------------------------------------ cập nhật mỗi giây
    def refresh(self) -> None:
        e, st = self.engine, self.engine.state
        if not st.paired:
            self.status.config(text="Chưa ghép nối với web")
            self.sub.config(text=st.last_error or "Bấm Ghép nối… và nhập mã từ Quản lý › Thiết bị in.")
        else:
            conn = "Đã kết nối" if st.connected else "Mất kết nối tới web"
            self.status.config(text=f'Thiết bị "{st.agent_name}" · {conn} · Máy in: {PRINTER_LABEL.get(st.printer.state, st.printer.state)}'
                               + (f" ({e.backend.name})" if e.backend.name != "máy in Windows" else ""))
            parts = [f"Hỏi lúc {st.last_poll}" if st.last_poll else "", st.printer.message, st.last_error, st.busy,
                     "Tiệm đang mở cửa" if st.open_now else "Ngoài giờ mở cửa"]
            self.sub.config(text=" · ".join(p for p in parts if p))
        # chế độ: Tự động chỉ khi đã canh chỉnh
        self.mode_buttons["auto"].state(["!disabled"] if st.calibrated else ["disabled"])
        self.mode.set(e.settings.mode)
        names = [m["name"] for m in e.media()]
        if list(self.media["values"]) != names:
            self.media["values"] = names
        cur = e.media_name(e.settings.media_id) if e.settings.media_id is not None else ""
        if self.media.get() != cur and cur in names:
            self.media.set(cur)
        notes = []
        if st.paired and not st.calibrated:
            notes.append("Máy in chưa canh chỉnh: chỉ dùng được Hỏi trước. Bấm In trang canh chỉnh, đo, rồi nhập số đo ở web (Quản lý › Máy in).")
        if e.settings.media_id is None:
            notes.append("Chọn chất liệu đang nạp trong máy in.")
        elif not st.media_confirmed:
            notes.append("Đã đổi chất liệu: nạp đúng giấy rồi bấm Tiếp tục.")
        if st.other_media and not st.sheets:
            notes.append("Có " + ", ".join(f"{o['n']} tờ {o['name']}" for o in st.other_media) + " chờ — đổi giấy, chọn chất liệu rồi bấm Tiếp tục.")
        self.notice.config(text="\n".join(notes))
        self._fill_sheets(st.sheets)
        if st.update and not st.update_file:
            self.update_lbl.config(text=f"Có bản agent mới {st.update['version']} (đang dùng {__version__}).")
            self.update_bar.pack(anchor="w", pady=(0, 4), before=self.tree)
        else:
            self.update_bar.pack_forget()
        self._fill_log()
        self.after(1000, self.refresh)

    def _fill_sheets(self, sheets: list[dict]) -> None:
        want = [str(s["id"]) for s in sheets]
        have = list(self.tree.get_children())
        if want != have:
            sel = set(self.tree.selection())
            self.tree.delete(*have)
            for s in sheets:
                note = []
                if s.get("needs_check"):
                    note.append("Có thể đã in một phần — kiểm tra trước khi in lại")
                if s.get("urgent"):
                    note.append("GẤP")
                if s.get("borderless"):
                    note.append("không lề")
                if s.get("reason"):
                    note.append("In lại: " + str(s["reason"]))
                tag = "check" if s.get("needs_check") else "urgent" if s.get("urgent") else ""
                slot = str(s.get("slot") or "")[11:16] + " " + str(s.get("slot") or "")[8:10] + "/" + str(s.get("slot") or "")[5:7] if s.get("slot") else ""
                self.tree.insert("", "end", iid=str(s["id"]), values=(s.get("order"), s.get("name"), s.get("media"), slot, " · ".join(note)), tags=(tag,))
            self.tree.selection_set([i for i in sel if i in want])
        self.empty.config(text="" if sheets else ("Không có tờ nào chờ in trên chất liệu này." if self.engine.state.paired else ""))

    def _fill_log(self) -> None:
        notes = self.engine.state.notices
        if len(notes) == self._log_count:
            return
        self._log_count = len(notes)
        self.log.config(state="normal")
        self.log.delete("1.0", "end")
        for n in notes[-200:]:
            self.log.insert("end", f"{n.at}  {n.text}\n")
        self.log.see("end")
        self.log.config(state="disabled")

    # ------------------------------------------------------------------ thao tác
    def _run(self, fn: Callable[[], None]) -> None:
        def wrap() -> None:
            try:
                fn()
            except ValueError as ex:
                self.after(0, lambda: messagebox.showwarning(APP_TITLE, str(ex)))

        self.engine.submit(wrap)

    def on_mode(self) -> None:
        m = self.mode.get()
        try:
            self.engine.set_mode(m)
        except ValueError as ex:
            messagebox.showwarning(APP_TITLE, str(ex))
            self.mode.set(self.engine.settings.mode)

    def on_media(self, _evt: object = None) -> None:
        name = self.media.get()
        for m in self.engine.media():
            if m["name"] == name:
                self.engine.set_media(int(m["id"]))

    def on_resume(self) -> None:
        self.engine.resume()

    def _print(self, ids: list[int]) -> None:
        if not ids:
            messagebox.showinfo(APP_TITLE, "Chọn tờ cần in trong danh sách.")
            return
        sheets = {int(s["id"]): s for s in self.engine.state.sheets}
        partial = [sheets[i] for i in ids if i in sheets and sheets[i].get("needs_check")]
        confirm = False
        if partial:
            confirm = messagebox.askyesno(APP_TITLE, "Có " + str(len(partial)) + " tờ có thể đã in một phần trước đó.\n"
                                          "Bạn đã kiểm tra máy in / khay giấy và muốn in lại?", icon="warning")
            if not confirm:
                ids = [i for i in ids if i not in {int(s["id"]) for s in partial}]
                if not ids:
                    return
        self._run(lambda: self.engine.print_selected(ids, confirm))

    def on_print_selected(self) -> None:
        self._print([int(i) for i in self.tree.selection()])

    def on_print_all(self) -> None:
        self._print([int(s["id"]) for s in self.engine.state.sheets])

    def on_calibration(self) -> None:
        if messagebox.askyesno(APP_TITLE, "In trang canh chỉnh trên máy in thường (giấy A4)?\nIn xong: đo A, B, C, D bằng thước rồi nhập ở web › Máy in."):
            self._run(self.engine.print_calibration)

    def on_update(self) -> None:
        if not messagebox.askyesno(APP_TITLE, f"Tải và cài bản {self.engine.state.update['version']}? Agent sẽ tự khởi động lại."):
            return

        def work() -> None:
            path = self.engine.download_update()
            if update.apply(path):
                self.after(0, self.quit_app)
            else:
                self.after(0, lambda: messagebox.showinfo(APP_TITLE, f"Đã tải {path}. Bản chạy từ mã nguồn: tự chép đè để cập nhật."))

        self._run(work)

    def on_decline(self) -> None:
        self.engine.decline_update()

    def open_backup_dir(self) -> None:
        s = self.engine.settings
        d = Path(s.backup_dir) if s.backup_dir else self.engine.store.default_backup_dir()
        d.mkdir(parents=True, exist_ok=True)
        if sys.platform == "win32":  # pragma: no cover - Windows
            os.startfile(str(d))  # type: ignore[attr-defined]
        else:
            messagebox.showinfo(APP_TITLE, str(d))

    def rebuild_backend(self) -> None:
        self.engine.backend = self.make_backend()
        self.engine._note("Đã lưu cài đặt.")

    def show(self) -> None:
        self.deiconify()
        self.lift()
        self.focus_force()

    def hide(self) -> None:
        if self.tray is not None:
            self.withdraw()
        else:
            self.quit_app()

    def quit_app(self) -> None:
        if self.tray is not None:
            self.tray.stop()
        self.destroy()


def run(args, build_engine) -> int:  # pragma: no cover - cần màn hình
    engine_box: list[Engine] = []
    app_box: list[App] = []

    def notify(title: str, text: str) -> None:
        if app_box and app_box[0].tray is not None:
            app_box[0].tray.notify(title, text)

    engine = build_engine(args, notify)
    engine_box.append(engine)
    from .main import make_backend

    app = App(engine, lambda: make_backend(engine.store, args.dry_run), start_hidden=args.minimized)
    app_box.append(app)
    if sys.platform == "win32":
        try:
            from .tray import Tray

            app.tray = Tray(
                on_show=lambda: app.after(0, app.show),
                on_exit=lambda: app.after(0, app.quit_app),
                on_mode=lambda m: app.after(0, lambda: (app.mode.set(m), app.on_mode())),
                on_resume=lambda: app.after(0, app.on_resume),
            )
            app.tray.start()
        except Exception as e:
            log.warning("Không tạo được biểu tượng khay hệ thống: %s", e)
            app.tray = None
            app.deiconify()
    if not engine.state.paired:
        app.deiconify()
        app.after(300, lambda: PairDialog(app))
    stop = threading.Event()
    worker = threading.Thread(target=engine.run, args=(stop,), daemon=True, name="engine")
    worker.start()
    app.mainloop()
    stop.set()
    return 0
