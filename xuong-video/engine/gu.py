"""GÓI GU (tách gu 08/12): gu dựng video nằm trong gói JSON + Markdown; máy chỉ giữ phần "làm cho chuẩn".

Nạp một gói: mặc định của máy (gu/_mac_dinh, chỉ được THÊM khoá) → trộn sâu gói lên trên → kiểm (khoá lạ bỏ qua,
sai kiểu dùng mặc định, schema nếu mảng có) → kẹp theo sàn chuẩn (san_chuan.KHOANG) → đối tượng chỉ đọc.
    G = gu.hien_tai();  G.am.mat_do_10s;  G.goi.van_tay;  G.canh_bao
Mỗi lỗi của gói chỉ thành cảnh báo + dùng mặc định: gói hỏng một chỗ không được làm hỏng video."""
import copy, hashlib, json, os
from pathlib import Path

import jsonschema

import san_chuan

GOC = Path(__file__).resolve().parents[1] / "gu"          # <repo>/xuong-video/gu
MAC_DINH, SCHEMA = GOC / "_mac_dinh", GOC / "_schema"
DINH_DANG = 1                                               # định dạng gói máy này hiểu
MANG = ("dao-dien", "cong-thuc", "chu", "am", "nhac", "nhip", "khung", "nhan-mat", "duyet")
BO_VAN_TAY = (".git", "lich-su")                            # máy tự ghi / không thuộc nội dung gu


class Doc(dict):
    """dict chỉ đọc, đọc được kiểu G.am.x. Cần bản sửa được thì copy.deepcopy(...) → dict/list thường."""
    def __getattr__(self, k):
        try:
            return self[k]
        except KeyError:
            raise AttributeError(k) from None

    def _cam(self, *a, **k):
        raise TypeError("gu chỉ đọc — copy.deepcopy() nếu cần sửa")
    __setitem__ = __delitem__ = __setattr__ = update = pop = popitem = clear = setdefault = _cam

    def __deepcopy__(self, memo):
        return _thuong(self)


def _doc(o):
    if isinstance(o, dict):
        return Doc({k: _doc(v) for k, v in o.items()})
    return tuple(_doc(v) for v in o) if isinstance(o, list) else o


def _thuong(o):
    if isinstance(o, dict):
        return {k: _thuong(v) for k, v in o.items()}
    return [_thuong(v) for v in o] if isinstance(o, (list, tuple)) else o


def _so(x):
    return isinstance(x, (int, float)) and not isinstance(x, bool)


def _cung_kieu(md, v):
    return md is None or (_so(md) and _so(v)) or type(md) is type(v)


_KIEU = {"int": "số nguyên", "float": "số", "str": "chữ", "bool": "true/false", "list": "danh sách", "dict": "nhóm khoá"}

def _tron(md, goi, duong, cb):
    """Trộn sâu goi lên md. Dict của mặc định có "_mo": true là bảng mở (gói được thêm mục mới, vd thêm bố cục)."""
    if isinstance(md, dict) and isinstance(goi, dict):
        ra = {k: v for k, v in md.items() if not k.startswith("_")}
        for k, v in goi.items():
            if k.startswith("_"):
                continue                                    # _ghi_chu…
            if k in ra:
                ra[k] = _tron(ra[k], v, f"{duong}.{k}", cb)
            elif md.get("_mo"):
                ra[k] = v
            else:
                cb.append(f"{duong}.{k}: khoá lạ (máy này không có), bỏ qua")
        return ra
    if _cung_kieu(md, goi):
        return goi
    cb.append(f"{duong}: cần {_KIEU.get(type(md).__name__, type(md).__name__)}, gói ghi {json.dumps(goi, ensure_ascii=False)[:60]} → dùng mặc định {json.dumps(md, ensure_ascii=False)[:60]}")
    return md


def _sach(o):
    """Bỏ mọi khoá "_…" (ghi chú, cờ _mo) ở mọi tầng — kể cả tầng gói không ghi đè."""
    if isinstance(o, dict):
        return {k: _sach(v) for k, v in o.items() if not k.startswith("_")}
    return [_sach(v) for v in o] if isinstance(o, list) else o


def _doc_json(f, cb):
    try:
        return json.loads(f.read_text(encoding="utf-8")) if f.is_file() else {}
    except (OSError, ValueError) as e:
        cb.append(f"{f.name}: không đọc được ({e}) → dùng mặc định cả file")
        return {}


def _kiem_schema(mang, gia_tri, md, cb):
    """Lỗi schema ở khoá nào → khoá cấp 1 đó về mặc định."""
    f = SCHEMA / f"{mang}.schema.json"
    if not f.is_file():
        return gia_tri
    v = jsonschema.Draft202012Validator(json.loads(f.read_text(encoding="utf-8")))
    for _ in range(len(gia_tri) + 1):
        loi = next(iter(v.iter_errors(gia_tri)), None)
        if loi is None:
            break
        k = loi.absolute_path[0] if loi.absolute_path else None
        if k is None or k not in md:
            cb.append(f"{mang}: {loi.message} → dùng mặc định cả mảng")
            return copy.deepcopy(md)
        cb.append(f"{mang}.{'.'.join(map(str, loi.absolute_path))}: {loi.message} → dùng mặc định")
        gia_tri[k] = copy.deepcopy(md[k])
    return gia_tri


def _kep(ra, cb):
    """Sàn chuẩn: giá trị số của gói bị kẹp vào khoảng máy cho phép."""
    for duong, (thap, cao) in san_chuan.KHOANG.items():
        *cha, k = duong.split(".")
        d = ra
        for c in cha:
            d = d.get(c) if isinstance(d, dict) else None
        if not isinstance(d, dict) or not _so(d.get(k)):
            continue
        moi = d[k] if thap is None else max(d[k], thap)
        moi = moi if cao is None else min(moi, cao)
        if moi != d[k]:
            cb.append(f"{duong}: {d[k]} vượt giới hạn máy cho phép → dùng {moi}")
            d[k] = moi


