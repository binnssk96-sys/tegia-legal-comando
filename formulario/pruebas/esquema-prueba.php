<?php
declare(strict_types=1);

// Esquema completo en SQLite para las pruebas del centro de comandos y del portal (equivalente a las migraciones 001–008).

namespace Tegia\Formulario;

use PDO;

function bd(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach ([
        'CREATE TABLE contactos (id INTEGER PRIMARY KEY AUTOINCREMENT, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, telefono TEXT NOT NULL, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL, suprimido_en TEXT, motivo_supresion TEXT)',
        "CREATE TABLE consultas (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, area TEXT NOT NULL, relato_cifrado TEXT, prefiere_whatsapp INTEGER NOT NULL DEFAULT 0, estado TEXT NOT NULL DEFAULT 'nueva', origen TEXT NOT NULL, creada_en TEXT NOT NULL, acuse_enviado INTEGER, aviso_enviado INTEGER, nota_cifrada TEXT, actualizada_en TEXT)",
        'CREATE TABLE autorizaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, consulta_id INTEGER, tipo TEXT NOT NULL, version_texto TEXT NOT NULL, texto TEXT NOT NULL, texto_sha256 TEXT NOT NULL, otorgada_en TEXT NOT NULL, ip TEXT NOT NULL, navegador TEXT NOT NULL, canal TEXT NOT NULL, token_sha256 TEXT UNIQUE, token_expira_en TEXT, confirmada_en TEXT, ip_confirmacion TEXT, revocada_en TEXT)',
        "CREATE TABLE envios (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, paso TEXT NOT NULL, comercial INTEGER NOT NULL, programado_en TEXT NOT NULL, estado TEXT NOT NULL DEFAULT 'pendiente', intentos INTEGER NOT NULL DEFAULT 0, enviado_en TEXT, creado_en TEXT NOT NULL, UNIQUE (contacto_id, paso))",
        'CREATE TABLE eventos_correo (id INTEGER PRIMARY KEY AUTOINCREMENT, sg_event_id TEXT NOT NULL UNIQUE, sg_message_id TEXT, contacto_id INTEGER, evento TEXT NOT NULL, categoria TEXT, detalle TEXT, ocurrido_en TEXT NOT NULL, recibido_en TEXT NOT NULL)',
        "CREATE TABLE usuarios_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, clave_hash TEXT NOT NULL, totp_cifrado TEXT NOT NULL, ultimo_paso_totp INTEGER, creado_en TEXT NOT NULL, ultimo_ingreso TEXT, rol TEXT NOT NULL DEFAULT 'equipo', permisos TEXT NOT NULL DEFAULT '', activo INTEGER NOT NULL DEFAULT 1, invitacion_sha256 TEXT, invitacion_expira TEXT, tema TEXT)",
        'CREATE TABLE registro_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, usuario_id INTEGER, accion TEXT NOT NULL, objeto TEXT, ip_hmac TEXT NOT NULL, creado_en TEXT NOT NULL)',
        "CREATE TABLE clientes (id INTEGER PRIMARY KEY AUTOINCREMENT, tipo TEXT NOT NULL DEFAULT 'empresa', nombre TEXT NOT NULL, documento_cifrado TEXT, correo TEXT, telefono TEXT, ciudad TEXT, contacto_id INTEGER, responsable_id INTEGER, notas_cifradas TEXT, estado TEXT NOT NULL DEFAULT 'activo', creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL, portal_cobros INTEGER NOT NULL DEFAULT 0, carpeta_drive TEXT)",
        "CREATE TABLE casos (id INTEGER PRIMARY KEY AUTOINCREMENT, cliente_id INTEGER NOT NULL, titulo TEXT NOT NULL, area TEXT NOT NULL, estado TEXT NOT NULL DEFAULT 'abierto', radicado TEXT, descripcion_cifrada TEXT, responsable_id INTEGER, honorarios_modalidad TEXT, honorarios_valor INTEGER, abierto_en TEXT NOT NULL, cerrado_en TEXT, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL, carpeta_drive TEXT)",
        'CREATE TABLE caso_miembros (caso_id INTEGER NOT NULL, usuario_id INTEGER NOT NULL, PRIMARY KEY (caso_id, usuario_id))',
        'CREATE TABLE actuaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL, fecha TEXT NOT NULL, descripcion_cifrada TEXT NOT NULL, visible_cliente INTEGER NOT NULL DEFAULT 0, usuario_id INTEGER, creado_en TEXT NOT NULL)',
        "CREATE TABLE pendientes (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL, titulo TEXT NOT NULL, vence_en TEXT, prioridad TEXT NOT NULL DEFAULT 'normal', estado TEXT NOT NULL DEFAULT 'pendiente', responsable_id INTEGER, visible_cliente INTEGER NOT NULL DEFAULT 0, creado_por INTEGER, creado_en TEXT NOT NULL, hecho_en TEXT)",
        "CREATE TABLE cobros (id INTEGER PRIMARY KEY AUTOINCREMENT, numero TEXT NOT NULL UNIQUE, cliente_id INTEGER NOT NULL, caso_id INTEGER, concepto TEXT NOT NULL, valor INTEGER NOT NULL, emitido_en TEXT NOT NULL, vence_en TEXT, estado TEXT NOT NULL DEFAULT 'pendiente', referencia TEXT, creado_por INTEGER, creado_en TEXT NOT NULL)",
        "CREATE TABLE portal_usuarios (id INTEGER PRIMARY KEY AUTOINCREMENT, cliente_id INTEGER NOT NULL, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, clave_hash TEXT NOT NULL DEFAULT '', activo INTEGER NOT NULL DEFAULT 1, invitacion_sha256 TEXT, invitacion_expira TEXT, codigo_hmac TEXT, codigo_expira TEXT, codigo_intentos INTEGER NOT NULL DEFAULT 0, creado_por INTEGER, creado_en TEXT NOT NULL, ultimo_ingreso TEXT)",
        'CREATE TABLE pagos (id INTEGER PRIMARY KEY AUTOINCREMENT, cobro_id INTEGER NOT NULL, fecha TEXT NOT NULL, valor INTEGER NOT NULL, medio TEXT NOT NULL, registrado_por INTEGER, creado_en TEXT NOT NULL)',
        "CREATE TABLE prospectos (id INTEGER PRIMARY KEY AUTOINCREMENT, empresa TEXT NOT NULL, nit TEXT, correo TEXT NOT NULL UNIQUE, contacto TEXT, cargo TEXT, telefono TEXT, ciudad TEXT, sector TEXT, origen TEXT NOT NULL DEFAULT 'camara', origen_detalle TEXT, lote TEXT, estado TEXT NOT NULL DEFAULT 'nuevo', responsable_id INTEGER, proximo_seguimiento TEXT, notas_cifradas TEXT, contacto_id INTEGER, cliente_id INTEGER, creado_por INTEGER, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL)",
        "CREATE TABLE plantillas_prospeccion (id INTEGER PRIMARY KEY AUTOINCREMENT, clave TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, asunto TEXT NOT NULL, cuerpo TEXT NOT NULL, estado TEXT NOT NULL DEFAULT 'borrador', aprobada_por INTEGER, aprobada_en TEXT, actualizado_en TEXT NOT NULL)",
        'CREATE TABLE comunicaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, prospecto_id INTEGER, correo TEXT NOT NULL, direccion TEXT NOT NULL, tipo TEXT NOT NULL, comercial INTEGER NOT NULL DEFAULT 0, asunto TEXT, plantilla_id INTEGER, estado TEXT NOT NULL, tanda TEXT, programado_en TEXT, ocurrido_en TEXT, message_id TEXT, texto_cifrado TEXT, intentos INTEGER NOT NULL DEFAULT 0, usuario_id INTEGER, aprobada_por INTEGER, aprobada_en TEXT, creado_en TEXT NOT NULL, inscripcion_id INTEGER, paso_id INTEGER)',
        "CREATE TABLE flujos (id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, descripcion TEXT, estado TEXT NOT NULL DEFAULT 'borrador', aprobado_por INTEGER, aprobado_en TEXT, creado_por INTEGER, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL)",
        'CREATE TABLE flujo_pasos (id INTEGER PRIMARY KEY AUTOINCREMENT, flujo_id INTEGER NOT NULL, orden INTEGER NOT NULL, tipo TEXT NOT NULL, espera_dias INTEGER NOT NULL DEFAULT 0, asunto TEXT, cuerpo TEXT, tarea TEXT, actualizado_en TEXT NOT NULL, aprobado_en TEXT, aprobado_por INTEGER)',
        'CREATE TABLE inscripciones (id INTEGER PRIMARY KEY AUTOINCREMENT, flujo_id INTEGER NOT NULL, prospecto_id INTEGER NOT NULL, estado TEXT NOT NULL, paso_orden INTEGER NOT NULL DEFAULT 1, esperando_id INTEGER, proximo_en TEXT, motivo_fin TEXT, tanda TEXT, inscrito_por INTEGER, aprobado_por INTEGER, aprobado_en TEXT, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL, UNIQUE (flujo_id, prospecto_id))',
        'CREATE TABLE agentes_llaves (id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, llave_sha256 TEXT NOT NULL UNIQUE, creada_por INTEGER, creada_en TEXT NOT NULL, revocada_en TEXT, ultimo_uso TEXT)',
        "CREATE TABLE bandeja (id INTEGER PRIMARY KEY AUTOINCREMENT, tipo TEXT NOT NULL, canal TEXT NOT NULL, titulo TEXT NOT NULL, asunto TEXT, cuerpo TEXT NOT NULL, nota_agente TEXT, agente TEXT NOT NULL, llave_id INTEGER, estado TEXT NOT NULL DEFAULT 'pendiente', comentario TEXT, solicitud_id INTEGER, reemplaza_id INTEGER, flujo_id INTEGER, fecha_sugerida TEXT, destino TEXT, creado_en TEXT NOT NULL, decidido_por INTEGER, decidido_en TEXT)",
        "CREATE TABLE solicitudes_ia (id INTEGER PRIMARY KEY AUTOINCREMENT, tipo TEXT NOT NULL, canal TEXT NOT NULL, pedido TEXT NOT NULL, flujo_id INTEGER, estado TEXT NOT NULL DEFAULT 'abierta', creado_por INTEGER NOT NULL, creado_en TEXT NOT NULL, atendida_en TEXT)",
        'CREATE TABLE marcas (clave TEXT PRIMARY KEY, valor TEXT NOT NULL, actualizado_en TEXT NOT NULL)',
    ] as $sql) { $db->exec($sql); }
    // Plantillas iniciales: el mismo INSERT de la migración 005, adaptado a SQLite.
    $m = (string) file_get_contents(__DIR__ . '/../app/sql/migracion-005-prospeccion.sql');
    $ins = substr($m, (int) strpos($m, 'INSERT IGNORE INTO plantillas_prospeccion'));
    $db->exec(str_replace(['INSERT IGNORE', 'UTC_TIMESTAMP()'], ['INSERT OR IGNORE', "'2026-12-06 20:00:00'"], rtrim(trim($ins), ';')));
    // Flujo inicial: los INSERT de la migración 006 (mismo SQL, con la hora fija).
    $m = (string) file_get_contents(__DIR__ . '/../app/sql/migracion-006-flujos.sql');
    foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $m)))) as $sql) {
        if (str_starts_with($sql, 'INSERT INTO')) {
            $db->exec(str_replace('UTC_TIMESTAMP()', "'2026-12-10 12:00:00'", $sql));
        }
    }
    return $db;
}
