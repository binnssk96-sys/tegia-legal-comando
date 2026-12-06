// Membrete moderno de Tegia Legal (Word) y la política de datos dentro del membrete.
// Uso: node sitio/herramientas/membrete.js --firma FIRMA.png --salida DIR [--cedula "1.234.567"] [--publica]
//   → DIR/Membrete-Tegia-Legal.docx y DIR/Politica-tratamiento-datos-Tegia-Legal.docx
//   Con --publica la política sale SIN la firma escaneada, con la leyenda "Firmado por …" (para publicar en la web):
//   → DIR/Politica-tratamiento-datos-Tegia-Legal-publica.docx
// La firma y la cédula NO se guardan en el repositorio: se pasan al ejecutar.
const fs = require('fs');
const path = require('path');
const {
  Document, Packer, Paragraph, TextRun, ImageRun, Header, Footer, Table, TableRow, TableCell,
  WidthType, BorderStyle, AlignmentType, PageNumber, ShadingType, TabStopType, LevelFormat,
  HorizontalPositionRelativeFrom, VerticalPositionRelativeFrom, TextWrappingType, VerticalAlign,
  HeadingLevel, LineRuleType,
} = require('docx');

const arg = (n) => { const i = process.argv.indexOf('--' + n); return i > 0 ? process.argv[i + 1] : null; };
const RAIZ = path.resolve(__dirname, '../..');
const FIRMA = arg('firma');
const SALIDA = arg('salida');
const CEDULA = arg('cedula');
const PUBLICA = process.argv.includes('--publica');
const PRINCIPAL = require.main === module;   // también se puede usar como módulo (encabezado y pie del membrete)
if (PRINCIPAL && (!FIRMA || !SALIDA)) { console.error('Faltan --firma y --salida'); process.exit(1); }

// Paleta del manual de marca: negro y gris predominan; verde solo en acentos.
const C = { tinta: '111312', carbon: '3D4543', verde: '2A5C44', gris: '6F7673', linea: 'DFE6E2', suave: 'F2F5F3' };
const FUENTE = 'Montserrat';
const ANCHO = 9360; // carta con márgenes de 1": 12240 - 2*1440

const leer = (p) => fs.readFileSync(p);
const LOGO = leer(path.join(RAIZ, 'sitio/marca/logo-tegia-2000.png'));      // 2000 x 307
// Pie del membrete original del usuario (correo, barra con la web y caballo), recortado de su JPEG en tono salvia.
const PIE = leer(path.join(RAIZ, 'sitio/marca/pie-membrete-salvia.png')); // 923 x 337
const IMG_FIRMA = FIRMA ? leer(FIRMA) : null;                                                // 310 x 166
// Barra verde de 1 px que se estira como filete vertical en el borde izquierdo de la página.
const VERDE_PX = leer(path.join(RAIZ, 'sitio/marca/verde-marca-1px.png'));     // 1 x 1, #2A5C44

// Las líneas con imagen van a interlineado sencillo proporcional, o el programa las recorta.
const IMG = { before: 0, after: 0, line: 240, lineRule: LineRuleType.AUTO };
const sinBorde = { style: BorderStyle.NONE, size: 0, color: 'FFFFFF' };
const sinBordes = { top: sinBorde, bottom: sinBorde, left: sinBorde, right: sinBorde, insideHorizontal: sinBorde, insideVertical: sinBorde };

