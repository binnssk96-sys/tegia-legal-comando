"""Genera sitio/politica/index.html desde docs/politica-tratamiento-datos-aprobada.md.
Versión web: sin número de cédula (solo va en el PDF firmado). Uso: python3 -I sitio/herramientas/generar-politica.py
Versión para firmar (HTML de impresión, con cédula y espacio de firma; NO guardar en el repo):
  python3 -I sitio/herramientas/generar-politica.py --pdf SALIDA.html --cedula "1.234.567"
y luego imprimir SALIDA.html a PDF (sitio/herramientas/imprimir-pdf.js)."""
import base64, html, re, pathlib, sys

POLITICA_JS = "// Índice: abierto en escritorio, cerrado en celular; marca la sección visible.\n(function(){\n  var d=document.querySelector('.indice details'); if(!d) return;\n  var mq=matchMedia('(max-width:900px)'); var ajustar=function(){d.open=!mq.matches;}; ajustar(); mq.addEventListener('change',ajustar);\n  document.querySelectorAll('.indice a').forEach(function(a){a.addEventListener('click',function(){if(mq.matches)d.open=false;});});\n  if(!('IntersectionObserver' in window)) return;\n  var enlaces={}; document.querySelectorAll('.indice a').forEach(function(a){enlaces[a.getAttribute('href').slice(1)]=a;});\n  var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){Object.values(enlaces).forEach(function(a){a.classList.remove('activo');}); var a=enlaces[e.target.id]; if(a)a.classList.add('activo');}});},{rootMargin:'-90px 0px -70% 0px'});\n  document.querySelectorAll('.texto section').forEach(function(s){io.observe(s);});\n})();\n"

ARGS = sys.argv[1:]
PDF = ARGS[ARGS.index("--pdf") + 1] if "--pdf" in ARGS else None
CEDULA = ARGS[ARGS.index("--cedula") + 1] if "--cedula" in ARGS else None
if PDF and not CEDULA:
    sys.exit("--pdf necesita --cedula")

RAIZ = pathlib.Path(__file__).resolve().parents[2]
md = (RAIZ / "docs/politica-tratamiento-datos-aprobada.md").read_text(encoding="utf-8")
cuerpo = md.split("\n---\n")[0]                     # sin firma ni observaciones
logo = base64.b64encode((RAIZ / "sitio/marca/logo-tegia.svg").read_bytes()).decode()

def inline(s):
    s = html.escape(s, quote=False)
    s = re.sub(r"\*\*(.+?)\*\*", r"<strong>\1</strong>", s)
    s = s.replace("info@tegialegal.com", '<a href="mailto:info@tegialegal.com">info@tegialegal.com</a>')
    return s

lineas = cuerpo.splitlines()
titulo = version = ""
intro, secciones, actual = [], [], None
i = 0
while i < len(lineas):
    l = lineas[i]
    if l.startswith("# "):
        titulo = l[2:].strip()
    elif l.startswith("**Versión") or l.startswith("**Vigente"):
        version = l.strip("*")
    elif l.startswith(">"):
        pass                                          # nota interna
    elif l.startswith("## "):
        actual = {"titulo": l[3:].strip(), "bloques": []}
        secciones.append(actual)
    elif l.startswith("|"):
        filas = []
        while i < len(lineas) and lineas[i].startswith("|"):
            celdas = [c.strip() for c in lineas[i].strip("|").split("|")]
            if not set("".join(celdas)) <= set("-: "):
                filas.append(celdas)
            i += 1
        if PDF:
            filas = [[c.replace("[en el documento original]", CEDULA) for c in f] for f in filas]
        else:
            filas = [f for f in filas if "[en el documento original]" not in " ".join(f)]   # sin cédula
        actual["bloques"].append(("tabla", filas))
        continue
    elif re.match(r"^(- |\d+\. )", l):
        ordenada = l[0].isdigit()
        items = []
        while i < len(lineas) and re.match(r"^(- |\d+\. )", lineas[i]):
            items.append(re.sub(r"^(- |\d+\. )", "", lineas[i]))
            i += 1
        actual["bloques"].append(("ol" if ordenada else "ul", items))
        continue
    elif l.strip():
        (actual["bloques"] if actual else intro).append(("p", l.strip()))
    i += 1

