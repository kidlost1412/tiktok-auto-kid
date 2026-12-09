"""Hiệu ứng chữ do gói khai báo bằng JSON (chu.json › hieu_ung_khai_bao): kiểm hợp lệ, kẹp, bỏ cái sai, mặc định không đổi video, khớp danh sách với ChuKhaiBao.tsx."""
import json
import re
import shutil
import sys
import tempfile
import unittest
from pathlib import Path

GOC = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(GOC / "engine"))
import gu  # noqa: E402
import san_chuan  # noqa: E402

TSX = (GOC / "remotion" / "src" / "hub" / "ChuKhaiBao.tsx").read_text(encoding="utf-8")
TOT = {"tung": "tu", "tu": {"y": 40, "opacity": 0}, "den": {"y": 0, "opacity": 1}, "ease": "power3.out", "dai_s": 0.4, "so_le_s": 0.05}


def _nap(chu):
    tam = Path(tempfile.mkdtemp())
    try:
        (tam / "goi.json").write_text(json.dumps({"dinh_dang": 1, "id": "thu", "ten": "Thử", "phien_ban": 1}), encoding="utf-8")
        (tam / "chu.json").write_text(json.dumps(chu, ensure_ascii=False), encoding="utf-8")
        return gu.nap(tam)
    finally:
        shutil.rmtree(tam, True)


def _kb(**doi):
    return _nap({"hieu_ung_khai_bao": {"moi": {**TOT, **doi}}})


class KiemKhaiBaoTest(unittest.TestCase):
    def test_hop_le_duoc_nhan_va_dien_mac_dinh(self):
        G = _nap({"hieu_ung_khai_bao": {"moi": {"tung": "chu", "tu": {"scale": 0.5, "mau": "#FFAA00"}, "ease": "back.out",
                                                "giua": [{"t": 0.5, "scale": 1.2}], "ra": {"den": {"opacity": 0}}}}})
        k = G.chu.hieu_ung_khai_bao.moi
        self.assertEqual((k.tung, k.ease, k.dai_s, k.so_le_s, k.am, k.toi_da), ("chu", "back.out", 0.3, 0, "fade", 2))
        self.assertEqual((k.giua[0].t, k.giua[0].scale, k.ra.dai_s, k.ra.ease), (0.5, 1.2, 0.2, "power3.in"))
        self.assertEqual(list(G.canh_bao), [])

    def test_so_ngoai_khoang_bi_kep(self):
        G = _kb(tu={"scale": 99, "opacity": 0}, dai_s=50)
        self.assertEqual((G.chu.hieu_ung_khai_bao.moi.tu.scale, G.chu.hieu_ung_khai_bao.moi.dai_s), (4, 2.0))
        self.assertEqual(sum("vượt giới hạn" in c for c in G.canh_bao), 2)

    def test_cai_sai_bi_bo_kem_canh_bao(self):
        sai = [dict(tu={"skew": 3}), dict(ease="bounce.out"), dict(tung="nua"), dict(am="boom"), dict(giua=[{"t": 0.6, "y": 1}, {"t": 0.4, "y": 2}]),
               dict(giua=[{"t": 1.0, "y": 1}]), dict(tu={"mau": "do"}), dict(tu={"y": "cao"}), dict(tu={}, den={}), dict(ra={"den": {"mau": "#FFFFFF"}}),
               dict(cua_la=1), dict(dai_s="lau")]
        for s in sai:
            with self.subTest(s):
                G = _kb(**s)
                self.assertNotIn("moi", G.chu.hieu_ung_khai_bao)
                self.assertTrue(any("hieu_ung_khai_bao.moi" in c for c in G.canh_bao))

    def test_ten_trung_kieu_co_san_hoac_sai_dang(self):
        G = _nap({"hieu_ung_khai_bao": {"slam": TOT, "Co Hoa": TOT, "ok": TOT}})
        self.assertEqual(list(G.chu.hieu_ung_khai_bao), ["troi_len", "bung_chu", "ok"])
        self.assertEqual(len(G.canh_bao), 2)

    def test_hong_mot_cai_khong_keo_cai_khac(self):
        G = _nap({"hieu_ung_khai_bao": {"hong": {**TOT, "ease": "x"}, "tot": TOT}})
        self.assertIn("tot", G.chu.hieu_ung_khai_bao)
        self.assertNotIn("hong", G.chu.hieu_ung_khai_bao)

    def test_gia_tri_la_khong_phai_nhom(self):
        G = _nap({"hieu_ung_khai_bao": {"x": 5}})
        self.assertNotIn("x", G.chu.hieu_ung_khai_bao)

    def test_kieu_vao_chi_nhan_ten_co_that(self):
        kv = {"warn": ["slam", "moi", "khong_co", "troi_len"]}
        G = _nap({"hieu_ung_khai_bao": {"moi": TOT}, "chu_theo_loi": {"kieu_vao": kv}})
        self.assertEqual(list(G.chu.chu_theo_loi.kieu_vao.warn), ["slam", "moi", "troi_len"])
        self.assertTrue(any("khong_co" in c for c in G.canh_bao))
        G = _nap({"hieu_ung_khai_bao": {"moi": {**TOT, "ease": "x"}}, "chu_theo_loi": {"kieu_vao": {"warn": ["slam", "moi"]}}})     # khai báo hỏng → tên bị bỏ khỏi danh sách
        self.assertEqual(list(G.chu.chu_theo_loi.kieu_vao.warn), ["slam"])


