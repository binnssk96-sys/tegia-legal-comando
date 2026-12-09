<?php
declare(strict_types=1);

// Tarea programada (cron de Hostinger, cada 10 minutos): envía los correos de la secuencia que ya vencieron
// y, solo si `prospeccion_activa` está encendida, los de prospección de tandas aprobadas.
// Comando: /usr/bin/php /home/u533514420/domains/tegialegal.com/formulario-app/bin/secuencia.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../bootstrap.php';

use function Tegia\Formulario\{prospeccionEnvio, registrar, secuencia};

try {
    $r = secuencia()->procesar(null, 100);
    if ($r['enviados'] || $r['errores'] || $r['cancelados']) {
        registrar('secuencia', $r);
    }
    echo gmdate('c'), ' ', json_encode($r), PHP_EOL;
    $p = prospeccionEnvio()->procesar();
    if ($p['enviados'] || $p['errores'] || $p['cancelados']) {
        registrar('prospeccion', $p);
    }
    echo gmdate('c'), ' prospeccion ', json_encode($p), PHP_EOL;
} catch (\Throwable $e) {
    registrar('secuencia_error', ['clase' => $e::class]);
    echo gmdate('c'), ' error ', $e::class, PHP_EOL;
    exit(1);
}
