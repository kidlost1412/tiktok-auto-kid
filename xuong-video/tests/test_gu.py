"""08/12 tách gu: nạp gói gu = mặc định máy + gói, khoá lạ/sai kiểu không làm hỏng, sàn chuẩn kẹp, mặc định máy chỉ được thêm."""
import copy
import json
import shutil
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

GOC = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(GOC / "engine"))
import gu  # noqa: E402
import san_chuan  # noqa: E402


def _ghi(f, o):
    f.parent.mkdir(parents=True, exist_ok=True)
    f.write_text(json.dumps(o, ensure_ascii=False), encoding="utf-8")


def _phang(o, duong=""):
    if isinstance(o, dict):
        return {k2: v2 for k, v in o.items() if k != "_ghi_chu" for k2, v2 in _phang(v, f"{duong}.{k}" if duong else k).items()}
    return {duong: o}


class GuTest(unittest.TestCase):
    def setUp(self):
        self.tam = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tam, True)
        md, sc = self.tam / "_mac_dinh", self.tam / "_schema"
        sc.mkdir()
        shutil.copy(gu.SCHEMA / "goi.schema.json", sc)
        _ghi(md / "am.json", {"_ghi_chu": "x", "mat_do": 10, "nhom": {"a": 1, "b": 2}, "ds": [1, 2],
                              "bang": {"_mo": True, "x": {"db": -3}}})
        for k, v in {"MAC_DINH": md, "SCHEMA": sc}.items():
            p = mock.patch.object(gu, k, v)
            p.start(); self.addCleanup(p.stop)
        self.goi = self.tam / "thu"
        _ghi(self.goi / "goi.json", {"dinh_dang": 1, "id": "thu", "ten": "Thử", "phien_ban": 3})

    def test_tron_va_bo_qua(self):
        _ghi(self.goi / "am.json", {"_ghi_chu": "y", "mat_do": 12.5, "nhom": {"a": "sai"}, "la": 1, "ds": [9],
                                    "bang": {"y": {"db": 0}}})
        G = gu.nap(self.goi)
        self.assertEqual(G.am.mat_do, 12.5)
        self.assertEqual(dict(G.am.nhom), {"a": 1, "b": 2})
        self.assertEqual(G.am.ds, (9,))
        self.assertEqual(set(G.am.bang), {"x", "y"})
        self.assertNotIn("la", G.am)
        self.assertEqual(len(G.canh_bao), 2, G.canh_bao)          # am.nhom.a sai kiểu, am.la khoá lạ
        self.assertEqual(G.nhip, {})                               # mảng chưa có mặc định → rỗng

    def test_ghi_chu_long_bi_bo(self):
        """Gói không ghi đè tầng lồng → _ghi_chu/_mo ở tầng đó vẫn không được lọt vào giá trị."""
        _ghi(gu.MAC_DINH / "nhac.json", {"bang": {"_ghi_chu": "x", "_mo": True, "a": [1]}, "ds": [{"_ghi_chu": "y", "b": 2}]})
        G = gu.nap(self.goi)
        self.assertEqual((dict(G.nhac.bang), G.nhac.ds[0]), ({"a": (1,)}, {"b": 2}))

    def test_chi_doc(self):
        G = gu.nap(self.goi)
        with self.assertRaises(TypeError):
            G.am["mat_do"] = 1
        sua = copy.deepcopy(G.am)
        sua["ds"].append(3)
        self.assertEqual((type(sua), G.am.ds), (dict, (1, 2)))

    def test_schema_ve_mac_dinh(self):
        _ghi(gu.SCHEMA / "am.schema.json", {"type": "object", "properties": {"mat_do": {"type": "number", "maximum": 20}}})
        _ghi(self.goi / "am.json", {"mat_do": 30})
        G = gu.nap(self.goi)
        self.assertEqual(G.am.mat_do, 10)
        self.assertIn("am.mat_do", G.canh_bao[0])

    def test_san_chuan_kep(self):
        _ghi(self.goi / "am.json", {"mat_do": 18, "nhom": {"a": -5}})
        with mock.patch.object(san_chuan, "KHOANG", {"am.mat_do": (None, 15), "am.nhom.a": (0, None), "am.khong_co": (0, 1)}):
            G = gu.nap(self.goi)
        self.assertEqual((G.am.mat_do, G.am.nhom.a), (15, 0))
        self.assertEqual(len(G.canh_bao), 2)

    def test_goi_hong_va_moi_hon(self):
        _ghi(self.goi / "goi.json", {"id": "thu"})
        with self.assertRaises(ValueError):
            gu.nap(self.goi)
        _ghi(self.goi / "goi.json", {"dinh_dang": 2, "id": "thu", "ten": "Thử", "phien_ban": 1, "may_toi_thieu": "99.0.0"})
        self.assertEqual(len(gu.nap(self.goi).canh_bao), 2)

    def test_van_tay(self):
        a = gu.van_tay(self.goi)
        _ghi(self.goi / "lich-su" / "x.json", {"a": 1})
        self.assertEqual(gu.van_tay(self.goi), a)
        _ghi(self.goi / "am.json", {"mat_do": 11})
        self.assertNotEqual(gu.van_tay(self.goi), a)


