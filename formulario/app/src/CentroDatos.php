<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/**
 * Datos del centro de comandos: equipo, clientes, casos, actuaciones, pendientes y cobros.
 * Cada consulta respeta el alcance del usuario: sin el permiso "todos_clientes" solo ve los casos donde es
 * responsable o miembro, y los clientes de esos casos (o de los que es responsable).
 * Los campos *_cifrado/*_cifradas llegan y salen cifrados: cifrar/descifrar es trabajo de quien llama.
 */
final class CentroDatos
{
    public const ESTADOS_CASO = ['abierto' => 'Abierto', 'en_curso' => 'En curso', 'en_espera' => 'En espera', 'cerrado' => 'Cerrado'];
    public const MODALIDADES = ['fijo' => 'Valor fijo', 'mensual' => 'Mensualidad', 'por_horas' => 'Por horas', 'exito' => 'Cuota de éxito', 'otro' => 'Otro'];
    public const MEDIOS_PAGO = ['transferencia' => 'Transferencia', 'consignacion' => 'Consignación', 'efectivo' => 'Efectivo', 'tarjeta' => 'Tarjeta', 'otro' => 'Otro'];

    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    // ---------- Alcance ----------

    private function filtroCasos(array $u, string $a = 'k'): string
    {
        if (Permisos::tiene($u, 'todos_clientes')) {
            return '1=1';
        }
        $id = (int) $u['id'];
        return "({$a}.responsable_id = {$id} OR EXISTS (SELECT 1 FROM caso_miembros m WHERE m.caso_id = {$a}.id AND m.usuario_id = {$id}))";
    }

    private function filtroClientes(array $u, string $a = 'cl'): string
    {
        if (Permisos::tiene($u, 'todos_clientes')) {
            return '1=1';
        }
        $id = (int) $u['id'];
        return "({$a}.responsable_id = {$id} OR EXISTS (SELECT 1 FROM casos k WHERE k.cliente_id = {$a}.id AND " . $this->filtroCasos($u) . '))';
    }

    // ---------- Equipo ----------

