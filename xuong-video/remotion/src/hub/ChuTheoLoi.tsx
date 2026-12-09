// KHUNG "CHỮ THEO LỜI" (v10 bọ trĩ kol-vip2 Kid duyệt, gộp vào app 23/11): không thẻ, không phụ đề chạy.
// Mỗi khối = chữ DẪN nhỏ thường hiện từng từ theo lời + TỪ CHÍNH viết hoa to hiện đúng lúc đọc (slam / type / fade), cắt cứng khi khối sau vào.
// Màu theo đoạn câu chuyện (máy gán ở engine/chu_theo_loi.py). Vàng kim chỉ ở chữ khổng lồ hook.
import {loadFont} from '@remotion/fonts';
import {fitText} from '@remotion/layout-utils';
import React from 'react';
import {AbsoluteFill, Easing, Img, interpolate, spring, staticFile, useCurrentFrame, useVideoConfig} from 'remotion';
import {Kim} from './ChuLon';
import {KhoiKb, TuChinhKb, useKbMode} from './ChuKhaiBao';
import {ChuKhongLoG, KhoiG} from './ChuTheoLoiG';
import {useHu} from './thamSo';

loadFont({family: 'BVP Bold', url: staticFile('BeVietnamPro-Bold.ttf'), weight: '700'});
loadFont({family: 'Anton', url: staticFile('Anton-Regular.ttf'), weight: '400'});

type Dan = {w: string; f: number; m?: string};     // m: màu riêng của chữ dẫn mang nghĩa nặng (héo, thối…) hoặc con số
// mode: chuỗi ngoài 8 kiểu có sẵn = hiệu ứng gói khai báo (ChuKhaiBao.tsx)
export type LoiKhoi = {f0: number; f1: number; dan: Dan[]; key: string; kf: number; duoi?: string; vai: string; mau: string; co: number;
  mode: 'slam' | 'type' | 'fade' | 'dau' | 'nay' | 'quet' | 'glitch' | 'roi' | (string & {}); deco?: 'shake' | 'under' | null; font: string;
  look: 'flat' | 'gloss' | 'hop' | 'vien'; icon?: 'gio' | null; vt: 'tren' | 'duoi'; y: number; nghieng?: number};
export type Loi = {khoi: LoiKhoi[]; hook?: {text: string; f0: number; f1: number; kieu: 'flicker' | 'flash' | 'drop'; top?: number;
  nguoi?: {dir: string; n: number; f0: number}} | null;     // nguoi: chuỗi PNG người đã tách (public/<dir>/frame_000001.png…) vẽ ĐÈ lên chữ khổng lồ → chữ nằm sau người
  qua?: {text: string; f0: number; f1: number; y: number; mau: string} | null; dan_mau: string};

export const RONG = 790;                     // rộng tối đa khối chữ (v10), căn giữa khung
export const LH = 1.14;                      // dòng đủ cao cho dấu tiếng Việt chữ hoa
export const BONG = '0 0 3px rgba(0,0,0,0.85), 0 3px 2px rgba(0,0,0,0.55), 0 8px 22px rgba(0,0,0,0.55)';   // viền tối mềm + bóng đổ
const clamp = (v: number, a: number, b: number) => Math.max(a, Math.min(b, v));

const toi = (hex: string, k: number) => {           // làm tối màu hex (mặt dưới chữ bóng)
  const n = parseInt(hex.replace('#', ''), 16);
  const c = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map(v => Math.round(v * k));
  return `rgb(${c.join(',')})`;
};

export const vua = (text: string, font: string, weight: string, toiDa: number, rong = RONG) =>
  Math.min(toiDa, fitText({text, withinWidth: rong, fontFamily: font, fontWeight: weight}).fontSize * 0.96);

const rgba = (hex: string, a: number) => {
  const n = parseInt(hex.replace('#', ''), 16);
  return `rgba(${(n >> 16) & 255},${(n >> 8) & 255},${n & 255},${a})`;
};

