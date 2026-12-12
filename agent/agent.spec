# -*- mode: python ; coding: utf-8 -*-
# PyInstaller: một tệp AnhTrongNgayAgent.exe, không cửa sổ dòng lệnh, có biểu tượng. Build: pyinstaller --noconfirm agent.spec (trên Windows).
from PyInstaller.utils.hooks import collect_all

datas = [("assets/icon.ico", "assets")]
binaries = []
hiddenimports = ["win32timezone", "win32crypt", "win32print", "win32ui", "win32gui", "win32con"]
for pkg in ("pypdfium2", "pypdfium2_raw"):
    d, b, h = collect_all(pkg)
    datas += d
    binaries += b
    hiddenimports += h

a = Analysis(
    ["run_agent.py"],
    pathex=["."],
    binaries=binaries,
    datas=datas,
    hiddenimports=hiddenimports,
    excludes=["pytest", "pip_audit"],
    noarchive=False,
)
pyz = PYZ(a.pure)
exe = EXE(
    pyz,
    a.scripts,
    a.binaries,
    a.datas,
    [],
    name="AnhTrongNgayAgent",
    debug=False,
    strip=False,
    upx=False,
    runtime_tmpdir=None,
    console=False,
    icon="assets/icon.ico",
)
