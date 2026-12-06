<?php
declare(strict_types=1);

// Configuración de UN SOLO USO (06/12/2026: cambio de SendGrid a SMTP de Hostinger + Sprint 2).
// Se sube a una carpeta temporal de public_html junto con configurar.json (valores nuevos; NUNCA al repo),
// se llama una vez con la cabecera X-Configurar (su huella SHA-256 se escribe en HUELLA al subirlo) y se BORRAN ambos.
//
// Qué hace, sin mostrar ningún secreto:
//  1. Respalda config.php (config.php.respaldo-AAAAMMDD, permisos 600) y le agrega/actualiza las claves de configurar.json.
//  2. Genera el enlace de un solo uso del panel (48 h) y guarda solo su huella.
//  3. Envía por el nuevo transporte (SMTP) el enlace del panel y una muestra de los 4 correos de la secuencia a panel_correo.
//  4. Responde con un resumen: qué claves cambiaron y si cada correo salió (sí/no).

const HUELLA = '__HUELLA__';
if (!hash_equals(HUELLA, hash('sha256', (string) ($_SERVER['HTTP_X_CONFIGURAR'] ?? '')))) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');

$app = __DIR__ . '/../../formulario-app';
require $app . '/bootstrap.php';

use Tegia\Formulario\{Correo, Plantillas, Smtp};

$ruta = $app . '/config.php';
$nuevos = json_decode((string) file_get_contents(__DIR__ . '/configurar.json'), true, 512, JSON_THROW_ON_ERROR);
$cfg = require $ruta;
$r = ['cambiadas' => [], 'agregadas' => []];

// 1. Respaldo y mezcla
$respaldo = $ruta . '.respaldo-' . date('Ymd-His');
if (!copy($ruta, $respaldo)) {
    http_response_code(500);
    exit(json_encode(['error' => 'no_se_pudo_respaldar']));
}
chmod($respaldo, 0600);
foreach ($nuevos as $k => $v) {
    $r[array_key_exists($k, $cfg) ? 'cambiadas' : 'agregadas'][] = $k;
    $cfg[$k] = $v;
}

// 2. Enlace del panel (el token solo existe en el correo; aquí se guarda su huella)
$token = bin2hex(random_bytes(32));
$cfg['panel_config_token_sha256'] = hash('sha256', $token);
$vence = new DateTimeImmutable('+48 hours', new DateTimeZone('UTC'));
$cfg['panel_config_expira'] = $vence->format('Y-m-d H:i:s');
$r['agregadas'][] = 'panel_config_token_sha256';

$php = "<?php\n// config.php del formulario y del panel. NUNCA al repositorio. Reescrito por configurar.php el "
    . date('Y-m-d H:i') . " (respaldo: " . basename($respaldo) . ").\n\nreturn " . var_export($cfg, true) . ";\n";
$tmp = $ruta . '.nuevo';
if (file_put_contents($tmp, $php, LOCK_EX) === false || !rename($tmp, $ruta)) {
    http_response_code(500);
    exit(json_encode(['error' => 'no_se_pudo_escribir']));
}
chmod($ruta, 0600);
if (function_exists('opcache_invalidate')) {
    opcache_invalidate($ruta, true);
}
$r['config_valida'] = is_array(require $ruta);

// 3. Correos de prueba por el nuevo transporte
$smtp = ($cfg['envio'] ?? '') === 'smtp' ? new Smtp($cfg) : null;
$correo = new Correo($cfg, $smtp?->transporte());
$enlace = 'https://www.tegialegal.com/panel/?accion=configurar&t=' . $token;
$venceCol = $vence->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y \a \l\a\s g:i a');
$r['envio'] = $cfg['envio'] ?? 'sendgrid';
$r['correo_panel'] = $correo->enlacePanel((string) $cfg['panel_correo'], (string) $cfg['panel_nombre'], $enlace, $venceCol);
foreach (array_keys(Plantillas::PASOS) as $paso) {
    // Muestra del diseño: el enlace de baja de prueba no corresponde a ningún suscriptor.
    $r['muestra_' . $paso] = $correo->secuencia(
        ['contacto_id' => 0, 'nombre' => (string) $cfg['panel_nombre'], 'correo' => (string) $cfg['panel_correo'], 'paso' => $paso],
        'https://www.tegialegal.com/formulario/baja.php?c=0&f=muestra',
        []
    );
}
$r['error_smtp'] = $smtp?->ultimoError;
echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
