"""XƯỞNG VIDEO — app giao diện cho hub (chạy trên máy, mở bằng trình duyệt: http://127.0.0.1:8765).
Không cần cài thêm gì (chỉ dùng thư viện có sẵn của Python). Chạy bởi TikTok Auto (TikTokAuto.exe, dịch vụ xuong-video) và nhúng ở /xuong."""
import csv, datetime, json, mimetypes, os, re, subprocess, sys, threading, time, webbrowser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlparse, parse_qs, unquote
import anh_sp
import luong
import dieu_phoi

import sys as _s0; from pathlib import Path as _P0
_s0.path.insert(0, str(_P0(__file__).resolve().parents[1] / "engine"))
from duong_dan import CODE, DATA as HUB, cfg as cfg_hub, cfg_tho, kem, kem_ngay, don_kem_cu, glob_kem, ghi_json, KHOA_DANH_GIA, pid_la_lo_sx
import suc_may
import truc_tiep      # việc đang chạy của engine (lich-su/truc-tiep/*.json) cho trang Khu Tự Trị: GET /api/truc-tiep + trường `tt` của luồng /api/luong
WEB = Path(__file__).resolve().parent / "web"
PORT = int(os.environ.get("XUONG_PORT") or 8765)
LS = HUB / "lich-su"
RUN = dieu_phoi.RUN          # mã sản phẩm → {"proc", "bat_dau", "so_video", "log"}: nhiều lô chạy song song (xem dieu_phoi.py)
BAT_DAU_APP = time.time()
_auth = {"t": 0, "v": None}


def cfg():
    return cfg_hub()


_KHOA_CFG = threading.RLock()


def luu_cfg(c):
  with _KHOA_CFG:
    c = dict(c); c["duong_dan"] = cfg_tho().get("duong_dan", {})        # không ghi đường dẫn đã giải ra file
    ghi_json(HUB / "config.json", c, indent=2)


NHAC_TAI = {"dang": False, "ghi": "", "da": 0, "tong": 0, "loi": None, "xong": False}


def nhac_trang_thai():
    sys.path.insert(0, str(CODE / "engine"))
    import kho_nhac
    c = cfg().get("nhac") or {}
    nguon = []
    for i, n in enumerate(c.get("nguon") or []):
        d = str(n.get("duong_dan", ""))
        ok = os.path.isdir(d)
        nguon.append({"i": i, "duong_dan": d, "loai": n.get("loai"), "bat": bool(n.get("bat", True)), "ton_tai": ok,
                      "so_file": kho_nhac.dem_am(d) if ok else 0})
    return {"ok": True, "mac_dinh": kho_nhac.trang_thai_mac_dinh(), "nguon": nguon,
            "co_link": bool((c.get("goi_mac_dinh_url") or "").strip()), "tai": dict(NHAC_TAI)}


def nhac_nguon_sua(b):
    c = cfg(); n = c.setdefault("nhac", {}); ds = n.setdefault("nguon", [])
    if "them" in b:
        t = b["them"] or {}; d = os.path.normpath(str(t.get("duong_dan", "")).strip().strip('"')); loai = t.get("loai")
        if loai not in ("nhac", "sfx") or not re.match(r"^[A-Za-z]:[\\/]|^\\\\", d) or not os.path.isdir(d):
            return {"ok": False, "loi": "Thư mục không hợp lệ."}
        if any(os.path.normcase(x.get("duong_dan", "")) == os.path.normcase(d) and x.get("loai") == loai for x in ds):
            return {"ok": False, "loi": "Thư mục này đã có trong danh sách."}
        ds.append({"duong_dan": d, "loai": loai, "bat": True})
    elif "xoa" in b and isinstance(b["xoa"], int) and 0 <= b["xoa"] < len(ds):
        ds.pop(b["xoa"])
    elif "bat" in b and isinstance(b["bat"], int) and 0 <= b["bat"] < len(ds):
        ds[b["bat"]]["bat"] = bool(b.get("gia_tri"))
    else:
        return {"ok": False, "loi": "Yêu cầu không hợp lệ."}
    luu_cfg(c)
    return {"ok": True}


def nhac_tai_bat_dau():
    if NHAC_TAI["dang"]:
        return {"ok": False, "loi": "Đang tải rồi."}
    if not ((cfg().get("nhac") or {}).get("goi_mac_dinh_url") or "").strip():
        return {"ok": False, "loi": "Chưa có gói nhạc tải sẵn. Thêm thư mục nhạc của anh ở mục bên dưới."}
    NHAC_TAI.update(dang=True, ghi="Bắt đầu…", da=0, tong=0, loi=None, xong=False)

    def cb(d):
        NHAC_TAI.update(ghi=d.get("ghi", ""), da=d.get("da", 0), tong=d.get("tong", 0))

    def lam():
        try:
            sys.path.insert(0, str(CODE / "engine"))
            import kho_nhac
            kho_nhac.tai_goi(cb=cb)
            NHAC_TAI["xong"] = True
        except Exception as e:
            NHAC_TAI["loi"] = str(e)[:200]
        finally:
            NHAC_TAI["dang"] = False
    threading.Thread(target=lam, daemon=True).start()
    return {"ok": True}


def ra_dir():
    return Path(cfg()["duong_dan"]["ra"])


# ---- Khoá ElevenLabs (giọng đọc): kiểm trước khi chạy lô, nhập/lưu ở tab Cài đặt (không bao giờ trả nguyên khoá ra giao diện) ----
KHOA_GIONG = "ELEVENLABS_API_KEY"


def _env_hub():
    return Path(cfg()["duong_dan"].get("env_file") or (HUB / ".env"))


def _doc_khoa(f):
    try:
        for l in Path(f).read_text(encoding="utf-8-sig").splitlines():
            k, _, v = l.partition("=")
            if k.strip() == KHOA_GIONG:
                return v.strip().strip('"').strip("'")
    except OSError:
        pass
    return ""


def _khoa_hien_tai():
    return _doc_khoa(_env_hub()) or _doc_khoa(CODE.parent / ".env")


def co_khoa_giong():
    try:
        sys.path.insert(0, str(CODE / "engine"))
        from giong import co_khoa_giong as _ck      # engine (agent khác thêm); chưa có / thiếu thư viện → kiểm tại chỗ
        return bool(_ck())
    except Exception:
        return bool(_khoa_hien_tai())


def khoa_giong_trang_thai():
    k = _khoa_hien_tai()
    return {"ok": True, "co": bool(k), "cuoi": k[-4:] if len(k) >= 8 else ""}


def khoa_giong_luu(k):
    k = str(k or "").strip().strip('"').strip("'")
    if not re.fullmatch(r"[A-Za-z0-9_\-]{16,200}", k):
        return {"ok": False, "loi": "Khoá không hợp lệ (dán đúng khoá API ElevenLabs, không có dấu cách)."}
    f = _env_hub(); f.parent.mkdir(parents=True, exist_ok=True)
    try:
        dong = f.read_text(encoding="utf-8-sig").splitlines() if f.exists() else []
    except OSError:
        dong = []
    moi, da = [], False
    for l in dong:
        if l.partition("=")[0].strip() == KHOA_GIONG:
            if not da:
                moi.append(f"{KHOA_GIONG}={k}"); da = True
            continue
        moi.append(l)
    if not da:
        moi.append(f"{KHOA_GIONG}={k}")
    f.write_bytes(("\n".join(moi) + "\n").encode("utf-8"))      # UTF-8 không BOM, giữ các dòng khác
    os.environ.pop(KHOA_GIONG, None)                                # lần chạy sau đọc lại từ file
    _HM_GIONG["t"] = 0                                              # hạn mức nhớ 5 phút là của khoá cũ
    return khoa_giong_trang_thai()


NHUNG_MAC_DINH = ["http://localhost:8010", "http://127.0.0.1:8010"]     # TikTok Auto nhúng app này (iframe)


def _popen(cmd, **kw):
    """Chạy lô/chuẩn bị kho TÁCH khỏi job của tiến trình cha: launcher (TikTokAuto.exe) khởi động lại app thì lô đang làm
    KHÔNG chết theo. Job không cho tách → chạy bình thường."""
    co = kw.pop("creationflags", 0) | getattr(subprocess, "CREATE_NO_WINDOW", 0)
    try:
        return subprocess.Popen(cmd, creationflags=co | 0x01000000, **kw)      # CREATE_BREAKAWAY_FROM_JOB
    except OSError:
        return subprocess.Popen(cmd, creationflags=co, **kw)


def pid_lo(ma=None):
    """PID lô đang chạy (của sản phẩm `ma`, hoặc lô bất kỳ) theo file khoá — kể cả lô của phiên app trước; None nếu không có."""
    return dieu_phoi.pid_lo(ma)


def dang_chay(ma=None):
    """Không nêu mã: có BẤT KỲ lô nào đang chạy (app bật / cửa sổ lệnh / phiên app trước / khoá kiểu cũ). Có mã: đúng sản phẩm đó đang chạy."""
    return dieu_phoi.dang_chay(ma)


def auth(force=False):
    if not force and _auth["v"] and time.time() - _auth["t"] < 60:
        return _auth["v"]
    try:
        r = subprocess.run([cfg()["duong_dan"]["claude"], "auth", "status", "--json"], capture_output=True, text=True,
                           encoding="utf-8", timeout=40)
        d = json.loads(r.stdout)
        v = {k: d.get(k) for k in ("loggedIn", "email", "subscriptionType", "planTier", "orgName", "authMethod")}
    except Exception as e:
        v = {"loggedIn": False, "loi": str(e)[:120]}
    _auth.update(t=time.time(), v=v)
    return v


def nhat_ky_lo(ma=None):
    """Các dòng nhật ký của lần chạy gần nhất. Có mã sản phẩm: nhật ký RIÊNG của lô đó (lich-su/lo/<mã>.txt); không mã: nhật ký chung (có tiền tố [mã])."""
    return dieu_phoi.nhat_ky_lo(ma)


def tien_do(lines, ma=None):
    """Tiến độ từ các dòng nhật ký. ma: sản phẩm của lô (số video dự phòng khi nhật ký chưa có dòng BẮT ĐẦU); không mã: lô bắt đầu gần nhất."""
    ma = ma or dieu_phoi.lo_gan_nhat()
    return dieu_phoi.tien_do(lines, (RUN.get(ma) or {}).get("so_video") or 0)


def moc_dem():
    """Mốc bắt đầu đếm 'Hôm nay' (anh bấm Đếm lại) — không sớm hơn 0 giờ hôm nay."""
    hom_nay = datetime.datetime.combine(datetime.date.today(), datetime.time())
    f = LS / "moc-dem.txt"
    try:
        m = datetime.datetime.fromisoformat(f.read_text(encoding="utf-8").strip()) if f.exists() else hom_nay
    except Exception:
        m = hom_nay
    return max(m, hom_nay)


_TOKEN_HN = {"k": None, "v": None}


def _st_khoa(f):
    try:
        st = f.stat()
        return (st.st_mtime_ns, st.st_size)
    except OSError:
        return None


def token_hom_nay():
    """Đếm token/video hôm nay — nhớ kết quả theo (mốc đếm, ngày, thư mục ngày, token.csv, giong.csv): không đọc lại CSV mỗi 3 giây, có đổi gì là tính lại."""
    m = moc_dem()
    hn = ra_dir() / datetime.date.today().isoformat()
    khoa = (m, datetime.date.today(), _st_khoa(hn), _st_khoa(LS / "token.csv"), _st_khoa(LS / "giong.csv"))
    if _TOKEN_HN["k"] == khoa and _TOKEN_HN["v"] is not None:
        return dict(_TOKEN_HN["v"])
    v = _token_hom_nay_tinh(m)
    _TOKEN_HN["k"], _TOKEN_HN["v"] = khoa, v
    return dict(v)


def _token_hom_nay_tinh(m):
    video = sum(1 for v in ra_dir().glob(f"{datetime.date.today().isoformat()}/*.mp4")
                if not v.name.endswith(".part.mp4") and datetime.datetime.fromtimestamp(v.stat().st_mtime) >= m)
    f = LS / "token.csv"
    if not f.exists():
        return {"luot": 0, "token": 0, "usd": 0, "video": video, "moc": m.strftime("%H:%M")}
    r = []
    for x in csv.DictReader(open(f, encoding="utf-8-sig")):
        try:
            if datetime.datetime.fromisoformat(x["luc"]) >= m:
                r.append(x)
        except Exception:
            pass
    tok = sum(int(x["vao"] or 0) + int(x["vao_cache_tao"] or 0) + int(x["vao_cache_doc"] or 0) + int(x["ra"] or 0) for x in r)
    ky_tu = 0; fg = LS / "giong.csv"
    if fg.exists():
        for x in csv.DictReader(open(fg, encoding="utf-8-sig")):
            try:
                if datetime.datetime.fromisoformat(x["luc"]) >= m:
                    ky_tu += int(x["ky_tu"] or 0)
            except Exception:
                pass
    return {"luot": len(r), "token": tok, "usd": round(sum(float(x["usd_uoc"] or 0) for x in r), 2), "video": video,
            "moc": m.strftime("%H:%M"), "ky_tu": ky_tu, "token_ra": sum(int(x["ra"] or 0) for x in r)}


_DEM = {}


def dem_canh(f):
    """Số cảnh trong canh.json — nhớ theo thời điểm sửa file, không đọc lại mỗi 3 giây."""
    if not f.exists():
        return 0
    k = (str(f), f.stat().st_mtime)
    if k not in _DEM:
        _DEM[k] = len(json.loads(f.read_text(encoding="utf-8")))
    return _DEM[k]


_SP_DS = {"k": None, "v": None}


def _ten_sp(ma):
    """Tên hiển thị của sản phẩm (ten_goi trong hồ sơ); không có hồ sơ → trả lại mã."""
    try:
        return json.loads((HUB / "san-pham" / ma / "san-pham.json").read_text(encoding="utf-8")).get("ten_goi") or ma
    except Exception:
        return ma


def bai_hoc_theo_sp():
    """Bài học riêng từng sản phẩm (lich-su/bai-hoc-<ma>.txt; bỏ .bak và bai-hoc-cu.txt): mới ghi gần đây lên trước, dòng mới nhất lên đầu."""
    out = []
    for f in LS.glob("bai-hoc-*.txt"):
        ma = f.stem[len("bai-hoc-"):]
        if ma == "cu":
            continue
        try:
            dong = [l for l in f.read_text(encoding="utf-8").splitlines() if l.strip()]
            luc = f.stat().st_mtime
        except OSError:
            continue
        if dong:
            out.append({"ma": ma, "ten": _ten_sp(ma), "sua_luc": time.strftime("%Y-%m-%d %H:%M", time.localtime(luc)), "_t": luc, "dong": dong[::-1]})
    out.sort(key=lambda x: -x["_t"])
    for x in out:
        del x["_t"]
    return out


def loi_may_tom_tat(gan_day=3):
    """loi-may.jsonl (lỗi máy/dữ liệu: máy tự sửa, không dạy AI) → nhóm theo loại lỗi, nhiều nhất trước, kèm vài ví dụ mới nhất."""
    sys.path.insert(0, str(CODE / "engine"))
    from kiem_may import TEN_NGAN
    f = LS / "loi-may.jsonl"
    nhom = {}
    if f.exists():
        for l in f.read_text(encoding="utf-8").splitlines():
            try:
                x = json.loads(l)
            except ValueError:
                continue
            if isinstance(x, dict):
                nhom.setdefault(str(x.get("muc") or "khác"), []).append(x)
    ds = []
    for muc, xs in nhom.items():
        xs.sort(key=lambda x: str(x.get("luc") or ""))
        ds.append({"muc": muc, "ten": TEN_NGAN.get(muc, muc), "so": len(xs),
                   "gan_day": [{"luc": x.get("luc") or "", "video": x.get("video") or "", "chi_tiet": x.get("chi_tiet") or ""} for x in xs[-gan_day:][::-1]]})
    ds.sort(key=lambda g: -g["so"])
    return {"tong": sum(g["so"] for g in ds), "nhom": ds}


