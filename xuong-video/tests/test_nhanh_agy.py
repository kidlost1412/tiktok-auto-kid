"""30/11 nhánh Gemini (nhanh_agy): thực đơn hẹp xoay vòng, đề riêng, chốt chặn bảng dựng. Claude giữ nguyên đề cũ. Không gọi AI."""
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

GOC = Path(__file__).resolve().parents[1]
_tmp = tempfile.TemporaryDirectory()
os.environ.setdefault("XUONG_DATA", _tmp.name)
for _p in (str(GOC / "app"), str(GOC / "engine")):
    if _p not in sys.path:
        sys.path.insert(0, _p)

import nhanh_agy as NA  # noqa: E402
import prompt_mau  # noqa: E402

SENTS = [{"words": [{"w": "a"}] * 5}, {"words": [{"w": "b"}] * 5}, {"words": [{"w": "c"}] * 5}]


class TestGacCong(unittest.TestCase):
    def edl(self, khoi, **kw):
        return {"doan": [{"cau": 0, "canh": [{"id": "1", "bo_cuc": "day"}]},
                         {"cau": 1, "canh": [{"id": "2", "bo_cuc": "pip_troi"}]},
                         {"cau": 2, "canh": [{"id": "3", "bo_cuc": "khung_mo"}, {"id": "4", "tu": 12, "bo_cuc": "chia_ngang"}]}],
                "khoi": khoi, **kw}

    def test_vi_tri_bo_tru_pip(self):
        e = self.edl([{"loai": "chu_dap", "tu": 1, "vi_tri": "tren"}, {"loai": "chu_so", "tu": 6, "vi_tri": "tren"},
                      {"loai": "the_qua", "tu": 13, "vi_tri": "duoi"}])
        NA.gac_cong(e, SENTS)
        self.assertNotIn("vi_tri", e["khoi"][0])
        self.assertEqual(e["khoi"][1]["vi_tri"], "duoi")
        self.assertNotIn("vi_tri", e["khoi"][2])

    def test_am_toi_da_2_va_bo_tren_khoi_nhieu_nhip(self):
        e = self.edl([{"loai": "checklist", "tu": 1, "am": "dap"}, {"loai": "chu_dap", "tu": 2, "am": "dap"},
                      {"loai": "chu_so", "tu": 6, "am": "ting"}, {"loai": "chu_gach", "tu": 8, "am": "chup"},
                      {"loai": "chu_tang", "tu": 9, "am": "khong"}])
        NA.gac_cong(e, SENTS)
        self.assertEqual([b.get("am") for b in e["khoi"]], [None, "dap", "ting", None, "khong"])

    def test_am_mo(self):
        e = self.edl([], am_mo="vut_manh")
        NA.gac_cong(e, SENTS)
        self.assertEqual(e["am_mo"], "vut_nhe")
        e = self.edl([{"loai": "x", "tu": 1, "am": "dap"}], am_mo="rit_dia")
        NA.gac_cong(e, SENTS, "chu_theo_loi")
        self.assertNotIn("am_mo", e); self.assertNotIn("am", e["khoi"][0])


class TestThucDon(unittest.TestCase):
    def setUp(self):
        self.td = tempfile.TemporaryDirectory(); self.addCleanup(self.td.cleanup)
        p = mock.patch.object(NA, "_file_xoay", lambda: Path(self.td.name) / "x.json"); p.start(); self.addCleanup(p.stop)

    def ctx(self):
        import bo_cuc as BC
        return {"nhac": ["a"], "bo_cuc": "\n".join(f"- {k}: mô tả" for k in list(BC.DAC_BIET) + ["day"]) + "\nKIỂU ĐẶC BIỆT (...): cũ"}

    def test_xoay_mau_nhac_va_an_kieu(self):
        import bo_cuc as BC
        with mock.patch.object(BC, "kieu_gan", lambda n=6: ["khung_chay"]):
            a = NA.ctx_agy(self.ctx(), "tvc_cao_cap")
            b = NA.ctx_agy(self.ctx(), "tvc_cao_cap")
        self.assertEqual(len(a["mau_nhan"]), 2); self.assertNotEqual(a["mau_nhan"], b["mau_nhan"])
        self.assertNotEqual(a["nhac"], b["nhac"])
        self.assertNotIn("- khung_chay:", a["bo_cuc"])
        self.assertIn("- day:", a["bo_cuc"])
        self.assertEqual(a["bo_cuc"].count("KIỂU ĐẶC BIỆT"), 1)
        self.assertEqual(sum(a["bo_cuc"].count(f"- {k}:") for k in BC.DAC_BIET), 2)

    def test_che_do_chuyen(self):
        with mock.patch.dict(os.environ, {"XUONG_AGY_CHUYEN": "mem"}):
            c = NA.ctx_agy(self.ctx(), "chuyen_gia_tin_nhanh")
        self.assertNotIn("cat", c["chuyen_canh"])
        with mock.patch.dict(os.environ, {"XUONG_AGY_CHUYEN": "cat"}):
            c = NA.ctx_agy(self.ctx(), "chuyen_gia_tin_nhanh")
        self.assertEqual(c["chuyen_canh"][0], "cat")


class TestDe(unittest.TestCase):
    def test_de_agy_co_dang_ky_va_khong_mau_vi_tri(self):
        self.assertIn("dao-dien-agy", prompt_mau.VAI)
        t = (GOC / "prompt" / "dao-dien-agy.md").read_text(encoding="utf-8")
        self.assertNotIn('"vi_tri":"giua"', t)
        self.assertNotIn('"am":"<tuỳ chọn>"', t)
        self.assertIn("{{luat_chuyen}}", t)

    def test_chu_theo_loi_cat_phan_am(self):
        import dao_dien as dd
        mau = (GOC / "prompt" / "dao-dien-agy.md").read_text(encoding="utf-8")
        cat = dd._RE_PHAN_AM_AGY.sub("\nX\n", mau, count=1)
        self.assertNotIn("luật cứng", cat); self.assertIn("=== GU CỦA BẠN", cat)


if __name__ == "__main__":
    unittest.main()
