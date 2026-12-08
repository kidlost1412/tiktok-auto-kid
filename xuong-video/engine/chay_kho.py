"""CHẠY KHÔ (Pha 1 tách gu): dựng lại vài video mẫu từ bảng dựng đã ghi, seed cố định, lịch sử chụp sẵn → bảng dựng, props Remotion,
lịch tiếng, lệnh ffmpeg phải GIỐNG TỪNG BYTE trước và sau khi chuyển gu ra gói. Không gọi AI, không render, không đụng dữ liệu thật.

  python engine\\chay_kho.py chup <thư mục mẫu> <_kem/*.json>[:gsap|:thuong][:claude|:agy] ...
      Chụp MỘT lần: chép lịch sử/hồ sơ/đề/config vào <mẫu>/data, rồi chạy thật (đạo diễn AI + dựng nền FFmpeg) trên một bản sao,
      ghi lại câu trả lời AI và các phép đo điểm ảnh (<mẫu>/ghi), cuối cùng phát lại để lấy bản vàng (<mẫu>/vang).
      Đuôi :gsap/:thuong (mặc định gsap) và :claude/:agy (mặc định AI đang chọn) để phủ cả hai kiểu chữ, cả hai đề đạo diễn.
  python engine\\chay_kho.py chay <thư mục mẫu> [--vang]
      Phát lại từ bản ghi, so với <mẫu>/vang. Khác → in chỗ khác, mã thoát 1. --vang: ghi đè bản vàng (chỉ khi cố ý đổi đầu ra).
"""
import datetime, hashlib, json, os, random, shutil, subprocess, sys, tempfile, types
from pathlib import Path

ENGINE = Path(__file__).resolve().parent
NGAY = "2026-12-08"                      # ngày đóng băng của bộ mẫu (độ "mệt" cảnh, chữ ký công thức trong ngày)
BO_LICH_SU = ("*.log", "*.lock", "*.bak*", "nhat-ky.txt", "su-kien.jsonl", "token.csv", "truc-tiep", "lo", "khe-dung", "_giam-khao",
              "trypost*.json", "tai-khoan*.json", "danh-gia.json", "giong.csv", "so-lieu.csv", "hang-cho-lo.json", "tu-dong-nghi.json")
MEDIA = (".mp4", ".mov", ".wav", ".m4a", ".mp3", ".png", ".jpg")


