"""30/11 sửa chung (Claude + Gemini): "am" của đạo diễn không đi vòng van chặn; 6 khối chu_* có tiếng riêng;
không 2 tiếng tiền/còi sát nhau; đoạn có ô quà / đoạn chốt chia_doi → chia_ngang (không mất quà, khối chốt có chỗ)."""
import random
import unittest
from unittest import mock

try:
    from tests.test_sfx_moi import Nen, kh, SFX  # noqa: F401  (Nen dựng kho âm thật trong thư mục tạm)
except ImportError:
    from test_sfx_moi import Nen, kh, SFX  # noqa: F401
import bo_cuc as BC


class TestAmDaoDien(Nen):
    def test_am_tren_checklist_bi_bo_qua_giu_nhip(self):
        ev = self.lich([kh("checklist", 2, 6, n=3, am="vut_manh")])
        self.assertFalse(any(e["nhom"] == "vut_manh" for e in ev))
        self.assertGreaterEqual(len([e for e in ev if e.get("cum", "").startswith("hang")]), 2)

    def test_am_sai_can_loi_neu_cai_sai(self):
        ev = self.lich([kh("chu_dap", 2, 4, text="BÓN ĐỀU TAY", am="sai")])
        self.assertFalse(any(e["nhom"] == "sai" for e in ev))
        ev = self.lich([kh("chu_dap", 2, 4, text="ĐỪNG BÓN LIỀU", am="sai")])
        self.assertTrue(any(e["nhom"] == "sai" for e in ev))

    def test_am_nang_bi_cat_ngan(self):
        ev = self.lich([kh("chu_dap", 2, 4, text="X", am="dap")])
        self.assertTrue(all(e["dai"] <= 0.5 for e in ev if e["nhom"] == "dap"))


class TestChuLon(Nen):
    def test_sau_khoi_chu_lon_co_tieng_rieng(self):
        for L in ("chu_dap", "chu_so", "chu_mat_na", "chu_tang", "chu_gach", "chu_nghieng"):
            xs = SFX._khoi(kh(L, 3, 5, text="10 NGÀY"), {"rng": random.Random(1), "ui": "tick"})
            self.assertTrue(xs, L)
            self.assertNotIn("chưa có ánh xạ", " ".join(x["ly_do"] for x in xs), L)
            self.assertLessEqual(max(x["uu"] for x in xs), 2, L)


class TestKhongLapTienCoi(Nen):
    def test_hai_tieng_tien_sat_nhau_chi_giu_mot(self):
        b = kh("nut_gio_hang", 15, 19, t_am=16.5)
        b["tien_t"] = 17.5
        ev = self.lich([kh("hook_dap", 0.2, 2), b], total=20)
        self.assertEqual(len([e for e in ev if e["nhom"] == "tien"]), 1)


def canh(i, **kw):
    return {"id": i, "file": i + ".mp4", "tu": 0, "den": 5, "dep": [0, 5], **kw}


class TestBoCucQua(unittest.TestCase):
    def test_chia_doi_co_qua_nguoi_toan_doi_chia_ngang(self):
        nguoi = canh("A1", soat={"mat": 1}, co_canh="trung")
        segs = [{"shot": canh("C0"), "dur": 2.0, "bo_cuc": "day", "phu_shots": []},
                {"shot": nguoi, "dur": 2.5, "bo_cuc": "chia_doi", "phu_shots": [canh("Q-1")]}]
        L, ghi = BC.ep_bo_cuc(segs, [s["bo_cuc"] for s in segs], random.Random(1))
        self.assertEqual(L[-1], "chia_ngang")
        self.assertEqual(segs[-1]["phu_shots"][0]["id"], "Q-1")

    def test_doan_chot_chia_doi_doi_chia_ngang(self):
        segs = [{"shot": canh("C0"), "dur": 2.0, "bo_cuc": "day", "phu_shots": []},
                {"shot": canh("C1"), "dur": 2.5, "bo_cuc": "chia_doi", "phu_shots": [canh("C2")]}]
        L, _ = BC.ep_bo_cuc(segs, [s["bo_cuc"] for s in segs], random.Random(1))
        self.assertEqual(L[-1], "chia_ngang")


if __name__ == "__main__":
    unittest.main()
