# Informe de edición de reels · Tegia Legal (@tegialegal)

Fecha: 14/12/2026 · Material: `Brief-editar-reels-con-Claude-Community-Miriam.zip` (7 clips .MOV del iPhone, 4K HDR, 60 fps) + IMG_5751 e IMG_5754 enviados después.

## Qué archivo es cada reel

Los 9 clips son tomas de **un solo reel: R01 · Salario mínimo 2027** (guion «Video 1»). Identificados
transcribiendo cada clip con Whisper y comparando la primera frase con el hook y los bloques del guion.

| Archivo | Primera frase (transcrita) | Bloque del guion | ¿Se usa? |
|---|---|---|---|
| IMG_5738.MOV | «Si crees que el aumento del salario mínimo solo afecta…» | Hook | Sí |
| IMG_5739.MOV | «Ya arrancó la negociación para el aumento del mínimo del 2027…» | Contexto | Sí (3 partes, sin pausas) |
| IMG_5744.MOV | «Te voy a dar dos tips… Primero, hay muchas cifras…» | Clave 1 | Sí, desde «Te voy a dar dos tips» hasta «la cuota del SENA» |
| IMG_5748.MOV | «Ya que si no contratas al aprendiz…» | Clave 1 (final repetido) | Sí, reemplaza el final fallido de 5744 |
| IMG_5751.MOV | «Dos. Revisar tus contratos… Si tus contratos no tienen…» | Clave 2, toma 1 | No |
| IMG_5754.MOV | «Dos. Revisa tus contratos… Si tus tarifas no tienen…» | Clave 2, toma 2 | **Sí** (la mejor: dice «Revisa» y «tarifas» como el guion, no repite «contratos», más ágil) |
| IMG_5755.MOV | «Y la ñapa… del 6, 8 y 10 %…» | Ñapa, toma 1 | No |
| IMG_5756.MOV | «Y la ñapa… del 8, 12 y 16 %…» | Ñapa, toma 2 | **Sí** (decisión del 14/12) |
| IMG_5759.MOV | «Escríbenos y te enviamos nuestra lista de chequeo.» | Cierre | Sí, bajo la tarjeta final |

## Planos que faltan

- Ninguno para R01. Incluye «Te voy a dar dos tips para que los tengas en cuenta» (pedido del 14/12); la
  numeración queda «dos tips: Primero… Dos… Y la ñapa».
- Tomas de apoyo opcionales del guion (calculadora o Excel): no venían; no son necesarias.
- **R02, R03 y R04**: sin clips.

## Qué se hizo en R01 (versión 4, 14/12/2026)

- **Archivo:** `R01/R01_salario-minimo-2027.mp4` — 62,6 s · 1080 × 1920 · 30 fps · H.264 + AAC · −14,2 LUFS.
  Versiones anteriores para comparar: `_v2-cajas.mp4` (cajas originales) y `_v3-sobrio.mp4` (sin cajas). **Portada:** `R01/R01_portada.jpg`.
- **Mezcla pedida por el usuario:** cajas y subtítulos de la versión con cajas + tarjeta final de la versión sobria + la frase «Te voy a dar dos tips».
- **Ajustes a las cajas:** más pequeñas (terminan hacia y ≈ 540 px, lejos de la cabeza); degradado horizontal (70 % de opacidad a la izquierda → 30 % a la derecha);
  bordes difuminados; línea verde lateral que se desvanece en los extremos; sombra más ligera; entran con fundido y subida corta (sin rebote) y salen con fundido.
- **Subtítulos:** mismo estilo (Montserrat ExtraBold con la palabra activa en verde), un poco más pequeños (60 px) y con el resaltado algo transparente y de bordes suaves.
- **Tarjeta final:** vídeo desenfocado de fondo, logo, «¿Quieres nuestra lista de chequeo?», **ESCRÍBENOS** pequeño en un contorno fino, «y te la enviamos por mensaje», @tegialegal.
- **Cortes, color y audio:** 15 tramos, sin silencios de más de 0,3 s; HDR → SDR; voz limpia y normalizada; sin música.
- **Duración:** 62,6 s (el brief pide 30–50 s; el guion, 60 s).
- **Copy de Instagram (final, 14/12/2026):**

  > ¿Crees que el aumento del salario mínimo solo afecta a quienes ganan el mínimo? Tu nómina 2027 depende de mucho más.
  >
  > Ya arrancó la negociación del mínimo para 2027 y, si no hay acuerdo, el Gobierno lo decreta antes del 30 de diciembre. Mientras tanto, revisa esto:
  >
  > 1️⃣ Las cifras atadas al mínimo: auxilio de transporte, salario integral (mínimo 13 SMMLV) y cuota de aprendices SENA: si no los contratas, pagas 1,5 SMMLV por cada cupo, cada mes.
  >
  > 2️⃣ Tus contratos con clientes y proveedores: si tus tarifas no tienen cláusula de reajuste, en 2027 vas a pagar más nómina con menos ingresos.
  >
  > ➕ La ñapa: no esperes el decreto. Proyecta tu nómina con incrementos del 8 %, 12 % y 16 % para que el 2 de enero no te tome por sorpresa.
  >
  > ¿Quieres nuestra lista de chequeo? Escríbenos por mensaje y te la enviamos.
  >
  > Guárdalo y compártelo con tu equipo de talento humano o con tu contador.
  >
  > #SalarioMínimo2027 #DerechoLaboral #Empresas #Nómina #RecursosHumanos #TalentoHumano #ReformaLaboral #Medellín #TegiaLegal

## Por confirmar antes de publicar

- Cifras en pantalla: $1.750.905 (mínimo 2026, dato del guion) y «13 SMMLV» (salario integral).

## Cómo se rehace

Scripts en `herramientas/`: `base.py` (cortes, encuadre, HDR→SDR, audio) con `r01_segmentos.json`;
`r01_graficos.py` (subtítulos, efectos, tarjeta final); `portada.py`. La transcripción de los clips está en
`R01/transcripcion-clips.json`. Fuente Montserrat: paquete npm `@fontsource/montserrat` convertido a TTF.
Los MP4 no se suben a GitHub (pesan ~100 MB): está en la carpeta del proyecto y se entregó en el chat.
