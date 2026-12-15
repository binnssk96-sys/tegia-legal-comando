<?php
declare(strict_types=1);

// Pruebas del Sprint 2 (secuencia, bajas, eventos de SendGrid y panel): php formulario/pruebas/pruebas-sprint2.php
// SQLite en memoria y SendGrid simulado: no se envía nada real.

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
function bogota(string $s): DateTimeImmutable { return (new DateTimeImmutable($s, new DateTimeZone('America/Bogota')))->setTimezone(new DateTimeZone('UTC')); }

function bd(): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach ([
        'CREATE TABLE contactos (id INTEGER PRIMARY KEY AUTOINCREMENT, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, telefono TEXT NOT NULL, creado_en TEXT NOT NULL, actualizado_en TEXT NOT NULL, suprimido_en TEXT, motivo_supresion TEXT)',
        "CREATE TABLE consultas (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, area TEXT NOT NULL, relato_cifrado TEXT, prefiere_whatsapp INTEGER NOT NULL DEFAULT 0, estado TEXT NOT NULL DEFAULT 'nueva', origen TEXT NOT NULL, creada_en TEXT NOT NULL, acuse_enviado INTEGER, aviso_enviado INTEGER, nota_cifrada TEXT, actualizada_en TEXT)",
        'CREATE TABLE autorizaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, consulta_id INTEGER NOT NULL, tipo TEXT NOT NULL, version_texto TEXT NOT NULL, texto TEXT NOT NULL, texto_sha256 TEXT NOT NULL, otorgada_en TEXT NOT NULL, ip TEXT NOT NULL, navegador TEXT NOT NULL, canal TEXT NOT NULL, token_sha256 TEXT UNIQUE, token_expira_en TEXT, confirmada_en TEXT, ip_confirmacion TEXT, revocada_en TEXT)',
        'CREATE TABLE intentos (id INTEGER PRIMARY KEY AUTOINCREMENT, ip_hmac TEXT NOT NULL, creado_en TEXT NOT NULL)',
        "CREATE TABLE envios (id INTEGER PRIMARY KEY AUTOINCREMENT, contacto_id INTEGER NOT NULL, paso TEXT NOT NULL, comercial INTEGER NOT NULL, programado_en TEXT NOT NULL, estado TEXT NOT NULL DEFAULT 'pendiente', intentos INTEGER NOT NULL DEFAULT 0, enviado_en TEXT, creado_en TEXT NOT NULL, UNIQUE (contacto_id, paso))",
        'CREATE TABLE eventos_correo (id INTEGER PRIMARY KEY AUTOINCREMENT, sg_event_id TEXT NOT NULL UNIQUE, sg_message_id TEXT, contacto_id INTEGER, evento TEXT NOT NULL, categoria TEXT, detalle TEXT, ocurrido_en TEXT NOT NULL, recibido_en TEXT NOT NULL)',
        "CREATE TABLE usuarios_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, correo TEXT NOT NULL UNIQUE, nombre TEXT NOT NULL, clave_hash TEXT NOT NULL, totp_cifrado TEXT NOT NULL, ultimo_paso_totp INTEGER, creado_en TEXT NOT NULL, ultimo_ingreso TEXT, rol TEXT NOT NULL DEFAULT 'equipo', permisos TEXT NOT NULL DEFAULT '', activo INTEGER NOT NULL DEFAULT 1, invitacion_sha256 TEXT, invitacion_expira TEXT, tema TEXT)",
        'CREATE TABLE registro_panel (id INTEGER PRIMARY KEY AUTOINCREMENT, usuario_id INTEGER, accion TEXT NOT NULL, objeto TEXT, ip_hmac TEXT NOT NULL, creado_en TEXT NOT NULL)',
    ] as $sql) { $db->exec($sql); }
    return $db;
}

/** Crea un contacto con consulta y autorización de correos (confirmada o no). Devuelve [contacto, consulta]. */
function sembrar(PDO $db, Cifrado $cif, string $correo = 'ana@ejemplo.com', bool $confirmada = true, string $nombre = 'Ana María Pérez'): array
{
    $db->prepare('INSERT INTO contactos (correo, nombre, telefono, creado_en, actualizado_en) VALUES (?, ?, ?, ?, ?)')->execute([$correo, $nombre, '+573001234567', '2026-12-01 14:00:00', '2026-12-01 14:00:00']);
    $c = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO consultas (contacto_id, area, relato_cifrado, origen, creada_en) VALUES (?, 'Corporativo', ?, 'web-diagnostico', '2026-12-01 14:00:00')")->execute([$c, $cif->cifrar("Problema con un socio.\nNecesito ayuda.")]);
    $q = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO autorizaciones (contacto_id, consulta_id, tipo, version_texto, texto, texto_sha256, otorgada_en, ip, navegador, canal, confirmada_en) VALUES (?, ?, 'correos', 'v', 't', 'h', '2026-12-01 14:00:00', '1.1.1.1', 'x', 'web', ?)")
        ->execute([$c, $q, $confirmada ? '2026-12-01 14:05:00' : null]);
    return [$c, $q];
}

function cfgBase(): array
{
    return ['sendgrid_clave' => 'SG.prueba', 'remitente' => 'info@tegialegal.com', 'remitente_nombre' => 'Tegia Legal', 'responder_a' => 'mariaramirez@tegialegal.com',
        'aviso_para' => 'mariaramirez@tegialegal.com', 'url_confirmar' => 'https://www.tegialegal.com/formulario/confirmar.php',
        'url_politica' => 'https://www.tegialegal.com/politica-de-tratamiento-de-datos/', 'telefono' => '+57 304 683 0354', 'whatsapp' => 'https://wa.me/573046830354',
        'secreto_ip' => str_repeat('s', 64), 'secuencia_activa' => true, 'correo_baja' => 'info@tegialegal.com',
        'origenes' => ['https://www.tegialegal.com'], 'limite_por_hora' => 5, 'ip_cabecera' => 'REMOTE_ADDR', 'clave_prueba' => '', 'turnstile_secreto' => ''];
}

