<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Analíticas del panel (?vista=analiticas): campañas del CRM y formularios del sitio.
 * Gráficos en SVG sin estilos en línea (la CSP del panel no los permite); un solo color por gráfico,
 * el número siempre visible o en la tabla de datos, y el detalle al pasar el cursor con <title>.
 */
final class Analiticas
{
    private const ZONA = 'America/Bogota';
    private const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public function __construct(private AnaliticasDatos $d, private DateTimeImmutable $ahora)
    {
    }

    /** @return array{titulo:string,cuerpo:string,codigo:int} */
    public function vista(array $get, array $u): array
    {
        $crm = Permisos::tiene($u, 'prospeccion');
        $sitio = Permisos::tiene($u, 'consultas');
        if (!$crm && !$sitio) {
            return ['titulo' => 'Sin acceso', 'cuerpo' => '<p>No tienes permiso para ver analíticas.</p>', 'codigo' => 403];
        }
        $de = (string) ($get['de'] ?? '');
        $de = $de === 'sitio' && $sitio ? 'sitio' : ($crm ? 'crm' : 'sitio');
        $nav = '<nav class="pestanas" aria-label="Analíticas">' . ($crm ? '<a href="?vista=analiticas&amp;de=crm"' . ($de === 'crm' ? ' aria-current="page"' : '') . '>Prospección</a>' : '')
            . ($sitio ? '<a href="?vista=analiticas&amp;de=sitio"' . ($de === 'sitio' ? ' aria-current="page"' : '') . '>Formularios y secuencias</a>' : '') . '</nav>';
        return ['titulo' => 'Analíticas', 'cuerpo' => $nav . ($de === 'crm' ? $this->crm() : $this->sitio()), 'codigo' => 200];
    }

