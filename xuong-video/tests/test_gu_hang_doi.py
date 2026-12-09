"""Gu theo kênh phía hub: ngưỡng tồn chia theo gu, moi_chon đi trước, không có nhu cầu = như cũ, kiểm POST /trypost/nhu-cau,
trường gu của /trypost/videos, gu lạ bị từ chối. Không gọi AI / ffmpeg; dữ liệu trong thư mục tạm."""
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
import dieu_phoi  # noqa: E402
import gu  # noqa: E402
import tu_dong  # noqa: E402
from duong_dan import kem  # noqa: E402

GOI = [{"id": "khoi-dau", "ten": "Khởi đầu", "phien_ban": 1}, {"id": "kid", "ten": "Kid", "phien_ban": 2}, {"id": "a", "ten": "A", "phien_ban": 1}]


class _Dung(Exception):
    pass


def ghi(f, obj):
    f.parent.mkdir(parents=True, exist_ok=True)
    f.write_text(json.dumps(obj, ensure_ascii=False), encoding="utf-8")


class NguongTest(unittest.TestCase):
    def test_chia_nguong_theo_ti_phan(self):
        # đạm cá: 3 kênh gu kid, 1 kênh gu a → 7,5 / 2,5 làm tròn thường
        self.assertEqual(tu_dong.nguong_gu(10, {"kid": 3.0, "a": 1.0}), {"kid": 8, "a": 3})
        self.assertEqual(tu_dong.nguong_gu(10, {"kid": 1.0}), {"kid": 10})

    def test_gu_co_nhu_cau_it_nhat_mot(self):
        self.assertEqual(tu_dong.nguong_gu(10, {"kid": 100.0, "a": 0.1})["a"], 1)
        self.assertEqual(tu_dong.nguong_gu(10, {}), {})

    def test_gu_thieu_nhat_di_truoc(self):
        nc = {"kid": 3.0, "a": 1.0}
        self.assertEqual(tu_dong.chon_gu(10, nc, {"kid": 4, "a": 2})[0], "kid")          # 4/8 < 2/3
        self.assertEqual(tu_dong.chon_gu(10, nc, {"kid": 7, "a": 0})[0], "a")
        self.assertIsNone(tu_dong.chon_gu(10, nc, {"kid": 8, "a": 3}))                   # đủ cả hai

    def test_moi_chon_di_truoc_du_chua_duoi_nguong(self):
        nc = {"kid": 1.0}
        self.assertIsNone(tu_dong.chon_gu(10, nc, {"kid": 12}))
        self.assertEqual(tu_dong.chon_gu(10, nc, {"kid": 5}, ["a"])[0], "a")             # kid đang thiếu, nhưng gu mới chọn đi trước
        self.assertEqual(tu_dong.chon_gu(10, nc, {"kid": 12}, ["a"])[0], "a")            # kid đủ, a vẫn được dựng


class KiemNhuCauTest(unittest.TestCase):
    OK = {"luc": "2026-12-08T10:00:00+07:00", "nhu_cau": {"dam-ca": {"kid": 1.5, "a": 1}}, "ton": {"dam-ca": {"kid": 3}}, "moi_chon": [{"ma": "dam-ca", "gu": "a"}]}

    def test_hop_le(self):
        self.assertEqual(cong_trypost.kiem_nhu_cau(self.OK), "")
        self.assertEqual(cong_trypost.kiem_nhu_cau(dict(self.OK, nhu_cau={}, ton={}, moi_chon=[])), "")

    def test_rac_bi_tu_choi(self):
        xau = [None, [], {}, dict(self.OK, luc="hôm qua"), {k: v for k, v in self.OK.items() if k != "luc"},
               dict(self.OK, nhu_cau=[1]), dict(self.OK, nhu_cau={"x": 3}), dict(self.OK, nhu_cau={"x": {"kid": "2"}}),
               dict(self.OK, nhu_cau={"x": {"kid": -1}}), dict(self.OK, nhu_cau={"x": {"kid": True}}),
               dict(self.OK, nhu_cau={"x": {"kid": float("nan")}}), dict(self.OK, ton={"x": {"kid": 1.5}}), dict(self.OK, ton={"x": {"kid": -2}}),
               dict(self.OK, moi_chon={"ma": "x", "gu": "a"}), dict(self.OK, moi_chon=[{"ma": "x"}]), dict(self.OK, moi_chon=["x"]),
               {k: v for k, v in self.OK.items() if k != "moi_chon"}]
        for b in xau:
            self.assertNotEqual(cong_trypost.kiem_nhu_cau(b), "", b)


