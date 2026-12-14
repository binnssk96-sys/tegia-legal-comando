# Informe de edición de reels · Tegia Legal (@tegialegal)

Fecha: 14/12/2026 · Material: `Brief-editar-reels-con-Claude-Community-Miriam.zip` (7 clips .MOV del iPhone, 4K HDR, 60 fps) + IMG_5751 e IMG_5754 enviados después.

## Qué archivo es cada reel

Los 9 clips son tomas de **un solo reel: R01 · Salario mínimo 2027** (guion «Video 1»). Identificados
transcribiendo cada clip con Whisper y comparando la primera frase con el hook y los bloques del guion.

| Archivo | Primera frase (transcrita) | Bloque del guion | ¿Se usa? |
|---|---|---|---|
| IMG_5738.MOV | «Si crees que el aumento del salario mínimo solo afecta…» | Hook | Sí |
| IMG_5739.MOV | «Ya arrancó la negociación para el aumento del mínimo del 2027…» | Contexto | Sí (3 partes, sin pausas) |
| IMG_5744.MOV | «Te voy a dar dos tips… Primero, hay muchas cifras…» | Clave 1 | Sí, desde «Primero,» hasta «la cuota del SENA» |
| IMG_5748.MOV | «Ya que si no contratas al aprendiz…» | Clave 1 (final repetido) | Sí, reemplaza el final fallido de 5744 |
| IMG_5751.MOV | «Dos. Revisar tus contratos… Si tus contratos no tienen…» | Clave 2, toma 1 | No |
| IMG_5754.MOV | «Dos. Revisa tus contratos… Si tus tarifas no tienen…» | Clave 2, toma 2 | **Sí** (la mejor: dice «Revisa» y «tarifas» como el guion, no repite «contratos», más ágil) |
| IMG_5755.MOV | «Y la ñapa… del 6, 8 y 10 %…» | Ñapa, toma 1 | No |
| IMG_5756.MOV | «Y la ñapa… del 8, 12 y 16 %…» | Ñapa, toma 2 | **Sí** (decisión del 14/12) |
| IMG_5759.MOV | «Escríbenos y te enviamos nuestra lista de chequeo.» | Cierre | Sí, bajo la tarjeta final |

## Planos que faltan

- Ninguno para R01. La frase «Te voy a dar dos tips para que los tengas en cuenta» sigue fuera para ganar ritmo; la
  numeración queda «Primero… Dos… Y la ñapa».
- Tomas de apoyo opcionales del guion (calculadora o Excel): no venían; no son necesarias.
- **R02, R03 y R04**: sin clips.

## Qué se hizo en R01 (versión 2, 14/12/2026)

- **Archivo:** `R01/R01_salario-minimo-2027.mp4` — 59,9 s · 1080 × 1920 · 30 fps · H.264 + AAC · −14,2 LUFS.
  **Portada:** `R01/R01_portada.jpg` (sin cambios).
- **Duración:** el brief pide 30–50 s; con la clave 2 queda en 59,9 s, como la duración del guion (60 s).
- **Cortes:** 14 tramos, empieza en la primera palabra, pausas de más de 0,3 s fuera, punch-in en los cortes dentro de un clip.
- **Color y audio:** HDR (HLG) → SDR BT.709; filtro de graves, reducción de ruido y normalización. Sin música.
- **Subtítulos:** Montserrat ExtraBold, 2 líneas máx., palabra activa en verde; corregidos con el guion («cuota del SENA», «1,5», «Gobierno», «Dos.»).
- **Textos y efectos:** «El mínimo *no solo* sube la nómina» · $1.750.905 · «30 dic.» · «Sea lo que suba, *presupuéstalo* ya» ·
  lista «Cifras atadas al mínimo» · «1,5 SMMLV» · **clave 2:** «Revisa tus contratos *y tus tarifas*» → «¿Tienen cláusula *de reajuste*?» →
  «Más nómina, *menos ingresos*» · «LA ÑAPA» + barras +8 / +12 / +16 % · **tarjeta final: «¿Quieres nuestra lista de chequeo? ESCRÍBENOS y te la
  enviamos por mensaje · @tegialegal»**.
- **Verificación:** transcripción del MP4 final con Whisper: continuo, sin palabras cortadas, orden hook → contexto → clave 1 → clave 2 → ñapa → cierre.
- **Copy para Instagram (ajustado al cierre):** «¿Tu empresa ya hizo cuentas para 2027? El salario mínimo mueve mucho más que la nómina: auxilio de
  transporte, salario integral, cuota SENA y tus contratos. Escríbenos y te enviamos la lista de chequeo. #SalarioMínimo2027 #DerechoLaboral
  #Empresas #TegiaLegal #Medellín #RecursosHumanos»

## Por confirmar antes de publicar

- Cifras en pantalla: $1.750.905 (mínimo 2026, dato del guion) y «13 SMMLV» (salario integral).

## Cómo se rehace

Scripts en `herramientas/`: `base.py` (cortes, encuadre, HDR→SDR, audio) con `r01_segmentos.json`;
`r01_graficos.py` (subtítulos, efectos, tarjeta final); `portada.py`. La transcripción de los clips está en
`R01/transcripcion-clips.json`. Fuente Montserrat: paquete npm `@fontsource/montserrat` convertido a TTF.
El MP4 no se sube a GitHub (pesa 96 MB): está en la carpeta del proyecto y se entregó en el chat.
