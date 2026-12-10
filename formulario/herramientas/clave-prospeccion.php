<?php
declare(strict_types=1);

use Tegia\Formulario\{ProspeccionEnvio, Smtp};

// Página temporal de UN SOLO USO para guardar en el servidor la contraseña de info@tegia-legal.com (el buzón del CRM).
// La contraseña nunca pasa por el chat ni por el repositorio. Se sube a una carpeta de nombre aleatorio en public_html;
// la dirección es el secreto. Vence en VENCE (hora Unix) y admite 5 intentos.
// Al acertar: comprueba el acceso por SMTP, guarda prospeccion_clave y enciende el envío automático (que igual solo
// manda lo que el panel tenga aprobado), envía un correo INTERNO de prueba a info@tegialegal.com y SE BORRA sola.

const VENCE = 0; // __VENCE__
const INTENTOS_MAX = 5;
const CORREO = 'info@tegia-legal.com';
const PRUEBA = 'info@tegialegal.com';

$app = __DIR__ . '/../../formulario-app';
$contador = __DIR__ . '/intentos.txt';

function borrarme(string $contador): void
{
    @unlink($contador);
    @unlink(__FILE__);
    @rmdir(__DIR__);
}

function pagina(int $codigo, string $titulo, string $cuerpo): never
{
    http_response_code($codigo);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . htmlspecialchars($titulo) . ' · Tegia Legal</title></head>'
        . '<body style="margin:0;background:#f2f5f3;font-family:Arial,sans-serif;color:#3d4543">'
        . '<main style="max-width:460px;margin:48px auto;background:#fff;border-radius:14px;padding:28px 24px;border-top:6px solid #2a5c44">'
        . '<p style="margin:0 0 6px;font-size:11px;letter-spacing:2px;font-weight:700;color:#2a5c44">TEGIA LEGAL · CORREO DEL CRM</p>'
        . '<h1 style="margin:0 0 16px;font-size:21px;color:#111312">' . htmlspecialchars($titulo) . '</h1>' . $cuerpo . '</main></body></html>';
    exit;
}

if (time() > VENCE) {
    borrarme($contador);
    pagina(404, 'Enlace vencido', '<p>Este enlace ya no funciona. Pide uno nuevo.</p>');
}

$formulario = static fn(string $aviso = ''): string => $aviso
    . '<p style="line-height:1.55">Escribe la contraseña del buzón <strong>' . CORREO . '</strong>. Se guarda solo en el servidor, para que el CRM envíe solo los correos que el panel tenga aprobados.</p>'
    . '<form method="post" autocomplete="off">'
    . '<label for="c" style="display:block;font-size:13px;font-weight:700;margin:16px 0 6px">Contraseña de ' . CORREO . '</label>'
    . '<input id="c" name="clave" type="password" required autocomplete="off" style="box-sizing:border-box;width:100%;padding:12px;border:1px solid #b3c6be;border-radius:8px;font-size:16px">'
    . '<button type="submit" style="margin-top:16px;width:100%;padding:13px;border:0;border-radius:10px;background:#2a5c44;color:#fff;font-size:15px;font-weight:700">Guardar y probar</button>'
    . '</form><p style="font-size:12px;color:#6f7673;margin-top:16px">Esta página funciona una sola vez y se borra al terminar. Guardar la contraseña no envía nada a ninguna empresa: solo salen los envíos que apruebes en el CRM. Si más adelante cambias esta contraseña en hPanel, el envío se detiene hasta que se vuelva a guardar.</p>';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    pagina(200, 'Conectar ' . CORREO, $formulario());
}

$n = (int) @file_get_contents($contador) + 1;
file_put_contents($contador, (string) $n, LOCK_EX);
if ($n > INTENTOS_MAX) {
    borrarme($contador);
    pagina(410, 'Demasiados intentos', '<p>Por seguridad, esta página se borró. Pide un enlace nuevo.</p>');
}

$clave = (string) ($_POST['clave'] ?? '');
require $app . '/bootstrap.php';

$ruta = $app . '/config.php';
$cfg = require $ruta;
$smtp = new Smtp([
    'smtp_servidor' => $cfg['smtp_servidor'] ?? 'smtp.hostinger.com', 'smtp_puerto' => $cfg['smtp_puerto'] ?? 465,
    'smtp_usuario' => CORREO, 'smtp_clave' => $clave,
]);
if ($clave === '' || !$smtp->probarAcceso()) {
    $quedan = INTENTOS_MAX - $n;
    pagina(200, 'Conectar ' . CORREO, $formulario(
        '<p style="background:#fbeaea;color:#8a1c1c;padding:10px 12px;border-radius:8px">Hostinger no aceptó esa contraseña. Te quedan ' . $quedan . ' intentos.</p>'
    ));
}

$cfg['prospeccion_clave'] = $clave;
$cfg['prospeccion_remitente'] = CORREO;
$cfg['prospeccion_activa'] = true;
$php = "<?php\n// config.php del formulario y del panel. NUNCA al repositorio. Ajustado por clave-prospeccion.php el "
    . date('Y-m-d H:i') . ".\n\nreturn " . var_export($cfg, true) . ";\n";
$tmp = $ruta . '.nuevo';
if (file_put_contents($tmp, $php, LOCK_EX) === false || !rename($tmp, $ruta)) {
    @unlink($tmp);
    pagina(500, 'No se pudo guardar', '<p>La contraseña es correcta, pero no se pudo guardar. Avísale a Claude.</p>');
}
chmod($ruta, 0600);
if (function_exists('opcache_invalidate')) {
    opcache_invalidate($ruta, true);
}

// Correo interno de prueba: de info@tegia-legal.com a info@tegialegal.com (no va a ninguna empresa).
$texto = "Hola,\n\nEste es un correo interno de prueba del CRM de Tegia Legal. Si te llegó, el buzón " . CORREO
    . " quedó conectado y el CRM puede enviar los correos que apruebes en el panel.\n\nNo hay que responderlo.";
try {
    [$estado] = ($smtp->transporte())('smtp', [], json_encode(
        ProspeccionEnvio::mensaje($cfg, PRUEBA, 'Prueba interna del CRM (' . CORREO . ')', $texto, 'interno', bin2hex(random_bytes(16))),
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    ));
} catch (\Throwable) {
    $estado = 0;
}
borrarme($contador);
pagina(200, 'Listo', '<p style="line-height:1.55">Hostinger aceptó la contraseña y quedó guardada en el servidor. El envío automático del CRM quedó encendido: '
    . 'solo saldrán los envíos que apruebes en el panel, dentro del horario de la Ley 2300.</p>'
    . '<p style="line-height:1.55">' . ($estado === 202 ? 'Te envié un correo interno de prueba desde ' . CORREO . ' a ' . PRUEBA . '.' : 'No se pudo enviar el correo de prueba; avísale a Claude.') . '</p>'
    . '<p style="font-size:12px;color:#6f7673">Esta página ya se borró. Puedes cerrarla.</p>');
