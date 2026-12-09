"""SÀN CHUẨN (tách gu 08/12): phần "làm cho chuẩn" máy luôn giữ — gói gu chỉ chỉnh mức trong khoảng, không tắt được.
"<mảng>.<khoá>[.<khoá con>]": (thấp, cao); None = không chặn phía đó. gu.nap kẹp mọi giá trị gói theo bảng này.
Thêm dòng khi chuyển một núm có sàn chuẩn sang gói (bảng đầy đủ: tach-gu/PHA-0 §2.2)."""
# Vùng an toàn của chữ trên khung 1080×1920 (trên: thanh tên kênh; dưới: caption + nút giỏ TikTok). Remotion kẹp chữ đúng khoảng này
# (ChuLon/ChuGsap*.tsx: 230 … 1590 — pha 3 cho tsx đọc chung); đặt chữ và giám khảo dùng cùng số.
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
