// Documento Word con la secuencia de correos (opción B) para revisión y aprobación, dentro del membrete.
// Los textos salen de formulario/app/src/Plantillas.php (los mismos que enviará el sistema).
// Uso: node sitio/herramientas/secuencia-word.js SALIDA.docx
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { Document, Packer, Paragraph, TextRun, Table, TableRow, TableCell, WidthType, BorderStyle, ShadingType, HeadingLevel, AlignmentType } = require('docx');
const { encabezado, pie, estilos, numeracion, pagina, runs, C, ANCHO } = require('./membrete.js');

const RAIZ = path.resolve(__dirname, '../..');
const salida = process.argv[2];
if (!salida) { console.error('Uso: node secuencia-word.js SALIDA.docx'); process.exit(1); }

// Textos reales de las plantillas, con {nombre} en lugar del nombre de la persona
const php = `
spl_autoload_register(function($c){require ${JSON.stringify(RAIZ + '/formulario/app/src/')} . substr($c, strrpos($c, '\\\\') + 1) . '.php';});
$o = [];
foreach (Tegia\\Formulario\\Plantillas::PASOS as $paso => $def) { $o[] = ['paso' => $paso, 'def' => $def] + Tegia\\Formulario\\Plantillas::paso($paso, '{nombre}'); }
echo json_encode($o, JSON_UNESCAPED_UNICODE);`;
const pasos = JSON.parse(execFileSync('php', ['-r', php], { encoding: 'utf8' }));

const CUANDO = {
  bienvenida: 'Apenas la persona confirma su suscripción (día 0)',
  guia: '12 horas después, dentro del horario permitido',
  como_trabajamos: 'Día 7, dentro del horario permitido',
  oferta: 'Día 14, dentro del horario permitido',
};
const NOMBRE = { bienvenida: 'Bienvenida', guia: 'Guía práctica', como_trabajamos: 'Cómo trabajamos', oferta: 'Oferta de diagnóstico' };

const borde = { style: BorderStyle.SINGLE, size: 4, color: C.linea };
const bordes = { top: borde, bottom: borde, left: borde, right: borde };
const celda = (texto, ancho, cab = false) => new TableCell({
  width: { size: ancho, type: WidthType.DXA }, borders: bordes, margins: { top: 80, bottom: 80, left: 120, right: 120 },
  shading: cab ? { type: ShadingType.CLEAR, fill: C.suave, color: 'auto' } : undefined,
  children: [new Paragraph({ spacing: { after: 0, line: 260 }, children: [new TextRun({ text: texto, bold: cab, size: cab ? 16 : 18, color: cab ? C.tinta : C.carbon })] })],
});
const tabla = (cols, filas) => new Table({
  width: { size: ANCHO, type: WidthType.DXA }, columnWidths: cols,
  rows: filas.map((f, i) => new TableRow({ cantSplit: true, tableHeader: i === 0, children: f.map((t, k) => celda(t, cols[k], i === 0)) })),
});
const p = (t, o = {}) => new Paragraph({ children: runs(t, o.run || {}), ...o.par });
const vineta = (t) => new Paragraph({ numbering: { reference: 'vinetas', level: 0 }, spacing: { after: 60 }, children: runs(t) });
const h1 = (t) => new Paragraph({ heading: HeadingLevel.HEADING_1, children: [new TextRun(t)] });

const hijos = [
  new Paragraph({ heading: HeadingLevel.TITLE, children: [new TextRun('Secuencia de correos para suscriptores')] }),
  new Paragraph({ spacing: { after: 280 }, children: [new TextRun({ text: 'OPCIÓN B · BORRADOR PARA APROBACIÓN · ' + new Date().toLocaleDateString('es-CO', { day: 'numeric', month: 'long', year: 'numeric' }).toUpperCase(), bold: true, color: C.verde, size: 16, characterSpacing: 30 })] }),
  p('Estos son los cuatro correos que recibirá cada persona que marque la casilla "Quiero recibir contenidos e invitaciones por correo" y **confirme su suscripción** desde el enlace que le llega. Nadie los recibe sin esa doble confirmación. Mientras no se aprueben, la secuencia está en pausa.'),
  h1('Calendario'),
  tabla([2000, 3300, 1500, 2560], [['Correo', 'Cuándo sale', 'Tipo', 'Asunto'],
    ...pasos.map((x) => [NOMBRE[x.paso], CUANDO[x.paso], x.def.comercial ? 'Comercial' : 'Informativo', x.asunto])]),
  new Paragraph({ spacing: { after: 60 }, children: [] }),
  h1('Reglas que aplica el sistema'),
  vineta('**Horario (Ley 2300 de 2023 y numeral 11 de la política):** lunes a viernes de 7:00 a. m. a 7:00 p. m. y sábados de 8:00 a. m. a 3:00 p. m. Nunca domingos ni festivos; los festivos de Colombia se calculan solos, incluidos los que se pasan al lunes y los de Semana Santa. Si un correo vence fuera de horario, espera al siguiente horario permitido.'),
  vineta('**Frecuencia:** máximo un correo comercial por semana. Si dos comerciales quedaran a menos de 7 días, el segundo se corre.'),
  vineta('**Bienvenida y guía:** se tratan como informativas (opción B). La bienvenida sale apenas la persona confirma; la guía respeta el horario.'),
  vineta('**Baja:** cada correo trae el enlace "Darme de baja" y el botón "Cancelar suscripción" que muestran Gmail, Outlook y Yahoo. Al darse de baja se cancelan los correos pendientes; si tiene una consulta abierta, se sigue atendiendo.'),
  vineta('**Se detiene sola** si el correo rebota de forma definitiva o la persona lo marca como spam.'),
  vineta('**Medición:** se registran entregas, aperturas y clics (numeral 4 de la política), sin guardar la IP ni el navegador de quien abre.'),
  vineta('**Después de la oferta (día 14)** la persona pasa al boletín mensual, que se preparará aparte.'),
];

