"""TỰ DUYỆT THEO ĐIỂM (Kid 10/11/2026): video chưa được anh đánh giá mà giám khảo chấm ≥ dat_tu → tự ✅ (TryPost lấy đăng);
nếu đặt bo_duoi > 0: điểm < bo_duoi → tự ❌. Không bao giờ đè đánh giá anh đã bấm tay. Cài trong config "tu_duyet".
Kid 19/12 "tat_ca": duyệt hết không chấm — mọi video ra từ lúc bật (tat_ca_tu) đều tự ✅, giám khảo AI không chạy (dao_dien._gk_cau_hinh)."""
import datetime, json
from pathlib import Path

import sys as _s0; from pathlib import Path as _P0
_s0.path.insert(0, str(_P0(__file__).resolve().parents[1] / "engine"))
from duong_dan import CODE, DATA as HUB, cfg as cfg_hub, cfg_tho, kem, ghi_json, KHOA_DANH_GIA
from su_kien import khoa_tep
import gu as _gu


def _dat_tu_goi(goi_id, may, nho):
    """Ngưỡng tự duyệt của gói dựng video (duyet.dat_tu); gói không đặt / đã xoá / hỏng → ngưỡng của máy."""
    if goi_id not in nho:
        try:
            v = _gu.nap(goi_id or _gu.goi_mac_dinh()).duyet.dat_tu
        except ValueError:
            v = None
        nho[goi_id] = may if v is None else float(v)
    return nho[goi_id]


def duyet_het():
    """Mốc (unix) bật "duyệt hết không chấm", hoặc None khi không dùng."""
    td = cfg_hub().get("tu_duyet") or {}
    return float(td.get("tat_ca_tu") or 0) if td.get("bat") and td.get("tat_ca") else None


def tu_duyet(log=print):
    cfg = cfg_hub()
    td = cfg.get("tu_duyet") or {}
    if not td.get("bat"):
        return 0
    dat_tu = float(td.get("dat_tu", 7)); bo_duoi = float(td.get("bo_duoi", 0) or 0)
    f = HUB / "lich-su" / "danh-gia.json"
    doc = lambda: json.loads(f.read_text(encoding="utf-8")) if f.exists() else {}
    dg = doc()
    ra = Path(cfg["duong_dan"]["ra"]); n_dat = n_bo = 0
    nho_goi = {}
    het_tu = duyet_het()
    moi = {}                                   # quyết định tự duyệt (chưa ghi) — quét mất thời gian nên KHÔNG giữ khoá lúc này
    for v in ra.glob("*/*.mp4"):
        if v.parent.name.startswith("_") or v.name.endswith(".part.mp4") or v.name in dg:      # .part.mp4 = đang ghi dở
            continue
        mf = kem(v, ".json")
        if not mf.exists():
            continue
        try:
            j = json.loads(mf.read_text(encoding="utf-8"))
            diem, goi_id = j.get("diem"), (j.get("gu") or {}).get("id")
        except Exception:
            continue
        luc = datetime.datetime.now().isoformat(timespec="minutes")
        if het_tu is not None:                 # duyệt hết: chỉ video ra từ lúc bật (không dồn duyệt video cũ đang chờ anh xem)
            try:
                if v.stat().st_mtime >= het_tu:
                    moi[v.name] = {"ket_qua": "dat", "gop_y": "", "luc": luc, "tu_dong": "duyệt hết, không chấm"}
            except OSError:
                pass
            continue
        if diem is None:
            continue
        nguong = _dat_tu_goi(goi_id, dat_tu, nho_goi)
        if diem >= nguong:
            moi[v.name] = {"ket_qua": "dat", "gop_y": "", "luc": luc, "tu_dong": f"điểm {diem} ≥ {nguong:g}"}
        elif bo_duoi and diem < bo_duoi:
            moi[v.name] = {"ket_qua": "bo", "gop_y": "", "luc": luc, "tu_dong": f"điểm {diem} < {bo_duoi:g}"}
    if moi:
        try:                                   # khoá luồng + KHOÁ HĐH trên file: bấm tay ✅/❌ ở app (tiến trình khác) cũng chờ cùng khoá
            with KHOA_DANH_GIA, khoa_tep(f, 10):
                hien = doc()                   # đọc lại ngay trước khi ghi: quyết định tay của anh (✅/❌) luôn thắng
                for ten, x in moi.items():
                    if ten in hien:
                        continue
                    hien[ten] = x
                    if x["ket_qua"] == "dat": n_dat += 1
                    else: n_bo += 1
                if n_dat or n_bo:
                    ghi_json(f, hien, indent=1)
        except TimeoutError:
            n_dat = n_bo = 0
            log("  (tự duyệt: file đánh giá đang bận — để lô sau)")
    if n_dat or n_bo:
        log(f"  ✅ Tự duyệt hết (không chấm): {n_dat} video" if het_tu is not None else
            f"  ✅ Tự duyệt theo điểm: {n_dat} video đạt (≥ {dat_tu:g})" + (f", {n_bo} video bỏ (< {bo_duoi:g})" if n_bo else ""))
    return n_dat + n_bo
