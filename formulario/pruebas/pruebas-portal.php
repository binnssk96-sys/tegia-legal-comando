<?php
declare(strict_types=1);

// Pruebas del portal de clientes: php formulario/pruebas/pruebas-portal.php
// SQLite en memoria y correo simulado: no se envía nada real.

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

$db = bd();
$cif = new Cifrado(Cifrado::nuevaClave());
$reloj = new \ArrayObject(['t' => utc('2026-12-10 15:00:00')]);
$enviados = new \ArrayObject();
$cfg = ['remitente' => 'info@tegialegal.com', 'remitente_envio' => 'info@tegialegal.com', 'remitente_nombre' => 'Tegia Legal', 'responder_a' => 'info@tegialegal.com',
    'url_politica' => 'https://www.tegialegal.com/politica-de-tratamiento-de-datos/', 'telefono' => '+57 304 683 0354', 'secreto_ip' => str_repeat('s', 64),
    'whatsapp' => 'https://wa.me/573046830354', 'url_panel' => 'https://www.tegialegal.com/panel/', 'url_portal' => 'https://www.tegialegal.com/portal/'];
$correo = new Correo($cfg, static function (string $url, array $cab, string $cuerpo) use ($enviados): array { $enviados[] = json_decode($cuerpo, true); return [202, '']; });
$reloj_f = static fn() => $reloj['t'];
$panel = new Panel(new PanelDatos($db), $cif, $cfg, $reloj_f, new CentroDatos($db), $correo);
$portal = new Portal(new PortalDatos($db), $cif, $cfg, $correo, $reloj_f);
$ultimo = static fn(): array => $enviados[count($enviados) - 1];
$html = static fn(array $m): string => $m['content'][1]['value'];
$texto = static fn(array $m): string => $m['content'][0]['value'];

// Equipo: administradora y una abogada con todos los clientes (no responsable).
$secA = Totp::nuevoSecreto();
(new PanelDatos($db))->crearUsuario('mariaramirez@tegialegal.com', 'María Camila Ramírez Gómez', password_hash('clave de la cuenta madre', PASSWORD_DEFAULT), $cif->cifrar($secA), '2026-12-09 00:00:00');
$secB = Totp::nuevoSecreto();
$db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos) VALUES ('sofia@tegialegal.com', 'Sofía Díaz', ?, ?, '2026-12-09', 'equipo', 'todos_clientes')")
    ->execute([password_hash('clave de sofia 2026', PASSWORD_DEFAULT), $cif->cifrar($secB)]);
$entrarPanel = static function (string $c, string $k, string $sec) use ($panel, $reloj): array {
    $reloj['t'] = $reloj['t']->modify('+1 minute');
    $s = [];
    $panel->atender([], [], $s, '9.9.9.9', 'GET');
    $panel->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => $c, 'clave' => $k, 'codigo' => Totp::codigo($sec, Totp::paso($reloj['t']->getTimestamp()))], $s, '9.9.9.9', 'POST');
    return $s;
};
$pPost = static fn(array &$s, array $d): array => $panel->atender([], $d + ['csrf' => $s['csrf']], $s, '9.9.9.9', 'POST');
$pGet = static fn(array &$s, array $q): array => $panel->atender($q, [], $s, '9.9.9.9', 'GET');
$idDe = static fn(array $r): int => (int) (preg_match('/[?&]id=(\d+)/', (string) $r['redirigir'], $m) ? $m[1] : 0);

