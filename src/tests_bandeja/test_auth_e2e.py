"""Prueba de extremo a extremo del acceso: WordPress local + plugin + servicio + cliente.

Requiere (ver server/README.md):
  WP_BASE   WordPress local con el plugin activo y usuarios de prueba (clave en WP_TEST_PASS)
  SERVICE   servicio de la bandeja apuntando a ese WordPress
Uso: WP_BASE=http://127.0.0.1:8088 SERVICE=http://127.0.0.1:8100 WP_TEST_PASS=... python -m unittest tests/test_auth_e2e.py -v
"""
import hashlib
import hmac
import http.cookiejar
import json
import os
import re
import sys
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from bandeja import auth  # noqa: E402

WP_BASE = os.environ.get("WP_BASE", "http://127.0.0.1:8088")
SERVICE = os.environ.get("SERVICE", "http://127.0.0.1:8100")
PASSWORD = os.environ.get("WP_TEST_PASS", "clave-local-123")
SECRET = os.environ.get("WP_SECRET", "")


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class FakeBrowser:
    """Navegador mínimo con cookies: sigue redirecciones de WordPress y entrega el callback al loopback."""

    def __init__(self, login: str, confirm: bool = True, tamper_state: bool = False):
        self.login, self.confirm, self.tamper_state = login, confirm, tamper_state
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), _NoRedirect())
        self.saw_login_form = False
        self.last_callback_url = None

    def _req(self, url, data=None):
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            response = self.opener.open(urllib.request.Request(url, data=body), timeout=15)
            return response.status, response.headers, response.read().decode("utf-8", "replace")
        except urllib.error.HTTPError as error:
            return error.code, error.headers, error.read().decode("utf-8", "replace")

    def open(self, url):
        status, headers, body = self._req(url)
        if status in (301, 302):                               # sin sesión: WordPress manda al acceso
            login_url = urllib.parse.urljoin(url, headers["Location"])
            redirect_to = urllib.parse.parse_qs(urllib.parse.urlparse(login_url).query)["redirect_to"][0]
            self.saw_login_form = True
            self.jar.set_cookie(http.cookiejar.Cookie(0, "wordpress_test_cookie", "WP Cookie check", None, False, "127.0.0.1",
                                                      False, False, "/", True, False, None, False, None, None, {}))
            status, headers, _ = self._req(login_url.split("?")[0], {"log": self.login, "pwd": PASSWORD,
                                                                     "redirect_to": redirect_to, "testcookie": "1"})
            assert status == 302, f"login WP falló: {status}"
            status, headers, body = self._req(urllib.parse.urljoin(url, headers["Location"]))
        assert status == 200 and "Conectar" in body, f"no apareció la confirmación: {status}"
        if not self.confirm:
            return True
        fields = dict(re.findall(r'name="([^"]+)" value="([^"]*)"', body))
        status, headers, _ = self._req(urllib.parse.urljoin(url, "admin-post.php"), fields)
        assert status == 302, f"confirmación sin redirección: {status}"
        callback = headers["Location"]
        assert callback.startswith("http://127.0.0.1:"), "el destino no es loopback"
        if self.tamper_state:
            callback = re.sub(r"state=[^&]+", "state=otro-estado-cualquiera", callback)
        self.last_callback_url = callback
        try:
            urllib.request.urlopen(callback, timeout=10).read()
        except urllib.error.HTTPError as error:   # la app responde 400 si el estado no corresponde
            self.callback_status = error.code
        return True


def api(path, token):
    req = urllib.request.Request(SERVICE + path, headers={"Authorization": f"Bearer {token}"})
    with urllib.request.urlopen(req, timeout=10) as r:
        return json.loads(r.read())


