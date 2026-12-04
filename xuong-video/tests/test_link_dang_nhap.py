"""02/12 Kid: link đăng nhập agy / codex in trong cmd → app đọc ra để anh copy (link dài bị ngắt dòng ở mép cửa sổ)."""
import os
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

import doc_console as D  # noqa: E402

MAN_AGY = """ Your browser should open automatically. If not:
 https://accounts.google.com/o/oauth2/auth?access_type=offline&client_id=107-abc
 def.apps.googleusercontent.com&code_challenge=XYZ&redirect_uri=https%3A%2F%2Fanti
 gravity.google%2Foauth-callback&state=ptjk
 Copy and paste the URL or click on the link below:
 ────────────
 → Click here to authenticate"""

MAN_CODEX = """Starting local login server on http://localhost:1455.
If your browser did not open, navigate to this URL to authenticate:

https://auth.openai.com/oauth/authorize?response_type=code&client_id=app_X&redirect_uri=http%3A%2F%2Flocalhost%3A1455%2Fauth%2Fcallback&state=s1

On a remote or headless machine? Use `codex login --device-auth` instead."""


class TestLink(unittest.TestCase):
    def test_agy_noi_dong_bi_ngat(self):
        self.assertEqual(D.tim_link(MAN_AGY, ["accounts.google.com"]),
                         "https://accounts.google.com/o/oauth2/auth?access_type=offline&client_id=107-abcdef.apps.googleusercontent.com"
                         "&code_challenge=XYZ&redirect_uri=https%3A%2F%2Fantigravity.google%2Foauth-callback&state=ptjk")

    def test_codex_mot_dong(self):
        self.assertTrue(D.tim_link(MAN_CODEX, ["auth.openai.com"]).endswith("state=s1"))

    def test_sai_host_hoac_chua_co_link(self):
        self.assertIsNone(D.tim_link(MAN_CODEX, ["accounts.google.com"]))
        self.assertIsNone(D.tim_link(" Select login method:\n > 1. Google OAuth", ["accounts.google.com"]))


if __name__ == "__main__":
    unittest.main()
