"""Renderização do corte vertical 9:16 (MP4) e da thumb."""
from __future__ import annotations

import os
import subprocess
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageEnhance, ImageFilter, ImageFont

from . import config

W, H, FPS = config.OUT_W, config.OUT_H, config.OUT_FPS

_face = None


def _face_detector():
    global _face
    if _face is None:
        _face = cv2.CascadeClassifier(cv2.data.haarcascades + "haarcascade_frontalface_default.xml")
    return _face


def sample_frames(path: Path, start: float, end: float, n: int = 12):
    cap = cv2.VideoCapture(str(path))
    frames = []
    for t in np.linspace(start + 0.3, max(start + 0.4, end - 0.5), n):
        cap.set(cv2.CAP_PROP_POS_MSEC, t * 1000)
        ok, fr = cap.read()
        if ok:
            frames.append((float(t), fr))
    cap.release()
    return frames


def detect_faces(frame):
    h, w = frame.shape[:2]
    scale = 640 / w if w > 640 else 1.0
    small = cv2.resize(frame, (int(w * scale), int(h * scale))) if scale != 1 else frame
    gray = cv2.equalizeHist(cv2.cvtColor(small, cv2.COLOR_BGR2GRAY))
    faces = _face_detector().detectMultiScale(gray, 1.1, 6, minSize=(int(40 * scale) or 24,) * 2)
    return [tuple(int(v / scale) for v in f) for f in faces]


def track_layout(src: Path, start: float, end: float, layout: str, src_w: int, src_h: int):
    """Analisa o trecho a 4 quadros/s e decide o enquadramento.

    - 'rosto': corte 9:16 que acompanha o rosto em cena. A cada troca de câmera (comum em
      podcast/mesacast) o enquadramento pula para o rosto da nova cena.
    - 'desfoque': vídeo inteiro no centro + fundo desfocado (planos abertos com várias pessoas,
      jogos, tela compartilhada).
    """
    if src_h >= src_w:
        return {"mode": "vertical"}
    if layout == "desfoque":
        return {"mode": "desfoque"}
    sw = 480
    sh = int(round(src_h * sw / src_w / 2)) * 2
    proc = subprocess.run(
        ["ffmpeg", "-v", "error", "-ss", f"{start:.3f}", "-t", f"{end - start:.3f}", "-i", str(src),
         "-vf", f"fps=4,scale={sw}:{sh}", "-f", "rawvideo", "-pix_fmt", "bgr24", "-"],
        capture_output=True)
    fsize = sw * sh * 3
    n = len(proc.stdout) // fsize
    if n == 0:
        return {"mode": "desfoque"}
    frames = np.frombuffer(proc.stdout[: n * fsize], dtype=np.uint8).reshape(n, sh, sw, 3)
    det = _face_detector()
    crop_frac = (src_h * 9 / 16) / src_w
    samples, prev_small = [], None
    for i in range(n):
        gray = cv2.cvtColor(frames[i], cv2.COLOR_BGR2GRAY)
        small = cv2.resize(gray, (64, 36)).astype(np.float32)
        cut = prev_small is not None and float(np.abs(small - prev_small).mean()) > 28
        prev_small = small
        faces = det.detectMultiScale(cv2.equalizeHist(gray), 1.1, 6, minSize=(22, 22))
        faces = [f for f in faces if f[2] >= sw * 0.04]
        cx, wide = None, False
        if len(faces):
            big = max(faces, key=lambda f: f[2] * f[3])
            cx = (big[0] + big[2] / 2) / sw
            xs = [(f[0] + f[2] / 2) / sw for f in faces if f[2] >= big[2] * 0.6]
            wide = len(xs) >= 2 and (max(xs) - min(xs)) > crop_frac * 0.9
        samples.append({"t": i / 4, "cut": cut, "cx": cx, "wide": wide})

    face_ratio = sum(s["cx"] is not None for s in samples) / n
    wide_ratio = sum(s["wide"] for s in samples) / n
    if layout != "rosto" and (face_ratio < 0.4 or wide_ratio > 0.5):
        return {"mode": "desfoque"}

    # agrupa por cena (entre cortes de câmera) e usa a mediana da posição do rosto
    scenes, cur = [], [samples[0]]
    for s in samples[1:]:
        if s["cut"]:
            scenes.append(cur)
            cur = [s]
        else:
            cur.append(s)
    scenes.append(cur)
    segs, last_cx = [], 0.5
    for sc in scenes:
        xs = [s["cx"] for s in sc if s["cx"] is not None]
        cx = float(np.median(xs)) if xs else last_cx
        # pessoa andando numa cena longa: divide em pedaços de 4 s
        if xs and len(sc) > 32 and (max(xs) - min(xs)) > crop_frac * 0.5:
            for k in range(0, len(sc), 16):
                part = sc[k:k + 16]
                pxs = [s["cx"] for s in part if s["cx"] is not None]
                pcx = float(np.median(pxs)) if pxs else cx
                segs.append([part[0]["t"], part[-1]["t"] + 0.25, pcx])
        else:
            segs.append([sc[0]["t"], sc[-1]["t"] + 0.25, cx])
        last_cx = segs[-1][2]
    # junta cenas vizinhas com enquadramento quase igual e remove cenas curtíssimas
    merged = []
    for sgm in segs:
        if merged and (abs(sgm[2] - merged[-1][2]) < 0.04 or sgm[1] - sgm[0] < 0.6):
            merged[-1][1] = sgm[1]
        else:
            merged.append(sgm)
    for sgm in merged:
        sgm[2] *= src_w
    return {"mode": "rosto", "segments": merged[:150]}


