// 01/12 — viết lại theo BẢNG TRA HIỆU ỨNG (2a–2c). 7 khối CÂU MỞ (hook), mỗi khối một bố cục riêng nhưng CÙNG một ngôn ngữ chuyển động:
//   vào: expo.out / power4.out 0,45–0,8 giây; ra: power3.in 0,3–0,35 giây; vào xong đứng yên ≥ 0,8 giây rồi mới ra (không đủ chỗ → cắt ở khung cuối).
//   HOOK ĐẬP    = `dap`: từng dòng phóng to đập vào (power4.in) + khung rung tắt dần (CustomWiggle) + gạch chân quét ra
//   HOOK TẦNG   = `mat_na_tu`: bậc thang chữ lệch trái, mỗi từ trồi sau mép cắt, thanh dọc vẽ dần (DrawSVG) khi chữ đã yên
//   HOOK GÕ MÁY = `go_chu`: thanh tìm kiếm, kính lúp vẽ nét, chữ gõ THẬT bằng TextPlugin theo nhịp người (random() cố định) + con trỏ
//   HOOK MẶT NẠ = `mat_na_dong`: từng dòng trồi lên sau mép cắt, hai thanh ray quét ra
//   HOOK TEM    = `dong_dau`: tem đập xuống + nén lại (CustomBounce), mực bắn ra (expo.out)
//   HOOK BĂNG   = dải băng quét ra (expo.out) + vệt sáng + viền chỉ vẽ nét; chữ trồi theo dòng sau mép cắt
//   HOOK HỎI    = dấu "?" vẽ bằng nét (DrawSVG), chữ từng từ trồi sau mép cắt, từ cuối màu nhấn
// Dòng thời gian tạo 1 lần (paused), mỗi khung seek(t) → khung nào cũng đúng hình dù Remotion dựng song song.
// Mọi số ngẫu nhiên lấy từ random() của Remotion theo hạt cố định (KHÔNG Math.random/gsap random).
import gsap from 'gsap';
import React, {useLayoutEffect, useRef} from 'react';
import {random, useCurrentFrame, useVideoConfig} from 'remotion';
import type {Block, Theme} from './Blocks';
import {chiaDong} from './ChuLon';
import {Mk, maskIn, maskOut, raSau} from './ChuGsap';             // import này cũng đăng ký plugin GSAP + ease 'rungDap', 'dauNen'
import {fitText, measureText} from '@remotion/layout-utils';
import {useAn, useHu} from './thamSo';

type Q = (sel: string) => Element[];
const STROKE = (px: number, c = '#000') => ({WebkitTextStroke: `${px}px ${c}`, paintOrder: 'stroke fill' as const});
const SHADOW = 'drop-shadow(0 12px 22px rgba(0,0,0,0.5))';
const LH = 1.24;
const clamp = (v: number, a: number, c: number) => Math.max(a, Math.min(c, v));
const kyTu = (s: string) => Array.from(s.normalize('NFC'));
const rnd = (b: Block, k: string | number) => random(`gsh-${b.f0}-${k}`);
const fw = (text: string, w: number, font: string) => fitText({text: text || 'x', withinWidth: w, fontFamily: font, fontWeight: '900'}).fontSize;
const mw = (text: string, px: number, font: string) => measureText({text: text || 'x', fontFamily: font, fontSize: px, fontWeight: '900'}).width;
const place = (b: Block, th: Theme, cao: number, def: number, an: number[]) =>      // an = vùng an toàn của máy (san_chuan.VUNG_AN_TOAN) qua useAn()
  clamp(Number(b.top ?? def), an[0], Math.min(an[1], Number(th.day ?? an[1])) - cao);
const tuNhan = (b: Block, n: number) => {
  const v = b.data.nhan;
  return v === undefined || v === null ? n - 1 : Number(v);
};