// Mặt chữ: gloss = bóng kim loại (tên hàng); hop = nhãn dán (nền màu, chữ tối); vien = chữ rỗng viền màu rồi đổ đầy; flat = màu trơn + bóng tối
export const useMat = () => useHu('loi_mat', {hop_chu: '#151515', hop_pad_tren: 0.02, hop_pad_ngang: 0.2, hop_pad_duoi: 0.06, hop_bo: 0.12, vien_day: 0.035, vien_min: 3, vien_tu_f: 8, vien_do_f: 7});
export const useKhoiHu = () => useHu('loi_khoi', {dan_ti_le: 0.62, dan_min: 56, duoi_ti_le: 0.58, dan_f: 3, dan_dx: 10, dan_dy: 12, dan_to: 0.82, dan_them: 0.18, dan_gian: '0.26em', gach_tu_f: 6, gach_mau: '#FF3B4A',
  lac_bien: 16, lac_tan: 9, duoi_tu_f: 4, duoi_vao_f: 4, gian_icon: 0.18});
export const useHookHu = () => useHu('loi_hook', {co_max: 280, rong: 1000, top: 170, vien: 0.06, flicker_lech: 10, flicker_lech_f: 12, flash_loe: 0.85, flash_loe_f: 8, flash_to: 1.15, flash_f: 6,
  drop_damping: 9, drop_stiffness: 160, drop_y: -520, ra_f: 4});
export const matChu = (b: LoiKhoi, px: number, t: number, M: ReturnType<typeof useMat>): React.CSSProperties => {
  if (b.look === 'gloss') return {backgroundImage: `linear-gradient(180deg,#FFFFFF 0%,${b.mau} 52%,${toi(b.mau === '#FFFFFF' ? '#C9D3DD' : b.mau, 0.72)} 100%)`,
    WebkitBackgroundClip: 'text', backgroundClip: 'text', WebkitTextFillColor: 'transparent',
    filter: 'drop-shadow(0 0 2px rgba(0,0,0,0.9)) drop-shadow(0 7px 12px rgba(0,0,0,0.6))'};
  if (b.look === 'hop') return {color: M.hop_chu, background: b.mau, padding: `${px * M.hop_pad_tren}px ${px * M.hop_pad_ngang}px ${px * M.hop_pad_duoi}px`, borderRadius: px * M.hop_bo,
    boxShadow: '0 8px 22px rgba(0,0,0,0.45)'};
  if (b.look === 'vien') return {color: rgba(b.mau, clamp((t - M.vien_tu_f) / M.vien_do_f, 0, 1)), WebkitTextStroke: `${Math.max(M.vien_min, px * M.vien_day)}px ${b.mau}`,
    paintOrder: 'stroke fill', textShadow: BONG};
  return {color: b.mau, textShadow: BONG};
};

const MAT_KEYS = ['backgroundImage', 'WebkitBackgroundClip', 'backgroundClip', 'WebkitTextFillColor', 'filter', 'color', 'textShadow', 'WebkitTextStroke', 'paintOrder'] as const;
export const tachMat = (base: React.CSSProperties) => {          // mặt chữ → đặt trên TỪNG chữ cái (kiểu gõ/rơi); hộp nền (hop) ở lại khối cha
  const khung: Record<string, unknown> = {...base}, mat: Record<string, unknown> = {};
  for (const k of MAT_KEYS) {
    if (k in base) { mat[k] = (base as Record<string, unknown>)[k]; delete khung[k]; }
  }
  return {khung: khung as React.CSSProperties, mat: mat as React.CSSProperties};
};