class AccesoE2E(unittest.TestCase):
    def test_practicante_con_bloque_principal(self):
        browser = FakeBrowser("moi.martinez")
        token = auth.login(WP_BASE, SERVICE, open_url=browser.open, timeout_s=20)
        self.assertTrue(browser.saw_login_form)
        me = api("/api/me", token)["user"]
        self.assertEqual(me["wp_login"], "moi.martinez")
        self.assertFalse(me["is_coordinator"])
        sections = api("/api/dashboard", token)["sections"]
        self.assertEqual([(s["name"], s["is_primary"]) for s in sections], [("Zapallar", 1)])

    def test_reutiliza_sesion_de_wordpress(self):
        browser = FakeBrowser("Joha.martinez")
        auth.login(WP_BASE, SERVICE, open_url=browser.open, timeout_s=20)
        browser.saw_login_form = False
        token = auth.login(WP_BASE, SERVICE, open_url=browser.open, timeout_s=20)
        self.assertFalse(browser.saw_login_form, "la segunda vez no debe pedir la contraseña")
        self.assertEqual(api("/api/dashboard", token)["sections"][0]["name"], "Quintero")

    def test_bloque_principal_y_segundo(self):
        token = auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("FranciscoCarrasco").open, timeout_s=20)
        sections = {s["name"]: s["is_primary"] for s in api("/api/dashboard", token)["sections"]}
        self.assertEqual(sections, {"Legislativas": 1, "Nacional": 0})

    def test_coordinador_sin_bloques(self):
        token = auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("e.contreras").open, timeout_s=20)
        me = api("/api/me", token)["user"]
        self.assertTrue(me["is_coordinator"])
        self.assertEqual(api("/api/dashboard", token)["sections"], [])

    def test_usuario_fuera_del_piloto(self):
        with self.assertRaisesRegex(auth.LoginError, "no está habilitada para el piloto"):
            auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("externo.prueba").open, timeout_s=20)

    def test_estado_manipulado(self):
        with self.assertRaisesRegex(auth.LoginError, "no corresponde"):
            auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("moi.martinez", tamper_state=True).open, timeout_s=20)

    def test_sin_confirmar_vence(self):
        with self.assertRaisesRegex(auth.LoginError, "a tiempo"):
            auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("moi.martinez", confirm=False).open, timeout_s=2)

    def test_codigo_reusado_o_verifier_ajeno(self):
        captured = {}
        real_post = auth._post_json

        def spy(url, payload, **kw):
            captured.update(payload)
            return real_post(url, payload, **kw)

        auth._post_json = spy
        try:
            auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("moi.martinez").open, timeout_s=20)
        finally:
            auth._post_json = real_post
        status, body = auth._post_json(SERVICE + "/api/auth/redeem", captured)
        self.assertEqual(status, 401, "un código ya canjeado no debe servir dos veces")

        # Código nuevo pero canjeado con otro verifier (PKCE)
        captured.clear()
        def spy_wrong(url, payload, **kw):
            captured.update(payload)
            return real_post(url, {"code": payload["code"], "verifier": auth.new_pkce()[0]}, **kw)
        auth._post_json = spy_wrong
        try:
            with self.assertRaises(auth.LoginError):
                auth.login(WP_BASE, SERVICE, open_url=FakeBrowser("moi.martinez").open, timeout_s=20)
        finally:
            auth._post_json = real_post
        status, _ = auth._post_json(SERVICE + "/api/auth/redeem", captured)
        self.assertEqual(status, 401, "tras un intento fallido el código queda invalidado")

    def test_endpoint_wp_exige_firma(self):
        body = json.dumps({"code": "a" * 43, "verifier": "b" * 64})
        req = urllib.request.Request(WP_BASE + "/wp-json/contraplano-bandeja/v1/redeem", data=body.encode(), method="POST",
                                     headers={"Content-Type": "application/json", "X-Bandeja-Timestamp": str(int(time.time())),
                                              "X-Bandeja-Signature": "0" * 64})
        with self.assertRaises(urllib.error.HTTPError) as ctx:
            urllib.request.urlopen(req, timeout=10)
        self.assertEqual(ctx.exception.code, 401)
        if SECRET:   # firma correcta pero vieja: rechazada
            ts = str(int(time.time()) - 600)
            sig = hmac.new(SECRET.encode(), (ts + "\n" + body).encode(), hashlib.sha256).hexdigest()
            req = urllib.request.Request(req.full_url, data=body.encode(), method="POST",
                                         headers={"Content-Type": "application/json", "X-Bandeja-Timestamp": ts, "X-Bandeja-Signature": sig})
            with self.assertRaises(urllib.error.HTTPError) as ctx:
                urllib.request.urlopen(req, timeout=10)
            self.assertEqual(ctx.exception.code, 401)

    def test_parametros_invalidos(self):
        browser = FakeBrowser("moi.martinez")
        status, _, _ = browser._req(WP_BASE + "/wp-admin/admin-post.php?action=cp_bandeja_acceso&state=x&challenge=y&port=80")
        self.assertEqual(status, 400)


if __name__ == "__main__":
    unittest.main()
