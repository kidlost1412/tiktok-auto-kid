"""Đọc link đăng nhập mà CLI (agy / codex) in trên cửa sổ console của nó (Windows), để app hiện cho anh copy.

`python doc_console.py <pid>` (chạy không console riêng) → in chữ màn hình của console `pid` ra stdout (UTF-8).
"""
import ctypes
import re
import subprocess
import sys
import threading
import time
from ctypes import wintypes

_URL_CHAR = re.compile(r"[A-Za-z0-9%._~:/?#\[\]@!$&'()*+,;=-]+")


def doc(pid):
    k = ctypes.WinDLL("kernel32", use_last_error=True)
    k.FreeConsole()
    if not k.AttachConsole(int(pid)):
        return ""
    try:
        k.CreateFileW.restype = wintypes.HANDLE
        h = k.CreateFileW("CONOUT$", 0xC0000000, 3, None, 3, 0, None)
        if not h or h == wintypes.HANDLE(-1).value:
            return ""

        class COORD(ctypes.Structure):
            _fields_ = [("X", ctypes.c_short), ("Y", ctypes.c_short)]

        class INFO(ctypes.Structure):
            _fields_ = [("size", COORD), ("cur", COORD), ("attr", wintypes.WORD), ("win", ctypes.c_short * 4), ("max", COORD)]

        info = INFO()
        if not k.GetConsoleScreenBufferInfo(h, ctypes.byref(info)):
            return ""
        w, rows = info.size.X, info.size.Y
        buf = ctypes.create_unicode_buffer(w * rows)
        n = wintypes.DWORD()
        k.ReadConsoleOutputCharacterW(h, buf, w * rows, COORD(0, 0), ctypes.byref(n))
        k.CloseHandle(h)
        s = buf.value[: n.value]
        return "\n".join(s[i:i + w].rstrip() for i in range(0, len(s), w))
    finally:
        k.FreeConsole()


def tim_link(man, hosts):
    """Link https cuối cùng thuộc `hosts`; dòng bị ngắt ở mép cửa sổ (không dấu cách, toàn ký tự URL) được nối lại."""
    dong = [d.strip() for d in man.split("\n")]
    ra = None
    for i, d in enumerate(dong):
        j = d.find("https://")
        if j < 0:
            continue
        m = _URL_CHAR.match(d, j)
        url = m.group(0)
        for tiep in dong[i + 1:]:
            if not tiep or " " in tiep or not _URL_CHAR.fullmatch(tiep) or tiep.startswith("https://"):
                break
            url += tiep
        if any(h in url.split("/")[2] for h in hosts):
            ra = url
    return ra


def link_cua(pid, hosts):
    try:
        r = subprocess.run([sys.executable, __file__, str(pid)], capture_output=True, timeout=10,
                           creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))   # DETACHED: python của venv bật cửa sổ console mới mỗi 2 s
                                                                                       # (nhấp nháy, giành focus khi đăng nhập)
    except (OSError, subprocess.TimeoutExpired):
        return None
    return tim_link(r.stdout.decode("utf-8", "replace"), hosts)


def theo_doi(pr, hosts, noi_luu, han=600):
    """Luồng nền: trong lúc cửa sổ đăng nhập còn mở, đọc màn hình 2 giây/lần, ghi link mới nhất vào noi_luu['link']."""
    def chay():
        het = time.time() + han
        while time.time() < het and pr.poll() is None:
            l = link_cua(pr.pid, hosts)
            if l:
                noi_luu["link"] = l
            time.sleep(2)
    threading.Thread(target=chay, daemon=True).start()


if __name__ == "__main__":
    sys.stdout.buffer.write(doc(sys.argv[1]).encode("utf-8"))
