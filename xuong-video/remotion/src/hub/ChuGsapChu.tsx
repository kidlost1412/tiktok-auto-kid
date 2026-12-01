// 01/12 — viết lại theo BẢNG TRA HIỆU ỨNG (2a–2c): 7 khối chữ, mỗi khối một bố cục riêng nhưng CÙNG một ngôn ngữ chuyển động (vào expo.out, ra power3.in, đứng yên ≥ 0,8 giây).
//   chu_so      = vòng tiến độ vẽ bằng DrawSVG + số lăn cơ khí có snap (`so_lan`, power3.out) + vạch chia + nhãn đơn vị
//   chu_gach    = `mat_na_dong`; sau khi chữ đã yên, chữ nhấn được KHOANH bút dạ (DrawSVG) + gạch lượn sóng (`ve_tay`)
//   chu_nghieng = cụm chữ nghiêng (nghiêng cố định), mỗi dòng trồi sau mép cắt, ô nhấn quét ra
//   da_quang    = bảng đèn neon: ống đèn vẽ bằng DrawSVG, rồi chữ hiện từ nhòe sang nét (`nhoe_net`; mặt nạ sẽ cắt mất quầng sáng nên không dùng)
//   bong_chu    = bóng thoại hiện êm (expo.out, không đàn hồi), chữ trồi sau mép cắt
//   canh_bao    = hai băng sọc cảnh báo quét vào + biển đen, tam giác vẽ nét, chữ trồi sau mép cắt (không rung)
//   dai_chay    = dải ruy băng uốn sóng vẽ ra bằng DrawSVG, chữ chạy dọc theo đường (textPath; chạy đều là chủ ý của dải chạy)
// Kỹ thuật như ChuGsap.tsx: 1 timeline paused, mỗi khung seek(t); ngẫu nhiên chỉ qua random() hạt cố định; mặt nạ chừa đầu 0,38em cho dấu tiếng Việt.
import gsap from 'gsap';
import React, {useLayoutEffect, useRef} from 'react';
import {useCurrentFrame, useVideoConfig} from 'remotion';
import type {Block, Theme} from './Blocks';
import {chiaDong} from './ChuLon';
import {Mk, maskIn, maskOut, raSau} from './ChuGsap';             // import này cũng đăng ký plugin GSAP
import {fitText, measureText} from '@remotion/layout-utils';

type Q = (sel: string) => Element[];
type FC = React.FC<{b: Block; th: Theme}>;
const STROKE = (px: number, c = '#000') => ({WebkitTextStroke: `${px}px ${c}`, paintOrder: 'stroke fill' as const});
const SHADOW = 'drop-shadow(0 12px 22px rgba(0,0,0,0.5))';
const LH = 1.24;
const clamp = (v: number, a: number, c: number) => Math.max(a, Math.min(c, v));
const day = (th: Theme) => Math.min(1590, Number(th.day ?? 1590));
const bandTop = (b: Block, th: Theme, cao: number, def = 250) => clamp(Number((b as any).top ?? def), 230, Math.max(230, day(th) - cao));
const rong = (text: string, font: string, px: number, w = '900') => measureText({text, fontFamily: font, fontWeight: w, fontSize: px}).width;
const vua = (text: string, font: string, within: number) => fitText({text: text || 'x', withinWidth: within, fontFamily: font, fontWeight: '900'}).fontSize * 0.95;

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

const Khung: React.FC<{top: number; children: React.ReactNode; r: React.Ref<HTMLDivElement>; gap?: number}> = ({top, children, r}) =>
  <div ref={r} style={{position: 'absolute', top, left: 60, width: 960, display: 'flex', flexDirection: 'column', alignItems: 'center'}}>{children}</div>;

const nhanIdx = (b: Block, n: number) => {
  const v = b.data.nhan;
  return v === undefined || v === null ? n - 1 : Number(v);
};