def bloque(b):
    tipo, v = b
    if tipo == "p":
        return f"<p>{inline(v)}</p>"
    if tipo in ("ul", "ol"):
        return f"<{tipo}>" + "".join(f"<li>{inline(x)}</li>" for x in v) + f"</{tipo}>"
    cab, filas = v[0], v[1:]
    th = "".join(f'<th scope="col">{inline(c)}</th>' for c in cab)
    tr = "".join("<tr>" + "".join(f'<td data-etiqueta="{html.escape(cab[k])}">{inline(c)}</td>' for k, c in enumerate(f)) + "</tr>" for f in filas)
    return f'<div class="tabla"><table><thead><tr>{th}</tr></thead><tbody>{tr}</tbody></table></div>'

def ancla(t):
    return "n" + t.split(".")[0]

indice = "".join(f'<li><a href="#{ancla(s["titulo"])}">{inline(s["titulo"])}</a></li>' for s in secciones)
contenido = "".join(
    f'<section id="{ancla(s["titulo"])}" aria-labelledby="{ancla(s["titulo"])}-t"><h2 id="{ancla(s["titulo"])}-t">{inline(s["titulo"])}</h2>'
    + "".join(bloque(b) for b in s["bloques"]) + "</section>" for s in secciones)
etiquetas = version.split(" · ")

