// THƯ VIỆN KHỐI chữ/đồ họa cho hub (chặng 2). Mỗi khối: {loai, f0, f1, data}. Vùng (zone) do Python xếp để không đè:
//   TOP y≈200–640 · CENTER (chỉ câu mở ngắn) · LOWER y≈1150–1320 (lower-third) · phụ đề ở đáy · mũi tên trái.
import {LightLeak} from '@remotion/light-leaks';
import {Star} from '@remotion/shapes';
import React from 'react';
import {GSAP_HOOK} from './ChuGsapHook';
import {GSAP_CHU} from './ChuGsapChu';
import {ChuDapG, ChuMatNaG, ChuTangG} from './ChuGsap';
import {ChuDap, ChuGach, ChuMatNa, ChuNghieng, ChuSo, ChuTang, Kim, chiaDong} from './ChuLon';
import {AbsoluteFill, Easing, interpolate, random, spring, useCurrentFrame, useVideoConfig} from 'remotion';
import {useHu} from './thamSo';

// kieu / font: Python chọn RIÊNG cho từng khối (dung_remotion.gan_kieu_chu) để không "1 màu" — 23/11 Kid: chữ không cố định, không chỗ nào cũng vàng kim
export type Block = {loai: string; f0: number; f1: number; data: Record<string, any>; top?: number; zone?: string; vi_tri?: string; am?: string;
  kieu?: 'kim' | 'o' | 'mau' | 'cum' | 're'; font?: 'ph' | 'mi' | 'un' | 'pt'};
// kieu: cách tô chữ nhấn/số của khối (kim vàng kim · o ô màu · mau chữ màu · cum cụm nhiều cỡ · re số rè); day: đáy vùng chữ lớn (trên dòng phụ đề)
export type Theme = {font: string; accent: string; red: string; green: string; text: string; kieu?: string; day?: number; dong?: string};
// font đã thử đủ dấu tiếng Việt (kol-vip2 22/11); Lobster/Pacifico/Bungee hỏng dấu → không có ở đây
export const FONT_KHOI: Record<string, string> = {ph: 'DT Phudu', mi: 'Montserrat BI', un: 'Unbounded', pt: 'Paytone One'};

const STROKE = (px: number, c = '#000') => ({WebkitTextStroke: `${px}px ${c}`, paintOrder: 'stroke fill' as const});
const SHADOW = '0 14px 36px rgba(0,0,0,0.38)';

const useLife = (b: Block, outLen = 8) => {
  const f = useCurrentFrame();
  const {fps} = useVideoConfig();
  const C = useHu('chung', {vao_damping: 14, vao_stiffness: 190});   // lò xo "vào" dùng chung của các khối
  const t = f - b.f0;
  const inn = spring({frame: t, fps, config: {damping: C.vao_damping, stiffness: C.vao_stiffness}});
  const out = interpolate(f, [b.f1 - outLen, b.f1], [1, 0], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'});
  return {f, t, fps, inn, out, dur: b.f1 - b.f0};
};

const Zone: React.FC<{top: number; children: React.ReactNode; style?: React.CSSProperties}> = ({top, children, style}) => {
  const C = useHu('chung', {zone_trai: 100, zone_rong: 880});
  // căn đúng giữa khung (lề hai bên bằng nhau): lệch trái 40 px "để né nút TikTok" thì mắt thấy lệch (Kid 23/11)
  return <div style={{position: 'absolute', top, left: C.zone_trai, width: C.zone_rong, display: 'flex', justifyContent: 'center', ...style}}>{children}</div>;
};

// ---------------------------------------------------------------- CÂU MỞ (HOOK)
const HookDap: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // chữ to đập vào màn hình
  const P = useHu('hook_dap', {co: 118, vien: 16, lh: 1.25, rong: 900, ky_tu: 14, damping: 9, stiffness: 260, to_dau: 2.2, to_bot: 1.2, nang_y: -180,
    rung_f: 8, rung_px: 18, gian_chu: '0.28em', kim_vien: 18, o_pad_px: 14, o_bo: 12});
  const {t, fps, out} = useLife(b);
  const words: string[] = String(b.data.text || '').toUpperCase().split(' ');
  const hi = Number(b.data.nhan ?? words.length - 1);
  const s = spring({frame: t, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  const shake = t < P.rung_f ? (random(`s${t}`) - 0.5) * P.rung_px : 0;
  return <AbsoluteFill style={{opacity: out, justifyContent: 'center', alignItems: 'center'}}>
    <div style={{width: P.rong, textAlign: 'center', transform: `translate(${shake}px, ${P.nang_y}px) scale(${P.to_dau - P.to_bot * s})`, fontFamily: th.font, fontSize: P.co,
      lineHeight: P.lh, color: th.text, ...STROKE(P.vien), filter: `drop-shadow(${SHADOW})`}}>
      {/* dòng bẻ cân đối (không để 1 chữ mồ côi như "XÓ"), khoảng cách giữa chữ bằng gap chứ không bằng dấu cách cuối chữ → cụm căn đúng giữa theo mắt (Kid 23/11) */}
      {chiaDong(words.join(' '), P.ky_tu).map((ln, k) => <div key={k} style={{display: 'flex', justifyContent: 'center', gap: P.gian_chu, whiteSpace: 'nowrap'}}>
        {ln.map(({w, i}) => i === hi && th.kieu === 'kim'
          ? <Kim key={i} vien={P.kim_vien}>{w}</Kim>
          : <span key={i} style={i !== hi ? {} : th.kieu === 'mau' ? {color: th.accent}
            : {color: '#111', background: th.accent, padding: `0 ${P.o_pad_px}px`, borderRadius: P.o_bo, WebkitTextStroke: '0px'}}>{w}</span>)}
      </div>)}
    </div>
  </AbsoluteFill>;
};

const HookTungTu: React.FC<{b: Block; th: Theme}> = ({b, th}) => {   // từng chữ xếp tầng
  const P = useHu('hook_tung_tu', {top: 260, co_chan: 100, co_le: 84, lh: 1.25, vien: 12, buoc_min: 3, buoc_max: 7, buoc_ti_le: 0.6, damping: 12, stiffness: 230, bay_x: 300});
  const {t, fps, out, dur} = useLife(b);
  const words: string[] = String(b.data.text || '').toUpperCase().split(' ');
  const step = Math.max(P.buoc_min, Math.min(P.buoc_max, Math.floor((dur * P.buoc_ti_le) / Math.max(1, words.length))));
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out, flexDirection: 'column', alignItems: 'center'}}>
    {words.map((w, i) => {
      const s = spring({frame: t - i * step, fps, config: {damping: P.damping, stiffness: P.stiffness}});
      return <div key={i} style={{fontFamily: th.font, fontSize: i % 2 ? P.co_le : P.co_chan, lineHeight: P.lh, color: i % 3 === 1 ? th.accent : th.text,
        ...STROKE(P.vien), transform: `translateX(${(1 - s) * (i % 2 ? P.bay_x : -P.bay_x)}px)`, opacity: s}}>{w}</div>;
    })}
  </Zone>;
};

