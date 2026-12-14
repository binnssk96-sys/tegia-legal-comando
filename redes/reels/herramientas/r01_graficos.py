"""R01 · Salario mínimo 2027 (v4: cajas suaves + tarjeta final desenfocada) — subtítulos, textos en pantalla, efectos y tarjeta final.

Dibuja cada fotograma (RGBA 1080x1920) y lo pasa a ffmpeg, que lo pone sobre base.mov.
Uso:
  python3 -I r01_graficos.py SEGMENTOS TRANSCRIPCION BASE_DIR FUENTES MARCA SALIDA.mp4 [--muestra t1,t2,...]
"""
import json, math, os, subprocess, sys
from PIL import Image, ImageDraw, ImageFilter, ImageFont

SEG, TRANS, BASE, FUENTES, MARCA, SALIDA = sys.argv[1:7]
MUESTRA = None
if "--muestra" in sys.argv:
    MUESTRA = [float(x) for x in sys.argv[sys.argv.index("--muestra") + 1].split(",")]

W, H, FPS = 1080, 1920, 30
# Zonas seguras de Instagram: arriba 250 px, abajo 320 px, derecha ~120 px (botones)
X0, X1 = 60, 960           # ancho útil (la derecha queda libre para los botones)
CX = (X0 + X1) // 2        # centro óptico del contenido
BANDA_Y0 = 262             # banda superior para efectos (debajo de los 250 px)
SUB_Y = 1330               # centro de los subtítulos (sobre el pecho, lejos de los 320 px de abajo)

# Paleta del manual de marca
NEGRO = (0, 0, 0)
GRIS = (61, 69, 67)        # #3d4543
VERDE = (42, 92, 68)       # #2a5c44
GRIS2 = (145, 145, 145)    # #919191
SALVIA = (179, 198, 190)   # #b3c6be
BLANCO = (255, 255, 255)


def F(peso, tam, italica=False):
    return ImageFont.truetype(os.path.join(FUENTES, f"Montserrat-{peso}-{'italic' if italica else 'normal'}.ttf"), tam)


# ---------------------------------------------------------------- línea de tiempo
seg = json.load(open(SEG))["segmentos"]
trans = json.load(open(TRANS))


def frames_de(p):
    r = subprocess.run(["ffprobe", "-v", "error", "-count_packets", "-select_streams", "v:0",
                        "-show_entries", "stream=nb_read_packets", "-of", "csv=p=0", p],
                       capture_output=True, text=True, check=True)
    return int(r.stdout.strip())


t = 0.0
for s in seg:
    s["sal"] = t
    n = frames_de(os.path.join(BASE, s["id"] + ".mov"))
    t += n / FPS
TOTAL = t
NFR = round(TOTAL * FPS)
S = {s["id"]: s for s in seg}

# Correcciones de la transcripción (revisadas con el guion). None = se une a la palabra anterior.
CORR = {
    "IMG_5738": {7: "mínimo"},
    "IMG_5739": {10: "2027.", 11: "Si", 14: "acuerdo,", 16: "Gobierno", 26: "Pero", 30: "suba,"},
    "IMG_5744": {13: "Hay", 33: "cuota", 34: "del", 35: "SENA,"},
    "IMG_5748": {5: "al", 6: "aprendiz,", 10: "1,5", 11: None},
    "IMG_5754": {0: "Dos."},
    "IMG_5756": {2: "ñapa:", 6: "decreto.", 7: "Haz", 19: "16 %", 20: None},
}

palabras = []   # (ini, fin, texto, id_segmento)
for s in seg:
    ws = trans[s["clip"]]["palabras"]
    corr = CORR.get(s["clip"], {})
    for i, (a, b, tx) in enumerate(ws):
        if b <= s["ini"] + 0.05 or a >= s["fin"] - 0.05:
            continue
        a2 = s["sal"] + max(0.0, a - s["ini"]); b2 = s["sal"] + (b - s["ini"])
        if i in corr and corr[i] is None:
            palabras[-1] = (palabras[-1][0], b2, palabras[-1][2], palabras[-1][3]); continue
        palabras.append((a2, b2, corr.get(i, tx.strip()), s["id"]))


