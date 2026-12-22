<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Envío de la prospección 1 a 1 desde info@tegia-legal.com (las respuestas llegan a info@tegialegal.com).
 *
 * Candados (todos deben cumplirse para que salga un correo):
 *  1. `prospeccion_activa` = true en config.php (lo enciende solo la administradora; viene apagado).
 *  2. La contraseña del buzón de prospección guardada en config.php (`prospeccion_clave`).
 *  3. La tanda aprobada en el panel por la administradora.
 *  4. Horario de la Ley 2300 (L–V 7–19, sáb 8–15, sin domingos ni festivos) y un comercial por semana a cada correo,
 *     contando también la secuencia del sitio.
 *  5. Ventana de envío: lunes a viernes (por defecto 8:00 a 10:00; en producción 9:00 a 12:00, ver bootstrap), sin sábados, domingos ni festivos.
 *  6. Cupo diario del calentamiento (por día hábil) y freno si los rebotes suben.
 * Además: el cupo del día se reparte entre las pasadas del cron (cada 10 min) que quedan en la ventana, sin ráfagas grandes.
 * El email #1 va primero: los seguimientos solo usan el cupo que no necesitan los #1 programados para hoy (pedido del usuario, 21/12/2026:
 * que toda la base reciba el #1 antes del 19 de enero y después salgan los demás lo antes posible).
 */
final class ProspeccionEnvio
{
    /**
     * Calentamiento del buzón nuevo (Warm-Up Plan RIT revisado el 20/12/2026) y luego 700 y 900: correos por día hábil desde el primer día de envío.
     * 900 deja margen bajo el límite de Hostinger (1.000 salientes cada 24 h) para las respuestas desde el mismo buzón.
     */
    public const CUPOS = [20, 30, 50, 70, 92, 150, 250, 350, 450, 550, 700, 900];
    /** Ventana de envío del plan (hora de Colombia, lunes a viernes). */
    public const VENTANA = ['08:00', '10:00'];
    /** Ventana vigente (la fija el bootstrap con fijarVentana; las pruebas usan la de por defecto). */
    private static array $ventana = self::VENTANA;

