# Informe de edición de reels · Tegia Legal (@tegialegal)

Fecha: 14/12/2026 · Material: `Brief-editar-reels-con-Claude-Community-Miriam.zip` (7 clips .MOV del iPhone, 4K HDR, 60 fps).

## Qué archivo es cada reel

Los 7 clips son tomas de **un solo reel: R01 · Salario mínimo 2027** (guion «Video 1»). Identificados
transcribiendo cada clip con Whisper y comparando la primera frase con el hook y los bloques del guion.

| Archivo | Duración | Primera frase (transcrita) | Bloque del guion | ¿Se usa? |
|---|---|---|---|---|
| IMG_5738.MOV | 10,4 s | «Si crees que el aumento del salario mínimo solo afecta a quienes ganan el mínimo…» | Hook (0–3 s) | Sí, 2,26–10,40 s |
| IMG_5739.MOV | 13,3 s | «Ya arrancó la negociación para el aumento del mínimo del 2027…» | Contexto (3–15 s) | Sí, en 3 partes, sin las pausas |
| IMG_5744.MOV | 16,2 s | «Te voy a dar dos tips… Primero, hay muchas cifras atadas al salario mínimo…» | Clave 1 | Sí, desde «Hay muchas cifras» hasta «la cuota del SENA» (4,78–11,92 s) |
| IMG_5748.MOV | 9,5 s | «Ya que si no contratas al aprendiz tienes que pagar 1,5 salarios de monetización…» | Clave 1 (repetición del final) | Sí, reemplaza el final fallido de 5744 |
| IMG_5755.MOV | 11,4 s | «Y la ñapa, no esperes el decreto… del 6, 8 y 10 %…» | Clave 3 («la ñapa»), toma 1 | **No** (toma alternativa) |
| IMG_5756.MOV | 11,5 s | «Y la ñapa, no esperes el decreto… del 8, 12 y 16 %…» | Clave 3 («la ñapa»), toma 2 | Sí, en 3 partes |
| IMG_5759.MOV | 3,2 s | «Escríbenos y te enviamos nuestra lista de chequeo.» | Cierre | Sí, bajo la tarjeta final |

## Planos que faltan

1. **Clave 2 del guion (no grabada):** «Revisa tus contratos con clientes y proveedores. Si tus tarifas no tienen
   cláusula de reajuste, en 2027 vas a pagar más nómina con los mismos ingresos.» En 5744 dices «Te voy a dar
   dos tips», pero solo hay uno más la ñapa. Para que no quede la promesa incumplida, **quité «Te voy a dar dos
   tips para que los tengas en cuenta. Primero,»** y el bloque empieza en «Hay muchas cifras…». Si grabas la
   clave 2 (≈ 10 s), la meto entre la cuota del SENA y la ñapa; el reel pasaría a unos 58 s (el brief pide 30–50 s).
2. **Cierre completo del guion (no grabado):** «En Tegia Legal te ayudamos a revisar contratos y nómina antes de que
   suba el mínimo. Comenta MÍNIMO…». Solo está «Escríbenos y te enviamos nuestra lista de chequeo». La tarjeta
   final dice «Comenta **MÍNIMO** y te la enviamos por mensaje», como el copy sugerido.
3. **Cifra actual del mínimo:** el guion dice «Hoy está en un millón setecientos cincuenta mil pesos», pero no
   está en la grabación. La puse **solo en pantalla** («HOY $1.750.905 · Salario mínimo 2026»), con el dato del guion.
4. Tomas de apoyo opcionales del guion (calculadora o Excel con tres escenarios): no venían; las barras de la ñapa cumplen esa función.
5. **R02, R03 y R04** (tercerización, reglamento interno, diciembre): no venían clips.

## Qué se hizo en R01

- **Archivo:** `R01/R01_salario-minimo-2027.mp4`: 48,3 s · 1080 × 1920 · 30 fps · H.264 + AAC · −14,4 LUFS. **Portada:** `R01/R01_portada.jpg` (1080 × 1920, título dentro de la zona 4:5).
- **Cortes:** empieza en la primera palabra; 10 tramos; pausas de más de 0,3 s quitadas; toma repetida y frase
  fallida («la prensa… pagar web») fuera. En los cortes dentro de un mismo clip, un acercamiento suave disimula el salto.
- **Color:** el iPhone grabó en HDR (HLG); convertido a SDR BT.709 para que Instagram no lo muestre lavado.
- **Audio:** filtro de graves, reducción de ruido y normalización. Sin música.
- **Subtítulos:** Montserrat ExtraBold, máximo 2 líneas, palabra activa en verde #2A5C44. Revisados con el guion:
  «cuota del SENA» (Whisper oía «cota de cena»), «1,5», «Gobierno», «al aprendiz».
- **Textos y efectos (banda superior, fuera de las zonas de Instagram):** titular editorial «El mínimo *no solo* sube
  la nómina» (03) · números que aparecen: $1.750.905, «30 dic.», 1,5 SMMLV (02) · «Sea lo que suba, *presupuéstalo* ya» ·
  lista «Cifras atadas al mínimo» (06, sin captura) · «LA ÑAPA» + barras +8 % / +12 % / +16 % (05) · tarjeta final con
  logo, «Comenta MÍNIMO» y @tegialegal (14).
- **Verificación:** transcribí el MP4 final con Whisper. Se escucha continuo, sin palabras cortadas, en este orden:
  hook → contexto → cifras atadas → cuota SENA → ñapa → cierre.

## Por confirmar antes de publicar

1. **¿Qué ñapa?** Usé la segunda toma (5756: **8, 12 y 16 %**) porque parece la corrección deliberada. El guion
   decía 6, 8 y 10 % (toma 5755). Si prefieres esa, se cambia en minutos.
2. **$1.750.905** como mínimo 2026 (dato del guion) y «13 SMMLV» para el salario integral: confirma las cifras.
3. **Cierre:** en el audio dices «Escríbenos» y en la tarjeta dice «Comenta MÍNIMO». ¿Lo dejamos así o la tarjeta dice «Escríbenos MÍNIMO por mensaje»?

## Cómo se rehace

Scripts en `herramientas/`: `base.py` (cortes, encuadre, HDR→SDR, audio) con `r01_segmentos.json`;
`r01_graficos.py` (subtítulos, efectos, tarjeta final); `portada.py`. La transcripción de los clips está en
`R01/transcripcion-clips.json`. Fuente Montserrat: paquete npm `@fontsource/montserrat` convertido a TTF.
El MP4 no se sube a GitHub (pesa 75 MB): está en la carpeta del proyecto y se entregó en el chat.
