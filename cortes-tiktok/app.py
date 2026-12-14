"""Cortes TikTok — servidor web.

No computador:   python app.py            -> http://localhost:8000
Modo celular:    python app.py --celular  -> gera um link https com senha para usar no celular
"""
from __future__ import annotations

import json
import os
import shutil
import sys
import tempfile
import threading
import webbrowser
from pathlib import Path

import uvicorn
from fastapi import FastAPI, File, Form, HTTPException, Request, UploadFile
from fastapi.responses import FileResponse, HTMLResponse, JSONResponse, RedirectResponse, Response
from fastapi.staticfiles import StaticFiles
from pydantic import BaseModel

from pipeline import config, highlights, jobs, remote, trending

app = FastAPI(title="Cortes TikTok")
STATIC = Path(__file__).parent / "static"
COOKIE = "cortes_sessao"
PUBLIC = {"/login", "/manifest.webmanifest", "/sw.js", "/icon-192.png", "/icon-512.png",
          "/apple-touch-icon.png"}


@app.middleware("http")
async def auth(request: Request, call_next):
    """Quem acessa de fora do computador (celular) precisa da senha."""
    if request.url.path in PUBLIC or not remote.is_remote(request):
        return await call_next(request)
    if remote.valid_session(request.cookies.get(COOKIE)):
        return await call_next(request)
    if request.url.path.startswith("/api/"):
        return JSONResponse({"detail": "Faça login"}, status_code=401)
    return RedirectResponse("/login")


class JobIn(BaseModel):
    url: str
    num_clips: int | None = None
    mode: str | None = None
    transcription: str | None = None
    whisper_model: str | None = None
    language: str | None = None
    layout: str | None = None
    hook_overlay: bool | None = None
    download: str | None = None


@app.on_event("startup")
def _startup():
    jobs.start_worker()


# --------------------------------------------------------------- páginas ---
@app.get("/", response_class=HTMLResponse)
def index():
    return (STATIC / "index.html").read_text(encoding="utf-8")


@app.get("/login", response_class=HTMLResponse)
def login_page():
    return (STATIC / "login.html").read_text(encoding="utf-8")


@app.post("/login")
def login(senha: str = Form(...)):
    ok, msg = remote.check_pin(senha)
    if not ok:
        return JSONResponse({"detail": msg}, status_code=401)
    resp = JSONResponse({"ok": True})
    resp.set_cookie(COOKIE, remote.new_session(), max_age=60 * 60 * 24 * 365, httponly=True,
                    secure=True, samesite="lax")
    return resp


@app.get("/manifest.webmanifest")
def manifest():
    return Response(json.dumps({
        "name": "Cortes TikTok", "short_name": "Cortes", "start_url": "/", "display": "standalone",
        "background_color": "#0d0d12", "theme_color": "#0d0d12", "lang": "pt-BR",
        "icons": [{"src": "/icon-192.png", "sizes": "192x192", "type": "image/png"},
                  {"src": "/icon-512.png", "sizes": "512x512", "type": "image/png", "purpose": "any maskable"}],
    }), media_type="application/manifest+json")


@app.get("/sw.js")
def sw():
    # service worker mínimo: permite instalar como app (não guarda vídeos em cache)
    return Response("self.addEventListener('fetch', () => {});", media_type="application/javascript")


@app.get("/icon-192.png")
@app.get("/icon-512.png")
@app.get("/apple-touch-icon.png")
def icon(request: Request):
    name = request.url.path.strip("/")
    size = 512 if "512" in name else 192 if "192" in name else 180
    return FileResponse(_icon(size), media_type="image/png")


def _icon(size: int) -> Path:
    p = config.OUTPUT_DIR / f".icon-{size}.png"
    if not p.exists():
        from PIL import Image, ImageDraw, ImageFont

        img = Image.new("RGB", (size, size), (13, 13, 18))
        d = ImageDraw.Draw(img)
        d.rounded_rectangle([size * .12, size * .12, size * .88, size * .88], radius=size * .18, fill=(254, 44, 85))
        f = ImageFont.truetype(str(config.FONT_TITLE), int(size * .42))
        d.text((size / 2, size / 2), "CT", font=f, fill="white", anchor="mm")
        img.save(p)
    return p


