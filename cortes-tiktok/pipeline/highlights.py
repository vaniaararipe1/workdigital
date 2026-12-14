"""Escolha dos cortes por ASSUNTO COMPLETO.

Um corte nunca é uma janela de tempo fixa nem um trecho aleatório: ele começa
onde um assunto/pergunta começa e termina quando esse assunto se encerra.
A duração de cada corte é definida pelo próprio assunto.

- IA (Claude): lê a transcrição em blocos com sobreposição, mapeia os assuntos e
  escolhe os melhores, já com título, texto da thumb, legenda do post e hashtags.
- Sem IA: segmenta a transcrição por mudança de vocabulário + pausas (TextTiling)
  e pontua cada assunto por energia, ritmo, ganchos e "mais repetidos" do YouTube.
"""
from __future__ import annotations

import json
import re
import unicodedata
from collections import Counter

import numpy as np

from . import config
from .media import fmt_time

MIN_CLIP = 20.0     # segundos: menos que isso raramente fecha uma ideia
MAX_CLIP = 600.0    # 10 min: limite de upload de vídeo do TikTok
IDEAL = (40.0, 180.0)

# ------------------------------------------------------------------ util ---

def snap_topic(start, end, sents):
    """Ajusta para começar no início de uma frase e terminar no fim de uma frase,
    preferindo começar um pouco antes e terminar um pouco depois (nunca cortar a ideia)."""
    if not sents:
        return max(0.0, start), end
    before = [s["start"] for s in sents if start - 8 <= s["start"] <= start + 1.5]
    new_start = max(before) if before else min((s["start"] for s in sents), key=lambda t: abs(t - start))
    after = [s["end"] for s in sents if end - 1.5 <= s["end"] <= end + 10]
    new_end = min(after) if after else min((s["end"] for s in sents), key=lambda t: abs(t - end))
    if new_end - new_start < MIN_CLIP:
        longer = [s["end"] for s in sents if s["end"] >= new_start + MIN_CLIP]
        new_end = min(longer) if longer else new_start + MIN_CLIP
    if new_end - new_start > MAX_CLIP:
        inside = [s["end"] for s in sents if new_start + 60 <= s["end"] <= new_start + MAX_CLIP]
        new_end = max(inside) if inside else new_start + MAX_CLIP
    return max(0.0, new_start - 0.2), new_end + 0.4


def dedupe(clips, max_overlap=0.3):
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


def finalize(clips, num_clips, duration):
    """Quantidade automática: todos os bons assuntos (nota >= 60), no mínimo 3."""
    clips = dedupe(clips)
    if num_clips:
        return clips[:num_clips]
    cap = max(5, int(duration / 60 / 4) + 5)  # ~1 corte a cada 4 min no máximo
    good = [c for c in clips if c["score"] >= 60]
    return (good if len(good) >= 3 else clips[:3])[:cap]


def strip_accents(s):
    return "".join(c for c in unicodedata.normalize("NFD", s) if unicodedata.category(c) != "Mn")


def hashtag(word):
    w = re.sub(r"[^\w]", "", strip_accents(word).lower())
    return f"#{w}" if len(w) > 1 else ""


def clean_hashtags(tags, limit=8):
    out, seen = [], set()
    for t in tags:
        t = hashtag(t.lstrip("#"))
        if t and t not in seen:
            seen.add(t)
            out.append(t)
    return out[:limit]


# ------------------------------------------------------------- IA mode ---

