"""Gọi API: chỉ HTTPS, Bearer token, không theo chuyển hướng, kiểm SHA-256, đọc chuỗi ghép nối."""
import hashlib
import http.server
import threading

import pytest

from atn_agent.api import ApiClient, ApiError, check_url, parse_pairing, urllib_transport
from tests.conftest import TOKEN


def test_check_url():
    assert check_url("https://anhtrongngay.vn/") == "https://anhtrongngay.vn"
    assert check_url(" http://localhost:8090 ") == "http://localhost:8090"
    for bad in ["http://anhtrongngay.vn", "ftp://x.vn", "anhtrongngay.vn", "https://x.vn/admin", "https://x.vn/?a=1"]:
        with pytest.raises(ValueError):
            check_url(bad)


def test_parse_pairing():
    assert parse_pairing("abcd efgh", "https://x.vn") == ("https://x.vn", "ABCDEFGH")
    assert parse_pairing("ATN-PAIR|https://x.vn|ABCD-EFGH") == ("https://x.vn", "ABCDEFGH")
    with pytest.raises(ValueError):
        parse_pairing("ABC", "https://x.vn")
    with pytest.raises(ValueError):
        parse_pairing("ATN-PAIR|http://x.vn|ABCD-EFGH")


class Handler(http.server.BaseHTTPRequestHandler):
    seen: list = []

    def log_message(self, *a):
        pass

    def do_GET(self):
        Handler.seen.append((self.path, self.headers.get("Authorization"), self.headers.get("User-Agent")))
        if self.path == "/api/agent/redirect":
            self.send_response(302)
            self.send_header("Location", "https://evil.example/steal")
            self.end_headers()
            return
        if self.path == "/api/agent/file":
            body = b"noi dung"
            self.send_response(200)
            self.send_header("X-Checksum-Sha256", hashlib.sha256(body).hexdigest())
            self.end_headers()
            self.wfile.write(body)
            return
        self.send_response(401)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"ok":false,"error":"revoked"}')


@pytest.fixture
def local():
    srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    t = threading.Thread(target=srv.serve_forever, daemon=True)
    t.start()
    yield f"http://127.0.0.1:{srv.server_address[1]}"
    srv.shutdown()


def test_real_http_bearer_no_redirect_checksum(local, tmp_path):
    api = ApiClient(local, TOKEN, urllib_transport)
    with pytest.raises(ApiError) as e:
        api.config()
    assert e.value.status == 401 and e.value.code == "revoked" and e.value.unauthorized
    path, auth, ua = Handler.seen[-1]
    assert auth == "Bearer " + TOKEN and ua.startswith("AnhTrongNgayAgent/")
    with pytest.raises(ApiError) as e:
        api.request("GET", "/api/agent/redirect")
    assert e.value.status == 302, "không theo chuyển hướng (không rò token)"
    assert not any(p.startswith("/steal") for p, *_ in Handler.seen)
    dest = tmp_path / "f.bin"
    assert api.download("/api/agent/file", dest) == hashlib.sha256(b"noi dung").hexdigest()
    assert dest.read_bytes() == b"noi dung"
    with pytest.raises(ApiError, match="SHA-256"):
        api.download("/api/agent/file", tmp_path / "g.bin", expect_sha256="0" * 64)
    assert not (tmp_path / "g.bin").exists()


def test_network_error():
    api = ApiClient("http://127.0.0.1:9", TOKEN, urllib_transport)
    with pytest.raises(ApiError) as e:
        api.config()
    assert e.value.network