def _phien_ban_app():
    try:
        return tuple(int(x) for x in (GOC.parents[1] / "VERSION").read_text().strip().split("."))
    except (OSError, ValueError):
        return None


def van_tay(thu_muc):
    """Băm nội dung gói (json/md theo nội dung, tài nguyên theo tên + cỡ): bắt được sửa tay mà quên tăng phien_ban."""
    h = hashlib.sha1()
    for f in sorted(p for p in Path(thu_muc).rglob("*") if p.is_file() and not set(p.relative_to(thu_muc).parts) & set(BO_VAN_TAY)):
        h.update(f.relative_to(thu_muc).as_posix().encode())
        h.update(f.read_bytes() if f.suffix in (".json", ".md") else str(f.stat().st_size).encode())
    return h.hexdigest()[:8]


KHOI_DAU = "khoi-dau"


def kho_goi():
    """<DATA>/gu — nơi các gói của người dùng nằm (gói khởi đầu được chép vào đây lúc khởi tạo DATA)."""
    from duong_dan import DATA
    return Path(DATA) / "gu"


def thu_muc_goi(goi):
    """id → thư mục gói: <DATA>/gu/<id>; gói khởi đầu chưa chép sang DATA thì đọc bản trong repo."""
    if Path(str(goi)).is_absolute():
        return Path(goi)
    if not str(goi) or "/" in str(goi) or "\\" in str(goi) or str(goi).startswith((".", "_")):
        raise ValueError(f"id gói không hợp lệ: {goi!r}")
    d = kho_goi() / str(goi)
    return d if (d / "goi.json").is_file() or goi != KHOI_DAU else GOC / KHOI_DAU


def goi_mac_dinh():
    """Gu dựng khi lô không ghi gu: config.json › gu_mac_dinh, không có thì gói khởi đầu."""
    try:
        from duong_dan import cfg_tho
        return cfg_tho().get("gu_mac_dinh") or KHOI_DAU
    except Exception:
        return KHOI_DAU


def ds_goi():
    """Các gói có goi.json đọc được → [{id, ten, phien_ban, mo_ta, tac_gia}] (gói khởi đầu luôn có)."""
    ra, thay = [], set()
    for d in sorted(kho_goi().glob("*/goi.json")) + [GOC / KHOI_DAU / "goi.json"]:
        try:
            j = json.loads(d.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        if j.get("id") != d.parent.name or j["id"] in thay:
            continue
        thay.add(j["id"])
        ra.append({k: j.get(k) for k in ("id", "ten", "phien_ban", "mo_ta", "tac_gia")})
    return ra


def lich_su(goi=None):
    """Sổ lịch sử theo gu (bố cục gần đây, chữ ký công thức). Gói khởi đầu dùng <DATA>/lich-su như trước tách gu."""
    from duong_dan import DATA
    G = hien_tai(goi)
    return Path(DATA) / "lich-su" if G.goi.id == KHOI_DAU else Path(G.goi.thu_muc) / "lich-su"


def nap(goi):
    """goi: id gói hoặc đường dẫn thư mục gói → Doc {goi, canh_bao, <mảng>…}. Thiếu/hỏng goi.json → ValueError."""
    thu_muc = thu_muc_goi(goi)
    try:
        ly_lich = json.loads((thu_muc / "goi.json").read_text(encoding="utf-8"))
        jsonschema.validate(ly_lich, json.loads((SCHEMA / "goi.schema.json").read_text(encoding="utf-8")))
    except (OSError, ValueError, jsonschema.ValidationError) as e:
        raise ValueError(f"gói {thu_muc}: goi.json thiếu hoặc sai — {getattr(e, 'message', e)}") from e
    cb = []
    if ly_lich["dinh_dang"] > DINH_DANG:
        cb.append(f"gói làm cho bản app mới hơn (định dạng {ly_lich['dinh_dang']} > {DINH_DANG}): một số chỉnh sẽ không có tác dụng")
    app, can = _phien_ban_app(), ly_lich.get("may_toi_thieu")
    if app and can and tuple(int(x) for x in can.split(".")) > app:
        cb.append(f"gói cần app {can} trở lên (máy đang {'.'.join(map(str, app))})")
    ra = {}
    for mang in MANG:
        md = _doc_json(MAC_DINH / f"{mang}.json", cb)
        gia_tri = _sach(_tron(md, _doc_json(thu_muc / f"{mang}.json", cb), mang, cb))
        ra[mang.replace("-", "_")] = _kiem_schema(mang, gia_tri, _sach(md), cb)
    _kep(ra, cb)
    ra["goi"] = {**ly_lich, "van_tay": van_tay(thu_muc), "thu_muc": str(thu_muc)}
    ra["canh_bao"] = cb
    return _doc(ra)


_HIEN_TAI = {}


def hien_tai(goi=None):
    """Gói đang dùng (nhớ trong tiến trình). Mỗi lô dựng là 1 tiến trình: XUONG_GU=<id> (dieu_phoi đặt) → gói đó; không có → gu mặc định.
    Gói hỏng/không có → ValueError: lô hỏng rõ ràng, không lặng lẽ dựng gu khác."""
    goi = goi or os.environ.get("XUONG_GU") or goi_mac_dinh()
    if goi not in _HIEN_TAI:
        _HIEN_TAI[goi] = nap(goi)
    return _HIEN_TAI[goi]
