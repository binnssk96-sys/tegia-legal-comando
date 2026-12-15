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
 *  5. Cupo diario del calentamiento y pausa si los rebotes suben.
 * Además: pocos correos por pasada del cron (cada 10 min) para que no salgan en ráfaga.
 */
final class ProspeccionEnvio
{
    /** Calentamiento del buzón nuevo (adaptado del plan RIT): correos por día según la semana desde el primer envío. */
    public const CUPOS = [10, 20, 30, 40, 50];
    public const POR_PASADA = 3;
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

    /**
     * Cupo del día según el calentamiento.
     * @return array{cupo:int,semana:int,enviados_hoy:int,rebote:float,alerta:string}
     */
    public static function cupo(ProspeccionDatos $d, DateTimeImmutable $ahora): array
    {
        $z = new DateTimeZone(self::ZONA);
        $utc = new DateTimeZone('UTC');
        $l = $ahora->setTimezone($z);
        $ini = $l->setTime(0, 0);
        $hoy = $d->enviados($ini->setTimezone($utc)->format('Y-m-d H:i:s'), $ini->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'));
        $primero = $d->primerEnvio();
        $semana = 1;
        if ($primero !== null) {
            $dias = (int) (new DateTimeImmutable($primero, $utc))->setTimezone($z)->setTime(0, 0)->diff($ini)->days;
            $semana = intdiv($dias, 7) + 1;
        }
        $cupo = self::CUPOS[min($semana, count(self::CUPOS)) - 1];
        $hace7 = $ahora->setTimezone($utc)->modify('-7 days')->format('Y-m-d H:i:s');
        $enviados7 = $d->enviados($hace7, $ahora->setTimezone($utc)->modify('+1 second')->format('Y-m-d H:i:s'));
        $rebotes7 = $d->rebotes($hace7);
        $tasa = $enviados7 > 0 ? $rebotes7 / $enviados7 : 0.0;
        $alerta = '';
        if ($enviados7 >= 20 && $tasa > 0.05) {
            $cupo = 0;
            $alerta = 'Envíos en pausa: más del 5 % de los correos de los últimos 7 días rebotaron. Revisa la base antes de seguir.';
        } elseif ($enviados7 >= 20 && $tasa > 0.03) {
            $cupo = max(self::CUPOS[0], $cupo - 10);
            $alerta = 'Los rebotes pasaron del 3 %: el cupo no sube esta semana.';
        }
        return ['cupo' => $cupo, 'semana' => $semana, 'enviados_hoy' => $hoy, 'rebote' => $tasa, 'alerta' => $alerta];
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
        foreach ($this->d->porEnviar(self::f($ahora), 20) as $c) {
            if ($r['enviados'] >= self::POR_PASADA) {
                break;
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
     * Reglas que valen igual para el envío automático y para el manual.
     * @param array<string,mixed> $c comunicación con estado_prospecto, contacto_id y cliente_id
     * @return array{accion:string,cuando:string,motivo:string} accion: enviar | esperar | cancelar
     */
    public function verificar(array $c, DateTimeImmutable $ahora): array
    {
        $estado = (string) ($c['estado_prospecto'] ?? '');
        if (in_array($estado, ProspeccionDatos::CERRADOS, true) || in_array($estado, ProspeccionDatos::EN_CONVERSACION, true)
            || !empty($c['contacto_id']) || !empty($c['cliente_id'])) {
            return ['accion' => 'cancelar', 'cuando' => '', 'motivo' => 'El prospecto ya no está para correos de prospección (respondió, se suscribió, es cliente o pidió no más correos).'];
        }
        if (!Calendario::permitido($ahora)) {
            return ['accion' => 'esperar', 'cuando' => self::f(Calendario::siguientePermitido($ahora)), 'motivo' => 'Fuera del horario permitido por la Ley 2300 (L–V 7 a. m.–7 p. m., sábados 8 a. m.–3 p. m., sin domingos ni festivos).'];
        }
        $ultimo = $this->d->ultimoComercial((string) $c['correo']);
        if ($ultimo !== null) {
            $libre = (new DateTimeImmutable($ultimo, new DateTimeZone('UTC')))->modify('+7 days');
            if ($libre > $ahora) {
                return ['accion' => 'esperar', 'cuando' => self::f(Calendario::siguientePermitido($libre)), 'motivo' => 'A ese correo ya le llegó un correo comercial en los últimos 7 días.'];
            }
        }
        $k = self::cupo($this->d, $ahora);
        if ($k['enviados_hoy'] >= $k['cupo']) {
            $manana = $ahora->setTimezone(new DateTimeZone(self::ZONA))->modify('+1 day')->setTime(9, 0);
            return ['accion' => 'esperar', 'cuando' => self::f(Calendario::siguientePermitido($manana)),
                'motivo' => $k['alerta'] !== '' ? $k['alerta'] : 'Ya se completó el cupo de hoy del calentamiento (' . $k['cupo'] . ').'];
        }
        return ['accion' => 'enviar', 'cuando' => '', 'motivo' => ''];
    }

    /** Texto aprobado de la comunicación (sin firma ni pie, que se agregan al enviar). */
    public function texto(array $c): string
    {
        return $c['texto_cifrado'] ? $this->cif->descifrar((string) $c['texto_cifrado']) : '';
    }

    /** Reemplaza {{empresa}}, {{contacto}} y {{ciudad}}. */
    public static function renderizar(string $plantilla, array $p): string
    {
        $contacto = trim((string) ($p['contacto'] ?? ''));
        return strtr($plantilla, [
            '{{empresa}}' => trim((string) ($p['empresa'] ?? '')),
            '{{contacto}}' => $contacto !== '' ? self::nombrePropio($contacto) : 'equipo',
            '{{ciudad}}' => trim((string) ($p['ciudad'] ?? '')),
        ]);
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
        return ($origen === 'camara' ? 'Tomamos este correo de contacto del registro mercantil público de la Cámara de Comercio. ' : '')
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
        $parrafos = '';
        foreach (preg_split('/\n{2,}/', trim($texto)) ?: [] as $p) {
            $parrafos .= '<p style="margin:0 0 14px">' . nl2br(self::e($p)) . '</p>';
        }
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
        return 'mailto:' . rawurlencode($para) . '?subject=' . rawurlencode($asunto) . '&body=' . rawurlencode(trim($texto) . self::pieTexto($cfg, $origen));
    }

    private static function dominio(array $cfg): string
    {
        return substr((string) strrchr((string) ($cfg['prospeccion_remitente'] ?? 'info@tegia-legal.com'), '@'), 1) ?: 'tegia-legal.com';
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
