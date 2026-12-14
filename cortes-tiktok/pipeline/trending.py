"""Sugestões de vídeos em alta (podcasts, mesacasts, entrevistas) para gerar cortes.

Fontes:
1. YouTube Data API v3 (se YOUTUBE_API_KEY estiver definida): região Brasil, idioma pt,
   ordem por visualizações, com data exata, likes e comentários. Mais confiável.
2. Busca do YouTube via yt-dlp (sem chave): filtros "vídeo longo" + período, ordenado por
   visualizações. A região segue a sua internet (no Brasil, resultados do Brasil).

O ranking prioriza a VELOCIDADE (visualizações por hora desde a publicação), que é o
que indica repercussão agora, e não só o total de views.
Com o Claude ativo, a IA ainda avalia o potencial de cortes de cada vídeo.
"""
from __future__ import annotations

import concurrent.futures as cf
import json
import math
import os
import re
import time
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone

from . import config

PERIODS = {  # nome: (dias, código de filtro de data da busca do YouTube)
    "hoje": (1, 2),
    "semana": (7, 3),
    "mes": (30, 4),
}

# termos buscados por padrão (edite à vontade ou defina TRENDING_QUERIES="a;b;c")
DEFAULT_QUERIES = [
    "podcast", "mesacast", "videocast", "podcast entrevista", "podcast completo",
    "flow podcast", "podpah", "inteligência ltda", "ticaracaticast", "venus podcast",
    "papagaio falante", "pânico podcast", "podcast humor", "podcast futebol",
    "podcast política", "podcast polêmica",
]

PT_HINTS = set("""de do da que com não para os as um uma é no na em eu você sobre como mais por
foi ele ela isso meu minha nós vida história verdade quem porque quando ao aos episódio ep
conta falou revela fala entrevista ao vivo""".split())

_cache: dict = {}


def _queries(extra: str):
    env = os.environ.get("TRENDING_QUERIES", "").strip()
    base = [q.strip() for q in env.split(";") if q.strip()] if env else DEFAULT_QUERIES
    if extra.strip():
        terms = [t.strip() for t in re.split(r"[;,]", extra) if t.strip()]
        return terms + [f"{t} podcast" for t in terms if "podcast" not in t.lower()]
    return base


def _search_sp(period_code: int) -> str:
    # ordenar por visualizações + (data, tipo vídeo, duração > 20 min)
    import base64

    f = bytes([0x08, period_code, 0x10, 1, 0x18, 2])
    return base64.urlsafe_b64encode(bytes([0x08, 3, 0x12, len(f)]) + f).decode()


def looks_portuguese(text: str) -> bool:
    low = text.lower()
    if re.search(r"[ãõç]|ção|ões", low):
        return True
    toks = set(re.findall(r"[a-zà-ÿ]+", low))
    return len(toks & PT_HINTS) >= 2


# --------------------------------------------------------- via yt-dlp ---

def _ytdlp_search(query: str, period_code: int, limit: int = 20):
    import yt_dlp

    from .media import _ydl_base_opts

    url = ("https://www.youtube.com/results?search_query=" + urllib.parse.quote(query)
           + "&sp=" + urllib.parse.quote(_search_sp(period_code)))
    opts = _ydl_base_opts() | {"extract_flat": True, "playlistend": limit, "skip_download": True}
    with yt_dlp.YoutubeDL(opts) as ydl:
        info = ydl.extract_info(url, download=False)
    out = []
    for e in info.get("entries") or []:
        if not e or not e.get("id"):
            continue
        thumbs = e.get("thumbnails") or []
        out.append({
            "id": e["id"], "title": e.get("title") or "", "channel": e.get("channel") or e.get("uploader") or "",
            "views": int(e.get("view_count") or 0), "duration": float(e.get("duration") or 0),
            "url": f"https://www.youtube.com/watch?v={e['id']}",
            "thumbnail": f"https://i.ytimg.com/vi/{e['id']}/hqdefault.jpg" if not thumbs else thumbs[-1]["url"],
            "live_status": e.get("live_status"), "published": None, "likes": None, "comments": None,
        })
    return out


