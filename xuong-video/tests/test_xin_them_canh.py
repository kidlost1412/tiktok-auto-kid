"""04/12 Kid: đạo diễn xin thêm cảnh — mô tả cảnh cần, máy lục cả kho, gửi thêm tờ ảnh, đạo diễn chọn lại (1 lượt AI, chỉ khi xin)."""
import json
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

import dao_dien as DD  # noqa: E402


def canh(i, mo):
    return {"id": i, "mo_ta": mo, "soat": {"ghi": mo, "dep": 3}, "vai_tro": [], "dai": 3.0}


KHO = [canh("0001", "Người đàn ông cầm chai giơ lên nói vào máy"),
       canh("0002", "Cận cảnh cây cà phê con có vài lá vàng mép nâu"),
       canh("0003", "Tay rót dịch từ chai ra nắp rồi đổ vào bình phun"),
       canh("0004", "Toàn cảnh vườn tiêu buổi sáng")]
CAU = [{"text": "Lá vàng mép là do rễ yếu"}, {"text": "Pha một nắp với nước"}]


class XinThem(unittest.TestCase):
    def test_doc_yeu_cau_loc_rac(self):
        e = {"xin_them": [{"cau": 0, "tim": "lá vàng mép"}, {"cau": 0, "tim": "trùng câu"}, {"cau": 9, "tim": "câu không có"},
                          {"cau": 1, "tim": "ngắn"}, "rác", {"cau": "x", "tim": "sai số câu"}]}
        self.assertEqual(DD.doc_xin_them(e, 2), [{"cau": 0, "tim": "lá vàng mép"}])
        self.assertEqual(DD.doc_xin_them({"xin_them": "không phải list"}, 2), [])

    def test_tim_dung_canh_va_bo_canh_da_thay(self):
        tim = DD.tim_ca_kho([{"cau": 0, "tim": "cận lá cà phê vàng mép"}, {"cau": 1, "tim": "rót từ chai ra nắp đổ vào bình"}],
                            CAU, KHO, da_thay={"0001"})
        self.assertEqual(tim[0][0], "0002")
        self.assertEqual(tim[1][0], "0003")
        self.assertNotIn("0001", tim[0] + tim[1])
        self.assertFalse(set(tim[0]) & set(tim[1]))          # một cảnh chỉ ở một yêu cầu

    def chay(self, edl, tra_loi=None, loi=None):
        goi = mock.Mock(side_effect=loi) if loi else mock.Mock(return_value=(tra_loi, {}))
        with mock.patch.object(DD, "goi", goi), mock.patch.object(DD, "to_ung_vien", return_value=["to-them.jpg"]), \
                mock.patch.object(DD, "cfg_hub", return_value={}):
            return DD.vong_xin_them(edl, "sp", CAU, KHO, ["0001"], {}, "ĐỀ", ["to1.jpg"], "gu", "w"), goi

    def test_khong_xin_thi_khong_goi_them(self):
        e, goi = self.chay({"doan": [{"cau": 0, "canh": [{"id": "0001"}]}]})
        goi.assert_not_called()
        self.assertNotIn("_xin_them", e)

    def test_xin_thi_goi_lai_mot_lan_kem_to_moi(self):
        vong2 = json.dumps({"doan": [{"cau": 0, "canh": [{"id": "0002"}]}, {"cau": 1, "canh": [{"id": "0003"}]}]})
        e, goi = self.chay({"doan": [{"cau": 0, "canh": [{"id": "0001"}]}], "xin_them": [{"cau": 0, "tim": "cận lá cà phê vàng mép"}],
                            "_boi": {"met": {}}}, vong2)
        goi.assert_called_once()
        p2, anh = goi.call_args[0][1], goi.call_args.kwargs["anh"]
        self.assertIn("0002", p2); self.assertIn("BẢNG DỰNG VÒNG 1", p2)
        self.assertEqual(anh, ["to1.jpg", "to-them.jpg"])
        self.assertEqual(e["doan"][0]["canh"][0]["id"], "0002")
        self.assertEqual(e["_xin_them"][0]["dung"], 1)
        self.assertIn("_boi", e)                              # khoá nội bộ vòng 1 giữ lại
        self.assertNotIn("xin_them", e)

    def test_vong_2_loi_giu_vong_1(self):
        e, _ = self.chay({"doan": [{"cau": 0, "canh": [{"id": "0001"}]}], "xin_them": [{"cau": 0, "tim": "cận lá cà phê vàng mép"}]},
                         loi=RuntimeError("hết hạn mức"))
        self.assertEqual(e["doan"][0]["canh"][0]["id"], "0001")
        self.assertIn("loi", e["_xin_them"][0])

    def test_tat_trong_cai_dat(self):
        with mock.patch.object(DD, "cfg_hub", return_value={"dao_dien": {"xin_them": False}}), mock.patch.object(DD, "goi") as goi:
            e = DD.vong_xin_them({"doan": [], "xin_them": [{"cau": 0, "tim": "lá vàng mép"}]}, "sp", CAU, KHO, [], {}, "", [], "gu", "w")
        goi.assert_not_called()
        self.assertNotIn("xin_them", e)


if __name__ == "__main__":
    unittest.main()