pagina = f"""<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Política de tratamiento de datos personales · Tegia Legal</title>
<meta name="description" content="Cómo Tegia Legal recoge, usa, guarda y protege los datos personales, y cómo ejercer tus derechos (Ley 1581 de 2012).">
<link rel="canonical" href="https://www.tegialegal.com/politica-de-tratamiento-de-datos/">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
/* Página legal: barra con logo, banda oscura con el título, índice fijo a la izquierda y texto a ~70 caracteres */
:root{{--tinta:#111312;--carbon:#3d4543;--verde:#2a5c44;--gris:#6f7673;--linea:#e5ece8;--suave:#f5f8f6;--fondo:#fff;
  --sans:'Montserrat',-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif}}
*{{box-sizing:border-box}}
html{{scroll-behavior:smooth;scroll-padding-top:88px}}
body{{margin:0;background:var(--fondo);color:var(--carbon);font-family:var(--sans);font-size:15.5px;line-height:1.7;-webkit-font-smoothing:antialiased}}
a{{color:var(--verde)}} a:focus-visible{{outline:2px solid var(--verde);outline-offset:2px;border-radius:3px}}
.envoltura{{max-width:1120px;margin:0 auto;padding-left:max(20px,env(safe-area-inset-left,0px));padding-right:max(20px,env(safe-area-inset-right,0px))}}
.barra{{position:sticky;top:0;z-index:10;background:rgba(255,255,255,.96);backdrop-filter:blur(10px);border-bottom:1px solid var(--linea)}}
.barra .envoltura{{display:flex;align-items:center;justify-content:space-between;gap:16px;height:68px}}
.barra img{{width:200px;height:auto;display:block}}
.volver{{font-size:13.5px;font-weight:600;text-decoration:none;color:var(--tinta);display:inline-flex;align-items:center;gap:6px;white-space:nowrap}}
.volver:hover{{color:var(--verde)}}
.cabeza{{background:var(--tinta);color:#fff;padding-block:56px 48px}}
.cabeza h1{{margin:0 0 14px;font-size:clamp(26px,4vw,40px);line-height:1.15;letter-spacing:-.02em;font-weight:700;text-wrap:balance;max-width:20ch}}
.cabeza .vigencia{{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 22px}}
.vigencia span{{font-size:12px;font-weight:600;letter-spacing:.04em;padding:5px 12px;border-radius:999px;background:rgba(255,255,255,.1);color:#dfeee7}}
.cabeza p{{margin:0;max-width:68ch;color:rgba(255,255,255,.78)}}
.descarga{{display:inline-flex;align-items:center;gap:8px;margin-top:4px;padding:11px 18px;border-radius:10px;background:#fff;color:var(--tinta);font-weight:600;font-size:14px;text-decoration:none;transition:background .2s}}
.descarga:hover{{background:#e9efec}} .descarga svg{{width:16px;height:16px}}
.cuerpo{{display:grid;grid-template-columns:260px minmax(0,1fr);gap:56px;padding-block:48px 72px}}
.indice{{position:sticky;top:96px;align-self:start;font-size:13.5px}}
.indice summary{{list-style:none}} .indice summary::-webkit-details-marker{{display:none}}
.indice h2,.indice summary{{font-size:11.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--gris);font-weight:700;margin:0 0 12px}}
.indice ol{{list-style:none;margin:0;padding:0;border-left:1px solid var(--linea)}}
.indice a{{display:block;padding:5px 0 5px 14px;margin-left:-1px;border-left:2px solid transparent;color:var(--carbon);text-decoration:none;line-height:1.4}}
.indice a:hover,.indice a.activo{{color:var(--verde);border-left-color:var(--verde)}}
.texto{{max-width:72ch}}
.texto section{{padding-bottom:12px}}
.texto h2{{color:var(--tinta);font-size:20px;line-height:1.3;margin:36px 0 12px;letter-spacing:-.01em;text-wrap:balance}}
.texto section:first-child h2{{margin-top:0}}
.texto p{{margin:0 0 14px}}
.texto ul,.texto ol{{margin:0 0 16px;padding-left:22px}} .texto li{{margin-bottom:6px}}
.texto strong{{color:var(--tinta)}}
.tabla{{overflow-x:auto;margin:6px 0 18px;border:1px solid var(--linea);border-radius:12px}}
table{{width:100%;border-collapse:collapse;font-size:14px;line-height:1.55}}
th{{text-align:left;background:var(--suave);color:var(--tinta);font-weight:700;font-size:12.5px;letter-spacing:.02em;padding:10px 14px;border-bottom:1px solid var(--linea)}}
td{{padding:11px 14px;border-bottom:1px solid var(--linea);vertical-align:top}}
tr:last-child td{{border-bottom:0}}
td:first-child{{color:var(--tinta);font-weight:600;min-width:9em}}
.derechos{{margin-top:28px;background:var(--suave);border:1px solid var(--linea);border-radius:14px;padding:22px 24px}}
.derechos h2{{margin:0 0 6px;font-size:17px}} .derechos p{{margin:0}}
.pie{{background:var(--tinta);color:rgba(255,255,255,.6);font-size:12.5px;padding-block:22px}}
.pie .envoltura{{display:flex;justify-content:space-between;gap:10px 20px;flex-wrap:wrap}}
.pie a{{color:rgba(255,255,255,.8)}}
@media (max-width:900px){{
  .cuerpo{{grid-template-columns:1fr;gap:28px;padding-block:32px 56px}}
  .indice{{position:static;border:1px solid var(--linea);border-radius:12px;padding:14px 16px}}
  .indice summary{{margin:0;cursor:pointer;list-style:none}} .indice summary::after{{content:" ▾"}}
  .indice details[open] summary{{margin-bottom:10px}}
}}
@media (min-width:901px){{ .indice summary{{pointer-events:none}} }}
@media (max-width:620px){{
  .barra img{{width:160px}} .volver span{{display:none}}
  .cabeza{{padding-block:40px 36px}}
  .tabla{{border:0;overflow:visible}}
  .tabla table,.tabla tbody,.tabla tr,.tabla td{{display:block;width:100%}}
  .tabla thead{{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}}
  .tabla tr{{border:1px solid var(--linea);border-radius:12px;margin-bottom:10px;padding:6px 0}}
  .tabla td{{border:0;padding:6px 14px}}
  .tabla td::before{{content:attr(data-etiqueta);display:block;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:var(--gris);font-weight:700}}
}}
@media (prefers-reduced-motion:reduce){{html{{scroll-behavior:auto}}}}
@media print{{.barra,.indice,.pie{{display:none}} .cabeza{{background:none;color:#000}} .cabeza p,.vigencia span{{color:#000}} .cuerpo{{display:block}}}}
</style>
</head>
<body>
<header class="barra"><div class="envoltura">
  <a href="/" aria-label="Tegia Legal, ir al inicio"><img src="data:image/svg+xml;base64,{logo}" alt="Tegia Legal Business Services" width="200" height="31"></a>
  <a class="volver" href="/">← <span>Volver al sitio</span></a>
</div></header>
<div class="cabeza"><div class="envoltura">
  <h1>{inline(titulo.replace(" — Tegia Legal", ""))}</h1>
  <p class="vigencia">{"".join(f"<span>{inline(e)}</span>" for e in etiquetas)}</p>
  {"" if PDF else '<a class="descarga" href="/politica-de-tratamiento-de-datos/Politica-de-tratamiento-de-datos-Tegia-Legal.pdf" download><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>Descargar PDF firmado</a>'}
  {"".join(f"<p>{inline(p[1])}</p>" for p in intro)}
</div></div>
<main class="envoltura cuerpo">
  <nav class="indice" aria-label="Contenido de la política"><details open><summary>Contenido</summary><ol>{indice}</ol></details></nav>
  <article class="texto">
    {contenido}
    <aside class="derechos" aria-labelledby="der-t"><h2 id="der-t">¿Quieres conocer, corregir o borrar tus datos?</h2>
    <p>Escríbenos a <a href="mailto:info@tegialegal.com?subject=Datos%20personales">info@tegialegal.com</a> con el asunto "Datos personales". Te respondemos en los plazos del numeral 13.</p></aside>
  </article>
</main>
<footer class="pie"><div class="envoltura">
  <span>© 2026 Tegia Legal · Responsable del tratamiento: María Camila Ramírez Gómez</span>
  <a href="/">tegialegal.com</a>
</div></footer>
<script src="/politica-de-tratamiento-de-datos/politica.js" defer></script>
</body>
</html>
"""
if PDF:
    firma = f"""<section class="firma"><p>En constancia se firma en Envigado, el 30 de noviembre de 2026.</p>
<div class="linea-firma"></div><p><strong>María Camila Ramírez Gómez</strong><br>C.C. {html.escape(CEDULA)}<br>Responsable del tratamiento — Tegia Legal</p></section>"""
    impresion = """<style>
@page{size:letter;margin:20mm 18mm 20mm 18mm}
html{scroll-padding-top:0}
body{font-size:10.5pt;line-height:1.55}
.barra,.indice,.pie,.derechos,script{display:none!important}
.cabeza{background:none;color:#111312;padding:0 0 14px;border-bottom:2px solid #2a5c44;margin-bottom:18px}
.cabeza .envoltura,.cuerpo{padding:0;max-width:none}
.cabeza h1{color:#111312;font-size:20pt;max-width:none;margin:0 0 8px}
.cabeza p{color:#3d4543;max-width:none}
.vigencia span{background:#f5f8f6;color:#2a5c44;border:1px solid #dfe6e2}
.logo-pdf{display:block!important;width:180px;margin:0 0 18px}
.cuerpo{display:block;padding:0}
.texto{max-width:none}
.texto h2{font-size:12.5pt;margin:18px 0 6px;break-after:avoid}
.texto section{break-inside:auto}
.tabla{overflow:visible;break-inside:avoid}
table{font-size:9.5pt}
.firma{margin-top:36px;break-inside:avoid}
.linea-firma{width:280px;border-bottom:1px solid #111312;height:64px;margin:8px 0 8px}
</style>"""
    logo_pdf = f'<img class="logo-pdf" style="display:none" src="data:image/svg+xml;base64,{logo}" alt="Tegia Legal">'
    pdf_html = pagina.replace("</head>", impresion + "</head>").replace('<div class="cabeza"><div class="envoltura">', '<div class="cabeza"><div class="envoltura">' + logo_pdf)
    pdf_html = pdf_html.replace("    <aside class=\"derechos\"", "    " + firma + "\n    <aside class=\"derechos\"")
    pathlib.Path(PDF).write_text(pdf_html, encoding="utf-8")
    print("HTML para PDF:", PDF, "| cédula incluida:", CEDULA in pdf_html, "| firma:", "linea-firma" in pdf_html)
else:
    (RAIZ / "sitio/politica/politica.js").write_text(POLITICA_JS, encoding="utf-8")
    (RAIZ / "sitio/politica/index.html").write_text(pagina, encoding="utf-8")
    print("secciones:", len(secciones), "| bytes:", len(pagina), "| cédula ausente:", "1.039" not in pagina and "C.C." not in pagina)
