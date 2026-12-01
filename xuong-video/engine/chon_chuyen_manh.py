"""Chọn nhát cắt nào được chuyển cảnh MẠNH (khung "chữ theo lời", v10 Kid duyệt: ~6 nhát/21 s, chỉ ở chỗ đổi ý). Hàm thuần, không ffmpeg."""
KIEU = ("whip", "flash", "glitch", "zoom")
SFX_TEN = {"whip": "slideleft", "zoom": "zoomin"}      # tên chuyển cảnh có chuyển động → sfx.py cho tiếng vút; glitch/flash để cắt im (không chồng tiếng)


# Khung "thẻ đồ hoạ" (the_do_hoa): nền cắt thẳng, ≤3 nhát/~20 s chuyển cảnh mạnh, MỖI KIỂU MỘT LẦN.
# Bảng tra hiệu ứng 01/12 (mục 3a): kiểu chọn theo NHỊP của câu/khối tại nhát cắt + phong cách của gu — không theo xác suất.
# Nhát nào không hợp nhịp nào thì cắt thẳng (Kid: "phải phù hợp video chứ không phải ưng là dùng").
import re

PHONG_CACH = {"tvc_cao_cap": "sang", "ke_chuyen_nha_vuon": "ke", "chuyen_gia_tin_nhanh": "chuyen", "viral_soi_dong": "manh"}
CHO_PHEP = {"sang": {"blur", "rblur", "whip", "zoom", "flash", "bloom", "slices", "ripple"},
            "ke": {"blur", "rblur", "whip", "zoom", "slices", "ripple"},
            "chuyen": {"whip", "vwhip", "zoom", "rblur", "flash", "stripes", "glitch", "slices"},
            "manh": {"whip", "vwhip", "zoom", "rblur", "flash", "bloom", "glitch", "burst", "slices", "stripes", "warp", "spin", "ripple"}}
_R = lambda p: re.compile(p, re.I)
# (nhịp, mẫu lời | None, loại khối | (), kiểu theo thứ tự ưu tiên) — xếp từ mạnh nghĩa nhất
NHIP = (
    ("qua", _R(r"(?<!\w)(quà|tặng|giá|nghìn|ngàn|ưu đãi|giảm|giỏ)(?!\w)"), ("the_qua", "hop_qua", "bang_qua", "nut_gio_hang"), ("burst", "flash", "bloom")),
    ("dao_y", _R(r"(?<!\w)(nhưng|tưởng|ai ngờ|thế mà|vậy mà|hóa ra|không ngờ)(?!\w)"), (), ("spin", "whip", "vwhip")),
    ("van_de", _R(r"(?<!\w)(sâu|bệnh|vàng lá|rụng|thối|còi|héo|xót|nấm|thiệt|mất mùa|sai|đừng)(?!\w)"), ("canh_bao",), ("glitch", "whip")),
    ("do_hoa", None, ("so_dem", "checklist", "so_sanh", "bang_lieu", "bang_qua"), ("stripes",)),
    ("so", _R(r"\d|(?<!\w)(hai|ba|bốn|năm|sáu|bảy|tám|chín|mười|lít|nắp|phần trăm)(?!\w)"), ("chu_so",), ("zoom", "rblur", "flash")),
    ("nuoc", _R(r"(?<!\w)(tưới|phun|nước|pha|hòa|ngâm)(?!\w)"), (), ("ripple",)),
    ("bien_doi", _R(r"(?<!\w)(xanh lại|bật|ra rễ|khỏe|mập|sạch|lên đọt|đâm chồi|hồi)(?!\w)"), (), ("warp", "blur", "rblur")),
    ("thoi_gian", _R(r"(?<!\w)(ngày sau|tuần sau|hôm sau|tháng sau)(?!\w)"), (), ("blur",)),
    ("san_pham", _R(r"(?<!\w)(chai|can|đạm|sản phẩm|thuốc|phân bón)(?!\w)"), (), ("zoom", "rblur", "blur", "flash")),
    ("doi_doan", None, (), ("slices", "whip", "vwhip")),
)
KIEU_THEO_GU = {g: tuple(sorted(v)) for g, v in ((g, CHO_PHEP[p]) for g, p in PHONG_CACH.items())}   # tương thích chỗ cũ đọc bảng
KIEU_MAC_DINH = tuple(sorted(CHO_PHEP["ke"]))     # gu lạ → bộ êm (không glitch/burst/spin)
SPAN_RIENG = {"slices": 9}                  # slices chạy SAU nhát cắt nên cần nhiều khung hơn (mặc định 5)
SFX_CHUYEN = {"whip": "slideleft", "vwhip": "slideleft", "slices": "slideleft", "spin": "slideleft", "zoom": "zoomin", "rblur": "zoomin"}  # có chuyển động → vút; còn lại cắt im