// ── CHỮ SỐ: vòng tiến độ + số lăn ─────────────────────────────────────────────────────────
const ChuSoG: FC = ({b, th}) => {
  const so = String(b.data.so ?? b.data.text ?? '').toUpperCase().trim();
  const don = String(b.data.don_vi || '').toUpperCase().trim();
  const tren = String(b.data.nhan_tren || '').toUpperCase().trim();
  const D = 470, S = D + 90, c = S / 2, R = D / 2 - 14;
  const px = Math.floor(Math.min(190, vua(so || '0', th.font, D * 0.56)));   // 01/12 Kid: số to sát viền + lăn tràn ra ngoài vòng → nhỏ lại, nằm gọn trong vòng
  const soNguyen = /^\d{1,4}$/.test(so);
  const trenPx = Math.floor(Math.min(58, vua(tren, th.font, 880)));
  const donPx = Math.floor(Math.min(64, vua(don, th.font, 700)));
  const pill = donPx * LH + 8;
  const cao = (tren ? trenPx * LH + 10 : 0) + S + (don ? pill / 2 : 0);
  const top = bandTop(b, th, cao);
  const TICK = 36;
  const r = useTl(b, (tl, q, len) => {
    const el = q('.so')[0] as HTMLElement | undefined;
    tl.fromTo(q('.vong'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.9, ease: 'power2.inOut'}, 0.05)
      .fromTo(q('.vach'), {drawSVG: '50% 50%'}, {drawSVG: '0% 100%', duration: 0.5, ease: 'power3.out', stagger: 0.8 / TICK}, 0.05)
      .fromTo(q('.so'), {opacity: 0, scale: 0.92}, {opacity: 1, scale: 1, duration: 0.5, ease: 'expo.out'}, 0.1);
    if (soNguyen && el) {                                                      // so_lan: đếm từ 0 tới số thật, snap số nguyên, dừng hẳn
      const o = {v: 0};
      tl.to(o, {v: Number(so), duration: 0.9, ease: 'power3.out', snap: {v: 1}, onUpdate: () => { el.textContent = String(Math.round(o.v)); }}, 0.1);
    }
    tl
      .fromTo(q('.don'), {opacity: 0, y: 22}, {opacity: 1, y: 0, duration: 0.7, ease: 'expo.out'}, 0.85);
    maskIn(tl, q, {t0: 0.15, dur: 0.8});                                      // nhãn trên (nếu có) trồi sau mép cắt
    const xong = 1.05;
    const ra = raSau(xong, len);
    if (ra !== null) {
      maskOut(tl, q, ra);
      tl.to(q('.vong'), {drawSVG: '100% 100%', duration: 0.3, ease: 'power3.in'}, ra)
        .to(q('.vach'), {drawSVG: '50% 50%', duration: 0.25, ease: 'power3.in'}, ra)
        .to(q('.cum'), {opacity: 0, y: -24, duration: 0.35, ease: 'power3.in'}, ra);
    }
  });
  return <Khung top={top} r={r}>
    {tren && <div style={{fontFamily: th.font, fontSize: trenPx, lineHeight: LH, color: th.text, filter: SHADOW,
      whiteSpace: 'nowrap', marginBottom: 6}}><Mk l={0} ist={STROKE(Math.round(trenPx * 0.13))}>{tren}</Mk></div>}
    <div className="cum" style={{position: 'relative', width: S, height: S + (don ? pill / 2 : 0)}}>
      <svg width={S} height={S} viewBox={`0 0 ${S} ${S}`} style={{position: 'absolute', left: 0, top: 0, overflow: 'visible', filter: SHADOW}}>
        <circle cx={c} cy={c} r={R} fill="rgba(0,0,0,0.38)" stroke="rgba(0,0,0,0.55)" strokeWidth={30}/>
        <g transform={`rotate(-90 ${c} ${c})`}>
          <circle className="vong" cx={c} cy={c} r={R} fill="none" stroke="#000" strokeWidth={42} strokeLinecap="round"/>
          <circle className="vong" cx={c} cy={c} r={R} fill="none" stroke={th.accent} strokeWidth={26} strokeLinecap="round"/>
        </g>
        {Array.from({length: TICK}, (_, i) => {
          const a = -Math.PI / 2 + (i / TICK) * Math.PI * 2, r0 = D / 2 + 14, r1 = r0 + (i % 3 === 0 ? 26 : 14);
          return <line key={i} className="vach" x1={c + Math.cos(a) * r0} y1={c + Math.sin(a) * r0} x2={c + Math.cos(a) * r1} y2={c + Math.sin(a) * r1}
            stroke={i % 3 === 0 ? th.accent : '#fff'} strokeWidth={i % 3 === 0 ? 7 : 4} strokeLinecap="round"/>;
        })}
      </svg>
      <div style={{position: 'absolute', left: 0, top: 0, width: S, height: S, display: 'flex', alignItems: 'center', justifyContent: 'center',
        fontFamily: th.font, fontSize: px, lineHeight: 1, color: th.accent, ...STROKE(Math.round(px * 0.1)), filter: SHADOW, whiteSpace: 'pre'}}>
        <span className="so" style={{display: 'inline-block', fontVariantNumeric: 'tabular-nums', letterSpacing: '-0.02em'}}>{soNguyen ? '0' : so}</span>
      </div>
      {don && <div className="don" style={{position: 'absolute', left: '50%', top: S - pill / 2 - 10, transform: 'translateX(-50%)', whiteSpace: 'nowrap',
        fontFamily: th.font, fontSize: donPx, lineHeight: LH, padding: `0 ${donPx * 0.4}px`, color: '#111', background: th.accent, borderRadius: pill / 2,
        border: '6px solid #000', boxShadow: '0 8px 0 rgba(0,0,0,0.6)'}}>{don}</div>}
    </div>
  </Khung>;
};

