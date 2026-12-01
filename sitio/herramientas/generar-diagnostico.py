"""Genera sitio/diagnostico/index.html: página propia del formulario seguro (tegialegal.com/diagnostico/).
Incluye formulario/cliente/formulario.js en línea. Uso: python3 -I sitio/herramientas/generar-diagnostico.py"""
import base64, html, pathlib, re, sys

RAIZ = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(RAIZ / "formulario"))
logo = base64.b64encode((RAIZ / "sitio/marca/logo-tegia.svg").read_bytes()).decode()
js = (RAIZ / "formulario/cliente/formulario.js").read_text(encoding="utf-8")
textos_php = (RAIZ / "formulario/app/src/Textos.php").read_text(encoding="utf-8")
version = re.search(r"VERSION_ACTUAL = '([^']+)'", textos_php).group(1)
bloque = re.search(r"'" + re.escape(version) + r"' => \[(.*?)\],", textos_php, re.S).group(1)
T = dict(re.findall(r"'(atencion|correos|whatsapp)'\s*=>\s*'([^']+)'", bloque))
areas_txt = re.search(r"public const AREAS = \[(.*?)\];", textos_php, re.S).group(1)
areas = ["Diagnóstico jurídico general"] + re.findall(r"'([^']+)'", areas_txt)
assert f"VERSION_TEXTOS = '{version}'" in js, "formulario.js y Textos.php tienen versiones distintas"

politica = '<a href="/politica-de-tratamiento-de-datos/" target="_blank" rel="noopener">política de tratamiento de datos</a>'
atencion = html.escape(T["atencion"]).replace("política de tratamiento de datos", politica)
opciones = "".join(f"<option>{html.escape(a)}</option>" for a in areas)
check = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>'

