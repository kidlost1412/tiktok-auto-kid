"""02/12 Kid: chữ GSAP có lựa chọn "đan xen" — khoảng nửa số video dùng GSAP, nửa còn lại kiểu mặc định."""
import os
import random
import sys
import tempfile
import unittest
from pathlib import Path

GOC = Path(__file__).resolve().parents[1]
_tmp = tempfile.TemporaryDirectory()
os.environ.setdefault("XUONG_DATA", _tmp.name)
for _p in (str(GOC / "app"), str(GOC / "engine")):
    if _p not in sys.path:
        sys.path.insert(0, _p)

import dung_remotion as DR  # noqa: E402


class TestDanXen(unittest.TestCase):
    def test_tat_va_bat(self):
        self.assertEqual(DR.dong_chu_video(7, ""), "")
        self.assertEqual(DR.dong_chu_video(8, "gsap"), "gsap")
        self.assertEqual(DR.dong_chu_video(8, "la"), "")

    def test_dan_xen_khoang_nua_va_on_dinh_theo_seed(self):
        r = random.Random(1)
        seeds = [r.randint(1, 10**9) for _ in range(400)]
        n = sum(DR.dong_chu_video(s, "dan_xen") == "gsap" for s in seeds)
        self.assertTrue(150 < n < 250, n)
        self.assertEqual({DR.dong_chu_video(seeds[0], "dan_xen") for _ in range(5)}.__len__(), 1)   # dựng lại cùng video → cùng kiểu


if __name__ == "__main__":
    unittest.main()
