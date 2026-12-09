"""Tách gu pha 3: mặc định núm hiệu ứng ghi trong tsx (useHu) phải BẰNG chu.json › hieu_ung — lệch là hình đổi khi props thiếu hoặc khi gói không chỉnh."""
import json
import re
import unittest
from pathlib import Path

GOC = Path(__file__).resolve().parents[1]
HUB = GOC / "remotion" / "src" / "hub"
MAC_DINH = json.loads((GOC / "gu" / "_mac_dinh" / "chu.json").read_text(encoding="utf-8"))["hieu_ung"]
KIM_NEN = re.search(r"export const KIM_NEN = '([^']+)'", (HUB / "ChuLon.tsx").read_text(encoding="utf-8")).group(1)


def _tach_dau_phay(s):
    """Cắt chuỗi `a: 1, b: 'x, y'` ở dấu phẩy ngoài ngoặc đơn."""
    ra, cur, q = [], "", None
    for c in s:
        if q:
            q = None if c == q else q
        elif c in "'\"":
            q = c
        elif c == ",":
            ra.append(cur); cur = ""; continue
        cur += c
    if cur.strip():
        ra.append(cur)
    return ra


def _gia_tri(v):
    v = v.strip()
    if v == "KIM_NEN":
        return KIM_NEN
    if v[0] == "'":
        return v[1:-1]
    return float(v) if "." in v else int(v)


def _doc_tsx():
    """{gạch: {núm: giá trị}} gộp mọi lời gọi useHu('gạch', {...}); cùng núm khác giá trị giữa các chỗ gọi → ghi lại để báo."""
    ra, lech = {}, []
    for f in sorted(HUB.glob("*.tsx")):
        s = f.read_text(encoding="utf-8")
        for m in re.finditer(r"useHu\('([a-z0-9_]+)',\s*\{", s):
            i, d, q = m.end(), 1, None
            while d:
                c = s[i]
                if q:
                    q = None if c == q else q
                elif c in "'\"":
                    q = c
                elif c == "{":
                    d += 1
                elif c == "}":
                    d -= 1
                i += 1
            for kv in _tach_dau_phay(s[m.end():i - 1]):
                k, _, v = kv.partition(":")
                k, v = k.strip(), _gia_tri(v)
                if ra.setdefault(m.group(1), {}).setdefault(k, v) != v:
                    lech.append(f"{m.group(1)}.{k} ({f.name})")
    return ra, lech


class HieuUngTest(unittest.TestCase):
    def test_tsx_khop_mac_dinh(self):
        tsx, lech = _doc_tsx()
        self.assertEqual(lech, [], "cùng một gạch gọi ở hai nơi với mặc định khác nhau")
        json_ = {g: {k: v for k, v in n.items() if not k.startswith("_")} for g, n in MAC_DINH.items() if not g.startswith("_")}
        self.assertEqual(sorted(tsx), sorted(json_), "gạch có trong tsx mà thiếu trong chu.json (hoặc ngược lại)")
        sai = [f"{g}.{k}: tsx={tsx[g].get(k)!r} json={v!r}" for g, n in json_.items() for k, v in n.items() if tsx[g].get(k) != v]
        thieu = [f"{g}.{k}" for g, n in tsx.items() for k in n if k not in json_[g]]
        self.assertEqual((sai, thieu), ([], []))

    def test_mac_dinh_nam_trong_san(self):
        import sys
        sys.path.insert(0, str(GOC / "engine"))
        import san_chuan
        ra = []
        for duong, (thap, cao) in san_chuan.KHOANG.items():
            if not duong.startswith("chu.hieu_ung."):
                continue
            _, _, g, k = duong.split(".")
            v = MAC_DINH[g][k]
            if (thap is not None and v < thap) or (cao is not None and v > cao):
                ra.append(duong)
        self.assertEqual(ra, [])


if __name__ == "__main__":
    unittest.main()
