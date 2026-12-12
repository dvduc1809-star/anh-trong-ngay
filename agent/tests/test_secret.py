"""Token lưu bằng DPAPI (Windows); không có đường lưu chữ thường."""
import sys

import pytest

from atn_agent.secret import DpapiProtector, SecretError, TokenStore
from tests.conftest import TOKEN, FakeProtector


class Plain:
    def protect(self, d):
        return d

    def unprotect(self, b):
        return b


def test_roundtrip_and_never_plaintext(tmp_path):
    s = TokenStore(tmp_path, FakeProtector())
    assert s.load() is None
    s.save(TOKEN)
    assert TOKEN.encode() not in (tmp_path / "token.bin").read_bytes()
    assert s.load() == TOKEN
    s.clear()
    assert s.load() is None
    with pytest.raises(SecretError):
        TokenStore(tmp_path, Plain()).save(TOKEN)
    (tmp_path / "token.bin").write_bytes(b"hong")
    with pytest.raises(SecretError):
        TokenStore(tmp_path, FakeProtector()).load()


@pytest.mark.skipif(sys.platform == "win32", reason="chỉ kiểm trên máy không phải Windows")
def test_dpapi_only_on_windows():
    with pytest.raises(SecretError):
        DpapiProtector()


@pytest.mark.skipif(sys.platform != "win32", reason="DPAPI chỉ có trên Windows")
def test_dpapi_roundtrip(tmp_path):
    s = TokenStore(tmp_path, DpapiProtector())
    s.save(TOKEN)
    assert TOKEN.encode() not in (tmp_path / "token.bin").read_bytes()
    assert s.load() == TOKEN
