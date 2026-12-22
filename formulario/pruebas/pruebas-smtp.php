<?php
declare(strict_types=1);

// Pruebas del envío por SMTP (Hostinger): php formulario/pruebas/pruebas-smtp.php
// Servidor SMTP simulado: no se conecta a nada ni envía nada real.

namespace Tegia\Formulario;

spl_autoload_register(static function (string $c): void {
    $f = __DIR__ . '/../app/src/' . substr($c, strlen(__NAMESPACE__) + 1) . '.php';
    if (str_starts_with($c, __NAMESPACE__ . '\\') && is_file($f)) require $f;
});

$fallas = 0; $total = 0;
function ok(bool $c, string $n): void { global $fallas, $total; $total++; if (!$c) { $fallas++; echo "  FALLA  {$n}\n"; } else { echo "  ok     {$n}\n"; } }

/** Servidor falso: responde según la orden recibida y guarda la conversación. */
function servidor(array &$charla, array $fallar = []): callable
{
    return static function () use (&$charla, $fallar): array {
        $cola = ["220 smtp listo\r\n"];
        $enDatos = false;
        $escribir = static function (string $d) use (&$charla, &$cola, &$enDatos, $fallar): void {
            $charla[] = $d;
            if ($enDatos) { $enDatos = false; $cola[] = ($fallar['DATOS'] ?? "250 aceptado\r\n"); return; }
            $orden = strtoupper(strtok($d, " \r\n:"));
            $r = match (true) {
                isset($fallar[$orden]) => $fallar[$orden],
                $orden === 'EHLO' => "250-smtp.hostinger.com\r\n250-AUTH LOGIN PLAIN\r\n250 SIZE 52428800\r\n",
                $orden === 'AUTH' => "334 VXNlcm5hbWU6\r\n",
                $orden === 'MAIL', $orden === 'RCPT' => "250 ok\r\n",
                $orden === 'DATA' => "354 adelante\r\n",
                $orden === 'QUIT' => "221 chao\r\n",
                count($charla) === 3 => "334 UGFzc3dvcmQ6\r\n",
                count($charla) === 4 => "235 autenticado\r\n",
                default => "500 ?\r\n",
            };
            if ($orden === 'DATA') { $enDatos = true; }
            foreach (preg_split('/(?<=\r\n)/', $r, -1, PREG_SPLIT_NO_EMPTY) as $l) { $cola[] = $l; }
        };
        $leer = static function () use (&$cola): string { return (string) array_shift($cola); };
        return [$escribir, $leer, static function (): void {}];
    };
}

function cfg(): array
{
    return ['smtp_servidor' => 'smtp.hostinger.com', 'smtp_puerto' => 465, 'smtp_usuario' => 'info@tegialegal.com', 'smtp_clave' => 'Clave-de-prueba-1',
        'sendgrid_clave' => '', 'remitente_envio' => 'info@tegialegal.com', 'remitente' => 'info@tegialegal.com', 'remitente_nombre' => 'Tegia Legal',
        'responder_a' => 'info@tegialegal.com', 'aviso_para' => 'mariaramirez@tegialegal.com', 'url_confirmar' => 'https://www.tegialegal.com/formulario/confirmar.php',
        'url_politica' => 'https://www.tegialegal.com/politica-de-tratamiento-de-datos', 'telefono' => '+57 304 683 0354', 'whatsapp' => 'https://wa.me/573046830354'];
}

/** Partes decodificadas de un mensaje MIME. */
function partes(string $datos): array
{
    [$cab, $cuerpo] = explode("\r\n\r\n", $datos, 2);
    preg_match('/boundary="([^"]+)"/', $cab, $m);
    $r = ['cabeceras' => $cab];
    foreach (explode('--' . $m[1], $cuerpo) as $p) {
        if (preg_match('/Content-Type: (text\/\w+);.*?\r\n\r\n(.*)$/s', $p, $x)) {
            $r[$x[1]] = base64_decode(str_replace("\r\n", '', trim($x[2])));
        }
    }
    return $r;
}

echo "Mensaje MIME\n";
$cuerpo = ['personalizations' => [['to' => [['email' => 'laura@ejemplo.com', 'name' => 'Laura Gómez']]]],
    'from' => ['email' => 'info@tegialegal.com', 'name' => 'Tegia Legal'], 'reply_to' => ['email' => 'info@tegialegal.com'],
    'subject' => 'Guía práctica: 5 puntos que tu empresa debe revisar por la Reforma Laboral',
    'content' => [['type' => 'text/plain', 'value' => "Hola Laura:\n.línea con punto"], ['type' => 'text/html', 'value' => '<p>Hola</p><a clicktracking="off" href="https://x">Darme de baja</a>']],
    'headers' => ['List-Unsubscribe' => '<https://www.tegialegal.com/formulario/baja.php?c=1&f=a>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', "X-Malo\r\nBcc" => 'x', 'X-Inyeccion' => "a\r\nBcc: otro@ejemplo.com"],
    'tracking_settings' => ['open_tracking' => ['enable' => true]], 'categories' => ['secuencia-guia']];
