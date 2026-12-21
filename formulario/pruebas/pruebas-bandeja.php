<?php
declare(strict_types=1);

// Pruebas de Aprobaciones (bandeja de los agentes de IA) y de la conexión /agentes/: php formulario/pruebas/pruebas-bandeja.php
// SQLite en memoria y transporte simulado: no se envía nada real.

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

spl_autoload_register(static function (string $c): void {
    $f = __DIR__ . '/../app/src/' . substr($c, strlen(__NAMESPACE__) + 1) . '.php';
    if (str_starts_with($c, __NAMESPACE__ . '\\') && is_file($f)) require $f;
});
require __DIR__ . '/esquema-prueba.php';

$fallas = 0; $total = 0;
function ok(bool $c, string $n): void { global $fallas, $total; $total++; if (!$c) { $fallas++; echo "  FALLA  {$n}\n"; } else { echo "  ok     {$n}\n"; } }
function col(string $local): DateTimeImmutable { return (new DateTimeImmutable($local, new DateTimeZone('America/Bogota')))->setTimezone(new DateTimeZone('UTC')); }

$db = bd();
$cif = new Cifrado(Cifrado::nuevaClave());
$reloj = new \ArrayObject(['t' => col('2026-12-15 10:00')]);
$reloj_f = static fn() => $reloj['t'];
$cfg = ['remitente' => 'info@tegialegal.com', 'remitente_envio' => 'info@tegialegal.com', 'remitente_nombre' => 'Tegia Legal', 'responder_a' => 'info@tegialegal.com',
    'url_politica' => 'https://www.tegialegal.com/politica-de-tratamiento-de-datos', 'telefono' => '+57 304 683 0354', 'secreto_ip' => str_repeat('s', 64),
    'url_panel' => 'https://www.tegialegal.com/panel/', 'panel_correo' => 'mariaramirez@tegialegal.com', 'panel_nombre' => 'María Camila Ramírez',
    'whatsapp' => 'https://wa.me/573046830354', 'url_confirmar' => 'https://www.tegialegal.com/confirmar', 'aviso_para' => 'info@tegialegal.com'];
$enviados = new \ArrayObject();
$correo = new Correo($cfg, static function (string $u, array $c, string $b) use ($enviados): array { $enviados[] = $b; return [202, '']; });
$pd = new ProspeccionDatos($db);
$panel = new Panel(new PanelDatos($db), $cif, $cfg, $reloj_f, new CentroDatos($db), $correo, $pd, new ProspeccionEnvio($pd, $cif, $cfg, null, $reloj_f), null);
$bd = new BandejaDatos($db);
$api = new AgentesApi($bd, new PanelDatos($db), $reloj_f);

$secA = Totp::nuevoSecreto();
(new PanelDatos($db))->crearUsuario('mariaramirez@tegialegal.com', 'María Camila Ramírez', password_hash('clave de la cuenta madre', PASSWORD_DEFAULT), $cif->cifrar($secA), '2026-12-09 00:00:00');
$secB = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('sofia@tegialegal.com', 'Sofía Díaz', ?, ?, '2026-12-09', 'equipo', 'prospeccion')")
    ->execute([password_hash('clave de sofia 2026', PASSWORD_DEFAULT), $cif->cifrar($secB)]);
$secC = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('juan@tegialegal.com', 'Juan Ruiz', ?, ?, '2026-12-09', 'equipo', 'consultas')")
    ->execute([password_hash('clave de juan 2026!', PASSWORD_DEFAULT), $cif->cifrar($secC)]);
$secD = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('ana@tegialegal.com', 'Ana Ruiz', ?, ?, '2026-12-09', 'equipo', 'prospeccion,aprobar')")
    ->execute([password_hash('clave de ana 2026', PASSWORD_DEFAULT), $cif->cifrar($secD)]);