// bẻ dòng cân đối theo cụm (không để trình duyệt tự rớt 1 chữ cuối xuống dòng — Kid 23/11 "SAU / MƯA")
const Dongs: React.FC<{text: unknown; maxC?: number}> = ({text, maxC = 14}) =>
  <>{chiaDong(String(text || ''), maxC).map((ln, k) => <div key={k} style={{whiteSpace: 'nowrap'}}>{ln.map(x => x.w).join(' ')}</div>)}</>;

const HookGoMay: React.FC<{b: Block; th: Theme}> = ({b, th}) => {    // gõ máy
  const P = useHu('hook_go_may', {top: 250, co: 64, toc_do: 1.6, nhay_f: 8, nen: 'rgba(255,255,255,0.96)', bo: 20, pad: '20px 30px', rong_max: 860, vien_trai: 14, vao_to: 0.9, vao_them: 0.1});
  const {t, out, inn} = useLife(b);
  const text = String(b.data.text || '');
  const n = Math.min(text.length, Math.floor(t * P.toc_do));
  const cursor = Math.floor(t / P.nhay_f) % 2 === 0;
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{background: P.nen, borderRadius: P.bo, padding: P.pad, boxShadow: SHADOW, transform: `scale(${P.vao_to + P.vao_them * inn})`,
      fontFamily: th.font, fontSize: P.co, color: '#111', maxWidth: P.rong_max, borderLeft: `${P.vien_trai}px solid ${th.red}`}}>
      {text.slice(0, n)}<span style={{color: th.red, opacity: cursor ? 1 : 0}}>|</span>
    </div>
  </Zone>;
};

const HookMatNa: React.FC<{b: Block; th: Theme}> = ({b, th}) => {    // lộ chữ sau thanh màu quét
  const P = useHu('hook_mat_na', {top: 280, co: 92, lh: 1.25, vien: 12, pad: '14px 12px', quet_f: 14, thanh_vao_f: 10, thanh_ra_f: 20, thanh_rong: 6});
  const {t, out} = useLife(b);
  const p = interpolate(t, [0, P.quet_f], [0, 1], {extrapolateRight: 'clamp', easing: Easing.inOut(Easing.cubic)});
  const bar = interpolate(t, [0, P.thanh_vao_f, P.thanh_ra_f], [0, 1, 0], {extrapolateRight: 'clamp'});
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{position: 'relative', fontFamily: th.font, fontSize: P.co, lineHeight: P.lh, color: th.text, textAlign: 'center', ...STROKE(P.vien),
      padding: P.pad, clipPath: `inset(0 ${100 - p * 100}% 0 0)`}}><Dongs text={b.data.text}/>
      <div style={{position: 'absolute', top: 0, bottom: 0, left: `${p * 100 - P.thanh_rong}%`, width: `${P.thanh_rong}%`, background: th.accent, opacity: bar}}/>
    </div>
  </Zone>;
};

const HookTem: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // tem đóng dấu
  const P = useHu('hook_tem', {top: 250, co: 76, damping: 10, stiffness: 300, goc: -8, goc_vao: -20, to_dau: 2.4, to_bot: 1.4, vien: 10, pad: '10px 36px', bo: 16,
    nen: 'rgba(255,255,255,0.92)', gian_chu: 2});
  const {t, fps, out} = useLife(b);
  const s = spring({frame: t, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{transform: `rotate(${P.goc + (1 - s) * P.goc_vao}deg) scale(${P.to_dau - P.to_bot * s})`, border: `${P.vien}px solid ${th.red}`, color: th.red, fontFamily: th.font,
      fontSize: P.co, padding: P.pad, borderRadius: P.bo, background: P.nen, boxShadow: SHADOW, letterSpacing: P.gian_chu, textAlign: 'center'}}>
      <Dongs text={b.data.text}/></div>
  </Zone>;
};