// =====================================================================
echo "Calendario (Ley 2300 y festivos)\n";
ok(Calendario::festivos(2026) === ['2026-01-01','2026-01-12','2026-03-23','2026-04-02','2026-04-03','2026-05-01','2026-05-18','2026-06-08','2026-06-15','2026-06-29','2026-07-20','2026-08-07','2026-08-17','2026-10-12','2026-11-02','2026-11-16','2026-12-08','2026-12-25'], 'festivos de Colombia 2026');
ok(in_array('2027-03-25', Calendario::festivos(2027), true) && in_array('2027-07-05', Calendario::festivos(2027), true), '2027: Jueves Santo y San Pedro trasladado');
ok(Calendario::permitido(bogota('2026-12-07 07:00')) && !Calendario::permitido(bogota('2026-12-07 06:59')), 'lunes abre a las 7:00');
ok(Calendario::permitido(bogota('2026-12-07 18:59')) && !Calendario::permitido(bogota('2026-12-07 19:00')), 'lunes cierra a las 19:00');
ok(Calendario::permitido(bogota('2026-12-05 14:59')) && !Calendario::permitido(bogota('2026-12-05 15:00')), 'sábado de 8:00 a 15:00');
ok(!Calendario::permitido(bogota('2026-12-06 10:00')), 'domingo: nunca');
ok(!Calendario::permitido(bogota('2026-12-08 10:00')), 'festivo (8 de diciembre): nunca');
ok(Calendario::siguientePermitido(bogota('2026-12-05 16:00')) == bogota('2026-12-07 07:00'), 'sábado en la tarde → lunes 7:00');
ok(Calendario::siguientePermitido(bogota('2026-12-07 21:00')) == bogota('2026-12-09 07:00'), 'lunes de noche antes de festivo → miércoles 7:00');
ok(Calendario::siguientePermitido(bogota('2026-12-09 10:30')) == bogota('2026-12-09 10:30'), 'si ya está en horario, no cambia');

