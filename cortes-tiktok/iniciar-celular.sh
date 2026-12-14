#!/usr/bin/env bash
# Mac / Linux: ./iniciar-celular.sh  — gera um link https com senha para usar no celular
cd "$(dirname "$0")"
command -v ffmpeg >/dev/null || { echo "[!] Instale o ffmpeg (Mac: brew install ffmpeg | Linux: sudo apt install ffmpeg)"; exit 1; }
command -v deno >/dev/null || command -v node >/dev/null || { echo "[!] Instale o Deno (Mac: brew install deno) ou Node.js"; exit 1; }
command -v cloudflared >/dev/null || [ -x ./cloudflared ] || { echo "[!] Instale o cloudflared (Mac: brew install cloudflared | Linux: veja o LEIA-ME)"; exit 1; }
if [ ! -d .venv ]; then
  echo "Primeira execução: instalando o sistema, aguarde alguns minutos..."
  python3 -m venv .venv && .venv/bin/pip install --upgrade pip || exit 1
fi
.venv/bin/pip install -q -r requirements.txt || exit 1
.venv/bin/pip install -q -U "yt-dlp[default]"
exec .venv/bin/python app.py --celular