# ---------------------------------------------------------------- chụp bộ mẫu
def chup(mau, kems):
    sys.path.insert(0, str(ENGINE))
    from duong_dan import DATA as THAT
    import ai
    mau = Path(mau)
    if (mau / "data").exists():
        sys.exit(f"{mau / 'data'} đã có — xoá thư mục mẫu cũ trước khi chụp lại")
    d = mau / "data"
    shutil.copytree(THAT / "lich-su", d / "lich-su", ignore=shutil.ignore_patterns(*BO_LICH_SU))
    shutil.copytree(THAT / "prompt", d / "prompt", ignore=shutil.ignore_patterns("_cu"))
    if (THAT / "ho-so").is_dir():
        shutil.copytree(THAT / "ho-so", d / "ho-so")
    for f in ("config.json", "cache-do-net.json", "cache-chu-la.json"):
        if (THAT / f).exists():
            shutil.copy2(THAT / f, d / f)
    noi = {"tai-nguyen": str(THAT / "tai-nguyen")}          # thư mục to (ảnh khung, nhạc, tiếng) → nối thẳng, chỉ đọc
    for sp in (THAT / "san-pham").iterdir():
        if not sp.is_dir():
            continue
        (d / "san-pham" / sp.name).mkdir(parents=True)
        for f in sp.iterdir():
            if f.is_file() and f.suffix in (".json", ".md") and ".bak" not in f.name:
                shutil.copy2(f, d / "san-pham" / sp.name / f.name)
            elif f.is_dir():
                noi[f"san-pham/{sp.name}/{f.name}"] = str(f)
    ds = []
    (mau / "giong").mkdir(parents=True)
    for x in kems:
        f, dc, nao = x, "", ai.nao_ai()
        while f.rpartition(":")[2] in ("gsap", "thuong", "claude", "agy", "gpt"):
            f, _, duoi = f.rpartition(":")
            dc, nao = (duoi, nao) if duoi in ("gsap", "thuong") else (dc, duoi)
        k = json.loads(Path(f).read_text(encoding="utf-8"))
        v = json.loads(Path(k["giong_file"]).read_text(encoding="utf-8"))
        a = Path(v["audio"]); shutil.copy2(a, mau / "giong" / a.name)
        v["audio"] = f"<MAU>/giong/{a.name}"
        ten = Path(f).stem
        (mau / "giong" / f"{ten}.json").write_text(json.dumps(v, ensure_ascii=False, indent=1), encoding="utf-8")
        ds.append({"ten": ten, "ma": k["ma"], "gu": k["dao_dien"], "khung": k.get("khung_dung") or "the_do_hoa",
                   "dong_chu": "tat" if dc == "thuong" else "gsap", "ai": nao, "kich_ban": k["kich_ban"]})
    import chu_theo_loi as CTL
    bang = sorted(CTL.BANG_MAU)
    for i, v in enumerate(ds):
        v["bang"] = bang[i % len(bang)]
    (mau / "mau.json").write_text(json.dumps({"ngay": NGAY, "ai": ai.nao_ai(), "noi": noi, "video": ds}, ensure_ascii=False, indent=1),
                                  encoding="utf-8")
    print(f"đã chụp dữ liệu: {len(ds)} video → chạy thật để ghi câu trả lời AI + phép đo…")
    _con(mau, "ghi", mau / "_chup", that=THAT)
    print("phát lại để lấy bản vàng…")
    _con(mau, "doc", mau / "vang")
    khac = so(mau / "_chup", mau / "vang")
    print("✓ phát lại khớp lần chạy thật" if not khac else "⚠ phát lại KHÁC lần chạy thật (bản ghi thiếu một phép đo):\n" + "\n".join(khac))


# ---------------------------------------------------------------- chạy (tiến trình con với XUONG_DATA = bản sao tạm)
def _con(mau, che_do, ra, that=None):
    mau = Path(mau).resolve()
    tam = Path(tempfile.mkdtemp(prefix="chay-kho-"))
    try:
        shutil.copytree(mau / "data", tam / "data")
        import _winapi
        for rel, dich in json.loads((mau / "mau.json").read_text(encoding="utf-8"))["noi"].items():
            (tam / "data" / rel).parent.mkdir(parents=True, exist_ok=True)
            _winapi.CreateJunction(dich, str(tam / "data" / rel))
        env = {k: v for k, v in os.environ.items() if k not in ("XUONG_AI", "XUONG_AGY_MODEL", "XUONG_DONG_CHU", "XUONG_REMOTION")}
        env.update(XUONG_DATA=str(tam / "data"), PYTHONUTF8="1", PYTHONHASHSEED="0")
        cmd = [sys.executable, str(Path(__file__).resolve()), "_lam", str(mau), che_do, str(Path(ra).resolve()), str(tam)] + ([str(that)] if that else [])
        r = subprocess.run(cmd, env=env)
        if r.returncode:
            sys.exit(f"chạy {che_do} lỗi (mã {r.returncode})")
    finally:
        for p in sorted(tam.rglob("*"), key=lambda p: -len(p.parts)):     # gỡ nối thư mục TRƯỚC khi xoá, không xoá xuyên vào dữ liệu thật
            if p.is_dir() and _la_noi(p):
                os.rmdir(p)
        shutil.rmtree(tam, ignore_errors=True)


def _la_noi(p):
    try:
        os.readlink(p); return True
    except OSError:
        return False