$sa = $entrarPanel('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secA);
$cli = $idDe($pPost($sa, ['accion' => 'cliente_crear', 'tipo' => 'empresa', 'nombre' => 'Empresa Uno S.A.S.', 'correo' => 'gerencia@uno.com']));
$caso = $idDe($pPost($sa, ['accion' => 'caso_crear', 'cliente_id' => (string) $cli, 'titulo' => 'Proceso ordinario laboral', 'area' => 'Laboral', 'estado' => 'en_curso',
    'radicado' => '05001-31-05-001-2026-00123-00', 'descripcion' => 'ESTRATEGIA INTERNA confidencial', 'honorarios_modalidad' => 'fijo', 'honorarios_valor' => '7.777.777']));
$pPost($sa, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-12-05', 'descripcion' => 'Radicamos la demanda en el juzgado.', 'visible_cliente' => '1']);
$pPost($sa, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-12-06', 'descripcion' => 'NOTA PRIVADA del equipo']);
$pPost($sa, ['accion' => 'pendiente_crear', 'caso_id' => (string) $caso, 'titulo' => 'Audiencia inicial', 'vence_en' => '2027-01-20', 'responsable_id' => '1', 'visible_cliente' => '1']);
$pPost($sa, ['accion' => 'pendiente_crear', 'caso_id' => (string) $caso, 'titulo' => 'PENDIENTE PRIVADO', 'vence_en' => '2026-12-20', 'responsable_id' => '1']);
$pPost($sa, ['accion' => 'cobro_crear', 'cliente_id' => (string) $cli, 'caso_id' => (string) $caso, 'concepto' => 'Anticipo', 'valor' => '2.500.000', 'emitido_en' => '2026-12-01', 'vence_en' => '2026-12-15']);
$otro = $idDe($pPost($sa, ['accion' => 'cliente_crear', 'tipo' => 'persona', 'nombre' => 'Otro Cliente']));
$casoOtro = $idDe($pPost($sa, ['accion' => 'caso_crear', 'cliente_id' => (string) $otro, 'titulo' => 'CASO DE OTRO CLIENTE', 'area' => 'Familia']));

echo "Dar acceso desde el panel\n";
$r = $pGet($sa, ['vista' => 'cliente', 'id' => (string) $cli]);
ok(str_contains($r['html'], 'Portal del cliente') && str_contains($r['html'], 'Dar acceso al portal') && str_contains($r['html'], 'value="gerencia@uno.com"'), 'la ficha del cliente tiene la sección del portal con el correo sugerido');
$r = $pPost($sa, ['accion' => 'portal_invitar', 'cliente_id' => (string) $cli, 'nombre' => 'Carlos Gerente', 'correo' => 'Gerencia@Uno.com']);
ok(str_contains((string) $r['redirigir'], 'ok=portal_invitado'), 'da acceso y envía el correo');
$m = $ultimo();
ok($m['personalizations'][0]['to'][0]['email'] === 'gerencia@uno.com' && $m['from']['email'] === 'info@tegialegal.com' && str_contains($m['subject'], 'portal de clientes'), 'el correo sale de info@ hacia el cliente');
ok((bool) preg_match('#https://www\.tegialegal\.com/portal/\?accion=clave&amp;t=([0-9a-f]{64})#', $html($m), $mt), 'el correo trae el enlace para crear la contraseña');
$tok = $mt[1] ?? '';
$fila = $db->query('SELECT * FROM portal_usuarios')->fetch(PDO::FETCH_ASSOC);
ok($fila['clave_hash'] === '' && $fila['invitacion_sha256'] === hash('sha256', $tok) && $fila['invitacion_expira'] === '2026-12-13 15:01:00', 'guarda solo la huella del enlace, que vence en 72 horas');
ok($pPost($sa, ['accion' => 'portal_invitar', 'cliente_id' => (string) $otro, 'nombre' => 'X', 'correo' => 'gerencia@uno.com'])['codigo'] === 409, 'un correo no puede tener dos cuentas del portal');
$sb = $entrarPanel('sofia@tegialegal.com', 'clave de sofia 2026', $secB);
ok($pPost($sb, ['accion' => 'portal_invitar', 'cliente_id' => (string) $cli, 'nombre' => 'Y', 'correo' => 'y@uno.com'])['codigo'] === 403, 'solo la administradora o el responsable del cliente dan acceso');
ok(str_contains($pGet($sb, ['vista' => 'cliente', 'id' => (string) $cli])['html'], 'Solo la administradora o el responsable'), '…y a los demás se les explica');

echo "Crear la contraseña\n";
$s = [];
ok($portal->atender(['accion' => 'clave', 't' => str_repeat('0', 64)], [], $s, '7.7.7.7', 'GET')['codigo'] === 404, 'un enlace falso no sirve');
$r = $portal->atender(['accion' => 'clave', 't' => $tok], [], $s, '7.7.7.7', 'GET');
ok($r['codigo'] === 200 && str_contains($r['html'], 'gerencia@uno.com') && str_contains($r['html'], 'Empresa Uno'), 'el enlace muestra a quién pertenece');
ok(str_contains($portal->atender(['accion' => 'clave', 't' => $tok], ['csrf' => $s['csrf'], 'clave' => 'corta', 'clave2' => 'corta'], $s, '7.7.7.7', 'POST')['html'], 'al menos 10'), 'exige 10 caracteres o más');
$r = $portal->atender(['accion' => 'clave', 't' => $tok], ['csrf' => $s['csrf'], 'clave' => 'mi clave del portal', 'clave2' => 'mi clave del portal'], $s, '7.7.7.7', 'POST');
ok($r['codigo'] === 303 && $r['redirigir'] === './?listo=1', 'guarda la contraseña');
ok($portal->atender(['accion' => 'clave', 't' => $tok], [], $s, '7.7.7.7', 'GET')['codigo'] === 404, 'el enlace no se puede volver a usar');
ok(str_contains($portal->atender(['listo' => '1'], [], $s, '7.7.7.7', 'GET')['html'], 'Ya puedes entrar'), 'confirma que ya puede entrar');

echo "Ingreso en dos pasos\n";
$entrar = static function (array &$s, string $correoC, string $clave, string $ip = '7.7.7.7') use ($portal): array {
    $s = [];
    $portal->atender([], [], $s, $ip, 'GET');
    return $portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'entrar', 'correo' => $correoC, 'clave' => $clave], $s, $ip, 'POST');
};
$codigoDe = static function () use ($ultimo, $texto): string { preg_match('/\b(\d{6})\b/', $texto($ultimo()), $m); return $m[1] ?? ''; };
$antes = count($enviados);
$r = $entrar($s, 'gerencia@uno.com', 'clave equivocada');
ok($r['codigo'] === 401 && str_contains($r['html'], 'no coinciden') && count($enviados) === $antes, 'contraseña equivocada: no entra ni manda código');
$r2 = $entrar($s, 'nadie@uno.com', 'cualquier cosa larga');
ok($r2['codigo'] === 401 && str_contains($r2['html'], 'El correo o la contraseña no coinciden.'), 'un correo sin cuenta recibe el mismo mensaje (no revela quién tiene acceso)');
$r = $entrar($s, 'gerencia@uno.com', 'mi clave del portal');
$cod = $codigoDe();
ok($r['codigo'] === 303 && isset($s['pre']) && !isset($s['uid']) && strlen($cod) === 6, 'con la contraseña correcta envía un código de 6 dígitos al correo');
ok(str_contains($ultimo()['subject'], $cod) && $ultimo()['personalizations'][0]['to'][0]['email'] === 'gerencia@uno.com', 'el código va al correo de la persona');
$f = $db->query('SELECT codigo_hmac, codigo_expira FROM portal_usuarios')->fetch(PDO::FETCH_ASSOC);
ok($f['codigo_hmac'] !== $cod && !str_contains((string) $f['codigo_hmac'], $cod) && $f['codigo_expira'] !== null, 'el código se guarda solo como huella');
ok(str_contains($portal->atender([], [], $s, '7.7.7.7', 'GET')['html'], 'Revisa tu correo'), 'pide el código');
$malo = $cod === '000000' ? '111111' : '000000';
ok(str_contains($portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'codigo', 'codigo' => $malo], $s, '7.7.7.7', 'POST')['html'], 'no coincide'), 'un código equivocado no sirve');
$r = $portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'codigo', 'codigo' => substr($cod, 0, 3) . ' ' . substr($cod, 3)], $s, '7.7.7.7', 'POST');
ok($r['codigo'] === 303 && $r['regenerar'] && isset($s['uid']) && !isset($s['pre']), 'con el código correcto entra (acepta el código con espacio)');
ok($db->query('SELECT codigo_hmac FROM portal_usuarios')->fetchColumn() === null, 'el código usado se borra');