$m = Smtp::mensaje($cuerpo, 'Sun, 06 Dec 2026 19:00:00 -0500', 'abc');
$p = partes($m['datos']);
ok($m['de'] === 'info@tegialegal.com' && $m['para'] === 'laura@ejemplo.com', 'remitente y destinatario del sobre');
ok(str_contains($p['cabeceras'], "From: Tegia Legal <info@tegialegal.com>\r\n"), 'From con el nombre Tegia Legal');
ok(str_contains($p['cabeceras'], "Reply-To: <info@tegialegal.com>\r\n"), 'las respuestas van a info@');
ok(str_contains($p['cabeceras'], 'To: =?UTF-8?B?' . base64_encode('Laura Gómez') . '?= <laura@ejemplo.com>'), 'nombre con tilde codificado (RFC 2047)');
preg_match('/^Subject: (.*?)\r\n(?! )/ms', $p['cabeceras'], $s);
ok(iconv_mime_decode('Subject: ' . $s[1], 0, 'UTF-8') === 'Subject: ' . $cuerpo['subject'] && max(array_map('strlen', explode("\r\n", $s[1]))) <= 76, 'asunto con tildes, codificado y en líneas de 76 columnas como máximo');
ok(str_contains($p['cabeceras'], "List-Unsubscribe: <https://www.tegialegal.com/formulario/baja.php?c=1&f=a>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n"), 'conserva las cabeceras de baja con un clic');
ok(preg_match('/^Bcc/mi', $p['cabeceras']) === 0 && !str_contains($p['cabeceras'], 'X-Malo') && str_contains($p['cabeceras'], 'X-Inyeccion: a  Bcc: otro@ejemplo.com'), 'no se pueden inyectar cabeceras');
ok(str_contains($p['cabeceras'], 'Message-ID: <abc@tegialegal.com>') && str_contains($p['cabeceras'], 'Date: Sun, 06 Dec 2026'), 'Message-ID del dominio y fecha');
ok($p['text/plain'] === "Hola Laura:\n.línea con punto" && $p['text/html'] === '<p>Hola</p><a href="https://x">Darme de baja</a>', 'texto y HTML intactos en UTF-8 (sin el atributo de SendGrid)');
ok(max(array_map('strlen', explode("\r\n", $m['datos']))) <= 998, 'ninguna línea pasa del límite SMTP');