// TỪ CHÍNH — kiểu hiện: slam / type / fade (v10) + dau (đóng dấu) / nay (nảy) / quet (quét mở) / glitch (nhiễu màu) / roi (rơi từng chữ) — Kid 26/11
const TuChinh: React.FC<{b: LoiKhoi; px: number; t: number}> = ({b, px, t}) => {
  const {fps} = useVideoConfig();
  const M = useMat();
  const P = useHu('loi_chu', {roi_nhip_max: 2, roi_nhip_min: 0.4, roi_damping: 11, roi_stiffness: 210, roi_cao: 0.55, dau_f: 4, dau_to: 2.3, dau_rung: 5, dau_rung_den_f: 10, dau_goc: -7, dau_goc_them: 3,
    dau_vien: 0.05, dau_bo: 0.14, dau_pad: 0.16, nay_damping: 7, nay_stiffness: 230, nay_mass: 0.8, quet_f: 8, quet_nghieng: 14, glitch_f: 10, go_nhip_max: 1, go_nhip_min: 0.3, go_vao_f: 3,
    go_cao: 0.12, go_to_dau: 0.7, go_them: 0.3, mo_damping: 14, mo_stiffness: 190, mo_bay: 0.45, mo_f: 5, mo_nhoe: 5, va_to: 1.22, va_f: 5, va_nhoe: 6, va_nhoe_toc: 1.4});
  const kb = useKbMode(b.mode);       // kiểu do gói khai báo; sai/thiếu → null → rơi xuống 'slam' ở cuối
  const base: React.CSSProperties = {fontFamily: b.font, fontWeight: 900, fontSize: px, lineHeight: LH, whiteSpace: 'nowrap', ...matChu(b, px, t, M)};
  if (t < 0) return <div style={{...base, opacity: 0}}>{b.key}</div>;
  if (kb) {
    const {khung, mat} = tachMat(base);
    return <TuChinhKb b={b} kb={kb} base={base} khung={khung} mat={mat} t={t}/>;
  }
  // NFC: dấu tiếng Việt dạng tổ hợp không bị tách thành chữ riêng; nhịp từng chữ co lại khi từ dài để chữ cuối kịp hiện trước khi khối hết
  const chu = Array.from(b.key.normalize('NFC'));
  const con = Math.max(1, b.f1 - b.kf - 8);
  if (b.mode === 'roi') {              // từng chữ cái rơi từ trên xuống, nảy nhẹ khi chạm (≤ 2 khung/chữ)
    const {khung, mat} = tachMat(base);
    const n = Math.min(P.roi_nhip_max, Math.max(P.roi_nhip_min, con / chu.length));
    return <div style={khung}>{chu.map((c, i) => {
      const s = spring({frame: t - i * n, fps, config: {damping: P.roi_damping, stiffness: P.roi_stiffness}});
      return <span key={i} style={{...mat, display: 'inline-block', opacity: t >= i * n ? clamp(s * 1.6, 0, 1) : 0, transform: `translateY(${(1 - s) * -px * P.roi_cao}px)`,
        whiteSpace: 'pre'}}>{c}</span>;
    })}</div>;
  }
  if (b.mode === 'dau') {              // đóng dấu: lao từ to + nghiêng, đập xuống nghiêng nhẹ, khung viền như con dấu
    const sc = interpolate(t, [0, P.dau_f], [P.dau_to, 1], {extrapolateRight: 'clamp', easing: Easing.in(Easing.quad)});
    const rung = t >= P.dau_f && t < P.dau_rung_den_f ? Math.sin(t * 3.1) * P.dau_rung * (1 - (t - P.dau_f) / (P.dau_rung_den_f - P.dau_f)) : 0;
    const vien = b.look === 'hop' ? {} : {border: `${Math.max(5, px * P.dau_vien)}px solid ${b.mau}`, borderRadius: px * P.dau_bo, padding: `0 ${px * P.dau_pad}px`};
    return <div style={{...base, ...vien, opacity: clamp(t / 2, 0, 1),
      transform: `translate(${rung}px, ${rung * 0.4}px) rotate(${P.dau_goc + P.dau_goc_them * clamp(t / P.dau_f, 0, 1)}deg) scale(${sc})`}}>{b.key}</div>;
  }
  if (b.mode === 'nay') {              // nảy: bung từ nhỏ, vượt quá rồi về (lò xo lỏng)
    const s = spring({frame: t, fps, config: {damping: P.nay_damping, stiffness: P.nay_stiffness, mass: P.nay_mass}});
    return <div style={{...base, opacity: clamp(t / 2, 0, 1), transform: `scale(${s})`}}>{b.key}</div>;
  }
  if (b.mode === 'quet') {             // quét mở trái → phải, chữ hơi xiên rồi đứng thẳng
    const p = interpolate(t, [0, P.quet_f], [0, 1], {extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic)});
    return <div style={{...base, clipPath: `inset(-20% ${(1 - p) * 100}% -20% -5%)`, transform: `skewX(${(1 - p) * -P.quet_nghieng}deg)`}}>{b.key}</div>;
  }
  if (b.mode === 'glitch') {           // nhiễu màu đỏ/xanh giật vài khung rồi đứng yên — chỉ dùng cho chữ nêu cái xấu
    const lech = t < P.glitch_f ? [9, -7, 12, -4, 8, -10, 5, -3, 2, 0][t] : 0;
    const bong = lech ? `${lech}px 0 rgba(255,40,60,0.85), ${-lech}px 0 rgba(40,220,255,0.85), ${BONG}` : base.textShadow;
    return <div style={{...base, textShadow: bong, opacity: t < P.glitch_f && t % 4 === 1 ? 0.55 : 1, transform: `translateX(${lech * 0.6}px)`}}>{b.key}</div>;
  }
  if (b.mode === 'type') {             // từng chữ cái bật ra trái → phải (~1 chữ/khung), chữ mới nhỏ nhô lên rồi hạ
    // Mặt chữ đặt trên TỪNG chữ cái: chữ bóng (background-clip:text) đặt ở khối cha + chữ con có transform → Chrome dồn các chữ thành một cục (lỗi Kid 26/11)
    const {khung, mat} = tachMat(base);
    const n = Math.min(P.go_nhip_max, Math.max(P.go_nhip_min, con / chu.length));
    return <div style={khung}>{chu.map((c, i) => {
      const u = clamp((t - i * n) / P.go_vao_f, 0, 1);
      return <span key={i} style={{...mat, display: 'inline-block', opacity: t >= i * n ? 1 : 0, transform: `translateY(${(1 - u) * -px * P.go_cao}px) scale(${P.go_to_dau + P.go_them * u})`,
        whiteSpace: 'pre'}}>{c}</span>;
    })}</div>;
  }
  if (b.mode === 'fade') {             // cả dòng trồi từ dưới, nhạt → đậm, nảy nhẹ, nhoè tan
    const s = spring({frame: t, fps, config: {damping: P.mo_damping, stiffness: P.mo_stiffness}});
    return <div style={{...base, opacity: clamp(t / P.mo_f, 0, 1), transform: `translateY(${(1 - s) * px * P.mo_bay}px)`, filter: `${base.filter ?? ''} blur(${Math.max(0, P.mo_nhoe - t)}px)`}}>{b.key}</div>;
  }
  const sc = interpolate(t, [0, P.va_f], [P.va_to, 1], {extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic)});    // slam: lao vào từ to, nhoè rồi nét
  return <div style={{...base, opacity: clamp(t / 2, 0, 1), transform: `scale(${sc})`, filter: `${base.filter ?? ''} blur(${Math.max(0, P.va_nhoe - t * P.va_nhoe_toc)}px)`}}>{b.key}</div>;
};