echo "Lo que ve el cliente\n";
$r = $portal->atender([], [], $s, '7.7.7.7', 'GET');
ok(str_contains($r['html'], 'Proceso ordinario laboral') && str_contains($r['html'], 'Empresa Uno') && !str_contains($r['html'], 'CASO DE OTRO CLIENTE'), 've sus casos y no los de otros clientes');
ok(str_contains($r['html'], 'Última novedad: 05/12/2026') && str_contains($r['html'], '1 próximo paso'), 'cada caso muestra la última novedad y los próximos pasos');
$r = $portal->atender(['vista' => 'caso', 'id' => (string) $caso], [], $s, '7.7.7.7', 'GET');
ok(str_contains($r['html'], 'Radicamos la demanda en el juzgado.') && str_contains($r['html'], 'Audiencia inicial') && str_contains($r['html'], '05001-31-05-001-2026-00123-00'), 'el caso muestra lo visible: actuación, próximo paso y radicado');
foreach (['NOTA PRIVADA', 'PENDIENTE PRIVADO', 'ESTRATEGIA INTERNA', '7.777.777'] as $secreto) {
    ok(!str_contains($r['html'], $secreto), "no muestra «{$secreto}»");
}
ok($portal->atender(['vista' => 'caso', 'id' => (string) $casoOtro], [], $s, '7.7.7.7', 'GET')['codigo'] === 404, 'el caso de otro cliente responde 404');
$r = $portal->atender(['vista' => 'cobros'], [], $s, '7.7.7.7', 'GET');
ok(!str_contains($r['html'], 'Anticipo') && !str_contains($r['html'], 'Cuentas de cobro'), 'por defecto no muestra cuentas de cobro');
$pPost($sa, ['accion' => 'portal_cobros', 'cliente_id' => (string) $cli, 'mostrar' => '1']);
$r = $portal->atender(['vista' => 'cobros'], [], $s, '7.7.7.7', 'GET');
ok(str_contains($r['html'], 'Anticipo') && str_contains($r['html'], '$ 2.500.000') && str_contains($r['html'], 'Por pagar'), 'si el equipo lo activa, muestra sus cuentas de cobro');
ok(str_contains($pGet($sa, ['vista' => 'actividad'])['html'], 'Portal: un cliente vio su caso'), 'la bitácora del panel registra lo que hace el cliente');
$r = $pGet($sa, ['vista' => 'cliente', 'id' => (string) $cli]);
ok(str_contains($r['html'], 'Activo') && str_contains($r['html'], '10/12/2026'), 'el panel muestra el acceso activo y su último ingreso');

