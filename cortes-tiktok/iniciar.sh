#!/usr/bin/env bash
# Mac / Linux: rode com  ./iniciar.sh
cd "$(dirname "$0")"
command -v ffmpeg >/dev/null || { echo "[!] Instale o ffmpeg (Mac: brew install ffmpeg | Linux: sudo apt install ffmpeg)"; exit 1; }
command -v deno >/dev/null || command -v node >/dev/null || { echo "[!] Instale o Deno (Mac: brew install deno) ou Node.js — o YouTube exige"; exit 1; }
if [ ! -d .venv ]; then
  echo "Primeira execução: instalando o sistema, aguarde alguns minutos..."
  python3 -m venv .venv && .venv/bin/pip install --upgrade pip && .venv/bin/pip install -r requirements.txt || exit 1
fi
.venv/bin/pip install -q -r requirements.txt
.venv/bin/pip install -q -U "yt-dlp[default]"   # o YouTube muda sempre; mantém o downloader atualizado
exec .venv/bin/python app.py