class GuThatTest(unittest.TestCase):
    def test_khoi_dau_nap_sach(self):
        G = gu.nap("khoi-dau")
        self.assertEqual((G.goi.id, list(G.canh_bao)), ("khoi-dau", []))
        self.assertRegex(G.goi.van_tay, "^[0-9a-f]{8}$")

    def test_bang_mau_thieu_mau_bi_chan(self):
        """Gói thêm bảng màu thiếu vai → schema trả bang_mau về mặc định (khỏi KeyError lúc dựng); bảng đủ thì nhận."""
        tam = Path(tempfile.mkdtemp()); self.addCleanup(shutil.rmtree, tam, True)
        _ghi(tam / "goi.json", {"dinh_dang": 1, "id": "thu", "ten": "Thử", "phien_ban": 1})
        du = {"warn": "#FF0000", "val": "#00FF00", "res": "#FFFFFF", "brand": "#FFFFFF", "dan": "#FFFFFF"}
        _ghi(tam / "chu.json", {"bang_mau": {"moi": du}})
        self.assertEqual(dict(gu.nap(tam).chu.bang_mau["moi"]), du)
        _ghi(tam / "chu.json", {"bang_mau": {"thieu": {"warn": "#FF0000"}}})
        G = gu.nap(tam)
        self.assertNotIn("thieu", G.chu.bang_mau)
        self.assertIn("tin", G.chu.bang_mau)
        self.assertTrue(any("bang_mau" in c for c in G.canh_bao))

    def test_khop_ban_ghim(self):
        """Mặc định máy chỉ được THÊM: giá trị đã ghim không được đổi; khoá mới phải ghim thêm (gu_mac_dinh_ghim.json)."""
        hien = {f"{f.stem}.{k}": v for f in sorted(gu.MAC_DINH.glob("*.json"))
                for k, v in _phang(json.loads(f.read_text(encoding="utf-8"))).items()}
        ghim = json.loads((Path(__file__).parent / "gu_mac_dinh_ghim.json").read_text(encoding="utf-8"))
        doi = [k for k in ghim if k in hien and hien[k] != ghim[k]]
        mat = [k for k in ghim if k not in hien]
        moi = [k for k in hien if k not in ghim]
        self.assertEqual((doi, mat, moi), ([], [], []), "đổi/mất khoá mặc định là cấm; khoá mới thì ghim thêm")

    def test_kieu_moi_mac_dinh_tat(self):
        """Cập nhật app không được tự chen kiểu mới vào video của gói cũ: kiểu máy thêm sau khi ghim phải mặc định TẮT."""
        ghim = json.loads((Path(__file__).parent / "gu_mac_dinh_ghim.json").read_text(encoding="utf-8"))
        loi = []
        for f in sorted(gu.MAC_DINH.glob("*.json")):
            md = json.loads(f.read_text(encoding="utf-8"))
            for bang, tat in KIEU_TAT.items():
                file, *duong = bang.split(".")
                if file != f.stem:
                    continue
                o = md
                for k in duong:
                    o = o[k]
                for ten, v in o.items():
                    if ten.startswith("_") or any(p == f"{bang}.{ten}" or p.startswith(f"{bang}.{ten}.") for p in ghim):
                        continue                                            # kiểu đã có từ trước
                    if not tat(v):
                        loi.append(f"{bang}.{ten}")
        self.assertEqual(loi, [], "kiểu mới phải mặc định tắt (trọng số 0 / mô tả rỗng / \"bat\": false); gói muốn dùng thì tự bật")

    def test_bat_kieu_moi_trong_goi(self):
        md = {"_mo": True, "cu": {"x": 1}, "moi": {"x": 2, "bat": False}}
        self.assertEqual(gu._bo_tat(gu._tron(md, {}, "t", [])), {"cu": {"x": 1}})
        self.assertEqual(gu._bo_tat(gu._tron(md, {"moi": {"bat": True}}, "t", []))["moi"], {"x": 2, "bat": True})


KIEU_TAT = {                       # bảng mà máy tự bốc kiểu trong đó → kiểu mới thêm vào phải tắt sẵn
    "khung.trong_so": lambda v: v == 0,
    "khung.mo_ta_cho_dao_dien": lambda v: v == "",
    "khung.quy_dao": lambda v: isinstance(v, dict) and v.get("bat") is False,
    "chu.bang_mau": lambda v: isinstance(v, dict) and v.get("bat") is False,
    "dao-dien.phong_cach": lambda v: isinstance(v, dict) and v.get("bat") is False,
}