def chay(mau, vang=False):
    mau = Path(mau)
    ra = mau / "vang" if vang else Path(tempfile.mkdtemp(prefix="chay-kho-ra-"))
    _con(mau, "doc", ra)
    if vang:
        print(f"đã ghi bản vàng: {ra}"); return 0
    khac = so(ra, mau / "vang")
    print("✓ giống từng byte với bản vàng" if not khac else "✗ KHÁC bản vàng:\n" + "\n".join(khac) + f"\n(đầu ra lần này: {ra})")
    if not khac:
        shutil.rmtree(ra, ignore_errors=True)
    return 1 if khac else 0


def so(a, b):
    """Liệt kê file/khoá khác nhau giữa hai thư mục đầu ra."""
    out = []
    for f in sorted({p.name for p in Path(a).glob("*.json")} | {p.name for p in Path(b).glob("*.json")}):
        x, y = Path(a) / f, Path(b) / f
        if not x.exists() or not y.exists():
            out.append(f"  {f}: thiếu ở {'đầu ra' if not x.exists() else 'bản vàng'}"); continue
        if x.read_bytes() == y.read_bytes():
            continue
        jx, jy = json.loads(x.read_text(encoding="utf-8")), json.loads(y.read_text(encoding="utf-8"))
        out.append(f"  {f}: khác ở " + ", ".join(k for k in sorted(set(jx) | set(jy)) if jx.get(k) != jy.get(k)))
    return out


# ---------------------------------------------------------------- phần chạy trong tiến trình con
class BanGhi:
    """Ghi (chạy thật) hoặc phát lại (đọc) kết quả của những hàm gọi AI / đo điểm ảnh. Khoá = tên hàm + đối số đã chuẩn hoá
    (+ dấu các lệnh ffmpeg đã chạy của video khi hàm đo file dựng ra). Phát lại mà thiếu khoá → đầu ra đã khác, báo ngay."""

    def __init__(self, f, ghi, chuan, bo_chuan):
        self.f, self.ghi, self.chuan, self.bo_chuan = Path(f), ghi, chuan, bo_chuan
        self.d = {} if ghi else json.loads(self.f.read_text(encoding="utf-8"))
        self.lenh, self.de = [], []

    def khoa(self, ten, *a, nen=False):
        s = json.dumps(self.chuan([ten, a, self.lenh if nen else None]), ensure_ascii=False, sort_keys=True, default=str)
        return ten + ":" + hashlib.sha1(s.encode()).hexdigest()[:16]

    def boc(self, ten, ham, nen=False, doi_so=lambda *a, **k: (a, k)):
        def w(*a, **k):
            kh = self.khoa(ten, doi_so(*a, **k), nen=nen)
            if self.ghi:
                r = ham(*a, **k)
                self.d[kh] = self.chuan(r)
                return r
            if kh not in self.d:
                raise KeyError(f"không có bản ghi cho {ten} (đầu vào đã khác lúc chụp)")
            return self.bo_chuan(self.d[kh])
        return w

    def luu(self):
        if self.ghi:
            self.f.parent.mkdir(parents=True, exist_ok=True)
            self.f.write_text(json.dumps(self.d, ensure_ascii=False, indent=1, sort_keys=True), encoding="utf-8")


