<?php
declare(strict_types=1);

// Migración de UN SOLO USO. Se sube a una carpeta temporal de public_html, se llama una vez con la cabecera
// X-Migrar (cuya huella SHA-256 se escribe en HUELLA al subirlo) y se BORRA. Aplica sql/MIGRACION.
// Es idempotente: si una columna o tabla ya existe, lo informa y sigue.

const HUELLA = '__HUELLA__';
const MIGRACION = '__MIGRACION__';
if (!hash_equals(HUELLA, hash('sha256', (string) ($_SERVER['HTTP_X_MIGRAR'] ?? '')))) {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../formulario-app/bootstrap.php';

use function Tegia\Formulario\pdo;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');

$sql = (string) file_get_contents(__DIR__ . '/../../formulario-app/sql/' . MIGRACION);
$sql = preg_replace('/^--.*$/m', '', $sql);
$r = [];
foreach (array_filter(array_map('trim', explode(';', (string) $sql))) as $sentencia) {
    $corta = mb_substr((string) preg_replace('/\s+/', ' ', $sentencia), 0, 60);
    try {
        pdo()->exec($sentencia);
        $r[] = ['ok' => $corta];
    } catch (Throwable $e) {
        $ya = str_contains($e->getMessage(), 'Duplicate column') || str_contains($e->getMessage(), 'already exists');
        $r[] = [$ya ? 'ya_existia' : 'error' => $corta];
    }
}
$r[] = ['tablas' => pdo()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)];
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
