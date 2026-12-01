"""NHIỀU TÀI KHOẢN Antigravity (agy) — cùng kiểu với tk_gpt.
- Tài khoản mặc định a1 = đăng nhập chính của máy (agy lưu trong kho khoá Windows). Tài khoản thêm = 1 thư mục người dùng riêng
  + AGY_CLI_FORCE_FILE_TOKEN_STORAGE=1 (agy lưu đăng nhập ra file trong thư mục đó). Hub KHÔNG đọc file đăng nhập, chỉ xem nó có hay chưa.
- Hạn mức: `agy -p /usage --output-format json` (không tốn token, không cần mở app Antigravity). Cache lich-su/tai-khoan-agy.json.
- Cấu hình: config "tai_khoan_agy": [{"ma","ten","thu_muc"}], "tai_khoan_agy_dung": "tu_dong" | mã tài khoản ghim."""
import calendar, json, os, re, subprocess, tempfile, threading, time
from pathlib import Path

from duong_dan import DATA as HUB, cfg, ghi_json

MAC_DINH = {"ma": "a1", "ten": "Antigravity 1", "thu_muc": None}
CO_FILE = "AGY_CLI_FORCE_FILE_TOKEN_STORAGE"
CACHE_GIAY = 300
GAN_HET = 0.99                      # đã dùng từ mức này (và chưa tới giờ mở lại) → bỏ qua tài khoản
_lock = threading.RLock()
_NO_WIN = getattr(subprocess, "CREATE_NO_WINDOW", 0)


def f_cache():
    return HUB / "lich-su" / "tai-khoan-agy.json"


def ds_tk(c=None):
    return (c if c is not None else cfg()).get("tai_khoan_agy") or [dict(MAC_DINH)]


def env(tk):
    e = dict(os.environ)
    if tk.get("thu_muc"):
        e["USERPROFILE"] = e["HOME"] = str(Path(tk["thu_muc"]).resolve())
        e[CO_FILE] = "1"
    else:
        e.pop(CO_FILE, None)
    return e


def _goc_cli(tk):
    return Path(tk["thu_muc"] if tk.get("thu_muc") else Path.home()) / ".gemini" / "antigravity-cli"


def co_file_dang_nhap(thu_muc):
    return (Path(thu_muc) / ".gemini" / "antigravity-cli" / "antigravity-oauth-token").is_file()


def _email(tk):
    """Email đang đăng nhập, lấy từ nhật ký của agy (file nhật ký mới nhất có dòng đăng nhập)."""
    goc = _goc_cli(tk)
    try:
        fs = sorted([*goc.glob("log/*.log"), *goc.glob("cli.log")], key=lambda f: f.stat().st_mtime, reverse=True)[:8]
        for f in fs:
            m = re.findall(r"authenticated successfully as ([^\s\"]+@[^\s\"]+)", f.read_text(encoding="utf-8", errors="replace"))
            if m:
                return m[-1]
    except OSError:
        pass
    return None


# ---------- cache ----------
def doc_trang_thai():
    try:
        f = f_cache()
        return json.loads(f.read_text(encoding="utf-8")) if f.exists() else {}
    except Exception:
        return {}


def ghi(ma, **kv):
    from su_kien import khoa_tep

    def lam():
        d = doc_trang_thai(); d.setdefault(ma, {}).update(kv)
        f_cache().parent.mkdir(parents=True, exist_ok=True)
        ghi_json(f_cache(), d, indent=1)
    with _lock:
        try:
            with khoa_tep(f_cache(), 5):
                lam()
        except TimeoutError:
            lam()


def quen(ma):
    with _lock:
        d = doc_trang_thai()
        if d.pop(ma, None) is not None:
            ghi_json(f_cache(), d, indent=1)


# ---------- đọc trạng thái ----------
def _chay(tk, args, timeout):
    from ai import agy_exe
    with tempfile.TemporaryDirectory(prefix="xv-agy-tk-") as td:
        return subprocess.run([agy_exe(), *args], capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=timeout,
                              stdin=subprocess.DEVNULL, cwd=td, env=env(tk), creationflags=_NO_WIN)


