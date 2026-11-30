import base64, html, sys, os
D = os.path.dirname(os.path.abspath(__file__)); sys.path.insert(0, D)
from items import ITEMS
from iconos import I
from playwright.sync_api import sync_playwright

M = os.path.join(D, "../../sitio/marca/")
def b64(p, mime): return f"data:{mime};base64," + base64.b64encode(open(p, "rb").read()).decode()
TEMA = os.environ.get("TEMA", "claro")
CL = TEMA == "claro"
LOGO = b64(M + ("logo-tegia.svg" if CL else "logo-tegia-blanco.svg"), "image/svg+xml")
VERDE = "#2a5c44" if CL else "#8fc2a6"
CHECK = f'<svg viewBox="0 0 24 24" fill="none" stroke="{VERDE}" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>'

BG, FG, SUB, LI, LINE, ICBG = (("#ffffff", "#000", "#3d4543", "#1d2220", "#e3e6e4", "#eef3f0") if CL
                              else ("#0d0f0e", "#fff", "#b9bdbc", "#e9ecea", "#262a28", "#16211b"))
CSS = f"""
@font-face{{font-family:M;src:url('file:///usr/share/fonts/truetype/google-fonts/ofl/montserrat/Montserrat[wght].ttf');font-weight:100 900}}
*{{margin:0;padding:0;box-sizing:border-box}}
body{{width:1080px;height:1080px;font-family:M,sans-serif;background:{BG};color:{FG};overflow:hidden}}
.c{{width:1080px;height:1080px;padding:88px 92px;display:flex;flex-direction:column}}
.logo{{width:300px}}
.ic{{margin-top:auto;width:132px;height:132px;border-radius:32px;background:{ICBG};display:flex;align-items:center;justify-content:center}}
.ic svg{{width:70px;height:70px}}
.tag{{margin-top:44px;font-size:22px;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:{VERDE}}}
h1{{font-size:var(--fs);line-height:1.08;font-weight:800;letter-spacing:-.015em;margin-top:14px;max-width:900px}}
.sub{{font-size:32px;font-weight:500;color:{SUB};margin-top:20px;max-width:880px;line-height:1.3}}
ul{{list-style:none;margin-top:40px}}
li{{display:flex;align-items:center;gap:18px;font-size:28px;font-weight:500;color:{LI};margin-bottom:16px}}
li svg{{width:32px;height:32px;flex:none}}
.ft{{margin-top:auto;padding-top:30px;border-top:1.5px solid {LINE};display:flex;justify-content:space-between;font-size:24px;color:{SUB};font-weight:500}}
.ft b{{color:{FG};font-weight:700}}
"""

def card(it):
    t = it.get("short", it["name"])
    fs = 88 if len(t) <= 20 else 74 if len(t) <= 32 else 64
    icon = f'<svg viewBox="0 0 24 24" fill="none" stroke="{VERDE}" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">{I[it["code"]]}</svg>'
    lis = "".join(f"<li>{CHECK}<span>{html.escape(b)}</span></li>" for b in it["bullets"])
    return f"""<!doctype html><html><head><meta charset="utf-8"><style>{CSS}</style></head><body><div class="c">
<img class="logo" src="{LOGO}"><div class="ic">{icon}</div>
<div class="tag">{html.escape(it['tag'])}</div><h1 style="--fs:{fs}px">{html.escape(t)}</h1>
<div class="sub">{html.escape(it['sub'])}</div><ul>{lis}</ul>
<div class="ft"><span><b>Diagnóstico gratuito</b> · Escríbenos aquí</span><span>tegialegal.com</span></div>
</div></body></html>"""

OUT = "out/" + TEMA; os.makedirs(OUT, exist_ok=True)
with sync_playwright() as p:
    br = p.chromium.launch(executable_path="/usr/bin/google-chrome")
    pg = br.new_page(viewport={"width": 1080, "height": 1080})
    for i, it in enumerate(ITEMS):
        f = f"/tmp/c{i}.html"; open(f, "w").write(card(it))
        pg.goto("file://" + f); pg.wait_for_timeout(250)
        slug = it["code"] + "_" + it.get("short", it["name"]).replace(",", "").replace(" ", "-")
        pg.screenshot(path=f"{OUT}/{slug}.jpg", type="jpeg", quality=90)
    br.close()