def T(texto, seg_id, n=0, fin=False):
    """Momento (en la salida) en que se dice una palabra del segmento."""
    c = [p for p in palabras if p[3] == seg_id and p[2].lower().strip(",.:") == texto.lower()]
    return c[n][1] if fin else c[n][0]


def seg_ini(i): return S[i]["sal"]
def seg_fin(i):
    k = [s["id"] for s in seg].index(i)
    return seg[k + 1]["sal"] if k + 1 < len(seg) else TOTAL


# ---------------------------------------------------------------- utilidades de dibujo
def ease_out(x): x = min(max(x, 0), 1); return 1 - (1 - x) ** 3
def ease_back(x):
    x = min(max(x, 0), 1); c1 = 1.70158; c3 = c1 + 1
    return 1 + c3 * (x - 1) ** 3 + c1 * (x - 1) ** 2


def sombra(img, radio=14, op=0.55, dy=6):
    """Devuelve img con sombra suave (para que el texto se lea sobre el vídeo)."""
    pad = radio * 3
    base = Image.new("RGBA", (img.width + 2 * pad, img.height + 2 * pad), (0, 0, 0, 0))
    a = img.getchannel("A").point(lambda v: int(v * op))
    sh = Image.new("RGBA", img.size, (0, 0, 0, 255)); sh.putalpha(a)
    base.alpha_composite(sh, (pad, pad + dy))
    base = base.filter(ImageFilter.GaussianBlur(radio))
    base.alpha_composite(img, (pad, pad))
    return base, pad


