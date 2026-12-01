// 01/12 — viết lại theo BẢNG TRA HIỆU ỨNG (mục 2a–2c): mỗi công cụ GSAP dùng đúng việc của nó, không nảy.
//   chu_dap    = `dap`: từng dòng phóng to rồi đập vào bằng power4.in, khung rung tắt dần 8 khung (CustomWiggle) + một vòng sóng
//   chu_tang   = `mat_na_dong`: mỗi dòng trồi lên sau mép cắt (expo.out), cách 0,1 giây; gạch tay vẽ ra (DrawSVG) SAU khi chữ đã đứng yên
//   chu_mat_na = `mat_na_tu` (≤ 8 từ) hoặc `mat_na_dong`: từng từ/dòng trồi sau mép cắt; ô nhấn quét ra cùng từ nhấn
//   Chữ ra: power3.in 0,35 giây, đi cùng hướng với lúc vào. Chữ vào xong phải đứng yên ≥ 0,8 giây rồi mới ra; khối ngắn quá thì cắt thẳng.
// Cấm trên chữ thường: elastic, bounce, back.out > 1.4, lật 3D, bật từng ký tự cả câu, giải mã chữ tiếng Việt, mảnh văng, mỗi dòng một kiểu.
// Dòng thời gian tạo 1 lần (paused), mỗi khung seek(t) → khung nào cũng đúng hình dù Remotion dựng song song.
// Mọi số ngẫu nhiên lấy từ random() của Remotion theo hạt cố định (KHÔNG Math.random/gsap random) → các tab dựng ra cùng một hình.
import gsap from 'gsap';
import {CustomBounce} from 'gsap/CustomBounce';
import {CustomEase} from 'gsap/CustomEase';
import {CustomWiggle} from 'gsap/CustomWiggle';
import {DrawSVGPlugin} from 'gsap/DrawSVGPlugin';
import {TextPlugin} from 'gsap/TextPlugin';
import React, {useLayoutEffect, useRef} from 'react';
import {useCurrentFrame, useVideoConfig} from 'remotion';
import type {Block, Theme} from './Blocks';
import {chiaDong} from './ChuLon';
import {fitText} from '@remotion/layout-utils';

gsap.registerPlugin(CustomEase, CustomWiggle, CustomBounce, DrawSVGPlugin, TextPlugin);
CustomWiggle.create('rung', {wiggles: 7, type: 'easeOut'});     // giữ tên cũ (nơi khác còn gọi)
CustomWiggle.create('rungDap', {wiggles: 4, type: 'easeOut'});  // rung của `dap`: ~8 khung ở 30 fps
CustomBounce.create('dauNen', {strength: 0.3, squash: 2, squashID: 'dauNenS'});   // con dấu: đập xuống + nén (chỉ `dong_dau`)

type Q = (sel: string) => Element[];
const STROKE = (px: number, c = '#000') => ({WebkitTextStroke: `${px}px ${c}`, paintOrder: 'stroke fill' as const});
const SHADOW = 'drop-shadow(0 12px 22px rgba(0,0,0,0.5))';
const LH = 1.24;
const clamp = (v: number, a: number, c: number) => Math.max(a, Math.min(c, v));

// ── MẶT NẠ (dùng chung cho cả bốn file) ───────────────────────────────────────────────────
// Mép cắt có chừa đầu 0,38em (dấu Ễ, Ọ chấm dưới, Ẩ… không bao giờ bị cắt) và chân 0,16em; margin âm bù lại → bố cục không đổi.
// Chữ nằm trong `.mi`, GSAP chỉ dời `.mi`. data-l = số dòng, data-i = số thứ tự từ → mặt nạ dòng/từ chỉ khác nhau ở độ trễ.
export const Mk: React.FC<{l: number; i?: number; children: React.ReactNode; ist?: React.CSSProperties; bot?: number}> = ({l, i = 0, children, ist, bot = 0.16}) =>
  <span style={{display: 'inline-block', overflow: 'hidden', verticalAlign: 'top', padding: `0.38em 0.14em ${bot}em`, margin: `-0.38em -0.14em -${bot}em`}}>
    <span className="mi" data-l={l} data-i={i} style={{display: 'inline-block', ...ist}}>{children}</span>
  </span>;