    private function crm(): string
    {
        $z = new DateTimeZone(self::ZONA);
        $lunes = $this->ahora->setTimezone($z)->modify('monday this week')->setTime(0, 0)->modify('-11 weeks');
        $x = $this->d->crm(self::utc($lunes));
        $t = $x['totales'];
        $h = '<p class="lead">Cómo van los correos 1 a 1 desde info@tegia-legal.com. La señal que cuenta es la respuesta: los correos no llevan rastreadores de apertura ni de clics, para llegar mejor a la bandeja de entrada y por respeto a la privacidad.</p>'
            . '<div class="cifras cuatro">'
            . self::cifra($t['enviados'], 'Correos enviados')
            . self::cifra($t['contactadas'], 'Empresas contactadas')
            . self::cifra($t['respondieron'], 'Respondieron', self::pct($t['respondieron'], $t['contactadas']) . ' de las contactadas', $t['respondieron'] > 0 ? 'verde' : '')
            . self::cifra($t['interesados'], 'Interesadas o con reunión')
            . self::cifra($t['clientes'], 'Clientes que llegaron por el CRM')
            . self::cifra($t['suscritos'], 'Se suscribieron a los contenidos')
            . self::cifra($t['bajas'], 'Pidieron no más correos', self::pct($t['bajas'], $t['contactadas']) . ' de las contactadas')
            . self::cifra($t['rebotes'], 'Correos que no existen', self::pct($t['rebotes'], $t['enviados']) . ' de los enviados', $t['enviados'] >= 20 && $t['rebotes'] / max(1, $t['enviados']) > 0.03 ? 'rojo' : '')
            . '</div>';
        $h .= '<div class="cabecera"><h2>Por flujo</h2><a href="?vista=flujos">Ver flujos</a></div>'
            . '<p class="sub">Cada flujo tiene un ID único (FL-002…). Abre uno para ver sus correos, sus grupos y las fechas.</p>';
        $conDatos = array_filter($x['flujos'], static fn(array $f): bool => (int) $f['inscritas'] > 0);
        if (!$conDatos) {
            $h .= '<p class="vacio">Todavía no hay empresas programadas en ningún flujo.</p>';
        } else {
            $filas = '';
            foreach ($conDatos as $f) {
                $env = array_sum(array_map(static fn(array $p): int => (int) $p['enviados'], $f['pasos']));
                $aprob = (int) $f['inscritas'] - (int) $f['por_aprobar'];
                $filas .= '<tr><td><a href="?vista=flujo&amp;id=' . (int) $f['id'] . '"><span class="codigo">' . Prospeccion::codigoFlujo((int) $f['id']) . '</span></a><span class="sub">' . self::e((string) $f['nombre']) . '</span></td>'
                    . '<td class="num"><span class="m">Empresas: </span>' . number_format((int) $f['inscritas'], 0, ',', '.') . '</td>'
                    . '<td class="num"><span class="m">Correos enviados: </span>' . number_format($env, 0, ',', '.') . '</td>'
                    . '<td class="num"><span class="m">En curso: </span>' . number_format((int) $f['activas'], 0, ',', '.') . '</td>'
                    . '<td class="num"><span class="m">Respondieron: </span>' . (int) $f['respondieron'] . ' <span class="sub en-linea">' . self::pct((int) $f['respondieron'], $aprob) . '</span></td>'
                    . '<td class="num"><span class="m">Sin responder al final: </span>' . (int) $f['completas'] . '</td></tr>';
            }
            $h .= '<div class="tabla"><table><thead><tr><th scope="col">Flujo</th><th scope="col" class="num">Empresas</th><th scope="col" class="num">Correos enviados</th>'
                . '<th scope="col" class="num">En curso</th><th scope="col" class="num">Respondieron</th><th scope="col" class="num">Recibieron todo sin responder</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        }
        foreach ($conDatos as $f) {
            $h .= '<div class="panel-caja"><h3 class="sin-margen"><span class="codigo">' . Prospeccion::codigoFlujo((int) $f['id']) . '</span> ' . self::e((string) $f['nombre']) . '</h3>'
                . '<p class="sub">' . self::n((int) $f['inscritas'], 'empresa programada', 'empresas programadas') . ' · ' . (int) $f['activas'] . ' en curso · ' . (int) $f['por_aprobar'] . ' por aprobar · '
                . (int) $f['respondieron'] . ' respondieron · ' . (int) $f['completas'] . ' recibieron todo sin responder · ' . (int) $f['detenidas'] . ' detenidas</p>';
            $filas = [];
            $resp = [];
            $nCorreo = 0;
            foreach ($f['pasos'] as $p) {
                if ($p['tipo'] !== 'correo') {
                    continue;
                }
                $nCorreo++;
                $filas['Email #' . $nCorreo] = (int) $p['enviados'];
                $resp['Después del email #' . $nCorreo] = (int) ($f['resp_paso'][$nCorreo] ?? 0);
            }
            if ($filas) {
                $h .= '<div class="graficos">' . self::barras('Enviados de cada email', $filas, 'enviados')
                    . self::barras('Respondieron después de cada email', $resp, 'respuestas') . '</div>';
            }
            $h .= '</div>';
        }
        $h .= '<div class="cabecera"><h2>Por base</h2><a href="?vista=bases">Ver bases</a></div>';
        if (!$x['bases']) {
            $h .= '<p class="vacio">Aún no se ha importado ninguna base.</p>';
        } else {
            $filas = '';
            foreach ($x['bases'] as $b) {
                $filas .= '<tr><td>' . self::e((string) ($b['origen_detalle'] ?: (ProspeccionDatos::ORIGENES[$b['origen']] ?? $b['origen']))) . '<span class="sub">' . self::local((string) $b['creado_en']) . '</span></td>'
                    . '<td class="num"><span class="m">Empresas: </span>' . (int) $b['total'] . '</td><td class="num"><span class="m">Contactadas: </span>' . (int) $b['contactadas'] . '</td>'
                    . '<td class="num"><span class="m">Respondieron: </span>' . (int) $b['respondieron'] . ' <span class="sub en-linea">' . self::pct((int) $b['respondieron'], (int) $b['contactadas']) . '</span></td>'
                    . '<td class="num"><span class="m">Interesadas: </span>' . (int) $b['interesadas'] . '</td><td class="num"><span class="m">Clientes: </span>' . (int) $b['clientes'] . '</td></tr>';
            }
            $h .= '<div class="tabla"><table><thead><tr><th scope="col">Base</th><th scope="col" class="num">Empresas</th><th scope="col" class="num">Contactadas</th><th scope="col" class="num">Respondieron</th>'
                . '<th scope="col" class="num">Interesadas</th><th scope="col" class="num">Clientes</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        }
        return $h;
    }

    private function sitio(): string
    {
        $z = new DateTimeZone(self::ZONA);
        $ini = $this->ahora->setTimezone($z)->modify('first day of this month')->setTime(0, 0)->modify('-11 months');
        $x = $this->d->sitio(self::utc($ini));
        $meses = [];
        for ($i = 0; $i < 12; $i++) {
            $meses[$ini->modify('+' . $i . ' months')->format('Y-m')] = 0;
        }
        foreach ($x['consultas'] as $f) {
            $k = (new DateTimeImmutable($f, new DateTimeZone('UTC')))->setTimezone($z)->format('Y-m');
            if (isset($meses[$k])) {
                $meses[$k]++;
            }
        }
        $aut = ['otorgadas' => 0, 'confirmadas' => 0, 'revocadas' => 0];
        foreach ($x['autorizaciones'] as $a) {
            foreach ($aut as $k => $_) {
                $aut[$k] += (int) $a[$k];
            }
        }
        $h = '<p class="lead">Lo que llega por el formulario de diagnóstico del sitio y cómo responden las personas que pidieron recibir correos. Últimos 12 meses.</p>'
            . '<div class="cifras tres">'
            . self::cifra($x['total'], 'Consultas recibidas')
            . self::cifra($x['clientes'], 'Se volvieron clientes', self::pct($x['clientes'], $x['total']) . ' de las consultas', $x['clientes'] > 0 ? 'verde' : '')
            . self::cifra($x['whatsapp'], 'Prefieren WhatsApp', self::pct($x['whatsapp'], $x['total']) . ' de las consultas')
            . self::cifra($aut['otorgadas'], 'Pidieron recibir correos')
            . self::cifra($aut['confirmadas'], 'Confirmaron la suscripción', self::pct($aut['confirmadas'], $aut['otorgadas']) . ' de quienes la pidieron')
            . self::cifra($aut['revocadas'], 'Se dieron de baja', self::pct($aut['revocadas'], $aut['confirmadas']) . ' de los confirmados')
            . '</div>';
        $etMes = fn(string $ym): string => self::MESES[(int) substr($ym, 5, 2) - 1];
        $estados = [];
        foreach (PanelDatos::ESTADOS as $k => $n) {
            $estados[$n] = (int) ($x['estados'][$k] ?? 0);
        }
        $h .= '<div class="graficos">' . self::columnas('Consultas por mes', self::etiquetar($meses, $etMes), 'Mes', 'consulta', 'consultas')
            . self::barras('En qué estado están', $estados, 'consultas') . '</div>';
        $h .= '<div class="graficos">' . ($x['areas'] ? self::barras('Consultas por área', array_map('intval', $x['areas']), 'consultas') : '<p class="vacio">Todavía no hay consultas.</p>');
        $pasos = ['bienvenida' => 'Bienvenida', 'guia' => 'Guía práctica', 'como_trabajamos' => 'Cómo trabajamos', 'oferta' => 'Oferta de diagnóstico'];
        $sec = [];
        foreach ($pasos as $k => $n) {
            $sec[$n] = 0;
        }
        foreach ($x['secuencia'] as $s) {
            $sec[$pasos[$s['paso']] ?? (string) $s['paso']] = (int) $s['enviados'];
        }
        $h .= self::barras('Secuencia de correos a suscriptores: enviados por paso', $sec, 'enviados') . '</div>';
        if ($x['autorizaciones']) {
            $filas = '';
            foreach ($x['autorizaciones'] as $a) {
                $filas .= '<tr><td>' . self::e(['respuesta-prospeccion' => 'Respondió a un correo del CRM'][$a['canal']] ?? 'Formulario del sitio') . '</td><td class="num"><span class="m">La pidieron: </span>' . (int) $a['otorgadas'] . '</td>'
                    . '<td class="num"><span class="m">Confirmaron: </span>' . (int) $a['confirmadas'] . '</td><td class="num"><span class="m">Se dieron de baja: </span>' . (int) $a['revocadas'] . '</td></tr>';
            }
            $h .= '<div class="cabecera"><h2>Suscripciones por origen</h2></div><div class="tabla"><table><thead><tr><th scope="col">De dónde</th><th scope="col" class="num">La pidieron</th>'
                . '<th scope="col" class="num">Confirmaron</th><th scope="col" class="num">Se dieron de baja</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        }
        if ($x['eventos']) {
            $h .= '<div class="graficos">' . self::barras('Entregas de los correos del sitio (eventos del proveedor)', array_map('intval', $x['eventos']), 'eventos') . '</div>';
        }
        if (count($x['origenes']) > 1) {
            $h .= '<div class="graficos">' . self::barras('De qué formulario llegaron', array_map('intval', $x['origenes']), 'consultas') . '</div>';
        }
        return $h;
    }

    // ---------- Gráficos ----------

    /**
     * Columnas para series en el tiempo (12 barras), un solo color, con tabla de datos.
     * @param list<array{0:string,1:int}> $serie [etiqueta, valor] en orden (las etiquetas pueden repetirse)
     */
    public static function columnas(string $titulo, array $serie, string $cabecera, string $uno, string $varios): string
    {
        $n = max(1, count($serie));
        $max = max(1, ...(array_column($serie, 1) ?: [0]));
        $svg = '<svg class="g-svg" viewBox="0 0 ' . ($n * 10) . ' 100" preserveAspectRatio="none" role="img" aria-label="' . self::e($titulo) . '">'
            . '<line x1="0" y1="99.5" x2="' . ($n * 10) . '" y2="99.5" class="g-base"/>';
        $ejes = '';
        $tabla = '';
        $i = 0;
        foreach ($serie as [$et, $v]) {
            $alto = $v > 0 ? max(1.5, $v / $max * 92) : 0;
            $svg .= '<rect x="' . ($i * 10 + 1.5) . '" y="' . round(99 - $alto, 2) . '" width="7" height="' . round($alto, 2) . '" class="g-barra"/>'
                . '<rect x="' . ($i * 10) . '" y="0" width="10" height="100" class="g-zona"><title>' . self::e($et . ': ' . self::n($v, $uno, $varios)) . '</title></rect>';
            $ejes .= '<span>' . self::e($et) . '</span>';
            $tabla .= '<tr><td>' . self::e($et) . '</td><td class="num">' . $v . '</td></tr>';
            $i++;
        }
        $svg .= '</svg>';
        return '<figure class="grafico"><figcaption>' . self::e($titulo) . '</figcaption>'
            . '<div class="g-area"><span class="g-max">' . $max . '</span><span class="g-cero">0</span>' . $svg . '</div><div class="g-ejes g-' . $n . '" aria-hidden="true">' . $ejes . '</div>'
            . '<details class="mini"><summary>Ver los datos</summary><table><thead><tr><th scope="col">' . self::e($cabecera) . '</th><th scope="col" class="num">' . self::e(ucfirst($varios)) . '</th></tr></thead><tbody>'
            . $tabla . '</tbody></table></details></figure>';
    }

    /**
     * Barras horizontales para categorías, con el número al lado.
     * @param array<string,int> $datos
     */
    public static function barras(string $titulo, array $datos, string $unidad): string
    {
        $max = max(1, ...array_values($datos ?: [0]));
        $total = array_sum($datos);
        $h = '<figure class="grafico"><figcaption>' . self::e($titulo) . '</figcaption><div class="hbarras">';
        foreach ($datos as $et => $v) {
            $h .= '<div class="hb"><span class="hb-et">' . self::e((string) $et) . '</span>'
                . '<svg class="hb-svg" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><rect x="0" y="0" width="100" height="10" class="hb-fondo"/>'
                . ($v > 0 ? '<rect x="0" y="0" width="' . round(max(1, $v / $max * 100), 2) . '" height="10" class="g-barra"/>' : '') . '</svg>'
                . '<span class="hb-v">' . $v . ($total > 0 ? ' <span class="sub en-linea">· ' . self::pct($v, $total) . '</span>' : '') . '</span></div>';
        }
        return $h . '</div><p class="sub">' . self::e(ucfirst($unidad)) . ' en total: ' . $total . '</p></figure>';
    }

    // ---------- Utilidades ----------

    /** @param array<string,int> $serie @return list<array{0:string,1:int}> */
    private static function etiquetar(array $serie, callable $f): array
    {
        $r = [];
        foreach ($serie as $k => $v) {
            $r[] = [(string) $f((string) $k), (int) $v];
        }
        return $r;
    }

    private static function cifra(int $n, string $texto, string $nota = '', string $clase = ''): string
    {
        return '<div' . ($clase !== '' ? ' class="' . $clase . '"' : '') . '><b>' . number_format($n, 0, ',', '.') . '</b><span>' . self::e($texto)
            . ($nota !== '' ? '<small>' . self::e($nota) . '</small>' : '') . '</span></div>';
    }

    private static function pct(int $a, int $b): string
    {
        return $b > 0 ? number_format($a / $b * 100, $a / $b < 0.1 && $a > 0 ? 1 : 0, ',', '.') . ' %' : '—';
    }

    private static function n(int $n, string $uno, string $varios): string
    {
        return $n . ' ' . ($n === 1 ? $uno : $varios);
    }

    private static function utc(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONA))->format('d/m/Y');
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
