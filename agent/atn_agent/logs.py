"""Nhật ký: tệp agent.log (xoay vòng) + bộ nhớ đệm cho cửa sổ nhật ký. Không ghi token."""
from __future__ import annotations

import collections
import logging
import logging.handlers
import re
from pathlib import Path

TOKEN_RE = re.compile(r"atn_[0-9a-f]{8,}")


class _Redact(logging.Filter):
    def filter(self, record: logging.LogRecord) -> bool:
        record.msg = TOKEN_RE.sub("atn_***", str(record.msg))
        if record.args:
            record.args = tuple(TOKEN_RE.sub("atn_***", str(a)) if isinstance(a, str) else a for a in record.args)
        return True


class MemoryHandler(logging.Handler):
    def __init__(self, size: int = 500) -> None:
        super().__init__()
        self.lines: collections.deque[str] = collections.deque(maxlen=size)

    def emit(self, record: logging.LogRecord) -> None:
        self.lines.append(self.format(record))


def setup(path: Path | None) -> MemoryHandler:
    root = logging.getLogger("atn")
    root.setLevel(logging.INFO)
    fmt = logging.Formatter("%(asctime)s %(levelname)s %(message)s", "%d/%m %H:%M:%S")
    mem = MemoryHandler()
    mem.setFormatter(fmt)
    mem.addFilter(_Redact())
    root.addHandler(mem)
    if path is not None:
        path.parent.mkdir(parents=True, exist_ok=True)
        fh = logging.handlers.RotatingFileHandler(path, maxBytes=1_000_000, backupCount=3, encoding="utf-8")
        fh.setFormatter(fmt)
        fh.addFilter(_Redact())
        root.addHandler(fh)
    return mem
