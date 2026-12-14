"""Escolha dos melhores trechos para cortes.

Dois modos:
- IA (Claude): lê a transcrição em blocos e escolhe os momentos com maior
  potencial viral, já com título, texto da thumb e legenda do post.
- Heurística (sem IA): combina "mais repetidos" do YouTube, picos de volume,
  ritmo de fala e palavras-gancho.
"""
from __future__ import annotations

import json
import re

import numpy as np

from . import config
from .media import fmt_time

# ------------------------------------------------------------------ util ---

def snap_to_sentences(start, end, sents, min_dur, max_dur):
    """Ajusta início/fim para começar e terminar em frases completas."""
    if not sents:
        return start, end
    starts = [s["start"] for s in sents]
    ends = [s["end"] for s in sents]
    # início: frase que começa mais perto (preferindo não cortar no meio)
    cand = [s for s in starts if abs(s - start) <= 4] or [min(starts, key=lambda s: abs(s - start))]
    new_start = min(cand, key=lambda s: abs(s - start))
    cand_e = [e for e in ends if e > new_start + min_dur * 0.8 and abs(e - end) <= 5]
    new_end = min(cand_e, key=lambda e: abs(e - end)) if cand_e else end
    new_end = min(new_end, new_start + max_dur)
    if new_end - new_start < min_dur * 0.6:
        new_end = new_start + min_dur
    return max(0.0, new_start - 0.15), new_end + 0.35


def dedupe(clips, max_overlap=0.25):
    chosen = []
    for c in sorted(clips, key=lambda c: -c["score"]):
        ok = True
        for o in chosen:
            inter = max(0, min(c["end"], o["end"]) - max(c["start"], o["start"]))
            if inter > max_overlap * min(c["end"] - c["start"], o["end"] - o["start"]):
                ok = False
                break
        if ok:
            chosen.append(c)
    return chosen


def auto_num_clips(duration):
    if duration <= 10 * 60:
        return 3
    if duration <= 30 * 60:
        return 5
    if duration <= 60 * 60:
        return 8
    if duration <= 3 * 3600:
        return 12
    return min(25, 12 + int((duration - 3 * 3600) / 1800) * 2)


# ------------------------------------------------------------- IA mode ---

SYSTEM_PROMPT = """Você é um editor de vídeos especialista em TikTok, Reels e Shorts no Brasil.
Sua tarefa: ler a transcrição de um trecho de vídeo/live do YouTube e escolher os momentos
que viram CORTES com maior potencial de retenção e compartilhamento.

Um bom corte:
- se entende sozinho, sem contexto do resto do vídeo;
- prende nos 2 primeiros segundos (frase forte, pergunta, polêmica, revelação, emoção, humor);
- tem começo, meio e fim (uma ideia completa, uma história, uma resposta, uma piada com desfecho);
- termina num ponto de fechamento (conclusão, punchline, frase de impacto), nunca no meio de uma ideia.

Evite: cumprimentos, "fala galera", pedidos de like/inscrição, leitura de nomes do chat,
problemas técnicos, silêncio, propaganda, trechos que dependem do que veio antes.

Para cada corte escreva em português do Brasil:
- title: título curto e chamativo (até 60 caracteres), estilo TikTok;
- thumb_text: texto GRANDE para a capa, 2 a 5 palavras de impacto (sem emojis), que gere curiosidade;
- thumb_highlight: UMA palavra do thumb_text para destacar em cor;
- hook: a primeira frase do corte que funciona como gancho (copie da transcrição);
- description: legenda do post (1 a 2 frases) com 3 a 5 hashtags relevantes no fim;
- reason: por que esse trecho tende a performar bem (1 frase);
- score: nota de 0 a 100 de potencial viral, seja exigente e honesto.

Use os tempos [mm:ss] / [h:mm:ss] da transcrição. Os tempos devem estar em SEGUNDOS
absolutos (números) do vídeo original. Respeite a duração pedida."""

CLIP_SCHEMA = {
    "type": "object",
    "properties": {
        "clips": {
            "type": "array",
            "items": {
                "type": "object",
                "properties": {
                    "start": {"type": "number"},
                    "end": {"type": "number"},
                    "title": {"type": "string"},
                    "thumb_text": {"type": "string"},
                    "thumb_highlight": {"type": "string"},
                    "hook": {"type": "string"},
                    "description": {"type": "string"},
                    "reason": {"type": "string"},
                    "score": {"type": "integer"},
                },
                "required": ["start", "end", "title", "thumb_text", "thumb_highlight",
                             "hook", "description", "reason", "score"],
                "additionalProperties": False,
            },
        }
    },
    "required": ["clips"],
    "additionalProperties": False,
}


