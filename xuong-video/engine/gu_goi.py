"""QUẢN LÝ GÓI GU (tách gu pha 3a): kiểm, nhân bản, xuất/nhập zip, đặt mặc định, cất gói cũ.
Quy tắc chung: không bao giờ xoá cứng hay ghi đè âm thầm — gói bị thay/xoá được dời vào <DATA>/gu/_cu/<id>-<giờ>.
Mọi hàm trả dict {"ok": True/False, "loi": "..."} (lỗi tiếng Việt, hiện thẳng cho người dùng)."""
import io, json, re, shutil, tempfile, time, zipfile
from pathlib import Path, PurePosixPath

import jsonschema

import gu

HUONG_DAN = "HUONG-DAN-SUA-GU.md"
DUOI_CHO_PHEP = {".json", ".md", ".otf", ".ttf", ".woff2", ".wav", ".mp3", ".m4a", ".png"}   # nghiên cứu §8.1
PROMPT, THAM_KHAO = "PROMPT-LAM-GU.md", "_mac-dinh"         # kèm trong zip xuất để đưa AI làm gu; nhập thì bỏ
IM_LANG = {".gitattributes", ".gitignore", HUONG_DAN, PROMPT}   # bỏ qua không báo (máy tự kèm bản của mình)
TOI_DA_BYTE, TOI_DA_FILE = 200 * 1024 * 1024, 2000
MA_ID = re.compile(r"^[a-z0-9][a-z0-9-]{0,39}$")


def _loi(m, **kw):
    return {"ok": False, "loi": m, **kw}


def _dich(id_goi):
    return gu.kho_goi() / id_goi


def _co(id_goi):
    """Gói đã có (trong DATA, hoặc là gói khởi đầu của app)."""
    return id_goi == gu.KHOI_DAU or (_dich(id_goi) / "goi.json").is_file()


def _cat_vao_cu(thu_muc, id_goi):
    """Dời cả thư mục sang <DATA>/gu/_cu/<id>-<giờ>; trả đường dẫn mới."""
    cu = gu.kho_goi() / "_cu"
    cu.mkdir(parents=True, exist_ok=True)
    dich, n = cu / f"{id_goi}-{time.strftime('%Y%m%d-%H%M%S')}", 1
    while dich.exists():
        n += 1
        dich = cu / f"{id_goi}-{time.strftime('%Y%m%d-%H%M%S')}-{n}"
    shutil.move(str(thu_muc), str(dich))
    return dich


def _quen(id_goi):
    gu._HIEN_TAI.pop(id_goi, None)           # bản nạp nhớ trong tiến trình không còn đúng


def _ghi_goi_json(thu_muc, **doi):
    f = Path(thu_muc) / "goi.json"
    j = json.loads(f.read_text(encoding="utf-8"))
    j.update(doi)
    f.write_text(json.dumps(j, ensure_ascii=False, indent=2), encoding="utf-8")


# ---------- kiểm / danh sách
def kiem(id_goi):
    """Kiểm gói: cảnh báo (khoá lạ, sai kiểu, sàn chuẩn kẹp…) + vân tay. Gói hỏng goi.json → ok False."""
    try:
        G = gu.nap(id_goi)
    except ValueError as e:
        return _loi(str(e))
    return {"ok": True, "goi": {k: v for k, v in gu._thuong(G.goi).items() if k != "thu_muc"},
            "canh_bao": list(G.canh_bao), "van_tay": G.goi.van_tay}


def _de_rieng(thu_muc):
    """Các đề AI mà gói ghi đè bằng ai/<key>.md (chỉ những key thuộc gu)."""
    try:
        from prompt_mau import DE_GU
    except Exception:
        DE_GU = ()
    return [k for k in DE_GU if (Path(thu_muc) / "ai" / f"{k}.md").is_file()]


def _ban_khoi_dau():
    try:
        return int(json.loads((gu.GOC / gu.KHOI_DAU / "goi.json").read_text(encoding="utf-8")).get("phien_ban") or 0)
    except (OSError, ValueError):
        return 0


def ds():
    """Danh sách cho trang Gu: mỗi gói kèm số cảnh báo, vân tay, cờ mặc định, cờ "có gói khởi đầu mới", các đề AI ghi đè."""
    mac, moi, ra = gu.goi_mac_dinh(), _ban_khoi_dau(), []
    for g in gu.ds_goi():
        x = {**g, "mac_dinh": g["id"] == mac, "la_khoi_dau": g["id"] == gu.KHOI_DAU}
        try:
            G = gu.nap(g["id"])
            x.update(canh_bao=list(G.canh_bao), van_tay=G.goi.van_tay, de_rieng=_de_rieng(G.goi.thu_muc),
                     goc_tu=gu._thuong(G.goi.get("goc_tu")))
            goc = x["goc_tu"] or {}
            x["co_khoi_dau_moi"] = goc.get("id") == gu.KHOI_DAU and int(goc.get("phien_ban") or 0) < moi
        except ValueError as e:
            x.update(canh_bao=[], loi=str(e), de_rieng=[], co_khoi_dau_moi=False)
        ra.append(x)
    return {"mac_dinh": mac, "goi": ra}