class GuLaBiTuChoiTest(unittest.TestCase):
    def test_kiem_gu(self):
        with mock.patch.object(gu, "ds_goi", lambda: GOI):
            self.assertEqual(dieu_phoi.kiem_gu(None), (None, ""))
            self.assertEqual(dieu_phoi.kiem_gu("kid"), ("kid", ""))
            for xau in ("khong-co", "../kid", "a/b", ".an", "_mac_dinh", 5, ["kid"], "C:\\\\x"):
                g, loi = dieu_phoi.kiem_gu(xau)
                self.assertIsNone(g); self.assertIn("Không có gói gu", loi)

    def test_yeu_cau_tu_choi_va_giu_gu_trong_hang(self):
        d = Path(tempfile.mkdtemp()); (d / "lich-su").mkdir()
        da_bat = []

        def spawn(ma, so, lam_lai_f=None, gu=None):
            da_bat.append((ma, gu)); return mock.Mock(pid=1, poll=lambda: None)
        with mock.patch.object(gu, "ds_goi", lambda: GOI), mock.patch.object(dieu_phoi, "HUB", d), \
                mock.patch.object(dieu_phoi, "dang_chay", lambda ma=None: False):
            with mock.patch.object(dieu_phoi, "con_cho", lambda *a, **k: (False, "bận")):
                r = dieu_phoi.yeu_cau("sp1", 3, gu="khong-co")
                self.assertFalse(r["ok"]); self.assertIn("gói gu", r["loi"]); self.assertEqual(dieu_phoi.hang_cho(), [])
                self.assertEqual(dieu_phoi.yeu_cau("sp1", 3, gu="kid"), {"ok": True, "cho": 1})
                self.assertEqual(dieu_phoi.hang_cho()[0]["gu"], "kid")                 # nằm trong file hàng chờ → khởi động lại app vẫn còn
                dieu_phoi.yeu_cau("sp2", 3)
                self.assertIsNone(dieu_phoi.hang_cho()[1]["gu"])
            with mock.patch.object(dieu_phoi, "con_cho", lambda *a, **k: (True, "")):
                dieu_phoi.kich_hoat(spawn)
        self.assertEqual(sorted(da_bat, key=lambda x: x[0]), [("sp1", "kid"), ("sp2", None)])
        for ma in ("sp1", "sp2"):
            dieu_phoi.RUN.pop(ma, None)

    def test_spawn_dat_bien_moi_truong(self):
        d = Path(tempfile.mkdtemp())
        cap = {}
        with mock.patch.object(dieu_phoi, "HUB", d), mock.patch.object(dieu_phoi, "cfg_hub", lambda: {"duong_dan": {"python": "py"}}), \
                mock.patch.object(dieu_phoi, "_popen", lambda cmd, **kw: cap.update(env=kw["env"]) or object()), \
                mock.patch.dict(os.environ, {"XUONG_GU": "cu-cua-cha"}):
            dieu_phoi.spawn_mac_dinh("sp", 2, gu="kid")
            self.assertEqual(cap["env"]["XUONG_GU"], "kid")
            dieu_phoi.spawn_mac_dinh("sp", 2)
            self.assertNotIn("XUONG_GU", cap["env"])                                 # không chọn gu → engine dùng mặc định, không thừa hưởng biến của cha


