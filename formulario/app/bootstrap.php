<?php
declare(strict_types=1);

// Arranque del formulario. Vive FUERA de public_html (domains/tegialegal.com/formulario-app/).

namespace Tegia\Formulario;

spl_autoload_register(static function (string $clase): void {
    $prefijo = __NAMESPACE__ . '\\';
    if (str_starts_with($clase, $prefijo)) {
        $archivo = __DIR__ . '/src/' . substr($clase, strlen($prefijo)) . '.php';
        if (is_file($archivo)) {
            require $archivo;
        }
    }
});

/** @return array<string,mixed> */
function configuracion(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $ruta = __DIR__ . '/config.php';
        if (!is_file($ruta)) {
            throw new \RuntimeException('Falta config.php');
        }
        $cfg = require $ruta;
        // Horario de la prospección: el primer correo sale a las 9:00 a. m. (pedido del usuario, 21/12/2026). Hasta las 12:00 para que
        // quepan 900 correos al día (18 pasadas del cron de hasta 60 correos).
        ProspeccionEnvio::fijarVentana(...($cfg['prospeccion_ventana'] ?? ['09:00', '12:00']));
        // Copia del primer correo de cada email del día y resumen diario (pedido del usuario, 22/12/2026).
        $cfg['prospeccion_copias'] ??= ['bsebastian243@gmail.com', 'mariaramirez@tegialegal.com'];
    }
    return $cfg;
}

function registrar(string $codigo, array $ctx = []): void
{
    $cfg = configuracion();
    $linea = gmdate('c') . ' ' . $codigo . ($ctx ? ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE) : '') . "\n";
    @file_put_contents($cfg['archivo_registro'], $linea, FILE_APPEND | LOCK_EX);
}

function pdo(): \PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = configuracion();
        $pdo = new \PDO($cfg['bd_dsn'], $cfg['bd_usuario'], $cfg['bd_clave'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function repositorio(): Repositorio
{
    static $r = null;
    return $r ??= new Repositorio(pdo());
}

function baja(): Baja
{
    $cfg = configuracion();
    return new Baja($cfg['secreto_ip'], $cfg['url_baja'] ?? 'https://www.tegialegal.com/formulario/baja.php');
}

/** Correo con el transporte configurado: 'smtp' (Hostinger, por defecto desde 06/12/2026) o 'sendgrid'. */
function correo(): Correo
{
    $cfg = configuracion();
    $transporte = ($cfg['envio'] ?? 'sendgrid') === 'smtp' ? (new Smtp($cfg))->transporte() : null;
    return new Correo($cfg, $transporte);
}

function secuencia(): Secuencia
{
    $cfg = configuracion();
    return new Secuencia(repositorio(), correo(), baja(), $cfg, null, __NAMESPACE__ . '\\registrar');
}

/**
 * Prospección desde info@tegia-legal.com. Sin `prospeccion_clave` en config.php no hay transporte y nada sale solo;
 * aun con clave, el envío automático exige `prospeccion_activa` = true y tandas aprobadas en el panel.
 */
function prospeccionEnvio(): ProspeccionEnvio
{
    $cfg = configuracion();
    $transporte = !empty($cfg['prospeccion_clave']) ? (new Smtp([
        'smtp_servidor' => $cfg['smtp_servidor'] ?? 'smtp.hostinger.com', 'smtp_puerto' => $cfg['smtp_puerto'] ?? 465,
        'smtp_usuario' => $cfg['prospeccion_remitente'] ?? 'info@tegia-legal.com', 'smtp_clave' => $cfg['prospeccion_clave'],
    ]))->transporte() : null;
    return new ProspeccionEnvio(new ProspeccionDatos(pdo()), new Cifrado($cfg['clave_cifrado']), $cfg, $transporte, null, __NAMESPACE__ . '\\registrar');
}

/** Motor de los flujos del CRM: deja programados los pasos que tocan (no envía). */
function flujos(): Flujos
{
    $cfg = configuracion();
    return new Flujos(new ProspeccionDatos(pdo()), new Cifrado($cfg['clave_cifrado']));
}

function formulario(): Formulario
{
    $cfg = configuracion();
    $f = new Formulario(
        $cfg,
        repositorio(),
        correo(),
        new Cifrado($cfg['clave_cifrado']),
        null,
        null,
        __NAMESPACE__ . '\\registrar',
    );
    // Al confirmar la suscripción: se programa la secuencia y la bienvenida sale de una vez.
    $f->alConfirmar(static function (int $contacto): void {
        $s = secuencia();
        $s->programar($contacto);
        $s->procesar($contacto);
    });
    return $f;
}

/** Cabeceras comunes: nada se guarda en caché (ni LiteSpeed ni la CDN). */
function cabecerasSinCache(): void
{
    header('Cache-Control: no-store, private');
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}
