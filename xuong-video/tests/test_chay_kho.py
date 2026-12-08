"""08/12 Pha 1 tách gu: phát lại bộ mẫu chạy khô phải giống từng byte bản vàng (chuyển gu ra gói không được đổi đầu ra).
Bộ mẫu nằm ngoài repo (máy Kid); không có → bỏ qua."""
import os
import sys
import unittest
from pathlib import Path

GOC = Path(__file__).resolve().parents[1]
MAU = Path(os.environ.get("XUONG_CHAY_KHO", "P:/_thu-dot1/chay-kho"))
sys.path.insert(0, str(GOC / "engine"))


@unittest.skipUnless((MAU / "vang").is_dir(), f"không có bộ mẫu {MAU}")
class ChayKhoTest(unittest.TestCase):
    def test_giong_ban_vang(self):
        import chay_kho
        self.assertEqual(chay_kho.chay(MAU), 0)


if __name__ == "__main__":
    unittest.main()
