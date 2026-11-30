<?php
declare(strict_types=1);

// Respaldo de UN SOLO USO de la base de datos de WordPress, antes de retirarlo.
// Se sube a una carpeta temporal de public_html, se llama una vez con la cabecera X-Respaldo
// (cuya huella SHA-256 se escribe en HUELLA al subirlo) y se BORRA.
// Escribe el .sql en domains/tegialegal.com/respaldo-wordpress-20261130/ (fuera de public_html).

const HUELLA = '__HUELLA__';
if (!hash_equals(HUELLA, hash('sha256', (string) ($_SERVER['HTTP_X_RESPALDO'] ?? '')))) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-LiteSpeed-Cache-Control: no-cache');

$raiz = dirname(__DIR__, 2);
$cfg = (string) file_get_contents($raiz . '/public_html/wp-config.php');
$def = static function (string $k) use ($cfg): string {
    return preg_match("/define\\(\\s*['\"]" . $k . "['\"]\\s*,\\s*['\"]([^'\"]*)['\"]/", $cfg, $m) ? $m[1] : '';
};
$bd = $def('DB_NAME');
$pdo = new PDO('mysql:host=' . ($def('DB_HOST') ?: 'localhost') . ';dbname=' . $bd . ';charset=utf8mb4',
    $def('DB_USER'), $def('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$destino = $raiz . '/respaldo-wordpress-20261130/bd-wordpress-' . $bd . '.sql';
$f = fopen($destino, 'w');
fwrite($f, "-- Respaldo de la base de datos de WordPress ({$bd}) " . gmdate('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
$tablas = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$filas = 0;
foreach ($tablas as $t) {
    $crear = $pdo->query("SHOW CREATE TABLE `{$t}`")->fetch(PDO::FETCH_NUM)[1];
    fwrite($f, "\nDROP TABLE IF EXISTS `{$t}`;\n{$crear};\n");
    $st = $pdo->query("SELECT * FROM `{$t}`", PDO::FETCH_NUM);
    while ($r = $st->fetch()) {
        $v = array_map(static fn($x) => $x === null ? 'NULL' : $pdo->quote((string) $x), $r);
        fwrite($f, "INSERT INTO `{$t}` VALUES (" . implode(',', $v) . ");\n");
        $filas++;
    }
}
fwrite($f, "\nSET FOREIGN_KEY_CHECKS=1;\n");
fclose($f);
echo json_encode(['base' => $bd, 'tablas' => count($tablas), 'filas' => $filas, 'bytes' => filesize($destino)]);
