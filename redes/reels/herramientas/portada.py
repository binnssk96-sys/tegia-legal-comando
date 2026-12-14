"""Portada 1080x1920 de un reel: fotograma + degradado + título dentro de la zona 4:5 del perfil.
Uso: python3 -I portada.py FOTOGRAMA.png FUENTES MARCA SALIDA.jpg "LÍNEA 1" "LÍNEA 2" "Bajada"
"""
import os, sys
from PIL import Image, ImageDraw, ImageFont

fot, FUENTES, MARCA, SALIDA, l1, l2, bajada = sys.argv[1:8]
W, H = 1080, 1920
Z0, Z1 = (H - 1350) // 2, (H + 1350) // 2      # zona 4:5 visible en la cuadrícula del perfil (285–1635)
VERDE, SALVIA, BLANCO = (42, 92, 68), (179, 198, 190), (255, 255, 255)
F = lambda p, t, i=False: ImageFont.truetype(os.path.join(FUENTES, f"Montserrat-{p}-{'italic' if i else 'normal'}.ttf"), t)

im = Image.open(fot).convert("RGBA").resize((W, H))
grad = Image.new("RGBA", (W, H), (0, 0, 0, 0)); g = ImageDraw.Draw(grad)
for y in range(H):                                   # degradado negro desde la mitad hacia abajo
    a = 0 if y < 940 else min(235, int(235 * ((y - 940) / 520) ** 1.3))
    g.line((0, y, W, y), fill=(0, 0, 0, a))
im.alpha_composite(grad)
d = ImageDraw.Draw(im)

def centro(txt, f, y, color=BLANCO):
    w = f.getlength(txt); d.text(((W - w) / 2, y), txt, font=f, fill=color); return f.getbbox(txt)[3]

y = 1130
pl_f = F(700, 30); pl = "REFORMA Y NÓMINA"; pw = sum(pl_f.getlength(c) + 3 for c in pl) + 52
d.rounded_rectangle(((W - pw) / 2, y, (W + pw) / 2, y + 60), 30, fill=VERDE)
x = (W - pw) / 2 + 26
for c in pl:
    d.text((x, y + 14), c, font=pl_f, fill=BLANCO); x += pl_f.getlength(c) + 3
y += 92
y += centro(l1, F(900, 112), y) + 4
y += centro(l2, F(900, 112, True), y, SALVIA) + 28
centro(bajada, F(600, 44), y)

logo = Image.open(os.path.join(MARCA, "logo-blanco.png")).convert("RGBA")
logo = logo.crop(logo.getbbox()); logo = logo.resize((300, int(logo.height * 300 / logo.width)), Image.LANCZOS)
im.alpha_composite(logo, ((W - logo.width) // 2, Z1 - logo.height - 40))
im.convert("RGB").save(SALIDA, quality=93)
print("portada", SALIDA)
