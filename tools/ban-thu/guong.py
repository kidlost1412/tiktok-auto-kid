"""Gương thư mục cho bản thử: file >= 1 MB tạo hard link (không tốn chỗ, cùng ổ), file nhỏ chép thật.

Bản thử xoá / dời file chỉ đụng tên trong thư mục gương, không đụng bản thật. File nhỏ (json, txt) chép thật
vì app có thể ghi đè tại chỗ (ghi đè hard link là ghi vào file thật). Video lớn không bao giờ bị ghi tại chỗ.
Chạy:  python guong.py <nguồn> <đích>   (chạy lại thì chỉ thêm / cập nhật file mới)
"""
import os
import shutil
import sys

LON = 1 << 20


def guong(src: str, dst: str) -> tuple[int, int]:
    linked = copied = 0
    for root, dirs, files in os.walk(src):
        rel = os.path.relpath(root, src)
        out = os.path.normpath(os.path.join(dst, rel))
        os.makedirs(out, exist_ok=True)
        for name in files:
            a, b = os.path.join(root, name), os.path.join(out, name)
            st = os.stat(a)
            if os.path.exists(b) and os.stat(b).st_size == st.st_size and os.stat(b).st_mtime >= st.st_mtime - 1:
                continue
            if os.path.exists(b):
                os.remove(b)
            if st.st_size >= LON:
                try:
                    os.link(a, b)
                    linked += 1
                    continue
                except OSError:
                    pass  # khác ổ / không hỗ trợ: chép thật
            shutil.copy2(a, b)
            copied += 1
    return linked, copied


if __name__ == "__main__":
    s, d = os.path.abspath(sys.argv[1]), os.path.abspath(sys.argv[2])
    assert os.path.normcase(s) != os.path.normcase(d), "nguồn và đích trùng nhau"
    l, c = guong(s, d)
    print(f"guong: {l} hard link, {c} file chép")
