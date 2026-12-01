<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use PDO;

/** Acceso a la base de datos. Solo consultas preparadas. SQL compatible con MySQL y SQLite (pruebas). */
final class Repositorio
{
    public function __construct(private PDO $db)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function registrarIntento(string $ipHmac, string $ahora): void
    {
        $this->db->prepare('INSERT INTO intentos (ip_hmac, creado_en) VALUES (?, ?)')->execute([$ipHmac, $ahora]);
    }

    public function contarIntentos(string $ipHmac, string $desde): int
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM intentos WHERE ip_hmac = ? AND creado_en >= ?');
        $st->execute([$ipHmac, $desde]);
        return (int) $st->fetchColumn();
    }

    /**
     * Guarda contacto, consulta y autorizaciones en una sola transacción.
     * @param array{correo:string,nombre:string,telefono:string,area:string,relato_cifrado:?string,
     *   prefiere_whatsapp:bool,origen:string,ahora:string,ip:string,navegador:string,
     *   autorizaciones:list<array{tipo:string,version:string,texto:string,token_sha256:?string,token_expira_en:?string}>} $d
     * @return int id de la consulta
     */
    public function guardarSolicitud(array $d): int
    {
        $this->db->beginTransaction();
        try {
            $contactoId = $this->guardarContacto($d['correo'], $d['nombre'], $d['telefono'], $d['ahora']);

            $this->db->prepare(
                'INSERT INTO consultas (contacto_id, area, relato_cifrado, prefiere_whatsapp, estado, origen, creada_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$contactoId, $d['area'], $d['relato_cifrado'], $d['prefiere_whatsapp'] ? 1 : 0, 'nueva', $d['origen'], $d['ahora']]);
            $consultaId = (int) $this->db->lastInsertId();

            $st = $this->db->prepare(
                'INSERT INTO autorizaciones (contacto_id, consulta_id, tipo, version_texto, texto, texto_sha256,
                   otorgada_en, ip, navegador, canal, token_sha256, token_expira_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($d['autorizaciones'] as $a) {
                $st->execute([
                    $contactoId, $consultaId, $a['tipo'], $a['version'], $a['texto'], hash('sha256', $a['texto']),
                    $d['ahora'], $d['ip'], $d['navegador'], $d['origen'], $a['token_sha256'], $a['token_expira_en'],
                ]);
            }
            $this->db->commit();
            return $consultaId;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function guardarContacto(string $correo, string $nombre, string $telefono, string $ahora): int
    {
        $st = $this->db->prepare('SELECT id FROM contactos WHERE correo = ?');
        $st->execute([$correo]);
        $id = $st->fetchColumn();
        if ($id !== false) {
            $this->db->prepare('UPDATE contactos SET nombre = ?, telefono = ?, actualizado_en = ? WHERE id = ?')
                ->execute([$nombre, $telefono, $ahora, $id]);
            return (int) $id;
        }
        $this->db->prepare('INSERT INTO contactos (correo, nombre, telefono, creado_en, actualizado_en) VALUES (?, ?, ?, ?, ?)')
            ->execute([$correo, $nombre, $telefono, $ahora, $ahora]);
        return (int) $this->db->lastInsertId();
    }

    public function marcarCorreos(int $consultaId, bool $acuse, bool $aviso): void
    {
        $this->db->prepare('UPDATE consultas SET acuse_enviado = ?, aviso_enviado = ? WHERE id = ?')
            ->execute([$acuse ? 1 : 0, $aviso ? 1 : 0, $consultaId]);
    }

    /**
     * Doble confirmación de la autorización de correos.
     * @return 'confirmada'|'ya_confirmada'|'vencida'|'invalida'
     */
    public function confirmarCorreos(string $tokenSha256, string $ahora, string $ip): string
    {
        $st = $this->db->prepare(
            "SELECT id, token_expira_en, confirmada_en, revocada_en FROM autorizaciones WHERE token_sha256 = ? AND tipo = 'correos'"
        );
        $st->execute([$tokenSha256]);
        $fila = $st->fetch();
        if (!$fila || $fila['revocada_en'] !== null) {
            return 'invalida';
        }
        if ($fila['confirmada_en'] !== null) {
            return 'ya_confirmada';
        }
        if ($fila['token_expira_en'] !== null && $fila['token_expira_en'] < $ahora) {
            return 'vencida';
        }
        $this->db->prepare('UPDATE autorizaciones SET confirmada_en = ?, ip_confirmacion = ? WHERE id = ? AND confirmada_en IS NULL')
            ->execute([$ahora, $ip, $fila['id']]);
        return 'confirmada';
    }

    public function contactoDeToken(string $tokenSha256): ?int
    {
        $st = $this->db->prepare("SELECT contacto_id FROM autorizaciones WHERE token_sha256 = ? AND tipo = 'correos'");
        $st->execute([$tokenSha256]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    // ---------- Secuencia de correos ----------

    /** Programa un paso; si ya existe para ese contacto, no hace nada (no se duplica la secuencia). */
    public function programarEnvio(int $contactoId, string $paso, bool $comercial, string $programadoEn, string $ahora): void
    {
        $st = $this->db->prepare('SELECT 1 FROM envios WHERE contacto_id = ? AND paso = ?');
        $st->execute([$contactoId, $paso]);
        if ($st->fetchColumn()) {
            return;
        }
        $this->db->prepare('INSERT INTO envios (contacto_id, paso, comercial, programado_en, estado, intentos, creado_en) VALUES (?, ?, ?, ?, ?, 0, ?)')
            ->execute([$contactoId, $paso, $comercial ? 1 : 0, $programadoEn, 'pendiente', $ahora]);
    }

    /** Envíos pendientes ya vencidos, con lo necesario para decidir si se envían. */
    public function enviosPendientes(string $ahora, int $limite, ?int $contactoId = null): array
    {
        $sql = "SELECT e.id, e.contacto_id, e.paso, e.comercial, e.intentos, c.nombre, c.correo, c.suprimido_en,
                  (SELECT MAX(a.confirmada_en) FROM autorizaciones a WHERE a.contacto_id = c.id AND a.tipo = 'correos' AND a.revocada_en IS NULL) AS confirmada_en
                FROM envios e JOIN contactos c ON c.id = e.contacto_id
                WHERE e.estado = 'pendiente' AND e.programado_en <= ?" . ($contactoId !== null ? ' AND e.contacto_id = ?' : '') . '
                ORDER BY e.programado_en LIMIT ' . max(1, $limite);
        $st = $this->db->prepare($sql);
        $st->execute($contactoId !== null ? [$ahora, $contactoId] : [$ahora]);
        return $st->fetchAll();
    }

    public function marcarEnvio(int $id, string $estado, string $ahora): void
    {
        $this->db->prepare('UPDATE envios SET estado = ?, enviado_en = ? WHERE id = ?')
            ->execute([$estado, $estado === 'enviado' ? $ahora : null, $id]);
    }

    public function reprogramarEnvio(int $id, string $programadoEn): void
    {
        $this->db->prepare('UPDATE envios SET programado_en = ? WHERE id = ?')->execute([$programadoEn, $id]);
    }

    public function falloEnvio(int $id, int $maxIntentos): void
    {
        // El máximo va como entero en la consulta (no como parámetro): PDO enviaría '3' como texto y SQLite no lo compara como número.
        $max = max(1, $maxIntentos);
        $this->db->prepare("UPDATE envios SET intentos = intentos + 1, estado = CASE WHEN intentos + 1 >= {$max} THEN 'error' ELSE estado END WHERE id = ?")
            ->execute([$id]);
    }

    public function ultimoComercialEnviado(int $contactoId): ?string
    {
        $st = $this->db->prepare("SELECT MAX(enviado_en) FROM envios WHERE contacto_id = ? AND comercial = 1 AND estado = 'enviado'");
        $st->execute([$contactoId]);
        $v = $st->fetchColumn();
        return $v ?: null;
    }

    public function cancelarPendientes(int $contactoId): void
    {
        $this->db->prepare("UPDATE envios SET estado = 'cancelado' WHERE contacto_id = ? AND estado = 'pendiente'")->execute([$contactoId]);
    }

    // ---------- Bajas y supresiones ----------

    /** Revoca la autorización de correos (baja). Devuelve cuántas autorizaciones quedaron revocadas. */
    public function revocarCorreos(int $contactoId, string $ahora): int
    {
        $st = $this->db->prepare("UPDATE autorizaciones SET revocada_en = ? WHERE contacto_id = ? AND tipo = 'correos' AND revocada_en IS NULL");
        $st->execute([$ahora, $contactoId]);
        $this->cancelarPendientes($contactoId);
        return $st->rowCount();
    }

    public function suprimir(int $contactoId, string $motivo, string $ahora): void
    {
        $this->db->prepare('UPDATE contactos SET suprimido_en = COALESCE(suprimido_en, ?), motivo_supresion = COALESCE(motivo_supresion, ?) WHERE id = ?')
            ->execute([$ahora, $motivo, $contactoId]);
        $this->cancelarPendientes($contactoId);
    }

    public function contactoPorCorreo(string $correo): ?int
    {
        $st = $this->db->prepare('SELECT id FROM contactos WHERE correo = ?');
        $st->execute([mb_strtolower(trim($correo))]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    // ---------- Eventos de SendGrid ----------

    /** Guarda un evento; devuelve false si ya estaba (SendGrid puede reenviar el mismo evento). */
    public function guardarEvento(string $sgEventId, ?string $sgMessageId, ?int $contactoId, string $evento, ?string $categoria, ?string $detalle, string $ocurrido, string $ahora): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM eventos_correo WHERE sg_event_id = ?');
        $st->execute([$sgEventId]);
        if ($st->fetchColumn()) {
            return false;
        }
        $this->db->prepare('INSERT INTO eventos_correo (sg_event_id, sg_message_id, contacto_id, evento, categoria, detalle, ocurrido_en, recibido_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$sgEventId, $sgMessageId, $contactoId, $evento, $categoria, $detalle, $ocurrido, $ahora]);
        return true;
    }
}