function encabezado() {
  const filete = new Paragraph({
    spacing: IMG,
    children: [new ImageRun({
      type: 'png', data: VERDE_PX, transformation: { width: 7, height: 1056 },
      floating: {
        horizontalPosition: { relative: HorizontalPositionRelativeFrom.PAGE, offset: 0 },
        verticalPosition: { relative: VerticalPositionRelativeFrom.PAGE, offset: 0 },
        wrap: { type: TextWrappingType.NONE }, behindDocument: true, allowOverlap: true,
      },
    })],
  });
  const contacto = (t) => new Paragraph({
    alignment: AlignmentType.RIGHT, spacing: { before: 0, after: 20 },
    children: [new TextRun({ text: t, font: FUENTE, size: 15, color: C.gris, characterSpacing: 10 })],
  });
  const tabla = new Table({
    width: { size: ANCHO, type: WidthType.DXA }, columnWidths: [5560, 3800], borders: sinBordes,
    rows: [new TableRow({ children: [
      new TableCell({ width: { size: 5560, type: WidthType.DXA }, borders: sinBordes, verticalAlign: VerticalAlign.CENTER,
        children: [new Paragraph({ spacing: IMG, children: [new ImageRun({ type: 'png', data: LOGO, transformation: { width: 215, height: 33 } })] })] }),
      new TableCell({ width: { size: 3800, type: WidthType.DXA }, borders: sinBordes, verticalAlign: VerticalAlign.CENTER,
        children: [contacto('+57 304 683 0354')] }),
    ] })],
  });
  const linea = new Paragraph({
    spacing: { before: 120, after: 0 },
    border: { bottom: { style: BorderStyle.SINGLE, size: 8, color: C.verde, space: 1 } },
    children: [],
  });
  return new Header({ children: [filete, tabla, linea] });
}

function pie() {
  const txt = (o) => new TextRun({ font: FUENTE, size: 15, color: C.gris, ...o });
  const numero = new Paragraph({ spacing: IMG, children: [
    txt({ text: 'Página ' }), txt({ children: [PageNumber.CURRENT], color: C.tinta, bold: true }),
    txt({ text: ' de ' }), txt({ children: [PageNumber.TOTAL_PAGES] })] });
  const elemento = new Paragraph({ alignment: AlignmentType.RIGHT, spacing: IMG,
    children: [new ImageRun({ type: 'png', data: PIE, transformation: { width: 196, height: 72 } })] });
  const tabla = new Table({
    width: { size: ANCHO, type: WidthType.DXA }, columnWidths: [ANCHO - 3200, 3200], borders: sinBordes,
    rows: [new TableRow({ children: [
      new TableCell({ width: { size: ANCHO - 3200, type: WidthType.DXA }, borders: sinBordes, verticalAlign: VerticalAlign.BOTTOM, children: [numero] }),
      new TableCell({ width: { size: 3200, type: WidthType.DXA }, borders: sinBordes, verticalAlign: VerticalAlign.BOTTOM, children: [elemento] }),
    ] })],
  });
  return new Footer({ children: [tabla] });
}

const estilos = {
  default: {
    document: { run: { font: FUENTE, size: 20, color: C.carbon }, paragraph: { spacing: { line: 290, lineRule: LineRuleType.AUTO, after: 120 } } },
    title: { run: { font: FUENTE, size: 36, bold: true, color: C.tinta }, paragraph: { spacing: { before: 120, after: 80, line: 276, lineRule: LineRuleType.AUTO }, keepNext: true } },
    heading1: { run: { font: FUENTE, size: 23, bold: true, color: C.tinta }, paragraph: { spacing: { before: 300, after: 100 }, keepNext: true, keepLines: true } },
  },
};
const numeracion = {
  config: [
    { reference: 'vinetas', levels: [{ level: 0, format: LevelFormat.BULLET, text: '•', alignment: AlignmentType.LEFT,
      style: { run: { color: C.verde }, paragraph: { indent: { left: 400, hanging: 260 } } } }] },
    { reference: 'numeros', levels: [{ level: 0, format: LevelFormat.DECIMAL, text: '%1.', alignment: AlignmentType.LEFT,
      style: { run: { color: C.verde, bold: true }, paragraph: { indent: { left: 400, hanging: 300 } } } }] },
  ],
};
const pagina = {
  page: { size: { width: 12240, height: 15840 }, margin: { top: 2150, bottom: 1900, left: 1440, right: 1440, header: 560, footer: 480 } },
};

