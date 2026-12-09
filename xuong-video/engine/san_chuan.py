"""SÀN CHUẨN (tách gu 08/12): phần "làm cho chuẩn" máy luôn giữ — gói gu chỉ chỉnh mức trong khoảng, không tắt được.
"<mảng>.<khoá>[.<khoá con>]": (thấp, cao); None = không chặn phía đó. gu.nap kẹp mọi giá trị gói theo bảng này.
Thêm dòng khi chuyển một núm có sàn chuẩn sang gói (bảng đầy đủ: tach-gu/PHA-0 §2.2)."""
# Vùng an toàn của chữ trên khung 1080×1920 (trên: thanh tên kênh; dưới: caption + nút giỏ TikTok). Remotion kẹp chữ đúng khoảng này
# (ChuLon/ChuGsap*/ChuGsapHook.tsx: nhận cặp này qua props.vung_an_toan do dung_remotion truyền, xem thamSo.ts); đặt chữ và giám khảo dùng cùng số.
VUNG_AN_TOAN = (230, 1590)

KHOANG = {
    # Âm: mức theo vai ±6 dB quanh mặc định — trần cứng để tiếng hiệu ứng không lấn giọng (limiter/ducking vẫn ở máy)
    "am.muc_theo_vai.hit": (-12.0, 0.0), "am.muc_theo_vai.whoosh": (-15.0, -3.0), "am.muc_theo_vai.foley": (-14.0, -2.0),
    "am.muc_theo_vai.riser": (-17.0, -5.0), "am.muc_theo_vai.bell": (-16.0, -4.0), "am.muc_theo_vai.magic": (-16.0, -4.0),
    "am.muc_theo_vai.ui": (-17.0, -5.0), "am.muc_theo_vai.typing": (-19.0, -7.0), "am.muc_theo_vai.money": (-13.0, -1.0),
    "am.muc_theo_vai.alert": (-16.0, -4.0), "am.muc_theo_vai.crowd": (-22.0, -10.0), "am.muc_theo_vai.ambience": (-30.0, -18.0),
    "am.muc_theo_vai.scratch": (-12.0, 0.0),
    "am.khoang_toi_thieu_s": (0.20, 0.60),      # 2 tiếng sát hơn thì nghe thành một tiếng bẩn
    "am.nang_toi_da_1_tren": (2, None),          # nhát nặng tối đa 1/2 số cử chỉ, để lời còn rõ
    # Khung: mặt trong ô ở 30–45% chiều cao (thấp hơn mất đầu / cao hơn hụt cằm); viền, bo góc không âm (mask/pad hỏng)
    "khung.mat_trong_o": (0.30, 0.45), "khung.vien_px": (0, None), "khung.bo_goc_px": (0, None),
    # Công thức: ít nhất 1 khối; chốt dài 2–15 s (ngắn hơn không kịp đọc thẻ quà)
    # Đạo diễn: ứng viên/câu như nút cấu hình (3–14); nhiệt bốc > 0 (chia cho nó)
    "dao_dien.ung_vien.moi_cau": (3, 14), "dao_dien.ung_vien.nhiet": (0.1, None),
    # Giám khảo: điểm đạt trên thang 10
    "duyet.nguong_dat": (0, 10), "duyet.dat_tu": (0, 10),
    # Nhạc: luôn thấp hơn giọng ít nhất 6 dB (lời phải rõ)
    "nhac.thap_hon_giong_db": (6, 30),
    "cong_thuc.khoi_toi_da": (1, None), "cong_thuc.moc.chot_toi_thieu_s": (2, 15), "cong_thuc.moc.chot_toi_da_s": (2, 15),
}


def _khoang_hieu_ung():
    """Núm hiệu ứng Remotion (chu.json › hieu_ung.<gạch>.<núm>): chỉ kẹp những núm mà giá trị xấu làm hình HỎNG (cỡ chữ ≤ 0 hoặc quá to, lò xo không tắt,
    chia cho 0 ở số khung, thời gian âm). Theo quy ước tên: co* = cỡ chữ px · damping/stiffness/mass = lò xo · *_s giây · *_f khung · ky_tu · top."""
    import json
    from pathlib import Path
    f = Path(__file__).resolve().parents[1] / "gu" / "_mac_dinh" / "chu.json"
    try:
        hu = json.loads(f.read_text(encoding="utf-8")).get("hieu_ung") or {}
    except (OSError, ValueError):
        return {}
    ra = {}
    for gach, nut in hu.items():
        if gach.startswith("_") or not isinstance(nut, dict):
            continue
        for k, v in nut.items():
            if k.startswith("_") or isinstance(v, bool) or not isinstance(v, (int, float)):
                continue
            if (k == "co" or k.startswith("co_")) and not k.endswith("ti_le"):
                kh = (12, 400)
            elif k in ("damping", "stiffness", "mass") or k.endswith(("_damping", "_stiffness")):
                kh = (1, 100) if "damping" in k else (10, 1000) if "stiffness" in k else (0.1, 10)
            elif k.endswith("_s"):
                kh = (0.01, 5)
            elif k.endswith("_f"):
                kh = (0, 600) if (k.startswith("tre") or "_tre" in k or k.endswith("tu_f")) else (1, 600)
            elif k == "ky_tu":
                kh = (4, 40)
            elif k == "top":
                kh = (0, 1800)
            else:
                continue
            ra[f"chu.hieu_ung.{gach}.{k}"] = kh
    return ra


KHOANG.update(_khoang_hieu_ung())


# Hiệu ứng chữ do gói KHAI BÁO bằng JSON (chu.json › hieu_ung_khai_bao): máy chỉ nhận danh sách thuộc tính + tên ease dưới đây, không có mã trong gói.
# Cùng danh sách ở remotion/src/hub/ChuKhaiBao.tsx (tests/test_khai_bao.py so hai bên).
MODE_GOC = ("slam", "type", "fade", "dau", "nay", "quet", "glitch", "roi")      # kiểu vào có sẵn trong ChuTheoLoi.tsx: tên khai báo không được trùng
KB_TUNG = ("chu", "tu", "dong", "ca_khoi")                                       # chạy theo từng chữ cái / từng từ / cả dòng từ chính / cả khối (chữ dẫn + từ chính + đuôi)
KB_AM = ("fade", "slam")                                                         # tiếng đi kèm: fade = im lặng, slam = tiếng đập (sfx.py)
KB_HO_EASE = ("power1", "power2", "power3", "power4", "expo", "sine", "circ", "back")
KB_EASE = ("none",) + tuple(f"{h}.{c}" for h in KB_HO_EASE for c in ("in", "out", "inOut"))
KB_NUT = {"scale": (0.2, 4), "x": (-600, 600), "y": (-600, 600), "rotate": (-180, 180), "opacity": (0, 1), "blur": (0, 40)}   # px / độ; thêm "mau": #RRGGBB
KB_SO = {"dai_s": (0.05, 2.0), "so_le_s": (0, 0.5), "toi_da": (1, 10)}           # giây · giây giữa hai đơn vị · số lần tối đa mỗi video
