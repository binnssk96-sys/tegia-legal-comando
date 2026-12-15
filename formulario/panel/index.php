<?php
declare(strict_types=1);

// public_html/panel/index.php — panel privado de Tegia Legal. Toda la lógica está en formulario-app/src/Panel.php.
require __DIR__ . '/../../formulario-app/bootstrap.php';

use function Tegia\Formulario\{configuracion, correo, pdo, prospeccionEnvio, registrar, secuencia};
use Tegia\Formulario\{CentroDatos, Cifrado, Panel, PanelDatos, ProspeccionDatos};

header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', (string) Panel::SESION_MAX_S);
session_name('tegia_panel');
session_set_cookie_params(['lifetime' => 0, 'path' => '/panel/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

try {
    $cfg = configuracion();
    // Al suscribir a un prospecto que respondió que sí: se programa la secuencia (sale solo si secuencia_activa = true).
    $alSuscribir = static function (int $contacto): void {
        $s = secuencia();
        $s->programar($contacto);
        $s->procesar($contacto);
    };
    $panel = new Panel(new PanelDatos(pdo()), new Cifrado($cfg['clave_cifrado']), $cfg, null, new CentroDatos(pdo()), correo(),
        new ProspeccionDatos(pdo()), prospeccionEnvio(), $alSuscribir);
    // Archivos: solo subidas reales de PHP, hasta 10 MB; a Panel llega el contenido, no la ruta.
    $archivos = [];
    foreach ($_FILES as $k => $f) {
        if (is_string($k) && is_array($f) && ($f['error'] ?? 1) === UPLOAD_ERR_OK && (int) ($f['size'] ?? 0) <= 10 * 1024 * 1024 && is_uploaded_file((string) $f['tmp_name'])) {
            $archivos[$k] = ['contenido' => (string) file_get_contents((string) $f['tmp_name'])];
        }
    }
    $r = $panel->atender($_GET, $_POST, $_SESSION, (string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $archivos);
} catch (\Throwable $e) {
    registrar('panel_error', ['clase' => $e::class]);
    $r = ['codigo' => 500, 'redirigir' => null, 'regenerar' => false,
        'html' => '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Error</title><link rel="stylesheet" href="panel.css"></head><body><main><h1>Algo salió mal</h1><p>Intenta de nuevo en unos minutos.</p></main></body></html>'];
}

if ($r['regenerar']) {
    session_regenerate_id(true);
}
if ($r['redirigir'] !== null) {
    header('Location: ' . $r['redirigir'], true, $r['codigo']);
    exit;
}
http_response_code($r['codigo']);
header('Content-Type: text/html; charset=utf-8');
if (isset($r['csp'])) {
    header('Content-Security-Policy: ' . $r['csp']);   // vista previa de una plantilla de correo (estilos en línea)
}
echo $r['html'];
