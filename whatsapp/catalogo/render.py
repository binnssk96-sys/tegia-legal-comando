import base64, html, sys, os
sys.path.insert(0, os.path.dirname(__file__))
from items import ITEMS
from playwright.sync_api import sync_playwright

M = os.path.join(os.path.dirname(os.path.abspath(__file__)), "../../sitio/marca/")
def b64(p, mime): return f"data:{mime};base64," + base64.b64encode(open(p, "rb").read()).decode()
LOGO = b64(M + "logo-tegia-blanco.svg", "image/svg+xml")
HORSE = b64(M + "icono-caballo-blanco.svg", "image/svg+xml")
CHECK = '<svg viewBox="0 0 24 24" fill="none" stroke="#7fb89a" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>'

CSS = """
@font-face{font-family:M;src:url('file:///usr/share/fonts/truetype/google-fonts/ofl/montserrat/Montserrat[wght].ttf');font-weight:100 900}
*{margin:0;padding:0;box-sizing:border-box}
body{width:1080px;height:1080px;font-family:M,Montserrat,sans-serif;color:#fff;background:#000;overflow:hidden}
.c{position:relative;width:1080px;height:1080px;padding:84px 88px;display:flex;flex-direction:column;background:linear-gradient(155deg,#141716 0%,#000 55%,#0b0d0c 100%)}
.c.tech{background:#050807}
.c.tech:before{content:"";position:absolute;inset:0;background-image:linear-gradient(rgba(127,209,168,.07) 1px,transparent 1px),linear-gradient(90deg,rgba(127,209,168,.07) 1px,transparent 1px);background-size:54px 54px}
.c.tech:after{content:"";position:absolute;right:-180px;top:-180px;width:640px;height:640px;background:radial-gradient(circle,rgba(42,92,68,.55),transparent 65%)}
.photo{position:absolute;inset:0;background-size:cover;background-position:center 30%;filter:grayscale(.35) brightness(.5)}
.shade{position:absolute;inset:0;background:linear-gradient(90deg,rgba(0,0,0,.94) 0%,rgba(0,0,0,.82) 52%,rgba(0,0,0,.45) 100%)}
.split{position:absolute;top:0;right:0;width:500px;height:1080px;object-fit:cover;object-position:58% 30%;filter:brightness(.9) saturate(.9)}
.splitfade{position:absolute;top:0;right:330px;width:180px;height:1080px;background:linear-gradient(90deg,#000,rgba(0,0,0,0))}
.c.sp{background:#000}
.c.sp h1,.c.sp .sub,.c.sp ul{max-width:470px}
.c.sp .ft{width:430px;flex-direction:column;align-items:flex-start;gap:8px}
.c.sp .ft .dot{display:none}
.c.sp .ft>span:first-child{display:flex;flex-direction:column;gap:6px}
.band{position:absolute;top:0;left:0;width:1080px;height:300px;object-fit:cover;object-position:50% 45%}
.bandfade{position:absolute;top:80px;left:0;width:1080px;height:222px;background:linear-gradient(180deg,rgba(0,0,0,0),#000)}
.light .bandfade{background:linear-gradient(180deg,rgba(255,255,255,0),#fff)}
.c.bd .logo{visibility:hidden}
.c.bd .tag{margin-top:240px}
.horse{position:absolute;right:70px;bottom:120px;height:620px;opacity:.06}
.z{position:relative;z-index:2;display:flex;flex-direction:column;height:100%}
.logo{width:330px}
.tag{align-self:flex-start;margin-top:auto;font-size:22px;font-weight:600;letter-spacing:.14em;text-transform:uppercase;color:#cfe3d7;border:1.5px solid #2a5c44;background:rgba(42,92,68,.35);padding:12px 24px;border-radius:40px}
h1{font-size:var(--fs);line-height:1.06;font-weight:800;letter-spacing:-.015em;margin-top:30px;max-width:900px}
.sub{font-size:33px;font-weight:500;color:#b9bdbc;margin-top:22px;max-width:860px;line-height:1.3}
.bar{width:84px;height:5px;background:#2a5c44;margin:40px 0 34px;border-radius:3px}
.tech .bar{background:#7fd1a8}
ul{list-style:none}
li{display:flex;align-items:center;gap:20px;font-size:29px;font-weight:500;color:#e9ecea;margin-bottom:18px}
li svg{width:34px;height:34px;flex:none}
.ft{margin-top:auto;padding-top:34px;border-top:1px solid #2b302e;display:flex;justify-content:space-between;align-items:center;font-size:24px;color:#919191;font-weight:500}
.ft b{color:#fff;font-weight:700}
.dot{color:#2a5c44;margin:0 10px}

body.light{background:#fff;color:#000}
.light .c{background:linear-gradient(155deg,#ffffff 0%,#f4f5f4 60%,#eceeed 100%);color:#000}
.light .c.sp{background:#fff}
.light .horse{filter:invert(1);opacity:.05}
.light .tag{color:#2a5c44;background:rgba(42,92,68,.08);border-color:#2a5c44}
.light .sub{color:#3d4543}
.light li{color:#1d2220}
.light .ft{border-top-color:#d5d9d7;color:#3d4543}
.light .ft b{color:#000}
.light .photo{filter:grayscale(.2) brightness(1.05)}
.light .shade{background:linear-gradient(90deg,rgba(255,255,255,.97) 0%,rgba(255,255,255,.9) 52%,rgba(255,255,255,.55) 100%)}
.light .splitfade{background:linear-gradient(90deg,#fff,rgba(255,255,255,0))}
.light .split{filter:none}
.light .c.tech{background:#f6f8f7}
.light .c.tech:before{background-image:linear-gradient(rgba(42,92,68,.08) 1px,transparent 1px),linear-gradient(90deg,rgba(42,92,68,.08) 1px,transparent 1px)}
.light .c.tech:after{background:radial-gradient(circle,rgba(42,92,68,.18),transparent 65%)}
.light .tech .bar{background:#2a5c44}
"""