type Che = 'dong' | 'tu';
const dl = (el: Element, che: Che, each: number) => {
  const d = (el as HTMLElement).dataset;
  return che === 'dong' ? Number(d.l) * 0.1 : Number(d.i) * each;
};
// Vào: expo.out. 150% = đẩy hẳn khỏi mép cắt (kể cả dấu cao và chấm dưới). Trả về lúc chữ vào xong.
export const maskIn = (tl: gsap.core.Timeline, q: Q, o: {t0?: number; che?: Che; dur?: number; each?: number; sel?: string; box?: string} = {}) => {
  const t0 = o.t0 ?? 0, che = o.che ?? 'dong', dur = o.dur ?? 0.8, each = o.each ?? 0.065;
  let end = t0;
  q(o.sel ?? '.mi').forEach(el => {
    const t = t0 + dl(el, che, each);
    tl.fromTo(el, {yPercent: 150}, {yPercent: 0, duration: dur, ease: 'expo.out'}, t);
    end = Math.max(end, t + dur);
  });
  q(o.box ?? '.o').forEach(el => {
    const t = t0 + dl(el, che, each);
    tl.fromTo(el, {scaleX: 0}, {scaleX: 1, transformOrigin: '0% 50%', duration: dur * 0.75, ease: 'expo.out'}, t);
    end = Math.max(end, t + dur * 0.75);
  });
  return end;
};
// Ra: power3.in ngắn, đi tiếp lên trên (cùng hướng lúc vào).
export const maskOut = (tl: gsap.core.Timeline, q: Q, at: number, o: {che?: Che; each?: number; sel?: string; box?: string; dur?: number} = {}) => {
  const che = o.che ?? 'dong', each = o.each ?? 0.04, dur = o.dur ?? 0.35;
  q(o.sel ?? '.mi').forEach(el => tl.to(el, {yPercent: -150, duration: dur, ease: 'power3.in'}, at + dl(el, che, each) * (che === 'dong' ? 0.5 : 1)));
  q(o.box ?? '.o').forEach(el => tl.to(el, {scaleX: 0, transformOrigin: '100% 50%', duration: dur * 0.8, ease: 'power3.in'}, at + dl(el, che, each) * (che === 'dong' ? 0.5 : 1)));
};
// Lúc bắt đầu ra: sau khi chữ đứng yên ≥ 0,8 giây và vẫn kịp ra xong đúng khung cuối; không đủ chỗ → null (cắt thẳng ở khung cuối).
export const raSau = (xong: number, len: number, d = 0.35): number | null => (len - d >= xong + 0.8 ? len - d : null);

