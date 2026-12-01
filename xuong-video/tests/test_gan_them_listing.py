"""Gắn nhiều listing Shop vào 1 sản phẩm hub: không tạo trùng, không ghi đè kho/ảnh."""
import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

AQ = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(AQ / "app"), str(AQ / "engine")]
import server  # noqa: E402


def _doc(tmp, ma):
    return json.loads((tmp / "san-pham" / ma / "san-pham.json").read_text(encoding="utf-8"))


class GanThemListingTest(unittest.TestCase):
    def setUp(self):
        self.td = tempfile.TemporaryDirectory(); self.addCleanup(self.td.cleanup)
        self.tmp = Path(self.td.name)
        for p in (mock.patch.object(server, "HUB", self.tmp), mock.patch.object(server.anh_sp, "dat_tu_shop", lambda ma, sid: (None, "tắt"))):
            p.start(); self.addCleanup(p.stop)

    def test_them_vao_chi_gan_listing(self):
        r = server.tao_san_pham({"ten": "TC01", "kho": "P:\kho tc01", "shop_id": "111"})
        self.assertTrue(r["ok"]); self.assertEqual(r["ma"], "tc01")
        self.assertEqual(server.tao_san_pham({"them_vao": "tc01", "shop_id": "222"}), {"ok": True, "ma": "tc01", "gan_them": True})
        sp = _doc(self.tmp, "tc01")
        self.assertEqual((sp["shop_product_id"], sp["shop_product_ids"], sp["kho_video"]), ("111", ["222"], "P:\kho tc01"))
        self.assertEqual(server.ds_shop_cua(sp), ["111", "222"])

    def test_trung_ten_khong_ghi_de(self):
        server.tao_san_pham({"ten": "TC01", "kho": "P:\kho tc01", "shop_id": "111"})
        r = server.tao_san_pham({"ten": "TC01", "kho": "P:\kho khac", "shop_id": "222"})
        self.assertFalse(r["ok"]); self.assertEqual(r["trung"], "tc01")
        sp = _doc(self.tmp, "tc01")
        self.assertEqual((sp["shop_product_id"], sp["kho_video"]), ("111", "P:\kho tc01"))

    def test_doi_listing_chinh_giu_cac_listing_khac(self):
        sp = {"shop_product_id": "111", "shop_product_ids": ["222"]}
        server.dat_shop_chinh(sp, "333")
        self.assertEqual((sp["shop_product_id"], sorted(sp["shop_product_ids"])), ("333", ["111", "222"]))
        server.dat_shop_chinh(sp, "222")
        self.assertEqual((sp["shop_product_id"], sorted(sp["shop_product_ids"])), ("222", ["111", "333"]))

    def test_sp_theo_shop(self):
        server.tao_san_pham({"ten": "TC01", "shop_id": "111"})
        server.tao_san_pham({"them_vao": "tc01", "shop_id": "222"})
        server.tao_san_pham({"ten": "Kho chung", "loai": "kho-chung"})
        self.assertEqual(server.sp_theo_shop(), {"111": [("tc01", "TC01")], "222": [("tc01", "TC01")]})


if __name__ == "__main__":
    unittest.main()