const useTl = (b: Block, build: (tl: gsap.core.Timeline, q: Q, len: number) => void) => {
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

const Khung: React.FC<{top: number; children: React.ReactNode; r: React.Ref<HTMLDivElement>}> = ({top, children, r}) =>
  <div ref={r} style={{position: 'absolute', top, left: 60, width: 960, display: 'flex', flexDirection: 'column', alignItems: 'center'}}>{children}</div>;

// ── HOOK ĐẬP (`dap`) ─────────────────────────────────────────────────────────────────────────
const HookDapG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_dap', {co: 124, top: 600, ky_tu: 14, hit_s: 0.22, cach_s: 0.12, vao_to: 1.6, rung: 0.035, rung_s: 0.3, ke_s: 0.5, vien: 0.12, o_pad: 0.14, o_bo: 0.14, ke_cao: 0.045});
  const an = useAn();
  const lines = chiaDong(String(b.data.text || ''), P.ky_tu).map(l => l.map(x => x.w));
  const n = lines.flat().length;
  const hi = tuNhan(b, n);
  let px = P.co;
  for (const l of lines) px = Math.min(px, fw(l.join(' '), 880, th.font) * 0.95);
  px = Math.floor(px);
  const top = place(b, th, lines.length * px * LH + 60, P.top, an);
  const r = useTl(b, (tl, q, len) => {
    const hit = P.hit_s, cach = P.cach_s;
    q('.dl').forEach((el, k) => {
      tl.fromTo(el, {scale: P.vao_to, transformOrigin: '50% 55%'}, {scale: 1, duration: hit, ease: 'power4.in'}, k * cach)
        .fromTo(el, {opacity: 0}, {opacity: 1, duration: 0.08, ease: 'none'}, k * cach);
    });
    const dap = hit + cach * Math.max(0, lines.length - 1);
    const A = px * P.rung;
    tl.to(q('.cum'), {x: A, y: A * 0.7, duration: P.rung_s, ease: 'rungDap'}, dap)               // rung tắt dần ~9 khung
      .fromTo(q('.fl'), {scaleX: 0}, {scaleX: 1, duration: P.ke_s, ease: 'expo.out', stagger: 0.08}, dap);
    const xong = dap + P.ke_s;
    const ra = raSau(xong, len);
    if (ra !== null) tl.to(q('.cum'), {opacity: 0, y: -px * 0.08, duration: 0.35, ease: 'power3.in'}, ra);
  });
  let wi = 0;
  return <Khung top={top} r={r}>
    <div className="cum" style={{textAlign: 'center', fontFamily: th.font, fontSize: px, color: th.text, filter: SHADOW}}>
      {lines.map((l, k) => <div key={k} className="dl" style={{whiteSpace: 'nowrap', lineHeight: LH, position: 'relative'}}>
        {l.map((w, j) => {
          const hot = wi++ === hi;
          return <React.Fragment key={j}>
            <span style={{position: 'relative', display: 'inline-block', padding: hot ? `0 ${px * P.o_pad}px` : 0}}>
              {hot && th.kieu !== 'mau' && <span style={{position: 'absolute', inset: `${px * 0.06}px 0`, background: th.accent, borderRadius: px * P.o_bo}}/>}
              <span style={{position: 'relative', display: 'inline-block', color: hot ? (th.kieu === 'mau' ? th.accent : '#111') : th.text,
                ...(hot && th.kieu !== 'mau' ? {} : STROKE(Math.round(px * P.vien)))}}>{w}</span>
            </span>{j < l.length - 1 ? ' ' : ''}</React.Fragment>;
        })}
        <div className="fl" style={{position: 'absolute', left: '4%', right: '4%', bottom: px * 0.04, height: Math.max(5, px * P.ke_cao), background: th.accent,
          borderRadius: 4, boxShadow: '0 4px 0 rgba(0,0,0,0.6)', transformOrigin: '0% 50%'}}/>
      </div>)}
    </div>
  </Khung>;
};