def chon(cuts, total, doi_y, phu, rng, gap=2.0, moi=3.5, toi_da=6, kieu=KIEU, khong_lap=False, dau=0.5, cuoi=1.5):
    """cuts: giây các nhát cắt của base; doi_y: giây khối đổi vai (warn→brand...); phu: giây các khối/câu mới khác.
    → [(giây, kiểu, hướng ±1)] theo thời gian: ≤ toi_da, cách nhau ≥ gap, không ở 0,5 s đầu / 1,5 s cuối, không lặp kiểu liền nhau."""
    n = min(toi_da, int(total / moi))
    ung = [c for c in cuts if dau <= c <= total - cuoi]
    gd = lambda c: min([abs(c - t) for t in doi_y] + [abs(c - t) + 0.5 for t in phu] + [99.0])
    ra = []
    for c in sorted(ung, key=gd):
        if len(ra) >= n:
            break
        if all(abs(c - x) >= gap for x in ra):
            ra.append(c)
    out, truoc = [], None
    for c in sorted(ra):
        ds = [x for x in kieu if x != truoc]
        if khong_lap:
            ds = [x for x in ds if x not in [o[1] for o in out]] or ds
        k = rng.choice(ds)
        out.append((round(c, 3), k, rng.choice((-1, 1)))); truoc = k
    return out


NHIP_AI = {"mo": None, "van_de": "van_de", "bang_chung": "bien_doi", "con_so": "so", "lo_sp": "san_pham", "qua": "qua", "chot": None}   # nhịp đạo diễn ghi (bảng tra mục 1) → nhịp chuyển cảnh


def nhip_tai(c, cau, khoi, doi_y):
    """Các nhịp hợp tại nhát cắt c (theo thứ tự NHIP). cau: [(giây đầu câu, lời[, nhịp đạo diễn ghi])], khoi: [(giây, loại khối)]."""
    loi, ai = "", None
    for x in sorted(cau or [], key=lambda x: x[0]):     # câu chứa nhát cắt (nhát ở đầu câu → chính câu đó)
        if x[0] <= c + 0.4:
            loi, ai = x[1] or "", NHIP_AI.get(x[2]) if len(x) > 2 else None
    loai = {k for t, k in (khoi or []) if c - 0.3 <= t <= c + 0.8}
    ra = []
    for ten, mau, kl, ks in NHIP:
        if ten == "doi_doan":
            ok = any(abs(c - t) <= 0.4 for t in doi_y or [])
        else:
            ok = ten == ai or bool(loai & set(kl)) or bool(mau and mau.search(loi))
        if ok:
            ra.append((ten, ks))
    return ra


def chon_do_hoa(cuts, total, doi_y, phu, rng, gu=None, cau=None, khoi=None, dau=0.5, cuoi=1.5):
    """Khung thẻ đồ hoạ → [(giây, kiểu, hướng[, span])]: ≤3 nhát (1 nhát/6,5 s), cách ≥4 s, không lặp kiểu,
    kiểu phải hợp nhịp tại nhát đó và nằm trong phong cách của gu; nhát không hợp nhịp nào → không dùng."""
    cho = CHO_PHEP.get(PHONG_CACH.get(gu), set(KIEU_MAC_DINH))
    n = min(3, int(total / 6.5))
    ung = []
    for c in cuts:
        if dau <= c <= total - cuoi:
            ds = [(i, ten, [k for k in ks if k in cho]) for i, (ten, ks) in enumerate(nhip_tai(c, cau, khoi, doi_y))]
            ds = [d for d in ds if d[2]]
            if ds:
                ung.append((c, ds))
    ung.sort(key=lambda u: (u[1][0][0], min([abs(u[0] - t) for t in phu or []] + [9.0]), u[0]))
    out, da, nhip_da = [], set(), set()
    for c, ds in ung:
        if len(out) >= n:
            break
        if any(abs(c - x[0]) < 4.0 for x in out):
            continue
        for _, ten, ks in ds:
            if ten == "doi_doan" and len(out) >= 2:      # đầu câu trơn (không nhịp nào khác) chỉ để bù cho đủ 2 nhát
                continue
            if ten in nhip_da and ten != "doi_doan":    # một nhịp = một nhát hiệu ứng (bảng tra: nhấn ở mọi chỗ là không chỗ nào nổi)
                continue
            con = [k for k in ks if k not in da]
            if con:
                k = rng.choice(con[:2])          # 2 kiểu hợp nhất của nhịp → đa dạng giữa các video mà vẫn đúng nghĩa
                out.append((round(c, 3), k, rng.choice((-1, 1)), ten)); da.add(k); nhip_da.add(ten)
                break
    out.sort()
    return [(c, k, h) + ((SPAN_RIENG[k],) if k in SPAN_RIENG else ()) for c, k, h, _ in out]