echo "Aviso de novedades\n";
$antes = count($enviados);
$r = $pPost($sa, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-12-10', 'descripcion' => 'El juzgado admitió la demanda.', 'visible_cliente' => '1', 'avisar' => '1']);
$m = $ultimo();
ok(str_contains((string) $r['redirigir'], 'ok=avisado') && count($enviados) === $antes + 1 && $m['personalizations'][0]['to'][0]['email'] === 'gerencia@uno.com', 'al registrar una actuación visible, puede avisar al cliente');
ok(!str_contains($html($m), 'admitió') && !str_contains($texto($m), 'admitió') && str_contains($html($m), 'portal/?vista=caso&amp;id=' . $caso), 'el aviso no incluye el texto, solo el enlace al caso');
$antes = count($enviados);
$pPost($sa, ['accion' => 'actuacion_crear', 'caso_id' => (string) $caso, 'fecha' => '2026-12-10', 'descripcion' => 'Algo interno', 'avisar' => '1']);
ok(count($enviados) === $antes, 'si la actuación no es visible, no avisa');
$r = $pPost($sa, ['accion' => 'actuacion_crear', 'caso_id' => (string) $casoOtro, 'fecha' => '2026-12-10', 'descripcion' => 'x', 'visible_cliente' => '1', 'avisar' => '1']);
ok(str_contains((string) $r['redirigir'], 'ok=sin_portal'), 'si el cliente no tiene portal, lo dice');

echo "Límites y vencimientos\n";
$reloj['t'] = utc('2026-12-10 16:00:00');
$entrar($s, 'gerencia@uno.com', 'mi clave del portal');
$cod = $codigoDe();
$reloj['t'] = utc('2026-12-10 16:11:00');
$r = $portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'codigo', 'codigo' => $cod], $s, '7.7.7.7', 'POST');
ok(str_contains($r['html'], 'venció') && !isset($s['uid']), 'el código vence a los 10 minutos');
$reloj['t'] = utc('2026-12-10 16:30:00');
$entrar($s, 'gerencia@uno.com', 'mi clave del portal');
$cod = $codigoDe();
for ($i = 0; $i < 5; $i++) {
    $r = $portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'codigo', 'codigo' => $cod === '000000' ? '111111' : '000000'], $s, '7.7.7.7', 'POST');
}
ok(str_contains($r['html'], 'Demasiados códigos') && !isset($s['pre']), 'tras 5 códigos equivocados hay que empezar de nuevo');
$reloj['t'] = utc('2026-12-10 17:00:00');
for ($i = 0; $i < 5; $i++) {
    $entrar($s, 'gerencia@uno.com', 'mala ' . $i, '6.6.6.' . $i);
}
$r = $entrar($s, 'gerencia@uno.com', 'mi clave del portal', '6.6.6.9');
ok(str_contains($r['html'], 'Demasiados intentos') && !isset($s['pre']), 'tras 5 contraseñas equivocadas la cuenta se bloquea 15 minutos (aunque cambie de conexión)');
$todo = json_encode($db->query('SELECT * FROM registro_panel')->fetchAll(PDO::FETCH_ASSOC));
ok(!str_contains($todo, 'gerencia@uno.com') && !str_contains($todo, '6.6.6.'), 'la bitácora no guarda el correo ni la IP en claro');
$reloj['t'] = utc('2026-12-10 17:20:00');
$r = $entrar($s, 'gerencia@uno.com', 'mi clave del portal');
ok($r['codigo'] === 303 && isset($s['pre']), '…y a los 15 minutos vuelve a permitirlo');
$portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'codigo', 'codigo' => $codigoDe()], $s, '7.7.7.7', 'POST');
$reloj['t'] = utc('2026-12-10 17:55:00');
ok(str_contains($portal->atender([], [], $s, '7.7.7.7', 'GET')['html'], 'Portal de clientes') && !isset($s['uid']), 'tras 30 minutos sin uso, la sesión se cierra');

