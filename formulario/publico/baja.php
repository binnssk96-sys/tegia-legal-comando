<?php
declare(strict_types=1);

// public_html/formulario/baja.php — darse de baja de los correos de Tegia Legal.
// GET muestra un botón; POST da de baja. Si el POST trae "List-Unsubscribe=One-Click" (botón del gestor de
// correo, RFC 8058) se da de baja sin página. La consulta o el caso de la persona se siguen atendiendo.
require __DIR__ . '/../../formulario-app/bootstrap.php';

use function Tegia\Formulario\{baja, cabecerasSinCache, registrar, repositorio};
use Tegia\Formulario\Correo;

cabecerasSinCache();
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Frame-Options: DENY');

$c = (string) ($_GET['c'] ?? '');
$firma = (string) ($_GET['f'] ?? '');
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$unClic = $metodo === 'POST' && (($_POST['List-Unsubscribe'] ?? '') === 'One-Click');

try {
    $contacto = baja()->valida($c, $firma);
    if ($contacto === null) {
        $estado = 'invalida';
    } elseif ($metodo === 'POST') {
        repositorio()->revocarCorreos($contacto, gmdate('Y-m-d H:i:s'));
        registrar('baja', ['contacto' => $contacto, 'un_clic' => $unClic]);
        $estado = 'hecha';
    } else {
        $estado = 'pedir';
    }
} catch (\Throwable $e) {
    registrar('baja_error', ['clase' => $e::class]);
    $estado = 'error';
}

if ($unClic) {
    http_response_code($estado === 'hecha' ? 200 : 400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $estado === 'hecha' ? 'Baja registrada' : 'Enlace no válido';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
$mensajes = [
    'pedir'    => ['¿Quieres dejar de recibir nuestros correos?', 'Si confirmas, no te enviaremos más contenidos ni invitaciones. Si tienes una consulta o un caso abierto con nosotros, lo seguiremos atendiendo igual.'],
    'hecha'    => ['Listo, ya no recibirás nuestros correos', 'Registramos tu baja. Si cambias de opinión, puedes volver a suscribirte desde tegialegal.com.'],
    'invalida' => ['Enlace no válido', 'No pudimos identificar tu suscripción. Escríbenos a info@tegialegal.com con el asunto "Baja" y lo resolvemos.'],
    'error'    => ['Algo salió mal', 'No pudimos registrar tu baja. Intenta de nuevo en unos minutos o escríbenos a info@tegialegal.com con el asunto "Baja".'],
];
[$titulo, $texto] = $mensajes[$estado];
$e = [Correo::class, 'e'];
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($titulo) ?> — Tegia Legal</title>
<style>
  body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f5f8f6;font-family:Montserrat,-apple-system,"Segoe UI",Arial,sans-serif;color:#11150f;padding:24px;box-sizing:border-box}
  main{background:#fff;border:1px solid #e5ece8;border-radius:16px;padding:36px 32px;max-width:460px;width:100%;box-sizing:border-box}
  h1{font-size:22px;margin:0 0 12px;letter-spacing:-.01em}
  p{color:#3d4543;line-height:1.6;margin:0 0 20px}
  button,a.btn{display:inline-block;background:#2a5c44;color:#fff;border:0;border-radius:10px;padding:13px 22px;font:600 15px/1 inherit;font-family:inherit;cursor:pointer;text-decoration:none}
  button:hover,a.btn:hover{background:#1e4433}
  button:focus-visible,a.btn:focus-visible{outline:3px solid #9fe3c1;outline-offset:2px}
  small{display:block;margin-top:24px;color:#919191;font-size:12px}
</style>
</head>
<body>
<main>
  <h1><?= $e($titulo) ?></h1>
  <p><?= $e($texto) ?></p>
  <?php if ($estado === 'pedir'): ?>
    <form method="post" action="?c=<?= $e($c) ?>&amp;f=<?= $e($firma) ?>">
      <button type="submit">Confirmar mi baja</button>
    </form>
  <?php else: ?>
    <a class="btn" href="https://www.tegialegal.com/">Ir a tegialegal.com</a>
  <?php endif; ?>
  <small>Tegia Legal · Responsable del tratamiento: María Camila Ramírez Gómez</small>
</main>
</body>
</html>