// ── HOOK TẦNG (`mat_na_tu`) ──────────────────────────────────────────────────────────────────
const HookTungTuG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_tung_tu', {co_max: 118, top: 260, tong_cao: 560, he_cuoi: 1.3, he_le: 0.78, buoc_it_s: 0.08, buoc_nhieu_s: 0.05, vao_s: 0.7, vien: 0.11, lui_px: 70});
  const an = useAn();
  const words = String(b.data.text || '').toUpperCase().replace(/\s+/g, ' ').trim().split(' ').filter(Boolean);
  const n = words.length;
  const hi = n - 1;
  const fac = words.map((_, i) => i === hi ? P.he_cuoi : i % 2 ? P.he_le : 1);
  const base = Math.min(P.co_max, P.tong_cao / Math.max(1, fac.reduce((s, f) => s + f * 1.12, 0)));
  const pxs = words.map((w, i) => Math.floor(Math.min(base * fac[i], fw(w, 800 - (i % 2 ? 70 : 0), th.font) * 0.95)));
  const rows = pxs.map(p => p * 1.12);
  const H = rows.reduce((s, h) => s + h, 0);
  const top = place(b, th, H + 70, P.top, an);
  const r = useTl(b, (tl, q, len) => {
    const step = n <= 8 ? P.buoc_it_s : P.buoc_nhieu_s;
    const xong = maskIn(tl, q, {che: 'tu', each: step, dur: P.vao_s, box: '.none'});
    tl.fromTo(q('.bar0, .bar'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.6, ease: 'power2.out'}, 0.35)      // thanh dọc: vẽ khi chữ đã gần yên
      .from(q('.ul'), {scaleX: 0, transformOrigin: '0% 50%', duration: 0.5, ease: 'expo.out'}, (n - 1) * step + 0.35);
    const ra = raSau(xong, len);
    if (ra !== null) {
      maskOut(tl, q, ra, {che: 'tu', each: 0.04});
      tl.to(q('.bar, .bar0'), {drawSVG: '100% 100%', duration: 0.3, ease: 'power3.in'}, ra)
        .to(q('.ul'), {scaleX: 0, transformOrigin: '100% 50%', duration: 0.28, ease: 'power3.in'}, ra);
    }
  });
  return <div ref={r} style={{position: 'absolute', top, left: 60, width: 960}}>
    <div style={{position: 'relative', paddingLeft: 48, filter: SHADOW}}>
      <svg style={{position: 'absolute', left: 0, top: 0, width: 24, height: H, overflow: 'visible'}}>
        <line className="bar0" x1={12} y1={0} x2={12} y2={H} stroke="#000" strokeWidth={24} strokeLinecap="round"/>
        <line className="bar" x1={12} y1={0} x2={12} y2={H} stroke={th.accent} strokeWidth={14} strokeLinecap="round"/>
      </svg>
      {words.map((w, i) => {
        const p = pxs[i];
        return <div key={i} style={{display: 'flex', width: 'fit-content', marginLeft: i % 2 ? P.lui_px : 0, height: rows[i], position: 'relative', fontFamily: th.font, fontSize: p, lineHeight: 1.12}}>
          <Mk l={i} i={i} ist={{color: i === hi ? th.accent : th.text, ...STROKE(Math.round(p * P.vien))}}>{w}</Mk>
          {i === hi && <div className="ul" style={{position: 'absolute', left: 0, bottom: p * 0.02, width: '100%', height: Math.max(8, p * 0.07), background: th.accent,
            borderRadius: 6, boxShadow: '0 4px 0 rgba(0,0,0,0.6)'}}/>}
        </div>;
      })}
    </div>
  </div>;
};

