// Phụ đề karaoke v3: MỘT dòng theo cụm ý (Claude ngắt), chữ nhỏ là lớp phụ, đặt thấp, karaoke đúng từng chữ.
import React from 'react';
import {spring, useCurrentFrame, useVideoConfig} from 'remotion';
import {useHu} from './thamSo';

export type CapWord = {w: string; f0: number; f1: number; emph?: boolean};
export type CapLine = {text: string; f0: number; f1: number; words: CapWord[]; nen?: boolean};   // nen: Python đo nền sau chữ sáng/rối → lót dải tối
export type CapStyle = 'to_dan' | 'mo_sang' | 'o_nhay' | 'gach_chay' | 'nhich_len' | 'hop_mo' | 'quet_mau' | 'vien_day';
export type CapCfg = {style: CapStyle; center_y: number; upper: boolean; max_px?: number; co?: number; bat?: boolean};

const FRAME_W = 1080;
// Khung phủ TRỌN bề ngang (left 0) rồi căn giữa → chữ luôn nằm giữa x=540. (Trước đây left 60 + width 860 làm tâm lệch về x=490.)
// bề rộng tối đa của chữ (phu_de.rong_max): chữ cỡ CỐ ĐỊNH, quá rộng thì xuống dòng (Python đã chia ngắn)

export const Caption: React.FC<{lines: CapLine[]; cfg: CapCfg; font: string; accent: string; text: string}> = ({lines, cfg, font, accent, text}) => {
  const f = useCurrentFrame();
  const {fps} = useVideoConfig();
  const P = useHu('phu_de', {rong_max: 860, lh: 1.18, tre_vao_f: 3, giu_cuoi_f: 14, damping: 18, stiffness: 200, bay_y: 16, do_nhanh: 1.4, co_mac: 44, vien: 10, vien_day: 14, bong: '0 4px 14px rgba(0,0,0,0.45)',
    hop_nen: 'rgba(0,0,0,0.58)', hop_bo: 18, hop_pad: '8px 22px', nen_nen: 'rgba(0,0,0,0.5)', nen_bo: 16, nen_pad: '6px 20px', mo_sang_do: 0.45, pop_damping: 12, pop_stiffness: 240,
    nhan_thuong: 1.05, nhan_manh: 1.12, o_bo: 0.22, o_pad: 0.18, o_to_dau: 0.9, o_to_them: 0.1, nhich_len: 0.12, gach_day: 0.12});
  if (cfg.bat === false) return null;
  const idx = lines.findIndex((l, i) => f >= l.f0 - P.tre_vao_f && f < (lines[i + 1] ? lines[i + 1].f0 - P.tre_vao_f : l.f1 + P.giu_cuoi_f));
  if (idx < 0) return null;
  const ln = lines[idx];
  const px = cfg.co ?? cfg.max_px ?? P.co_mac;
  const enter = spring({frame: f - (ln.f0 - P.tre_vao_f), fps, config: {damping: P.damping, stiffness: P.stiffness}});
  const st = cfg.style;
  const stroke = st === 'vien_day' ? P.vien_day : P.vien;
  const baseText: React.CSSProperties = st === 'hop_mo' ? {} : {WebkitTextStroke: `${stroke}px #000`, paintOrder: 'stroke fill'};
  const active = [...ln.words].reverse().find(w => f >= w.f0);
  return <div style={{position: 'absolute', left: 0, width: FRAME_W, top: cfg.center_y, display: 'flex', justifyContent: 'center',
    transform: `translateY(calc(-50% + ${(1 - enter) * P.bay_y}px))`, opacity: Math.min(1, enter * P.do_nhanh)}}>
    <div style={{maxWidth: P.rong_max, textAlign: 'center', fontFamily: font, fontWeight: 900, fontSize: px, lineHeight: P.lh, color: text,
      whiteSpace: 'normal',
      ...(st === 'hop_mo' ? {background: P.hop_nen, borderRadius: P.hop_bo, padding: P.hop_pad}
        : ln.nen ? {background: P.nen_nen, borderRadius: P.nen_bo, padding: P.nen_pad} : {}),
      textShadow: st === 'hop_mo' ? 'none' : P.bong}}>
      {ln.words.map((w, j) => {
        const word = cfg.upper ? w.w.toUpperCase() : w.w;
        const on = active === w;
        const done = f >= w.f1 || (active ? ln.words.indexOf(active) > j : false);
        const p = Math.min(1, Math.max(0, (f - w.f0) / Math.max(1, w.f1 - w.f0)));
        const pop = on ? spring({frame: f - w.f0, fps, config: {damping: P.pop_damping, stiffness: P.pop_stiffness}}) : 0;
        let s: React.CSSProperties = {display: 'inline-block', ...baseText};
        const hot = w.emph ? P.nhan_manh : P.nhan_thuong;
        switch (st) {
          case 'to_dan': s = {...s, color: on || done ? accent : text}; break;
          case 'mo_sang': s = {...s, opacity: on || done ? 1 : P.mo_sang_do, color: on ? accent : text}; break;
          case 'o_nhay': if (on) s = {...s, background: accent, color: '#111', WebkitTextStroke: '0px', borderRadius: px * P.o_bo,
            padding: `0 ${px * P.o_pad}px`, transform: `scale(${P.o_to_dau + P.o_to_them * pop})`}; break;
          case 'gach_chay': s = {...s, color: on ? accent : text, backgroundImage: on ? `linear-gradient(${accent},${accent})` : 'none',
            backgroundRepeat: 'no-repeat', backgroundPosition: '0 100%', backgroundSize: `${p * 100}% ${px * P.gach_day}px`, paddingBottom: px * P.gach_day}; break;
          case 'nhich_len': s = {...s, color: on ? accent : text, transform: `translateY(${-px * P.nhich_len * pop}px) scale(${1 + (hot - 1) * pop})`}; break;
          case 'hop_mo': s = {...s, color: on ? accent : text, transform: `scale(${1 + (hot - 1) * pop})`}; break;
          case 'quet_mau': s = on ? {...s, backgroundImage: `linear-gradient(90deg, ${accent} ${p * 100}%, ${text} ${p * 100}%)`,
            WebkitBackgroundClip: 'text', backgroundClip: 'text', WebkitTextFillColor: 'transparent'} : {...s, color: done ? accent : text}; break;
          case 'vien_day': s = {...s, color: on ? accent : text, transform: `scale(${1 + (hot - 1) * pop})`}; break;
        }
        return <React.Fragment key={j}><span style={s}>{word}</span>{j < ln.words.length - 1 ? ' ' : ''}</React.Fragment>;
      })}
    </div>
  </div>;
};