def _khoa_san_pham():
    """Khoá đệm danh sách sản phẩm: thư mục sản phẩm + giờ sửa/cỡ của san-pham.json, canh.json, ảnh từng sản phẩm."""
    sp = HUB / "san-pham"
    k = [_st_khoa(sp)]
    for d in sorted(sp.iterdir()):
        a = anh_sp.tim_anh(d.name)
        k.append((d.name, _st_khoa(d / "san-pham.json"), _st_khoa(d / "canh.json"), _st_khoa(a) if a else None))
    return tuple(k)


def san_pham_ds():
    """Danh sách sản phẩm cho UI — nhớ theo giờ sửa file (không đọc lại mọi hồ sơ mỗi 3 giây); sửa hồ sơ/cảnh/ảnh là tính lại."""
    import copy
    anh_sp.dong_bo_nen()                       # nền: thay khung-video bằng ảnh thật TikTok Shop (nếu TikTok Auto đang mở)
    try:
        khoa = _khoa_san_pham()
    except OSError:
        khoa = None
    if khoa is not None and _SP_DS["k"] == khoa and _SP_DS["v"] is not None:
        return copy.deepcopy(_SP_DS["v"])
    v = _san_pham_ds_tinh()
    if khoa is not None:
        _SP_DS["k"], _SP_DS["v"] = khoa, copy.deepcopy(v)
    return v


def _san_pham_ds_tinh():
    sys.path.insert(0, str(CODE / "engine"))
    from kho_chung import la_kho_chung, kho_them_cua, dem_dung_duoc
    out = []
    for d in sorted((HUB / "san-pham").iterdir()):
        f = d / "san-pham.json"
        if f.exists():
            sp = json.loads(f.read_text(encoding="utf-8"))
            canh = d / "canh.json"
            n = dem_canh(canh)
            chung = la_kho_chung(sp)
            if chung:             # kho cảnh dùng chung: không bán → không có "thiếu", không làm video cho nó
                out.append({"ma": d.name, "ten": sp.get("ten_goi", d.name), "so_canh": n, "san_sang": False, "thieu": [], "loai": "kho-chung",
                            "so_dung_duoc": dem_dung_duoc(d.name), "tron_mac_dinh": bool(sp.get("tron_mac_dinh")), "anh": anh_sp.url_anh(d.name)})
                continue
            thieu = [t for t, ok in (("sự thật sản phẩm", sp.get("su_that_duoc_noi")), ("quà tặng", sp.get("qua_tang")),
                                     ("kho cảnh", n > 0),
                                     # tên Shop dài nguyên văn → AI không đọc trọn → mọi lời bị loại "thiếu tên thương hiệu"
                                     ("tên gọi ngắn khi đọc", len((sp.get("ten_ngan") or sp.get("ten_goi") or "").split()) <= 6)) if not ok]
            out.append({"ma": d.name, "ten": sp.get("ten_goi", d.name), "so_canh": n, "san_sang": not thieu, "thieu": thieu, "loai": "ban", "so_dung_duoc": dem_dung_duoc(d.name),
                        "kho_them": kho_them_cua(d.name, sp), "anh": anh_sp.url_anh(d.name),
                        "ten_ngan": sp.get("ten_ngan") or "", "thoi_luong": sp.get("thoi_luong")})
    return out


def thoi_luong_mac_dinh():
    v = cfg().get("video") or {}
    try:
        return [float(v.get("thoi_luong_min", 20)), float(v.get("thoi_luong_max", 25))]
    except (TypeError, ValueError):
        return [20.0, 25.0]


def kiem_thoi_luong(g):
    """giay = [min, max]: số, 10 <= min, max <= 60, max-min >= 3. Trả (list|None, lỗi|None)."""
    try:
        if not isinstance(g, (list, tuple)) or len(g) != 2 or any(isinstance(x, bool) for x in g):
            raise ValueError
        a, b = float(g[0]), float(g[1])
    except (TypeError, ValueError):
        return None, "Độ dài video không hợp lệ (cần 2 số: ít nhất – nhiều nhất, tính bằng giây)."
    if not (a == a and b == b) or a < 10 or b > 60 or b - a < 3:
        return None, "Độ dài video phải từ 10 đến 60 giây, và khoảng cách giữa 2 số ít nhất 3 giây."
    f = lambda x: int(x) if x == int(x) else round(x, 1)
    return [f(a), f(b)], None


def doc_la_tu_text(t, toi_da=10):
    """'MIG 38 = Mích ba mươi tám' mỗi dòng (hoặc ngăn bằng ;) → {viết: đọc}. Bỏ dòng trống/thiếu vế, mỗi vế ≤ 60 ký tự."""
    out = {}
    for dong in re.split(r"[\r\n;]+", str(t or "")):
        k, _, v = dong.partition("=")
        k, v = " ".join(k.split()), " ".join(v.split())
        if k and v and len(k) <= 60 and len(v) <= 60 and k not in out:
            out[k] = v
        if len(out) >= toi_da:
            break
    return out


# ---- Giọng đọc: danh sách giong.danh_sach trong config.json + chọn từ tài khoản ElevenLabs (không bao giờ trả khoá ra giao diện) ----
def _giong_ds():
    d = (cfg().get("giong") or {}).get("danh_sach") or {}
    return {str(k): str(v) for k, v in d.items() if str(k) and str(v)}


def giong_trang_thai():
    return {"ok": True, "co_khoa": bool(_khoa_hien_tai()),
            "ds": [{"ten": k, "id": v, "id_ngan": (v[:4] + "…" + v[-4:]) if len(v) > 10 else v} for k, v in _giong_ds().items()]}


def _el_client():
    sys.path.insert(0, str(CODE / "engine"))
    from giong import client
    return client()


_HM_GIONG = {"t": 0, "v": None}


def han_muc_giong(moi=False):
    """Hạn mức ký tự ElevenLabs (nhớ 5 phút; moi=1 đọc lại)."""
    if not _khoa_hien_tai():
        return {"loi": "Chưa có khoá ElevenLabs."}
    if moi or not _HM_GIONG["v"] or time.time() - _HM_GIONG["t"] > 300:
        sys.path.insert(0, str(CODE / "engine"))
        from giong import han_muc_giong as _hm
        _HM_GIONG["v"], _HM_GIONG["t"] = _hm(), time.time()
    return dict(_HM_GIONG["v"])


def _voice_dict(v):
    lb = getattr(v, "labels", None) or {}
    return {"id": getattr(v, "voice_id", "") or "", "ten": getattr(v, "name", "") or "", "loai": getattr(v, "category", "") or "",
            "gioi_tinh": str(lb.get("gender") or ""), "giong_vung": str(lb.get("accent") or ""), "do_tuoi": str(lb.get("age") or ""),
            "nghe_thu": getattr(v, "preview_url", "") or ""}


def giong_tai_khoan():
    if not _khoa_hien_tai():
        return {"ok": False, "loi": "Chưa có khoá ElevenLabs. Dán khoá ở mục \"Khoá ElevenLabs\" rồi Lưu."}
    try:
        c = _el_client()
        try:
            r = c.voices.search(page_size=100)
            ds = list(getattr(r, "voices", None) or [])
        except Exception:
            r = c.voices.get_all()
            ds = list(getattr(r, "voices", None) or [])
        return {"ok": True, "ds": [_voice_dict(v) for v in ds if getattr(v, "voice_id", None)]}
    except Exception as e:
        return {"ok": False, "loi": f"Không lấy được danh sách giọng ({type(e).__name__}). Kiểm tra khoá ElevenLabs và mạng."}


def giong_mau(vid):
    """Link nghe thử của 1 giọng ĐANG DÙNG (chỉ nhận id nằm trong danh sách, không nhận id tuỳ ý)."""
    if vid not in _giong_ds().values():
        return {"ok": False, "loi": "Giọng này không có trong danh sách đang dùng."}
    if not _khoa_hien_tai():
        return {"ok": False, "loi": "Chưa có khoá ElevenLabs."}
    try:
        url = getattr(_el_client().voices.get(vid), "preview_url", "") or ""
    except Exception:
        return {"ok": False, "loi": "Không lấy được bản nghe thử của giọng này."}
    return {"ok": bool(url), "nghe_thu": url, "loi": None if url else "Giọng này chưa có bản nghe thử."}


def _khoa_ten_giong(ten, da_co):
    import unicodedata
    t = unicodedata.normalize("NFD", str(ten or "").replace("đ", "d").replace("Đ", "D"))
    t = "".join(c for c in t if unicodedata.category(c) != "Mn")
    t = "".join(w[:1].upper() + w[1:] for w in re.split(r"[^A-Za-z0-9]+", t) if w)[:26] or "Giong"
    if len(t) < 2:
        t += "X"
    k, i = t, 2
    while k in da_co:
        k = f"{t[:26]}{i}"; i += 1
    return k


def giong_luu(b):
    """b: {"ds": {ten: id}} ghi đè cả danh sách (≥1) · hoặc {"them": {"id", "ten"?}} (kiểm id) · hoặc {"xoa": ten}."""
    c = cfg(); g = c.setdefault("giong", {})
    ds = dict(_giong_ds())
    if isinstance(b.get("ds"), dict):
        moi = {}
        for k, v in b["ds"].items():
            if re.fullmatch(r"[A-Za-z0-9_]{2,30}", str(k)) and re.fullmatch(r"[A-Za-z0-9]{10,40}", str(v)):
                moi[str(k)] = str(v)
        ds = moi
    elif isinstance(b.get("them"), dict):
        vid = str(b["them"].get("id") or "").strip()
        if not re.fullmatch(r"[A-Za-z0-9]{10,40}", vid):
            return {"ok": False, "loi": "Voice ID không đúng (thường là 20 ký tự chữ và số)."}
        if vid in ds.values():
            return {"ok": False, "loi": "Giọng này đã có trong danh sách đang dùng."}
        ten = str(b["them"].get("ten") or "").strip()
        if not ten or b["them"].get("kiem"):
            if not _khoa_hien_tai():
                return {"ok": False, "loi": "Chưa có khoá ElevenLabs. Dán khoá ở mục \"Khoá ElevenLabs\" rồi Lưu."}
            try:
                v = _el_client().voices.get(vid)
                ten = ten or getattr(v, "name", "") or ""
            except Exception:
                return {"ok": False, "loi": "Không tìm thấy giọng này trong tài khoản của anh. Với giọng lấy từ Thư viện giọng (Voice Library), anh vào elevenlabs.io, bấm \"Add to My Voices\" cho giọng đó trước, rồi thử lại."}
        ds[_khoa_ten_giong(ten, ds)] = vid
    elif isinstance(b.get("xoa"), str):
        ds.pop(b["xoa"], None)
    else:
        return {"ok": False, "loi": "Yêu cầu không hợp lệ."}
    if not ds:
        return {"ok": False, "loi": "Phải giữ lại ít nhất 1 giọng."}
    g["danh_sach"] = ds
    luu_cfg(c)
    return giong_trang_thai()


KHO_JOB = {}


def slug(t):
    import unicodedata
    t = unicodedata.normalize("NFD", t.replace("đ", "d").replace("Đ", "D"))
    t = "".join(c for c in t if unicodedata.category(c) != "Mn").lower()
    return re.sub(r"[^a-z0-9]+", "-", t).strip("-")[:30] or "sp"


def ds_shop_cua(sp):
    """Mọi listing Shop gắn với sản phẩm hub (listing chính + shop_product_ids): mỗi shop/kênh có id riêng cho cùng 1 sản phẩm."""
    out = []
    for x in [sp.get("shop_product_id"), *(sp.get("shop_product_ids") or [])]:
        x = str(x or "")
        if re.fullmatch(r"[0-9]{1,32}", x) and x not in out:
            out.append(x)
    return out


def gan_them_shop(sp, shop_id):
    """Gắn thêm 1 listing Shop vào sản phẩm (không đụng kho, ảnh, tên). Chưa có listing chính thì làm listing chính."""
    ids = ds_shop_cua(sp)
    if shop_id not in ids:
        ids.append(shop_id)
    sp.setdefault("shop_product_id", ids[0])
    sp["shop_product_ids"] = [x for x in ids if x != sp["shop_product_id"]]


def dat_shop_chinh(sp, shop_id):
    """Đổi listing chính (ảnh lấy theo nó); các listing đã gắn vẫn giữ."""
    ids = ds_shop_cua(sp)
    if shop_id not in ids:
        ids.append(shop_id)
    sp["shop_product_id"] = shop_id
    sp["shop_product_ids"] = [x for x in ids if x != shop_id]