SYSTEM_PROMPT = """Você é um editor sênior de cortes de podcasts, mesacasts e lives para TikTok no Brasil.
Você recebe a transcrição (com tempos) de um bloco de um episódio e devolve os CORTES.

COMO ESCOLHER UM CORTE (regras obrigatórias):
1. Primeiro mapeie os ASSUNTOS do bloco: onde cada tema/pergunta/história começa e onde termina.
2. Cada corte é UM assunto completo, do início ao fim:
   - começa exatamente onde o assunto começa (a pergunta de quem puxou o tema, a frase que abre a história);
   - termina só quando o assunto se encerra (resposta concluída, desfecho da história, punchline e
     risada, conclusão, ou quando a conversa muda de tema);
   - o diálogo tem que estar inteiro: nunca corte no meio de uma frase, de uma resposta ou de um raciocínio.
3. A duração é definida pelo assunto, não por um tempo fixo. Em geral fica entre 40 s e 3 min; pode ser
   menor se a ideia for curta e completa, ou maior (até 10 min) se o assunto precisar. Se um tema for muito
   longo, escolha dentro dele uma unidade completa (uma pergunta + a resposta inteira, uma história inteira).
4. O corte precisa se entender sozinho, sem o resto do episódio.
5. Prefira assuntos com potencial de repercussão: opinião forte, polêmica, revelação, bastidor, história
   pessoal, humor, conselho prático, discordância entre participantes, fala que gera comentário.
6. Ignore: abertura, "fala galera", patrocínio/publi, pedidos de like/inscrição, leitura do chat ou de
   doações, problemas técnicos, conversa sem conclusão.

PARA CADA CORTE escreva em português do Brasil:
- topic: o assunto em poucas palavras;
- title: título chamativo (até 60 caracteres), estilo TikTok, fiel ao conteúdo (sem mentir);
- thumb_text: texto GRANDE da capa, 2 a 5 palavras de impacto, sem emojis, que gere curiosidade;
- thumb_highlight: UMA palavra do thumb_text para destacar em cor;
- hook: a primeira frase do corte (copiada da transcrição);
- caption: legenda do post (1 a 3 frases curtas, pode ter 1 ou 2 emojis, termine com uma pergunta
  que provoque comentários), SEM hashtags;
- hashtags: de 5 a 8 hashtags para esse corte específico: o nome do podcast/canal e dos convidados (se
  souber), o tema do corte, o nicho, e 1 ou 2 amplas (#podcast, #cortes, #fyp); sem acentos ou espaços;
- reason: por que esse corte deve performar bem (1 frase);
- score: nota de 0 a 100 de potencial viral. Seja exigente: 80+ só para trechos realmente fortes.

Os tempos start e end são em SEGUNDOS ABSOLUTOS do vídeo (use os números entre parênteses)."""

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
                    "topic": {"type": "string"},
                    "title": {"type": "string"},
                    "thumb_text": {"type": "string"},
                    "thumb_highlight": {"type": "string"},
                    "hook": {"type": "string"},
                    "caption": {"type": "string"},
                    "hashtags": {"type": "array", "items": {"type": "string"}},
                    "reason": {"type": "string"},
                    "score": {"type": "integer"},
                },
                "required": ["start", "end", "topic", "title", "thumb_text", "thumb_highlight",
                             "hook", "caption", "hashtags", "reason", "score"],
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


def claude_json(system, user, schema, max_tokens=32000):
    """Uma chamada ao Claude com saída JSON validada. Retorna dict ou None (recusa)."""
    import anthropic

    client = anthropic.Anthropic()
    with client.beta.messages.stream(
        model=config.CLAUDE_MODEL,
        max_tokens=max_tokens,
        betas=["server-side-fallback-2026-07-01"],
        fallbacks="default",   # se um modelo recusar, o servidor tenta outro automaticamente
        system=system,
        output_config={"effort": "medium", "format": {"type": "json_schema", "schema": schema}},
        messages=[{"role": "user", "content": user}],
    ) as stream:
        resp = stream.get_final_message()
    if resp.stop_reason in ("refusal", "max_tokens"):
        return None
    text = next((c.text for c in resp.content if c.type == "text"), "")
    return json.loads(text)


def _block_text(sents):
    return "\n".join(f"[{fmt_time(s['start'])}] ({s['start']:.1f}) {s['text']}" for s in sents)


def ai_highlights(sents, duration, num_clips, context, log, progress_cb):
    import anthropic

    # blocos de 40 min começando a cada 30 min: 10 min de sobreposição garantem que um
    # assunto que atravessa a divisa apareça inteiro em algum bloco
    block_len, step = 40 * 60, 30 * 60
    blocks, t = [], 0.0
    while True:
        b = [s for s in sents if t <= s["start"] < t + block_len]
        if b:
            blocks.append((t, min(t + block_len, duration), b))
        if t + block_len >= duration:
            break
        t += step

    all_clips = []
    for i, (b0, b1, b) in enumerate(blocks):
        progress_cb(i / len(blocks), f"IA mapeando os assuntos: bloco {i+1} de {len(blocks)} "
                                     f"({fmt_time(b0)}–{fmt_time(b1)})")
        last = i == len(blocks) - 1
        user = (
            f"{context}\n\n"
            f"Este bloco vai de {fmt_time(b0)} a {fmt_time(b1)} (duração total do vídeo: {fmt_time(duration)}).\n"
            + ("" if last else
               "Se um assunto ainda não terminou no fim do bloco, NÃO o inclua: ele será analisado "
               "inteiro no próximo bloco.\n")
            + "Devolva todos os assuntos deste bloco que dão bons cortes (no máximo 12), do melhor para o pior. "
              "Se nada for bom, devolva a lista vazia.\n\n"
            f"TRANSCRIÇÃO — [tempo] (segundos absolutos) fala:\n{_block_text(b)}"
        )
        try:
            data = claude_json(SYSTEM_PROMPT, user, CLIP_SCHEMA)
        except anthropic.AuthenticationError:
            raise
        except (anthropic.APIError, json.JSONDecodeError) as e:
            log(f"Bloco {i+1}: falha na IA ({e.__class__.__name__}), pulando.")
            continue
        if data is None:
            log(f"Bloco {i+1}: a IA não analisou este trecho, pulando.")
            continue
        for c in data.get("clips", []):
            s, e = float(c["start"]), float(c["end"])
            if e <= s or s < 0 or s > duration:
                continue
            s, e = snap_topic(s, min(e, duration), sents)
            c.update(start=s, end=min(e, duration), score=int(max(0, min(100, c["score"]))),
                     hashtags=clean_hashtags(c.get("hashtags", [])))
            all_clips.append(c)
    progress_cb(1, "IA terminou a análise")
    return finalize(all_clips, num_clips, duration)


