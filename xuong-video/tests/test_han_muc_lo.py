"""Chi phí lô: tách đúng từng lô khi token.csv còn tiêu đề cũ (thiếu cột "lo"); hạn mức trước → sau lô; ElevenLabs đọc từ API (giả lập)."""
import json, os, sys, tempfile, time, unittest
from pathlib import Path
from unittest import mock

os.environ.setdefault("XUONG_DATA", tempfile.mkdtemp(prefix="xv-hanmuc-"))
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "engine"))

import ai  # noqa: E402
import ekip  # noqa: E402
import tk_agy  # noqa: E402
import giong  # noqa: E402

DAU_CU = "luc,vai,model,effort,giay,vao,vao_cache_tao,vao_cache_doc,ra,usd_uoc,luot,so_anh,tai_khoan,video\n"


class TachLoTest(unittest.TestCase):
    def test_tieu_de_cu_van_tach_dung_lo(self):
        ls = ekip.HUB / "lich-su"; ls.mkdir(parents=True, exist_ok=True)
        (ls / "lo.jsonl").unlink(missing_ok=True)
        luc = time.strftime("%Y-%m-%d %H:%M:%S")
        dong = lambda lo: f"{luc},đạo diễn,opus,medium,1,100,0,0,10,0.1,1,0,tk3,v,{lo}\n"
        (ls / "token.csv").write_text(DAU_CU + dong("a") * 2 + dong("b") * 5, encoding="utf-8-sig")
        with mock.patch.object(ekip, "anh_han_muc", return_value={}):
            ekip.bao_chi_phi(time.time() - 60, 2, lambda *_: None, "a")
        d = json.loads((ls / "lo.jsonl").read_text(encoding="utf-8").splitlines()[-1])
        self.assertEqual(d["luot_ai"], 2); self.assertEqual(d["token"], 220)


class HaoHanMucTest(unittest.TestCase):
    def test_truoc_sau(self):
        t = {"tk3": {"h5": 10, "tuan": 40}, "_eleven": {"dung": 1000, "gioi_han": 100000}}
        s = {"tk3": {"h5": 31, "tuan": 43}, "tk1": {"h5": 5, "tuan": 5}, "_eleven": {"dung": 5000, "gioi_han": 100000}}
        h = ekip.hao_han_muc(t, s, {"tk3": 21})
        self.assertEqual(h["tk3"], {"h5": [10, 31], "tuan": [40, 43]})
        self.assertNotIn("tk1", h); self.assertEqual(h["_eleven"], [1000, 5000, 100000])

    def test_cua_so_qua_reset_la_0(self):
        st = {"tk1": {"five_hour": {"pct": 0.8, "reset": time.time() - 10}, "seven_day": {"pct": 0.5, "reset": time.time() + 999}}}
        with mock.patch("ai.doc_trang_thai", return_value=st), mock.patch("ai.doc_han_muc_nhanh", return_value=None):
            a = ekip.anh_han_muc(eleven=False)
        self.assertEqual(a["tk1"], {"h5": 0, "tuan": 50})


class DocNhanhTest(unittest.TestCase):
    def test_doc_va_ghi_trang_thai(self):
        import ai
        d = Path(tempfile.mkdtemp()); (d / ".credentials.json").write_text(json.dumps(
            {"claudeAiOauth": {"accessToken": "x", "expiresAt": (time.time() + 3600) * 1000}}), encoding="utf-8")
        tra = json.dumps({"five_hour": {"utilization": 6.0, "resets_at": "2026-11-27T14:40:00+00:00"},
                          "seven_day": {"utilization": 95.0, "resets_at": "2026-11-27T20:00:00+00:00"}}).encode()
        f_tk = d / "tk.json"
        with mock.patch.object(ai, "ds_tai_khoan", return_value=[{"ma": "tk9", "ten": "t", "thu_muc": str(d)}]), \
                mock.patch.object(ai, "F_TK", f_tk), mock.patch("urllib.request.urlopen", return_value=mock.Mock(read=lambda: tra)):
            x = ai.doc_han_muc_nhanh("tk9")
        self.assertEqual((x["five_hour"]["pct"], x["seven_day"]["pct"]), (0.06, 0.95))
        self.assertGreater(x["five_hour"]["reset"], 1.7e9)

    def test_phien_het_han_khong_goi_mang(self):
        import ai
        d = Path(tempfile.mkdtemp()); (d / ".credentials.json").write_text(json.dumps(
            {"claudeAiOauth": {"accessToken": "x", "expiresAt": (time.time() - 10) * 1000}}), encoding="utf-8")
        with mock.patch.object(ai, "ds_tai_khoan", return_value=[{"ma": "tk9", "ten": "t", "thu_muc": str(d)}]), \
                mock.patch("urllib.request.urlopen", side_effect=AssertionError("không được gọi mạng")):
            self.assertIsNone(ai.doc_han_muc_nhanh("tk9"))


