"""Trạng thái "đã hẹn" của video (app báo POST /trypost/videos/{id}/da-hen): lưu, da-dang ghi đè, nha xoá, không bị lấy lại,
danh sách video của giao diện có sẵn trạng thái đăng + giữ chỗ. Dữ liệu trong thư mục tạm, không gọi AI / ffmpeg."""
import datetime
import json
import os
import sys
import tempfile
import threading
import unittest
import urllib.error
import urllib.request
from http.server import ThreadingHTTPServer
from pathlib import Path
from unittest import mock

GOC = Path(__file__).resolve().parents[1]
_tmp = tempfile.TemporaryDirectory()
os.environ.setdefault("XUONG_DATA", _tmp.name)
for _p in (str(GOC / "app"), str(GOC / "engine")):
    if _p not in sys.path:
        sys.path.insert(0, _p)

import cong_trypost  # noqa: E402
import tu_dong  # noqa: E402
from duong_dan import kem  # noqa: E402

LUC = (datetime.datetime.now() + datetime.timedelta(hours=3)).replace(microsecond=0).isoformat()


def ghi(f, obj):
    f.parent.mkdir(parents=True, exist_ok=True)
    f.write_text(json.dumps(obj, ensure_ascii=False), encoding="utf-8")


class DaHenTest(unittest.TestCase):
    KHOA = "khoa-thu"

    def setUp(self):
        self.d = Path(tempfile.mkdtemp()); self.ra = self.d / "ra"; self.ls = self.d / "lich-su"; self.ls.mkdir()
        self.hom_nay = datetime.date.today().isoformat()
        cfg = {"duong_dan": {"ra": str(self.ra)}, "trypost": {"khoa": self.KHOA}, "tu_duyet": {"bat": True}}
        self.ps = [mock.patch.object(cong_trypost, "cfg", lambda: cfg), mock.patch.object(cong_trypost, "LS", self.ls),
                   mock.patch.object(cong_trypost, "F_GIU", self.ls / "g.json"), mock.patch.object(cong_trypost, "HUB", self.d),
                   mock.patch.object(tu_dong, "cfg", lambda: cfg), mock.patch.object(tu_dong, "LS", self.ls)]
        for p in self.ps:
            p.start()
        for ten in ("a_1", "a_2", "a_3"):
            v = self.ra / self.hom_nay / f"{ten}.mp4"; v.parent.mkdir(parents=True, exist_ok=True); v.write_bytes(b"x")
            ghi(kem(v, ".json", ghi=True), {"ma": "a"})
        ghi(self.ls / "danh-gia.json", {f"a_{i}.mp4": {"ket_qua": "dat"} for i in (1, 2, 3)})
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), cong_trypost.H)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        self.url = f"http://127.0.0.1:{self.srv.server_address[1]}"

    def tearDown(self):
        self.srv.shutdown(); self.srv.server_close()
        for p in self.ps:
            p.stop()

    def goi(self, duong, body=None):
        rq = urllib.request.Request(self.url + duong, data=None if body is None else json.dumps(body).encode(), headers={"X-Key": self.KHOA})
        try:
            with urllib.request.urlopen(rq, timeout=10) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read())

    def ids(self, status="ung", may=None):
        return sorted(v["id"] for v in cong_trypost.ds_video(status, may))

    def test_da_hen_luu_kenh_gio_link(self):
        st, r = self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@shop1", "luc": LUC, "link": "https://www.tiktok.com/@shop1/video/1", "may": "m1"})
        self.assertEqual((st, r), (200, {"ok": True}))
        t = cong_trypost.trang_thai_dang()["a_1"]
        self.assertEqual((t["trang_thai"], t["kenh"], t["luc"], t["link"], t["may"]), ("da_hen", "@shop1", LUC, "https://www.tiktok.com/@shop1/video/1", "m1"))
        self.assertEqual([v["id"] for v in cong_trypost.ds_video("da_hen")], ["a_1"])
        self.assertEqual(cong_trypost.ds_video("da_hen")[0]["trang_thai_dang"], "da_hen")

    def test_da_hen_sai_gio_hoac_video_la_bi_tu_choi(self):
        self.assertEqual(self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": "khong-phai-gio"})[0], 400)
        self.assertEqual(self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s"})[0], 400)
        self.assertEqual(self.goi("/trypost/videos/khong-co/da-hen", {"luc": LUC})[0], 404)
        self.assertNotIn("a_1", cong_trypost.trang_thai_dang())

    def test_da_hen_khong_con_trong_kho_cho_dang(self):
        self.assertEqual(self.ids(), ["a_1", "a_2", "a_3"])
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC, "may": "m1"})
        self.assertEqual(self.ids(), ["a_2", "a_3"])                       # như đã đăng: không đưa cho ai nữa
        self.assertEqual(self.ids(may="m2"), ["a_2", "a_3"])
        self.assertEqual(self.goi("/trypost/videos?status=ung")[1]["videos"][0]["id"], "a_2")

    def test_may_khac_khong_giu_cho_duoc_video_da_hen(self):
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC, "may": "m1"})
        st, r = self.goi("/trypost/videos/a_1/giu", {"may": "m2", "kenh": "@x"})
        self.assertEqual((st, r["giu_boi"]), (409, "m1"))
        self.assertEqual(self.goi("/trypost/videos/a_1/giu", {"may": "m1", "kenh": "@s"})[0], 200)      # máy đã hẹn vẫn gia hạn được

    def test_da_dang_ghi_de_da_hen_va_da_hen_khong_ha_da_dang(self):
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC, "may": "m1"})
        self.goi("/trypost/videos/a_1/da-dang", {"kenh": "@s", "tiktok_id": "9", "link": "https://t/x"})
        self.assertEqual(cong_trypost.trang_thai_dang()["a_1"]["trang_thai"], "da_dang")
        st, r = self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC, "may": "m1"})       # báo hẹn đến muộn: im lặng, không hạ
        self.assertEqual((st, r), (200, {"ok": True}))
        t = cong_trypost.trang_thai_dang()["a_1"]
        self.assertEqual((t["trang_thai"], t["tiktok_id"]), ("da_dang", "9"))
        self.assertEqual(self.ids(), ["a_2", "a_3"])

    def test_nha_xoa_da_hen_ve_chua_dung(self):
        self.goi("/trypost/videos/a_1/giu", {"may": "m1", "kenh": "@s"})
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC, "may": "m1"})
        self.assertEqual(self.goi("/trypost/videos/a_1/nha", {"may": "m2"})[0], 409)            # máy khác không xoá được hẹn của máy này
        self.assertEqual(cong_trypost.trang_thai_dang()["a_1"]["trang_thai"], "da_hen")
        self.assertEqual(self.goi("/trypost/videos/a_1/nha", {"may": "m1"})[0], 200)
        self.assertNotIn("a_1", cong_trypost.trang_thai_dang())
        self.assertEqual(self.ids(), ["a_1", "a_2", "a_3"])

    def test_nha_khong_xoa_da_dang_hay_loi(self):
        self.goi("/trypost/videos/a_1/da-dang", {"kenh": "@s"})
        self.goi("/trypost/videos/a_2/loi", {"ly_do": "x"})
        self.goi("/trypost/videos/a_1/nha", {"may": "m1"}); self.goi("/trypost/videos/a_2/nha", {"may": "m1"})
        self.assertEqual({k: v["trang_thai"] for k, v in cong_trypost.trang_thai_dang().items()}, {"a_1": "da_dang", "a_2": "loi"})

    def test_loi_ghi_de_da_hen(self):
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC})
        self.goi("/trypost/videos/a_1/loi", {"ly_do": "TikTok không nhận"})
        self.assertEqual(cong_trypost.trang_thai_dang()["a_1"]["trang_thai"], "loi")

    def test_ton_tu_dong_va_dem_gu_khong_tinh_da_hen(self):
        self.assertEqual(tu_dong._dem("a")[0], 3)
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC})
        self.assertEqual(tu_dong._dem("a")[0], 2)
        self.assertEqual(cong_trypost.dem_video_gu("khong-co"), 0)
        ghi(kem(self.ra / self.hom_nay / "a_2.mp4", ".json", ghi=True), {"ma": "a", "gu": {"id": "kid"}})
        ghi(kem(self.ra / self.hom_nay / "a_1.mp4", ".json", ghi=True), {"ma": "a", "gu": {"id": "kid"}})
        self.assertEqual(cong_trypost.dem_video_gu("kid"), 1)               # a_1 đã hẹn → không tính, chỉ còn a_2

    def test_danh_sach_cua_giao_dien_co_trang_thai_va_giu_cho(self):
        import server
        self.goi("/trypost/videos/a_1/da-hen", {"kenh": "@s", "luc": LUC, "may": "m1"})
        self.goi("/trypost/videos/a_2/giu", {"may": "m1", "kenh": "@t"})
        self.goi("/trypost/videos/a_3/da-dang", {"kenh": "@u"})
        with mock.patch.object(server, "ra_dir", lambda: self.ra):
            tp = json.loads((self.ls / "trypost.json").read_text(encoding="utf-8"))
            gi = cong_trypost.ds_giu()
            ds = {v["file"]: v for v in server._video_mot_ngay(self.hom_nay, {}, tp, gi)}
        self.assertEqual(ds["a_1.mp4"]["dang"]["trang_thai"], "da_hen")
        self.assertEqual(ds["a_1.mp4"]["dang"]["luc"], LUC)
        self.assertIsNone(ds["a_1.mp4"]["giu"])                              # đã hẹn thì khỏi hiện "chờ đăng"
        self.assertEqual(ds["a_2.mp4"]["giu"], {"may": "m1", "kenh": "@t"})
        self.assertEqual(ds["a_2.mp4"]["dang"], {})
        self.assertEqual(ds["a_3.mp4"]["dang"]["trang_thai"], "da_dang")
        self.assertIsNone(ds["a_3.mp4"]["giu"])


if __name__ == "__main__":
    unittest.main()
