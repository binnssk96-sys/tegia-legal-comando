<?php
declare(strict_types=1);

// Pruebas del centro de comandos (fase 1): php formulario/pruebas/pruebas-centro.php
// SQLite en memoria y correo simulado: no se envía nada real.

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

spl_autoload_register(static function (string $c): void {
    $f = __DIR__ . '/../app/src/' . substr($c, strlen(__NAMESPACE__) + 1) . '.php';
    if (str_starts_with($c, __NAMESPACE__ . '\\') && is_file($f)) require $f;
});

$fallas = 0; $total = 0;
function ok(bool $c, string $n): void { global $fallas, $total; $total++; if (!$c) { $fallas++; echo "  FALLA  {$n}\n"; } else { echo "  ok     {$n}\n"; } }
function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }

function bd(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach ([
        'CREATE TABLE contactos (id INTEGER PRIMARY KEY AUTOINCREMENT, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, telefono TEXT NOT NULL, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL, suprimido_en TEXT, motivo_supresion TEXT)',
        "CREATE TABLE consultas (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, area TEXT NOT NULL, relato_cifrado TEXT, prefiere_whatsapp INTEGER NOT NULL DEFAULT 0, estado TEXT NOT NULL DEFAULT 'nueva', origen TEXT NOT NULL, creada_en TEXT NOT NULL, acuse_enviado INTEGER, aviso_enviado INTEGER, nota_cifrada TEXT, actualizada_en TEXT)",
        'CREATE TABLE autorizaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, consulta_id INTEGER NOT NULL, tipo TEXT NOT NULL, version_texto TEXT NOT NULL, texto TEXT NOT NULL, texto_sha256 TEXT NOT NULL, otorgada_en TEXT NOT NULL, ip TEXT NOT NULL, navegador TEXT NOT NULL, canal TEXT NOT NULL, token_sha256 TEXT UNIQUE, token_expira_en TEXT, confirmada_en TEXT, ip_confirmacion TEXT, revocada_en TEXT)',
        "CREATE TABLE envios (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, paso TEXT NOT NULL, comercial INTEGER NOT NULL, programado_en TEXT NOT NULL, estado TEXT NOT NULL DEFAULT 'pendiente', intentos INTEGER NOT NULL DEFAULT 0, enviado_en TEXT, creado_en TEXT NOT NULL, UNIQUE (contacto_id, paso))",
        'CREATE TABLE eventos_correo (id INTEGER PRIMARY KEY AUTOINCREMENT, sg_event_id TEXT NOT NULL UNIQUE, sg_message_id TEXT, contacto_id INTEGER, evento TEXT NOT NULL, categoria TEXT, detalle TEXT, ocurrido_en TEXT NOT NULL, recibido_en TEXT NOT NULL)',
        "CREATE TABLE usuarios_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, clave_hash TEXT NOT NULL, totp_cifrado TEXT NOT NULL, ultimo_paso_totp INTEGER, creado_en TEXT NOT NULL, ultimo_ingreso TEXT, rol TEXT NOT NULL DEFAULT 'equipo', permisos TEXT NOT NULL DEFAULT '', activo INTEGER NOT NULL DEFAULT 1, invitacion_sha256 TEXT, invitacion_expira TEXT)",
        'CREATE TABLE registro_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, usuario_id INTEGER, accion TEXT NOT NULL, objeto TEXT, ip_hmac TEXT NOT NULL, creado_en TEXT NOT NULL)',
        "CREATE TABLE clientes (id INTEGER PRIMARY KEY AUTOINCREMENT, tipo TEXT NOT NULL DEFAULT 'empresa', nombre TEXT NOT NULL, documento_cifrado TEXT, correo TEXT, telefono TEXT, ciudad TEXT, contacto_id INTEGER, responsable_id INTEGER, notas_cifradas TEXT, estado TEXT NOT NULL DEFAULT 'activo', creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL)",
        "CREATE TABLE casos (id INTEGER PRIMARY KEY AUTOINCREMENT, cliente_id INTEGER NOT NULL, titulo TEXT NOT NULL, area TEXT NOT NULL, estado TEXT NOT NULL DEFAULT 'abierto', radicado TEXT, descripcion_cifrada TEXT, responsable_id INTEGER, honorarios_modalidad TEXT, honorarios_valor INTEGER, abierto_en TEXT NOT NULL, cerrado_en TEXT, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL)",
        'CREATE TABLE caso_miembros (caso_id INTEGER NOT NULL, usuario_id INTEGER NOT NULL, PRIMARY KEY (caso_id, usuario_id))',
        'CREATE TABLE actuaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL, fecha TEXT NOT NULL, descripcion_cifrada TEXT NOT NULL, visible_cliente INTEGER NOT NULL DEFAULT 0, usuario_id INTEGER, creado_en TEXT NOT NULL)',
        "CREATE TABLE pendientes (id INTEGER PRIMARY KEY AUTOINCREMENT, caso_id INTEGER NOT NULL, titulo TEXT NOT NULL, vence_en TEXT, prioridad TEXT NOT NULL DEFAULT 'normal', estado TEXT NOT NULL DEFAULT 'pendiente', responsable_id INTEGER, visible_cliente INTEGER NOT NULL DEFAULT 0, creado_por INTEGER, creado_en TEXT NOT NULL, hecho_en TEXT)",
        "CREATE TABLE cobros (id INTEGER PRIMARY KEY AUTOINCREMENT, numero TEXT NOT NULL UNIQUE, cliente_id INTEGER NOT NULL, caso_id INTEGER, concepto TEXT NOT NULL, valor INTEGER NOT NULL, emitido_en TEXT NOT NULL, vence_en TEXT, estado TEXT NOT NULL DEFAULT 'pendiente', referencia TEXT, creado_por INTEGER, creado_en TEXT NOT NULL)",
        'CREATE TABLE pagos (id INTEGER PRIMARY KEY AUTOINCREMENT, cobro_id INTEGER NOT NULL, fecha TEXT NOT NULL, valor INTEGER NOT NULL, medio TEXT NOT NULL, registrado_por INTEGER, creado_en TEXT NOT NULL)',
    ] as $sql) { $db->exec($sql); }
    return $db;
}