# ---------- nhân bản
def nhan_ban(id_nguon, id_moi, ten):
    if not MA_ID.match(str(id_moi or "")):
        return _loi("Mã gói chỉ gồm chữ thường không dấu, số và gạch ngang (tối đa 40 ký tự, không bắt đầu bằng gạch).")
    if _co(id_moi):
        return _loi(f"Đã có gói \"{id_moi}\" — chọn mã khác.")
    ten = str(ten or "").strip() or id_moi
    try:
        nguon = gu.thu_muc_goi(id_nguon)
        goc = json.loads((nguon / "goi.json").read_text(encoding="utf-8"))
    except (ValueError, OSError):
        return _loi("Không đọc được gói nguồn.")
    kho = gu.kho_goi()
    kho.mkdir(parents=True, exist_ok=True)
    tam = Path(tempfile.mkdtemp(prefix="_tam-", dir=kho)) / id_moi        # chép xong hẳn mới đổi tên: không để gói nửa vời
    try:
        shutil.copytree(nguon, tam, ignore=shutil.ignore_patterns(*gu.BO_VAN_TAY))
        _ghi_goi_json(tam, id=id_moi, ten=_ten_khong_trung(ten, id_moi), phien_ban=1, goc_tu={"id": goc["id"], "phien_ban": goc["phien_ban"]})
        tam.rename(_dich(id_moi))
    except OSError as e:
        return _loi(f"Không nhân bản được: {e}")
    finally:
        shutil.rmtree(tam.parent, ignore_errors=True)
    return {"ok": True, "id": id_moi}


def _ten_khong_trung(ten, id_goi):
    """Tên trùng gói đã có → thêm mã gói vào sau, để ô chọn gu không có hai dòng giống nhau."""
    return f"{ten} ({id_goi})" if any(g["ten"] == ten for g in gu.ds_goi()) else ten


# ---------- xoá / mặc định
def xoa(id_goi):
    if id_goi == gu.KHOI_DAU:
        return _loi("Gói khởi đầu không xoá được.")
    if id_goi == gu.goi_mac_dinh():
        return _loi("Đây là gói mặc định — đặt gói khác làm mặc định rồi hãy xoá.")
    if not MA_ID.match(str(id_goi)) or not (_dich(id_goi) / "goi.json").is_file():
        return _loi("Không có gói này.")
    try:
        cu = _cat_vao_cu(_dich(id_goi), id_goi)
    except OSError as e:
        return _loi(f"Không xoá được: {e}")
    _quen(id_goi)
    return {"ok": True, "cat_o": str(cu)}


def dat_mac_dinh(id_goi):
    import duong_dan
    if not any(g["id"] == id_goi for g in gu.ds_goi()):
        return _loi("Không có gói này.")
    c = duong_dan.cfg_tho()
    c["gu_mac_dinh"] = id_goi
    duong_dan.ghi_json(duong_dan.DATA / "config.json", c, indent=2)
    return {"ok": True, "mac_dinh": id_goi}


# ---------- xuất zip
def xuat_zip(id_goi):
    """Bytes zip: nội dung gói (không .git/, lich-su/) + HUONG-DAN-SUA-GU.md, PROMPT-LAM-GU.md và _mac-dinh/*.json của bản app này."""
    try:
        nguon = gu.thu_muc_goi(id_goi)
    except ValueError:
        return None
    if not (nguon / "goi.json").is_file():
        return None
    bo = io.BytesIO()
    with zipfile.ZipFile(bo, "w", zipfile.ZIP_DEFLATED) as z:
        for f in sorted(nguon.rglob("*")):
            ten = f.relative_to(nguon)
            if f.is_symlink() or not f.is_file() or set(ten.parts) & set(gu.BO_VAN_TAY) or ten.name in IM_LANG or ten.parts[0] == THAM_KHAO:
                continue
            z.write(f, ten.as_posix())
        for ten in (HUONG_DAN, PROMPT):
            if (gu.GOC / ten).is_file():
                z.write(gu.GOC / ten, ten)
        for f in sorted(gu.MAC_DINH.glob("*.json")):        # thông số mặc định của máy, để AI biết tên khoá
            z.write(f, f"{THAM_KHAO}/{f.name}")
    return bo.getvalue()


# ---------- nhập zip
def _ten_an_toan(ten):
    """Tên trong zip → PurePosixPath an toàn, hoặc None nếu thoát ra ngoài / tuyệt đối / ổ đĩa / luồng NTFS."""
    t = ten.replace("\\", "/")
    if t.startswith("/") or re.match(r"^[A-Za-z]:", t) or "\x00" in t:
        return None
    p = PurePosixPath(t)
    if any(x in ("..", "") or ":" in x for x in p.parts):
        return None
    return p


def _la_symlink(i):
    return ((i.external_attr >> 16) & 0o170000) == 0o120000