def sp_theo_shop():
    """{shop_id: [(ma, tên)]} — sản phẩm hub (không phải kho chung) đang gắn từng listing Shop."""
    out = {}
    for f in sorted((HUB / "san-pham").glob("*/san-pham.json")):
        try:
            sp = json.loads(f.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        if sp.get("loai") == "kho-chung":
            continue
        for sid in ds_shop_cua(sp):
            out.setdefault(sid, []).append((f.parent.name, sp.get("ten_goi") or f.parent.name))
    return out


def tao_san_pham(b):
    ten = (b.get("ten") or "").strip()
    them_vao = (b.get("them_vao") or "").strip()
    if them_vao:                                   # listing Shop khác của sản phẩm đã có: chỉ gắn thêm, không tạo mới / không ghi đè
        shop_id = str(b.get("shop_id") or "").strip()
        f = HUB / "san-pham" / them_vao / "san-pham.json"
        if not anh_sp.ma_hop_le(them_vao) or not f.exists() or not re.fullmatch(r"[0-9]{1,32}", shop_id):
            return {"ok": False, "loi": "Không gắn thêm được: sản phẩm hoặc listing Shop không hợp lệ"}
        sp = json.loads(f.read_text(encoding="utf-8"))
        if sp.get("loai") == "kho-chung":
            return {"ok": False, "loi": "Kho cảnh chung không gắn với Shop"}
        gan_them_shop(sp, shop_id)
        f.write_text(json.dumps(sp, ensure_ascii=False, indent=1), encoding="utf-8")
        return {"ok": True, "ma": them_vao, "gan_them": True}
    if not ten:
        return {"ok": False, "loi": "Thiếu tên sản phẩm"}
    ma = b.get("ma") or slug(ten)
    if not b.get("ma") and (HUB / "san-pham" / ma / "san-pham.json").exists():       # trùng tên: trước đây lặng lẽ ghi đè kho/ảnh/listing của sản phẩm cũ
        return {"ok": False, "trung": ma, "loi": f'Đã có sản phẩm "{ma}". Muốn gắn thêm listing Shop này vào nó thì chọn "Gắn thêm vào sản phẩm đã có"; muốn tạo riêng thì đổi tên khác.'}
    d = HUB / "san-pham" / ma; d.mkdir(parents=True, exist_ok=True)
    f = d / "san-pham.json"
    sp = json.loads(f.read_text(encoding="utf-8")) if f.exists() else {}
    sp.update({"ma": ma, "ten_goi": ten, "ten_ngan": b.get("ten_ngan") or sp.get("ten_ngan") or ten})
    if b.get("loai") == "kho-chung":          # kho cảnh dùng chung: không bán, chỉ cho sản phẩm khác mượn cảnh
        sp["loai"] = "kho-chung"; sp.pop("chi_la_kho_canh", None)
    if b.get("kho"):
        sp["kho_video"] = b["kho"].strip().strip('"')
    shop_id = str(b.get("shop_id") or "").strip()
    if re.fullmatch(r"[0-9]{1,32}", shop_id) and sp.get("loai") != "kho-chung":
        gan_them_shop(sp, shop_id)                # nhớ sản phẩm Shop đã chọn (để gắn giỏ hàng trong TikTok Auto)
    if b.get("doc_la"):
        dl = doc_la_tu_text(b["doc_la"])
        if dl:
            sp["doc_la"] = dl
    if sp.get("loai") == "kho-chung":
        for k, mac_dinh in (("su_that_duoc_noi", []), ("qua_tang", []), ("khong_duoc_noi", []), ("goc_ban", []), ("loai_tru", {"file": [], "doan": []})):
            sp.setdefault(k, mac_dinh)
        f.write_text(json.dumps(sp, ensure_ascii=False, indent=1), encoding="utf-8")
        return {"ok": True, "ma": ma}
    for k, mac_dinh in (("su_that_duoc_noi", []), ("qua_tang", []), ("khong_duoc_noi", ["'chữa khỏi', cam kết 100%, 'số 1', 'nhất', 'duy nhất'."]),
                        ("goc_ban", []), ("loai_tru", {"file": [], "doan": []})):
        sp.setdefault(k, mac_dinh)
    f.write_text(json.dumps(sp, ensure_ascii=False, indent=1), encoding="utf-8")
    out = {"ok": True, "ma": ma}
    if sp.get("shop_product_id") and b.get("anh_shop", True):
        g, err = anh_sp.dat_tu_shop(ma, shop_id)     # ảnh thật của sản phẩm Shop đã chọn
        if not g:
            out["canh_bao"] = err
    return out


def kho_trang_thai(ma):
    d = HUB / "san-pham" / ma
    sp = json.loads((d / "san-pham.json").read_text(encoding="utf-8")) if (d / "san-pham.json").exists() else {}
    kho = Path(sp.get("kho_video", "")) if sp.get("kho_video") else None
    canh = json.loads((d / "canh.json").read_text(encoding="utf-8")) if (d / "canh.json").exists() else []
    so_video = 0
    if kho and kho.exists():
        for _g, dirnames, filenames in os.walk(kho, onerror=lambda e: None):
            dirnames[:] = [n for n in dirnames if n not in ("_tam", "_mo-ta")]
            so_video += sum(1 for n in filenames if n.lower().endswith((".mp4", ".mov", ".mkv", ".webm")))
    so_mo_ta = len({x.name.replace(".mo-ta-v3.json", "").replace(".mo-ta.json", "").lower().removesuffix(".mp4") for g in ("*.mo-ta.json", "*.mo-ta-v3.json") for x in (kho / "_mo-ta").rglob(g) if not any(q.startswith("_") for q in x.relative_to(kho / "_mo-ta").parts[:-1])})         if kho and (kho / "_mo-ta").exists() else 0          # đếm theo tên video (bỏ bản trùng ở thư mục con / sao lưu; phiếu kiểu 3 cũng tính)
    j = KHO_JOB.get(ma)
    log = (LS / f"kho-{ma}.log")
    dong = log.read_text(encoding="utf-8", errors="replace").splitlines() if log.exists() else []
    moc = [l.strip() for l in dong if l.startswith("##")]
    buoc = 4 if moc and moc[-1] == "##XONG" else (int(moc[-1][7]) if moc and re.fullmatch(r"##BUOC [1-3]/3", moc[-1]) else 0)
    return {"buoc": buoc, "kho": sp.get("kho_video", ""), "kho_ton_tai": bool(kho and kho.exists()), "so_video": so_video, "so_mo_ta": so_mo_ta,
            "so_canh": len(canh), "so_soat": sum(1 for x in canh if x.get("soat")), "dang_chay": bool(j and j.poll() is None),
            "log": [l for l in dong if not l.startswith("##")][-8:]}


def lenh_gemini(ma):
    """Lệnh dán cho Gemini để nó xem từng video trong kho và ghi mô tả từng cảnh (đúng mẫu hub đang đọc)."""
    sp = json.loads((HUB / "san-pham" / ma / "san-pham.json").read_text(encoding="utf-8"))
    sys.path.insert(0, str(CODE / "engine"))
    import prompt_mau                               # mẫu lệnh chỉnh được ở tab Prompt AI; đường dẫn trỏ bản Mô tả video đang dùng (bản sửa nếu có)
    return prompt_mau.dien("lenh-gemini", kho_video=sp.get("kho_video", "<thư mục kho>"),
                           duong_dan_mo_ta=str(prompt_mau.duong_dan_hieu_luc("mo-ta-gemini")))


def _pm():
    sys.path.insert(0, str(CODE / "engine"))
    import prompt_mau
    return prompt_mau


def gu_de_rieng(key):
    """Gói gu mặc định có ai/<key>.md → {id, ten}: đề đó trong tab Đề bài AI KHÔNG có tác dụng với video của gói này."""
    try:
        import gu
        id_goi = gu.goi_mac_dinh()
        d = gu.thu_muc_goi(id_goi)
        if key in _pm().DE_GU and (d / "ai" / f"{key}.md").is_file():
            return {"id": id_goi, "ten": json.loads((d / "goi.json").read_text(encoding="utf-8")).get("ten") or id_goi}
    except (ValueError, OSError):
        pass
    return None


def prompt_ds():
    """Tab Prompt AI: danh sách vai + nội dung đang dùng."""
    pm = _pm(); out = []
    for k, v in pm.VAI.items():
        text, sua = pm.doc(k, goi=False)
        out.append({"gu_de_rieng": gu_de_rieng(k), "ten": k, "ten_hien_thi": v["ten"], "mo_ta": v["mo_ta"], "bien": v["bien"], "bat_buoc": v["bat_buoc"],
                    "la_ban_sua": sua, "co_ban_moi": pm.co_ban_moi(k), "text": text, "loai": "tai_lieu" if v["file"].startswith("luat/") else "de_bai"})
    return out


def prompt_cap_nhat(ten):
    """Chi tiết 'Có bản cập nhật': so bản gốc đã ghim ↔ bản mới đi kèm app (+ bản người dùng đã sửa), kèm ghi chú vì sao đổi."""
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    r = pm.chi_tiet_cap_nhat(ten); r["ok"] = True
    return r


def prompt_hanh_dong(ten, viec):
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    try:
        (pm.ap_dung_ban_moi if viec == "ap-dung" else pm.giu_ban_cua_toi)(ten)
    except Exception as e:
        return {"ok": False, "loi": "Không thực hiện được: " + str(e)[:200]}
    text, sua = pm.doc(ten, goi=False)
    return {"ok": True, "text": text, "la_ban_sua": sua}


def prompt_so_ban_moi():
    try:
        return len(_pm().ds_ban_moi())
    except Exception:
        return 0


def prompt_mac_dinh(ten):
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    return {"ok": True, "text": pm.mac_dinh(ten)}


def prompt_ban_cu(ten):
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    return {"ok": True, "ds": pm.ds_ban_cu(ten)}


def prompt_luu(ten, text):
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    if not isinstance(text, str) or not text.strip():
        return {"ok": False, "loi": "Đề bài đang trống — hãy nhập nội dung hoặc bấm \"Khôi phục mặc định\"."}
    kq = pm.kiem(ten, text)
    if kq["thieu"]:
        return {"ok": False, "loi": "Thiếu chỗ điền bắt buộc: " + ", ".join("{{" + b + "}}" for b in kq["thieu"])
                + ". Máy cần các chỗ này để gửi dữ liệu sản phẩm cho AI — hãy thêm lại rồi lưu."}
    pm.luu(ten, text)
    canh_bao = ["{{" + b + "}} không phải chỗ điền hợp lệ của vai này — máy sẽ gửi nguyên chữ đó cho AI." for b in kq["la"]]
    return {"ok": True, "canh_bao": canh_bao, "la_ban_sua": pm.doc(ten, goi=False)[1]}


def prompt_khoi_phuc(ten):
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    pm.khoi_phuc(ten)
    return {"ok": True, "text": pm.mac_dinh(ten)}


def prompt_xem_thu(ten, ma_sp, text=None):
    pm = _pm()
    if ten not in pm.VAI:
        return {"ok": False, "loi": "Không có đề bài này."}
    if text is not None and not isinstance(text, str):
        text = None
    try:
        r = pm.xem_thu(ten, ma_sp, text)
    except Exception as e:
        return {"ok": False, "loi": "Không dựng thử được: " + str(e)[:200]}
    r["ok"] = not r.get("thieu_du_lieu")
    if not r["ok"]:
        r["loi"] = (r.get("canh_bao") or ["Chưa có dữ liệu để xem thử."])[-1]
    return r


def chuan_bi_kho(ma):
    if not re.fullmatch(r"[A-Za-z0-9_.-]{1,80}", str(ma or "")) or not (HUB / "san-pham" / ma).is_dir():   # mã đi vào lệnh cmd → chỉ nhận mã sản phẩm có thật
        return {"ok": False, "loi": "Mã sản phẩm không hợp lệ."}
    j = KHO_JOB.get(ma)
    if j and j.poll() is None:
        return {"ok": False, "loi": "Đang chuẩn bị kho rồi."}
    c = cfg(); py = c["duong_dan"]["python"]; eng = CODE / "engine"
    log = LS / f"kho-{ma}.log"
    cmd = (f'echo ##BUOC 1/3&& "{py}" -X utf8 "{eng / "kiem_mo_ta.py"}" {ma} --sua && echo ##BUOC 2/3&& "{py}" -X utf8 "{eng / "kho_canh.py"}" {ma} && '
           f'echo ##BUOC 3/3&& "{py}" -X utf8 "{eng / "soat_kho.py"}" {ma} && echo ##XONG')   # kiểm định dạng mô tả → nạp cảnh → AI soát (##: mốc tiến độ cho giao diện)
    KHO_JOB[ma] = _popen(cmd, shell=True, cwd=str(eng), stdout=open(log, "w", encoding="utf-8"), stderr=subprocess.STDOUT,
                         env=dict(os.environ, PYTHONIOENCODING="utf-8"))
    return {"ok": True}


# ---- Kiểm định dạng mô tả + Học cảnh bằng Antigravity ----
sys.path.insert(0, str(CODE / "engine"))
KD = {}                      # mã sản phẩm → {"dang_chay", "bao_cao"}


def kiem_dinh(ma, sua):
    if not (HUB / "san-pham" / ma / "san-pham.json").exists():
        return {"ok": False, "loi": "Không có sản phẩm này."}
    if (KD.get(ma) or {}).get("dang_chay"):
        return {"ok": False, "loi": "Đang kiểm rồi."}
    KD[ma] = {"dang_chay": True, "bao_cao": None, "xong": 0, "tong": 0}

    def lam():
        try:
            import kiem_mo_ta
            def td(i, n, ten): KD[ma].update(xong=i, tong=n)
            r = kiem_mo_ta.kiem_kho(ma, sua=bool(sua), tien_do=td)
            r["tom_tat"] = kiem_mo_ta.tom_tat(r)
            for k, gh in (("da_sua", 60), ("hong", 60), ("thieu_mo_ta", 60), ("mo_coi", 40), ("trung", 40), ("canh_bao", 40)):
                r["so_" + k] = len(r[k]); r[k] = r[k][:gh]        # báo cáo gọn cho giao diện
            KD[ma]["bao_cao"] = r
        except Exception as e:
            KD[ma]["bao_cao"] = {"loi": str(e)[:200]}
        finally:
            KD[ma]["dang_chay"] = False
    threading.Thread(target=lam, daemon=True).start()
    return {"ok": True}


def hoc_canh_trang_thai(ma):
    import hoc_canh
    tc = hoc_canh.tat_ca_job()                       # mỗi sản phẩm 1 việc học riêng
    j = tc.get(str(ma))
    khac = [{"ma": k, "ten": hoc_canh.ten_san_pham(k), "cho": int(v.get("cho") or 0), "tong": v.get("tong") or 0, "xong": v.get("xong") or 0}
            for k, v in tc.items() if v.get("dang_chay") and k != str(ma)]
    try:
        quyen = hoc_canh.trang_thai_quyen(hoc_canh.km._kho_cua(ma))
    except Exception:
        quyen = None
    agy = hoc_canh.trang_thai_agy()
    return {"agy": agy, "agy_thong_bao": hoc_canh.MSG_AGY_VO if agy.get("vo") else "", "model": hoc_canh.doc_model(),
            "models": [{"v": k, "t": t} for k, t in hoc_canh.MODELS.items()],
            "job": j, "hoc_khac": khac, "toi_da_sp": hoc_canh.doc_toi_da_sp(),
            "dang_chay_lo": bool(dang_chay()), "quyen": quyen, "kho_cho": ma in KHO_CHO, "kho_v3": hoc_canh.co_kho_v3(ma)}


def hoc_canh_quyen(ma):
    """Bấm 'Bật tự duyệt': tạo Project riêng (chỉ thư mục kho này) có quyền Turbo trong cài đặt Antigravity."""
    import hoc_canh
    try:
        kho = hoc_canh.km._kho_cua(ma)
    except Exception:
        return {"ok": False, "loi": "Sản phẩm này chưa có thư mục kho video."}
    r = hoc_canh.thiet_lap_quyen(kho)
    if r.get("ok"):
        r["thu_muc"] = str(kho)
    return r


KHO_CHO = set()                  # mã sản phẩm đã học xong nhưng đang đợi hub rảnh để nạp kho


def _chuan_bi_kho_sau_hoc(ma):
    """Học cảnh xong thì chuẩn bị kho; nếu hub đang làm video thì ĐỢI lô xong rồi mới chạy (tránh 2 việc nặng + Claude cùng lúc)."""
    if not dang_chay():
        return chuan_bi_kho(ma)

    def doi():
        try:
            for _ in range(2880):                               # tối đa ~8 giờ, 10 giây một lần
                time.sleep(10)
                if not dang_chay():
                    chuan_bi_kho(ma)
                    return
        finally:
            KHO_CHO.discard(ma)
    KHO_CHO.add(ma)                                             # giao diện thấy "đang đợi hub làm xong video để nạp kho"
    threading.Thread(target=doi, daemon=True, name="chuan-bi-kho-sau-hoc").start()
    return {"ok": True, "doi": True}


def hoc_canh_ket_qua(ma, gon=False):
    """Chỉ đọc: kết quả học từng video của kho + tổng + số cảnh theo loại (giao diện xem kho còn thiếu kiểu cảnh nào). gon=True: chỉ tổng + số cảnh theo loại."""
    import hoc_canh
    try:
        kho = hoc_canh.km._kho_cua(ma)
    except Exception:
        return {"ok": False, "loi": "Sản phẩm này chưa có thư mục kho video."}
    if not kho.exists():
        return {"ok": False, "loi": "Không tìm thấy thư mục kho."}
    r = hoc_canh.ket_qua_kho(kho)
    if gon:
        r.pop("video", None)
    r["ok"] = True
    return r


_KHUNG = __import__("collections").OrderedDict()          # (mã, video, giây) → bytes JPEG; giữ ~300 khung gần nhất
_KHUNG_LOCK = threading.Lock()
KHUNG_TOI_DA = 300


def hoc_canh_khung(ma, video, giay):
    """Chỉ đọc: 1 khung hình JPEG nhỏ (180×320) của 1 video trong kho để xem trước cảnh. Chỉ nhận video có trong kho của sản phẩm. → bytes hoặc None."""
    import hoc_canh
    try:
        kho = hoc_canh.km._kho_cua(ma).resolve()
        giay = max(0.0, min(float(giay), 36000.0))
    except Exception:
        return None
    rel = str(video or "").replace("\\", "/")
    if not rel or not kho.is_dir():
        return None
    khoa = (ma, rel, round(giay, 1))
    with _KHUNG_LOCK:
        if khoa in _KHUNG:
            _KHUNG.move_to_end(khoa)
            return _KHUNG[khoa]
    p = hoc_canh.km.liet_ke_video(kho).get(rel)             # phải là video có trong danh sách của kho (không nhận đường dẫn tuỳ ý)
    if p is None:
        return None
    try:
        p = p.resolve()
        p.relative_to(kho)
        import cv2, cat_canh
        ok, buf = cv2.imencode(".jpg", cat_canh.khung(str(p), giay, 180, 320), [cv2.IMWRITE_JPEG_QUALITY, 78])
    except Exception:
        return None
    if not ok:
        return None
    b = bytes(buf)
    with _KHUNG_LOCK:
        _KHUNG[khoa] = b
        while len(_KHUNG) > KHUNG_TOI_DA:
            _KHUNG.popitem(last=False)
    return b


def hoc_canh_bat_dau(ma, lai=False, chi=None):
    """lai=True: học lại theo kiểu mới cả các video còn mô tả kiểu cũ (bản cũ được cất ở _mo-ta/_cu). chi=[video…]: chỉ học lại đúng các video này."""
    import hoc_canh
    k = KHO_JOB.get(ma)
    if k and k.poll() is None:
        return {"ok": False, "loi": "Đang chuẩn bị kho."}
    agy = hoc_canh.trang_thai_agy()
    if not agy["mo"]:
        return {"ok": False, "loi": hoc_canh.MSG_AGY_VO if agy.get("vo") else "Antigravity chưa mở — bấm Mở Antigravity.", "can": "mo"}
    if hoc_canh.job(ma).get("dang_chay"):                     # chỉ chặn đúng sản phẩm này; sản phẩm khác học song song được
        return {"ok": False, "loi": "Đang học rồi."}
    # Học cảnh là làn riêng: KHÔNG chặn làm video (và ngược lại). Đang làm video thì học nhường máy: chỉ 1 lô một lúc.
    return hoc_canh.bat_dau_nen(ma, khi_xong=lambda kq: _chuan_bi_kho_sau_hoc(ma), ban_san_xuat=dang_chay, lai=bool(lai),
                                 chi=[str(x) for x in chi] if isinstance(chi, list) and chi else None)


_TQ = {"t": 0, "v": None}


def tong_quan(moi=False):
    """Mỗi sản phẩm: video gốc trong kho, số cảnh, video đã làm, video còn tồn (chưa đăng, chưa ❌)."""
    if not moi and _TQ["v"] and time.time() - _TQ["t"] < 60:
        return _TQ["v"]
    from tu_dong import dem
    out = []
    for p in san_pham_ds():
        k = kho_trang_thai(p["ma"])
        ton, nay = dem(p["ma"])
        da_lam = len([v for v in ra_dir().glob(f"*/{p['ma']}_*.mp4") if not v.parent.name.startswith("_") and not v.name.endswith(".part.mp4")])
        out.append(dict(p, video_kho=k["so_video"], mo_ta=k["so_mo_ta"], da_lam=da_lam, ton=ton, lam_hom_nay=nay))
    _TQ.update(t=time.time(), v=out)
    return out


def xoa_san_pham(ma):
    """Bỏ hồ sơ sản phẩm (hồ sơ + kho cảnh đã nạp) vào Thùng rác — KHÔNG đụng video gốc, KHÔNG xoá video đã làm."""
    d = HUB / "san-pham" / ma
    if not d.exists() or not re.fullmatch(r"[a-z0-9-]+", ma):
        return {"ok": False, "loi": "Không có sản phẩm này"}
    c = cfg()
    dung_lam_qua = [k for k, v in (c.get("kho_qua") or {}).items() if v == ma]
    ps = ("Add-Type -AssemblyName Microsoft.VisualBasic; [Microsoft.VisualBasic.FileIO.FileSystem]::DeleteDirectory('"
          + str(d).replace("'", "''") + "','OnlyErrorDialogs','SendToRecycleBin')")
    r = subprocess.run(["powershell", "-NoProfile", "-Command", ps], capture_output=True, text=True)
    if d.exists():
        return {"ok": False, "loi": "Không xoá được: " + (r.stderr or "")[:150]}
    c.get("tu_dong", {}).get("san_pham", {}).pop(ma, None)
    for k in dung_lam_qua:
        c["kho_qua"].pop(k, None)
    luu_cfg(c); _TQ["t"] = 0
    return {"ok": True, "bo_canh_qua": dung_lam_qua}


_AUTH_TK = {}


def tai_khoan_ds(moi=False):
    """Mọi tài khoản: email/đăng nhập (claude auth status theo thư mục riêng) + hạn mức 5 giờ / 7 ngày CLI báo về."""
    sys.path.insert(0, str(CODE / "engine"))
    import ai
    st = ai.doc_trang_thai(); out = []
    for tk in ai.ds_tai_khoan():
        a = _AUTH_TK.get(tk["ma"])
        if moi or not a or time.time() - a["t"] > 300:
            try:
                r = subprocess.run([cfg()["duong_dan"]["claude"], "auth", "status", "--json"], capture_output=True, text=True,
                                   encoding="utf-8", timeout=40, env=ai.env_tk(tk))
                d = json.loads(r.stdout)
                a = {"t": time.time(), "dang_nhap": bool(d.get("loggedIn")), "email": d.get("email"), "goi": d.get("subscriptionType")}
            except Exception:
                a = {"t": time.time(), "dang_nhap": False, "email": None, "goi": None}
            _AUTH_TK[tk["ma"]] = a
            if a["dang_nhap"] and st.get(tk["ma"], {}).get("dang_nhap") is False:
                ai._ghi_trang_thai(tk["ma"], dang_nhap=True); st = ai.doc_trang_thai()   # đã đăng nhập lại → dùng được ngay
        x = st.get(tk["ma"], {})
        out.append({"ma": tk["ma"], "ten": tk["ten"], "dang_nhap": a["dang_nhap"], "email": a["email"], "goi": a["goi"],
                    "five_hour": x.get("five_hour"), "seven_day": x.get("seven_day"), "het_den": x.get("het_den"), "cap_nhat": x.get("cap_nhat"),
                    "bi_chan": bool(x.get("bi_chan"))})
    return out


def tai_khoan_dang_nhap(ma):
    sys.path.insert(0, str(CODE / "engine"))
    import ai
    tk = next((t for t in ai.ds_tai_khoan() if t["ma"] == ma), None)
    if not tk:
        return {"ok": False, "loi": "không có tài khoản"}
    subprocess.Popen(["cmd", "/k", cfg()["duong_dan"]["claude"], "/login"], cwd=str(HUB), env=ai.env_tk(tk),
                     creationflags=getattr(subprocess, "CREATE_NEW_CONSOLE", 0))
    _AUTH_TK.pop(ma, None)
    return {"ok": True}


_TK_LOCK = threading.Lock()


def _quen_trang_thai_tk(ma):
    """Xoá hạn mức/đăng nhập đã lưu của mã tài khoản (lich-su/tai-khoan.json) + cache email."""
    sys.path.insert(0, str(CODE / "engine"))
    import ai
    _AUTH_TK.pop(ma, None)
    with ai._lock:
        d = ai.doc_trang_thai()
        if d.pop(ma, None) is not None:
            ghi_json(ai.F_TK, d, indent=1)


def tai_khoan_them(ten):
    """Thêm tài khoản MỚI: luôn là thư mục đăng nhập trống (không dùng lại thư mục của tài khoản đã bỏ —
    trước đây bỏ tk4 rồi thêm lại sẽ ra tk4 cũ, vẫn còn phiên đăng nhập cũ → app nhận nhầm tài khoản cũ)."""
    with _TK_LOCK:
        c = cfg(); ds = c.setdefault("tai_khoan", [{"ma": "tk1", "ten": "Tài khoản 1", "thu_muc": None}])
        goc = HUB / "tai-khoan"
        n = 1
        while any(t["ma"] == f"tk{n}" for t in ds) or (goc / f"tk{n}").exists():
            n += 1
        ma = f"tk{n}"
        d = goc / ma; d.mkdir(parents=True, exist_ok=True)
        ds.append({"ma": ma, "ten": (ten or f"Tài khoản {n}").strip()[:40], "thu_muc": str(d)})
        luu_cfg(c)
    _quen_trang_thai_tk(ma)
    return {"ok": True, "ma": ma}


def tai_khoan_bo(ma):
    """Bỏ tài khoản khỏi hub: cất thư mục đăng nhập vào tai-khoan/_da-bo/ (không xoá, lấy lại được),
    quên hạn mức đã lưu, và nếu đang ghim dùng tài khoản này thì về Tự động."""
    with _TK_LOCK:
        c = cfg(); ds = c.get("tai_khoan") or []
        tk = next((t for t in ds if t["ma"] == ma), None)
        if not tk:
            return {"ok": False, "loi": "Không có tài khoản này"}
        if len(ds) <= 1:
            return {"ok": False, "loi": "Phải còn ít nhất 1 tài khoản"}
        c["tai_khoan"] = [t for t in ds if t["ma"] != ma]
        if c.get("tai_khoan_dung") == ma:
            c["tai_khoan_dung"] = "tu_dong"
        luu_cfg(c)
    goc = (HUB / "tai-khoan").resolve()
    tm = Path(tk["thu_muc"]).resolve() if tk.get("thu_muc") else None
    if tm and tm.parent == goc and tm.is_dir():          # chỉ cất thư mục hub tự tạo; ~/.claude của máy thì để yên
        cat = goc / "_da-bo" / f"{ma}-{time.strftime('%Y%m%d-%H%M%S')}"
        try:
            cat.parent.mkdir(parents=True, exist_ok=True); tm.rename(cat)
        except OSError:
            pass                                            # đang bị khoá (CLI đang chạy) → tài khoản mới vẫn lấy mã khác
    _quen_trang_thai_tk(ma)
    return {"ok": True}


def _doc_duoi(f, n, khoi=65536):
    """n dòng cuối của file text — chỉ đọc phần đuôi (lo.jsonl lớn dần theo thời gian)."""
    if n <= 0:
        return []
    with open(f, "rb") as fh:
        fh.seek(0, 2)
        con = fh.tell()
        buf = b""
        while con > 0 and buf.count(b"\n") <= n:
            doc = min(khoi, con)
            con -= doc
            fh.seek(con)
            buf = fh.read(doc) + buf
    dong = buf.decode("utf-8", errors="replace").splitlines()
    if con > 0 and dong:
        dong = dong[1:]                     # dòng đầu của đoạn đọc có thể bị cắt dở
    return dong[-n:]


def ds_lo(n=30):
    f = LS / "lo.jsonl"
    if not f.exists():
        return []
    out = []
    for l in _doc_duoi(f, n):
        try:
            out.append(json.loads(l))
        except Exception:
            pass
    return list(reversed(out))


def token_video(ma_viec):
    """Token đạo diễn + giám khảo dành riêng cho 1 video (biên kịch dùng chung không tính vào)."""
    f = LS / "token.csv"
    if not ma_viec or not f.exists():
        return None
    return _token_map(f).get(ma_viec) or None


_TOKEN_MAP = {"k": None, "d": {}}


def _token_map(f):
    """{mã việc: tổng token} — đọc token.csv một lần, nhớ theo (thời điểm sửa, cỡ file) để liệt kê nhiều video không đọc lại từng lần."""
    st = f.stat(); k = (st.st_mtime_ns, st.st_size)
    if _TOKEN_MAP["k"] != k:
        d = {}
        for x in csv.DictReader(open(f, encoding="utf-8-sig")):
            try:
                d[x.get("video")] = d.get(x.get("video"), 0) + sum(int(x.get(c) or 0) for c in ("vao", "vao_cache_tao", "vao_cache_doc", "ra"))
            except ValueError:
                pass
        _TOKEN_MAP["d"], _TOKEN_MAP["k"] = d, k
    return _TOKEN_MAP["d"]


def lam_lai(ds):
    """ds: [{file, gop_y}] → chạy nền 'làm lại theo góp ý' (gom theo sản phẩm, mỗi lần 1 sản phẩm)."""
    viec = []
    for x in ds:
        v = (ra_dir() / x.get("file", "")).resolve()
        if not v.is_relative_to(ra_dir().resolve()) or not v.exists() or v.suffix != ".mp4":
            continue
        fm = kem(v, ".json")
        meta = json.loads(fm.read_text(encoding="utf-8")) if fm.exists() else {}
        viec.append({"file": str(v), "gop_y": str(x.get("gop_y", ""))[:500], "meta": meta, "ma": meta.get("ma") or v.name.split("_")[0],
                     "gu": (meta.get("gu") or {}).get("id")})
    if not viec:
        return {"ok": False, "loi": "Không tìm thấy video cần làm lại"}
    ma, gu = viec[0]["ma"], viec[0]["gu"]; cung = [x for x in viec if x["ma"] == ma and x["gu"] == gu]     # 1 lô = 1 gói gu: làm lại đúng gu gốc của video
    if dang_chay(ma) or dieu_phoi.vi_tri_hang(ma):
        return {"ok": False, "loi": "Sản phẩm này đang có một lô chạy (hoặc đang chờ) — đợi xong rồi làm lại."}
    fj = LS / f"lam-lai-{ma}-{int(time.time())}.json"
    fj.write_text(json.dumps(cung, ensure_ascii=False), encoding="utf-8")
    r = dieu_phoi.yeu_cau(ma, len(cung), lam_lai_f=fj, gu=gu)        # hết chỗ theo sức máy → vào hàng chờ (r["cho"] = vị trí)
    if not r.get("ok"):
        return r
    con = len(viec) - len(cung)
    return dict(r, so=len(cung), con_lai=con)


def danh_gia_f():
    return LS / "danh-gia.json"


def doc_danh_gia():
    f = danh_gia_f()
    return json.loads(f.read_text(encoding="utf-8")) if f.exists() else {}


_CHO_DUYET = {"khoa": None, "so": 0}


def so_cho_duyet():
    """Số video trong kho chưa có đánh giá ✅/❌ (kể cả tự duyệt) — đúng nghĩa "chờ anh duyệt" ở tab Kho video.
    Nhớ đệm theo mtime từng thư mục ngày + file đánh giá: chỉ quét lại khi có video mới / đổi đánh giá. Lỗi đọc → None."""
    try:
        d = ra_dir()
        ngay = [x for x in d.iterdir() if x.is_dir() and not x.name.startswith("_")] if d.exists() else []
        f = danh_gia_f()
        khoa = (tuple(sorted((x.name, x.stat().st_mtime_ns) for x in ngay)), f.stat().st_mtime_ns if f.exists() else 0)
        if _CHO_DUYET["khoa"] != khoa:
            dg = doc_danh_gia()
            _CHO_DUYET["so"] = sum(1 for x in ngay for v in x.glob("*.mp4") if not v.name.endswith(".part.mp4") and v.name not in dg)
            _CHO_DUYET["khoa"] = khoa
        return _CHO_DUYET["so"]
    except Exception:
        return None


TAT_CA = "tat-ca"          # giá trị "Tất cả ngày" của ô chọn ngày trong Kho video


def _doc_trypost():
    f = LS / "trypost.json"
    return json.loads(f.read_text(encoding="utf-8")) if f.exists() else {}


def _doc_giu():
    """{id: {may, kenh, ...}} app đang giữ chỗ (chưa hết hạn) — để thẻ video hiện "Chờ đăng". Lỗi đọc = coi như không ai giữ."""
    try:
        from cong_trypost import ds_giu
        return ds_giu()
    except Exception:
        return {}


def _ds_ngay():
    d = ra_dir()
    return sorted([x.name for x in d.iterdir() if x.is_dir() and re.fullmatch(r"\d{4}-\d{2}-\d{2}", x.name)], reverse=True) if d.exists() else []


def ngay_dem():
    """[{ngay, so}] — số video (không tính .part) mỗi ngày, mới nhất trước; để UI chọn ngày mặc định chỉ cần 1 lần gọi."""
    d = ra_dir()
    return [{"ngay": n, "so": sum(1 for v in (d / n).glob("*.mp4") if not v.name.endswith(".part.mp4"))} for n in _ds_ngay()]


GIOI_HAN_MAC_DINH = 60


def video_ngay(ngay, gioi_han=None, offset=0):
    """Video của 1 ngày (YYYY-MM-DD) — hoặc ngay == "tat-ca": mọi ngày, mới nhất trước. Mỗi video mang sẵn ngày + đường dẫn riêng.
    gioi_han=None: trả hết (danh sách) như trước. Có gioi_han: trả {"ds": [...], "con_nua": bool} — "tat-ca" chỉ dựng đủ số video cần
    (dừng đọc các ngày cũ hơn) thay vì quét cả kho. trypost.json chỉ đọc một lần mỗi yêu cầu."""
    offset = max(0, int(offset or 0))
    if ngay == TAT_CA:
        dg = doc_danh_gia(); tp = _doc_trypost(); gi = _doc_giu()
        cap = None if gioi_han is None else offset + gioi_han + 1
        out = []
        for n in _ds_ngay():
            out += _video_mot_ngay(n, dg, tp, gi)
            if cap is not None and len(out) >= cap:
                break
    elif not re.fullmatch(r"\d{4}-\d{2}-\d{2}", ngay or ""):
        out = []
    else:
        out = _video_mot_ngay(ngay, doc_danh_gia(), _doc_trypost(), _doc_giu())
    if gioi_han is None:
        return out
    return {"ds": out[offset:offset + gioi_han], "con_nua": len(out) > offset + gioi_han}


def _video_mot_ngay(ngay, dg, tp, gi=None):
    d = ra_dir() / ngay
    if not d.exists():
        return []
    rows = {}
    for sheet in ("bang-ghi-ekip.csv", "bang-ghi-v2.csv", "bang-ghi.csv"):
        f = kem_ngay(d, sheet)
        if f.exists():
            for r in csv.DictReader(open(f, encoding="utf-8-sig")):
                rows.setdefault(r.get("file"), r)
    out = []
    for v in sorted((x for x in d.glob("*.mp4") if not x.name.endswith(".part.mp4")), key=lambda p: p.stat().st_mtime, reverse=True):
        r = rows.get(v.name, {})
        cap = kem(v, ".txt")
        parts = v.stem.split("_")
        bia = kem(v, ".jpg")
        dang = tp.get(v.stem, {})
        giu_v = (gi or {}).get(v.stem) if dang.get("trang_thai") not in ("da_dang", "da_hen") else None      # đã đăng / đã hẹn thì khỏi hiện "chờ đăng"
        out.append({"ngay": ngay, "dang": dang, "giu": {"may": giu_v.get("may"), "kenh": giu_v.get("kenh")} if giu_v else None, "file": v.name, "url": f"/file?p={ngay}/{v.name}", "bia": f"/file?p={ngay}/{bia.relative_to(d).as_posix()}" if bia.exists() else "", "san_pham": parts[0] if parts else "",
                    "goc": r.get("goc") or (parts[1] if len(parts) > 1 else ""), "gu": r.get("gu_dao_dien", ""),
                    "diem": r.get("diem_giam_khao", ""), "loi_gk": r.get("loi_giam_khao", ""), "y_tuong": r.get("y_tuong", ""),
                    "cong_thuc": r.get("cong_thuc", ""), "nhac": r.get("nhac", ""), "loi": r.get("loi", ""),
                    "caption": cap.read_text(encoding="utf-8") if cap.exists() else (r.get("caption", "") + "\n" + r.get("hashtag", "")).strip(),
                    "danh_gia": dg.get(v.name, {}), "luc": datetime.datetime.fromtimestamp(v.stat().st_mtime).strftime("%H:%M")})
        fm = kem(v, ".json")
        m = json.loads(fm.read_text(encoding="utf-8")) if fm.exists() else {}
        out[-1].update({"diem": out[-1]["diem"] or (m.get("diem") if m.get("diem") is not None else ""),
                        "thoi_luong": m.get("thoi_luong"), "ky_tu_giong": m.get("ky_tu_giong"), "dung_chung_giong": m.get("dung_chung_giong"),
                        "token": token_video(m.get("ma_viec")), "token_ct": m.get("token") if isinstance(m.get("token"), dict) else None,
                        "lam_lai_tu": Path(m["lam_lai_tu"]).name if m.get("lam_lai_tu") else "",
                        "duong_dan": f"{ngay}/{v.name}", "dang_bai": (m.get("kich_ban") or {}).get("dang") or m.get("dang") or ""})
    return out


def chay(sp, so, kho_them=None, giay=None, gu=None):
    """kho_them: danh sách mã kho phụ anh chọn ("Dùng thêm cảnh từ kho khác"); None = giữ lựa chọn đã nhớ (tự động dùng cái này).
    Lựa chọn được ghi vào hồ sơ sản phẩm (kho_them) — engine đọc từ đó, lần sau/tự động dùng lại.
    gu: id gói gu dựng cho lô này (None = gu mặc định); id lạ bị từ chối TRƯỚC khi ghi gì vào hồ sơ."""
    gu, loi_gu = dieu_phoi.kiem_gu(gu)
    if loi_gu:
        return {"ok": False, "loi": loi_gu}
    if dang_chay(sp) or dieu_phoi.vi_tri_hang(sp):          # chỉ chặn đúng sản phẩm này; sản phẩm khác chạy song song (hết chỗ → xếp hàng chờ)
        return {"ok": False, "loi": "Sản phẩm này đang có một lô chạy (hoặc đang chờ) — mỗi sản phẩm chỉ một lô một lúc."}
    if not co_khoa_giong():                  # kiểm TRƯỚC khi chạy: thiếu khoá giọng thì lô hỏng giữa chừng, phí hạn mức Claude
        return {"ok": False, "loi": "Chưa có khoá ElevenLabs (giọng đọc). Vào tab Cài đặt → mục \"Khoá ElevenLabs\" dán khoá rồi Lưu, sau đó chạy lại."}
    from tu_dong import san_sang
    if not san_sang(sp):
        return {"ok": False, "loi": "Sản phẩm chưa đủ hồ sơ (sự thật / quà tặng / kho cảnh) — vào tab Sản phẩm để bổ sung."}
    if giay is not None:                     # độ dài video anh chọn: nhớ vào hồ sơ sản phẩm (engine đọc sp["thoi_luong"], tự động dùng lại)
        gv, loi = kiem_thoi_luong(giay)
        if loi:
            return {"ok": False, "loi": loi}
        f = HUB / "san-pham" / sp / "san-pham.json"
        hs = json.loads(f.read_text(encoding="utf-8"))
        if hs.get("thoi_luong") != gv:
            hs["thoi_luong"] = gv
            f.write_text(json.dumps(hs, ensure_ascii=False, indent=1), encoding="utf-8")
    if kho_them is not None:
        sys.path.insert(0, str(CODE / "engine"))
        f = HUB / "san-pham" / sp / "san-pham.json"
        hs = json.loads(f.read_text(encoding="utf-8"))
        ok = [m for m in dict.fromkeys(kho_them) if isinstance(m, str) and m != sp and re.fullmatch(r"[a-z0-9-]+", m)
              and (HUB / "san-pham" / m / "canh.json").exists()]
        if hs.get("kho_them") != ok:
            hs["kho_them"] = ok
            f.write_text(json.dumps(hs, ensure_ascii=False, indent=1), encoding="utf-8")
    try:
        from tu_dong import huy_nghi
        huy_nghi(sp)                         # anh/ vòng tự động bắt đầu lô mới → bỏ giờ nghỉ sau DỪNG / lô lỗi của sản phẩm này
    except Exception:
        pass
    return dieu_phoi.yeu_cau(sp, so, gu=gu)         # {"ok": True} chạy ngay · {"ok": True, "cho": vị trí} hết chỗ theo sức máy → xếp hàng chờ


def luu_kho_them(ma, ds):
    if not re.fullmatch(r"[a-z0-9-]+", ma or "") or not (HUB / "san-pham" / ma / "san-pham.json").exists():
        return {"ok": False, "loi": "Không có sản phẩm này"}
    f = HUB / "san-pham" / ma / "san-pham.json"
    hs = json.loads(f.read_text(encoding="utf-8"))
    ok = [m for m in dict.fromkeys(ds) if isinstance(m, str) and m != ma and re.fullmatch(r"[a-z0-9-]+", m) and (HUB / "san-pham" / m / "canh.json").exists()]
    hs["kho_them"] = ok
    f.write_text(json.dumps(hs, ensure_ascii=False, indent=1), encoding="utf-8")
    return {"ok": True, "kho_them": ok}


def dung(ma=None):
    """ma: dừng đúng lô của sản phẩm đó (hoặc bỏ nó khỏi hàng chờ). Không mã: bỏ cả hàng chờ + dừng MỌI lô (như trước)."""
    try:                                       # TRƯỚC khi kill: vòng tự động không được bật lô mới ngay sau khi anh bấm DỪNG
        from tu_dong import khi_bam_dung
        khi_bam_dung(ma=ma)
    except Exception:
        pass
    return dieu_phoi.dung_mot(ma) if ma else dieu_phoi.dung_tat_ca()      # lô của phiên app trước (app đã khởi động lại) cũng dừng được (theo file khoá)


_KHOA_DG = KHOA_DANH_GIA                       # khoá dùng chung với tự duyệt (engine/duyet.py)


def danh_gia(body):
  with _KHOA_DG:                              # bấm ✅/❌ liên tiếp không làm mất đánh giá (lỗi rà soát #11)
    dg = doc_danh_gia()
    f = body["file"]
    cu = dg.get(f) or {}
    gy = (body.get("gop_y") or "").strip()
    kq = body.get("ket_qua")
    y_het = bool(cu) and cu.get("ket_qua") == kq and (cu.get("gop_y") or "") == gy       # bấm lại đúng đánh giá + góp ý cũ → không ghi trùng dòng sổ gu
    dg[f] = {"ket_qua": kq, "gop_y": gy, "luc": datetime.datetime.now().isoformat(timespec="minutes")}
    ghi_json(danh_gia_f(), dg, indent=1)
    if (gy or kq == "kem") and not y_het:      # góp ý → sổ gu: biên kịch, đạo diễn, giám khảo đều đọc. "Không ưng" (kem) luôn ghi, dù không có góp ý
        nhan = "ƯNG" if kq == "dat" else ("KHÔNG ƯNG (vẫn đăng, video yếu)" if kq == "kem" else "KHÔNG ƯNG")
        parts = f.split("_")
        hs = {}
        try:
            for jf in glob_kem(Path(cfg()["duong_dan"]["ra"]), f"{Path(f).stem}.json"):
                hs = json.loads(jf.read_text(encoding="utf-8")); break
        except Exception:
            hs = {}
        parts = [hs.get("ma") or parts[0], hs.get("goc") or (parts[1] if len(parts) > 1 else ""), hs.get("dao_dien") or (parts[2] if len(parts) > 2 else "")]
        chi_tiet = gy
        if kq == "kem":
            loi_gk = " ".join(str(body.get("loi_gk") or "").split())[:300]
            chi_tiet = "; ".join(x for x in (f"giám khảo chê: {loi_gk}" if loi_gk else "", f"Kid ghi: {gy}" if gy else "") if x) or "không ghi lý do"
        with open(LS / "so-gu.md", "a", encoding="utf-8") as fh:
            fh.write(f"- [{datetime.date.today():%d/%m}] Kid {nhan} ({parts[0]}, góc {parts[1] if len(parts) > 1 else ''}, "
                     f"đạo diễn {parts[2] if len(parts) > 2 else ''}): {chi_tiet}\n")
    return {"ok": True}


def mo_dang_nhap():
    c = cfg()
    subprocess.Popen(["cmd", "/k", c["duong_dan"]["claude"], "/login"], cwd=str(HUB),
                     creationflags=getattr(subprocess, "CREATE_NEW_CONSOLE", 0))
    _auth["t"] = 0
    return {"ok": True}


def _luong_tinh():
    import su_kien
    return {"n": luong.n_cuoi(su_kien._file()), "cho_duyet": so_cho_duyet(), "chay": bool(dang_chay()),
            "tt": truc_tiep.cap_nhat_toi_da()}          # cap_nhat lớn nhất của các việc trực tiếp còn sống (0 = không có): trình duyệt đổi số này → tải lại /api/truc-tiep


def _luong_bam():
    _CHO_DUYET["khoa"] = None      # watcher báo kho/đánh giá đổi → lần tính tới quét lại, khỏi tin mtime cũ


def _ra_an_toan():
    try:
        return ra_dir()
    except Exception:
        return None


PHAT = luong.Phat(_luong_tinh, _ra_an_toan(), LS, bam=_luong_bam)


class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def end_headers(self):
        # chỉ cho nhúng (iframe) từ chính app + TikTok Auto (config "nhung_tu"); trang lạ không nhúng được (chống clickjacking)
        try:
            ds = cfg().get("nhung_tu", NHUNG_MAC_DINH)
        except Exception:
            ds = NHUNG_MAC_DINH
        self.send_header("Content-Security-Policy", "frame-ancestors 'self' " + " ".join(ds))
        super().end_headers()

    def _cors_origin(self):
        """Origin của trình duyệt nếu nằm trong danh sách được phép (cùng danh sách nhúng khung "nhung_tu" của luồng /api/luong); không thì None."""
        origin = self.headers.get("Origin")
        try:
            ds = cfg().get("nhung_tu", NHUNG_MAC_DINH)
        except Exception:
            ds = NHUNG_MAC_DINH
        return origin if origin and origin in ds else None

    def _json(self, obj, code=200, cors=False):
        b = json.dumps(obj, ensure_ascii=False).encode("utf-8")
        self.send_response(code); self.send_header("Content-Type", "application/json; charset=utf-8")
        if cors and self._cors_origin():
            self.send_header("Access-Control-Allow-Origin", self._cors_origin()); self.send_header("Vary", "Origin")
        self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b)

    def _luong(self):
        origin = self.headers.get("Origin")
        try:
            ds = cfg().get("nhung_tu", NHUNG_MAC_DINH)
        except Exception:
            ds = NHUNG_MAC_DINH
        if not PHAT.vao():
            return self._json({"ok": False, "loi": "Quá nhiều kết nối"}, 503)
        try:
            self.send_response(200)
            self.send_header("Content-Type", "text/event-stream; charset=utf-8")
            self.send_header("Cache-Control", "no-cache")
            self.send_header("X-Accel-Buffering", "no")
            self.send_header("Connection", "close")
            if origin and origin in ds:        # CORS: chỉ origin của app (cùng danh sách nhúng khung)
                self.send_header("Access-Control-Allow-Origin", origin)
                self.send_header("Vary", "Origin")
            self.end_headers()
            self.close_connection = True
            ver, anh = PHAT.hien_tai()
            if anh is None:
                PHAT._tinh_va_phat(); ver, anh = PHAT.hien_tai()
            self.wfile.write(luong.khung_sse(anh or {})); self.wfile.flush()
            while True:
                ver, anh = PHAT.cho(ver, luong.PING_GIAY)
                self.wfile.write(luong.khung_sse(anh) if anh is not None else luong.PING); self.wfile.flush()
        except (BrokenPipeError, ConnectionResetError, ConnectionAbortedError, OSError):
            pass
        finally:
            PHAT.ra_khoi()

    def _body(self):
        n = int(self.headers.get("Content-Length") or 0)
        return json.loads(self.rfile.read(n) or b"{}")

    def _file(self, path):
        if not path.exists() or not path.is_file():
            self.send_error(404); return
        size = path.stat().st_size
        ctype = mimetypes.guess_type(str(path))[0] or "application/octet-stream"
        rng = self.headers.get("Range")
        a, b = 0, size - 1
        if rng:
            m = re.match(r"bytes=(\d*)-(\d*)", rng)
            if m:
                a = int(m.group(1) or 0); b = int(m.group(2)) if m.group(2) else size - 1
            self.send_response(206); self.send_header("Content-Range", f"bytes {a}-{b}/{size}")
        else:
            self.send_response(200)
        self.send_header("Content-Type", ctype + ("; charset=utf-8" if ctype.startswith("text") else ""))
        if ctype.startswith("text/html"):
            self.send_header("Cache-Control", "no-store")   # luôn tải giao diện mới nhất (khỏi phải Ctrl+F5)
        self.send_header("Accept-Ranges", "bytes"); self.send_header("Content-Length", str(b - a + 1)); self.end_headers()
        with open(path, "rb") as f:
            f.seek(a); left = b - a + 1
            try:
                while left > 0:
                    chunk = f.read(min(1 << 20, left))
                    if not chunk:
                        break
                    self.wfile.write(chunk); left -= len(chunk)
            except (ConnectionResetError, BrokenPipeError, ConnectionAbortedError):
                pass

    def do_GET(self):
        u = urlparse(self.path); q = parse_qs(u.query)
        if u.path in ("/health", "/api/health"):           # cho launcher TikTokAuto.exe giám sát
            cac = dieu_phoi.lo_dang_chay()
            gan = dieu_phoi.lo_gan_nhat()
            return self._json({"ok": True, "app": "xuong-video", "pid": os.getpid(), "cong": PORT,
                               "cong_trypost": cfg().get("trypost", {}).get("cong"), "bat_dau_app": BAT_DAU_APP,
                               "dang_chay_lo": bool(cac), "pid_lo": pid_lo(gan) if gan else pid_lo(),
                               "san_pham_lo": gan, "so_lo": len(cac), "cac_lo": [{"ma": r["ma"], "pid": r["pid"]} for r in cac]})
        if u.path in ("/", "/index.html"):
            return self._file(WEB / "index.html")
        if u.path.startswith("/web/"):
            p = (WEB / unquote(u.path[5:])).resolve()
            return self._file(p) if p.is_relative_to(WEB.resolve()) else self.send_error(403)
        if u.path == "/file":      # chỉ phục vụ file trong thư mục ra/
            p = (ra_dir() / unquote(q.get("p", [""])[0])).resolve()
            return self._file(p) if p.is_relative_to(ra_dir().resolve()) else self.send_error(403)
        if u.path == "/api/trang-thai":
            gan = dieu_phoi.lo_gan_nhat()                  # trường cũ (dang_chay / tien_do / nhat_ky / bat_dau) = lô bắt đầu gần nhất; chi tiết từng lô ở "cac_lo"
            lines = nhat_ky_lo(gan); c = cfg()
            nk = LS / "nhat-ky.txt"
            td = tien_do(lines, gan)
            ngoai = (not dang_chay()) and bool(lines) and not td["da_xong"] and not td["het_han_muc"] \
                and nk.exists() and time.time() - nk.stat().st_mtime < 240 and not any("DỪNG" in l for l in lines[-2:])
            cac_lo = dieu_phoi.tom_tat_cac_lo()
            return self._json({"prompt_moi": prompt_so_ban_moi(), "dang_chay": dang_chay() or ngoai, "chay_ngoai_app": ngoai,
                               "bat_dau": (RUN.get(gan) or {}).get("bat_dau") or next((x["bat_dau"] for x in cac_lo if x["ma"] == gan), None), "tien_do": td,
                               "cac_lo": cac_lo, "hang_cho": [dict(x, ten=dieu_phoi.ten_sp(x["ma"])) for x in dieu_phoi.hang_cho()], "suc_may": suc_may.suc_may(),
                               "nhat_ky": lines[-120:], "claude": c.get("claude", {}), **_nao_ai(), "san_pham": san_pham_ds(), "thoi_luong_mac_dinh": thoi_luong_mac_dinh(),
                               "token": token_hom_nay(), "cho_duyet": so_cho_duyet(),
                               "tai_khoan_dung": c.get("tai_khoan_dung", "tu_dong"), "tu_duyet": c.get("tu_duyet", {"bat": False, "dat_tu": 7, "bo_duoi": 0}), "tu_chuyen": c.get("tu_chuyen", True), "video_moi_giong": c["lo"]["video_moi_giong"],
                               "co_chu": (c.get("phu_de") or {}).get("co_chu", 1.0), "dung_lai": bool(c.get("dung_lai")), "dong_chu": c.get("dong_chu") or "", "muc_canh": (c.get("dao_dien") or {}).get("muc_canh") or "mac_dinh", "xin_them": (c.get("dao_dien") or {}).get("xin_them", True) is not False})
        if u.path == "/api/luong":             # SSE: đẩy tin tức thì cho trang Khu Tự Trị (xem luong.py)
            return self._luong()
        if u.path == "/api/truc-tiep":         # các việc engine đang làm NGAY BÂY GIỜ (chữ Claude đang viết, điểm giám khảo...): chỉ đọc, rẻ; CORS như /api/luong
            return self._json({"bay_gio": time.time(), "ds": truc_tiep.doc_tat_ca()}, cors=True)
        if u.path == "/api/su-kien":           # trang "Khu Tự Trị": sự kiện sản xuất mới + trạng thái hiện tại (chỉ đọc)
            sys.path.insert(0, str(CODE / "engine"))
            import su_kien
            try:
                sau = int(q.get("sau", ["0"])[0] or 0)
            except ValueError:
                sau = 0
            try:
                toi_da = max(1, min(1500, int(q.get("max", ["300"])[0] or 300)))
            except ValueError:
                toi_da = 300
            ma_sp, ten_sp = dieu_phoi.lo_gan_nhat(), None            # lô bắt đầu gần nhất (trường cũ); các lô đang chạy ở "cac_lo"
            lines = nhat_ky_lo(ma_sp); td = tien_do(lines, ma_sp); con_chay = bool(dang_chay())
            try:
                if ma_sp:
                    ten_sp = next((p.get("ten_ngan") or p.get("ten") for p in san_pham_ds() if p.get("ma") == ma_sp), None)
            except Exception:
                pass
            return self._json({"ok": True, "dang_chay": con_chay, "tien_do": td, "san_pham": {"ma": ma_sp, "ten": ten_sp or ma_sp},
                               "cac_lo": [{"ma": x["ma"], "ten": x["ten"], "so_video": x["so_video"], "tien_do": x["tien_do"], "dang_chay": x["dang_chay"]}
                                          for x in dieu_phoi.tom_tat_cac_lo() if x["dang_chay"]],
                               "su_kien": su_kien.doc(sau, toi_da), "bay_gio": time.time(),
                               "cho_duyet": so_cho_duyet()})
        if u.path == "/api/tai-khoan-ds":
            return self._json(tai_khoan_ds("moi" in parse_qs(u.query)))
        if u.path.startswith(("/api/gpt-", "/api/agy-")) and \
                (self.headers.get("Host") or "").lower() not in (f"127.0.0.1:{PORT}", f"localhost:{PORT}"):
            return self._json({"ok": False, "loi": "Yêu cầu không hợp lệ"}, 403)
        if u.path == "/api/gpt-ds":                     # tài khoản ChatGPT (Codex CLI): đăng nhập, gói, hạn mức 5 giờ/tuần, model gói cho dùng
            sys.path.insert(0, str(CODE / "engine")); import tk_gpt
            c = cfg(); g = c.get("gpt") or {}
            return self._json({"ds": tk_gpt.ds("moi" in q), "dung": c.get("tai_khoan_gpt_dung") or "tu_dong", "nao": c.get("ai_nao") or "claude",
                               "model": g.get("model") or "gpt-6.2-sol", "effort": g.get("effort") or "high"})
        if u.path == "/api/agy-cli":                    # Antigravity CLI (agy) cho ê-kíp làm video: có cài không + model Gemini + model đang chọn
            sys.path.insert(0, str(CODE / "engine"))
            import ai
            return self._json(dict(ai.agy_models(moi="moi" in (u.query or "")), model=ai.agy_model(), nao=ai.nao_ai()))
        if u.path == "/api/agy-ds":                     # các tài khoản Antigravity (agy): đăng nhập, hạn mức Gemini 5 giờ/tuần
            sys.path.insert(0, str(CODE / "engine")); import tk_agy
            c = cfg()
            return self._json({"ds": tk_agy.ds("moi" in q), "dung": c.get("tai_khoan_agy_dung") or "tu_dong",
                               "giam_khao": ((c.get("giam_khao") or {}).get("nao") if (c.get("giam_khao") or {}).get("nao") in ("tat", "claude", "gpt") else None)
                               or (c.get("giam_khao") or {}).get("tk") or "app",
                               "gk_model": ({"claude": (c.get("giam_khao") or {}).get("claude_model") or "sonnet"}.get((c.get("giam_khao") or {}).get("nao"))
                                            or (c.get("giam_khao") or {}).get("model") or "gemini-4-hydrogen-high")})
        if u.path in ("/api/agy-link", "/api/gpt-link"):   # link đăng nhập mà cửa sổ cmd đang hiện → app hiện để copy sang trình duyệt khác
            sys.path.insert(0, str(CODE / "engine"))
            import tk_agy, tk_gpt
            return self._json((tk_agy if u.path == "/api/agy-link" else tk_gpt).link_dang_nhap())
        if u.path == "/api/agy-tk":                     # Antigravity: tài khoản đang đăng nhập + hạn mức Gemini (chỉ đọc)
            sys.path.insert(0, str(CODE / "engine")); import hoc_canh
            return self._json(hoc_canh.trang_thai_agy_day_du(nho="moi" not in q))
        if u.path == "/api/tai-khoan":
            return self._json(auth(force="moi" in q))
        if u.path == "/api/ngay":
            if "dem" in q:                      # ?dem=1 → [{ngay, so}] (có số video từng ngày); mặc định vẫn là danh sách ngày như trước
                return self._json(ngay_dem())
            return self._json(_ds_ngay())
        if u.path == "/api/video":
            ngay = q.get("ngay", [datetime.date.today().isoformat()])[0]
            gh = None
            if "gioi_han" in q or "offset" in q or ngay == TAT_CA:       # có phân trang → {ds, con_nua}; "tat-ca" mặc định 60 video/lần
                try:
                    gh = max(1, min(500, int(q.get("gioi_han", [GIOI_HAN_MAC_DINH])[0])))
                except ValueError:
                    gh = GIOI_HAN_MAC_DINH
            try:
                off = max(0, int(q.get("offset", ["0"])[0]))
            except ValueError:
                off = 0
            return self._json(video_ngay(ngay, gh, off))
        if u.path.startswith("/api/lenh-gemini/"):
            return self._json({"lenh": lenh_gemini(u.path.split("/")[-1])})
        if u.path == "/api/hoc-canh-dang":                       # các sản phẩm đang học cảnh (cho danh sách sản phẩm)
            import hoc_canh
            return self._json({"dang_hoc": [{"ma": k, "cho": int(v.get("cho") or 0), "tong": v.get("tong") or 0, "xong": v.get("xong") or 0, "dang_dung": bool(v.get("dang_dung"))}
                                            for k, v in hoc_canh.tat_ca_job().items() if v.get("dang_chay")], "toi_da_sp": hoc_canh.doc_toi_da_sp(),
                                **({"agy_mo": bool(hoc_canh.trang_thai_agy().get("mo"))} if "agy" in q else {})})      # ?agy=1: kèm Antigravity đã mở chưa (nút "Học cảnh cho tất cả")
        if u.path.startswith("/api/hoc-canh/"):
            try:
                return self._json(hoc_canh_trang_thai(u.path.split("/")[-1]))
            except Exception as e:
                return self._json({"loi": str(e)[:200]})
        if u.path.startswith("/api/hoc-canh-khung/"):
            try:
                b = hoc_canh_khung(unquote(u.path.split("/")[-1]), q.get("v", [""])[0], q.get("t", ["0"])[0])
            except Exception:
                b = None
            if b is None:
                return self.send_error(404)
            self.send_response(200); self.send_header("Content-Type", "image/jpeg"); self.send_header("Content-Length", str(len(b)))
            self.send_header("Cache-Control", "private, max-age=86400"); self.end_headers(); self.wfile.write(b)
            return
        if u.path.startswith("/api/hoc-canh-ket-qua/"):
            try:
                return self._json(hoc_canh_ket_qua(u.path.split("/")[-1], gon=q.get("gon", ["0"])[0] == "1"))
            except Exception as e:
                return self._json({"ok": False, "loi": str(e)[:200]})
        if u.path.startswith("/api/kiem-dinh/"):
            return self._json(KD.get(u.path.split("/")[-1]) or {"dang_chay": False, "bao_cao": None})
        if u.path.startswith("/api/kho/"):
            return self._json(kho_trang_thai(u.path.split("/")[-1]))
        if u.path.startswith("/api/san-pham/"):
            f = HUB / "san-pham" / u.path.split("/")[-1] / "san-pham.json"
            return self._json(json.loads(f.read_text(encoding="utf-8")) if f.exists() else {})
        if u.path == "/api/thu-muc":        # trình chọn thư mục: CHỈ LIỆT KÊ (không ghi/xoá gì), chỉ nhận Host của chính app
            if (self.headers.get("Host") or "").lower() not in (f"127.0.0.1:{PORT}", f"localhost:{PORT}"):
                return self._json({"ok": False, "loi": "Yêu cầu không hợp lệ"}, 403)
            return self._json(anh_sp.liet_ke_thu_muc(q["p"][0] if "p" in q else None))
        if u.path == "/api/nhac":
            return self._json(nhac_trang_thai())
        if u.path == "/api/khoa-giong":
            return self._json(khoa_giong_trang_thai())
        if u.path == "/api/han-muc-giong":
            return self._json(han_muc_giong(q.get("moi", [""])[0] == "1"))
        if u.path == "/api/giong":
            return self._json(giong_trang_thai())
        if u.path == "/api/giong-mau":
            return self._json(giong_mau(q.get("id", [""])[0]))
        if u.path == "/api/giong-tai-khoan":
            return self._json(giong_tai_khoan())
        if u.path == "/api/hieu-qua":         # số liệu thật TikTok → AI (engine/hieu_qua.py)
            sys.path.insert(0, str(CODE / "engine"))
            try:
                from hieu_qua import bao_cao
                return self._json({"ok": True, **bao_cao(q.get("ma", [""])[0])})
            except Exception as e:
                return self._json({"ok": False, "loi": f"{type(e).__name__}: {e}"})
        if u.path == "/api/shop-sp":          # sản phẩm TikTok Shop (từ app TikTok Auto) để chọn khi thêm sản phẩm
            ds = anh_sp.ds_shop("moi" in q); theo = sp_theo_shop()
            return self._json({"ok": ds is not None, "ds": [{"id": x["id"], "tieu_de": x["tieu_de"], "ten_ngan": x["ten_ngan"], "gia": x["gia"], "ma": x["ma"],
                                                          "hub": [{"ma": m, "ten": t} for m, t in theo.get(x["id"], [])],
                                                          "anh": f"/api/shop-anh/{x['id']}?v={x['anh_v']}" if x["co_anh"] else None} for x in ds or []],
                               "loi": None if ds is not None else "Chưa kết nối được TikTok Auto (đang tắt?). Bật app rồi bấm Tải lại."})
        if u.path.startswith("/api/shop-anh/"):
            data, ext = anh_sp.anh_shop_bytes(u.path.split("/")[-1])
            if not data:
                return self._json({"ok": False, "loi": "chưa có ảnh"}, 404)
            self.send_response(200); self.send_header("Content-Type", mimetypes.guess_type("x" + ext)[0] or "image/jpeg")
            self.send_header("Cache-Control", "public, max-age=86400")
            self.send_header("Content-Length", str(len(data))); self.end_headers(); self.wfile.write(data); return
        if u.path.startswith("/api/anh-sp/"):
            f = anh_sp.lay_anh(u.path.split("/")[-1])
            if not f:
                return self._json({"ok": False, "loi": "chưa có ảnh"}, 404)
            b = f.read_bytes()
            self.send_response(200); self.send_header("Content-Type", mimetypes.guess_type(str(f))[0] or "image/jpeg")
            self.send_header("Cache-Control", "public, max-age=31536000, immutable" if "v" in q else "no-cache")
            self.send_header("Content-Length", str(len(b))); self.end_headers(); self.wfile.write(b); return
        if u.path == "/api/tong-quan":
            return self._json(tong_quan("moi" in parse_qs(u.query)))
        if u.path == "/api/lo":
            return self._json(ds_lo())
        if u.path == "/api/gu":                # gói gu để chọn khi bấm làm tay
            import gu as gu_goi
            return self._json({"mac_dinh": gu_goi.goi_mac_dinh(), "goi": gu_goi.ds_goi()})
        if u.path.startswith("/api/gu/"):      # trang Gu: chỉ nhận Host của chính app (có tải file xuống)
            if (self.headers.get("Host") or "").lower() not in (f"127.0.0.1:{PORT}", f"localhost:{PORT}"):
                return self._json({"ok": False, "loi": "Yêu cầu không hợp lệ"}, 403)
            import gu_goi as gg
            ma = (q.get("id") or [""])[0]
            if u.path == "/api/gu/ds":
                return self._json(gg.ds())
            if u.path == "/api/gu/kiem":
                return self._json(gg.kiem(ma))
            if u.path == "/api/gu/con-video":
                from cong_trypost import dem_video_gu
                return self._json({"ok": True, "so": dem_video_gu(ma)})
            if u.path == "/api/gu/xuat":
                z = gg.xuat_zip(ma) if re.fullmatch(r"[a-z0-9-]{1,40}", ma) else None
                if z is None:
                    return self._json({"ok": False, "loi": "Không có gói này"}, 404)
                self.send_response(200); self.send_header("Content-Type", "application/zip")
                self.send_header("Content-Disposition", f'attachment; filename="gu-{ma}.zip"')
                self.send_header("Content-Length", str(len(z))); self.end_headers(); self.wfile.write(z); return
        if u.path == "/api/tu-dong":
            from tu_dong import bao_cao
            return self._json(bao_cao())
        if u.path == "/api/trypost":
            t = cfg().get("trypost", {})
            return self._json({"cong": t.get("cong"), "dia_chi": f"http://127.0.0.1:{t.get('cong')}", "bat": bool(t.get("khoa"))})
        if u.path == "/api/o-dia":
            sys.path.insert(0, str(CODE / "engine"))
            from don_dep import dung_luong
            return self._json(dung_luong())
        if u.path == "/api/prompt":
            return self._json(prompt_ds())
        if u.path == "/api/prompt/mac-dinh":
            return self._json(prompt_mac_dinh(q.get("ten", [""])[0]))
        if u.path == "/api/prompt/cap-nhat":
            return self._json(prompt_cap_nhat(q.get("ten", [""])[0]))
        if u.path == "/api/prompt/ban-cu":
            return self._json(prompt_ban_cu(q.get("ten", [""])[0]))
        if u.path == "/api/so-gu":
            f = LS / "so-gu.md"; bh = LS / "bai-hoc.txt"
            return self._json({"so_gu": f.read_text(encoding="utf-8") if f.exists() else "",
                               "bai_hoc": bh.read_text(encoding="utf-8") if bh.exists() else "",
                               "bai_hoc_sp": bai_hoc_theo_sp(), "loi_may": loi_may_tom_tat()})
        self.send_error(404)

    def _hop_le(self):
        """Chỉ nhận lệnh từ chính giao diện app: đúng Host, đúng Origin (nếu có), gửi JSON (chặn trang web lạ — lỗi rà soát #17)."""
        host = (self.headers.get("Host") or "").lower()
        if host not in (f"127.0.0.1:{PORT}", f"localhost:{PORT}"):
            return False
        org = self.headers.get("Origin")
        if org and org.lower() not in (f"http://127.0.0.1:{PORT}", f"http://localhost:{PORT}"):
            return False
        return "application/json" in (self.headers.get("Content-Type") or "").lower()

    def do_POST(self):
        if not self._hop_le():
            return self._json({"ok": False, "loi": "Yêu cầu không hợp lệ"}, 403)
        u = urlparse(self.path)
        if u.path == "/api/gu/nhap" and int(self.headers.get("Content-Length") or 0) > 300 * 1024 * 1024:
            return self._json({"ok": False, "loi": "File quá lớn (giới hạn 200 MB sau khi giải nén)."}, 413)
        b = self._body()
        if u.path.startswith("/api/gu/"):      # quản lý gói gu (engine/gu_goi.py); dựng thử dùng lại /api/chay
            import gu_goi as gg
            vi = u.path[len("/api/gu/"):]
            if vi == "nhan-ban":
                return self._json(gg.nhan_ban(str(b.get("nguon", "")), str(b.get("id", "")), b.get("ten")))
            if vi == "mac-dinh":
                return self._json(gg.dat_mac_dinh(str(b.get("id", ""))))
            if vi == "xoa":
                return self._json(gg.xoa(str(b.get("id", ""))))
            if vi == "nhap":
                import base64, binascii
                try:
                    zb = base64.b64decode(b.get("zip") or "", validate=True)
                except (binascii.Error, ValueError):
                    return self._json({"ok": False, "loi": "File zip không đọc được."})
                return self._json(gg.nhap_zip(zb, b.get("che_do") or None, b.get("id_moi") or None))
        if u.path == "/api/chay":
            return self._json(chay(b["san_pham"], max(1, min(200, int(b.get("so_video", 4)))), b.get("kho_them") if isinstance(b.get("kho_them"), list) else None,
                                    b.get("giay") if "giay" in b else None, b.get("gu") or None))
        if u.path.startswith("/api/xoa-san-pham/"):
            return self._json(xoa_san_pham(u.path.split("/")[-1]))
        if u.path == "/api/lam-lai":
            return self._json(lam_lai(b.get("ds") or []))
        if u.path == "/api/kho-them":           # nhớ lựa chọn "Dùng thêm cảnh từ kho khác" cho 1 sản phẩm (tự động cũng dùng)
            return self._json(luu_kho_them(b.get("san_pham", ""), b.get("kho_them") or []))
        if u.path == "/api/tu-duyet":
            c = cfg(); td = c.setdefault("tu_duyet", {"bat": False, "dat_tu": 7, "bo_duoi": 0})
            for k in ("bat",):
                if k in b: td[k] = bool(b[k])
            if "tat_ca" in b:                    # duyệt hết không chấm: nhớ lúc bật để không dồn duyệt video cũ
                if bool(b["tat_ca"]) and not td.get("tat_ca"):
                    td["tat_ca_tu"] = time.time()
                td["tat_ca"] = bool(b["tat_ca"])
            for k in ("dat_tu", "bo_duoi"):
                if k in b: td[k] = max(0, min(10, float(b[k])))
            luu_cfg(c)
            n = 0
            if b.get("ap_dung") and td.get("bat"):
                sys.path.insert(0, str(CODE / "engine")); from duyet import tu_duyet
                n = tu_duyet(lambda *_: None)
            return self._json({"ok": True, "da_duyet": n, "tu_duyet": td})
        if u.path == "/api/dem-lai":
            (LS / "moc-dem.txt").write_text(datetime.datetime.now().isoformat(timespec="seconds"), encoding="utf-8")
            return self._json({"ok": True})
        if u.path == "/api/san-pham-moi":
            return self._json(tao_san_pham(b))
        if u.path == "/api/anh-khung":          # cắt thử 1 khung từ video trong thư mục kho (chưa lưu) → trả ảnh để xem
            kho = str(b.get("kho") or "").strip().strip('"')
            im = anh_sp.khung_xem_truoc(kho) if kho else None
            if not im:
                return self._json({"ok": False, "loi": "Không lấy được ảnh: thư mục chưa đúng hoặc chưa có video (.mp4/.mov)."})
            import base64
            return self._json({"ok": True, "data": "data:image/jpeg;base64," + base64.b64encode(im).decode()})
        if u.path.startswith("/api/anh-sp/"):
            ma = u.path.split("/")[-1]
            if not anh_sp.ma_hop_le(ma) or not (HUB / "san-pham" / ma / "san-pham.json").exists():
                return self._json({"ok": False, "loi": "Không có sản phẩm này"}, 404)
            if b.get("tu_shop"):
                f, err = anh_sp.dat_tu_shop(ma, str(b["tu_shop"]))
                if f:
                    sj = HUB / "san-pham" / ma / "san-pham.json"
                    sp = json.loads(sj.read_text(encoding="utf-8")); dat_shop_chinh(sp, str(b["tu_shop"]))
                    sj.write_text(json.dumps(sp, ensure_ascii=False, indent=1), encoding="utf-8")
            elif b.get("tu_video"):
                f = anh_sp.tao_tu_video(ma, ngau_nhien=True)
                err = None if f else "Không lấy được ảnh: chưa có thư mục kho hoặc chưa có video (.mp4/.mov) trong đó."
            else:
                f, err = anh_sp.luu_tai_len(ma, b.get("data", ""))
            _TQ["t"] = 0
            return self._json({"ok": True, "url": anh_sp.url_anh(ma)} if f else {"ok": False, "loi": err})
        if u.path.startswith("/api/doc-nhan/"):
            sys.path.insert(0, str(CODE / "engine"))
            try:
                from doc_nhan import doc
                return self._json(doc(u.path.split("/")[-1]))
            except Exception as e:
                return self._json({"loi": str(e)[:200]})
        if u.path.startswith("/api/hoc-canh/"):
            return self._json(hoc_canh_bat_dau(u.path.split("/")[-1], lai=bool(b.get("lai")), chi=b.get("chi")))
        if u.path == "/api/hoc-canh-dung":
            import hoc_canh; return self._json(hoc_canh.dung(str(b["ma"]) if b.get("ma") else None))      # có "ma" = dừng đúng sản phẩm đó; không có = dừng hết
        if u.path.startswith("/api/hoc-canh-quyen/"):
            return self._json(hoc_canh_quyen(u.path.split("/")[-1]))
        if u.path == "/api/agy-mo":
            import hoc_canh; return self._json(hoc_canh.mo_antigravity())
        if u.path == "/api/hoc-canh-model":
            import hoc_canh
            m = str(b.get("model", "")).strip()
            if m not in hoc_canh.MODELS:
                return self._json({"ok": False, "loi": "Model không hợp lệ."})
            c = cfg(); hc = c.setdefault("hoc_canh", {}); hc["model"] = m; hc.pop("muc", None)
            luu_cfg(c); return self._json({"ok": True})
        if u.path.startswith("/api/kiem-dinh/"):
            return self._json(kiem_dinh(u.path.split("/")[-1], bool(b.get("sua"))))
        if u.path.startswith("/api/chuan-bi-kho/"):
            return self._json(chuan_bi_kho(u.path.split("/")[-1]))
        if u.path == "/api/dung":
            return self._json(dung(b.get("san_pham") if isinstance(b.get("san_pham"), str) and b.get("san_pham") else None))      # không mã = dừng tất cả (tương thích)
        if u.path == "/api/danh-gia":
            return self._json(danh_gia(b))
        if u.path.startswith("/api/tai-khoan-dang-nhap/"):
            return self._json(tai_khoan_dang_nhap(u.path.split("/")[-1]))
        if u.path == "/api/tai-khoan-them":
            return self._json(tai_khoan_them(b.get("ten", "")))
        if u.path.startswith("/api/tai-khoan-bo/"):
            return self._json(tai_khoan_bo(u.path.split("/")[-1]))
        if u.path.startswith(("/api/agy-them", "/api/agy-bo/", "/api/agy-dang-nhap/", "/api/agy-kiem/", "/api/agy-cai-dat")):
            sys.path.insert(0, str(CODE / "engine")); import tk_agy
            p = u.path.split("/")[-1]
            if u.path.startswith("/api/agy-dang-nhap/"):
                return self._json(tk_agy.mo_dang_nhap(p))
            if u.path.startswith("/api/agy-kiem/"):
                try:
                    return self._json({"ok": True, "trang_thai": tk_agy.lam_moi(p)})
                except Exception as e:
                    return self._json({"ok": False, "loi": str(e)[:200]})
            with _TK_LOCK:
                c = cfg()
                if u.path == "/api/agy-them":
                    r = {"ok": True, "ma": tk_agy.them(c, b.get("ten", ""))}
                elif u.path.startswith("/api/agy-bo/"):
                    r = tk_agy.bo(c, p)
                else:
                    hop_le = {t["ma"] for t in tk_agy.ds_tk(c)} | {"tu_dong"}
                    tk_dung, gk = b.get("dung"), b.get("giam_khao")      # đừng đặt tên "dung": che hàm dung() → nút Dừng hỏng
                    if (tk_dung is not None and tk_dung not in hop_le) or (gk is not None and gk not in hop_le | {"app", "tat", "claude", "gpt"}):
                        return self._json({"ok": False, "loi": "Không có tài khoản này"})
                    if tk_dung is not None:
                        c["tai_khoan_agy_dung"] = tk_dung
                    if gk is not None:
                        g = dict(c.get("giam_khao") or {})
                        if gk in ("tat", "claude", "gpt"):
                            g["nao"] = gk
                        else:
                            g["nao"], g["tk"] = "gemini", gk
                        c["giam_khao"] = g
                    gm = str(b.get("gk_model") or "")[:60]
                    if gm:
                        g = dict(c.get("giam_khao") or {})
                        if g.get("nao") == "claude":
                            if gm not in ("sonnet", "opus"):
                                return self._json({"ok": False, "loi": "Model Claude không hợp lệ"})
                            g["claude_model"] = gm
                        else:
                            g["model"] = gm
                        c["giam_khao"] = g
                    r = {"ok": True}
                if r.get("ok"):
                    luu_cfg(c)
            return self._json(r)
        if u.path.startswith("/api/gpt-"):              # ChatGPT: thêm / bỏ / đăng nhập / kiểm hạn mức / chọn bộ não + model
            sys.path.insert(0, str(CODE / "engine")); import tk_gpt
            p = u.path.split("/")[-1]
            if u.path == "/api/gpt-them":
                with _TK_LOCK:
                    c = cfg(); ma = tk_gpt.them(c, b.get("ten", "")); luu_cfg(c)
                return self._json({"ok": True, "ma": ma})
            if u.path.startswith("/api/gpt-bo/"):
                with _TK_LOCK:
                    c = cfg(); r = tk_gpt.bo(c, p)
                    if r.get("ok"):
                        luu_cfg(c)
                return self._json(r)
            if u.path.startswith("/api/gpt-dang-nhap/"):
                return self._json(tk_gpt.mo_dang_nhap(p))
            if u.path.startswith("/api/gpt-kiem/"):
                try:
                    return self._json({"ok": True, "trang_thai": tk_gpt.lam_moi(p)})
                except Exception as e:
                    return self._json({"ok": False, "loi": str(e)[:200]})
            if u.path == "/api/gpt-cai-dat":
                c = cfg()
                if b.get("nao") in ("claude", "gpt", "agy"):
                    c["ai_nao"] = b["nao"]
                if b.get("agy_model"):
                    sys.path.insert(0, str(CODE / "engine"))
                    import ai
                    ds_m = [m["id"] for m in ai.agy_models().get("models") or []]
                    if b["agy_model"] not in ds_m:
                        return self._json({"ok": False, "loi": "Antigravity CLI không có model này"})
                    c.setdefault("agy", {})["model"] = b["agy_model"]
                if "dung" in b:
                    c["tai_khoan_gpt_dung"] = str(b["dung"])
                if b.get("model"):
                    c.setdefault("gpt", {})["model"] = str(b["model"])[:60]
                if b.get("effort") in ("low", "medium", "high", "xhigh", "max", "ultra"):
                    c.setdefault("gpt", {})["effort"] = b["effort"]
                luu_cfg(c); return self._json({"ok": True})
            return self._json({"ok": False, "loi": "không rõ lệnh"}, 404)
        if u.path.startswith("/api/tai-khoan-kiem/"):
            sys.path.insert(0, str(CODE / "engine"))
            import ai
            try:
                with _KIEM_LOCK:                 # không chạy 2 lần kiểm cùng lúc
                    return self._json({"ok": True, "trang_thai": ai.kiem_han_muc(u.path.split("/")[-1])})
            except Exception as e:
                return self._json({"ok": False, "loi": str(e)[:200]})
        if u.path == "/api/dang-nhap":
            return self._json(mo_dang_nhap())
        if u.path == "/api/nhac-nguon":
            return self._json(nhac_nguon_sua(b))
        if u.path == "/api/khoa-giong":
            return self._json(khoa_giong_luu(b.get("khoa")))
        if u.path == "/api/giong":
            return self._json(giong_luu(b))
        if u.path == "/api/nhac-tai":
            return self._json(nhac_tai_bat_dau())
        if u.path == "/api/mo-thu-muc":
            d = ra_dir() / b.get("ngay", "")
            subprocess.Popen(["explorer", str(d if d.exists() else ra_dir())]); return self._json({"ok": True})
        if u.path == "/api/cai-dat":
            c = cfg()
            if b.get("model") in ("opus", "sonnet"):
                c.setdefault("claude", {})["model"] = b["model"]
            if b.get("effort") in ("low", "medium", "high"):
                c.setdefault("claude", {})["effort"] = b["effort"]
            if "tai_khoan_dung" in b:
                c["tai_khoan_dung"] = str(b["tai_khoan_dung"])
            if "tu_chuyen" in b:
                c["tu_chuyen"] = bool(b["tu_chuyen"])
            if b.get("video_moi_giong") in (1, 2, 3):
                c["lo"]["video_moi_giong"] = b["video_moi_giong"]
            if "dung_lai" in b:
                c["dung_lai"] = bool(b["dung_lai"])
            if b.get("muc_canh") in ("it", "vua", "nhieu", "rat_nhieu", "mac_dinh"):   # 04/12 Kid: số cảnh cho đạo diễn chọn
                dd = c.setdefault("dao_dien", {})
                if b["muc_canh"] == "mac_dinh":
                    dd.pop("ung_vien_moi_cau", None); dd.pop("so_to", None); dd.pop("muc_canh", None)
                else:
                    sys.path.insert(0, str(CODE / "engine")); import dao_dien as _DD
                    dd["ung_vien_moi_cau"], dd["so_to"] = _DD.MUC_CANH[b["muc_canh"]]; dd["muc_canh"] = b["muc_canh"]
            if "xin_them" in b:                    # 04/12 Kid: đạo diễn được xin thêm cảnh (lục cả kho) — mặc định bật
                c.setdefault("dao_dien", {})["xin_them"] = bool(b["xin_them"])
            if "dong_chu" in b:                    # 01/12 Kid: chữ chuyển động GSAP — tuỳ chọn bật/tắt (mặc định tắt)
                c["dong_chu"] = b["dong_chu"] if b["dong_chu"] in ("gsap", "dan_xen") else ""   # dan_xen: khoảng nửa số video (02/12)
            if "co_chu" in b:
                try:
                    c.setdefault("phu_de", {})["co_chu"] = round(min(1.6, max(0.7, float(b["co_chu"]))), 2)
                except (TypeError, ValueError):
                    pass
            luu_cfg(c); return self._json({"ok": True})
        if u.path.startswith("/api/san-pham/"):
            ma = u.path.split("/")[-1]
            f = HUB / "san-pham" / ma / "san-pham.json"
            if not f.exists():
                return self._json({"ok": False, "loi": "không có sản phẩm"}, 404)
            sp = json.loads(f.read_text(encoding="utf-8"))
            if b.get("kho"):
                sp["kho_video"] = b["kho"].strip().strip('"')
            if "tron_mac_dinh" in b:
                sp["tron_mac_dinh"] = bool(b["tron_mac_dinh"])
            if "kho_v3" in b:                                               # "Phiếu kiểu mới (thử)": học + nạp kho bằng phiếu kiểu 3 (tắt = chạy như cũ)
                sp["kho_v3"] = bool(b["kho_v3"])
            if re.fullmatch(r"[0-9]{1,32}", str(b.get("shop_product_id") or "")):
                dat_shop_chinh(sp, str(b["shop_product_id"]))
            if re.fullmatch(r"[0-9]{1,32}", str(b.get("go_shop") or "")):             # bỏ 1 listing gắn nhầm
                con = [x for x in ds_shop_cua(sp) if x != str(b["go_shop"])]
                if con:
                    sp["shop_product_id"], sp["shop_product_ids"] = con[0], con[1:]
                else:
                    sp.pop("shop_product_id", None); sp.pop("shop_product_ids", None)
            if "ten_gio" in b:
                sp["ten_gio"] = str(b["ten_gio"]).strip().upper()[:30]   # tên sản phẩm trên giỏ hàng TikTok (app TikTok Auto dùng)
            if str(b.get("ten_ngan") or "").strip():                       # tên gọi ngắn AI đọc trong video (bắt buộc có trong lời)
                sp["ten_ngan"] = " ".join(str(b["ten_ngan"]).split())[:40]
            if "doc_la" in b:                                               # cách đọc tên cho giọng đọc: {chữ viết: cách đọc}; rỗng → bỏ khoá
                dl = doc_la_tu_text(b["doc_la"]) if isinstance(b["doc_la"], str) else {}
                if dl:
                    sp["doc_la"] = dl
                else:
                    sp.pop("doc_la", None)
            for k in ("qua_tang", "khong_duoc_noi", "su_that_duoc_noi"):
                if isinstance(b.get(k), list):
                    sp[k] = [x.strip() for x in b[k] if str(x).strip()]
            f.write_text(json.dumps(sp, ensure_ascii=False, indent=1), encoding="utf-8")
            return self._json({"ok": True})
        if u.path == "/api/tu-dong":
            c = cfg(); td = c.setdefault("tu_dong", {"bat": False, "kiem_moi_phut": 15, "san_pham": {}})
            if "bat" in b:
                td["bat"] = bool(b["bat"])
            if b.get("kiem_moi_phut"):
                td["kiem_moi_phut"] = max(5, int(b["kiem_moi_phut"]))
            for ma, v in (b.get("san_pham") or {}).items():
                td["san_pham"][ma] = {"bat": bool(v.get("bat", True)), "ton_toi_thieu": max(0, int(v.get("ton_toi_thieu", 10))),
                                      "toi_da_ngay": max(0, int(v.get("toi_da_ngay", 30))), "lo": max(1, min(50, int(v.get("lo", 10))))}
            luu_cfg(c); return self._json({"ok": True})
        if u.path == "/api/prompt":
            return self._json(prompt_luu(b.get("ten", ""), b.get("text")))
        if u.path == "/api/prompt/ap-dung":
            return self._json(prompt_hanh_dong(b.get("ten", ""), "ap-dung"))
        if u.path == "/api/prompt/giu-ban-cua-toi":
            return self._json(prompt_hanh_dong(b.get("ten", ""), "giu"))
        if u.path == "/api/prompt/khoi-phuc":
            return self._json(prompt_khoi_phuc(b.get("ten", "")))
        if u.path == "/api/prompt/xem-thu":
            return self._json(prompt_xem_thu(b.get("ten", ""), b.get("ma_sp", ""), b.get("text")))
        if u.path == "/api/so-gu":
            (LS / "so-gu.md").write_text(b.get("so_gu", ""), encoding="utf-8"); return self._json({"ok": True})
        self.send_error(404)