$db = bd();
$cif = new Cifrado(Cifrado::nuevaClave());
$reloj = new \ArrayObject(['t' => utc('2026-12-10 15:00:00')]);
$enviados = new \ArrayObject();
$cfg = ['remitente' => 'info@tegialegal.com', 'remitente_envio' => 'info@tegialegal.com', 'remitente_nombre' => 'Tegia Legal', 'responder_a' => 'info@tegialegal.com',
    'url_politica' => 'https://www.tegialegal.com/politica-de-tratamiento-de-datos/', 'telefono' => '+57 304 683 0354', 'secreto_ip' => str_repeat('s', 64),
    'panel_correo' => 'mariaramirez@tegialegal.com', 'panel_nombre' => 'María Camila Ramírez Gómez', 'url_panel' => 'https://www.tegialegal.com/panel/'];
$correo = new Correo($cfg, static function (string $url, array $cab, string $cuerpo) use ($enviados): array { $enviados[] = json_decode($cuerpo, true); return [202, '']; });
$p = new Panel(new PanelDatos($db), $cif, $cfg, static fn() => $reloj['t'], new CentroDatos($db), $correo);

// Cuenta madre ya configurada (como en el servidor).
$secAdmin = Totp::nuevoSecreto();
(new PanelDatos($db))->crearUsuario('mariaramirez@tegialegal.com', 'María Camila Ramírez Gómez', password_hash('clave de la cuenta madre', PASSWORD_DEFAULT), $cif->cifrar($secAdmin), '2026-12-09 00:00:00');