const HookBang: React.FC<{b: Block; th: Theme}> = ({b, th}) => {     // dải băng chạy vào
  const P = useHu('hook_bang', {top: 260, co: 70, nghieng: 6, pad: '18px 54px 18px 80px', bo: '0 26px 26px 0'});
  const {inn, out} = useLife(b);
  const bg = b.data.mau === 'xanh' ? th.green : th.red;
  return <div style={{position: 'absolute', top: P.top, left: 0, opacity: out, transform: `translateX(${(inn - 1) * 1080}px) skewX(${-P.nghieng}deg)`,
    background: bg, padding: P.pad, borderRadius: P.bo, boxShadow: SHADOW}}>
    <div style={{transform: `skewX(${P.nghieng}deg)`, fontFamily: th.font, fontSize: P.co, color: '#fff'}}>{String(b.data.text || '').toUpperCase()}</div>
  </div>;
};

const HookHoi: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // bong bóng câu hỏi
  const P = useHu('hook_hoi', {top: 240, co: 66, damping: 11, stiffness: 220, bo: 40, pad: '24px 40px', rong_max: 820, vien: 6, goc_nguon: '20% 100%'});
  const {fps, t, out} = useLife(b);
  const s = spring({frame: t, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{position: 'relative', transform: `scale(${s})`, transformOrigin: P.goc_nguon, background: '#fff', color: '#111', borderRadius: P.bo,
      padding: P.pad, fontFamily: th.font, fontSize: P.co, maxWidth: P.rong_max, textAlign: 'center', boxShadow: SHADOW, border: `${P.vien}px solid ${th.accent}`}}>
      {b.data.text}
      <div style={{position: 'absolute', bottom: -34, left: 90, width: 0, height: 0, borderLeft: '22px solid transparent', borderRight: '22px solid transparent',
        borderTop: `36px solid ${th.accent}`}}/>
    </div>
  </Zone>;
};

// ---------------------------------------------------------------- NHẤN GIỮA BÀI
const Tick: React.FC<{p: number; color: string}> = ({p, color}) =>
  <svg width="64" height="64" viewBox="0 0 64 64"><circle cx="32" cy="32" r="30" fill={color}/>
    <path d="M17 33 L28 44 L48 22" fill="none" stroke="#fff" strokeWidth="8" strokeLinecap="round" strokeLinejoin="round"
      strokeDasharray="50" strokeDashoffset={50 - 50 * p}/></svg>;
const Cross: React.FC<{p: number; color: string}> = ({p, color}) =>
  <svg width="64" height="64" viewBox="0 0 64 64"><circle cx="32" cy="32" r="30" fill={color}/>
    <path d="M21 21 L43 43 M43 21 L21 43" fill="none" stroke="#fff" strokeWidth="8" strokeLinecap="round"
      strokeDasharray="64" strokeDashoffset={64 - 64 * p}/></svg>;

const Checklist: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('checklist', {top: 230, co: 52, co_tieu_de: 46, toi_da_muc: 4, buoc_ti_le: 0.7, buoc_min: 6, tre_f: 4, damping: 13, nen: 'rgba(255,255,255,0.95)', bo: 26,
    pad: '22px 30px', rong_min: 600, bay_y: -60, gian_dong: 8, bay_x: 80, cao_muc: 76, gian_icon: 18});
  const {t, fps, inn, out, dur} = useLife(b);
  const items: string[] = (b.data.items || []).slice(0, P.toi_da_muc);
  const gap = Math.max(P.buoc_min, Math.floor((dur * P.buoc_ti_le) / Math.max(1, items.length)));
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{background: P.nen, borderRadius: P.bo, padding: P.pad, boxShadow: SHADOW, transform: `translateY(${(1 - inn) * P.bay_y}px)`,
      opacity: inn, minWidth: P.rong_min}}>
      {b.data.tieu_de && <div style={{fontFamily: th.font, fontSize: P.co_tieu_de, color: th.red, marginBottom: P.gian_dong}}>{String(b.data.tieu_de).toUpperCase()}</div>}
      {items.map((it, i) => {
        const s = spring({frame: t - P.tre_f - i * gap, fps, config: {damping: P.damping}});
        // ô lớn dần theo từng ý (không để khung trắng trống chờ ý sau); danh sách bệnh/lỗi dùng dấu ✗ đỏ, không tích xanh
        return <div key={i} style={{display: 'flex', alignItems: 'center', gap: P.gian_icon, margin: `${P.gian_dong * Math.min(1, s)}px 0`, opacity: s, transform: `translateX(${(1 - s) * P.bay_x}px)`,
          maxHeight: P.cao_muc * Math.min(1, s * 1.5), overflow: 'hidden'}}>
          {b.data.xau ? <Cross p={Math.min(1, s * 1.2)} color={th.red}/> : <Tick p={Math.min(1, s * 1.2)} color={th.green}/>}
          <span style={{fontFamily: th.font, fontSize: P.co, color: '#111'}}>{it}</span>
        </div>;
      })}
    </div>
  </Zone>;
};

