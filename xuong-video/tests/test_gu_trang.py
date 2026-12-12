"""Pha 3a — trang Gu: nhân bản, xoá về _cu, bảo vệ mặc định, xuất/nhập zip an toàn (DATA tạm, không đụng dữ liệu thật)."""
import io
import json
import shutil
import sys
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest import mock

GOC = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(GOC / "engine"))
import gu  # noqa: E402
import gu_goi  # noqa: E402


def _ghi(f, o):
    f.parent.mkdir(parents=True, exist_ok=True)
    f.write_text(json.dumps(o, ensure_ascii=False) if not isinstance(o, str) else o, encoding="utf-8")


def _zip(files, **kw):
    bo = io.BytesIO()
    with zipfile.ZipFile(bo, "w") as z:
        for ten, nd in files.items():
            z.writestr(ten, nd)
    return bo.getvalue()


def _goi_json(id_goi="moi", ten="Gói mới", pb=3, **them):
    return json.dumps({"dinh_dang": 1, "id": id_goi, "ten": ten, "phien_ban": pb, **them})


class GuTrangTest(unittest.TestCase):
    def setUp(self):
        import duong_dan
        self.data = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.data, True)
        _ghi(self.data / "config.json", {"gu_mac_dinh": "kid"})
        for o, k, v in ((duong_dan, "DATA", self.data), (duong_dan, "_DA_KHOI_TAO", True), (gu, "_HIEN_TAI", {})):
            p = mock.patch.object(o, k, v)
            p.start(); self.addCleanup(p.stop)
        self.kid = self.data / "gu" / "kid"
        _ghi(self.kid / "goi.json", {"dinh_dang": 1, "id": "kid", "ten": "Gu Kid", "phien_ban": 5})
        _ghi(self.kid / "duyet.json", {"dat_tu": 8})
        _ghi(self.kid / "ai" / "dao-dien.md", "đề riêng")
        _ghi(self.kid / "lich-su" / "x.json", {"a": 1})
        _ghi(self.kid / ".git" / "HEAD", "ref")
        (self.kid / "tai-nguyen").mkdir()
        (self.kid / "tai-nguyen" / "f.ttf").write_bytes(b"font")

    def _vao_cu(self):
        cu = self.data / "gu" / "_cu"
        return sorted(p.name for p in cu.iterdir()) if cu.is_dir() else []

    def test_kiem_va_ds(self):
        r = gu_goi.kiem("kid")
        self.assertTrue(r["ok"]); self.assertEqual(r["goi"]["phien_ban"], 5); self.assertEqual(len(r["van_tay"]), 8)
        self.assertFalse(gu_goi.kiem("khong-co")["ok"])
        d = {g["id"]: g for g in gu_goi.ds()["goi"]}
        self.assertTrue(d["kid"]["mac_dinh"]); self.assertEqual(d["kid"]["de_rieng"], ["dao-dien"])
        self.assertTrue(d["khoi-dau"]["la_khoi_dau"])

    def test_nhan_ban(self):
        r = gu_goi.nhan_ban("kid", "kid-2", "Bản thử")
        self.assertTrue(r["ok"], r)
        moi = self.data / "gu" / "kid-2"
        j = json.loads((moi / "goi.json").read_text(encoding="utf-8"))
        self.assertEqual((j["id"], j["ten"], j["phien_ban"], j["goc_tu"]), ("kid-2", "Bản thử", 1, {"id": "kid", "phien_ban": 5}))
        self.assertTrue((moi / "duyet.json").is_file() and (moi / "tai-nguyen" / "f.ttf").is_file())
        self.assertFalse((moi / ".git").exists() or (moi / "lich-su").exists())
        self.assertFalse(gu_goi.nhan_ban("kid", "kid-2", "x")["ok"])             # trùng id
        self.assertFalse(gu_goi.nhan_ban("kid", "khoi-dau", "x")["ok"])
        self.assertFalse(gu_goi.nhan_ban("kid", "../x", "x")["ok"])
        self.assertTrue(gu_goi.nhan_ban("khoi-dau", "tu-khoi-dau", "T")["ok"])    # nhân bản từ gói khởi đầu (đọc từ repo)
        goc = json.loads((self.data / "gu" / "tu-khoi-dau" / "goi.json").read_text(encoding="utf-8"))["goc_tu"]
        self.assertEqual(goc["id"], "khoi-dau")

    def test_co_khoi_dau_moi(self):
        gu_goi.nhan_ban("khoi-dau", "cu", "Cũ")
        j = self.data / "gu" / "cu" / "goi.json"
        d = json.loads(j.read_text(encoding="utf-8")); d["goc_tu"]["phien_ban"] = 0; j.write_text(json.dumps(d), encoding="utf-8")
        g = {x["id"]: x for x in gu_goi.ds()["goi"]}
        self.assertTrue(g["cu"]["co_khoi_dau_moi"]); self.assertFalse(g["kid"]["co_khoi_dau_moi"])

    def test_xoa_ve_cu_va_bao_ve(self):
        gu_goi.nhan_ban("kid", "tam", "Tạm")
        self.assertFalse(gu_goi.xoa("kid")["ok"])                  # đang là mặc định
        self.assertFalse(gu_goi.xoa("khoi-dau")["ok"])
        self.assertFalse(gu_goi.xoa("khong-co")["ok"])
        self.assertTrue(gu_goi.xoa("tam")["ok"])
        self.assertFalse((self.data / "gu" / "tam").exists())
        cu = self._vao_cu()
        self.assertEqual(len(cu), 1); self.assertTrue(cu[0].startswith("tam-"))
        self.assertTrue((self.data / "gu" / "_cu" / cu[0] / "goi.json").is_file())    # cất, không xoá cứng
        self.assertTrue((self.kid / "goi.json").is_file())

    def test_dat_mac_dinh(self):
        gu_goi.nhan_ban("kid", "b", "B")
        self.assertTrue(gu_goi.dat_mac_dinh("b")["ok"])
        self.assertEqual(json.loads((self.data / "config.json").read_text(encoding="utf-8"))["gu_mac_dinh"], "b")
        self.assertFalse(gu_goi.dat_mac_dinh("khong-co")["ok"])
        self.assertTrue(gu_goi.xoa("kid")["ok"])                   # hết là mặc định → xoá được (vẫn chỉ cất)

    def test_xuat_bo_git_va_lich_su(self):
        z = zipfile.ZipFile(io.BytesIO(gu_goi.xuat_zip("kid")))
        ten = set(z.namelist())
        self.assertIn("goi.json", ten); self.assertIn("duyet.json", ten); self.assertIn("ai/dao-dien.md", ten)
        self.assertIn("tai-nguyen/f.ttf", ten); self.assertIn(gu_goi.HUONG_DAN, ten)
        self.assertIn(gu_goi.PROMPT, ten); self.assertIn("_mac-dinh/duyet.json", ten)   # đủ đồ để đưa AI làm gu
        self.assertFalse([t for t in ten if t.startswith((".git", "lich-su"))], ten)
        self.assertIsNone(gu_goi.xuat_zip("khong-co"))

    def test_xuat_roi_nhap_lai(self):
        z = gu_goi.xuat_zip("kid")
        r = gu_goi.nhap_zip(z)
        self.assertTrue(r["ok"] and r["trung"], r)                 # id đã có → hỏi, chưa ghi gì
        r = gu_goi.nhap_zip(z, "moi", "kid-nhap")
        self.assertTrue(r["ok"] and r["id"] == "kid-nhap", r)
        moi = self.data / "gu" / "kid-nhap"
        self.assertEqual(json.loads((moi / "goi.json").read_text(encoding="utf-8"))["id"], "kid-nhap")
        self.assertFalse((moi / gu_goi.HUONG_DAN).exists())
        self.assertFalse((moi / gu_goi.PROMPT).exists()); self.assertFalse((moi / "_mac-dinh").exists())
        self.assertTrue(gu.nap("kid-nhap").goi.id == "kid-nhap")

    def test_nhap_zip_slip_va_tuyet_doi(self):
        for ten in ("../evil.json", "ai/../../evil.json", "/abs/evil.json", "C:/evil.json", "..\\evil.json"):
            r = gu_goi.nhap_zip(_zip({"goi.json": _goi_json(), ten: "{}"}))
            self.assertFalse(r["ok"], ten)
        self.assertFalse((self.data / "gu" / "moi").exists())
        self.assertFalse((self.data / "evil.json").exists() or (self.data.parent / "evil.json").exists())

    def test_nhap_symlink(self):
        bo = io.BytesIO()
        with zipfile.ZipFile(bo, "w") as z:
            z.writestr("goi.json", _goi_json())
            i = zipfile.ZipInfo("lien-ket.json"); i.external_attr = (0o120777 << 16)
            z.writestr(i, "/etc/passwd")
        self.assertFalse(gu_goi.nhap_zip(bo.getvalue())["ok"])

    def test_nhap_duoi_la_bi_bo_qua(self):
        r = gu_goi.nhap_zip(_zip({"goi.json": _goi_json(), "x.py": "import os", "r/y.tsx": "x", "a.exe": "MZ", "chu.otf": "f",
                                  ".gitignore": "x", "am.json": "{}"}))
        self.assertTrue(r["ok"], r)
        self.assertEqual(sorted(r["bo_qua"]), ["a.exe", "r/y.tsx", "x.py"])
        moi = self.data / "gu" / "moi"
        self.assertTrue((moi / "chu.otf").is_file() and (moi / "am.json").is_file())
        self.assertFalse((moi / "x.py").exists() or (moi / ".gitignore").exists() or (moi / "a.exe").exists())

    def test_nhap_thu_muc_goc_trong_zip(self):
        r = gu_goi.nhap_zip(_zip({"thu-muc/goi.json": _goi_json(), "thu-muc/duyet.json": "{}", "ngoai.json": "{}"}))
        self.assertTrue(r["ok"], r)
        self.assertTrue((self.data / "gu" / "moi" / "duyet.json").is_file())
        self.assertFalse((self.data / "gu" / "moi" / "ngoai.json").exists())

    def test_nhap_qua_lon_va_qua_nhieu(self):
        with mock.patch.object(gu_goi, "TOI_DA_BYTE", 100):
            r = gu_goi.nhap_zip(_zip({"goi.json": _goi_json(), "a.json": "x" * 500}))
            self.assertFalse(r["ok"]); self.assertIn("lớn", r["loi"])
        with mock.patch.object(gu_goi, "TOI_DA_FILE", 2):
            self.assertFalse(gu_goi.nhap_zip(_zip({"goi.json": _goi_json(), "a.json": "{}", "b.json": "{}"}))["ok"])
        self.assertFalse((self.data / "gu" / "moi").exists())

    def test_nhap_goi_json_sai(self):
        self.assertFalse(gu_goi.nhap_zip(_zip({"am.json": "{}"}))["ok"])
        self.assertFalse(gu_goi.nhap_zip(_zip({"goi.json": "không phải json"}))["ok"])
        self.assertFalse(gu_goi.nhap_zip(_zip({"goi.json": json.dumps({"dinh_dang": 1, "id": "Sai Id", "ten": "x", "phien_ban": 1})}))["ok"])
        self.assertFalse(gu_goi.nhap_zip(b"khong phai zip")["ok"])
        self.assertEqual([p.name for p in (self.data / "gu").iterdir()], ["kid"])     # không để lại thư mục tạm

    def test_nhap_trung_id_thay_cat_cu(self):
        z = _zip({"goi.json": _goi_json("kid", "Kid mới", 9), "duyet.json": json.dumps({"dat_tu": 6})})
        r = gu_goi.nhap_zip(z)
        self.assertTrue(r["ok"] and r["trung"] and not r.get("chi_moi"), r)
        self.assertEqual(json.loads((self.kid / "goi.json").read_text(encoding="utf-8"))["phien_ban"], 5)     # chưa đụng
        r = gu_goi.nhap_zip(z, "thay")
        self.assertTrue(r["ok"] and r["thay"], r)
        self.assertEqual(json.loads((self.kid / "goi.json").read_text(encoding="utf-8"))["phien_ban"], 9)
        cu = self._vao_cu()
        self.assertEqual(len(cu), 1); self.assertTrue(cu[0].startswith("kid-"))
        self.assertTrue((self.data / "gu" / "_cu" / cu[0] / "lich-su" / "x.json").is_file())    # gói cũ còn nguyên

    def test_nhap_moi_id_phai_hop_le(self):
        z = _zip({"goi.json": _goi_json("kid")})
        self.assertFalse(gu_goi.nhap_zip(z, "moi", "kid")["ok"])           # vẫn trùng
        self.assertFalse(gu_goi.nhap_zip(z, "moi", "../x")["ok"])
        self.assertFalse(gu_goi.nhap_zip(z, "moi", None)["ok"])

    def test_khong_bao_gio_thay_khoi_dau(self):
        z = _zip({"goi.json": _goi_json("khoi-dau", "Giả khởi đầu", 99)})
        r = gu_goi.nhap_zip(z)
        self.assertTrue(r["trung"] and r["chi_moi"], r)
        self.assertFalse(gu_goi.nhap_zip(z, "thay")["ok"])
        self.assertFalse((self.data / "gu" / "khoi-dau").exists())
        self.assertEqual(self._vao_cu(), [])
        self.assertTrue(gu_goi.nhap_zip(z, "moi", "khoi-dau-ban-khac")["ok"])

    def test_ten_trung_them_ma_goi(self):
        r = gu_goi.nhap_zip(_zip({"goi.json": _goi_json("kid", "Gu Kid")}), "moi", "kid-2")
        self.assertEqual(r["ten"], "Gu Kid (kid-2)")
        self.assertEqual(json.loads((self.data / "gu" / "kid-2" / "goi.json").read_text(encoding="utf-8"))["ten"], "Gu Kid (kid-2)")
        gu_goi.nhan_ban("kid", "kid-3", "Gu Kid")
        self.assertEqual(gu_goi.kiem("kid-3")["goi"]["ten"], "Gu Kid (kid-3)")
        gu_goi.nhan_ban("kid", "kid-4", "Tên riêng")
        self.assertEqual(gu_goi.kiem("kid-4")["goi"]["ten"], "Tên riêng")

    def test_dem_video_gu_chua_dang(self):
        sys.path.insert(0, str(GOC / "app"))
        import cong_trypost
        ra = self.data / "ra" / "2026-12-09"
        for ten, g in (("a", "kid"), ("b", "kid"), ("c", "khac"), ("d", None)):
            _ghi(ra / f"{ten}.mp4", "x")
            _ghi(ra / f"{ten}.json", {"gu": {"id": g}} if g else {})
        with mock.patch.object(cong_trypost, "cfg", lambda: {"duong_dan": {"ra": str(self.data / "ra")}}), \
             mock.patch.object(cong_trypost, "trang_thai_dang", lambda: {"b": {"trang_thai": "da_dang"}}), \
             mock.patch.object(cong_trypost, "kem", lambda v, d: v.with_suffix(d)):
            self.assertEqual(cong_trypost.dem_video_gu("kid"), 1)


if __name__ == "__main__":
    unittest.main()