# ------------------------------------------------------------------ API ---
@app.get("/api/status")
def status(request: Request):
    return {"ia": highlights.claude_available(), "modelo": config.CLAUDE_MODEL,
            "saida": str(config.OUTPUT_DIR), "remoto": remote.is_remote(request),
            "celular": {"status": remote.STATE["status"], "url": remote.STATE["url"],
                        "erro": remote.STATE["error"]}}


@app.get("/api/celular")
def celular(request: Request):
    """Link, senha e QR code (só aparece no próprio computador)."""
    if remote.is_remote(request):
        raise HTTPException(403)
    url = remote.STATE["url"]
    return {**remote.STATE, "senha": remote.get_pin(), "qr": remote.qr_svg(url) if url else ""}


_sug = {}  # chave -> {"status", "msg", "result"}


@app.get("/api/sugestoes")
def sugestoes(periodo: str = "semana", termo: str = "", ia: bool = True, atualizar: bool = False):
    """Busca em segundo plano: o navegador consulta até ficar pronto."""
    key = f"{periodo}|{termo.strip().lower()}|{ia}"
    st = _sug.get(key)
    if atualizar and st and st["status"] != "buscando":
        trending._cache.clear()
        st = None
    if st is None:
        st = _sug[key] = {"status": "buscando", "msg": "Começando a busca", "result": None}

        def run():
            try:
                st["result"] = trending.suggest(periodo, termo, use_ai=ia,
                                                progress=lambda m: st.update(msg=m))
                st["status"] = "pronto"
            except Exception as e:  # noqa: BLE001
                st.update(status="erro", msg=f"Não foi possível buscar agora: {str(e)[:200]}")
        threading.Thread(target=run, daemon=True).start()
    return {"status": st["status"], "msg": st["msg"], **(st["result"] or {})}


@app.post("/api/jobs")
def create(job: JobIn):
    url = job.url.strip()
    if not url.startswith("http"):
        raise HTTPException(400, "Cole um link do YouTube (começando com https://).")
    params = job.model_dump(exclude={"url"})
    return {"id": jobs.create_job(params, url=url)}


@app.post("/api/jobs/upload")
async def create_upload(file: UploadFile = File(...), options: str = Form("{}")):
    fd, tmp = tempfile.mkstemp(suffix=Path(file.filename or "video.mp4").suffix)
    with os.fdopen(fd, "wb") as f:
        shutil.copyfileobj(file.file, f, length=8 * 1024 * 1024)
    params = json.loads(options or "{}")
    return {"id": jobs.create_job(params, upload_path=Path(tmp),
                                  upload_name=file.filename or "video.mp4")}


@app.get("/api/jobs")
def list_all():
    return jobs.list_jobs()


@app.get("/api/jobs/{job_id}")
def get(job_id: str):
    j = jobs.get_job(job_id)
    if not j:
        raise HTTPException(404, "Não encontrado")
    j["logs"] = j["logs"][-60:]
    return j


@app.delete("/api/jobs/{job_id}")
def delete(job_id: str):
    if not jobs.delete_job(job_id):
        raise HTTPException(400, "Não é possível apagar agora.")
    return {"ok": True}


@app.get("/api/jobs/{job_id}/zip")
def zip_all(job_id: str):
    j = jobs.get_job(job_id)
    if not j or not j["clips"]:
        raise HTTPException(404, "Sem cortes")
    zp = jobs.build_zip(job_id)
    return FileResponse(zp, filename=f"cortes_{job_id}.zip", media_type="application/zip")


@app.get("/download/{job_id}/{name}")
def download(job_id: str, name: str):
    path = (config.OUTPUT_DIR / job_id / name).resolve()
    if config.OUTPUT_DIR.resolve() not in path.parents or not path.is_file():
        raise HTTPException(404)
    return FileResponse(path, filename=name)


app.mount("/files", StaticFiles(directory=config.OUTPUT_DIR), name="files")


if __name__ == "__main__":
    port = int(os.environ.get("PORT", 8000))
    celular_mode = "--celular" in sys.argv or os.environ.get("CELULAR") == "1"
    print(f"\n  Cortes TikTok rodando em  http://localhost:{port}\n")
    if celular_mode:
        remote.start_tunnel(port)
        print("  Ligando o modo celular… o link aparece aqui e na página em alguns segundos.")
    if os.environ.get("NO_BROWSER") != "1":
        try:
            webbrowser.open(f"http://localhost:{port}")
        except Exception:
            pass
    # o servidor só escuta no próprio computador; o celular chega pelo túnel seguro
    uvicorn.run(app, host="127.0.0.1", port=port, log_level="warning")
