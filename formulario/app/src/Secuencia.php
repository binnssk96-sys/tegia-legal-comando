<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Secuencia para suscriptores que confirmaron su correo (opción B):
 * bienvenida (al confirmar) → guía (12 h, en horario) → cómo trabajamos (día 7) → oferta (día 14).
 * Reglas: solo a quien tiene la autorización de correos confirmada y no revocada, que no rebotó ni marcó spam;
 * los pasos con horario esperan a la ventana de la Ley 2300; máximo un correo comercial cada 7 días.
 */
final class Secuencia
{
    private const MAX_INTENTOS = 3;

    /** @var callable():DateTimeImmutable */
    private $reloj;
    /** @var callable(string,array<string,scalar>):void */
    private $registro;

    public function __construct(
        private Repositorio $repo,
        private Correo $correo,
        private Baja $baja,
        private array $cfg,
        ?callable $reloj = null,
        ?callable $registro = null,
    ) {
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->registro = $registro ?? static function (string $c, array $x): void {};
    }

    public function activa(): bool
    {
        return ($this->cfg['secuencia_activa'] ?? false) === true;
    }

    /** Se llama cuando la persona confirma su suscripción. */
    public function programar(int $contactoId): void
    {
        $ahora = ($this->reloj)();
        foreach (Plantillas::PASOS as $paso => $def) {
            $cuando = $ahora->add(new DateInterval($def['espera']));
            if ($def['horario']) {
                $cuando = Calendario::siguientePermitido($cuando);
            }
            $this->repo->programarEnvio($contactoId, $paso, $def['comercial'], self::f($cuando), self::f($ahora));
        }
    }

    /**
     * Envía lo que esté vencido. La llama el cron cada 10 minutos (y la página de confirmación para la bienvenida).
     * @return array{activa:bool,enviados:int,cancelados:int,reprogramados:int,errores:int}
     */
    public function procesar(?int $soloContacto = null, int $limite = 50): array
    {
        $r = ['activa' => $this->activa(), 'enviados' => 0, 'cancelados' => 0, 'reprogramados' => 0, 'errores' => 0];
        if (!$r['activa']) {
            return $r;
        }
        $ahora = ($this->reloj)();
        foreach ($this->repo->enviosPendientes(self::f($ahora), $limite, $soloContacto) as $e) {
            $id = (int) $e['id'];
            $contacto = (int) $e['contacto_id'];
            $def = Plantillas::PASOS[$e['paso']] ?? null;
            if ($def === null || $e['suprimido_en'] !== null || $e['confirmada_en'] === null) {
                $this->repo->marcarEnvio($id, 'cancelado', self::f($ahora));
                $r['cancelados']++;
                continue;
            }
            if ($def['horario'] && !Calendario::permitido($ahora)) {
                $this->repo->reprogramarEnvio($id, self::f(Calendario::siguientePermitido($ahora)));
                $r['reprogramados']++;
                continue;
            }
            if ((int) $e['comercial'] === 1 && ($ultimo = $this->repo->ultimoComercialEnviado($contacto)) !== null) {
                $libre = (new DateTimeImmutable($ultimo, new DateTimeZone('UTC')))->modify('+7 days');
                if ($libre > $ahora) {
                    $this->repo->reprogramarEnvio($id, self::f(Calendario::siguientePermitido($libre)));
                    $r['reprogramados']++;
                    continue;
                }
            }
            $ok = $this->correo->secuencia(
                ['contacto_id' => $contacto, 'nombre' => (string) $e['nombre'], 'correo' => (string) $e['correo'], 'paso' => (string) $e['paso']],
                $this->baja->enlace($contacto),
                $this->baja->cabeceras($contacto, (string) ($this->cfg['correo_baja'] ?? 'info@tegialegal.com'))
            );
            if ($ok) {
                $this->repo->marcarEnvio($id, 'enviado', self::f($ahora));
                $r['enviados']++;
            } else {
                $this->repo->falloEnvio($id, self::MAX_INTENTOS);
                ($this->registro)('secuencia_fallo', ['envio' => $id]);
                $r['errores']++;
            }
        }
        return $r;
    }

    private static function f(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