// =====================================================================
echo "Enlace de baja\n";
$baja = new Baja(str_repeat('s', 64), 'https://www.tegialegal.com/formulario/baja.php');
$en = $baja->enlace(42);
ok((bool) preg_match('~baja\.php\?c=42&f=[0-9a-f]{32}$~', $en), 'el enlace lleva contacto y firma');
parse_str((string) parse_url($en, PHP_URL_QUERY), $qs);
ok($baja->valida('42', $qs['f']) === 42, 'la firma correcta se acepta');
ok($baja->valida('43', $qs['f']) === null, 'cambiar el número de contacto no sirve');
ok($baja->valida('42', str_repeat('0', 32)) === null && $baja->valida('x', $qs['f']) === null, 'firmas o contactos falsos se rechazan');
$cab = $baja->cabeceras(42, 'info@tegialegal.com');
ok(str_contains($cab['List-Unsubscribe'], $en) && str_contains($cab['List-Unsubscribe'], 'mailto:info@tegialegal.com') && $cab['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click', 'cabeceras de baja con un clic (RFC 8058)');

// =====================================================================
echo "Secuencia de correos\n";
function montarSecuencia(array $cambios = [], int &$estadoSg = 202): array
{
    $db = bd(); $cif = new Cifrado(Cifrado::nuevaClave()); $env = new \ArrayObject(); $reloj = new \ArrayObject(['t' => bogota('2026-12-01 10:00')]);
    $cfg = $cambios + cfgBase();
    $tr = static function (string $u, array $h, string $c) use ($env, &$estadoSg): array { $env[] = json_decode($c, true); return [$estadoSg, '']; };
    $repo = new Repositorio($db);
    $s = new Secuencia($repo, new Correo($cfg, $tr), new Baja($cfg['secreto_ip'], 'https://www.tegialegal.com/formulario/baja.php'), $cfg, static fn() => $reloj['t']);
    return [$s, $db, $env, $reloj, $repo, $cif];
}
function pasos(PDO $db, int $c): array { $st = $db->prepare('SELECT paso, estado, programado_en, intentos FROM envios WHERE contacto_id = ? ORDER BY id'); $st->execute([$c]); return $st->fetchAll(PDO::FETCH_ASSOC); }

[$s, $db, $env, $reloj, $repo, $cif] = montarSecuencia();
[$c] = sembrar($db, $cif);
$s->programar($c);
$p = pasos($db, $c);
ok(array_column($p, 'paso') === ['bienvenida', 'guia', 'como_trabajamos', 'oferta'], 'programa los 4 pasos en orden');
ok($p[0]['programado_en'] === '2026-12-01 15:00:00', 'bienvenida: al confirmar');
ok($p[1]['programado_en'] === '2026-12-02 12:00:00', 'guía: 12 horas después, que cae en el horario permitido (martes 22:00 → miércoles 7:00)');
ok($p[2]['programado_en'] === '2026-12-09 12:00:00' && $p[3]['programado_en'] === '2026-12-15 15:00:00', 'día 7 y día 14, ajustados al horario');
$s->programar($c);
ok(count(pasos($db, $c)) === 4, 'programar dos veces no duplica la secuencia');

$r = $s->procesar();
ok($r['enviados'] === 1 && count($env) === 1, 'solo sale lo que ya venció (la bienvenida)');
$m = $env[0];
ok($m['categories'] === ['secuencia-bienvenida'] && $m['subject'] === 'Bienvenida a Tegia Legal', 'bienvenida con su asunto y categoría');
ok(isset($m['headers']['List-Unsubscribe'], $m['headers']['List-Unsubscribe-Post']), 'lleva cabeceras de baja con un clic');
ok($m['tracking_settings']['open_tracking']['enable'] === true && $m['tracking_settings']['click_tracking']['enable'] === true, 'mide aperturas y clics (numeral 4 de la política)');
ok(str_contains($m['content'][1]['value'], 'clicktracking="off" href="https://www.tegialegal.com/formulario/baja.php?c=' . $c . '&amp;f='), 'el enlace de baja no se rastrea ni se reescribe');
ok(str_contains($m['content'][0]['value'], 'Darte de baja: https://www.tegialegal.com/formulario/baja.php?c=' . $c), 'el texto plano también trae la baja');
ok(!str_contains($m['content'][1]['value'], 'Envigado') && str_contains($m['content'][1]['value'], '/red-linkedin.png') && str_contains($m['content'][1]['value'], '/red-instagram.png') && str_contains($m['content'][1]['value'], '/red-facebook.png'), 'pie sin la ubicación y con los íconos de redes');
$h = $m['content'][1]['value'];
ok(str_contains($h, '>BIENVENIDA</p>') && preg_match('/<h1[^>]*>Hola \S+, ya haces parte de Tegia Legal<\/h1>/u', $h) === 1, 'diseño aprobado: etiqueta y título con el nombre');
ok(!preg_match('/<p[^>]*>Hola [^<]*:<\/p>/u', $h) && str_contains($m['content'][0]['value'], 'Hola '), 'en HTML el título reemplaza el saludo; el texto plano lo conserva');
ok(str_contains($h, '/assets/img/correo/logo-tegia-legal.png') && str_contains($h, '>www.tegialegal.com</a>') && !str_contains($h, 'background:#b3c6be'), 'logo arriba y la web abajo como enlace sencillo, sin recuadro');
ok(!str_contains($h, 'Responsable del tratamiento'), 'pie aprobado: sin la línea de responsable');
ok(!str_contains($m['content'][1]['value'], 'nunca más de una vez por semana'), 'no usa la frase que el usuario pidió quitar');

$reloj['t'] = bogota('2026-12-02 07:05');
$r = $s->procesar();
ok($r['enviados'] === 1 && $env[count($env) - 1]['categories'] === ['secuencia-guia'], 'la guía sale el miércoles a primera hora');

$reloj['t'] = bogota('2026-12-09 06:59');
ok($s->procesar()['enviados'] === 0, 'antes de su hora no sale nada');
$reloj['t'] = bogota('2026-12-09 07:30');
ok($s->procesar()['enviados'] === 1 && $env[count($env) - 1]['categories'] === ['secuencia-como_trabajamos'], 'cómo trabajamos sale el día 7');

// Tope semanal: si la oferta llega a menos de 7 días del último comercial, se corre
$db->exec("UPDATE envios SET programado_en = '2026-12-10 12:00:00' WHERE paso = 'oferta'");
$reloj['t'] = bogota('2026-12-10 08:00');
$r = $s->procesar();
ok($r['enviados'] === 0 && $r['reprogramados'] === 1, 'máximo un correo comercial cada 7 días');
ok(pasos($db, $c)[3]['programado_en'] === '2026-12-16 12:30:00', '…la oferta se corre a 7 días después del anterior');

// Fuera de horario se reprograma
[$s2, $db2, $env2, $reloj2] = montarSecuencia();
[$c2] = sembrar($db2, $cif);
$s2->programar($c2);
$db2->exec("UPDATE envios SET programado_en = '2026-12-01 00:00:00' WHERE paso = 'guia'");
$reloj2['t'] = bogota('2026-12-06 11:00');   // domingo
$r = $s2->procesar();
ok($r['enviados'] === 1 && $r['reprogramados'] === 1, 'en domingo: la bienvenida sí sale, la guía se reprograma');
ok(pasos($db2, $c2)[1]['programado_en'] === bogota('2026-12-07 07:00')->format('Y-m-d H:i:s'), '…para el lunes a las 7:00');

// Baja, supresión y autorización sin confirmar cancelan
[$s3, $db3, $env3, $reloj3, $repo3] = montarSecuencia();
[$c3] = sembrar($db3, $cif);
$s3->programar($c3);
$repo3->revocarCorreos($c3, '2026-12-01 15:01:00');
ok(array_unique(array_column(pasos($db3, $c3), 'estado')) === ['cancelado'], 'al darse de baja se cancela todo lo pendiente');
ok($s3->procesar()['enviados'] === 0 && count($env3) === 0, '…y no sale ningún correo');
[$c4] = sembrar($db3, $cif, 'sin@ejemplo.com', false);
$s3->programar($c4);
$r = $s3->procesar();
ok($r['enviados'] === 0 && $r['cancelados'] === 1, 'sin doble confirmación no se envía (se cancela)');
[$c5] = sembrar($db3, $cif, 'rebote@ejemplo.com');
$s3->programar($c5);
$repo3->suprimir($c5, 'bounce', '2026-12-01 15:02:00');
ok($s3->procesar()['enviados'] === 0, 'un contacto suprimido (rebote) no recibe nada');

// Inactiva: no hace nada
[$s6, $db6, $env6] = montarSecuencia(['secuencia_activa' => false]);
[$c6] = sembrar($db6, $cif);
$s6->programar($c6);
$r = $s6->procesar();
ok($r['activa'] === false && $r['enviados'] === 0 && count($env6) === 0, 'mientras no se aprueben los textos, la secuencia no envía nada');

// Reintentos
$fallaSg = 500;
[$s7, $db7, $env7, $reloj7] = montarSecuencia([], $fallaSg);
[$c7] = sembrar($db7, $cif);
$s7->programar($c7);
for ($i = 0; $i < 3; $i++) { $s7->procesar(); }
$b = pasos($db7, $c7)[0];
ok($b['estado'] === 'error' && (int) $b['intentos'] === 3, 'si SendGrid falla, reintenta 3 veces y la marca como error');

// Confirmar la suscripción dispara la secuencia
$db8 = bd(); $cfg8 = cfgBase(); $llamado = [];
$f8 = new Formulario($cfg8, new Repositorio($db8), new Correo($cfg8, static fn() => [202, '']), $cif, null, static fn() => utc('2026-12-01 15:00:00'), static function () {});
$f8->alConfirmar(static function (int $id) use (&$llamado) { $llamado[] = $id; });
[$c8] = sembrar($db8, $cif, 'conf@ejemplo.com', false);
$tok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$db8->prepare("UPDATE autorizaciones SET token_sha256 = ?, token_expira_en = '2026-12-30 00:00:00' WHERE contacto_id = ?")->execute([hash('sha256', $tok), $c8]);
ok($f8->confirmar($tok, []) === 'confirmada' && $llamado === [$c8], 'al confirmar la suscripción se programa la secuencia de ese contacto');
ok($f8->confirmar($tok, []) === 'ya_confirmada' && $llamado === [$c8], 'confirmar de nuevo no la programa otra vez');

// =====================================================================
echo "Eventos de SendGrid (firma ECDSA)\n";
$par = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$pub = openssl_pkey_get_details($par)['key'];
$pubB64 = trim(str_replace(["-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\n"], '', $pub));
$firmar = static function (string $ts, string $cuerpo) use ($par): string { openssl_sign($ts . $cuerpo, $sig, $par, OPENSSL_ALGO_SHA256); return base64_encode($sig); };
$db9 = bd(); $repo9 = new Repositorio($db9);
[$c9] = sembrar($db9, $cif, 'ev@ejemplo.com');
$ev = new Eventos($repo9, $pubB64, static fn() => utc('2026-12-01 15:00:00'));
$ts = (string) utc('2026-12-01 15:00:00')->getTimestamp();
$cuerpo = json_encode([
    ['email' => 'EV@ejemplo.com', 'event' => 'delivered', 'sg_event_id' => 'e1', 'sg_message_id' => 'm1', 'timestamp' => 1796137200, 'category' => ['secuencia-bienvenida']],
    ['email' => 'ev@ejemplo.com', 'event' => 'open', 'sg_event_id' => 'e2', 'timestamp' => 1796137260, 'ip' => '9.9.9.9', 'useragent' => 'Navegador'],
    ['email' => 'ev@ejemplo.com', 'event' => 'click', 'sg_event_id' => 'e3', 'timestamp' => 1796137270, 'url' => 'https://www.tegialegal.com/diagnostico/'],
]);
ok($ev->firmaValida($cuerpo, $firmar($ts, $cuerpo), $ts), 'acepta un envío firmado por SendGrid');
ok(!$ev->firmaValida($cuerpo . ' ', $firmar($ts, $cuerpo), $ts), 'rechaza un cuerpo alterado');
ok(!$ev->firmaValida($cuerpo, base64_encode(str_repeat('x', 70)), $ts), 'rechaza una firma falsa');
$viejo = (string) (utc('2026-12-01 15:00:00')->getTimestamp() - 3600);
ok(!$ev->firmaValida($cuerpo, $firmar($viejo, $cuerpo), $viejo), 'rechaza un envío viejo repetido (más de 10 minutos)');
ok(!(new Eventos($repo9, '', static fn() => utc('2026-12-01 15:00:00')))->firmaValida($cuerpo, $firmar($ts, $cuerpo), $ts), 'sin clave pública configurada no acepta nada');
$r = $ev->procesar($cuerpo);
ok($r['guardados'] === 3 && (int) $db9->query('SELECT COUNT(*) FROM eventos_correo WHERE contacto_id = ' . $c9)->fetchColumn() === 3, 'guarda los eventos y los asocia al contacto (sin importar mayúsculas)');
ok($ev->procesar($cuerpo)['repetidos'] === 3, 'un evento repetido no se guarda dos veces');
$todo = json_encode($db9->query('SELECT * FROM eventos_correo')->fetchAll(PDO::FETCH_ASSOC));
ok(!str_contains($todo, '9.9.9.9') && !str_contains($todo, 'Navegador'), 'no guarda la IP ni el navegador de quien abre');
$ev->procesar(json_encode([['email' => 'ev@ejemplo.com', 'event' => 'bounce', 'type' => 'blocked', 'sg_event_id' => 'e4', 'timestamp' => 1796137300, 'reason' => 'temporal']]));
ok($db9->query("SELECT suprimido_en FROM contactos WHERE id = {$c9}")->fetchColumn() === null, 'un rechazo temporal (blocked) no suprime');
$ev->procesar(json_encode([['email' => 'ev@ejemplo.com', 'event' => 'bounce', 'sg_event_id' => 'e5', 'timestamp' => 1796137310, 'reason' => '550 ev@ejemplo.com no existe']]));
ok($db9->query("SELECT motivo_supresion FROM contactos WHERE id = {$c9}")->fetchColumn() === 'bounce', 'un rebote definitivo suprime el contacto');
ok(!str_contains((string) $db9->query("SELECT detalle FROM eventos_correo WHERE sg_event_id = 'e5'")->fetchColumn(), 'ev@ejemplo.com'), 'el motivo del rebote se guarda sin la dirección de correo');
[$c10] = sembrar($db9, $cif, 'spam@ejemplo.com');
$ev->procesar(json_encode([['email' => 'spam@ejemplo.com', 'event' => 'spamreport', 'sg_event_id' => 'e6', 'timestamp' => 1796137320]]));
ok($db9->query("SELECT revocada_en FROM autorizaciones WHERE contacto_id = {$c10}")->fetchColumn() !== null, 'una queja de spam revoca la autorización de correos');

// =====================================================================
echo "Panel privado\n";
function montarPanel(array $cambios = []): array
{
    $db = bd(); $cif = new Cifrado(Cifrado::nuevaClave()); $reloj = new \ArrayObject(['t' => utc('2026-12-01 15:00:00')]);
    $tok = bin2hex(random_bytes(16));
    $cfg = $cambios + cfgBase() + ['panel_config_token_sha256' => hash('sha256', $tok), 'panel_config_expira' => '2026-12-02 15:00:00',
        'panel_correo' => 'mariaramirez@tegialegal.com', 'panel_nombre' => 'María Camila Ramírez Gómez'];
    $p = new Panel(new PanelDatos($db), $cif, $cfg, static fn() => $reloj['t']);
    return [$p, $db, $cif, $reloj, $tok];
}
function registro(PDO $db): array { return $db->query('SELECT accion FROM registro_panel ORDER BY id')->fetchAll(PDO::FETCH_COLUMN); }

[$p, $db, $cif, $reloj, $tok] = montarPanel();
$s = [];
$r = $p->atender([], [], $s, '1.2.3.4', 'GET');
ok(str_contains($r['html'], 'Panel sin configurar'), 'sin usuarios, el panel solo pide el enlace de configuración');
$r = $p->atender(['accion' => 'configurar', 't' => 'otro'], [], $s, '1.2.3.4', 'GET');
ok($r['codigo'] === 404, 'un enlace de configuración falso no sirve');
$r = $p->atender(['accion' => 'configurar', 't' => $tok], [], $s, '1.2.3.4', 'GET');
ok($r['codigo'] === 200 && str_contains($r['html'], 'otpauth://totp/') && isset($s['config_secreto']), 'el enlace válido muestra el código QR de la app');
ok(str_contains($r['html'], "<script src=\"qrcode.js\" defer></script>") && !preg_match('/<script>(?!\s*<)/', $r['html']), 'sin código en línea (compatible con la política de seguridad)');
$sec = $s['config_secreto'];
$cod = Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp()));
$r = $p->atender(['accion' => 'configurar', 't' => $tok], ['csrf' => $s['csrf'], 'clave' => 'corta', 'clave2' => 'corta', 'codigo' => $cod], $s, '1.2.3.4', 'POST');
ok(str_contains($r['html'], 'al menos 12 caracteres'), 'exige contraseña de 12 caracteres o más');
$r = $p->atender(['accion' => 'configurar', 't' => $tok], ['csrf' => $s['csrf'], 'clave' => 'una clave larga 2026', 'clave2' => 'una clave larga 2026', 'codigo' => '000000'], $s, '1.2.3.4', 'POST');
ok(str_contains($r['html'], 'El código no coincide'), 'exige un código válido de la app');
$r = $p->atender(['accion' => 'configurar', 't' => $tok], ['clave' => 'una clave larga 2026', 'clave2' => 'una clave larga 2026', 'codigo' => $cod], $s, '1.2.3.4', 'POST');
ok($r['codigo'] === 400, 'sin token CSRF, el envío se rechaza');
$r = $p->atender(['accion' => 'configurar', 't' => $tok], ['csrf' => $s['csrf'], 'clave' => 'una clave larga 2026', 'clave2' => 'una clave larga 2026', 'codigo' => $cod], $s, '1.2.3.4', 'POST');
ok($r['codigo'] === 303 && (int) $db->query('SELECT COUNT(*) FROM usuarios_panel')->fetchColumn() === 1, 'crea el acceso');
$u = $db->query('SELECT * FROM usuarios_panel')->fetch(PDO::FETCH_ASSOC);
ok(str_starts_with($u['clave_hash'], '$2y$') || str_starts_with($u['clave_hash'], '$argon'), 'la contraseña se guarda con hash, no en texto');
ok(!str_contains($u['totp_cifrado'], $sec) && $cif->descifrar($u['totp_cifrado']) === $sec, 'la clave de la app se guarda cifrada');
$s2 = [];
ok($p->atender(['accion' => 'configurar', 't' => $tok], [], $s2, '1.2.3.4', 'GET')['codigo'] === 404, 'el enlace de configuración no se puede volver a usar');

