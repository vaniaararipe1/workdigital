@echo off
chcp 65001 >nul
cd /d "%~dp0"
where ffmpeg >nul 2>nul || (
  echo [!] ffmpeg nao encontrado. Instale com:  winget install Gyan.FFmpeg
  pause & exit /b 1
)
where deno >nul 2>nul || where node >nul 2>nul || (
  echo [!] O YouTube exige Deno ou Node.js. Instale com:  winget install DenoLand.Deno
  pause & exit /b 1
)
where cloudflared >nul 2>nul || if not exist cloudflared.exe (
  echo Instalando o cloudflared ^(cria o link seguro para o celular^)...
  winget install --accept-source-agreements --accept-package-agreements Cloudflare.cloudflared
  echo Se apareceu erro acima, feche esta janela e abra de novo.
)
if not exist .venv (
  echo Primeira execucao: instalando o sistema, aguarde alguns minutos...
  py -3 -m venv .venv || python -m venv .venv
  .venv\Scripts\python -m pip install --upgrade pip
)
.venv\Scripts\pip install -q -r requirements.txt
.venv\Scripts\pip install -q -U "yt-dlp[default]"
.venv\Scripts\python app.py --celular
pause
