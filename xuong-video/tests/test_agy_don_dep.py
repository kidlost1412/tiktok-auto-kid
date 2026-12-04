"""02/12 Kid: agy giữ mọi lượt gọi (kèm ảnh/video) → app xoá hội thoại do chính nó tạo, không đụng hội thoại anh tự gõ."""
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

A, B, C = "bbcb6aa7-05fe-4ded-b493-210dc445952d", "10f1d858-622a-4175-8d1c-eea311a628ff", "6a57e70e-1a27-4a34-926f-a74057293df1"
BANG = f"""Saved conversations: 3 (total 1.70 GB)

ID                                    SIZE      MODIFIED          STATUS  TITLE
{A}  377.3 MB  2026-11-30 20:11  idle    (untitled)
{B}  7.3 MB    2026-12-01 22:23  idle    === LỜI DẶN HỆ THỐNG (vai: đạo diễn) ===
  {C}  480.0 KB   2026-11-26  main  # Round 2 review: think wider
"""


class DonDep(unittest.TestCase):
    def test_doc_bang(self):
        self.assertEqual([i for i, _ in tk_agy.doc_ds_hoi_thoai(BANG)], [A, B, C])

    def test_chi_xoa_hoi_thoai_cua_app_va_brain(self):
        with tempfile.TemporaryDirectory() as td:
            goc = Path(td)
            for i in (A, B):
                (goc / "brain" / i).mkdir(parents=True)
                (goc / "conversations").mkdir(exist_ok=True); (goc / "conversations" / f"{i}.db").write_text("")
            goi = []

            def chay(tk, args, timeout):
                goi.append(args)
                return mock.Mock(stdout=BANG if args[:2] == ["conversations", "list"] else "")
            with mock.patch.object(tk_agy, "_chay", side_effect=chay), mock.patch.object(tk_agy, "_goc_cli", return_value=goc):
                self.assertEqual(tk_agy.don_dep({"ma": "a1"}), 1)
            self.assertEqual(goi[1], ["conversations", "clean", "--yes", B])
            self.assertFalse((goc / "brain" / B).exists())
            self.assertTrue((goc / "brain" / A).exists())          # hội thoại không phải của app: giữ nguyên

    def test_id_la_bi_bo_qua(self):
        with mock.patch.object(tk_agy, "_chay") as ch:
            self.assertEqual(tk_agy.xoa_hoi_thoai({"ma": "a1"}, ["", "../x", None]), 0)
            ch.assert_not_called()


if __name__ == "__main__":
    unittest.main()