// Ingreso
$entrar = static function (Panel $p, array &$s, string $clave, string $codigo, string $ip = '5.6.7.8'): array {
    $p->atender([], [], $s, $ip, 'GET');
    return $p->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => 'MariaRamirez@tegialegal.com', 'clave' => $clave, 'codigo' => $codigo], $s, $ip, 'POST');
};
$reloj['t'] = utc('2026-12-01 15:01:00');
$s = [];
$r = $entrar($p, $s, 'otra clave', Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp())));
ok($r['codigo'] === 401 && str_contains($r['html'], 'no coinciden') && !isset($s['uid']), 'contraseña equivocada: no entra');
$r = $entrar($p, $s, 'una clave larga 2026', $cod);
ok($r['codigo'] === 401, 'un código ya usado no sirve para entrar (sin reutilización)');
$bueno = Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp()));
$r = $entrar($p, $s, 'una clave larga 2026', $bueno);
ok($r['codigo'] === 303 && $r['regenerar'] && isset($s['uid']), 'correo (sin importar mayúsculas), contraseña y código correctos: entra y renueva la sesión');

// Vistas con sesión
$c = (int) sembrar($db, $cif, 'ana@ejemplo.com', true, 'Ana <script>x</script>')[0];
$r = $p->atender([], [], $s, '5.6.7.8', 'GET');
ok(str_contains($r['html'], 'Ana &lt;script&gt;x&lt;/script&gt;') && !str_contains($r['html'], '<script>x</script>'), 'la lista de consultas escapa lo que escribió el visitante');
$q = (int) $db->query('SELECT id FROM consultas')->fetchColumn();
$r = $p->atender(['ver' => (string) $q], [], $s, '5.6.7.8', 'GET');
ok(str_contains($r['html'], 'Problema con un socio.<br />') && in_array('ver_consulta', registro($db), true), 'el detalle muestra el relato descifrado y queda en la bitácora');
$r = $p->atender([], ['csrf' => $s['csrf'], 'accion' => 'guardar', 'id' => (string) $q, 'estado' => 'respondida', 'nota' => 'Llamar el lunes'], $s, '5.6.7.8', 'POST');
$fila = $db->query("SELECT estado, nota_cifrada FROM consultas WHERE id = {$q}")->fetch(PDO::FETCH_ASSOC);
ok($r['codigo'] === 303 && $fila['estado'] === 'respondida' && $cif->descifrar($fila['nota_cifrada']) === 'Llamar el lunes' && !str_contains($fila['nota_cifrada'], 'lunes'), 'cambia el estado y guarda la nota cifrada');
$r = $p->atender([], ['csrf' => $s['csrf'], 'accion' => 'guardar', 'id' => (string) $q, 'estado' => 'inventado'], $s, '5.6.7.8', 'POST');
ok($r['codigo'] === 400, 'un estado inventado se rechaza');
ok(str_contains($p->atender(['vista' => 'suscriptores'], [], $s, '5.6.7.8', 'GET')['html'], 'Confirmado'), 'la vista de suscriptores muestra el estado');
ok(str_contains($p->atender(['vista' => 'actividad'], [], $s, '5.6.7.8', 'GET')['html'], 'Vio una consulta'), 'la vista de actividad muestra la bitácora');
$reloj['t'] = utc('2026-12-01 15:40:00');
$r = $p->atender([], [], $s, '5.6.7.8', 'GET');
ok(str_contains($r['html'], 'Ingresar al panel') && !isset($s['uid']), 'tras 30 minutos sin uso, la sesión se cierra');