echo "Olvidé mi contraseña\n";
$reloj['t'] = utc('2026-12-11 15:00:00');
$antes = count($enviados);
$s = [];
$portal->atender(['accion' => 'olvide'], [], $s, '5.5.5.5', 'GET');
$r1 = $portal->atender(['accion' => 'olvide'], ['csrf' => $s['csrf'], 'correo' => 'nadie@uno.com'], $s, '5.5.5.5', 'POST');
ok(count($enviados) === $antes, 'un correo sin cuenta no recibe nada…');
$r2 = $portal->atender(['accion' => 'olvide'], ['csrf' => $s['csrf'], 'correo' => 'gerencia@uno.com'], $s, '5.5.5.5', 'POST');
ok(count($enviados) === $antes + 1 && $r1['html'] === $r2['html'], '…y la respuesta en pantalla es idéntica exista o no la cuenta');
preg_match('/accion=clave&amp;t=([0-9a-f]{64})/', $html($ultimo()), $mr);
ok(str_contains($ultimo()['subject'], 'Cambia tu contraseña') && isset($mr[1]), 'llega el enlace para cambiarla');
ok($entrar($s, 'gerencia@uno.com', 'mi clave del portal')['codigo'] === 303, 'mientras no use el enlace, la contraseña anterior sigue sirviendo');
$s = [];
$portal->atender(['accion' => 'clave', 't' => $mr[1]], [], $s, '5.5.5.5', 'GET');
$portal->atender(['accion' => 'clave', 't' => $mr[1]], ['csrf' => $s['csrf'], 'clave' => 'otra clave nueva 2026', 'clave2' => 'otra clave nueva 2026'], $s, '5.5.5.5', 'POST');
ok($entrar($s, 'gerencia@uno.com', 'mi clave del portal')['codigo'] === 401 && $entrar($s, 'gerencia@uno.com', 'otra clave nueva 2026')['codigo'] === 303, 'al usarlo, solo sirve la contraseña nueva');

