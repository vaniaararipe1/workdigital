"""Fila de processamento: vídeo -> transcrição -> melhores trechos -> cortes + thumbs."""
from __future__ import annotations

import json
import queue
import shutil
import threading
import time
import traceback
import uuid
import zipfile
from pathlib import Path

from . import config, highlights, media, render

_lock = threading.Lock()
_jobs: dict[str, dict] = {}
_queue: "queue.Queue[str]" = queue.Queue()

STAGES = [  # (nome, início %, fim %)
    ("download", 0, 15),
    ("transcricao", 15, 45),
    ("audio", 45, 50),
    ("selecao", 50, 60),
    ("render", 60, 100),
]


def job_dir(job_id: str) -> Path:
    return config.OUTPUT_DIR / job_id


def _save(job):
    d = job_dir(job["id"])
    d.mkdir(parents=True, exist_ok=True)
    tmp = d / "job.json.tmp"
    tmp.write_text(json.dumps(job, ensure_ascii=False, indent=2), encoding="utf-8")
    tmp.replace(d / "job.json")


def load_existing():
    for f in sorted(config.OUTPUT_DIR.glob("*/job.json")):
        try:
            job = json.loads(f.read_text(encoding="utf-8"))
        except Exception:
            continue
        if job.get("status") in ("na fila", "processando"):
            job["status"] = "erro"
            job["message"] = "Interrompido (o servidor foi reiniciado). Envie de novo."
        _jobs[job["id"]] = job


def list_jobs():
    with _lock:
        return sorted((dict(j, logs=j["logs"][-3:]) for j in _jobs.values()),
                      key=lambda j: -j["created"])


def get_job(job_id):
    with _lock:
        j = _jobs.get(job_id)
        return json.loads(json.dumps(j)) if j else None


def delete_job(job_id):
    with _lock:
        j = _jobs.get(job_id)
        if not j or j["status"] in ("na fila", "processando"):
            return False
        _jobs.pop(job_id)
    shutil.rmtree(job_dir(job_id), ignore_errors=True)
    return True


def create_job(params: dict, url: str = "", upload_path: Path | None = None, upload_name=""):
    job_id = time.strftime("%Y%m%d-%H%M%S-") + uuid.uuid4().hex[:6]
    p = dict(config.DEFAULTS)
    p.update({k: v for k, v in params.items() if v is not None and k in config.DEFAULTS})
    job = {
        "id": job_id, "created": time.time(), "url": url, "source_name": upload_name,
        "title": upload_name or url, "params": p, "status": "na fila", "stage": "",
        "progress": 0.0, "message": "Aguardando na fila", "logs": [], "clips": [],
        "duration": 0, "analysis": "",
    }
    d = job_dir(job_id)
    (d / "work").mkdir(parents=True, exist_ok=True)
    if upload_path:
        dst = d / "work" / ("original" + Path(upload_name).suffix.lower())
        shutil.move(str(upload_path), dst)
        job["local_file"] = str(dst)
    with _lock:
        _jobs[job_id] = job
        _save(job)
    _queue.put(job_id)
    return job_id


def _worker():
    while True:
        job_id = _queue.get()
        try:
            _process(job_id)
        except Exception as e:  # noqa: BLE001
            traceback.print_exc()
            _update(job_id, status="erro", message=_friendly_error(e))
            _log(job_id, "ERRO: " + str(e)[:500])


def start_worker():
    load_existing()
    threading.Thread(target=_worker, daemon=True).start()


# ------------------------------------------------------------ helpers ---

def _update(job_id, **kw):
    with _lock:
        job = _jobs[job_id]
        job.update(kw)
        _save(job)


def _log(job_id, msg):
    with _lock:
        job = _jobs[job_id]
        job["logs"].append(time.strftime("%H:%M:%S ") + msg)
        job["logs"] = job["logs"][-300:]
        _save(job)


def _progress_cb(job_id, stage):
    _, a, b = next(s for s in STAGES if s[0] == stage)
    last = {"t": 0.0}

    def cb(frac, msg):
        now = time.time()
        if now - last["t"] < 0.7 and frac < 1:
            return
        last["t"] = now
        _update(job_id, stage=stage, progress=round(a + (b - a) * max(0, min(1, frac)), 1),
                message=msg)
    return cb


def _friendly_error(e: Exception) -> str:
    s = str(e)
    low = s.lower()
    if "sign in to confirm" in low or "not a bot" in low or "cookies" in low:
        return ("O YouTube pediu login/confirmação. Feche o navegador e defina "
                "YTDLP_COOKIES_FROM_BROWSER=chrome (veja o LEIA-ME), ou envie o arquivo do vídeo.")
    if "private video" in low or "members-only" in low:
        return "Vídeo privado ou só para membros. Use cookies do navegador ou envie o arquivo."
    if "is live" in low or "live event will begin" in low:
        return "A live ainda está acontecendo. Aguarde terminar e o YouTube processar o vídeo."
    if "unsupported url" in low:
        return "Link não reconhecido. Cole o link do vídeo do YouTube (youtube.com ou youtu.be)."
    return "Erro: " + s[:300]


