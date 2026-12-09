// CHỮ KHAI BÁO: kiểu vào của chữ "Theo lời" do GÓI GU khai báo bằng JSON (chu.json › hieu_ung_khai_bao), không có mã trong gói.
// Một khai báo = {tung, tu → [giua…] → den, ease, dai_s, so_le_s, ra?}; mỗi đơn vị (chữ cái / từ / cả từ chính / cả khối) chạy từ trạng thái `tu` sang `den`, lệch nhau so_le_s.
// Chỉ tính bằng số khung hiện tại (không Math.random, không đồng hồ) → các tab dựng song song ra cùng hình. Khai báo sai ở bất kỳ chỗ nào → kiemKb trả null → ChuTheoLoi dùng kiểu 'slam'.
// Danh sách thuộc tính và ease phải khớp engine/san_chuan.py (KB_*): tests/test_khai_bao.py so hai bên.
import React from 'react';
import {Easing, interpolate, interpolateColors, useCurrentFrame, useVideoConfig} from 'remotion';
import type {LoiKhoi} from './ChuTheoLoi';
import {useKb} from './thamSo';

const NUT_SO = ['scale', 'x', 'y', 'rotate', 'opacity', 'blur'] as const;
type NutSo = typeof NUT_SO[number];
type Nut = Partial<Record<NutSo, number>> & {mau?: string};
const TRUNG: Record<NutSo, number> = {scale: 1, x: 0, y: 0, rotate: 0, opacity: 1, blur: 0};   // giá trị "đứng yên": thuộc tính thiếu ở tu/den thì về đây
const TUNG = ['chu', 'tu', 'dong', 'ca_khoi'] as const;
export type Kb = {tung: typeof TUNG[number]; tu: Nut; den: Nut; giua: (Nut & {t: number})[]; ease: string; dai_s: number; so_le_s: number;
  ra?: {den: Nut; dai_s: number; ease: string}};

const FAMILIA = {          // tên kiểu GSAP → Easing của Remotion
  power1: Easing.quad,
  power2: Easing.cubic,
  power3: Easing.poly(4),
  power4: Easing.poly(5),
  expo: Easing.exp,
  sine: Easing.sin,
  circ: Easing.circle,
  back: Easing.back(1.7),
};
const easeCua = (ten: string): ((p: number) => number) | null => {
  if (ten === 'none') return (p) => p;
  const [ho, chieu] = ten.split('.');
  const f = (FAMILIA as Record<string, ((p: number) => number) | undefined>)[ho];
  return f && chieu === 'in' ? Easing.in(f) : f && chieu === 'out' ? Easing.out(f) : f && chieu === 'inOut' ? Easing.inOut(f) : null;
};

