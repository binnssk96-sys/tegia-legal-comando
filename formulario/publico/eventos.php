<?php
declare(strict_types=1);

// public_html/formulario/eventos.php — recibe los eventos de SendGrid (Event Webhook firmado).
// Sin firma válida responde 403 y no guarda nada.
require __DIR__ . '/../../formulario-app/bootstrap.php';

use function Tegia\Formulario\{cabecerasSinCache, configuracion, registrar, repositorio};
use Tegia\Formulario\Eventos;

cabecerasSinCache();
header('Content-Type: text/plain; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
$cuerpo = (string) file_get_contents('php://input', false, null, 0, 2_000_000);
try {
    $ev = new Eventos(repositorio(), (string) (configuracion()['sendgrid_webhook_clave_publica'] ?? ''));
    $firma = (string) ($_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE'] ?? '');
    $marca = (string) ($_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP'] ?? '');
    if (!$ev->firmaValida($cuerpo, $firma, $marca)) {
        registrar('eventos_firma_invalida');
        http_response_code(403);
        exit;
    }
    $r = $ev->procesar($cuerpo);
    if ($r['suprimidos']) {
        registrar('eventos_supresion', $r);
    }
    echo 'ok';
} catch (\Throwable $e) {
    registrar('eventos_error', ['clase' => $e::class]);
    http_response_code(500);        // SendGrid reintenta más tarde
}