class MacDinhKhongDoiTest(unittest.TestCase):
    def test_mac_dinh_sach_va_khong_ai_dung(self):
        G = gu.nap("khoi-dau")
        self.assertEqual(list(G.canh_bao), [])
        self.assertTrue(G.chu.hieu_ung_khai_bao)                                     # có ví dụ…
        dung = {m for ds in G.chu.chu_theo_loi.kieu_vao.values() for m in ds}
        self.assertEqual(dung & set(G.chu.hieu_ung_khai_bao), set())                 # …nhưng không kiểu vào nào bốc tới
        self.assertTrue(dung <= set(san_chuan.MODE_GOC))
        goc = json.loads((GOC / "gu" / "_mac_dinh" / "chu.json").read_text(encoding="utf-8"))["chu_theo_loi"]["kieu_vao"]
        self.assertEqual({k: list(v) for k, v in G.chu.chu_theo_loi.kieu_vao.items()}, goc)

    def test_khoi_chu_theo_loi_khong_ra_kieu_khai_bao(self):
        import random
        import chu_theo_loi as CTL
        sents = [{"text": "Lúa héo vàng", "s": 0.0, "e": 1.5, "words": [{"w": "Lúa", "s": 0.0, "e": 0.4}, {"w": "héo", "s": 0.5, "e": 0.9}, {"w": "vàng", "s": 1.0, "e": 1.5}]},
                 {"text": "Bón 2 lít", "s": 2.0, "e": 3.0, "words": [{"w": "Bón", "s": 2.0, "e": 2.3}, {"w": "2", "s": 2.4, "e": 2.6}, {"w": "lít", "s": 2.7, "e": 3.0}]}]
        loi = CTL.tao_khoi(sents, [], "Kích Rễ", 4.0, random.Random(1))
        self.assertTrue(loi["khoi"])
        self.assertTrue({x["mode"] for x in loi["khoi"]} <= set(san_chuan.MODE_GOC))
        self.assertTrue(all(x["loai"] in ("loi_khep",) or x["loai"][4:] in san_chuan.MODE_GOC or x["loai"].startswith("loi_hook_") for x in CTL.lich_am(loi)))

    def test_lich_am_kieu_khai_bao_dung_tieng_da_chon(self):
        import chu_theo_loi as CTL
        loi = {"khoi": [{"mode": "moi", "kf": 3, "f1": 30, "key": "A", "vai": "res", "deco": None}]}
        CTL.KHAI_BAO["moi"] = {"am": "slam"}
        self.addCleanup(CTL.KHAI_BAO.pop, "moi")
        self.assertEqual(CTL.lich_am(loi)[0]["loai"], "loi_slam")


class KhopTsxTest(unittest.TestCase):
    def test_danh_sach_khop_chu_khai_bao_tsx(self):
        self.assertEqual(set(re.findall(r"^\s+(\w+): Easing\.", TSX, re.M)), set(san_chuan.KB_HO_EASE))
        self.assertEqual(re.search(r"const NUT_SO = \[(.*?)\]", TSX).group(1).replace("'", "").replace(" ", "").split(","), list(san_chuan.KB_NUT))
        self.assertEqual(re.search(r"const TUNG = \[(.*?)\]", TSX).group(1).replace("'", "").replace(" ", "").split(","), list(san_chuan.KB_TUNG))

    def test_vi_du_mac_dinh_dung_het_thuoc_tinh_hop_le(self):
        for ten, k in gu.nap("khoi-dau").chu.hieu_ung_khai_bao.items():
            self.assertTrue(set(k.tu) | set(k.den) <= set(san_chuan.KB_NUT) | {"mau"}, ten)


    def test_vi_du_trong_huong_dan_chay_duoc(self):
        md = (GOC / "gu" / "HUONG-DAN-SUA-GU.md").read_text(encoding="utf-8")
        vd = json.loads(re.search(r"```json\n(\{\s*\"hieu_ung_khai_bao\".*?)\n```", md, re.S).group(1))
        G = _nap(vd)
        self.assertEqual(list(G.canh_bao), [])
        self.assertIn("troi_nay", G.chu.chu_theo_loi.kieu_vao.warn)


if __name__ == "__main__":
    unittest.main()