// Límite de intentos
[$p2, $db2, $cif2, $reloj2, $tok2] = montarPanel();
$s = []; $p2->atender(['accion' => 'configurar', 't' => $tok2], [], $s, '1.1.1.1', 'GET');
$sec2 = $s['config_secreto'];
$p2->atender(['accion' => 'configurar', 't' => $tok2], ['csrf' => $s['csrf'], 'clave' => 'una clave larga 2026', 'clave2' => 'una clave larga 2026', 'codigo' => Totp::codigo($sec2, Totp::paso($reloj2['t']->getTimestamp()))], $s, '1.1.1.1', 'POST');
$s = [];
for ($i = 0; $i < 5; $i++) { $entrar($p2, $s, 'mala', '123456', '7.7.7.7'); }
$reloj2['t'] = utc('2026-12-01 15:02:00');
$r = $entrar($p2, $s, 'una clave larga 2026', Totp::codigo($sec2, Totp::paso($reloj2['t']->getTimestamp())), '7.7.7.7');
ok(str_contains($r['html'], 'Demasiados intentos') && !isset($s['uid']), 'tras 5 intentos fallidos desde la misma conexión, bloquea 15 minutos (aunque luego acierte)');
$todo = json_encode($db2->query('SELECT * FROM registro_panel')->fetchAll(PDO::FETCH_ASSOC));
ok(!str_contains($todo, '7.7.7.7') && !str_contains($todo, 'mariaramirez'), 'la bitácora no guarda la IP ni el correo en claro');
$reloj2['t'] = utc('2026-12-01 15:20:00');
$s = [];
ok($entrar($p2, $s, 'una clave larga 2026', Totp::codigo($sec2, Totp::paso($reloj2['t']->getTimestamp())), '7.7.7.7')['codigo'] === 303, '…y pasados los 15 minutos vuelve a permitir el ingreso');