export const useTl = (b: Block, build: (tl: gsap.core.Timeline, q: Q, len: number) => void) => {
  const root = useRef<HTMLDivElement>(null);
  const tl = useRef<gsap.core.Timeline | null>(null);
  const f = useCurrentFrame();
  const {fps} = useVideoConfig();
  const len = (b.f1 - b.f0) / fps;
  useLayoutEffect(() => {
    if (!root.current) return;
    const ctx = gsap.context(() => {
      const t = gsap.timeline({paused: true});
      build(t, gsap.utils.selector(root), len);
      tl.current = t;
    }, root);
    return () => {ctx.revert(); tl.current = null;};
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [b.f0, b.f1, len]);
  useLayoutEffect(() => {tl.current?.seek(Math.max(0, (f - b.f0) / fps), false);});
  return root;
};

const hop = (b: Block, lines: string[][], target: number, font: string, day: number) => {
  let px = target;
  for (const l of lines) px = Math.min(px, fitText({text: l.join(' '), withinWidth: 890, fontFamily: font, fontWeight: '900'}).fontSize * 0.95);
  px = Math.floor(px);
  const cao = lines.length * px * LH + 60;
  return {px, top: clamp(Number((b as any).top ?? 250), 230, Math.min(1590, day) - cao)};
};

const Khung: React.FC<{top: number; children: React.ReactNode; r: React.Ref<HTMLDivElement>}> = ({top, children, r}) =>
  <div ref={r} style={{position: 'absolute', top, left: 60, width: 960, display: 'flex', flexDirection: 'column', alignItems: 'center'}}>{children}</div>;

const tuNhan = (b: Block, n: number) => {
  const v = b.data.nhan;
  return v === undefined || v === null ? n - 1 : Number(v);
};

// ── ĐẬP (`dap`) ────────────────────────────────────────────────────────────────────────────
export const ChuDapG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const lines = chiaDong(String(b.data.text || '')).map(l => l.map(x => x.w));
  const hi = tuNhan(b, lines.flat().length);
  const {px, top} = hop(b, lines, 140, th.font, Number(th.day ?? 1590));
  const r = useTl(b, (tl, q, len) => {
    const hit = 0.22, cach = 0.12;
    q('.dl').forEach((el, k) => {
      tl.fromTo(el, {scale: 1.7, transformOrigin: '50% 55%'}, {scale: 1, duration: hit, ease: 'power4.in'}, k * cach)
        .fromTo(el, {opacity: 0}, {opacity: 1, duration: 0.08, ease: 'none'}, k * cach);
    });
    const dap = hit + cach * Math.max(0, lines.length - 1);       // lúc dòng cuối chạm
    const A = px * 0.035;
    tl.to(q('.cum'), {x: A, y: A * 0.7, duration: 0.3, ease: 'rungDap'}, dap)          // rung tắt dần ~9 khung
      .fromTo(q('.vong'), {attr: {r: 40}, strokeWidth: 36, opacity: 0.85}, {attr: {r: 560}, strokeWidth: 0, opacity: 0, duration: 0.6, ease: 'expo.out'}, dap);
    const xong = dap + 0.3;
    const ra = raSau(xong, len);
    if (ra !== null) tl.to(q('.cum'), {opacity: 0, y: -px * 0.08, duration: 0.35, ease: 'power3.in'}, ra);
  });
  let wi = 0;
  return <Khung top={top} r={r}>
    <div className="cum" style={{position: 'relative', textAlign: 'center', fontFamily: th.font, fontSize: px, color: th.text, filter: SHADOW}}>
      <svg style={{position: 'absolute', left: '50%', top: '50%', width: 1, height: 1, overflow: 'visible', pointerEvents: 'none'}}>
        <circle className="vong" cx={0} cy={0} r={40} fill="none" stroke={th.accent} opacity={0}/>
      </svg>
      {lines.map((l, k) => <div key={k} className="dl" style={{whiteSpace: 'nowrap', lineHeight: LH, position: 'relative'}}>
        {l.map((w, j) => {
          const hot = wi++ === hi;
          return <React.Fragment key={j}>
            <span style={{position: 'relative', display: 'inline-block', padding: hot ? `0 ${px * 0.14}px` : 0}}>
              {hot && th.kieu !== 'mau' && <span style={{position: 'absolute', inset: `${px * 0.06}px 0`, background: th.accent, borderRadius: px * 0.14}}/>}
              <span style={{position: 'relative', display: 'inline-block',
                color: hot ? (th.kieu === 'mau' ? th.accent : '#111') : th.text, ...(hot && th.kieu !== 'mau' ? {} : STROKE(Math.round(px * 0.12)))}}>{w}</span>
            </span>{j < l.length - 1 ? ' ' : ''}</React.Fragment>;
        })}
      </div>)}
    </div>
  </Khung>;
};