const SoDem: React.FC<{b: Block; th: Theme}> = ({b, th}) => {        // số đếm chạy
  const P = useHu('so_dem', {top: 230, co: 132, co_don_vi: 64, co_nhan: 60, co_mui_ten: 64, vien: 14, vien_mui_ten: 10, dem_tu_f: 4, dem_den_f: 26, gian: 26, vao_to: 0.8, vao_them: 0.2,
    nhan_pad: '12px 26px', nhan_bo: 18});
  const {t, inn, out} = useLife(b);
  const target = Number(b.data.so || 0);
  const v = Math.round(target * interpolate(t, [P.dem_tu_f, P.dem_den_f], [0, 1], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic)}));
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{display: 'flex', alignItems: 'center', gap: P.gian, transform: `scale(${P.vao_to + P.vao_them * inn})`}}>
      {b.data.nhan_trai && <div style={{background: th.red, color: '#fff', fontFamily: th.font, fontSize: P.co_nhan, padding: P.nhan_pad, borderRadius: P.nhan_bo, boxShadow: SHADOW}}>
        {String(b.data.nhan_trai).toUpperCase()}</div>}
      <div style={{fontFamily: th.font, fontSize: P.co_mui_ten, color: th.text, ...STROKE(P.vien_mui_ten)}}>→</div>
      <div style={{fontFamily: th.font, fontSize: P.co, lineHeight: 1.25, color: th.accent, ...STROKE(P.vien)}}>{v}
        <span style={{fontSize: P.co_don_vi, color: th.text}}> {String(b.data.don_vi || '').toUpperCase()}</span></div>
    </div>
  </Zone>;
};

const SoSanh: React.FC<{b: Block; th: Theme}> = ({b, th}) => {       // bảng so sánh ✗ / ✓
  const P = useHu('so_sanh', {top: 230, co_tieu_de: 44, co: 40, toi_da_muc: 3, rong: 860, gian: 18, bo: 22, nen_xau: '#3A3A3A', dau_tot: '#FFE14D', dau_xau: '#FF6B6B',
    tre_trai_f: 2, tre_phai_f: 10, damping: 14, pad: '16px 18px', bay_y: 50});
  const {t, fps, inn, out} = useLife(b);
  const col = (title: string, rows: string[], good: boolean, delay: number) => {
    const s = spring({frame: t - delay, fps, config: {damping: P.damping}});
    return <div style={{flex: 1, background: good ? th.green : P.nen_xau, borderRadius: P.bo, padding: P.pad, opacity: s, transform: `translateY(${(1 - s) * P.bay_y}px)`,
      boxShadow: SHADOW}}>
      <div style={{fontFamily: th.font, fontSize: P.co_tieu_de, color: '#fff', marginBottom: 6, textAlign: 'center'}}>{title.toUpperCase()}</div>
      {rows.slice(0, P.toi_da_muc).map((r, i) => <div key={i} style={{fontFamily: th.font, fontSize: P.co, color: '#fff', margin: '6px 0'}}>
        <span style={{color: good ? P.dau_tot : P.dau_xau}}>{good ? '✓' : '✗'}</span> {r}</div>)}
    </div>;
  };
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out * inn}}>
    <div style={{display: 'flex', gap: P.gian, width: P.rong}}>
      {col(String(b.data.trai_tieu_de || 'ĐỒNG THƯỜNG'), b.data.trai || [], false, P.tre_trai_f)}
      {col(String(b.data.phai_tieu_de || 'TOÀN CẦU'), b.data.phai || [], true, P.tre_phai_f)}
    </div>
  </Zone>;
};

const VongTron: React.FC<{b: Block; th: Theme}> = ({b, th}) => {     // vẽ vòng tròn quanh sản phẩm
  const P = useHu('vong_tron', {cx: 540, cy: 880, rx: 300, ry: 420, vien: 14, xoay: -80, ve_f: 16, chu_vi_r: 330, nhan_top: 360, co_nhan: 52, nhan_pad: '8px 24px', nhan_bo: 14});
  const {t, out, inn} = useLife(b);
  const p = interpolate(t, [0, P.ve_f], [0, 1], {extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic)});
  const C = 2 * Math.PI * P.chu_vi_r;
  return <AbsoluteFill style={{opacity: out}}>
    <svg width="1080" height="1920" style={{position: 'absolute'}}>
      <ellipse cx={P.cx} cy={P.cy} rx={P.rx} ry={P.ry} fill="none" stroke={th.accent} strokeWidth={P.vien} strokeLinecap="round"
        strokeDasharray={C} strokeDashoffset={C * (1 - p)} transform={`rotate(${P.xoay} ${P.cx} ${P.cy})`}/>
    </svg>
    {b.data.nhan && <div style={{position: 'absolute', top: P.nhan_top, left: 0, width: 1080, textAlign: 'center', opacity: inn}}>
      <span style={{background: th.accent, color: '#111', fontFamily: th.font, fontSize: P.co_nhan, padding: P.nhan_pad, borderRadius: P.nhan_bo}}>{String(b.data.nhan).toUpperCase()}</span>
    </div>}
  </AbsoluteFill>;
};