    public static function fijarVentana(string $abre, string $cierra): void
    {
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $abre) !== 1 || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $cierra) !== 1 || $abre >= $cierra || $abre < '07:00' || $cierra > '19:00') {
            throw new \InvalidArgumentException('Ventana de envío no válida (debe estar entre 07:00 y 19:00).');
        }
        self::$ventana = [$abre, $cierra];
    }

    /** @return array{0:string,1:string} */
    public static function ventana(): array
    {
        return self::$ventana;
    }

    /** "9:00 a 11:00 a. m." o "9:00 a. m. a 12:00 m." */
    public static function horario(): string
    {
        $h = static function (string $x): string {
            [$hh, $mm] = array_map('intval', explode(':', $x));
            return ($hh > 12 ? $hh - 12 : $hh) . ':' . str_pad((string) $mm, 2, '0', STR_PAD_LEFT);
        };
        $suf = static function (string $x): string {
            $m = (int) substr($x, 0, 2) * 60 + (int) substr($x, 3, 2);
            return $m < 720 ? 'a. m.' : ($m === 720 ? 'm.' : 'p. m.');
        };
        [$a, $b] = self::$ventana;
        return $suf($a) === $suf($b) ? $h($a) . ' a ' . $h($b) . ' ' . $suf($b) : $h($a) . ' ' . $suf($a) . ' a ' . $h($b) . ' ' . $suf($b);
    }
    /** Mínimo y máximo de correos por pasada del cron. */
    public const POR_PASADA = 3;
    public const MAX_POR_PASADA = 60;
    private const MINUTOS_PASADA = 10;
    private const MAX_INTENTOS = 3;
    private const ZONA = 'America/Bogota';

    /** @var null|callable(string,array<int,string>,string):array{0:int,1:string} */
    private $transporte;
    /** @var callable():DateTimeImmutable */
    private $reloj;
    /** @var callable(string,array<string,scalar>):void */
    private $registro;

    public function __construct(private ProspeccionDatos $d, private Cifrado $cif, private array $cfg, ?callable $transporte, ?callable $reloj = null, ?callable $registro = null)
    {
        $this->transporte = $transporte;
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->registro = $registro ?? static function (string $c, array $x): void {};
    }

    /** ¿El servidor envía solo? Si no, el equipo envía cada correo a mano y lo marca como enviado. */
    public function automatico(): bool
    {
        return ($this->cfg['prospeccion_activa'] ?? false) === true && $this->transporte !== null;
    }

    /** ¿Ese día (hora local) hay envío de prospección? Lunes a viernes que no sean festivos. */
    public static function diaDeEnvio(DateTimeImmutable $dia): bool
    {
        $l = $dia->setTimezone(new DateTimeZone(self::ZONA));
        return (int) $l->format('N') <= 5 && !in_array($l->format('Y-m-d'), Calendario::festivos((int) $l->format('Y')), true);
    }

    /** @return array{0:DateTimeImmutable,1:DateTimeImmutable} apertura y cierre (hora local) de la ventana de ese día */
    public static function ventanaDe(DateTimeImmutable $dia): array
    {
        $l = $dia->setTimezone(new DateTimeZone(self::ZONA));
        [$h1, $m1] = array_map('intval', explode(':', self::$ventana[0]));
        [$h2, $m2] = array_map('intval', explode(':', self::$ventana[1]));
        return [$l->setTime($h1, $m1), $l->setTime($h2, $m2)];
    }

    /** Primer momento (UTC) desde $desde que cae dentro de la ventana de envío. */
    public static function siguienteVentana(DateTimeImmutable $desde): DateTimeImmutable
    {
        $t = $desde->setTimezone(new DateTimeZone(self::ZONA));
        for ($i = 0; $i < 60; $i++) {
            if (self::diaDeEnvio($t)) {
                [$abre, $cierra] = self::ventanaDe($t);
                if ($t < $abre) {
                    $t = $abre;
                }
                if ($t < $cierra) {
                    return $t->setTimezone(new DateTimeZone('UTC'));
                }
            }
            $t = $t->modify('+1 day')->setTime(0, 0);
        }
        return $t->setTimezone(new DateTimeZone('UTC'));
    }

    public static function enVentana(DateTimeImmutable $ahora): bool
    {
        return self::siguienteVentana($ahora)->getTimestamp() === $ahora->getTimestamp();
    }

    /** Número de día hábil del calentamiento (1 = primer día de envío) para la fecha dada. */
    public static function diaCalentamiento(?string $inicioUtc, DateTimeImmutable $fecha): int
    {
        $z = new DateTimeZone(self::ZONA);
        $hasta = $fecha->setTimezone($z)->setTime(0, 0);
        if ($inicioUtc === null) {
            return 1;
        }
        $t = (new DateTimeImmutable($inicioUtc, new DateTimeZone('UTC')))->setTimezone($z)->setTime(0, 0);
        $n = 0;
        for ($i = 0; $t <= $hasta && $i < 800; $i++, $t = $t->modify('+1 day')) {
            if (self::diaDeEnvio($t)) {
                $n++;
            }
        }
        return max(1, $n + (self::diaDeEnvio($hasta) ? 0 : 1));
    }

    /**
     * Cupo del día según el calentamiento.
     * @return array{cupo:int,dia:int,enviados_hoy:int,rebote:float,alerta:string}
     */
    public static function cupo(ProspeccionDatos $d, DateTimeImmutable $ahora): array
    {
        $z = new DateTimeZone(self::ZONA);
        $utc = new DateTimeZone('UTC');
        $l = $ahora->setTimezone($z);
        $ini = $l->setTime(0, 0);
        $hoy = $d->enviados($ini->setTimezone($utc)->format('Y-m-d H:i:s'), $ini->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'));
        $dia = self::diaCalentamiento($d->inicioCalentamiento(), $l);
        $cupo = self::CUPOS[min($dia, count(self::CUPOS)) - 1];
        $hace7 = $ahora->setTimezone($utc)->modify('-7 days')->format('Y-m-d H:i:s');
        $enviados7 = $d->enviados($hace7, $ahora->setTimezone($utc)->modify('+1 second')->format('Y-m-d H:i:s'));
        $rebotes7 = $d->rebotes($hace7);
        $tasa = $enviados7 > 0 ? $rebotes7 / $enviados7 : 0.0;
        $alerta = '';
        if ($enviados7 >= 20 && $tasa > 0.05) {
            $cupo = 0;
            $alerta = 'Envíos en pausa: más del 5 % de los correos de los últimos 7 días rebotaron. Revisa la base antes de seguir.';
        } elseif ($enviados7 >= 20 && $tasa > 0.03) {
            // Plan: si el rebote pasa del 3 %, se repite el volumen del día de envío anterior en lugar de subir.
            $antes = $ini->modify('-1 day');
            for ($i = 0; $i < 10 && !self::diaDeEnvio($antes); $i++) {
                $antes = $antes->modify('-1 day');
            }
            $previo = $d->enviados($antes->setTimezone($utc)->format('Y-m-d H:i:s'), $antes->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'));
            $cupo = max(self::CUPOS[0], min($cupo, $previo));
            $alerta = 'Los rebotes pasaron del 3 %: hoy se repite el volumen del día anterior en lugar de subir.';
        }
        return ['cupo' => $cupo, 'dia' => $dia, 'enviados_hoy' => $hoy, 'rebote' => $tasa, 'alerta' => $alerta];
    }

    /** Cuántos correos puede mandar esta pasada del cron: el resto del cupo repartido en las pasadas que quedan en la ventana. */
    public static function porPasada(int $restante, DateTimeImmutable $ahora): int
    {
        [, $cierra] = self::ventanaDe($ahora);
        $pasadas = max(1, (int) ceil(($cierra->getTimestamp() - $ahora->getTimestamp()) / (60 * self::MINUTOS_PASADA)));
        return min(self::MAX_POR_PASADA, max(self::POR_PASADA, (int) ceil($restante / $pasadas)));
    }

    /**
     * Lo llama el cron cada 10 minutos.
     * @return array{activa:bool,enviados:int,cancelados:int,reprogramados:int,errores:int}
     */
    public function procesar(): array
    {
        $r = ['activa' => $this->automatico(), 'enviados' => 0, 'cancelados' => 0, 'reprogramados' => 0, 'errores' => 0];
        if (!$r['activa']) {
            return $r;
        }
        $ahora = ($this->reloj)();
        $k = self::cupo($this->d, $ahora);
        $restante = max(0, $k['cupo'] - $k['enviados_hoy']);
        $limite = self::porPasada($restante, $ahora);
        // Cupo guardado para los #1 que faltan hoy: los seguimientos solo usan lo que sobra.
        $finDeHoy = $ahora->setTimezone(new DateTimeZone(self::ZONA))->modify('+1 day')->setTime(0, 0);
        $reserva = $this->d->primerosPorEnviar(self::f($finDeHoy));
        // En la última pasada de la ventana también salen los programados para los minutos que quedan (si no, pasarían al día siguiente).
        $hasta = $ahora;
        [, $cierra] = self::ventanaDe($ahora);
        if ($ahora < $cierra && $ahora->modify('+' . self::MINUTOS_PASADA . ' minutes') >= $cierra) {
            $hasta = $cierra->modify('-1 second');
        }
        foreach ($this->d->porEnviar(self::f($hasta), $limite + 20) as $c) {
            if ($r['enviados'] >= $limite) {
                break;
            }
            if (self::esPrimero($c)) {
                $reserva = max(0, $reserva - 1);
            } elseif ($restante - $r['enviados'] <= $reserva) {
                break;   // vienen ordenados: primero los #1, después los seguimientos
            }
            $v = $this->verificar($c, $ahora);
            if ($v['accion'] === 'cancelar') {
                $this->d->marcar((int) $c['id'], 'cancelado', self::f($ahora));
                $r['cancelados']++;
                continue;
            }
            if ($v['accion'] === 'esperar') {
                $this->d->reprogramar((int) $c['id'], $v['cuando']);
                $r['reprogramados']++;
                continue;
            }
            $id = bin2hex(random_bytes(16));
            $cuerpo = self::mensaje($this->cfg, (string) $c['correo'], (string) $c['asunto'], $this->texto($c), (string) ($c['origen'] ?? 'camara'), $id);
            $copias = $this->copias($c, $ahora);
            if ($copias !== []) {
                $cuerpo['personalizations'][0]['bcc'] = array_map(static fn(string $e): array => ['email' => $e], $copias);
            }
            try {
                [$estado] = ($this->transporte)('smtp', [], json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            } catch (\Throwable) {
                $estado = 0;
            }
            if ($estado === 202) {
                $this->d->marcar((int) $c['id'], 'enviado', self::f($ahora), '<' . $id . '@' . self::dominio($this->cfg) . '>');
                $r['enviados']++;
            } else {
                $this->d->fallo((int) $c['id'], self::MAX_INTENTOS);
                ($this->registro)('prospeccion_fallo', ['comunicacion' => (int) $c['id']]);
                $r['errores']++;
            }
        }
        return $r;
    }

    /**
     * Copia oculta del primer correo de cada email del flujo (#1, #2…) que sale cada día, para el equipo (`prospeccion_copias`):
     * así ven cuándo empieza a salir y cómo llega. Copiar todos multiplicaría los envíos contra el límite diario de Hostinger.
     * @return list<string>
     */
    private function copias(array $c, DateTimeImmutable $ahora): array
    {
        $lista = array_values(array_filter((array) ($this->cfg['prospeccion_copias'] ?? []), static fn($e): bool => is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
        if ($lista === []) {
            return [];
        }
        $ini = $ahora->setTimezone(new DateTimeZone(self::ZONA))->setTime(0, 0);
        $paso = ($c['paso_id'] ?? null) === null ? null : (int) $c['paso_id'];
        return $this->d->enviadosDelPaso($paso, self::f($ini), self::f($ini->modify('+1 day'))) === 0 ? $lista : [];
    }

    /**
     * Resumen del día para el equipo (`prospeccion_copias`), una vez cerrada la ventana de envío de un día hábil. Solo cifras, sin nombres ni correos.
     * @param callable(list<string>,string,string,string):bool $enviar destinos, asunto, texto y html
     */
    public static function resumenDiario(ProspeccionDatos $d, BandejaDatos $b, array $cfg, DateTimeImmutable $ahora, callable $enviar): bool
    {
        $destinos = array_values(array_filter((array) ($cfg['prospeccion_copias'] ?? []), static fn($e): bool => is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
        $l = $ahora->setTimezone(new DateTimeZone(self::ZONA));
        [, $cierra] = self::ventanaDe($l);
        $hoy = $l->format('Y-m-d');
        if ($destinos === [] || ($cfg['prospeccion_activa'] ?? false) !== true || !self::diaDeEnvio($l) || $l < $cierra || (int) $l->format('G') >= 19
            || $b->marca('resumen_prospeccion') === $hoy) {
            return false;
        }
        $b->fijarMarca('resumen_prospeccion', $hoy, self::f($ahora));
        $ini = $l->setTime(0, 0);
        $sig = $ini->modify('+1 day');
        for ($i = 0; $i < 10 && !self::diaDeEnvio($sig); $i++) {
            $sig = $sig->modify('+1 day');
        }
        $r = $d->resumenDia(self::f($ini), self::f($ini->modify('+1 day')), self::f($sig), self::f($sig->modify('+1 day')));
        $k = self::cupo($d, $ahora);
        $total = array_sum(array_map(static fn(array $x): int => (int) $x['n'], $r['por_email'])) + $r['sueltos'];
        $lineas = [];
        foreach ($r['por_email'] as $x) {
            $lineas[] = 'FL-' . str_pad((string) (int) $x['flujo_id'], 3, '0', STR_PAD_LEFT) . ' · Email #' . (int) $x['orden'] . ': ' . (int) $x['n'];
        }
        if ($r['sueltos'] > 0) {
            $lineas[] = 'Envíos sueltos: ' . $r['sueltos'];
        }
        $fecha = self::fechaLarga($l);
        $asunto = 'CRM: hoy salieron ' . $total . ' correos (' . $fecha . ')';
        $datos = [
            'Correos enviados hoy' => (string) $total,
            'Por email' => $lineas === [] ? 'Ninguno' : implode("\n", $lineas),
            'No se pudieron enviar' => (string) $r['fallidos'],
            'Respuestas recibidas hoy' => (string) $r['respuestas'],
            'Rebote de los últimos 7 días' => number_format($k['rebote'] * 100, 1, ',', '.') . ' %',
            'Programados para el ' . self::fechaLarga($sig) => (string) $r['manana'],
        ];
        $texto = "Resumen del envío de prospección de hoy, {$fecha}:\n\n";
        $filas = '';
        foreach ($datos as $et => $v) {
            $texto .= "{$et}: " . str_replace("\n", "\n  ", $v) . "\n";
            $filas .= '<tr><td style="padding:6px 12px 6px 0;color:#555;vertical-align:top">' . self::e($et) . '</td><td style="padding:6px 0;font-weight:600">' . nl2br(self::e($v)) . '</td></tr>';
        }
        if ($k['alerta'] !== '') {
            $texto .= "\nAtención: " . $k['alerta'] . "\n";
            $filas .= '<tr><td colspan="2" style="padding:10px 0;color:#9b2c2c">' . self::e($k['alerta']) . '</td></tr>';
        }
        $panel = rtrim((string) ($cfg['url_panel'] ?? 'https://www.tegialegal.com/panel/'), '/') . '/?vista=tandas';
        $texto .= "\nEn el panel: {$panel}\nA este correo llega también una copia del primer correo de cada email que sale cada día.\n";
        $html = '<p style="margin:0 0 12px">Resumen del envío de prospección de hoy, ' . self::e($fecha) . ':</p><table style="border-collapse:collapse;font-size:15px">' . $filas . '</table>'
            . '<p style="margin:16px 0 0"><a href="' . self::e($panel) . '">Ver los envíos en el panel</a></p>';
        return $enviar($destinos, $asunto, $texto, $html);
    }

    /** ¿Es un email #1 (o un envío suelto)? Esos van antes que los seguimientos. */
    public static function esPrimero(array $c): bool
    {
        return ($c['paso_id'] ?? null) === null || (int) ($c['paso_orden'] ?? 1) === 1;
    }

    /**
     * Reglas que valen igual para el envío automático y para el manual (el manual no exige la ventana de 8 a 10).
     * @param array<string,mixed> $c comunicación con estado_prospecto, contacto_id y cliente_id
     * @return array{accion:string,cuando:string,motivo:string} accion: enviar | esperar | cancelar
     */
    public function verificar(array $c, DateTimeImmutable $ahora, bool $manual = false): array
    {
        $estado = (string) ($c['estado_prospecto'] ?? '');
        if (in_array($estado, ProspeccionDatos::CERRADOS, true) || in_array($estado, ProspeccionDatos::EN_CONVERSACION, true)
            || !empty($c['contacto_id']) || !empty($c['cliente_id'])) {
            return ['accion' => 'cancelar', 'cuando' => '', 'motivo' => 'El prospecto ya no está para correos de prospección (respondió, se suscribió, es cliente o pidió no más correos).'];
        }
        if (!Calendario::permitido($ahora)) {
            return ['accion' => 'esperar', 'cuando' => self::f(self::siguienteVentana($ahora)), 'motivo' => 'Fuera del horario permitido por la Ley 2300 (L–V 7 a. m.–7 p. m., sábados 8 a. m.–3 p. m., sin domingos ni festivos).'];
        }
        if (!$manual && !self::enVentana($ahora)) {
            return ['accion' => 'esperar', 'cuando' => self::f(self::siguienteVentana($ahora)), 'motivo' => 'La prospección sale de lunes a viernes de ' . self::horario() . ' (plan de warm-up).'];
        }
        $ultimo = $this->d->ultimoComercial((string) $c['correo']);
        if ($ultimo !== null) {
            $libre = (new DateTimeImmutable($ultimo, new DateTimeZone('UTC')))->modify('+7 days');
            if ($libre > $ahora) {
                return ['accion' => 'esperar', 'cuando' => self::f(self::siguienteVentana($libre)), 'motivo' => 'A ese correo ya le llegó un correo comercial en los últimos 7 días.'];
            }
        }
        $k = self::cupo($this->d, $ahora);
        if ($k['enviados_hoy'] >= $k['cupo']) {
            $manana = $ahora->setTimezone(new DateTimeZone(self::ZONA))->modify('+1 day')->setTime(0, 0);
            return ['accion' => 'esperar', 'cuando' => self::f(self::siguienteVentana($manana)),
                'motivo' => $k['alerta'] !== '' ? $k['alerta'] : 'Ya se completó el cupo de hoy del calentamiento (' . $k['cupo'] . ').'];
        }
        return ['accion' => 'enviar', 'cuando' => '', 'motivo' => ''];
    }

    /** Texto aprobado de la comunicación (sin firma ni pie, que se agregan al enviar). */
    public function texto(array $c): string
    {
        return $c['texto_cifrado'] ? $this->cif->descifrar((string) $c['texto_cifrado']) : '';
    }

    /**
     * Datos por completar que quedaron en un texto: marcas como [VALOR] o [DESCUENTO] (en mayúsculas, sin doble corchete) y "(link de …)".
     * Un correo con alguno de estos no sale: las empresas esperan en el paso anterior hasta que se completen.
     * @return list<string>
     */
    public static function pendientes(string $texto): array
    {
        preg_match_all('/(?<!\[)\[[A-ZÁÉÍÓÚÑ][A-ZÁÉÍÓÚÑ0-9 %$]{2,}\](?!\])|\(link de [^)]*\)/iu', $texto, $m);
        $r = [];
        foreach ($m[0] as $x) {
            if (preg_match('/^\(|^\[[^a-záéíóúñ]+\]$/u', $x)) {
                $r[$x] = true;
            }
        }
        // Variables que el sistema no conoce (p. ej. {{nombre}}): saldrían tal cual en el correo.
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/u', $texto, $v);
        foreach ($v[1] as $i => $nombre) {
            if (!in_array($nombre, ['contacto', 'empresa', 'ciudad', 'fecha_limite'], true)) {
                $r[$v[0][$i] . ' (usa {{contacto}}, {{empresa}}, {{ciudad}} o {{fecha_limite}})'] = true;
            }
        }
        // Una marca [[ … ]] sin cerrar (o al revés) se vería como texto suelto dentro del correo.
        foreach (preg_split('/\R/u', $texto) as $linea) {
            if (substr_count($linea, '[[') !== substr_count($linea, ']]')) {
                $r['cerrar [[ … ]] en «' . mb_substr(trim($linea), 0, 40) . '…»'] = true;
            }
        }
        return array_keys($r);
    }

    /**
     * Separa el texto en párrafos. Dos marcas especiales, cada una sola en su párrafo:
     *  [[Vista previa: texto]] → el texto que muestra la bandeja junto al asunto (oculto dentro del correo);
     *  [[Texto del botón|https://wa.me/...]] → botón (solo enlaces a wa.me o a www.tegialegal.com; en texto simple va "Texto: enlace").
     * @return array{0:string,1:list<array{texto:string,url:string}>}
     */
    public static function bloques(string $texto): array
    {
        $previa = '';
        $bloques = [];
        foreach (preg_split('/\n{2,}/', trim($texto)) ?: [] as $p) {
            $p = trim($p);
            if (preg_match('/^\[\[Vista previa:\s*(.+?)\]\]$/su', $p, $m)) {
                $previa = trim($m[1]);
            } elseif (preg_match('#^\[\[([^|\]]{1,80})\|(https://(?:wa\.me|www\.tegialegal\.com)/[^\s\]"<>]*)\]\]$#u', $p, $m)) {
                $bloques[] = ['texto' => trim($m[1]), 'url' => $m[2]];
            } elseif ($p !== '') {
                $bloques[] = ['texto' => $p, 'url' => ''];
            }
        }
        return [$previa, $bloques];
    }

    /** El texto como llega en texto simple: sin la vista previa y con cada botón como "Texto: enlace". */
    public static function textoPlano(string $texto): string
    {
        return implode("\n\n", array_map(static fn(array $b): string => $b['url'] !== '' ? $b['texto'] . ': ' . $b['url'] : $b['texto'], self::bloques($texto)[1]));
    }

    /** Reemplaza {{empresa}}, {{contacto}} y {{ciudad}}. */
    public static function renderizar(string $plantilla, array $p): string
    {
        return strtr($plantilla, [
            '{{empresa}}' => trim((string) ($p['empresa'] ?? '')),
            '{{contacto}}' => self::nombreSaludo((string) ($p['contacto'] ?? '')),
            '{{ciudad}}' => trim((string) ($p['ciudad'] ?? '')),
        ] + (isset($p['fecha_limite']) ? ['{{fecha_limite}}' => (string) $p['fecha_limite']] : []));
    }

    /** Días entre el primer correo de una empresa y el cierre de la oferta (#1 día 0, #4 día 21, #5 día 28, cierre día 31). */
    public const DIAS_OFERTA = 31;

    /**
     * Fecha de cierre de la oferta para una empresa: 31 días después de su primer correo y al menos 3 días después del correo que se está armando
     * (si algo se retrasó, la fecha se corre y nunca queda en el pasado); si cae en fin de semana o festivo, pasa al siguiente día hábil.
     */
    public static function fechaLimite(?DateTimeImmutable $inicio, DateTimeImmutable $envio, int $diasHastaElUltimo = 0): DateTimeImmutable
    {
        // $diasHastaElUltimo: días hasta el último correo que repite la fecha (p. ej. el #4 cuenta los 7 días hasta el #5), para que todos digan la misma.
        $z = new DateTimeZone(self::ZONA);
        $a = ($inicio ?? $envio)->setTimezone($z)->setTime(12, 0)->modify('+' . self::DIAS_OFERTA . ' days');
        $b = $envio->setTimezone($z)->setTime(12, 0)->modify('+' . (3 + max(0, $diasHastaElUltimo)) . ' days');
        $d = $a > $b ? $a : $b;
        while (!self::diaDeEnvio($d)) {
            $d = $d->modify('+1 day');
        }
        return $d;
    }

    /** "jueves 21 de enero" */
    public static function fechaLarga(DateTimeImmutable $d): string
    {
        $l = $d->setTimezone(new DateTimeZone(self::ZONA));
        $dias = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
        $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $dias[(int) $l->format('N') - 1] . ' ' . (int) $l->format('j') . ' de ' . $meses[(int) $l->format('n') - 1];
    }

    /** Firma y pie que van en todo correo de prospección (no editables desde las plantillas). */
    public static function pieTexto(array $cfg, string $origen): string
    {
        return "\n\nMaría Camila Ramírez\nAbogada · Tegia Legal Business Services\n" . ($cfg['telefono'] ?? '+57 304 683 0354') . " · www.tegialegal.com\n\n"
            . self::lineaOrigen($cfg, $origen);
    }

    public static function lineaOrigen(array $cfg, string $origen): string
    {
        $politica = (string) ($cfg['url_politica'] ?? 'https://www.tegialegal.com/politica-de-tratamiento-de-datos');
        return 'Si prefieres no recibir más correos, responde «No más correos». '
            . ($origen === 'camara' ? 'Tomamos este correo de contacto del registro mercantil público de la Cámara de Comercio. ' : '')
            . 'Tratamos sus datos conforme a nuestra Política de tratamiento de datos (' . preg_replace('#^https?://#', '', $politica) . ').';
    }

    /**
     * Cuerpo con la forma que entiende Smtp::transporte (texto simple + la misma versión en HTML con la firma de Gmail).
     * @return array<string,mixed>
     */
    public static function mensaje(array $cfg, string $para, string $asunto, string $texto, string $origen, string $messageId): array
    {
        $remitente = (string) ($cfg['prospeccion_remitente'] ?? 'info@tegia-legal.com');
        $responder = (string) ($cfg['prospeccion_responder_a'] ?? 'info@tegialegal.com');
        [$previa, $bloques] = self::bloques($texto);
        $parrafos = $previa !== '' ? '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all">' . self::e($previa) . '</div>' : '';
        $plano = [];
        foreach ($bloques as $b) {
            if ($b['url'] !== '') {
                $parrafos .= '<table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:4px 0 18px"><tr><td style="background:#2a5c44;border-radius:6px">'
                    . '<a href="' . self::e($b['url']) . '" style="display:inline-block;padding:11px 20px;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:bold;color:#ffffff;text-decoration:none">'
                    . self::e($b['texto']) . '</a></td></tr></table>';
                $plano[] = $b['texto'] . ': ' . $b['url'];
            } else {
                $parrafos .= '<p style="margin:0 0 14px">' . nl2br(self::e($b['texto'])) . '</p>';
                $plano[] = $b['texto'];
            }
        }
        $texto = implode("\n\n", $plano);
        $tel = (string) ($cfg['telefono'] ?? '+57 304 683 0354');
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#222">' . $parrafos
            . '<table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin-top:6px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:#3d4543"><tr>'
            . '<td style="padding:0 14px 0 0;vertical-align:middle"><a href="https://www.tegialegal.com/" style="text-decoration:none"><img src="https://www.tegialegal.com/assets/img/correo/logo-tegia-legal.png" width="130" height="20" alt="Tegia Legal Business Services" style="display:block;width:130px;height:20px;border:0"></a></td>'
            . '<td style="padding:0 0 0 14px;border-left:2px solid #2a5c44;vertical-align:middle"><b style="color:#111312">María Camila Ramírez</b><br>Abogada · Tegia Legal Business Services<br>'
            . '<a href="https://wa.me/' . preg_replace('/\D/', '', $tel) . '" style="color:#3d4543;text-decoration:none">' . self::e($tel) . '</a> · <a href="https://www.tegialegal.com/" style="color:#2a5c44;text-decoration:none">www.tegialegal.com</a></td></tr></table>'
            . '<p style="margin:18px 0 0;font-size:11.5px;color:#888;line-height:1.5">' . self::e(self::lineaOrigen($cfg, $origen)) . '</p></div>';
        return [
            'personalizations' => [['to' => [['email' => $para, 'name' => '']]]],
            'from' => ['email' => $remitente, 'name' => (string) ($cfg['prospeccion_nombre'] ?? 'María Camila Ramírez')],
            'reply_to' => ['email' => $responder],
            'subject' => $asunto,
            'content' => [['type' => 'text/plain', 'value' => trim($texto) . self::pieTexto($cfg, $origen)], ['type' => 'text/html', 'value' => $html]],
            'headers' => ['List-Unsubscribe' => '<mailto:' . $responder . '?subject=No%20m%C3%A1s%20correos>'],
            'message_id' => $messageId,
        ];
    }

    /** Enlace mailto para el envío manual (el equipo elige info@tegia-legal.com como remitente en su correo). */
    public static function mailto(array $cfg, string $para, string $asunto, string $texto, string $origen): string
    {
        return 'mailto:' . rawurlencode($para) . '?subject=' . rawurlencode($asunto) . '&body=' . rawurlencode(self::textoPlano($texto) . self::pieTexto($cfg, $origen));
    }

    private static function dominio(array $cfg): string
    {
        return substr((string) strrchr((string) ($cfg['prospeccion_remitente'] ?? 'info@tegia-legal.com'), '@'), 1) ?: 'tegia-legal.com';
    }

    /**
     * Nombre para el saludo: el representante legal en mayúscula inicial. Si el dato no parece el nombre de una persona
     * (vacío, una empresa como representante, números, comas o arrobas), el saludo va a "equipo" para no saludar mal a nadie.
     */
    public static function nombreSaludo(string $contacto): string
    {
        $n = trim((string) preg_replace('/\s+/u', ' ', $contacto));
        if ($n === '' || preg_match('/[\d,@;:()\/]/u', $n) || count(explode(' ', $n)) < 2
            || preg_match('/\b(S\.?\s?A\.?\s?S|LTDA|S\.?\s?A|E\.?\s?U|S\.?\s?C\.?\s?A|SOCIEDAD|CORPORACI[OÓ]N|FUNDACI[OÓ]N|ASOCIACI[OÓ]N|COOPERATIVA|INVERSIONES|COMPA[NÑ][IÍ]A|GRUPO|CONSORCIO|UNI[OÓ]N TEMPORAL|HOLDING|EMPRESA)\b\.?/iu', $n)) {
            return 'equipo';
        }
        return self::nombrePropio($n);
    }

    private static function nombrePropio(string $v): string
    {
        $v = mb_convert_case(mb_strtolower($v), MB_CASE_TITLE, 'UTF-8');
        return preg_replace_callback('/\b(De|Del|La|Las|Los|Y)\b/u', static fn(array $m): string => mb_strtolower($m[1]), $v) ?? $v;
    }

    private static function f(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