def cx_at(plan, t_rel):
    segs = plan.get("segments") or [[0, 1e9, plan.get("cx", 0)]]
    for a, b, cx in segs:
        if t_rel < b:
            return cx
    return segs[-1][2]


def _crop_x(cx, cw, src_w):
    return int(min(max(cx - cw / 2, 0), src_w - cw))


def _video_filter(plan, src_w, src_h):
    if plan["mode"] == "vertical":
        return (f"scale={W}:{H}:force_original_aspect_ratio=decrease,"
                f"pad={W}:{H}:(ow-iw)/2:(oh-ih)/2:black,setsar=1")
    if plan["mode"] == "rosto":
        cw = int(src_h * 9 / 16) // 2 * 2
        segs = plan["segments"]
        expr = str(_crop_x(segs[-1][2], cw, src_w))
        for a, b, cx in reversed(segs[:-1]):
            expr = f"if(lt(t,{b:.2f}),{_crop_x(cx, cw, src_w)},{expr})"
        return f"crop={cw}:{src_h}:'{expr}':0,scale={W}:{H},setsar=1"
    # desfoque: fundo borrado + vídeo inteiro no centro, levemente ampliado
    fg_w = int(W * 1.18) // 2 * 2
    return (
        f"split=2[bg][fg];"
        f"[bg]scale={W}:{H}:force_original_aspect_ratio=increase,crop={W}:{H},"
        f"boxblur=25:3,eq=brightness=-0.12:saturation=1.2[bgb];"
        f"[fg]scale={fg_w}:-2,crop={W}:ih[fgc];"
        f"[bgb][fgc]overlay=(W-w)/2:(H-h)/2-60,setsar=1"
    )


# ------------------------------------------------------------ legendas ---

def _ass_time(t):
    t = max(0, t)
    return f"{int(t//3600)}:{int(t%3600//60):02d}:{t%60:05.2f}"


def _ass_escape(s):
    return s.replace("\\", "").replace("{", "(").replace("}", ")")


