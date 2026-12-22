<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/**
 * Datos del CRM: empresas (prospectos) de la Cámara de Comercio, comunicaciones con cada correo,
 * flujos de comunicación con aprobación, inscripciones y tandas. Fechas en UTC ('Y-m-d H:i:s'); proximo_seguimiento es fecha local (Y-m-d).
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
                ocurrido_en, message_id, texto_cifrado, usuario_id, creado_en, inscripcion_id, paso_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$d['prospecto_id'] ?? null, $d['correo'], $d['direccion'], $d['tipo'], (int) ($d['comercial'] ?? 0), $d['asunto'] ?? null,
                $d['plantilla_id'] ?? null, $d['estado'], $d['tanda'] ?? null, $d['programado_en'] ?? null, $d['ocurrido_en'] ?? null,
                $d['message_id'] ?? null, $d['texto_cifrado'] ?? null, $d['usuario_id'] ?? null, $d['creado_en'], $d['inscripcion_id'] ?? null, $d['paso_id'] ?? null]);
        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string,mixed>> todo lo cruzado con ese correo (o ese prospecto) */
    public function comunicaciones(string $correo, ?int $prospectoId = null): array
    {
        $st = $this->db->prepare('SELECT c.*, u.nombre AS usuario, f.nombre AS flujo, fp.orden AS paso_orden FROM comunicaciones c
            LEFT JOIN usuarios_panel u ON u.id = c.usuario_id LEFT JOIN flujo_pasos fp ON fp.id = c.paso_id LEFT JOIN flujos f ON f.id = fp.flujo_id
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

    /** @return list<array<string,mixed>> */
    public function tandas(int $limite = 30): array
    {
        return $this->db->query("SELECT c.tanda, c.tipo, MAX(f.nombre) AS flujo, MAX(fp.orden) AS paso, COUNT(*) AS total, MIN(c.programado_en) AS desde, MAX(c.programado_en) AS hasta, MIN(c.creado_en) AS creada,
                SUM(CASE WHEN c.estado = 'por_aprobar' THEN 1 ELSE 0 END) AS por_aprobar,
                SUM(CASE WHEN c.estado = 'programado' THEN 1 ELSE 0 END) AS programados,
                SUM(CASE WHEN c.estado = 'enviado' THEN 1 ELSE 0 END) AS enviados,
                SUM(CASE WHEN c.estado = 'fallido' THEN 1 ELSE 0 END) AS fallidos,
                SUM(CASE WHEN c.estado = 'cancelado' THEN 1 ELSE 0 END) AS cancelados
            FROM comunicaciones c LEFT JOIN flujo_pasos fp ON fp.id = c.paso_id LEFT JOIN flujos f ON f.id = fp.flujo_id
            WHERE c.tanda IS NOT NULL GROUP BY c.tanda, c.tipo ORDER BY creada DESC LIMIT " . max(1, $limite))->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function tandaDetalle(string $tanda): array
    {
        $st = $this->db->prepare('SELECT c.*, p.empresa, p.origen, p.contacto, f.nombre AS flujo, f.id AS flujo_id FROM comunicaciones c LEFT JOIN prospectos p ON p.id = c.prospecto_id
            LEFT JOIN flujo_pasos fp ON fp.id = c.paso_id LEFT JOIN flujos f ON f.id = fp.flujo_id WHERE c.tanda = ? ORDER BY c.programado_en, c.id');
        $st->execute([$tanda]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function aprobarTanda(string $tanda, int $usuario, string $ahora): int
    {
        $st = $this->db->prepare("UPDATE comunicaciones SET estado = 'programado', aprobada_por = ?, aprobada_en = ? WHERE tanda = ? AND estado = 'por_aprobar'");
        $st->execute([$usuario, $ahora, $tanda]);
        $this->db->prepare("UPDATE inscripciones SET estado = 'activa', aprobado_por = ?, aprobado_en = ?, actualizado_en = ? WHERE tanda = ? AND estado = 'por_aprobar'")
            ->execute([$usuario, $ahora, $ahora, $tanda]);
        return $st->rowCount();
    }

    public function cancelarTanda(string $tanda, string $ahora): int
    {
        $st = $this->db->prepare("UPDATE comunicaciones SET estado = 'cancelado' WHERE tanda = ? AND estado IN ('por_aprobar', 'programado')");
        $st->execute([$tanda]);
        $this->db->prepare("UPDATE inscripciones SET estado = 'detenida', motivo_fin = 'cancelada', esperando_id = NULL, actualizado_en = ? WHERE tanda = ? AND estado = 'por_aprobar'")
            ->execute([$ahora, $tanda]);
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

    /** @return list<array<string,mixed>> aprobados cuya hora ya llegó (o llega antes de $hasta); los de un flujo en pausa esperan */
    public function porEnviar(string $hasta, int $limite = 50): array
    {
        $st = $this->db->prepare("SELECT c.*, p.empresa, p.origen, p.estado AS estado_prospecto, p.contacto_id, p.cliente_id, fp.orden AS paso_orden FROM comunicaciones c
            LEFT JOIN prospectos p ON p.id = c.prospecto_id LEFT JOIN inscripciones i ON i.id = c.inscripcion_id LEFT JOIN flujos f ON f.id = i.flujo_id
            LEFT JOIN flujo_pasos fp ON fp.id = c.paso_id
            WHERE c.estado = 'programado' AND c.programado_en <= ? AND (c.inscripcion_id IS NULL OR f.estado = 'aprobado') AND (c.paso_id IS NULL OR fp.aprobado_en IS NOT NULL)
            ORDER BY CASE WHEN c.paso_id IS NULL OR fp.orden = 1 THEN 0 ELSE 1 END, c.programado_en, c.id LIMIT " . max(1, $limite));
        $st->execute([$hasta]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Correos de prospección enviados entre $desde y $hasta (UTC) de ese paso del flujo (null = envíos sueltos). */
    public function enviadosDelPaso(?int $pasoId, string $desde, string $hasta): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado' AND ocurrido_en >= ? AND ocurrido_en < ?
            AND " . ($pasoId === null ? 'paso_id IS NULL AND comercial = 1' : 'paso_id = ' . $pasoId));
        $st->execute([$desde, $hasta]);
        return (int) $st->fetchColumn();
    }

    /**
     * Cifras del día para el resumen (sin nombres ni correos).
     * @return array{por_email:list<array<string,mixed>>,sueltos:int,fallidos:int,respuestas:int,manana:int}
     */
    public function resumenDia(string $desde, string $hasta, string $mananaDesde, string $mananaHasta): array
    {
        $st = $this->db->prepare("SELECT fp.flujo_id, fp.orden, COUNT(*) AS n FROM comunicaciones c JOIN flujo_pasos fp ON fp.id = c.paso_id
            WHERE c.direccion = 'enviado' AND c.estado = 'enviado' AND c.ocurrido_en >= ? AND c.ocurrido_en < ? GROUP BY fp.flujo_id, fp.orden ORDER BY fp.flujo_id, fp.orden");
        $st->execute([$desde, $hasta]);
        $por = $st->fetchAll(PDO::FETCH_ASSOC);
        $n = function (string $sql, array $p): int {
            $st = $this->db->prepare($sql);
            $st->execute($p);
            return (int) $st->fetchColumn();
        };
        return [
            'por_email' => $por,
            'sueltos' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'enviado' AND paso_id IS NULL AND comercial = 1 AND ocurrido_en >= ? AND ocurrido_en < ?", [$desde, $hasta]),
            'fallidos' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'fallido' AND programado_en >= ? AND programado_en < ?", [$desde, $hasta]),
            'respuestas' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'recibido' AND COALESCE(ocurrido_en, creado_en) >= ? AND COALESCE(ocurrido_en, creado_en) < ?", [$desde, $hasta]),
            'manana' => $n("SELECT COUNT(*) FROM comunicaciones WHERE direccion = 'enviado' AND estado = 'programado' AND programado_en >= ? AND programado_en < ?", [$mananaDesde, $mananaHasta]),
        ];
    }

    /** Emails #1 (y envíos sueltos) listos para salir y programados hasta $hasta (UTC): el cupo que se les guarda antes de mandar seguimientos. */
    public function primerosPorEnviar(string $hasta): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM comunicaciones c LEFT JOIN inscripciones i ON i.id = c.inscripcion_id LEFT JOIN flujos f ON f.id = i.flujo_id
            LEFT JOIN flujo_pasos fp ON fp.id = c.paso_id
            WHERE c.estado = 'programado' AND c.direccion = 'enviado' AND c.programado_en < ? AND (c.inscripcion_id IS NULL OR f.estado = 'aprobado')
            AND (c.paso_id IS NULL OR (fp.aprobado_en IS NOT NULL AND fp.orden = 1))");
        $st->execute([$hasta]);
        return (int) $st->fetchColumn();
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

    /** Inicio del calentamiento: el primer correo enviado o, si aún no sale ninguno, el primero programado o por aprobar. */
    public function inicioCalentamiento(): ?string
    {
        $v = $this->db->query("SELECT MIN(CASE WHEN estado = 'enviado' THEN ocurrido_en ELSE programado_en END) FROM comunicaciones
            WHERE direccion = 'enviado' AND estado IN ('enviado', 'programado', 'por_aprobar')")->fetchColumn();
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

    // ---------- Flujos de comunicación ----------

    public const ESTADOS_FLUJO = ['borrador' => 'Borrador: falta aprobar', 'aprobado' => 'Activo', 'pausado' => 'En pausa'];
    public const ESTADOS_INSCRIPCION = ['por_aprobar' => 'Por aprobar', 'activa' => 'En curso', 'terminada' => 'Terminó', 'detenida' => 'Detenida'];
    public const MOTIVOS = ['completo' => 'Recibió todo el flujo sin responder', 'respondio' => 'Respondió', 'cliente' => 'Se volvió cliente', 'suscrito' => 'Se suscribió a los contenidos',
        'baja' => 'Pidió no más correos', 'rebote' => 'Correo inválido', 'cerrado' => 'Se cerró', 'cancelada' => 'Se canceló el envío', 'fallo' => 'El envío falló', 'manual' => 'Detenido a mano'];

    /** @return list<array<string,mixed>> */
    public function flujos(): array
    {
        return $this->db->query("SELECT f.*, u.nombre AS aprobado_por_nombre,
                (SELECT COUNT(*) FROM flujo_pasos p WHERE p.flujo_id = f.id) AS pasos,
                (SELECT COUNT(*) FROM inscripciones i WHERE i.flujo_id = f.id) AS inscritas,
                (SELECT COUNT(*) FROM inscripciones i WHERE i.flujo_id = f.id AND i.estado = 'activa') AS activas,
                (SELECT COUNT(*) FROM inscripciones i WHERE i.flujo_id = f.id AND i.estado = 'por_aprobar') AS por_aprobar,
                (SELECT COUNT(*) FROM inscripciones i WHERE i.flujo_id = f.id AND i.motivo_fin IN ('respondio', 'cliente', 'suscrito')) AS respondieron
            FROM flujos f LEFT JOIN usuarios_panel u ON u.id = f.aprobado_por ORDER BY CASE f.estado WHEN 'aprobado' THEN 0 WHEN 'borrador' THEN 1 ELSE 2 END, f.id")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function flujo(int $id): ?array
    {
        foreach ($this->flujos() as $f) {
            if ((int) $f['id'] === $id) {
                return $f;
            }
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    public function pasos(int $flujoId): array
    {
        $st = $this->db->prepare('SELECT p.*, u.nombre AS aprobado_por_nombre, (SELECT COUNT(*) FROM comunicaciones c WHERE c.paso_id = p.id AND c.estado = \'enviado\') AS enviados,
                (SELECT COUNT(*) FROM comunicaciones c WHERE c.paso_id = p.id AND c.estado = \'por_aprobar\') AS por_aprobar
            FROM flujo_pasos p LEFT JOIN usuarios_panel u ON u.id = p.aprobado_por WHERE p.flujo_id = ? ORDER BY p.orden, p.id');
        $st->execute([$flujoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function paso(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM flujo_pasos WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function crearFlujo(string $nombre, ?string $descripcion, int $usuario, string $ahora): int
    {
        $this->db->prepare("INSERT INTO flujos (nombre, descripcion, estado, creado_por, creado_en, actualizado_en) VALUES (?, ?, 'borrador', ?, ?, ?)")
            ->execute([$nombre, $descripcion, $usuario, $ahora, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function renombrarFlujo(int $id, string $nombre, ?string $descripcion, string $ahora): void
    {
        $this->db->prepare('UPDATE flujos SET nombre = ?, descripcion = ?, actualizado_en = ? WHERE id = ?')->execute([$nombre, $descripcion, $ahora, $id]);
    }

    /**
     * Crea o cambia un paso. Cualquier cambio en los pasos deja el flujo en borrador: no avanza ni envía hasta que la administradora lo apruebe de nuevo.
     * @param array{tipo:string,espera_dias:int,asunto:?string,cuerpo:?string,tarea:?string} $d
     */
    public function guardarPaso(int $flujoId, ?int $id, array $d, string $ahora): int
    {
        if ($id === null) {
            $st = $this->db->prepare('SELECT COALESCE(MAX(orden), 0) + 1 FROM flujo_pasos WHERE flujo_id = ?');
            $st->execute([$flujoId]);
            $this->db->prepare('INSERT INTO flujo_pasos (flujo_id, orden, tipo, espera_dias, asunto, cuerpo, tarea, actualizado_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$flujoId, (int) $st->fetchColumn(), $d['tipo'], $d['espera_dias'], $d['asunto'], $d['cuerpo'], $d['tarea'], $ahora]);
            $id = (int) $this->db->lastInsertId();
        } else {
            $this->db->prepare('UPDATE flujo_pasos SET tipo = ?, espera_dias = ?, asunto = ?, cuerpo = ?, tarea = ?, actualizado_en = ? WHERE id = ? AND flujo_id = ?')
                ->execute([$d['tipo'], $d['espera_dias'], $d['asunto'], $d['cuerpo'], $d['tarea'], $ahora, $id, $flujoId]);
        }
        // Cambiar un correo solo reinicia la aprobación de ese correo: los demás siguen saliendo (CRM 2.0, 21/12/2026).
        $this->db->prepare('UPDATE flujo_pasos SET aprobado_en = NULL, aprobado_por = NULL WHERE id = ?')->execute([$id]);
        return $id;
    }

    /**
     * Aprueba un correo del flujo. Si es el primero, también aprueba los grupos de empresas que esperan (sus correos pasan a programados).
     * El flujo queda activo (aprobado) salvo que esté en pausa.
     * @return int correos del primer paso que quedaron programados
     */
    public function aprobarPaso(int $flujoId, int $pasoId, int $usuario, string $ahora): int
    {
        $this->db->prepare('UPDATE flujo_pasos SET aprobado_en = ?, aprobado_por = ? WHERE id = ? AND flujo_id = ?')->execute([$ahora, $usuario, $pasoId, $flujoId]);
        $n = 0;
        $primero = $this->pasos($flujoId)[0] ?? null;
        if ($primero !== null && (int) $primero['id'] === $pasoId) {
            $st = $this->db->prepare("UPDATE comunicaciones SET estado = 'programado', aprobada_por = ?, aprobada_en = ? WHERE paso_id = ? AND estado = 'por_aprobar'");
            $st->execute([$usuario, $ahora, $pasoId]);
            $n = $st->rowCount();
            $this->db->prepare("UPDATE inscripciones SET estado = 'activa', aprobado_por = ?, aprobado_en = ?, actualizado_en = ? WHERE flujo_id = ? AND estado = 'por_aprobar'")
                ->execute([$usuario, $ahora, $ahora, $flujoId]);
        }
        $this->db->prepare("UPDATE flujos SET estado = 'aprobado', aprobado_por = ?, aprobado_en = ?, actualizado_en = ? WHERE id = ? AND estado = 'borrador'")
            ->execute([$usuario, $ahora, $ahora, $flujoId]);
        return $n;
    }

    /** Correos de un paso que todavía no salen (programados o por aprobar), con la inscripción y los datos de la empresa para volver a armarlos. */
    public function vivasDePaso(int $pasoId): array
    {
        $st = $this->db->prepare("SELECT c.id, c.estado, c.tanda, c.programado_en, c.inscripcion_id, i.paso_orden, i.estado AS estado_inscripcion, p.empresa, p.contacto, p.ciudad
            FROM comunicaciones c LEFT JOIN inscripciones i ON i.id = c.inscripcion_id LEFT JOIN prospectos p ON p.id = c.prospecto_id
            WHERE c.paso_id = ? AND c.estado IN ('por_aprobar', 'programado')");
        $st->execute([$pasoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Un correo del primer paso cuyo texto cambió: se rehace y vuelve a esperar aprobación, igual que su inscripción. */
    public function rehacerPorAprobar(int $id, string $asunto, string $textoCifrado, ?int $inscripcionId, string $ahora): void
    {
        $this->db->prepare("UPDATE comunicaciones SET asunto = ?, texto_cifrado = ?, estado = 'por_aprobar', aprobada_por = NULL, aprobada_en = NULL WHERE id = ?")
            ->execute([$asunto, $textoCifrado, $id]);
        if ($inscripcionId !== null) {
            $this->db->prepare("UPDATE inscripciones SET estado = 'por_aprobar', actualizado_en = ? WHERE id = ? AND estado = 'activa' AND paso_orden = 1")->execute([$ahora, $inscripcionId]);
        }
    }

    /** Un correo de seguimiento cuyo texto cambió: se borra (nunca salió) y la empresa vuelve a esperar ese paso; se arma de nuevo cuando se apruebe. */
    public function deshacerProgramado(int $id, int $inscripcionId, string $programadoEn, string $ahora): void
    {
        $this->db->prepare("DELETE FROM comunicaciones WHERE id = ? AND estado IN ('por_aprobar', 'programado')")->execute([$id]);
        $this->db->prepare('UPDATE inscripciones SET esperando_id = NULL, proximo_en = ?, actualizado_en = ? WHERE id = ? AND esperando_id = ?')
            ->execute([$programadoEn, $ahora, $inscripcionId, $id]);
    }

    public function borrarPaso(int $flujoId, int $id, string $ahora): void
    {
        $this->db->prepare('DELETE FROM flujo_pasos WHERE id = ? AND flujo_id = ?')->execute([$id, $flujoId]);
        $n = 0;
        $up = $this->db->prepare('UPDATE flujo_pasos SET orden = ? WHERE id = ?');
        foreach ($this->pasos($flujoId) as $p) {
            $up->execute([++$n, (int) $p['id']]);
        }
        $this->aBorrador($flujoId, $ahora);
    }

    private function aBorrador(int $flujoId, string $ahora): void
    {
        $this->db->prepare("UPDATE flujos SET estado = 'borrador', aprobado_por = NULL, aprobado_en = NULL, actualizado_en = ? WHERE id = ?")->execute([$ahora, $flujoId]);
    }

    /** Aprueba el flujo completo: todos sus correos sin aprobar quedan aprobados. */
    public function aprobarFlujo(int $id, int $usuario, string $ahora): void
    {
        $this->db->prepare("UPDATE flujos SET estado = 'aprobado', aprobado_por = ?, aprobado_en = ?, actualizado_en = ? WHERE id = ?")->execute([$usuario, $ahora, $ahora, $id]);
        $this->db->prepare('UPDATE flujo_pasos SET aprobado_en = ?, aprobado_por = ? WHERE flujo_id = ? AND aprobado_en IS NULL')->execute([$ahora, $usuario, $id]);
    }

    public function reanudarFlujo(int $id, int $usuario, string $ahora): void
    {
        $this->db->prepare("UPDATE flujos SET estado = 'aprobado', aprobado_por = ?, aprobado_en = ?, actualizado_en = ? WHERE id = ? AND estado = 'pausado'")->execute([$usuario, $ahora, $ahora, $id]);
    }

    public function pausarFlujo(int $id, string $ahora): void
    {
        $this->db->prepare("UPDATE flujos SET estado = 'pausado', actualizado_en = ? WHERE id = ? AND estado = 'aprobado'")->execute([$ahora, $id]);
    }

    /**
     * Empresas que se pueden inscribir: sin contactar o contactadas sin respuesta, sin suscripción ni cliente, sin otro flujo en curso,
     * sin correos pendientes y que nunca hayan estado en este flujo.
     * @return list<array<string,mixed>>
     */
    public function inscribibles(int $flujoId, int $limite, ?string $lote = null, ?int $prospectoId = null): array
    {
        $p = [$flujoId];
        $extra = '';
        if ($lote !== null && $lote !== '') {
            $extra .= ' AND p.lote = ?';
            $p[] = $lote;
        }
        if ($prospectoId !== null) {
            $extra .= ' AND p.id = ?';
            $p[] = $prospectoId;
        }
        $st = $this->db->prepare("SELECT p.* FROM prospectos p WHERE p.estado IN ('nuevo', 'contactado') AND p.contacto_id IS NULL AND p.cliente_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM inscripciones i WHERE i.prospecto_id = p.id AND (i.flujo_id = ? OR i.estado IN ('por_aprobar', 'activa')))
            AND NOT EXISTS (SELECT 1 FROM comunicaciones x WHERE x.correo = p.correo AND x.estado IN ('por_aprobar', 'programado')){$extra}
            ORDER BY CASE p.estado WHEN 'nuevo' THEN 0 ELSE 1 END, p.id LIMIT " . max(0, $limite));
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Cuántas empresas de cada base todavía se pueden programar en este flujo (mismas reglas que inscribibles). @return array<string,int> */
    public function disponiblesPorLote(int $flujoId): array
    {
        $st = $this->db->prepare("SELECT p.lote, COUNT(*) FROM prospectos p WHERE p.lote IS NOT NULL AND p.estado IN ('nuevo', 'contactado') AND p.contacto_id IS NULL AND p.cliente_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM inscripciones i WHERE i.prospecto_id = p.id AND (i.flujo_id = ? OR i.estado IN ('por_aprobar', 'activa')))
            AND NOT EXISTS (SELECT 1 FROM comunicaciones x WHERE x.correo = p.correo AND x.estado IN ('por_aprobar', 'programado')) GROUP BY p.lote");
        $st->execute([$flujoId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Bases (lotes) de las empresas programadas en un flujo. */
    public function basesDeFlujo(int $flujoId): array
    {
        $st = $this->db->prepare('SELECT p.lote, COUNT(*) AS n FROM inscripciones i JOIN prospectos p ON p.id = i.prospecto_id WHERE i.flujo_id = ? GROUP BY p.lote ORDER BY n DESC');
        $st->execute([$flujoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Estado de cada correo de cada grupo de un flujo: grupo (tanda) × paso × estado, con cuántos y desde/hasta cuándo. */
    public function matrizFlujo(int $flujoId): array
    {
        $st = $this->db->prepare("SELECT i.tanda, c.paso_id, c.estado, COUNT(*) AS n, MIN(COALESCE(c.ocurrido_en, c.programado_en)) AS desde, MAX(COALESCE(c.ocurrido_en, c.programado_en)) AS hasta
            FROM comunicaciones c JOIN inscripciones i ON i.id = c.inscripcion_id WHERE i.flujo_id = ? AND i.tanda IS NOT NULL AND c.direccion = 'enviado' AND c.paso_id IS NOT NULL
            GROUP BY i.tanda, c.paso_id, c.estado");
        $st->execute([$flujoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Grupos vivos de todos los flujos (empresas en curso o por aprobar), con el día de su primer correo: sirven para prever los seguimientos de cada día. */
    public function gruposVivos(): array
    {
        return $this->db->query("SELECT i.flujo_id, i.tanda, COUNT(DISTINCT i.id) AS n, MIN(c.programado_en) AS inicio FROM inscripciones i
            JOIN comunicaciones c ON c.inscripcion_id = i.id AND c.tanda = i.tanda
            WHERE i.estado IN ('por_aprobar', 'activa') AND i.tanda IS NOT NULL GROUP BY i.flujo_id, i.tanda")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function contarInscribibles(int $flujoId): int
    {
        return count($this->inscribibles($flujoId, 100000));
    }

    public function inscribir(int $flujoId, int $prospectoId, string $tanda, int $usuario, string $ahora): int
    {
        $this->db->prepare("INSERT INTO inscripciones (flujo_id, prospecto_id, estado, paso_orden, tanda, inscrito_por, creado_en, actualizado_en)
            VALUES (?, ?, 'por_aprobar', 1, ?, ?, ?, ?)")->execute([$flujoId, $prospectoId, $tanda, $usuario, $ahora, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public function inscripciones(int $flujoId, int $limite = 200): array
    {
        $st = $this->db->prepare('SELECT i.*, p.empresa, p.correo, p.estado AS estado_prospecto FROM inscripciones i JOIN prospectos p ON p.id = i.prospecto_id
            WHERE i.flujo_id = ? ORDER BY CASE i.estado WHEN \'activa\' THEN 0 WHEN \'por_aprobar\' THEN 1 ELSE 2 END, i.actualizado_en DESC, i.id DESC LIMIT ' . max(1, $limite));
        $st->execute([$flujoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Envíos (tandas) de un flujo con sus resultados: cuándo empezó cada uno, cuántas empresas, en qué van y cuántas respondieron.
     * @return list<array<string,mixed>>
     */
    public function tandasDeFlujo(int $flujoId): array
    {
        $st = $this->db->prepare("SELECT i.tanda, COUNT(*) AS empresas,
                SUM(CASE WHEN i.estado = 'por_aprobar' THEN 1 ELSE 0 END) AS por_aprobar,
                SUM(CASE WHEN i.estado = 'activa' THEN 1 ELSE 0 END) AS activas,
                SUM(CASE WHEN i.estado IN ('terminada', 'detenida') THEN 1 ELSE 0 END) AS terminadas,
                SUM(CASE WHEN i.motivo_fin IN ('respondio', 'cliente', 'suscrito') THEN 1 ELSE 0 END) AS respondieron,
                SUM(CASE WHEN p.estado IN ('interesado', 'reunion', 'cliente') THEN 1 ELSE 0 END) AS interesados,
                (SELECT MIN(c.programado_en) FROM comunicaciones c WHERE c.tanda = i.tanda) AS inicio,
                MIN(i.creado_en) AS creada
            FROM inscripciones i JOIN prospectos p ON p.id = i.prospecto_id
            WHERE i.flujo_id = ? AND i.tanda IS NOT NULL GROUP BY i.tanda ORDER BY inicio DESC, creada DESC");
        $st->execute([$flujoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Empresas de un flujo que respondieron o están en conversación: a ellas se les da seguimiento uno a uno.
     * @return list<array<string,mixed>>
     */
    public function interesadosDeFlujo(int $flujoId): array
    {
        $st = $this->db->prepare("SELECT p.id, p.empresa, p.correo, p.estado, p.proximo_seguimiento, i.tanda, i.motivo_fin, i.actualizado_en,
                (SELECT MAX(c.ocurrido_en) FROM comunicaciones c WHERE c.prospecto_id = p.id AND c.direccion IN ('recibido', 'nota')) AS ultimo_contacto
            FROM inscripciones i JOIN prospectos p ON p.id = i.prospecto_id
            WHERE i.flujo_id = ? AND (p.estado IN ('respondio', 'interesado', 'reunion') OR i.motivo_fin = 'respondio')
            ORDER BY CASE WHEN p.proximo_seguimiento IS NULL THEN 1 ELSE 0 END, p.proximo_seguimiento, i.actualizado_en DESC LIMIT 300");
        $st->execute([$flujoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function inscripcionesDe(int $prospectoId): array
    {
        $st = $this->db->prepare('SELECT i.*, f.nombre AS flujo, f.estado AS flujo_estado, (SELECT COUNT(*) FROM flujo_pasos x WHERE x.flujo_id = i.flujo_id) AS pasos
            FROM inscripciones i JOIN flujos f ON f.id = i.flujo_id WHERE i.prospecto_id = ? ORDER BY i.id DESC');
        $st->execute([$prospectoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function inscripcion(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM inscripciones WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string,mixed>> inscripciones en curso con lo que el motor necesita para decidir */
    public function enCurso(int $limite = 2000): array
    {
        return $this->db->query("SELECT i.*, f.estado AS flujo_estado, p.estado AS estado_prospecto, p.contacto_id, p.cliente_id, p.correo, p.empresa, p.contacto, p.ciudad, p.origen,
                c.estado AS com_estado, c.ocurrido_en AS com_ocurrido,
                (SELECT MAX(r.ocurrido_en) FROM comunicaciones r WHERE r.prospecto_id = i.prospecto_id AND r.direccion = 'recibido' AND r.tipo IN ('respuesta', 'whatsapp')) AS ultima_respuesta
            FROM inscripciones i JOIN flujos f ON f.id = i.flujo_id JOIN prospectos p ON p.id = i.prospecto_id LEFT JOIN comunicaciones c ON c.id = i.esperando_id
            WHERE i.estado = 'activa' ORDER BY i.id LIMIT " . max(1, $limite))->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Cuándo salió el primer correo de una inscripción (UTC), o null si todavía no sale ninguno. */
    public function inicioInscripcion(int $id): ?string
    {
        $st = $this->db->prepare("SELECT MIN(ocurrido_en) FROM comunicaciones WHERE inscripcion_id = ? AND direccion = 'enviado' AND estado = 'enviado'");
        $st->execute([$id]);
        $v = $st->fetchColumn();
        return $v ? (string) $v : null;
    }

    public function moverInscripcion(int $id, int $pasoOrden, ?int $esperando, ?string $proximo, string $ahora): void
    {
        $this->db->prepare('UPDATE inscripciones SET paso_orden = ?, esperando_id = ?, proximo_en = ?, actualizado_en = ? WHERE id = ?')
            ->execute([$pasoOrden, $esperando, $proximo, $ahora, $id]);
    }

    /** Termina o detiene una inscripción y cancela lo que tenga pendiente. */
    public function terminarInscripcion(int $id, string $estado, string $motivo, string $ahora): void
    {
        $this->db->prepare('UPDATE inscripciones SET estado = ?, motivo_fin = ?, esperando_id = NULL, proximo_en = NULL, actualizado_en = ? WHERE id = ?')
            ->execute([$estado, $motivo, $ahora, $id]);
        $this->db->prepare("UPDATE comunicaciones SET estado = 'cancelado' WHERE inscripcion_id = ? AND estado IN ('por_aprobar', 'programado')")->execute([$id]);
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