def _lam(mau, che_do, ra, tam, that=None):
    mau, ra, tam = Path(mau), Path(ra), Path(tam)
    man = json.loads((mau / "mau.json").read_text(encoding="utf-8"))
    os.environ["XUONG_AI"] = man["ai"]
    sys.path.insert(0, str(ENGINE))
    data = tam / "data"
    thay = [(str(data), "<DATA>"), (str(mau), "<MAU>"), (str(tam), "<TAM>")]

    def chuan(o):
        if isinstance(o, dict):
            return {str(k): chuan(v) for k, v in o.items() if k not in ("ms", "ms_dac_trung")}     # thời gian đo (loc_v3), không tất định
        if isinstance(o, (list, tuple, set)):
            return [chuan(v) for v in (sorted(o, key=str) if isinstance(o, set) else o)]
        if isinstance(o, Path):
            o = str(o)
        if isinstance(o, str):
            for a, b in thay:
                o = o.replace(a, b).replace(a.replace("\\", "/"), b)
            return o
        if hasattr(o, "item") and not isinstance(o, (int, float, bool)):     # số numpy
            o = o.item()
        return o if o is None or isinstance(o, (int, float, bool)) else str(o)

    def bo_chuan(o):
        if isinstance(o, dict):
            return {k: bo_chuan(v) for k, v in o.items()}
        if isinstance(o, list):
            return [bo_chuan(v) for v in o]
        if isinstance(o, str):
            for a, b in thay:
                o = o.replace(b, a)
        return o

    import ai, tk_agy, tk_gpt
    if that:                                   # chụp: tài khoản AI + sổ token vẫn là của máy thật (không chép thông tin đăng nhập ra ngoài)
        that = Path(that)
        ai.HUB, ai.F_TK, tk_agy.HUB, tk_gpt.HUB = that, that / "lich-su" / "tai-khoan.json", that, that
    import dao_dien, dung, dung_remotion, tim_mat, do_nen, hook_sau_nguoi, chuyen_canh_manh, sfx, ekip
    from sanxuat import music_pick

    class _Ngay(datetime.date):
        @classmethod
        def today(cls):
            return datetime.date.fromisoformat(man["ngay"])
    dao_dien.datetime = types.SimpleNamespace(date=_Ngay, datetime=datetime.datetime, timedelta=datetime.timedelta)

    ghi = che_do == "ghi"
    bg = BanGhi(mau / "ghi" / "ghi.json", ghi, chuan, bo_chuan)

    class _SP:                                 # thay `subprocess` trong module dựng: ghi lại lệnh ffmpeg; phát lại thì không chạy, chỉ tạo file đầu ra rỗng
        def __getattr__(self, n):
            return getattr(subprocess, n)

        def run(self, cmd, *a, **k):
            if not cmd or Path(str(cmd[0])).stem not in ("ffmpeg", "ffprobe"):
                return subprocess.run(cmd, *a, **k)
            if Path(str(cmd[0])).stem == "ffprobe":
                out = bg.boc("ffprobe", lambda c: subprocess.run(c, capture_output=True, text=True).stdout, nen=True)(cmd)
                return subprocess.CompletedProcess(cmd, 0, stdout=out, stderr="")
            bg.lenh.append(chuan(cmd))
            if ghi:
                return subprocess.run(cmd, *a, **k)
            _cham(cmd)
            return subprocess.CompletedProcess(cmd, 0, stdout="", stderr="")

    def _cham(args):                           # phát lại: file dựng ra phải "có mặt" để các nhánh kiểm tồn tại đi đúng đường cũ
        for x in args:
            p = Path(str(x))
            if p.suffix.lower() in MEDIA and str(tam) in str(p) and not p.exists():
                p.parent.mkdir(parents=True, exist_ok=True); p.touch()

    dung.subprocess = dung_remotion.subprocess = _SP()
    ap0 = chuyen_canh_manh.ap

    def ap(src, dst, ch, *a, **k):
        bg.lenh.append(chuan(["ccm.ap", src, dst, ch]))
        return ap0(src, dst, ch, *a, **k) if ghi else _cham([dst])
    chuyen_canh_manh.ap = ap
    goi = bg.boc("goi", dao_dien.goi, doi_so=lambda vai, p, anh=None, model=None, **k: (vai, p, model))
    dao_dien.goi = lambda vai, p, *a, **k: (bg.de.append(chuan(p)), goi(vai, p, *a, **k))[1]
    dao_dien.to_ung_vien = bg.boc("to_ung_vien", dao_dien.to_ung_vien)
    tim_mat.tam_mat = bg.boc("tam_mat", tim_mat.tam_mat, nen=True)
    dung._zoomin_xau = bg.boc("zoomin_xau", dung._zoomin_xau, nen=True)
    gan0, do0 = do_nen.gan_nen, bg.boc("do_sang", do_nen.do_sang, nen=True)
    do_nen.gan_nen = lambda *a, **k: gan0(*a, do=do0, **k)
    hsn0 = hook_sau_nguoi.chay
    hsn = bg.boc("hook_sau_nguoi", lambda base, wd, hook: (hsn0(base, wd, hook), dict(hook))[1], nen=True, doi_so=lambda base, wd, hook: (base, hook))

    def hook_sau(base, wd, hook):              # hàm gốc sửa thẳng dict hook (thêm "nguoi"/"top") → phát lại cũng sửa đúng như thế
        moi = hsn(base, wd, hook)
        hook.clear(); hook.update(moi)
    hook_sau_nguoi.chay = hook_sau

    ra.mkdir(parents=True, exist_ok=True)
    for v in man["video"]:
        bg.lenh, bg.de = [], []
        random.seed(0)                         # dung.pick dùng random toàn cục
        sfx._LECH.clear()                      # đo lệch kênh nhớ trong bộ nhớ → không để video trước đổi lệnh của video sau
        os.environ["XUONG_DONG_CHU"], os.environ["XUONG_AI"] = v["dong_chu"], v["ai"]
        voice = bo_chuan(json.loads((mau / "giong" / f"{v['ten']}.json").read_text(encoding="utf-8")))
        sc = {k: x for k, x in v["kich_ban"].items() if x is not None}
        sp, shots, chung, qua = ekip.nap_kho(v["ma"], lambda m: None)
        sig = data / "lich-su" / f"chu-ky-{man['ngay']}.txt"
        used = set(sig.read_text(encoding="utf-8").split()) if sig.exists() else set()
        work = tam / "work" / v["ten"]; work.mkdir(parents=True, exist_ok=True)
        t = {"sc": sc, "voice": voice, "gu": v["gu"], "khung": v["khung"], "bang": v["bang"], "rng": random.Random(f"chay-kho-{v['ten']}")}
        edl, sents, total = dao_dien.dao_dien(v["ma"], sp, voice, sc, shots, v["gu"], work, t["rng"], "", tranh=[], qua=qua, chung=chung,
                                              anh_em=None, used_sigs=used, khung=v["khung"])
        segs, sua = dao_dien.segs_tu_bang(edl, sents, total, shots + [x for ds in qua.values() for x in ds] + chung)
        ekip.lap_ke_hoach(t, edl, segs, sp, used)
        music = music_pick(t["st"].get("nhac"), t["rng"])
        if not ekip.co_nhac_nen(t["st"].get("khung_dung"), t["rng"]):
            music = None
        job, info = dung_remotion.chuan_bi(t["plan"], voice, shots, sp["kho_video"], work / "dung", music)
        sfx.subprocess = _SP()                 # tron_am: chỉ lấy lệnh trộn (không cần âm thanh thật)
        ghi0 = ghi
        try:
            ghi = False
            sfx.tron_am(job["base"], job["sfx"], work / "am.m4a", job["total"])
        finally:
            ghi, sfx.subprocess = ghi0, subprocess
        props = json.loads(Path(job["props"]).read_text(encoding="utf-8"))
        kq = {"de_dao_dien": bg.de, "edl": edl, "sua": sua, "plan": t["plan"], "nhac": music, "info": info,
              "props": props, "sfx": job["sfx"], "punch": job["punch"], "lenh": bg.lenh}
        (ra / f"{v['ten']}.json").write_text(json.dumps(chuan(kq), ensure_ascii=False, indent=1, sort_keys=True), encoding="utf-8")
        print(f"  {v['ten']}: {len(segs)} cảnh, {len(job['sfx'])} tiếng, {len(bg.lenh)} lệnh")
    bg.luu()


if __name__ == "__main__":
    a = sys.argv[1:]
    if a[:1] == ["chup"] and len(a) >= 3:
        chup(a[1], a[2:])
    elif a[:1] == ["chay"] and len(a) >= 2:
        sys.exit(chay(a[1], "--vang" in a))
    elif a[:1] == ["_lam"]:
        _lam(*a[1:])
    else:
        print(__doc__); sys.exit(2)