// ── CHỮ GẠCH: `mat_na_dong` rồi khoanh bút dạ chữ nhấn (`ve_tay`) ────────────────────────────
const ChuGachG: FC = ({b, th}) => {
  const lines = chiaDong(String(b.data.text || '')).map(l => l.map(x => x.w));
  const hi = nhanIdx(b, lines.flat().length);
  let px = 130;
  for (const l of lines) px = Math.min(px, vua(l.join(' '), th.font, 840));
  px = Math.floor(px);
  const top = bandTop(b, th, lines.length * px * LH + 80);
  const r = useTl(b, (tl, q, len) => {
    const xong = maskIn(tl, q, {che: 'dong', dur: 0.8});
    const t1 = xong + 0.15;                                                   // vẽ tay chỉ bắt đầu khi chữ đã đứng yên
    tl.fromTo(q('.khoanh'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.5, ease: 'power2.inOut'}, t1)
      .fromTo(q('.song'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.35, ease: 'power3.out'}, t1 + 0.4);
    const ra = raSau(t1 + 0.75, len);
    if (ra !== null) {
      maskOut(tl, q, ra);
      tl.to(q('.khoanh, .song'), {drawSVG: '100% 100%', duration: 0.3, ease: 'power3.in'}, ra);
    }
  });
  let wi = 0;
  return <Khung top={top} r={r}>
    <div style={{textAlign: 'center', fontFamily: th.font, fontSize: px, filter: SHADOW}}>
      {lines.map((l, k) => <div key={k} style={{whiteSpace: 'nowrap', lineHeight: LH}}>
        {l.map((w, j) => {
          const i = wi++, hot = i === hi;
          return <React.Fragment key={j}>
            <span style={{position: 'relative', display: 'inline-block', margin: hot ? `0 ${px * 0.12}px` : 0}}>
              <Mk l={k} i={i} ist={{color: hot ? th.accent : th.text, ...STROKE(Math.round(px * 0.11))}}>{w}</Mk>
              {hot && <>
                <svg viewBox="0 0 200 100" preserveAspectRatio="none" style={{position: 'absolute', left: '-14%', top: '2%', width: '128%', height: '104%', overflow: 'visible', pointerEvents: 'none'}}>
                  <path className="khoanh" d="M30,28 C70,-4 172,0 192,38 C206,74 122,102 60,94 C10,86 -4,54 20,30 C30,20 52,12 80,8"
                    fill="none" stroke="#000" strokeWidth={px * 0.2} strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke"/>
                  <path className="khoanh" d="M30,28 C70,-4 172,0 192,38 C206,74 122,102 60,94 C10,86 -4,54 20,30 C30,20 52,12 80,8"
                    fill="none" stroke="#fff" strokeWidth={px * 0.09} strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke"/>
                </svg>
                <svg viewBox="0 0 200 20" preserveAspectRatio="none" style={{position: 'absolute', left: '-6%', top: '104%', width: '112%', height: px * 0.2, overflow: 'visible', pointerEvents: 'none'}}>
                  <path className="song" d="M4,10 C30,0 40,20 66,10 S106,0 130,10 S170,20 196,8" fill="none" stroke={th.accent} strokeWidth={px * 0.09}
                    strokeLinecap="round" vectorEffect="non-scaling-stroke" style={{filter: 'drop-shadow(0 4px 0 rgba(0,0,0,0.75))'}}/>
                </svg></>}
            </span>{j < l.length - 1 ? ' ' : ''}</React.Fragment>;
        })}
      </div>)}
    </div>
  </Khung>;
};