// Texto con **negritas** → runs
function runs(texto, extra = {}) {
  return texto.split(/(\*\*.+?\*\*)/).filter(Boolean).map((t) => t.startsWith('**')
    ? new TextRun({ text: t.slice(2, -2), bold: true, color: C.tinta, ...extra })
    : new TextRun({ text: t, ...extra }));
}

function bloqueFirma({ constancia, lineas, publica = false }) {
  const out = [];
  if (constancia) out.push(new Paragraph({ keepNext: true, spacing: { before: 360, after: 120 }, children: runs(constancia) }));
  if (publica) {
    out.push(new Paragraph({ keepNext: true, spacing: { before: 240, after: 60 }, children: [new TextRun({ text: 'Firmado por ' + lineas[0], italics: true, color: C.tinta })] }));
    lineas.slice(1).forEach((l, i, a) => out.push(new Paragraph({ keepNext: i < a.length - 1, spacing: { before: 0, after: 20 },
      children: [new TextRun({ text: l, color: C.gris, size: 18 })] })));
    return out;
  }
  out.push(new Paragraph({ keepNext: true, spacing: { ...IMG, before: constancia ? 240 : 480 },
    children: [new ImageRun({ type: 'png', data: IMG_FIRMA, transformation: { width: 155, height: 83 } })] }));
  out.push(new Paragraph({ keepNext: true, spacing: { before: 0, after: 60 }, indent: { right: 5600 },
    border: { top: { style: BorderStyle.SINGLE, size: 6, color: C.tinta, space: 4 } }, children: [] }));
  lineas.forEach((l, i) => out.push(new Paragraph({ keepNext: i < lineas.length - 1, spacing: { before: 0, after: 20 },
    children: [new TextRun({ text: l, bold: i === 0, color: i === 0 ? C.tinta : C.gris, size: i === 0 ? 20 : 18 })] })));
  return out;
}

function documento(hijos) {
  return new Document({
    creator: 'Tegia Legal', title: 'Tegia Legal', styles: estilos, numbering: numeracion,
    sections: [{ properties: pagina, headers: { default: encabezado() }, footers: { default: pie() }, children: hijos }],
  });
}

// ---------- 1. Membrete en blanco ----------
const membrete = documento([
  new Paragraph({ spacing: { after: 240 }, children: [new TextRun({ text: 'Envigado, [fecha]', color: C.gris })] }),
  new Paragraph({ children: [new TextRun({ text: 'Escribe aquí el contenido del documento.', color: C.gris })] }),
  ...bloqueFirma({ lineas: ['María Camila Ramírez Gómez', 'Tegia Legal'] }),
]);

