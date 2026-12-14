"""R01 · Salario mínimo 2027 (estilo editorial sobrio, v3) — subtítulos, textos en pantalla, efectos y tarjeta final.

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


def panel(w, h, op=0.78, r=28, acento=True):
    im = Image.new("RGBA", (w, h), (0, 0, 0, 0)); d = ImageDraw.Draw(im)
    d.rounded_rectangle((0, 0, w - 1, h - 1), r, fill=(0, 0, 0, int(255 * op)))
    if acento:
        d.rounded_rectangle((0, 0, 9, h - 1), 4, fill=VERDE + (255,))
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
    def __init__(self, img, x, y, t0, t1, entra="sube", sale=0.22, dur=0.32, centro=False, sombra_=True):
        if sombra_:
            img, pad = sombra(img); x -= pad; y -= pad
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
        if self.entra == "sube" and p < 1:
            y += int(40 * (1 - ease_out(p)))
        elif self.entra == "pop" and p < 1:
            k = max(0.05, ease_back(p) * 0.35 + 0.65 if p < 1 else 1)
            k = 0.6 + 0.4 * ease_back(p)
            nw, nh = max(1, int(img.width * k)), max(1, int(img.height * k))
            img2 = img.resize((nw, nh), Image.LANCZOS)
            x += (img.width - nw) // 2; y += (img.height - nh) // 2; img = img2
        if alfa < 1:
            img = img.copy(); img.putalpha(img.getchannel("A").point(lambda v: int(v * alfa)))
        lienzo.alpha_composite(img, (int(x), int(y)))


capas = []

# ================================================================ ESTILO EDITORIAL SOBRIO (v3)
# Sin cajas ni píldoras: tipografía directa sobre el vídeo, un degradado suave arriba para que se lea,
# rótulos pequeños con una línea verde, entradas con fundido lento y pocos momentos de texto.
MX = 76                    # margen izquierdo del texto
TOP = 300                  # primera línea de texto (debajo de los 250 px de Instagram)


def rotulo(txt):
    """— RÓTULO pequeño, espaciado, color salvia, con una línea verde delante."""
    t = texto_img(txt, F(700, 26), SALVIA, track=5)
    im = Image.new("RGBA", (54 + t.width, max(t.height, 4)), (0, 0, 0, 0))
    ImageDraw.Draw(im).rectangle((0, im.height // 2 - 1, 38, im.height // 2 + 1), fill=VERDE + (255,))
    im.alpha_composite(t, (54, 0)); return im


def bloque(etq, lineas_, tam=58, sep=26):
    """Rótulo + líneas de titular. Cada línea es una lista de (texto, cursiva)."""
    r = rotulo(etq) if etq else None
    f1, fi = F(700, tam), F(700, tam, True)
    filas = []
    for ln in lineas_:
        partes = [texto_img(tx, fi if it else f1, SALVIA if it else BLANCO) for tx, it in ln]
        filas.append(partes)
    lh = int(tam * 1.18)
    h = (r.height + sep if r else 0) + lh * len(filas) + 10
    im = Image.new("RGBA", (W - MX - 120, h), (0, 0, 0, 0))
    y = 0
    if r: im.alpha_composite(r, (0, 0)); y = r.height + sep
    for partes in filas:
        x = 0
        for p in partes:
            im.alpha_composite(p, (x, y)); x += p.width
        y += lh
    return im


def cifra(etq, numero, nota, tam=104):
    r = rotulo(etq); n = texto_img(numero, F(700, tam)); no = texto_img(nota, F(500, 34))
    im = Image.new("RGBA", (W - MX - 120, r.height + 24 + n.height + 18 + no.height + 6), (0, 0, 0, 0))
    im.alpha_composite(r, (0, 0)); y = r.height + 24
    im.alpha_composite(n, (0, y)); y += n.height + 18
    im.alpha_composite(no, (0, y)); return im


class Suave(Capa):
    """Fundido + subida corta (18 px) en 0,45 s; salida en 0,3 s. Sombra suave, sin bordes."""
    def __init__(self, img, t0, t1, y=TOP, x=MX, retraso=0.0):
        img, pad = sombra(img, radio=18, op=0.45, dy=3)
        self.img, self.x, self.y, self.t0, self.t1 = img, x - pad, y - pad, t0 + retraso, t1
        self.entra, self.sale, self.dur = "suave", 0.3, 0.45

    def dibujar(self, lienzo, t):
        if t < self.t0 or t >= self.t1:
            return
        p = ease_out((t - self.t0) / self.dur); q = min(1, (self.t1 - t) / self.sale)
        a = min(p, q); img = self.img
        if a < 1:
            img = img.copy(); img.putalpha(img.getchannel("A").point(lambda v: int(v * a)))
        lienzo.alpha_composite(img, (int(self.x), int(self.y + 18 * (1 - p))))


tramos_texto = []          # (t0, t1) en que hay texto arriba → degradado


def poner(img, t0, t1, **kw):
    capas.append(Suave(img, t0, t1, **kw)); tramos_texto.append((t0, t1))


# 1 · Hook (visible desde el primer fotograma)
hook = bloque("SALARIO MÍNIMO 2027", [[("El mínimo ", False), ("no solo", True)], [("sube la nómina", False)]], tam=66)
capas.append(Suave(hook, -1, seg_fin("A"))); tramos_texto.append((-1, seg_fin("A")))

# 2 · Contexto: dos cifras
poner(cifra("HOY", "$1.750.905", "Salario mínimo 2026"), T("negociación", "B1"), seg_fin("B1"))
poner(cifra("SIN ACUERDO, DECRETO", "30 dic.", "Fecha límite para fijar el mínimo 2027"), T("30", "B2"), seg_fin("B2"))

# 3 · Clave 1: lista que se va completando
items = [("01", "Auxilio de transporte", T("auxilio", "C")),
         ("02", "Salario integral · 13 SMMLV", T("integral", "C")),
         ("03", "Cuota de aprendices SENA", T("cuota", "C"))]
fin_C = seg_fin("C")
poner(rotulo("CIFRAS ATADAS AL MÍNIMO"), T("cifras", "C"), fin_C)
for k, (num, txt, t0) in enumerate(items):
    n = texto_img(num, F(600, 30), SALVIA); tx = texto_img(txt, F(600, 42))
    fila = Image.new("RGBA", (760, 60), (0, 0, 0, 0))
    fila.alpha_composite(n, (0, (60 - n.height) // 2 + 3)); fila.alpha_composite(tx, (64, (60 - tx.height) // 2))
    poner(fila, t0, fin_C, y=TOP + 58 + k * 74)

# 4 · Cuota SENA
poner(cifra("SI NO CONTRATAS APRENDICES", "1,5 SMMLV", "Por cada cupo, cada mes"), T("1,5", "D"), seg_fin("D"))

# 5 · Clave 2: contratos
poner(bloque("CLAVE 2 · CONTRATOS", [[("¿Tus tarifas tienen", False)], [("cláusula de reajuste", True), ("?", False)]], tam=56),
      T("si", "G2"), seg_fin("G2"))
poner(bloque("SI NO LA TIENEN", [[("Más nómina,", False)], [("menos ingresos", True)]], tam=56), seg_ini("G3"), seg_fin("G3"))

# 6 · La ñapa: titular y barras finas
poner(bloque("LA ÑAPA", [[("No esperes ", False), ("el decreto", True)]], tam=56), T("ñapa", "E1"), seg_fin("E1"))
barras = [("+8 %", 8, T("8", "E2")), ("+12 %", 12, T("12", "E2")), ("+16 %", 16, T("16 %", "E2"))]
t_bar0 = T("proyección", "E2"); fin_barras = seg_fin("E3")
poner(rotulo("PROYECTA TU NÓMINA 2027"), t_bar0, fin_barras)
ETQ = {e: texto_img(e, F(600, 34)) for e, _, _ in barras}


def dibujar_barras(lienzo, t):
    if t < t_bar0 or t >= fin_barras:
        return
    a = min(ease_out((t - t_bar0) / 0.45), (fin_barras - t) / 0.3, 1)
    capa = Image.new("RGBA", (W, 340), (0, 0, 0, 0)); d = ImageDraw.Draw(capa)
    base_y = 300; hmax = 150; bw = 84; gap = 130; x = MX + 10
    d.line((MX, base_y + 1, MX + 640, base_y + 1), fill=BLANCO + (110,), width=2)
    for etq, v, t0 in barras:
        p = ease_out((t - t0) / 0.7) if t >= t0 else 0
        h = int(hmax * v / 16 * p)
        if h > 0:
            d.rectangle((x, base_y - h, x + bw, base_y), fill=(SALVIA if v == 16 else BLANCO) + (235 if v == 16 else 200,))
            e = ETQ[etq]; ea = e.copy(); ea.putalpha(e.getchannel("A").point(lambda q: int(q * min(1, p * 1.4))))
            capa.alpha_composite(ea, (x + (bw - e.width) // 2, base_y - h - e.height - 14))
        x += bw + gap
    capa, pad = sombra(capa, radio=16, op=0.35, dy=2)
    if a < 1:
        capa.putalpha(capa.getchannel("A").point(lambda q: int(q * a)))
    lienzo.alpha_composite(capa, (-pad, TOP + 10 - pad))


# Degradado superior: solo mientras hay texto arriba (entra y sale con fundido)
DEGRADADO = Image.new("RGBA", (W, 980), (0, 0, 0, 0))
_dd = ImageDraw.Draw(DEGRADADO)
for y in range(980):
    _dd.line((0, y, W, y), fill=(0, 0, 0, int(185 * (1 - y / 980) ** 1.3)))


def dibujar_degradado(lienzo, t):
    a = 0
    for t0, t1 in tramos_texto:
        if t0 - 0.4 <= t < t1 + 0.4:
            a = max(a, min(1, (t - (t0 - 0.4)) / 0.5 if t0 > 0 else 1, (t1 + 0.4 - t) / 0.5))
    if a > 0:
        g = DEGRADADO if a >= 1 else DEGRADADO.copy()
        if a < 1: g.putalpha(g.getchannel("A").point(lambda v: int(v * a)))
        lienzo.alpha_composite(g, (0, 0))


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


# ---------------------------------------------------------------- SUBTÍTULOS (máx. 2 líneas, sin resaltado)
FS = F(700, 54); MAXL = 22


def grupos():
    gs, act = [], []
    for p in palabras:
        if p[3] == "F":
            continue
        if act and (act[-1][3] != p[3] or len(" ".join(x[2] for x in act + [p])) > 2 * MAXL or len(act) >= 7):
            gs.append(act); act = []
        act.append(p)
        if p[2][-1] in ",.:?" and len(" ".join(x[2] for x in act)) >= 10:
            gs.append(act); act = []
    if act: gs.append(act)
    return gs


GR = grupos()


def lineas(ws):
    txt = lambda q: " ".join(x[2] for x in q)
    if len(txt(ws)) <= MAXL:
        return [ws]
    mejor = min(range(1, len(ws)), key=lambda k: max(len(txt(ws[:k])), len(txt(ws[k:]))))
    return [ws[:mejor], ws[mejor:]]


def limpio(tx, ultimo):
    return tx.rstrip(".") if ultimo else tx


_cache = {}


def subtitulo(gi):
    if gi in _cache: return _cache[gi]
    ws = GR[gi]; ls = lineas(ws); alto = 68
    capa_t = Image.new("RGBA", (W, alto * len(ls) + 30), (0, 0, 0, 0)); dt = ImageDraw.Draw(capa_t)
    y = 12
    for li in ls:
        s = " ".join(limpio(w[2], w is ws[-1]) for w in li)
        dt.text((CX - FS.getlength(s) / 2, y), s, font=FS, fill=BLANCO, stroke_width=1, stroke_fill=(0, 0, 0, 150))
        y += alto
    _cache[gi] = sombra(capa_t, radio=12, op=0.75, dy=2)
    return _cache[gi]


def dibujar_sub(lienzo, t):
    for gi, ws in enumerate(GR):
        t0 = ws[0][0]; t1 = GR[gi + 1][0][0] if gi + 1 < len(GR) else ws[-1][1] + 0.2
        t1 = min(t1, ws[-1][1] + 0.5, seg_fin(ws[0][3]))
        if t0 <= t < t1:
            im, pad = subtitulo(gi)
            lienzo.alpha_composite(im, (0, int(SUB_Y - im.height / 2)))
            return


# ---------------------------------------------------------------- render
def fotograma(i):
    t = i / FPS
    c = Image.new("RGBA", (W, H), (0, 0, 0, 0))
    dibujar_degradado(c, t)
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