def panel(w, h, op=0.70, op_der=0.30, r=26, acento=True, difuminado=7):
    """Caja suave: degradado horizontal (más oscura a la izquierda) y bordes difuminados."""
    m = Image.new("L", (w, h), 0)
    ImageDraw.Draw(m).rounded_rectangle((difuminado, difuminado, w - 1 - difuminado, h - 1 - difuminado), r, fill=255)
    m = m.filter(ImageFilter.GaussianBlur(difuminado))
    grad = Image.linear_gradient("L").rotate(90, expand=True).resize((w, h))   # 255 a la izquierda → 0 a la derecha
    grad = grad.point(lambda v: int(255 * (op_der + (op - op_der) * (v / 255) ** 0.8)))
    alfa = Image.composite(grad, Image.new("L", (w, h), 0), m)
    im = Image.new("RGBA", (w, h), (0, 0, 0, 255)); im.putalpha(alfa)
    if acento:
        b = Image.new("RGBA", (5, h - 2 * difuminado - 2 * r // 2), VERDE + (255,))
        bm = Image.linear_gradient("L").resize(b.size).point(lambda v: int(255 * (1 - abs(v / 255 - 0.5) * 1.6)))
        b.putalpha(bm); im.alpha_composite(b, (difuminado + 2, difuminado + r // 2))
    return im


def texto_img(txt, fuente, color=BLANCO, track=0):
    bb = fuente.getbbox(txt)
    if track:
        ancho = sum(fuente.getlength(ch) + track for ch in txt) - track
    else:
        ancho = fuente.getlength(txt)
    im = Image.new("RGBA", (int(ancho) + 4, bb[3] + 8), (0, 0, 0, 0)); d = ImageDraw.Draw(im)
    if track:
        x = 0
        for ch in txt:
            d.text((x, 0), ch, font=fuente, fill=color); x += fuente.getlength(ch) + track
    else:
        d.text((0, 0), txt, font=fuente, fill=color)
    return im.crop((0, max(0, bb[1] - 2), im.width, im.height))


def pildora(txt, fuente, fondo=VERDE, color=BLANCO, px=26, py=14, track=3):
    t = texto_img(txt, fuente, color, track)
    im = Image.new("RGBA", (t.width + 2 * px, t.height + 2 * py), (0, 0, 0, 0))
    ImageDraw.Draw(im).rounded_rectangle((0, 0, im.width - 1, im.height - 1), im.height // 2, fill=fondo + (255,))
    im.alpha_composite(t, (px, py)); return im


class Capa:
    """Elemento que entra y sale con animación."""
    def __init__(self, img, x, y, t0, t1, entra="sube", sale=0.35, dur=0.45, centro=False, sombra_=True):
        if sombra_:
            img, pad = sombra(img, radio=18, op=0.30, dy=4); x -= pad; y -= pad
        if centro:
            x -= img.width // 2
        self.img, self.x, self.y, self.t0, self.t1 = img, x, y, t0, t1
        self.entra, self.sale, self.dur = entra, sale, dur

    def dibujar(self, lienzo, t):
        if t < self.t0 or t >= self.t1:
            return
        p = (t - self.t0) / self.dur if self.dur else 1
        q = (self.t1 - t) / self.sale if self.sale else 1
        alfa = min(1, ease_out(p) if self.entra != "nada" else 1, q)
        img, x, y = self.img, self.x, self.y
        if self.entra in ("sube", "pop") and p < 1:     # entrada suave para todo (sin rebote)
            y += int(16 * (1 - ease_out(p)))
        if alfa < 1:
            img = img.copy(); img.putalpha(img.getchannel("A").point(lambda v: int(v * alfa)))
        lienzo.alpha_composite(img, (int(x), int(y)))


capas = []

# ---------------------------------------------------------------- 1 · HOOK · titular editorial (efecto 03)
def titular_hook():
    f1 = F(900, 60); fi = F(900, 60, True)
    l1 = texto_img("El mínimo", f1)
    l2a = texto_img("no solo", fi, SALVIA); l2b = texto_img(" sube", f1)
    l3 = texto_img("la nómina", f1)
    pl = pildora("SALARIO MÍNIMO 2027", F(700, 22), px=20, py=10)
    lh = 68; y0 = 28 + pl.height + 18
    im = panel(700, y0 + 2 * lh + l3.height + 34)
    im.alpha_composite(pl, (40, 28))
    y = y0
    im.alpha_composite(l1, (40, y)); y += lh
    im.alpha_composite(l2a, (40, y)); im.alpha_composite(l2b, (40 + l2a.width, y)); y += lh
    im.alpha_composite(l3, (40, y))
    return im


A1 = seg_fin("A")
capas.append(Capa(titular_hook(), X0, BANDA_Y0, 0.0, A1, entra="nada", dur=0))

# ---------------------------------------------------------------- 2 · CONTEXTO · números que aparecen (efecto 02)
def tarjeta_numero(etiqueta, numero, nota, tam=100, ancho=700):
    fn = F(900, tam); n = texto_img(numero, fn)
    e = pildora(etiqueta, F(700, 22), px=20, py=10); no = texto_img(nota, F(600, 30), SALVIA)
    h = 28 + e.height + 14 + n.height + 12 + no.height + 30
    im = panel(ancho, h)
    im.alpha_composite(e, (40, 28)); y = 28 + e.height + 14
    im.alpha_composite(n, (40, y)); y += n.height + 12
    im.alpha_composite(no, (40, y))
    return im


t_neg = T("negociación", "B1")
capas.append(Capa(tarjeta_numero("HOY", "$1.750.905", "Salario mínimo 2026", tam=84),
                  X0, BANDA_Y0, t_neg, seg_fin("B1"), entra="pop"))
t_30 = T("30", "B2")
capas.append(Capa(tarjeta_numero("SIN ACUERDO, DECRETO", "30 dic.", "Fecha límite para fijar el mínimo 2027", tam=96),
                  X0, BANDA_Y0, t_30, seg_fin("B2"), entra="pop"))


def titular_presupuesto():
    f1 = F(900, 56); fi = F(900, 56, True)
    l1 = texto_img("Sea lo que suba,", f1)
    l2 = texto_img("presupuéstalo", fi, SALVIA); l2b = texto_img(" ya", f1)
    im = panel(700, 30 + l1.height + 12 + l2.height + 34)
    im.alpha_composite(l1, (40, 30)); y = 30 + l1.height + 12
    im.alpha_composite(l2, (40, y)); im.alpha_composite(l2b, (40 + l2.width, y))
    return im


capas.append(Capa(titular_presupuesto(), X0, BANDA_Y0, T("pero", "B3"), seg_fin("B3"), entra="sube"))

# ---------------------------------------------------------------- 3 · CLAVE 1 · lista numerada (efecto 06, sin captura)
items = [("01", "Auxilio de transporte", T("auxilio", "C")),
         ("02", "Salario integral · 13 SMMLV", T("integral", "C")),
         ("03", "Cuota de aprendices SENA", T("cuota", "C"))]
t_lista = T("cifras", "C")


def cabecera_lista():
    im = panel(700, 272)
    pl = pildora("CIFRAS ATADAS AL MÍNIMO", F(700, 22), px=20, py=10); im.alpha_composite(pl, (40, 26))
    return im


def item_lista(num, txt):
    n = texto_img(num, F(900, 40), SALVIA); tx = texto_img(txt, F(700, 32))
    im = Image.new("RGBA", (620, 58), (0, 0, 0, 0))
    im.alpha_composite(n, (0, (58 - n.height) // 2)); im.alpha_composite(tx, (78, (58 - tx.height) // 2))
    ImageDraw.Draw(im).line((78, 56, 600, 56), fill=GRIS2 + (70,), width=1)
    return im


fin_C = seg_fin("C")
capas.append(Capa(cabecera_lista(), X0, BANDA_Y0, t_lista, fin_C, entra="sube"))
for k, (num, txt, t0) in enumerate(items):
    capas.append(Capa(item_lista(num, txt), X0 + 40, BANDA_Y0 + 80 + k * 62, t0, fin_C, entra="sube", sombra_=False))

# ---------------------------------------------------------------- 4 · CUOTA SENA · número grande (efecto 02)
capas.append(Capa(tarjeta_numero("SI NO CONTRATAS APRENDICES", "1,5 SMMLV", "Por cada cupo, cada mes", tam=88),
                  X0, BANDA_Y0, T("1,5", "D"), seg_fin("D"), entra="pop"))

# ---------------------------------------------------------------- 4b · CLAVE 2 · contratos (efecto 03, titular editorial)
def titular(etiqueta, normal1, cursiva, normal2="", tam=52):
    f1 = F(900, tam); fi = F(900, tam, True)
    pl = pildora(etiqueta, F(700, 22), px=20, py=10)
    a = texto_img(normal1, f1) if normal1 else None
    b = texto_img(cursiva, fi, SALVIA); c = texto_img(normal2, f1) if normal2 else None
    lh = int(tam * 1.14); y0 = 28 + pl.height + 16
    im = panel(700, y0 + (lh if a else 0) + b.height + 32)
    im.alpha_composite(pl, (40, 28)); y = y0
    if a: im.alpha_composite(a, (40, y)); y += lh
    im.alpha_composite(b, (40, y))
    if c: im.alpha_composite(c, (40 + b.width, y))
    return im


capas.append(Capa(titular("CLAVE 2 · CONTRATOS", "Revisa tus contratos", "y tus tarifas"),
                  X0, BANDA_Y0, seg_ini("G1"), T("si", "G2"), entra="sube"))
capas.append(Capa(titular("CLAVE 2 · CONTRATOS", "¿Tienen cláusula", "de reajuste", "?"),
                  X0, BANDA_Y0, T("si", "G2"), seg_fin("G2"), entra="nada", dur=0, sale=0))
capas.append(Capa(titular("SI NO LA TIENEN", "Más nómina,", "menos ingresos"),
                  X0, BANDA_Y0, seg_ini("G3"), seg_fin("G3"), entra="pop"))

# ---------------------------------------------------------------- 5 · LA ÑAPA · barras que suben (efecto 05)
def tarjeta_napa():
    pl = pildora("LA ÑAPA", F(800, 28), px=24, py=12)
    tx = texto_img("No esperes el decreto", F(800, 44))
    im = panel(700, 30 + pl.height + 16 + tx.height + 34)
    im.alpha_composite(pl, (40, 30)); im.alpha_composite(tx, (40, 30 + pl.height + 16))
    return im


capas.append(Capa(tarjeta_napa(), X0, BANDA_Y0, T("ñapa", "E1"), seg_fin("E1"), entra="pop"))

barras = [("+8 %", 8, T("8", "E2")), ("+12 %", 12, T("12", "E2")), ("+16 %", 16, T("16 %", "E2"))]
t_bar0 = T("proyección", "E2")
fin_barras = seg_fin("E3")
FONDO_BARRAS = panel(700, 290)
pl = pildora("PROYECTA TU NÓMINA 2027", F(700, 22), px=20, py=10); FONDO_BARRAS.alpha_composite(pl, (40, 26))
FONDO_BARRAS, PAD_B = sombra(FONDO_BARRAS, radio=18, op=0.30, dy=4)
ETQ = {e: texto_img(e, F(900, 36)) for e, _, _ in barras}


def dibujar_barras(lienzo, t):
    if t < t_bar0 or t >= fin_barras:
        return
    a = min(ease_out((t - t_bar0) / 0.45), (fin_barras - t) / 0.35, 1)
    capa = Image.new("RGBA", FONDO_BARRAS.size, (0, 0, 0, 0))
    capa.alpha_composite(FONDO_BARRAS)
    d = ImageDraw.Draw(capa)
    base_y = PAD_B + 290 - 30; hmax = 130; bw = 130; gap = 70; x = PAD_B + 60
    for etq, v, t0 in barras:
        p = ease_out((t - t0) / 0.55) if t >= t0 else 0
        h = int(hmax * v / 16 * p)
        d.rounded_rectangle((x, base_y - max(h, 6), x + bw, base_y), 8, fill=(VERDE if v != 16 else SALVIA) + (230 if p > 0 else 50,))
        if p > 0:
            e = ETQ[etq]; ea = e.copy(); ea.putalpha(e.getchannel("A").point(lambda q: int(q * min(1, p * 1.6))))
            capa.alpha_composite(ea, (x + (bw - e.width) // 2, base_y - h - e.height - 10))
        x += bw + gap
    d.line((PAD_B + 40, base_y + 2, PAD_B + 640, base_y + 2), fill=GRIS2 + (140,), width=2)
    if a < 1:
        capa.putalpha(capa.getchannel("A").point(lambda q: int(q * a)))
    lienzo.alpha_composite(capa, (X0 - PAD_B, BANDA_Y0 - PAD_B))


# 7 · Tarjeta final: vídeo desenfocado (lo hace ffmpeg) + texto pequeño y centrado
T_CARD = seg_ini("F")
logo = Image.open(os.path.join(MARCA, "logo-blanco.png")).convert("RGBA")
logo = logo.crop(logo.getbbox()); logo = logo.resize((440, int(logo.height * 440 / logo.width)), Image.LANCZOS)
caballo = Image.open(os.path.join(MARCA, "caballo-blanco.png")).convert("RGBA")
caballo = caballo.crop(caballo.getbbox()); caballo = caballo.resize((int(caballo.width * 46 / caballo.height), 46), Image.LANCZOS)
LINEA = Image.new("RGBA", (64, 3), VERDE + (255,))
PREG = texto_img("¿Quieres nuestra lista de chequeo?", F(500, 40))
_k = texto_img("ESCRÍBENOS", F(600, 30), BLANCO, track=7)
CLAVE = Image.new("RGBA", (_k.width + 72, _k.height + 40), (0, 0, 0, 0))
ImageDraw.Draw(CLAVE).rounded_rectangle((0, 0, CLAVE.width - 1, CLAVE.height - 1), CLAVE.height // 2,
                                        outline=SALVIA + (255,), width=2)
CLAVE.alpha_composite(_k, (36, 20))
DM = texto_img("y te la enviamos por mensaje", F(500, 32), SALVIA)
_u = texto_img("@tegialegal", F(600, 34))
USUARIO = Image.new("RGBA", (caballo.width + 18 + _u.width, max(caballo.height, _u.height)), (0, 0, 0, 0))
USUARIO.alpha_composite(caballo, (0, 0)); USUARIO.alpha_composite(_u, (caballo.width + 18, (USUARIO.height - _u.height) // 2))


def tarjeta_final(t):
    p = t - T_CARD
    capa = Image.new("RGBA", (W, H), NEGRO + (int(140 * ease_out(p / 0.5)),))
    def pon(img, y, t0):
        q = (p - t0) / 0.5
        if q <= 0: return
        a = ease_out(q); im = img.copy(); im.putalpha(im.getchannel("A").point(lambda v: int(v * min(1, a))))
        capa.alpha_composite(im, (CX - im.width // 2, y + int(14 * (1 - a))))
    pon(logo, 520, 0.15); pon(LINEA, 650, 0.25); pon(PREG, 720, 0.35)
    pon(CLAVE, 830, 0.55); pon(DM, 940, 0.75); pon(USUARIO, 1330, 0.95)
    return capa


# ---------------------------------------------------------------- SUBTÍTULOS (máx. 2 líneas, palabra activa en verde)
FS = F(800, 60); MAXL = 18


def grupos():
    gs, act = [], []
    for p in palabras:
        if p[3] == "F":
            continue
        if act and (act[-1][3] != p[3] or len(" ".join(x[2] for x in act + [p])) > 2 * MAXL or len(act) >= 6):
            gs.append(act); act = []
        act.append(p)
        if p[2][-1] in ",.:" and len(" ".join(x[2] for x in act)) >= 8:
            gs.append(act); act = []
    if act: gs.append(act)
    return gs


GR = grupos()


def lineas(ws):
    ls, cur = [], []
    for w in ws:
        if cur and len(" ".join(x[2] for x in cur + [w])) > MAXL:
            ls.append(cur); cur = []
        cur.append(w)
    ls.append(cur)
    if len(ls) > 2:                       # reparto en 2 líneas como máximo
        n = len(ws); mejor = None
        for k in range(1, n):
            a = " ".join(x[2] for x in ws[:k]); b = " ".join(x[2] for x in ws[k:])
            m = max(len(a), len(b))
            if mejor is None or m < mejor[0]: mejor = (m, k)
        ls = [ws[:mejor[1]], ws[mejor[1]:]]
    return ls


def limpio(tx, ultimo):
    return tx.rstrip(".") if ultimo else tx


_cache = {}


def subtitulo(gi, activa):
    key = (gi, activa)
    if key in _cache: return _cache[key]
    ws = GR[gi]; ls = lineas(ws); esp = FS.getlength(" "); alto = 74
    im = Image.new("RGBA", (W, alto * len(ls) + 40), (0, 0, 0, 0)); d = ImageDraw.Draw(im)
    y = 20
    for li in ls:
        txts = [limpio(w[2], w is ws[-1]) for w in li]
        anchos = [FS.getlength(x) for x in txts]
        x = CX - (sum(anchos) + esp * (len(li) - 1)) / 2
        for w, tx, an in zip(li, txts, anchos):
            if w is ws[activa]:
                d.rounded_rectangle((x - 13, y + 5, x + an + 13, y + 76), 16, fill=VERDE + (215,))
            x += an + esp
        y += alto
    im = im.filter(ImageFilter.GaussianBlur(1.6))        # bordes del resaltado más suaves
    y = 20
    capa_t = Image.new("RGBA", im.size, (0, 0, 0, 0)); dt = ImageDraw.Draw(capa_t)
    for li in ls:
        txts = [limpio(w[2], w is ws[-1]) for w in li]
        anchos = [FS.getlength(x) for x in txts]
        x = CX - (sum(anchos) + esp * (len(li) - 1)) / 2
        for tx, an in zip(txts, anchos):
            dt.text((x, y + 2), tx, font=FS, fill=BLANCO, stroke_width=3, stroke_fill=(0, 0, 0, 255)); x += an + esp
        y += alto
    sh, pad = sombra(capa_t, radio=10, op=0.7, dy=4)
    im2 = Image.new("RGBA", sh.size, (0, 0, 0, 0)); im2.alpha_composite(im, (pad, pad)); im2.alpha_composite(sh)
    _cache[key] = (im2, pad)
    return _cache[key]


def dibujar_sub(lienzo, t):
    for gi, ws in enumerate(GR):
        t0 = ws[0][0]; t1 = GR[gi + 1][0][0] if gi + 1 < len(GR) else ws[-1][1] + 0.2
        t1 = min(t1, ws[-1][1] + 0.5, seg_fin(ws[0][3]))
        if t0 <= t < t1:
            act = 0
            for k, w in enumerate(ws):
                if t >= w[0]: act = k
            im, pad = subtitulo(gi, act)
            lienzo.alpha_composite(im, (0, int(SUB_Y - im.height / 2)))
            return


# ---------------------------------------------------------------- render
def fotograma(i):
    t = i / FPS
    c = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    for k in capas: k.dibujar(c, t)
    dibujar_barras(c, t)
    dibujar_sub(c, t)
    if t >= T_CARD:
        c.alpha_composite(tarjeta_final(t))
    return c


if MUESTRA:
    base = os.path.join(BASE, "base.mov")
    for t in MUESTRA:
        fr = f"/tmp/_f{t}.png"
        subprocess.run(["ffmpeg", "-v", "error", "-y", "-ss", str(t), "-i", base, "-frames:v", "1", fr], check=True)
        im = Image.open(fr).convert("RGBA")
        if t >= T_CARD: im = im.filter(ImageFilter.BoxBlur(24))
        im.alpha_composite(fotograma(round(t * FPS)))
        im.convert("RGB").save(SALIDA.replace(".mp4", f"_{t:05.2f}.jpg"), quality=90)
    print("total", round(TOTAL, 2), "s")
    sys.exit()

ff = subprocess.Popen(["ffmpeg", "-v", "error", "-y", "-i", os.path.join(BASE, "base.mov"),
                       "-f", "rawvideo", "-pix_fmt", "rgba", "-s", f"{W}x{H}", "-r", str(FPS), "-i", "-",
                       "-filter_complex", f"[0:v]split[v0][v1];[v1]boxblur=24:2,format=yuva420p,fade=t=in:st={T_CARD:.3f}:d=0.5:alpha=1[vb];"
                       "[v0][vb]overlay=format=auto[vf];[vf][1:v]overlay=format=auto:shortest=1,format=yuv420p[v]",
                       "-map", "[v]", "-map", "0:a", "-c:v", "libx264", "-preset", "slow", "-crf", "17",
                       "-profile:v", "high", "-r", str(FPS),
                       "-color_primaries", "bt709", "-color_trc", "bt709", "-colorspace", "bt709",
                       "-c:a", "aac", "-b:a", "192k", "-ar", "48000", "-movflags", "+faststart", SALIDA],
                      stdin=subprocess.PIPE)
for i in range(NFR):
    ff.stdin.write(fotograma(i).tobytes())
    if i % 150 == 0: print(f"{i}/{NFR}", flush=True)
ff.stdin.close(); ff.wait()
print("listo", SALIDA, round(TOTAL, 2), "s")