class VongTuDongTest(unittest.TestCase):
    CFG = {"tu_dong": {"bat": True, "san_pham": {"a": {"bat": True, "ton_toi_thieu": 10}}}}
    CAU = {"so_dang_chay": lambda: 0, "toi_da": lambda: 2, "so_cho": lambda: 0, "nhat_ky": lambda ma: [], "bo_hang": lambda ma: None}

    def setUp(self):
        self.d = Path(tempfile.mkdtemp())
        (self.d / "lich-su").mkdir()
        tu_dong.TRANG_THAI.update(nghi_den=None, ly_do_nghi=None, vua_chay=None, da_nghi_vi=None)
        tu_dong._DA_BAO.clear()

    def nhu_cau(self, nc, moi=(), cu_gio=0):
        luc = datetime.datetime.now() - datetime.timedelta(hours=cu_gio)
        ghi(self.d / "lich-su" / "nhu-cau.json", {"luc": luc.isoformat(), "luc_nhan": luc.isoformat(timespec="seconds"), "nhu_cau": nc, "ton": {},
                                                  "moi_chon": [{"ma": m, "gu": g} for m, g in moi]})

    def luot(self, ton_gu=None, ton_cu=0, cfg=None, toi_da=2):
        """Chạy đúng 1 vòng; trả danh sách lệnh chay đã gọi: (ma, n) hoặc (ma, n, gu)."""
        goi = []

        def chay(ma, n, **kw):
            goi.append((ma, n) + ((kw["gu"],) if "gu" in kw else ())); return {"ok": True}
        with mock.patch.object(tu_dong, "cfg", lambda: cfg or self.CFG), mock.patch.object(tu_dong, "LS", self.d / "lich-su"), \
                mock.patch.object(tu_dong, "F_NGHI", self.d / "lich-su" / "tu-dong-nghi.json"), mock.patch.object(gu, "ds_goi", lambda: GOI), \
                mock.patch.object(tu_dong, "san_sang", lambda ma: True), mock.patch.object(tu_dong, "dem", lambda ma: (ton_cu, 0)), \
                mock.patch.object(tu_dong, "_dem", lambda ma, theo_gu=False: (sum((ton_gu or {}).values()), 0, dict(ton_gu or {}))), \
                mock.patch.object(tu_dong.time, "sleep", mock.Mock(side_effect=_Dung)):
            try:
                tu_dong._vong(lambda ma=None: False, chay, self.d / "lich-su" / "nhat-ky.txt", lambda ma: None, dict(self.CAU, toi_da=lambda: toi_da))
            except _Dung:
                pass
        return goi

    def test_khong_co_nhu_cau_nhu_cu(self):
        self.assertEqual(self.luot(ton_cu=3), [("a", 10)])                           # không gu, y như trước
        self.assertEqual(self.luot(ton_cu=10), [])

    def test_nhu_cau_rong_hoac_qua_cu_nhu_cu(self):
        self.nhu_cau({})
        self.assertEqual(self.luot(ton_cu=3), [("a", 10)])
        self.nhu_cau({"a": {"kid": 3}}, cu_gio=tu_dong.NHU_CAU_CU_GIO + 1)
        self.assertEqual(self.luot(ton_cu=3, ton_gu={"kid": 3}), [("a", 10)])

    def test_gu_thieu_nhat_duoc_dung(self):
        self.nhu_cau({"a": {"kid": 3, "a": 1}})
        self.assertEqual(self.luot(ton_gu={"kid": 7, "a": 0}), [("a", 10, "a")])
        self.assertEqual(self.luot(ton_gu={"kid": 2, "a": 3}), [("a", 10, "kid")])
        self.assertEqual(self.luot(ton_gu={"kid": 8, "a": 3}), [])                   # đủ cả hai gu dù tổng 11

    def test_tong_ton_du_nhung_gu_thieu_van_dung(self):
        self.nhu_cau({"a": {"kid": 1, "a": 1}})
        self.assertEqual(self.luot(ton_gu={"kid": 30}), [("a", 10, "a")])             # 30 video đều gu kid: gu a vẫn trống

    def test_moi_chon_len_dau_va_chi_mot_lan(self):
        self.nhu_cau({"a": {"kid": 1}}, moi=[("a", "a")])
        self.assertEqual(self.luot(ton_gu={"kid": 15}), [("a", 10, "a")])             # kid đủ, nhưng gu a vừa được chọn
        self.assertEqual(self.luot(ton_gu={"kid": 15}), [])                            # lượt sau: đã dựng cho cặp này, không dựng lại
        self.nhu_cau({"a": {"kid": 1}}, moi=[])                                        # Laravel bỏ cặp khỏi moi_chon…
        self.assertEqual(self.luot(ton_gu={"kid": 15}), [])
        self.nhu_cau({"a": {"kid": 1}}, moi=[("a", "a")])                              # …lần sau chọn lại thì tính lại
        self.assertEqual(self.luot(ton_gu={"kid": 15}), [("a", 10, "a")])

    def test_moi_chon_di_truoc_san_pham_khac(self):
        c = {"tu_dong": {"bat": True, "san_pham": {"a": {"bat": True, "ton_toi_thieu": 10}, "b": {"bat": True, "ton_toi_thieu": 10}}}}
        self.nhu_cau({"a": {"kid": 1}, "b": {"kid": 1}}, moi=[("b", "a")])
        self.assertEqual(self.luot(ton_gu={"kid": 0}, cfg=c, toi_da=1), [("b", 10, "a")])    # chỉ 1 chỗ: b (moi_chon) trước a (tồn 0, thiếu hơn)

    def test_gu_la_bi_bo_qua_va_canh_bao_mot_lan(self):
        self.nhu_cau({"a": {"zzz": 5, "kid": 1}}, moi=[("a", "yyy")])
        log = []
        with mock.patch.object(tu_dong, "LS", self.d / "lich-su"), mock.patch.object(gu, "ds_goi", lambda: GOI):
            nc, mc = tu_dong.doc_nhu_cau(log.append)
            tu_dong.doc_nhu_cau(log.append)
        self.assertEqual(nc, {"a": {"kid": 1.0}}); self.assertEqual(mc, [])
        self.assertEqual(len(log), 2)                                                  # zzz và yyy, mỗi gu 1 lần dù đọc 2 lượt
        self.assertTrue(all("không có gói này" in x for x in log))

    def test_dem_ton_theo_gu_that(self):
        ra = self.d / "ra"; ngay = ra / datetime.date.today().isoformat()
        for ten, g in (("a_1", "kid"), ("a_2", "kid"), ("a_3", "a"), ("a_4", None), ("a_5", "kid")):
            v = ngay / f"{ten}.mp4"; v.parent.mkdir(parents=True, exist_ok=True); v.write_bytes(b"x")
            if g:
                ghi(kem(v, ".json", ghi=True), {"gu": {"id": g, "phien_ban": 1, "van_tay": "x"}})
        ghi(self.d / "lich-su" / "danh-gia.json", {f"a_{i}.mp4": {"ket_qua": "dat"} for i in (1, 2, 3, 4)})      # a_5 chưa duyệt: tự duyệt bật → không tính
        c = {"duong_dan": {"ra": str(ra)}, "tu_duyet": {"bat": True}}
        with mock.patch.object(tu_dong, "cfg", lambda: c), mock.patch.object(tu_dong, "LS", self.d / "lich-su"), mock.patch.object(tu_dong, "goi_mac_dinh", lambda: "khoi-dau"):
            ton, nay, theo_gu = tu_dong._dem("a", True)
            self.assertEqual((ton, nay, tu_dong.dem("a")), (4, 5, (4, 5)))
        self.assertEqual(theo_gu, {"kid": 2, "a": 1, "khoi-dau": 1})                   # video không ghi gu = gu mặc định


