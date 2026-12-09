<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/**
 * Datos de la prospección (fase 3): prospectos de la Cámara de Comercio, comunicaciones con cada correo,
 * plantillas con aprobación y tandas. Fechas en UTC ('Y-m-d H:i:s'); proximo_seguimiento es fecha local (Y-m-d).
 */
final class ProspeccionDatos
{
    public const ESTADOS = [
        'nuevo' => 'Sin contactar', 'contactado' => 'Contactado', 'respondio' => 'Respondió', 'interesado' => 'Interesado',
        'reunion' => 'Reunión agendada', 'cliente' => 'Cliente', 'no_interesado' => 'No interesado',
        'no_contactar' => 'No contactar', 'rebotado' => 'Correo inválido',
    ];
    /** Estados en los que no se le vuelve a enviar nada de prospección. */
    public const CERRADOS = ['cliente', 'no_interesado', 'no_contactar', 'rebotado'];
    /** Estados de seguimiento personal (sin correos automáticos). */
    public const EN_CONVERSACION = ['respondio', 'interesado', 'reunion'];
    public const ORIGENES = ['camara' => 'Cámara de Comercio (registro mercantil)', 'referido' => 'Referido', 'evento' => 'Evento', 'otro' => 'Otro'];

    public function __construct(private PDO $db)
    {
    }

    public function bd(): PDO
    {
        return $this->db;
    }

    // ---------- Importación ----------