const so = (v: unknown): v is number => typeof v === 'number' && Number.isFinite(v);
const nutHopLe = (d: unknown, mau = true): Nut | null => {
  if (!d || typeof d !== 'object') return null;
  const ra: Nut = {};
  for (const [k, v] of Object.entries(d as Record<string, unknown>)) {
    if (k === 'mau' && mau && typeof v === 'string' && /^#[0-9A-Fa-f]{6}$/.test(v)) ra.mau = v;
    else if ((NUT_SO as readonly string[]).includes(k) && so(v)) ra[k as NutSo] = v;
    else return null;
  }
  return ra;
};

// Kiểm khai báo (Python đã kiểm; đây là lớp phòng thân thứ hai cho props cũ/sửa tay): đúng hình → Kb, sai chỗ nào → null.
export const kiemKb = (x: unknown): Kb | null => {
  if (!x || typeof x !== 'object') return null;
  const o = x as Record<string, unknown>;
  const tu = nutHopLe(o.tu ?? {}), den = nutHopLe(o.den ?? {});
  if (!tu || !den || !(TUNG as readonly unknown[]).includes(o.tung) || typeof o.ease !== 'string' || !easeCua(o.ease) || !so(o.dai_s) || o.dai_s <= 0) return null;
  const giua: Kb['giua'] = [];
  for (const m of Array.isArray(o.giua) ? o.giua : []) {
    const {t, ...nut} = (m ?? {}) as Record<string, unknown>;
    const n = nutHopLe(nut);
    if (!n || !so(t) || t <= (giua[giua.length - 1]?.t ?? 0) || t >= 1) return null;
    giua.push({...n, t});
  }
  let ra: Kb['ra'];
  if (o.ra) {
    const r = o.ra as Record<string, unknown>, rd = nutHopLe(r.den, false);
    if (!rd || !so(r.dai_s) || r.dai_s <= 0 || typeof r.ease !== 'string' || !easeCua(r.ease)) return null;
    ra = {den: rd, dai_s: r.dai_s, ease: r.ease};
  }
  return {tung: o.tung as Kb['tung'], tu, den, giua, ease: o.ease, dai_s: o.dai_s, so_le_s: so(o.so_le_s) && o.so_le_s > 0 ? o.so_le_s : 0, ra};
};

// Khai báo của một kiểu vào (tên = chu_theo_loi.kieu_vao); không có / hỏng → null.
export const useKbMode = (mode: string): Kb | null => kiemKb(useKb(mode));

type Tinh = Record<NutSo, number> & {mau?: string};
const lerpNut = (kb: Kb, k: NutSo | 'mau', e: number, cuoi?: string): number | string | undefined => {
  const diem = [{t: 0, v: kb.tu[k]}, ...kb.giua.map(m => ({t: m.t, v: m[k]})), {t: 1, v: kb.den[k]}];
  if (diem.every(d => d.v === undefined) || (k === 'mau' && !cuoi)) return undefined;
  const dung = diem.filter((d, i) => d.v !== undefined || i === 0 || i === diem.length - 1).map(d => ({t: d.t, v: d.v ?? (k === 'mau' ? cuoi : TRUNG[k as NutSo])}));
  if (k === 'mau') return interpolateColors(e, dung.map(d => d.t), dung.map(d => String(d.v)));
  return interpolate(e, dung.map(d => d.t), dung.map(d => Number(d.v)));    // e có thể vượt 0…1 (ease 'back') → ngoại suy tiếp đoạn cuối: đúng ý "nảy quá"
};

// Trạng thái lúc `s` giây kể từ khi đơn vị bắt đầu; trước đó (s < 0) = trạng thái tu.
const vao = (kb: Kb, s: number, cuoi?: string): Partial<Tinh> => {
  const e = easeCua(kb.ease)!(Math.max(0, Math.min(1, s / kb.dai_s)));
  const ra: Partial<Tinh> = {};
  for (const k of NUT_SO) ra[k] = lerpNut(kb, k, e) as number | undefined;
  ra.mau = lerpNut(kb, 'mau', e, cuoi) as string | undefined;
  return ra;
};

// Phần "ra" cuối khối: từ đứng yên về ra.den trong ra.dai_s giây cuối (còn `conLai` giây).
const raCuoi = (kb: Kb, conLai: number): Partial<Tinh> => {
  if (!kb.ra) return {};
  const e = easeCua(kb.ra.ease)!(Math.max(0, Math.min(1, 1 - conLai / kb.ra.dai_s)));
  const o: Partial<Tinh> = {};
  for (const k of NUT_SO) if (kb.ra.den[k] !== undefined) o[k] = interpolate(e, [0, 1], [TRUNG[k], kb.ra.den[k]!]);
  return o;
};

const css = (a: Partial<Tinh>, b: Partial<Tinh> = {}, loc = ''): React.CSSProperties => {
  const g = (k: NutSo, nhan: boolean) => (a[k] ?? TRUNG[k]) * (nhan ? (b[k] ?? 1) : 1) + (nhan ? 0 : (b[k] ?? 0));     // scale/opacity nhân, còn lại cộng
  const blur = g('blur', false);
  return {opacity: g('opacity', true), transform: `translate(${g('x', false)}px, ${g('y', false)}px) rotate(${g('rotate', false)}deg) scale(${g('scale', true)})`,
    ...(blur > 0 || loc ? {filter: `${loc} blur(${blur}px)`.trim()} : {})};
};

// TỪ CHÍNH theo khai báo: mặt chữ (`mat`) đặt trên từng đơn vị như kiểu gõ/rơi; `t` = khung kể từ lúc từ chính hiện (đã ≥ 0).
export const TuChinhKb: React.FC<{b: LoiKhoi; kb: Kb; base: React.CSSProperties; khung: React.CSSProperties; mat: React.CSSProperties; t: number}> = ({b, kb, base, khung, mat, t}) => {
  const {fps} = useVideoConfig();
  const key = b.key.normalize('NFC');
  if (kb.tung === 'ca_khoi') return <div style={base}>{key}</div>;               // cả khối chạy ở KhoiKb (bọc ngoài)
  const don = kb.tung === 'chu' ? Array.from(key) : kb.tung === 'tu' ? key.split(' ').filter(Boolean) : [key];
  const rieng = b.look === 'flat';                                                // màu khai báo chỉ ăn vào chữ màu trơn (gloss/hop/vien có mặt chữ riêng)
  const ra = css({}, raCuoi(kb, (b.f1 - (t + b.kf)) / fps));
  return <div style={{...khung, ...ra}}>{don.map((c, i) => {
    const s = t / fps - i * kb.so_le_s;
    const v = vao(kb, s, b.mau);
    return <React.Fragment key={i}>{kb.tung === 'tu' && i > 0 ? ' ' : ''}<span style={{...mat, display: 'inline-block', whiteSpace: 'pre', ...css(v, {}, String(mat.filter ?? '')),
      ...(rieng && v.mau ? {color: v.mau} : {})}}>{c}</span></React.Fragment>;
  })}</div>;
};

// Kiểu 'ca_khoi': bọc cả khối (chữ dẫn + từ chính + đuôi) rồi chạy từ lúc khối bắt đầu. Không phải ca_khoi → trả nguyên con, không thêm lớp nào.
export const KhoiKb: React.FC<{b: LoiKhoi; children: React.ReactNode}> = ({b, children}) => {
  const f = useCurrentFrame();
  const {fps} = useVideoConfig();
  const kb = useKbMode(b.mode);
  if (!kb || kb.tung !== 'ca_khoi') return <>{children}</>;
  return <div style={{position: 'relative', width: '100%', display: 'flex', flexDirection: 'column', alignItems: 'center', ...css(vao(kb, (f - b.f0) / fps), raCuoi(kb, (b.f1 - f) / fps))}}>{children}</div>;
};
