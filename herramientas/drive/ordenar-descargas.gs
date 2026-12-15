/**
 * Tegia Legal — Ordenar los archivos sueltos de "Mi unidad" (Google Apps Script).
 *
 * Por qué existe: el conector de Google Drive de Claude solo puede mover archivos que él mismo creó.
 * Este script corre con TU cuenta, así que sí puede mover tus archivos. No borra nada.
 *
 * Cómo usarlo (una sola vez):
 *   1. Abre https://script.google.com → "Nuevo proyecto". Borra lo que haya y pega este archivo completo.
 *   2. Arriba elige la función  paso1_inventariar  y pulsa "Ejecutar". Google te pide permiso: acepta con tegialegal@gmail.com.
 *      Crea en Mi unidad la hoja "Tegia · Orden de Mi unidad" con dos pestañas: Archivos sueltos y Carpetas.
 *      Avísale a Claude: él lee la hoja, decide a qué cliente va cada archivo y te deja la hoja "Tegia · Plan de orden".
 *   3. Revisa el plan. Cuando estés de acuerdo, elige la función  paso2_mover  y pulsa "Ejecutar".
 *      Mueve SOLO los archivos del plan que tengan carpeta destino y la columna "Mover" en SI.
 *      Escribe el resultado en la pestaña "Resultado" del plan (con la carpeta de origen, por si hay que devolver algo).
 *   (Opcional) paso3_deshacer devuelve a Mi unidad todo lo que paso2_mover movió.
 */

const HOJA_INVENTARIO = 'Tegia · Orden de Mi unidad';
const HOJA_PLAN = 'Tegia · Plan de orden';

function paso1_inventariar() { inventariar_(); }
function paso2_mover() { mover_(); }
function paso3_deshacer() { deshacer_(); }

function inventariar_() {
  const raiz = DriveApp.getRootFolder();
  const libro = SpreadsheetApp.create(HOJA_INVENTARIO);
  const sueltos = libro.getActiveSheet().setName('Archivos sueltos');
  const filas = [['ID', 'Nombre', 'Tipo', 'Creado', 'Modificado', 'Tamaño (KB)', 'Enlace']];
  const it = raiz.getFiles();
  while (it.hasNext()) {
    const f = it.next();
    if (f.getId() === libro.getId()) continue;
    filas.push([f.getId(), f.getName(), f.getMimeType(), f.getDateCreated(), f.getLastUpdated(), Math.round(f.getSize() / 1024), f.getUrl()]);
  }
  sueltos.getRange(1, 1, filas.length, filas[0].length).setValues(filas);
  sueltos.setFrozenRows(1);

  const carpetas = libro.insertSheet('Carpetas');
  const cf = [['ID', 'Ruta', 'Archivos dentro', 'Enlace']];
  const recorrer = (carpeta, ruta, nivel) => {
    const sub = carpeta.getFolders();
    while (sub.hasNext()) {
      const c = sub.next();
      const r = ruta ? ruta + ' / ' + c.getName() : c.getName();
      let n = 0; const fs = c.getFiles(); while (fs.hasNext()) { fs.next(); n++; }
      cf.push([c.getId(), r, n, c.getUrl()]);
      if (nivel < 3) recorrer(c, r, nivel + 1);   // hasta 4 niveles de profundidad
    }
  };
  recorrer(raiz, '', 0);
  carpetas.getRange(1, 1, cf.length, cf[0].length).setValues(cf);
  carpetas.setFrozenRows(1);
  Logger.log('Listo: ' + (filas.length - 1) + ' archivos sueltos y ' + (cf.length - 1) + ' carpetas. Hoja: ' + libro.getUrl());
}

/** El plan tiene columnas: ID archivo | Nombre | Cliente | Carpeta destino (ID) | Ruta destino | Mover (SI/NO) | Nota */
function mover_() {
  const plan = abrirPlan_();
  const hoja = plan.getSheetByName('Plan');
  const datos = hoja.getDataRange().getValues();
  const res = plan.getSheetByName('Resultado') || plan.insertSheet('Resultado');
  const salida = [['ID archivo', 'Nombre', 'Origen (ID)', 'Destino (ID)', 'Ruta destino', 'Resultado', 'Fecha']];
  for (let i = 1; i < datos.length; i++) {
    const [id, nombre, , destino, ruta, mover] = datos[i];
    if (String(mover).trim().toUpperCase() !== 'SI' || !id || !destino) continue;
    try {
      const f = DriveApp.getFileById(String(id));
      const padres = f.getParents();
      const origen = padres.hasNext() ? padres.next().getId() : '';
      f.moveTo(DriveApp.getFolderById(String(destino)));
      salida.push([id, nombre, origen, destino, ruta, 'Movido', new Date()]);
    } catch (e) {
      salida.push([id, nombre, '', destino, ruta, 'No se pudo: ' + e.message, new Date()]);
    }
  }
  res.clear();
  res.getRange(1, 1, salida.length, salida[0].length).setValues(salida);
  Logger.log('Movidos: ' + salida.filter(r => r[5] === 'Movido').length + ' de ' + (salida.length - 1));
}

function deshacer_() {
  const plan = abrirPlan_();
  const res = plan.getSheetByName('Resultado');
  if (!res) { Logger.log('No hay nada que deshacer.'); return; }
  const datos = res.getDataRange().getValues();
  let n = 0;
  for (let i = 1; i < datos.length; i++) {
    const [id, , origen, , , resultado] = datos[i];
    if (resultado !== 'Movido' || !origen) continue;
    DriveApp.getFileById(String(id)).moveTo(DriveApp.getFolderById(String(origen)));
    res.getRange(i + 1, 6).setValue('Devuelto');
    n++;
  }
  Logger.log('Devueltos: ' + n);
}

function abrirPlan_() {
  const it = DriveApp.getFilesByName(HOJA_PLAN);
  if (!it.hasNext()) throw new Error('No encuentro la hoja "' + HOJA_PLAN + '". Pídele a Claude que la cree primero.');
  return SpreadsheetApp.open(it.next());
}
