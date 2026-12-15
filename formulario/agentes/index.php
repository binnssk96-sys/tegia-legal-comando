<?php
declare(strict_types=1);

// public_html/agentes/index.php — conexión de los agentes de IA con el panel (JSON). Lógica en formulario-app/src/AgentesApi.php.
// Solo lee cifras agregadas y crea borradores en la bandeja; nada sale sin aprobación en el panel.
require __DIR__ . '/../../formulario-app/bootstrap.php';

use function Tegia\Formulario\{configuracion, pdo, registrar};
use Tegia\Formulario\{AgentesApi, BandejaDatos, PanelDatos};

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

$metodo = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
try {
    if (!in_array($metodo, ['GET', 'POST'], true)) {
        $r = ['codigo' => 405, 'json' => ['error' => 'metodo_no_permitido']];
    } else {
        $cfg = configuracion();
        $ipH = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) $cfg['secreto_ip']);
        $cuerpo = $metodo === 'POST' ? (string) file_get_contents('php://input', false, null, 0, 250000) : '';
        $api = new AgentesApi(new BandejaDatos(pdo()), new PanelDatos(pdo()));
        $r = $api->atender($metodo, $_GET, $cuerpo, (string) ($_SERVER['HTTP_X_TEGIA_TOKEN'] ?? ''), $ipH);
    }
} catch (\Throwable $e) {
    registrar('agentes_error', ['clase' => $e::class]);
    $r = ['codigo' => 500, 'json' => ['error' => 'error_interno']];
}
http_response_code($r['codigo']);
echo json_encode($r['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
