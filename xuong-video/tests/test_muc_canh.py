"""04/12 Kid: nút "Số cảnh cho đạo diễn chọn" — mỗi mức đặt cả số cảnh/câu lẫn số tờ ảnh."""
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


class MucCanh(unittest.TestCase):
    def chay(self, cfg, nao="agy"):
        with mock.patch.object(DD, "cfg_hub", return_value=cfg), mock.patch.object(DD, "nao_ai", return_value=nao):
            return DD.moi_cau(), DD.toi_da_to(), DD.max_anh()

    def test_mac_dinh_giu_nhu_cu(self):
        self.assertEqual(self.chay({})[:2], (6, 4))
        self.assertEqual(self.chay({}, "claude")[:2], (6, 6))

    def test_moi_muc_du_to_cho_so_canh(self):
        for muc, (mc, to) in DD.MUC_CANH.items():
            m, t, anh = self.chay({"dao_dien": {"ung_vien_moi_cau": mc, "so_to": to}})
            self.assertEqual((m, t), (mc, to), muc)
            self.assertGreaterEqual(anh, mc * 4, muc)        # ít nhất đủ ảnh cho ~4 câu đầy đủ ở mức này

    def test_so_to_vuot_tran_bi_chan(self):
        self.assertEqual(self.chay({"dao_dien": {"so_to": 99}})[1], DD.TOI_DA_TO_SHEET)


if __name__ == "__main__":
    unittest.main()