// =====================================================================
echo "Mi acceso (vincular otro celular)\n";
[, $db3, $cif3, $reloj3, $tok3] = montarPanel();
$avisos = new \ArrayObject();
$cfg3 = cfgBase() + ['panel_config_token_sha256' => hash('sha256', $tok3), 'panel_config_expira' => '2026-12-02 15:00:00',
    'panel_correo' => 'mariaramirez@tegialegal.com', 'panel_nombre' => 'María Camila Ramírez Gómez'];
$p3 = new Panel(new PanelDatos($db3), $cif3, $cfg3, static fn() => $reloj3['t'], null,
    new Correo($cfg3, static function (string $u, array $c, string $b) use ($avisos): array { $avisos[] = json_decode($b, true); return [202, '']; }));
$s = []; $p3->atender(['accion' => 'configurar', 't' => $tok3], [], $s, '1.1.1.1', 'GET');
$viejo = $s['config_secreto'];
$p3->atender(['accion' => 'configurar', 't' => $tok3], ['csrf' => $s['csrf'], 'clave' => 'clave del ayudante 2026', 'clave2' => 'clave del ayudante 2026', 'codigo' => Totp::codigo($viejo, Totp::paso($reloj3['t']->getTimestamp()))], $s, '1.1.1.1', 'POST');
$entrar3 = static function (array &$s, string $clave, string $sec) use ($p3, $reloj3): array {
    $p3->atender([], [], $s, '2.2.2.2', 'GET');
    return $p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => 'mariaramirez@tegialegal.com', 'clave' => $clave, 'codigo' => Totp::codigo($sec, Totp::paso($reloj3['t']->getTimestamp()))], $s, '2.2.2.2', 'POST');
};
$reloj3['t'] = utc('2026-12-01 15:01:00');
$sA = []; $entrar3($sA, 'clave del ayudante 2026', $viejo);          // sesión del ayudante (otro computador)
$reloj3['t'] = utc('2026-12-01 15:02:00');
$sB = []; $entrar3($sB, 'clave del ayudante 2026', $viejo);          // sesión donde se hace el cambio
ok(isset($sA['uid'], $sB['uid']), 'dos sesiones abiertas con la misma cuenta');
$r = $p3->atender([], [], $sB, '2.2.2.2', 'GET');
ok(str_contains($r['html'], 'href="?vista=mi_acceso"') && str_contains($r['html'], 'Mi acceso'), 'la barra lateral tiene el enlace "Mi acceso"');
$r = $p3->atender(['vista' => 'mi_acceso'], [], $sB, '2.2.2.2', 'GET');
$nuevo = (string) ($sB['nuevo_totp'] ?? '');
ok($r['codigo'] === 200 && $nuevo !== '' && $nuevo !== $viejo && str_contains($r['html'], 'otpauth://totp/') && str_contains($r['html'], 'id="qr"'), 'Mi acceso muestra un código QR nuevo');
$r = $p3->atender(['vista' => 'mi_acceso'], [], $sB, '2.2.2.2', 'GET');
ok(($sB['nuevo_totp'] ?? '') === $nuevo, 'recargar la página no cambia el código ya escaneado');
$cN = Totp::codigo($nuevo, Totp::paso($reloj3['t']->getTimestamp()));
$r = $p3->atender([], ['accion' => 'mi_acceso', 'actual' => 'clave del ayudante 2026', 'codigo' => $cN], $sB, '2.2.2.2', 'POST');
ok($r['codigo'] === 400, 'sin token CSRF no cambia nada');
$r = $p3->atender([], ['csrf' => $sB['csrf'], 'accion' => 'mi_acceso', 'actual' => 'otra', 'clave' => '', 'clave2' => '', 'codigo' => $cN], $sB, '2.2.2.2', 'POST');
ok(str_contains($r['html'], 'La contraseña actual no coincide') && in_array('cambio_acceso_fallido', registro($db3), true), 'exige la contraseña actual (y anota el intento fallido)');
$r = $p3->atender([], ['csrf' => $sB['csrf'], 'accion' => 'mi_acceso', 'actual' => 'clave del ayudante 2026', 'clave' => 'corta', 'clave2' => 'corta', 'codigo' => $cN], $sB, '2.2.2.2', 'POST');
ok(str_contains($r['html'], 'al menos 12 caracteres'), 'una contraseña nueva corta se rechaza');
$r = $p3->atender([], ['csrf' => $sB['csrf'], 'accion' => 'mi_acceso', 'actual' => 'clave del ayudante 2026', 'clave' => '', 'clave2' => '', 'codigo' => Totp::codigo($viejo, Totp::paso($reloj3['t']->getTimestamp()))], $sB, '2.2.2.2', 'POST');
ok(str_contains($r['html'], 'El código no coincide'), 'el código del celular anterior no sirve para vincular el nuevo');
$antes = $db3->query('SELECT totp_cifrado, clave_hash FROM usuarios_panel')->fetch(PDO::FETCH_ASSOC);
ok($cif3->descifrar($antes['totp_cifrado']) === $viejo, 'mientras no se confirme, la cuenta sigue con el celular anterior');
$r = $p3->atender([], ['csrf' => $sB['csrf'], 'accion' => 'mi_acceso', 'actual' => 'clave del ayudante 2026', 'clave' => 'clave de maria camila 2026', 'clave2' => 'clave de maria camila 2026', 'codigo' => $cN], $sB, '2.2.2.2', 'POST');
ok($r['codigo'] === 303 && $r['redirigir'] === './?acceso=1' && $r['regenerar'] && !isset($sB['uid']), 'con contraseña y código del celular nuevo: guarda y cierra la sesión');
$despues = $db3->query('SELECT totp_cifrado, clave_hash FROM usuarios_panel')->fetch(PDO::FETCH_ASSOC);
ok($cif3->descifrar($despues['totp_cifrado']) === $nuevo && password_verify('clave de maria camila 2026', $despues['clave_hash']), 'quedan la app nueva (cifrada) y la contraseña nueva');
ok(in_array('cambio_acceso_clave', registro($db3), true), 'el cambio queda en la bitácora');
ok(count($avisos) === 1 && $avisos[0]['personalizations'][0]['to'][0]['email'] === 'mariaramirez@tegialegal.com' && str_contains($avisos[0]['subject'], 'Cambió tu acceso')
    && !str_contains(json_encode($avisos[0]), 'clave de maria camila') && !str_contains(json_encode($avisos[0]), $nuevo), 'llega un aviso de seguridad al correo de la cuenta, sin claves');
