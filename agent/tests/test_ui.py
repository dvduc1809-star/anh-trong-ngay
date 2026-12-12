"""Giao diện tkinter: dựng được, hiện tờ chờ in, nhãn tiếng Việt, in tờ đã chọn (chạy khi có màn hình — Windows CI, hoặc Xvfb)."""
import os
import sys
import time

import pytest

tk = pytest.importorskip("tkinter")
if sys.platform != "win32" and not os.environ.get("DISPLAY"):
    pytest.skip("không có màn hình", allow_module_level=True)

from atn_agent import ui  # noqa: E402
from atn_agent.engine import Engine  # noqa: E402
from atn_agent.printing import DryRunBackend  # noqa: E402


def test_window(stores, server, tmp_path):
    server.add_sheet(1)
    server.add_sheet(2, needs_check=True)
    server.add_sheet(3, media=2)
    cfg, tok = stores
    e = Engine(cfg, tok, DryRunBackend(tmp_path / "out"), transport=server)
    e.pair("ABCD-EFGH", "https://tiem.example")
    e.set_media(1)
    e.resume()
    e.tick()
    try:
        app = ui.App(e, lambda: DryRunBackend(tmp_path / "out"))
    except tk.TclError as ex:
        pytest.skip(f"không mở được cửa sổ: {ex}")
    try:
        app.refresh()
        app.update()
        assert app.tree.get_children() == ("1", "2")
        assert "Có thể đã in một phần" in app.tree.item("2")["values"][4]
        assert app.status.cget("text").startswith('Thiết bị "Máy quầy"')
        app.tree.selection_set(["1"])
        app.on_print_selected()
        e.drain()
        assert server.sheets[1]["status"] == "printed"
        ui.SettingsDialog(app).destroy()
        ui.PairDialog(app).destroy()
    finally:
        app.destroy()