// ---------- 2. Política dentro del membrete ----------
function politica() {
  const md = fs.readFileSync(path.join(RAIZ, 'docs/politica-tratamiento-datos-aprobada.md'), 'utf8').split('\n---\n')[0];
  const L = md.split('\n');
  // El último párrafo del texto viaja con la firma, para que la firma nunca quede sola en una página.
  let ultimo = L.length - 1; while (ultimo > 0 && !L[ultimo].trim()) ultimo--;
  const hijos = [];
  let instancia = 0;
  const anchos = { 'Dato': [2200, 7160], 'Canal': [2700, 2900, 3760], 'Autorización': [2500, 2600, 4260], 'Trámite': [3560, 2900, 2900], 'Datos': [2860, 2300, 4200] };
  for (let i = 0; i < L.length; i++) {
    const l = L[i];
    if (l.startsWith('# ')) { hijos.push(new Paragraph({ heading: HeadingLevel.TITLE, children: [new TextRun(l.slice(2).replace(' — Tegia Legal', ''))] })); continue; }
    if (l.startsWith('**Vigente')) {
      hijos.push(new Paragraph({ spacing: { after: 280 }, children: [new TextRun({ text: l.replace(/\*/g, '').toUpperCase(), bold: true, color: C.verde, size: 16, characterSpacing: 30 })] }));
      continue;
    }
    if (l.startsWith('>') || !l.trim()) continue;
    if (l.startsWith('## ')) { hijos.push(new Paragraph({ heading: HeadingLevel.HEADING_1, children: [new TextRun(l.slice(3))] })); continue; }
    if (l.startsWith('|')) {
      const filas = [];
      while (i < L.length && L[i].startsWith('|')) {
        const celdas = L[i].replace(/^\||\|$/g, '').split('|').map((c) => c.trim());
        if (!/^[-:\s]+$/.test(celdas.join(''))) filas.push(celdas);
        i++;
      }
      i--;
      const cols = anchos[filas[0][0]] || Array(filas[0].length).fill(Math.floor(ANCHO / filas[0].length));
      const borde = { style: BorderStyle.SINGLE, size: 4, color: C.linea };
      const bordes = { top: borde, bottom: borde, left: borde, right: borde };
      hijos.push(new Table({
        width: { size: ANCHO, type: WidthType.DXA }, columnWidths: cols,
        rows: filas.map((f, r) => new TableRow({ cantSplit: true, tableHeader: r === 0, children: f.map((c, k) => {
          let texto = c;
          if (texto.includes('[en el documento original]')) texto = CEDULA ? texto.replace('[en el documento original]', CEDULA) : null;
          return new TableCell({
            width: { size: cols[k], type: WidthType.DXA }, borders: bordes,
            shading: r === 0 ? { type: ShadingType.CLEAR, fill: C.suave, color: 'auto' } : undefined,
            margins: { top: 80, bottom: 80, left: 120, right: 120 },
            children: [new Paragraph({ spacing: { after: 0, line: 260 }, children: runs(texto ?? '', {
              size: r === 0 ? 16 : 18, bold: r === 0 || k === 0, color: r === 0 || k === 0 ? C.tinta : C.carbon }) })],
          });
        }) })).filter((row, r) => !(filas[r].join(' ').includes('[en el documento original]') && !CEDULA)),
      }));
      hijos.push(new Paragraph({ spacing: { after: 60 }, children: [] }));
      continue;
    }
    if (/^(- |\d+\. )/.test(l)) {
      const ordenada = /^\d/.test(l);
      if (ordenada) instancia++;
      while (i < L.length && /^(- |\d+\. )/.test(L[i])) {
        hijos.push(new Paragraph({ numbering: { reference: ordenada ? 'numeros' : 'vinetas', level: 0, instance: ordenada ? instancia : 0 },
          spacing: { after: 60 }, children: runs(L[i].replace(/^(- |\d+\. )/, '')) }));
        i++;
      }
      i--;
      continue;
    }
    hijos.push(new Paragraph({ keepNext: i === ultimo, keepLines: i === ultimo, children: runs(l) }));
  }
  const lineas = ['María Camila Ramírez Gómez'];
  if (CEDULA) lineas.push('C.C. ' + CEDULA);
  lineas.push('Responsable del tratamiento — Tegia Legal');
  hijos.push(...bloqueFirma({ constancia: 'En constancia se firma en Envigado, el 30 de noviembre de 2026.', lineas, publica: PUBLICA }));
  return documento(hijos);
}

module.exports = { encabezado, pie, estilos, numeracion, pagina, runs, C, FUENTE, ANCHO };

if (PRINCIPAL) (async () => {
  fs.mkdirSync(SALIDA, { recursive: true });
  for (const [doc, nombre] of [[membrete, 'Membrete-Tegia-Legal.docx'], [politica(), PUBLICA ? 'Politica-tratamiento-datos-Tegia-Legal-publica.docx' : 'Politica-tratamiento-datos-Tegia-Legal.docx']]) {
    fs.writeFileSync(path.join(SALIDA, nombre), await Packer.toBuffer(doc));
    console.log('listo:', nombre);
  }
})();
