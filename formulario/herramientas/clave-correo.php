<?php
declare(strict_types=1);

use Tegia\Formulario\{Correo, PanelDatos, Smtp};
use function Tegia\Formulario\pdo;

// Página temporal de UN SOLO USO para que la usuaria escriba la contraseña de info@tegialegal.com directamente en el
// servidor (nunca pasa por el chat ni por el repositorio). Se sube a una carpeta de nombre aleatorio en public_html;
// la dirección es el secreto. Vence en VENCE (hora Unix) y admite 5 intentos.
// Al acertar: comprueba el acceso por SMTP, cambia config.php para que el sitio envíe desde info@, manda un correo de
// muestra (y un enlace nuevo del panel si aún no está configurado) y SE BORRA sola junto con su carpeta.

const VENCE = 0; // __VENCE__
const INTENTOS_MAX = 5;
const CORREO = 'info@tegialegal.com';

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
        . '<p style="margin:0 0 6px;font-size:11px;letter-spacing:2px;font-weight:700;color:#2a5c44">TEGIA LEGAL · CORREO DEL SITIO</p>'
        . '<h1 style="margin:0 0 16px;font-size:21px;color:#111312">' . htmlspecialchars($titulo) . '</h1>' . $cuerpo . '</main></body></html>';
    exit;
}

if (time() > VENCE) {
    borrarme($contador);
    pagina(404, 'Enlace vencido', '<p>Este enlace ya no funciona. Pide uno nuevo.</p>');
}

$formulario = static fn(string $aviso = ''): string => $aviso
    . '<p style="line-height:1.55">Escribe la contraseña del buzón <strong>' . CORREO . '</strong>. Se guarda solo en el servidor, para que los correos del sitio salgan desde esa dirección.</p>'
    . '<form method="post" autocomplete="off">'
    . '<label for="c" style="display:block;font-size:13px;font-weight:700;margin:16px 0 6px">Contraseña de ' . CORREO . '</label>'
    . '<input id="c" name="clave" type="password" required autocomplete="off" style="box-sizing:border-box;width:100%;padding:12px;border:1px solid #b3c6be;border-radius:8px;font-size:16px">'
    . '<button type="submit" style="margin-top:16px;width:100%;padding:13px;border:0;border-radius:10px;background:#2a5c44;color:#fff;font-size:15px;font-weight:700">Guardar y probar</button>'
    . '</form><p style="font-size:12px;color:#6f7673;margin-top:16px">Esta página funciona una sola vez y se borra al terminar. Si cambias esta contraseña más adelante en hPanel, los correos del sitio dejarán de salir hasta que se vuelva a guardar.</p>';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    pagina(200, 'Conectar info@tegialegal.com', $formulario());
}

// Intentos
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
$prueba = ['smtp_usuario' => CORREO, 'smtp_clave' => $clave] + $cfg;
$smtp = new Smtp($prueba);
if ($clave === '' || !$smtp->probarAcceso()) {
    $quedan = INTENTOS_MAX - $n;
    pagina(200, 'Conectar info@tegialegal.com', $formulario(
        '<p style="background:#fbeaea;color:#8a1c1c;padding:10px 12px;border-radius:8px">Hostinger no aceptó esa contraseña. Te quedan ' . $quedan . ' intentos.</p>'
    ));
}

// Guardar: el sitio envía y recibe respuestas en info@
$cfg['smtp_usuario'] = CORREO;
$cfg['smtp_clave'] = $clave;
$cfg['remitente_envio'] = CORREO;
$cfg['remitente'] = CORREO;
$cfg['responder_a'] = CORREO;
$cfg['correo_baja'] = CORREO;
$panelNuevo = false;
$token = null;
if (!(new PanelDatos(pdo()))->hayUsuarios()) {
    $token = bin2hex(random_bytes(32));
    $cfg['panel_config_token_sha256'] = hash('sha256', $token);
    $cfg['panel_config_expira'] = (new DateTimeImmutable('+48 hours', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    $panelNuevo = true;
}
$php = "<?php\n// config.php del formulario y del panel. NUNCA al repositorio. Ajustado por clave-correo.php el "
    . date('Y-m-d H:i') . ".\n\nreturn " . var_export($cfg, true) . ";\n";
$tmp = $ruta . '.nuevo';
if (file_put_contents($tmp, $php, LOCK_EX) === false || !rename($tmp, $ruta)) {
    pagina(500, 'No se pudo guardar', '<p>La contraseña es correcta, pero no se pudo guardar. Avísale a Claude.</p>');
}
chmod($ruta, 0600);
if (function_exists('opcache_invalidate')) {
    opcache_invalidate($ruta, true);
}

// Muestra real desde info@ (y enlace del panel si hace falta)
$correo = new Correo($cfg, (new Smtp($cfg))->transporte());
$destino = (string) ($cfg['panel_correo'] ?? CORREO);
$muestra = $correo->secuencia(['contacto_id' => 0, 'nombre' => (string) ($cfg['panel_nombre'] ?? 'Tegia Legal'), 'correo' => $destino, 'paso' => 'bienvenida'],
    'https://www.tegialegal.com/formulario/baja.php?c=0&f=muestra', []);
$panel = null;
if ($panelNuevo) {
    $vence = (new DateTimeImmutable($cfg['panel_config_expira'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y \a \l\a\s g:i a');
    $panel = $correo->enlacePanel($destino, (string) $cfg['panel_nombre'], 'https://www.tegialegal.com/panel/?accion=configurar&t=' . $token, $vence);
}
borrarme($contador);
pagina(200, 'Listo', '<p style="line-height:1.55">La contraseña quedó guardada y Hostinger la aceptó. Desde ahora los correos del sitio salen de <strong>'
    . CORREO . '</strong> y las respuestas llegan ahí mismo.</p>'
    . '<p style="line-height:1.55">' . ($muestra ? 'Te envié un correo de muestra a ' . htmlspecialchars($destino) . '.' : 'No se pudo enviar el correo de muestra; avísale a Claude.')
    . ($panel === null ? '' : ($panel ? ' También te llegó un enlace nuevo para configurar el panel.' : ' No se pudo enviar el enlace del panel; avísale a Claude.')) . '</p>'
    . '<p style="font-size:12px;color:#6f7673">Esta página ya se borró. Puedes cerrarla.</p>');