def doc_usage(txt):
    """JSON của `agy -p /usage` → (five_hour, seven_day) nhóm Gemini, dạng {pct đã dùng 0..1, reset unix}; thiếu → None."""
    try:
        nhom = json.loads(txt[txt.index("{"):])["command"]["data"]["groups"]
    except Exception:
        return None, None
    ra = {}
    for b in (b for g in nhom for b in g.get("buckets") or [] if str(b.get("id", "")).startswith("gemini")):
        try:
            reset = calendar.timegm(time.strptime(str(b.get("reset_time"))[:19], "%Y-%m-%dT%H:%M:%S"))
        except ValueError:
            reset = 0
        ra[b.get("window")] = {"pct": round(min(1.0, max(0.0, 1.0 - float(b["remaining_fraction"]))), 4), "reset": reset}
    return ra.get("5h"), ra.get("weekly")


def trang_thai(tk, timeout=40):
    t = {"dang_nhap": False, "email": None, "five_hour": None, "seven_day": None, "cap_nhat": int(time.time()), "loi": None}
    if tk.get("thu_muc") and not co_file_dang_nhap(tk["thu_muc"]):
        return t
    try:
        # `agy models` trước: chưa đăng nhập thì nó trả lời ngay, còn `-p /usage` lúc chưa đăng nhập có thể treo chờ đăng nhập
        r = _chay(tk, ["models"], timeout)
        if "gemini-" not in (r.stdout or ""):
            if not re.search(r"sign in|log ?in|not authenticated", (r.stdout or "") + (r.stderr or ""), re.I):
                t.update(dang_nhap=None, loi=((r.stderr or r.stdout or "").strip()[-160:] or "agy không trả lời"))
            return t
        t.update(dang_nhap=True, email=_email(tk))
        t["five_hour"], t["seven_day"] = doc_usage(_chay(tk, ["-p", "/usage", "--output-format", "json"], timeout).stdout or "")
        if t["five_hour"] is None and t["seven_day"] is None:
            t["loi"] = "chưa đọc được hạn mức"
    except Exception as e:
        t.update(dang_nhap=None, loi=f"agy lỗi: {e}"[:160])
    return t


def lam_moi(ma, timeout=40):
    tk = next((x for x in ds_tk() if x["ma"] == ma), None)
    if not tk:
        return {"loi": "không có tài khoản"}
    t = trang_thai(tk, timeout)
    cu = doc_trang_thai().get(ma, {})
    if t["five_hour"] or t["seven_day"]:
        t["het_den"] = None                       # đọc được số thật → bỏ khoá tạm
    elif t["dang_nhap"] is None:                  # không đọc được lần này → giữ những gì đã biết
        t = {**cu, "loi": t["loi"], "cap_nhat": t["cap_nhat"]}
    ghi(ma, **t)
    return doc_trang_thai().get(ma, {})


def ds(moi=False, c=None):
    """[{ma, ten, thu_muc, dang_nhap, email, five_hour, seven_day, het, cap_nhat, loi}]; cache quá 5 phút (hoặc moi) → đọc lại song song."""
    tks, st = ds_tk(c), doc_trang_thai()
    ths = [threading.Thread(target=lam_moi, args=(t["ma"],), daemon=True) for t in tks
           if moi or time.time() - (st.get(t["ma"], {}).get("cap_nhat") or 0) > CACHE_GIAY]
    for th in ths:
        th.start()
    for th in ths:
        th.join(90)
    st = doc_trang_thai()
    return [{"ma": t["ma"], "ten": t.get("ten") or t["ma"], "rieng": bool(t.get("thu_muc")), "het": _het(st.get(t["ma"], {})),
             **{k: st.get(t["ma"], {}).get(k) for k in ("dang_nhap", "email", "five_hour", "seven_day", "cap_nhat", "loi")}} for t in tks]


# ---------- chọn tài khoản ----------
def _pct(x, w):
    o = x.get(w) or {}
    return 0.0 if (o.get("reset") or 0) < time.time() else float(o.get("pct") or 0)


def _het(x):
    return (x.get("het_den") or 0) > time.time() or max(_pct(x, "five_hour"), _pct(x, "seven_day")) >= GAN_HET


