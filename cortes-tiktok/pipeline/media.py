"""Download (yt-dlp), extração de áudio e transcrição."""
from __future__ import annotations

import glob
import json
import os
import re
import subprocess
from pathlib import Path

import numpy as np

from . import config


# ---------------------------------------------------------------- yt-dlp ---
def _ydl_base_opts() -> dict:
    opts = {"quiet": True, "no_warnings": True, "noprogress": True, "noplaylist": True,
            # o YouTube exige um runtime JavaScript (deno ou node) para liberar os formatos
            "js_runtimes": {"deno": {}, "node": {}}}
    if config.YTDLP_COOKIES_FROM_BROWSER:
        opts["cookiesfrombrowser"] = (config.YTDLP_COOKIES_FROM_BROWSER,)
    if config.YTDLP_COOKIES_FILE:
        opts["cookiefile"] = config.YTDLP_COOKIES_FILE
    return opts


def get_info(url: str) -> dict:
    import yt_dlp

    with yt_dlp.YoutubeDL(_ydl_base_opts()) as ydl:
        info = ydl.extract_info(url, download=False)
    return info


def _hook(progress_cb, label):
    def hook(d):
        if d.get("status") == "downloading" and progress_cb:
            total = d.get("total_bytes") or d.get("total_bytes_estimate") or 0
            done = d.get("downloaded_bytes") or 0
            if total:
                progress_cb(done / total, f"{label}: {done/1e6:.0f}/{total/1e6:.0f} MB")
    return hook


def download_audio(url: str, out_dir: Path, progress_cb=None) -> Path:
    import yt_dlp

    opts = _ydl_base_opts() | {
        "format": "bestaudio[ext=m4a]/bestaudio/best",
        "outtmpl": str(out_dir / "audio.%(ext)s"),
        "progress_hooks": [_hook(progress_cb, "Baixando áudio")],
    }
    with yt_dlp.YoutubeDL(opts) as ydl:
        ydl.download([url])
    files = [f for f in glob.glob(str(out_dir / "audio.*")) if not f.endswith(".part")]
    if not files:
        raise RuntimeError("Não foi possível baixar o áudio do vídeo.")
    return Path(files[0])


VIDEO_FORMAT = (
    "bv*[height<=1080][ext=mp4]+ba[ext=m4a]/bv*[height<=1080]+ba/b[height<=1080]/b"
)


def download_video(url: str, out_dir: Path, progress_cb=None) -> Path:
    import yt_dlp

    opts = _ydl_base_opts() | {
        "format": VIDEO_FORMAT,
        "merge_output_format": "mp4",
        "outtmpl": str(out_dir / "video_completo.%(ext)s"),
        "progress_hooks": [_hook(progress_cb, "Baixando vídeo")],
    }
    with yt_dlp.YoutubeDL(opts) as ydl:
        ydl.download([url])
    files = [f for f in glob.glob(str(out_dir / "video_completo.*")) if not f.endswith(".part")]
    if not files:
        raise RuntimeError("Não foi possível baixar o vídeo.")
    return Path(files[0])


def download_section(url: str, start: float, end: float, out_path: Path) -> Path:
    """Baixa só o trecho [start, end] do vídeo (ideal para lives longas)."""
    import yt_dlp
    from yt_dlp.utils import download_range_func

    stem = out_path.with_suffix("")
    opts = _ydl_base_opts() | {
        "format": VIDEO_FORMAT,
        "merge_output_format": "mp4",
        "outtmpl": str(stem) + ".%(ext)s",
        "download_ranges": download_range_func(None, [(start, end)]),
        "force_keyframes_at_cuts": True,
    }
    with yt_dlp.YoutubeDL(opts) as ydl:
        ydl.download([url])
    files = [f for f in glob.glob(str(stem) + ".*") if not f.endswith(".part")]
    if not files:
        raise RuntimeError("Falha ao baixar o trecho.")
    return Path(files[0])


