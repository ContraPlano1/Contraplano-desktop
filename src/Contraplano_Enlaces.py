"""Ventana para revisar la nota y agregar enlaces en las frases que elija quien publica.

La nota se muestra sin las marcas "## " (los subtitulos se ven en negrita). Quien publica selecciona
una frase con el mouse, pulsa "Agregar enlace" y pega la URL. Al enviar, cada enlace se escribe como
[frase](https://...) y la extension de WordPress lo convierte en un enlace real.
"""

import re
import tkinter as tk
from tkinter import messagebox, simpledialog, ttk
from urllib.parse import urlparse

BAD_URL_CHARS = re.compile(r'[\s()\[\]"<>]')


def split_markup(markup):
    """Separa la nota en lineas visibles (sin "## ") y marca cuales son subtitulos."""
    lines, headings = [], set()
    for index, line in enumerate((markup or "").replace("\r\n", "\n").split("\n")):
        if re.match(r"^[ \t]*##[ \t]+", line):
            headings.add(index)
            line = re.sub(r"^[ \t]*##[ \t]+", "", line)
        lines.append(line)
    return "\n".join(lines), headings


def apply_links(text, headings, links):
    """Arma la nota con marcas. links = [(inicio, fin, url)] en caracteres del texto visible.
    Devuelve (markup, texto_plano). El texto plano es lo que la extension compara con la nota."""
    marked = text
    for start, end, url in sorted(links, reverse=True):
        marked = marked[:start] + "[" + marked[start:end] + "](" + url + ")" + marked[end:]
    lines = marked.split("\n")
    markup = "\n".join(("## " + line) if index in headings else line for index, line in enumerate(lines))
    return markup, text.replace("**", "")


def check_url(url):
    url = (url or "").strip()
    parsed = urlparse(url)
    if parsed.scheme not in ("http", "https") or "." not in (parsed.hostname or "") or BAD_URL_CHARS.search(url):
        return "", "El enlace debe empezar con https:// y no puede tener espacios, paréntesis ni corchetes."
    return url, ""


