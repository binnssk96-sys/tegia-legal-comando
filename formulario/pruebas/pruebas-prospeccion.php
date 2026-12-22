<?php
declare(strict_types=1);

// Pruebas del CRM (prospección, flujos, envíos y analíticas): php formulario/pruebas/pruebas-prospeccion.php
// SQLite en memoria y transporte simulado: no se envía nada real.

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

spl_autoload_register(static function (string $c): void {
    $f = __DIR__ . '/../app/src/' . substr($c, strlen(__NAMESPACE__) + 1) . '.php';
    if (str_starts_with($c, __NAMESPACE__ . '\\') && is_file($f)) require $f;
});
require __DIR__ . '/esquema-prueba.php';

$fallas = 0; $total = 0;
function ok(bool $c, string $n): void { global $fallas, $total; $total++; if (!$c) { $fallas++; echo "  FALLA  {$n}\n"; } else { echo "  ok     {$n}\n"; } }
function utc(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }
function col(string $local): DateTimeImmutable { return (new DateTimeImmutable($local, new DateTimeZone('America/Bogota')))->setTimezone(new DateTimeZone('UTC')); }

$db = bd();
$cif = new Cifrado(Cifrado::nuevaClave());
$reloj = new \ArrayObject(['t' => col('2026-12-10 10:00')]);   // jueves
$reloj_f = static fn() => $reloj['t'];
$cfg = ['remitente' => 'info@tegialegal.com', 'remitente_envio' => 'info@tegialegal.com', 'remitente_nombre' => 'Tegia Legal', 'responder_a' => 'info@tegialegal.com',
    'url_politica' => 'https://www.tegialegal.com/politica-de-tratamiento-de-datos', 'telefono' => '+57 304 683 0354', 'secreto_ip' => str_repeat('s', 64),
    'url_panel' => 'https://www.tegialegal.com/panel/'];
$correoSitio = new \ArrayObject();
$correo = new Correo($cfg, static function (string $u, array $c, string $b) use ($correoSitio): array { $correoSitio[] = $b; return [202, '']; });
$salidos = new \ArrayObject();
$transporte = static function (string $u, array $c, string $b) use ($salidos): array { $salidos[] = json_decode($b, true); return [202, '']; };
$pd = new ProspeccionDatos($db);
$cfgAuto = $cfg + ['prospeccion_activa' => true];
$envioManual = new ProspeccionEnvio($pd, $cif, $cfg, null, $reloj_f);
$envioApagado = new ProspeccionEnvio($pd, $cif, $cfg, $transporte, $reloj_f);            // con clave pero sin encender
$envioAuto = new ProspeccionEnvio($pd, $cif, $cfgAuto, $transporte, $reloj_f);
$suscritos = new \ArrayObject();
$alSuscribir = static function (int $c) use ($suscritos): void { $suscritos[] = $c; };
$flujos = new Flujos($pd, $cif, $reloj_f);
$panel = new Panel(new PanelDatos($db), $cif, $cfg, $reloj_f, new CentroDatos($db), $correo, $pd, $envioManual, $alSuscribir);
$panelAuto = new Panel(new PanelDatos($db), $cif, $cfgAuto, $reloj_f, new CentroDatos($db), $correo, $pd, $envioAuto, $alSuscribir);

$secA = Totp::nuevoSecreto();
(new PanelDatos($db))->crearUsuario('mariaramirez@tegialegal.com', 'María Camila Ramírez Gómez', password_hash('clave de la cuenta madre', PASSWORD_DEFAULT), $cif->cifrar($secA), '2026-12-09 00:00:00');
$secB = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('sofia@tegialegal.com', 'Sofía Díaz', ?, ?, '2026-12-09', 'equipo', 'prospeccion')")
    ->execute([password_hash('clave de sofia 2026', PASSWORD_DEFAULT), $cif->cifrar($secB)]);
$secC = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('juan@tegialegal.com', 'Juan Ruiz', ?, ?, '2026-12-09', 'equipo', 'consultas')")
    ->execute([password_hash('clave de juan 2026!', PASSWORD_DEFAULT), $cif->cifrar($secC)]);
