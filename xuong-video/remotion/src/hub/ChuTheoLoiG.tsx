// KHUNG "CHỮ THEO LỜI" — bản GSAP, viết lại theo BẢNG TRA HIỆU ỨNG (mục 2d, 01/12).
// GIỮ của máy (vì có lý do): nhịp từng chữ theo lời, kiểu hiện (mode — tiếng SFX bám theo nó), màu theo đoạn, chỗ đặt né mặt (y), mặt chữ (look).
// GSAP dựng phần hình, mỗi mode quy về một mã trong bảng; cả khối cùng một ngôn ngữ chuyển động (vào expo.out/power4.out, ra power3.in, đứng yên ≥ 0,8 giây):
//   fade  → mat_na_dong: dòng chữ trồi sau mép cắt (expo.out)        slam → dap: phóng to đập vào (power4.in) + khung rung tắt dần 9 khung (CustomWiggle) + một vòng sóng
//   dau   → dong_dau: con dấu đập xuống + nén lại (CustomBounce), viền dấu vẽ nét (DrawSVG), mực bắn ra (expo.out)
//   type  → go_chu: TextPlugin gõ chữ THẬT + con trỏ (không giải mã)   quet → nhoe_net: nhòe sang nét + khoảng cách chữ thu hẹp + MỘT vệt sáng
//   glitch→ giữ (chỉ nhịp vấn đề): tách màu đỏ/lam co lại + chớp ngắn, chữ vẫn là chữ thật     nay, roi → mat_na_tu: từng từ trồi sau mép cắt
// Chữ dẫn: mỗi từ trồi sau mép cắt đúng lúc đọc. Đuôi (duoi) cũng trồi sau mép cắt. Cả khối trôi nhẹ như máy quay (đều); ra: mờ + nhoè nhẹ power3.in 0,3 giây.
// Ngẫu nhiên chỉ lấy từ random() của Remotion theo hạt cố định → các tab dựng song song ra cùng hình.
import gsap from 'gsap';
import React, {useLayoutEffect, useRef} from 'react';
import {AbsoluteFill, random, useCurrentFrame, useVideoConfig} from 'remotion';
import {Mk, maskIn, raSau} from './ChuGsap';                          // đăng ký plugin GSAP + ease 'rungDap', 'dauNenS'
import {Kim} from './ChuLon';
import {BONG, GioNeon, LH, Loi, LoiKhoi, RONG, matChu, tachMat, useHookHu, useKhoiHu, useMat, vua} from './ChuTheoLoi';
import {useHu} from './thamSo';

const clamp = (v: number, a: number, c: number) => Math.max(a, Math.min(c, v));