KIEM_HAN_MUC_GIAY = 7 * 60
_KIEM_LOCK = threading.Lock()


def _cua_so_dang_mo(x):
    """Tài khoản có cửa sổ 5 giờ ĐANG chạy (reset ở tương lai và đã dùng > 0) → đáng tự kiểm.
    Chưa biết / đã quá giờ reset / dùng 0% → bỏ qua (nút "Kiểm hạn mức" vẫn kiểm tay được)."""
    fh = x.get("five_hour") or {}
    try:
        return float(fh.get("reset") or 0) > time.time() and float(fh.get("pct") or 0) > 0
    except (TypeError, ValueError):
        return False


def _nao_ai():
    """AI đang làm video (Cài đặt → Tài khoản AI) cho trang Sản xuất: mã + mô tả model."""
    try:
        sys.path.insert(0, str(CODE / "engine"))
        import ai
        return {"nao": ai.nao_ai(), "nao_mo_ta": ai.mo_ta_nao()}
    except Exception:
        return {"nao": "claude", "nao_mo_ta": ""}


def _vong_kiem_han_muc():
    """Nền: mỗi ~7 phút kiểm hạn mức từng tài khoản. Trước hết đọc nhanh không tốn lượt (mọi lúc, cả khi đang làm video / đang dùng AI khác);
    tài khoản nào đọc nhanh không được mới dùng cách cũ (1 câu rất ngắn) — cách cũ bỏ qua khi lô đang chạy."""
    time.sleep(45)                                   # chờ app lên xong rồi mới kiểm lần đầu
    while True:
        con = []
        try:
            sys.path.insert(0, str(CODE / "engine"))
            import ai
            con = [tk for tk in ai.ds_tai_khoan() if not ai.doc_han_muc_nhanh(tk["ma"])]
        except Exception as e:
            print("Đọc nhanh hạn mức lỗi:", str(e)[:120])
        try:
            if con and not dang_chay() and _KIEM_LOCK.acquire(blocking=False):
                try:
                    sys.path.insert(0, str(CODE / "engine"))
                    import ai
                    st = ai.doc_trang_thai()
                    for tk in (con if ai.nao_ai() == "claude" else []):     # đang dùng ChatGPT/Antigravity → không tốn câu hỏi Claude
                        if dang_chay():
                            break
                        if not _cua_so_dang_mo(st.get(tk["ma"]) or {}):
                            continue                 # cửa sổ 5 giờ đã reset / chưa dùng: gọi lúc này = mở cửa sổ mới vô ích
                        try:
                            ai.kiem_han_muc(tk["ma"], nhanh=False)
                        except Exception as e:
                            print(f"[{datetime.datetime.now():%H:%M:%S}] Kiểm hạn mức {tk.get('ma')} lỗi: {str(e)[:120]}")
                finally:
                    _KIEM_LOCK.release()
        except Exception as e:
            try:
                print("Vòng kiểm hạn mức lỗi:", str(e)[:120])
            except Exception:
                pass
        time.sleep(KIEM_HAN_MUC_GIAY)


