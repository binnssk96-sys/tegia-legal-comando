<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Motor de los flujos de comunicación del CRM.
 *
 * Un flujo es una serie de pasos: correos (desde info@tegia-legal.com) y tareas para el equipo, con días de espera entre uno y otro.
 * Las empresas se inscriben en tandas; la administradora aprueba la tanda y con eso acepta que cada empresa reciba los pasos
 * del flujo (ya aprobado) mientras no responda. El motor corre en el cron cada 10 minutos y nunca envía: solo deja los correos
 * programados para que ProspeccionEnvio los envíe con todas sus reglas (Ley 2300, uno por semana, cupo del calentamiento).
 *
 * Se detiene solo cuando la empresa responde, se suscribe, se vuelve cliente, pide no más correos o rebota.
 * Si el flujo está en borrador o en pausa, nadie avanza y sus correos programados esperan.
 */
final class Flujos
{
    private const ZONA = 'America/Bogota';

    /** @var callable():DateTimeImmutable */
    private $reloj;

    public function __construct(private ProspeccionDatos $d, private Cifrado $cif, ?callable $reloj = null)
    {
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * @return array{terminadas:int,avanzadas:int,programados:int,tareas:int,detenidas:int}
     */
    public function avanzar(): array
    {
        $r = ['terminadas' => 0, 'avanzadas' => 0, 'programados' => 0, 'tareas' => 0, 'detenidas' => 0];
        $ahora = ($this->reloj)();
        $f = self::f($ahora);
        $pasos = [];
        foreach ($this->d->enCurso() as $i) {
            $id = (int) $i['id'];
            $fid = (int) $i['flujo_id'];
            $pasos[$fid] ??= array_values($this->d->pasos($fid));
            $motivo = self::motivoFin($i);
            if ($motivo !== null) {
                $this->d->terminarInscripcion($id, 'terminada', $motivo, $f);
                $r['terminadas']++;
                continue;
            }
            $orden = (int) $i['paso_orden'];
            if ($i['esperando_id'] !== null) {
                $estado = (string) ($i['com_estado'] ?? 'cancelado');
                if ($estado === 'enviado') {
                    $this->siguiente($id, $orden, $pasos[$fid], new DateTimeImmutable((string) $i['com_ocurrido'], new DateTimeZone('UTC')), $f);
                    $r['avanzadas']++;
                } elseif ($estado === 'cancelado' || $estado === 'fallido') {
                    $this->d->terminarInscripcion($id, 'detenida', $estado === 'fallido' ? 'fallo' : 'cancelada', $f);
                    $r['detenidas']++;
                }
                continue;
            }
            if ($i['flujo_estado'] !== 'aprobado' || $i['proximo_en'] === null || (string) $i['proximo_en'] > $f) {
                continue;
            }
            $paso = $pasos[$fid][$orden - 1] ?? null;
            if ($paso === null) {
                $this->d->terminarInscripcion($id, 'terminada', 'completo', $f);
                $r['terminadas']++;
                continue;
            }
            if ($paso['tipo'] === 'correo') {
                $vence = new DateTimeImmutable((string) $i['proximo_en'], new DateTimeZone('UTC'));
                $hora = self::horaDeEnvio($vence > $ahora ? $vence : $ahora);
                $com = $this->d->registrar(['prospecto_id' => (int) $i['prospecto_id'], 'correo' => (string) $i['correo'], 'direccion' => 'enviado', 'tipo' => 'flujo', 'comercial' => 1,
                    'asunto' => mb_substr(ProspeccionEnvio::renderizar((string) $paso['asunto'], $i), 0, 250), 'estado' => 'programado', 'programado_en' => self::f($hora),
                    'texto_cifrado' => $this->cif->cifrar(ProspeccionEnvio::renderizar((string) $paso['cuerpo'], $i)), 'creado_en' => $f,
                    'inscripcion_id' => $id, 'paso_id' => (int) $paso['id']]);
                $this->d->moverInscripcion($id, $orden, $com, null, $f);
                $r['programados']++;
            } else {
                $this->d->registrar(['prospecto_id' => (int) $i['prospecto_id'], 'correo' => (string) $i['correo'], 'direccion' => 'nota', 'tipo' => 'tarea',
                    'asunto' => mb_substr((string) $paso['tarea'], 0, 250), 'estado' => 'registrado', 'ocurrido_en' => $f, 'creado_en' => $f,
                    'inscripcion_id' => $id, 'paso_id' => (int) $paso['id']]);
                $hoy = $ahora->setTimezone(new DateTimeZone(self::ZONA))->format('Y-m-d');
                $p = $this->d->prospecto((int) $i['prospecto_id']);
                if ($p !== null && ($p['proximo_seguimiento'] === null || (string) $p['proximo_seguimiento'] > $hoy)) {
                    $this->d->fijarSeguimiento((int) $p['id'], $hoy, $f);
                }
                $this->siguiente($id, $orden, $pasos[$fid], $ahora, $f);
                $r['tareas']++;
            }
        }
        return $r;
    }

    /**
     * Inscribe empresas en un flujo aprobado: crea las inscripciones y el primer correo de cada una, repartido en la ventana del día.
     * Todo queda por aprobar con el mismo número de tanda.
     * @param list<array<string,mixed>> $prospectos
     */
    public function programarTanda(array $flujo, array $paso, array $prospectos, string $fecha, DateTimeImmutable $inicio, DateTimeImmutable $fin, int $usuario): string
    {
        $utc = new DateTimeZone('UTC');
        $f = self::f(($this->reloj)());
        $tanda = 'T' . str_replace('-', '', $fecha) . '-' . bin2hex(random_bytes(3));
        $salto = max(240, intdiv($fin->getTimestamp() - $inicio->getTimestamp(), max(1, count($prospectos))));
        foreach (array_values($prospectos) as $n => $p) {
            $hora = $inicio->modify('+' . ($n * $salto + random_int(0, min(180, intdiv($salto, 3)))) . ' seconds');
            if ($hora >= $fin) {
                $hora = $fin->modify('-' . random_int(60, 300) . ' seconds');
            }
            $ins = $this->d->inscribir((int) $flujo['id'], (int) $p['id'], $tanda, $usuario, $f);
            $com = $this->d->registrar(['prospecto_id' => (int) $p['id'], 'correo' => (string) $p['correo'], 'direccion' => 'enviado', 'tipo' => 'flujo', 'comercial' => 1,
                'asunto' => mb_substr(ProspeccionEnvio::renderizar((string) $paso['asunto'], $p), 0, 250), 'estado' => 'por_aprobar', 'tanda' => $tanda,
                'programado_en' => $hora->setTimezone($utc)->format('Y-m-d H:i:s'), 'texto_cifrado' => $this->cif->cifrar(ProspeccionEnvio::renderizar((string) $paso['cuerpo'], $p)),
                'usuario_id' => $usuario, 'creado_en' => $f, 'inscripcion_id' => $ins, 'paso_id' => (int) $paso['id']]);
            $this->d->moverInscripcion($ins, 1, $com, null, $f);
        }
        return $tanda;
    }

    /** Siguiente hora buena para un correo: 9:00 a 17:30 entre semana y 9:00 a 14:30 el sábado; nunca domingos ni festivos. */
    public static function horaDeEnvio(DateTimeImmutable $desde): DateTimeImmutable
    {
        $t = $desde->setTimezone(new DateTimeZone(self::ZONA));
        for ($i = 0; $i < 40; $i++) {
            $dia = $t->format('Y-m-d');
            $cerrado = $t->format('N') === '7' || in_array($dia, Calendario::festivos((int) $t->format('Y')), true);
            $abre = $t->setTime(9, 0);
            $cierra = $t->format('N') === '6' ? $t->setTime(14, 30) : $t->setTime(17, 30);
            if (!$cerrado && $t < $abre) {
                $t = $abre;
            }
            if (!$cerrado && $t < $cierra) {
                return $t->setTimezone(new DateTimeZone('UTC'));
            }
            $t = $t->modify('+1 day')->setTime(9, 0);
        }
        return $t->setTimezone(new DateTimeZone('UTC'));
    }

    /** ¿Por qué ya no le toca nada más del flujo? null si sigue. */
    public static function motivoFin(array $i): ?string
    {
        $estado = (string) ($i['estado_prospecto'] ?? '');
        return match (true) {
            !empty($i['cliente_id']) || $estado === 'cliente' => 'cliente',
            !empty($i['contacto_id']) => 'suscrito',
            $estado === 'no_contactar' => 'baja',
            $estado === 'rebotado' => 'rebote',
            in_array($estado, ProspeccionDatos::EN_CONVERSACION, true) || $estado === 'no_interesado' => 'respondio',
            !empty($i['ultima_respuesta']) && (string) $i['ultima_respuesta'] >= (string) $i['creado_en'] => 'respondio',
            default => null,
        };
    }

    private function siguiente(int $id, int $orden, array $pasos, DateTimeImmutable $desde, string $f): void
    {
        $prox = $pasos[$orden] ?? null;   // el paso orden+1 (la lista empieza en 0)
        if ($prox === null) {
            $this->d->terminarInscripcion($id, 'terminada', 'completo', $f);
            return;
        }
        $this->d->moverInscripcion($id, $orden + 1, null, self::f($desde->modify('+' . max(0, (int) $prox['espera_dias']) . ' days')), $f);
    }

    private static function f(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
