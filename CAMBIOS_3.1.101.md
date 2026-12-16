# Contraplano 3.1.101 — Cambios

Versión en prueba. Reemplaza el humanizador del sitio (que gastaba tokens) por redacción con IA local (Ollama), y mejora la descarga de noticias.

## Lo que se pidió

1. Reemplazar el trabajo del humanizador por Ollama local.
2. Arreglar el prompt, la estructura y la generación de la nota.
3. Sin expresiones del castellano de España.
4. Sin "histórico", "impactante" ni "increíble", tampoco en el SEO.
5. Mínimo 600 palabras.
6. Incluir en la app el trabajo de SEO que hacía el humanizador.
7. No modificar el paso a WordPress (salvo lo indicado abajo).

## Cambios

### Redactor local nuevo — `Contraplano_Redactor.py` (archivo nuevo)

- Escribe la nota con 4 a 6 secciones con subtítulos, en español de Chile y con tono informativo.
- Bloquea "histórico", "impactante", "increíble", muletillas de IA y expresiones de España en el texto, el titular y el SEO.
- **Verificación de datos:** compara cada oración y el titular con la noticia original y quita lo que no está respaldado (datos, cifras, reacciones o consecuencias inventadas).
- Evita calificativos y suposiciones ("escándalo", "podría", "es probable") cuando el original no los usa.
- **Mínimo 600 palabras:** si falta largo, amplía con datos del original y explicaciones generales de las instituciones nombradas, con su propio verificador.
- **SEO:** palabra clave (el tema de la nota, en el primer 10 % del texto y en un subtítulo), palabras secundarias, título SEO, slug y meta descripción.
- **Densidad de la palabra clave:** si queda bajo 1 %, reescribe algunas oraciones para incluirla, sin cambiar sus cifras ni su sentido.
- El titular puede ser llamativo, pero sin las palabras prohibidas.

### Preparador — `Contraplano_Preparar_Noticia.py`

- El botón "Enviar al humanizador" pasa a llamarse **"Redactar con IA local"**. La nota redactada entra a WordPress por el mismo camino que una noticia manual.
- Si la nota queda bajo 600 palabras o no se pudo verificar, avisa y la deja como borrador (sin publicar ni MRC).
- Guarda una copia de la nota y sus datos SEO en `nota_redactada.txt`, en la carpeta de la imagen.
- **Descarga de noticias:**
  - Si un sitio bloquea la descarga (error 403) o entrega una página sin la noticia, reintenta con el `curl` de Windows.
  - Reconoce párrafos marcados como tales (por ejemplo, La Tercera) y ya no confunde el bloque del autor con el cuerpo.
  - Si la página no muestra el texto, usa el texto que los diarios publican para buscadores (`articleBody`).
  - Quita el nombre del sitio del título ("Titular - La Tercera").
  - Identificación de navegador completa (antes estaba incompleta).

### Ventana de revisión y enlaces — `Contraplano_Enlaces.py` (archivo nuevo)

- Antes de enviar a WordPress se abre una ventana con la nota para revisarla.
- Quien publica selecciona una frase, pulsa "Agregar enlace" y pega la dirección. "Quitar enlace" lo elimina y "Cancelar" no envía nada.
- No permite enlaces en subtítulos, enlaces cruzados ni direcciones inválidas.

### Extensión del navegador (cambios mínimos en el paso a WordPress)

- `content.js` y `background.js`: se quitaron "impactante", "histórico" e "increíble" de las palabras que el paso de Rank Math usaba en el título SEO.
- `background.js`: convierte `[frase](https://…)` en un enlace real, igual que ya hacía con `## subtítulo` y `**negrita**`. Las notas sin enlaces quedan igual que antes.

### Otros

- Versión 3.1.101 en `Contraplano_version.json`, `manifest.json`, `bootstrap.js` y `content.js`.
- `LEEME_Preparador_Contraplano.txt` explica las novedades.

## Estado de las pruebas

| Prueba | Estado |
|---|---|
| Redactor con Ollama real (9b) | ✅ 624 palabras, verificada, sin palabras prohibidas |
| Densidad de palabra clave | ⚠️ Corregida después de la última prueba real; falta probarla con Ollama |
| Descarga: apuntesyviajes.com y La Tercera | ✅ |
| Ventana de enlaces | ✅ Probada en simulación; falta probarla en la app real |
| Flujo completo hasta el borrador de WordPress | ⏳ Pendiente |

## Pendiente

- **Tiempo:** en un notebook sin tarjeta de video, una nota tarda entre 20 y 40 minutos con el modelo 9b. Falta decidir si se usa el modelo 4b, un "modo rápido" o una IA en la nube con plan gratuito (Gemini o Groq), con Ollama como respaldo.
- **Canal de actualizaciones:** las apps se actualizan desde `eliaz9toon/contraplano-actualizaciones`, no desde este repositorio. Para distribuir esta versión hay que publicarla allá, o cambiar la dirección en `Contraplano_Actualizar.py`.
