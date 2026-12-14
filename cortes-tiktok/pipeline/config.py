"""Configurações gerais do sistema de cortes."""
import os
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent.parent
FONTS_DIR = BASE_DIR / "fonts"
OUTPUT_DIR = Path(os.environ.get("CORTES_OUTPUT_DIR", BASE_DIR / "saida"))
OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

# Fontes usadas nas thumbs e legendas (licença OFL, incluídas na pasta fonts/)
FONT_TITLE = FONTS_DIR / "Anton-Regular.ttf"
FONT_CAPTION = FONTS_DIR / "Montserrat-Black.ttf"
FONT_CAPTION_NAME = "Montserrat Black"
FONT_TITLE_NAME = "Anton"

# Modelo do Claude usado para escolher os melhores trechos
CLAUDE_MODEL = os.environ.get("CLAUDE_MODEL", "claude-opus-5-5")

# Saída vertical para TikTok
OUT_W, OUT_H, OUT_FPS = 1080, 1920, 30

# yt-dlp: para vídeos que pedem login/idade, use cookies do navegador
# ex.: YTDLP_COOKIES_FROM_BROWSER=chrome  (ou firefox, edge, brave...)
YTDLP_COOKIES_FROM_BROWSER = os.environ.get("YTDLP_COOKIES_FROM_BROWSER", "").strip()
YTDLP_COOKIES_FILE = os.environ.get("YTDLP_COOKIES_FILE", "").strip()

DEFAULTS = {
    "num_clips": 0,          # 0 = automático (conforme a duração do vídeo)
    "min_dur": 25,
    "max_dur": 75,
    "mode": "auto",          # auto | ia | heuristica
    "transcription": "auto", # auto (legenda do YouTube, senão Whisper) | whisper
    "whisper_model": "small",
    "language": "pt",
    "layout": "auto",        # auto | rosto | desfoque
    "subtitles": True,
    "hook_overlay": True,
    "download": "trechos",   # trechos (só baixa os cortes) | completo
}