const GachChan: React.FC<{mau: string; t: number}> = ({mau, t}) => {        // gạch chân vẽ tay trái → phải 0,2 s
  const p = clamp(t / 6, 0, 1);
  return <svg viewBox="0 0 400 30" preserveAspectRatio="none" style={{position: 'absolute', left: '4%', bottom: -6, width: '92%', height: 26, overflow: 'visible'}}>
    <path d="M4 18 C 90 8, 200 26, 396 10" fill="none" stroke={mau} strokeWidth={11} strokeLinecap="round" pathLength={1} strokeDasharray={1} strokeDashoffset={1 - p}
      style={{filter: 'drop-shadow(0 2px 3px rgba(0,0,0,0.6))'}}/>
  </svg>;
};

export const GioNeon: React.FC<{mau: string; f: number; px: number}> = ({mau, f, px}) => {   // icon giỏ hàng nét neon đứng rời cạnh từ chính, vệt sáng chạy
  const s = px * 0.78;
  return <svg width={s} height={s} viewBox="0 0 64 64" style={{filter: `drop-shadow(0 0 8px ${mau}) drop-shadow(0 0 2px rgba(0,0,0,0.8))`, flex: 'none'}}>
    <g fill="none" stroke={mau} strokeWidth={5} strokeLinecap="round" strokeLinejoin="round">
      <path d="M4 10 H14 L22 42 H52 L58 20 H18" pathLength={1} strokeDasharray="0.18 0.06" strokeDashoffset={-(f % 40) / 40}/>
      <circle cx={26} cy={53} r={4}/><circle cx={48} cy={53} r={4}/>
    </g>
  </svg>;
};

