"""Khâu dựng: phương án dựng (JSON) + giọng có mốc từ → MP4 9:16.
Mọi lựa chọn phong cách nằm trong MENU; AI chọn tổ hợp khác nhau cho từng video."""
import random, re, subprocess
import bo_cuc as BC
import gu as _gu
import tim_mat
from pathlib import Path

import sys as _s0; from pathlib import Path as _P0
_s0.path.insert(0, str(_P0(__file__).resolve().parents[1] / "engine"))
from duong_dan import CODE, DATA as HUB, cfg as cfg_hub, cfg_tho
CFG = cfg_hub()
W, H, FPS = CFG["video"]["w"], CFG["video"]["h"], CFG["video"]["fps"]

# ---------------------------------------------------------------- MENU
MENU = {
    "chuyen_canh": ["cat", "fade", "slideleft", "slideup", "zoomin", "smoothleft", "smoothup", "hon_hop"],
    "chuyen_dong": ["zoom_vao", "zoom_ra", "lia_trai", "lia_phai", "dung", "hon_hop"],
    "mau": {
        "tu_nhien": "eq=contrast=1.03:saturation=1.05",
        "tuoi": "eq=contrast=1.06:saturation=1.22:brightness=0.01",
        "am": "eq=contrast=1.05:saturation=1.12,colorbalance=rs=0.04:gs=0.01:bs=-0.04:rm=0.03:bm=-0.03",
        "tuong_phan": "curves=preset=medium_contrast,eq=saturation=1.12",
        "mat": "eq=contrast=1.04:saturation=1.08,colorbalance=bs=0.03:bm=0.02",
    },
    "nhip": ["vua", "nhanh"],
}


def _ffmpeg(cmd):
    """Chạy FFmpeg; hỏng thì lỗi mang theo vài dòng cuối FFmpeg báo (trước đây chỉ còn mã thoát, không biết vì sao)."""
    r = subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True, encoding="utf-8", errors="replace")
    if r.returncode:
        raise RuntimeError(f"FFmpeg lỗi {r.returncode}: " + " | ".join(r.stderr.strip().splitlines()[-3:])[-400:])


def pick(menu_key, value):
    opts = MENU[menu_key]
    keys = list(opts) if isinstance(opts, dict) else opts
    return value if value in keys else random.choice(keys)


# ---------------------------------------------------------------- câu & thời gian
def split_sentences(text_no_tag):
    parts = re.split(r"(?<=[.!?])\s+", text_no_tag.strip())
    return [p for p in parts if p.strip()]


def sentence_times(text, words):
    """Ghép từ có mốc thời gian vào từng câu theo số từ (lệch số từ → dóng theo nội dung từ)."""
    plain = re.sub(r"\[[^\]]*\]", "", text)
    sents = split_sentences(plain)
    from phu_de import chia_tu, _tu_dem       # đếm từ như giọng; lệch số từ → dóng theo từ, không trôi câu sau
    out = []
    for s, (a, b) in zip(sents, chia_tu([_tu_dem(s) for s in sents], words)):
        ws = words[a:b]
        if ws:
            out.append({"text": s, "s": ws[0]["s"], "e": ws[-1]["e"], "words": ws})
    return out


# ---------------------------------------------------------------- video
def motion_filter(kind, dur, rng):
    if kind == "hon_hop":
        kind = rng.choice(["zoom_vao", "zoom_ra", "lia_trai", "lia_phai", "dung"])
    z = 0.07
    if kind == "zoom_vao":
        sc = f"scale=w='trunc({W}*(1.04+{z}*t/{dur:.3f})/2)*2':h=-2:eval=frame"
    elif kind == "zoom_ra":
        sc = f"scale=w='trunc({W}*(1.04+{z}*(1-t/{dur:.3f}))/2)*2':h=-2:eval=frame"
    else:
        sc = f"scale={int(W*1.10)//2*2}:-2"
    if kind == "lia_trai":
        cr = f"crop={W}:{H}:x='(iw-{W})*(1-t/{dur:.3f})':y='(ih-{H})/2'"
    elif kind == "lia_phai":
        cr = f"crop={W}:{H}:x='(iw-{W})*t/{dur:.3f}':y='(ih-{H})/2'"
    else:
        cr = f"crop={W}:{H}:x='(iw-{W})/2':y='(ih-{H})/2'"
    return kind, f"{sc},{cr}"


