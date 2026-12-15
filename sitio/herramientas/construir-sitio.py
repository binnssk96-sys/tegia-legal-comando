"""Construye el sitio de producción desde el borrador aprobado.

Entrada: sitio/borrador/v2.html (borrador con imágenes incrustadas).
Salida:  sitio/publico/ → se sube tal cual a public_html/
  index.html                 página de inicio
  assets/img/...             imágenes sacadas del borrador (con nombre según su origen en sitio/marca)
  assets/js/formulario.js    formulario seguro (copia de formulario/cliente/formulario.js)
  favicon.svg

Uso: python3 -I sitio/herramientas/construir-sitio.py
"""
import base64
import hashlib
import pathlib
import re
import shutil

RAIZ = pathlib.Path(__file__).resolve().parents[2]
BORRADOR = RAIZ / "sitio/borrador/v2.html"
SALIDA = RAIZ / "sitio/publico"
DOMINIO = "https://www.tegialegal.com"

html = BORRADOR.read_text(encoding="utf-8")

# --- 1. Imágenes incrustadas → archivos ---------------------------------------------------------
conocidas = {}
for f in (RAIZ / "sitio/marca").rglob("*"):
    if f.is_file() and f.suffix.lower() in (".jpg", ".jpeg", ".png", ".svg"):
        conocidas[hashlib.sha256(f.read_bytes()).hexdigest()] = f.stem
EXT = {"image/jpeg": ".jpg", "image/png": ".png", "image/svg+xml": ".svg", "image/webp": ".webp"}

if SALIDA.exists():
    shutil.rmtree(SALIDA)
(SALIDA / "assets/img").mkdir(parents=True)
(SALIDA / "assets/js").mkdir(parents=True)
# Imágenes de los correos (plantilla de SendGrid y firma de Gmail): se sirven en /assets/img/correo/
shutil.copytree(RAIZ / "sitio/marca/correo", SALIDA / "assets/img/correo")

nombres = {}
def a_archivo(m):
    tipo, datos = m.group(1), m.group(2)
    bruto = base64.b64decode(datos)
    huella = hashlib.sha256(bruto).hexdigest()
    if huella not in nombres:
        base = conocidas.get(huella, "img-" + huella[:10])
        nombres[huella] = f"/assets/img/{base}{EXT.get(tipo, '.bin')}"
        (SALIDA / nombres[huella].lstrip("/")).write_bytes(bruto)
    return nombres[huella]

html = re.sub(r"data:(image/[a-z+]+);base64,([A-Za-z0-9+/=]+)", a_archivo, html)

# Fotos reducidas que no están en sitio/marca: se nombran por la sección donde aparecen
for patron, nombre in [(r'<div class="about-media">\s*<img src="(/assets/img/img-[^"]+)"', "foto-nosotros"),
                       (r'<div class="diag-photo"><img src="(/assets/img/img-[^"]+)"', "foto-diagnostico")]:
    m = re.search(patron, html)
    if m:
        viejo = m.group(1); nuevo = f"/assets/img/{nombre}" + pathlib.Path(viejo).suffix
        (SALIDA / viejo.lstrip("/")).rename(SALIDA / nuevo.lstrip("/"))
        html = html.replace(viejo, nuevo)
        nombres = {k: (nuevo if v == viejo else v) for k, v in nombres.items()}

# --- 2. Formulario real ---------------------------------------------------------------------------
def una_vez(viejo, nuevo):
    global html
    assert html.count(viejo) == 1, ("no está o se repite", viejo[:70], html.count(viejo))
    html = html.replace(viejo, nuevo)

una_vez('<form onsubmit="return fakeSubmit(event)" id="form-diagnostico">', '<form id="form-diagnostico">')
m = re.search(r"\nfunction fakeSubmit\(e\)\{.*?\n\}\n", html, re.S)
assert m, "no encontré fakeSubmit"
html = html[:m.start()] + "\n" + html[m.end():]
shutil.copy(RAIZ / "formulario/cliente/formulario.js", SALIDA / "assets/js/formulario.js")
version_js = re.search(r"VERSION_TEXTOS = '([^']+)'", (SALIDA / "assets/js/formulario.js").read_text(encoding="utf-8")).group(1)
version_php = re.search(r"VERSION_ACTUAL = '([^']+)'", (RAIZ / "formulario/app/src/Textos.php").read_text(encoding="utf-8")).group(1)
assert version_js == version_php, "formulario.js y Textos.php tienen versiones distintas"
# Scripts en línea → /assets/js/sitio.js (la política de seguridad no permite código dentro del HTML)
en_linea = [m for m in re.finditer(r"<script>(.*?)</script>", html, re.S)]
assert len(en_linea) == 1, f"esperaba 1 script en línea, hay {len(en_linea)}"
(SALIDA / "assets/js/sitio.js").write_text("// Generado desde sitio/borrador/v2.html por construir-sitio.py\n" + en_linea[0].group(1).strip() + "\n", encoding="utf-8")
html = html[:en_linea[0].start()] + html[en_linea[0].end():]
una_vez("</body>", '<script src="/assets/js/sitio.js" defer></script>\n<script src="/assets/js/formulario.js" defer></script>\n</body>')
assert not re.search(r"<script>(?!\s*$)", html), "quedó código en línea"