// ── CHỮ NGHIÊNG: nghiêng cố định, `mat_na_dong` + ô nhấn quét ra ─────────────────────────────
const ChuNghiengG: FC = ({b, th}) => {
  const lines = chiaDong(String(b.data.text || '')).map(l => l.map(x => x.w));
  const hi = nhanIdx(b, lines.flat().length);
  let px = 124;
  for (const l of lines) px = Math.min(px, vua(l.join(' '), th.font, 800));
  px = Math.floor(px);
  const cao = lines.length * px * LH + 70;
  const top = bandTop(b, th, cao);
  const r = useTl(b, (tl, q, len) => {
    const xong = maskIn(tl, q, {che: 'dong', dur: 0.8});
    const ra = raSau(xong, len);
    if (ra !== null) maskOut(tl, q, ra);
  });
  let wi = 0;
  return <Khung top={top} r={r}>
    <div style={{position: 'relative', textAlign: 'center', fontFamily: th.font, fontSize: px, transform: 'skewX(-11deg)', filter: SHADOW}}>
      {lines.map((l, k) => <div key={k} style={{whiteSpace: 'nowrap', lineHeight: LH}}>
        {l.map((w, j) => {
          const i = wi++, hot = i === hi;
          return <React.Fragment key={j}>
            <span style={{position: 'relative', display: 'inline-block', padding: hot ? `0 ${px * 0.14}px` : 0, margin: hot ? `0 ${px * 0.03}px` : 0}}>
              {hot && <span className="o" data-l={k} data-i={i} style={{position: 'absolute', inset: `${px * 0.08}px 0`, background: th.accent, borderRadius: px * 0.06, boxShadow: '10px 8px 0 rgba(0,0,0,0.85)'}}/>}
              <Mk l={k} i={i} ist={{position: 'relative', color: hot ? '#111' : th.text, ...(hot ? {} : STROKE(Math.round(px * 0.1)))}}>{w}</Mk>
            </span>{j < l.length - 1 ? ' ' : ''}</React.Fragment>;
        })}
      </div>)}
    </div>
  </Khung>;
};

