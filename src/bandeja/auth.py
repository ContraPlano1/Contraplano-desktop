"""Inicio de sesión de la Bandeja Editorial con la identidad de WordPress.

Flujo (loopback + PKCE, sin contraseñas en la app):
  1. Se abre un servidor local en 127.0.0.1 con puerto aleatorio.
  2. El navegador abre wp-admin/admin-post.php?action=cp_bandeja_acceso (WordPress pide acceso si hace falta).
  3. El plugin «Contraplano Bandeja – Acceso» devuelve un código de un solo uso a http://127.0.0.1:<puerto>/bandeja/callback.
  4. La app envía código + verifier al servicio de la bandeja, que lo canjea con WordPress y entrega un token de sesión.

Solo biblioteca estándar (como el resto de Contraplano Desktop). Nunca registra códigos ni tokens.
"""
from __future__ import annotations

import base64
import hashlib
import html
import json
import secrets
import ssl
import threading
import urllib.error
import urllib.parse
import urllib.request
import webbrowser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Callable, Optional

CALLBACK_PATH = "/bandeja/callback"
DEFAULT_TIMEOUT_S = 300


class LoginError(Exception):
    """Error mostrable al usuario (mensaje en español, sin datos sensibles)."""


def _b64url(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).decode("ascii").rstrip("=")


def new_pkce() -> tuple[str, str]:
    verifier = _b64url(secrets.token_bytes(48))          # 64 caracteres
    challenge = _b64url(hashlib.sha256(verifier.encode("ascii")).digest())
    return verifier, challenge


class _CallbackResult:
    def __init__(self) -> None:
        self.event = threading.Event()
        self.code: Optional[str] = None
        self.error: Optional[str] = None


def _make_handler(expected_state: str, result: _CallbackResult):
    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):  # noqa: N802
            parsed = urllib.parse.urlparse(self.path)
            if parsed.path != CALLBACK_PATH:
                self.send_error(404)
                return
            query = urllib.parse.parse_qs(parsed.query)
            state = query.get("state", [""])[0]
            code = query.get("code", [""])[0]
            if result.event.is_set():
                self._page(409, "Este acceso ya se procesó. Puedes cerrar esta pestaña.")
                return
            if not secrets.compare_digest(state.encode(), expected_state.encode()) or not code:
                result.error = "La respuesta de WordPress no corresponde a este intento de acceso."
                self._page(400, "No se pudo completar el acceso. Vuelve a intentarlo desde Contraplano.")
            else:
                result.code = code
                self._page(200, "Acceso recibido. Ya puedes volver a Contraplano Desktop y cerrar esta pestaña.")
            result.event.set()

        def _page(self, status: int, message: str) -> None:
            body = ("<!doctype html><meta charset='utf-8'><title>Bandeja Editorial</title>"
                    "<body style='font:16px system-ui;max-width:440px;margin:15vh auto'>"
                    f"<h1>Bandeja Editorial</h1><p>{html.escape(message)}</p>").encode("utf-8")
            self.send_response(status)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-store")
            self.send_header("Referrer-Policy", "no-referrer")   # que el código no viaje en Referer
            self.end_headers()
            self.wfile.write(body)

        def log_message(self, format, *args):  # noqa: A002 — nunca registrar la URL (lleva el código)
            return

    return Handler


def _post_json(url: str, payload: dict, timeout: float = 20, context: Optional[ssl.SSLContext] = None) -> tuple[int, dict]:
    data = json.dumps(payload).encode("utf-8")
    request = urllib.request.Request(url, data=data, method="POST", headers={"Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(request, timeout=timeout, context=context) as response:
            return response.status, json.loads(response.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as error:
        try:
            return error.code, json.loads(error.read().decode("utf-8") or "{}")
        except ValueError:
            return error.code, {}


def login(wp_base_url: str, service_url: str, open_url: Callable[[str], object] = webbrowser.open,
          timeout_s: float = DEFAULT_TIMEOUT_S, ssl_context: Optional[ssl.SSLContext] = None) -> str:
    """Ejecuta el acceso completo y devuelve el token de sesión de la bandeja."""
    state = secrets.token_urlsafe(32)
    verifier, challenge = new_pkce()
    result = _CallbackResult()
    server = ThreadingHTTPServer(("127.0.0.1", 0), _make_handler(state, result))
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        port = server.server_address[1]
        query = urllib.parse.urlencode({"action": "cp_bandeja_acceso", "state": state, "challenge": challenge, "port": port})
        open_url(f"{wp_base_url.rstrip('/')}/wp-admin/admin-post.php?{query}")
        if not result.event.wait(timeout_s):
            raise LoginError("No se recibió respuesta de WordPress a tiempo. Vuelve a intentarlo.")
        if result.error or not result.code:
            raise LoginError(result.error or "No se pudo completar el acceso.")
        status, body = _post_json(service_url.rstrip("/") + "/api/auth/redeem",
                                  {"code": result.code, "verifier": verifier}, context=ssl_context)
        if status == 200 and isinstance(body.get("token"), str):
            return body["token"]
        raise LoginError(str(body.get("error") or f"El servicio de la bandeja rechazó el acceso (HTTP {status})."))
    finally:
        server.shutdown()
        server.server_close()