const LowerThird: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('lower_third', {top: 1160, trai: 50, co: 58, co_dong2: 40, ke_rong: 420, ke_cao: 10, ke_f: 12, bay_x: 600, pad: '8px 26px', bo: '12px 12px 12px 0'});
  const {inn, out, t} = useLife(b);
  const line = interpolate(t, [0, P.ke_f], [0, 1], {extrapolateRight: 'clamp'});
  return <div style={{position: 'absolute', top: P.top, left: P.trai, opacity: out, transform: `translateX(${(inn - 1) * P.bay_x}px)`}}>
    <div style={{height: P.ke_cao, width: P.ke_rong * line, background: th.accent, borderRadius: 6, marginBottom: 8}}/>
    <div style={{background: th.red, color: '#fff', fontFamily: th.font, fontSize: P.co, lineHeight: 1.25, padding: P.pad, borderRadius: P.bo}}>{String(b.data.dong1 || '').toUpperCase()}</div>
    {b.data.dong2 && <div style={{display: 'inline-block', background: '#fff', color: '#111', fontFamily: th.font, fontSize: P.co_dong2, padding: '6px 22px', borderRadius: '0 0 12px 12px'}}>{b.data.dong2}</div>}
  </div>;
};

const NhanDan: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // nhãn dán xoay
  const P = useHu('nhan_dan', {top: 240, phai: 170, co: 44, damping: 9, stiffness: 240, goc: 12, goc_vao: 40, kich_thuoc: 300, rong_chu: 220, sao_canh: 14, sao_trong: 125, sao_ngoai: 150, sao_bo: 6});
  const {t, fps, out} = useLife(b);
  const s = spring({frame: t, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  return <div style={{position: 'absolute', top: P.top, right: P.phai, opacity: out, transform: `rotate(${P.goc - (1 - s) * P.goc_vao}deg) scale(${s})`}}>
    <div style={{position: 'relative', width: P.kich_thuoc, height: P.kich_thuoc, display: 'flex', alignItems: 'center', justifyContent: 'center'}}>
      <div style={{position: 'absolute'}}><Star points={P.sao_canh} innerRadius={P.sao_trong} outerRadius={P.sao_ngoai} fill={th.red} cornerRadius={P.sao_bo}/></div>
      <div style={{position: 'relative', fontFamily: th.font, fontSize: P.co, color: '#fff', textAlign: 'center', width: P.rong_chu, lineHeight: 1.25}}>{String(b.data.text || '').toUpperCase()}</div>
    </div>
  </div>;
};

const DaQuang: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // bút dạ quang: dải vàng phủ KÍN cả dòng (cả dấu mũ, dấu thanh)
  const P = useHu('da_quang', {top: 270, co: 84, co_nhieu_dong: 76, ky_tu: 18, lh: 1.3, pad: '4px 22px', vien: 10, bo: 10, gian: 6, quet_tu_f: 2, quet_den_f: 18});
  const {t, out} = useLife(b);
  const p = interpolate(t, [P.quet_tu_f, P.quet_den_f], [0, 100], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'});
  const lines = chiaDong(String(b.data.text || ''), P.ky_tu);
  const px = lines.length > 1 ? P.co_nhieu_dong : P.co;
  const base: React.CSSProperties = {fontFamily: th.font, fontSize: px, lineHeight: P.lh, padding: P.pad, whiteSpace: 'nowrap'};
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out, flexDirection: 'column', alignItems: 'center', gap: P.gian}}>
    {lines.map((l, k) => {
      const txt = l.map(x => x.w).join(' ');
      return <div key={k} style={{position: 'relative', filter: 'drop-shadow(0 6px 12px rgba(0,0,0,0.3))'}}>
        <div style={{...base, color: th.text, ...STROKE(P.vien)}}>{txt}</div>
        <div style={{...base, position: 'absolute', left: 0, top: 0, bottom: 0, right: 0, background: th.accent, color: '#111', borderRadius: P.bo,
          clipPath: `inset(0 ${100 - p}% 0 0)`}}>{txt}</div>
      </div>;
    })}
  </Zone>;
};

const CanhBao: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // băng cảnh báo
  const P = useHu('canh_bao', {top: 240, co_tieu_de: 44, co: 58, rong: 860, bo: 16, soc_cao: 22, soc_rong: 26, soc_toc_do: 3, mau_soc: '#FFD400', mau_nen: '#111', pad: '14px 26px'});
  const {inn, out, f} = useLife(b);
  const stripes = `repeating-linear-gradient(-45deg, ${P.mau_soc} 0 ${P.soc_rong}px, #111 ${P.soc_rong}px ${P.soc_rong * 2}px)`;
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{transform: `scaleX(${inn})`, boxShadow: SHADOW, borderRadius: P.bo, overflow: 'hidden', width: P.rong}}>
      <div style={{height: P.soc_cao, background: stripes, backgroundPosition: `${f * P.soc_toc_do}px 0`}}/>
      <div style={{background: P.mau_nen, padding: P.pad, textAlign: 'center'}}>
        <div style={{fontFamily: th.font, fontSize: P.co_tieu_de, lineHeight: 1.25, color: P.mau_soc}}>⚠ {String(b.data.tieu_de || 'LƯU Ý').toUpperCase()}</div>
        <div style={{fontFamily: th.font, fontSize: P.co, lineHeight: 1.25, color: '#fff'}}>{String(b.data.text || '').toUpperCase()}</div>
      </div>
      <div style={{height: P.soc_cao, background: stripes, backgroundPosition: `${-f * P.soc_toc_do}px 0`}}/>
    </div>
  </Zone>;
};

