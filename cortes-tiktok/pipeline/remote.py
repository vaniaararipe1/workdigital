"""Modo celular: link https seguro (Cloudflare Tunnel) + acesso protegido por senha.

O computador continua fazendo todo o trabalho (o YouTube bloqueia servidores na nuvem);
o celular só acessa a interface pelo link, de qualquer lugar.
"""
from __future__ import annotations

import json
import re
import secrets
import shutil
import subprocess
import threading
import time
from pathlib import Path

from . import config

STATE = {"url": "", "status": "desligado", "error": ""}
_SESS_FILE = config.OUTPUT_DIR / ".sessoes.json"
_PIN_FILE = config.OUTPUT_DIR / ".senha"
_lock = threading.Lock()
_fails: list[float] = []


# ------------------------------------------------------------- senha ---
def get_pin() -> str:
    import os

    env = os.environ.get("CORTES_SENHA", "").strip()
    if env:
        return env
    if _PIN_FILE.exists():
        return _PIN_FILE.read_text().strip()
    pin = f"{secrets.randbelow(10**6):06d}"
    _PIN_FILE.write_text(pin)
    return pin


def _sessions() -> dict:
    try:
        return json.loads(_SESS_FILE.read_text())
    except Exception:
        return {}


def new_session() -> str:
    tok = secrets.token_urlsafe(32)
    with _lock:
        s = _sessions()
        s[tok] = time.time()
        _SESS_FILE.write_text(json.dumps(s))
    return tok


def valid_session(tok: str | None) -> bool:
    return bool(tok) and tok in _sessions()


def check_pin(pin: str) -> tuple[bool, str]:
    """Confere a senha, com trava contra tentativas em massa."""
    now = time.time()
    with _lock:
        _fails[:] = [t for t in _fails if now - t < 600]
        if len(_fails) >= 10:
            return False, "Muitas tentativas erradas. Espere 10 minutos."
        if secrets.compare_digest(pin.strip(), get_pin()):
            return True, ""
        _fails.append(now)
    return False, "Senha incorreta."


def is_remote(request) -> bool:
    """Acesso que não veio do próprio computador (túnel ou rede) precisa de senha."""
    if request.headers.get("cf-connecting-ip") or request.headers.get("cf-ray"):
        return True
    host = (request.headers.get("host") or "").split(":")[0].lower()
    client = request.client.host if request.client else ""
    return not (host in ("localhost", "127.0.0.1", "::1") and client in ("127.0.0.1", "::1"))


# ------------------------------------------------------------ túnel ---
def find_cloudflared() -> str | None:
    import os

    for name in ("cloudflared", "cloudflared.exe"):
        p = shutil.which(name)
        if p:
            return p
    local = config.BASE_DIR / ("cloudflared.exe" if os.name == "nt" else "cloudflared")
    return str(local) if local.exists() else None


def start_tunnel(port: int):
    exe = find_cloudflared()
    if not exe:
        STATE.update(status="erro", error="cloudflared não encontrado. Instale (veja o LEIA-ME).")
        return
    STATE.update(status="conectando")

    def run():
        while True:
            proc = subprocess.Popen(
                [exe, "tunnel", "--no-autoupdate", "--url", f"http://127.0.0.1:{port}"],
                stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, errors="ignore")
            for line in proc.stdout:
                m = re.search(r"https://[a-z0-9-]+\.trycloudflare\.com", line)
                if m and STATE["url"] != m.group(0):
                    STATE.update(url=m.group(0), status="ligado", error="")
                    print_banner()
            proc.wait()
            STATE.update(status="reconectando", url="")
            time.sleep(5)

    threading.Thread(target=run, daemon=True).start()


def qr_svg(text: str) -> str:
    import qrcode
    import qrcode.image.svg

    img = qrcode.make(text, image_factory=qrcode.image.svg.SvgPathFillImage, box_size=10, border=2)
    return img.to_string(encoding="unicode")


def print_banner():
    url = STATE["url"]
    print("\n" + "=" * 62)
    print("  📱 MODO CELULAR LIGADO")
    print(f"  Link para abrir no celular:  {url}")
    print(f"  Senha:                       {get_pin()}")
    print("  (ou aponte a câmera do celular para o QR code abaixo)")
    print("=" * 62)
    try:
        import qrcode

        q = qrcode.QRCode(border=1)
        q.add_data(url)
        q.print_ascii(invert=True)
    except Exception:
        pass
    print("Deixe esta janela e o computador ligados enquanto usa no celular.\n")
