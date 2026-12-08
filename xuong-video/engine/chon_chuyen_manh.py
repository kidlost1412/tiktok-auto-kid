"""Chọn nhát cắt nào được chuyển cảnh MẠNH (khung "chữ theo lời", v10 Kid duyệt: ~6 nhát/21 s, chỉ ở chỗ đổi ý). Hàm thuần, không ffmpeg."""
import re

import gu

_N = gu.hien_tai().nhip     # gu nhịp của gói (tách gu 08/12)
_CL, _DH = _N.chu_theo_loi, _N.do_hoa
KIEU = tuple(_CL.kieu)        # khung chữ theo lời: whip/flash/glitch/zoom
SFX_TEN = dict(_CL.tieng_chuyen)      # tên chuyển cảnh có chuyển động → sfx.py cho tiếng vút; glitch/flash để cắt im (không chồng tiếng)

# Khung "thẻ đồ hoạ" (the_do_hoa): nền cắt thẳng, ≤3 nhát/~20 s chuyển cảnh mạnh, MỖI KIỂU MỘT LẦN.
# Bảng tra hiệu ứng 01/12 (mục 3a): kiểu chọn theo NHỊP của câu/khối tại nhát cắt + phong cách của gu — không theo xác suất.
# Nhát nào không hợp nhịp nào thì cắt thẳng (Kid: "phải phù hợp video chứ không phải ưng là dùng").
# Phong cách (gu đạo diễn) → kiểu chuyển cảnh được phép (bảng tra 3a).
_PC = {g: v.nhip for g, v in gu.hien_tai().dao_dien.phong_cach.items()}     # phong cách đạo diễn → phần nhịp (gu/dao-dien.json)
PHONG_CACH = {g: g for g in _PC}
CHO_PHEP = {g: set(v["kieu"]) for g, v in _PC.items()}
TOI_DA_LOI = {g: v["chu_theo_loi_toi_da"] for g, v in _PC.items()}   # số nhát ở khung chữ theo lời (v10 cũ: 6, mọi gu)
# (nhịp, mẫu lời | None, loại khối | (), kiểu theo thứ tự ưu tiên) — xếp từ mạnh nghĩa nhất
NHIP = tuple((r["nhip"], re.compile(r["mau"], re.I) if r["mau"] else None, tuple(r["khoi"]), tuple(r["kieu"])) for r in _N.bang_nhip)
KIEU_THEO_GU = {g: tuple(sorted(v)) for g, v in CHO_PHEP.items()}   # tương thích chỗ cũ đọc bảng
KIEU_MAC_DINH = tuple(sorted(CHO_PHEP[_N.phong_cach_mac_dinh]))     # gu lạ → bộ êm (không glitch/burst/spin)
SPAN_RIENG = {"slices": 9}                  # slices chạy SAU nhát cắt nên cần nhiều khung hơn (mặc định 5)
SFX_CHUYEN = dict(_N.tieng_chuyen)  # có chuyển động → vút; còn lại cắt im


def chon(cuts, total, doi_y, phu, rng, gap=_CL.cach_s, moi=_CL.moi_s, toi_da=_CL.toi_da, kieu=KIEU, khong_lap=False, dau=_CL.dau_s, cuoi=_CL.cuoi_s):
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


NHIP_AI = dict(_N.nhip_ai)   # nhịp đạo diễn ghi (bảng tra mục 1) → nhịp chuyển cảnh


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


def chon_do_hoa(cuts, total, doi_y, phu, rng, gu=None, cau=None, khoi=None, dau=_DH.dau_s, cuoi=_DH.cuoi_s):
    """Khung thẻ đồ hoạ → [(giây, kiểu, hướng[, span])]: ≤3 nhát (1 nhát/6,5 s), cách ≥4 s, không lặp kiểu,
    kiểu phải hợp nhịp tại nhát đó và nằm trong phong cách của gu; nhát không hợp nhịp nào → không dùng."""
    cho = CHO_PHEP.get(PHONG_CACH.get(gu), set(KIEU_MAC_DINH))
    n = min(_DH.toi_da, int(total / _DH.moi_s))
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
        if any(abs(c - x[0]) < _DH.cach_s for x in out):
            continue
        for _, ten, ks in ds:
            if ten == "doi_doan" and len(out) >= _DH.doi_doan_toi_da:      # đầu câu trơn (không nhịp nào khác) chỉ để bù cho đủ 2 nhát
                continue
            if ten in nhip_da and ten != "doi_doan":    # một nhịp = một nhát hiệu ứng (bảng tra: nhấn ở mọi chỗ là không chỗ nào nổi)
                continue
            con = [k for k in ks if k not in da]
            if con:
                k = rng.choice(con[:_DH.chon_trong_top])          # 2 kiểu hợp nhất của nhịp → đa dạng giữa các video mà vẫn đúng nghĩa
                out.append((round(c, 3), k, rng.choice((-1, 1)), ten)); da.add(k); nhip_da.add(ten)
                break
    out.sort()
    return [(c, k, h) + ((SPAN_RIENG[k],) if k in SPAN_RIENG else ()) for c, k, h, _ in out]
