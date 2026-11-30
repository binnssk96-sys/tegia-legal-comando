// Imprime un HTML a PDF tamaño carta con numeración de páginas: node sitio/herramientas/imprimir-pdf.js entrada.html salida.pdf
const { chromium } = require('playwright');
(async () => {
  const [entrada, salida] = process.argv.slice(2);
  const b = await chromium.launch();
  const p = await b.newPage();
  await p.goto('file://' + require('path').resolve(entrada), { waitUntil: 'networkidle' });
  await p.pdf({ path: salida, format: 'Letter', printBackground: true, displayHeaderFooter: true,
    headerTemplate: '<div></div>',
    footerTemplate: '<div style="font-family:Arial,sans-serif;font-size:8px;color:#6f7673;width:100%;padding:0 18mm;display:flex;justify-content:space-between"><span>Política de tratamiento de datos personales — Tegia Legal · Vigente desde el 30 de noviembre de 2026</span><span>Página <span class="pageNumber"></span> de <span class="totalPages"></span></span></div>',
    margin: { top: '20mm', bottom: '20mm', left: '18mm', right: '18mm' } });
  await b.close();
  console.log('PDF:', salida);
})();