const Khoi: React.FC<{b: LoiKhoi; danMau: string}> = ({b, danMau}) => {
  const f = useCurrentFrame();
  const P = useKhoiHu();
  const px = vua(b.key, b.font, '900', b.co);
  const pd = Math.max(P.dan_min, Math.round(px * P.dan_ti_le));     // từ chính dài bị co → chữ dẫn không được nhỏ quá mức đọc được trên điện thoại
  const danTxt = b.dan.map(d => d.w).join(' ');
  const pdan = danTxt ? vua(danTxt, 'BVP Bold', '700', pd) : 0;
  const hDan = pdan ? pdan * 1.25 : 0;
  const top = b.y - hDan - px * LH / 2;
  const t = f - b.kf;
  const lac = b.deco === 'shake' && t >= 0 ? Math.sin(t * 1.7) * P.lac_bien * Math.exp(-t / P.lac_tan) : 0;
  return <div style={{position: 'absolute', left: (1080 - RONG) / 2 - 40, width: RONG + 80, top, display: 'flex', flexDirection: 'column', alignItems: 'center',
    transform: b.nghieng ? `rotate(${b.nghieng}deg)` : undefined}}>
    <KhoiKb b={b}>
    <div style={{position: 'absolute', left: -60, right: -60, top: -50, bottom: -60, zIndex: -1,          // lót tối rất mềm: chữ sáng luôn có nền tối hơn (thử ảnh xám)
      background: 'radial-gradient(ellipse at center, rgba(0,0,0,0.34) 0%, rgba(0,0,0,0.18) 45%, rgba(0,0,0,0) 72%)'}}/>
    {pdan > 0 && <div style={{fontFamily: 'BVP Bold', fontWeight: 700, fontSize: pdan, lineHeight: 1.25, color: danMau, textShadow: BONG, whiteSpace: 'nowrap',
      marginBottom: px * 0.03}}>
      {b.dan.map((d, i) => {
        const u = clamp((f - d.f) / P.dan_f, 0, 1);     // "nhấc lên": nhỏ, lệch phải-dưới rồi vào dòng 0,1 s
        return <span key={i} style={{display: 'inline-block', opacity: f >= d.f ? 1 : 0, transform: `translate(${(1 - u) * P.dan_dx}px, ${(1 - u) * P.dan_dy}px) scale(${P.dan_to + P.dan_them * u})`,
          marginRight: i < b.dan.length - 1 ? P.dan_gian : 0, ...(d.m ? {color: d.m} : {})}}>{d.w}</span>;
      })}
    </div>}
    <div style={{position: 'relative', display: 'flex', alignItems: 'center', gap: px * P.gian_icon, transform: `translateX(${lac}px)`}}>
      {b.icon === 'gio' && t >= 0 && <GioNeon mau={b.mau} f={f} px={px}/>}
      <div style={{position: 'relative'}}>
        <TuChinh b={b} px={px} t={t}/>
        {b.deco === 'under' && t >= P.gach_tu_f && <GachChan mau={P.gach_mau} t={t - P.gach_tu_f}/>}
      </div>
    </div>
    {b.duoi && t >= P.duoi_tu_f && <div style={{fontFamily: 'BVP Bold', fontWeight: 700, fontSize: Math.round(px * P.duoi_ti_le), lineHeight: 1.25, color: danMau, textShadow: BONG,
      whiteSpace: 'nowrap', opacity: clamp((t - P.duoi_tu_f) / P.duoi_vao_f, 0, 1)}}>{b.duoi}</div>}
    </KhoiKb>
  </div>;
};

// Chữ khổng lồ vàng kim ở hook (lần vàng kim duy nhất của video): chớp / lóe / rơi
const ChuKhongLo: React.FC<{h: NonNullable<Loi['hook']>}> = ({h}) => {
  const f = useCurrentFrame();
  const {fps} = useVideoConfig();
  const P = useHookHu();
  if (f < h.f0 || f >= h.f1) return null;
  const t = f - h.f0;
  const px = vua(h.text, 'Anton', '400', P.co_max, P.rong);
  let op = 1, ty = 0, sc = 1, lech = 0, loe = 0;
  if (h.kieu === 'flicker') {
    op = t < 9 ? [1, 0, 1, 1, 0, 0, 1, 0, 1][t] : 1;
    lech = t < P.flicker_lech_f ? P.flicker_lech * (1 - t / P.flicker_lech_f) : 0;
  } else if (h.kieu === 'flash') {
    loe = interpolate(t, [0, 2, P.flash_loe_f], [0, P.flash_loe, 0], {extrapolateRight: 'clamp'});
    sc = interpolate(t, [0, P.flash_f], [P.flash_to, 1], {extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic)});
    op = t < 1 ? 0 : 1;
  } else {
    const s = spring({frame: t, fps, config: {damping: P.drop_damping, stiffness: P.drop_stiffness}});
    ty = (1 - s) * P.drop_y;
  }
  const out = interpolate(f, [h.f1 - P.ra_f, h.f1], [1, 0], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'});
  return <AbsoluteFill>
    {loe > 0 && <AbsoluteFill style={{background: '#fff', opacity: loe}}/>}
    <div style={{position: 'absolute', top: h.top ?? P.top, left: 0, width: 1080, display: 'flex', justifyContent: 'center', opacity: op * out,
      transform: `translateY(${ty}px) scale(${sc})`, fontFamily: 'Anton', fontSize: px, lineHeight: 1.12,
      textShadow: lech ? `${lech}px 0 rgba(255,40,60,0.75), ${-lech}px 0 rgba(40,220,255,0.75)` : undefined,
      filter: 'drop-shadow(0 14px 24px rgba(0,0,0,0.55))'}}>
      <Kim vien={Math.round(px * P.vien)}>{h.text}</Kim>
    </div>
  </AbsoluteFill>;
};

