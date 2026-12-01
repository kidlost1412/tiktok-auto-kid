"""30/11: nhánh riêng khi bộ não là Gemini (Antigravity). Claude/ChatGPT KHÔNG đi qua file này.
Gemini (đánh giá 2 vòng, chính nó tự đề xuất): thấy trường tuỳ chọn là điền kín, thấy thực đơn rộng là co về lựa chọn an toàn
(lô 30/11: 6/6 video màu nhấn vàng, 5/6 cùng nhạc, 5/6 cùng kiểu khung_chay; vi_tri ghi 100% khối → tắt né nhãn).
→ (1) thực đơn hẹp, xoay vòng giữa các video; (2) chốt chặn sau khi Gemini trả bảng dựng."""
import json
import threading
from pathlib import Path

NHAC_GU = {"tvc_cao_cap": ["tvc-doanh-nghiep", "piano-nhe", "chill-nen"],
           "ke_chuyen_nha_vuon": ["que-acoustic", "piano-nhe", "chill-nen"],
           "chuyen_gia_tin_nhanh": ["vui-mua-sam", "tvc-doanh-nghiep", "chill-nen"],
           "viral_soi_dong": ["vui-mua-sam", "tet-le-hoi", "que-acoustic"]}
MAU_NHAN = ["vang", "xanh_la", "cam", "do", "xanh_duong"]
CHUYEN_MEM = {"tvc_cao_cap": ["fade", "smoothleft", "smoothup"], "ke_chuyen_nha_vuon": ["fade", "smoothup"],
              "chuyen_gia_tin_nhanh": ["slideleft", "slideup", "smoothleft"], "viral_soi_dong": ["slideleft", "slideup", "zoomin", "hon_hop"]}
CHUYEN_DONG = {"tvc_cao_cap": ["zoom_vao", "zoom_ra"], "ke_chuyen_nha_vuon": ["zoom_vao", "lia_trai", "lia_phai"],
               "viral_soi_dong": ["hon_hop", "zoom_vao"]}
LUAT_CAT = ('- "chuyen_canh": chọn "cat" (cắt thẳng) cho ~80% video; nếu bài có nhiều đoạn khung viền (khung_mo, chia_ngang, chia_3…) thì BẮT BUỘC "cat" '
            '(chuyển mờ làm viền hai đoạn chồng bóng ma). Máy đã tự thêm tiếng vút ở nhát cắt đổi ý; cắt thẳng trong cùng ý thì im — đó là cách editor thật làm.')
LUAT_MEM = ('- "chuyen_canh": chọn MỘT kiểu trong danh sách MENU (đã lọc theo gu của bạn). Máy chỉ áp chuyển cảnh ở nhát cắt ĐỔI CÂU khi cả hai đoạn ≥ 0,84 s; '
            'nhát cắt trong cùng câu vẫn cắt thẳng. Không chọn "cat" cho cả bài.')
LUAT_LOI = '- Video này khung "chữ theo lời": máy tự làm chuyển cảnh mạnh ở nhát cắt đổi ý; "chuyen_canh" bạn ghi sẽ bị bỏ qua — ghi "cat".'
O_GIU_VI_TRI = {"pip_troi": "duoi", "pip_giua": "duoi"}
KHOI_NHIEU_NHIP = ("checklist", "so_dem", "so_sanh", "hook_go_may")
AM_TOI_DA = 2

_KHOA = threading.Lock()


def _file_xoay():
    from duong_dan import DATA
    return Path(DATA) / "lich-su" / "agy-xoay.json"


def _buoc(ten, giu=True):
    """Số đếm xoay vòng theo tên (bền qua các lô, an toàn khi nhiều đạo diễn chạy song song). giu=False: chỉ đọc (xem thử prompt)."""
    with _KHOA:
        f = _file_xoay()
        try:
            st = json.loads(f.read_text(encoding="utf-8"))
        except Exception:
            st = {}
        n = int(st.get(ten, 0))
        if giu:
            st[ten] = n + 1
            try:
                f.parent.mkdir(parents=True, exist_ok=True)
                f.write_text(json.dumps(st), encoding="utf-8")
            except Exception:
                pass
        return n


def _cua_so(ds, n, k=2):
    return [ds[(n + i) % len(ds)] for i in range(min(k, len(ds)))]


def che_do_chuyen():
    """"cat" (mặc định) | "mem" — config agy.chuyen_canh; biến môi trường XUONG_AGY_CHUYEN (thử 1 lô) đè config."""
    import os
    from duong_dan import cfg
    v = (os.environ.get("XUONG_AGY_CHUYEN") or (cfg().get("agy") or {}).get("chuyen_canh") or "cat").strip().lower()
    return "mem" if v in ("mem", "mem_theo_gu", "soft") else "cat"


