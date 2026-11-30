<?php
declare(strict_types=1);

// Script de UN SOLO USO para borrar las consultas de prueba antes de publicar.
// Se sube a una carpeta temporal de public_html, se llama una vez con la cabecera X-Prueba y se BORRA.
// Solo borra contactos llamados exactamente "Prueba Claude Tegia" (y sus consultas y autorizaciones)
// y vacía la tabla de intentos.

$app = __DIR__ . '/../../formulario-app';
require $app . '/bootstrap.php';

use function Tegia\Formulario\configuracion;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');

$cfg = configuracion();
if ($cfg['clave_prueba'] === '' || !hash_equals($cfg['clave_prueba'], (string) ($_SERVER['HTTP_X_PRUEBA'] ?? ''))) {
    http_response_code(404);
    exit;
}

$pdo = new PDO($cfg['bd_dsn'], $cfg['bd_usuario'], $cfg['bd_clave'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$antes = [];
foreach (['contactos', 'consultas', 'autorizaciones', 'intentos'] as $t) {
    $antes[$t] = (int) $pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
}
$pdo->beginTransaction();
$ids = $pdo->query("SELECT id FROM contactos WHERE nombre = 'Prueba Claude Tegia'")->fetchAll(PDO::FETCH_COLUMN);
if ($ids) {
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("DELETE FROM autorizaciones WHERE contacto_id IN ({$marcas})")->execute($ids);
    $pdo->prepare("DELETE FROM consultas WHERE contacto_id IN ({$marcas})")->execute($ids);
    $pdo->prepare("DELETE FROM contactos WHERE id IN ({$marcas})")->execute($ids);
}
$pdo->exec('DELETE FROM intentos');
$pdo->commit();
$despues = [];
foreach (array_keys($antes) as $t) {
    $despues[$t] = (int) $pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
}
echo json_encode(['contactos_de_prueba' => count($ids), 'antes' => $antes, 'despues' => $despues]);
