@echo off
chcp 65001 >nul
cd /d "%~dp0"
where ffmpeg >nul 2>nul || (
  echo [!] ffmpeg nao encontrado. Instale com:  winget install Gyan.FFmpeg
  echo     Depois feche e abra esta janela de novo.
  pause & exit /b 1
)
where deno >nul 2>nul || where node >nul 2>nul || (
  echo [!] O YouTube exige Deno ou Node.js. Instale com:  winget install DenoLand.Deno
  pause & exit /b 1
)
if not exist .venv (
  echo Primeira execucao: instalando o sistema, aguarde alguns minutos...
  py -3 -m venv .venv || python -m venv .venv
  .venv\Scripts\python -m pip install --upgrade pip
  .venv\Scripts\pip install -r requirements.txt
)
.venv\Scripts\pip install -q -r requirements.txt
.venv\Scripts\pip install -q -U "yt-dlp[default]"
.venv\Scripts\python app.py
pause