// ── DẠ QUANG: bảng đèn neon ─────────────────────────────────────────────────────────────
const DaQuangG: FC = ({b, th}) => {
  const lines = chiaDong(String(b.data.text || ''), 18).map(l => l.map(x => x.w).join(' '));
  let px = lines.length > 1 ? 92 : 104;
  for (const l of lines) px = Math.min(px, vua(l, th.font, 820));
  px = Math.floor(px);
  const W = Math.ceil(Math.max(...lines.map(l => rong(l, th.font, px)), 100)) + 130;
  const H = Math.ceil(lines.length * px * LH + 64);
  const top = bandTop(b, th, H + 40, 270);
  const PAD = 22;
  const glow = `0 0 6px ${th.accent}, 0 0 20px ${th.accent}, 0 0 46px ${th.accent}`;
  const r = useTl(b, (tl, q, len) => {
    tl.from(q('.tam'), {opacity: 0, scaleY: 0.6, transformOrigin: '50% 50%', duration: 0.5, ease: 'power3.out'}, 0)
      .fromTo(q('.ong'), {drawSVG: '50% 50%'}, {drawSVG: '0% 100%', duration: 0.7, ease: 'power2.inOut'}, 0.05)
      .fromTo(q('.ong2'), {drawSVG: '50% 50%'}, {drawSVG: '0% 100%', duration: 0.65, ease: 'power2.inOut'}, 0.15)
      // nhoe_net: nhòe sang nét + khoảng cách chữ thu hẹp (mặt nạ sẽ cắt quầng sáng nên không dùng ở đây)
      .fromTo(q('.tx'), {opacity: 0, filter: 'blur(14px)', letterSpacing: '0.1em'}, {opacity: 1, filter: 'blur(0px)', letterSpacing: '0.02em', duration: 0.9, ease: 'expo.out', stagger: 0.1}, 0.5);
    const xong = 0.5 + 0.1 * Math.max(0, lines.length - 1) + 0.9;
    const ra = raSau(xong, len);
    if (ra !== null) {
      tl.to(q('.tx'), {opacity: 0, duration: 0.3, ease: 'power3.in'}, ra)
        .to(q('.ong, .ong2'), {drawSVG: '50% 50%', duration: 0.3, ease: 'power3.in'}, ra)
        .to(q('.tam'), {opacity: 0, duration: 0.3, ease: 'power3.in'}, ra);
    }
  });
  return <Khung top={top} r={r}>
    <div style={{position: 'relative', width: W + PAD * 2, height: H + PAD * 2}}>
      <div className="tam" style={{position: 'absolute', left: PAD, top: PAD, width: W, height: H, borderRadius: 36, background: 'rgba(6,6,10,0.58)',
        boxShadow: `0 14px 30px rgba(0,0,0,0.45), inset 0 0 40px rgba(0,0,0,0.5)`}}/>
      <svg width={W + PAD * 2} height={H + PAD * 2} style={{position: 'absolute', left: 0, top: 0, overflow: 'visible',
        filter: `drop-shadow(0 0 7px ${th.accent}) drop-shadow(0 0 20px ${th.accent})`}}>
        <rect className="ong" x={PAD - 8} y={PAD - 8} width={W + 16} height={H + 16} rx={44} fill="none" stroke={th.accent} strokeWidth={9} strokeLinecap="round"/>
        <rect className="ong2" x={PAD + 12} y={PAD + 12} width={W - 24} height={H - 24} rx={28} fill="none" stroke="#fff" strokeWidth={3} opacity={0.85} strokeLinecap="round"/>
      </svg>
      <div style={{position: 'absolute', left: PAD, top: PAD, width: W, height: H, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center'}}>
        {lines.map((l, k) => <div key={k} className="tx" style={{fontFamily: th.font, fontSize: px, lineHeight: LH, whiteSpace: 'nowrap', color: th.text, textShadow: glow}}>{l}</div>)}
      </div>
    </div>
  </Khung>;
};

// ── BÓNG CHỮ: bóng thoại hiện êm, chữ trồi sau mép cắt ─────────────────────────────────────
const BongChuG: FC = ({b, th}) => {
  const lines = chiaDong(String(b.data.text || '').toUpperCase(), 14).map(l => l.map(x => x.w).join(' '));
  let px = 104;
  for (const l of lines) px = Math.min(px, vua(l, th.font, 700));
  px = Math.floor(px);
  const tw = Math.ceil(Math.max(...lines.map(l => rong(l, th.font, px)), 100));
  const W = Math.min(900, tw + 130), H = Math.ceil(lines.length * px * LH + 56), TAIL = 80, rd = Math.min(70, H / 2);
  const top = bandTop(b, th, H + TAIL + 30);
  const x0 = 14, y0 = 8, x1 = x0 + W, y1 = y0 + H, tx = x0 + W * 0.22;
  const d = `M${x0 + rd},${y0} H${x1 - rd} Q${x1},${y0} ${x1},${y0 + rd} V${y1 - rd} Q${x1},${y1} ${x1 - rd},${y1} H${tx + 70} L${tx - 18},${y1 + TAIL} L${tx + 8},${y1} H${x0 + rd} Q${x0},${y1} ${x0},${y1 - rd} V${y0 + rd} Q${x0},${y0} ${x0 + rd},${y0} Z`;
  const r = useTl(b, (tl, q, len) => {
    tl.fromTo(q('.bub'), {scale: 0.9, y: 24, opacity: 0, transformOrigin: '22% 100%'}, {scale: 1, y: 0, opacity: 1, duration: 0.8, ease: 'expo.out'}, 0);
    const xong = maskIn(tl, q, {che: 'dong', t0: 0.2, dur: 0.8});
    const ra = raSau(xong, len);
    if (ra !== null) tl.to(q('.bub'), {scale: 0.96, opacity: 0, duration: 0.35, ease: 'power3.in', transformOrigin: '22% 100%'}, ra);
  });
  return <Khung top={top} r={r}>
    <div style={{position: 'relative', width: W + 28, height: H + TAIL + 16}}>
      <div className="bub" style={{position: 'absolute', left: 0, top: 0, width: W + 28, height: H + TAIL + 16, filter: SHADOW}}>
        <svg width={W + 28} height={H + TAIL + 16} style={{position: 'absolute', left: 0, top: 0, overflow: 'visible'}}>
          <path d={d} transform="translate(10 12)" fill="#000"/>
          <path d={d} fill={th.accent} stroke="#000" strokeWidth={13} strokeLinejoin="round"/>
          <path d={`M${x0 + 34},${y0 + 24} Q${x0 + 40},${y0 + 14} ${x0 + 90},${y0 + 14}`} fill="none" stroke="#fff" strokeOpacity={0.75} strokeWidth={9} strokeLinecap="round"/>
        </svg>
        <div style={{position: 'absolute', left: x0, top: y0, width: W, height: H, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center'}}>
          {lines.map((l, k) => <div key={k} style={{whiteSpace: 'nowrap', fontFamily: th.font, fontSize: px, lineHeight: LH, color: th.text}}>
            <Mk l={k} i={k} ist={STROKE(Math.round(px * 0.12))}>{l}</Mk>
          </div>)}
        </div>
      </div>
    </div>
  </Khung>;
};

// ── CẢNH BÁO: băng sọc quét vào + biển đóng dấu rung ───────────────────────────────────────
const CanhBaoG: FC = ({b, th}) => {
  const tieu = String(b.data.tieu_de || 'LƯU Ý').toUpperCase();
  const lines = chiaDong(String(b.data.text || '').toUpperCase(), 22).map(l => l.map(x => x.w).join(' '));
  let px = 68;
  for (const l of lines) px = Math.min(px, vua(l, th.font, 800));
  px = Math.floor(px);
  const tp = Math.floor(Math.min(46, vua(tieu, th.font, 560)));
  const hPlate = tp * LH + lines.length * px * LH + 40;
  const cao = hPlate + 2 * 64;
  const top = bandTop(b, th, cao, 240);
  const stripes = 'repeating-linear-gradient(-45deg, #FFD400 0 30px, #111 30px 60px)';
  const tape = (cls: string, rot: number): React.CSSProperties => ({width: 1300, height: 58, marginLeft: -170, background: stripes, borderTop: '6px solid #111', borderBottom: '6px solid #111',
    transform: `rotate(${rot}deg)`, boxShadow: '0 10px 22px rgba(0,0,0,0.45)', backgroundPosition: '0px 0px', position: 'relative'});
  const r = useTl(b, (tl, q, len) => {
    tl.from(q('.t1'), {x: -1500, duration: 0.8, ease: 'expo.out'}, 0)
      .from(q('.t2'), {x: 1500, duration: 0.8, ease: 'expo.out'}, 0.08)
      .from(q('.plate'), {scaleY: 0, duration: 0.6, ease: 'expo.out', transformOrigin: '50% 50%'}, 0.25)
      .fromTo(q('.tri'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.5, ease: 'power2.inOut'}, 0.5)
      .from(q('.tri-f'), {opacity: 0, duration: 0.25}, 0.9)
      .to(q('.t1'), {backgroundPosition: '240px 0px', duration: len, ease: 'none'}, 0)               // băng sọc chạy đều (chuyển động nền)
      .to(q('.t2'), {backgroundPosition: '-240px 0px', duration: len, ease: 'none'}, 0);
    const xong = maskIn(tl, q, {che: 'dong', t0: 0.45, dur: 0.8});
    const ra = raSau(xong, len);
    if (ra !== null) {
      maskOut(tl, q, ra);
      tl.to(q('.t1'), {x: 1500, duration: 0.4, ease: 'power3.in'}, ra)
        .to(q('.t2'), {x: -1500, duration: 0.4, ease: 'power3.in'}, ra)
        .to(q('.plate'), {scaleY: 0, duration: 0.3, ease: 'power3.in'}, ra + 0.05);
    }
  });
  return <Khung top={top} r={r}>
    <div className="cum" style={{display: 'flex', flexDirection: 'column', alignItems: 'center', width: 960}}>
      <div className="t1" style={{...tape('t1', -2.4), marginBottom: -20, zIndex: 2}}/>
      <div className="plate" style={{position: 'relative', background: '#111', border: '6px solid #FFD400', borderRadius: 14, padding: '14px 34px', display: 'flex', flexDirection: 'column',
        alignItems: 'center', minWidth: 640, boxShadow: '0 14px 30px rgba(0,0,0,0.5)'}}>
        <div style={{display: 'flex', alignItems: 'center', gap: 16, fontFamily: th.font, fontSize: tp, lineHeight: LH, color: '#FFD400', whiteSpace: 'nowrap'}}>
          <svg width={tp * 1.1} height={tp} viewBox="0 0 44 40" style={{overflow: 'visible'}}>
            <path className="tri-f" d="M22,5 L40,35 H4 Z" fill="#FFD400"/>
            <path className="tri" d="M22,5 L40,35 H4 Z" fill="none" stroke="#FFD400" strokeWidth={4} strokeLinejoin="round" strokeLinecap="round"/>
            <path className="tri-f" d="M22,14 V25 M22,29 V31" stroke="#111" strokeWidth={4} strokeLinecap="round"/>
          </svg><Mk l={0}>{tieu}</Mk></div>
        {lines.map((l, k) => <div key={k} style={{fontFamily: th.font, fontSize: px, lineHeight: LH, color: '#fff', whiteSpace: 'nowrap'}}><Mk l={k + 1} i={k + 1}>{l}</Mk></div>)}
      </div>
      <div className="t2" style={{...tape('t2', 1.8), marginTop: -20, zIndex: 2}}/>
    </div>
  </Khung>;
};

// ── DẢI CHẠY: ruy băng uốn sóng, chữ chạy theo đường ─────────────────────────────────────
const DaiChayG: FC = ({b, th}) => {
  const unit = `${String(b.data.text || '').toUpperCase()}   ★   `;
  const top = clamp(Number((b as any).top ?? 230), 200, 1300);
  const fs = 68, fs2 = 34, L = 1500, v1 = 520, v2 = 380;
  const len = (b.f1 - b.f0) / 30;                                   // chỉ để tính độ dài chuỗi lặp; timeline vẫn lấy len thật từ useTl
  const u1 = Math.max(80, rong(unit, th.font, fs, '400')), u2 = Math.max(80, rong('★   ', th.font, fs2, '400'));
  const lenMax = Math.max(len, 1) + 1;
  const t1 = unit.repeat(Math.ceil((L + v1 * lenMax + 200) / u1) + 1);
  const t2 = '★   '.repeat(Math.ceil((L + v2 * lenMax + 200) / u2) + 1);
  const P1 = 'M-80,110 C200,20 420,200 700,110 S980,50 1160,120';
  const P2 = 'M-80,232 C220,292 460,172 720,242 S1000,272 1160,216';
  const r = useTl(b, (tl, q, ln) => {
    tl.fromTo(q('.rb2'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.8, ease: 'expo.out'}, 0.12)
      .fromTo(q('.rb1'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: 0.9, ease: 'expo.out'}, 0)
      .from(q('.tt'), {opacity: 0, duration: 0.5, ease: 'power3.out'}, 0.25)
      .fromTo(q('.o1'), {attr: {startOffset: 0}}, {attr: {startOffset: -v1 * ln}, duration: ln, ease: 'none'}, 0)              // chữ chạy đều theo đường: chủ ý của dải chạy
      .fromTo(q('.o2'), {attr: {startOffset: -v2 * ln}}, {attr: {startOffset: 0}, duration: ln, ease: 'none'}, 0);
    const ra = raSau(0.9, ln, 0.4);
    if (ra !== null) {
      tl.to(q('.rb1, .rb2'), {drawSVG: '100% 100%', duration: 0.4, ease: 'power3.in'}, ra)
        .to(q('.tt'), {opacity: 0, duration: 0.3, ease: 'power3.in'}, ra);
    }
  });
  return <div ref={r} style={{position: 'absolute', top, left: 0, width: 1080, height: 320}}>
    <svg width={1080} height={320} viewBox="0 0 1080 320" style={{position: 'absolute', left: 0, top: 0, overflow: 'visible', filter: SHADOW}}>
      <defs><path id={`p1-${b.f0}`} d={P1}/><path id={`p2-${b.f0}`} d={P2}/></defs>
      <path className="rb2" d={P2} fill="none" stroke="#000" strokeWidth={64} strokeLinecap="butt"/>
      <path className="rb2" d={P2} fill="none" stroke="#111" strokeWidth={52} strokeLinecap="butt"/>
      <path className="rb1" d={P1} fill="none" stroke="#000" strokeWidth={132} strokeLinecap="butt"/>
      <path className="rb1" d={P1} fill="none" stroke={th.accent} strokeWidth={116} strokeLinecap="butt"/>
      <text className="tt" fontFamily={th.font} fontSize={fs2} fill="#fff" dy={fs2 * 0.35}><textPath className="o2" href={`#p2-${b.f0}`} startOffset={0}>{t2}</textPath></text>
      <text className="tt" fontFamily={th.font} fontSize={fs} fill="#111" dy={fs * 0.35}><textPath className="o1" href={`#p1-${b.f0}`} startOffset={0}>{t1}</textPath></text>
    </svg>
  </div>;
};

export const GSAP_CHU: Record<string, React.FC<{b: Block; th: Theme}>> = {
  chu_so: ChuSoG, chu_gach: ChuGachG, chu_nghieng: ChuNghiengG, da_quang: DaQuangG, bong_chu: BongChuG, canh_bao: CanhBaoG, dai_chay: DaiChayG,
};