def claude_available() -> bool:
    """Há credencial do Claude? (chave na variável de ambiente ou login via `ant auth login`)."""
    import os
    from pathlib import Path

    try:
        import anthropic  # noqa: F401
    except ImportError:
        return False
    if os.environ.get("ANTHROPIC_API_KEY") or os.environ.get("ANTHROPIC_AUTH_TOKEN"):
        return True
    cfg = Path(os.environ.get("XDG_CONFIG_HOME", Path.home() / ".config")) / "anthropic"
    appdata = Path(os.environ.get("APPDATA", "")) / "anthropic" if os.environ.get("APPDATA") else None
    return any(p and p.exists() and any(p.iterdir()) for p in (cfg, appdata))


def _block_text(sents):
    return "\n".join(f"[{fmt_time(s['start'])}] ({s['start']:.1f}s) {s['text']}" for s in sents)


def ai_highlights(sents, duration, num_clips, min_dur, max_dur, video_title, log, progress_cb):
    import anthropic

    client = anthropic.Anthropic()
    block_len = 30 * 60  # blocos de 30 min (com 1 min de sobreposição)
    blocks, t = [], 0.0
    while t < max(duration, 1):
        b = [s for s in sents if t - 60 <= s["start"] < t + block_len]
        if b:
            blocks.append(b)
        t += block_len
    per_block = max(2, min(8, int(np.ceil(num_clips * 1.8 / max(1, len(blocks))))))

    all_clips = []
    for i, b in enumerate(blocks):
        progress_cb(i / len(blocks), f"IA analisando bloco {i+1} de {len(blocks)} "
                                     f"({fmt_time(b[0]['start'])}–{fmt_time(b[-1]['end'])})")
        user = (
            f"Título do vídeo: {video_title}\n"
            f"Duração total: {fmt_time(duration)}\n"
            f"Escolha até {per_block} cortes neste bloco, cada um com {min_dur} a {max_dur} segundos.\n"
            f"Se o bloco não tiver nada bom, retorne menos (ou nenhum).\n\n"
            f"TRANSCRIÇÃO (tempo, segundos absolutos, fala):\n{_block_text(b)}"
        )
        try:
            resp = client.beta.messages.create(
                model=config.CLAUDE_MODEL,
                max_tokens=16000,
                betas=["server-side-fallback-2026-07-01"],
                fallbacks="default",
                system=SYSTEM_PROMPT,
                output_config={"effort": "medium",
                               "format": {"type": "json_schema", "schema": CLIP_SCHEMA}},
                messages=[{"role": "user", "content": user}],
            )
        except anthropic.AuthenticationError:
            raise
        except anthropic.APIError as e:
            log(f"Bloco {i+1}: erro na API do Claude ({e.__class__.__name__}), pulando.")
            continue
        if resp.stop_reason == "refusal":
            log(f"Bloco {i+1}: a IA recusou analisar este trecho, pulando.")
            continue
        text = next((c.text for c in resp.content if c.type == "text"), "")
        try:
            data = json.loads(text)
        except json.JSONDecodeError:
            log(f"Bloco {i+1}: resposta inválida da IA, pulando.")
            continue
        for c in data.get("clips", []):
            s, e = float(c["start"]), float(c["end"])
            if e <= s or s < 0 or s > duration:
                continue
            s, e = snap_to_sentences(s, min(e, duration), sents, min_dur, max_dur)
            c.update(start=s, end=min(e, duration), score=int(max(0, min(100, c["score"]))))
            all_clips.append(c)
    progress_cb(1, "IA terminou a análise")
    return dedupe(all_clips)[:num_clips]


# ------------------------------------------------------ heuristic mode ---

HOOK_WORDS = [
    "segredo", "ninguém", "nunca", "verdade", "inacreditável", "absurdo", "polêmica",
    "erro", "errado", "cuidado", "atenção", "importante", "dinheiro", "milhão", "milhões",
    "grátis", "como", "porque", "por que", "olha só", "presta atenção", "vou te contar",
    "sabe o que", "a real", "simplesmente", "chocado", "chocante", "medo", "louco",
    "melhor", "pior", "maior", "primeira vez", "aconteceu", "descobri", "mentira",
    "kkkk", "hahaha", "risos", "caramba", "meu deus", "nossa", "sério",
]

STOP = set("""a o e é de do da dos das que em um uma para pra pro com não no na nos nas se
por mais mas como eu você vc ele ela isso esse essa este esta aí lá então tipo né assim
já também foi ser ter tá tô vai vou ao aos às sobre quando muito bem aqui ali só the and""".split())


def _z(x):
    x = np.asarray(x, dtype=np.float32)
    sd = x.std()
    return (x - x.mean()) / sd if sd > 1e-6 else np.zeros_like(x)