class NhieuTaiKhoanAgyTest(unittest.TestCase):
    TK = [{"ma": "a1", "ten": "1", "thu_muc": None}, {"ma": "a2", "ten": "2", "thu_muc": "x"}]
    C = {"tai_khoan_agy": TK}

    def test_doc_usage(self):
        b = lambda i, w, con: {"id": i, "window": w, "remaining_fraction": con, "reset_time": "2026-11-30T09:03:13Z"}
        j = json.dumps({"command": {"data": {"groups": [{"buckets": [b("gemini-weekly", "weekly", 0.4), b("gemini-5h", "5h", 0.02)]},
                                                       {"buckets": [b("3p-5h", "5h", 1)]}]}}})
        f5, tuan = tk_agy.doc_usage(j)
        self.assertEqual((f5["pct"], tuan["pct"]), (0.98, 0.6)); self.assertGreater(f5["reset"], 1.7e9)
        self.assertEqual(tk_agy.doc_usage("Please sign in"), (None, None))

    def test_chon_ghim_va_het(self):
        w = lambda p: {"pct": p, "reset": time.time() + 999}
        with mock.patch.object(tk_agy, "doc_trang_thai", return_value={"a1": {"five_hour": w(0.5)}, "a2": {"five_hour": w(0.1)}}):
            self.assertEqual(tk_agy.chon(c=self.C, ghim="tu_dong")["ma"], "a2")
            self.assertEqual(tk_agy.chon(c=self.C, ghim="a1")["ma"], "a1")
            self.assertEqual(tk_agy.chon(c=self.C, ghim="a1", bo_qua=["a1"])["ma"], "a2")
        with mock.patch.object(tk_agy, "doc_trang_thai", return_value={"a1": {"five_hour": w(1)}, "a2": {"dang_nhap": False}}):
            self.assertRaises(ai.HetHanMuc, tk_agy.chon, c=self.C, ghim="tu_dong")

    def test_het_han_muc_chuyen_tai_khoan(self):
        goi = []

        def mot(tk, *a):
            goi.append(tk["ma"])
            if tk["ma"] == "a1":
                raise ai.AgyHetHanMuc("hết")
            return "ok", {}
        with mock.patch.object(tk_agy, "chon", side_effect=lambda bo_qua=(), ghim=None: next(t for t in self.TK if t["ma"] not in bo_qua)), \
                mock.patch.object(tk_agy, "mark_het") as het, mock.patch.object(ai, "_goi_agy_1", side_effect=mot):
            self.assertEqual(ai._goi_agy("x", "p", model="m")[0], "ok")
        self.assertEqual(goi, ["a1", "a2"]); het.assert_called_once_with("a1")

    def test_thieu_model_doi_tai_khoan_lien_va_nho(self):
        """02/12 Kid: "invalid model" ở một tài khoản → thử tài khoản khác ngay; lượt sau bỏ qua tài khoản thiếu model."""
        goi = []

        def mot(tk, *a):
            goi.append(tk["ma"])
            if tk["ma"] == "a1":
                raise ai.AgyThieuModel("invalid model selection")
            return "ok", {}
        chon = lambda bo_qua=(), ghim=None: next(t for t in self.TK if t["ma"] not in bo_qua)
        ai._AGY_THIEU.clear()
        with mock.patch.object(tk_agy, "chon", side_effect=chon), mock.patch.object(tk_agy, "mark_het") as het, \
                mock.patch.object(ai, "_goi_agy_1", side_effect=mot):
            self.assertEqual(ai._goi_agy("x", "p", model="m-moi")[0], "ok")
            self.assertEqual(ai._goi_agy("x", "p", model="m-moi")[0], "ok")
        self.assertEqual(goi, ["a1", "a2", "a2"]); het.assert_not_called()

    def test_can_xac_minh_doi_tai_khoan_va_ghi_ly_do(self):
        ra = json.dumps({"event": "result", "result": {"status": "ERROR", "error": "Eligibility check failed: Your current account is not eligible for Antigravity. Verify your account to continue"}})
        pr = mock.Mock(**{"communicate.return_value": (ra, "")})
        with mock.patch("subprocess.Popen", return_value=pr), mock.patch.object(ai, "he_thong", return_value=""), mock.patch("su_kien.noi_them"):
            self.assertRaises(ai.AgyCanXacMinh, ai._goi_agy_1, self.TK[0], "x", "p", None, "m", 5)
        goi = []

        def mot(tk, *a):
            goi.append(tk["ma"])
            if tk["ma"] == "a1":
                raise ai.AgyCanXacMinh("not eligible")
            return "ok", {}
        with mock.patch.object(tk_agy, "chon", side_effect=lambda bo_qua=(), ghim=None: next(t for t in self.TK if t["ma"] not in bo_qua)), \
                mock.patch.object(tk_agy, "ghi") as ghi, mock.patch.object(ai, "_goi_agy_1", side_effect=mot):
            self.assertEqual(ai._goi_agy("x", "p", model="m")[0], "ok")
        self.assertEqual(goi, ["a1", "a2"])
        self.assertIn("xác minh", ghi.call_args.kwargs["loi"])

    def test_moi_tai_khoan_deu_thieu_model_bao_ro(self):
        def chon(bo_qua=(), ghim=None):
            r = [t for t in self.TK if t["ma"] not in bo_qua]
            if not r:
                raise ai.HetHanMuc("hết")
            return r[0]
        ai._AGY_THIEU.clear()
        with mock.patch.object(tk_agy, "chon", side_effect=chon), \
                mock.patch.object(ai, "_goi_agy_1", side_effect=ai.AgyThieuModel("invalid model")):
            with self.assertRaisesRegex(RuntimeError, "Không tài khoản Antigravity nào có model"):
                ai._goi_agy("x", "p", model="m-x")
        ai._AGY_THIEU.clear()

    def test_token_suy_nghi_khong_dem_hai_lan(self):
        ra = json.dumps({"event": "result", "result": {"status": "SUCCESS", "response": "ok",
                         "usage": {"input_tokens": 100, "output_tokens": 40, "thinking_tokens": 30, "total_tokens": 140}}})
        pr = mock.Mock(**{"communicate.return_value": (ra, "")})
        with mock.patch("subprocess.Popen", return_value=pr), mock.patch.object(ai, "he_thong", return_value=""),                 mock.patch("su_kien.noi_them"):
            self.assertEqual(ai._goi_agy_1(self.TK[0], "x", "p", None, "m", 5)[1]["output_tokens"], 40)

    def test_moi_tai_khoan_mot_moi_truong(self):
        self.assertEqual(tk_agy.env(self.TK[1])[tk_agy.CO_FILE], "1")
        self.assertTrue(tk_agy.env(self.TK[1])["USERPROFILE"].endswith("x"))
        self.assertNotIn(tk_agy.CO_FILE, tk_agy.env(self.TK[0]))

    def test_giam_khao_agy_chi_dua_video(self):
        import dao_dien
        d = Path(tempfile.mkdtemp()); (d / "v.mp4").write_bytes(b"v"); (d / "a.jpg").write_bytes(b"a")
        thay = {}

        def gia(vai, p, anh, **kw):
            thay.update(ten=[f.name for f in anh], rieng=[f.name for f in anh[0].parent.iterdir()], **kw)
            return "{}", {}
        dao_dien.cham_gemini_cli("p", d / "a.jpg", d / "v.mp4", {"song_song": 1, "han_s": 120, "model": "gemini-4-x", "tk": "a2"}, runner=gia)
        dao_dien.cham_gemini_cli("p", d / "a.jpg", d / "v.mp4", {"song_song": 1, "han_s": 120, "model": "claude-sonnet-5-5-low", "tk": "a2"}, runner=gia)
        self.assertEqual(thay["ten"], ["to-anh.jpg"])      # model Claude qua agy không xem được video → đưa ảnh
        dao_dien.cham_gemini_cli("p", d / "a.jpg", d / "v.mp4", {"song_song": 1, "han_s": 120, "model": "gemini-4-x", "tk": "a2"}, runner=gia)
        self.assertEqual((thay["ten"], thay["rieng"], thay["ghim"], thay["timeout"]), (["video.mp4"], ["video.mp4"], "a2", 300))