$entrar = static function (string $c, string $k, string $sec) use ($panel, $reloj): array {
    $s = [];
    $panel->atender([], [], $s, '9.9.9.9', 'GET');
    $panel->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => $c, 'clave' => $k, 'codigo' => Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp()))], $s, '9.9.9.9', 'POST');
    return $s;
};
$post = static fn(array &$s, array $d): array => $panel->atender([], $d + ['csrf' => $s['csrf']], $s, '9.9.9.9', 'POST');
$get = static fn(array &$s, array $q): array => $panel->atender($q, [], $s, '9.9.9.9', 'GET');
$sa = $entrar('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secA);
$sb = $entrar('sofia@tegialegal.com', 'clave de sofia 2026', $secB);
$sc = $entrar('juan@tegialegal.com', 'clave de juan 2026!', $secC);
$sd = $entrar('ana@tegialegal.com', 'clave de ana 2026', $secD);

// Datos de contexto: un flujo con un paso, una empresa y una consulta del sitio con relato cifrado (no debe salir por la API).
$fid = $pd->crearFlujo('Reforma laboral (RIT)', 'Empresas de Antioquia', 1, '2026-12-10 00:00:00');
$pd->guardarPaso($fid, null, ['tipo' => 'correo', 'espera_dias' => 0, 'asunto' => 'RIT de {{empresa}}', 'cuerpo' => 'Hola {{empresa}}', 'tarea' => null], '2026-12-10 00:00:00');
$pd->aprobarFlujo($fid, 1, '2026-12-10 00:00:00');
$db->exec("INSERT INTO prospectos (empresa, correo, estado, creado_en, actualizado_en) VALUES ('Alfa S.A.S.', 'gerencia@alfa.com', 'interesado', '2026-12-10', '2026-12-10')");
$db->exec("INSERT INTO contactos (correo, nombre, telefono, creado_en, actualizado_en) VALUES ('ana@correo.com', 'Ana Secreta', '300', '2026-12-14', '2026-12-14')");
$db->prepare("INSERT INTO consultas (contacto_id, area, relato_cifrado, estado, origen, creada_en) VALUES (1, 'laboral', ?, 'nueva', 'sitio', '2026-12-15 14:00:00')")->execute([$cif->cifrar('mi despido secreto')]);

echo "Menú y permisos\n";
$h = $get($sa, ['vista' => 'aprobaciones'])['html'];
ok(str_contains($h, '<h1>Aprobaciones</h1>') && str_contains($h, '?vista=aprobaciones" aria-current="page"'), 'la administradora ve Aprobaciones en el menú');
ok(str_contains($h, 'Crear una llave') && str_contains($h, 'Pedir a la IA'), 'la administradora ve las llaves y "Pedir a la IA"');
$hb = $get($sb, ['vista' => 'aprobaciones'])['html'];
ok(str_contains($hb, '<h1>Aprobaciones</h1>') && !str_contains($hb, 'Crear una llave'), 'quien tiene el CRM ve la bandeja pero no las llaves');
ok($get($sc, ['vista' => 'aprobaciones'])['codigo'] === 403 && !str_contains($get($sc, [])['html'], 'vista=aprobaciones'), 'sin permiso del CRM no la ve ni aparece en su menú');
ok(preg_match('/\sstyle=/', $h) === 0, 'sin estilos en línea (CSP)');

echo "Llaves de los agentes\n";
ok($post($sb, ['accion' => 'llave_crear', 'nombre' => 'x'])['codigo'] === 403, 'solo la administradora crea llaves');
$r = $post($sa, ['accion' => 'llave_crear', 'nombre' => 'Agentes de Claude']);
ok($r['codigo'] === 200 && preg_match('/<code id="llave-agente">(tga_[a-f0-9]{48})<\/code>/', $r['html'], $m) === 1, 'crea la llave y la muestra una vez');
$llave = $m[1] ?? '';
ok($db->query('SELECT llave_sha256 FROM agentes_llaves')->fetchColumn() === hash('sha256', $llave) && !str_contains((string) json_encode($db->query('SELECT * FROM agentes_llaves')->fetchAll()), $llave), 'en la base solo queda la huella SHA-256');
ok(!str_contains($get($sa, ['vista' => 'aprobaciones'])['html'], $llave), 'la lista no vuelve a mostrar la llave');

echo "Conexión de los agentes (/agentes/)\n";
ok($api->atender('GET', ['accion' => 'contexto'], '', '', 'ipX')['codigo'] === 401, 'sin llave: 401');
ok($api->atender('GET', ['accion' => 'contexto'], '', 'tga_falsa', 'ipX')['codigo'] === 401, 'llave falsa: 401');
for ($i = 0; $i < 9; $i++) { $api->atender('GET', ['accion' => 'contexto'], '', 'tga_falsa', 'ipX'); }
ok($api->atender('GET', ['accion' => 'contexto'], '', $llave, 'ipX')['codigo'] === 429, 'tras 10 intentos fallidos la IP queda bloqueada 15 minutos');
$c = $api->atender('GET', ['accion' => 'contexto'], '', $llave, 'ipY');
ok($c['codigo'] === 200 && $c['json']['hoy'] === '2026-12-15', 'con la llave entrega el contexto');
$jc = json_encode($c['json'], JSON_UNESCAPED_UNICODE);
ok(str_contains($jc, 'Reforma laboral (RIT)') && $c['json']['cifras']['crm_etapas']['interesado'] === 1 && $c['json']['cifras']['consultas_sitio_24h'] === 1, 'incluye flujos y cifras agregadas');
ok(!str_contains($jc, 'gerencia@alfa.com') && !str_contains($jc, 'Alfa S.A.S.') && !str_contains($jc, 'Ana Secreta') && !str_contains($jc, 'ana@correo.com') && !str_contains($jc, 'despido'),
    'no entrega empresas, correos, nombres ni relatos (secreto profesional)');
ok($db->query('SELECT ultimo_uso FROM agentes_llaves')->fetchColumn() !== null, 'registra el último uso de la llave');
ok($api->atender('POST', ['accion' => 'enviar'], '{}', $llave, 'ipY')['codigo'] === 404, 'no existe ninguna acción para enviar o aprobar');
$borr = static fn(array $d): array => $api->atender('POST', ['accion' => 'borrador'], (string) json_encode($d), $llave, 'ipY');
$malo = $borr(['tipo' => 'correo', 'canal' => 'correo', 'titulo' => 'x', 'cuerpo' => 'y', 'agente' => 'contenido']);
ok($malo['codigo'] === 422 && in_array('asunto', $malo['json']['campos'], true), 'un correo sin asunto se rechaza');
ok($borr(['tipo' => 'spam', 'canal' => 'correo', 'titulo' => 'x', 'cuerpo' => 'y', 'agente' => 'a'])['codigo'] === 422, 'tipo desconocido se rechaza');
ok($api->atender('POST', ['accion' => 'borrador'], 'no es json', $llave, 'ipY')['codigo'] === 400, 'JSON inválido: 400');
$r1 = $borr(['tipo' => 'correo', 'canal' => 'correo', 'titulo' => 'Seguimiento a interesados del RIT', 'asunto' => 'Una llamada de 20 minutos, {{empresa}}',
    'cuerpo' => "Buenos días, equipo de {{empresa}}:\n\nGracias por su interés.", 'nota' => 'Hay 1 empresa interesada.', 'agente' => 'contenido', 'flujo_id' => $fid, 'fecha_sugerida' => '2026-12-16']);
ok($r1['codigo'] === 201 && $r1['json']['estado'] === 'pendiente', 'crea un borrador de correo pendiente');
$id1 = (int) $r1['json']['id'];
$r2 = $borr(['tipo' => 'publicacion', 'canal' => 'instagram', 'titulo' => 'Post: jornada laboral', 'cuerpo' => "La jornada máxima bajó.\n#ReformaLaboral", 'agente' => 'contenido']);
$id2 = (int) $r2['json']['id'];
$r3 = $borr(['tipo' => 'informe', 'canal' => 'panel', 'titulo' => 'Revisión diaria', 'cuerpo' => 'Todo en orden.', 'agente' => 'revisor']);
$id3 = (int) $r3['json']['id'];
ok($r2['codigo'] === 201 && $r3['codigo'] === 201, 'crea publicaciones e informes');
ok(in_array('agente_borrador', $db->query('SELECT accion FROM registro_panel')->fetchAll(\PDO::FETCH_COLUMN), true), 'queda en la bitácora');

echo "Bandeja\n";
$h = $get($sa, ['vista' => 'aprobaciones'])['html'];
ok(str_contains($h, 'Seguimiento a interesados del RIT') && str_contains($h, 'Post: jornada laboral') && str_contains($h, 'Para el 16/12/2026'), 'la bandeja lista los borradores');
ok(str_contains($h, 'class="contador"') && str_contains($h, '>3</em>'), 'el menú muestra cuántos hay por revisar');
ok(str_contains($get($sa, [])['html'], '3 borradores de los agentes esperan'), 'el inicio avisa');
$d = $get($sa, ['vista' => 'aprobacion', 'id' => (string) $id1])['html'];
ok(str_contains($d, 'Una llamada de 20 minutos, Ejemplo S.A.S.') && str_contains($d, 'Hay 1 empresa interesada.') && str_contains($d, 'Agregar como último paso de «Reforma laboral (RIT)»'), 'el detalle muestra la vista previa, el porqué y el destino');
ok(!str_contains($get($sb, ['vista' => 'aprobacion', 'id' => (string) $id1])['html'], 'name="accion" value="bandeja_aprobar"'), 'quien no es administradora no ve el botón de aprobar');
ok($post($sb, ['accion' => 'bandeja_aprobar', 'id' => (string) $id1, 'confirmo' => '1', 'cuerpo' => 'x', 'asunto' => 'y'])['codigo'] === 403, 'y no puede aprobar');
ok(str_contains($get($sd, ['vista' => 'aprobacion', 'id' => (string) $id1])['html'], 'name="accion" value="bandeja_aprobar"'), 'con el permiso de aprobar sí ve el botón');
ok($post($sd, ['accion' => 'llave_crear', 'nombre' => 'x'])['codigo'] === 403 && !str_contains($get($sd, ['vista' => 'aprobaciones'])['html'], 'llave_crear'), 'pero no crea ni ve las llaves de los agentes');

echo "Pedir cambios y versión nueva\n";
ok($post($sb, ['accion' => 'bandeja_cambios', 'id' => (string) $id2, 'comentario' => ''])['codigo'] === 400, 'pedir cambios exige decir qué');
ok($post($sb, ['accion' => 'bandeja_cambios', 'id' => (string) $id2, 'comentario' => 'Más corto y con una pregunta al final'])['redirigir'] === '?vista=aprobaciones&ok=cambios', 'el equipo puede pedir cambios');
$c = $api->atender('GET', ['accion' => 'contexto'], '', $llave, 'ipY')['json'];
ok(count($c['borradores_con_cambios']) === 1 && $c['borradores_con_cambios'][0]['comentario'] === 'Más corto y con una pregunta al final', 'el agente ve el cambio pedido');
$r4 = $borr(['tipo' => 'publicacion', 'canal' => 'instagram', 'titulo' => 'Post: jornada laboral (v2)', 'cuerpo' => '¿Ya ajustaste tus turnos?', 'agente' => 'contenido', 'reemplaza_id' => $id2]);
ok($r4['codigo'] === 201 && $bd->borrador($id2)['estado'] === 'reemplazado', 'la versión nueva reemplaza a la anterior');
ok($borr(['tipo' => 'publicacion', 'canal' => 'instagram', 'titulo' => 'otra', 'cuerpo' => 'z', 'agente' => 'contenido', 'reemplaza_id' => $id2])['codigo'] === 422, 'no se puede reemplazar dos veces');
$id4 = (int) $r4['json']['id'];
ok(str_contains($get($sa, ['vista' => 'aprobacion', 'id' => (string) $id4])['html'], 'Pediste: «Más corto y con una pregunta al final»'), 'la versión nueva recuerda lo que se pidió');

echo "Aprobar\n";
ok($post($sa, ['accion' => 'bandeja_aprobar', 'id' => (string) $id1, 'cuerpo' => 'x', 'asunto' => 'y', 'destino' => 'flujo:' . $fid])['codigo'] === 400, 'aprobar exige la casilla de confirmación');
$r = $post($sa, ['accion' => 'bandeja_aprobar', 'id' => (string) $id1, 'confirmo' => '1', 'asunto' => 'Una llamada de 20 minutos, {{empresa}}',
    'cuerpo' => "Buenos días, equipo de {{empresa}}:\n\nGracias por su interés. (editado)", 'destino' => 'flujo:' . $fid]);
ok($r['redirigir'] === '?vista=flujo&id=' . $fid . '&ok=paso', 'aprobar un correo lo agrega al flujo');
$pasos = $pd->pasos($fid);
ok(count($pasos) === 2 && (int) $pasos[1]['espera_dias'] === 7 && str_contains((string) $pasos[1]['cuerpo'], '(editado)'), 'queda como último paso, 7 días después, con el texto editado');
ok($pd->flujo($fid)['estado'] === 'borrador', 'el flujo vuelve a borrador: necesita su aprobación (nada sale solo)');
ok($bd->borrador($id1)['estado'] === 'aprobado' && $bd->borrador($id1)['destino'] === 'flujo:' . $fid, 'el borrador queda aprobado con su destino');
ok($post($sa, ['accion' => 'bandeja_aprobar', 'id' => (string) $id1, 'confirmo' => '1', 'cuerpo' => 'x', 'asunto' => 'y'])['codigo'] === 409, 'no se aprueba dos veces');
$r5 = $borr(['tipo' => 'correo', 'canal' => 'correo', 'titulo' => 'Protección de datos para pymes', 'asunto' => 'Datos personales en {{empresa}}', 'cuerpo' => 'Hola', 'agente' => 'contenido']);
$post($sa, ['accion' => 'bandeja_aprobar', 'id' => (string) $r5['json']['id'], 'confirmo' => '1', 'asunto' => 'Datos personales en {{empresa}}', 'cuerpo' => 'Hola', 'destino' => 'nuevo']);
$nuevo = array_values(array_filter($pd->flujos(), static fn($f) => $f['nombre'] === 'Protección de datos para pymes'));
ok(count($nuevo) === 1 && $nuevo[0]['estado'] === 'borrador' && (int) $pd->pasos((int) $nuevo[0]['id'])[0]['espera_dias'] === 0, 'o crea un flujo nuevo en borrador con el correo como primer paso');
$r = $post($sa, ['accion' => 'bandeja_aprobar', 'id' => (string) $id4, 'confirmo' => '1', 'cuerpo' => '¿Ya ajustaste tus turnos? #ReformaLaboral']);
ok($r['redirigir'] === '?vista=aprobacion&id=' . $id4 . '&ok=aprobado', 'aprobar una publicación');
$d = $get($sa, ['vista' => 'aprobacion', 'id' => (string) $id4])['html'];
ok(str_contains($d, 'data-copiar="texto-bandeja"') && str_contains($d, 'Marcar como publicada'), 'la publicación aprobada se puede copiar y marcar como publicada');
ok($post($sa, ['accion' => 'bandeja_publicado', 'id' => (string) $id4])['redirigir'] === '?vista=aprobacion&id=' . $id4 . '&ok=publicado' && $bd->borrador($id4)['estado'] === 'publicado', 'queda como publicada');
ok($post($sa, ['accion' => 'bandeja_aprobar', 'id' => (string) $id3])['redirigir'] === '?vista=aprobaciones&ok=leido' && $bd->borrador($id3)['estado'] === 'leido', 'un informe se marca como leído');
$r6 = $borr(['tipo' => 'publicacion', 'canal' => 'linkedin', 'titulo' => 'Descartable', 'cuerpo' => 'z', 'agente' => 'contenido']);
ok($post($sa, ['accion' => 'bandeja_descartar', 'id' => (string) $r6['json']['id']])['redirigir'] === '?vista=aprobaciones&ok=descartado', 'descartar');
$c = $api->atender('GET', ['accion' => 'contexto'], '', $llave, 'ipY')['json'];
ok(count($c['decisiones_recientes']) >= 4 && $c['borradores_con_cambios'] === [], 'el agente ve las decisiones recientes para aprender');

echo "Pedir a la IA\n";
ok($post($sa, ['accion' => 'solicitud_crear', 'tipo' => 'correo', 'canal' => 'correo', 'pedido' => ''])['codigo'] === 400, 'el pedido no puede ir vacío');
ok($post($sb, ['accion' => 'solicitud_crear', 'tipo' => 'correo', 'canal' => 'correo', 'flujo' => (string) $fid, 'pedido' => 'Correo para interesados: llamada de 20 min'])['redirigir'] === '?vista=aprobaciones&ok=solicitud', 'el equipo pide algo a la IA');
ok($post($sc, ['accion' => 'solicitud_crear', 'tipo' => 'correo', 'canal' => 'correo', 'pedido' => 'x'])['codigo'] === 403, 'sin permiso del CRM no puede pedir');
ok(str_contains($get($sa, ['vista' => 'aprobaciones'])['html'], 'Correo para interesados: llamada de 20 min'), 'el pedido se ve en la cola');
$c = $api->atender('GET', ['accion' => 'contexto'], '', $llave, 'ipY')['json'];
ok(count($c['solicitudes_abiertas']) === 1 && $c['solicitudes_abiertas'][0]['flujo'] === 'Reforma laboral (RIT)', 'el agente recibe el pedido');
$sid = $c['solicitudes_abiertas'][0]['id'];
$r7 = $borr(['tipo' => 'correo', 'canal' => 'correo', 'titulo' => 'Para interesados', 'asunto' => 'Llamada', 'cuerpo' => 'Hola', 'agente' => 'solicitudes', 'solicitud_id' => $sid]);
ok($r7['codigo'] === 201 && $bd->solicitud($sid)['estado'] === 'atendida', 'al responder, el pedido queda atendido');
ok($borr(['tipo' => 'correo', 'canal' => 'correo', 'titulo' => 'x', 'asunto' => 'y', 'cuerpo' => 'z', 'agente' => 'a', 'solicitud_id' => $sid])['codigo'] === 422, 'no se responde dos veces el mismo pedido');
$post($sb, ['accion' => 'solicitud_crear', 'tipo' => 'publicacion', 'canal' => 'instagram', 'pedido' => 'Post de fin de año']);
$sid2 = (int) $db->query("SELECT id FROM solicitudes_ia WHERE estado = 'abierta'")->fetchColumn();
ok($post($sa, ['accion' => 'solicitud_cancelar', 'id' => (string) $sid2])['redirigir'] === '?vista=aprobaciones&ok=cancelada' && $bd->solicitud($sid2)['estado'] === 'cancelada', 'se puede cancelar un pedido');

echo "Aviso diario\n";
$reloj['t'] = col('2026-12-16 07:30');
ok(!Bandeja::avisoDiario($bd, $correo, $cfg, $reloj['t']), 'antes de las 8 a. m. no avisa');
$reloj['t'] = col('2026-12-16 08:10');
$n0 = count($enviados);
ok(Bandeja::avisoDiario($bd, $correo, $cfg, $reloj['t']) && count($enviados) === $n0 + 1, 'a las 8 a. m. avisa si hay borradores por revisar');
ok(str_contains($enviados[$n0], 'vista=aprobaciones') && !str_contains($enviados[$n0], 'Para interesados'), 'el aviso lleva el enlace, no el contenido');
ok(!Bandeja::avisoDiario($bd, $correo, $cfg, col('2026-12-16 15:00')), 'una sola vez al día');
foreach ($bd->lista(['pendiente']) as $x) { $bd->decidir((int) $x['id'], 'descartado', 1, '2026-12-16 15:00:00'); }
ok(!Bandeja::avisoDiario($bd, $correo, $cfg, col('2026-12-17 09:00')), 'sin pendientes no avisa');

echo "Revocar\n";
$reloj['t'] = col('2026-12-17 09:00');   // la sesión anterior ya venció (8 h): se vuelve a entrar
$sa = $entrar('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secA);
$kid = (int) $db->query('SELECT id FROM agentes_llaves')->fetchColumn();
ok($post($sa, ['accion' => 'llave_revocar', 'id' => (string) $kid])['redirigir'] === '?vista=aprobaciones&ok=revocada', 'la administradora revoca la llave');
ok($api->atender('GET', ['accion' => 'contexto'], '', $llave, 'ipZ')['codigo'] === 401, 'una llave revocada ya no sirve');

echo "CRM unificado: secciones, plantillas y barra\n";
$sb = $entrar('sofia@tegialegal.com', 'clave de sofia 2026', $secB);
$sc = $entrar('juan@tegialegal.com', 'clave de juan 2026!', $secC);
$menu = static function (string $h): string { $i = strpos($h, '<nav class="menu"'); return substr($h, $i, strpos($h, '</nav>', $i) - $i); };
$secc = static function (string $h): string { $i = strpos($h, '<nav class="secciones"'); return $i === false ? '' : substr($h, $i, strpos($h, '</nav>', $i) - $i); };
$h = $get($sa, ['vista' => 'crm'])['html'];
ok(str_contains($menu($h), '>CRM<') && !str_contains($menu($h), 'vista=aprobaciones') && !str_contains($menu($h), 'vista=analiticas') && !str_contains($menu($h), 'vista=suscriptores'),
    'el menú lateral tiene CRM y ya no Aprobaciones, Analíticas ni Suscriptores sueltos');
$sn = $secc($h);
ok(str_contains($sn, 'Prospección') && str_contains($sn, 'Formularios y secuencias') && str_contains($sn, 'Aprobaciones') && str_contains($sn, 'Plantillas de correo') && str_contains($sn, 'Analíticas'),
    'la administradora ve las 5 secciones del CRM');
ok(str_contains($sn, '?vista=crm" aria-current="page"') && str_contains($h, '<h1>Prospección</h1>'), 'Prospección es la sección activa en su resumen');
ok($secc($get($sa, ['vista' => 'consultas'])['html']) === '', 'fuera del CRM no aparecen las secciones');
$h = $get($sa, ['vista' => 'aprobaciones'])['html'];
ok(str_contains($menu($h), '?vista=crm" aria-current="page"') && str_contains($secc($h), '?vista=aprobaciones" aria-current="page"'), 'Aprobaciones queda dentro del CRM');
$h = $get($sa, ['vista' => 'analiticas'])['html'];
ok(str_contains($secc($h), '?vista=analiticas" aria-current="page"') && str_contains($h, '>Prospección</a>'), 'Analíticas queda dentro del CRM, con su pestaña Prospección');
$h = $get($sb, ['vista' => 'crm'])['html'];
ok(!str_contains($secc($h), 'Formularios y secuencias') && str_contains($secc($h), 'Plantillas de correo'), 'quien solo tiene prospección no ve Formularios y secuencias');
ok($get($sb, ['vista' => 'sitio'])['codigo'] === 403, 'y no puede abrir esa sección');
$h = $get($sc, ['vista' => 'consultas'])['html'];
ok(str_contains($menu($h), 'href="?vista=sitio"') && str_contains($menu($h), '>CRM<'), 'quien solo ve consultas entra al CRM por Formularios y secuencias');
$h = $get($sc, ['vista' => 'sitio'])['html'];
ok(!str_contains($secc($h), 'Prospección') && !str_contains($secc($h), 'Aprobaciones') && str_contains($secc($h), 'Plantillas de correo'), 'y no ve Prospección ni Aprobaciones');
$r = $get($sa, ['vista' => 'suscriptores']);
ok($r['codigo'] === 200 && str_contains($r['html'], '<h1>Formularios y secuencias</h1>'), 'el enlace viejo de Suscriptores lleva a Formularios y secuencias');
$h = $r['html'];
ok(str_contains($h, 'Quiero recibir contenidos e invitaciones por correo') && substr_count($h, '?vista=plantilla&amp;id=') >= 7, 'explica la casilla y enlaza las plantillas de la secuencia y del formulario');
ok(str_contains($h, 'Secuencia en pausa') && str_contains($h, 'Día 14') && str_contains($h, 'Suscriptores'), 'muestra si la secuencia está en pausa, sus pasos y los suscriptores');
$h = $get($sa, ['vista' => 'plantillas'])['html'];
ok(str_contains($h, '<h2>Prospección</h2>') && str_contains($h, 'Reforma laboral (RIT)') && str_contains($h, 'RIT de {{empresa}}'), 'Plantillas muestra los correos de cada flujo de prospección');
ok(str_contains($h, 'Formularios y secuencias del sitio') && str_contains($h, 'Avisos de servicio') && str_contains($h, 'Secuencia 5/5 · Oferta'), 'y las del sitio y los avisos de servicio, por separado');
ok(preg_match('/\sstyle=/', $h . $get($sa, ['vista' => 'sitio'])['html']) === 0, 'Plantillas y Formularios sin estilos en línea (CSP)');
ok(!str_contains($get($sb, ['vista' => 'plantillas'])['html'], 'Formularios y secuencias del sitio'), 'quien solo tiene prospección no ve las plantillas del sitio');
ok(!str_contains($get($sc, ['vista' => 'plantillas'])['html'], '<h2>Prospección</h2>'), 'quien solo ve consultas no ve las de prospección');
$todas = true;
foreach (array_keys(CatalogoCorreos::PLANTILLAS) as $k) {
    $m = (new CatalogoCorreos($cfg))->muestra($k);
    $todas = $todas && $m !== null && $m['asunto'] !== '' && $m['texto'] !== '' && $m['html'] !== '';
}
ok($todas, 'todas las plantillas del catálogo se arman con datos de ejemplo');
$n0 = count($enviados);
$r = $get($sa, ['vista' => 'plantilla', 'id' => 'confirmacion']);
ok($r['codigo'] === 200 && str_contains($r['html'], 'Confirma tu suscripción — Tegia Legal') && str_contains($r['html'], 'Hola Laura'), 'una plantilla muestra su asunto y su texto');
ok(count($enviados) === $n0, 'ver una plantilla no envía nada');
$r = $get($sa, ['vista' => 'plantilla', 'id' => 'oferta', 'html' => '1']);
ok($r['codigo'] === 200 && isset($r['csp']) && str_contains($r['csp'], "frame-ancestors 'none'") && str_contains($r['html'], 'style='), 'el diseño completo se abre aparte, con su propia política');
ok($get($sb, ['vista' => 'plantilla', 'id' => 'acuse'])['codigo'] === 404 && $get($sa, ['vista' => 'plantilla', 'id' => 'nada'])['codigo'] === 404, 'plantilla sin permiso o inexistente: 404');
$h = $get($sa, ['vista' => 'crm'])['html'];
ok(str_contains($h, 'class="barra-sup"') && str_contains($h, 'Cambiar a modo oscuro') && str_contains($h, 'Esconder el menú'), 'arriba a la derecha está la luna y a la izquierda el botón del menú');
ok(!str_contains($h, '<span>Modo oscuro</span>'), 'el modo oscuro ya no está en la barra lateral');
$r = $post($sa, ['accion' => 'barra', 'barra' => 'ocultar', 'volver' => '?vista=plantillas']);
ok($r['codigo'] === 303 && $r['redirigir'] === '?vista=plantillas', 'esconder el menú vuelve a la misma página');
$h = $get($sa, ['vista' => 'plantillas'])['html'];
ok(str_contains($h, '<body class="app barra-oculta">') && str_contains($h, 'Mostrar el menú'), 'el menú queda escondido mientras dure la sesión');
$post($sa, ['accion' => 'barra', 'barra' => 'mostrar', 'volver' => '?vista=plantillas']);
ok(str_contains($get($sa, ['vista' => 'plantillas'])['html'], '<body class="app">'), 'y se vuelve a mostrar');
$db->exec("INSERT INTO bandeja (tipo, canal, titulo, cuerpo, agente, estado, creado_en) VALUES ('correo', 'correo', 'Correo de prueba', 'x', 'Prueba', 'pendiente', '2026-12-17 09:00:00'),
    ('publicacion', 'instagram', 'Post de prueba', 'x', 'Prueba', 'pendiente', '2026-12-17 09:00:00')");
$hc = $get($sa, ['vista' => 'aprobaciones', 'canal' => 'correos'])['html'];
$hr = $get($sa, ['vista' => 'aprobaciones', 'canal' => 'redes'])['html'];
ok(str_contains($hc, 'Correo de prueba') && !str_contains($hc, 'Post de prueba') && str_contains($hr, 'Post de prueba') && !str_contains($hr, 'Correo de prueba'), 'Aprobaciones filtra por Correos o Redes sociales');
ok(str_contains($secc($hc), '<em class="contador"'), 'la sección Aprobaciones muestra cuántos hay por revisar');

echo "Bitácora\n";
$act = $get($sa, ['vista' => 'actividad'])['html'];
foreach (['Aprobó un borrador de la IA', 'Pidió cambios a un borrador de la IA', 'Le pidió algo a la IA', 'Creó una llave para los agentes', 'Revocó una llave de los agentes', 'Un agente dejó un borrador'] as $t) {
    ok(str_contains($act, $t), "la actividad muestra «{$t}»");
}

echo "\n" . ($total - $fallas) . " de {$total} pruebas pasaron.\n";
exit($fallas ? 1 : 0);