pagina = f"""<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Diagnóstico jurídico gratuito · Tegia Legal</title>
<meta name="description" content="Cuéntanos tu caso y un abogado de Tegia Legal te responde en menos de 24 horas. Primer diagnóstico sin costo.">
<link rel="canonical" href="https://www.tegialegal.com/diagnostico/">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
/* Página del formulario: barra con logo, banda oscura, garantías a la izquierda y formulario a la derecha */
:root{{--tinta:#111312;--carbon:#3d4543;--verde:#2a5c44;--verde-o:#1e4433;--gris:#6f7673;--linea:#e5ece8;--suave:#f5f8f6;
  --sans:'Montserrat',-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif}}
*{{box-sizing:border-box}}
body{{margin:0;background:var(--suave);color:var(--carbon);font-family:var(--sans);font-size:15px;line-height:1.6;-webkit-font-smoothing:antialiased}}
a{{color:var(--verde)}}
.envoltura{{max-width:1120px;margin:0 auto;padding-left:max(20px,env(safe-area-inset-left,0px));padding-right:max(20px,env(safe-area-inset-right,0px))}}
.barra{{background:#fff;border-bottom:1px solid var(--linea)}}
.barra .envoltura{{display:flex;align-items:center;justify-content:space-between;gap:16px;height:68px}}
.barra img{{width:200px;height:auto;display:block}}
.volver{{font-size:13.5px;font-weight:600;text-decoration:none;color:var(--tinta);white-space:nowrap}}
.volver:hover{{color:var(--verde)}}
.cabeza{{background:var(--tinta);color:#fff;padding-block:48px 120px}}
.cabeza h1{{margin:0 0 12px;font-size:clamp(26px,4vw,40px);line-height:1.15;letter-spacing:-.02em;text-wrap:balance;max-width:22ch}}
.cabeza p{{margin:0;max-width:60ch;color:rgba(255,255,255,.78)}}
.cuerpo{{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,460px);gap:48px;align-items:start;margin-top:-84px;padding-bottom:72px}}
.garantias{{background:#fff;border:1px solid var(--linea);border-radius:18px;padding:28px;margin-top:84px}}
.garantias h2{{margin:0 0 16px;font-size:17px;color:var(--tinta)}}
.garantias ul{{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:12px}}
.garantias li{{display:flex;gap:12px;align-items:flex-start}}
.garantias svg{{width:20px;height:20px;color:var(--verde);flex-shrink:0;margin-top:2px}}
.garantias .contacto{{margin-top:22px;padding-top:18px;border-top:1px solid var(--linea);font-size:14px}}
.tarjeta{{background:#fff;border-radius:18px;padding:30px;box-shadow:0 18px 44px rgba(17,19,18,.12);border:1px solid var(--linea)}}
.tarjeta h2{{margin:0 0 4px;font-size:20px;color:var(--tinta)}}
.tarjeta .sub{{margin:0 0 20px;font-size:13px;color:var(--gris)}}
.fld{{margin-bottom:14px}}
label{{font-size:12.5px;font-weight:600;color:var(--tinta);display:block;margin-bottom:6px}}
input[type=text],input[type=email],input[type=tel],select,textarea{{width:100%;font:inherit;font-size:14px;padding:12px 14px;border:1.5px solid var(--linea);border-radius:10px;background:var(--suave);color:var(--carbon)}}
input:focus,select:focus,textarea:focus{{outline:none;border-color:var(--verde);background:#fff}}
input[aria-invalid=true],select[aria-invalid=true],textarea[aria-invalid=true]{{border-color:#a1261b}}
textarea{{resize:vertical;min-height:96px}}
.ayuda{{font-size:11.5px;color:var(--gris);margin-top:6px;line-height:1.45}}
.casillas{{display:flex;flex-direction:column;gap:10px;margin:4px 0 16px}}
.chk{{display:flex;gap:10px;align-items:flex-start;font-size:12.5px;font-weight:500;color:var(--carbon);line-height:1.45;cursor:pointer;margin:0}}
.chk input{{width:17px;height:17px;flex-shrink:0;margin:1px 0 0;accent-color:var(--verde)}}
.opcional{{display:flex;flex-direction:column;gap:8px;padding:10px 12px;border:1px dashed #dfe6e2;border-radius:10px}}
.opcional-t{{font-size:10.5px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--gris)}}
.btn{{width:100%;border:0;border-radius:11px;padding:14px 20px;font:600 15px var(--sans);background:var(--verde);color:#fff;cursor:pointer;transition:background .2s}}
.btn:hover{{background:var(--verde-o)}} .btn:disabled{{opacity:.7;cursor:wait}}
.btn:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible{{outline:2px solid var(--verde);outline-offset:2px}}
.nota{{font-size:11.5px;color:var(--gris);text-align:center;margin-top:12px}}
.pie{{background:var(--tinta);color:rgba(255,255,255,.6);font-size:12.5px;padding-block:22px}}
.pie .envoltura{{display:flex;justify-content:space-between;gap:10px 20px;flex-wrap:wrap}}
.pie a{{color:rgba(255,255,255,.8)}}
@media (max-width:900px){{
  .cabeza{{padding-block:36px 96px}}
  .cuerpo{{grid-template-columns:1fr;gap:20px;margin-top:-72px}}
  .tarjeta{{order:-1;padding:24px 20px}}
  .garantias{{margin-top:0}}
}}
@media (max-width:620px){{ .barra img{{width:160px}} }}
</style>
</head>
<body>
<header class="barra"><div class="envoltura">
  <a href="/" aria-label="Tegia Legal, ir al inicio"><img src="data:image/svg+xml;base64,{logo}" alt="Tegia Legal Business Services" width="200" height="31"></a>
  <a class="volver" href="/">← Volver al sitio</a>
</div></header>
<div class="cabeza"><div class="envoltura">
  <h1>Solicita tu diagnóstico jurídico gratuito</h1>
  <p>Cuéntanos tu situación y uno de nuestros abogados la revisará con claridad y sin compromiso.</p>
</div></div>
<main class="envoltura cuerpo">
  <aside class="garantias" aria-labelledby="g-t">
    <h2 id="g-t">Lo que recibes</h2>
    <ul>
      <li>{check}<span>Primera evaluación sin costo y confidencial</span></li>
      <li>{check}<span>Respuesta de un abogado en menos de 24 horas</span></li>
      <li>{check}<span>Atención personalizada, sin lenguaje complicado</span></li>
    </ul>
    <p class="contacto">¿Prefieres hablar ya? Escríbenos por <a href="https://wa.me/573046830354" target="_blank" rel="noopener">WhatsApp</a> o llama al +57 304 683 0354.<br>Lunes a viernes, 9:00 a.m. – 6:00 p.m.</p>
  </aside>
  <section class="tarjeta" aria-labelledby="f-t">
    <h2 id="f-t">Cuéntanos tu caso</h2>
    <p class="sub">Solo te tomará un minuto.</p>
    <form id="form-diagnostico" novalidate>
      <div class="fld"><label for="d-nombre">Nombre completo</label><input id="d-nombre" type="text" placeholder="Tu nombre" autocomplete="name" required maxlength="120"></div>
      <div class="fld"><label for="d-correo">Correo electrónico</label><input id="d-correo" type="email" placeholder="tu@correo.com" autocomplete="email" required maxlength="254"></div>
      <div class="fld"><label for="d-tel">Teléfono / WhatsApp</label><input id="d-tel" type="tel" placeholder="+57 ..." autocomplete="tel" required maxlength="30"></div>
      <div class="fld"><label for="d-area">Área de tu consulta</label><select id="d-area">{opciones}</select></div>
      <div class="fld"><label for="d-msg">Cuéntanos tu caso (opcional)</label><textarea id="d-msg" rows="4" maxlength="4000" placeholder="Describe brevemente tu situación"></textarea>
        <div class="ayuda">No incluyas datos de salud, de menores de edad ni documentos de identidad. Si son necesarios, te los pediremos por un canal seguro.</div></div>
      <div class="casillas">
        <label class="chk"><input id="d-c1" type="checkbox" required><span>{atencion}</span></label>
        <div class="opcional"><span class="opcional-t">Opcional</span>
          <label class="chk"><input id="d-c2" type="checkbox"><span>{html.escape(T["correos"])}</span></label>
          <label class="chk"><input id="d-c3" type="checkbox"><span>{html.escape(T["whatsapp"])}</span></label>
        </div>
      </div>
      <button type="submit" class="btn">Enviar solicitud</button>
      <p class="nota">Tu información está protegida por la ley de Habeas Data.</p>
    </form>
  </section>
</main>
<footer class="pie"><div class="envoltura">
  <span>© 2026 Tegia Legal · <a href="/politica-de-tratamiento-de-datos/">Política de tratamiento de datos</a></span>
  <a href="/">tegialegal.com</a>
</div></footer>
<script src="/diagnostico/diagnostico.js" defer></script>
<script src="/assets/js/formulario.js" defer></script>
</body>
</html>
"""
(RAIZ / "sitio/diagnostico/diagnostico.js").write_text(
    "// Preselecciona el área si llega en la dirección: /diagnostico/?area=Corporativo\n"
    "(function(){var a=new URLSearchParams(location.search).get('area'),s=document.getElementById('d-area');\n"
    "if(a&&s){for(var i=0;i<s.options.length;i++)if(s.options[i].text===a)s.selectedIndex=i;}})();\n", encoding="utf-8")
(RAIZ / "sitio/diagnostico/index.html").write_text(pagina, encoding="utf-8")
print("versión de textos:", version, "| áreas:", len(areas), "| bytes:", len(pagina))
