<?php
declare(strict_types=1);

// Ajuste de config.php de UN SOLO USO, sin enviar correos. Se sube a una carpeta temporal de public_html junto con
// ajustar-config.json (NUNCA al repo), se llama una vez con la cabecera X-Ajustar (su huella SHA-256 se escribe en
// HUELLA al subirlo) y se BORRAN ambos.
// ajustar-config.json: {"poner": {clave: valor}, "quitar": [claves], "borrar_respaldos": true|false}
// Responde solo con nombres de claves (nunca valores).

const HUELLA = '__HUELLA__';
if (!hash_equals(HUELLA, hash('sha256', (string) ($_SERVER['HTTP_X_AJUSTAR'] ?? '')))) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');

$app = __DIR__ . '/../../formulario-app';
$ruta = $app . '/config.php';
$pedido = json_decode((string) file_get_contents(__DIR__ . '/ajustar-config.json'), true, 512, JSON_THROW_ON_ERROR);
$cfg = require $ruta;
$r = ['puestas' => [], 'quitadas' => [], 'no_estaban' => [], 'respaldos_borrados' => []];

foreach ($pedido['poner'] ?? [] as $k => $v) {
    $cfg[$k] = $v;
    $r['puestas'][] = $k;
}
foreach ($pedido['quitar'] ?? [] as $k) {
    if (array_key_exists($k, $cfg)) {
        unset($cfg[$k]);
        $r['quitadas'][] = $k;
    } else {
        $r['no_estaban'][] = $k;
    }
}

$php = "<?php\n// config.php del formulario y del panel. NUNCA al repositorio. Ajustado por ajustar-config.php el "
    . date('Y-m-d H:i') . ".\n\nreturn " . var_export($cfg, true) . ";\n";
$tmp = $ruta . '.nuevo';
if (file_put_contents($tmp, $php, LOCK_EX) === false || !rename($tmp, $ruta)) {
    http_response_code(500);
    exit(json_encode(['error' => 'no_se_pudo_escribir']));
}
chmod($ruta, 0600);
if (function_exists('opcache_invalidate')) {
    opcache_invalidate($ruta, true);
}
$nuevo = require $ruta;
$r['config_valida'] = is_array($nuevo) && isset($nuevo['clave_cifrado'], $nuevo['bd_clave']);
$r['envio'] = $nuevo['envio'] ?? null;

if (($pedido['borrar_respaldos'] ?? false) === true) {
    foreach (glob($app . '/config.php.respaldo-*') ?: [] as $f) {
        if (unlink($f)) {
            $r['respaldos_borrados'][] = basename($f);
        }
    }
}
echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