# ------------------------------------------------------------ pipeline ---

def _process(job_id):
    job = get_job(job_id)
    p = job["params"]
    d = job_dir(job_id)
    work = d / "work"
    log = lambda m: _log(job_id, m)  # noqa: E731
    _update(job_id, status="processando", message="Começando…")

    url = job["url"]
    full_video: Path | None = Path(job["local_file"]) if job.get("local_file") else None
    heatmap, title, channel, desc, tags = [], job["title"], "", "", []

    # 1) origem (qualquer duração: o vídeo é lido em streaming) ------------
    cb = _progress_cb(job_id, "download")
    if url:
        cb(0, "Lendo informações do vídeo no YouTube")
        info = media.get_info(url)
        if info.get("is_live") or info.get("live_status") in ("is_live", "is_upcoming"):
            raise RuntimeError("is live")
        title = info.get("title") or url
        channel = info.get("channel") or info.get("uploader") or ""
        desc = (info.get("description") or "")[:1500]
        tags = (info.get("tags") or [])[:20]
        heatmap = info.get("heatmap") or []
        dur = float(info.get("duration") or 0)
        _update(job_id, title=title, duration=dur, thumbnail=info.get("thumbnail", ""), channel=channel)
        log(f"Vídeo: {title} ({media.fmt_time(dur)})"
            + (" — com dados de 'mais repetidos'" if heatmap else ""))
        if p["download"] == "completo":
            full_video = media.download_video(url, work, cb)
            analysis_src = full_video
        else:
            analysis_src = media.download_audio(url, work, cb)
    else:
        analysis_src = full_video
        title = Path(job["source_name"]).stem
        _update(job_id, title=title)
    meta = media.probe(analysis_src)
    duration = meta["duration"] or job.get("duration") or 0
    _update(job_id, duration=duration)
    cb(1, "Arquivo pronto")

    # 2) transcrição -----------------------------------------------------
    cb = _progress_cb(job_id, "transcricao")
    words = None
    if url and p["transcription"] == "auto":
        cb(0, "Buscando legendas do YouTube")
        words = media.youtube_captions(url, work, p["language"])
        if words:
            log(f"Usando legendas do YouTube ({len(words)} palavras) — rápido!")
    if not words:
        log(f"Transcrevendo com Whisper ({p['whisper_model']}). Em vídeos longos isso demora.")
        try:
            words = media.whisper_transcribe(analysis_src, p["whisper_model"], p["language"],
                                             duration, cb)
        except Exception as e:  # noqa: BLE001
            log(f"Whisper falhou ({e}); seguindo só com análise de áudio.")
            words = []
    sents = media.words_to_sentences(words)
    (work / "transcricao.txt").write_text(
        "\n".join(f"[{media.fmt_time(s['start'])}] {s['text']}" for s in sents), encoding="utf-8")
    cb(1, f"Transcrição pronta ({len(words)} palavras)")

    # 3) volume ----------------------------------------------------------
    cb = _progress_cb(job_id, "audio")
    loud = media.loudness_per_second(analysis_src, cb, duration)

    # 4) seleção por assunto completo -----------------------------------
    cb = _progress_cb(job_id, "selecao")
    n = int(p["num_clips"] or 0)
    context = (f"Vídeo: {title}\nCanal/podcast: {channel or 'desconhecido'}\n"
               + (f"Tags: {', '.join(tags)}\n" if tags else "")
               + (f"Descrição (início): {desc}\n" if desc else ""))
    context_tags = [channel] if channel else []
    clips = None
    use_ai = p["mode"] in ("auto", "ia") and len(sents) >= 5
    if use_ai and not highlights.claude_available():
        if p["mode"] == "ia":
            log("IA indisponível: configure a chave do Claude (veja o LEIA-ME). Usando modo sem IA.")
        use_ai = False
    if use_ai:
        try:
            clips = highlights.ai_highlights(sents, duration, n, context, log, cb)
            _update(job_id, analysis="IA (Claude)")
            log(f"IA escolheu {len(clips)} assuntos completos.")
        except Exception as e:  # noqa: BLE001
            log(f"IA falhou ({e.__class__.__name__}: {str(e)[:150]}). Usando modo sem IA.")
            clips = None
    if not clips:
        clips = highlights.heuristic_highlights(words, sents, loud, heatmap, duration, n,
                                                context_tags, title, cb)
        _update(job_id, analysis="Automática (sem IA)")
        log(f"Selecionados {len(clips)} assuntos pela análise automática.")
    clips.sort(key=lambda c: -c["score"])

    # 5) render: todo corte sai legendado ------------------------------
    cb = _progress_cb(job_id, "render")
    done = []
    for i, c in enumerate(clips):
        num = f"{i+1:02d}"
        cb(i / len(clips), f"Gerando corte {i+1} de {len(clips)}: {c['title'][:50]}")
        try:
            if full_video is not None:
                src, s0, e0 = full_video, c["start"], c["end"]
            else:
                try:
                    src = media.download_section(url, c["start"], c["end"], work / f"trecho_{num}.mp4")
                    s0, e0 = 0.0, c["end"] - c["start"]
                    sd = media.probe(src)["duration"]
                    if sd and abs(sd - (e0 - s0)) > 3:  # trecho veio errado
                        raise RuntimeError("duração do trecho inesperada")
                except Exception as e:  # noqa: BLE001
                    log(f"Download só do trecho falhou ({str(e)[:80]}); baixando o vídeo completo.")
                    full_video = media.download_video(url, work, None)
                    src, s0, e0 = full_video, c["start"], c["end"]
            vm = media.probe(src)
            sw, sh = vm.get("width", 1920), vm.get("height", 1080)
            plan = render.track_layout(src, s0, e0, p["layout"], sw, sh)

            # legenda: palavras da transcrição; se faltar, transcreve o próprio trecho
            clip_words = [dict(w, start=w["start"] - c["start"] + s0, end=w["end"] - c["start"] + s0)
                          for w in words if c["start"] - 1 < w["start"] < c["end"] + 1]
            if len(clip_words) < (e0 - s0) * 0.6:
                log(f"Corte {num}: transcrevendo o trecho para garantir a legenda.")
                try:
                    clip_words = media.whisper_transcribe(src, p["whisper_model"], p["language"],
                                                          e0 - s0, None, start=s0) or clip_words
                except Exception as e:  # noqa: BLE001
                    log(f"Corte {num}: Whisper falhou ({str(e)[:80]}).")
            ass = render.build_ass(clip_words, s0, e0, c.get("title", ""), work / f"corte_{num}.ass",
                                   subtitles=True, hook_overlay=p["hook_overlay"])
            # o .ass precisa estar na mesma pasta da saída (caminho relativo no ffmpeg)
            ass_local = d / ass.name
            shutil.copy(ass, ass_local)
            out = render.render_clip(src, s0, e0, plan, sw, sh, ass_local, d / f"corte_{num}.mp4")
            ass_local.unlink(missing_ok=True)

            frames = render.sample_frames(src, s0, e0, 14)
            if frames:
                t_best, best = render.pick_best_frame(frames)
                render.make_thumb(best, plan, sw, sh, c.get("thumb_text") or c["title"],
                                  c.get("thumb_highlight", ""), d / f"corte_{num}_thumb.jpg",
                                  t_rel=t_best - s0)
            hashtags = c.get("hashtags") or []
            caption = c.get("caption") or c.get("description") or ""
            item = {
                "num": num, "start": round(c["start"], 2), "end": round(c["end"], 2),
                "duration": round(c["end"] - c["start"], 1), "score": c["score"],
                "topic": c.get("topic", ""), "title": c.get("title", ""),
                "thumb_text": c.get("thumb_text", ""), "hook": c.get("hook", ""),
                "caption": caption, "hashtags": hashtags,
                "description": (caption + "\n\n" + " ".join(hashtags)).strip(),
                "reason": c.get("reason", ""), "layout": plan["mode"],
                "video": out.name, "thumb": f"corte_{num}_thumb.jpg" if frames else "",
                "source_link": (f"{url}{'&' if '?' in url else '?'}t={int(c['start'])}" if url else ""),
            }
            done.append(item)
            _update(job_id, clips=done)
            log(f"Corte {num} pronto ({media.fmt_time(c['start'])}–{media.fmt_time(c['end'])}, "
                f"{int(c['end'] - c['start'])} s, nota {c['score']}).")
        except Exception as e:  # noqa: BLE001
            traceback.print_exc()
            log(f"Corte {num} falhou: {str(e)[:200]}")

    for f in work.glob("trecho_*"):
        f.unlink(missing_ok=True)
    if not done:
        raise RuntimeError("Nenhum corte pôde ser gerado.")
    _update(job_id, status="concluído", progress=100, stage="fim",
            message=f"{len(done)} cortes prontos, todos legendados!")


def build_zip(job_id) -> Path:
    job = get_job(job_id)
    d = job_dir(job_id)
    zp = d / "cortes.zip"
    with zipfile.ZipFile(zp, "w", zipfile.ZIP_STORED) as z:
        lines = [f"Vídeo: {job['title']}", ""]
        for c in job["clips"]:
            z.write(d / c["video"], c["video"])
            if c["thumb"]:
                z.write(d / c["thumb"], c["thumb"])
            lines += [f"CORTE {c['num']} — nota {c['score']} — {c.get('topic', '')}",
                      f"Título: {c['title']}", "Legenda do post:", c["description"],
                      f"Trecho original: {c['source_link']}", "", "-" * 40, ""]
        z.writestr("legendas_dos_posts.txt", "\n".join(lines))
    return zp