// ── HOOK GÕ MÁY (`go_chu`): thanh tìm kiếm, TextPlugin gõ chữ thật ────────────────────────────
const HookGoMayG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_go_may', {co_max: 64, top: 250, ky_tu: 20, bat_dau_s: 0.45, go_min_s: 0.8, go_max_s: 1.6, go_moi_ky_tu_s: 0.05, thanh_rong: 940, bo: 44, nen: 'rgba(255,255,255,0.97)', tien_do_cao: 9});
  const an = useAn();
  const lines = chiaDong(String(b.data.text || ''), P.ky_tu).map(l => l.map(x => x.w).join(' ').normalize('NFC'));
  const px = Math.floor(Math.min(P.co_max, ...lines.map(l => fw(l, 730, th.font) * 0.95)));
  const N = lines.reduce((s, l) => s + kyTu(l).length, 0);
  const H = lines.length * px * 1.3 + 64;
  const top = place(b, th, H + 30, P.top, an);
  // nhịp gõ: trọng số theo random() cố định, dừng lâu hơn ở dấu cách / đầu dòng
  const flat = lines.flatMap((l, k) => kyTu(l).map((c, i) => ({c, k, i})));
  const wt = flat.map((x, i) => 0.7 + rnd(b, 't' + i) * 0.7 + (x.c === ' ' ? 0.7 : 0) + (x.i === 0 && x.k > 0 ? 1 : 0));
  const sum = wt.reduce((s, v) => s + v, 0) || 1;
  const t0 = P.bat_dau_s, D = clamp(N * P.go_moi_ky_tu_s, P.go_min_s, P.go_max_s);               // gõ chậm hơn trước một chút để kịp đọc
  let acc = 0;
  const T = wt.map(w => {const t = t0 + (acc / sum) * D; acc += w; return t;});
  const r = useTl(b, (tl, q, len) => {
    tl.fromTo(q('.bar'), {y: 24, opacity: 0}, {y: 0, opacity: 1, duration: 0.6, ease: 'expo.out'}, 0)
      .fromTo(q('.ic0, .ic1'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.45, ease: 'power2.out', stagger: 0.12}, 0.05)
      .fromTo(q('.prog'), {scaleX: 0}, {scaleX: 1, duration: D, ease: 'none'}, t0);
    const tp = q('.tp'), cr = q('.cr');
    let idx = 0;
    lines.forEach((l, k) => {
      const m = kyTu(l).length;
      const ts = T[idx], te = (T[idx + m] ?? t0 + D + 0.06);
      const rel = Array.from({length: m}, (_, i) => (T[idx + i] - ts) / Math.max(0.01, te - ts));
      // thang bậc: tại thời điểm p, đã gõ bao nhiêu ký tự (nhịp người, không đều)
      const nhip = (p: number) => {if (p <= 0) return 0; let c = 0; for (const x of rel) if (p >= x - 1e-9) c++; return p >= 1 ? 1 : c / m;};
      tl.to(tp[k], {text: {value: l, delimiter: ''}, duration: te - ts, ease: nhip}, ts)
        .set(cr[k], {opacity: 1}, ts);
      if (k < lines.length - 1) tl.set(cr[k], {opacity: 0}, te);
      idx += m;
    });
    const tEnd = t0 + D + 0.1;
    const ra = raSau(tEnd, len, 0.3);
    const stop = ra ?? len;
    const last = cr[cr.length - 1];
    for (let k = 1; last && tEnd + k * 0.3 < stop; k++) tl.set(last, {opacity: k % 2 ? 0 : 1}, tEnd + k * 0.3);
    if (ra !== null) tl.to(q('.bar'), {y: -20, opacity: 0, duration: 0.3, ease: 'power3.in'}, ra);
  });
  return <Khung top={top} r={r}>
    <div className="bar" style={{position: 'relative', width: P.thanh_rong, minHeight: H, boxSizing: 'border-box', background: P.nen, borderRadius: P.bo,
      display: 'flex', alignItems: 'center', padding: '14px 36px 14px 30px', gap: 22, boxShadow: '0 14px 34px rgba(0,0,0,0.45)'}}>
      <div style={{position: 'absolute', inset: 0, borderRadius: P.bo, overflow: 'hidden', pointerEvents: 'none'}}>
        <div className="prog" style={{position: 'absolute', left: 0, right: 0, bottom: 0, height: P.tien_do_cao, background: th.red, transformOrigin: '0% 50%'}}/>
      </div>
      <svg className="ic" width={64} height={64} viewBox="0 0 64 64" style={{flex: 'none'}}>
        <circle className="ic0" cx={26} cy={26} r={17} fill="none" stroke="#111" strokeWidth={7}/>
        <line className="ic1" x1={39} y1={39} x2={56} y2={56} stroke={th.red} strokeWidth={8} strokeLinecap="round"/>
      </svg>
      <div style={{fontFamily: th.font, fontSize: px, color: '#111', textAlign: 'left'}}>
        {lines.map((l, k) => <div key={k} style={{position: 'relative', whiteSpace: 'pre', lineHeight: 1.3}}>
          <span style={{visibility: 'hidden'}}>{l}</span>
          <span style={{position: 'absolute', left: 0, top: 0, whiteSpace: 'pre'}}>
            <span className="tp"/>
            <span className="cr" style={{display: 'inline-block', width: Math.max(5, px * 0.09), height: px * 0.9, marginLeft: px * 0.04, background: th.red, verticalAlign: '-0.1em', opacity: 0}}/>
          </span>
        </div>)}
      </div>
    </div>
  </Khung>;
};

