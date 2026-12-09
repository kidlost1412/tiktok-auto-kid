// THAM SỐ "GU" của từng viên gạch (tách gu pha 3): Python đọc gói gu rồi đưa vào props.hieu_ung (chu.json › hieu_ung.<gạch>) + props.vung_an_toan.
// Mỗi component gọi useHu('<gạch>', {…giá trị hiện hành…}): thiếu props (props cũ, bản dựng cũ) thì dùng đúng giá trị mặc định ghi tại chỗ gọi → hình y như trước.
// Mặc định ghi ở HAI nơi (đây và gu/_mac_dinh/chu.json): tests/test_hieu_ung.py so hai bên, lệch là đỏ.
// Vùng an toàn (230…1590) là của MÁY (engine/san_chuan.py), Python truyền xuống — không phải gu.
import {createContext, useContext} from 'react';

type Tri = number | string | boolean;
export type HieuUng = Record<string, Record<string, Tri>>;
type Ctx = {hu?: HieuUng; an?: number[]; kb?: Record<string, unknown>};   // kb: hiệu ứng chữ gói tự khai báo (props.khai_bao, ChuKhaiBao.tsx)
export const HuCtx = createContext<Ctx>({});

export const useHu = <T extends Record<string, Tri>>(ten: string, mac: T): T => ({...mac, ...(useContext(HuCtx).hu?.[ten] ?? {})}) as T;
export const useAn = (): [number, number] => {
  const a = useContext(HuCtx).an;
  return [a?.[0] ?? 230, a?.[1] ?? 1590];
};
export const useKb = (ten: string): unknown => useContext(HuCtx).kb?.[ten];