def main():
    """Tuỳ chọn: --khong-mo (không tự mở trình duyệt — dùng khi chạy dưới launcher), --log <file> (ghi nhật ký app ra file)."""
    from duong_dan import khoi_tao
    khoi_tao()                                   # thư mục dữ liệu trống → tạo từ mau/
    LS.mkdir(exist_ok=True)
    try:                                         # ghim bản gốc các "gu" người dùng đang dùng (cài mới / lần đầu sau nâng cấp) — để cập nhật app không tự đổi gu
        sys.path.insert(0, str(CODE / "engine")); import prompt_mau; prompt_mau.ghim_tat_ca()
    except Exception as e:
        print("Không ghim được bản gốc prompt:", e)
    try:                                         # lần trước tắt giữa lúc học cảnh → huỷ gọn cuộc trò chuyện Antigravity còn mở, dọn file tạm
        import hoc_canh; hoc_canh.khoi_phuc()
        hoc_canh.tu_hoc_tiep_nen(lambda ma, lai, chi: hoc_canh_bat_dau(ma, lai=bool(lai), chi=chi))     # đang học dở → tự học tiếp (chờ Antigravity mở)
        hoc_canh.don_chat_sot_nen(cach_s=0)      # dọn bù chat cũ của app còn sót trong Antigravity (nền; Antigravity đóng thì để lần sau)
    except Exception as e:
        print("Không khôi phục được trạng thái học cảnh:", e)
    if "--log" in sys.argv:
        i = sys.argv.index("--log")
        if i + 1 < len(sys.argv):
            f_log = LS / "app.log" if sys.argv[i + 1] == "auto" else Path(sys.argv[i + 1])
            f_log.parent.mkdir(parents=True, exist_ok=True)
            fh = open(f_log, "a", encoding="utf-8", buffering=1)
            sys.stdout = sys.stderr = fh
    import socket
    with socket.socket() as so:                  # app đã mở rồi → không chạy bản thứ hai
        if so.connect_ex(("127.0.0.1", PORT)) == 0:
            print(f"[{datetime.datetime.now():%Y-%m-%d %H:%M:%S}] Xưởng Video đã đang mở ở cổng {PORT} — không mở bản thứ hai.")
            if "--khong-mo" not in sys.argv:
                webbrowser.open(f"http://127.0.0.1:{PORT}")
            sys.exit(3)                          # mã 3 = đã có bản khác đang chạy (launcher: đừng khởi động lại liên tục)
    ThreadingHTTPServer.allow_reuse_address = False
    try:                                   # mở app là tự dọn file tạm cũ
        sys.path.insert(0, str(CODE / "engine"))
        from don_dep import don
        don()
    except Exception:
        pass
    try:                                   # gom json/jpg/txt/csv cũ trong ra/<ngày>/ vào _kem/ (bỏ qua khi đang có lô chạy)
        nk = LS / "nhat-ky.txt"
        lo_chay = dang_chay() or (nk.exists() and time.time() - nk.stat().st_mtime < 240)
        kq = don_kem_cu(ra_dir(), dang_chay=lo_chay)
        print(f"[kem] chuyển {kq['da_chuyen']} file vào _kem ({kq['ngay']} ngày, bỏ qua {kq['bo_qua']})" + (" — đang có lô chạy nên chưa làm" if lo_chay else ""))
    except Exception as e:
        print("Không gom được file kèm:", e)
    try:                                   # 02/12: xoá hội thoại agy do app tạo (agy giữ mọi lượt kèm ảnh/video → vài GB), luồng nền
        sys.path.insert(0, str(CODE / "engine"))
        import tk_agy
        tk_agy.don_dep_nen()
    except Exception as e:
        print("Không dọn được hội thoại agy:", e)
    srv = ThreadingHTTPServer(("127.0.0.1", PORT), H)
    try:
        PHAT.bat_dau()
    except Exception as e:
        print("Không bật được luồng tin tức thì:", e)
    try:                                   # tự động giữ kho video
        from tu_dong import bat_dau
        bat_dau(dang_chay, chay, dieu_phoi.ma_thoat,      # mã thoát lô vừa rồi của TỪNG sản phẩm: khác 0 = lô lỗi → sản phẩm đó nghỉ lùi dần
                cau={"so_dang_chay": lambda: len(dieu_phoi.lo_dang_chay()), "toi_da": lambda: suc_may.suc_may()["lo_toi_da"],
                     "nhat_ky": nhat_ky_lo, "so_cho": lambda: len(dieu_phoi.hang_cho())})
    except Exception as e:
        print("Không bật được tự động:", e)
    try:                                   # luồng nền: bật lô kế trong hàng chờ khi có chỗ (hàng chờ đọc lại từ file → khởi động lại app không mất)
        dieu_phoi.bat_dau_hang_cho()
    except Exception as e:
        print("Không bật được hàng chờ lô:", e)
    threading.Thread(target=_vong_kiem_han_muc, daemon=True, name="kiem-han-muc").start()
    try:                                   # cổng cho app TikTok Auto — cần X-Key, chỉ nghe loopback
        from cong_trypost import chay_nen
        if chay_nen():
            print(f"Cổng app TikTok Auto: 127.0.0.1:{cfg().get('trypost', {}).get('cong', 8766)}")
    except Exception as e:
        print("Không mở được cổng app TikTok Auto:", e)
    if "--khong-mo" not in sys.argv:
        threading.Timer(1.0, lambda: webbrowser.open(f"http://127.0.0.1:{PORT}")).start()
    print(f"[{datetime.datetime.now():%Y-%m-%d %H:%M:%S}] Xưởng Video đang chạy: http://127.0.0.1:{PORT}  (đóng cửa sổ này = tắt app)")
    try:
        srv.serve_forever()
    except KeyboardInterrupt:                # Ctrl+C / CTRL_BREAK → tắt êm; lô đang chạy (tiến trình riêng) vẫn làm tiếp
        pass
    finally:
        srv.server_close()


if __name__ == "__main__":
    main()
