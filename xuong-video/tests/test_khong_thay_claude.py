"""Máy không thấy Claude CLI: lỗi phải là câu tiếng Việt chỉ cách cài, không phải "[WinError 2]"."""
import sys
import unittest
from pathlib import Path
from unittest import mock

GOC = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(GOC / "engine"))

import ai  # noqa: E402


class KhongThayClaude(unittest.TestCase):
    def test_bao_cach_cai(self):
        with mock.patch.object(ai, "cfg", lambda: {"duong_dan": {"claude": str(GOC / "khong-co-claude.exe")}, "truc_tiep": False, "claude": {}}), \
             mock.patch.object(ai, "he_thong", lambda vai: "x"):
            with self.assertRaises(RuntimeError) as e:
                ai._goi_1({"ma": "t"}, "vai", "hi", [], "sonnet", "low", 5)
        self.assertIn("npm i -g @anthropic-ai/claude-code", str(e.exception))


if __name__ == "__main__":
    unittest.main()
