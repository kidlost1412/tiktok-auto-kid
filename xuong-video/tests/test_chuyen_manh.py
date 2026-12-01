"""Chọn nhát cắt chuyển cảnh mạnh (khung chữ theo lời). Hàm thuần, không ffmpeg."""
import os, random, sys, tempfile, unittest
from pathlib import Path

os.environ.setdefault("XUONG_DATA", tempfile.mkdtemp(prefix="xv-test-"))
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "engine"))

from chon_chuyen_manh import chon, chon_do_hoa, nhip_tai, KIEU, KIEU_THEO_GU, KIEU_MAC_DINH, CHO_PHEP, PHONG_CACH   # noqa: E402

CUTS = [0.3, 1.2, 2.5, 3.9, 5.1, 6.6, 8.0, 9.4, 10.8, 12.2, 13.5, 15.0, 16.4, 17.8, 19.2, 20.4, 21.0]


class ChonManh(unittest.TestCase):
    def test_gioi_han(self):
        for seed in range(20):
            r = chon(CUTS, 21.0, [5.1, 12.2], [8.0], random.Random(seed))
            self.assertLessEqual(len(r), 6)
            ts = [x[0] for x in r]
            self.assertTrue(all(b - a >= 2.0 for a, b in zip(ts, ts[1:])))
            self.assertTrue(all(0.5 <= t <= 19.5 for t in ts))
            self.assertTrue(all(a[1] != b[1] for a, b in zip(r, r[1:])))
            self.assertTrue(all(x[1] in KIEU and x[2] in (-1, 1) for x in r))

    def test_uu_tien_cho_doi_y(self):
        r = chon(CUTS, 21.0, [5.1], [], random.Random(1))
        self.assertIn(5.1, [x[0] for x in r])

    def test_video_ngan(self):
        self.assertEqual(len(chon(CUTS, 6.0, [], [], random.Random(1))), 1)
        self.assertEqual(chon([0.2, 3.9], 4.0, [], [], random.Random(1)), [])

    def test_co_dinh_theo_seed(self):
        self.assertEqual(chon(CUTS, 21.0, [5.1], [], random.Random("7-ccm")), chon(CUTS, 21.0, [5.1], [], random.Random("7-ccm")))


CAU = [(0.0, "Rau mới trồng ba ngày đã vội bón phân"), (3.9, "Rễ non dễ xót, cây còi cọc"), (8.0, "Đợi đúng bảy ngày rồi phun"),
       (12.2, "Pha một nắp cho bình mười sáu lít"), (15.0, "Rau xanh lại, ra rễ trắng"), (17.8, "Đặt một can tặng chai kích rễ")]
KHOI = [(0.4, "hook_dap"), (8.0, "chu_so"), (17.8, "the_qua")]


class ChonDoHoa(unittest.TestCase):
    """Bảng tra 01/12 mục 3a: kiểu theo nhịp tại nhát cắt + phong cách của gu; không hợp thì cắt thẳng."""
    def test_gioi_han_va_khong_lap(self):
        for gu in list(KIEU_THEO_GU) + [None, "gu_la"]:
            ds = KIEU_THEO_GU.get(gu, KIEU_MAC_DINH)
            for seed in range(30):
                r = chon_do_hoa(CUTS, 20.0, [3.9, 8.0, 12.2, 15.0], [8.0, 17.8], random.Random(seed), gu, CAU, KHOI)
                ts = [x[0] for x in r]
                self.assertTrue(1 <= len(r) <= 3, (gu, r))
                self.assertTrue(all(b - a >= 4.0 for a, b in zip(ts, ts[1:])))
                self.assertTrue(all(0.5 <= t <= 18.5 for t in ts))
                ks = [x[1] for x in r]
                self.assertEqual(len(set(ks)), len(ks))
                self.assertTrue(all(k in ds for k in ks), (gu, ks))

    def test_kieu_dung_nhip(self):
        for seed in range(40):
            for c, k, *_ in chon_do_hoa(CUTS, 20.0, [3.9, 8.0, 12.2, 15.0], [], random.Random(seed), "viral_soi_dong", CAU, KHOI):
                hop = {x for _, ks in nhip_tai(c, CAU, KHOI, [3.9, 8.0, 12.2, 15.0]) for x in ks}
                self.assertIn(k, hop, (c, k))
                if k == "glitch":
                    self.assertTrue(any(t == "van_de" for t, _ in nhip_tai(c, CAU, KHOI, [])))

    def test_glitch_burst_spin_khong_o_gu_sang(self):
        for seed in range(40):
            ks = {x[1] for x in chon_do_hoa(CUTS, 20.0, [3.9, 8.0, 12.2, 15.0], [], random.Random(seed), "tvc_cao_cap", CAU, KHOI)}
            self.assertFalse(ks & {"glitch", "burst", "spin", "warp", "stripes"})

    def test_khong_nhip_khong_chuyen(self):
        cau = [(0.0, "abc"), (6.6, "xyz")]
        self.assertEqual(chon_do_hoa(CUTS, 20.0, [], [], random.Random(1), "viral_soi_dong", cau, []), [])

    def test_nuoc_moi_co_ripple(self):
        self.assertIn("ripple", {k for _, ks in nhip_tai(12.2, CAU, KHOI, []) for k in ks})
        self.assertNotIn("ripple", {k for _, ks in nhip_tai(3.9, CAU, KHOI, []) for k in ks})

    def test_nhip_dao_dien_ghi(self):
        cau = [(0.0, "abc"), (6.6, "xyz", "qua"), (12.2, "uvw", "chot")]
        self.assertEqual([t for t, _ in nhip_tai(6.6, cau, [], [])], ["qua"])
        self.assertEqual(nhip_tai(12.2, cau, [], []), [])
        r = chon_do_hoa(CUTS, 20.0, [], [], random.Random(2), "viral_soi_dong", cau, [])
        self.assertEqual([(x[0], x[1] in ("burst", "flash")) for x in r], [(6.6, True)])

    def test_nhac_nen_theo_khung(self):
        import ekip
        self.assertFalse(any(ekip.co_nhac_nen("chu_theo_loi", random.Random(s)) for s in range(30)))
        co = [ekip.co_nhac_nen("the_do_hoa", random.Random(s)) for s in range(60)]
        self.assertTrue(any(co) and not all(co))

    def test_nhip_cau_tu_bang(self):
        import ekip
        self.assertEqual(ekip.nhip_cau({"doan": [{"cau": 0, "nhip": "mo"}, {"cau": 1, "nhip": "la"}, {"cau": "2", "nhip": "qua"}, "x"]}), {0: "mo", 2: "qua"})

    def test_slices_co_span(self):
        for seed in range(60):
            for x in chon_do_hoa(CUTS, 20.0, [3.9, 12.2, 15.0], [], random.Random(seed), "tvc_cao_cap", CAU, KHOI):
                self.assertEqual(len(x) == 4, x[1] == "slices")

    def test_video_ngan(self):
        self.assertEqual(chon_do_hoa([0.2, 3.9], 4.0, [], [], random.Random(1)), [])

    def test_chu_theo_loi_khong_doi(self):
        self.assertEqual(chon(CUTS, 21.0, [5.1], [], random.Random(3)), chon(CUTS, 21.0, [5.1], [], random.Random(3), kieu=KIEU, khong_lap=False))


if __name__ == "__main__":
    unittest.main()