def _via_ytdlp(period: str, extra: str, progress=None):
    days, code = PERIODS[period]
    # busca também nos períodos menores para estimar a idade do vídeo
    codes = [c for p, (d, c) in PERIODS.items() if d <= days]
    age_h = {2: 12, 3: 84, 4: 360}
    jobs = [(q, c) for q in _queries(extra) for c in codes]
    found: dict[str, dict] = {}
    with cf.ThreadPoolExecutor(max_workers=6) as ex:
        futs = {ex.submit(_ytdlp_search, q, c): (q, c) for q, c in jobs}
        for i, f in enumerate(cf.as_completed(futs)):
            q, c = futs[f]
            if progress:
                progress(f"Buscando no YouTube ({i+1}/{len(jobs)})")
            try:
                items = f.result()
            except Exception:
                continue
            for it in items:
                prev = found.get(it["id"])
                it["age_hours"] = age_h[c]
                if prev is None or it["age_hours"] < prev["age_hours"]:
                    found[it["id"]] = it
    return list(found.values())


# ------------------------------------------------- via YouTube Data API ---

def _iso_dur(s):
    m = re.match(r"P(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?", s or "")
    if not m:
        return 0
    d, h, mi, se = (int(x or 0) for x in m.groups())
    return d * 86400 + h * 3600 + mi * 60 + se


def _api_get(endpoint, params):
    params["key"] = os.environ["YOUTUBE_API_KEY"]
    url = f"https://www.googleapis.com/youtube/v3/{endpoint}?" + urllib.parse.urlencode(params)
    with urllib.request.urlopen(url, timeout=30) as r:
        return json.load(r)


def _via_api(period: str, extra: str, progress=None):
    days, _ = PERIODS[period]
    after = (datetime.now(timezone.utc) - timedelta(days=days)).strftime("%Y-%m-%dT%H:%M:%SZ")
    ids = []
    for i, q in enumerate(_queries(extra)):
        if progress:
            progress(f"Consultando a API do YouTube ({i+1})")
        try:
            data = _api_get("search", {
                "part": "id", "type": "video", "q": q, "order": "viewCount", "publishedAfter": after,
                "regionCode": "BR", "relevanceLanguage": "pt", "videoDuration": "long", "maxResults": 25,
            })
        except Exception:
            continue
        ids += [it["id"]["videoId"] for it in data.get("items", [])]
    ids = list(dict.fromkeys(ids))
    out, now = [], datetime.now(timezone.utc)
    for i in range(0, len(ids), 50):
        data = _api_get("videos", {"part": "snippet,statistics,contentDetails", "id": ",".join(ids[i:i + 50])})
        for v in data.get("items", []):
            sn, st = v["snippet"], v.get("statistics", {})
            pub = datetime.fromisoformat(sn["publishedAt"].replace("Z", "+00:00"))
            out.append({
                "id": v["id"], "title": sn["title"], "channel": sn["channelTitle"],
                "views": int(st.get("viewCount", 0)), "likes": int(st.get("likeCount", 0) or 0),
                "comments": int(st.get("commentCount", 0) or 0),
                "duration": _iso_dur(v["contentDetails"].get("duration")),
                "url": f"https://www.youtube.com/watch?v={v['id']}",
                "thumbnail": (sn.get("thumbnails", {}).get("high") or sn.get("thumbnails", {}).get("default") or {}).get("url", ""),
                "published": sn["publishedAt"], "age_hours": max(1.0, (now - pub).total_seconds() / 3600),
                "live_status": sn.get("liveBroadcastContent"),
            })
    return out


# ------------------------------------------------------------ ranking ---

AI_SYSTEM = """Você é estrategista de conteúdo de cortes para TikTok no Brasil.
Recebe uma lista de episódios de podcasts/mesacasts/entrevistas que estão em alta no YouTube e avalia
o POTENCIAL DE CORTES de cada um: chance de render vários trechos fortes (polêmica, histórias, humor,
revelações, convidados famosos ou em evidência, assuntos do momento) que viralizam no TikTok.
Considere também se o assunto está repercutindo agora. Seja exigente e honesto.
Para cada vídeo: cut_score de 0 a 100, reason (1 frase) e angles (2 a 4 ideias de cortes prováveis,
bem curtas). Responda em português do Brasil."""