def build_ass(words, clip_start, clip_end, hook_text, out_path: Path, subtitles=True,
              hook_overlay=True, caption_y=1380):
    head = f"""[Script Info]
ScriptType: v4.00+
PlayResX: {W}
PlayResY: {H}
WrapStyle: 0
ScaledBorderAndShadow: yes

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Cap,{config.FONT_CAPTION_NAME},92,&H00FFFFFF,&H00FFFFFF,&H00000000,&H64000000,0,0,0,0,100,100,0,0,1,7,3,5,60,60,0,1
Style: Hook,{config.FONT_TITLE_NAME},96,&H00FFFFFF,&H00FFFFFF,&H00000000,&H00000000,0,0,0,0,100,100,1,0,3,18,0,8,70,70,230,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
"""
    lines = []
    dur = clip_end - clip_start
    if hook_overlay and hook_text:
        txt = _ass_escape(hook_text.upper())
        lines.append(f"Dialogue: 1,{_ass_time(0)},{_ass_time(min(3.5, dur))},Hook,,0,0,0,,"
                     f"{{\\fad(150,250)}}{txt}")
    if subtitles:
        ws = [w for w in words if w["end"] > clip_start and w["start"] < clip_end]
        groups, cur = [], []
        for w in ws:
            cur.append(w)
            chars = sum(len(x["text"]) for x in cur)
            if len(cur) >= 3 or chars > 16 or w["text"][-1:] in ".!?,":
                groups.append(cur)
                cur = []
        if cur:
            groups.append(cur)
        yellow = "&H0000E5FF&"
        for gi, g in enumerate(groups):
            g_end = groups[gi + 1][0]["start"] if gi + 1 < len(groups) else g[-1]["end"] + 0.3
            g_end = min(g_end, g[-1]["end"] + 0.6)
            for wi, w in enumerate(g):
                s = w["start"] - clip_start
                e = (g[wi + 1]["start"] if wi + 1 < len(g) else g_end) - clip_start
                if e <= s:
                    continue
                parts = []
                for j, x in enumerate(g):
                    t = _ass_escape(x["text"].upper())
                    parts.append(f"{{\\c{yellow}}}{t}{{\\c&H00FFFFFF&}}" if j == wi else t)
                pop = "{\\fscx108\\fscy108\\t(0,90,\\fscx100\\fscy100)}" if wi == 0 else ""
                lines.append(
                    f"Dialogue: 0,{_ass_time(s)},{_ass_time(e)},Cap,,0,0,0,,"
                    f"{{\\pos({W//2},{caption_y})}}{pop}{' '.join(parts)}")
    out_path.write_text(head + "\n".join(lines) + "\n", encoding="utf-8")
    return out_path


def _filter_path(p: str) -> str:
    """Escapa caminho para uso dentro de filtros do ffmpeg (Windows/Linux/Mac)."""
    p = p.replace("\\", "/")
    return p.replace(":", "\\:").replace("'", "\\'")


def render_clip(src: Path, start: float, end: float, plan: dict, src_w: int, src_h: int,
                ass_path: Path | None, out_path: Path):
    vf = _video_filter(plan, src_w, src_h)
    if ass_path is not None:
        fonts = _filter_path(str(config.FONTS_DIR))
        vf += f",ass={_filter_path(ass_path.name)}:fontsdir={fonts}"
    vf = f"[0:v]{vf},fps={FPS},format=yuv420p[v]"
    cmd = [
        "ffmpeg", "-y", "-v", "error", "-ss", f"{start:.3f}", "-i", str(src),
        "-t", f"{end - start:.3f}", "-filter_complex", vf, "-map", "[v]", "-map", "0:a:0?",
        "-c:v", "libx264", "-preset", "medium", "-crf", "19", "-profile:v", "high",
        "-c:a", "aac", "-b:a", "160k", "-ar", "44100", "-ac", "2",
        "-af", "loudnorm=I=-14:TP=-1.5:LRA=11",
        "-movflags", "+faststart", str(out_path.name),
    ]
    r = subprocess.run(cmd, cwd=str(out_path.parent), capture_output=True, text=True)
    if r.returncode != 0:
        raise RuntimeError("ffmpeg falhou: " + r.stderr[-800:])
    return out_path


# --------------------------------------------------------------- thumb ---

def _frame_quality(fr):
    gray = cv2.cvtColor(fr, cv2.COLOR_BGR2GRAY)
    sharp = cv2.Laplacian(gray, cv2.CV_64F).var()
    bright = gray.mean()
    faces = detect_faces(fr)
    face_area = max((f[2] * f[3] for f in faces), default=0) / (fr.shape[0] * fr.shape[1])
    # olhos/expressão: rostos grandes e nítidos vendem mais
    score = np.log1p(sharp) + 6 * min(face_area, 0.12) * 10 + (1 if faces else 0)
    score -= abs(bright - 125) / 60
    return score


