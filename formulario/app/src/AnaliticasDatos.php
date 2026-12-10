<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/**
 * Cifras para las analíticas del panel: campañas del CRM (correos 1 a 1 desde info@tegia-legal.com) y formularios del sitio.
 * Solo cuenta: no lee relatos ni textos. No hay aperturas ni clics porque los correos no llevan rastreadores.
 */
final class AnaliticasDatos
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array<string,mixed> */
    public function crm(string $desde): array
    {
        $uno = fn(string $sql, array $p = []): int => (int) $this->valor($sql, $p);
        $t = [
            'enviados' => $uno("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado'"),
            'contactadas' => $uno("SELECT COUNT(DISTINCT correo) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado'"),
            'respondieron' => $uno("SELECT COUNT(DISTINCT prospecto_id) FROM comunicaciones WHERE direccion = 'recibido' AND tipo IN ('respuesta', 'whatsapp') AND prospecto_id IS NOT NULL"),
            'interesados' => $uno("SELECT COUNT(*) FROM prospectos WHERE estado IN ('interesado', 'reunion')"),
            'clientes' => $uno("SELECT COUNT(*) FROM prospectos WHERE estado = 'cliente'"),
            'suscritos' => $uno("SELECT COUNT(*) FROM autorizaciones WHERE tipo = 'correos' AND canal = 'respuesta-prospeccion'"),
            'bajas' => $uno("SELECT COUNT(*) FROM prospectos WHERE estado = 'no_contactar'"),
            'rebotes' => $uno("SELECT COUNT(*) FROM prospectos WHERE estado = 'rebotado'"),
            'empresas' => $uno('SELECT COUNT(*) FROM prospectos'),
        ];
        $fechas = fn(string $sql): array => $this->columna($sql, [$desde]);
        $flujos = [];
        foreach ($this->filas('SELECT f.id, f.nombre, f.estado FROM flujos f ORDER BY f.id') as $f) {
            $flujos[(int) $f['id']] = $f + ['inscritas' => 0, 'activas' => 0, 'por_aprobar' => 0, 'respondieron' => 0, 'completas' => 0, 'detenidas' => 0, 'pasos' => [], 'resp_paso' => []];
        }
        foreach ($this->filas('SELECT flujo_id, estado, motivo_fin, COUNT(*) AS n FROM inscripciones GROUP BY flujo_id, estado, motivo_fin') as $x) {
            $k = (int) $x['flujo_id'];
            if (!isset($flujos[$k])) {
                continue;
            }
            $n = (int) $x['n'];
            $flujos[$k]['inscritas'] += $n;
            match (true) {
                $x['estado'] === 'activa' => $flujos[$k]['activas'] += $n,
                $x['estado'] === 'por_aprobar' => $flujos[$k]['por_aprobar'] += $n,
                in_array($x['motivo_fin'], ['respondio', 'cliente', 'suscrito'], true) => $flujos[$k]['respondieron'] += $n,
                $x['motivo_fin'] === 'completo' => $flujos[$k]['completas'] += $n,
                default => $flujos[$k]['detenidas'] += $n,
            };
        }
        foreach ($this->filas("SELECT p.flujo_id, p.orden, p.tipo, p.espera_dias, p.asunto, p.tarea, (SELECT COUNT(*) FROM comunicaciones c WHERE c.paso_id = p.id AND c.estado = 'enviado') AS enviados
            FROM flujo_pasos p ORDER BY p.flujo_id, p.orden") as $p) {
            if (isset($flujos[(int) $p['flujo_id']])) {
                $flujos[(int) $p['flujo_id']]['pasos'][(int) $p['orden']] = $p;
            }
        }
        // Respuestas según cuántos correos del flujo había recibido la empresa cuando respondió.
        foreach ($this->filas("SELECT i.flujo_id, (SELECT COUNT(*) FROM comunicaciones c WHERE c.inscripcion_id = i.id AND c.direccion = 'enviado' AND c.estado = 'enviado') AS n
            FROM inscripciones i WHERE i.motivo_fin IN ('respondio', 'cliente', 'suscrito')") as $x) {
            if (isset($flujos[(int) $x['flujo_id']])) {
                $flujos[(int) $x['flujo_id']]['resp_paso'][(int) $x['n']] = ($flujos[(int) $x['flujo_id']]['resp_paso'][(int) $x['n']] ?? 0) + 1;
            }
        }
        $bases = $this->filas("SELECT lote, MAX(origen) AS origen, MAX(origen_detalle) AS origen_detalle, MIN(creado_en) AS creado_en, COUNT(*) AS total,
                SUM(CASE WHEN estado <> 'nuevo' THEN 1 ELSE 0 END) AS contactadas,
                SUM(CASE WHEN estado IN ('respondio', 'interesado', 'reunion', 'cliente', 'no_interesado') THEN 1 ELSE 0 END) AS respondieron,
                SUM(CASE WHEN estado IN ('interesado', 'reunion') THEN 1 ELSE 0 END) AS interesadas,
                SUM(CASE WHEN estado = 'cliente' THEN 1 ELSE 0 END) AS clientes
            FROM prospectos WHERE lote IS NOT NULL GROUP BY lote ORDER BY creado_en DESC");
        return ['totales' => $t,
            'enviados' => $fechas("SELECT ocurrido_en FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado' AND ocurrido_en >= ?"),
            'respuestas' => $fechas("SELECT ocurrido_en FROM comunicaciones WHERE direccion = 'recibido' AND tipo IN ('respuesta', 'whatsapp') AND ocurrido_en >= ?"),
            'flujos' => array_values($flujos), 'bases' => $bases];
    }

    /** @return array<string,mixed> */
    public function sitio(string $desde): array
    {
        $grupo = fn(string $sql, array $p = []): array => array_column($this->filas($sql, $p), 'n', 'k');
        $total = (int) $this->valor('SELECT COUNT(*) FROM consultas WHERE creada_en >= ?', [$desde]);
        return [
            'consultas' => $this->columna('SELECT creada_en FROM consultas WHERE creada_en >= ?', [$desde]),
            'total' => $total,
            'clientes' => (int) $this->valor("SELECT COUNT(*) FROM consultas WHERE creada_en >= ? AND estado = 'cliente'", [$desde]),
            'whatsapp' => (int) $this->valor('SELECT COUNT(*) FROM consultas WHERE creada_en >= ? AND prefiere_whatsapp = 1', [$desde]),
            'areas' => $grupo('SELECT area AS k, COUNT(*) AS n FROM consultas WHERE creada_en >= ? GROUP BY area ORDER BY n DESC', [$desde]),
            'estados' => $grupo('SELECT estado AS k, COUNT(*) AS n FROM consultas WHERE creada_en >= ? GROUP BY estado', [$desde]),
            'origenes' => $grupo('SELECT origen AS k, COUNT(*) AS n FROM consultas WHERE creada_en >= ? GROUP BY origen ORDER BY n DESC', [$desde]),
            'autorizaciones' => $this->filas("SELECT canal, COUNT(*) AS otorgadas, SUM(CASE WHEN confirmada_en IS NOT NULL THEN 1 ELSE 0 END) AS confirmadas,
                SUM(CASE WHEN revocada_en IS NOT NULL THEN 1 ELSE 0 END) AS revocadas FROM autorizaciones WHERE tipo = 'correos' AND otorgada_en >= ? GROUP BY canal ORDER BY otorgadas DESC", [$desde]),
            'secuencia' => $this->filas("SELECT paso, SUM(CASE WHEN estado = 'enviado' THEN 1 ELSE 0 END) AS enviados, SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS pendientes,
                SUM(CASE WHEN estado = 'cancelado' THEN 1 ELSE 0 END) AS cancelados FROM envios GROUP BY paso"),
            'eventos' => $grupo('SELECT evento AS k, COUNT(*) AS n FROM eventos_correo WHERE ocurrido_en >= ? GROUP BY evento ORDER BY n DESC', [$desde]),
            'suprimidos' => (int) $this->valor('SELECT COUNT(*) FROM contactos WHERE suprimido_en IS NOT NULL AND suprimido_en >= ?', [$desde]),
        ];
    }

    private function valor(string $sql, array $p = []): mixed
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchColumn();
    }

    /** @return list<string> */
    private function columna(string $sql, array $p = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string,mixed>> */
    private function filas(string $sql, array $p = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