AI_SCHEMA = {
    "type": "object",
    "properties": {"videos": {"type": "array", "items": {
        "type": "object",
        "properties": {"id": {"type": "string"}, "cut_score": {"type": "integer"},
                       "reason": {"type": "string"},
                       "angles": {"type": "array", "items": {"type": "string"}}},
        "required": ["id", "cut_score", "reason", "angles"], "additionalProperties": False}}},
    "required": ["videos"], "additionalProperties": False,
}


def _fmt_n(n):
    return f"{n/1e6:.1f} mi" if n >= 1e6 else f"{n/1e3:.0f} mil" if n >= 1e3 else str(n)


def suggest(period: str = "semana", extra: str = "", limit: int = 24, use_ai: bool = True,
            progress=None):
    period = period if period in PERIODS else "semana"
    key = (period, extra.strip().lower(), use_ai)
    hit = _cache.get(key)
    if hit and time.time() - hit[0] < 20 * 60:
        return hit[1]

    source = "YouTube Data API (Brasil)" if os.environ.get("YOUTUBE_API_KEY") else "Busca do YouTube"
    try:
        items = _via_api(period, extra, progress) if os.environ.get("YOUTUBE_API_KEY") else []
    except Exception:
        items = []
    if not items:
        source = "Busca do YouTube"
        items = _via_ytdlp(period, extra, progress)

    items = [
        it for it in items
        if it["duration"] >= 20 * 60
        and it.get("live_status") not in ("is_live", "is_upcoming", "live", "upcoming")
        and "#shorts" not in it["title"].lower()
        and "corte" not in it["channel"].lower()           # canais de cortes não são a fonte
        and looks_portuguese(it["title"] + " " + it["channel"])
        and it["views"] > 0
    ]
    for it in items:
        it["velocity"] = it["views"] / max(it["age_hours"], 6)
        eng = ((it["likes"] or 0) + 3 * (it["comments"] or 0)) / it["views"] if it["likes"] is not None else 0
        it["trend_score"] = math.log10(it["velocity"] + 1) * 25 + min(10, eng * 200)
        it["views_txt"] = _fmt_n(it["views"])
        it["velocity_txt"] = _fmt_n(int(it["velocity"])) + "/h"
        it["age_txt"] = (f"há {int(it['age_hours'])} h" if it["age_hours"] < 48
                         else f"há {int(it['age_hours'] // 24)} dias")
        if it["published"] is None:
            it["age_txt"] = {12: "hoje", 84: "nesta semana", 360: "neste mês"}[int(it["age_hours"])]
    items.sort(key=lambda x: -x["trend_score"])
    items = items[: max(limit, 30)]

    analysis = "tendência (visualizações por hora)"
    if use_ai and items:
        from .highlights import claude_available, claude_json

        if claude_available():
            if progress:
                progress("IA avaliando o potencial de cortes")
            lst = "\n".join(
                f"- id={it['id']} | {it['title']} | canal: {it['channel']} | {it['views_txt']} views "
                f"| {it['age_txt']} | {int(it['duration']//60)} min" for it in items)
            try:
                data = claude_json(AI_SYSTEM, f"Data de hoje: {datetime.now():%d/%m/%Y}\n\n{lst}", AI_SCHEMA,
                                   max_tokens=16000)
                by_id = {v["id"]: v for v in (data or {}).get("videos", [])}
                for it in items:
                    v = by_id.get(it["id"])
                    if v:
                        it["cut_score"] = int(v["cut_score"])
                        it["reason"] = v["reason"]
                        it["angles"] = v["angles"][:4]
                if by_id:
                    analysis = "tendência + potencial de cortes (IA)"
                    top = max(it["trend_score"] for it in items) or 1
                    items.sort(key=lambda x: -(0.5 * x["trend_score"] / top * 100 + 0.5 * x.get("cut_score", 50)))
            except Exception:
                pass

    result = {"source": source, "analysis": analysis, "period": period,
              "updated": datetime.now().strftime("%d/%m %H:%M"), "items": items[:limit]}
    _cache[key] = (time.time(), result)
    return result