class ChonGiamKhaoTest(unittest.TestCase):
    def cham(self, cfg, **kw):
        import dao_dien
        d = Path(tempfile.mkdtemp()); (d / "a.jpg").write_bytes(b"a")
        with mock.patch.object(dao_dien, "cfg_hub", return_value={"giam_khao": cfg}),                 mock.patch.object(dao_dien, "to_ban_dung", return_value=(d / "a.jpg", [])),                 mock.patch.object(dao_dien.prompt_mau, "dien", return_value="de"), mock.patch.object(dao_dien, "ctx_giam_khao", return_value={}):
            return dao_dien.giam_khao({}, "x.mp4", [], {}, d, **kw)

    def test_tat_cham_khong_goi_ai(self):
        with mock.patch.object(ai, "_goi", side_effect=AssertionError("không được gọi AI")):
            r = self.cham({"nao": "tat"})
        self.assertEqual((r["nguon"], r["diem"]), ("tat", None))

    def test_claude_cham_bang_anh_voi_model_da_chon(self):
        muc = json.dumps({"muc": [{"id": k, "dat": True} for k in __import__("kiem_may").AI_HOI]})
        with mock.patch.object(ai, "_goi", return_value=(muc, {})) as g:
            r = self.cham({"nao": "claude", "claude_model": "opus"})
        self.assertEqual((g.call_args.kwargs["nao"], g.call_args.kwargs["model"]), ("claude", "opus"))
        self.assertEqual(r["nguon"], "claude"); self.assertTrue(r["dat"])