const DaiChay: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // dải chữ chạy
  const P = useHu('dai_chay', {top: 230, co: 56, goc: -3, toc_do: 9, chu_ky: 1400, lap: 8, pad: '16px 0'});
  const {f, out, inn} = useLife(b);
  const unit = `${String(b.data.text || '').toUpperCase()}  ★  `;
  return <div style={{position: 'absolute', top: P.top, left: 0, width: 1080, overflow: 'hidden', opacity: out * inn, transform: `rotate(${P.goc}deg)`,
    background: th.accent, padding: P.pad, boxShadow: SHADOW}}>
    <div style={{whiteSpace: 'nowrap', fontFamily: th.font, fontSize: P.co, lineHeight: 1.3, color: '#111', transform: `translateX(${-(f * P.toc_do) % P.chu_ky}px)`}}>{unit.repeat(P.lap)}</div>
  </div>;
};

const BongChu: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // chữ nổ + sao
  const P = useHu('bong_chu', {top: 250, co: 84, vien: 12, damping: 8, stiffness: 280, rong: 760, cao: 330, quay: 1.5, sao_canh: 16, sao_trong: 120, sao_ngoai: 175});
  const {t, fps, out} = useLife(b);
  const s = spring({frame: t, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{position: 'relative', width: P.rong, height: P.cao, display: 'flex', alignItems: 'center', justifyContent: 'center', transform: `scale(${s})`}}>
      <div style={{position: 'absolute', transform: `rotate(${t * P.quay}deg)`}}><Star points={P.sao_canh} innerRadius={P.sao_trong} outerRadius={P.sao_ngoai} fill={th.accent}/></div>
      <div style={{position: 'relative', fontFamily: th.font, fontSize: P.co, color: '#fff', ...STROKE(P.vien), textAlign: 'center', lineHeight: 1.25}}>{String(b.data.text || '').toUpperCase()}</div>
    </div>
  </Zone>;
};

const MuiTenChi: React.FC<{b: Block; th: Theme}> = ({b, th}) => {    // mũi tên chỉ vào sản phẩm
  const P = useHu('mui_ten_chi', {top: 250, co: 54, nhun_px: 16, nhun_chu_ky: 4, pad: '8px 26px', bo: 16});
  const {f, inn, out} = useLife(b);
  const bob = Math.sin(f / P.nhun_chu_ky) * P.nhun_px;
  return <div style={{position: 'absolute', top: P.top + bob, left: 0, width: 1080, display: 'flex', flexDirection: 'column', alignItems: 'center', opacity: out * inn}}>
    <div style={{background: '#fff', color: th.red, fontFamily: th.font, fontSize: P.co, padding: P.pad, borderRadius: P.bo, boxShadow: SHADOW}}>{String(b.data.text || '').toUpperCase()}</div>
    <svg width="120" height="170" viewBox="0 0 120 170"><path d="M40 0 H80 V100 H118 L60 168 L2 100 H40 Z" fill={th.accent} stroke="#111" strokeWidth="7"/></svg>
  </div>;
};