class GuDataTest(unittest.TestCase):
    """Pha 2: gói nằm ở <DATA>/gu, mỗi lô chọn gói qua XUONG_GU."""
    def setUp(self):
        import duong_dan
        self.data = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.data, True)
        for o, k, v in ((duong_dan, "DATA", self.data), (gu, "_HIEN_TAI", {}), (gu, "goi_mac_dinh", lambda: gu.KHOI_DAU)):
            p = mock.patch.object(o, k, v)
            p.start(); self.addCleanup(p.stop)
        self.kid = self.data / "gu" / "kid"
        _ghi(self.kid / "goi.json", {"dinh_dang": 1, "id": "kid", "ten": "Gu Kid", "phien_ban": 2})
        _ghi(self.kid / "duyet.json", {"dat_tu": 8})
        _ghi(self.data / "gu" / "lech" / "goi.json", {"dinh_dang": 1, "id": "khac-ten", "ten": "x", "phien_ban": 1})

    def test_ds_goi(self):
        self.assertEqual([g["id"] for g in gu.ds_goi()], ["kid", "khoi-dau"])     # "lech": id khác tên thư mục → bỏ

    def test_chon_goi_theo_lo(self):
        with mock.patch.dict("os.environ", {"XUONG_GU": "kid"}):
            self.assertEqual(gu.hien_tai().goi.id, "kid")
            self.assertEqual(gu.lich_su(), self.kid / "lich-su")
        with mock.patch.dict("os.environ", {"XUONG_GU": ""}):
            self.assertEqual(gu.hien_tai().goi.id, "khoi-dau")          # chưa chép sang DATA → bản trong repo
            self.assertEqual(gu.lich_su(), self.data / "lich-su")
        for x in ("khong-co", "../kid", "_cu"):
            with self.assertRaises(ValueError):
                gu.hien_tai(x)

    def test_cai_khoi_dau(self):
        import duong_dan
        duong_dan.cai_khoi_dau()
        dich = self.data / "gu" / "khoi-dau"
        self.assertTrue((dich / "goi.json").is_file())
        duong_dan.cai_khoi_dau()                                            # cùng phiên bản → không đụng
        self.assertFalse((self.data / "gu" / "_cu").exists())
        _ghi(dich / "goi.json", {**json.loads((dich / "goi.json").read_text(encoding="utf-8")), "phien_ban": 0})
        duong_dan.cai_khoi_dau()                                            # bản app mới hơn → cất bản cũ rồi chép
        self.assertEqual(len(list((self.data / "gu" / "_cu").iterdir())), 1)

    def test_de_ai_va_dat_tu_theo_goi(self):
        import duyet, prompt_mau
        _ghi(self.kid / "ai" / "x", {})
        (self.kid / "ai" / "dao-dien.md").write_text("ĐỀ CỦA GÓI", encoding="utf-8")
        with mock.patch.dict("os.environ", {"XUONG_GU": "kid"}):
            self.assertEqual(prompt_mau.doc("dao-dien"), ("ĐỀ CỦA GÓI", True))
            self.assertIsNone(prompt_mau.duong_dan_goi("bien-kich"))     # lời đọc chưa thuộc gu
        nho = {}
        self.assertEqual(duyet._dat_tu_goi("kid", 5.0, nho), 8.0)
        self.assertEqual(duyet._dat_tu_goi(None, 5.0, nho), 5.0)          # video cũ / gói khởi đầu: ngưỡng máy
        self.assertEqual(duyet._dat_tu_goi("da-xoa", 5.0, nho), 5.0)


class NguoiTheoGuTest(unittest.TestCase):
    """dao-dien.nguoi.chot: gu chai (Kid) / gu người làm trung tâm / tự do."""
    def test_chot(self):
        import kiem_may
        chai = {"id": "a", "vai_tro": ["chai_ro"], "soat": {"mat": 0}}
        nguoi = {"id": "b", "soat": {"mat": 2}}
        nguoi_hang_khac = {"id": "c", "soat": {"mat": 2, "hang_khac": True}}
        qua = {"id": "Q-1", "vai_tro": ["chai_ro"], "soat": {"mat": 0}}
        for che_do, dat, chon in (("chai", [True, True, False], [True, False, False]),
                                  ("nguoi", [False, True, False], [False, True, False]),
                                  ("tu_do", [True, True, True], None)):
            with mock.patch.object(kiem_may, "_NG", gu._doc({"chot": che_do})):
                self.assertEqual([kiem_may.chot_dat(s) for s in (chai, nguoi, qua)], dat, che_do)
                if chon:
                    self.assertEqual([kiem_may.chot_chon(s) for s in (chai, nguoi, nguoi_hang_khac)], chon, che_do)


if __name__ == "__main__":
    unittest.main()