// ── HOOK MẶT NẠ (`mat_na_dong`) ──────────────────────────────────────────────────────────────
const HookMatNaG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_mat_na', {co_max: 104, top: 280, ky_tu: 16, ray_s: 0.7, vao_s: 0.8, vien: 0.11, ray_cao: 7});
  const an = useAn();
  const lines = chiaDong(String(b.data.text || ''), P.ky_tu).map(l => l.map(x => x.w).join(' '));
  let px = P.co_max;
  for (const l of lines) px = Math.min(px, fw(l, 880, th.font) * 0.95);
  px = Math.floor(px);
  const top = place(b, th, lines.length * px * LH + 70, P.top, an);
  const r = useTl(b, (tl, q, len) => {
    tl.fromTo(q('.rail'), {scaleX: 0}, {scaleX: 1, duration: P.ray_s, ease: 'expo.out'}, 0.05);
    const xong = Math.max(maskIn(tl, q, {che: 'dong', t0: 0.12, dur: P.vao_s}), 0.75);
    const ra = raSau(xong, len);
    if (ra !== null) {
      maskOut(tl, q, ra);
      tl.to(q('.rail'), {scaleX: 0, duration: 0.3, ease: 'power3.in'}, ra);
    }
  });
  return <Khung top={top} r={r}>
    <div style={{position: 'relative', filter: SHADOW}}>
      <div className="rail" style={{position: 'absolute', left: 0, right: 0, top: -px * 0.02, height: P.ray_cao, background: th.accent, borderRadius: 4}}/>
      <div style={{padding: `${px * 0.1}px 0`}}>
        {lines.map((l, k) => <div key={k} style={{textAlign: 'center', whiteSpace: 'nowrap', lineHeight: LH, fontFamily: th.font, fontSize: px, color: th.text}}>
          <Mk l={k} i={k} ist={STROKE(Math.round(px * P.vien))}>{l}</Mk>
        </div>)}
      </div>
      <div className="rail" style={{position: 'absolute', left: 0, right: 0, bottom: -px * 0.02, height: P.ray_cao, background: th.accent, borderRadius: 4}}/>
    </div>
  </Khung>;
};