ok(str_contains($p3->atender(['acceso' => '1'], [], $sB, '2.2.2.2', 'GET')['html'], 'Tu acceso cambió'), 'el ingreso explica que hay que usar el celular nuevo');
$r = $p3->atender([], [], $sA, '1.1.1.1', 'GET');
ok(!isset($sA['uid']) && str_contains($r['html'], 'Ingresar al panel'), 'la otra sesión abierta (la del ayudante) se cierra sola');
$reloj3['t'] = utc('2026-12-01 15:03:00');
$s = [];
ok($entrar3($s, 'clave del ayudante 2026', $viejo)['codigo'] === 401, 'la contraseña y el celular anteriores ya no sirven');
$reloj3['t'] = utc('2026-12-01 15:04:00');
$s = [];
ok($entrar3($s, 'clave de maria camila 2026', $nuevo)['codigo'] === 303 && isset($s['uid']), 'entra con la contraseña nueva y el celular nuevo');
// Sin cambiar la contraseña también funciona
$p3->atender(['vista' => 'mi_acceso'], [], $s, '2.2.2.2', 'GET');
$otro = (string) $s['nuevo_totp'];
$reloj3['t'] = utc('2026-12-01 15:05:00');
$r = $p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'mi_acceso', 'actual' => 'clave de maria camila 2026', 'clave' => '', 'clave2' => '', 'codigo' => Totp::codigo($otro, Totp::paso($reloj3['t']->getTimestamp()))], $s, '2.2.2.2', 'POST');
$f = $db3->query('SELECT totp_cifrado, clave_hash FROM usuarios_panel')->fetch(PDO::FETCH_ASSOC);
ok($r['codigo'] === 303 && $cif3->descifrar($f['totp_cifrado']) === $otro && password_verify('clave de maria camila 2026', $f['clave_hash']), 'cambiar solo el celular deja la contraseña igual');
// Límite de intentos con contraseña equivocada
$reloj3['t'] = utc('2026-12-01 15:30:00');  // pasado el intento fallido de las 15:02
$s = []; $entrar3($s, 'clave de maria camila 2026', $otro);
$p3->atender(['vista' => 'mi_acceso'], [], $s, '2.2.2.2', 'GET');
for ($i = 0; $i < 5; $i++) { $p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'mi_acceso', 'actual' => 'mala ' . $i, 'codigo' => '123456'], $s, '2.2.2.2', 'POST'); }
$r = $p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'mi_acceso', 'actual' => 'mala', 'codigo' => '123456'], $s, '2.2.2.2', 'POST');
ok(!isset($s['uid']) && str_contains($r['html'], 'Demasiados intentos'), 'tras 5 contraseñas equivocadas, cierra la sesión');