echo "Conversación SMTP\n";
$charla = [];
$smtp = new Smtp(cfg(), servidor($charla));
$correo = new Correo(cfg(), $smtp->transporte());
$enviado = $correo->secuencia(['contacto_id' => 7, 'nombre' => 'Laura Gómez', 'correo' => 'laura@ejemplo.com', 'paso' => 'guia'],
    'https://www.tegialegal.com/formulario/baja.php?c=7&f=0123', ['List-Unsubscribe' => '<https://www.tegialegal.com/formulario/baja.php?c=7&f=0123>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
ok($enviado === true, 'la secuencia se envía por SMTP');
ok($charla[0] === "EHLO tegialegal.com\r\n" && $charla[1] === "AUTH LOGIN\r\n", 'saluda y se autentica');
ok($charla[2] === base64_encode('info@tegialegal.com') . "\r\n" && $charla[3] === base64_encode('Clave-de-prueba-1') . "\r\n", 'usuario y clave del buzón info@');
ok($charla[4] === "MAIL FROM:<info@tegialegal.com>\r\n" && $charla[5] === "RCPT TO:<laura@ejemplo.com>\r\n", 'sobre: de info@ para la persona');
$datos = $charla[7];
ok(str_ends_with($datos, "\r\n.\r\n") && $charla[8] === "QUIT\r\n", 'termina DATA y cierra');
$p = partes(substr($datos, 0, -3));
ok(str_contains($p['text/html'], 'GUÍA PRÁCTICA') && str_contains($p['text/html'], 'Laura, 5 puntos que tu empresa debe revisar'), 'llega la plantilla aprobada (etiqueta y título)');
ok(str_contains($p['text/html'], 'TEGIA LEGAL') && str_contains($p['text/html'], '>info@tegialegal.com</a>') && str_contains($p['text/html'], '>+57 304 683 0354</a>') && str_contains($p['text/html'], 'Darme de baja'), 'pie nuevo con marca, WhatsApp, info@ y la baja');
ok(str_contains($p['text/html'], 'linkedin.com/company/tegialegal') && str_contains($p['text/html'], 'Política de tratamiento de datos'), 'el pie lleva las redes y la política');
ok(str_contains($p['cabeceras'], "Reply-To: <info@tegialegal.com>"), 'responder lleva a info@');

$charla = [];
$sinClave = cfg(); unset($sinClave['sendgrid_clave']);
set_error_handler(static function (int $n, string $m): bool { throw new \ErrorException($m, 0, $n); });
try { $okSin = (new Correo($sinClave, (new Smtp($sinClave, servidor($charla)))->transporte()))->confirmacion(['nombre' => 'Laura', 'correo' => 'laura@ejemplo.com', 'token' => 't']); } catch (\ErrorException) { $okSin = false; }
restore_error_handler();
ok($okSin === true, 'funciona sin clave de SendGrid en la configuración (sin avisos de PHP)');

$charla = [];
ok((new Smtp(cfg(), servidor($charla)))->probarAcceso() === true && $charla[4] === "QUIT\r\n" && count($charla) === 5, 'probarAcceso: inicia sesión y sale sin enviar nada');
$cola = ["220 listo\r\n", "250 hola\r\n", "334 u\r\n", "334 p\r\n", "535 credenciales\r\n"];
$malo = new Smtp(cfg(), static function () use (&$cola): array { return [static function (string $d): void {}, static function () use (&$cola): string { return (string) array_shift($cola); }, static function (): void {}]; });
ok($malo->probarAcceso() === false && str_starts_with((string) $malo->ultimoError, 'smtp 535'), 'probarAcceso: contraseña equivocada devuelve false');

echo "Errores\n";
foreach (['AUTH' => "535 credenciales\r\n", 'RCPT' => "550 no existe\r\n", 'DATOS' => "554 rechazado\r\n"] as $paso => $r) {
    $charla = [];
    $c = new Correo(cfg(), (new Smtp(cfg(), servidor($charla, $paso === 'AUTH' ? [] : [$paso => $r])))->transporte());
    if ($paso === 'AUTH') {
        $c = new Correo(['smtp_clave' => 'mala'] + cfg(), (new Smtp(['smtp_clave' => 'mala'] + cfg(), static function () use (&$charla): array {
            $cola = ["220 listo\r\n", "250 hola\r\n", "334 u\r\n", "334 p\r\n", "535 credenciales\r\n"];
            return [static function (string $d) use (&$charla): void { $charla[] = $d; }, static function () use (&$cola): string { return (string) array_shift($cola); }, static function (): void {}];
        }))->transporte());
    }
    ok($c->confirmacion(['nombre' => 'Laura', 'correo' => 'laura@ejemplo.com', 'token' => 'tok']) === false, "un {$r[0]}{$r[1]}{$r[2]} en {$paso} cuenta como no enviado (se reintenta)");
}
$cerrado = false;
$c = new Correo(cfg(), (new Smtp(cfg(), static function () use (&$cerrado): array {
    return [static function (string $d): void {}, static fn(): string => '', static function () use (&$cerrado): void { $cerrado = true; }];
}))->transporte());
ok($c->confirmacion(['nombre' => 'Laura', 'correo' => 'laura@ejemplo.com', 'token' => 'tok']) === false && $cerrado, 'si el servidor no responde, falla y cierra la conexión');
$llamado = false;
$c = new Correo(cfg(), (new Smtp(cfg(), static function () use (&$llamado): array { $llamado = true; throw new \RuntimeException('x'); }))->transporte());
ok($c->confirmacion(['nombre' => 'Laura', 'correo' => "laura@ejemplo.com>\r\nRCPT TO:<otro@ejemplo.com", 'token' => 't']) === false && !$llamado, 'una dirección inválida no llega a conectarse');

echo "Copias ocultas\n";
$cb = ['personalizations' => [['to' => [['email' => 'laura@ejemplo.com']], 'bcc' => [['email' => 'equipo@tegialegal.com'], ['email' => 'no-es-correo'], ['email' => 'laura@ejemplo.com']]]],
    'from' => ['email' => 'info@tegia-legal.com', 'name' => 'María Camila'], 'subject' => 'Hola', 'content' => [['type' => 'text/plain', 'value' => 'x'], ['type' => 'text/html', 'value' => '<p>x</p>']]];
$mb = Smtp::mensaje($cb);
ok($mb['copias'] === ['equipo@tegialegal.com'] && !str_contains($mb['datos'], 'equipo@tegialegal.com') && !str_contains($mb['datos'], 'Bcc'), 'la copia oculta va solo en el sobre, nunca en los encabezados');
$charla = [];
$rb = (new Smtp(cfg(), servidor($charla)))->transporte()('smtp', [], json_encode($cb));
ok($rb[0] === 202 && in_array("RCPT TO:<laura@ejemplo.com>\r\n", $charla, true) && in_array("RCPT TO:<equipo@tegialegal.com>\r\n", $charla, true), 'el servidor recibe la persona y la copia');

echo "\n" . ($total - $fallas) . " de {$total} pruebas pasaron.\n";
exit($fallas > 0 ? 1 : 0);