def _khung_xam(path, t, vf, rong, cao):
    """Một khung ở giây t → bytes xám (0–255, full range) đã thu nhỏ rong×cao; b'' nếu không đọc được."""
    r = subprocess.run(["ffmpeg", "-v", "error", "-ss", f"{max(t, 0):.3f}", "-i", str(path), "-frames:v", "1", "-vf",
                        f"{vf}scale={rong}:{cao}:in_range=tv:out_range=pc,format=gray", "-f", "rawvideo", "-"], capture_output=True)
    return r.stdout if len(r.stdout) == rong * cao else b""


def _zoomin_xau(clip, d):
    """zoomin phóng VÀO GIỮA đoạn ra: giữa khung trắng (chai trắng) hay đen thì ra khung trắng/đen ngay sát điểm cắt (review (e))."""
    b = _khung_xam(clip, d - 0.25, "crop=iw*0.5:ih*0.5,", 16, 28)
    return bool(b) and (sum(b) / len(b) >= 200 or sum(b) / len(b) <= 28)


def kiem_chop(path, cuts=None, quanh=0.3, fps=30):
    """Kiểm rẻ khung nháy/ma sát các điểm cắt: lấy mọi khung trong ±quanh s quanh mỗi điểm cắt (cuts = giây; None → tự dò bằng đổi cảnh),
    cờ khi (a) độ sáng TB > 235 (trắng) hoặc < 12 (đen), hoặc (b) khung khác hẳn CẢ khung trước LẪN sau trong khi 2 khung kia giống nhau (nháy 1 khung).
    Trả [{"t": giây, "loai": "trang"|"den"|"nhay", "sang": độ sáng TB}] (rỗng = sạch). Không gọi AI; 1 lần giải mã video thu nhỏ."""
    rong, cao = 36, 64
    r = subprocess.run(["ffmpeg", "-v", "error", "-i", str(path), "-vf", f"fps={fps},scale={rong}:{cao}:in_range=tv:out_range=pc,format=gray",
                        "-f", "rawvideo", "-"], capture_output=True)
    n_px = rong * cao
    kh = [r.stdout[k * n_px:(k + 1) * n_px] for k in range(len(r.stdout) // n_px)]
    if len(kh) < 3:
        return []
    mean = [sum(f) / n_px for f in kh]
    mad = lambda a, b: sum(abs(x - y) for x, y in zip(kh[a], kh[b])) / n_px
    if cuts is None:                                   # tự dò điểm cắt: khung đổi mạnh so với khung trước, hoặc khung "nhảy" (ngoại lệ)
        cuts = [k / fps for k in range(1, len(kh)) if mad(k - 1, k) > 40]
    ra, da = [], set()
    for c in cuts:
        for k in range(max(0, int((c - quanh) * fps)), min(len(kh), int((c + quanh) * fps) + 1)):
            if k in da:
                continue
            loai = "trang" if mean[k] > 235 else "den" if mean[k] < 12 else None
            if not loai and 0 < k < len(kh) - 1:
                a, b, ab = mad(k, k - 1), mad(k, k + 1), mad(k - 1, k + 1)
                if a > 45 and b > 45 and ab < 0.5 * min(a, b):
                    loai = "nhay"
            if loai:
                da.add(k); ra.append({"t": round(k / fps, 2), "loai": loai, "sang": round(mean[k], 1)})
    return ra


def render(plan, voice, shots, kho, out_path, music=None):
    rng = random.Random(plan.get("seed", 0))
    st = plan["phong_cach"]
    vmin = plan.get("vmin") or CFG["video"]["thoi_luong_min"]   # độ dài đích theo sản phẩm (ekip ghi vào plan)
    total = round(max(voice["dur"] + 0.6, vmin + 0.3), 2)
    segs = [dict(x) for x in plan["edl_segs"]]   # bảng dựng của AI đạo diễn
    trans = pick("chuyen_canh", st.get("chuyen_canh"))
    mot = pick("chuyen_dong", st.get("chuyen_dong"))
    grade = MENU["mau"][pick("mau", st.get("mau"))] + ",eq=brightness=0.0"
    if "curves" in grade:
        grade = "eq=contrast=1.10:saturation=1.15:brightness=0.01"  # tránh khung tối
    td = 0.0 if trans == "cat" else 0.28
    # đoạn ngắn hơn 3× thời gian chuyển → cắt thẳng (xfade đè lên cả đoạn gây nháy); tds[i] = chuyển cảnh giữa đoạn i và i+1
    tds = [0.0 if (td == 0 or segs[i]["dur"] < 3 * td or segs[i + 1]["dur"] < 3 * td) else td for i in range(len(segs) - 1)]
    # 23/11 (kiểu kol-vip2 Kid duyệt): chuyển cảnh chỉ ở chỗ ĐỔI Ý (câu mới bắt đầu sát nhát cắt); giữa một ý thì cắt thẳng
    try:
        dau_cau = [s["s"] for s in sentence_times(voice["text"], voice["words"])[1:]]
    except Exception:
        dau_cau = None
    if dau_cau is not None:
        moc = [sum(sg["dur"] for sg in segs[:i + 1]) for i in range(len(segs) - 1)]
        tds = [x if any(abs(c - t) < 0.35 for t in dau_cau) else 0.0 for x, c in zip(tds, moc)]
    cmd = ["ffmpeg", "-v", "error", "-y"]
    # chống reup: gán bố cục cho từng đoạn (toàn màn / ô trên trời / khung mờ / chia đôi / lưới 4)
    ghi_bc = []
    layouts = BC.chon_bo_cuc(segs, rng, st.get("nhip", "vua")) if not plan.get("khong_bo_cuc") else ["day"] * len(segs)
    layouts = [sg.get("bo_cuc") or L for sg, L in zip(segs, layouts)]
    used_phu = {(sg["shot"]["file"], int(sg["shot"]["tu"])) for sg in segs} | \
               {(p["file"], int(p["tu"])) for sg in segs for p in sg.get("phu_shots") or []}      # cả ô phụ đạo diễn chọn: máy bù không lấy lại clip gốc đó
    if not plan.get("khong_bo_cuc"):       # trần/sàn bố cục áp lên mọi lựa chọn (đạo diễn hay máy) — xem bo_cuc.ep_bo_cuc
        layouts, ghi_bc = BC.ep_bo_cuc(segs, layouts, rng, lambda sg, n: [p["shot"] for p in BC.chon_phu(sg, n, shots, rng, used_phu)],
                                       khung=(plan.get("phong_cach") or {}).get("khung_dung"), kho_canh=shots, used=used_phu)
    # ghi_bc: ghi chú những gì máy đã đổi/sửa ở bố cục và lý do (cho nhật ký của bên gọi)
    vien = (st.get("vien") or "white")           # MỘT kiểu viền cho cả video, lấy từ phương án (không ngẫu nhiên mỗi đoạn)
    fc, used_motion, nin, pops, acc0, clips, chuyen_doi, lat_all = [], [], 0, [], 0.0, [], [], []
    seg_dir = Path(out_path).parent / f"_{Path(out_path).stem}_doan"; seg_dir.mkdir(parents=True, exist_ok=True)
    for i, sg in enumerate(segs):
        # dựng TỪNG đoạn ra file riêng (ít luồng giải mã cùng lúc → không hết RAM), rồi mới nối + chuyển cảnh
        extra = tds[i] if i < len(segs) - 1 else 0
        d = sg["dur"] + extra
        L = layouts[i]; opt = BC.tuy_chon(rng, sg["shot"], vien)
        nhan_ = (sg["shot"].get("soat") or {}).get("nhan")
        khoa_nhan = sg["shot"].get("nhan_can_hop") and not nhan_       # kho kiểu 3: có chai SP mà chưa định vị nhãn → không phóng nửa sau
        if L == "day" and not khoa_nhan and (sg.get("doi_khung") or sg["dur"] > BC.DAI_DAY):    # khung toàn màn nguyên gốc > DAI_DAY s → đổi khung giữa đoạn (không đổi kiểu)
            BC.dat_doi_khung(opt, nhan_)
        scmd, k = ["ffmpeg", "-v", "error", "-y"], 0
        sh_ = sg["shot"]; con = float(sh_.get("den", sh_["tu"] + sh_["dai"])) - float(sg["src_start"])   # phần cảnh còn được dùng
        if 0.3 < con < (d + 0.05 if sh_.get("kieu") == 3 else d - 0.1):   # kiểu 3: mép cảnh sát đoạn cấm → không đọc lố dù chỉ 0,1 s
            # không đọc lố sang đoạn đã loại (lỗi rà soát #16): quay chậm ≤ 1,6 lần, thiếu nữa thì giữ khung cuối
            opt["cham"] = round(max(1.0, min(1.6, d / con)), 3); doc = con
        else:
            doc = d + 0.05
            v = float(opt.get("toc_do") or 1.0)      # cảnh còn dài hơn cần → đổi tốc độ 0,92–1,08 (khác nhịp với đoạn cùng cảnh ở video khác)
            if sg.get("tua_nhanh") and L in BC.DON_O:  # aff đứng 1 mình (bo_cuc._aff_don): tua nhanh chống reup
                v = float(sg["tua_nhanh"])
            if v != 1.0 and con >= d * v + 0.1:
                opt["cham"] = round(1 / v, 3); doc = d * v + 0.05
        scmd += ["-threads", "2", "-ss", str(sg["src_start"]), "-t", f"{doc:.3f}", "-i", str(Path(kho) / sg["shot"]["file"])]
        main_idx = k; k += 1
        phu = [{"shot": ps, "src_start": round(min(max(ps["tu"], (ps["dep"][0] + ps["dep"][1]) / 2 - d / 2), max(ps["tu"], ps["den"] - d)), 2)}
               for ps in sg.get("phu_shots", [])][:BC.so_phu_toi_da(L)]
        if len(phu) < BC.SO_PHU[L]:
            phu += BC.chon_phu(sg, BC.SO_PHU[L] - len(phu), shots, rng, used_phu)
        phu_idx = []
        for ph in phu:
            t_phu = d + 0.05
            if ph["shot"].get("kieu") == 3:   # kho kiểu 3: mép đoạn sát cảnh cấm (giá bật lên…) → không đọc lố quá cuối đoạn; overlay giữ khung cuối
                t_phu = max(0.3, min(t_phu, float(ph["shot"]["den"]) - float(ph["src_start"])))
            scmd += ["-threads", "2", "-ss", str(ph["src_start"]), "-t", f"{t_phu:.3f}", "-i", str(Path(kho) / ph["shot"]["file"])]
            phu_idx.append(k); k += 1
        mask_idx = []
        for (mw, mh) in BC.mask_sizes(L, opt):
            scmd += ["-loop", "1", "-framerate", str(FPS), "-t", f"{d + 0.05:.3f}", "-i", str(BC.mask(mw, mh))]
            mask_idx.append(k); k += 1
        kind, mf = motion_filter(mot, d, rng)
        if kind == "dung" and L in BC.NEN_RO and d > 1.8:     # toàn màn mà đứng yên >1,8 s → trôi/zoom chậm (chống "khung tĩnh kéo quá lâu")
            kind, mf = motion_filter(rng.choice(["zoom_vao", "lia_trai", "lia_phai"]), d, rng)
        used_motion.append(kind)
        def _co_mat(sh, t0, dai):       # ô hẹp có người → dò tâm mặt để canh ô (bản sao: cùng cảnh ở đoạn khác có mặt chỗ khác)
            if L not in BC.HOP_MO or not BC.la_nguoi(sh):
                return sh
            return dict(sh, _mat=tim_mat.tam_mat(Path(kho) / sh["file"], t0, dai, sh.get("crop")))
        lines, times = BC.loc(i, L, d, main_idx, phu_idx, mask_idx, grade, mf, opt, _co_mat(sg["shot"], sg["src_start"], doc),
                              [_co_mat(ph["shot"], ph["src_start"], d) for ph in phu],
                              an_tu=(tds[i - 1] + 0.05) if i > 0 and tds[i - 1] else 0.0)
        clip = seg_dir / f"d{i:02d}.mp4"
        scmd += ["-filter_threads", "2", "-filter_complex", ";".join(lines), "-map", f"[v{i}]", "-t", f"{d:.3f}", "-an",
                 "-c:v", "libx264", "-preset", "veryfast", "-crf", "16", "-pix_fmt", "yuv420p", "-threads", "4", str(clip)]
        _ffmpeg(scmd)
        cmd += ["-threads", "1", "-i", str(clip)]   # nối nhiều đoạn: 1 luồng giải mã/đoạn để không hết RAM
        clips.append(clip)
        dpad = d + (0.1 if extra else 0)             # chuyển cảnh: đoạn kéo dài thêm ~3 khung (khung cuối nhân bản) để xfade luôn có hình tới hết offset+duration
        fc.append(f"[{nin}:v]setpts=PTS-STARTPTS,setsar=1,fps={FPS},tpad=stop_mode=clone:stop_duration=1,trim=duration={dpad:.3f},setpts=PTS-STARTPTS[v{i}]")
        nin += 1
        pops += [round(acc0 + t, 2) for t in times]
        if L == "lat_trang":     # mốc lật từng lát (giây trên đường thời gian video) — KHÔNG gộp vào pops để sfx tự chọn tiếng lật trang
            lat = [round(acc0 + t, 2) for t in BC.lat_trang_chia(d, 1 + len(phu))[2]]
            lat_all += lat; sg["lat"] = lat
        sg["bo_cuc"] = L; sg["phu"] = [ph["shot"]["file"][:12] for ph in phu]; sg["opt"] = opt; sg["t0"] = acc0
        acc0 += sg["dur"]
    cmd += ["-i", voice["audio"]]
    vi_audio = nin
    if music:
        cmd += ["-ss", str(music["start"]), "-i", music["file"]]
    if len(segs) == 1:
        fc.append("[v0]null[vc]")
    elif not any(tds):
        fc.append("".join(f"[v{i}]" for i in range(len(segs))) + f"concat=n={len(segs)}:v=1:a=0[vc]")
    else:
        prev, acc = "v0", segs[0]["dur"]
        for i in range(1, len(segs)):
            t = trans if trans != "hon_hop" else rng.choice(["fade", "slideleft", "slideup", "zoomin", "smoothleft"])
            outl = "vc" if i == len(segs) - 1 else f"x{i}"
            if not tds[i - 1]:
                fc.append(f"[{prev}][v{i}]concat=n=2:v=1:a=0,settb=1/{FPS},fps={FPS}[{outl}]")
            else:
                if t == "zoomin" and _zoomin_xau(clips[i - 1], segs[i - 1]["dur"] + tds[i - 1]):
                    t = "fade"; chuyen_doi.append(i)          # zoomin phóng vào giữa cảnh trắng/đen → khung trắng/đen sát điểm cắt
                off = round(acc * FPS) / FPS               # offset trùng lưới khung hình (khỏi lệch nửa khung)
                fc.append(f"[{prev}][v{i}]xfade=transition={t}:duration={tds[i - 1]}:offset={off:.4f}[{outl}]")
            prev, acc = outl, acc + segs[i]["dur"]
    fc.append(f"[vc]tpad=stop_mode=clone:stop_duration=3,trim=duration={total}[vout]")   # chỉ dựng nền; chữ do Remotion làm rồi ghép sau
    tach = bool(music) and bool(plan.get("khong_chu"))      # dựng nền cho Remotion: ghi thêm 2 file âm riêng (giọng, nhạc)
    if music:
        mdb = _gu.hien_tai().nhac.thap_hon_giong_db          # gói ghi null → mức của máy
        mdb = CFG["nhac"]["thap_hon_giong_db"] if mdb is None else mdb
        fc.append(f"[{vi_audio+1}:a]atrim=0:{total},asetpts=PTS-STARTPTS,loudnorm=I=-14:TP=-2,volume=-{mdb}dB,"
                  f"afade=t=in:d=0.5,afade=t=out:st={total-1.2:.2f}:d=1.2[m]")
        fc.append(f"[{vi_audio}:a]apad=whole_dur={total},asplit={3 if tach else 2}[v][key]{'[vg]' if tach else ''}")
        fc.append(f"[m][key]sidechaincompress=threshold=0.03:ratio=4:attack=20:release=300{',asplit=2[md][mg]' if tach else '[md]'}")
        fc.append("[v][md]amix=inputs=2:duration=first:normalize=0,alimiter=limit=0.89[aout]")
    else:
        fc.append(f"[{vi_audio}:a]apad=whole_dur={total}[aout]")
    enc = ["-preset", "veryfast", "-crf", "17"]
    cmd += ["-filter_threads", "2", "-filter_complex", ";".join(fc), "-map", "[vout]", "-map", "[aout]", "-t", str(total), "-threads", "4",
            "-c:v", "libx264", *enc, "-pix_fmt", "yuv420p",
            "-c:a", "aac", "-b:a", "192k", "-movflags", "+faststart", str(out_path)]
    if tach:   # 23/11 Kid "tiếng bị nhạc nền đè": để riêng giọng + nhạc → sfx.tron_am cho nhạc né cả tiếng hiệu ứng
        for nhan, ten in (("[vg]", ".giong.wav"), ("[mg]", ".nhac.wav")):
            cmd += ["-map", nhan, "-t", str(total), "-c:a", "pcm_s16le", str(Path(out_path).with_name(Path(out_path).stem + ten))]
    _ffmpeg(cmd)
    frames = int(subprocess.run(["ffprobe", "-v", "error", "-select_streams", "v:0", "-count_packets", "-show_entries",
                                 "stream=nb_read_packets", "-of", "csv=p=0", str(out_path)], capture_output=True, text=True).stdout.strip() or 0)
    if frames < (total - 0.2) * FPS:
        raise RuntimeError(f"hình ngắn hơn tiếng: {frames / FPS:.1f}s / {total}s")
    import shutil; shutil.rmtree(seg_dir, ignore_errors=True)
    cuts, acc = [], 0.0
    for s_ in segs[:-1]:
        acc += s_["dur"]; cuts.append(round(acc, 2))
    return {"thoi_luong": total, "chuyen_canh": trans, "chuyen_dong": mot, "mau": st.get("mau"), "cuts": cuts, "pops": pops,
            "bo_cuc": [s["bo_cuc"] for s in segs], "td": td, "tds": tds, "doi_zoomin": chuyen_doi, "ghi_bo_cuc": ghi_bc, "lat_trang": lat_all, "vien": vien,
            "doan": [{"t0": s["t0"], "t1": s["t0"] + s["dur"], "bo_cuc": s["bo_cuc"], "opt": s.get("opt"),
                      "nhan": BC.nhan_hieu_dung(s["bo_cuc"], s.get("opt"), (s["shot"].get("soat") or {}).get("nhan")), "lat": s.get("lat"), "chu_lon": bool(s.get("can_chu_lon"))} for s in segs],
            "canh": [f"{s['shot']['file'][:24]}@{s['src_start']}+{s['dur']:.1f}" for s in segs]}
