<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Registro de eventos de SendGrid (Event Webhook firmado).
 * - Verifica la firma ECDSA de cada envío de SendGrid: nadie más puede inventar eventos.
 * - Guarda lo mínimo: tipo, categoría, fecha y contacto. No guarda IP ni navegador de quien abre el correo.
 * - Rebote definitivo, queja de spam o baja → el contacto deja de recibir correos de marketing.
 */
final class Eventos
{
    private const SUPRIMEN = ['bounce', 'spamreport', 'unsubscribe', 'group_unsubscribe'];
    private const REVOCAN = ['spamreport', 'unsubscribe', 'group_unsubscribe'];
    private const VENTANA_S = 600;   // la firma no puede tener más de 10 minutos

    /** @var callable():DateTimeImmutable */
    private $reloj;

    public function __construct(private Repositorio $repo, private string $clavePublicaB64, ?callable $reloj = null)
    {
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function firmaValida(string $cuerpo, string $firmaB64, string $marcaTiempo): bool
    {
        if ($this->clavePublicaB64 === '' || $firmaB64 === '' || !ctype_digit($marcaTiempo)) {
            return false;
        }
        if (abs(($this->reloj)()->getTimestamp() - (int) $marcaTiempo) > self::VENTANA_S) {
            return false;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($this->clavePublicaB64, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $firma = base64_decode($firmaB64, true);
        $clave = openssl_pkey_get_public($pem);
        if ($firma === false || $clave === false) {
            return false;
        }
        return openssl_verify($marcaTiempo . $cuerpo, $firma, $clave, OPENSSL_ALGO_SHA256) === 1;
    }

    /** @return array{guardados:int,repetidos:int,suprimidos:int} */
    public function procesar(string $cuerpo): array
    {
        $r = ['guardados' => 0, 'repetidos' => 0, 'suprimidos' => 0];
        $lista = json_decode($cuerpo, true);
        if (!is_array($lista)) {
            return $r;
        }
        $ahora = ($this->reloj)()->format('Y-m-d H:i:s');
        foreach ($lista as $ev) {
            if (!is_array($ev) || !isset($ev['event'], $ev['sg_event_id'], $ev['email'])) {
                continue;
            }
            $tipo = (string) $ev['event'];
            $contacto = $this->repo->contactoPorCorreo((string) $ev['email']);
            $categoria = is_array($ev['category'] ?? null) ? (string) ($ev['category'][0] ?? '') : (string) ($ev['category'] ?? '');
            $detalle = match ($tipo) {
                'click' => (string) ($ev['url'] ?? ''),
                'bounce', 'dropped', 'deferred' => self::sinCorreos((string) ($ev['reason'] ?? $ev['response'] ?? '')),
                default => '',
            };
            $ocurrido = gmdate('Y-m-d H:i:s', (int) ($ev['timestamp'] ?? time()));
            $nuevo = $this->repo->guardarEvento((string) $ev['sg_event_id'], isset($ev['sg_message_id']) ? (string) $ev['sg_message_id'] : null,
                $contacto, mb_substr($tipo, 0, 30), mb_substr($categoria, 0, 60) ?: null, mb_substr($detalle, 0, 255) ?: null, $ocurrido, $ahora);
            if (!$nuevo) {
                $r['repetidos']++;
                continue;
            }
            $r['guardados']++;
            // Un "bounce" de tipo "blocked" es temporal (el servidor rechazó por ahora): no suprime.
            $definitivo = $tipo !== 'bounce' || (($ev['type'] ?? 'bounce') !== 'blocked');
            if ($contacto !== null && in_array($tipo, self::SUPRIMEN, true) && $definitivo) {
                $this->repo->suprimir($contacto, $tipo, $ahora);
                if (in_array($tipo, self::REVOCAN, true)) {
                    $this->repo->revocarCorreos($contacto, $ahora);
                }
                $r['suprimidos']++;
            }
        }
        return $r;
    }

    /** Los motivos de rebote a veces repiten la dirección: se quita para no guardar datos personales de más. */
    private static function sinCorreos(string $t): string
    {
        return (string) preg_replace('/[^\s<>"]+@[^\s<>"]+/', '[correo]', $t);
    }
}