// =====================================================================
echo "Modo claro / oscuro (por usuario)\n";
$reloj3['t'] = utc('2026-12-01 16:00:00');
$s = []; $entrar3($s, 'clave de maria camila 2026', $otro);
$r = $p3->atender(['vista' => 'suscriptores'], [], $s, '2.2.2.2', 'GET');
ok(!str_contains($r['html'], 'data-tema="oscuro"') && str_contains($r['html'], 'name="tema" value="oscuro"') && str_contains($r['html'], 'Modo oscuro'), 'por defecto, modo claro con botón "Modo oscuro"');
ok(str_contains($r['html'], 'name="volver" value="?vista=suscriptores"'), 'el botón recuerda en qué página estás');
$r = $p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'tema', 'tema' => 'oscuro', 'volver' => '?vista=suscriptores'], $s, '2.2.2.2', 'POST');
ok($r['codigo'] === 303 && $r['redirigir'] === '?vista=suscriptores', 'al cambiar, vuelve a la misma página');
ok($db3->query("SELECT tema FROM usuarios_panel WHERE correo = 'mariaramirez@tegialegal.com'")->fetchColumn() === 'oscuro', 'la preferencia queda guardada en la cuenta');
$r = $p3->atender([], [], $s, '2.2.2.2', 'GET');
ok(str_contains($r['html'], '<html lang="es" data-tema="oscuro">') && str_contains($r['html'], 'Modo claro') && str_contains($r['html'], 'logo-oscuro.svg'), 'en oscuro: página oscura, logo claro y botón "Modo claro"');
$reloj3['t'] = utc('2026-12-01 16:01:00');
$s2 = []; $entrar3($s2, 'clave de maria camila 2026', $otro);
ok(str_contains($p3->atender([], [], $s2, '3.3.3.3', 'GET')['html'], 'data-tema="oscuro"'), 'se mantiene al volver a entrar, en cualquier dispositivo');
$db3->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en) VALUES ('otra@tegialegal.com', 'Otra', 'x', 'x', '2026-12-01')")->execute();
ok($db3->query("SELECT tema FROM usuarios_panel WHERE correo = 'otra@tegialegal.com'")->fetchColumn() === null, 'cada usuario tiene su propio modo (los demás siguen en claro)');
$r = $p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'tema', 'tema' => 'morado', 'volver' => 'https://otro-sitio.com/'], $s, '2.2.2.2', 'POST');
ok($r['redirigir'] === './' && $db3->query("SELECT tema FROM usuarios_panel WHERE correo = 'mariaramirez@tegialegal.com'")->fetchColumn() === 'oscuro', 'un valor inventado no se guarda y no redirige a otro sitio');
ok($p3->atender([], ['accion' => 'tema', 'tema' => 'claro'], $s, '2.2.2.2', 'POST')['codigo'] === 400, 'sin token CSRF no cambia');
$p3->atender([], ['csrf' => $s['csrf'], 'accion' => 'tema', 'tema' => 'claro', 'volver' => '?vista=mi_acceso'], $s, '2.2.2.2', 'POST');
$r = $p3->atender(['vista' => 'mi_acceso'], [], $s, '2.2.2.2', 'GET');
ok(!str_contains($r['html'], 'data-tema="oscuro"'), 'y se puede volver al modo claro');
ok(str_contains($r['html'], 'autocomplete="username" hidden') && str_contains($r['html'], 'autocomplete="new-password"'), 'Mi acceso permite que el navegador guarde la contraseña nueva');
$s9 = []; $r = $p3->atender([], [], $s9, '2.2.2.2', 'GET');
ok(str_contains($r['html'], 'autocomplete="username"') && str_contains($r['html'], 'autocomplete="current-password"'), 'el ingreso permite que el navegador recuerde el correo y la contraseña');

echo "\n" . ($total - $fallas) . " de {$total} pruebas pasaron.\n";
exit($fallas ? 1 : 0);
