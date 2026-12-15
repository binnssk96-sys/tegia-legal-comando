<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/** Consultas del panel privado. Solo lectura de casos y cambios de estado/nota; nada se borra desde aquí. */
final class PanelDatos
{
    public const ESTADOS = [
        'nueva' => 'Nueva',
        'en_revision' => 'En revisión',
        'respondida' => 'Respondida',
        'cliente' => 'Ahora es cliente',
        'descartada' => 'Descartada',
    ];

    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    // ---------- Usuarios y bitácora ----------

    public function hayUsuarios(): bool
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM usuarios_panel')->fetchColumn() > 0;
    }

    public function usuarioPorCorreo(string $correo): ?array
    {
        $st = $this->db->prepare('SELECT * FROM usuarios_panel WHERE correo = ?');
        $st->execute([mb_strtolower(trim($correo))]);
        return $st->fetch() ?: null;
    }

    public function usuario(int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, correo, nombre, rol, permisos, activo, tema FROM usuarios_panel WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** Modo claro u oscuro que eligió cada usuario. */
    public function guardarTema(int $id, string $tema): void
    {
        $this->db->prepare('UPDATE usuarios_panel SET tema = ? WHERE id = ?')->execute([$tema, $id]);
    }

    /** Primera cuenta (la cuenta madre): queda como administradora. */
    public function crearUsuario(string $correo, string $nombre, string $claveHash, string $totpCifrado, string $ahora): int
    {
        $this->db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol) VALUES (?, ?, ?, ?, ?, 'admin')")
            ->execute([mb_strtolower(trim($correo)), $nombre, $claveHash, $totpCifrado, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function ingresoCorrecto(int $id, int $pasoTotp, string $ahora, ?string $nuevoHash = null): void
    {
        $this->db->prepare('UPDATE usuarios_panel SET ultimo_paso_totp = ?, ultimo_ingreso = ?' . ($nuevoHash ? ', clave_hash = ?' : '') . ' WHERE id = ?')
            ->execute($nuevoHash ? [$pasoTotp, $ahora, $nuevoHash, $id] : [$pasoTotp, $ahora, $id]);
    }

    /** Huella de la contraseña y la app de verificación: si cambia, las sesiones abiertas con la anterior se cierran. */
    public function huellaAcceso(int $id): string
    {
        $st = $this->db->prepare('SELECT clave_hash, totp_cifrado FROM usuarios_panel WHERE id = ?');
        $st->execute([$id]);
        $f = $st->fetch();
        return $f ? substr(hash('sha256', $f['clave_hash'] . '|' . $f['totp_cifrado']), 0, 32) : '';
    }

    /** Cambia la app de verificación (y la contraseña si llega una nueva) de quien está en sesión. */
    public function cambiarAcceso(int $id, string $totpCifrado, int $pasoTotp, ?string $nuevoHash): void
    {
        $this->db->prepare('UPDATE usuarios_panel SET totp_cifrado = ?, ultimo_paso_totp = ?' . ($nuevoHash ? ', clave_hash = ?' : '') . ' WHERE id = ?')
            ->execute($nuevoHash ? [$totpCifrado, $pasoTotp, $nuevoHash, $id] : [$totpCifrado, $pasoTotp, $id]);
    }

    /** Intentos fallidos de cambiar el acceso desde una sesión (contraseña actual equivocada). */
    public function fallidosCambio(int $id, string $desde): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM registro_panel WHERE accion = 'cambio_acceso_fallido' AND usuario_id = ? AND creado_en >= ?");
        $st->execute([$id, $desde]);
        return (int) $st->fetchColumn();
    }

    public function registrar(?int $usuario, string $accion, ?string $objeto, string $ipHmac, string $ahora): void
    {
        $this->db->prepare('INSERT INTO registro_panel (usuario_id, accion, objeto, ip_hmac, creado_en) VALUES (?, ?, ?, ?, ?)')
            ->execute([$usuario, $accion, $objeto, $ipHmac, $ahora]);
    }

    public function fallidos(string $campo, string $valor, string $desde): int
    {
        $col = $campo === 'ip' ? 'ip_hmac' : 'objeto';
        $st = $this->db->prepare("SELECT COUNT(*) FROM registro_panel WHERE accion = 'ingreso_fallido' AND {$col} = ? AND creado_en >= ?");
        $st->execute([$valor, $desde]);
        return (int) $st->fetchColumn();
    }

    /** Cuenta registros de una acción desde una IP (p. ej. llaves de agentes equivocadas). */
    public function fallidosAccion(string $accion, string $ipHmac, string $desde): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM registro_panel WHERE accion = ? AND ip_hmac = ? AND creado_en >= ?');
        $st->execute([$accion, $ipHmac, $desde]);
        return (int) $st->fetchColumn();
    }

    public function actividad(int $limite = 100): array
    {
        return $this->db->query('SELECT r.creado_en, r.accion, r.objeto, u.nombre FROM registro_panel r LEFT JOIN usuarios_panel u ON u.id = r.usuario_id
            ORDER BY r.id DESC LIMIT ' . max(1, $limite))->fetchAll();
    }

    // ---------- Consultas ----------

    public function resumen(): array
    {
        $q = fn(string $sql): int => (int) $this->db->query($sql)->fetchColumn();
        return [
            'nuevas' => $q("SELECT COUNT(*) FROM consultas WHERE estado = 'nueva'"),
            'total' => $q('SELECT COUNT(*) FROM consultas'),
            'suscritos' => $q("SELECT COUNT(DISTINCT contacto_id) FROM autorizaciones WHERE tipo = 'correos' AND confirmada_en IS NOT NULL AND revocada_en IS NULL"),
            'bajas' => $q("SELECT COUNT(DISTINCT contacto_id) FROM autorizaciones WHERE tipo = 'correos' AND revocada_en IS NOT NULL"),
        ];
    }

    public function consultas(?string $estado, int $limite = 200): array
    {
        $sql = "SELECT q.id, q.area, q.estado, q.creada_en, q.prefiere_whatsapp, q.acuse_enviado, c.nombre, c.correo,
                  (SELECT COUNT(*) FROM autorizaciones a WHERE a.consulta_id = q.id AND a.tipo = 'correos') AS pidio_correos
                FROM consultas q JOIN contactos c ON c.id = q.contacto_id"
            . ($estado !== null ? ' WHERE q.estado = ?' : '') . ' ORDER BY q.creada_en DESC, q.id DESC LIMIT ' . max(1, $limite);
        $st = $this->db->prepare($sql);
        $st->execute($estado !== null ? [$estado] : []);
        return $st->fetchAll();
    }

    public function consulta(int $id): ?array
    {
        $st = $this->db->prepare('SELECT q.*, c.nombre, c.correo, c.telefono, c.suprimido_en, c.motivo_supresion FROM consultas q JOIN contactos c ON c.id = q.contacto_id WHERE q.id = ?');
        $st->execute([$id]);
        $q = $st->fetch();
        if (!$q) {
            return null;
        }
        $a = $this->db->prepare('SELECT tipo, version_texto, texto, otorgada_en, confirmada_en, revocada_en, canal FROM autorizaciones WHERE contacto_id = ? ORDER BY otorgada_en DESC, id DESC');
        $a->execute([$q['contacto_id']]);
        $q['autorizaciones'] = $a->fetchAll();
        $e = $this->db->prepare('SELECT paso, estado, programado_en, enviado_en FROM envios WHERE contacto_id = ? ORDER BY programado_en');
        $e->execute([$q['contacto_id']]);
        $q['envios'] = $e->fetchAll();
        $v = $this->db->prepare('SELECT evento, categoria, ocurrido_en FROM eventos_correo WHERE contacto_id = ? ORDER BY ocurrido_en DESC LIMIT 50');
        $v->execute([$q['contacto_id']]);
        $q['eventos'] = $v->fetchAll();
        $o = $this->db->prepare('SELECT id, area, creada_en, estado FROM consultas WHERE contacto_id = ? AND id <> ? ORDER BY creada_en DESC');
        $o->execute([$q['contacto_id'], $id]);
        $q['otras'] = $o->fetchAll();
        return $q;
    }

    public function actualizarConsulta(int $id, string $estado, ?string $notaCifrada, string $ahora): void
    {
        if (!isset(self::ESTADOS[$estado])) {
            throw new \InvalidArgumentException('Estado no válido');
        }
        $this->db->prepare('UPDATE consultas SET estado = ?, nota_cifrada = ?, actualizada_en = ? WHERE id = ?')
            ->execute([$estado, $notaCifrada, $ahora, $id]);
    }

    // ---------- Suscriptores ----------

    public function suscriptores(int $limite = 500): array
    {
        return $this->db->query("SELECT c.id, c.nombre, c.correo, c.suprimido_en, c.motivo_supresion,
                MIN(a.otorgada_en) AS otorgada_en, MAX(a.confirmada_en) AS confirmada_en, MAX(a.revocada_en) AS revocada_en,
                (SELECT COUNT(*) FROM envios e WHERE e.contacto_id = c.id AND e.estado = 'enviado') AS enviados,
                (SELECT MIN(e.programado_en) FROM envios e WHERE e.contacto_id = c.id AND e.estado = 'pendiente') AS proximo
            FROM contactos c JOIN autorizaciones a ON a.contacto_id = c.id AND a.tipo = 'correos'
            GROUP BY c.id, c.nombre, c.correo, c.suprimido_en, c.motivo_supresion
            ORDER BY otorgada_en DESC LIMIT " . max(1, $limite))->fetchAll();
    }
}