def ctx_agy(ctx, gu_key, khung=None, giu_xoay=True):
    """Thu hẹp thực đơn đạo diễn cho Gemini (sửa ctx tại chỗ): nhạc 2 bài hợp gu, màu nhấn 2 màu, xoay vòng giữa các video;
    kiểu đặc biệt: ẩn kiểu các video gần đây đã dùng, mỗi video chỉ thấy ≤ 2 kiểu; chuyển cảnh theo chế độ."""
    import bo_cuc as BC
    nhac = NHAC_GU.get(gu_key) or ctx.get("nhac") or []
    ctx["nhac"] = _cua_so(nhac, _buoc("nhac:" + gu_key, giu_xoay)) if nhac else ctx.get("nhac")
    ctx["mau_nhan"] = _cua_so(MAU_NHAN, _buoc("mau_nhan", giu_xoay))
    if CHUYEN_DONG.get(gu_key):
        ctx["chuyen_dong"] = CHUYEN_DONG[gu_key]
    if khung == "chu_theo_loi":
        ctx["chuyen_canh"], ctx["luat_chuyen"] = ["cat"], LUAT_LOI
    elif che_do_chuyen() == "mem":
        ctx["chuyen_canh"], ctx["luat_chuyen"] = CHUYEN_MEM.get(gu_key) or ["fade", "slideleft"], LUAT_MEM
    else:
        ctx["chuyen_canh"], ctx["luat_chuyen"] = ["cat", "fade"], LUAT_CAT
    gan = set(BC.kieu_gan(3))
    con = [k for k in BC.DAC_BIET if k not in gan] or list(BC.DAC_BIET)
    n = _buoc("dac_biet", giu_xoay)
    cho = set(_cua_so(con, n))
    an = set(BC.DAC_BIET) - cho
    dong = [l for l in str(ctx.get("bo_cuc") or "").split("\n") if not any(l.startswith(f"- {k}:") for k in an)]
    ctx["bo_cuc"] = "\n".join(l for l in dong if not l.startswith("KIỂU ĐẶC BIỆT")) + (
        f"\nKIỂU ĐẶC BIỆT cho video này (máy đã chọn để khác các video trước): {', '.join(sorted(cho))} — dùng 0–1 kiểu cho đoạn aff/người dài ở giữa bài"
        " (không câu đầu/cuối). Không có đoạn hợp thì bỏ, không bắt buộc.")
    return ctx


def _bat_dau_cau(sents):
    out, i = [], 0
    for s in sents:
        out.append(i)
        i += len(s.get("words") or [])
    return out


def _bo_cuc_tai_tu(edl, sents):
    """[(số thứ tự từ bắt đầu, bố cục)] theo bảng dựng — để biết khối chữ rơi vào đoạn bố cục nào."""
    dau = _bat_dau_cau(sents)
    moc = []
    for d in edl.get("doan") or []:
        try:
            k = int(d.get("cau"))
        except (TypeError, ValueError):
            continue
        for j, c in enumerate(d.get("canh") or []):
            try:
                t = dau[k] if j == 0 or c.get("tu") is None else int(c["tu"])
            except (TypeError, ValueError, IndexError):
                continue
            moc.append((t, str(c.get("bo_cuc") or "")))
    return sorted(moc)


def gac_cong(edl, sents, khung=None):
    """Chốt chặn bảng dựng Gemini → danh sách ghi chú máy đã sửa. Sửa edl tại chỗ."""
    ghi = []
    moc = _bo_cuc_tai_tu(edl, sents)
    am_con = AM_TOI_DA
    for b in edl.get("khoi") or []:
        if not isinstance(b, dict):
            continue
        try:
            tu = int(b.get("tu"))
        except (TypeError, ValueError):
            tu = None
        bc = next((L for t, L in reversed(moc) if tu is not None and t <= tu), "")
        if bc in O_GIU_VI_TRI:
            if b.get("vi_tri") != O_GIU_VI_TRI[bc]:
                b["vi_tri"] = O_GIU_VI_TRI[bc]; ghi.append(f"{b.get('loai')}: vi_tri→{O_GIU_VI_TRI[bc]} ({bc})")
        elif "vi_tri" in b:
            b.pop("vi_tri"); ghi.append(f"{b.get('loai')}: bỏ vi_tri (máy tự né nhãn/mặt)")
        if "am" in b and b.get("am") is not None:
            am = str(b["am"]).strip().lower()
            if b.get("loai") in KHOI_NHIEU_NHIP or khung == "chu_theo_loi":
                b.pop("am"); ghi.append(f"{b.get('loai')}: bỏ am (máy đánh nhịp)")
            elif am in ("khong", "im", "none", ""):
                pass
            elif am_con <= 0:
                b.pop("am"); ghi.append(f"{b.get('loai')}: bỏ am «{am}» (quá {AM_TOI_DA} khối)")
            else:
                am_con -= 1
    am_mo = str(edl.get("am_mo") or "").strip().lower()
    if khung == "chu_theo_loi" and "am_mo" in edl:
        edl.pop("am_mo"); ghi.append("bỏ am_mo (chữ theo lời: máy tự chọn)")
    elif am_mo == "vut_manh":
        edl["am_mo"] = "vut_nhe"; ghi.append("am_mo vut_manh→vut_nhe (đuôi dài đè chữ đầu)")
    return ghi
