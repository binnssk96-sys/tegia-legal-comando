<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/**
 * Datos de la bandeja de aprobación (borradores de los agentes), de las solicitudes "Pedir a la IA"
 * y de las llaves con las que los agentes se conectan. Las llaves solo se guardan como SHA-256.
 */
final class BandejaDatos
{
    public const TIPOS = ['correo' => 'Correo', 'publicacion' => 'Publicación en redes', 'respuesta' => 'Respuesta a un mensaje', 'informe' => 'Informe', 'otro' => 'Otro'];
    public const CANALES = ['correo' => 'Correo', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'whatsapp' => 'WhatsApp', 'panel' => 'Panel'];
    public const ESTADOS = ['pendiente' => 'Por revisar', 'cambios' => 'Pediste cambios', 'aprobado' => 'Aprobado', 'publicado' => 'Publicado', 'leido' => 'Leído',
        'descartado' => 'Descartado', 'reemplazado' => 'Reemplazado por una versión nueva'];

    public function __construct(private PDO $db)
    {
    }

    // ---------- Borradores ----------

    /** @param array<string,mixed> $d */
    public function crear(array $d, string $ahora): int
    {
        $c = ['tipo', 'canal', 'titulo', 'asunto', 'cuerpo', 'nota_agente', 'agente', 'llave_id', 'solicitud_id', 'reemplaza_id', 'flujo_id', 'fecha_sugerida'];
        $v = array_map(static fn(string $k) => $d[$k] ?? null, $c);
        $st = $this->db->prepare('INSERT INTO bandeja (' . implode(', ', $c) . ", estado, creado_en) VALUES (" . implode(', ', array_fill(0, count($c), '?')) . ", 'pendiente', ?)");
        $st->execute([...$v, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function borrador(int $id): ?array
    {
        $st = $this->db->prepare('SELECT b.*, u.nombre AS decidido_por_nombre, f.nombre AS flujo_nombre FROM bandeja b
            LEFT JOIN usuarios_panel u ON u.id = b.decidido_por LEFT JOIN flujos f ON f.id = b.flujo_id WHERE b.id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param list<string> $estados @return list<array<string,mixed>> */
    public function lista(array $estados, int $limite = 100, array $canales = []): array
    {
        $in = implode(', ', array_fill(0, count($estados), '?'));
        $enCanal = $canales ? ' AND canal IN (' . implode(', ', array_fill(0, count($canales), '?')) . ')' : '';
        $st = $this->db->prepare("SELECT id, tipo, canal, titulo, asunto, agente, estado, comentario, flujo_id, fecha_sugerida, creado_en, decidido_en
            FROM bandeja WHERE estado IN ({$in}){$enCanal} ORDER BY creado_en DESC, id DESC LIMIT " . max(1, $limite));
        $st->execute([...$estados, ...$canales]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,int> */
    public function conteos(): array
    {
        $r = array_fill_keys(array_keys(self::ESTADOS), 0);
        foreach ($this->db->query('SELECT estado, COUNT(*) AS n FROM bandeja GROUP BY estado')->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $r[$x['estado']] = (int) $x['n'];
        }
        return $r;
    }

    public function porRevisar(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM bandeja WHERE estado = 'pendiente'")->fetchColumn();
    }

    public function editar(int $id, ?string $asunto, string $cuerpo): void
    {
        $this->db->prepare('UPDATE bandeja SET asunto = ?, cuerpo = ? WHERE id = ?')->execute([$asunto, $cuerpo, $id]);
    }

    public function decidir(int $id, string $estado, int $usuario, string $ahora, ?string $comentario = null, ?string $destino = null): void
    {
        $this->db->prepare('UPDATE bandeja SET estado = ?, decidido_por = ?, decidido_en = ?, comentario = COALESCE(?, comentario), destino = COALESCE(?, destino) WHERE id = ?')
            ->execute([$estado, $usuario, $ahora, $comentario, $destino, $id]);
    }

    /** Una versión nueva reemplaza a la que tenía cambios pedidos. */
    public function reemplazar(int $id, string $ahora): void
    {
        $this->db->prepare("UPDATE bandeja SET estado = 'reemplazado', decidido_en = ? WHERE id = ? AND estado = 'cambios'")->execute([$ahora, $id]);
    }

    /** @return list<array<string,mixed>> Borradores con cambios pedidos: el agente debe rehacerlos. */
    public function conCambios(int $limite = 30): array
    {
        $st = $this->db->query("SELECT id, tipo, canal, titulo, asunto, cuerpo, comentario, flujo_id, solicitud_id, agente FROM bandeja WHERE estado = 'cambios' ORDER BY decidido_en LIMIT " . max(1, $limite));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function creadosDesde(int $llaveId, string $desde): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM bandeja WHERE llave_id = ? AND creado_en >= ?');
        $st->execute([$llaveId, $desde]);
        return (int) $st->fetchColumn();
    }

    // ---------- Solicitudes "Pedir a la IA" ----------

    public function crearSolicitud(string $tipo, string $canal, string $pedido, ?int $flujo, int $usuario, string $ahora): int
    {
        $this->db->prepare("INSERT INTO solicitudes_ia (tipo, canal, pedido, flujo_id, estado, creado_por, creado_en) VALUES (?, ?, ?, ?, 'abierta', ?, ?)")
            ->execute([$tipo, $canal, $pedido, $flujo, $usuario, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function solicitud(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM solicitudes_ia WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function solicitudes(string $estado = 'abierta', int $limite = 50): array
    {
        $st = $this->db->prepare('SELECT s.*, u.nombre AS creado_por_nombre, f.nombre AS flujo_nombre FROM solicitudes_ia s
            LEFT JOIN usuarios_panel u ON u.id = s.creado_por LEFT JOIN flujos f ON f.id = s.flujo_id WHERE s.estado = ? ORDER BY s.creado_en LIMIT ' . max(1, $limite));
        $st->execute([$estado]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function cerrarSolicitud(int $id, string $estado, string $ahora): void
    {
        $this->db->prepare("UPDATE solicitudes_ia SET estado = ?, atendida_en = ? WHERE id = ? AND estado = 'abierta'")->execute([$estado, $ahora, $id]);
    }

    // ---------- Llaves de los agentes ----------

    public function crearLlave(string $nombre, string $sha256, int $usuario, string $ahora): int
    {
        $this->db->prepare('INSERT INTO agentes_llaves (nombre, llave_sha256, creada_por, creada_en) VALUES (?, ?, ?, ?)')->execute([$nombre, $sha256, $usuario, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    /** Llave vigente (no revocada) por su huella. */
    public function llavePorHuella(string $sha256): ?array
    {
        $st = $this->db->prepare('SELECT * FROM agentes_llaves WHERE llave_sha256 = ? AND revocada_en IS NULL');
        $st->execute([$sha256]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function llaves(): array
    {
        return $this->db->query('SELECT id, nombre, creada_en, revocada_en, ultimo_uso FROM agentes_llaves ORDER BY revocada_en IS NOT NULL, creada_en DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function usarLlave(int $id, string $ahora): void
    {
        $this->db->prepare('UPDATE agentes_llaves SET ultimo_uso = ? WHERE id = ?')->execute([$ahora, $id]);
    }

    public function revocarLlave(int $id, string $ahora): void
    {
        $this->db->prepare('UPDATE agentes_llaves SET revocada_en = ? WHERE id = ? AND revocada_en IS NULL')->execute([$ahora, $id]);
    }

    // ---------- Marcas (p. ej. último aviso diario) ----------

    public function marca(string $clave): ?string
    {
        $st = $this->db->prepare('SELECT valor FROM marcas WHERE clave = ?');
        $st->execute([$clave]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    public function fijarMarca(string $clave, string $valor, string $ahora): void
    {
        $this->db->prepare('DELETE FROM marcas WHERE clave = ?')->execute([$clave]);
        $this->db->prepare('INSERT INTO marcas (clave, valor, actualizado_en) VALUES (?, ?, ?)')->execute([$clave, $valor, $ahora]);
    }

    // ---------- Cifras agregadas para los agentes (sin nombres, correos ni casos) ----------

    /** @return array<string,mixed> */
    public function cifras(string $desde24h, string $desde7d): array
    {
        $n = function (string $sql, array $p = []): int {
            $st = $this->db->prepare($sql);
            $st->execute($p);
            return (int) $st->fetchColumn();
        };
        $etapas = [];
        foreach ($this->db->query('SELECT estado, COUNT(*) AS n FROM prospectos GROUP BY estado')->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $etapas[(string) $x['estado']] = (int) $x['n'];
        }
        return [
            'crm_etapas' => $etapas,
            'correos_crm_enviados_24h' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado' AND ocurrido_en >= ?", [$desde24h]),
            'correos_crm_enviados_7d' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado' AND ocurrido_en >= ?", [$desde7d]),
            'correos_crm_fallidos_24h' => $n("SELECT COUNT(*) FROM comunicaciones WHERE estado = 'fallido' AND creado_en >= ?", [$desde24h]),
            'rebotes_7d' => $n("SELECT COUNT(*) FROM comunicaciones WHERE tipo = 'rebote' AND creado_en >= ?", [$desde7d]),
            'respuestas_7d' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'recibido' AND creado_en >= ?", [$desde7d]),
            'envios_crm_por_aprobar' => $n("SELECT COUNT(*) FROM comunicaciones WHERE estado = 'por_aprobar'"),
            'seguimientos_vencidos' => $n("SELECT COUNT(*) FROM prospectos WHERE proximo_seguimiento IS NOT NULL AND proximo_seguimiento < ? AND estado NOT IN ('cliente','no_interesado','no_contactar','rebotado')", [substr($desde24h, 0, 10)]),
            'consultas_sitio_24h' => $n('SELECT COUNT(*) FROM consultas WHERE creada_en >= ?', [$desde24h]),
            'consultas_sitio_sin_atender' => $n("SELECT COUNT(*) FROM consultas WHERE estado = 'nueva'"),
            'suscriptores_confirmados' => $n("SELECT COUNT(DISTINCT contacto_id) FROM autorizaciones WHERE tipo = 'correos' AND confirmada_en IS NOT NULL AND revocada_en IS NULL"),
            'secuencia_fallidos_24h' => $n("SELECT COUNT(*) FROM envios WHERE estado = 'fallido' AND creado_en >= ?", [$desde24h]),
            'bandeja_por_revisar' => $this->porRevisar(),
        ];
    }

    /** @return list<array<string,mixed>> Flujos con sus pasos y resultados agregados (sin empresas). */
    public function flujosResumen(): array
    {
        $flujos = $this->db->query("SELECT f.id, f.nombre, f.descripcion, f.estado,
                (SELECT COUNT(*) FROM inscripciones i WHERE i.flujo_id = f.id) AS inscritas,
                (SELECT COUNT(*) FROM inscripciones i WHERE i.flujo_id = f.id AND i.motivo_fin IN ('respondio','cliente','suscrito')) AS respondieron
            FROM flujos f ORDER BY f.id")->fetchAll(PDO::FETCH_ASSOC);
        $st = $this->db->prepare('SELECT orden, tipo, espera_dias, asunto, cuerpo, tarea FROM flujo_pasos WHERE flujo_id = ? ORDER BY orden');
        foreach ($flujos as &$f) {
            $st->execute([(int) $f['id']]);
            $f['pasos'] = $st->fetchAll(PDO::FETCH_ASSOC);
            $f['id'] = (int) $f['id'];
            $f['inscritas'] = (int) $f['inscritas'];
            $f['respondieron'] = (int) $f['respondieron'];
        }
        return $flujos;
    }
}