class LinkReview(tk.Toplevel):
    def __init__(self, parent, title, markup):
        super().__init__(parent)
        self.title("Revisa la nota y agrega enlaces")
        self.geometry("820x640")
        self.minsize(600, 420)
        self.transient(parent)
        self.result = None
        self.urls = {}
        self.text_value, self.headings = split_markup(markup)

        frame = ttk.Frame(self, padding=14)
        frame.pack(fill="both", expand=True)
        ttk.Label(frame, text=title, font=("Segoe UI", 13, "bold"), wraplength=780).pack(anchor="w")
        ttk.Label(frame, text="Revisa la nota. Para agregar un enlace (opcional): selecciona con el mouse una frase del texto, "
                              "pulsa «Agregar enlace» y pega la dirección. Rank Math pide al menos un enlace a otro sitio "
                              "y uno a otra nota de Contraplano.", wraplength=780).pack(anchor="w", pady=(6, 10))

        # Botones y contador se empaquetan primero abajo, para que el texto nunca los tape.
        buttons = ttk.Frame(frame)
        buttons.pack(side="bottom", fill="x", pady=(10, 0))
        self.count_label = ttk.Label(frame, text="")
        self.count_label.pack(side="bottom", anchor="w", pady=(8, 0))
        box = ttk.Frame(frame)
        box.pack(fill="both", expand=True)
        self.text = tk.Text(box, wrap="word", font=("Segoe UI", 11), padx=10, pady=8, undo=False)
        scroll = ttk.Scrollbar(box, orient="vertical", command=self.text.yview)
        self.text.configure(yscrollcommand=scroll.set)
        self.text.pack(side="left", fill="both", expand=True)
        scroll.pack(side="right", fill="y")
        self.text.insert("1.0", self.text_value)
        self.text.tag_configure("heading", font=("Segoe UI", 12, "bold"))
        self.text.tag_configure("link", foreground="#1a5fb4", underline=True)
        for index in self.headings:
            self.text.tag_add("heading", f"{index + 1}.0", f"{index + 1}.end")
        # Solo lectura: se puede seleccionar y copiar, pero no escribir.
        self.text.bind("<Key>", self._block_typing)
        self.text.bind("<<Paste>>", lambda event: "break")
        self.text.bind("<<Cut>>", lambda event: "break")

        ttk.Button(buttons, text="Agregar enlace", command=self.add_link).pack(side="left")
        ttk.Button(buttons, text="Quitar enlace", command=self.remove_link).pack(side="left", padx=(8, 0))
        ttk.Button(buttons, text="Enviar a WordPress", command=self.accept).pack(side="right")
        ttk.Button(buttons, text="Cancelar", command=self.cancel).pack(side="right", padx=(0, 8))
        self.protocol("WM_DELETE_WINDOW", self.cancel)
        self._refresh_count()

    @staticmethod
    def _block_typing(event):
        ctrl = bool(event.state & 0x4)
        if ctrl and event.keysym.lower() in ("c", "a"):
            return None
        if event.keysym in ("Left", "Right", "Up", "Down", "Home", "End", "Prior", "Next"):
            return None
        return "break"

    def _offset(self, index):
        return int(self.text.count("1.0", index, "chars")[0] or 0) if self.text.compare(index, ">", "1.0") else 0

    def _refresh_count(self):
        total = len(self.urls)
        self.count_label.configure(text="Sin enlaces." if not total else f"Enlaces agregados: {total}.")

    def add_link(self):
        try:
            start, end = self.text.index("sel.first"), self.text.index("sel.last")
        except tk.TclError:
            messagebox.showinfo("Selecciona una frase", "Primero selecciona con el mouse la frase que llevará el enlace.", parent=self)
            return
        phrase = self.text.get(start, end)
        line = int(start.split(".")[0]) - 1
        if not phrase.strip() or "\n" in phrase:
            messagebox.showinfo("Selección no válida", "Selecciona una frase dentro de un mismo párrafo.", parent=self)
            return
        if line in self.headings:
            messagebox.showinfo("Selección no válida", "Los enlaces van en el texto, no en los subtítulos.", parent=self)
            return
        if "[" in phrase or "]" in phrase or set(self.text.tag_names(start)) & set(self.urls) \
                or any(self.text.tag_nextrange(tag, start, end) for tag in self.urls):
            messagebox.showinfo("Selección no válida", "Esa frase ya tiene un enlace o se cruza con otro. Quítalo primero.", parent=self)
            return
        # Recortar espacios de los bordes de la seleccion.
        while self.text.get(start) == " ":
            start = self.text.index(f"{start}+1c")
        while self.text.get(f"{end}-1c") == " ":
            end = self.text.index(f"{end}-1c")
        url = simpledialog.askstring("Agregar enlace", f"Pega la dirección para:\n«{self.text.get(start, end)}»", parent=self)
        if url is None:
            return
        url, error = check_url(url)
        if error:
            messagebox.showerror("Enlace no válido", error, parent=self)
            return
        tag = f"enlace{len(self.urls) + 1}_{self._offset(start)}"
        self.urls[tag] = url
        self.text.tag_add(tag, start, end)
        self.text.tag_add("link", start, end)
        self.text.tag_remove("sel", "1.0", "end")
        self._refresh_count()

    def remove_link(self):
        try:
            index = self.text.index("sel.first")
        except tk.TclError:
            index = self.text.index("insert")
        for tag in list(self.urls):
            if tag in self.text.tag_names(index):
                ranges = self.text.tag_ranges(tag)
                self.text.tag_remove("link", ranges[0], ranges[1])
                self.text.tag_delete(tag)
                del self.urls[tag]
                self._refresh_count()
                return
        messagebox.showinfo("Quitar enlace", "Haz clic sobre una frase con enlace (en azul) y vuelve a pulsar «Quitar enlace».", parent=self)

    def links(self):
        found = []
        for tag, url in self.urls.items():
            ranges = self.text.tag_ranges(tag)
            if ranges:
                found.append((self._offset(ranges[0]), self._offset(ranges[1]), url))
        return found

    def accept(self):
        self.result = apply_links(self.text_value, self.headings, self.links())
        self.destroy()

    def cancel(self):
        if self.urls and not messagebox.askyesno("Cancelar", "¿Cancelar el envío? Se perderán los enlaces agregados.", parent=self):
            return
        self.result = None
        self.destroy()


def review_links(parent, title, markup):
    """Abre la ventana y espera. Devuelve (markup_con_enlaces, texto_plano) o None si se cancela."""
    window = LinkReview(parent, title, markup)
    window.grab_set()
    window.focus_set()
    parent.wait_window(window)
    return window.result