// ── HOOK TEM (`dong_dau`): đóng dấu rồi nén lại ───────────────────────────────────────────────
const HookTemG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_tem', {co_max: 84, top: 250, ky_tu: 14, hit_s: 0.24, vao_to: 1.9, goc_vao: -8, nghieng: -6, vien: 10, nen: 'rgba(255,255,255,0.94)', bo: 18, gian_chu: 2, muc_so: 18});
  const an = useAn();
  const lines = chiaDong(String(b.data.text || ''), P.ky_tu).map(l => l.map(x => x.w).join(' '));
  let px = P.co_max;
  for (const l of lines) px = Math.min(px, fw(l, 700, th.font) * 0.95);
  px = Math.floor(px);
  const wTxt = Math.max(...lines.map(l => mw(l, px, th.font)), 100);
  const W = wTxt + 100, H = lines.length * px * 1.2 + 60;
  const top = place(b, th, H + 150, P.top, an);
  const ND = P.muc_so;
  const dots = Array.from({length: ND}, (_, i) => {
    const g = (i / ND) * Math.PI * 2 + (rnd(b, 'g' + i) - 0.5) * 0.4;
    const kx = 1 + 0.06 + rnd(b, 'dx' + i) * 0.35, ky = 1 + 0.08 + rnd(b, 'dy' + i) * 0.55;
    return {x: Math.cos(g) * (W / 2) * kx + Math.cos(g) * 20, y: Math.sin(g) * (H / 2) * ky + Math.sin(g) * 20, r: 5 + rnd(b, 'dr' + i) * (i % 3 === 0 ? 17 : 10)};
  });
  const fid = `ink${b.f0}`;
  const r = useTl(b, (tl, q, len) => {
    const hit = P.hit_s;
    tl.fromTo(q('.st'), {scale: P.vao_to, rotation: P.goc_vao}, {scale: 1, rotation: 0, duration: hit, ease: 'power4.in'}, 0)
      .fromTo(q('.st'), {opacity: 0}, {opacity: 1, duration: 0.08, ease: 'none'}, 0)
      .fromTo(q('.st'), {scaleY: 1}, {scaleY: 0.94, duration: 0.4, ease: 'dauNenS'}, hit)       // nén lại, CustomBounce: lún rồi nhả
      .fromTo(q('.fl'), {opacity: 0.9}, {opacity: 0, duration: 0.35, ease: 'power2.out'}, hit);
    q('.dot').forEach((d, i) => tl.fromTo(d, {x: 0, y: 0, scale: 0, opacity: 0.9}, {x: Number(d.getAttribute('data-x')), y: Number(d.getAttribute('data-y')),
      scale: 1, duration: 0.5, ease: 'expo.out'}, hit + i * 0.004));
    const ra = raSau(hit + 0.5, len, 0.3);
    if (ra !== null) tl.to(q('.st'), {opacity: 0, duration: 0.3, ease: 'power3.in'}, ra).to(q('.dot'), {opacity: 0, duration: 0.25, ease: 'power3.in'}, ra);
  });
  return <Khung top={top} r={r}>
    <svg width={0} height={0} style={{position: 'absolute'}}><filter id={fid} x="-5%" y="-5%" width="110%" height="110%">
      <feTurbulence type="fractalNoise" baseFrequency="0.035" numOctaves={2} seed={4} result="n"/>
      <feDisplacementMap in="SourceGraphic" in2="n" scale={3.5}/></filter></svg>
    <div style={{position: 'relative', marginTop: 40, marginBottom: 40}}>
      <div style={{transform: `rotate(${P.nghieng}deg)`, filter: SHADOW}}>
        <div className="st" style={{position: 'relative', width: W, boxSizing: 'border-box', border: `${P.vien}px solid ${th.red}`, borderRadius: P.bo, background: P.nen,
          padding: '18px 20px', textAlign: 'center', filter: `url(#${fid})`}}>
          <div style={{position: 'absolute', inset: 6, border: `3px solid ${th.red}`, borderRadius: 10, pointerEvents: 'none'}}/>
          {lines.map((l, k) => <div key={k} style={{whiteSpace: 'nowrap', lineHeight: 1.2, fontFamily: th.font, fontSize: px, color: th.red, letterSpacing: P.gian_chu}}>{l}</div>)}
          <div className="fl" style={{position: 'absolute', inset: 0, background: '#fff', opacity: 0, pointerEvents: 'none'}}/>
        </div>
      </div>
      <svg style={{position: 'absolute', left: '50%', top: '50%', width: 1, height: 1, overflow: 'visible', pointerEvents: 'none'}}>
        {dots.map((d, i) => <circle key={i} className="dot" data-x={d.x} data-y={d.y} cx={0} cy={0} r={d.r} fill={th.red} opacity={0}/>)}
      </svg>
    </div>
  </Khung>;
};

