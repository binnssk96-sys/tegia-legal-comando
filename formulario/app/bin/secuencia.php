<?php
declare(strict_types=1);

// Tarea programada (cron de Hostinger, cada 10 minutos): envía los correos de la secuencia que ya vencieron.
// Comando: /usr/bin/php /home/u533514420/domains/tegialegal.com/formulario-app/bin/secuencia.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../bootstrap.php';

use function Tegia\Formulario\{registrar, secuencia};

try {
    $r = secuencia()->procesar(null, 100);
    if ($r['enviados'] || $r['errores'] || $r['cancelados']) {
        registrar('secuencia', $r);
    }
    echo gmdate('c'), ' ', json_encode($r), PHP_EOL;
} catch (\Throwable $e) {
    registrar('secuencia_error', ['clase' => $e::class]);
    echo gmdate('c'), ' error ', $e::class, PHP_EOL;
    exit(1);
}
