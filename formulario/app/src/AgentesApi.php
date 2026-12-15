<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Conexión de los agentes de IA (tareas programadas de Claude) con el panel: /agentes/.
 * - Llave en la cabecera X-Tegia-Token; en la base solo está su SHA-256; se puede revocar desde el panel.
 * - Solo LEE cifras agregadas (sin nombres, correos, relatos ni casos) y CREA borradores en la bandeja.
 * - No puede enviar, publicar, aprobar ni borrar nada: eso lo hace una persona en el panel.
 */
final class AgentesApi
{
    private const MAX_FALLIDOS_IP = 10;      // por 15 min
    private const MAX_BORRADORES_DIA = 40;   // por llave
    private const MAX_CUERPO = 200000;       // bytes de la petición

    /** @var callable():DateTimeImmutable */
    private $reloj;

    public function __construct(private BandejaDatos $b, private PanelDatos $panel, ?callable $reloj = null)
    {
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{codigo:int,json:array<string,mixed>} */
    public function atender(string $metodo, array $get, string $cuerpo, string $llave, string $ipH): array
    {
        $ahora = ($this->reloj)();
        $f = self::f($ahora);
        if ($this->panel->fallidosAccion('agente_fallido', $ipH, self::f($ahora->modify('-15 minutes'))) >= self::MAX_FALLIDOS_IP) {
            return self::r(429, ['error' => 'demasiados_intentos']);
        }
        $k = $llave !== '' && strlen($llave) <= 200 ? $this->b->llavePorHuella(hash('sha256', $llave)) : null;
        if ($k === null) {
            $this->panel->registrar(null, 'agente_fallido', null, $ipH, $f);
            return self::r(401, ['error' => 'llave_no_valida']);
        }
        $this->b->usarLlave((int) $k['id'], $f);
        $accion = (string) ($get['accion'] ?? '');
        if ($metodo === 'GET' && $accion === 'contexto') {
            return self::r(200, $this->contexto($ahora));
        }
        if ($metodo === 'POST' && $accion === 'borrador') {
            if (strlen($cuerpo) > self::MAX_CUERPO) {
                return self::r(413, ['error' => 'muy_grande']);
            }
            $d = json_decode($cuerpo, true);
            return is_array($d) ? $this->borrador($d, $k, $ahora, $ipH) : self::r(400, ['error' => 'json_no_valido']);
        }
        return self::r(404, ['error' => 'accion_no_valida', 'acciones' => ['GET ?accion=contexto', 'POST ?accion=borrador']]);
    }

    /** @return array<string,mixed> */
    private function contexto(DateTimeImmutable $ahora): array
    {
        $local = $ahora->setTimezone(new DateTimeZone('America/Bogota'));
        $decisiones = [];
        foreach ($this->b->lista(['aprobado', 'publicado', 'descartado', 'leido'], 20) as $x) {
            $decisiones[] = ['id' => (int) $x['id'], 'tipo' => $x['tipo'], 'canal' => $x['canal'], 'titulo' => $x['titulo'], 'estado' => $x['estado'], 'comentario' => $x['comentario']];
        }
        $solicitudes = [];
        foreach ($this->b->solicitudes('abierta') as $s) {
            $solicitudes[] = ['id' => (int) $s['id'], 'tipo' => $s['tipo'], 'canal' => $s['canal'], 'pedido' => $s['pedido'],
                'flujo_id' => $s['flujo_id'] !== null ? (int) $s['flujo_id'] : null, 'flujo' => $s['flujo_nombre'], 'creada_en' => $s['creado_en']];
        }
        return [
            'hoy' => $local->format('Y-m-d'), 'hora_colombia' => $local->format('H:i'), 'dia_semana' => (int) $local->format('N'),
            'reglas' => [
                'Todo lo que envíes queda como borrador en la bandeja del panel. Nada sale sin aprobación humana.',
                'No escribas datos de casos, clientes ni personas: secreto profesional y Ley 1581 de 2012.',
                'Correos del CRM: español de Colombia, con el mismo tono de los pasos ya aprobados del flujo; se puede usar {{empresa}}, {{contacto}} y {{ciudad}}; la firma y el pie legal se agregan solos.',
                'Ley 2300 de 2023: nada comercial domingos ni festivos; mínimo 7 días entre correos a la misma empresa.',
                'Atiende primero las solicitudes abiertas y los borradores con cambios pedidos (usa reemplaza_id).',
            ],
            'solicitudes_abiertas' => $solicitudes,
            'borradores_con_cambios' => array_map(static fn(array $x): array => ['id' => (int) $x['id']] + $x, $this->b->conCambios()),
            'decisiones_recientes' => $decisiones,
            'cifras' => $this->b->cifras(self::f($ahora->modify('-24 hours')), self::f($ahora->modify('-7 days'))),
            'flujos' => $this->b->flujosResumen(),
            'tipos' => array_keys(BandejaDatos::TIPOS), 'canales' => array_keys(BandejaDatos::CANALES),
        ];
    }

    /** @param array<string,mixed> $d @param array<string,mixed> $k */
    private function borrador(array $d, array $k, DateTimeImmutable $ahora, string $ipH): array
    {
        $f = self::f($ahora);
        if ($this->b->creadosDesde((int) $k['id'], self::f($ahora->modify('-24 hours'))) >= self::MAX_BORRADORES_DIA) {
            return self::r(429, ['error' => 'limite_diario', 'detalle' => 'Máximo ' . self::MAX_BORRADORES_DIA . ' borradores al día por llave.']);
        }
        $txt = static fn(string $c, int $max): string => is_string($d[$c] ?? null) ? trim(mb_substr(str_replace("\r\n", "\n", (string) $d[$c]), 0, $max)) : '';
        $int = static fn(string $c): ?int => isset($d[$c]) && (is_int($d[$c]) || (is_string($d[$c]) && ctype_digit($d[$c]))) ? (int) $d[$c] : null;
        $e = [];
        $tipo = $txt('tipo', 20);
        $canal = $txt('canal', 20);
        $titulo = $txt('titulo', 200);
        $asunto = $txt('asunto', 200);
        $cuerpo = $txt('cuerpo', 20000);
        $agente = $txt('agente', 60);
        $fecha = $txt('fecha_sugerida', 10);
        if (!isset(BandejaDatos::TIPOS[$tipo])) {
            $e[] = 'tipo';
        }
        if (!isset(BandejaDatos::CANALES[$canal])) {
            $e[] = 'canal';
        }
        if ($titulo === '') {
            $e[] = 'titulo';
        }
        if ($cuerpo === '') {
            $e[] = 'cuerpo';
        }
        if ($tipo === 'correo' && $asunto === '') {
            $e[] = 'asunto';
        }
        if (preg_match('/^[\p{L}0-9 ._\-]{1,60}$/u', $agente) !== 1) {
            $e[] = 'agente';
        }
        if ($fecha !== '' && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1 || !checkdate((int) substr($fecha, 5, 2), (int) substr($fecha, 8, 2), (int) substr($fecha, 0, 4)))) {
            $e[] = 'fecha_sugerida';
        }
        $sol = $int('solicitud_id');
        if ($sol !== null && (($s = $this->b->solicitud($sol)) === null || $s['estado'] !== 'abierta')) {
            $e[] = 'solicitud_id';
        }
        $rem = $int('reemplaza_id');
        if ($rem !== null && (($x = $this->b->borrador($rem)) === null || $x['estado'] !== 'cambios')) {
            $e[] = 'reemplaza_id';
        }
        $flujo = $int('flujo_id');
        if ($flujo !== null && !$this->existeFlujo($flujo)) {
            $e[] = 'flujo_id';
        }
        if ($e) {
            return self::r(422, ['error' => 'datos_no_validos', 'campos' => $e]);
        }
        $id = $this->b->crear(['tipo' => $tipo, 'canal' => $canal, 'titulo' => $titulo, 'asunto' => $asunto === '' ? null : $asunto, 'cuerpo' => $cuerpo,
            'nota_agente' => $txt('nota', 4000) ?: null, 'agente' => $agente, 'llave_id' => (int) $k['id'], 'solicitud_id' => $sol, 'reemplaza_id' => $rem,
            'flujo_id' => $flujo, 'fecha_sugerida' => $fecha === '' ? null : $fecha], $f);
        if ($sol !== null) {
            $this->b->cerrarSolicitud($sol, 'atendida', $f);
        }
        if ($rem !== null) {
            $this->b->reemplazar($rem, $f);
        }
        $this->panel->registrar(null, 'agente_borrador', 'bandeja:' . $id, $ipH, $f);
        return self::r(201, ['ok' => true, 'id' => $id, 'estado' => 'pendiente']);
    }

    private function existeFlujo(int $id): bool
    {
        foreach ($this->b->flujosResumen() as $f) {
            if ($f['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    /** @return array{codigo:int,json:array<string,mixed>} */
    private static function r(int $codigo, array $json): array
    {
        return ['codigo' => $codigo, 'json' => $json];
    }

    private static function f(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