    /**
     * @param list<array<string,string>> $filas con claves empresa, nit, correo, contacto, cargo, telefono, ciudad, sector
     * @param array{origen:string,detalle:string,lote:string,usuario:int} $meta
     * @return array{nuevos:int,duplicados:int,invalidos:int,ya_suscritos:int,no_contactar:int}
     */
    public function importar(array $filas, array $meta, string $ahora): array
    {
        $r = ['nuevos' => 0, 'duplicados' => 0, 'invalidos' => 0, 'ya_suscritos' => 0, 'no_contactar' => 0];
        $existe = $this->db->prepare('SELECT 1 FROM prospectos WHERE correo = ?');
        $contacto = $this->db->prepare("SELECT c.id, c.suprimido_en,
                (SELECT COUNT(*) FROM autorizaciones a WHERE a.contacto_id = c.id AND a.tipo = 'correos' AND a.confirmada_en IS NOT NULL AND a.revocada_en IS NULL) AS vigentes,
                (SELECT COUNT(*) FROM autorizaciones a WHERE a.contacto_id = c.id AND a.tipo = 'correos' AND a.revocada_en IS NOT NULL) AS revocadas
            FROM contactos c WHERE c.correo = ?");
        $ins = $this->db->prepare('INSERT INTO prospectos (empresa, nit, correo, contacto, cargo, telefono, ciudad, sector, origen, origen_detalle, lote, estado,
                contacto_id, responsable_id, creado_por, creado_en, actualizado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $this->db->beginTransaction();
        try {
            foreach ($filas as $f) {
                $correo = mb_strtolower(trim((string) ($f['correo'] ?? '')));
                $empresa = trim((string) ($f['empresa'] ?? ''));
                if ($empresa === '' || $correo === '' || filter_var($correo, FILTER_VALIDATE_EMAIL) === false || mb_strlen($correo) > 254) {
                    $r['invalidos']++;
                    continue;
                }
                $existe->execute([$correo]);
                if ($existe->fetchColumn()) {
                    $r['duplicados']++;
                    continue;
                }
                $contacto->execute([$correo]);
                $c = $contacto->fetch(PDO::FETCH_ASSOC) ?: null;
                $estado = 'nuevo';
                $contactoId = null;
                if ($c !== null && ($c['suprimido_en'] !== null || ((int) $c['revocadas'] > 0 && (int) $c['vigentes'] === 0))) {
                    $estado = 'no_contactar';          // se dio de baja, rebotó o marcó spam desde el sitio
                    $r['no_contactar']++;
                } elseif ($c !== null && (int) $c['vigentes'] > 0) {
                    $contactoId = (int) $c['id'];      // ya es suscriptor: recibe la secuencia, no correos de prospección
                    $r['ya_suscritos']++;
                }
                $v = static fn(string $k, int $max): ?string => ($x = trim(mb_substr((string) ($f[$k] ?? ''), 0, $max))) === '' ? null : $x;
                $ins->execute([mb_substr($empresa, 0, 200), $v('nit', 30), $correo, $v('contacto', 150), $v('cargo', 100), $v('telefono', 40), $v('ciudad', 80),
                    $v('sector', 150), $meta['origen'], $meta['detalle'] === '' ? null : mb_substr($meta['detalle'], 0, 200), $meta['lote'], $estado,
                    $contactoId, $meta['usuario'], $meta['usuario'], $ahora, $ahora]);
                $r['nuevos']++;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $r;
    }

    /** @return list<array<string,mixed>> */
    public function lotes(): array
    {
        return $this->db->query('SELECT lote, origen, origen_detalle, COUNT(*) AS total, MIN(creado_en) AS creado_en FROM prospectos
            WHERE lote IS NOT NULL GROUP BY lote, origen, origen_detalle ORDER BY creado_en DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------- Prospectos ----------

    /**
     * @param array{estado?:string,q?:string,lote?:string,seguimiento?:string} $f
     * @return array{filas:list<array<string,mixed>>,total:int}
     */
    public function lista(array $f, string $hoy, int $limite = 200, int $desde = 0): array
    {
        $donde = [];
        $p = [];
        if (($f['estado'] ?? '') !== '' && isset(self::ESTADOS[$f['estado']])) {
            $donde[] = 'p.estado = ?';
            $p[] = $f['estado'];
        }
        if (($f['lote'] ?? '') !== '') {
            $donde[] = 'p.lote = ?';
            $p[] = $f['lote'];
        }
        if (($f['q'] ?? '') !== '') {
            $donde[] = '(p.empresa LIKE ? OR p.correo LIKE ? OR p.nit LIKE ? OR p.contacto LIKE ?)';
            $q = '%' . str_replace(['%', '_'], '', (string) $f['q']) . '%';
            array_push($p, $q, $q, $q, $q);
        }
        if (($f['seguimiento'] ?? '') === 'vencidos') {
            $donde[] = 'p.proximo_seguimiento IS NOT NULL AND p.proximo_seguimiento <= ?';
            $p[] = $hoy;
        }
        $w = $donde ? 'WHERE ' . implode(' AND ', $donde) : '';
        $st = $this->db->prepare("SELECT COUNT(*) FROM prospectos p {$w}");
        $st->execute($p);
        $total = (int) $st->fetchColumn();
        $st = $this->db->prepare("SELECT p.*, u.nombre AS responsable,
                (SELECT COUNT(*) FROM comunicaciones c WHERE c.correo = p.correo AND c.direccion = 'enviado' AND c.estado = 'enviado') AS enviados,
                (SELECT COUNT(*) FROM comunicaciones c WHERE c.correo = p.correo AND c.direccion = 'recibido') AS recibidos,
                (SELECT MAX(c.ocurrido_en) FROM comunicaciones c WHERE c.correo = p.correo AND c.estado IN ('enviado', 'registrado')) AS ultima
            FROM prospectos p LEFT JOIN usuarios_panel u ON u.id = p.responsable_id {$w}
            ORDER BY CASE WHEN p.proximo_seguimiento IS NULL THEN 1 ELSE 0 END, p.proximo_seguimiento, p.id DESC
            LIMIT " . max(1, $limite) . ' OFFSET ' . max(0, $desde));
        $st->execute($p);
        return ['filas' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @return array<string,int> */
    public function conteos(): array
    {
        $r = array_fill_keys(array_keys(self::ESTADOS), 0);
        foreach ($this->db->query('SELECT estado, COUNT(*) AS n FROM prospectos GROUP BY estado')->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $r[$x['estado']] = (int) $x['n'];
        }
        $r['suscritos'] = (int) $this->db->query('SELECT COUNT(*) FROM prospectos WHERE contacto_id IS NOT NULL')->fetchColumn();
        return $r;
    }

    public function prospecto(int $id): ?array
    {
        $st = $this->db->prepare('SELECT p.*, u.nombre AS responsable FROM prospectos p LEFT JOIN usuarios_panel u ON u.id = p.responsable_id WHERE p.id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function prospectoPorCorreo(string $correo): ?array
    {
        $st = $this->db->prepare('SELECT id FROM prospectos WHERE correo = ?');
        $st->execute([mb_strtolower(trim($correo))]);
        $id = $st->fetchColumn();
        return $id === false ? null : $this->prospecto((int) $id);
    }

    /** @param array<string,mixed> $d */
    public function crear(array $d, string $ahora): int
    {
        $this->db->prepare('INSERT INTO prospectos (empresa, nit, correo, contacto, cargo, telefono, ciudad, sector, origen, origen_detalle, estado, responsable_id,
                notas_cifradas, creado_por, creado_en, actualizado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$d['empresa'], $d['nit'], $d['correo'], $d['contacto'], $d['cargo'], $d['telefono'], $d['ciudad'], $d['sector'], $d['origen'],
                $d['origen_detalle'], 'nuevo', $d['responsable_id'], $d['notas_cifradas'], $d['creado_por'], $ahora, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    /** @param array<string,mixed> $d */
    public function actualizar(int $id, array $d, string $ahora): void
    {
        $this->db->prepare('UPDATE prospectos SET empresa = ?, nit = ?, contacto = ?, cargo = ?, telefono = ?, ciudad = ?, sector = ?, responsable_id = ?,
                notas_cifradas = ?, actualizado_en = ? WHERE id = ?')
            ->execute([$d['empresa'], $d['nit'], $d['contacto'], $d['cargo'], $d['telefono'], $d['ciudad'], $d['sector'], $d['responsable_id'],
                $d['notas_cifradas'], $ahora, $id]);
    }

    public function cambiarEstado(int $id, string $estado, string $ahora): void
    {
        $this->db->prepare('UPDATE prospectos SET estado = ?, actualizado_en = ? WHERE id = ?')->execute([$estado, $ahora, $id]);
        if (in_array($estado, self::CERRADOS, true) || in_array($estado, self::EN_CONVERSACION, true)) {
            $this->cancelarPendientesDe($id);
        }
    }

    public function fijarSeguimiento(int $id, ?string $fecha, string $ahora): void
    {
        $this->db->prepare('UPDATE prospectos SET proximo_seguimiento = ?, actualizado_en = ? WHERE id = ?')->execute([$fecha, $ahora, $id]);
    }

    public function vincular(int $id, string $campo, int $valor, string $ahora): void
    {
        $campo = $campo === 'cliente_id' ? 'cliente_id' : 'contacto_id';
        $this->db->prepare("UPDATE prospectos SET {$campo} = ?, actualizado_en = ? WHERE id = ?")->execute([$valor, $ahora, $id]);
        $this->cancelarPendientesDe($id);
    }

    /** @return list<array<string,mixed>> prospectos con seguimiento para hoy o vencido */
    public function seguimientos(string $hasta, int $limite = 50): array
    {
        $cerrados = "'" . implode("','", self::CERRADOS) . "'";
        $st = $this->db->prepare("SELECT p.id, p.empresa, p.correo, p.estado, p.proximo_seguimiento, u.nombre AS responsable FROM prospectos p
            LEFT JOIN usuarios_panel u ON u.id = p.responsable_id
            WHERE p.proximo_seguimiento IS NOT NULL AND p.proximo_seguimiento <= ? AND p.estado NOT IN ({$cerrados})
            ORDER BY p.proximo_seguimiento, p.id LIMIT " . max(1, $limite));
        $st->execute([$hasta]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---------- Comunicaciones ----------

    /** @param array<string,mixed> $d */
    public function registrar(array $d): int
    {
        $this->db->prepare('INSERT INTO comunicaciones (prospecto_id, correo, direccion, tipo, comercial, asunto, plantilla_id, estado, tanda, programado_en,
                ocurrido_en, message_id, texto_cifrado, usuario_id, creado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$d['prospecto_id'] ?? null, $d['correo'], $d['direccion'], $d['tipo'], (int) ($d['comercial'] ?? 0), $d['asunto'] ?? null,
                $d['plantilla_id'] ?? null, $d['estado'], $d['tanda'] ?? null, $d['programado_en'] ?? null, $d['ocurrido_en'] ?? null,
                $d['message_id'] ?? null, $d['texto_cifrado'] ?? null, $d['usuario_id'] ?? null, $d['creado_en']]);
        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string,mixed>> todo lo cruzado con ese correo (o ese prospecto) */
    public function comunicaciones(string $correo, ?int $prospectoId = null): array
    {
        $st = $this->db->prepare('SELECT c.*, u.nombre AS usuario FROM comunicaciones c LEFT JOIN usuarios_panel u ON u.id = c.usuario_id
            WHERE c.correo = ? OR (? IS NOT NULL AND c.prospecto_id = ?)
            ORDER BY COALESCE(c.ocurrido_en, c.programado_en, c.creado_en) DESC, c.id DESC');
        $st->execute([mb_strtolower($correo), $prospectoId, $prospectoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function comunicacion(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM comunicaciones WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Lo que el sitio le ha enviado a ese correo: autorizaciones, secuencia y eventos.
     * @return array{contacto:?array,autorizaciones:list<array>,envios:list<array>,eventos:list<array>}
     */
    public function historialSitio(string $correo): array
    {
        $st = $this->db->prepare('SELECT id, nombre, correo, creado_en, suprimido_en, motivo_supresion FROM contactos WHERE correo = ?');
        $st->execute([mb_strtolower($correo)]);
        $c = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($c === null) {
            return ['contacto' => null, 'autorizaciones' => [], 'envios' => [], 'eventos' => []];
        }
        $q = function (string $sql) use ($c): array {
            $st = $this->db->prepare($sql);
            $st->execute([(int) $c['id']]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
        return ['contacto' => $c,
            'autorizaciones' => $q('SELECT tipo, canal, otorgada_en, confirmada_en, revocada_en FROM autorizaciones WHERE contacto_id = ? ORDER BY otorgada_en'),
            'envios' => $q("SELECT paso, comercial, estado, programado_en, enviado_en FROM envios WHERE contacto_id = ? AND estado <> 'cancelado' ORDER BY programado_en"),
            'eventos' => $q('SELECT evento, categoria, ocurrido_en FROM eventos_correo WHERE contacto_id = ? ORDER BY ocurrido_en DESC LIMIT 50')];
    }

    // ---------- Tandas ----------

    /**
     * Prospectos a los que se les puede escribir con esa plantilla.
     * primer_contacto: sin contactar; seguimiento_N: contactados con exactamente N correos, el último hace 7 días o más y sin respuesta.
     * @return list<array<string,mixed>>
     */
    public function candidatos(string $plantilla, int $limite, string $haceSieteDias, ?string $lote = null): array
    {
        $base = "p.contacto_id IS NULL AND p.cliente_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM comunicaciones x WHERE x.correo = p.correo AND x.estado IN ('por_aprobar', 'programado'))"
            . ($lote !== null && $lote !== '' ? ' AND p.lote = ?' : '');
        $p = $lote !== null && $lote !== '' ? [$lote] : [];
        if ($plantilla === 'primer_contacto') {
            $sql = "SELECT p.* FROM prospectos p WHERE p.estado = 'nuevo' AND {$base} ORDER BY p.id LIMIT " . max(0, $limite);
        } elseif (preg_match('/^seguimiento_(\d)$/', $plantilla, $m) === 1) {
            $previos = (int) $m[1];
            $sql = "SELECT p.* FROM prospectos p WHERE p.estado = 'contactado' AND {$base}
                AND (SELECT COUNT(*) FROM comunicaciones c WHERE c.correo = p.correo AND c.direccion = 'enviado' AND c.estado = 'enviado' AND c.comercial = 1) = {$previos}
                AND (SELECT MAX(c.ocurrido_en) FROM comunicaciones c WHERE c.correo = p.correo AND c.direccion = 'enviado' AND c.estado = 'enviado') <= ?
                AND NOT EXISTS (SELECT 1 FROM comunicaciones r WHERE r.correo = p.correo AND r.direccion = 'recibido')
                ORDER BY p.id LIMIT " . max(0, $limite);
            $p[] = $haceSieteDias;
        } else {
            return [];
        }
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function tandas(int $limite = 30): array
    {
        return $this->db->query("SELECT tanda, tipo, COUNT(*) AS total, MIN(programado_en) AS desde, MAX(programado_en) AS hasta, MIN(creado_en) AS creada,
                SUM(CASE WHEN estado = 'por_aprobar' THEN 1 ELSE 0 END) AS por_aprobar,
                SUM(CASE WHEN estado = 'programado' THEN 1 ELSE 0 END) AS programados,
                SUM(CASE WHEN estado = 'enviado' THEN 1 ELSE 0 END) AS enviados,
                SUM(CASE WHEN estado = 'fallido' THEN 1 ELSE 0 END) AS fallidos,
                SUM(CASE WHEN estado = 'cancelado' THEN 1 ELSE 0 END) AS cancelados
            FROM comunicaciones WHERE tanda IS NOT NULL GROUP BY tanda, tipo ORDER BY creada DESC LIMIT " . max(1, $limite))->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function tandaDetalle(string $tanda): array
    {
        $st = $this->db->prepare('SELECT c.*, p.empresa FROM comunicaciones c LEFT JOIN prospectos p ON p.id = c.prospecto_id WHERE c.tanda = ? ORDER BY c.programado_en, c.id');
        $st->execute([$tanda]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function aprobarTanda(string $tanda, int $usuario, string $ahora): int
    {
        $st = $this->db->prepare("UPDATE comunicaciones SET estado = 'programado', aprobada_por = ?, aprobada_en = ? WHERE tanda = ? AND estado = 'por_aprobar'");
        $st->execute([$usuario, $ahora, $tanda]);
        return $st->rowCount();
    }

    public function cancelarTanda(string $tanda): int
    {
        $st = $this->db->prepare("UPDATE comunicaciones SET estado = 'cancelado' WHERE tanda = ? AND estado IN ('por_aprobar', 'programado')");
        $st->execute([$tanda]);
        return $st->rowCount();
    }

    public function cancelarPendientesDe(int $prospectoId): void
    {
        $this->db->prepare("UPDATE comunicaciones SET estado = 'cancelado' WHERE prospecto_id = ? AND estado IN ('por_aprobar', 'programado')")->execute([$prospectoId]);
    }

    /** Cuántos quedan programados o por aprobar entre dos instantes UTC. */
    public function agendados(string $desde, string $hasta): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM comunicaciones WHERE estado IN ('por_aprobar', 'programado') AND programado_en >= ? AND programado_en < ?");
        $st->execute([$desde, $hasta]);
        return (int) $st->fetchColumn();
    }

    /** @return list<array<string,mixed>> aprobados cuya hora ya llegó (o llega antes de $hasta) */
    public function porEnviar(string $hasta, int $limite = 50): array
    {
        $st = $this->db->prepare("SELECT c.*, p.empresa, p.origen, p.estado AS estado_prospecto, p.contacto_id, p.cliente_id FROM comunicaciones c
            LEFT JOIN prospectos p ON p.id = c.prospecto_id
            WHERE c.estado = 'programado' AND c.programado_en <= ? ORDER BY c.programado_en, c.id LIMIT " . max(1, $limite));
        $st->execute([$hasta]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function marcar(int $id, string $estado, string $ahora, ?string $messageId = null, ?int $usuario = null): void
    {
        $this->db->prepare('UPDATE comunicaciones SET estado = ?, ocurrido_en = ?, message_id = COALESCE(?, message_id), usuario_id = COALESCE(?, usuario_id) WHERE id = ?')
            ->execute([$estado, $estado === 'enviado' ? $ahora : null, $messageId, $usuario, $id]);
        if ($estado === 'enviado') {
            $this->db->prepare("UPDATE prospectos SET estado = 'contactado', actualizado_en = ? WHERE estado = 'nuevo'
                AND id = (SELECT prospecto_id FROM comunicaciones WHERE id = ?)")->execute([$ahora, $id]);
        }
    }

    public function reprogramar(int $id, string $cuando): void
    {
        $this->db->prepare('UPDATE comunicaciones SET programado_en = ? WHERE id = ?')->execute([$cuando, $id]);
    }

    public function fallo(int $id, int $max): void
    {
        $max = max(1, $max);
        $this->db->prepare("UPDATE comunicaciones SET intentos = intentos + 1, estado = CASE WHEN intentos + 1 >= {$max} THEN 'fallido' ELSE estado END WHERE id = ?")
            ->execute([$id]);
    }

    /** Correos de prospección enviados entre dos instantes UTC. */
    public function enviados(string $desde, string $hasta): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado' AND ocurrido_en >= ? AND ocurrido_en < ?");
        $st->execute([$desde, $hasta]);
        return (int) $st->fetchColumn();
    }

    public function primerEnvio(): ?string
    {
        $v = $this->db->query("SELECT MIN(ocurrido_en) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado'")->fetchColumn();
        return $v ?: null;
    }

    public function rebotes(string $desde): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM comunicaciones WHERE tipo = 'rebote' AND ocurrido_en >= ?");
        $st->execute([$desde]);
        return (int) $st->fetchColumn();
    }

    /** Último correo comercial a ese correo por cualquier vía (prospección o secuencia del sitio): Ley 2300, uno por semana. */
    public function ultimoComercial(string $correo): ?string
    {
        $st = $this->db->prepare("SELECT MAX(ocurrido_en) FROM comunicaciones WHERE correo = ? AND direccion = 'enviado' AND estado = 'enviado' AND comercial = 1");
        $st->execute([$correo]);
        $a = $st->fetchColumn() ?: null;
        $st = $this->db->prepare("SELECT MAX(e.enviado_en) FROM envios e JOIN contactos c ON c.id = e.contacto_id WHERE c.correo = ? AND e.comercial = 1 AND e.estado = 'enviado'");
        $st->execute([$correo]);
        $b = $st->fetchColumn() ?: null;
        return max((string) $a, (string) $b) ?: null;
    }

    /**
     * Lo que pasa en el calendario entre dos instantes UTC.
     * @return array{prospeccion:list<array>,secuencia:list<array>,seguimientos:list<array>}
     */
    public function calendario(string $desde, string $hasta, string $diaDesde, string $diaHasta): array
    {
        $st = $this->db->prepare("SELECT COALESCE(ocurrido_en, programado_en) AS instante, estado, tipo FROM comunicaciones
            WHERE direccion = 'enviado' AND estado IN ('por_aprobar', 'programado', 'enviado', 'fallido')
            AND COALESCE(ocurrido_en, programado_en) >= ? AND COALESCE(ocurrido_en, programado_en) < ?");
        $st->execute([$desde, $hasta]);
        $pro = $st->fetchAll(PDO::FETCH_ASSOC);
        $st = $this->db->prepare("SELECT COALESCE(enviado_en, programado_en) AS instante, estado, paso FROM envios
            WHERE estado IN ('pendiente', 'enviado') AND COALESCE(enviado_en, programado_en) >= ? AND COALESCE(enviado_en, programado_en) < ?");
        $st->execute([$desde, $hasta]);
        $sec = $st->fetchAll(PDO::FETCH_ASSOC);
        $cerrados = "'" . implode("','", self::CERRADOS) . "'";
        $st = $this->db->prepare("SELECT proximo_seguimiento AS dia, COUNT(*) AS n FROM prospectos
            WHERE proximo_seguimiento >= ? AND proximo_seguimiento <= ? AND estado NOT IN ({$cerrados}) GROUP BY proximo_seguimiento");
        $st->execute([$diaDesde, $diaHasta]);
        return ['prospeccion' => $pro, 'secuencia' => $sec, 'seguimientos' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    // ---------- Plantillas ----------

    /** @return list<array<string,mixed>> */
    public function plantillas(): array
    {
        return $this->db->query('SELECT p.*, u.nombre AS aprobada_por_nombre FROM plantillas_prospeccion p LEFT JOIN usuarios_panel u ON u.id = p.aprobada_por ORDER BY p.id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function plantilla(string $clave): ?array
    {
        $st = $this->db->prepare('SELECT * FROM plantillas_prospeccion WHERE clave = ?');
        $st->execute([$clave]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function plantillaPorId(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM plantillas_prospeccion WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Cualquier cambio deja la plantilla en borrador hasta que la administradora la apruebe de nuevo. */
    public function guardarPlantilla(int $id, string $asunto, string $cuerpo, string $ahora): void
    {
        $this->db->prepare("UPDATE plantillas_prospeccion SET asunto = ?, cuerpo = ?, estado = 'borrador', aprobada_por = NULL, aprobada_en = NULL, actualizado_en = ? WHERE id = ?")
            ->execute([$asunto, $cuerpo, $ahora, $id]);
    }

    public function aprobarPlantilla(int $id, int $usuario, string $ahora): void
    {
        $this->db->prepare("UPDATE plantillas_prospeccion SET estado = 'aprobada', aprobada_por = ?, aprobada_en = ? WHERE id = ?")->execute([$usuario, $ahora, $id]);
    }

    // ---------- Suscripción directa y bases ----------

    /**
     * El prospecto respondió que sí quiere recibir contenidos: queda suscrito con esa respuesta como evidencia
     * (la respuesta prueba que el correo es suyo, así que no hace falta la doble confirmación).
     * @return array{0:string,1:?int} [resultado, contacto]: 'nuevo' | 'ya_suscrito' | 'suprimido'
     */
    public function suscribir(string $correo, string $nombre, string $evidencia, string $otorgada, string $usuario, string $ahora): array
    {
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT id, suprimido_en FROM contactos WHERE correo = ?');
            $st->execute([$correo]);
            $c = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($c !== null && $c['suprimido_en'] !== null) {
                $this->db->rollBack();
                return ['suprimido', (int) $c['id']];
            }
            if ($c !== null) {
                $id = (int) $c['id'];
                $st = $this->db->prepare("SELECT COUNT(*) FROM autorizaciones WHERE contacto_id = ? AND tipo = 'correos' AND confirmada_en IS NOT NULL AND revocada_en IS NULL");
                $st->execute([$id]);
                if ((int) $st->fetchColumn() > 0) {
                    $this->db->commit();
                    return ['ya_suscrito', $id];
                }
            } else {
                $this->db->prepare("INSERT INTO contactos (correo, nombre, telefono, creado_en, actualizado_en) VALUES (?, ?, '', ?, ?)")
                    ->execute([$correo, mb_substr($nombre, 0, 120), $ahora, $ahora]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->db->prepare("INSERT INTO autorizaciones (contacto_id, consulta_id, tipo, version_texto, texto, texto_sha256, otorgada_en, ip, navegador, canal, confirmada_en)
                    VALUES (?, NULL, 'correos', 'respuesta-correo-v1', ?, ?, ?, '', ?, 'respuesta-prospeccion', ?)")
                ->execute([$id, $evidencia, hash('sha256', $evidencia), $otorgada, mb_substr('Panel: ' . $usuario, 0, 255), $ahora]);
            $this->db->commit();
            return ['nuevo', $id];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return list<array<string,mixed>> suscriptores del sitio con cuántos correos ha recibido cada uno, por cualquier vía */
    public function suscriptores(string $q = '', int $limite = 300): array
    {
        $w = $q !== '' ? 'WHERE c.correo LIKE ? OR c.nombre LIKE ?' : '';
        $st = $this->db->prepare("SELECT c.id, c.nombre, c.correo, c.suprimido_en, c.motivo_supresion,
                MIN(a.otorgada_en) AS otorgada_en, MAX(a.confirmada_en) AS confirmada_en, MAX(a.revocada_en) AS revocada_en, MAX(a.canal) AS canal,
                (SELECT COUNT(*) FROM envios e WHERE e.contacto_id = c.id AND e.estado = 'enviado') AS secuencia,
                (SELECT COUNT(*) FROM comunicaciones m WHERE m.correo = c.correo AND m.direccion = 'enviado' AND m.estado = 'enviado') AS prospeccion,
                (SELECT MAX(e.enviado_en) FROM envios e WHERE e.contacto_id = c.id AND e.estado = 'enviado') AS ultimo
            FROM contactos c JOIN autorizaciones a ON a.contacto_id = c.id AND a.tipo = 'correos' {$w}
            GROUP BY c.id, c.nombre, c.correo, c.suprimido_en, c.motivo_supresion
            ORDER BY otorgada_en DESC LIMIT " . max(1, $limite));
        $q = str_replace(['%', '_'], '', $q);
        $p = $q !== '' ? ['%' . $q . '%', '%' . $q . '%'] : [];
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}
