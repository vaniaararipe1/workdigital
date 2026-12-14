"""Cortes TikTok — servidor web local.

Rode:  python app.py   e abra http://localhost:8000
"""
from __future__ import annotations

import os
import shutil
import tempfile
import webbrowser
from pathlib import Path

import uvicorn
from fastapi import FastAPI, File, Form, HTTPException, UploadFile
from fastapi.responses import FileResponse, HTMLResponse
from fastapi.staticfiles import StaticFiles
from pydantic import BaseModel

from pipeline import config, highlights, jobs, trending

app = FastAPI(title="Cortes TikTok")
STATIC = Path(__file__).parent / "static"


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


@app.get("/", response_class=HTMLResponse)
def index():
    return (STATIC / "index.html").read_text(encoding="utf-8")


@app.get("/api/status")
def status():
    return {"ia": highlights.claude_available(), "modelo": config.CLAUDE_MODEL,
            "saida": str(config.OUTPUT_DIR)}


@app.get("/api/sugestoes")
def sugestoes(periodo: str = "semana", termo: str = "", ia: bool = True, atualizar: bool = False):
    if atualizar:
        trending._cache.clear()
    try:
        return trending.suggest(periodo, termo, use_ai=ia)
    except Exception as e:  # noqa: BLE001
        raise HTTPException(502, f"Não foi possível buscar sugestões agora: {str(e)[:200]}")


@app.post("/api/jobs")
def create(job: JobIn):
    url = job.url.strip()
    if not url.startswith("http"):
        raise HTTPException(400, "Cole um link do YouTube (começando com https://).")
    params = job.model_dump(exclude={"url"})
    return {"id": jobs.create_job(params, url=url)}


@app.post("/api/jobs/upload")
async def create_upload(file: UploadFile = File(...), options: str = Form("{}")):
    import json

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
    host = os.environ.get("HOST", "127.0.0.1")
    print(f"\n  Cortes TikTok rodando em  http://localhost:{port}\n")
    if os.environ.get("NO_BROWSER") != "1":
        try:
            webbrowser.open(f"http://localhost:{port}")
        except Exception:
            pass
    uvicorn.run(app, host=host, port=port, log_level="warning")