# ------------------------------------------------------ heuristic mode ---

HOOK_WORDS = [
    "segredo", "ninguém", "nunca", "verdade", "inacreditável", "absurdo", "polêmica",
    "erro", "errado", "cuidado", "atenção", "importante", "dinheiro", "milhão", "milhões",
    "como", "porque", "por que", "olha só", "presta atenção", "vou te contar", "história",
    "sabe o que", "a real", "simplesmente", "chocado", "medo", "louco", "briga", "discordo",
    "melhor", "pior", "maior", "primeira vez", "aconteceu", "descobri", "mentira", "polêmico",
    "kkkk", "hahaha", "risos", "caramba", "meu deus", "nossa", "sério", "pergunta",
]

STOP = set("""a o e é de do da dos das que em um uma para pra pro com não no na nos nas se
por mais mas como eu você vc ele ela isso esse essa este esta aí lá então tipo né assim
já também foi ser ter tá tô vai vou ao aos às sobre quando muito bem aqui ali só the and
cara mano gente coisa coisas sim aqui agora depois porque pq era tem tinha fazer faz falar
falou disse acho achar sei saber quer quero estar está estou ainda nada tudo todo toda
meu minha seu sua nosso nossa dele dela eles elas isso aquilo aquele aquela uns umas pode
vamos vai vão fica ficou dizer diz entendeu sabe olha ver vou ia iam pelo pela onde qual
vocês voces quantas quantos muitos muitas outro outra outros outras mesmo mesma todos todas
qualquer alguma algum alguns então ainda sempre nunca dessa desse nessa nesse estava estavam""".split())


def _z(x):
    x = np.asarray(x, dtype=np.float32)
    sd = x.std()
    return (x - x.mean()) / sd if sd > 1e-6 else np.zeros_like(x)


def _tokens(text):
    return [strip_accents(t)[:7] for t in re.findall(r"[\wÀ-ÿ]+", text.lower())
            if t not in STOP and len(t) > 3]