class DaoDienGeminiTest(unittest.TestCase):
    def test_so_to_va_model_nang_cap(self):
        import dao_dien as dd
        with mock.patch.object(dd, "nao_ai", return_value="agy"), mock.patch.object(dd, "cfg_hub", return_value={}):
            self.assertEqual(dd.toi_da_to(), 4); self.assertEqual(dd.model_kho(), "gemini-4-carbon-high")
        with mock.patch.object(dd, "nao_ai", return_value="agy"), mock.patch.object(dd, "cfg_hub", return_value={"agy": {"toi_da_to": 5, "model_kho": "tat"}}):
            self.assertEqual((dd.toi_da_to(), dd.model_kho()), (5, ""))
        with mock.patch.object(dd, "nao_ai", return_value="claude"):
            self.assertEqual(dd.toi_da_to(), dd.TOI_DA_TO_SHEET)

    def _chay(self, tra, khoi_tao=("agy", {})):
        import dao_dien as dd
        goi = mock.Mock(side_effect=tra)
        ctx = {"cau": ""}; sents = [{"s": 0.1, "e": 2.9, "text": "a"}]
        with mock.patch.object(dd, "nao_ai", return_value="agy"), mock.patch.object(dd, "cfg_hub", return_value=khoi_tao[1]),                 mock.patch.object(dd, "ctx_dao_dien", return_value=(ctx, sents, 3.0, ["x"])), mock.patch.object(dd, "to_ung_vien", return_value=[]),                 mock.patch.object(dd, "de_dao_dien", return_value="de"), mock.patch.object(dd, "goi", goi),                 mock.patch.dict(sys.modules, {"nhanh_agy": mock.Mock(ctx_agy=lambda *a: None, gac_cong=lambda *a: [])}):
            r = dd.dao_dien("m", {}, {}, {}, [], "tvc_cao_cap", Path(tempfile.mkdtemp()), None)
        return r[0], goi, ctx

    def test_neon_hong_thi_hoi_lai_bang_carbon_mot_lan(self):
        edl, goi, ctx = self._chay([("xin chao", {}), ('{"cong_thuc": "c"}', {})])
        self.assertEqual(goi.call_count, 2); self.assertEqual(goi.call_args.kwargs["model"], "gemini-4-carbon-high")
        self.assertEqual(edl["_nang_model"], "gemini-4-carbon-high")
        self.assertIn("(2.8s)", ctx["cau"])                       # độ dài từng câu ghi sẵn cho Gemini

    def test_neon_tot_thi_khong_goi_carbon_va_carbon_hong_cung_chi_mot_lan(self):
        edl, goi, _ = self._chay([('{"cong_thuc": "c"}', {})])
        self.assertEqual(goi.call_count, 1); self.assertNotIn("_nang_model", edl)
        with self.assertRaises(ValueError):
            self._chay([("hỏng", {}), ("vẫn hỏng", {})])

    def test_chu_theo_loi_mau_json_khong_doi_khoi(self):
        import dao_dien as dd, prompt_mau
        p = dd.de_dao_dien(dd.__dict__.get("C", None) or type("C", (dict,), {"__missing__": lambda s, k: "<" + k + ">"})(), "chu_theo_loi", "dao-dien-agy")
        self.assertIn('"khoi":[],', p); self.assertNotIn("3–5 khối", p)


class HanMucGiongTest(unittest.TestCase):
    def test_doc_tu_api(self):
        sub = mock.Mock(character_count=1200, character_limit=100000, next_character_count_reset_unix=1, tier="creator")
        c = mock.Mock(); c.user.subscription.get.return_value = sub
        with mock.patch.object(giong, "client", return_value=c):
            h = giong.han_muc_giong()
        self.assertEqual((h["dung"], h["con"], h["goi"]), (1200, 98800, "creator"))

    def test_loi_khong_nem(self):
        with mock.patch.object(giong, "client", side_effect=RuntimeError("401 missing_permissions")):
            self.assertIn("quyền", giong.han_muc_giong()["loi"])


if __name__ == "__main__":
    unittest.main()