def chon(bo_qua=(), ghim=None, c=None):
    """Tài khoản cho lượt gọi: tài khoản ghim nếu còn dùng được, không thì tài khoản còn dư 5 giờ nhiều nhất (rồi tuần). Hết sạch → ai.HetHanMuc."""
    import ai
    c = c if c is not None else cfg(); st = doc_trang_thai(); tks = ds_tk(c)
    ghim = ghim or c.get("tai_khoan_agy_dung") or "tu_dong"
    ung = [(_pct(st.get(t["ma"], {}), "five_hour"), _pct(st.get(t["ma"], {}), "seven_day"), i, t) for i, t in enumerate(tks)
           if t["ma"] not in bo_qua and st.get(t["ma"], {}).get("dang_nhap") is not False and not _het(st.get(t["ma"], {}))]
    for x in ung:
        if x[3]["ma"] == ghim:
            return x[3]
    if not ung:
        raise ai.HetHanMuc("Mọi tài khoản Antigravity đều đã hết hạn mức hoặc chưa đăng nhập")
    return min(ung, key=lambda z: z[:3])[3]


def mark_het(ma, den=None):
    ghi(ma, het_den=den or time.time() + 3600)


def mark_chua_dang_nhap(ma):
    ghi(ma, dang_nhap=False)


# ---------- thêm / bỏ / đăng nhập ----------
def them(c, ten):
    """Thêm tài khoản vào dict config `c`. Thư mục %USERPROFILE%\\agy-tk2 đã đăng nhập sẵn (tạo tay) mà chưa có trong danh sách → nhận lại nó;
    không thì tạo thư mục trống tai-khoan-agy/a<n>/. → mã. Người gọi lưu config."""
    with _lock:
        ds_ = c.setdefault("tai_khoan_agy", [dict(MAC_DINH)])
        goc, n = HUB / "tai-khoan-agy", 2
        while any(t["ma"] == f"a{n}" for t in ds_) or (goc / f"a{n}").exists():
            n += 1
        ma = f"a{n}"
        san = Path.home() / "agy-tk2"
        if co_file_dang_nhap(san) and not any(t.get("thu_muc") == str(san) for t in ds_):
            d = san
        else:
            d = goc / ma; d.mkdir(parents=True, exist_ok=True)
        ds_.append({"ma": ma, "ten": (ten or f"Antigravity {n}").strip()[:40], "thu_muc": str(d)})
    quen(ma)
    return ma


def bo(c, ma):
    """Bỏ khỏi danh sách (thư mục đăng nhập giữ nguyên trên đĩa, không xoá). Đăng nhập chính của máy (a1) không bỏ được."""
    ds_ = ds_tk(c)
    tk = next((t for t in ds_ if t["ma"] == ma), None)
    if not tk or not tk.get("thu_muc"):
        return {"ok": False, "loi": "Không bỏ được đăng nhập chính của máy" if tk else "Không có tài khoản này"}
    c["tai_khoan_agy"] = [t for t in ds_ if t["ma"] != ma]
    if c.get("tai_khoan_agy_dung") == ma:
        c["tai_khoan_agy_dung"] = "tu_dong"
    if (c.get("giam_khao") or {}).get("tk") == ma:
        c["giam_khao"]["tk"] = "tu_dong"
    quen(ma)
    return {"ok": True}


_DANG_NHAP = {}


def mo_dang_nhap(ma):
    """Mở cửa sổ console chạy `agy` đúng thư mục của tài khoản để anh tự đăng nhập. Chỉ 1 cửa sổ cùng lúc."""
    from ai import agy_exe
    tk = next((t for t in ds_tk() if t["ma"] == ma), None)
    if not tk:
        return {"ok": False, "loi": "không có tài khoản"}
    pr = _DANG_NHAP.get("pr")
    if pr is not None and pr.poll() is None:
        return {"ok": False, "loi": "Đang có một cửa sổ đăng nhập Antigravity — xong thì đóng nó rồi thử lại"}
    try:
        _DANG_NHAP["pr"] = subprocess.Popen(["cmd", "/k", agy_exe()], cwd=str(HUB), env=env(tk),
                                            creationflags=getattr(subprocess, "CREATE_NEW_CONSOLE", 0))
    except OSError as e:
        return {"ok": False, "loi": str(e)[:150]}
    return {"ok": True}