export const NguoiHook: React.FC<{h: NonNullable<Loi['hook']>}> = ({h}) => {      // người tách sẵn, đúng khung theo số khung hiện tại
  const f = useCurrentFrame();
  const n = h.nguoi;
  if (!n || f < h.f0 || f >= h.f1 || f - n.f0 >= n.n) return null;
  return <AbsoluteFill><Img src={staticFile(`${n.dir}/frame_${String(f - n.f0 + 1).padStart(6, '0')}.png`)}/></AbsoluteFill>;
};

export const DongQua: React.FC<{q: NonNullable<Loi['qua']>}> = ({q}) => {
  const f = useCurrentFrame();
  const P = useHu('loi_qua', {co_max: 84, rong: 860, gian: 18, vao_o_f: 5, vao_y_f: 7, vao_y: 30, icon_ti_le: 0.9});
  if (f < q.f0 || f >= q.f1) return null;
  const t = f - q.f0;
  const px = vua(q.text, 'DT Phudu', '900', P.co_max, P.rong);
  return <div style={{position: 'absolute', top: q.y - px * 0.6, left: 0, width: 1080, display: 'flex', justifyContent: 'center', alignItems: 'center', gap: P.gian,
    opacity: clamp(t / P.vao_o_f, 0, 1), transform: `translateY(${(1 - clamp(t / P.vao_y_f, 0, 1)) * P.vao_y}px)`}}>
    <svg width={px * P.icon_ti_le} height={px * P.icon_ti_le} viewBox="0 0 64 64" style={{filter: `drop-shadow(0 0 6px ${q.mau}) drop-shadow(0 0 2px rgba(0,0,0,0.8))`}}>
      <g fill="none" stroke={q.mau} strokeWidth={5} strokeLinejoin="round"><rect x={8} y={26} width={48} height={32} rx={3}/><rect x={4} y={16} width={56} height={11} rx={3}/>
        <path d="M32 16 V58 M32 16 C 22 4, 12 12, 22 16 M32 16 C 42 4, 52 12, 42 16"/></g>
    </svg>
    <div style={{fontFamily: 'DT Phudu', fontWeight: 900, fontSize: px, lineHeight: LH, color: q.mau, textShadow: BONG, whiteSpace: 'nowrap'}}>{q.text}</div>
  </div>;
};

export const ChuTheoLoi: React.FC<{loi: Loi; gsap?: boolean}> = ({loi, gsap}) => {   // gsap: chữ do GSAP dựng (01/12), nhịp + kiểu hiện + màu giữ nguyên
  const f = useCurrentFrame();
  const b = loi.khoi.find(k => f >= k.f0 && f < k.f1);       // cắt cứng: một khối mỗi lúc
  const kbB = useKbMode(b?.mode ?? '');                      // khối dùng kiểu do gói khai báo → luôn vẽ bằng Khoi (không GSAP)
  return <AbsoluteFill>
    {loi.hook && (gsap ? <ChuKhongLoG h={loi.hook}/> : <ChuKhongLo h={loi.hook}/>)}
    {loi.hook?.nguoi && <NguoiHook h={loi.hook}/>}
    {b && (gsap && !kbB ? <KhoiG key={b.f0} b={b} danMau={loi.dan_mau}/> : <Khoi key={b.f0} b={b} danMau={loi.dan_mau}/>)}
    {loi.qua && <DongQua q={loi.qua}/>}
  </AbsoluteFill>;
};