// ---------------------------------------------------------------- CHỐT
const HopQua: React.FC<{b: Block; th: Theme}> = ({b, th}) => {       // hộp quà bật nắp + pháo giấy
  const P = useHu('hop_qua', {top: 220, co: 60, co_dong2: 42, ra_f: 4, nap_tre_f: 6, damping: 10, stiffness: 200, giay_so: 26, giay_toc_min: 9, giay_toc_them: 9, giay_tu_f: 8, giay_trong_luc: 0.45,
    vao_to: 0.7, vao_them: 0.3, gian: 24, bo: 24, pad: '16px 28px', vien: 6});
  const {t, fps, out, inn} = useLife(b, P.ra_f);
  const lid = spring({frame: t - P.nap_tre_f, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  const conf = Array.from({length: P.giay_so}, (_, i) => {
    const a = random(`a${i}`) * Math.PI - Math.PI, v = P.giay_toc_min + random(`v${i}`) * P.giay_toc_them, tt = Math.max(0, t - P.giay_tu_f);
    return {x: Math.cos(a) * v * tt, y: Math.sin(a) * v * tt + P.giay_trong_luc * tt * tt, c: [th.accent, th.red, th.green, '#fff'][i % 4], r: random(`r${i}`) * 360 + tt * 12};
  });
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{position: 'relative', display: 'flex', alignItems: 'center', gap: P.gian, transform: `scale(${P.vao_to + P.vao_them * inn})`}}>
      <svg width="170" height="170" viewBox="0 0 170 170" style={{overflow: 'visible'}}>
        <rect x="20" y="70" width="130" height="95" rx="10" fill={th.red}/><rect x="76" y="70" width="18" height="95" fill={th.accent}/>
        <g transform={`translate(0 ${-lid * 46}) rotate(${-lid * 18} 20 70)`}><rect x="10" y="44" width="150" height="30" rx="8" fill={th.red}/>
          <rect x="76" y="44" width="18" height="30" fill={th.accent}/></g>
        {conf.map((c, i) => t > P.giay_tu_f && <rect key={i} x={85 + c.x} y={60 + c.y} width="12" height="18" fill={c.c} transform={`rotate(${c.r} ${85 + c.x} ${60 + c.y})`}/>)}
      </svg>
      <div style={{background: '#fff', borderRadius: P.bo, padding: P.pad, boxShadow: SHADOW, border: `${P.vien}px solid ${th.red}`}}>
        <div style={{fontFamily: th.font, fontSize: P.co, color: th.red, lineHeight: 1.25}}>{String(b.data.dong1 || '').toUpperCase()}</div>
        <div style={{fontFamily: th.font, fontSize: P.co_dong2, color: th.green}}>{String(b.data.dong2 || '').toUpperCase()}</div>
      </div>
    </div>
  </Zone>;
};

const BangQua: React.FC<{b: Block; th: Theme}> = ({b, th}) => {      // bảng các mức quà
  const P = useHu('bang_qua', {top: 210, co_tieu_de: 48, co: 40, toi_da_muc: 4, ra_f: 4, tre_f: 4, buoc_f: 5, damping: 14, nen: 'rgba(255,255,255,0.96)', bo: 26, pad: '16px 26px',
    rong_min: 700, bay_y: -80, nen_chan: '#FFF6D6', nen_le: '#F2F2F2', bay_x: 60});
  const {t, fps, out, inn} = useLife(b, P.ra_f);
  const rows: string[] = (b.data.cac_muc || []).slice(0, P.toi_da_muc);
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out}}>
    <div style={{background: P.nen, borderRadius: P.bo, padding: P.pad, boxShadow: SHADOW, transform: `translateY(${(1 - inn) * P.bay_y}px)`, minWidth: P.rong_min}}>
      <div style={{fontFamily: th.font, fontSize: P.co_tieu_de, color: th.red, textAlign: 'center', marginBottom: 6}}>🎁 {String(b.data.tieu_de || 'QUÀ TẶNG THEO ĐƠN').toUpperCase()}</div>
      {rows.map((r, i) => {
        const s = spring({frame: t - P.tre_f - i * P.buoc_f, fps, config: {damping: P.damping}});
        return <div key={i} style={{fontFamily: th.font, fontSize: P.co, color: '#111', padding: '6px 12px', margin: '4px 0', borderRadius: 10,
          background: i % 2 ? P.nen_le : P.nen_chan, opacity: s, transform: `translateX(${(1 - s) * P.bay_x}px)`}}>{r}</div>;
      })}
    </div>
  </Zone>;
};

const NutGioHang: React.FC<{b: Block; th: Theme}> = ({b, th}) => {   // nút giỏ hàng nhấp nháy
  const P = useHu('nut_gio_hang', {top: 250, co_dong1: 60, co: 70, ra_f: 4, nhip: 3.5, nhay: 0.06, hao_quang: 8, hao_quang_nhay: 6, pad: '18px 56px', mau_duoi: '#A3141B', dong1_nen: 'rgba(0,0,0,0.78)'});
  const {f, inn, out} = useLife(b, P.ra_f);
  const pulse = 1 + P.nhay * Math.sin(f / P.nhip);
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out * inn, flexDirection: 'column', alignItems: 'center'}}>
    {/* dòng quà là thông tin chính của đoạn chốt: chữ vàng trên nền tối, đọc được cả khi nền là can trắng (thử đen trắng, Kid 23/11) */}
    {b.data.dong1 && <div style={{fontFamily: th.font, fontSize: P.co_dong1, color: th.accent, background: P.dong1_nen, padding: '8px 26px', borderRadius: 16,
      marginBottom: 16, boxShadow: SHADOW, textAlign: 'center', maxWidth: 860}}>{String(b.data.dong1).toUpperCase()}</div>}
    <div style={{transform: `scale(${pulse})`, background: `linear-gradient(180deg, ${th.red}, ${P.mau_duoi})`, color: '#fff', fontFamily: th.font, fontSize: P.co,
      padding: P.pad, borderRadius: 999, boxShadow: `0 0 0 ${P.hao_quang + P.hao_quang_nhay * Math.sin(f / P.nhip)}px rgba(255,255,255,0.35), ${SHADOW}`}}>
      🛒 {String(b.data.text || 'BẤM GIỎ HÀNG').toUpperCase()}</div>
  </Zone>;
};

const TheQua: React.FC<{b: Block; th: Theme}> = ({b, th}) => {       // thẻ quà (kiểu cũ đã duyệt)
  const P = useHu('the_qua', {top: 240, co1: 70, co2: 52, ra_f: 4, damping: 12, stiffness: 170, nhip: 5, nhay: 0.035, bo: 28, pad: '22px 44px', vien: 8, bay_y: -120});
  const {t, fps, out} = useLife(b, P.ra_f);
  const inn = spring({frame: t, fps, config: {damping: P.damping, stiffness: P.stiffness}});
  const pulse = 1 + P.nhay * Math.sin(t / P.nhip);
  const kind = b.data.kieu || 'hop_do';
  const [bg, fg] = kind === 'hop_xanh' ? [th.green, '#fff'] : kind === 'nhan_vang' ? [th.accent, '#111'] : kind === 'the_trang' ? ['#fff', th.red] : [th.red, '#fff'];
  return <Zone top={(b as any).top ?? P.top} style={{opacity: out * Math.min(1, inn * 1.5), transform: `translateY(${(1 - inn) * P.bay_y}px)`}}>
    <div style={{background: bg, color: fg, fontFamily: th.font, textAlign: 'center', padding: P.pad, borderRadius: P.bo, boxShadow: SHADOW, transform: `scale(${pulse})`,
      border: kind === 'the_trang' ? `${P.vien}px solid ${th.red}` : 'none'}}>
      <div style={{fontSize: P.co1, lineHeight: 1.25}}>{String(b.data.dong1 || '').toUpperCase()}</div>
      <div style={{fontSize: P.co2, marginTop: 8}}>{String(b.data.dong2 || '').toUpperCase()}</div>
    </div>
  </Zone>;
};

