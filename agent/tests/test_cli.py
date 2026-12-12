"""Dòng lệnh: --version, --self-test (CI chạy cả trên .exe), --pair; cập nhật: so phiên bản, tệp thay thế."""
from pathlib import Path

from atn_agent import __version__, main, selftest, update


def test_version(capsys, tmp_path):
    assert main.main(["--version", "--report", str(tmp_path / "v.txt")]) == 0
    assert capsys.readouterr().out.strip() == f"AnhTrongNgayAgent {__version__}"
    assert (tmp_path / "v.txt").read_text("utf-8").strip() == f"AnhTrongNgayAgent {__version__}"


def test_self_test_passes():
    lines: list[str] = []
    assert selftest.run(lines.append) == 0, "\n".join(lines)
    assert lines[-1] == "Tự kiểm tra: ĐẠT"
    assert not [x for x in lines if x.startswith("[LỖI]")]


def test_pair_cli_bad_url(tmp_path, capsys):
    rc = main.main(["--pair", "ABCD-EFGH", "--url", "http://tiem.example", "--config-dir", str(tmp_path)])
    assert rc == 2
    assert "HTTPS" in capsys.readouterr().out


def test_versions_and_swap_script():
    assert update.is_newer("1.0.1", "1.0.0") and update.is_newer("1.10.0", "1.9.9")
    assert not update.is_newer("1.0.0", "1.0.0") and not update.is_newer("abc", "1.0.0")
    s = update.swap_script(Path(r"C:\a\new.exe"), Path(r"C:\b\AnhTrongNgayAgent.exe"), 1234)
    assert 'PID eq 1234' in s and r'copy /Y "C:\a\new.exe" "C:\b\AnhTrongNgayAgent.exe"' in s and 'start ""' in s