// ── XẾP TẦNG (`mat_na_dong` + gạch tay `ve_tay`) ─────────────────────────────────────────────
export const ChuTangG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  let lines = chiaDong(String(b.data.text || '')).map(l => l.map(x => x.w));
  if (lines.length === 1 && lines[0].length >= 2) lines = [lines[0].slice(0, -1), lines[0].slice(-1)];
  const nho = lines.slice(0, -1).map(l => l.join(' ')).join(' ');
  const lon = (lines[lines.length - 1] || []).join(' ');
  const pxL = Math.floor(Math.min(180, fitText({text: lon || 'x', withinWidth: 860, fontFamily: th.font, fontWeight: '900'}).fontSize * 0.95));
  const pxN = Math.floor(Math.min(pxL * 0.5, 80, fitText({text: nho || 'x', withinWidth: 880, fontFamily: th.font, fontWeight: '900'}).fontSize * 0.95));
  const cao = pxL * LH + (nho ? pxN * LH : 0) + 70;
  const top = clamp(Number((b as any).top ?? 250), 230, Math.min(1590, Number(th.day ?? 1590)) - cao);
  const r = useTl(b, (tl, q, len) => {
    const xong = maskIn(tl, q, {che: 'dong', dur: 0.85});
    tl.fromTo(q('.net'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.5, ease: 'power2.inOut'}, xong + 0.1)      // gạch tay: vẽ SAU khi chữ đã yên
      .fromTo(q('.net2'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.35, ease: 'power2.out'}, xong + 0.45);
    const ra = raSau(xong + 0.8, len);
    if (ra !== null) {
      maskOut(tl, q, ra);
      tl.to(q('.net, .net2'), {drawSVG: '100% 100%', duration: 0.3, ease: 'power3.in'}, ra);
    }
  });
  const sw = Math.max(12, pxL * 0.08);
  return <Khung top={top} r={r}>
    {nho && <div style={{fontFamily: th.font, fontSize: pxN, lineHeight: LH, color: th.text, whiteSpace: 'nowrap', filter: SHADOW}}>
      <Mk l={0} ist={STROKE(Math.round(pxN * 0.12))}>{nho}</Mk></div>}
    <div style={{fontFamily: th.font, fontSize: pxL, lineHeight: LH, color: th.accent, whiteSpace: 'nowrap', filter: SHADOW}}>
      <Mk l={nho ? 1 : 0} ist={STROKE(Math.round(pxL * 0.11))}>{lon}</Mk></div>
    <svg viewBox="0 0 600 60" preserveAspectRatio="none" style={{width: '66%', height: pxL * 0.36, marginTop: -pxL * 0.12, overflow: 'visible'}}>
      <path className="net" d="M8,34 C120,14 260,10 380,22 S540,40 592,18" fill="none" stroke={th.accent} strokeWidth={sw * 600 / 640} strokeLinecap="round"
        style={{filter: 'drop-shadow(0 5px 0 rgba(0,0,0,0.7))'}}/>
      <path className="net2" d="M120,52 C250,40 380,42 470,48" fill="none" stroke={th.accent} strokeWidth={sw * 0.55} strokeLinecap="round"/>
    </svg>
  </Khung>;
};

// ── MẶT NẠ (`mat_na_tu` ≤ 8 từ, ngược lại `mat_na_dong`) ─────────────────────────────────────
export const ChuMatNaG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const lines = chiaDong(String(b.data.text || '')).map(l => l.map(x => x.w));
  const n = lines.flat().length;
  const hi = tuNhan(b, n);
  const che: Che = n <= 8 ? 'tu' : 'dong';
  const {px, top} = hop(b, lines, 130, th.font, Number(th.day ?? 1590));
  const r = useTl(b, (tl, q, len) => {
    const xong = maskIn(tl, q, {che, dur: 0.75, each: 0.07});
    const ra = raSau(xong, len);
    if (ra !== null) maskOut(tl, q, ra, {che});
  });
  let wi = 0;
  return <Khung top={top} r={r}>
    <div style={{textAlign: 'center', fontFamily: th.font, fontSize: px, color: th.text, filter: SHADOW}}>
      {lines.map((l, k) => <div key={k} style={{whiteSpace: 'nowrap', lineHeight: LH}}>
        {l.map((w, j) => {
          const i = wi++, hot = i === hi;
          return <React.Fragment key={j}><span style={{position: 'relative', display: 'inline-block', padding: hot ? `0 ${px * 0.12}px` : 0}}>
            {hot && <span className="o" data-l={k} data-i={i} style={{position: 'absolute', inset: `${px * 0.08}px 0`, background: th.accent, borderRadius: px * 0.1,
              boxShadow: '0 8px 0 rgba(0,0,0,0.6)'}}/>}
            <Mk l={k} i={i} ist={{position: 'relative', color: hot ? '#111' : th.text, ...(hot ? {} : STROKE(Math.round(px * 0.11)))}}>{w}</Mk>
          </span>{j < l.length - 1 ? ' ' : ''}</React.Fragment>;
        })}
      </div>)}
    </div>
  </Khung>;
};
