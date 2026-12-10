<?php
declare(strict_types=1);

// Tarea programada (cron de Hostinger, cada 10 minutos): envía los correos de la secuencia que ya vencieron
// avanza los flujos del CRM y, solo si `prospeccion_activa` está encendida, envía los correos del CRM ya aprobados.
// Comando: /usr/bin/php /home/u533514420/domains/tegialegal.com/formulario-app/bin/secuencia.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../bootstrap.php';

use function Tegia\Formulario\{flujos, prospeccionEnvio, registrar, secuencia};

try {
    $r = secuencia()->procesar(null, 100);
    if ($r['enviados'] || $r['errores'] || $r['cancelados']) {
        registrar('secuencia', $r);
    }
    echo gmdate('c'), ' ', json_encode($r), PHP_EOL;
    // Flujos del CRM: avanzan siempre (también con el envío manual); solo dejan correos programados.
    $fl = flujos()->avanzar();
    if (array_sum($fl) > 0) {
        registrar('flujos', $fl);
    }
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