# ------------------------------------------------------------- ffprobe ---
def probe(path: Path) -> dict:
    out = subprocess.run(
        ["ffprobe", "-v", "error", "-show_entries",
         "format=duration:stream=codec_type,width,height", "-of", "json", str(path)],
        capture_output=True, text=True, check=True,
    ).stdout
    data = json.loads(out)
    info = {"duration": float(data.get("format", {}).get("duration") or 0)}
    for s in data.get("streams", []):
        if s.get("codec_type") == "video" and s.get("width"):
            info["width"], info["height"] = int(s["width"]), int(s["height"])
            break
    return info


def loudness_per_second(path: Path, progress_cb=None, duration: float = 0) -> np.ndarray:
    """Volume (RMS em dB) de cada segundo do áudio, lido em streaming (serve p/ lives de horas)."""
    sr = 8000
    proc = subprocess.Popen(
        ["ffmpeg", "-v", "error", "-i", str(path), "-vn", "-ac", "1", "-ar", str(sr),
         "-f", "s16le", "-"],
        stdout=subprocess.PIPE,
    )
    vals = []
    chunk = sr * 2 * 60  # 60 s por leitura
    while True:
        buf = proc.stdout.read(chunk)
        if not buf:
            break
        a = np.frombuffer(buf[: len(buf) // 2 * 2], dtype=np.int16).astype(np.float32)
        n = len(a) // sr
        if n:
            sec = a[: n * sr].reshape(n, sr)
            rms = np.sqrt((sec ** 2).mean(axis=1)) + 1e-6
            vals.extend(20 * np.log10(rms / 32768.0))
        if progress_cb and duration:
            progress_cb(min(1.0, len(vals) / duration), "Analisando volume do áudio")
    proc.wait()
    return np.array(vals, dtype=np.float32)


# --------------------------------------------------------- transcrição ---
def _clean(t: str) -> str:
    return re.sub(r"\s+", " ", t.replace("\n", " ")).strip()


def youtube_captions(url: str, out_dir: Path, lang: str = "pt") -> list[dict] | None:
    """Tenta baixar as legendas (manuais ou automáticas) do YouTube em json3.
    Retorna lista de palavras [{start, end, text}] ou None."""
    import yt_dlp

    langs = [lang, f"{lang}-BR", f"{lang}-orig", f"{lang}.*"]
    opts = _ydl_base_opts() | {
        "skip_download": True,
        "writesubtitles": True,
        "writeautomaticsub": True,
        "subtitleslangs": langs,
        "subtitlesformat": "json3",
        "outtmpl": str(out_dir / "legenda.%(ext)s"),
    }
    try:
        with yt_dlp.YoutubeDL(opts) as ydl:
            ydl.download([url])
    except Exception:
        return None
    files = sorted(glob.glob(str(out_dir / "legenda*.json3")))
    if not files:
        return None
    with open(files[0], encoding="utf-8") as f:
        data = json.load(f)

    words = []
    for ev in data.get("events", []):
        segs = ev.get("segs")
        if not segs or "tStartMs" not in ev:
            continue
        t0 = ev["tStartMs"] / 1000
        t1 = t0 + ev.get("dDurationMs", 0) / 1000
        timed = [s for s in segs if _clean(s.get("utf8", ""))]
        if not timed:
            continue
        has_offsets = any("tOffsetMs" in s for s in timed)
        if has_offsets:
            starts = [t0 + s.get("tOffsetMs", 0) / 1000 for s in timed]
            for i, s in enumerate(timed):
                end = starts[i + 1] if i + 1 < len(timed) else max(t1, starts[i] + 0.3)
                for w in _clean(s["utf8"]).split(" "):
                    words.append({"start": starts[i], "end": end, "text": w})
        else:  # legenda manual: distribui as palavras igualmente no evento
            toks = _clean(" ".join(s["utf8"] for s in timed)).split(" ")
            step = max(0.05, (t1 - t0) / max(1, len(toks)))
            for i, w in enumerate(toks):
                words.append({"start": t0 + i * step, "end": t0 + (i + 1) * step, "text": w})
    words.sort(key=lambda w: w["start"])
    # corrige sobreposições
    for i in range(len(words) - 1):
        if words[i]["end"] > words[i + 1]["start"]:
            words[i]["end"] = max(words[i]["start"] + 0.05, words[i + 1]["start"])
    return words if len(words) > 20 else None


_whisper_cache: dict = {}


def _whisper_model(model_size, progress_cb=None):
    from faster_whisper import WhisperModel

    if model_size not in _whisper_cache:
        if progress_cb:
            progress_cb(0, f"Carregando modelo Whisper '{model_size}' (1ª vez baixa o modelo)")
        try:
            import torch  # noqa: F401
            device = "cuda" if torch.cuda.is_available() else "cpu"
        except Exception:
            device = "cpu"
        compute = "float16" if device == "cuda" else "int8"
        _whisper_cache[model_size] = WhisperModel(model_size, device=device, compute_type=compute)
    return _whisper_cache[model_size]


def whisper_transcribe(path: Path, model_size: str, lang: str, duration: float,
                       progress_cb=None, start: float = 0.0) -> list[dict]:
    """Transcreve [start, start+duration] do arquivo (duration=0: até o fim).
    O áudio é decodificado pelo ffmpeg em blocos de 10 min: usa pouca memória mesmo
    em lives de muitas horas e não depende da biblioteca PyAV."""
    model = _whisper_model(model_size, progress_cb)
    sr, block = 16000, 600.0
    stop = start + duration if duration else float("inf")
    words, offset = [], start
    while offset < stop:
        length = min(block, stop - offset)
        raw = subprocess.run(
            ["ffmpeg", "-v", "error", "-ss", f"{offset:.3f}", "-t", f"{length:.3f}", "-i", str(path),
             "-vn", "-ac", "1", "-ar", str(sr), "-f", "s16le", "-"],
            capture_output=True, check=True).stdout
        if len(raw) < sr:  # acabou
            break
        audio = np.frombuffer(raw[: len(raw) // 2 * 2], dtype=np.int16).astype(np.float32) / 32768
        segments, _ = model.transcribe(
            audio, language=lang or None, word_timestamps=True, vad_filter=True,
            beam_size=1, condition_on_previous_text=False,
        )
        for seg in segments:
            for w in seg.words or []:
                t = w.word.strip()
                if t:
                    words.append({"start": offset + float(w.start), "end": offset + float(w.end),
                                  "text": t})
            if progress_cb and duration:
                done = offset - start + seg.end
                progress_cb(min(1.0, done / duration),
                            f"Transcrevendo com Whisper ({_fmt(done)} de {_fmt(duration)})")
        if len(raw) < int(length * sr * 2) - sr * 2:  # leu menos que o pedido: fim do arquivo
            break
        offset += block
    return words


def words_to_sentences(words: list[dict], max_len: float = 12.0) -> list[dict]:
    """Agrupa palavras em frases (pontuação, pausas ou tamanho máximo)."""
    sents, cur = [], []
    for i, w in enumerate(words):
        cur.append(w)
        nxt = words[i + 1] if i + 1 < len(words) else None
        gap = (nxt["start"] - w["end"]) if nxt else 99
        end_punct = w["text"][-1:] in ".!?…"
        too_long = cur[-1]["end"] - cur[0]["start"] > max_len
        if end_punct or gap > 0.9 or too_long or nxt is None:
            sents.append({
                "start": cur[0]["start"], "end": cur[-1]["end"],
                "text": " ".join(x["text"] for x in cur),
                "w0": i - len(cur) + 1, "w1": i,
            })
            cur = []
    return sents


def _fmt(s: float) -> str:
    s = int(s)
    return f"{s//3600}:{s%3600//60:02d}:{s%60:02d}" if s >= 3600 else f"{s//60}:{s%60:02d}"


fmt_time = _fmt
