"""do_GET/do_POST gán biến trùng tên hàm của server (vd `dung`) → cả hàm coi tên đó là biến cục bộ,
gọi hàm thật thì UnboundLocalError và yêu cầu chết im (nút Dừng hỏng từ 01/12 tới 12/12)."""
import ast
import unittest
from pathlib import Path

SERVER = Path(__file__).resolve().parents[1] / "app" / "server.py"


class TenCheTest(unittest.TestCase):
    def test_handler_khong_che_ham_cua_server(self):
        cay = ast.parse(SERVER.read_text(encoding="utf-8"))
        ham = {n.name for n in cay.body if isinstance(n, ast.FunctionDef)}
        che = []
        for n in ast.walk(cay):
            if isinstance(n, ast.FunctionDef) and n.name.startswith("do_"):
                gan = {m.id for m in ast.walk(n) if isinstance(m, ast.Name) and isinstance(m.ctx, ast.Store)}
                che += [f"{n.name}: {t}" for t in sorted(gan & ham)]
        self.assertEqual(che, [])


if __name__ == "__main__":
    unittest.main()