    public function equipo(): array
    {
        return $this->db->query("SELECT id, correo, nombre, rol, permisos, activo, ultimo_ingreso, invitacion_expira,
                CASE WHEN clave_hash = '' THEN 1 ELSE 0 END AS sin_configurar FROM usuarios_panel ORDER BY rol, nombre")->fetchAll();
    }

    /** Personas activas que se pueden asignar a clientes, casos y pendientes. */
    public function asignables(): array
    {
        return $this->db->query('SELECT id, nombre FROM usuarios_panel WHERE activo = 1 ORDER BY nombre')->fetchAll();
    }

    public function miembroEquipo(int $id): ?array
    {
        $st = $this->db->prepare('SELECT id, correo, nombre, rol, permisos, activo FROM usuarios_panel WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function invitar(string $correo, string $nombre, string $permisos, string $sha, string $expira, string $ahora): int
    {
        $this->db->prepare("INSERT INTO usuarios_panel (correo, nombre, clave_hash, totp_cifrado, creado_en, rol, permisos, activo, invitacion_sha256, invitacion_expira)
            VALUES (?, ?, '', '', ?, 'equipo', ?, 1, ?, ?)")->execute([mb_strtolower(trim($correo)), $nombre, $ahora, $permisos, $sha, $expira]);
        return (int) $this->db->lastInsertId();
    }

    /** Nuevo enlace de acceso: borra la contraseña y la app de verificación anteriores. */
    public function reinvitar(int $id, string $sha, string $expira): void
    {
        $this->db->prepare("UPDATE usuarios_panel SET clave_hash = '', totp_cifrado = '', ultimo_paso_totp = NULL, invitacion_sha256 = ?, invitacion_expira = ? WHERE id = ? AND rol <> 'admin'")
            ->execute([$sha, $expira, $id]);
    }

    public function actualizarMiembro(int $id, string $nombre, string $permisos, bool $activo): void
    {
        $this->db->prepare("UPDATE usuarios_panel SET nombre = ?, permisos = ?, activo = ? WHERE id = ? AND rol <> 'admin'")
            ->execute([$nombre, $permisos, $activo ? 1 : 0, $id]);
    }

    public function usuarioPorInvitacion(string $sha, string $ahora): ?array
    {
        $st = $this->db->prepare('SELECT id, correo, nombre FROM usuarios_panel WHERE invitacion_sha256 = ? AND invitacion_expira > ? AND activo = 1');
        $st->execute([$sha, $ahora]);
        return $st->fetch() ?: null;
    }

    public function completarInvitacion(int $id, string $claveHash, string $totpCifrado): void
    {
        $this->db->prepare('UPDATE usuarios_panel SET clave_hash = ?, totp_cifrado = ?, invitacion_sha256 = NULL, invitacion_expira = NULL WHERE id = ?')
            ->execute([$claveHash, $totpCifrado, $id]);
    }

    // ---------- Clientes ----------

    public function clientes(array $u, string $buscar = '', bool $inactivos = false): array
    {
        $sql = "SELECT cl.id, cl.tipo, cl.nombre, cl.correo, cl.telefono, cl.ciudad, cl.estado, r.nombre AS responsable,
                  (SELECT COUNT(*) FROM casos k WHERE k.cliente_id = cl.id AND k.estado <> 'cerrado') AS casos_activos
                FROM clientes cl LEFT JOIN usuarios_panel r ON r.id = cl.responsable_id
                WHERE " . $this->filtroClientes($u) . ($inactivos ? '' : " AND cl.estado = 'activo'");
        $p = [];
        if ($buscar !== '') {
            $sql .= ' AND (cl.nombre LIKE ? OR cl.correo LIKE ?)';
            $p = ['%' . $buscar . '%', '%' . $buscar . '%'];
        }
        $st = $this->db->prepare($sql . ' ORDER BY cl.nombre LIMIT 500');
        $st->execute($p);
        return $st->fetchAll();
    }

    public function cliente(int $id, array $u): ?array
    {
        $st = $this->db->prepare('SELECT cl.*, r.nombre AS responsable FROM clientes cl LEFT JOIN usuarios_panel r ON r.id = cl.responsable_id WHERE cl.id = ? AND ' . $this->filtroClientes($u));
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** @param array{tipo:string,nombre:string,documento_cifrado:?string,correo:?string,telefono:?string,ciudad:?string,responsable_id:?int,notas_cifradas:?string,contacto_id?:?int} $d */
    public function crearCliente(array $d, string $ahora): int
    {
        $this->db->prepare('INSERT INTO clientes (tipo, nombre, documento_cifrado, correo, telefono, ciudad, contacto_id, responsable_id, notas_cifradas, estado, creado_en, actualizado_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'activo\', ?, ?)')
            ->execute([$d['tipo'], $d['nombre'], $d['documento_cifrado'], $d['correo'], $d['telefono'], $d['ciudad'], $d['contacto_id'] ?? null, $d['responsable_id'], $d['notas_cifradas'], $ahora, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function actualizarCliente(int $id, array $d, string $estado, string $ahora): void
    {
        $this->db->prepare('UPDATE clientes SET tipo = ?, nombre = ?, documento_cifrado = ?, correo = ?, telefono = ?, ciudad = ?, responsable_id = ?, notas_cifradas = ?, estado = ?, actualizado_en = ? WHERE id = ?')
            ->execute([$d['tipo'], $d['nombre'], $d['documento_cifrado'], $d['correo'], $d['telefono'], $d['ciudad'], $d['responsable_id'], $d['notas_cifradas'], $estado, $ahora, $id]);
    }

    /** Enlace a la carpeta de Google Drive (clientes o casos). Solo se guardan enlaces de drive.google.com. */
    public function fijarCarpetaDrive(string $tabla, int $id, ?string $url, string $ahora): void
    {
        if (!in_array($tabla, ['clientes', 'casos'], true)) {
            return;
        }
        $this->db->prepare("UPDATE {$tabla} SET carpeta_drive = ?, actualizado_en = ? WHERE id = ?")->execute([$url, $ahora, $id]);
    }

    public function clientePorContacto(int $contactoId): ?int
    {
        $st = $this->db->prepare('SELECT id FROM clientes WHERE contacto_id = ? ORDER BY id LIMIT 1');
        $st->execute([$contactoId]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    // ---------- Casos ----------

    public function casos(array $u, ?int $clienteId = null, bool $cerrados = true): array
    {
        $sql = 'SELECT k.id, k.cliente_id, k.titulo, k.area, k.estado, k.radicado, k.abierto_en, k.cerrado_en, cl.nombre AS cliente, r.nombre AS responsable,
                  (SELECT COUNT(*) FROM pendientes p WHERE p.caso_id = k.id AND p.estado = \'pendiente\') AS pendientes
                FROM casos k JOIN clientes cl ON cl.id = k.cliente_id LEFT JOIN usuarios_panel r ON r.id = k.responsable_id
                WHERE ' . $this->filtroCasos($u) . ($clienteId !== null ? ' AND k.cliente_id = ' . $clienteId : '') . ($cerrados ? '' : " AND k.estado <> 'cerrado'")
            . " ORDER BY CASE WHEN k.estado = 'cerrado' THEN 1 ELSE 0 END, k.abierto_en DESC, k.id DESC LIMIT 500";
        return $this->db->query($sql)->fetchAll();
    }

    public function caso(int $id, array $u): ?array
    {
        $st = $this->db->prepare('SELECT k.*, cl.nombre AS cliente, r.nombre AS responsable FROM casos k JOIN clientes cl ON cl.id = k.cliente_id
            LEFT JOIN usuarios_panel r ON r.id = k.responsable_id WHERE k.id = ? AND ' . $this->filtroCasos($u));
        $st->execute([$id]);
        $k = $st->fetch();
        if (!$k) {
            return null;
        }
        $m = $this->db->prepare('SELECT u.id, u.nombre FROM caso_miembros m JOIN usuarios_panel u ON u.id = m.usuario_id WHERE m.caso_id = ? ORDER BY u.nombre');
        $m->execute([$id]);
        $k['miembros'] = $m->fetchAll();
        return $k;
    }

    /** @param array{titulo:string,area:string,estado:string,radicado:?string,descripcion_cifrada:?string,responsable_id:?int,honorarios_modalidad:?string,honorarios_valor:?int,abierto_en:string} $d */
    public function crearCaso(int $clienteId, array $d, string $ahora): int
    {
        $this->db->prepare('INSERT INTO casos (cliente_id, titulo, area, estado, radicado, descripcion_cifrada, responsable_id, honorarios_modalidad, honorarios_valor, abierto_en, creado_en, actualizado_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$clienteId, $d['titulo'], $d['area'], $d['estado'], $d['radicado'], $d['descripcion_cifrada'], $d['responsable_id'], $d['honorarios_modalidad'], $d['honorarios_valor'], $d['abierto_en'], $ahora, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function actualizarCaso(int $id, array $d, ?string $cerradoEn, string $ahora): void
    {
        $this->db->prepare('UPDATE casos SET titulo = ?, area = ?, estado = ?, radicado = ?, descripcion_cifrada = ?, responsable_id = ?, honorarios_modalidad = ?, honorarios_valor = ?, abierto_en = ?, cerrado_en = ?, actualizado_en = ? WHERE id = ?')
            ->execute([$d['titulo'], $d['area'], $d['estado'], $d['radicado'], $d['descripcion_cifrada'], $d['responsable_id'], $d['honorarios_modalidad'], $d['honorarios_valor'], $d['abierto_en'], $cerradoEn, $ahora, $id]);
    }

    /** @param array<int,int> $usuarios */
    public function ponerMiembros(int $casoId, array $usuarios): void
    {
        $this->db->prepare('DELETE FROM caso_miembros WHERE caso_id = ?')->execute([$casoId]);
        $st = $this->db->prepare('INSERT INTO caso_miembros (caso_id, usuario_id) VALUES (?, ?)');
        foreach (array_unique($usuarios) as $uid) {
            $st->execute([$casoId, $uid]);
        }
    }

    /** Agrega a alguien al equipo del caso si no es el responsable ni miembro. */
    public function agregarMiembro(int $casoId, int $usuarioId): void
    {
        $st = $this->db->prepare('SELECT (SELECT COUNT(*) FROM casos WHERE id = ? AND responsable_id = ?) + (SELECT COUNT(*) FROM caso_miembros WHERE caso_id = ? AND usuario_id = ?)');
        $st->execute([$casoId, $usuarioId, $casoId, $usuarioId]);
        if ((int) $st->fetchColumn() === 0) {
            $this->db->prepare('INSERT INTO caso_miembros (caso_id, usuario_id) VALUES (?, ?)')->execute([$casoId, $usuarioId]);
        }
    }

    // ---------- Actuaciones ----------

    public function actuaciones(int $casoId): array
    {
        $st = $this->db->prepare('SELECT a.id, a.fecha, a.descripcion_cifrada, a.visible_cliente, a.creado_en, u.nombre AS autor FROM actuaciones a
            LEFT JOIN usuarios_panel u ON u.id = a.usuario_id WHERE a.caso_id = ? ORDER BY a.fecha DESC, a.id DESC');
        $st->execute([$casoId]);
        return $st->fetchAll();
    }

    public function crearActuacion(int $casoId, string $fecha, string $descripcionCifrada, bool $visible, int $uid, string $ahora): int
    {
        $this->db->prepare('INSERT INTO actuaciones (caso_id, fecha, descripcion_cifrada, visible_cliente, usuario_id, creado_en) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$casoId, $fecha, $descripcionCifrada, $visible ? 1 : 0, $uid, $ahora]);
        $this->tocarCaso($casoId, $ahora);
        return (int) $this->db->lastInsertId();
    }

    // ---------- Pendientes ----------

    /** @param 'mios'|'todos' $quien */
    public function pendientes(array $u, string $quien = 'todos', ?int $casoId = null, bool $conHechos = false): array
    {
        $sql = 'SELECT p.*, k.titulo AS caso, k.cliente_id, cl.nombre AS cliente, r.nombre AS responsable FROM pendientes p
                JOIN casos k ON k.id = p.caso_id JOIN clientes cl ON cl.id = k.cliente_id LEFT JOIN usuarios_panel r ON r.id = p.responsable_id
                WHERE ' . $this->filtroCasos($u)
            . ($quien === 'mios' ? ' AND p.responsable_id = ' . (int) $u['id'] : '')
            . ($casoId !== null ? ' AND p.caso_id = ' . $casoId : '')
            . ($conHechos ? '' : " AND p.estado = 'pendiente'")
            . " ORDER BY CASE WHEN p.estado = 'hecho' THEN 1 ELSE 0 END, CASE WHEN p.vence_en IS NULL THEN 1 ELSE 0 END, p.vence_en, CASE WHEN p.prioridad = 'alta' THEN 0 ELSE 1 END, p.id LIMIT 500";
        return $this->db->query($sql)->fetchAll();
    }

    public function pendiente(int $id, array $u): ?array
    {
        $st = $this->db->prepare('SELECT p.* FROM pendientes p JOIN casos k ON k.id = p.caso_id WHERE p.id = ? AND ' . $this->filtroCasos($u));
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function crearPendiente(int $casoId, string $titulo, ?string $vence, string $prioridad, ?int $responsable, bool $visible, int $uid, string $ahora): int
    {
        $this->db->prepare('INSERT INTO pendientes (caso_id, titulo, vence_en, prioridad, estado, responsable_id, visible_cliente, creado_por, creado_en) VALUES (?, ?, ?, ?, \'pendiente\', ?, ?, ?, ?)')
            ->execute([$casoId, $titulo, $vence, $prioridad, $responsable, $visible ? 1 : 0, $uid, $ahora]);
        $this->tocarCaso($casoId, $ahora);
        return (int) $this->db->lastInsertId();
    }

    public function marcarPendiente(int $id, bool $hecho, string $ahora): void
    {
        $this->db->prepare('UPDATE pendientes SET estado = ?, hecho_en = ? WHERE id = ?')->execute([$hecho ? 'hecho' : 'pendiente', $hecho ? $ahora : null, $id]);
    }

    // ---------- Cobros y pagos ----------

    public function cobros(?string $estado = null, ?int $clienteId = null, ?int $casoId = null): array
    {
        $w = [];
        $p = [];
        if ($estado !== null) {
            $w[] = 'co.estado = ?';
            $p[] = $estado;
        }
        if ($clienteId !== null) {
            $w[] = 'co.cliente_id = ?';
            $p[] = $clienteId;
        }
        if ($casoId !== null) {
            $w[] = 'co.caso_id = ?';
            $p[] = $casoId;
        }
        $st = $this->db->prepare('SELECT co.*, cl.nombre AS cliente, k.titulo AS caso, COALESCE((SELECT SUM(pa.valor) FROM pagos pa WHERE pa.cobro_id = co.id), 0) AS pagado
            FROM cobros co JOIN clientes cl ON cl.id = co.cliente_id LEFT JOIN casos k ON k.id = co.caso_id'
            . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY co.emitido_en DESC, co.id DESC LIMIT 500');
        $st->execute($p);
        return $st->fetchAll();
    }

    public function cobro(int $id): ?array
    {
        $st = $this->db->prepare('SELECT co.*, cl.nombre AS cliente, k.titulo AS caso, COALESCE((SELECT SUM(pa.valor) FROM pagos pa WHERE pa.cobro_id = co.id), 0) AS pagado
            FROM cobros co JOIN clientes cl ON cl.id = co.cliente_id LEFT JOIN casos k ON k.id = co.caso_id WHERE co.id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c) {
            return null;
        }
        $pa = $this->db->prepare('SELECT pa.fecha, pa.valor, pa.medio, u.nombre AS registro FROM pagos pa LEFT JOIN usuarios_panel u ON u.id = pa.registrado_por WHERE pa.cobro_id = ? ORDER BY pa.fecha, pa.id');
        $pa->execute([$id]);
        $c['pagos'] = $pa->fetchAll();
        return $c;
    }

    /** Numera CC-AAAA-001, CC-AAAA-002… por año de emisión. */
    public function crearCobro(int $clienteId, ?int $casoId, string $concepto, int $valor, string $emitido, ?string $vence, ?string $referencia, int $uid, string $ahora): int
    {
        $anio = substr($emitido, 0, 4);
        $st = $this->db->prepare('SELECT numero FROM cobros WHERE numero LIKE ?');
        $st->execute(['CC-' . $anio . '-%']);
        $max = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $max = max($max, (int) substr((string) $n, 8));
        }
        $this->db->prepare('INSERT INTO cobros (numero, cliente_id, caso_id, concepto, valor, emitido_en, vence_en, estado, referencia, creado_por, creado_en) VALUES (?, ?, ?, ?, ?, ?, ?, \'pendiente\', ?, ?, ?)')
            ->execute([sprintf('CC-%s-%03d', $anio, $max + 1), $clienteId, $casoId, $concepto, $valor, $emitido, $vence, $referencia, $uid, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    /** Registra un pago; si cubre el saldo, el cobro queda pagado. */
    public function registrarPago(int $cobroId, string $fecha, int $valor, string $medio, int $uid, string $ahora): void
    {
        $this->db->prepare('INSERT INTO pagos (cobro_id, fecha, valor, medio, registrado_por, creado_en) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$cobroId, $fecha, $valor, $medio, $uid, $ahora]);
        $c = $this->cobro($cobroId);
        if ($c !== null && $c['estado'] === 'pendiente' && (int) $c['pagado'] >= (int) $c['valor']) {
            $this->db->prepare("UPDATE cobros SET estado = 'pagado' WHERE id = ?")->execute([$cobroId]);
        }
    }

    public function anularCobro(int $id): void
    {
        $this->db->prepare("UPDATE cobros SET estado = 'anulado' WHERE id = ? AND estado = 'pendiente'")->execute([$id]);
    }

    // ---------- Portal de clientes (lado del equipo) ----------

    public function accesosPortal(int $clienteId): array
    {
        $st = $this->db->prepare("SELECT id, correo, nombre, activo, ultimo_ingreso, invitacion_expira, CASE WHEN clave_hash = '' THEN 1 ELSE 0 END AS sin_clave
            FROM portal_usuarios WHERE cliente_id = ? ORDER BY activo DESC, nombre");
        $st->execute([$clienteId]);
        return $st->fetchAll();
    }

    public function accesoPortal(int $id): ?array
    {
        $st = $this->db->prepare('SELECT pu.*, cl.nombre AS cliente FROM portal_usuarios pu JOIN clientes cl ON cl.id = pu.cliente_id WHERE pu.id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public function correoPortalEnUso(string $correo): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM portal_usuarios WHERE correo = ?');
        $st->execute([mb_strtolower(trim($correo))]);
        return (int) $st->fetchColumn() > 0;
    }

    public function invitarPortal(int $clienteId, string $correo, string $nombre, string $sha, string $expira, int $uid, string $ahora): int
    {
        $this->db->prepare("INSERT INTO portal_usuarios (cliente_id, correo, nombre, clave_hash, activo, invitacion_sha256, invitacion_expira, creado_por, creado_en) VALUES (?, ?, ?, '', 1, ?, ?, ?, ?)")
            ->execute([$clienteId, mb_strtolower(trim($correo)), $nombre, $sha, $expira, $uid, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    /** Enlace nuevo enviado por el equipo: reactiva el acceso y anula la contraseña anterior. */
    public function reinvitarPortal(int $id, string $sha, string $expira): void
    {
        $this->db->prepare("UPDATE portal_usuarios SET activo = 1, clave_hash = '', codigo_hmac = NULL, codigo_expira = NULL, invitacion_sha256 = ?, invitacion_expira = ? WHERE id = ?")
            ->execute([$sha, $expira, $id]);
    }

    public function quitarPortal(int $id): void
    {
        $this->db->prepare('UPDATE portal_usuarios SET activo = 0, codigo_hmac = NULL, codigo_expira = NULL, invitacion_sha256 = NULL, invitacion_expira = NULL WHERE id = ?')->execute([$id]);
    }

    public function ponerPortalCobros(int $clienteId, bool $mostrar): void
    {
        $this->db->prepare('UPDATE clientes SET portal_cobros = ? WHERE id = ?')->execute([$mostrar ? 1 : 0, $clienteId]);
    }

    /** Personas que ya entran al portal (activas y con contraseña), para avisarles de novedades. */
    public function destinatariosPortal(int $clienteId): array
    {
        $st = $this->db->prepare("SELECT correo, nombre FROM portal_usuarios WHERE cliente_id = ? AND activo = 1 AND clave_hash <> ''");
        $st->execute([$clienteId]);
        return $st->fetchAll();
    }

    // ---------- Inicio ----------

    /** @return array{casos_activos:int,vencidos:int,semana:int,por_cobrar:int,cobros_vencidos:int} */
    public function resumen(array $u, string $hoy, string $enSieteDias): array
    {
        $n = fn(string $sql): int => (int) $this->db->query($sql)->fetchColumn();
        $fc = $this->filtroCasos($u);
        $base = "FROM pendientes p JOIN casos k ON k.id = p.caso_id WHERE {$fc} AND p.estado = 'pendiente' AND p.vence_en IS NOT NULL";
        $hoyQ = $this->db->quote($hoy);
        return [
            'casos_activos' => $n("SELECT COUNT(*) FROM casos k WHERE {$fc} AND k.estado <> 'cerrado'"),
            'vencidos' => $n("SELECT COUNT(*) {$base} AND p.vence_en < {$hoyQ}"),
            'semana' => $n("SELECT COUNT(*) {$base} AND p.vence_en >= {$hoyQ} AND p.vence_en <= " . $this->db->quote($enSieteDias)),
            'por_cobrar' => $n("SELECT COALESCE(SUM(co.valor - COALESCE((SELECT SUM(pa.valor) FROM pagos pa WHERE pa.cobro_id = co.id), 0)), 0) FROM cobros co WHERE co.estado = 'pendiente'"),
            'cobros_vencidos' => $n("SELECT COUNT(*) FROM cobros co WHERE co.estado = 'pendiente' AND co.vence_en IS NOT NULL AND co.vence_en < {$hoyQ}"),
        ];
    }

    private function tocarCaso(int $casoId, string $ahora): void
    {
        $this->db->prepare('UPDATE casos SET actualizado_en = ? WHERE id = ?')->execute([$ahora, $casoId]);
    }
}