pasos.forEach((x, i) => {
  hijos.push(h1(`${i + 1}. ${NOMBRE[x.paso]}`));
  hijos.push(tabla([2000, 7360], [['Dato', 'Detalle'], ['Asunto', x.asunto], ['Cuándo', CUANDO[x.paso]], ['Tipo', x.def.comercial ? 'Comercial (cuenta para el tope semanal)' : 'Informativo']]));
  hijos.push(new Paragraph({ spacing: { before: 200, after: 80 }, children: [new TextRun({ text: 'TEXTO DEL CORREO', bold: true, size: 15, color: C.gris, characterSpacing: 30 })] }));
  for (const t of x.parrafos) {
    hijos.push(new Paragraph({ indent: { left: 280 }, border: { left: { style: BorderStyle.SINGLE, size: 12, color: C.linea, space: 10 } }, children: runs(t) }));
  }
  for (const b of [x.boton, x.boton2].filter(Boolean)) {
    hijos.push(new Paragraph({ indent: { left: 280 }, border: { left: { style: BorderStyle.SINGLE, size: 12, color: C.linea, space: 10 } },
      children: [new TextRun({ text: `[ Botón: ${b[0]} ]`, bold: true, color: C.verde }), new TextRun({ text: `  → ${b[1]}`, color: C.gris, size: 17 })] }));
  }
  hijos.push(new Paragraph({ indent: { left: 280 }, border: { left: { style: BorderStyle.SINGLE, size: 12, color: C.linea, space: 10 } }, children: [new TextRun('Equipo Tegia Legal')] }));
  hijos.push(new Paragraph({ spacing: { before: 160 }, children: [new TextRun({ text: 'Observaciones: ______________________________________________________________', color: C.gris })] }));
});

hijos.push(h1('Pie de todos los correos'));
hijos.push(new Paragraph({ indent: { left: 280 }, border: { left: { style: BorderStyle.SINGLE, size: 12, color: C.linea, space: 10 } }, children: [new TextRun({ text: 'Tegia Legal · info@tegialegal.com · +57 304 683 0354 · Envigado, Antioquia, Colombia', size: 18, color: C.gris })] }));
hijos.push(new Paragraph({ indent: { left: 280 }, border: { left: { style: BorderStyle.SINGLE, size: 12, color: C.linea, space: 10 } }, children: [new TextRun({ text: 'Responsable del tratamiento: María Camila Ramírez Gómez. Política de tratamiento de datos (enlace).', size: 18, color: C.gris })] }));
hijos.push(new Paragraph({ indent: { left: 280 }, border: { left: { style: BorderStyle.SINGLE, size: 12, color: C.linea, space: 10 } }, children: [new TextRun({ text: 'Recibes este correo porque te suscribiste en tegialegal.com y confirmaste tu correo. Darme de baja (enlace).', size: 18, color: C.gris })] }));
hijos.push(h1('Aprobación'));
hijos.push(p('Apruebo los textos y el calendario de esta secuencia:   ☐ Sí, tal cual     ☐ Con los cambios anotados'));
hijos.push(new Paragraph({ spacing: { before: 480 }, children: [new TextRun({ text: '______________________________________', color: C.tinta })] }));
hijos.push(p('María Camila Ramírez Gómez · Fecha: ____________', { run: { size: 18, color: C.gris } }));

const doc = new Document({
  creator: 'Tegia Legal', title: 'Secuencia de correos para suscriptores', styles: estilos, numbering: numeracion,
  sections: [{ properties: pagina, headers: { default: encabezado() }, footers: { default: pie() }, children: hijos }],
});
Packer.toBuffer(doc).then((b) => { fs.writeFileSync(salida, b); console.log('listo:', salida); });