def pick_best_frame(frames):
    return max(frames, key=lambda tf: _frame_quality(tf[1]))  # (t, frame)


def _vertical_bg(img: Image.Image, plan, src_w, src_h, t_rel=0.0) -> Image.Image:
    if plan["mode"] == "rosto":
        cw = int(src_h * 9 / 16)
        x = _crop_x(cx_at(plan, t_rel), cw, src_w)
        return img.crop((x, 0, x + cw, src_h)).resize((W, H), Image.LANCZOS)
    if plan["mode"] == "vertical":
        return img.resize((W, H), Image.LANCZOS)
    bg = img.copy()
    scale = max(W / bg.width, H / bg.height)
    bg = bg.resize((int(bg.width * scale) + 1, int(bg.height * scale) + 1), Image.LANCZOS)
    bg = bg.crop(((bg.width - W) // 2, (bg.height - H) // 2, (bg.width - W) // 2 + W,
                  (bg.height - H) // 2 + H)).filter(ImageFilter.GaussianBlur(30))
    bg = ImageEnhance.Brightness(bg).enhance(0.75)
    fw = int(W * 1.18)
    fg = img.resize((fw, int(img.height * fw / img.width)), Image.LANCZOS)
    fg = fg.crop(((fw - W) // 2, 0, (fw - W) // 2 + W, fg.height))
    bg.paste(fg, (0, (H - fg.height) // 2 - 60))
    return bg


def _wrap(draw, text, font, max_w):
    words, lines, cur = text.split(), [], ""
    for w in words:
        t = (cur + " " + w).strip()
        if draw.textlength(t, font=font) <= max_w or not cur:
            cur = t
        else:
            lines.append(cur)
            cur = w
    if cur:
        lines.append(cur)
    return lines


def make_thumb(frame_bgr, plan, src_w, src_h, text, highlight, out_path: Path, t_rel=0.0,
               accent=(255, 229, 0)):
    img = Image.fromarray(cv2.cvtColor(frame_bgr, cv2.COLOR_BGR2RGB))
    if (img.width, img.height) != (src_w, src_h):
        img = img.resize((src_w, src_h))
    img = _vertical_bg(img, plan, src_w, src_h, t_rel)
    img = ImageEnhance.Contrast(img).enhance(1.12)
    img = ImageEnhance.Color(img).enhance(1.18)
    img = ImageEnhance.Sharpness(img).enhance(1.3)

    # gradiente escuro em cima e embaixo para o texto saltar
    grad = Image.new("L", (1, H))
    for y in range(H):
        top = max(0, 1 - y / (H * 0.42))
        bot = max(0, (y - H * 0.55) / (H * 0.45))
        grad.putpixel((0, y), int(255 * min(0.82, max(top, bot) * 0.9)))
    shade = Image.new("RGB", (W, H), (0, 0, 0))
    img = Image.composite(shade, img, grad.resize((W, H)))

    draw = ImageDraw.Draw(img)
    text = " ".join(text.upper().split())
    hl = (highlight or "").upper().strip()
    size = 190
    while size > 80:
        font = ImageFont.truetype(str(config.FONT_TITLE), size)
        lines = _wrap(draw, text, font, W - 120)
        if len(lines) <= 3:
            break
        size -= 10
    line_h = int(size * 1.08)
    total_h = line_h * len(lines)
    y = int(H * 0.60) - total_h // 2 if total_h < H * 0.35 else H - total_h - 260
    stroke = max(8, size // 14)
    for line in lines:
        lw = draw.textlength(line, font=font)
        x = (W - lw) / 2
        for word in line.split(" "):
            clean = "".join(ch for ch in word if ch.isalnum())
            is_hl = hl and clean == "".join(ch for ch in hl if ch.isalnum())
            color = accent if is_hl else (255, 255, 255)
            # sombra
            draw.text((x + 8, y + 10), word, font=font, fill=(0, 0, 0))
            draw.text((x, y), word, font=font, fill=color, stroke_width=stroke, stroke_fill=(0, 0, 0))
            x += draw.textlength(word + " ", font=font)
        y += line_h

    out_path.parent.mkdir(parents=True, exist_ok=True)
    img.save(out_path, "JPEG", quality=93, optimize=True)
    return out_path