$entrar = static function (string $c, string $k, string $sec) use ($panel, $reloj): array {
    $s = [];
    $panel->atender([], [], $s, '9.9.9.9', 'GET');
    $panel->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => $c, 'clave' => $k, 'codigo' => Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp()))], $s, '9.9.9.9', 'POST');
    return $s;
};
$post = static fn(array &$s, array $d, array $arch = [], ?Panel $p = null): array => ($p ?? $panel)->atender([], $d + ['csrf' => $s['csrf']], $s, '9.9.9.9', 'POST', $arch);
$get = static fn(array &$s, array $q, ?Panel $p = null): array => ($p ?? $panel)->atender($q, [], $s, '9.9.9.9', 'GET');
$sesiones = static function () use ($entrar, $secA, $secB, $secC): array {
    return [$entrar('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secA), $entrar('sofia@tegialegal.com', 'clave de sofia 2026', $secB), $entrar('juan@tegialegal.com', 'clave de juan 2026!', $secC)];
};
[$sa, $sb, $sc] = $sesiones();

// Un suscriptor del sitio y alguien que se dio de baja, para cruzarlos con la base.
$db->exec("INSERT INTO contactos (correo, nombre, telefono, creado_en, actualizado_en) VALUES ('suscrito@delta.com', 'Delta', '', '2026-12-01', '2026-12-01'), ('baja@epsilon.com', 'Epsilon', '', '2026-12-01', '2026-12-01')");
$db->exec("INSERT INTO autorizaciones (contacto_id, consulta_id, tipo, version_texto, texto, texto_sha256, otorgada_en, ip, navegador, canal, confirmada_en, revocada_en) VALUES
    (1, 1, 'correos', 'v1', 't', 'h', '2026-12-01', '', '', 'formulario', '2026-12-01', NULL), (2, 2, 'correos', 'v1', 't', 'h', '2026-12-01', '', '', 'formulario', '2026-12-01', '2026-12-03')");
$db->exec("INSERT INTO envios (contacto_id, paso, comercial, programado_en, estado, enviado_en, creado_en) VALUES (1, 'bienvenida', 0, '2026-12-01 15:00:00', 'enviado', '2026-12-01 15:00:00', '2026-12-01'), (1, 'oferta', 1, '2026-12-15 15:00:00', 'pendiente', NULL, '2026-12-01')");

echo "Lectura del CSV de la Cámara\n";
$csvLatin = mb_convert_encoding("RAZON SOCIAL;NIT;ORGANIZACION JURIDICA;MUNICIPIO COMERCIAL;TELEFONO COMERCIAL 1;CORREO ELECTRONICO NOTIFICACION JUDICIAL;CORREO ELECTRONICO COMERCIAL;CIIU 1;REPRESENTANTE LEGAL\n"
    . "Alfa Ingeniería S.A.S.;900111222;SOCIEDAD POR ACCIONES SIMPLIFICADA;ENVIGADO;3001112233;judicial@alfa.com;Gerencia@Alfa.com;F4290;ANA MARÍA DE LA TORRE\n"
    . "Juan Pérez;71000111;PERSONA NATURAL;ITAGUI;3002223344;;juan@gmail.com;G4711;\n"
    . "\"Beta; Comercial S.A.S.\";900333444;SOCIEDAD POR ACCIONES SIMPLIFICADA;MEDELLIN;;;contacto@beta.co, ventas@beta.co;M6910;LUIS GÓMEZ\n"
    . "Gamma Ltda;900555666;LIMITADA;SABANETA;;;no-es-correo;;\n"
    . "Alfa repetida S.A.S.;900111222;SOCIEDAD POR ACCIONES SIMPLIFICADA;ENVIGADO;;;gerencia@alfa.com;;\n"
    . "Delta S.A.S.;900777888;SOCIEDAD POR ACCIONES SIMPLIFICADA;ENVIGADO;;;suscrito@delta.com;;\n"
    . "Epsilon S.A.S.;900999000;SOCIEDAD POR ACCIONES SIMPLIFICADA;ENVIGADO;;;baja@epsilon.com;;\n"
    . "<script>alert(1)</script> S.A.S.;900000001;SOCIEDAD POR ACCIONES SIMPLIFICADA;ENVIGADO;;;xss@zeta.com;;\n", 'Windows-1252', 'UTF-8');
$l = Prospeccion::leerCsv($csvLatin);
ok($l['error'] === null && $l['columnas']['correo'] === 'CORREO ELECTRONICO COMERCIAL' && $l['columnas']['empresa'] === 'RAZON SOCIAL', 'reconoce el correo comercial (no el judicial) y la razón social');
ok($l['columnas']['contacto'] === 'REPRESENTANTE LEGAL' && $l['columnas']['ciudad'] === 'MUNICIPIO COMERCIAL' && $l['columnas']['sector'] === 'CIIU 1' && $l['columnas']['nit'] === 'NIT', 'reconoce representante, municipio, CIIU y NIT');
ok($l['omitidos'] === 1 && count($l['filas']) === 7, 'omite personas naturales');
ok($l['filas'][0]['empresa'] === 'Alfa Ingeniería S.A.S.' && $l['filas'][0]['contacto'] === 'ANA MARÍA DE LA TORRE', 'convierte de Windows-1252 a UTF-8');
ok($l['filas'][1]['empresa'] === 'Beta; Comercial S.A.S.' && $l['filas'][1]['correo'] === 'contacto@beta.co', 'respeta comillas y toma el primer correo de una celda con dos');
ok(count(Prospeccion::leerCsv("RAZON SOCIAL,NIT,CORREO\nX,1,x@x.com\n", false)['filas']) === 1, 'detecta coma como separador');
ok(Prospeccion::leerCsv("NOMBRE;TELEFONO\nX;1\n")['error'] !== null, 'avisa si no hay columna de correo');

echo "Permisos e importación\n";
ok($get($sc, ['vista' => 'crm'])['codigo'] === 403 && $get($sc, ['vista' => 'prospeccion'])['codigo'] === 403 && $post($sc, ['accion' => 'prospectos_importar'])['codigo'] === 403, 'sin el permiso del CRM no se ve ni se importa');
ok(!str_contains($get($sc, ['vista' => 'inicio'])['html'], '?vista=crm') && str_contains($get($sb, ['vista' => 'inicio'])['html'], '<span>CRM</span>'), 'el menú muestra CRM solo a quien tiene el permiso');
$r = $post($sb, ['accion' => 'prospectos_importar', 'origen' => 'camara', 'detalle' => 'Cámara de Comercio Aburrá Sur, noviembre 2026', 'solo_sociedades' => '1'], ['archivo' => ['contenido' => $csvLatin]]);
ok($r['codigo'] === 200 && str_contains($r['html'], 'No se envió nada'), 'importa y dice que no envió nada');
ok(str_contains($r['html'], '<b>5</b><span>Empresas nuevas') && str_contains($r['html'], '<b>1</b><span>Ya estaban') && str_contains($r['html'], '<b>1</b><span>Sin correo')
    && str_contains($r['html'], '<b>1</b><span>Personas naturales') && str_contains($r['html'], '<b>1</b><span>Ya suscritos') && str_contains($r['html'], '<b>1</b><span>Se dieron de baja'), 'cuenta nuevos, repetidos, inválidos, omitidos, suscritos y bajas');
$alfa = $pd->prospectoPorCorreo('gerencia@alfa.com');
ok($alfa !== null && $alfa['estado'] === 'nuevo' && $alfa['origen'] === 'camara' && $alfa['origen_detalle'] === 'Cámara de Comercio Aburrá Sur, noviembre 2026' && $alfa['lote'] !== null, 'guarda el origen del dato y la base de la que vino');
ok($pd->prospectoPorCorreo('baja@epsilon.com')['estado'] === 'no_contactar' && (int) $pd->prospectoPorCorreo('suscrito@delta.com')['contacto_id'] === 1, 'quien se dio de baja queda en no contactar; el suscriptor queda enlazado');
ok((int) $db->query('SELECT COUNT(*) FROM comunicaciones')->fetchColumn() === 0 && count($salidos) === 0 && count($correoSitio) === 0, 'importar no programa ni envía nada');
ok($post($sb, ['accion' => 'prospectos_importar', 'origen' => 'camara'], [])['codigo'] === 400, 'sin archivo no importa');
$r = $get($sb, ['vista' => 'prospectos']);
ok(str_contains($r['html'], '&lt;script&gt;') && !str_contains($r['html'], '<script>alert'), 'escapa lo que viene en la base');
$r = $post($sb, ['accion' => 'prospecto_crear', 'empresa' => 'Referida S.A.S.', 'correo' => 'hola@referida.com', 'origen' => 'referido', 'origen_detalle' => 'La refirió un cliente']);
ok(str_contains((string) $r['redirigir'], 'vista=prospecto&id='), 'agrega un prospecto a mano');
ok($post($sb, ['accion' => 'prospecto_crear', 'empresa' => 'Otra', 'correo' => 'gerencia@alfa.com'])['codigo'] === 409, 'no deja repetir un correo');

echo "Flujos\n";
$fl = $pd->flujos()[0];
$fid = (string) $fl['id'];
$pasos = $pd->pasos((int) $fid);
ok($fl['nombre'] === 'Reforma laboral (RIT)' && $fl['estado'] === 'borrador' && count($pasos) === 4, 'la migración deja el flujo inicial en borrador con 4 pasos');
ok($pasos[0]['asunto'] === 'Reforma laboral: ¿ya revisaron su Reglamento Interno?' && (int) $pasos[1]['espera_dias'] === 7 && $pasos[1]['asunto'] === 'Seguimiento: Reglamento Interno de {{empresa}}'
    && $pasos[3]['tipo'] === 'tarea' && (int) $pasos[3]['espera_dias'] === 3, 'los pasos salen de las plantillas: primer contacto, dos seguimientos a 7 días y una tarea de cierre');
$r = $get($sb, ['vista' => 'flujo', 'id' => $fid]);
ok(str_contains($r['html'], 'Buenos días, equipo de Ejemplo S.A.S.:') && str_contains($r['html'], 'registro mercantil público') && str_contains($r['html'], 'Email #2') && str_contains($r['html'], '7 días después del email #1'), 'la página del flujo muestra cada email (#1, #2…) con un ejemplo, la línea del origen y cuándo sale');
ok(str_contains($r['html'], 'FL-' . str_pad($fid, 3, '0', STR_PAD_LEFT)) && str_contains($r['html'], '1</span> Base de datos') && str_contains($r['html'], 'Calendario') && str_contains($r['html'], 'Programar el email #1'), 'el flujo tiene ID único y muestra base, correos, calendario y programar');
ok(!str_contains($r['html'], 'paso_aprobar') && str_contains($r['html'], 'Lo aprueba la administradora'), 'quien no es administradora no ve el botón de aprobar');
ok(str_contains($get($sb, ['vista' => 'flujos'])['html'], 'Reforma laboral (RIT)'), 'la lista de flujos lo muestra');
ok($post($sb, ['accion' => 'flujo_aprobar', 'id' => $fid, 'confirmo' => '1'])['codigo'] === 403, 'solo la administradora aprueba flujos');
$enlaceAprobar = 'Revisar y aprobar';
ok(str_contains($get($sa, ['vista' => 'crm'])['html'], '?vista=flujo&amp;id=' . $fid . '#c1">' . $enlaceAprobar) && str_contains($get($sa, ['vista' => 'inicio'])['html'], $enlaceAprobar),
    'el resumen del CRM y el inicio le avisan a la administradora que hay un flujo por aprobar, con enlace directo');
ok(str_contains($get($sb, ['vista' => 'crm'])['html'], 'permiso de aprobar') && !str_contains($get($sb, ['vista' => 'crm'])['html'], $enlaceAprobar), 'al equipo le dice quién puede aprobarlo');
$p1 = $pasos[0];
$post($sb, ['accion' => 'paso_guardar', 'flujo' => $fid, 'id' => (string) $p1['id'], 'tipo' => 'correo', 'espera_dias' => '0', 'asunto' => $p1['asunto'], 'cuerpo' => $p1['cuerpo'] . "\n\nCAMBIO"]);
ok(str_ends_with($pd->paso((int) $p1['id'])['cuerpo'], 'CAMBIO') && $pd->flujo((int) $fid)['estado'] === 'borrador', 'el equipo puede editar un paso y el flujo queda en borrador');
ok($post($sb, ['accion' => 'paso_guardar', 'flujo' => $fid, 'tipo' => 'correo', 'espera_dias' => '7', 'asunto' => '', 'cuerpo' => 'x'])['codigo'] === 400, 'un correo sin asunto no se guarda');
ok($post($sa, ['accion' => 'flujo_aprobar', 'id' => $fid])['codigo'] === 400, 'aprobar exige confirmar');
$post($sa, ['accion' => 'paso_guardar', 'flujo' => $fid, 'id' => (string) $p1['id'], 'tipo' => 'correo', 'espera_dias' => '0', 'asunto' => $p1['asunto'], 'cuerpo' => $p1['cuerpo']]);
$r = $post($sa, ['accion' => 'flujo_aprobar', 'id' => $fid, 'confirmo' => '1']);
ok(str_contains((string) $r['redirigir'], 'ok=aprobado') && $pd->flujo((int) $fid)['estado'] === 'aprobado' && $pd->paso((int) $p1['id'])['cuerpo'] === $p1['cuerpo'], 'la administradora lo aprueba');
ok(!str_contains($get($sa, ['vista' => 'crm'])['html'], $enlaceAprobar), 'aprobado el flujo, el aviso desaparece');
$r = $post($sb, ['accion' => 'flujo_crear', 'nombre' => 'Datos personales', 'descripcion' => 'Prueba']);
preg_match('/id=(\d+)/', (string) $r['redirigir'], $mf);
$f2 = $mf[1] ?? '0';
ok($pd->flujo((int) $f2)['estado'] === 'borrador', 'el equipo crea un flujo nuevo en borrador');
ok(str_contains($post($sa, ['accion' => 'flujo_aprobar', 'id' => $f2, 'confirmo' => '1'])['html'], 'al menos un paso'), 'un flujo sin pasos no se aprueba');
$post($sb, ['accion' => 'paso_guardar', 'flujo' => $f2, 'tipo' => 'tarea', 'espera_dias' => '0', 'tarea' => 'Llamar']);
ok(str_contains($post($sa, ['accion' => 'flujo_aprobar', 'id' => $f2, 'confirmo' => '1'])['html'], 'tiene que ser un correo'), 'ni uno que empieza con una tarea');
$post($sb, ['accion' => 'paso_borrar', 'flujo' => $f2, 'id' => (string) $pd->pasos((int) $f2)[0]['id']]);
ok($pd->pasos((int) $f2) === [], 'se puede borrar un paso');

echo "Inscripción\n";
ok(str_contains($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-13', 'cantidad' => '5'])['html'], 'lunes a viernes (sin festivos)'), 'no se inscribe para un domingo');
ok(str_contains($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-25', 'cantidad' => '5'])['html'], 'lunes a viernes (sin festivos)'), 'no se inscribe para un festivo');
ok(str_contains($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-12', 'cantidad' => '5'])['html'], 'lunes a viernes (sin festivos)'), 'ni para un sábado (el plan es de lunes a viernes)');
ok($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-09', 'cantidad' => '5'])['codigo'] === 400, 'no se inscribe en el pasado');
// 20 empresas más para probar el cupo del calentamiento (20 el primer día hábil).
for ($i = 1; $i <= 20; $i++) {
    $pd->crear(['empresa' => "Empresa {$i} S.A.S.", 'nit' => null, 'correo' => "e{$i}@empresas.co", 'contacto' => null, 'cargo' => null, 'telefono' => null, 'ciudad' => 'Envigado',
        'sector' => null, 'origen' => 'camara', 'origen_detalle' => null, 'responsable_id' => 2, 'notas_cifradas' => null, 'creado_por' => 2], '2026-12-10 15:00:00');
}
ok(str_contains($get($sb, ['vista' => 'flujo', 'id' => $fid])['html'], '24 empresas disponibles'), 'el flujo dice cuántas empresas se pueden inscribir');
$r = $post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-11', 'cantidad' => '50']);
ok((bool) preg_match('/t=(T20261211-[a-f0-9]{6})/', (string) $r['redirigir'], $mt), 'inscribe empresas desde el viernes');
$tanda = $mt[1] ?? '';
$items = $pd->tandaDetalle($tanda);
ok(count($items) === 20, 'respeta el cupo del primer día (20)');
ok(count(array_filter($items, static fn($c) => $c['estado'] === 'por_aprobar')) === 20, 'todo queda por aprobar');
$ins = $db->query("SELECT estado, esperando_id FROM inscripciones WHERE tanda = " . $db->quote($tanda))->fetchAll(PDO::FETCH_ASSOC);
ok(count($ins) === 20 && count(array_filter($ins, static fn($x) => $x['estado'] === 'por_aprobar' && $x['esperando_id'] !== null)) === 20, 'cada empresa queda inscrita por aprobar, esperando su primer correo');
$correos = array_column($items, 'correo');
ok(!in_array('suscrito@delta.com', $correos, true) && !in_array('baja@epsilon.com', $correos, true), 'no incluye suscriptores ni bajas');
$horas = array_map(static fn($c) => (new DateTimeImmutable($c['programado_en'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format('H:i'), $items);
ok(min($horas) >= '08:00' && max($horas) < '10:00', 'reparte los correos entre las 8:00 y las 10:00 a. m.');
ok(count(array_unique(array_column($items, 'programado_en'))) === 20, 'cada correo a una hora distinta');
$it = $items[0];
ok($it['asunto'] === 'Reforma laboral: ¿ya revisaron su Reglamento Interno?' && str_starts_with($cif->descifrar($it['texto_cifrado']), 'Buenos días, equipo de Alfa Ingeniería S.A.S.:')
    && $it['tipo'] === 'flujo' && (int) $it['paso_id'] === (int) $p1['id'], 'arma el texto del paso 1 con el nombre de la empresa');
$r = $get($sb, ['vista' => 'tanda', 't' => $tanda]);
ok(str_contains($r['html'], 'info@tegia-legal.com') && str_contains($r['html'], 'info@tegialegal.com') && str_contains($r['html'], 'esperan aprobación') && str_contains($r['html'], 'aprobar el email #1') && str_contains($r['html'], 'Reforma laboral (RIT)'), 'la vista muestra remitente, respuestas, flujo y que se aprueba en el email #1');
ok(str_contains($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-11', 'cantidad' => '5'])['html'], 'ya está completo'), 'el día queda lleno con el cupo');
ok(str_contains($get($sb, ['vista' => 'flujo', 'id' => $fid])['html'], '4 empresas disponibles'), 'las inscritas ya no están disponibles');
ok($post($sb, ['accion' => 'tanda_aprobar', 'tanda' => $tanda, 'confirmo' => '1'])['codigo'] === 403, 'solo la administradora aprueba el envío');
ok($post($sa, ['accion' => 'tanda_aprobar', 'tanda' => $tanda])['codigo'] === 400, 'aprobar el envío exige confirmar');
$r = $get($sa, ['vista' => 'inicio']);
ok(str_contains($r['html'], 'espera aprobación'), 'el inicio avisa que hay un envío por aprobar');
$r = $get($sb, ['vista' => 'crm']);
ok(str_contains($r['html'], 'class="hecho"') && str_contains($r['html'], 'Aprueba cada email') && str_contains($r['html'], '20 empresas esperan que apruebes el email #1'), 'el inicio del CRM marca los pasos hechos y el siguiente');

echo "Nada sale sin aprobación ni con el envío apagado\n";
$reloj['t'] = col('2026-12-11 18:00');
ok($envioAuto->procesar()['enviados'] === 0 && count($salidos) === 0, 'una tanda sin aprobar no sale aunque el envío esté encendido');
[$sa, $sb, $sc] = $sesiones();
$post($sa, ['accion' => 'tanda_aprobar', 'tanda' => $tanda, 'confirmo' => '1']);
ok(count(array_filter($pd->tandaDetalle($tanda), static fn($c) => $c['estado'] === 'programado' && (int) $c['aprobada_por'] === 1)) === 20, 'al aprobar queda programado y se guarda quién aprobó');
ok((int) $db->query("SELECT COUNT(*) FROM inscripciones WHERE estado = 'activa' AND aprobado_por = 1")->fetchColumn() === 20, 'y las inscripciones quedan en curso');
$r = $envioApagado->procesar();
ok($r['activa'] === false && count($salidos) === 0, 'con prospeccion_activa apagada no sale nada aunque haya clave');
ok($envioManual->procesar()['activa'] === false, 'sin clave no hay envío automático');

echo "Envío automático\n";
$reloj['t'] = col('2026-12-11 06:30');
ok($envioAuto->procesar()['enviados'] === 0, 'antes de la hora programada no sale');
$reloj['t'] = col('2026-12-11 07:30');
ok($envioAuto->procesar()['enviados'] === 0, 'antes de las 8:00 no sale prospección');
$reloj['t'] = col('2026-12-11 09:00');
$r = $envioAuto->procesar();
ok($r['enviados'] === ProspeccionEnvio::porPasada(20, $reloj['t']) && $r['enviados'] === 4 && count($salidos) === 4, 'reparte el cupo entre las pasadas que quedan (20 en 6 pasadas: 4)');
$m = $salidos[0];
ok($m['from']['email'] === 'info@tegia-legal.com' && $m['reply_to']['email'] === 'info@tegialegal.com' && $m['personalizations'][0]['to'][0]['email'] === 'gerencia@alfa.com', 'sale de info@tegia-legal.com y las respuestas van a info@tegialegal.com');
ok(str_contains($m['content'][0]['value'], 'Buenos días, equipo de Alfa Ingeniería S.A.S.:') && str_contains($m['content'][0]['value'], "María Camila Ramírez\nAbogada · Tegia Legal Business Services")
    && str_contains($m['content'][0]['value'], 'Tomamos este correo de contacto del registro mercantil público de la Cámara de Comercio.'), 'texto simple con firma y origen del dato');
ok(str_contains($m['content'][1]['value'], 'logo-tegia-legal.png') && str_contains($m['headers']['List-Unsubscribe'], 'mailto:info@tegialegal.com'), 'versión HTML con la firma de Gmail y cabecera de baja');
$c1 = $pd->comunicaciones('gerencia@alfa.com')[0];
ok($c1['estado'] === 'enviado' && $c1['message_id'] === '<' . $m['message_id'] . '@tegia-legal.com>' && $pd->prospectoPorCorreo('gerencia@alfa.com')['estado'] === 'contactado', 'guarda el Message-ID y el prospecto pasa a contactado');
$mime = Smtp::mensaje($m, null, $m['message_id']);
ok(str_contains($mime['datos'], 'Message-ID: <' . $m['message_id'] . '@tegia-legal.com>') && str_contains($mime['datos'], 'List-Unsubscribe:'), 'el SMTP usa ese mismo Message-ID');
$reloj['t'] = col('2026-12-11 09:10'); $envioAuto->procesar();
$reloj['t'] = col('2026-12-11 09:59:30'); $envioAuto->procesar();
ok(count($salidos) === 20 && ProspeccionEnvio::cupo($pd, $reloj['t'])['enviados_hoy'] === 20, 'en varias pasadas salen los 20 del día dentro de la ventana');
ok(ProspeccionEnvio::porPasada(550, col('2026-12-11 08:00')) === 46 && ProspeccionEnvio::porPasada(5, col('2026-12-11 08:00')) === 3 && ProspeccionEnvio::porPasada(900, col('2026-12-11 09:55')) === 60, 'el ritmo por pasada tiene mínimo 3 y máximo 60');

echo "Reglas al enviar\n";
// Un correo extra aprobado para el mismo día: el cupo ya se llenó → pasa al lunes a las 8:00 (el sábado no hay prospección).
$pd->crear(['empresa' => 'Extra S.A.S.', 'nit' => null, 'correo' => 'extra@empresas.co', 'contacto' => null, 'cargo' => null, 'telefono' => null, 'ciudad' => 'Envigado',
    'sector' => null, 'origen' => 'camara', 'origen_detalle' => null, 'responsable_id' => 2, 'notas_cifradas' => null, 'creado_por' => 2], '2026-12-11 15:00:00');
$extra = $pd->registrar(['prospecto_id' => (int) $pd->prospectoPorCorreo('extra@empresas.co')['id'], 'correo' => 'extra@empresas.co', 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1,
    'asunto' => 'A', 'estado' => 'programado', 'tanda' => 'T20261211-aaaaaa', 'programado_en' => col('2026-12-11 09:30')->format('Y-m-d H:i:s'), 'texto_cifrado' => $cif->cifrar('Hola'), 'creado_en' => '2026-12-11 12:00:00']);
$envioAuto->procesar();
ok($pd->comunicacion($extra)['estado'] === 'programado' && $pd->comunicacion($extra)['programado_en'] === col('2026-12-14 08:00')->format('Y-m-d H:i:s'), 'con el cupo lleno pasa al siguiente día hábil a las 8:00');
$reloj['t'] = col('2026-12-12 09:05');
$envioAuto->procesar();
ok($pd->comunicacion($extra)['estado'] === 'programado' && count($salidos) === 20, 'el sábado no sale prospección');
$dom = $pd->registrar(['prospecto_id' => (int) $pd->prospectoPorCorreo('e9@empresas.co')['id'], 'correo' => 'e9@empresas.co', 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1,
    'asunto' => 'A', 'estado' => 'programado', 'tanda' => 'T20261212-bbbbbb', 'programado_en' => col('2026-12-12 14:59')->format('Y-m-d H:i:s'), 'texto_cifrado' => $cif->cifrar('Hola'), 'creado_en' => '2026-12-12 12:00:00']);
$reloj['t'] = col('2026-12-13 10:00');
$envioAuto->procesar();
ok($pd->comunicacion($dom)['estado'] === 'programado' && count($salidos) === 20 && $pd->comunicacion($dom)['programado_en'] === col('2026-12-14 08:00')->format('Y-m-d H:i:s'), 'el domingo no sale nada: pasa al lunes a las 8:00');
$pd->marcar($dom, 'cancelado', '2026-12-13 15:00:00');
$reloj['t'] = col('2026-12-14 08:05');
$envioAuto->procesar();
ok($pd->comunicacion($extra)['estado'] === 'enviado' && count($salidos) === 21 && ProspeccionEnvio::cupo($pd, $reloj['t'])['dia'] === 2 && ProspeccionEnvio::cupo($pd, $reloj['t'])['cupo'] === 30, 'el lunes a las 8 sale: segundo día hábil, cupo de 30');
// Ley 2300: uno comercial por semana sumando la secuencia del sitio.
$db->exec("UPDATE envios SET estado = 'enviado', enviado_en = '" . col('2026-12-12 08:30')->format('Y-m-d H:i:s') . "' WHERE paso = 'oferta'");
$id14 = $pd->registrar(['prospecto_id' => null, 'correo' => 'suscrito@delta.com', 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1, 'asunto' => 'B', 'estado' => 'programado',
    'programado_en' => col('2026-12-12 09:00')->format('Y-m-d H:i:s'), 'texto_cifrado' => $cif->cifrar('Hola'), 'creado_en' => '2026-12-12 12:00:00']);
$reloj['t'] = col('2026-12-14 09:00');
$v = $envioAuto->verificar($pd->comunicacion($id14) + ['estado_prospecto' => 'nuevo', 'contacto_id' => null, 'cliente_id' => null], $reloj['t']);
ok($v['accion'] === 'esperar' && str_contains($v['motivo'], 'últimos 7 días') && $v['cuando'] >= col('2026-12-19 08:30')->format('Y-m-d H:i:s'), 'un comercial de la secuencia cuenta para el tope semanal de la prospección');
$pd->marcar($id14, 'cancelado', '2026-12-12 15:00:00');
$v = $envioAuto->verificar(['correo' => 'x@x.co', 'estado_prospecto' => 'interesado', 'contacto_id' => null, 'cliente_id' => null], $reloj['t']);
ok($v['accion'] === 'cancelar', 'a quien está en conversación no le salen correos automáticos');

echo "Envío manual\n";
$reloj['t'] = col('2026-12-14 08:00');
[$sa, $sb, $sc] = $sesiones();
$r = $post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-14', 'cantidad' => '2']);
preg_match('/t=(T20261214-[a-f0-9]{6})/', (string) $r['redirigir'], $mt);
$t2 = $mt[1] ?? '';
$post($sa, ['accion' => 'tanda_aprobar', 'tanda' => $t2, 'confirmo' => '1']);
$pend = $pd->tandaDetalle($t2);
ok(count($pend) === 2 && min(array_column($pend, 'programado_en')) >= col('2026-12-14 08:15')->format('Y-m-d H:i:s'), 'una tanda para hoy empieza al menos 15 minutos después');
$reloj['t'] = col('2026-12-14 10:00');
[$sa, $sb, $sc] = $sesiones();
ok(str_contains($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2026-12-14', 'cantidad' => '2'])['html'], 'ya no queda horario'), 'después de las 10:00 ya no se programa para hoy');
$reloj['t'] = col('2026-12-14 18:00');
[$sa, $sb, $sc] = $sesiones();
$r = $get($sb, ['vista' => 'tandas']);
ok(str_contains($r['html'], 'Para enviar hoy') && str_contains($r['html'], 'mailto:') && str_contains($r['html'], 'Marcar enviado'), 'con el envío apagado aparece la cola para enviar a mano');
ok(str_contains(html_entity_decode($r['html']), 'registro%20mercantil'), 'el enlace del correo lleva la firma y el origen del dato');
$reloj['t'] = col('2026-12-14 18:30');
[$sa, $sb, $sc] = $sesiones();
$r = $post($sb, ['accion' => 'comunicacion_enviada', 'id' => (string) $pend[0]['id']]);
ok(str_contains((string) $r['redirigir'], 'ok=enviado') && $pd->comunicacion((int) $pend[0]['id'])['estado'] === 'enviado' && (int) $pd->comunicacion((int) $pend[0]['id'])['usuario_id'] === 2, 'lo marca como enviado y guarda quién');
$reloj['t'] = col('2026-12-14 19:30');
[$sa, $sb, $sc] = $sesiones();
$r = $post($sb, ['accion' => 'comunicacion_enviada', 'id' => (string) $pend[1]['id']]);
ok($r['codigo'] === 409 && str_contains($r['html'], 'Ley 2300') && $pd->comunicacion((int) $pend[1]['id'])['estado'] === 'programado', 'no deja marcar como enviado fuera del horario legal');
$post($sb, ['accion' => 'comunicacion_cancelar', 'id' => (string) $pend[1]['id']]);
ok($pd->comunicacion((int) $pend[1]['id'])['estado'] === 'cancelado', 'se puede cancelar un correo de la cola');

echo "Respuestas y seguimiento\n";
$alfa = $pd->prospectoPorCorreo('gerencia@alfa.com');
$r = $post($sb, ['accion' => 'prospecto_registro', 'id' => (string) $alfa['id'], 'tipo' => 'respuesta', 'fecha' => '2026-12-14', 'texto' => 'Hola, sí nos interesa revisar el reglamento. RESPUESTA CONFIDENCIAL',
    'message_id' => '<abc123@mail.alfa.com>', 'clasificacion' => 'interesado', 'seguimiento' => '2026-12-15']);
$alfa = $pd->prospecto((int) $alfa['id']);
ok(str_contains((string) $r['redirigir'], 'ok=registro') && $alfa['estado'] === 'interesado' && $alfa['proximo_seguimiento'] === '2026-12-15', 'registra la respuesta, pasa a interesado y queda con fecha de seguimiento');
ok(!str_contains(implode(' ', $db->query("SELECT COALESCE(texto_cifrado,'') FROM comunicaciones")->fetchAll(PDO::FETCH_COLUMN)), 'CONFIDENCIAL'), 'el texto de la respuesta se guarda cifrado');
$r = $get($sb, ['vista' => 'prospecto', 'id' => (string) $alfa['id']]);
ok(str_contains($r['html'], 'RESPUESTA CONFIDENCIAL') && str_contains($r['html'], '&lt;abc123@mail.alfa.com&gt;') && str_contains($r['html'], 'Suscribir con esta respuesta'), 'la ficha muestra la respuesta, su Message-ID y la opción de suscribir');
$reloj['t'] = col('2026-12-16 09:00');
[$sa, $sb, $sc] = $sesiones();
$r = $get($sb, ['vista' => 'inicio']);
ok(str_contains($r['html'], 'Alfa Ingeniería S.A.S.') && str_contains($r['html'], 'class="vencido"'), 'el inicio muestra el seguimiento vencido');
ok(str_contains($get($sb, ['vista' => 'crm'])['html'], 'Para atender hoy') && str_contains($get($sb, ['vista' => 'crm'])['html'], 'Alfa Ingeniería S.A.S.'), 'el inicio del CRM lista lo que hay que atender');
$fa = $flujos->avanzar();
$ia = $db->query("SELECT estado, motivo_fin FROM inscripciones WHERE prospecto_id = " . (int) $alfa['id'])->fetch(PDO::FETCH_ASSOC);
ok($ia['estado'] === 'terminada' && $ia['motivo_fin'] === 'respondio' && $fa['terminadas'] >= 1, 'al responder, su flujo se detiene solo');
$hf = $get($sb, ['vista' => 'flujo', 'id' => (string) $fid])['html'];
ok(str_contains($hf, 'Calendario: qué sale y cuándo') && str_contains($hf, '?vista=tanda&amp;t=T20261211-') && str_contains($hf, 'Grupo 1'), 'el flujo muestra el calendario de sus grupos');
ok(str_contains($hf, 'Interesados: seguimiento') && preg_match('/Alfa Ingeniería S\.A\.S\.<\/a>.*?value="interesado" selected/s', $hf) === 1, 'y la lista de interesados con su etapa');
ok(str_contains($hf, '?vista=aprobaciones&amp;flujo=' . $fid), 'con el atajo para pedir a la IA un correo de seguimiento');
$r = $post($sb, ['accion' => 'prospecto_estado', 'id' => (string) $alfa['id'], 'estado' => 'reunion', 'seguimiento' => '2026-12-18', 'volver' => 'flujo:' . $fid]);
$alfa = $pd->prospecto((int) $alfa['id']);
ok($r['redirigir'] === '?vista=flujo&id=' . $fid . '&ok=seguimiento' && $alfa['estado'] === 'reunion' && $alfa['proximo_seguimiento'] === '2026-12-18', 'desde el flujo se cambia la etapa y la fecha de seguimiento');
ok(str_contains($get($sb, ['vista' => 'flujo', 'id' => (string) $fid])['html'], '1 interesada'), 'el calendario cuenta las interesadas de cada grupo');

echo "Suscripción directa con evidencia\n";
$beta = $pd->prospectoPorCorreo('contacto@beta.co');
ok($post($sb, ['accion' => 'prospecto_registro', 'id' => (string) $beta['id'], 'tipo' => 'respuesta', 'clasificacion' => 'contenidos'])['codigo'] === 400, 'sin el texto de la respuesta no suscribe');
ok($post($sb, ['accion' => 'prospecto_registro', 'id' => (string) $beta['id'], 'tipo' => 'llamada', 'texto' => 'dijo que sí', 'clasificacion' => 'contenidos'])['codigo'] === 400, 'una llamada no sirve como evidencia para suscribir');
$r = $post($sb, ['accion' => 'prospecto_registro', 'id' => (string) $beta['id'], 'tipo' => 'respuesta', 'fecha' => '2026-12-15', 'texto' => 'Sí, por favor envíennos sus contenidos.',
    'message_id' => '<xyz@beta.co>', 'clasificacion' => 'contenidos']);
ok(str_contains((string) $r['redirigir'], 'ok=suscrito'), 'queda suscrito');
$beta = $pd->prospecto((int) $beta['id']);
$aut = $db->query("SELECT a.* FROM autorizaciones a JOIN contactos c ON c.id = a.contacto_id WHERE c.correo = 'contacto@beta.co'")->fetch(PDO::FETCH_ASSOC);
ok($aut !== false && $aut['tipo'] === 'correos' && $aut['consulta_id'] === null && $aut['canal'] === 'respuesta-prospeccion' && $aut['confirmada_en'] !== null && $aut['revocada_en'] === null, 'crea la autorización de correos confirmada, sin consulta del sitio');
ok(str_contains($aut['texto'], '<xyz@beta.co>') && str_contains($aut['texto'], hash('sha256', 'Sí, por favor envíennos sus contenidos.')) && str_contains($aut['texto'], 'Sofía Díaz')
    && $aut['texto_sha256'] === hash('sha256', $aut['texto']) && $aut['otorgada_en'] === col('2026-12-15 12:00')->format('Y-m-d H:i:s'), 'la evidencia guarda Message-ID, huella de la respuesta, fecha y quién la registró');
ok(!str_contains($aut['texto'], 'envíennos'), 'el texto de la respuesta no queda en claro en la autorización');
ok((int) $beta['contacto_id'] === (int) $aut['contacto_id'] && $suscritos->getArrayCopy() === [(int) $aut['contacto_id']] && $beta['estado'] === 'respondio', 'enlaza el suscriptor y programa la secuencia');
$r = $post($sb, ['accion' => 'prospecto_suscribir', 'id' => (string) $alfa['id'], 'comunicacion' => (string) $pd->comunicaciones('gerencia@alfa.com')[0]['id']]);
ok($r['codigo'] === 400, 'suscribir con una respuesta ya registrada exige confirmar');
$resp = array_values(array_filter($pd->comunicaciones('gerencia@alfa.com'), static fn($c) => $c['tipo'] === 'respuesta'))[0];
$r = $post($sb, ['accion' => 'prospecto_suscribir', 'id' => (string) $alfa['id'], 'comunicacion' => (string) $resp['id'], 'confirmo' => '1']);
ok(str_contains((string) $r['redirigir'], 'ok=suscrito') && count($suscritos) === 2, 'también se puede suscribir con una respuesta ya registrada');
$r = $get($sb, ['vista' => 'bases']);
ok(str_contains($r['html'], 'contacto@beta.co') && str_contains($r['html'], 'desde prospección') && str_contains($r['html'], 'suscrito@delta.com'), 'la base de suscriptores incluye a los que vienen de prospección');

echo "No contactar, rebote y cliente\n";
$r = $post($sb, ['accion' => 'prospecto_estado', 'id' => (string) $beta['id'], 'estado' => 'no_contactar', 'seguimiento' => '2026-12-20']);
$beta = $pd->prospecto((int) $beta['id']);
ok($beta['estado'] === 'no_contactar' && $beta['proximo_seguimiento'] === null, 'no contactar quita el seguimiento');
ok($db->query("SELECT revocada_en FROM autorizaciones WHERE id = " . (int) $aut['id'])->fetchColumn() !== null, 'y si estaba suscrito, revoca también su autorización');
$e3 = $pd->prospectoPorCorreo('e3@empresas.co');
$post($sb, ['accion' => 'prospecto_rebote', 'id' => (string) $e3['id']]);
ok($pd->prospecto((int) $e3['id'])['estado'] === 'rebotado', 'el rebote deja el correo como inválido');
$r = $post($sb, ['accion' => 'prospecto_cliente', 'id' => (string) $alfa['id']]);
ok((bool) preg_match('/vista=cliente&id=(\d+)/', (string) $r['redirigir'], $mc), 'convertir en cliente lleva a la ficha del cliente');
$cli = (new CentroDatos($db))->cliente((int) ($mc[1] ?? 0), ['id' => 1, 'rol' => 'admin', 'permisos' => '']);
ok($cli !== null && $cli['nombre'] === 'Alfa Ingeniería S.A.S.' && $cif->descifrar($cli['documento_cifrado']) === '900111222' && $cli['correo'] === 'gerencia@alfa.com', 'el cliente queda con empresa, NIT cifrado y correo');
ok($pd->prospecto((int) $alfa['id'])['estado'] === 'cliente' && (int) $pd->prospecto((int) $alfa['id'])['cliente_id'] === (int) $mc[1], 'el prospecto queda como cliente y enlazado');

echo "Calentamiento\n";
$k = ProspeccionEnvio::cupo($pd, col('2026-12-18 10:00'));
ok($k['dia'] === 6 && $k['cupo'] === 150, 'cuenta días hábiles: el viernes 18 es el día 6 (150 al día)');
ok(ProspeccionEnvio::diaCalentamiento(col('2026-12-11 09:00')->format('Y-m-d H:i:s'), col('2026-12-29 09:00')) === 12
    && ProspeccionEnvio::CUPOS[min(12, count(ProspeccionEnvio::CUPOS)) - 1] === 900 && ProspeccionEnvio::CUPOS[10] === 700,
    'salta sábados, domingos y festivos; el día 11 son 700 y desde el día 12 se queda en 900');
for ($i = 0; $i < 20; $i++) {
    $pd->registrar(['correo' => "r{$i}@x.co", 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1, 'estado' => 'enviado', 'ocurrido_en' => col('2026-12-17 10:00')->format('Y-m-d H:i:s'), 'creado_en' => '2026-12-17']);
}
$pd->registrar(['correo' => 'r0@x.co', 'direccion' => 'recibido', 'tipo' => 'rebote', 'estado' => 'registrado', 'ocurrido_en' => col('2026-12-17 11:00')->format('Y-m-d H:i:s'), 'creado_en' => '2026-12-17']);
$k = ProspeccionEnvio::cupo($pd, col('2026-12-18 10:00'));
ok($k['cupo'] === 0 && str_contains($k['alerta'], 'pausa'), 'con más del 5 % de rebotes se pausa');
for ($i = 20; $i < 50; $i++) {
    $pd->registrar(['correo' => "r{$i}@x.co", 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1, 'estado' => 'enviado', 'ocurrido_en' => col('2026-12-17 09:00')->format('Y-m-d H:i:s'), 'creado_en' => '2026-12-17']);
}
$k = ProspeccionEnvio::cupo($pd, col('2026-12-18 10:00'));
ok($k['cupo'] === 50 && str_contains($k['alerta'], 'repite el volumen'), 'entre 3 % y 5 % de rebotes repite el volumen del día anterior (50) en lugar de subir');

echo "Motor de los flujos\n";
$e1 = $pd->prospectoPorCorreo('e1@empresas.co');
$insE1 = static fn() => $db->query('SELECT * FROM inscripciones WHERE prospecto_id = ' . (int) $e1['id'])->fetch(PDO::FETCH_ASSOC);
$enviado1 = $db->query('SELECT ocurrido_en FROM comunicaciones WHERE paso_id = ' . (int) $p1['id'] . ' AND prospecto_id = ' . (int) $e1['id'])->fetchColumn();
ok($insE1()['paso_orden'] == 2 && $insE1()['esperando_id'] === null && $insE1()['proximo_en'] === utc($enviado1)->modify('+7 days')->format('Y-m-d H:i:s'), 'enviado el primer correo, el paso 2 queda para 7 días después');
$reloj['t'] = col('2026-12-18 07:00');
ok($flujos->avanzar()['programados'] === 0, 'antes de los 7 días no se programa el seguimiento');
ok($db->query('SELECT motivo_fin FROM inscripciones WHERE prospecto_id = ' . (int) $beta['id'])->fetchColumn() === 'suscrito', 'quien se suscribió sale del flujo');
ok($db->query('SELECT motivo_fin FROM inscripciones WHERE prospecto_id = ' . (int) $e3['id'])->fetchColumn() === 'rebote', 'quien rebotó sale del flujo');
$reloj['t'] = col('2026-12-18 18:00');
$fa = $flujos->avanzar();
$c2 = $pd->comunicacion((int) $insE1()['esperando_id']);
ok($fa['programados'] >= 5 && $c2 !== null && $c2['estado'] === 'programado' && $c2['asunto'] === 'Seguimiento: Reglamento Interno de Empresa 1 S.A.S.' && (int) $c2['paso_id'] === (int) $pasos[1]['id'],
    'a los 7 días deja programado el seguimiento 1 (ya aprobado con el envío), con el nombre de la empresa');
ok($c2['programado_en'] === col('2026-12-21 08:00')->format('Y-m-d H:i:s'), 'fuera de la ventana lo deja para el siguiente día hábil a las 8:00 (salta el fin de semana)');
ok($flujos->avanzar()['programados'] === 0, 'no lo duplica en la siguiente pasada');
ok(!in_array('gerencia@alfa.com', $db->query("SELECT correo FROM comunicaciones WHERE paso_id = " . (int) $pasos[1]['id'])->fetchAll(PDO::FETCH_COLUMN), true), 'a quien respondió no le llega el seguimiento');
$c2v = $c2 + ['estado_prospecto' => 'contactado', 'contacto_id' => null, 'cliente_id' => null];
ok($envioAuto->verificar($c2v, col('2026-12-21 09:00'))['accion'] === 'enviar' && $envioAuto->verificar($c2v, col('2026-12-19 09:00'))['accion'] === 'esperar'
    && $envioAuto->verificar($c2v, col('2026-12-21 11:00'))['accion'] === 'esperar', 'al enviar se aplican las mismas reglas (lunes en la ventana sí; sábado o a las 11:00 no)');
// Pausa: los correos del flujo esperan
[$sa, $sb, $sc] = $sesiones();
$post($sb, ['accion' => 'flujo_pausar', 'id' => $fid]);
ok($pd->flujo((int) $fid)['estado'] === 'pausado' && !in_array((int) $c2['id'], array_map('intval', array_column($pd->porEnviar('2027-01-01 00:00:00'), 'id')), true), 'con el flujo en pausa sus correos no salen');
$post($sa, ['accion' => 'flujo_aprobar', 'id' => $fid, 'confirmo' => '1']);
ok(in_array((int) $c2['id'], array_map('intval', array_column($pd->porEnviar('2027-01-01 00:00:00'), 'id')), true), 'al aprobarlo de nuevo siguen');
// Seguimiento 1 enviado → seguimiento 2 → tarea → fin
$pd->marcar((int) $c2['id'], 'enviado', col('2026-12-19 09:00')->format('Y-m-d H:i:s'));
$flujos->avanzar();
ok($insE1()['paso_orden'] == 3 && $insE1()['proximo_en'] === col('2026-12-26 09:00')->format('Y-m-d H:i:s'), 'enviado el seguimiento 1, el 2 queda para 7 días después');
$reloj['t'] = col('2026-12-26 09:10');
$flujos->avanzar();
$c3 = $pd->comunicacion((int) $insE1()['esperando_id']);
ok($c3['asunto'] === 'Último mensaje sobre el Reglamento Interno de Empresa 1 S.A.S.', 'programa el seguimiento 2');
$pd->marcar((int) $c3['id'], 'enviado', col('2026-12-26 09:20')->format('Y-m-d H:i:s'));
$flujos->avanzar();
ok($insE1()['paso_orden'] == 4 && $insE1()['proximo_en'] === col('2026-12-29 09:20')->format('Y-m-d H:i:s'), 'la tarea de cierre queda para 3 días después');
$reloj['t'] = col('2026-12-29 10:00');
$fa = $flujos->avanzar();
$e1 = $pd->prospecto((int) $e1['id']);
ok($fa['tareas'] >= 1 && $e1['proximo_seguimiento'] === '2026-12-29' && $insE1()['estado'] === 'terminada' && $insE1()['motivo_fin'] === 'completo', 'la tarea pone a la empresa en "para atender hoy" y el flujo termina');
ok((int) $db->query("SELECT COUNT(*) FROM comunicaciones WHERE tipo = 'tarea' AND prospecto_id = " . (int) $e1['id'])->fetchColumn() === 1, 'la tarea queda en el historial de la empresa');
// Editar un correo solo reinicia la aprobación de ese correo: el flujo sigue activo, pero nadie recibe ese correo hasta aprobarlo de nuevo
[$sa, $sb, $sc] = $sesiones();
$post($sb, ['accion' => 'paso_guardar', 'flujo' => $fid, 'id' => (string) $pasos[3]['id'], 'tipo' => 'tarea', 'espera_dias' => '4', 'tarea' => 'Revisar y cerrar']);
$p3 = $pd->paso((int) $pasos[2]['id']);
$post($sb, ['accion' => 'paso_guardar', 'flujo' => $fid, 'id' => (string) $p3['id'], 'tipo' => 'correo', 'espera_dias' => (string) $p3['espera_dias'], 'asunto' => $p3['asunto'], 'cuerpo' => $p3['cuerpo'] . "\n\nVersión 2."]);
$e2 = $pd->prospectoPorCorreo('e2@empresas.co');
$antes = $db->query('SELECT paso_orden, esperando_id FROM inscripciones WHERE prospecto_id = ' . (int) $e2['id'])->fetch(PDO::FETCH_ASSOC);
$pd->marcar((int) $antes['esperando_id'], 'enviado', col('2026-12-19 09:30')->format('Y-m-d H:i:s'));
$flujos->avanzar();
$flujos->avanzar();
ok($pd->flujo((int) $fid)['estado'] === 'aprobado' && $pd->paso((int) $p3['id'])['aprobado_en'] === null && (int) $db->query('SELECT paso_orden FROM inscripciones WHERE prospecto_id = ' . (int) $e2['id'])->fetchColumn() === 3
    && $db->query('SELECT esperando_id FROM inscripciones WHERE prospecto_id = ' . (int) $e2['id'])->fetchColumn() === null, 'al editar el correo 3, el flujo sigue activo pero nadie recibe ese correo hasta aprobarlo de nuevo');
$post($sa, ['accion' => 'flujo_aprobar', 'id' => $fid, 'confirmo' => '1']);
// Detener a mano desde la ficha
$e4 = $pd->prospectoPorCorreo('e4@empresas.co');
$i4 = $db->query('SELECT * FROM inscripciones WHERE prospecto_id = ' . (int) $e4['id'])->fetch(PDO::FETCH_ASSOC);
$r = $get($sb, ['vista' => 'prospecto', 'id' => (string) $e4['id']]);
ok(str_contains($r['html'], 'Reforma laboral (RIT)') && str_contains($r['html'], 'inscripcion_detener'), 'la ficha muestra el flujo en curso y el botón para detenerlo');
$post($sb, ['accion' => 'inscripcion_detener', 'id' => (string) $i4['id']]);
$i4 = $pd->inscripcion((int) $i4['id']);
ok($i4['estado'] === 'detenida' && $i4['motivo_fin'] === 'manual' && (int) $db->query("SELECT COUNT(*) FROM comunicaciones WHERE inscripcion_id = " . (int) $i4['id'] . " AND estado IN ('programado', 'por_aprobar')")->fetchColumn() === 0, 'detenerlo cancela lo que tenía pendiente');
ok($post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'prospecto' => (string) $e4['id'], 'fecha' => '2026-12-30', 'cantidad' => '1'])['codigo'] === 400, 'no se vuelve a inscribir en el mismo flujo');
// Inscribir una sola empresa desde su ficha, y cancelar ese envío
$pd->crear(['empresa' => 'Nueve S.A.S.', 'nit' => null, 'correo' => 'nueve@empresas.co', 'contacto' => null, 'cargo' => null, 'telefono' => null, 'ciudad' => 'Envigado',
    'sector' => null, 'origen' => 'camara', 'origen_detalle' => null, 'responsable_id' => 2, 'notas_cifradas' => null, 'creado_por' => 2], '2026-12-29 15:00:00');
$e9 = $pd->prospectoPorCorreo('nueve@empresas.co');
ok(str_contains($get($sb, ['vista' => 'prospecto', 'id' => (string) $e9['id']])['html'], 'Inscribir en un flujo'), 'la ficha ofrece inscribirla');
$r = $post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'prospecto' => (string) $e9['id'], 'fecha' => '2026-12-30', 'cantidad' => '1']);
preg_match('/t=(T20261230-[a-f0-9]{6})/', (string) $r['redirigir'], $mt);
ok(count($pd->tandaDetalle($mt[1] ?? '')) === 1, 'inscribe solo esa empresa, también por aprobar');
$post($sb, ['accion' => 'tanda_cancelar', 'tanda' => $mt[1] ?? '']);
ok($db->query('SELECT motivo_fin FROM inscripciones WHERE prospecto_id = ' . (int) $e9['id'])->fetchColumn() === 'cancelada', 'cancelar el envío detiene la inscripción');
// Programar un envío semanal: 3 semanas desde el lunes 4 de enero; el 11 es festivo (Reyes) y pasa al martes 12.
$disp = $pd->contarInscribibles((int) $fid);
$r = $post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2027-01-04', 'cantidad' => '1', 'repetir' => '3']);
$sem = $db->query("SELECT DISTINCT tanda FROM comunicaciones WHERE tanda LIKE 'T202701%' ORDER BY tanda")->fetchAll(PDO::FETCH_COLUMN);
ok($disp >= 3 ? (str_contains($r['html'], 'Quedaron programados 3 envíos') && count($sem) === 3) : count($sem) === min($disp, 3), 'repetir cada semana crea un envío por semana');
ok($disp < 3 || (str_starts_with((string) ($sem[1] ?? ''), 'T20270112') && str_starts_with((string) ($sem[2] ?? ''), 'T20270118')), 'la semana que cae en festivo pasa al siguiente día hábil');
ok((int) $db->query("SELECT COUNT(*) FROM comunicaciones WHERE tanda LIKE 'T202701%' AND estado <> 'por_aprobar'")->fetchColumn() === 0, 'cada envío semanal queda por aprobar');
// Calentamiento: un envío por día hábil seguido desde la fecha elegida, con el cupo de cada día.
for ($i = 1; $i <= 3; $i++) {
    $pd->crear(['empresa' => "Cal {$i} S.A.S.", 'nit' => null, 'correo' => "cal{$i}@empresas.co", 'contacto' => null, 'cargo' => null, 'telefono' => null, 'ciudad' => 'Envigado',
        'sector' => null, 'origen' => 'camara', 'origen_detalle' => null, 'responsable_id' => 2, 'notas_cifradas' => null, 'creado_por' => 2], '2026-12-29 15:00:00');
}
ok(str_contains($get($sb, ['vista' => 'flujo', 'id' => $fid])['html'], 'value="toda" checked'), 'el formulario ofrece programar toda la base con el plan de calentamiento');
$r = $post($sb, ['accion' => 'flujo_inscribir', 'flujo' => $fid, 'fecha' => '2027-01-15', 'cantidad' => '1', 'repetir' => 'calentamiento']);
$cal = $db->query("SELECT tanda, COUNT(*) n FROM comunicaciones WHERE tanda LIKE 'T2027011%' GROUP BY tanda ORDER BY tanda")->fetchAll(PDO::FETCH_ASSOC);
$t15 = array_values(array_filter($cal, static fn($x) => str_starts_with((string) $x['tanda'], 'T20270115')));
ok(count($t15) === 1 && (int) $t15[0]['n'] === 3 && str_contains($r['html'], 'uno por día hábil') && str_contains($r['html'], '18/01/2027: Nadie para inscribir') && !str_contains($r['html'], '16/01/2027'),
    'el calentamiento toma el cupo completo del día (no la cantidad escrita)');
$r = $get($sb, ['vista' => 'calendario', 'mes' => '2026-12']);
ok(str_contains($r['html'], 'Diciembre de 2026') && str_contains($r['html'], 'Festivo: sin envíos') && str_contains($r['html'], '20 enviados') && str_contains($r['html'], 'de la secuencia'), 'el calendario muestra festivos, enviados y la secuencia del sitio');
ok(str_contains($get($sb, ['vista' => 'calendario', 'mes' => 'basura'])['html'], 'Diciembre de 2026'), 'un mes inválido muestra el actual');

echo "Historial por correo\n";
$r = $get($sb, ['vista' => 'historial', 'correo' => 'Suscrito@Delta.com']);
ok(str_contains($r['html'], 'Secuencia: Bienvenida') && str_contains($r['html'], 'Secuencia: Oferta') && str_contains($r['html'], 'formulario del sitio'), 'muestra lo que recibió del sitio');
$r = $get($sb, ['vista' => 'historial', 'correo' => 'gerencia@alfa.com']);
ok(str_contains($r['html'], 'Correo: flujo «Reforma laboral (RIT)», paso 1 · Enviado') && str_contains($r['html'], 'Respuesta por correo') && str_contains($r['html'], 'respondió a la prospección'), 'y lo del CRM, respuestas y la suscripción');

echo "Analíticas y diseño\n";
$r = $get($sb, ['vista' => 'analiticas']);
ok($r['codigo'] === 200 && str_contains($r['html'], 'Por flujo') && str_contains($r['html'], 'Respondieron después de cada email') && str_contains($r['html'], '>FL-') && str_contains($r['html'], 'Reforma laboral (RIT)') && !str_contains($r['html'], 'por semana'), 'analíticas del CRM por ID de flujo, no por semana');
ok(str_contains($r['html'], 'Cámara de Comercio Aburrá Sur, noviembre 2026') && !str_contains($r['html'], 'Formularios del sitio'), 'por base, y sin la pestaña del sitio para quien no ve consultas');
ok(!str_contains($get($sb, ['vista' => 'analiticas', 'de' => 'sitio'])['html'], 'Consultas por mes'), 'quien no ve consultas no ve las analíticas del sitio');
$r = $get($sc, ['vista' => 'analiticas']);
ok($r['codigo'] === 200 && str_contains($r['html'], 'Consultas por mes') && !str_contains($r['html'], 'de=crm'), 'quien ve consultas ve las de los formularios');
$r = $get($sa, ['vista' => 'analiticas', 'de' => 'sitio']);
ok(str_contains($r['html'], 'de=crm') && str_contains($r['html'], 'Secuencia de correos a suscriptores'), 'la administradora ve las dos');
$paginas = [];
foreach ([['vista' => 'crm'], ['vista' => 'flujo', 'id' => $fid], ['vista' => 'flujos'], ['vista' => 'tandas'], ['vista' => 'prospectos'], ['vista' => 'analiticas'], ['vista' => 'calendario'], ['vista' => 'bases']] as $q) {
    $paginas[] = $get($sa, $q)['html'];
}
ok(count(array_filter($paginas, static fn($h) => str_contains($h, 'src="logo.svg"') && str_contains($h, 'class="ayuda"') && preg_match('/\sstyle=/', $h) === 0)) === count($paginas), 'todas las páginas llevan el logo, la ayuda ⓘ y ningún estilo en línea (CSP)');
ok(str_contains($paginas[1], 'aria-current="page"><svg class="icono" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><circle'), 'en un flujo el menú marca CRM como activo');
$s0 = [];
ok(str_contains($panel->atender([], [], $s0, '9.9.9.9', 'GET')['html'], 'class="acceso-logo"'), 'la página de ingreso lleva el logo');
ok(str_contains($get($sb, ['vista' => 'historial', 'correo' => 'no es correo'])['html'], 'correo válido'), 'pide un correo válido');

echo "Botón, vista previa y baja en los correos\n";
$txt = "[[Vista previa: Un RIT viejo puede costarte una indemnización.]]\n\nHola, Ana:\n\nTexto del correo.\n\n[[Quiero actualizar el RIT|https://wa.me/573046830354?text=Hola%2C%20RIT]]\n\nSaludos,";
$m = ProspeccionEnvio::mensaje($cfg, 'a@b.co', 'Asunto', $txt, 'camara', 'idx');
ok(str_contains($m['content'][0]['value'], "Quiero actualizar el RIT: https://wa.me/573046830354?text=Hola%2C%20RIT") && !str_contains($m['content'][0]['value'], 'Vista previa') && !str_contains($m['content'][0]['value'], '[['),
    'en texto simple el botón va como "texto: enlace" y la vista previa no aparece');
ok(str_contains($m['content'][1]['value'], 'href="https://wa.me/573046830354?text=Hola%2C%20RIT"') && str_contains($m['content'][1]['value'], 'background:#2a5c44') && str_contains($m['content'][1]['value'], 'display:none;max-height:0') && str_contains($m['content'][1]['value'], 'Un RIT viejo puede costarte'),
    'en HTML el botón es un enlace verde y la vista previa va oculta al inicio');
$malo = ProspeccionEnvio::bloques("[[Clic aquí|https://evil.example/x]]");
ok($malo[1][0]['url'] === '' && str_contains($malo[1][0]['texto'], 'evil.example'), 'solo se vuelven botón los enlaces a wa.me o a tegialegal.com');
ok(str_contains($m['content'][0]['value'], 'responde «No más correos»') && str_contains($m['content'][1]['value'], 'No más correos'), 'todo correo de prospección dice cómo pedir no más correos');
ok(!str_contains(ProspeccionEnvio::mailto($cfg, 'a@b.co', 'A', $txt, 'camara'), '%5B%5B'), 'el enlace para enviar a mano tampoco lleva las marcas');

echo "Nombre en el saludo\n";
ok(ProspeccionEnvio::nombreSaludo('JUAN CARLOS PEREZ DE LA OSSA') === 'Juan Carlos Perez de la Ossa' && ProspeccionEnvio::nombreSaludo('  maría   GÓMEZ ') === 'María Gómez', 'el representante legal va con mayúscula inicial');
ok(ProspeccionEnvio::nombreSaludo('') === 'equipo' && ProspeccionEnvio::nombreSaludo('INVERSIONES ABC S.A.S.') === 'equipo' && ProspeccionEnvio::nombreSaludo('CONSTRUCTORA XYZ SAS') === 'equipo'
    && ProspeccionEnvio::nombreSaludo('PEREZ, JUAN') === 'equipo' && ProspeccionEnvio::nombreSaludo('JUAN') === 'equipo' && ProspeccionEnvio::nombreSaludo('GRUPO EMPRESARIAL DEL SUR') === 'equipo'
    && ProspeccionEnvio::nombreSaludo('C.C. 123456') === 'equipo', 'si no parece el nombre de una persona, saluda a «equipo»');
ok(ProspeccionEnvio::renderizar('Hola, {{contacto}}:', ['contacto' => 'ANA SASTRE LOPEZ']) === 'Hola, Ana Sastre Lopez:', 'no confunde apellidos con siglas de empresa');
$reloj['t'] = $reloj['t']->modify('+2 minutes');
[$sa, $sb, $sc] = $sesiones();
$ht = $get($sb, ['vista' => 'tanda', 't' => $tanda])['html'];
ok(str_contains($ht, '<th scope="col">Saludo</th>') && str_contains($ht, '<td>Buenos días, equipo de Alfa Ingeniería S.A.S.:</td>'), 'el envío muestra el saludo de cada correo antes de aprobar');

echo "Bitácora\n";
$acc = $db->query('SELECT accion FROM registro_panel')->fetchAll(PDO::FETCH_COLUMN);
foreach (['importar_prospectos', 'inscribir_flujo', 'aprobar_tanda', 'aprobar_flujo', 'cambio_flujo', 'pausar_flujo', 'detener_inscripcion', 'respuesta_prospecto', 'suscribir_prospecto', 'prospecto_cliente', 'envio_manual', 'ver_historial'] as $a) {
    ok(in_array($a, $acc, true), "registra {$a}");
}
ok(str_contains($get($sa, ['vista' => 'actividad'])['html'], 'Aprobó un envío del CRM') && str_contains($get($sa, ['vista' => 'actividad'])['html'], 'Aprobó un flujo del CRM'), 'la actividad lo muestra con nombre');

echo "\nDatos por completar en un correo del flujo\n";
ok(ProspeccionEnvio::pendientes('Reciben [DESCUENTO] sobre [VALOR]. Agéndate aquí: (link de calendario) [[Vista previa: x]] [[Ir|https://wa.me/1]] [Muestra 1/6] {{contacto}}')
    === ['[DESCUENTO]', '[VALOR]', '(link de calendario)'], 'detecta [VALOR], [DESCUENTO] y (link de …), pero no los botones, la vista previa ni las variables');
ok(ProspeccionEnvio::pendientes('Hola, {{contacto}}: sin nada pendiente.') === [], 'un texto completo no tiene pendientes');
ok(count(ProspeccionEnvio::pendientes("Hola, {{nombre}}:")) === 1 && str_starts_with(ProspeccionEnvio::pendientes("Hola, {{nombre}}:")[0], '{{nombre}}'), 'una variable que no existe ({{nombre}}) cuenta como dato por completar');
ok(count(ProspeccionEnvio::pendientes("[[Vista previa: El jueves se acaba.\nHola, {{contacto}}: hasta el {{fecha_limite}}.")) === 1, 'una marca [[ sin cerrar cuenta como dato por completar; {{fecha_limite}} sí es válida');
$ff = (string) $reloj['t']->format('Y-m-d H:i:s');
$fp = $pd->crearFlujo('Prueba de pendientes', null, 1, $ff);
$pd->guardarPaso($fp, null, ['tipo' => 'correo', 'espera_dias' => 0, 'asunto' => 'Uno', 'cuerpo' => 'Hola, {{contacto}}:', 'tarea' => null], $ff);
$p2 = $pd->guardarPaso($fp, null, ['tipo' => 'correo', 'espera_dias' => 7, 'asunto' => 'Oferta con [DESCUENTO]', 'cuerpo' => 'Vale [VALOR].', 'tarea' => null], $ff);
$pd->aprobarFlujo($fp, 1, $ff);
$db->prepare("INSERT INTO prospectos (empresa, correo, contacto, creado_en, actualizado_en) VALUES ('Pendientes S.A.S.', 'pendientes@empresas.co', 'Ana Pérez', ?, ?)")->execute([$ff, $ff]);
$ppid = (int) $db->lastInsertId();
$iid = $pd->inscribir($fp, $ppid, 'T-pend', 1, $ff);
$db->prepare("UPDATE inscripciones SET estado = 'activa' WHERE id = ?")->execute([$iid]);
$pd->moverInscripcion($iid, 2, null, utc('2026-01-01 00:00')->format('Y-m-d H:i:s'), $ff);
$cuenta = static fn(): int => (int) $db->query("SELECT COUNT(*) FROM comunicaciones WHERE paso_id = {$p2}")->fetchColumn();
$flujos->avanzar();
ok($cuenta() === 0 && (int) $pd->inscripcion($iid)['paso_orden'] === 2, 'un correo con [VALOR] sin completar no se programa: la empresa espera en ese paso');
ok(str_contains($get($sa, ['vista' => 'flujo', 'id' => (string) $fp])['html'], 'Falta completar: [DESCUENTO], [VALOR]') && str_contains($get($sa, ['vista' => 'crm'])['html'], 'datos por completar'),
    'la página del flujo y el resumen del CRM avisan qué falta completar');
$pd->guardarPaso($fp, $p2, ['tipo' => 'correo', 'espera_dias' => 7, 'asunto' => 'Oferta con 20 % hasta el {{fecha_limite}}', 'cuerpo' => 'Vale $1.000.000 hasta el {{fecha_limite}}.', 'tarea' => null], $ff);
$flujos->avanzar();
ok($cuenta() === 0, 'al editarlo el flujo vuelve a borrador y no avanza hasta aprobarlo de nuevo');
$pd->aprobarFlujo($fp, 1, $ff);
$flujos->avanzar();
ok($cuenta() === 1, 'completado y aprobado de nuevo, el correo se programa');
$cp = $db->query("SELECT * FROM comunicaciones WHERE paso_id = {$p2}")->fetch(PDO::FETCH_ASSOC);
ok(!str_contains($cp['asunto'] . $envioAuto->texto($cp), '{{fecha_limite}}') && preg_match('/hasta el (lunes|martes|miércoles|jueves|viernes) \d{1,2} de [a-z]+/u', $cp['asunto']) === 1
    && str_contains($envioAuto->texto($cp), mb_substr($cp['asunto'], 26)), 'la fecha límite se escribe con día y mes, igual en el asunto y en el texto');
$u0 = utc('2026-12-21 13:30');   // lunes 21/12, 8:30 a. m.
ok(ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($u0, $u0->modify('+21 days'))) === 'jueves 21 de enero'
    && ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($u0, $u0->modify('+28 days'))) === 'jueves 21 de enero', 'quien empieza el 21/12 tiene la oferta hasta el jueves 21 de enero, en el correo 4 y en el 5');
$u1 = utc('2026-12-23 13:30');   // miércoles: el día 31 cae en sábado
ok(ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($u1, $u1->modify('+28 days'))) === 'lunes 25 de enero', 'si el cierre cae en fin de semana pasa al siguiente día hábil');
ok(ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($u0, $u0->modify('+30 days'))) === 'lunes 25 de enero', 'si el correo se retrasó, la fecha se corre: nunca quedan menos de 3 días');
ok(ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite(utc('2027-01-05 13:30'), utc('2027-02-02 13:30'))) === 'viernes 5 de febrero', 'quien empieza el último día del calentamiento (5/1) cierra el viernes 5 de febrero');
$pp = [['tipo' => 'correo', 'espera_dias' => 0, 'asunto' => 'a', 'cuerpo' => 'x'], ['tipo' => 'correo', 'espera_dias' => 7, 'asunto' => 'b', 'cuerpo' => 'hasta el {{fecha_limite}}'],
    ['tipo' => 'correo', 'espera_dias' => 7, 'asunto' => 'c', 'cuerpo' => 'termina el {{fecha_limite}}'], ['tipo' => 'correo', 'espera_dias' => 7, 'asunto' => 'd', 'cuerpo' => 'sin fecha']];
ok(Flujos::diasHastaElUltimoConFecha($pp, 2) === 7 && Flujos::diasHastaElUltimoConFecha($pp, 3) === 0, 'el correo que anuncia la fecha cuenta los días hasta el último que la repite');
$g4 = utc('2026-12-28 14:00'); $c4 = utc('2027-01-19 14:00'); $c5 = utc('2027-01-26 14:00');
ok(ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($g4, $c4, 7)) === ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($g4, $c5)), 'el #4 y el #5 dicen la misma fecha aunque un festivo corra el calendario');
ok(ProspeccionEnvio::renderizar('Hasta el {{fecha_limite}}', []) === 'Hasta el {{fecha_limite}}' && str_contains($get($sa, ['vista' => 'flujo', 'id' => (string) $fp])['html'], 'Vale $1.000.000 hasta el '),
    'sin fecha no se inventa una; la página del flujo muestra un ejemplo');

echo "\nDía propuesto para programar\n";
$diaPropuesto = static function (string $hora) use (&$sa, &$sb, &$sc, $reloj, $sesiones, $get, $fp): string {
    $reloj['t'] = col($hora);
    [$sa, $sb, $sc] = $sesiones();
    preg_match('/name="fecha" type="date" min="[^"]*" value="([^"]*)"/', $get($sa, ['vista' => 'flujo', 'id' => (string) $fp])['html'], $m);
    return $m[1] ?? '';
};
ok($diaPropuesto('2027-01-08 11:00') === '2027-01-12', 'si hoy ya pasó la ventana, propone el siguiente día hábil (salta el fin de semana y el festivo del 11/1)');
ok($diaPropuesto('2027-01-12 03:08') === '2027-01-12', 'de madrugada propone el mismo día (todavía queda la ventana de 8 a 10)');
ok($diaPropuesto('2027-01-12 09:50') === '2027-01-13', 'a las 9:50 ya no alcanza: propone el día siguiente');

echo "\nPermiso de aprobar (como la administradora, sin dar accesos)\n";
$secD = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('ana@tegialegal.com', 'Ana Ruiz', ?, ?, '2026-12-09', 'equipo', 'todos_clientes,facturacion,consultas,prospeccion,aprobar')")
    ->execute([password_hash('clave de ana 2026', PASSWORD_DEFAULT), $cif->cifrar($secD)]);
$reloj['t'] = col('2027-01-13 06:00');   // miércoles
[$sa, $sb, $sc] = $sesiones();
$sd = $entrar('ana@tegialegal.com', 'clave de ana 2026', $secD);
ok(str_contains(Permisos::LISTA['aprobar'], 'No puede dar accesos'), 'el permiso explica que no da accesos');
$fx = $pd->crearFlujo('Flujo de Ana', null, 1, '2027-01-13 11:00:00');
$pd->guardarPaso($fx, null, ['tipo' => 'correo', 'espera_dias' => 0, 'asunto' => 'Hola', 'cuerpo' => 'Hola, {{contacto}}:', 'tarea' => null], '2027-01-13 11:00:00');
$h = $get($sd, ['vista' => 'flujo', 'id' => (string) $fx])['html'];
ok(str_contains($h, 'value="paso_aprobar"') && str_contains($get($sd, ['vista' => 'crm'])['html'], 'Revisar y aprobar'), 'con el permiso ve el botón y el aviso para aprobar el flujo');
$r = $post($sd, ['accion' => 'flujo_aprobar', 'id' => (string) $fx, 'confirmo' => '1']);
ok(str_contains((string) $r['redirigir'], 'ok=aprobado') && $pd->flujo($fx)['estado'] === 'aprobado', 'y lo aprueba');
$r = $post($sd, ['accion' => 'flujo_inscribir', 'flujo' => (string) $fx, 'fecha' => '2027-01-13', 'cantidad' => '3']);
preg_match('/t=(T[0-9]{8}-[a-f0-9]{6})/', (string) ($r['redirigir'] ?? ''), $mt);
$tx = $mt[1] ?? '';
ok($tx !== '' && str_contains($get($sd, ['vista' => 'tanda', 't' => $tx])['html'], 'Ir a aprobar el email #1') && str_contains($get($sd, ['vista' => 'flujo', 'id' => (string) $fx])['html'], '3 empresas nuevas'), 'programa un envío y ve el botón para aprobarlo en el email #1');
$post($sd, ['accion' => 'tanda_aprobar', 'tanda' => $tx, 'confirmo' => '1']);
ok((int) $db->query("SELECT COUNT(*) FROM comunicaciones WHERE tanda = " . $db->quote($tx) . " AND estado = 'programado'")->fetchColumn() > 0, 'y lo aprueba');
ok($get($sd, ['vista' => 'actividad'])['codigo'] === 200, 've la actividad');
ok($get($sd, ['vista' => 'equipo'])['codigo'] === 403 && !str_contains($get($sd, ['vista' => 'inicio'])['html'], '?vista=equipo'), 'no ve la página del equipo ni el enlace');
ok($post($sd, ['accion' => 'equipo_invitar', 'nombre' => 'Tercero', 'correo' => 'tercero@ejemplo.com', 'permisos' => ['aprobar']])['codigo'] === 403
    && (int) $db->query("SELECT COUNT(*) FROM usuarios_panel WHERE correo = 'tercero@ejemplo.com'")->fetchColumn() === 0, 'no puede invitar a nadie');
$idAna = (int) $db->query("SELECT id FROM usuarios_panel WHERE correo = 'ana@tegialegal.com'")->fetchColumn();
$idSofia = (int) $db->query("SELECT id FROM usuarios_panel WHERE correo = 'sofia@tegialegal.com'")->fetchColumn();
ok($post($sd, ['accion' => 'equipo_guardar', 'id' => (string) $idSofia, 'nombre' => 'Sofía Díaz', 'permisos' => ['aprobar'], 'activo' => '1'])['codigo'] === 403
    && !str_contains((string) $db->query("SELECT permisos FROM usuarios_panel WHERE id = {$idSofia}")->fetchColumn(), 'aprobar'), 'no puede dar ni cambiar permisos a otros');
ok($post($sd, ['accion' => 'equipo_reinvitar', 'id' => (string) $idAna])['codigo'] === 403, 'ni reenviar invitaciones');
ok($post($sd, ['accion' => 'llave_crear', 'nombre' => 'Agente externo'])['codigo'] === 403, 'ni crear llaves para agentes');
ok($post($sb, ['accion' => 'flujo_aprobar', 'id' => (string) $fx, 'confirmo' => '1'])['codigo'] === 403, 'sin el permiso de aprobar, el equipo sigue sin poder aprobar');

echo "\nCRM 2.0: cada correo se aprueba por separado y toda la base se programa por grupos\n";
$reloj['t'] = col('2027-01-13 06:05');   // otro código TOTP: el anterior ya se usó
[$sa, $sb, $sc] = $sesiones();
$fz = $pd->crearFlujo('Warm-up de prueba', null, 1, '2027-01-13 11:00:00');
foreach ([[0, 'Uno {{empresa}}'], [7, 'Dos'], [7, 'Tres']] as [$espera, $asunto]) {
    $pd->guardarPaso($fz, null, ['tipo' => 'correo', 'espera_dias' => $espera, 'asunto' => $asunto, 'cuerpo' => 'Hola, {{contacto}}: ' . $asunto, 'tarea' => null], '2027-01-13 11:00:00');
}
$pz = array_values($pd->pasos($fz));
for ($i = 1; $i <= 12; $i++) {
    $pd->crear(['empresa' => "Lote {$i} S.A.S.", 'nit' => null, 'correo' => "z{$i}@lote.co", 'contacto' => 'Ana Pérez', 'cargo' => null, 'telefono' => null, 'ciudad' => 'Envigado',
        'sector' => null, 'origen' => 'camara', 'origen_detalle' => 'Con nombre (prueba)', 'responsable_id' => 2, 'notas_cifradas' => null, 'creado_por' => 2], '2027-01-13 11:00:00');
}
$db->exec("UPDATE prospectos SET lote = 'L-prueba-con-nombre' WHERE correo LIKE 'z%@lote.co'");
$h = $get($sa, ['vista' => 'flujo', 'id' => (string) $fz])['html'];
ok(str_contains($h, 'FL-' . str_pad((string) $fz, 3, '0', STR_PAD_LEFT)) && str_contains($h, 'Email #1') && str_contains($h, 'Email #3') && substr_count($h, 'value="paso_aprobar"') === 3,
    'el flujo nuevo muestra su ID y los 3 correos, cada uno con su botón de aprobar');
ok(str_contains($h, 'value="L-prueba-con-nombre"') && str_contains($h, '12 sin programar'), 'el formulario ofrece la base con las empresas sin programar');
$r = $post($sb, ['accion' => 'flujo_inscribir', 'flujo' => (string) $fz, 'lote' => 'L-prueba-con-nombre', 'fecha' => '2027-01-14', 'repetir' => 'toda']);
ok(str_contains((string) ($r['redirigir'] ?? ''), 'ok=programado') && str_contains((string) $r['redirigir'], 'e=12') && $pd->flujo($fz)['estado'] === 'borrador',
    'el equipo programa toda la base aunque el flujo esté en borrador');
$com = $db->query("SELECT c.estado, c.programado_en FROM comunicaciones c JOIN inscripciones i ON i.id = c.inscripcion_id WHERE i.flujo_id = {$fz}")->fetchAll(PDO::FETCH_ASSOC);
ok(count($com) === 12 && count(array_filter($com, static fn($c) => $c['estado'] === 'por_aprobar')) === 12, 'los 12 correos #1 quedan por aprobar');
$h = $get($sb, ['vista' => 'flujo', 'id' => (string) $fz])['html'];
ok(str_contains($h, 'Grupo 1') && str_contains($h, '12 empresas') && str_contains($h, '<span class="prev">≈</span>') && str_contains($h, 'Falta aprobar'), 'el calendario muestra el grupo, las fechas previstas del #2 y #3 y que falta aprobar');
$h = $get($sb, ['vista' => 'tandas'])['html'];
ok(str_contains($h, 'Próximos envíos') && str_contains($h, '<b>Email #1</b>') && str_contains($h, '<b>Email #2</b>') && str_contains($h, 'FL-' . str_pad((string) $fz, 3, '0', STR_PAD_LEFT)) && str_contains($h, 'Grupo 1')
    && str_contains($h, 'Jueves 14 de enero'), 'Envíos muestra la agenda por fecha con flujo, número de email y grupo');
ok(strpos($h, 'Jueves 14 de enero') < strpos($h, 'Jueves 21 de enero'), 'en orden de fecha: primero el #1 y una semana después el #2');
$reloj['t'] = col('2027-01-14 10:00');
ok($envioAuto->procesar()['enviados'] === 0, 'sin aprobar el email #1 no sale nada');
[$sa, $sb, $sc] = $sesiones();
ok($post($sb, ['accion' => 'paso_aprobar', 'flujo' => (string) $fz, 'id' => (string) $pz[0]['id'], 'confirmo' => '1'])['codigo'] === 403, 'el equipo sin permiso no aprueba correos');
ok($post($sa, ['accion' => 'paso_aprobar', 'flujo' => (string) $fz, 'id' => (string) $pz[0]['id']])['codigo'] === 400, 'aprobar un correo exige confirmar');
$r = $post($sa, ['accion' => 'paso_aprobar', 'flujo' => (string) $fz, 'id' => (string) $pz[0]['id'], 'confirmo' => '1']);
ok(str_contains((string) $r['redirigir'], 'ok=correo1') && $pd->paso((int) $pz[0]['id'])['aprobado_en'] !== null && $pd->paso((int) $pz[1]['id'])['aprobado_en'] === null && $pd->flujo($fz)['estado'] === 'aprobado',
    'la administradora aprueba el email #1: solo ese queda aprobado');
ok((int) $db->query("SELECT COUNT(*) FROM comunicaciones c JOIN inscripciones i ON i.id = c.inscripcion_id WHERE i.flujo_id = {$fz} AND c.estado = 'programado'")->fetchColumn() === 12
    && (int) $db->query("SELECT COUNT(*) FROM inscripciones WHERE flujo_id = {$fz} AND estado = 'activa'")->fetchColumn() === 12, 'sus 12 correos quedan programados y las empresas en curso');
$envioAuto->procesar();
$reloj['t'] = col('2027-01-14 10:55');
$envioAuto->procesar();
$db->exec("UPDATE comunicaciones SET estado = 'enviado', ocurrido_en = '" . col('2027-01-14 09:30')->format('Y-m-d H:i:s') . "' WHERE paso_id = " . (int) $pz[0]['id'] . " AND estado = 'programado'");
$flujos->avanzar();
$reloj['t'] = col('2027-01-22 09:00');
$flujos->avanzar();
$seg = fn(int $orden): int => (int) $db->query("SELECT COUNT(*) FROM comunicaciones WHERE paso_id = " . (int) $pz[$orden - 1]['id'] . " AND estado IN ('programado', 'por_aprobar')")->fetchColumn();
ok($seg(2) === 0, 'una semana después, el email #2 no se arma mientras no esté aprobado');
[$sa, $sb, $sc] = $sesiones();
$post($sa, ['accion' => 'paso_aprobar', 'flujo' => (string) $fz, 'id' => (string) $pz[1]['id'], 'confirmo' => '1']);
$flujos->avanzar();
ok($seg(2) === 12, 'al aprobar el email #2 se programa para todo el grupo');
$post($sb, ['accion' => 'paso_guardar', 'flujo' => (string) $fz, 'id' => (string) $pz[1]['id'], 'tipo' => 'correo', 'espera_dias' => '7', 'asunto' => 'Dos (cambiado)', 'cuerpo' => 'Hola, {{contacto}}: otro texto']);
ok($pd->paso((int) $pz[1]['id'])['aprobado_en'] === null && $pd->paso((int) $pz[0]['id'])['aprobado_en'] !== null && $seg(2) === 0 && $pd->flujo($fz)['estado'] === 'aprobado',
    'si se edita el email #2, solo ese vuelve a esperar aprobación y sus correos sin salir se retiran');
$post($sa, ['accion' => 'paso_aprobar', 'flujo' => (string) $fz, 'id' => (string) $pz[1]['id'], 'confirmo' => '1']);
$flujos->avanzar();
$t2 = $db->query("SELECT asunto FROM comunicaciones WHERE paso_id = " . (int) $pz[1]['id'] . " AND estado = 'programado' LIMIT 1")->fetchColumn();
ok($seg(2) === 12 && $t2 === 'Dos (cambiado)', 'aprobado otra vez, sale con el texto nuevo');
$h = $get($sa, ['vista' => 'flujo', 'id' => (string) $fz])['html'];
ok(str_contains($h, '✓ 12 enviados') && str_contains($h, '12 programados') && str_contains($h, '✓ Aprobado por María Camila'), 'el calendario y los correos muestran lo enviado, lo programado y quién aprobó');
$h = $get($sa, ['vista' => 'analiticas'])['html'];
ok(str_contains($h, 'Warm-up de prueba') && str_contains($h, 'Email #1'), 'las analíticas muestran el flujo por su ID y cada email');

echo "El email #1 va primero\n";
$reloj['t'] = col('2027-01-22 09:00');
$k = ProspeccionEnvio::cupo($pd, $reloj['t']);
$libre = $k['cupo'] - $k['enviados_hoy'];
$sueltos = [];
for ($i = 0; $i < $libre; $i++) {
    $sueltos[] = $pd->registrar(['correo' => "primero{$i}@x.co", 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1, 'estado' => 'programado',
        'programado_en' => col('2027-01-22 09:50')->format('Y-m-d H:i:s'), 'creado_en' => '2027-01-21']);
}
$antes = $seg(2);
$envioAuto->procesar();
ok($libre > 0 && $seg(2) === $antes, 'si los #1 de hoy necesitan todo el cupo, los seguimientos esperan aunque ya les toque');
$db->exec("UPDATE comunicaciones SET programado_en = '" . col('2027-01-22 08:30')->format('Y-m-d H:i:s') . "' WHERE id = " . (int) $sueltos[0]);
$cola = $pd->porEnviar(col('2027-01-22 09:00')->format('Y-m-d H:i:s'), 5);
ok((int) $cola[0]['id'] === (int) $sueltos[0] && ProspeccionEnvio::esPrimero($cola[0]) && !ProspeccionEnvio::esPrimero($cola[1]), 'en la cola, el #1 va antes que los seguimientos que llevan más tiempo esperando');
$db->exec("UPDATE comunicaciones SET estado = 'cancelado' WHERE id IN (" . implode(',', array_map('intval', $sueltos)) . ")");
$envioAuto->procesar();
ok($seg(2) < $antes, 'sin #1 pendientes, los seguimientos usan el cupo');
$pp = [['tipo' => 'correo', 'espera_dias' => 0], ['tipo' => 'correo', 'espera_dias' => 7]];
$sim = Flujos::simular([['g' => 'A', 'orden' => 1, 'n' => 10, 'dia' => '2027-02-01'], ['g' => 'B', 'orden' => 1, 'n' => 10, 'dia' => '2027-02-08']], $pp, '2027-02-01', fn(string $d): int => 10);
ok($sim['A'][1] === ['2027-02-01', '2027-02-01'] && $sim['A'][2] === ['2027-02-09', '2027-02-09'] && $sim['B'][2] === ['2027-02-15', '2027-02-15'],
    'la simulación pone primero el #1 del grupo nuevo y corre un día el #2 del grupo anterior');
$sim = Flujos::simular([['g' => 'A', 'orden' => 1, 'n' => 10, 'dia' => '2027-02-01']], $pp, '2027-02-01', fn(string $d): int => 6);
ok($sim['A'][1] === ['2027-02-01', '2027-02-02'] && $sim['A'][2] === ['2027-02-08', '2027-02-09'], 'si el cupo no alcanza, el grupo sale en varios días y cada empresa recibe el #2 una semana después del #1');
$tarde = $pd->registrar(['correo' => 'ultimo-minuto@x.co', 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1, 'estado' => 'programado',
    'programado_en' => col('2027-01-25 09:57')->format('Y-m-d H:i:s'), 'creado_en' => '2027-01-24']);
$reloj['t'] = col('2027-01-25 09:40');
$envioAuto->procesar();
$antes = $db->query('SELECT estado FROM comunicaciones WHERE id = ' . (int) $tarde)->fetchColumn();
$reloj['t'] = col('2027-01-25 09:50');
$envioAuto->procesar();
ok($antes === 'programado' && $db->query('SELECT estado FROM comunicaciones WHERE id = ' . (int) $tarde)->fetchColumn() === 'enviado',
    'un correo programado para los últimos minutos de la ventana sale en la última pasada y no se pasa al día siguiente');
echo "Copias y resumen para el equipo\n";
$envioCopia = new ProspeccionEnvio($pd, $cif, $cfgAuto + ['prospeccion_copias' => ['equipo@tegialegal.com', 'otra@tegialegal.com']], $transporte, $reloj_f);
foreach ([1, 2] as $i) {
    $pd->registrar(['correo' => "copia{$i}@x.co", 'direccion' => 'enviado', 'tipo' => 'primer_contacto', 'comercial' => 1, 'estado' => 'programado', 'asunto' => 'Hola',
        'programado_en' => col('2027-01-26 08:55')->format('Y-m-d H:i:s'), 'creado_en' => '2027-01-25']);
}
$n0 = count($salidos);
$reloj['t'] = col('2027-01-26 09:00');
$envioCopia->procesar();
$nuevos = array_slice($salidos->getArrayCopy(), $n0);
ok(count($nuevos) === 2 && array_column($nuevos[0]['personalizations'][0]['bcc'] ?? [], 'email') === ['equipo@tegialegal.com', 'otra@tegialegal.com'] && !isset($nuevos[1]['personalizations'][0]['bcc']),
    'el primer correo de cada email del día lleva copia oculta al equipo; los demás no');
$bd = new BandejaDatos($db);
$res = [];
$enviarRes = function (array $a, string $s, string $t, string $h) use (&$res): bool { $res[] = [$a, $s, $t, $h]; return true; };
$cfgRes = $cfgAuto + ['prospeccion_copias' => ['equipo@tegialegal.com']];
$antesCierre = ProspeccionEnvio::resumenDiario($pd, $bd, $cfgRes, col('2027-01-26 09:30'), $enviarRes);
$hecho = ProspeccionEnvio::resumenDiario($pd, $bd, $cfgRes, col('2027-01-26 10:10'), $enviarRes);
$otraVez = ProspeccionEnvio::resumenDiario($pd, $bd, $cfgRes, col('2027-01-26 11:00'), $enviarRes);
ok(!$antesCierre && $hecho && !$otraVez && count($res) === 1 && $res[0][0] === ['equipo@tegialegal.com'], 'el resumen sale una sola vez al día, cuando cierra la ventana');
ok(str_contains($res[0][1], 'hoy salieron') && str_contains($res[0][2], 'Correos enviados hoy') && !str_contains($res[0][2] . $res[0][3], 'x.co'), 'el resumen trae cifras y ningún correo de las empresas');
ProspeccionEnvio::fijarVentana('09:00', '12:00');
$hor = ProspeccionEnvio::horario();
ProspeccionEnvio::fijarVentana('08:00', '10:00');
ok($hor === '9:00 a. m. a 12:00 m.' && ProspeccionEnvio::horario() === '8:00 a 10:00 a. m.', 'el horario se escribe bien con la ventana de 9:00 a 12:00');

echo "\n" . ($total - $fallas) . " de {$total} pruebas pasaron.\n";
exit($fallas ? 1 : 0);