class CongTest(unittest.TestCase):
    KHOA = "khoa-thu"

    @classmethod
    def setUpClass(cls):
        cls.d = Path(tempfile.mkdtemp()); cls.ra = cls.d / "ra"; cls.ls = cls.d / "lich-su"; cls.ls.mkdir()
        cfg = {"duong_dan": {"ra": str(cls.ra)}, "trypost": {"khoa": cls.KHOA}}
        cls.ps = [mock.patch.object(cong_trypost, "cfg", lambda: cfg), mock.patch.object(cong_trypost, "LS", cls.ls), mock.patch.object(cong_trypost, "F_GIU", cls.ls / "g.json"),
                  mock.patch.object(cong_trypost, "HUB", cls.d), mock.patch.object(gu, "ds_goi", lambda: GOI)]
        for p in cls.ps:
            p.start()
        ngay = cls.ra / "2026-12-08"
        for ten, g in (("a_1", {"id": "kid", "phien_ban": 2, "van_tay": "ab"}), ("a_2", None)):
            v = ngay / f"{ten}.mp4"; v.parent.mkdir(parents=True, exist_ok=True); v.write_bytes(b"x")
            ghi(kem(v, ".json", ghi=True), dict({"ma": "a"}, **({"gu": g} if g else {})))
        ghi(cls.ls / "danh-gia.json", {"a_1.mp4": {"ket_qua": "dat"}, "a_2.mp4": {"ket_qua": "dat"}})
        cls.srv = ThreadingHTTPServer(("127.0.0.1", 0), cong_trypost.H)
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        cls.url = f"http://127.0.0.1:{cls.srv.server_address[1]}"

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown(); cls.srv.server_close()
        for p in cls.ps:
            p.stop()

    def goi(self, duong, body=None, khoa=KHOA):
        rq = urllib.request.Request(self.url + duong, data=None if body is None else json.dumps(body).encode(), headers={"X-Key": khoa} if khoa else {})
        try:
            with urllib.request.urlopen(rq, timeout=10) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read())

    def test_videos_co_truong_gu(self):
        st, r = self.goi("/trypost/videos")
        self.assertEqual(st, 200)
        self.assertEqual({v["id"]: v["gu"] for v in r["videos"]}, {"a_1": "kid", "a_2": None})      # video cũ: null (tính là gu mặc định)

    def test_gu_ds(self):
        st, r = self.goi("/trypost/gu")
        self.assertEqual(st, 200); self.assertEqual(r["goi"], GOI); self.assertEqual(r["mac_dinh"], gu.goi_mac_dinh())

    def test_can_khoa(self):
        self.assertEqual(self.goi("/trypost/gu", khoa="sai")[0], 401)
        self.assertEqual(self.goi("/trypost/nhu-cau", {}, khoa="sai")[0], 401)

    def test_nhu_cau_luu_va_tu_choi(self):
        ok = dict(KiemNhuCauTest.OK)
        st, r = self.goi("/trypost/nhu-cau", ok)
        self.assertEqual((st, r), (200, {"ok": True}))
        luu = json.loads((self.ls / "nhu-cau.json").read_text(encoding="utf-8"))
        self.assertEqual({k: luu[k] for k in ok}, ok); self.assertIn("luc_nhan", luu)
        for xau in ({}, dict(ok, ton={"x": {"kid": "nhiều"}}), dict(ok, moi_chon="a")):
            st, r = self.goi("/trypost/nhu-cau", xau)
            self.assertEqual(st, 400); self.assertFalse(r["ok"])
        luu2 = json.loads((self.ls / "nhu-cau.json").read_text(encoding="utf-8"))
        self.assertEqual(luu2, luu)                                                    # bị từ chối thì không ghi đè bản tốt


if __name__ == "__main__":
    unittest.main()
