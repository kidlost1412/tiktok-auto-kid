"""19/12 Kid: đổi khoá ElevenLabs trong app phải dùng ngay, không cần tắt app mở lại."""
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

GOC = Path(__file__).resolve().parents[1]
os.environ.setdefault("XUONG_DATA", tempfile.mkdtemp())
sys.path.insert(0, str(GOC / "engine"))

import giong  # noqa: E402


class DoiKhoa(unittest.TestCase):
    def test_client_theo_khoa_moi(self):
        khoa = ["k-cu"]
        with mock.patch.object(giong, "_khoa_giong", lambda: khoa[0]), \
                mock.patch.object(giong, "ElevenLabs", lambda api_key, timeout: ("client", api_key)), \
                mock.patch.object(giong, "_client", None):
            self.assertEqual(giong.client(), ("client", "k-cu"))
            self.assertIs(giong.client(), giong.client())            # cùng khoá → giữ client cũ
            khoa[0] = "k-moi"
            self.assertEqual(giong.client(), ("client", "k-moi"))


if __name__ == "__main__":
    unittest.main()