// ── HOOK BĂNG: dải băng quét ra, chữ trồi theo dòng ───────────────────────────────────────────
const HookBangG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_bang', {co_max: 96, top: 260, ky_tu: 18, goc: -3, bang_rong: 1240, bang_s: 0.6, vao_s: 0.8, vach_cao: 16});
  const an = useAn();
  const lines = chiaDong(String(b.data.text || ''), P.ky_tu).map(l => l.map(x => x.w).join(' '));
  let px = P.co_max;
  for (const l of lines) px = Math.min(px, fw(l, 860, th.font) * 0.95);
  px = Math.floor(px);
  const H = Math.round(lines.length * px * 1.15 + 60);
  const top = place(b, th, H + 60, P.top, an);
  const bg = b.data.mau === 'xanh' ? th.green : th.red;
  const BW = P.bang_rong;
  const r = useTl(b, (tl, q, len) => {
    tl.fromTo(q('.bd'), {clipPath: 'inset(0% 100% 0% 0%)'}, {clipPath: 'inset(0% 0% 0% 0%)', duration: P.bang_s, ease: 'expo.out'}, 0)
      .fromTo(q('.b2'), {clipPath: 'inset(0% 100% 0% 0%)'}, {clipPath: 'inset(0% 0% 0% 0%)', duration: P.bang_s, ease: 'expo.out'}, 0.12)
      .fromTo(q('.shine'), {x: -400}, {x: BW + 200, duration: 0.8, ease: 'power2.inOut'}, 0.4)
      .fromTo(q('.pin'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.6, ease: 'power2.out'}, 0.25);
    const xong = Math.max(maskIn(tl, q, {che: 'dong', t0: 0.2, dur: P.vao_s}), 0.8);
    const ra = raSau(xong, len);
    if (ra !== null) {
      maskOut(tl, q, ra);
      tl.to(q('.bd'), {clipPath: 'inset(0% 0% 0% 100%)', duration: 0.35, ease: 'power3.in'}, ra)
        .to(q('.b2'), {clipPath: 'inset(0% 0% 0% 100%)', duration: 0.35, ease: 'power3.in'}, ra + 0.05);
    }
  });
  return <div ref={r} style={{position: 'absolute', top, left: 0, width: 1080, height: H}}>
    <div style={{position: 'absolute', inset: 0, transform: `rotate(${P.goc}deg)`, filter: SHADOW}}>
      <div className="b2" style={{position: 'absolute', left: -80, width: BW, top: H - 4, height: P.vach_cao, background: th.accent}}/>
      <div className="bd" style={{position: 'absolute', left: -80, width: BW, top: 0, height: H, background: bg, overflow: 'hidden'}}>
        <div className="shine" style={{position: 'absolute', top: 0, bottom: 0, left: 0, width: 160, transform: 'skewX(-20deg)',
          background: 'linear-gradient(90deg, rgba(255,255,255,0), rgba(255,255,255,0.45), rgba(255,255,255,0))'}}/>
        <svg width={BW} height={H} style={{position: 'absolute', left: 0, top: 0}}>
          <line className="pin" x1={0} y1={12} x2={BW} y2={12} stroke="#fff" strokeOpacity={0.8} strokeWidth={3}/>
          <line className="pin" x1={0} y1={H - 12} x2={BW} y2={H - 12} stroke="#fff" strokeOpacity={0.8} strokeWidth={3}/>
        </svg>
      </div>
      <div style={{position: 'absolute', left: 0, width: 1080, top: 0, height: H, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center'}}>
        {lines.map((l, k) => <div key={k} style={{whiteSpace: 'nowrap', lineHeight: 1.15, fontFamily: th.font, fontSize: px, color: '#fff',
          textShadow: '0 4px 0 rgba(0,0,0,0.35)'}}><Mk l={k} i={k}>{l}</Mk></div>)}
      </div>
    </div>
  </div>;
};

// ── HOOK HỎI: dấu "?" vẽ bằng nét, chữ trồi sau mép cắt ──────────────────────────────────────
const HookHoiG: React.FC<{b: Block; th: Theme}> = ({b, th}) => {
  const P = useHu('gsap_hook_hoi', {co_max: 100, top: 240, ky_tu: 14, tong_cao: 520, hoi_cao_min: 300, hoi_cao_max: 420, ve_s: 0.6, vao_s: 0.7, cham_s: 0.5, vien: 0.12});
  const an = useAn();
  const raw = String(b.data.text || '').replace(/[?\s]+$/, '').trim();
  const lines = chiaDong(raw, P.ky_tu).map(l => l.map(x => x.w));
  let px = P.co_max;
  for (const l of lines) px = Math.min(px, fw(l.join(' '), 650, th.font) * 0.95);
  px = Math.floor(Math.min(px, P.tong_cao / Math.max(1, lines.length * LH)));
  const textH = lines.length * px * LH;
  const sh = clamp(textH, P.hoi_cao_min, P.hoi_cao_max), sw = sh * 0.62;
  const top = place(b, th, Math.max(sh, textH) + 40, P.top, an);
  const nW = lines.flat().length;
  const che = nW <= 8 ? 'tu' : 'dong';
  const r = useTl(b, (tl, q, len) => {
    tl.fromTo(q('.qo, .qa'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: P.ve_s, ease: 'power2.inOut'}, 0.05);
    const xong = Math.max(maskIn(tl, q, {che, t0: 0.08, dur: P.vao_s, each: 0.07}), 0.7);
    tl.fromTo(q('.dt'), {scale: 0}, {scale: 1, duration: P.cham_s, ease: 'expo.out'}, 0.55);
    const ra = raSau(xong, len);
    if (ra !== null) {
      maskOut(tl, q, ra, {che});
      tl.to(q('.qo, .qa'), {drawSVG: '100% 100%', duration: 0.3, ease: 'power3.in'}, ra)
        .to(q('.dt'), {scale: 0, duration: 0.25, ease: 'power3.in'}, ra);
    }
  });
  let wi = 0;
  return <Khung top={top} r={r}>
    <div style={{display: 'flex', alignItems: 'center', gap: 16, filter: SHADOW}}>
      <div style={{fontFamily: th.font, fontSize: px, color: th.text, textAlign: 'left'}}>
        {lines.map((l, k) => <div key={k} style={{display: 'flex', gap: '0.28em', whiteSpace: 'nowrap', lineHeight: LH}}>
          {l.map((w, j) => {
            const i = wi++, last = i === nW - 1;
            return <Mk key={j} l={k} i={i} ist={{color: last ? th.accent : th.text, ...STROKE(Math.round(px * P.vien))}}>{w}</Mk>;
          })}
        </div>)}
      </div>
      <svg width={sw} height={sh} viewBox="0 0 240 390" style={{flex: 'none', overflow: 'visible'}}>
        <g>
          <path className="qo" d="M52,118 C52,26 188,18 190,104 C192,168 120,176 120,246" fill="none" stroke="#000" strokeWidth={68} strokeLinecap="round"/>
          <path className="qa" d="M52,118 C52,26 188,18 190,104 C192,168 120,176 120,246" fill="none" stroke={th.accent} strokeWidth={40} strokeLinecap="round"/>
          <circle className="dt" cx={120} cy={330} r={37} fill="#000"/>
          <circle className="dt" cx={120} cy={330} r={25} fill={th.accent}/>
        </g>
      </svg>
    </div>
  </Khung>;
};

export const GSAP_HOOK: Record<string, React.FC<{b: Block; th: Theme}>> = {
  hook_dap: HookDapG, hook_tung_tu: HookTungTuG, hook_go_may: HookGoMayG, hook_mat_na: HookMatNaG, hook_tem: HookTemG, hook_bang: HookBangG, hook_hoi: HookHoiG,
};