def heuristic_highlights(words, sents, loud, heatmap, duration, num_clips, min_dur, max_dur,
                         video_title, progress_cb):
    n = int(duration) + 1
    loud_s = np.full(n, loud.mean() if len(loud) else -40.0, dtype=np.float32)
    loud_s[: min(n, len(loud))] = loud[:n]
    # ignora silêncios extremos ao normalizar
    loud_z = _z(np.clip(loud_s, -60, 0))

    density = np.zeros(n, dtype=np.float32)
    hook = np.zeros(n, dtype=np.float32)
    for w in words:
        t = int(w["start"])
        if 0 <= t < n:
            density[t] += 1
            lw = w["text"].lower()
            if "?" in lw or "!" in lw:
                hook[t] += 0.7
    text_by_sec = {}
    for s in sents:
        low = s["text"].lower()
        hits = sum(1 for k in HOOK_WORDS if k in low)
        t = int(s["start"])
        if 0 <= t < n:
            hook[t] += hits
            text_by_sec[t] = s["text"]

    heat = np.zeros(n, dtype=np.float32)
    for h in heatmap or []:
        a, b = int(h.get("start_time", 0)), int(h.get("end_time", 0))
        heat[max(0, a): min(n, b + 1)] = float(h.get("value", 0))

    target = int((min_dur + max_dur) / 2)
    win = max(10, target)
    k = np.ones(win, dtype=np.float32) / win
    conv = lambda x: np.convolve(x, k, mode="valid") if len(x) >= win else np.array([x.mean()])
    score = (
        1.0 * _z(conv(loud_z))
        + 0.8 * _z(conv(density))
        + 0.9 * _z(conv(hook))
        + (1.6 * _z(conv(heat)) if heat.any() else 0)
    )
    # gancho forte nos 5 primeiros segundos vale mais
    early = np.convolve(hook, np.ones(5), mode="full")[: len(score)] if len(score) else score
    score = score + 0.5 * _z(early[: len(score)])
    # penaliza trechos sem fala
    speech = conv((density > 0).astype(np.float32))
    score = score - 2.0 * (speech < 0.5)

    progress_cb(0.5, "Pontuando trechos")
    order = np.argsort(-score)
    cands = []
    for idx in order[: num_clips * 40]:
        s, e = float(idx), float(idx + win)
        s, e = snap_to_sentences(s, min(e, duration), sents, min_dur, max_dur)
        cands.append({"start": s, "end": min(e, duration), "raw": float(score[idx])})
    clips = dedupe([dict(c, score=c["raw"]) for c in cands])[:num_clips]

    # nota 0-100 relativa e textos
    if clips:
        raw = np.array([c["raw"] for c in clips])
        lo, hi = raw.min(), raw.max()
    for c in clips:
        c["score"] = int(55 + 40 * ((c["raw"] - lo) / (hi - lo) if hi > lo else 1))
        clip_sents = [s for s in sents if s["start"] >= c["start"] - 0.5 and s["end"] <= c["end"] + 0.5]
        text = " ".join(s["text"] for s in clip_sents)
        first = clip_sents[0]["text"] if clip_sents else ""
        c["hook"] = first
        c["title"] = _short(first, 60) or video_title[:60]
        c["thumb_text"], c["thumb_highlight"] = _thumb_text(clip_sents, text or first)
        c["description"] = f"{_short(first, 110)} #cortes #fyp #viral"
        c["reason"] = "Pico de energia, ritmo de fala e palavras de impacto" + (
            " + trecho mais repetido no YouTube" if heat.any() else "")
        del c["raw"]
    progress_cb(1, "Trechos escolhidos")
    return clips


def _short(t, n):
    t = t.strip()
    return t if len(t) <= n else t[: n - 1].rsplit(" ", 1)[0] + "…"


def _thumb_text(clip_sents, fallback):
    """Sem IA: usa um pedaço da frase mais 'forte' do corte (gancho/pergunta)."""
    def strength(s):
        low = s["text"].lower()
        return sum(1 for k in HOOK_WORDS if k in low) + ("?" in low) + 0.5 * ("!" in low)

    best = max(clip_sents, key=strength)["text"] if clip_sents else fallback
    toks = re.findall(r"[\wÀ-ÿ]+[?!]?", best)
    # remove muletas do começo ("então", "tipo", "né"...)
    while toks and toks[0].lower().strip("?!") in STOP and len(toks) > 3:
        toks.pop(0)
    words = toks[:5] or ["ASSISTA", "ATÉ", "O", "FIM"]
    content = [w for w in words if w.lower().strip("?!") not in STOP] or words
    hl = max(content, key=len).strip("?!")
    return " ".join(words), hl
