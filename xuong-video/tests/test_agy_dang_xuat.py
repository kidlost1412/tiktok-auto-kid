"""17/12 Kid: bấm Đăng nhập Antigravity phải bắt đầu lại từ đầu (thoát Gmail cũ); lỗi trên thẻ phải đọc được (không phải mẩu link)."""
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

KHONG_DU = """⚠ Eligibility Check
  ⎿  Eligibility check failed: Your current account is not eligible for Antigravity. Verify your
     account to continue.
     https://accounts.google.com/v3/signin/continue?plt=
     AKgnsbu5qS4y7YmBn10O3iNRDtmPBh5rIcJDgmZoD_vIjFQyGf_AUJy9qLk5xhPthaskKt_UsICf1A2Q84lIhmBoWU4RLJ
     gemini-code-assist/auth/auth_success_gemini&sarp=1&scc=1&flowName=GlifWebSignIn&authuser"""


class DangXuat(unittest.TestCase):
    def test_loi_de_doc(self):
        self.assertEqual(tk_agy.loi_de_doc(KHONG_DU), tk_agy.KHONG_DU_DK)
        r = tk_agy.loi_de_doc("Request failed: quota exceeded\nsee https://x.y/z?a=1\nAKgnsbu5qS4y7YmBn10O3iNRDtmPBh5rIcJDgmZoD_vIjF")
        self.assertEqual(r, "Request failed: quota exceeded see")
        self.assertEqual(tk_agy.loi_de_doc(""), "agy không trả lời")

    def test_dang_xuat_cat_file_khong_xoa(self):
        with tempfile.TemporaryDirectory() as d, mock.patch.object(tk_agy, "quen") as quen:
            goc = Path(d) / ".gemini" / "antigravity-cli"
            (goc / "cache").mkdir(parents=True)
            for rel in ("antigravity-oauth-token", "cache/default_project_id.txt", "cache/onboarding.json", "history.jsonl"):
                (goc / rel).write_text("x")
            self.assertTrue(tk_agy.dang_xuat({"ma": "a4", "thu_muc": d}))
            self.assertFalse(tk_agy.co_file_dang_nhap(d))
            self.assertTrue((goc / "history.jsonl").is_file())                     # lịch sử hội thoại giữ nguyên
            self.assertEqual(len(list((goc / "_dang-xuat").rglob("antigravity-oauth-token"))), 1)   # cất, không xoá
            quen.assert_called_once_with("a4")
            self.assertFalse(tk_agy.dang_xuat({"ma": "a1", "thu_muc": None}))       # đăng nhập chính của máy: không đụng

    def test_nhan_file_dang_nhap_ten_moi(self):
        with tempfile.TemporaryDirectory() as d, mock.patch.object(tk_agy, "quen"):
            goc = Path(d) / ".gemini" / "antigravity-cli"; goc.mkdir(parents=True)
            self.assertFalse(tk_agy.co_file_dang_nhap(d))
            (goc / "antigravity-oauth-token-unified").write_text("x"); (goc / "antigravity-oauth-token-unified-session").write_text("")
            self.assertTrue(tk_agy.co_file_dang_nhap(d))                            # agy mới lưu tên -unified
            tk_agy.dang_xuat({"ma": "a4", "thu_muc": d})
            self.assertFalse(tk_agy.co_file_dang_nhap(d))
            self.assertFalse((goc / "antigravity-oauth-token-unified-session").exists())


if __name__ == "__main__":
    unittest.main()