def nhap_zip(du_lieu, che_do=None, id_moi=None):
    """Nhập gói từ zip. che_do: None (kiểm + nhập nếu id chưa có) | "moi" (id trùng → nhập thành gói id_moi) | "thay" (cất gói cũ vào _cu/).
    Id trùng mà chưa chọn → {"ok": True, "trung": True, ...}, CHƯA ghi gì. Zip có đường dẫn thoát/tuyệt đối/symlink → từ chối cả zip."""
    try:
        z = zipfile.ZipFile(io.BytesIO(du_lieu))
    except zipfile.BadZipFile:
        return _loi("File không phải zip hợp lệ.")
    with z:
        ds = [i for i in z.infolist() if not i.is_dir()]
        if len(ds) > TOI_DA_FILE:
            return _loi(f"Zip có quá nhiều file ({len(ds)} > {TOI_DA_FILE}).")
        if sum(i.file_size for i in ds) > TOI_DA_BYTE:
            return _loi(f"Zip giải nén ra quá lớn (hơn {TOI_DA_BYTE >> 20} MB).")
        duong = {}
        for i in ds:
            p = _ten_an_toan(i.filename)
            if p is None or _la_symlink(i):
                return _loi(f"Zip có đường dẫn không an toàn (\"{i.filename[:80]}\") — không nhập.")
            duong[i] = p
        goc = sorted((p for p in duong.values() if p.name == "goi.json" and len(p.parts) <= 2), key=lambda p: len(p.parts))
        if not goc:
            return _loi("Zip không có goi.json (ở gốc hoặc trong một thư mục).")
        tien = goc[0].parent                                    # "." hoặc "<thư mục gói>"
        kho = gu.kho_goi()
        kho.mkdir(parents=True, exist_ok=True)
        tam = Path(tempfile.mkdtemp(prefix="_nhap-", dir=kho))
        try:
            bo_qua = []
            for i, p in duong.items():
                if p.parent != tien and tien not in p.parents:
                    continue
                rel = p.relative_to(tien)
                if set(rel.parts) & set(gu.BO_VAN_TAY) or rel.name in IM_LANG or rel.parts[0] == THAM_KHAO:
                    continue
                if rel.suffix.lower() not in DUOI_CHO_PHEP:
                    bo_qua.append(rel.as_posix())               # .py, .tsx, .exe… — không nhận
                    continue
                f = tam / rel
                if not f.resolve().is_relative_to(tam.resolve()):
                    return _loi("Zip có đường dẫn không an toàn — không nhập.")
                f.parent.mkdir(parents=True, exist_ok=True)
                with z.open(i) as src, open(f, "wb") as dst:         # zipfile chỉ đọc tối đa file_size đã khai → không phình quá 200 MB
                    shutil.copyfileobj(src, dst)
            return _dat_vao(tam, bo_qua, che_do, id_moi)
        finally:
            shutil.rmtree(tam, ignore_errors=True)


def _dat_vao(tam, bo_qua, che_do, id_moi):
    try:
        j = json.loads((tam / "goi.json").read_text(encoding="utf-8"))
        jsonschema.validate(j, json.loads((gu.SCHEMA / "goi.schema.json").read_text(encoding="utf-8")))
        G = gu.nap(tam)                                          # thử nạp thật: gói hỏng thì dừng ở đây, chưa chép gì
    except (OSError, ValueError, jsonschema.ValidationError) as e:
        return _loi(f"goi.json sai: {getattr(e, 'message', e)}")
    id_zip, canh_bao = j["id"], list(G.canh_bao)
    tt = {"id": id_zip, "ten": j["ten"], "phien_ban": j["phien_ban"], "bo_qua": bo_qua, "canh_bao": canh_bao}
    thay = False
    if _co(id_zip) and che_do is None:
        old = gu.ds_goi()
        cu = next((g for g in old if g["id"] == id_zip), {})
        return {"ok": True, "trung": True, "chi_moi": id_zip == gu.KHOI_DAU, "ten_cu": cu.get("ten"), "phien_ban_cu": cu.get("phien_ban"), **tt}
    if che_do == "thay":
        if id_zip == gu.KHOI_DAU:
            return _loi("Gói khởi đầu không bị thay — hãy nhập thành gói mới.")
        thay = _co(id_zip)
        id_dat = id_zip
    elif che_do == "moi":
        id_dat = id_moi
        if not MA_ID.match(str(id_dat or "")) or _co(id_dat):
            return _loi("Mã gói mới không dùng được (sai dạng hoặc đã có).")
        tt["ten"] = _ten_khong_trung(j["ten"], id_dat)
        _ghi_goi_json(tam, id=id_dat, ten=tt["ten"])
    else:
        id_dat = id_zip
    dich = _dich(id_dat)
    cu = None
    try:
        if thay:
            cu = _cat_vao_cu(dich, id_dat)
        shutil.move(str(tam), str(dich))
    except OSError as e:
        if cu and not dich.exists():
            shutil.move(str(cu), str(dich))                      # chép hỏng giữa chừng → trả gói cũ về chỗ cũ
        return _loi(f"Không nhập được: {e}")
    _quen(id_dat)
    return {"ok": True, **tt, "id": id_dat, "thay": thay, "cat_o": str(cu) if cu else None}
