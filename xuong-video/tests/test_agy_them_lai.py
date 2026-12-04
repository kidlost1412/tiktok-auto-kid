"""02/12 Kid: lỡ bấm "Bỏ" một tài khoản Antigravity → thư mục còn đăng nhập; bấm "Thêm tài khoản" là nhận lại đúng thư mục đó."""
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

import tk_agy  # noqa: E402


def dang_nhap(d):
    f = Path(d) / ".gemini" / "antigravity-cli" / "antigravity-oauth-token"
    f.parent.mkdir(parents=True, exist_ok=True); f.write_text("{}")


class ThemLai(unittest.TestCase):
    def setUp(self):
        self.td = tempfile.TemporaryDirectory(); self.hub = Path(self.td.name)
        self.p = [mock.patch.object(tk_agy, "HUB", self.hub), mock.patch.object(tk_agy, "quen"),
                  mock.patch.object(tk_agy.Path, "home", return_value=self.hub / "home")]
        for x in self.p:
            x.start()

    def tearDown(self):
        for x in self.p:
            x.stop()
        self.td.cleanup()

    def test_nhan_lai_thu_muc_con_dang_nhap(self):
        goc = self.hub / "tai-khoan-agy"
        (goc / "a3").mkdir(parents=True)            # thư mục trống (chưa từng đăng nhập) → không nhận
        dang_nhap(goc / "a4")
        dang_nhap(goc / "a5")
        c = {"tai_khoan_agy": [{"ma": "a1", "ten": "1", "thu_muc": None}, {"ma": "a5", "ten": "moi", "thu_muc": str(goc / "a5")}]}
        ma = tk_agy.them(c, "nong duoc")
        self.assertEqual(ma, "a4")
        self.assertEqual(c["tai_khoan_agy"][-1]["thu_muc"], str(goc / "a4"))
        ma2 = tk_agy.them(c, "moi nua")              # hết thư mục mồ côi → tạo mới, không đụng a3/a4/a5
        self.assertNotIn(ma2, ("a3", "a4", "a5"))
        self.assertEqual(c["tai_khoan_agy"][-1]["thu_muc"], str(goc / ma2))


if __name__ == "__main__":
    unittest.main()