echo "Quitar y devolver el acceso\n";
$portal->atender([], ['csrf' => $s['csrf'], 'accion' => 'codigo', 'codigo' => $codigoDe()], $s, '7.7.7.7', 'POST');
ok(isset($s['uid']), 'el cliente está dentro');
$acc = (int) $db->query('SELECT id FROM portal_usuarios')->fetchColumn();
$sa = $entrarPanel('mariaramirez@tegialegal.com', 'clave de la cuenta madre', $secA);
$r = $pPost($sa, ['accion' => 'portal_quitar', 'id' => (string) $acc]);
ok(str_contains((string) $r['redirigir'], 'ok=portal_quitado'), 'el equipo quita el acceso');
$r = $portal->atender([], [], $s, '7.7.7.7', 'GET');
ok(!isset($s['uid']) && str_contains($r['html'], 'Continuar'), 'la sesión abierta del cliente se cierra de inmediato');
ok($entrar($s, 'gerencia@uno.com', 'otra clave nueva 2026')['codigo'] === 401, '…y ya no puede entrar');
$r = $pPost($sa, ['accion' => 'portal_reinvitar', 'id' => (string) $acc]);
ok(str_contains((string) $r['redirigir'], 'ok=portal_reinvitado') && str_contains($ultimo()['subject'], 'portal de clientes'), 'puede devolverle el acceso con un enlace nuevo');
ok($entrar($s, 'gerencia@uno.com', 'otra clave nueva 2026')['codigo'] === 401, 'el enlace nuevo anula la contraseña anterior');
$pPost($sa, ['accion' => 'cliente_guardar', 'id' => (string) $cli, 'tipo' => 'empresa', 'nombre' => 'Empresa Uno S.A.S.', 'estado' => 'inactivo']);
preg_match('/accion=clave&amp;t=([0-9a-f]{64})/', $html($ultimo()), $mn);
$s = [];
ok($portal->atender(['accion' => 'clave', 't' => $mn[1]], [], $s, '7.7.7.7', 'GET')['codigo'] === 404, 'si el cliente queda inactivo, su portal se cierra');

echo "Seguridad general\n";
$s = [];
$portal->atender([], [], $s, '7.7.7.7', 'GET');
ok($portal->atender([], ['accion' => 'entrar', 'correo' => 'a@b.co', 'clave' => 'x'], $s, '7.7.7.7', 'POST')['codigo'] === 400, 'sin token CSRF no se procesa nada');
$r = $portal->atender([], [], $s, '7.7.7.7', 'GET');
ok(!str_contains($r['html'], '<script'), 'el portal no usa JavaScript');

echo "\n" . ($total - $fallas) . " de {$total} pruebas pasaron.\n";
exit($fallas ? 1 : 0);