# --- 3. Enlaces legales ---------------------------------------------------------------------------
una_vez('<a href="#legal" id="legal">Aviso de privacidad</a><a href="#legal">Política de tratamiento de datos</a>',
        '<a href="/politica-de-tratamiento-de-datos/">Política de tratamiento de datos</a>')
assert 'href="#legal"' not in html, "quedan enlaces a #legal"

# --- 4. Cabecera para buscadores y redes ----------------------------------------------------------
foto = nombres.get(hashlib.sha256((RAIZ / "sitio/marca/fotos/foto-10.jpg").read_bytes()).hexdigest(), "")
descripcion = ("Firma de abogados en derecho empresarial: laboral, corporativo, contratos, propiedad intelectual, "
               "tecnología y criptoactivos. Primer diagnóstico sin costo y respuesta en menos de 24 horas.")
cabecera = f"""<title>Tegia Legal · Abogados en derecho empresarial</title>
<meta name="description" content="{descripcion}">
<link rel="canonical" href="{DOMINIO}/">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<meta name="theme-color" content="#111312">
<meta property="og:type" content="website">
<meta property="og:locale" content="es_CO">
<meta property="og:site_name" content="Tegia Legal">
<meta property="og:title" content="Tegia Legal · Abogados en derecho empresarial">
<meta property="og:description" content="{descripcion}">
<meta property="og:url" content="{DOMINIO}/">
<meta property="og:image" content="{DOMINIO}{foto}">
<script type="application/ld+json">{{"@context":"https://schema.org","@type":"LegalService","name":"Tegia Legal","url":"{DOMINIO}/","email":"info@tegialegal.com","telephone":"+57 304 683 0354","areaServed":"CO","address":{{"@type":"PostalAddress","addressLocality":"Envigado","addressRegion":"Antioquia","addressCountry":"CO"}},"sameAs":["https://instagram.com/tegialegal","https://facebook.com/tegialegal","https://www.linkedin.com/company/tegialegal/","https://www.linkedin.com/in/mariacamilaramirez/"]}}</script>"""
una_vez("<title>Sitio Tegia Legal</title>", cabecera)

# Favicon: el caballo del manual
shutil.copy(RAIZ / "sitio/marca/icono-caballo.svg", SALIDA / "favicon.svg")

(SALIDA / "index.html").write_text(html, encoding="utf-8")
print("index.html:", len(html.encode()) // 1024, "KB | imágenes:", len(nombres))
for n in sorted(nombres.values()):
    print("  ", n, (SALIDA / n.lstrip("/")).stat().st_size // 1024, "KB")

# robots.txt y sitemap.xml: solo las páginas públicas. El panel, el portal y el formulario quedan fuera
# (además envían "noindex"). Fechas = última modificación real de cada página fuente en el repositorio.
import datetime as _dt
def _fecha(ruta):
    return _dt.date.fromtimestamp((RAIZ / ruta).stat().st_mtime).isoformat()
paginas = [("/", "sitio/borrador/v2.html", "1.0"),
           ("/diagnostico/", "sitio/diagnostico/index.html", "0.8"),
           ("/politica-de-tratamiento-de-datos/", "sitio/politica/index.html", "0.3")]
(SALIDA / "robots.txt").write_text(
    "User-agent: *\n"
    "Disallow: /panel/\n"
    "Disallow: /portal/\n"
    "Disallow: /formulario/\n"
    "\n"
    f"Sitemap: {DOMINIO}/sitemap.xml\n", encoding="utf-8")
(SALIDA / "sitemap.xml").write_text(
    '<?xml version="1.0" encoding="UTF-8"?>\n'
    '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n'
    + "".join(f"  <url><loc>{DOMINIO}{u}</loc><lastmod>{_fecha(f)}</lastmod><priority>{p}</priority></url>\n"
              for u, f, p in paginas)
    + "</urlset>\n", encoding="utf-8")
print("robots.txt y sitemap.xml:", len(paginas), "páginas")
