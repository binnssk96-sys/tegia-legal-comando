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
            if ($paso['tipo'] === 'correo' && $paso['aprobado_en'] === null) {
                continue;   // ese correo todavía no está aprobado: la empresa espera aquí
            }
            if ($paso['tipo'] === 'correo' && ProspeccionEnvio::pendientes((string) $paso['asunto'] . "\n" . (string) $paso['cuerpo'])) {
                continue;   // tiene datos por completar ([VALOR], (link de …)): espera aquí sin salir
            }
            if ($paso['tipo'] === 'correo') {
                $vence = new DateTimeImmutable((string) $i['proximo_en'], new DateTimeZone('UTC'));
                $hora = self::horaDeEnvio($vence > $ahora ? $vence : $ahora);
                $ini = $this->d->inicioInscripcion($id);
                $i['fecha_limite'] = ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite($ini !== null ? new DateTimeImmutable($ini, new DateTimeZone('UTC')) : null, $hora,
                    self::diasHastaElUltimoConFecha($pasos[$fid], $orden)));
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
        $salto = max(5, intdiv($fin->getTimestamp() - $inicio->getTimestamp(), max(1, count($prospectos))));
        foreach (array_values($prospectos) as $n => $p) {
            $hora = $inicio->modify('+' . ($n * $salto + random_int(0, min(180, intdiv($salto, 3)))) . ' seconds');
            if ($hora >= $fin) {
                $hora = $fin->modify('-' . random_int(60, 300) . ' seconds');
            }
            $ins = $this->d->inscribir((int) $flujo['id'], (int) $p['id'], $tanda, $usuario, $f);
            $p['fecha_limite'] = ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite(null, $hora));
            $com = $this->d->registrar(['prospecto_id' => (int) $p['id'], 'correo' => (string) $p['correo'], 'direccion' => 'enviado', 'tipo' => 'flujo', 'comercial' => 1,
                'asunto' => mb_substr(ProspeccionEnvio::renderizar((string) $paso['asunto'], $p), 0, 250), 'estado' => 'por_aprobar', 'tanda' => $tanda,
                'programado_en' => $hora->setTimezone($utc)->format('Y-m-d H:i:s'), 'texto_cifrado' => $this->cif->cifrar(ProspeccionEnvio::renderizar((string) $paso['cuerpo'], $p)),
                'usuario_id' => $usuario, 'creado_en' => $f, 'inscripcion_id' => $ins, 'paso_id' => (int) $paso['id']]);
            $this->d->moverInscripcion($ins, 1, $com, null, $f);
        }
        return $tanda;
    }

    /**
     * Un correo del flujo cambió: lo que todavía no ha salido se rehace con el texto nuevo.
     * Los del primer paso vuelven a esperar aprobación; los de seguimiento se borran y la empresa espera ese paso hasta que se apruebe.
     */
    public function reiniciarPaso(int $pasoId): void
    {
        $paso = $this->d->paso($pasoId);
        if ($paso === null) {
            return;
        }
        $f = self::f(($this->reloj)());
        foreach ($this->d->vivasDePaso($pasoId) as $c) {
            if ((int) ($c['paso_orden'] ?? 1) === 1 && $c['tanda'] !== null) {
                $i = $c + ['fecha_limite' => ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite(null, new DateTimeImmutable((string) $c['programado_en'], new DateTimeZone('UTC'))))];
                $this->d->rehacerPorAprobar((int) $c['id'], mb_substr(ProspeccionEnvio::renderizar((string) $paso['asunto'], $i), 0, 250),
                    $this->cif->cifrar(ProspeccionEnvio::renderizar((string) $paso['cuerpo'], $i)), $c['inscripcion_id'] !== null ? (int) $c['inscripcion_id'] : null, $f);
            } elseif ($c['inscripcion_id'] !== null) {
                $this->d->deshacerProgramado((int) $c['id'], (int) $c['inscripcion_id'], (string) $c['programado_en'], $f);
            }
        }
    }

    /**
     * Fechas previstas de cada paso para un grupo cuyo primer correo sale en $inicio (UTC), si nadie responde y todo sale a tiempo.
     * @param list<array<string,mixed>> $pasos en orden
     * @return array<int,DateTimeImmutable> orden del paso (1, 2…) => fecha y hora UTC
     */
    public static function fechasPrevistas(DateTimeImmutable $inicio, array $pasos): array
    {
        $r = [];
        $t = $inicio;
        foreach (array_values($pasos) as $i => $p) {
            if ($i > 0) {
                $t = self::horaDeEnvio($t->modify('+' . max(0, (int) $p['espera_dias']) . ' days'));
            }
            $r[$i + 1] = $t;
        }
        return $r;
    }

    /**
     * Simula la cola de envíos día a día con el cupo del calentamiento: primero los email #1 (en su día), después los seguimientos en orden de llegada,
     * cada uno al menos 7 días después del anterior de esa empresa (Ley 2300). Supone que nadie responde.
     * @param list<array{g:string,orden:int,n:int,dia:string}> $items lo que falta: grupo, paso, empresas y desde qué día (Y-m-d, hora de Colombia)
     * @param list<array<string,mixed>> $pasos del flujo, en orden
     * @param callable(string):int $cupoDe cupo libre de ese día (Y-m-d)
     * @return array<string,array<int,array{0:string,1:string}>> grupo => paso => [primer día, último día]
     */
    public static function simular(array $items, array $pasos, string $hoy, callable $cupoDe, int $maxDias = 400): array
    {
        $pasos = array_values($pasos);
        $r = [];
        $cola = [];
        // Pone en $destino lo que le toca a la empresa desde el paso $orden; las tareas no gastan cupo y pasan el mismo día.
        $poner = static function (array &$destino, string $g, int $orden, int $n, string $dia) use (&$r, $pasos): void {
            while ($n > 0 && isset($pasos[$orden - 1]) && $pasos[$orden - 1]['tipo'] !== 'correo') {
                $r[$g][$orden] ??= [$dia, $dia];
                $orden++;
            }
            if ($n > 0 && isset($pasos[$orden - 1])) {
                $destino[] = ['g' => $g, 'orden' => $orden, 'n' => $n, 'dia' => $dia];
            }
        };
        foreach ($items as $x) {
            $poner($cola, (string) $x['g'], (int) $x['orden'], (int) $x['n'], max($hoy, (string) $x['dia']));
        }
        $d = new DateTimeImmutable($hoy, new DateTimeZone(self::ZONA));
        for ($k = 0; $k < $maxDias && $cola; $k++, $d = $d->modify('+1 day')) {
            if (!ProspeccionEnvio::diaDeEnvio($d)) {
                continue;
            }
            $ymd = $d->format('Y-m-d');
            $cupo = $cupoDe($ymd);
            usort($cola, static fn(array $a, array $b): int => [$a['orden'] === 1 ? 0 : 1, $a['dia'], $a['g']] <=> [$b['orden'] === 1 ? 0 : 1, $b['dia'], $b['g']]);
            $sigue = [];
            foreach ($cola as $x) {
                if ($x['dia'] > $ymd || $cupo <= 0) {
                    $sigue[] = $x;
                    continue;
                }
                $m = min($cupo, $x['n']);
                $cupo -= $m;
                $r[$x['g']][$x['orden']] = [$r[$x['g']][$x['orden']][0] ?? $ymd, $ymd];
                $sig = $x['orden'] + 1;
                if (isset($pasos[$sig - 1])) {
                    $espera = max((int) $pasos[$sig - 1]['espera_dias'], $pasos[$sig - 1]['tipo'] === 'correo' ? 7 : 0);
                    $prox = $d->modify('+' . $espera . ' days');
                    for ($j = 0; $j < 15 && !ProspeccionEnvio::diaDeEnvio($prox); $j++) {
                        $prox = $prox->modify('+1 day');
                    }
                    $poner($sigue, $x['g'], $sig, $m, $prox->format('Y-m-d'));
                }
                if ($x['n'] > $m) {
                    $x['n'] -= $m;
                    $sigue[] = $x;
                }
            }
            $cola = $sigue;
        }
        return $r;
    }

    /** Días desde el paso $orden (1, 2…) hasta el último paso posterior que también usa {{fecha_limite}}: así el #4 y el #5 dicen la misma fecha. */
    public static function diasHastaElUltimoConFecha(array $pasos, int $orden): int
    {
        $dias = 0;
        $hasta = 0;
        foreach (array_slice(array_values($pasos), $orden) as $p) {
            $dias += max(0, (int) $p['espera_dias']);
            if ($p['tipo'] === 'correo' && str_contains((string) $p['asunto'] . (string) $p['cuerpo'], '{{fecha_limite}}')) {
                $hasta = $dias;
            }
        }
        return $hasta;
    }

    /** Siguiente hora buena para un correo: la ventana de la prospección (lunes a viernes, ProspeccionEnvio::horario(), sin festivos). */
    public static function horaDeEnvio(DateTimeImmutable $desde): DateTimeImmutable
    {
        return ProspeccionEnvio::siguienteVentana($desde);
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
