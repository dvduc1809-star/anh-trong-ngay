# Agent in tự động — Ảnh Trong Ngày

Phần mềm nhỏ chạy trên máy Windows nối với máy in (Epson L8050): tự nhận tờ in của các đơn đã thanh toán,
in đúng kích thước thật (áp hệ số canh chỉnh của máy in), báo kết quả về web.

- Hướng dẫn cài cho chủ tiệm: `docs/AGENT.md`; checklist thử trên máy in thật: `docs/AGENT-TEST.md`.
- Dev: `pip install -e ".[dev]"`, `python -m pytest`, build: `pyinstaller --noconfirm agent.spec` (chạy trên Windows; CI tự build).
- Chạy thử không cần máy in: `python -m atn_agent --dry-run C:\in-thu` (ghi PDF ra thư mục thay vì in).
