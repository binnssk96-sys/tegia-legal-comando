<?php
// public_html/index.php — desde el 30/11/2026 el inicio de tegialegal.com es el sitio propio (index.html).
// Si una petición del inicio llega aquí (por ejemplo, desde una caché o un servidor que no tomó el
// DirectoryIndex del .htaccess), se entrega index.html. WordPress solo atiende su API (rest_route) y
// lo que no sea el inicio, mientras siga instalado. El index.php original de WordPress está en
// domains/tegialegal.com/respaldo-wordpress-20261130/public_html/index.php.
$ruta = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (($ruta === '/' || $ruta === '/index.php') && !isset($_GET['rest_route'])) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-LiteSpeed-Cache-Control: no-cache');
    readfile(__DIR__ . '/index.html');
    exit;
}
define('WP_USE_THEMES', true);
require __DIR__ . '/wp-blog-header.php';