const useTlF = (f0: number, f1: number, build: (tl: gsap.core.Timeline, q: (s: string) => Element[], len: number) => void) => {
  const root = useRef<HTMLDivElement>(null);
  const tl = useRef<gsap.core.Timeline | null>(null);
  const f = useCurrentFrame();
  const {fps} = useVideoConfig();
  const len = (f1 - f0) / fps;
  useLayoutEffect(() => {
    if (!root.current) return;
    const ctx = gsap.context(() => {
      const t = gsap.timeline({paused: true});
      build(t, gsap.utils.selector(root), len);
      tl.current = t;
    }, root);
    return () => {ctx.revert(); tl.current = null;};
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [f0, f1, len]);
  useLayoutEffect(() => {tl.current?.seek(Math.max(0, (f - f0) / fps), false);});
  return root;
};

export const KhoiG: React.FC<{b: LoiKhoi; danMau: string}> = ({b, danMau}) => {
  const {fps} = useVideoConfig();
  const K = useKhoiHu();
  const M = useMat();
  const P = useHu('gsap_loi_khoi', {troi: 1.035, dan_s: 0.5, fade_s: 0.8, tu_s: 0.7, moi_tu_s: 0.08, slam_to: 1.7, dau_to: 1.8, go_moi_ky_tu_s: 0.055, quet_s: 0.8, gach_s: 0.3, duoi_s: 0.6, ra_s: 0.3});
  const px = vua(b.key, b.font, '900', b.co);
  const pd = Math.max(K.dan_min, Math.round(px * K.dan_ti_le));
  const danTxt = b.dan.map(d => d.w).join(' ');
  const pdan = danTxt ? vua(danTxt, 'BVP Bold', '700', pd) : 0;
  const hDan = pdan ? pdan * 1.25 : 0;
  const top = b.y - hDan - px * LH / 2;
  const key = b.key.normalize('NFC');
  const tu = key.split(' ').filter(Boolean);
  const kieu = b.mode === 'fade' ? 'dong' : b.mode === 'nay' || b.mode === 'roi' ? 'tu' : null;   // chế độ mặt nạ (null = kiểu khác)
  const base: React.CSSProperties = {fontFamily: b.font, fontWeight: 900, fontSize: px, lineHeight: LH, whiteSpace: 'nowrap', ...matChu(b, px, 99, M)};
  const {khung, mat} = tachMat(base);
  const R = (k: string | number) => random(`ctl-${b.f0}-${k}`);

  const r = useTlF(b.f0, b.f1, (tl, q, len) => {
    const tk = Math.max(0, (b.kf - b.f0) / fps);
    const con = Math.max(0.25, len - tk - 0.2);                   // thời gian từ chính còn lại trước khi khối hết
    // cả khối trôi nhẹ (máy quay đẩy vào, đều)
    tl.fromTo(q('.ct'), {scale: 1}, {scale: P.troi, duration: len, ease: 'none'}, 0);
    // chữ dẫn: từng từ trồi sau mép cắt đúng lúc đọc
    q('.d .mi').forEach((el, i) => tl.fromTo(el, {yPercent: 150}, {yPercent: 0, duration: P.dan_s, ease: 'expo.out'}, Math.max(0, (b.dan[i].f - b.f0) / fps)));
    tl.set(q('.tc'), {opacity: 1}, tk);
    let xong = tk + 0.5;                                          // lúc chữ chính vào xong
    if (kieu) {                                                   // fade → mat_na_dong (dòng) ; nay, roi → mat_na_tu (từ)
      xong = maskIn(tl, q, {t0: tk, che: kieu, dur: kieu === 'dong' ? P.fade_s : P.tu_s, each: P.moi_tu_s, sel: '.tw .mi', box: '.none'});
    } else if (b.mode === 'slam') {                               // dap
      tl.fromTo(q('.tw'), {scale: P.slam_to, transformOrigin: '50% 55%'}, {scale: 1, duration: 0.22, ease: 'power4.in'}, tk)
        .fromTo(q('.tw'), {opacity: 0}, {opacity: 1, duration: 0.08, ease: 'none'}, tk)
        .to(q('.tw2'), {x: px * 0.035, y: px * 0.025, duration: 0.3, ease: 'rungDap'}, tk + 0.22)       // rung tắt dần ~9 khung
        .fromTo(q('.vong'), {attr: {r: 30}, strokeWidth: 30, opacity: 0.85}, {attr: {r: 520}, strokeWidth: 0, opacity: 0, duration: 0.6, ease: 'expo.out'}, tk + 0.22);
      xong = tk + 0.52;
    } else if (b.mode === 'dau') {                                // dong_dau
      tl.fromTo(q('.tw'), {scale: P.dau_to, rotation: -10, opacity: 0}, {scale: 1, rotation: -3, opacity: 1, duration: 0.16, ease: 'power4.in'}, tk)
        .fromTo(q('.tw'), {scaleY: 1}, {scaleY: 0.94, duration: 0.4, ease: 'dauNenS'}, tk + 0.16)           // nén lại (CustomBounce): lún rồi nhả
        .fromTo(q('.vd'), {drawSVG: '50% 50%'}, {drawSVG: '0% 100%', duration: 0.3, ease: 'power3.out'}, tk + 0.14);
      q('.muc').forEach((el, i) => {
        const g = R('ma' + i) * Math.PI * 2, d = px * (0.8 + R('mv' + i) * 0.9);
        tl.fromTo(el, {x: 0, y: 0, opacity: 1, scale: 1}, {x: Math.cos(g) * d, y: Math.sin(g) * d * 0.7, opacity: 0, scale: 0.4, duration: 0.6, ease: 'expo.out'}, tk + 0.16);
      });
      xong = tk + 0.5;
    } else if (b.mode === 'type') {                               // go_chu: TextPlugin gõ chữ thật, nhịp người (trọng số theo random() cố định)
      const m = Array.from(key).length;
      const d = clamp(m * P.go_moi_ky_tu_s, 0.35, Math.max(0.35, con * 0.45));
      const w = Array.from({length: m}, (_, i) => 0.7 + R('t' + i) * 0.7 + (key[i] === ' ' ? 0.6 : 0));
      const sum = w.reduce((s, v) => s + v, 0);
      let acc = 0;
      const rel = w.map(v => {const t = acc / sum; acc += v; return t;});
      const nhip = (p: number) => {if (p <= 0) return 0; if (p >= 1) return 1; let c = 0; for (const x of rel) if (p >= x) c++; return c / m;};
      tl.to(q('.tx'), {text: {value: key, delimiter: ''}, duration: d, ease: nhip}, tk)
        .set(q('.cur'), {opacity: 1}, tk)
        .fromTo(q('.cur'), {opacity: 1}, {opacity: 0, duration: 0.5, ease: 'steps(1)', repeat: Math.ceil(con / 0.5), yoyo: true}, tk + d);
      xong = tk + d;
    } else if (b.mode === 'glitch') {                             // giữ: chỉ nhịp vấn đề. Tách màu co lại + chớp ngắn; chữ là chữ thật.
      for (let k = 0; k < 4; k++) tl.set(q('.tw'), {x: (R('gx' + k) - 0.5) * 36, opacity: k % 2 ? 1 : 0.45}, tk + k * 0.04);
      tl.set(q('.tw'), {x: 0, opacity: 1}, tk + 0.16)
        .fromTo(q('.tx0'), {textShadow: `14px 0 rgba(255,40,60,0.9), -14px 0 rgba(40,220,255,0.9), ${BONG}`},
          {textShadow: `0px 0 rgba(255,40,60,0), 0px 0 rgba(40,220,255,0), ${BONG}`, duration: 0.4, ease: 'power2.out'}, tk);
      xong = tk + 0.4;
    } else {                                                      // quet → nhoe_net + một vệt sáng
      tl.fromTo(q('.tw'), {opacity: 0, filter: 'blur(14px)', letterSpacing: '0.14em'}, {opacity: 1, filter: 'blur(0px)', letterSpacing: '0em', duration: P.quet_s, ease: 'expo.out'}, tk)
        .fromTo(q('.vet'), {xPercent: -160, opacity: 1}, {xPercent: 260, opacity: 0.2, duration: 0.6, ease: 'power2.inOut'}, tk + 0.35);
      xong = tk + P.quet_s;
    }
    if (b.deco === 'under') tl.fromTo(q('.gach'), {drawSVG: '0% 0%'}, {drawSVG: '0% 100%', duration: P.gach_s, ease: 'power2.out'}, xong + 0.05);   // ve_tay: sau khi chữ đã yên
    // (deco 'shake' của máy: không còn lắc — lắc chỉ dành cho thẻ giá/quà)
    if (b.duoi) tl.fromTo(q('.duoi .mi'), {yPercent: 150}, {yPercent: 0, duration: P.duoi_s, ease: 'expo.out'}, tk + 0.15);
    // ra: mờ + nhoè nhẹ, đúng khung cuối; không đủ chỗ cho 0,8 giây đứng yên thì cắt thẳng
    const ra = raSau(xong, len, P.ra_s);
    if (ra !== null) tl.to(q('.ct'), {opacity: 0, filter: 'blur(6px)', yPercent: -4, duration: P.ra_s, ease: 'power3.in'}, ra);
  });

  const MUC = 9;
  const ist = kieu ? mat : undefined;
  return <div ref={r} style={{position: 'absolute', left: (1080 - RONG) / 2 - 40, width: RONG + 80, top}}>
    <div className="ct" style={{display: 'flex', flexDirection: 'column', alignItems: 'center', transform: b.nghieng ? `rotate(${b.nghieng}deg)` : undefined}}>
      <div style={{position: 'absolute', left: -60, right: -60, top: -50, bottom: -60, zIndex: -1,
        background: 'radial-gradient(ellipse at center, rgba(0,0,0,0.34) 0%, rgba(0,0,0,0.18) 45%, rgba(0,0,0,0) 72%)'}}/>
      {pdan > 0 && <div style={{fontFamily: 'BVP Bold', fontWeight: 700, fontSize: pdan, lineHeight: 1.25, color: danMau, textShadow: BONG, whiteSpace: 'nowrap',
        marginBottom: px * 0.03}}>
        {b.dan.map((d, i) => <span key={i} className="d" style={{display: 'inline-block', marginRight: i < b.dan.length - 1 ? K.dan_gian : 0}}>
          <Mk l={0} i={i} ist={d.m ? {color: d.m} : undefined}>{d.w}</Mk></span>)}
      </div>}
      <div className="tw2" style={{position: 'relative', display: 'flex', alignItems: 'center', gap: px * K.gian_icon}}>
        {b.icon === 'gio' && <div className="tc" style={{opacity: 0}}><GioNeon mau={b.mau} f={b.kf} px={px}/></div>}
        <div className="tc" style={{position: 'relative', opacity: 0}}>
          <svg style={{position: 'absolute', left: '50%', top: '50%', width: 1, height: 1, overflow: 'visible', pointerEvents: 'none'}}>
            {b.mode === 'slam' && <circle className="vong" r={30} fill="none" stroke={b.mau}/>}
            {b.mode === 'dau' && Array.from({length: MUC}, (_, i) => <circle key={i} className="muc" r={6 + R('mr' + i) * 10} fill={b.mau}/>)}
          </svg>
          <div className="tw" style={{...khung, position: 'relative', overflow: b.mode === 'quet' ? 'visible' : undefined}}>
            {b.mode === 'dau' && <svg style={{position: 'absolute', inset: `-${px * 0.08}px -${px * 0.2}px`, width: `calc(100% + ${px * 0.4}px)`, height: `calc(100% + ${px * 0.16}px)`,
              overflow: 'visible'}}><rect className="vd" x={0} y={0} width="100%" height="100%" rx={px * 0.14} fill="none" stroke={b.mau}
              strokeWidth={Math.max(6, px * 0.06)}/></svg>}
            {b.mode === 'type'
              ? <span style={{position: 'relative', display: 'inline-block'}}>
                <span style={{...mat, visibility: 'hidden', whiteSpace: 'pre'}}>{key}</span>              {/* giữ chỗ: chữ gõ không làm khối xê dịch */}
                <span style={{position: 'absolute', left: 0, top: 0, whiteSpace: 'pre'}}>
                  <span className="tx" style={{...mat}}/><span className="cur" style={{display: 'inline-block', width: px * 0.08, height: px * 0.85, marginLeft: px * 0.06,
                    background: b.mau, verticalAlign: '-0.08em', opacity: 0}}/>
                </span></span>
              : kieu === 'dong' ? <Mk l={0} i={0} ist={ist}>{key}</Mk>
                : kieu === 'tu' ? tu.map((w, i) => <React.Fragment key={i}><Mk l={0} i={i} ist={ist}>{w}</Mk>{i < tu.length - 1 ? ' ' : ''}</React.Fragment>)
                  : <span className="tx0" style={{...mat, display: 'inline-block'}}>{key}</span>}
            {b.mode === 'quet' && <div style={{position: 'absolute', inset: 0, overflow: 'hidden', pointerEvents: 'none'}}>
              <div className="vet" style={{position: 'absolute', top: '-20%', bottom: '-20%', width: '22%', transform: 'skewX(-20deg)', opacity: 0,
                background: 'linear-gradient(90deg, rgba(255,255,255,0) 0%, rgba(255,255,255,0.85) 50%, rgba(255,255,255,0) 100%)'}}/></div>}
          </div>
          {b.deco === 'under' && <svg viewBox="0 0 400 30" preserveAspectRatio="none" style={{position: 'absolute', left: '4%', bottom: -6, width: '92%', height: 26, overflow: 'visible'}}>
            <path className="gach" d="M4 18 C 90 8, 200 26, 396 10" fill="none" stroke={K.gach_mau} strokeWidth={11} strokeLinecap="round"
              style={{filter: 'drop-shadow(0 2px 3px rgba(0,0,0,0.6))'}}/></svg>}
        </div>
      </div>
      {b.duoi && <div className="duoi" style={{fontFamily: 'BVP Bold', fontWeight: 700, fontSize: Math.round(px * K.duoi_ti_le), lineHeight: 1.25, minHeight: Math.round(px * K.duoi_ti_le) * 1.25,
        color: danMau, textShadow: BONG, whiteSpace: 'nowrap'}}><Mk l={0} i={0}>{b.duoi}</Mk></div>}
    </div>
  </div>;
};

// Chữ khổng lồ vàng kim ở hook — `mat_na_tu`: từng từ trồi sau mép cắt (không còn xoay 3D từng ký tự); kiểu máy chọn: flash giữ lóe trắng, flicker/drop cùng một chuyển động.
// Giữ chỗ chừa dấu của Kim (chấm dưới của "Ọ"): padding/margin quanh Kim + mép cắt chừa đầu 0,38em, chân 0,3em.
export const ChuKhongLoG: React.FC<{h: NonNullable<Loi['hook']>}> = ({h}) => {
  const f = useCurrentFrame();
  const K = useHookHu();
  const P = useHu('gsap_loi_hook', {moi_tu_s: 0.09, vao_s: 0.8, loe: 0.85, troi: 1.05, ra_s: 0.3});
  const px = vua(h.text, 'Anton', '400', K.co_max, K.rong);
  const tu = h.text.normalize('NFC').split(' ').filter(Boolean);
  const r = useTlF(h.f0, h.f1, (tl, q, len) => {
    const xong = maskIn(tl, q, {che: 'tu', each: P.moi_tu_s, dur: P.vao_s, sel: '.mi', box: '.none'});
    if (h.kieu === 'flash') tl.fromTo(q('.loe'), {opacity: 0}, {opacity: P.loe, duration: 0.07, ease: 'none'}, 0.05).to(q('.loe'), {opacity: 0, duration: 0.25, ease: 'power2.out'}, 0.12);
    tl.fromTo(q('.cum'), {scale: 1}, {scale: P.troi, duration: len, ease: 'none'}, 0);
    const ra = raSau(xong, len, P.ra_s);
    if (ra !== null) tl.to(q('.cum'), {opacity: 0, filter: 'blur(8px)', duration: P.ra_s, ease: 'power3.in'}, ra);
  });
  return <AbsoluteFill ref={r} style={{visibility: f < h.f0 || f >= h.f1 ? 'hidden' : 'visible'}}>   {/* luôn gắn để dòng thời gian dựng được ngay */}
    <AbsoluteFill className="loe" style={{background: '#fff', opacity: 0}}/>
    <div className="cum" style={{position: 'absolute', top: h.top ?? K.top, left: 0, width: 1080, display: 'flex', justifyContent: 'center',
      fontFamily: 'Anton', fontSize: px, lineHeight: 1.12, filter: 'drop-shadow(0 14px 24px rgba(0,0,0,0.55))'}}>
      <div style={{whiteSpace: 'nowrap', textAlign: 'center'}}>
        {tu.map((w, i) => <React.Fragment key={i}><Mk l={0} i={i} bot={0.3}>
          <Kim vien={Math.round(px * K.vien)} style={{padding: '0.12em 0 0.2em', margin: '-0.12em 0 -0.2em'}}>{w}</Kim></Mk>{i < tu.length - 1 ? ' ' : ''}</React.Fragment>)}
      </div>
    </div>
  </AbsoluteFill>;
};
