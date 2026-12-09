<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/**
 * Lecturas y cambios del portal de clientes. El cliente solo ve SUS casos, y de ellos solo lo que el equipo marcó
 * como visible (actuaciones y pendientes). Nunca la descripción interna del caso, las notas ni los honorarios.
 */
final class PortalDatos
{
    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    // ---------- Acceso ----------

    /** Persona con acceso, solo si está activa y su cliente también. */
    public function porCorreo(string $correo): ?array
    {
        $st = $this->db->prepare("SELECT pu.*, cl.nombre AS cliente FROM portal_usuarios pu JOIN clientes cl ON cl.id = pu.cliente_id
            WHERE pu.correo = ? AND pu.activo = 1 AND cl.estado = 'activo'");
        $st->execute([mb_strtolower(trim($correo))]);
        return $st->fetch() ?: null;
    }

    public function porId(int $id): ?array
    {
        $st = $this->db->prepare("SELECT pu.*, cl.nombre AS cliente, cl.portal_cobros FROM portal_usuarios pu JOIN clientes cl ON cl.id = pu.cliente_id
            WHERE pu.id = ? AND pu.activo = 1 AND cl.estado = 'activo'");
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function porInvitacion(string $sha, string $ahora): ?array
    {
        $st = $this->db->prepare("SELECT pu.id, pu.correo, pu.nombre, cl.nombre AS cliente FROM portal_usuarios pu JOIN clientes cl ON cl.id = pu.cliente_id
            WHERE pu.invitacion_sha256 = ? AND pu.invitacion_expira > ? AND pu.activo = 1 AND cl.estado = 'activo'");
        $st->execute([$sha, $ahora]);
        return $st->fetch() ?: null;
    }

    public function fijarClave(int $id, string $hash): void
    {
        $this->db->prepare('UPDATE portal_usuarios SET clave_hash = ?, invitacion_sha256 = NULL, invitacion_expira = NULL WHERE id = ?')->execute([$hash, $id]);
    }

    /** Enlace para cambiar la contraseña ("la olvidé"). No borra la contraseña actual hasta que se use. */
    public function ponerInvitacion(int $id, string $sha, string $expira): void
    {
        $this->db->prepare('UPDATE portal_usuarios SET invitacion_sha256 = ?, invitacion_expira = ? WHERE id = ?')->execute([$sha, $expira, $id]);
    }

    public function guardarCodigo(int $id, string $hmac, string $expira): void
    {
        $this->db->prepare('UPDATE portal_usuarios SET codigo_hmac = ?, codigo_expira = ?, codigo_intentos = 0 WHERE id = ?')->execute([$hmac, $expira, $id]);
    }

    public function codigoFallido(int $id): void
    {
        $this->db->prepare('UPDATE portal_usuarios SET codigo_intentos = codigo_intentos + 1 WHERE id = ?')->execute([$id]);
    }

    public function ingresoCorrecto(int $id, string $ahora, ?string $nuevoHash = null): void
    {
        $this->db->prepare('UPDATE portal_usuarios SET codigo_hmac = NULL, codigo_expira = NULL, codigo_intentos = 0, ultimo_ingreso = ?' . ($nuevoHash ? ', clave_hash = ?' : '') . ' WHERE id = ?')
            ->execute($nuevoHash ? [$ahora, $nuevoHash, $id] : [$ahora, $id]);
    }

    public function registrar(string $accion, ?string $objeto, string $ipHmac, string $ahora): void
    {
        $this->db->prepare('INSERT INTO registro_panel (usuario_id, accion, objeto, ip_hmac, creado_en) VALUES (NULL, ?, ?, ?, ?)')->execute([$accion, $objeto, $ipHmac, $ahora]);
    }

    public function fallidos(string $campo, string $valor, string $desde): int
    {
        $col = $campo === 'ip' ? 'ip_hmac' : 'objeto';
        $st = $this->db->prepare("SELECT COUNT(*) FROM registro_panel WHERE accion IN ('portal_fallido', 'portal_codigo_fallido') AND {$col} = ? AND creado_en >= ?");
        $st->execute([$valor, $desde]);
        return (int) $st->fetchColumn();
    }

    // ---------- Lo que ve el cliente ----------

    public function casos(int $clienteId): array
    {
        $st = $this->db->prepare("SELECT k.id, k.titulo, k.area, k.estado, k.radicado, k.abierto_en, k.cerrado_en, r.nombre AS responsable,
                (SELECT MAX(a.fecha) FROM actuaciones a WHERE a.caso_id = k.id AND a.visible_cliente = 1) AS ultima_novedad,
                (SELECT COUNT(*) FROM pendientes p WHERE p.caso_id = k.id AND p.visible_cliente = 1 AND p.estado = 'pendiente') AS proximos
            FROM casos k LEFT JOIN usuarios_panel r ON r.id = k.responsable_id WHERE k.cliente_id = ?
            ORDER BY CASE WHEN k.estado = 'cerrado' THEN 1 ELSE 0 END, k.abierto_en DESC, k.id DESC");
        $st->execute([$clienteId]);
        return $st->fetchAll();
    }

    public function caso(int $id, int $clienteId): ?array
    {
        $st = $this->db->prepare('SELECT k.id, k.titulo, k.area, k.estado, k.radicado, k.abierto_en, k.cerrado_en, r.nombre AS responsable, r.correo AS responsable_correo
            FROM casos k LEFT JOIN usuarios_panel r ON r.id = k.responsable_id WHERE k.id = ? AND k.cliente_id = ?');
        $st->execute([$id, $clienteId]);
        return $st->fetch() ?: null;
    }

    public function actuaciones(int $casoId): array
    {
        $st = $this->db->prepare('SELECT fecha, descripcion_cifrada FROM actuaciones WHERE caso_id = ? AND visible_cliente = 1 ORDER BY fecha DESC, id DESC');
        $st->execute([$casoId]);
        return $st->fetchAll();
    }

    public function pendientes(int $casoId): array
    {
        $st = $this->db->prepare("SELECT titulo, vence_en, estado, hecho_en FROM pendientes WHERE caso_id = ? AND visible_cliente = 1
            ORDER BY CASE WHEN estado = 'hecho' THEN 1 ELSE 0 END, CASE WHEN vence_en IS NULL THEN 1 ELSE 0 END, vence_en, id");
        $st->execute([$casoId]);
        return $st->fetchAll();
    }

    public function cobros(int $clienteId): array
    {
        $st = $this->db->prepare("SELECT co.numero, co.concepto, co.valor, co.emitido_en, co.vence_en, co.estado, k.titulo AS caso,
                COALESCE((SELECT SUM(pa.valor) FROM pagos pa WHERE pa.cobro_id = co.id), 0) AS pagado
            FROM cobros co LEFT JOIN casos k ON k.id = co.caso_id WHERE co.cliente_id = ? AND co.estado <> 'anulado' ORDER BY co.emitido_en DESC, co.id DESC");
        $st->execute([$clienteId]);
        return $st->fetchAll();
    }
}