// ---------------------------------------------------------------- KHÔNG KHÍ
export const Atmos: React.FC<{vignette: boolean; grain: boolean; leaks: number[]; hue: number}> = ({vignette, grain, leaks, hue}) => {
  const f = useCurrentFrame();
  const P = useHu('khong_khi', {vien_trong: 55, vien_do: 0.42, hat_do: 0.07, hat_tan: 0.9, hat_lop: 2, hat_nhip_f: 30, leak_dai_f: 30, leak_vao_f: 8, leak_ra_f: 22, leak_do: 0.75});
  return <AbsoluteFill style={{pointerEvents: 'none'}}>
    {vignette && <AbsoluteFill style={{background: `radial-gradient(ellipse at center, rgba(0,0,0,0) ${P.vien_trong}%, rgba(0,0,0,${P.vien_do}) 100%)`}}/>}
    {grain && <AbsoluteFill style={{opacity: P.hat_do, mixBlendMode: 'overlay'}}>
      <svg width="1080" height="1920"><filter id="g"><feTurbulence type="fractalNoise" baseFrequency={P.hat_tan} seed={f % P.hat_nhip_f} numOctaves={P.hat_lop}/></filter>
        <rect width="1080" height="1920" filter="url(#g)"/></svg></AbsoluteFill>}
    {leaks.map((l, i) => f >= l && f < l + P.leak_dai_f &&
      <AbsoluteFill key={i} style={{opacity: interpolate(f, [l, l + P.leak_vao_f, l + P.leak_ra_f, l + P.leak_dai_f], [0, P.leak_do, P.leak_do, 0]), mixBlendMode: 'screen'}}>
        <LightLeak seed={i + 3} hueShift={hue} durationInFrames={P.leak_dai_f} from={l}/>
      </AbsoluteFill>)}
  </AbsoluteFill>;
};

export const GSAP: Record<string, React.FC<{b: Block; th: Theme}>> = {chu_dap: ChuDapG, chu_tang: ChuTangG, chu_mat_na: ChuMatNaG, ...GSAP_HOOK, ...GSAP_CHU};   // khối chữ do GSAP dựng; thẻ quà, nút giỏ, bảng, checklist giữ kiểu mặc định
export const REGISTRY: Record<string, React.FC<{b: Block; th: Theme}>> = {
  hook_dap: HookDap, hook_tung_tu: HookTungTu, hook_go_may: HookGoMay, hook_mat_na: HookMatNa, hook_tem: HookTem, hook_bang: HookBang, hook_hoi: HookHoi,
  checklist: Checklist, so_dem: SoDem, so_sanh: SoSanh, vong_tron: VongTron, lower_third: LowerThird, nhan_dan: NhanDan, da_quang: DaQuang,
  canh_bao: CanhBao, dai_chay: DaiChay, bong_chu: BongChu, mui_ten_chi: MuiTenChi,
  chu_dap: ChuDap, chu_mat_na: ChuMatNa, chu_nghieng: ChuNghieng, chu_tang: ChuTang, chu_so: ChuSo, chu_gach: ChuGach,
  hop_qua: HopQua, bang_qua: BangQua, nut_gio_hang: NutGioHang, the_qua: TheQua,
};


export const Blocks: React.FC<{blocks: Block[]; th: Theme}> = ({blocks, th}) => {
  const f = useCurrentFrame();
  const N = useHu('nen_toi', {lech_top: 70, cao: 400, mo_f: 6, dam: 0.55, nhat: 0.28});   // vùng tối loang sau chữ khi nền sáng/rối
  return <>{blocks.filter(b => f >= b.f0 && f < b.f1 && REGISTRY[b.loai]).map((b, i) => {
    const C = (th.dong === 'gsap' && GSAP[b.loai]) || REGISTRY[b.loai];
    const thK = {...th, font: (b.font && FONT_KHOI[b.font]) || th.font, kieu: b.kieu ?? th.kieu};
    // nền sau chữ sáng/rối (Python đo) → vùng tối mờ loang phía sau, giữ nguyên kiểu chữ (chữ trắng đọc được nhờ nền tối hơn)
    const top = (b as any).top ?? 250, mo = Math.min(1, (f - b.f0) / N.mo_f, (b.f1 - f) / N.mo_f);
    return <React.Fragment key={`${b.loai}-${b.f0}-${i}`}>
      {(b as any).nen_toi && <div style={{position: 'absolute', left: 0, width: 1080, top: top - N.lech_top, height: N.cao, opacity: mo,
        background: `radial-gradient(ellipse 60% 50% at 50% 50%, rgba(0,0,0,${N.dam}), rgba(0,0,0,${N.nhat}) 60%, rgba(0,0,0,0) 100%)`}}/>}
      <C b={b} th={thK}/>
    </React.Fragment>;
  })}</>;
};