def segment_topics(sents, duration):
    """TextTiling simplificado: fronteiras de assunto onde o vocabulário muda e há pausa."""
    if len(sents) < 6:
        return [(sents[0]["start"], sents[-1]["end"])] if sents else []
    win = 20.0
    n = int(duration // win) + 1
    bags = [Counter() for _ in range(n)]
    for s in sents:
        bags[min(n - 1, int(s["start"] // win))].update(_tokens(s["text"]))

    def cos(a, b):
        common = set(a) & set(b)
        num = sum(a[k] * b[k] for k in common)
        den = (sum(v * v for v in a.values()) ** 0.5) * (sum(v * v for v in b.values()) ** 0.5)
        return num / den if den else 0.0

    k = 3
    sim = np.zeros(n, dtype=np.float32)
    for i in range(1, n):
        left = sum(bags[max(0, i - k):i], Counter())
        right = sum(bags[i:i + k], Counter())
        sim[i] = cos(left, right)
    depth = np.zeros(n, dtype=np.float32)
    for i in range(1, n - 1):
        lp = sim[max(1, i - 4):i + 1].max()
        rp = sim[i:min(n, i + 5)].max()
        depth[i] = (lp - sim[i]) + (rp - sim[i])
    thr = depth[depth > 0].mean() if (depth > 0).any() else 1
    cand = [i * win for i in range(1, n - 1)
            if depth[i] >= thr and depth[i] >= depth[i - 1] and depth[i] >= depth[i + 1]]

    # leva cada fronteira para a maior pausa entre frases próxima (±12 s)
    gaps = [(sents[j + 1]["start"] - sents[j]["end"], sents[j + 1]["start"]) for j in range(len(sents) - 1)]
    bounds = []
    for c in cand:
        near = [g for g in gaps if abs(g[1] - c) <= 12]
        bounds.append(max(near)[1] if near else c)
    bounds = sorted(set([sents[0]["start"]] + bounds + [sents[-1]["end"]]))

    segs = [(bounds[i], bounds[i + 1]) for i in range(len(bounds) - 1)]
    # junta assuntos curtos demais com o vizinho
    merged = []
    for s in segs:
        if merged and (s[1] - s[0] < 35 or merged[-1][1] - merged[-1][0] < 35):
            merged[-1] = (merged[-1][0], s[1])
        else:
            merged.append(s)
    # divide assuntos longos demais na maior pausa interna
    out = []
    stack = list(merged)
    while stack:
        a, b = stack.pop(0)
        if b - a <= IDEAL[1] * 1.5:
            out.append((a, b))
            continue
        inner = [g for g in gaps if a + 45 < g[1] < b - 45]
        if not inner:
            out.append((a, b))
            continue
        mid = (a + b) / 2
        cut = max(inner, key=lambda g: g[0] - abs(g[1] - mid) / 120)[1]
        stack[:0] = [(a, cut), (cut, b)]
    return out


def heuristic_highlights(words, sents, loud, heatmap, duration, num_clips, context_tags,
                         video_title, progress_cb):
    n = int(duration) + 1
    loud_s = np.full(n, loud.mean() if len(loud) else -40.0, dtype=np.float32)
    loud_s[: min(n, len(loud))] = loud[:n]
    loud_z = _z(np.clip(loud_s, -60, 0))
    heat = np.zeros(n, dtype=np.float32)
    for h in heatmap or []:
        a, b = int(h.get("start_time", 0)), int(h.get("end_time", 0))
        heat[max(0, a): min(n, b + 1)] = float(h.get("value", 0))
    heat_z = _z(heat) if heat.any() else heat

    progress_cb(0.2, "Separando os assuntos da conversa")
    topics = segment_topics(sents, duration) if sents else []
    if not topics:  # sem transcrição: janelas de 60 s pelo volume
        topics = [(t, min(duration, t + 60)) for t in range(0, max(1, int(duration) - 30), 30)]

    progress_cb(0.6, f"Pontuando {len(topics)} assuntos")
    clips = []
    for a, b in topics:
        ia, ib = int(a), max(int(a) + 1, int(b))
        ts = [s for s in sents if s["start"] >= a - 0.5 and s["end"] <= b + 0.5]
        text = " ".join(s["text"] for s in ts)
        low = text.lower()
        dur = b - a
        n_words = len(text.split())
        hooks = sum(low.count(k) for k in HOOK_WORDS)
        first = " ".join(s["text"] for s in ts[:2]).lower()
        score = (
            1.0 * float(loud_z[ia:ib].mean())
            + 0.6 * min(3.0, n_words / max(dur, 1) / 2.5)          # ritmo de fala
            + 0.8 * min(3.0, hooks / max(dur / 60, 0.5) / 2)         # ganchos por minuto
            + 0.6 * (("?" in first) or any(k in first for k in HOOK_WORDS))
            + (1.5 * float(heat_z[ia:ib].mean()) if heat.any() else 0)
            - (0.0 if IDEAL[0] <= dur <= IDEAL[1] else 0.6)
            - (2.0 if n_words < dur * 0.8 else 0)                   # pouca fala
        )
        clips.append({"start": a, "end": b, "raw": score, "sents": ts, "text": text})

    clips = [c for c in clips if c["end"] - c["start"] >= MIN_CLIP]
    clips.sort(key=lambda c: -c["raw"])
    if clips:
        raw = np.array([c["raw"] for c in clips])
        lo, hi = raw.min(), raw.max()
    for c in clips:
        c["score"] = int(40 + 55 * ((c["raw"] - lo) / (hi - lo) if hi > lo else 1))
        c["start"], c["end"] = snap_topic(c["start"], c["end"], sents)
        first = c["sents"][0]["text"] if c["sents"] else ""
        kw = [w for w, _ in Counter(t for t in re.findall(r"[\wÀ-ÿ]+", c["text"].lower())
                                    if t not in STOP and len(t) > 4).most_common(3)]
        c["topic"] = ", ".join(kw)
        c["hook"] = first
        c["title"] = _short(first, 60) or video_title[:60]
        c["thumb_text"], c["thumb_highlight"] = _thumb_text(c["sents"], first)
        c["caption"] = f"{_short(first, 120)} 👀 Você concorda? Comenta aí!"
        c["hashtags"] = clean_hashtags(context_tags + kw + ["podcast", "cortes", "cortespodcast", "fyp"])
        c["reason"] = "Assunto completo com energia, ritmo de fala e ganchos" + (
            " + trecho mais repetido no YouTube" if heat.any() else "")
        for k in ("raw", "sents", "text"):
            c.pop(k)
    progress_cb(1, "Assuntos escolhidos")
    return finalize(clips, num_clips, duration)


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
    while toks and toks[0].lower().strip("?!") in STOP and len(toks) > 3:
        toks.pop(0)
    words = toks[:5] or ["ASSISTA", "ATÉ", "O", "FIM"]
    content = [w for w in words if w.lower().strip("?!") not in STOP] or words
    hl = max(content, key=len).strip("?!")
    return " ".join(words), hl