THEME = os.environ.get("TEMA", "oscuro")
LOGO_N = b64(M + "logo-tegia.svg", "image/svg+xml")
CHECK_L = CHECK.replace("#7fb89a", "#2a5c44")

def card(it):
    title = it.get("short", it["name"])
    fs = (66 if len(title)<=20 else 58) if it.get("split") else 96 if len(title) <= 20 else 80 if len(title) <= 32 else 70
    bg = ""
    if it.get("band"):
        bg = f'<img class="band" src="{b64(os.path.join(os.path.dirname(os.path.abspath(__file__)),"fotos",it["band"]),"image/png")}"><div class="bandfade"></div>'
    elif it.get("split"):
        bg = f'<img class="split" style="object-position:{it.get('pos','58% 30%')}" src="{b64(os.path.join(os.path.dirname(os.path.abspath(__file__)),"fotos",it["split"]),"image/png")}"><div class="splitfade"></div>'
    elif it.get("photo"):
        bg = f'<div class="photo" style="background-image:url({b64(M+"fotos/"+it["photo"],"image/jpeg")})"></div><div class="shade"></div>'
    else:
        bg = f'<img class="horse" src="{HORSE}">'
    lis = "".join(f"<li>{CHECK_L if THEME=='claro' else CHECK}<span>{html.escape(b)}</span></li>" for b in it["bullets"])
    return f"""<!doctype html><html><head><meta charset="utf-8"><style>{CSS}</style></head><body class="{'light' if THEME=='claro' else ''}">
<div class="c {'tech' if it.get('tech') else ''} {'sp' if it.get('split') else ''} {'bd' if it.get('band') else ''}">{bg}<div class="z">
<img class="logo" src="{LOGO_N if THEME=='claro' else LOGO}">
<div class="tag">{html.escape(it['tag'])}</div>
<h1 style="--fs:{fs}px">{html.escape(title)}</h1>
<div class="sub">{html.escape(it['sub'])}</div>
<div class="bar"></div>
<ul>{lis}</ul>
<div class="ft"><span><b>Diagnóstico gratuito</b><span class="dot">●</span>Escríbenos aquí</span><span>tegialegal.com</span></div>
</div></div></body></html>"""

OUT = "out/" + THEME
os.makedirs(OUT, exist_ok=True)
with sync_playwright() as p:
    br = p.chromium.launch(executable_path="/usr/bin/google-chrome")
    pg = br.new_page(viewport={"width": 1080, "height": 1080})
    for i, it in enumerate(ITEMS):
        f = f"/tmp/c{i}.html"; open(f, "w").write(card(it))
        pg.goto("file://" + f); pg.wait_for_timeout(300)
        slug = it["code"] + "_" + it.get("short", it["name"]).replace(",", "").replace(" ", "-")
        pg.screenshot(path=f"{OUT}/{slug}.jpg", type="jpeg", quality=90)
    br.close()
print(sorted(os.listdir(OUT)))