$minuto = 0;
/** Ingresa y devuelve la sesión. Avanza el reloj un minuto para no reutilizar códigos. */
$entrar = static function (string $correoU, string $clave, string $sec) use ($p, $reloj, &$minuto): array {
    $minuto++;
    $reloj['t'] = utc('2026-12-10 15:00:00')->modify("+{$minuto} minutes");
    $s = [];
    $p->atender([], [], $s, '9.9.9.9', 'GET');
    $r = $p->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => $correoU, 'clave' => $clave, 'codigo' => Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp()))], $s, '9.9.9.9', 'POST');
    return [$s, $r];
};
$get = static fn(array &$s, array $q): array => $p->atender($q, [], $s, '9.9.9.9', 'GET');
$post = static fn(array &$s, array $datos): array => $p->atender([], $datos + ['csrf' => $s['csrf']], $s, '9.9.9.9', 'POST');
$idDe = static fn(array $r, string $clave): int => (int) (preg_match('/[?&]id=(\d+)/', (string) $r['redirigir'], $m) ? $m[1] : 0);

echo "Cuenta madre y menú\n";
[$sa, $r] = $entrar('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secAdmin);
ok($r['codigo'] === 303 && isset($sa['uid']), 'la cuenta madre entra');
$r = $get($sa, []);
ok(str_contains($r['html'], '<h1>Inicio</h1>') && str_contains($r['html'], 'Casos activos'), 'al entrar se ve el inicio del centro de comandos');
foreach (['Clientes', 'Pendientes', 'Facturación', 'Consultas', 'Equipo', 'Actividad'] as $m) {
    ok(str_contains($r['html'], '>' . $m . '</a>'), "la administradora ve «{$m}» en el menú");
}

echo "Equipo e invitaciones\n";
$r = $post($sa, ['accion' => 'equipo_invitar', 'nombre' => 'Laura Gómez', 'correo' => 'Laura@Ejemplo.com', 'permisos' => ['facturacion', 'inventado']]);
$laura = $db->query("SELECT * FROM usuarios_panel WHERE correo = 'laura@ejemplo.com'")->fetch(PDO::FETCH_ASSOC);
ok($r['codigo'] === 303 && str_contains((string) $r['redirigir'], 'ok=invitado'), 'invita a alguien del equipo');
ok($laura && $laura['permisos'] === 'facturacion' && $laura['rol'] === 'equipo' && $laura['clave_hash'] === '', 'guarda solo permisos válidos y sin contraseña todavía');
$ultimo = $enviados[count($enviados) - 1];
$html = $ultimo['content'][1]['value'];
ok($ultimo['personalizations'][0]['to'][0]['email'] === 'laura@ejemplo.com' && preg_match('/accion=invitacion&amp;t=([0-9a-f]{64})/', $html, $mt), 'le llega un correo con su enlace de acceso');
$tokLaura = $mt[1] ?? '';
ok($laura['invitacion_sha256'] === hash('sha256', $tokLaura) && !str_contains(json_encode($laura), $tokLaura), 'en la base queda solo la huella del enlace, no el enlace');
ok($post($sa, ['accion' => 'equipo_invitar', 'nombre' => 'Otra', 'correo' => 'laura@ejemplo.com'])['codigo'] === 409, 'no se puede invitar dos veces el mismo correo');
[, $r] = $entrar('laura@ejemplo.com', '', 'AAAAAAAAAAAAAAAA');
ok($r['codigo'] === 401, 'quien no ha creado su acceso no puede entrar');

$si = [];
$r = $p->atender(['accion' => 'invitacion', 't' => 'falso'], [], $si, '8.8.8.8', 'GET');
ok($r['codigo'] === 404, 'un enlace de invitación falso no sirve');
$r = $p->atender(['accion' => 'invitacion', 't' => $tokLaura], [], $si, '8.8.8.8', 'GET');
ok($r['codigo'] === 200 && str_contains($r['html'], 'otpauth://totp/') && str_contains($r['html'], 'laura@ejemplo.com'), 'la invitación muestra el QR para su app');
$secLaura = $si['inv']['sec'];
$r = $p->atender(['accion' => 'invitacion', 't' => $tokLaura], ['csrf' => $si['csrf'], 'clave' => 'clave de laura 2026', 'clave2' => 'clave de laura 2026', 'codigo' => Totp::codigo($secLaura, Totp::paso($reloj['t']->getTimestamp()))], $si, '8.8.8.8', 'POST');
ok($r['codigo'] === 303, 'crea su contraseña y su app de verificación');
$si2 = [];
ok($p->atender(['accion' => 'invitacion', 't' => $tokLaura], [], $si2, '8.8.8.8', 'GET')['codigo'] === 404, 'el enlace de invitación no se puede volver a usar');
$reloj['t'] = utc('2026-12-12 16:00:00');
$r = $post($sa, ['accion' => 'equipo_invitar', 'nombre' => 'Pedro Ruiz', 'correo' => 'pedro@ejemplo.com']);
preg_match('/accion=invitacion&amp;t=([0-9a-f]{64})/', $enviados[count($enviados) - 1]['content'][1]['value'], $mp);
$reloj['t'] = utc('2026-12-14 16:01:00');
$sp = [];
ok($p->atender(['accion' => 'invitacion', 't' => $mp[1]], [], $sp, '8.8.8.8', 'GET')['codigo'] === 404, 'la invitación vence a las 48 horas');
ok(str_contains($get($sa, [])['html'], 'Ingresar al panel'), 'y la sesión de 8 horas de la administradora ya caducó');
[$sa] = $entrar('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secAdmin);

[$sl, $r] = $entrar('laura@ejemplo.com', 'clave de laura 2026', $secLaura);
ok($r['codigo'] === 303, 'Laura entra con su contraseña y su código');
$r = $get($sl, []);
ok(str_contains($r['html'], '>Facturación</a>') && !str_contains($r['html'], '>Equipo</a>') && !str_contains($r['html'], '>Consultas</a>') && !str_contains($r['html'], '>Actividad</a>'), 'Laura ve solo lo que le permiten');
foreach (['equipo', 'actividad', 'consultas', 'suscriptores'] as $v) {
    ok($get($sl, ['vista' => $v])['codigo'] === 403, "sin permiso, «{$v}» responde 403");
}
ok($post($sl, ['accion' => 'equipo_invitar', 'nombre' => 'X', 'correo' => 'x@ejemplo.com'])['codigo'] === 403, 'solo la administradora invita');

echo "Clientes y casos\n";
$r = $post($sa, ['accion' => 'cliente_crear', 'tipo' => 'empresa', 'nombre' => 'Empresa <b>Uno</b> S.A.S.', 'documento' => '900123456-7', 'correo' => 'gerencia@uno.com', 'telefono' => '+57 300 111 2233', 'ciudad' => 'Medellín', 'notas' => 'Cliente referido por un socio']);
$cli = $idDe($r, 'id');
$fila = $db->query("SELECT * FROM clientes WHERE id = {$cli}")->fetch(PDO::FETCH_ASSOC);
ok($cli > 0 && $fila['nombre'] === 'Empresa <b>Uno</b> S.A.S.', 'crea un cliente');
ok(!str_contains((string) $fila['documento_cifrado'], '900123456') && $cif->descifrar($fila['documento_cifrado']) === '900123456-7' && !str_contains((string) $fila['notas_cifradas'], 'referido'), 'NIT y notas se guardan cifrados');
$r = $get($sa, ['vista' => 'clientes']);
ok(str_contains($r['html'], 'Empresa &lt;b&gt;Uno&lt;/b&gt;') && !str_contains($r['html'], '<b>Uno</b>'), 'la lista escapa lo escrito');
ok(str_contains($get($sa, ['vista' => 'cliente', 'id' => (string) $cli])['html'], '900123456-7'), 'la ficha muestra el NIT descifrado');
$r = $post($sa, ['accion' => 'caso_crear', 'cliente_id' => (string) $cli, 'titulo' => 'Despido sin justa causa', 'area' => 'Laboral', 'estado' => 'en_curso', 'radicado' => '05001-31-05-001-2026-00123-00',
    'descripcion' => 'El trabajador reclama indemnización.', 'honorarios_modalidad' => 'fijo', 'honorarios_valor' => '$ 3.000.000', 'abierto_en' => '2026-12-01']);
$caso = $idDe($r, 'id');
$k = $db->query("SELECT * FROM casos WHERE id = {$caso}")->fetch(PDO::FETCH_ASSOC);
ok($caso > 0 && (int) $k['honorarios_valor'] === 3000000 && (int) $k['responsable_id'] === 1, 'crea un caso con honorarios y responsable');
ok(!str_contains((string) $k['descripcion_cifrada'], 'indemnización'), 'la descripción del caso se guarda cifrada');
ok($get($sl, ['vista' => 'cliente', 'id' => (string) $cli])['codigo'] === 404 && $get($sl, ['vista' => 'caso', 'id' => (string) $caso])['codigo'] === 404, 'Laura no ve clientes ni casos que no tiene asignados');
ok(!str_contains($get($sl, ['vista' => 'clientes'])['html'], 'Uno'), '…ni le aparecen en la lista');
ok($post($sl, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-12-10', 'descripcion' => 'x'])['codigo'] === 403, '…ni puede escribir en ellos');

echo "Pendientes y actuaciones\n";
$r = $post($sa, ['accion' => 'pendiente_crear', 'caso_id' => (string) $caso, 'titulo' => 'Radicar contestación', 'vence_en' => '2026-12-09', 'prioridad' => 'alta', 'responsable_id' => (string) $laura['id'], 'visible_cliente' => '1']);
$pen = (int) $db->query('SELECT id FROM pendientes')->fetchColumn();
ok($r['codigo'] === 303 && $pen > 0, 'crea un pendiente para Laura');
ok($get($sl, ['vista' => 'caso', 'id' => (string) $caso])['codigo'] === 200, 'quien recibe un pendiente pasa a ver el caso');
$r = $get($sl, []);
ok(str_contains($r['html'], 'Radicar contestación') && str_contains($r['html'], 'class="vencido"'), 'el pendiente aparece en su inicio, marcado como vencido');
ok(str_contains($r['html'], '<b>1</b><span>Pendientes vencidos</span>'), 'el inicio cuenta los pendientes vencidos');
$r = $post($sl, ['accion' => 'pendiente_marcar', 'id' => (string) $pen, 'hecho' => '1', 'volver' => 'https://malo.com/']);
ok($r['redirigir'] === '?vista=pendientes' && $db->query("SELECT estado FROM pendientes WHERE id = {$pen}")->fetchColumn() === 'hecho', 'marca el pendiente como hecho y no redirige a sitios externos');
$r = $post($sl, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-12-10', 'descripcion' => 'Se radicó la contestación en el juzgado.', 'visible_cliente' => '1']);
$a = $db->query('SELECT * FROM actuaciones')->fetch(PDO::FETCH_ASSOC);
ok($r['codigo'] === 303 && !str_contains($a['descripcion_cifrada'], 'radicó') && (int) $a['visible_cliente'] === 1, 'registra una actuación cifrada y visible al cliente');
ok(str_contains($get($sa, ['vista' => 'caso', 'id' => (string) $caso])['html'], 'Se radicó la contestación en el juzgado.'), 'el caso muestra la actuación descifrada');
ok($post($sa, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-02-31', 'descripcion' => 'x'])['codigo'] === 400, 'rechaza fechas inválidas');

echo "Facturación\n";
$r = $post($sl, ['accion' => 'cobro_crear', 'cliente_id' => (string) $cli, 'caso_id' => (string) $caso, 'concepto' => 'Honorarios diciembre', 'valor' => '1.500.000', 'emitido_en' => '2026-12-10', 'vence_en' => '2026-12-25']);
$co1 = $idDe($r, 'id');
$r = $post($sl, ['accion' => 'cobro_crear', 'cliente_id' => (string) $cli, 'concepto' => 'Gastos', 'valor' => '200000', 'emitido_en' => '2026-12-11']);
$co2 = $idDe($r, 'id');
$nums = $db->query('SELECT numero FROM cobros ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
ok($nums === ['CC-2026-001', 'CC-2026-002'], 'numera las cuentas de cobro por año');
ok($post($sl, ['accion' => 'cobro_crear', 'cliente_id' => (string) $cli, 'concepto' => 'x', 'valor' => '0', 'emitido_en' => '2026-12-10'])['codigo'] === 400, 'rechaza valores en cero');
$post($sl, ['accion' => 'pago_crear', 'cobro_id' => (string) $co1, 'fecha' => '2026-12-12', 'valor' => '500.000', 'medio' => 'transferencia']);
ok($db->query("SELECT estado FROM cobros WHERE id = {$co1}")->fetchColumn() === 'pendiente', 'un abono deja la cuenta pendiente');
ok(str_contains($get($sl, ['vista' => 'cobros'])['html'], '$ 1.200.000'), 'el saldo por cobrar descuenta el abono');
$post($sl, ['accion' => 'pago_crear', 'cobro_id' => (string) $co1, 'fecha' => '2026-12-15', 'valor' => '1000000', 'medio' => 'consignacion']);
ok($db->query("SELECT estado FROM cobros WHERE id = {$co1}")->fetchColumn() === 'pagado', 'al completar el valor, la cuenta queda pagada');
$post($sl, ['accion' => 'cobro_anular', 'cobro_id' => (string) $co2]);
ok($db->query("SELECT estado FROM cobros WHERE id = {$co2}")->fetchColumn() === 'anulado', 'anula una cuenta de cobro');
$r = $get($sa, []);
ok(str_contains($r['html'], '<b>$ 0</b><span>Por cobrar'), 'el inicio de la administradora muestra la cartera');

echo "Permisos mínimos\n";
$r = $post($sa, ['accion' => 'equipo_invitar', 'nombre' => 'Juan Pérez', 'correo' => 'juan@ejemplo.com']);
preg_match('/accion=invitacion&amp;t=([0-9a-f]{64})/', $enviados[count($enviados) - 1]['content'][1]['value'], $mj);
$sj = [];
$p->atender(['accion' => 'invitacion', 't' => $mj[1]], [], $sj, '8.8.8.8', 'GET');
$secJuan = $sj['inv']['sec'];
$p->atender(['accion' => 'invitacion', 't' => $mj[1]], ['csrf' => $sj['csrf'], 'clave' => 'clave de juan 2026', 'clave2' => 'clave de juan 2026', 'codigo' => Totp::codigo($secJuan, Totp::paso($reloj['t']->getTimestamp()))], $sj, '8.8.8.8', 'POST');
[$sj, $r] = $entrar('juan@ejemplo.com', 'clave de juan 2026', $secJuan);
ok($r['codigo'] === 303, 'Juan, sin permisos extra, entra');
ok($get($sj, ['vista' => 'cobros'])['codigo'] === 403 && $post($sj, ['accion' => 'cobro_crear', 'cliente_id' => (string) $cli, 'concepto' => 'x', 'valor' => '1', 'emitido_en' => '2026-12-10'])['codigo'] === 403, 'sin facturación no ve ni crea cobros');
$r = $post($sj, ['accion' => 'cliente_crear', 'tipo' => 'persona', 'nombre' => 'Cliente de Juan']);
$cliJ = $idDe($r, 'id');
$r = $post($sj, ['accion' => 'caso_crear', 'cliente_id' => (string) $cliJ, 'titulo' => 'Sucesión', 'area' => 'Familia', 'responsable_id' => '1', 'honorarios_valor' => '999']);
$casoJ = $idDe($r, 'id');
ok($get($sj, ['vista' => 'caso', 'id' => (string) $casoJ])['codigo'] === 200, 'si asigna el caso a otra persona, sigue viéndolo (queda como miembro)');
ok($db->query("SELECT honorarios_valor FROM casos WHERE id = {$casoJ}")->fetchColumn() === null, 'sin facturación no puede fijar honorarios');
ok(!str_contains($get($sj, ['vista' => 'clientes'])['html'], 'Uno'), 'sigue sin ver los clientes de otros');

echo "Desactivar y restablecer\n";
$post($sa, ['accion' => 'equipo_guardar', 'id' => (string) $laura['id'], 'nombre' => 'Laura Gómez', 'permisos' => ['facturacion']]);
$r = $get($sl, []);
ok(str_contains($r['html'], 'Ingresar al panel') && !isset($sl['uid']), 'al desactivar a alguien, su sesión abierta se cierra de inmediato');
[, $r] = $entrar('laura@ejemplo.com', 'clave de laura 2026', $secLaura);
ok($r['codigo'] === 401, '…y no puede volver a entrar');
$post($sa, ['accion' => 'equipo_guardar', 'id' => (string) $laura['id'], 'nombre' => 'Laura Gómez', 'permisos' => ['facturacion'], 'activo' => '1']);
$r = $post($sa, ['accion' => 'equipo_reinvitar', 'id' => (string) $laura['id']]);
ok(str_contains((string) $r['redirigir'], 'ok=reinvitado'), 'envía un enlace nuevo');
[, $r] = $entrar('laura@ejemplo.com', 'clave de laura 2026', $secLaura);
ok($r['codigo'] === 401, 'el enlace nuevo anula la contraseña anterior');
ok($post($sa, ['accion' => 'equipo_guardar', 'id' => '1', 'nombre' => 'X', 'permisos' => []])['codigo'] === 403, 'la cuenta madre no se puede editar ni bloquear desde el panel');

echo "Consulta del sitio → cliente\n";
$db->exec("INSERT INTO contactos (correo, nombre, telefono, creado_en, actualizado_en) VALUES ('ana@ejemplo.com', 'Ana Pérez', '+573001234567', '2026-12-01', '2026-12-01')");
$db->exec("INSERT INTO consultas (contacto_id, area, origen, creada_en) VALUES (1, 'Corporativo', 'web', '2026-12-01 14:00:00')");
$r = $get($sa, ['ver' => '1']);
ok(str_contains($r['html'], 'Crear cliente con estos datos'), 'la consulta ofrece crear el cliente');
$r = $post($sa, ['accion' => 'cliente_desde_consulta', 'id' => '1']);
$cliA = $idDe($r, 'id');
$fila = $db->query("SELECT * FROM clientes WHERE id = {$cliA}")->fetch(PDO::FETCH_ASSOC);
ok($fila['nombre'] === 'Ana Pérez' && (int) $fila['contacto_id'] === 1 && $db->query('SELECT estado FROM consultas WHERE id = 1')->fetchColumn() === 'cliente', 'crea el cliente con los datos y marca la consulta');
ok($idDe($post($sa, ['accion' => 'cliente_desde_consulta', 'id' => '1']), 'id') === $cliA, 'si ya existe, no lo duplica');
ok($post($sj, ['accion' => 'cliente_desde_consulta', 'id' => '1'])['codigo'] === 403, 'sin permiso de consultas no puede hacerlo');

echo "Seguridad general\n";
ok($p->atender([], ['accion' => 'cliente_crear', 'nombre' => 'Sin token'], $sa, '9.9.9.9', 'POST')['codigo'] === 400, 'sin token CSRF, ninguna acción del centro pasa');
$bit = implode(',', $db->query('SELECT accion FROM registro_panel')->fetchAll(PDO::FETCH_COLUMN));
ok(str_contains($bit, 'crear_cliente') && str_contains($bit, 'ver_caso') && str_contains($bit, 'crear_pago') && str_contains($bit, 'invitar_usuario'), 'todo queda en la bitácora');
ok(str_contains($get($sa, ['vista' => 'actividad'])['html'], 'Registró un pago'), 'la bitácora se lee en español');
ok($get($sa, ['vista' => 'inventada'])['codigo'] === 404, 'una vista inexistente responde 404');

echo "\n" . ($total - $fallas) . " de {$total} pruebas pasaron.\n";
exit($fallas ? 1 : 0);
