<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * CRM (antes "Prospección"): empresas de la Cámara de Comercio, flujos de comunicación por correo con aprobación,
 * envíos 1 a 1, calendario, calentamiento, seguimiento de interesados, suscripción directa con evidencia e historial por correo.
 * Nada sale sin que la administradora apruebe el flujo y la tanda de inscripción; el envío automático además exige
 * `prospeccion_activa` en config.php.
 */
final class Prospeccion
{
    private const ZONA = 'America/Bogota';
    private const MAX_FILAS = 20000;
    private const PAGINA = 200;
    public const VISTAS = ['crm', 'prospectos', 'prospecto', 'flujos', 'flujo', 'tandas', 'tanda', 'calendario', 'bases', 'historial', 'importar'];
    private const TIPOS_REGISTRO = ['respuesta' => 'Respuesta por correo', 'llamada' => 'Llamada', 'whatsapp' => 'WhatsApp (respondió a un mensaje suyo)', 'reunion' => 'Reunión', 'nota' => 'Nota interna'];
    private const CLASIFICACION = [
        'interesado' => 'Le interesa: hacer seguimiento',
        'contenidos' => 'Pidió recibir contenidos: queda suscrito',
        'reunion' => 'Agendó una reunión',
        'respondio' => 'Respondió (sin definir)',
        'no_interesado' => 'No le interesa',
        'no_contactar' => 'Pidió no recibir más correos',
    ];

    /** @var callable(string,?string):void */
    private $registrar;
    /** @var null|callable(int):void */
    private $alSuscribir;
    private string $hoy;
    private string $csrf = '';

    public function __construct(private ProspeccionDatos $d, private ProspeccionEnvio $envio, private Flujos $flujos, private CentroDatos $centro, private Cifrado $cif,
        private array $cfg, private DateTimeImmutable $ahora, callable $registrar, ?callable $alSuscribir = null)
    {
        $this->registrar = $registrar;
        $this->alSuscribir = $alSuscribir;
        $this->hoy = $ahora->setTimezone(new DateTimeZone(self::ZONA))->format('Y-m-d');
    }

    // =====================================================================
    // Vistas
    // =====================================================================

    /** @return array{titulo:string,cuerpo:string,codigo:int}|null */
    public function vista(string $vista, array $get, array $u, string $csrf): ?array
    {
        $this->csrf = $csrf;
        if ($vista === 'prospeccion') {
            $vista = 'crm';   // enlaces viejos
        }
        if (!in_array($vista, self::VISTAS, true)) {
            return null;
        }
        if (!Permisos::tiene($u, 'prospeccion')) {
            return self::r('Sin acceso', '<p>No tienes permiso para ver el CRM. Si lo necesitas, pídeselo a la administradora.</p>', 403);
        }
        $id = isset($get['id']) && ctype_digit((string) $get['id']) ? (int) $get['id'] : 0;
        $ok = (string) ($get['ok'] ?? '');
        return match ($vista) {
            'crm' => $this->inicio($u),
            'prospectos' => $this->prospectos($get, $u),
            'prospecto' => $this->prospecto($id, $u, $ok),
            'flujos' => $this->flujos($u, $ok),
            'flujo' => $this->flujo($id, $u, $ok, $get),
            'tandas' => $this->tandas($u, $ok, $get),
            'tanda' => $this->tanda((string) ($get['t'] ?? ''), $u, $ok),
            'calendario' => $this->calendario((string) ($get['mes'] ?? '')),
            'bases' => $this->bases(trim((string) ($get['q'] ?? ''))),
            'historial' => $this->historial(mb_strtolower(trim((string) ($get['correo'] ?? '')))),
            'importar' => $this->importarVista(),
        };
    }

    /** Avisos de cada flujo: correos con datos por completar y correos (#1, #2…) que esperan aprobación, con enlace directo para quien puede aprobar. */
    private function avisoFlujos(array $u): string
    {
        $h = '';
        foreach ($this->d->flujos() as $f) {
            $faltan = [];
            foreach ($this->d->pasos((int) $f['id']) as $n => $p) {
                if ($p['tipo'] === 'correo' && ProspeccionEnvio::pendientes((string) $p['asunto'] . "\n" . (string) $p['cuerpo'])) {
                    $faltan[] = $n + 1;
                }
            }
            if ($faltan && $f['estado'] !== 'archivado') {
                $h .= '<p class="alerta">En el flujo «' . self::e((string) $f['nombre']) . '», ' . (count($faltan) === 1 ? 'el correo ' . $faltan[0] . ' tiene' : 'los correos ' . implode(', ', $faltan) . ' tienen')
                    . ' datos por completar (como [VALOR] o el enlace de agenda). Nadie los recibe hasta completarlos. <a href="?vista=flujo&amp;id=' . (int) $f['id'] . '">Ver el flujo</a></p>';
            }
            if ($f['estado'] === 'archivado' || $f['estado'] === 'pausado' || (int) $f['pasos'] === 0) {
                continue;
            }
            $sin = [];
            $num = 0;
            foreach ($this->d->pasos((int) $f['id']) as $p) {
                if ($p['tipo'] === 'correo') {
                    $num++;
                    if ($p['aprobado_en'] === null || ($num === 1 && (int) $p['por_aprobar'] > 0)) {
                        $sin[] = '#' . $num;
                    }
                }
            }
            if (!$sin) {
                continue;
            }
            $h .= '<p class="alerta"><span class="codigo">' . self::codigoFlujo((int) $f['id']) . '</span> En el flujo «' . self::e((string) $f['nombre']) . '» '
                . (count($sin) === 1 ? 'el email ' . $sin[0] . ' espera' : 'los emails ' . implode(', ', $sin) . ' esperan') . ' aprobación'
                . (Permisos::puedeAprobar($u) ? '. <a href="?vista=flujo&amp;id=' . (int) $f['id'] . '#c1">Revisar y aprobar</a>' : ' de la administradora o de alguien con el permiso de aprobar.') . '</p>';
        }
        return $h;
    }

    /** Bloque para el inicio del panel: envíos por aprobar y seguimientos del día. */
    public function bloqueInicio(array $u): string
    {
        if (!Permisos::tiene($u, 'prospeccion')) {
            return '';
        }
        $por = array_filter($this->d->tandas(), static fn(array $t): bool => (int) $t['por_aprobar'] > 0);
        $seg = $this->d->seguimientos($this->hoy, 10);
        $avisos = $this->avisoFlujos($u);
        if (!$por && !$seg && $avisos === '') {
            return '';
        }
        $h = '<div class="cabecera"><h2>CRM</h2><a href="?vista=crm">Ir al CRM</a></div>' . $avisos;
        if ($por) {
            $h .= '<p class="alerta">' . self::n(count($por), 'envío del CRM espera', 'envíos del CRM esperan') . ' aprobación. <a href="?vista=tandas">Revisar</a></p>';
        }
        return $h . ($seg ? $this->tablaSeguimientos($seg) : '');
    }

    /** Inicio del CRM: los 5 pasos de cómo se trabaja, el embudo y lo que hay que atender hoy. */
    private function inicio(array $u): array
    {
        $c = $this->d->conteos();
        $base = array_sum(array_intersect_key($c, ProspeccionDatos::ESTADOS));
        $flujos = $this->d->flujos();
        $aprobados = array_filter($flujos, static fn(array $f): bool => $f['estado'] === 'aprobado');
        $inscritas = array_sum(array_column($flujos, 'inscritas'));
        $porAprobar = array_sum(array_column($flujos, 'por_aprobar'));
        $tandasPor = array_filter($this->d->tandas(), static fn(array $t): bool => (int) $t['por_aprobar'] > 0);
        $seg = $this->d->seguimientos($this->hoy, 30);
        $primerFlujo = $aprobados ? reset($aprobados) : ($flujos ? $flujos[0] : null);
        $enlaceFlujo = $primerFlujo ? '?vista=flujo&amp;id=' . (int) $primerFlujo['id'] : '?vista=flujos';
        $pasos = [
            [$base > 0, 'Carga tu base', $base > 0 ? number_format($base, 0, ',', '.') . ' empresas en la base.' : 'Sube el CSV de la Cámara de Comercio. Importar no envía nada.', '?vista=importar', 'Importar'],
            [(bool) $flujos && (int) $flujos[0]['pasos'] > 0, 'Revisa el flujo', $primerFlujo ? 'Flujo ' . self::codigoFlujo((int) $primerFlujo['id']) . ': ' . self::e((string) $primerFlujo['nombre']) . '. Sus correos #1, #2… con texto y fechas.' : 'Crea un flujo con sus correos #1, #2…', $enlaceFlujo, 'Ver flujo'],
            [$inscritas > 0, 'Programa la base', $inscritas > 0 ? number_format($inscritas, 0, ',', '.') . ' empresas programadas.' : 'En el flujo eliges la base y desde qué día. Queda por aprobar.', $enlaceFlujo . '#programar', 'Programar'],
            [$inscritas > 0 && $porAprobar === 0 && $aprobados, 'Aprueba cada email', $porAprobar > 0 ? number_format($porAprobar, 0, ',', '.') . ' empresas esperan que apruebes el email #1.' : 'En el flujo, cada correo tiene su botón de aprobar. Nada sale sin eso.', $enlaceFlujo . '#correos', 'Aprobar'],
            [false, 'Atiende a quien responde', 'Registra la respuesta en la ficha de la empresa: su flujo se detiene solo.', '?vista=prospectos&amp;estado=respondio', 'Respuestas'],
        ];
        $actual = 4;
        foreach ($pasos as $i => $p) {
            if (!$p[0]) {
                $actual = $i;
                break;
            }
        }
        $guia = '<ol class="guia" aria-label="Cómo funciona el CRM">';
        foreach ($pasos as $i => [$hecho, $titulo, $texto, $href, $boton]) {
            $guia .= '<li class="' . ($hecho ? 'hecho' : ($i === $actual ? 'actual' : '')) . '"><span class="num" aria-hidden="true">' . ($hecho ? '✓' : $i + 1) . '</span>'
                . '<b>' . $titulo . '</b><span>' . $texto . '</span><a href="' . $href . '">' . $boton . ($i === $actual ? ' →' : '') . '</a></li>';
        }
        $guia .= '</ol>';
        $auto = $this->envio->automatico();
        $cuerpo = $this->subnav('crm') . '<p class="lead">Escríbele a empresas con flujos de correo aprobados y atiende a las que responden. Si una empresa responde, se suscribe, se vuelve cliente o pide no más correos, su flujo se detiene solo.</p>'
            . '<p class="pastilla ' . ($auto ? 'encendido' : 'apagado') . '">' . ($auto ? 'Envío automático encendido: los correos aprobados salen solos desde info@tegia-legal.com' : 'Envío manual: los correos aprobados aparecen en Envíos para mandarlos a mano') . '</p>'
            . $guia . $this->avisoFlujos($u);
        if ($tandasPor) {
            $cuerpo .= '<p class="alerta">' . self::n(count($tandasPor), 'envío espera', 'envíos esperan') . ' aprobación. <a href="?vista=tandas">Revisar</a></p>';
        }
        $etapas = ['nuevo' => 'Sin contactar', 'contactado' => 'En flujo, sin respuesta', 'respondio' => 'Respondió', 'interesado' => 'Interesado', 'reunion' => 'Reunión', 'cliente' => 'Cliente'];
        $cuerpo .= '<div class="cabecera"><h2>Embudo</h2><a href="?vista=analiticas&amp;de=crm">Ver analíticas</a></div><div class="embudo">';
        foreach ($etapas as $k => $n) {
            $cuerpo .= '<a href="?vista=prospectos&amp;estado=' . $k . '" class="etapa' . (in_array($k, ProspeccionDatos::EN_CONVERSACION, true) && $c[$k] > 0 ? ' caliente' : '') . '"><b>'
                . number_format((int) $c[$k], 0, ',', '.') . '</b><span>' . $n . '</span></a>';
        }
        $cerrados = $c['no_interesado'] + $c['no_contactar'] + $c['rebotado'];
        $cuerpo .= '</div><p class="sub">Fuera del embudo: ' . self::n($cerrados, 'empresa cerrada', 'empresas cerradas') . ' (no les interesó, pidieron no más correos o el correo no existe)'
            . ($c['suscritos'] ? ' · ' . self::n($c['suscritos'], 'suscrita', 'suscritas') . ' a los contenidos del sitio' : '') . '.</p>';
        $cuerpo .= '<div class="cabecera"><h2>Para atender hoy</h2><a href="?vista=prospectos&amp;seguimiento=vencidos">Ver todos</a></div>'
            . ($seg ? $this->tablaSeguimientos($seg) : '<p class="vacio">Nada pendiente para hoy. Cuando una empresa responda o un flujo llegue a una tarea, aparece aquí.</p>');
        return self::r('Prospección', $cuerpo);
    }

    private function estadoCalentamiento(): string
    {
        $k = ProspeccionEnvio::cupo($this->d, $this->ahora);
        $auto = $this->envio->automatico();
        $primero = $this->d->primerEnvio();
        return '<div class="ficha"><div><h2>Calentamiento del buzón info@tegia-legal.com</h2>'
            . '<p class="sub">Un buzón nuevo debe empezar con poco volumen para no caer en spam. Los correos salen 1 a 1 y nunca más de uno comercial por semana a cada dirección.</p><dl>'
            . '<dt>Día del calentamiento</dt><dd>' . ($primero === null ? 'Aún no empieza (empieza el primer día de envío)' : (int) $k['dia'] . ' de ' . count(ProspeccionEnvio::CUPOS) . (count(ProspeccionEnvio::CUPOS) < (int) $k['dia'] ? ' (completo)' : '')) . '</dd>'
            . '<dt>Cupo de hoy</dt><dd>' . (int) $k['enviados_hoy'] . ' de ' . (int) $k['cupo'] . ' enviados</dd>'
            . '<dt>Horario</dt><dd>Lunes a viernes de ' . ProspeccionEnvio::horario() . ' (sin festivos)</dd>'
            . '<dt>Rebotes (7 días)</dt><dd>' . number_format($k['rebote'] * 100, 1, ',', '.') . ' %</dd>'
            . '<dt>Envío</dt><dd>' . ($auto ? 'Automático desde el servidor (solo lo aprobado)' : 'Manual: nada sale solo. Cada correo aprobado se envía desde info@tegia-legal.com y se marca como enviado.') . '</dd></dl>'
            . ($k['alerta'] !== '' ? '<p class="alerta">' . self::e($k['alerta']) . '</p>' : '') . '</div>'
            . '<div><h3 class="sin-margen">Plan</h3><table><tbody>'
            . implode('', array_map(static fn(int $i, int $n): string => '<tr><td>Día ' . ($i + 1) . ($i === count(ProspeccionEnvio::CUPOS) - 1 ? ' en adelante' : '') . '</td><td class="num">' . $n . ' al día</td></tr>',
                array_keys(ProspeccionEnvio::CUPOS), ProspeccionEnvio::CUPOS))
            . '</tbody></table><p class="sub">Días hábiles (lunes a viernes). Si los rebotes pasan del 3 %, se repite el volumen del día anterior; por encima del 5 % se pausa.</p></div></div>';
    }

    private function prospectos(array $get, array $u): array
    {
        $f = ['estado' => (string) ($get['estado'] ?? ''), 'q' => mb_substr(trim((string) ($get['q'] ?? '')), 0, 80), 'lote' => (string) ($get['lote'] ?? ''),
            'seguimiento' => (string) ($get['seguimiento'] ?? '')];
        $pag = max(0, (int) ($get['p'] ?? 0));
        $res = $this->d->lista($f, $this->hoy, self::PAGINA, $pag * self::PAGINA);
        $conteos = $this->d->conteos();
        $chips = '<nav class="filtros" aria-label="Estado"><a href="?vista=prospectos"' . ($f['estado'] === '' && $f['seguimiento'] === '' ? ' aria-current="true"' : '') . '>Todos</a>'
            . '<a href="?vista=prospectos&amp;seguimiento=vencidos"' . ($f['seguimiento'] === 'vencidos' ? ' aria-current="true"' : '') . '>Seguimiento pendiente</a>';
        foreach (ProspeccionDatos::ESTADOS as $k => $n) {
            $chips .= '<a href="?vista=prospectos&amp;estado=' . $k . '"' . ($f['estado'] === $k ? ' aria-current="true"' : '') . '>' . self::e($n) . ' (' . (int) $conteos[$k] . ')</a>';
        }
        $chips .= '</nav>';
        $lotes = '';
        foreach ($this->d->lotes() as $l) {
            $lotes .= '<option value="' . self::e((string) $l['lote']) . '"' . ($f['lote'] === $l['lote'] ? ' selected' : '') . '>' . self::e(self::nombreLote($l)) . '</option>';
        }
        $buscar = '<form method="get" class="buscar"><input type="hidden" name="vista" value="prospectos">'
            . ($f['estado'] !== '' ? '<input type="hidden" name="estado" value="' . self::e($f['estado']) . '">' : '')
            . '<label for="q" class="oculto">Buscar</label><input id="q" name="q" type="search" placeholder="Empresa, correo, NIT o contacto" value="' . self::e($f['q']) . '">'
            . ($lotes !== '' ? '<label for="lote" class="oculto">Base</label><select id="lote" name="lote" class="auto"><option value="">Todas las bases</option>' . $lotes . '</select>' : '')
            . '<button type="submit">Buscar</button></form>';
        $filas = '';
        foreach ($res['filas'] as $p) {
            $clase = $p['proximo_seguimiento'] !== null && !in_array($p['estado'], ProspeccionDatos::CERRADOS, true)
                ? ((string) $p['proximo_seguimiento'] < $this->hoy ? ' class="vencido"' : ((string) $p['proximo_seguimiento'] === $this->hoy ? ' class="hoy"' : '')) : '';
            $filas .= '<tr' . $clase . '><td><a href="?vista=prospecto&amp;id=' . (int) $p['id'] . '">' . self::e((string) $p['empresa']) . '</a><span class="sub">' . self::e((string) $p['correo']) . '</span></td>'
                . '<td>' . self::estado((string) $p['estado']) . ($p['contacto_id'] ? ' <span class="etiqueta">Suscrito</span>' : '') . '</td>'
                . '<td class="num"><span class="m">Enviados / recibidos: </span>' . (int) $p['enviados'] . ' / ' . (int) $p['recibidos'] . '</td>'
                . '<td class="fecha">' . ($p['ultima'] ? '<span class="m">Último contacto: </span>' . self::local((string) $p['ultima']) : '') . '</td>'
                . '<td class="fecha">' . ($p['proximo_seguimiento'] ? '<span class="m">Seguimiento: </span>' . self::fecha((string) $p['proximo_seguimiento']) : '') . '</td>'
                . '<td>' . ($p['responsable'] ? '<span class="m">Responsable: </span>' . self::e((string) $p['responsable']) : '') . '</td></tr>';
        }
        $tabla = $filas === '' ? '<p class="vacio">' . ($conteos['nuevo'] + $conteos['contactado'] === 0 && $f['q'] === '' ? 'Todavía no hay empresas. Importa la base de la Cámara de Comercio en <a href="?vista=importar">Bases → Importar</a>.' : 'Ninguna empresa coincide.') . '</p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Empresa</th><th scope="col">Etapa</th><th scope="col">Enviados / recibidos</th><th scope="col">Último contacto</th><th scope="col">Seguimiento</th><th scope="col">Responsable</th></tr></thead><tbody>'
            . $filas . '</tbody></table></div>';
        $paginas = '';
        if ($res['total'] > self::PAGINA) {
            $base = '?' . http_build_query(['vista' => 'prospectos'] + array_filter($f, static fn($v): bool => $v !== ''));
            $paginas = '<p class="sub">' . number_format($res['total'], 0, ',', '.') . ' empresas · página ' . ($pag + 1) . ' de ' . (int) ceil($res['total'] / self::PAGINA) . ' '
                . ($pag > 0 ? '<a href="' . self::e($base . '&p=' . ($pag - 1)) . '">← Anterior</a> ' : '')
                . (($pag + 1) * self::PAGINA < $res['total'] ? '<a href="' . self::e($base . '&p=' . ($pag + 1)) . '">Siguiente →</a>' : '') . '</p>';
        }
        $nuevo = '<details class="desplegable"><summary>Agregar una empresa a mano</summary>' . $this->formProspecto(null, $u) . '</details>';
        return self::r('Empresas', $this->subnav('prospectos') . $chips . $buscar . $tabla . $paginas . $nuevo);
    }

    private function prospecto(int $id, array $u, string $ok): array
    {
        $p = $this->d->prospecto($id);
        if ($p === null) {
            return self::r('No encontrado', '<p>Ese prospecto no existe.</p>', 404);
        }
        ($this->registrar)('ver_prospecto', 'prospecto:' . $id);
        $notas = $this->descifrar($p['notas_cifradas']);
        $avisos = ['1' => 'Cambios guardados.', 'registro' => 'Quedó registrado en el historial.', 'suscrito' => 'Quedó suscrito con la respuesta como evidencia. Recibirá la secuencia de correos del sitio cuando esté activa.',
            'ya_suscrito' => 'Ese correo ya estaba suscrito.', 'suprimido' => 'Ese correo está suprimido (rebotó o marcó spam), así que no se puede suscribir.',
            'rebote' => 'Rebote registrado: el correo quedó como inválido y no se le enviará nada más.', 'detenido' => 'Flujo detenido: no le sale nada más de ese flujo.'];
        $cuerpo = '<p><a href="?vista=prospectos" class="volver">← Empresas</a></p>'
            . ($ok !== '' ? '<p class="' . ($ok === 'suprimido' ? 'alerta' : 'ok') . '" role="status">' . self::e($avisos[$ok] ?? 'Cambios guardados.') . '</p>' : '')
            . '<div class="ficha"><div><p class="sub">Empresa #' . $id . ' · ' . self::e(ProspeccionDatos::ORIGENES[$p['origen']] ?? (string) $p['origen'])
            . ($p['origen_detalle'] ? ' · ' . self::e((string) $p['origen_detalle']) : '') . '</p>'
            . '<p>' . self::estado((string) $p['estado'])
            . ($p['contacto_id'] ? ' <span class="etiqueta">Suscrito a los contenidos</span>' : '')
            . ($p['cliente_id'] ? ' <a href="?vista=cliente&amp;id=' . (int) $p['cliente_id'] . '">Ver ficha de cliente</a>' : '') . '</p><dl>'
            . '<dt>Correo</dt><dd>' . self::e((string) $p['correo']) . '</dd>'
            . ($p['nit'] ? '<dt>NIT</dt><dd>' . self::e((string) $p['nit']) . '</dd>' : '')
            . ($p['contacto'] ? '<dt>Contacto</dt><dd>' . self::e((string) $p['contacto']) . ($p['cargo'] ? ' · ' . self::e((string) $p['cargo']) : '') . '</dd>' : '')
            . ($p['telefono'] ? '<dt>Teléfono</dt><dd>' . self::e((string) $p['telefono']) . '</dd>' : '')
            . ($p['ciudad'] ? '<dt>Ciudad</dt><dd>' . self::e((string) $p['ciudad']) . '</dd>' : '')
            . ($p['sector'] ? '<dt>Actividad</dt><dd>' . self::e((string) $p['sector']) . '</dd>' : '')
            . '<dt>Responsable</dt><dd>' . self::e((string) ($p['responsable'] ?? '—')) . '</dd>'
            . '<dt>Seguimiento</dt><dd>' . ($p['proximo_seguimiento'] ? self::fecha((string) $p['proximo_seguimiento']) : '—') . '</dd></dl>'
            . ($notas !== '' ? '<h3>Notas</h3><div class="relato">' . nl2br(self::e($notas)) . '</div>' : '') . '</div>'
            . '<div class="columna">' . $this->formEstado($p) . '</div></div>';
        $cuerpo .= $this->flujosDe($p);
        $cuerpo .= '<details class="desplegable"' . ($ok === '' ? '' : '') . '><summary>Registrar respuesta, llamada o nota</summary>' . $this->formRegistro($p) . '</details>'
            . '<details class="desplegable"><summary>Editar datos</summary>' . $this->formProspecto($p, $u, $notas) . '</details>';
        $acciones = '';
        if (!$p['cliente_id']) {
            $acciones .= '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="prospecto_cliente"><input type="hidden" name="id" value="' . $id . '">'
                . '<button type="submit" class="secundario">Convertir en cliente</button></form>';
        }
        if ($p['estado'] !== 'rebotado') {
            $acciones .= '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="prospecto_rebote"><input type="hidden" name="id" value="' . $id . '">'
                . '<button type="submit" class="secundario">Registrar rebote (correo inválido)</button></form>';
        }
        $cuerpo .= $acciones !== '' ? '<div class="botones acciones">' . $acciones . '</div>' : '';
        $cuerpo .= '<div class="cabecera"><h2>Historial con este correo</h2><a href="?vista=historial&amp;correo=' . rawurlencode((string) $p['correo']) . '">Historial completo</a></div>'
            . $this->lineaTiempo($this->d->comunicaciones((string) $p['correo'], $id), $p);
        return self::r((string) $p['empresa'], $cuerpo);
    }

    /**
     * Envíos: la agenda de todos los flujos en orden de fecha. Cada fila dice qué flujo (FL-002), qué correo (#1, #2…) y qué grupo,
     * cuántas empresas y en qué está. Las fechas con ≈ son previstas: se confirman cuando sale el correo anterior de ese grupo.
     */
    private function tandas(array $u, string $ok, array $get = []): array
    {
        $avisos = ['cancelada' => 'Envío cancelado: no saldrá ninguno de sus correos.', 'enviado' => 'Marcado como enviado.', 'cancelado' => 'Correo cancelado.'];
        $cuerpo = $this->subnav('tandas') . ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '')
            . '<p class="lead">Todo lo que sale, en orden de fecha. Cada fila dice de qué flujo es, qué correo (#1, #2…) y a qué grupo de empresas. Para ver el texto o aprobar, abre el correo.</p>';
        $proximas = [];
        $pasadas = [];
        foreach ($this->d->flujos() as $f) {
            $fid = (int) $f['id'];
            $pasos = array_values($this->d->pasos($fid));
            $correos = [];
            foreach ($pasos as $i => $p) {
                if ($p['tipo'] === 'correo') {
                    $correos[$i + 1] = count($correos) + 1;
                }
            }
            $cal = $this->calendarioFlujo($fid, $pasos);
            if ((int) array_sum(array_column($cal['grupos'], 'por_aprobar')) > 0) {
                $cuerpo .= '<p class="alerta"><span class="codigo">' . self::codigoFlujo($fid) . '</span> ' . number_format((int) array_sum(array_column($cal['grupos'], 'por_aprobar')), 0, ',', '.')
                    . ' empresas esperan la aprobación del email #1 de «' . self::e((string) $f['nombre']) . '». '
                    . (Permisos::puedeAprobar($u) ? '<a href="?vista=flujo&amp;id=' . $fid . '#c1">Revisar y aprobar</a>' : 'Lo aprueba la administradora o alguien con el permiso de aprobar.') . '</p>';
            }
            foreach ($cal['grupos'] as $k => $g) {
                foreach ($correos as $orden => $num) {
                    $c = $cal['celdas'][(string) $g['tanda']][$orden] ?? null;
                    if ($c === null || $c['fecha'] === null) {
                        continue;
                    }
                    $fila = ['fecha' => (string) $c['fecha'], 'flujo' => $f, 'num' => $num, 'orden' => $orden, 'grupo' => $k + 1, 'tanda' => (string) $g['tanda'], 'c' => $c, 'paso' => $pasos[$orden - 1]];
                    if ($c['enviado'] > 0 && $c['programado'] + $c['por_aprobar'] === 0) {
                        $pasadas[] = $fila;
                    } elseif ($c['prevista'] || $c['programado'] + $c['por_aprobar'] > 0) {
                        $proximas[] = $fila;
                    }
                }
            }
        }
        usort($proximas, static fn(array $a, array $b): int => [$a['fecha'], $a['flujo']['id'], $a['num']] <=> [$b['fecha'], $b['flujo']['id'], $b['num']]);
        usort($pasadas, static fn(array $a, array $b): int => [$b['fecha'], $a['flujo']['id'], $a['num']] <=> [$a['fecha'], $b['flujo']['id'], $b['num']]);
        if (!$this->envio->automatico()) {
            $cuerpo .= $this->colaManual();
        }
        $todo = ($get['todo'] ?? '') === '1';
        $max = $todo ? PHP_INT_MAX : 60;
        $cuerpo .= '<div class="cabecera"><h2>Próximos envíos</h2><a href="?vista=flujos">Programar desde un flujo</a></div>';
        if (!$proximas) {
            $cuerpo .= '<p class="vacio">No hay nada programado. Entra a un flujo, en «4. Programar el email #1».</p>';
        } else {
            $cuerpo .= $this->agenda(array_slice($proximas, 0, $max))
                . (count($proximas) > $max ? '<p class="sub">Se muestran los primeros ' . $max . ' de ' . count($proximas) . '. <a href="?vista=tandas&amp;todo=1">Ver todos</a></p>' : '');
        }
        if ($pasadas) {
            $cuerpo .= '<details class="desplegable"><summary>Ya enviados (' . count($pasadas) . ')</summary>' . $this->agenda(array_slice($pasadas, 0, $todo ? PHP_INT_MAX : 120)) . '</details>';
        }
        $sueltas = array_filter($this->d->tandas(100), static fn(array $x): bool => empty($x['flujo']));
        if ($sueltas) {
            $cuerpo .= '<details class="desplegable"><summary>Envíos sueltos, sin flujo (' . count($sueltas) . ')</summary>' . $this->tablaTandas($sueltas) . '</details>';
        }
        $cuerpo .= '<div class="cabecera"><h2>Ritmo de envío</h2></div>' . $this->estadoCalentamiento();
        return self::r('Envíos', $cuerpo);
    }

    /** Tabla de la agenda, con una fila de título por día. */
    private function agenda(array $filas): string
    {
        $h = '';
        $dia = '';
        foreach ($filas as $x) {
            $d = self::localYmd($x['fecha']);
            if ($d !== $dia) {
                $dia = $d;
                $h .= '<tr class="dia-fila"><th colspan="5" scope="rowgroup">' . ucfirst(ProspeccionEnvio::fechaLarga(new DateTimeImmutable($x['fecha'], new DateTimeZone('UTC')))) . ($d === $this->hoy ? ' · hoy' : '') . '</th></tr>';
            }
            $c = $x['c'];
            $fid = (int) $x['flujo']['id'];
            $n = $c['prevista'] ? $c['vivas'] : $c['enviado'] + $c['programado'] + $c['por_aprobar'];
            $h .= '<tr><td class="fecha"><span class="m">Hora: </span>' . ($c['prevista'] ? '<span class="prev">≈</span> ' : '') . self::e(substr(self::local($x['fecha']), -5)) . '</td>'
                . '<td><a href="?vista=flujo&amp;id=' . $fid . '#c' . $x['orden'] . '"><b>Email #' . $x['num'] . '</b></a> <span class="codigo chico">' . self::codigoFlujo($fid) . '</span>'
                . '<span class="sub">' . self::e(ProspeccionEnvio::renderizar((string) $x['paso']['asunto'], ['empresa' => 'tu empresa', 'contacto' => '', 'ciudad' => '', 'fecha_limite' => '…'])) . '</span></td>'
                . '<td><a href="?vista=tanda&amp;t=' . self::e($x['tanda']) . '">Grupo ' . $x['grupo'] . '</a></td>'
                . '<td class="num"><span class="m">Empresas: </span>' . ($c['prevista'] ? 'hasta ' : '') . number_format($n, 0, ',', '.') . '</td>'
                . '<td>' . $this->celda($c, $x['paso'], false) . '</td></tr>';
        }
        return '<div class="tabla agenda"><table><thead><tr><th scope="col">Hora</th><th scope="col">Correo</th><th scope="col">Grupo</th><th scope="col">Empresas</th><th scope="col">Estado</th></tr></thead><tbody>' . $h . '</tbody></table></div>';
    }

    private function colaManual(): string
    {
        $fin = (new DateTimeImmutable($this->hoy . ' 23:59:59', new DateTimeZone(self::ZONA)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $cola = $this->d->porEnviar($fin, 60);
        $h = '<div class="cabecera"><h2>Para enviar hoy</h2></div><p class="sub">El envío automático está apagado. Para cada correo: ábrelo, revisa que el remitente sea <b>info@tegia-legal.com</b>, envíalo y márcalo como enviado. '
            . 'El panel no deja marcar fuera del horario de la Ley 2300, por encima del cupo del día ni a quien ya recibió un comercial esta semana.</p>';
        if (!$cola) {
            return $h . '<p class="vacio">No hay correos aprobados para hoy.</p>';
        }
        $filas = '';
        foreach ($cola as $c) {
            $texto = $this->envio->texto($c);
            $filas .= '<tr><td class="fecha">' . self::local((string) $c['programado_en']) . '</td><td>' . self::e((string) ($c['empresa'] ?? '')) . '<span class="sub">' . self::e((string) $c['correo']) . '</span></td>'
                . '<td>' . self::e((string) $c['asunto']) . '</td><td class="botones">'
                . '<a href="' . self::e(ProspeccionEnvio::mailto($this->cfg, (string) $c['correo'], (string) $c['asunto'], $texto, (string) ($c['origen'] ?? 'camara'))) . '">Abrir correo</a> '
                . '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="comunicacion_enviada"><input type="hidden" name="id" value="' . (int) $c['id'] . '"><button type="submit" class="chico">Marcar enviado</button></form>'
                . '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="comunicacion_cancelar"><input type="hidden" name="id" value="' . (int) $c['id'] . '"><button type="submit" class="secundario">Cancelar</button></form>'
                . '</td></tr>';
        }
        return $h . '<div class="tabla"><table><thead><tr><th scope="col">Hora</th><th scope="col">Para</th><th scope="col">Asunto</th><th scope="col"></th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    private function tanda(string $t, array $u, string $ok): array
    {
        $items = preg_match('/^T[0-9]{8}-[a-f0-9]{6}$/', $t) === 1 ? $this->d->tandaDetalle($t) : [];
        if (!$items) {
            return self::r('No encontrada', '<p>Esa tanda no existe.</p>', 404);
        }
        $por = count(array_filter($items, static fn(array $c): bool => $c['estado'] === 'por_aprobar'));
        $vivas = count(array_filter($items, static fn(array $c): bool => in_array($c['estado'], ['por_aprobar', 'programado'], true)));
        $avisos = ['creada' => 'Empresas inscritas. Revisa el texto y la lista: no sale nada hasta que la administradora lo apruebe.', 'aprobada' => 'Envío aprobado: cada empresa seguirá el flujo mientras no responda.'];
        $cuerpo = '<p><a href="?vista=tandas" class="volver">← Envíos</a></p>' . ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '');
        $muestra = $items[0];
        $texto = $this->envio->texto($muestra);
        $cuerpo .= '<div class="ficha"><div><p class="sub">Así llega el primero (' . self::e((string) $muestra['correo']) . ')</p>'
            . '<dl><dt>De</dt><dd>' . self::e((string) ($this->cfg['prospeccion_nombre'] ?? 'María Camila Ramírez')) . ' &lt;' . self::e((string) ($this->cfg['prospeccion_remitente'] ?? 'info@tegia-legal.com')) . '&gt;</dd>'
            . '<dt>Responder a</dt><dd>' . self::e((string) ($this->cfg['prospeccion_responder_a'] ?? 'info@tegialegal.com')) . '</dd>'
            . ($muestra['flujo'] ? '<dt>Flujo</dt><dd><a href="?vista=flujo&amp;id=' . (int) $muestra['flujo_id'] . '">' . self::e((string) $muestra['flujo']) . '</a></dd>' : '')
            . '<dt>Asunto</dt><dd>' . self::e((string) $muestra['asunto']) . '</dd></dl>'
            . '<div class="relato correo">' . nl2br(self::e(ProspeccionEnvio::textoPlano($texto) . ProspeccionEnvio::pieTexto($this->cfg, (string) ($muestra['origen'] ?? 'camara')))) . '</div></div><div class="columna">';
        if ($por > 0 && $muestra['flujo']) {
            $cuerpo .= '<p class="alerta">' . $por . ' correos esperan aprobación. Se aprueban en la página del flujo, en el <b>email #1</b>, donde ves el texto, la base y las fechas.</p>'
                . '<p><a class="boton" href="?vista=flujo&amp;id=' . (int) $muestra['flujo_id'] . '#c1">Ir a aprobar el email #1</a></p>';
        } elseif ($por > 0) {
            $cuerpo .= Permisos::puedeAprobar($u)
                ? '<form method="post" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="tanda_aprobar"><input type="hidden" name="tanda" value="' . self::e($t) . '">'
                    . '<p class="sin-margen"><b>' . $por . '</b> correos esperan tu aprobación.</p>'
                    . '<label class="check"><input type="checkbox" name="confirmo" value="1" required> Revisé el texto y la lista, y apruebo que se envíen 1 a 1 en las horas indicadas'
                    . ($muestra['flujo'] ? ' y que cada empresa siga el flujo «' . self::e((string) $muestra['flujo']) . '» mientras no responda' : '') . '.</label>'
                    . '<button type="submit">Aprobar envío</button>'
                    . ($this->envio->automatico() ? '' : '<p class="sub">El envío automático está apagado: al aprobar, los correos aparecen en "Para enviar hoy" el día que les toca.</p>') . '</form>'
                : '<p class="alerta">Este envío espera la aprobación de la administradora.</p>';
        }
        if ($vivas > 0) {
            $cuerpo .= '<form method="post" class="anular">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="tanda_cancelar"><input type="hidden" name="tanda" value="' . self::e($t) . '">'
                . '<button type="submit" class="secundario">Cancelar los ' . $vivas . ' que no han salido</button></form>';
        }
        $cuerpo .= '</div></div>';
        $filas = '';
        foreach ($items as $c) {
            $filas .= '<tr><td class="fecha">' . self::local((string) ($c['ocurrido_en'] ?? $c['programado_en'])) . '</td>'
                . '<td><a href="?vista=prospecto&amp;id=' . (int) $c['prospecto_id'] . '">' . self::e((string) ($c['empresa'] ?? '')) . '</a><span class="sub">' . self::e((string) $c['correo']) . '</span></td>'
                . '<td>' . self::e(self::saludoDe($this->envio->texto($c))) . '</td>'
                . '<td>' . self::estadoEnvio((string) $c['estado']) . '</td></tr>';
        }
        $cuerpo .= '<div class="cabecera"><h2>' . count($items) . ' correos · ' . self::e(self::nombreCorreo($items[0])) . '</h2></div>'
            . '<p class="sub">La columna Saludo muestra cómo empieza cada correo, con el representante legal registrado en la Cámara de Comercio. Si el dato no parece el nombre de una persona, el saludo va a «equipo». Si ves uno mal, cancélalo antes de aprobar o corrige el nombre en la ficha de la empresa.</p>'
            . '<div class="tabla"><table><thead><tr><th scope="col">Hora</th><th scope="col">Para</th><th scope="col">Saludo</th><th scope="col">Estado</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        return self::r('Envío del ' . self::fecha(self::localYmd((string) $items[0]['programado_en'])), $cuerpo);
    }

    private function calendario(string $mes): array
    {
        $z = new DateTimeZone(self::ZONA);
        $ini = DateTimeImmutable::createFromFormat('!Y-m', $mes, $z) ?: new DateTimeImmutable(substr($this->hoy, 0, 7) . '-01', $z);
        $ini = $ini->modify('first day of this month')->setTime(0, 0);
        $fin = $ini->modify('first day of next month');
        $utc = new DateTimeZone('UTC');
        $datos = $this->d->calendario($ini->setTimezone($utc)->format('Y-m-d H:i:s'), $fin->setTimezone($utc)->format('Y-m-d H:i:s'), $ini->format('Y-m-d'), $fin->modify('-1 day')->format('Y-m-d'));
        $dias = [];
        foreach ($datos['prospeccion'] as $x) {
            $k = self::localYmd((string) $x['instante']);
            $grupo = $x['estado'] === 'enviado' ? 'enviados' : ($x['estado'] === 'por_aprobar' ? 'por_aprobar' : ($x['estado'] === 'fallido' ? 'fallidos' : 'programados'));
            $dias[$k][$grupo] = ($dias[$k][$grupo] ?? 0) + 1;
        }
        foreach ($datos['secuencia'] as $x) {
            $k = self::localYmd((string) $x['instante']);
            $dias[$k]['secuencia'] = ($dias[$k]['secuencia'] ?? 0) + 1;
        }
        foreach ($datos['seguimientos'] as $x) {
            $dias[(string) $x['dia']]['seguimientos'] = (int) $x['n'];
        }
        $festivos = array_merge(Calendario::festivos((int) $ini->format('Y')), Calendario::festivos((int) $ini->format('Y') + 1));
        $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        $titulo = ucfirst($meses[(int) $ini->format('n') - 1]) . ' de ' . $ini->format('Y');
        $nav = '<div class="cabecera"><a href="?vista=calendario&amp;mes=' . $ini->modify('-1 month')->format('Y-m') . '">← Mes anterior</a><h2>' . $titulo . '</h2>'
            . '<a href="?vista=calendario&amp;mes=' . $ini->modify('+1 month')->format('Y-m') . '">Mes siguiente →</a></div>';
        $h = '<div class="calendario" role="table" aria-label="' . self::e($titulo) . '"><div class="cal-fila cal-cab" role="row">';
        foreach (['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'] as $n) {
            $h .= '<div role="columnheader">' . $n . '</div>';
        }
        $h .= '</div><div class="cal-fila" role="row">';
        $vacias = (int) $ini->format('N') - 1;
        $h .= str_repeat('<div class="cal-dia vacio-dia" role="cell"></div>', $vacias);
        $col = $vacias;
        for ($d = $ini; $d < $fin; $d = $d->modify('+1 day')) {
            if ($col === 7) {
                $h .= '</div><div class="cal-fila" role="row">';
                $col = 0;
            }
            $k = $d->format('Y-m-d');
            $x = $dias[$k] ?? [];
            $cerrado = $d->format('N') === '7' || in_array($k, $festivos, true);
            $h .= '<div class="cal-dia' . ($cerrado ? ' cerrado' : '') . ($k === $this->hoy ? ' hoy' : '') . '" role="cell"><b>' . (int) $d->format('j') . '</b>'
                . ($cerrado ? '<span class="cal-nota">' . ($d->format('N') === '7' ? 'Domingo' : 'Festivo') . ': sin envíos</span>' : '')
                . (!empty($x['enviados']) ? '<span class="cal-p">' . self::n($x['enviados'], 'enviado', 'enviados') . '</span>' : '')
                . (!empty($x['programados']) ? '<span class="cal-p prog">' . self::n($x['programados'], 'programado', 'programados') . '</span>' : '')
                . (!empty($x['por_aprobar']) ? '<span class="cal-p pend">' . $x['por_aprobar'] . ' por aprobar</span>' : '')
                . (!empty($x['fallidos']) ? '<span class="cal-p fallo">' . self::n($x['fallidos'], 'fallido', 'fallidos') . '</span>' : '')
                . (!empty($x['secuencia']) ? '<span class="cal-s">' . $x['secuencia'] . ' de la secuencia</span>' : '')
                . (!empty($x['seguimientos']) ? '<span class="cal-g">' . self::n($x['seguimientos'], 'seguimiento', 'seguimientos') . '</span>' : '')
                . '</div>';
            $col++;
        }
        $h .= str_repeat('<div class="cal-dia vacio-dia" role="cell"></div>', (7 - $col) % 7) . '</div></div>';
        $leyenda = '<p class="leyenda"><span class="cal-p">Prospección (info@tegia-legal.com)</span> <span class="cal-s">Secuencia del sitio (info@tegialegal.com)</span> <span class="cal-g">Seguimientos a interesados</span></p>'
            . '<p class="sub">Horario de la Ley 2300: lunes a viernes de 7 a. m. a 7 p. m. y sábados de 8 a. m. a 3 p. m.; domingos y festivos no se envía nada.</p>';
        return self::r('Calendario', $this->subnav('calendario') . $nav . $h . $leyenda);
    }

    private function flujos(array $u, string $ok): array
    {
        $cuerpo = $this->subnav('flujos') . ($ok === 'creado' ? '<p class="ok" role="status">Flujo creado. Agrégale los pasos.</p>' : '')
            . '<p class="lead">Un flujo es la serie de correos que recibe una empresa, con los días de espera entre uno y otro, y las tareas del equipo. '
            . 'Si la empresa responde, el flujo se detiene solo y la atiendes tú.</p>';
        $lista = $this->d->flujos();
        if (!$lista) {
            $cuerpo .= '<p class="vacio">Todavía no hay flujos.</p>';
        }
        $cuerpo .= '<div class="tarjetas">';
        foreach ($lista as $f) {
            $cuerpo .= '<a class="tarjeta" href="?vista=flujo&amp;id=' . (int) $f['id'] . '"><span class="tarjeta-cab"><b><span class="codigo">' . self::codigoFlujo((int) $f['id']) . '</span> ' . self::e((string) $f['nombre']) . '</b>' . self::estadoFlujo((string) $f['estado']) . '</span>'
                . ($f['descripcion'] ? '<span class="sub">' . self::e((string) $f['descripcion']) . '</span>' : '')
                . '<span class="datos"><span>' . self::n((int) $f['pasos'], 'correo', 'correos') . '</span><span>' . (int) $f['activas'] . ' en curso</span>'
                . '<span>' . (int) $f['respondieron'] . ' respondieron</span>' . ((int) $f['por_aprobar'] ? '<span class="pend">' . (int) $f['por_aprobar'] . ' por aprobar</span>' : '') . '</span></a>';
        }
        $cuerpo .= '</div><details class="desplegable"><summary>Crear un flujo</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="flujo_crear"><label for="fl-nombre">Nombre</label><input id="fl-nombre" name="nombre" maxlength="120" required placeholder="Ej.: Protección de datos para pymes">'
            . '<label for="fl-desc">Para qué es (opcional)</label><input id="fl-desc" name="descripcion" maxlength="500">'
            . '<button type="submit">Crear flujo</button></form></details>';
        return self::r('Flujos', $cuerpo);
    }

    /** Código corto y único de un flujo: FL-002. */
    public static function codigoFlujo(int $id): string
    {
        return 'FL-' . str_pad((string) $id, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Página de un flujo (CRM 2.0): todo en un solo lugar y en orden.
     * 1. A quién (la base) · 2. Los correos #1, #2… con su contenido, sus fechas y su botón de aprobar · 3. Calendario por grupo · 4. Programar el email #1.
     */
    private function flujo(int $id, array $u, string $ok, array $get = []): array
    {
        $f = $id ? $this->d->flujo($id) : null;
        if ($f === null) {
            return self::r('No encontrado', '<p>Ese flujo no existe.</p>', 404);
        }
        $pasos = array_values($this->d->pasos($id));
        $correos = [];   // orden del paso => número de email (#1, #2…)
        foreach ($pasos as $i => $p) {
            if ($p['tipo'] === 'correo') {
                $correos[$i + 1] = count($correos) + 1;
            }
        }
        ['grupos' => $grupos, 'celdas' => $celdas, 'rango' => $rango, 'proximo' => $proximo] = $this->calendarioFlujo($id, $pasos);
        $puede = Permisos::puedeAprobar($u);
        $codigo = self::codigoFlujo($id);

        $avisos = ['paso' => 'Correo guardado. Si ya estaba aprobado, vuelve a esperar aprobación (solo ese correo).', 'borrado' => 'Paso borrado. El flujo quedó en borrador.',
            'aprobado' => 'Flujo aprobado.', 'seguimiento' => 'Seguimiento guardado.', 'pausado' => 'Flujo en pausa: no sale ningún correo suyo hasta que lo reanudes.',
            'reanudado' => 'Flujo reanudado: los correos aprobados siguen saliendo.', '1' => 'Cambios guardados.'];
        foreach ($correos as $orden => $num) {
            $avisos['correo' . $orden] = 'Email #' . $num . ' aprobado.' . ($num === 1 ? ' Los grupos programados ya tienen su fecha de salida.' : '');
        }
        if ($ok === 'programado') {
            $avisos['programado'] = 'Quedaron programados ' . self::n((int) ($get['g'] ?? 0), 'grupo', 'grupos') . ' (' . number_format((int) ($get['e'] ?? 0), 0, ',', '.') . ' empresas) para el email #1, del '
                . self::fechaLocal((string) ($get['d1'] ?? $this->hoy)) . ' al ' . self::fechaLocal((string) ($get['d2'] ?? $this->hoy)) . '. Revisa el calendario y aprueba el email #1 para que empiecen a salir.';
        }
        $prox = '—';
        if ($proximo !== null) {
            $prox = self::local($proximo);
        }
        $enviados = array_sum(array_map(static fn(array $p): int => (int) $p['enviados'], $pasos));
        $cuerpo = '<p><a href="?vista=flujos" class="volver">← Flujos</a></p>' . ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '')
            . '<div class="flujo-cab">' . self::estadoFlujo((string) $f['estado'])
            . ($f['estado'] === 'pausado'
                ? ($puede ? '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="flujo_reanudar"><input type="hidden" name="id" value="' . $id . '"><button type="submit" class="chico">Reanudar</button></form>' : '')
                : '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="flujo_pausar"><input type="hidden" name="id" value="' . $id . '"><button type="submit" class="secundario chico">Pausar todo</button></form>')
            . '</div>'
            . ($f['descripcion'] ? '<p class="lead">' . self::e((string) $f['descripcion']) . '</p>' : '')
            . '<div class="cifras"><div><b>' . number_format((int) $f['inscritas'], 0, ',', '.') . '</b><span>Empresas programadas</span></div>'
            . '<div><b>' . number_format($enviados, 0, ',', '.') . '</b><span>Correos enviados</span></div>'
            . '<div' . ((int) $f['respondieron'] ? ' class="verde"' : '') . '><b>' . (int) $f['respondieron'] . '</b><span>Respondieron o se convirtieron</span></div>'
            . '<div><b class="mediano">' . $prox . '</b><span>Próximo envío</span></div></div>'
            . '<nav class="indice" aria-label="Secciones del flujo"><a href="#base">1. Base</a><a href="#correos">2. Correos y aprobación</a><a href="#calendario">3. Calendario</a><a href="#programar">4. Programar</a></nav>';

        // 1. Base de datos
        $disp = $this->d->disponiblesPorLote($id);
        $lotes = [];
        foreach ($this->d->lotes() as $l) {
            $lotes[(string) $l['lote']] = $l;
        }
        $bases = $this->d->basesDeFlujo($id);
        $cuerpo .= '<section id="base" class="bloque"><h2><span class="num-sec">1</span> Base de datos: a quién le escribimos</h2>';
        if (!$bases) {
            $cuerpo .= '<p class="vacio">Todavía no hay empresas programadas en este flujo. Elige la base en <a href="#programar">4. Programar</a>.</p>';
        } else {
            $cuerpo .= '<div class="bases">';
            foreach ($bases as $b) {
                $l = $lotes[(string) $b['lote']] ?? null;
                $nombre = $l ? self::nombreLote($l) : 'Empresas agregadas a mano';
                $cuerpo .= '<div class="base"><b>' . self::e($nombre) . '</b><span><b>' . number_format((int) $b['n'], 0, ',', '.') . '</b> programadas en este flujo'
                    . ($l ? ' · <b>' . number_format((int) ($disp[(string) $b['lote']] ?? 0), 0, ',', '.') . '</b> sin programar todavía' : '') . '</span>'
                    . ($b['lote'] ? '<a href="?vista=prospectos&amp;lote=' . rawurlencode((string) $b['lote']) . '">Ver las empresas de esta base</a>' : '') . '</div>';
            }
            $cuerpo .= '</div>';
        }
        $cuerpo .= '</section>';

        // 2. Correos
        $ejemplo = ['empresa' => 'Ejemplo S.A.S.', 'contacto' => 'Ana Pérez', 'ciudad' => 'Envigado',
            'fecha_limite' => ProspeccionEnvio::fechaLarga(ProspeccionEnvio::fechaLimite(ProspeccionEnvio::siguienteVentana($this->ahora), ProspeccionEnvio::siguienteVentana($this->ahora)))];
        $baseTexto = $bases ? implode(' y ', array_map(fn(array $b): string => '«' . (isset($lotes[(string) $b['lote']]) ? self::nombreLote($lotes[(string) $b['lote']]) : 'a mano') . '»', $bases)) : '';
        $cuerpo .= '<section id="correos" class="bloque"><h2><span class="num-sec">2</span> Los correos: revisa y aprueba cada uno</h2>'
            . '<p class="sub">Cada correo sale solo a las empresas que no han respondido. Ninguno sale sin su aprobación. Si editas un correo, solo ese vuelve a esperar aprobación. '
            . 'Puedes usar <code>{{contacto}}</code>, <code>{{empresa}}</code>, <code>{{ciudad}}</code> y <code>{{fecha_limite}}</code>; la firma y el pie se agregan solos. El ejemplo usa a «Ana Pérez» de «Ejemplo S.A.S.».</p><ol class="correos">';
        $anterior = 0;
        foreach ($pasos as $i => $p) {
            $orden = $i + 1;
            $pid = (int) $p['id'];
            if ($p['tipo'] !== 'correo') {
                $cuerpo .= '<li class="correo-card tarea"><div class="cc-cab"><span class="cc-num">✓</span><div><b>Tarea del equipo</b><span class="sub">' . self::n((int) $p['espera_dias'], 'día', 'días') . ' después del paso anterior</span></div></div>'
                    . '<p>' . self::e((string) $p['tarea']) . '</p><details class="mini"><summary>Editar</summary>' . $this->formPaso($id, $p, $i === 0) . $this->formBorrarPaso($id, $pid) . '</details></li>';
                continue;
            }
            $num = $correos[$orden];
            $faltan = ProspeccionEnvio::pendientes((string) $p['asunto'] . "\n" . (string) $p['cuerpo']);
            $aprobado = $p['aprobado_en'] !== null;
            $porAprobar = (int) $p['por_aprobar'];
            $cuando = $num === 1 ? 'Sale el día de cada grupo, de ' . ProspeccionEnvio::horario()
                : 'Sale ' . self::n((int) $p['espera_dias'], 'día', 'días') . ' después del email #' . $correos[$anterior] . ', a quien no haya respondido';
            $fechas = isset($rango[$orden]) ? (self::fechaCorta((string) $rango[$orden][0]) . ($rango[$orden][0] !== $rango[$orden][1] ? ' → ' . self::fechaCorta((string) $rango[$orden][1]) : '')) : 'Sin fechas: programa el email #1';
            if ($faltan) {
                $chip = '<span class="chip alerta">Falta completar: ' . self::e(implode(', ', $faltan)) . '</span>';
            } elseif ($aprobado) {
                $chip = '<span class="chip ok">✓ Aprobado' . ($p['aprobado_por_nombre'] ? ' por ' . self::e((string) $p['aprobado_por_nombre']) : '') . ' · ' . self::local((string) $p['aprobado_en']) . '</span>';
            } else {
                $chip = '<span class="chip pend">Por aprobar</span>';
            }
            $form = '';
            if (!$faltan && (!$aprobado || ($num === 1 && $porAprobar > 0))) {
                $texto = $num === 1
                    ? ($porAprobar > 0 ? 'Revisé el texto y la lista, y apruebo que el email #1 salga a las ' . number_format($porAprobar, 0, ',', '.') . ' empresas programadas' . ($baseTexto !== '' ? ' de la base ' . self::e($baseTexto) : '') . ', en las fechas del calendario.'
                        : 'Revisé el texto y apruebo el email #1.')
                    : 'Revisé el texto y apruebo que el email #' . $num . ' salga en las fechas del calendario a quien no haya respondido.';
                $form = $puede
                    ? '<form method="post" class="aprobar-correo">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="paso_aprobar"><input type="hidden" name="flujo" value="' . $id . '"><input type="hidden" name="id" value="' . $pid . '">'
                        . ($aprobado && $num === 1 ? '<p class="sin-margen"><b>' . number_format($porAprobar, 0, ',', '.') . ' empresas nuevas</b> esperan aprobación para recibir el email #1.</p>' : '')
                        . '<label class="check"><input type="checkbox" name="confirmo" value="1" required> ' . $texto . '</label><button type="submit">Aprobar email #' . $num . '</button></form>'
                    : '<p class="alerta">Lo aprueba la administradora o alguien con el permiso de aprobar.</p>';
            } elseif ($faltan) {
                $form = '<p class="alerta">Mientras falte completar, nadie recibe este correo: las empresas esperan en el anterior. Edítalo y luego apruébalo.</p>';
            }
            $cuerpo .= '<li class="correo-card' . ($aprobado && !$faltan ? ' aprobado' : '') . '" id="c' . $orden . '"><div class="cc-cab"><span class="cc-num">#' . $num . '</span><div><b>Email #' . $num . '</b><span class="sub">' . self::e($cuando) . '</span></div>' . $chip . '</div>'
                . '<p class="cc-asunto"><span class="m">Asunto: </span>' . self::e(ProspeccionEnvio::renderizar((string) $p['asunto'], $ejemplo)) . '</p>'
                . '<p class="cc-fechas"><span class="m">Fechas: </span>' . $fechas . ' · ' . self::n((int) $p['enviados'], 'enviado', 'enviados') . '</p>'
                . '<details class="mini"' . ($aprobado ? '' : ' open') . '><summary>Ver el correo completo</summary><div class="relato correo">'
                . nl2br(self::e(ProspeccionEnvio::textoPlano(ProspeccionEnvio::renderizar((string) $p['cuerpo'], $ejemplo)) . ProspeccionEnvio::pieTexto($this->cfg, 'camara'))) . '</div></details>'
                . $form
                . '<details class="mini"><summary>Editar este correo</summary>' . $this->formPaso($id, $p, $i === 0) . $this->formBorrarPaso($id, $pid) . '</details></li>';
            $anterior = $orden;
        }
        $cuerpo .= '</ol><details class="desplegable"><summary>Agregar un correo al final</summary>' . $this->formPaso($id, null, !$pasos) . '</details>'
            . '<details class="desplegable"><summary>Cambiar el nombre del flujo</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="flujo_guardar"><input type="hidden" name="id" value="' . $id . '">'
            . '<label for="fe-nombre">Nombre</label><input id="fe-nombre" name="nombre" maxlength="120" required value="' . self::e((string) $f['nombre']) . '">'
            . '<label for="fe-desc">Para qué es</label><input id="fe-desc" name="descripcion" maxlength="500" value="' . self::e((string) ($f['descripcion'] ?? '')) . '">'
            . '<button type="submit">Guardar</button></form></details></section>';

        // 3. Calendario por grupo
        $cuerpo .= '<section id="calendario" class="bloque"><h2><span class="num-sec">3</span> Calendario: qué sale y cuándo, por grupo</h2>'
            . '<p class="sub">Cada fila es un grupo de empresas que recibe el email #1 el mismo día. Los demás correos de ese grupo salen en las fechas de su fila, solo a quien no haya respondido. '
            . 'Las fechas con <span class="prev">≈</span> son previstas: se confirman cuando sale el correo anterior. Abre un grupo para ver sus empresas y el saludo de cada correo.</p>';
        if (!$grupos) {
            $cuerpo .= '<p class="vacio">Todavía no hay grupos. Prográmalos en <a href="#programar">4. Programar</a>.</p>';
        } else {
            $cab = '<th scope="col">Grupo</th>';
            foreach ($correos as $orden => $num) {
                $cab .= '<th scope="col">Email #' . $num . '</th>';
            }
            $filas = '';
            foreach ($grupos as $k => $g) {
                $t = (string) $g['tanda'];
                $filas .= '<tr><th scope="row"><a href="?vista=tanda&amp;t=' . self::e($t) . '">Grupo ' . ($k + 1) . '</a><span class="sub">' . number_format((int) $g['empresas'], 0, ',', '.') . ' empresas'
                    . ((int) $g['respondieron'] ? ' · ' . (int) $g['respondieron'] . ' respondieron' : '') . ((int) $g['interesados'] ? ' · ' . self::n((int) $g['interesados'], 'interesada', 'interesadas') : '') . '</span></th>';
                foreach ($correos as $orden => $num) {
                    $filas .= '<td><span class="m">Email #' . $num . ': </span>' . $this->celda($celdas[$t][$orden] ?? null, $pasos[$orden - 1]) . '</td>';
                }
                $filas .= '</tr>';
            }
            $cuerpo .= '<div class="tabla matriz"><table><thead><tr>' . $cab . '</tr></thead><tbody>' . $filas . '</tbody></table></div>'
                . '<p class="leyenda"><span class="chip ok">✓ Enviado</span> <span class="chip prog">Programado</span> <span class="chip pend">Falta aprobar</span> <span class="chip alerta">Falta completar</span> <span class="chip gris">Previsto</span></p>';
        }
        $cuerpo .= '</section>';

        // 4. Programar el email #1
        $cuerpo .= '<section id="programar" class="bloque"><h2><span class="num-sec">4</span> Programar el email #1</h2>' . $this->formProgramar($f, $lotes, $disp) . '</section>';
        $cuerpo .= '<details class="desplegable"><summary>Interesados de este flujo (seguimiento uno a uno)</summary>' . $this->interesadosFlujo($id) . '</details>';
        $filas = '';
        foreach ($this->d->inscripciones($id, 200) as $i) {
            $estado = '<span class="estado ' . ['por_aprobar' => 'e-nueva', 'activa' => 'k-en_curso', 'terminada' => 'e-cliente', 'detenida' => 'e-descartada'][$i['estado']] . '">' . self::e(ProspeccionDatos::ESTADOS_INSCRIPCION[$i['estado']] ?? (string) $i['estado']) . '</span>';
            $num = $correos[(int) $i['paso_orden']] ?? null;
            $detalle = in_array($i['estado'], ['terminada', 'detenida'], true) ? self::e(ProspeccionDatos::MOTIVOS[$i['motivo_fin']] ?? (string) $i['motivo_fin'])
                : ($num ? 'Va en el email #' . $num : 'Paso ' . (int) $i['paso_orden']) . ($i['proximo_en'] ? ' · sigue el ' . self::local((string) $i['proximo_en']) : '');
            $filas .= '<tr><td><a href="?vista=prospecto&amp;id=' . (int) $i['prospecto_id'] . '">' . self::e((string) $i['empresa']) . '</a><span class="sub">' . self::e((string) $i['correo']) . '</span></td>'
                . '<td>' . $estado . '</td><td>' . $detalle . '</td><td class="fecha">' . self::local((string) $i['actualizado_en']) . '</td></tr>';
        }
        $cuerpo .= '<details class="desplegable"><summary>Empresas en este flujo (las últimas 200)</summary>' . ($filas === '' ? '<p class="vacio">Todavía no hay empresas.</p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Empresa</th><th scope="col">Estado</th><th scope="col">Dónde va</th><th scope="col">Último cambio</th></tr></thead><tbody>' . $filas . '</tbody></table></div>') . '</details>';
        return self::r($codigo . ' · ' . (string) $f['nombre'], $cuerpo);
    }

    /**
     * Calendario de un flujo: por grupo (tanda) y por paso, la fecha real (enviado, programado, por aprobar) o, si todavía no existe, la prevista.
     * @return array{grupos:list<array<string,mixed>>,celdas:array<string,array<int,array<string,mixed>>>,rango:array<int,array{0:string,1:string}>,proximo:?string}
     */
    private function calendarioFlujo(int $id, array $pasos): array
    {
        $grupos = $this->d->tandasDeFlujo($id);
        usort($grupos, static fn(array $a, array $b): int => strcmp((string) $a['inicio'], (string) $b['inicio']));
        $matriz = [];
        foreach ($this->d->matrizFlujo($id) as $m) {
            $matriz[(string) $m['tanda']][(int) $m['paso_id']][(string) $m['estado']] = $m;
        }
        // Un grupo que se canceló entero antes de salir no aporta nada al calendario.
        $grupos = array_values(array_filter($grupos, static function (array $g) use ($matriz): bool {
            foreach ($matriz[(string) $g['tanda']] ?? [] as $porEstado) {
                if (isset($porEstado['enviado'])) {
                    return true;
                }
            }
            return (int) $g['activas'] + (int) $g['por_aprobar'] > 0;
        }));
        $celdas = [];
        $rango = [];
        $proximo = null;
        $sim = $this->simularFlujo($grupos, $matriz, $pasos);
        foreach ($grupos as $g) {
            $t = (string) $g['tanda'];
            $vivas = (int) $g['activas'] + (int) $g['por_aprobar'];
            $prev = $g['inicio'] ? Flujos::fechasPrevistas(new DateTimeImmutable((string) $g['inicio'], new DateTimeZone('UTC')), $pasos) : [];
            $base = null;
            foreach ($pasos as $i => $p) {
                $orden = $i + 1;
                $x = $matriz[$t][(int) $p['id']] ?? [];
                $c = ['enviado' => (int) ($x['enviado']['n'] ?? 0), 'programado' => (int) ($x['programado']['n'] ?? 0), 'por_aprobar' => (int) ($x['por_aprobar']['n'] ?? 0),
                    'cancelado' => (int) ($x['cancelado']['n'] ?? 0) + (int) ($x['fallido']['n'] ?? 0), 'fecha' => null, 'hasta' => null, 'prevista' => false, 'vivas' => $vivas];
                foreach (['enviado', 'programado', 'por_aprobar'] as $e) {
                    if (isset($x[$e]) && ($c['fecha'] === null || (string) $x[$e]['desde'] < $c['fecha'])) {
                        $c['fecha'] = (string) $x[$e]['desde'];
                    }
                }
                $s = $sim[$t][$orden] ?? null;
                if ($s !== null && $c['enviado'] === 0 && $c['programado'] + $c['por_aprobar'] > 0 && $s[0] > self::localYmd((string) $c['fecha'])) {
                    // Programado, pero la cola no alcanza ese día: sale cuando le toque.
                    $c['fecha'] = $this->inicioVentana($s[0]);
                    $c['hasta'] = $s[1];
                } elseif ($c['fecha'] === null && $vivas > 0 && $s !== null) {
                    // Prevista según la cola de envíos (cupo diario, el #1 primero, 7 días entre correos).
                    $c['fecha'] = $this->inicioVentana($s[0]);
                    $c['hasta'] = $s[1];
                    $c['prevista'] = true;
                } elseif ($c['fecha'] === null && $vivas > 0 && isset($prev[$orden])) {
                    // Prevista: desde la fecha real del paso anterior, si ya existe; si no, desde el inicio del grupo.
                    $c['fecha'] = ($base !== null ? Flujos::horaDeEnvio($base->modify('+' . max(0, (int) $p['espera_dias']) . ' days')) : $prev[$orden])->format('Y-m-d H:i:s');
                    $c['prevista'] = true;
                }
                if ($c['fecha'] !== null) {
                    $base = new DateTimeImmutable($c['fecha'], new DateTimeZone('UTC'));
                    $rango[$orden][0] = min($rango[$orden][0] ?? $c['fecha'], $c['fecha']);
                    $rango[$orden][1] = max($rango[$orden][1] ?? $c['fecha'], $c['fecha']);
                    if (($c['programado'] + $c['por_aprobar'] > 0 || $c['prevista']) && $c['fecha'] >= $this->f() && ($proximo === null || $c['fecha'] < $proximo)) {
                        $proximo = $c['fecha'];
                    }
                }
                $celdas[$t][$orden] = $c;
            }
        }
        return ['grupos' => $grupos, 'celdas' => $celdas, 'rango' => $rango, 'proximo' => $proximo];
    }

    /**
     * Fechas que salen de la cola de envíos para cada grupo y correo que falta.
     * @return array<string,array<int,array{0:string,1:string}>>
     */
    private function simularFlujo(array $grupos, array $matriz, array $pasos): array
    {
        $items = [];
        foreach ($grupos as $g) {
            $t = (string) $g['tanda'];
            $vivas = (int) $g['activas'] + (int) $g['por_aprobar'];
            if ($vivas === 0) {
                continue;
            }
            $libres = $vivas;
            foreach ($pasos as $i => $p) {
                $x = $matriz[$t][(int) $p['id']] ?? [];
                foreach (['programado', 'por_aprobar'] as $e) {
                    if (isset($x[$e]) && $libres > 0) {
                        $n = min($libres, (int) $x[$e]['n']);
                        $libres -= $n;
                        $items[] = ['g' => $t, 'orden' => $i + 1, 'n' => $n, 'dia' => self::localYmd((string) $x[$e]['desde'])];
                    }
                }
            }
            // Las que ya recibieron un correo y esperan el siguiente.
            foreach ($pasos as $i => $p) {
                $sig = $pasos[$i + 1] ?? null;
                $x = $matriz[$t][(int) $p['id']]['enviado'] ?? null;
                if ($sig === null || $x === null || $libres <= 0) {
                    continue;
                }
                $y = $matriz[$t][(int) $sig['id']] ?? [];
                $tocadas = array_sum(array_map(static fn(array $v): int => (int) $v['n'], $y));
                $n = min($libres, (int) $x['n'] - $tocadas);
                if ($n > 0) {
                    $libres -= $n;
                    $dia = Flujos::horaDeEnvio((new DateTimeImmutable((string) $x['hasta'], new DateTimeZone('UTC')))->modify('+' . max(0, (int) $sig['espera_dias']) . ' days'));
                    $items[] = ['g' => $t, 'orden' => $i + 2, 'n' => $n, 'dia' => self::localYmd($dia->format('Y-m-d H:i:s'))];
                }
            }
        }
        if ($items === []) {
            return [];
        }
        $hoy = $this->ahora->setTimezone(new DateTimeZone(self::ZONA));
        [, $cierra] = ProspeccionEnvio::ventanaDe($hoy);
        $k = ProspeccionEnvio::cupo($this->d, $this->ahora);
        $inicio = $this->d->inicioCalentamiento();
        $cupoDe = static function (string $ymd) use ($hoy, $cierra, $k, $inicio): int {
            if ($ymd === $hoy->format('Y-m-d')) {
                return $hoy >= $cierra ? 0 : max(0, $k['cupo'] - $k['enviados_hoy']);
            }
            $dia = ProspeccionEnvio::diaCalentamiento($inicio, new DateTimeImmutable($ymd . ' 12:00', new DateTimeZone(self::ZONA)));
            return ProspeccionEnvio::CUPOS[min($dia, count(ProspeccionEnvio::CUPOS)) - 1];
        };
        return Flujos::simular($items, $pasos, $hoy->format('Y-m-d'), $cupoDe);
    }

    /** Apertura de la ventana de envío de ese día (Y-m-d, hora de Colombia), en UTC. */
    private function inicioVentana(string $ymd): string
    {
        [$abre] = ProspeccionEnvio::ventanaDe(new DateTimeImmutable($ymd . ' 12:00', new DateTimeZone(self::ZONA)));
        return $abre->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Una celda del calendario: fecha y estado de un correo para un grupo. */
    private function celda(?array $c, array $paso, bool $conFecha = true): string
    {
        if ($c === null || $c['fecha'] === null) {
            return '<span class="sub">—</span>';
        }
        $texto = $c['hasta'] ?? null
            ? self::fechaDia(self::localYmd((string) $c['fecha'])) . ($c['hasta'] !== self::localYmd((string) $c['fecha']) ? ' – ' . self::fechaDia((string) $c['hasta']) : '')
            : self::fechaCorta((string) $c['fecha']);
        $fecha = $conFecha ? '<span class="cel-fecha">' . ($c['prevista'] ? '<span class="prev">≈</span> ' : '') . $texto . '</span>' : '';
        if ($c['prevista']) {
            if (ProspeccionEnvio::pendientes((string) $paso['asunto'] . "\n" . (string) $paso['cuerpo'])) {
                return $fecha . '<span class="chip alerta">Falta completar</span>';
            }
            return $fecha . ($paso['aprobado_en'] === null ? '<span class="chip pend">Falta aprobar</span>' : '<span class="chip gris">Previsto</span>');
        }
        $h = $fecha;
        if ($c['enviado'] > 0) {
            $h .= '<span class="chip ok">✓ ' . $c['enviado'] . ' enviados</span>';
        }
        if ($c['programado'] > 0) {
            $h .= '<span class="chip ' . ($paso['aprobado_en'] === null ? 'pend">Falta aprobar' : 'prog">' . $c['programado'] . ' programados') . '</span>';
        }
        if ($c['por_aprobar'] > 0) {
            $h .= '<span class="chip pend">' . $c['por_aprobar'] . ' por aprobar</span>';
        }
        if ($c['enviado'] + $c['programado'] + $c['por_aprobar'] === 0 && $c['cancelado'] > 0) {
            $h .= '<span class="chip gris">Cancelado</span>';
        }
        return $h;
    }

    /** "mar 22 dic, 9:00" (hora de Colombia) */
    /** "mié 20 ene" (Y-m-d, hora de Colombia). */
    private static function fechaDia(string $ymd): string
    {
        $d = new DateTimeImmutable($ymd);
        $dias = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return $dias[(int) $d->format('N') - 1] . ' ' . (int) $d->format('j') . ' ' . $meses[(int) $d->format('n') - 1];
    }

    private static function fechaCorta(string $utc): string
    {
        $d = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONA));
        $dias = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        return $dias[(int) $d->format('N') - 1] . ' ' . (int) $d->format('j') . ' ' . $meses[(int) $d->format('n') - 1] . ', ' . $d->format('G:i');
    }

    private function formBorrarPaso(int $fid, int $pid): string
    {
        return '<form method="post" class="anular">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="paso_borrar"><input type="hidden" name="flujo" value="' . $fid . '"><input type="hidden" name="id" value="' . $pid . '">'
            . '<button type="submit" class="secundario">Borrar este paso</button></form>';
    }

    /** Formulario para programar el email #1: base, desde qué día y cuántas (toda la base con el plan de calentamiento, o un solo grupo). */
    private function formProgramar(array $f, array $lotes, array $disp): string
    {
        $fid = (int) $f['id'];
        if ($f['estado'] === 'pausado') {
            return '<p class="alerta">El flujo está en pausa. Reanúdalo para programar.</p>';
        }
        $k = ProspeccionEnvio::cupo($this->d, $this->ahora);
        $dia = ProspeccionEnvio::siguienteVentana($this->ahora->modify('+15 minutes'));   // hoy, si todavía queda horario; si no, el siguiente día hábil
        $hay = $this->d->contarInscribibles($fid);
        $opc = '<option value="*"' . ($hay ? '' : ' disabled') . '>Todas las bases · ' . number_format($hay, 0, ',', '.') . ' sin programar</option>';
        foreach ($lotes as $lote => $l) {
            $n = (int) ($disp[$lote] ?? 0);
            $opc .= '<option value="' . self::e((string) $lote) . '"' . ($n ? '' : ' disabled') . '>' . self::e(self::nombreLote($l)) . ' · ' . number_format($n, 0, ',', '.') . ' sin programar</option>';
        }
        return '<form method="post" class="tarjeta-form ancho programar">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="flujo_inscribir"><input type="hidden" name="flujo" value="' . $fid . '">'
            . '<p class="sub">Elige la base y desde qué día. El sistema arma los grupos (uno por día hábil) y calcula la fecha de cada correo. Nada sale hasta que apruebes el email #1. '
            . self::n($hay, 'empresa disponible', 'empresas disponibles') . ' en total (sin contactar o sin respuesta, que no estén en otro flujo).</p>'
            . '<label for="pg-lote">Base</label><select id="pg-lote" name="lote" required><option value="" disabled selected>Elige una base…</option>' . $opc . '</select>'
            . '<label for="in-fecha' . $fid . '">Primer día</label><input id="in-fecha' . $fid . '" name="fecha" type="date" min="' . $this->hoy . '" value="' . self::localYmd($dia->format('Y-m-d H:i:s')) . '" required>'
            . '<fieldset class="opciones"><legend>¿A cuántas?</legend>'
            . '<label class="check"><input type="radio" name="repetir" value="toda" checked> <span><b>A toda la base</b>, con el plan de calentamiento: 20, 30, 50… hasta 900 correos al día. El email #1 va primero; los seguimientos usan el cupo que sobra. '
            . 'El sistema reparte las empresas en grupos diarios hasta terminar la base.</span></label>'
            . '<label class="check"><input type="radio" name="repetir" value="1"> <span><b>Un solo grupo</b>, ese día, de <input name="cantidad" type="number" min="1" max="' . max(1, max(ProspeccionEnvio::CUPOS)) . '" value="' . max(1, (int) $k['cupo']) . '" class="corto" aria-label="Cuántas empresas"> empresas (como máximo, el cupo del día).</span></label>'
            . '</fieldset>'
            . '<p class="sub">Horario: lunes a viernes de ' . ProspeccionEnvio::horario() . ', sin festivos. Cupo de hoy: ' . (int) $k['cupo'] . ' correos.</p>'
            . '<button type="submit"' . ($hay ? '' : ' disabled') . '>Programar el email #1 (queda por aprobar)</button></form>';
    }


    /** Interesados del flujo: quien respondió sale del flujo automático y se atiende uno a uno, con etapa y fecha de seguimiento. */
    private function interesadosFlujo(int $fid): string
    {
        $lista = $this->d->interesadosDeFlujo($fid);
        $cab = '<div class="cabecera"><h2>Interesados: seguimiento</h2><a href="?vista=aprobaciones&amp;flujo=' . $fid . '">Pedir a la IA un correo de seguimiento</a></div>'
            . '<p class="sub">Cuando una empresa responde, sale sola del flujo automático para que la atiendas tú, uno a uno. Aquí ves a todas las que respondieron a este flujo: '
            . 'ajusta su etapa y la fecha del próximo seguimiento (ese día aparece en «Para atender hoy»). Para registrar lo que dijo, entra a su ficha.</p>';
        if (!$lista) {
            return $cab . '<p class="vacio">Nadie ha respondido todavía a este flujo.</p>';
        }
        $etapas = ['respondio', 'interesado', 'reunion', 'cliente', 'no_interesado'];
        $filas = '';
        foreach ($lista as $p) {
            $pid = (int) $p['id'];
            $opc = '';
            foreach ($etapas as $e) {
                $opc .= '<option value="' . $e . '"' . ($p['estado'] === $e ? ' selected' : '') . '>' . self::e(ProspeccionDatos::ESTADOS[$e]) . '</option>';
            }
            $vencido = $p['proximo_seguimiento'] && (string) $p['proximo_seguimiento'] <= $this->hoy;
            $filas .= '<tr' . ($vencido ? ' class="vencido"' : '') . '><td><a href="?vista=prospecto&amp;id=' . $pid . '">' . self::e((string) $p['empresa']) . '</a><span class="sub">' . self::e((string) $p['correo']) . '</span></td>'
                . '<td class="fecha">' . ($p['ultimo_contacto'] ? self::local((string) $p['ultimo_contacto']) : '—') . '</td>'
                . '<td><form method="post" class="botones acciones">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="prospecto_estado"><input type="hidden" name="id" value="' . $pid . '">'
                . '<input type="hidden" name="volver" value="flujo:' . $fid . '"><label class="oculto" for="ie-' . $pid . '">Etapa</label><select id="ie-' . $pid . '" name="estado" class="auto">' . $opc . '</select>'
                . '<label class="oculto" for="is-' . $pid . '">Próximo seguimiento</label><input id="is-' . $pid . '" name="seguimiento" type="date" value="' . self::e((string) ($p['proximo_seguimiento'] ?? '')) . '">'
                . '<button type="submit" class="chico">Guardar</button></form></td></tr>';
        }
        return $cab . '<div class="tabla"><table><thead><tr><th scope="col">Empresa</th><th scope="col">Último contacto</th><th scope="col">Etapa y próximo seguimiento</th></tr></thead><tbody>'
            . $filas . '</tbody></table></div>';
    }

    private function formPaso(int $flujo, ?array $p, bool $primero): string
    {
        $x = $p ? 'p' . (int) $p['id'] : 'pn';
        $correo = ($p['tipo'] ?? 'correo') === 'correo';
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="paso_guardar"><input type="hidden" name="flujo" value="' . $flujo . '">'
            . ($p ? '<input type="hidden" name="id" value="' . (int) $p['id'] . '">' : '')
            . '<div class="fila"><div><label for="' . $x . '-tipo">Tipo</label><select id="' . $x . '-tipo" name="tipo"><option value="correo"' . ($correo ? ' selected' : '') . '>Correo a la empresa</option>'
            . '<option value="tarea"' . ($correo ? '' : ' selected') . '>Tarea para el equipo</option></select></div>'
            . '<div><label for="' . $x . '-espera">' . ($primero ? 'Días de espera (el primero sale al empezar)' : 'Días después del paso anterior') . '</label><input id="' . $x . '-espera" name="espera_dias" type="number" min="0" max="90" value="'
            . (int) ($p['espera_dias'] ?? ($primero ? 0 : 7)) . '"></div></div>'
            . '<label for="' . $x . '-asunto">Asunto (si es correo)</label><input id="' . $x . '-asunto" name="asunto" maxlength="200" value="' . self::e((string) ($p['asunto'] ?? '')) . '">'
            . '<label for="' . $x . '-cuerpo">Texto del correo</label><textarea id="' . $x . '-cuerpo" name="cuerpo" rows="10" maxlength="5000">' . self::e((string) ($p['cuerpo'] ?? '')) . '</textarea>'
            . '<label for="' . $x . '-tarea">Qué debe hacer el equipo (si es tarea)</label><input id="' . $x . '-tarea" name="tarea" maxlength="200" value="' . self::e((string) ($p['tarea'] ?? '')) . '" placeholder="Ej.: Revisar si respondió y cerrar">'
            . '<p class="sub">En el texto puedes usar {{contacto}}, {{empresa}} y {{ciudad}}. Un párrafo <code>[[Texto del botón|https://wa.me/57...]]</code> se vuelve un botón; '
            . '<code>[[Vista previa: …]]</code> es la línea que se ve junto al asunto en la bandeja. La firma y el pie se agregan solos.</p>'
            . '<p class="sub">Una tarea pone a la empresa en "Para atender hoy". Solo correo: no se programan llamadas ni WhatsApp a quien no ha escrito (política de datos). Al guardar, el flujo vuelve a borrador.</p>'
            . '<button type="submit">' . ($p ? 'Guardar paso' : 'Agregar paso') . '</button></form>';
    }

    private function formInscribir(array $f, ?array $prospecto = null): string
    {
        $k = ProspeccionEnvio::cupo($this->d, $this->ahora);
        $manana = ProspeccionEnvio::siguienteVentana($this->ahora->modify('+15 minutes'));   // hoy, si todavía queda horario; si no, el siguiente día hábil
        $fecha = '<label for="in-fecha' . (int) $f['id'] . '">Día del primer correo</label><input id="in-fecha' . (int) $f['id'] . '" name="fecha" type="date" min="' . $this->hoy . '" value="' . self::localYmd($manana->format('Y-m-d H:i:s')) . '" required>';
        if ($prospecto !== null) {
            return $fecha . '<input type="hidden" name="prospecto" value="' . (int) $prospecto['id'] . '"><input type="hidden" name="cantidad" value="1">';
        }
        $lotes = '<option value="">Todas las bases</option>';
        foreach ($this->d->lotes() as $l) {
            $lotes .= '<option value="' . self::e((string) $l['lote']) . '">' . self::e(self::nombreLote($l)) . '</option>';
        }
        $disponibles = $this->d->contarInscribibles((int) $f['id']);
        return '<form method="post" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="flujo_inscribir"><input type="hidden" name="flujo" value="' . (int) $f['id'] . '">'
            . '<h3 class="sin-margen">Programar un envío</h3><p class="sub">Elige cuántas empresas y qué día les llega el primer correo; los siguientes pasos salen solos según las esperas del flujo. '
            . self::n($disponibles, 'empresa disponible', 'empresas disponibles') . ' (sin contactar o sin respuesta, que no estén en otro flujo).</p>'
            . '<label for="in-lote">Base</label><select id="in-lote" name="lote">' . $lotes . '</select>'
            . '<label for="in-n">Cuántas empresas por envío</label><input id="in-n" name="cantidad" type="number" min="1" max="' . max(1, (int) $k['cupo']) . '" value="' . max(1, min($disponibles, (int) $k['cupo'])) . '" required>' . $fecha
            . '<label for="in-rep">Repetir</label><select id="in-rep" name="repetir"><option value="1">Solo ese día</option>'
            . '<option value="calentamiento">Calentamiento: ' . count(ProspeccionEnvio::CUPOS) . ' días hábiles seguidos, con el cupo de cada día</option>'
            . '<option value="2">Cada semana, 2 semanas</option><option value="3">Cada semana, 3 semanas</option><option value="4">Cada semana, 4 semanas</option>'
            . '<option value="6">Cada semana, 6 semanas</option><option value="8">Cada semana, 8 semanas</option></select>'
            . '<p class="sub">Hoy el cupo es de ' . (int) $k['cupo'] . ' correos al día (calentamiento). Los correos se reparten de ' . ProspeccionEnvio::horario() . ', de lunes a viernes. '
            . 'Con "Calentamiento" se programa un envío por día hábil con la cantidad del plan (20, 30, 50… hasta 900); la cantidad de arriba no aplica. Cada envío queda por aprobar.</p>'
            . '<button type="submit"' . ($disponibles ? '' : ' disabled') . '>Programar (queda por aprobar)</button></form>';
    }

    private function bases(string $q): array
    {
        $q = mb_substr($q, 0, 80);
        $c = $this->d->conteos();
        $camara = array_sum(array_intersect_key($c, ProspeccionDatos::ESTADOS));
        $cuerpo = $this->subnav('bases') . '<div class="cifras"><div><b>' . $camara . '</b><span>Empresas en el CRM</span></div>';
        $subs = $this->d->suscriptores($q);
        $cuerpo .= '<div><b>' . count($subs) . '</b><span>Suscriptores del sitio' . ($q !== '' ? ' (filtrados)' : '') . '</span></div></div>'
            . '<form method="get" class="buscar"><input type="hidden" name="vista" value="historial"><label for="hc" class="oculto">Correo</label>'
            . '<input id="hc" name="correo" type="search" placeholder="Escribe un correo para ver todo lo que ha recibido"><button type="submit">Ver historial</button></form>'
            . '<div class="cabecera"><h2>Bases importadas</h2><a href="?vista=importar">Importar una base</a></div>';
        $lotes = '';
        foreach ($this->d->lotes() as $l) {
            $lotes .= '<tr><td><a href="?vista=prospectos&amp;lote=' . rawurlencode((string) $l['lote']) . '">' . self::e(self::nombreLote($l)) . '</a></td><td class="fecha">' . self::local((string) $l['creado_en']) . '</td><td class="num">' . (int) $l['total'] . '</td></tr>';
        }
        $cuerpo .= $lotes === '' ? '<p class="vacio">Aún no se ha importado ninguna base. <a href="?vista=importar">Importar</a></p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Base</th><th scope="col">Importada</th><th scope="col">Correos</th></tr></thead><tbody>' . $lotes . '</tbody></table></div>';
        $filas = '';
        foreach ($subs as $x) {
            $estado = $x['suprimido_en'] ? 'Suprimido' : ($x['revocada_en'] && !$x['confirmada_en'] ? 'Se dio de baja' : ($x['revocada_en'] ? 'Se dio de baja' : ($x['confirmada_en'] ? 'Confirmado' : 'Sin confirmar')));
            $filas .= '<tr><td><a href="?vista=historial&amp;correo=' . rawurlencode((string) $x['correo']) . '">' . self::e((string) $x['correo']) . '</a><span class="sub">' . self::e((string) $x['nombre'])
                . ($x['canal'] === 'respuesta-prospeccion' ? ' · desde prospección' : '') . '</span></td>'
                . '<td>' . self::e($estado) . '</td><td class="num">' . (int) $x['secuencia'] . '</td><td class="num">' . (int) $x['prospeccion'] . '</td>'
                . '<td class="fecha">' . ($x['ultimo'] ? self::local((string) $x['ultimo']) : '—') . '</td></tr>';
        }
        $cuerpo .= '<div class="cabecera"><h2>Suscriptores del sitio</h2></div>'
            . '<form method="get" class="buscar"><input type="hidden" name="vista" value="bases"><label for="bq" class="oculto">Buscar</label><input id="bq" name="q" type="search" placeholder="Buscar suscriptor" value="' . self::e($q) . '"><button type="submit">Buscar</button></form>'
            . ($filas === '' ? '<p class="vacio">Todavía no hay suscriptores.</p>'
                : '<div class="tabla"><table><thead><tr><th scope="col">Correo</th><th scope="col">Estado</th><th scope="col">Correos de la secuencia</th><th scope="col">Correos de prospección</th><th scope="col">Último</th></tr></thead><tbody>' . $filas . '</tbody></table></div>');
        return self::r('Bases e historial', $cuerpo);
    }

    private function historial(string $correo): array
    {
        $form = '<form method="get" class="buscar"><input type="hidden" name="vista" value="historial"><label for="hc" class="oculto">Correo</label>'
            . '<input id="hc" name="correo" type="search" placeholder="correo@empresa.com" value="' . self::e($correo) . '"><button type="submit">Ver historial</button></form>';
        if ($correo === '' || filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
            return self::r('Historial por correo', $this->subnav('bases') . $form . ($correo !== '' ? '<p class="alerta">Escribe un correo válido.</p>' : ''));
        }
        ($this->registrar)('ver_historial', null);
        $p = $this->d->prospectoPorCorreo($correo);
        $com = $this->d->comunicaciones($correo, $p ? (int) $p['id'] : null);
        $sitio = $this->d->historialSitio($correo);
        $enviados = count(array_filter($com, static fn(array $c): bool => $c['direccion'] === 'enviado' && $c['estado'] === 'enviado'))
            + count(array_filter($sitio['envios'], static fn(array $e): bool => $e['estado'] === 'enviado'));
        $cuerpo = $this->subnav('bases') . $form . '<div class="cifras"><div><b>' . $enviados . '</b><span>Correos que ha recibido</span></div>'
            . '<div><b>' . count(array_filter($com, static fn(array $c): bool => $c['direccion'] === 'recibido')) . '</b><span>Respuestas registradas</span></div></div>';
        $cuerpo .= '<div class="cabecera"><h2>CRM (info@tegia-legal.com)</h2>' . ($p ? '<a href="?vista=prospecto&amp;id=' . (int) $p['id'] . '">' . self::e((string) $p['empresa']) . '</a>' : '') . '</div>'
            . ($p || $com ? $this->lineaTiempo($com, $p) : '<p class="vacio">Este correo no está en el CRM.</p>');
        $cuerpo .= '<div class="cabecera"><h2>Sitio web (info@tegialegal.com)</h2></div>';
        if ($sitio['contacto'] === null) {
            $cuerpo .= '<p class="vacio">Este correo no ha dejado datos en el sitio ni está suscrito.</p>';
        } else {
            $li = '';
            foreach ($sitio['autorizaciones'] as $a) {
                $li .= '<li>' . self::local((string) $a['otorgada_en']) . '<div class="texto">Autorización de ' . self::e(self::nombreAutorizacion((string) $a['tipo'])) . ' · ' . self::e(self::nombreCanal((string) $a['canal']))
                    . ($a['confirmada_en'] ? ' · confirmada el ' . self::local((string) $a['confirmada_en']) : ' · sin confirmar')
                    . ($a['revocada_en'] ? ' · revocada el ' . self::local((string) $a['revocada_en']) : '') . '</div></li>';
            }
            foreach ($sitio['envios'] as $e) {
                $li .= '<li>' . self::local((string) ($e['enviado_en'] ?? $e['programado_en'])) . '<div class="texto">Secuencia: ' . self::e(self::nombrePaso((string) $e['paso']))
                    . ' · ' . ($e['estado'] === 'enviado' ? 'enviado' : ($e['estado'] === 'pendiente' ? 'programado' : self::e((string) $e['estado']))) . ((int) $e['comercial'] ? ' · comercial' : '') . '</div></li>';
            }
            foreach ($sitio['eventos'] as $ev) {
                $li .= '<li>' . self::local((string) $ev['ocurrido_en']) . '<div class="texto">Evento de entrega: ' . self::e((string) $ev['evento']) . '</div></li>';
            }
            $sup = $sitio['contacto']['suprimido_en'] ? '<p class="alerta">Suprimido el ' . self::local((string) $sitio['contacto']['suprimido_en']) . ' (' . self::e((string) $sitio['contacto']['motivo_supresion']) . '): no se le envía nada.</p>' : '';
            $cuerpo .= $sup . ($li === '' ? '<p class="vacio">Sin movimientos.</p>' : '<ul class="linea-tiempo">' . $li . '</ul>');
        }
        return self::r('Historial de ' . $correo, $cuerpo);
    }

    private function importarVista(): array
    {
        $origenes = '';
        foreach (ProspeccionDatos::ORIGENES as $k => $n) {
            $origenes .= '<option value="' . $k . '">' . self::e($n) . '</option>';
        }
        $cuerpo = $this->subnav('bases')
            . '<p class="lead">Sube la base en formato CSV (en Excel: Archivo → Guardar como → CSV UTF-8). Se reconocen columnas como razón social, NIT, correo electrónico comercial, representante legal, teléfono, municipio y CIIU. '
            . 'Los correos repetidos no se duplican, y quien se dio de baja en el sitio queda como "No contactar".</p>'
            . '<p class="alerta">Importar no envía nada. Los correos solo salen cuando inscribes empresas en un flujo aprobado y la administradora aprueba el envío: 1 a 1, en el horario de la Ley 2300 y con el cupo del calentamiento.</p>'
            . '<form method="post" enctype="multipart/form-data" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="prospectos_importar">'
            . '<label for="im-archivo">Archivo CSV (máximo ' . number_format(self::MAX_FILAS, 0, ',', '.') . ' filas)</label><input id="im-archivo" name="archivo" type="file" accept=".csv,text/csv" required>'
            . '<div class="fila"><div><label for="im-origen">Origen del dato</label><select id="im-origen" name="origen">' . $origenes . '</select></div>'
            . '<div><label for="im-detalle">Detalle del origen</label><input id="im-detalle" name="detalle" maxlength="200" placeholder="Cámara de Comercio Aburrá Sur, archivo de noviembre 2026"></div></div>'
            . '<label class="check"><input type="checkbox" name="solo_sociedades" value="1" checked> Omitir personas naturales (si el archivo trae la organización jurídica)</label>'
            . '<button type="submit">Importar</button></form>';
        return self::r('Importar base', $cuerpo);
    }

    // =====================================================================
    // Acciones
    // =====================================================================

    /** @param array<string,array{contenido?:string}> $archivos archivos ya leídos por panel/index.php */
    public function accion(string $accion, array $post, array $u, string $csrf, array $archivos = []): ?array
    {
        $this->csrf = $csrf;
        $acciones = ['prospectos_importar', 'prospecto_crear', 'prospecto_guardar', 'prospecto_estado', 'prospecto_registro', 'prospecto_suscribir', 'prospecto_cliente',
            'prospecto_rebote', 'tanda_aprobar', 'tanda_cancelar', 'comunicacion_enviada', 'comunicacion_cancelar',
            'flujo_crear', 'flujo_guardar', 'paso_guardar', 'paso_borrar', 'flujo_aprobar', 'paso_aprobar', 'flujo_pausar', 'flujo_reanudar', 'flujo_inscribir', 'inscripcion_detener'];
        if (!in_array($accion, $acciones, true)) {
            return null;
        }
        if (!Permisos::tiene($u, 'prospeccion')) {
            return self::r('Sin acceso', '<p>No tienes permiso para el CRM.</p>', 403);
        }
        if (in_array($accion, ['tanda_aprobar', 'flujo_aprobar', 'paso_aprobar', 'flujo_reanudar'], true) && !Permisos::puedeAprobar($u)) {
            return self::r('Sin acceso', '<p>Solo la administradora o quien tenga el permiso de aprobar puede hacerlo.</p>', 403);
        }
        return match ($accion) {
            'prospectos_importar' => $this->importar($post, $u, $archivos['archivo'] ?? null),
            'prospecto_crear', 'prospecto_guardar' => $this->guardarProspecto($accion === 'prospecto_guardar' ? self::id($post, 'id') : null, $post, $u),
            'prospecto_estado' => $this->cambiarEstado($post),
            'prospecto_registro' => $this->registrarContacto($post, $u),
            'prospecto_suscribir' => $this->suscribirConRespuesta($post, $u),
            'prospecto_cliente' => $this->convertir($post, $u),
            'prospecto_rebote' => $this->rebote($post, $u),
            'tanda_aprobar' => $this->aprobarTanda($post, $u),
            'tanda_cancelar' => $this->cancelarTanda($post),
            'comunicacion_enviada' => $this->marcarEnviada($post, $u),
            'comunicacion_cancelar' => $this->cancelarComunicacion($post),
            'flujo_crear' => $this->crearFlujo($post, $u),
            'flujo_guardar' => $this->guardarFlujo($post),
            'paso_guardar' => $this->guardarPaso($post),
            'paso_borrar' => $this->borrarPaso($post),
            'flujo_aprobar' => $this->aprobarFlujo($post, $u),
            'paso_aprobar' => $this->aprobarPaso($post, $u),
            'flujo_pausar' => $this->pausarFlujo($post),
            'flujo_reanudar' => $this->reanudarFlujo($post, $u),
            'flujo_inscribir' => $this->inscribir($post, $u),
            'inscripcion_detener' => $this->detenerInscripcion($post),
        };
    }

    /** @param array<string,mixed>|null $archivo */
    private function importar(array $post, array $u, ?array $archivo): array
    {
        // panel/index.php ya validó la subida (is_uploaded_file, tamaño) y entrega solo el contenido.
        $contenido = $archivo['contenido'] ?? null;
        if (!is_string($contenido) || $contenido === '') {
            return self::r('Sin archivo', '<p>No llegó el archivo. Vuelve a intentarlo (máximo 10 MB).</p><p><a href="?vista=importar">Volver</a></p>', 400);
        }
        $csv = self::leerCsv($contenido, ($post['solo_sociedades'] ?? '') === '1');
        if ($csv['error'] !== null) {
            return self::r('No se pudo leer el archivo', '<p>' . self::e($csv['error']) . '</p><p><a href="?vista=importar">Volver</a></p>', 400);
        }
        $origen = isset(ProspeccionDatos::ORIGENES[$post['origen'] ?? '']) ? (string) $post['origen'] : 'camara';
        $lote = 'L' . $this->ahora->setTimezone(new DateTimeZone(self::ZONA))->format('Ymd-His');
        $r = $this->d->importar($csv['filas'], ['origen' => $origen, 'detalle' => self::texto($post, 'detalle', 200), 'lote' => $lote, 'usuario' => (int) $u['id']], $this->f());
        ($this->registrar)('importar_prospectos', null);
        $cols = '';
        foreach ($csv['columnas'] as $campo => $col) {
            $cols .= '<li><b>' . self::e(self::nombreCampo($campo)) . '</b>: ' . self::e($col) . '</li>';
        }
        $cuerpo = $this->subnav('bases') . '<p class="ok" role="status">Importación terminada. No se envió nada.</p><div class="cifras">'
            . '<div><b>' . $r['nuevos'] . '</b><span>Empresas nuevas</span></div><div><b>' . $r['duplicados'] . '</b><span>Ya estaban (no se duplicaron)</span></div>'
            . '<div><b>' . $r['invalidos'] . '</b><span>Sin correo o empresa válidos</span></div><div><b>' . $csv['omitidos'] . '</b><span>Personas naturales omitidas</span></div>'
            . '<div><b>' . $r['ya_suscritos'] . '</b><span>Ya suscritos en el sitio</span></div><div><b>' . $r['no_contactar'] . '</b><span>Se dieron de baja: no contactar</span></div></div>'
            . '<h3>Columnas que se usaron</h3><ul class="lista">' . $cols . '</ul>'
            . '<p><a href="?vista=prospectos&amp;lote=' . rawurlencode($lote) . '">Ver las empresas importadas</a> · <a href="?vista=flujos">Inscribirlas en un flujo</a></p>';
        return self::r('Importar base', $cuerpo);
    }

    private function guardarProspecto(?int $id, array $post, array $u): array
    {
        if ($id !== null && $this->d->prospecto($id) === null) {
            return self::r('No encontrado', '<p>Ese prospecto no existe.</p>', 404);
        }
        $empresa = self::texto($post, 'empresa', 200);
        $correo = mb_strtolower(self::texto($post, 'correo', 254));
        if ($empresa === '' || ($id === null && filter_var($correo, FILTER_VALIDATE_EMAIL) === false)) {
            return self::r('Datos no válidos', '<p>Revisa la empresa y el correo. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $notas = self::texto($post, 'notas', 4000);
        $d = ['empresa' => $empresa, 'nit' => self::texto($post, 'nit', 30) ?: null, 'contacto' => self::texto($post, 'contacto', 150) ?: null,
            'cargo' => self::texto($post, 'cargo', 100) ?: null, 'telefono' => self::texto($post, 'telefono', 40) ?: null, 'ciudad' => self::texto($post, 'ciudad', 80) ?: null,
            'sector' => self::texto($post, 'sector', 150) ?: null, 'responsable_id' => $this->responsable($post, $u), 'notas_cifradas' => $notas === '' ? null : $this->cif->cifrar($notas)];
        if ($id === null) {
            if ($this->d->prospectoPorCorreo($correo) !== null) {
                return self::r('Ya existe', '<p>Ese correo ya está en la base. <a href="?vista=historial&amp;correo=' . rawurlencode($correo) . '">Ver su historial</a></p>', 409);
            }
            $origen = isset(ProspeccionDatos::ORIGENES[$post['origen'] ?? '']) ? (string) $post['origen'] : 'otro';
            $id = $this->d->crear($d + ['correo' => $correo, 'origen' => $origen, 'origen_detalle' => self::texto($post, 'origen_detalle', 200) ?: null, 'creado_por' => (int) $u['id']], $this->f());
            ($this->registrar)('crear_prospecto', 'prospecto:' . $id);
        } else {
            $this->d->actualizar($id, $d, $this->f());
            ($this->registrar)('cambio_prospecto', 'prospecto:' . $id);
        }
        return ['redirigir' => '?vista=prospecto&id=' . $id . '&ok=1'];
    }

    private function cambiarEstado(array $post): array
    {
        $id = self::id($post, 'id');
        $p = $id ? $this->d->prospecto($id) : null;
        $estado = (string) ($post['estado'] ?? '');
        if ($p === null || !isset(ProspeccionDatos::ESTADOS[$estado])) {
            return self::r('Datos no válidos', '<p>Revisa el estado.</p>', 400);
        }
        $fecha = self::fechaValida((string) ($post['seguimiento'] ?? ''));
        if ($estado !== $p['estado']) {
            $this->d->cambiarEstado($id, $estado, $this->f());
            if ($estado === 'no_contactar') {
                $this->noContactar($p);
            }
        }
        $this->d->fijarSeguimiento($id, in_array($estado, ProspeccionDatos::CERRADOS, true) ? null : $fecha, $this->f());
        ($this->registrar)('cambio_prospecto', 'prospecto:' . $id);
        if (preg_match('/^flujo:(\d+)$/', (string) ($post['volver'] ?? ''), $m) === 1) {
            return ['redirigir' => '?vista=flujo&id=' . (int) $m[1] . '&ok=seguimiento'];
        }
        return ['redirigir' => '?vista=prospecto&id=' . $id . '&ok=1'];
    }

    /** Registra una respuesta, llamada, reunión o nota; según la clasificación cambia el estado y puede suscribir. */
    private function registrarContacto(array $post, array $u): array
    {
        $id = self::id($post, 'id');
        $p = $id ? $this->d->prospecto($id) : null;
        $tipo = (string) ($post['tipo'] ?? '');
        if ($p === null || !isset(self::TIPOS_REGISTRO[$tipo])) {
            return self::r('Datos no válidos', '<p>Revisa el tipo de registro.</p>', 400);
        }
        $texto = self::texto($post, 'texto', 20000);
        $fecha = self::fechaValida((string) ($post['fecha'] ?? '')) ?? $this->hoy;
        if ($fecha > $this->hoy) {
            $fecha = $this->hoy;
        }
        $clas = (string) ($post['clasificacion'] ?? '');
        if ($clas !== '' && !isset(self::CLASIFICACION[$clas])) {
            $clas = '';
        }
        if ($clas === 'contenidos' && ($tipo !== 'respuesta' || $texto === '')) {
            return self::r('Falta la evidencia', '<p>Para suscribir a alguien hace falta registrar su respuesta por correo con el texto en el que dice que sí quiere recibir contenidos. Usa el botón Atrás del navegador.</p>', 400);
        }
        $messageId = self::texto($post, 'message_id', 250);
        $ocurrido = $fecha === $this->hoy ? $this->f() : (new DateTimeImmutable($fecha . ' 12:00', new DateTimeZone(self::ZONA)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $comId = $this->d->registrar(['prospecto_id' => $id, 'correo' => (string) $p['correo'], 'direccion' => in_array($tipo, ['respuesta', 'whatsapp'], true) ? 'recibido' : 'nota',
            'tipo' => $tipo, 'asunto' => self::texto($post, 'asunto', 250) ?: null, 'estado' => 'registrado', 'ocurrido_en' => $ocurrido,
            'message_id' => $messageId === '' ? null : $messageId, 'texto_cifrado' => $texto === '' ? null : $this->cif->cifrar($texto),
            'usuario_id' => (int) $u['id'], 'creado_en' => $this->f()]);
        ($this->registrar)('respuesta_prospecto', 'prospecto:' . $id);
        $nuevo = match ($clas) {
            'interesado' => 'interesado', 'reunion' => 'reunion', 'respondio', 'contenidos' => in_array($p['estado'], ['nuevo', 'contactado'], true) ? 'respondio' : null,
            'no_interesado' => 'no_interesado', 'no_contactar' => 'no_contactar', default => null,
        };
        if ($nuevo === null && $tipo === 'respuesta' && in_array($p['estado'], ['nuevo', 'contactado'], true)) {
            $nuevo = 'respondio';
        }
        if ($nuevo !== null && $nuevo !== $p['estado'] && $p['estado'] !== 'cliente') {
            $this->d->cambiarEstado($id, $nuevo, $this->f());
            if ($nuevo === 'no_contactar') {
                $this->noContactar($p);
            }
        }
        $seg = self::fechaValida((string) ($post['seguimiento'] ?? ''));
        if ($seg !== null && !in_array($nuevo ?? $p['estado'], ProspeccionDatos::CERRADOS, true)) {
            $this->d->fijarSeguimiento($id, $seg, $this->f());
        } elseif (in_array($nuevo, ProspeccionDatos::CERRADOS, true)) {
            $this->d->fijarSeguimiento($id, null, $this->f());
        }
        if ($clas === 'contenidos') {
            return ['redirigir' => '?vista=prospecto&id=' . $id . '&ok=' . $this->suscribir($p, $comId, $u)];
        }
        return ['redirigir' => '?vista=prospecto&id=' . $id . '&ok=registro'];
    }

    /** Suscribe usando una respuesta ya registrada en el historial. */
    private function suscribirConRespuesta(array $post, array $u): array
    {
        $id = self::id($post, 'id');
        $p = $id ? $this->d->prospecto($id) : null;
        $c = ($cid = self::id($post, 'comunicacion')) ? $this->d->comunicacion($cid) : null;
        if ($p === null || $c === null || (int) $c['prospecto_id'] !== $id || $c['direccion'] !== 'recibido' || $c['tipo'] !== 'respuesta' || !$c['texto_cifrado']) {
            return self::r('Falta la evidencia', '<p>Solo se puede suscribir con una respuesta por correo registrada con su texto.</p>', 400);
        }
        if (($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Confirma que la respuesta dice que sí quiere recibir contenidos. Usa el botón Atrás del navegador.</p>', 400);
        }
        return ['redirigir' => '?vista=prospecto&id=' . $id . '&ok=' . $this->suscribir($p, (int) $c['id'], $u)];
    }

    /** @return string resultado para el aviso: suscrito | ya_suscrito | suprimido */
    private function suscribir(array $p, int $comunicacionId, array $u): string
    {
        $c = $this->d->comunicacion($comunicacionId);
        $texto = $this->descifrar($c['texto_cifrado'] ?? null);
        $evidencia = 'Respondió por correo a la prospección de Tegia Legal aceptando recibir contenidos e invitaciones por correo electrónico. '
            . 'Correo: ' . $p['correo'] . '. Fecha de la respuesta: ' . self::local((string) $c['ocurrido_en']) . ' (hora de Colombia). '
            . 'Message-ID: ' . ((string) ($c['message_id'] ?? '') ?: 'no registrado') . '. Huella SHA-256 del texto de la respuesta: ' . hash('sha256', $texto) . '. '
            . 'Registro #' . $comunicacionId . ' del historial de prospección (texto completo guardado cifrado). Registrado en el panel por ' . $u['nombre'] . '.';
        $nombre = trim((string) ($p['contacto'] ?? '')) !== '' ? (string) $p['contacto'] : (string) $p['empresa'];
        [$res, $contacto] = $this->d->suscribir((string) $p['correo'], $nombre, $evidencia, (string) $c['ocurrido_en'], (string) $u['nombre'], $this->f());
        if ($res === 'suprimido') {
            return 'suprimido';
        }
        $this->d->vincular((int) $p['id'], 'contacto_id', (int) $contacto, $this->f());
        ($this->registrar)('suscribir_prospecto', 'prospecto:' . (int) $p['id']);
        if ($res === 'nuevo' && $this->alSuscribir !== null) {
            ($this->alSuscribir)((int) $contacto);
        }
        return $res === 'nuevo' ? 'suscrito' : 'ya_suscrito';
    }

    private function convertir(array $post, array $u): array
    {
        $id = self::id($post, 'id');
        $p = $id ? $this->d->prospecto($id) : null;
        if ($p === null) {
            return self::r('No encontrado', '<p>Ese prospecto no existe.</p>', 404);
        }
        if ($p['cliente_id']) {
            return ['redirigir' => '?vista=cliente&id=' . (int) $p['cliente_id']];
        }
        $notas = 'Viene de prospección (' . (ProspeccionDatos::ORIGENES[$p['origen']] ?? $p['origen']) . ').' . ($p['contacto'] ? ' Contacto: ' . $p['contacto'] . ($p['cargo'] ? ', ' . $p['cargo'] : '') . '.' : '');
        $cliente = $this->centro->crearCliente(['tipo' => 'empresa', 'nombre' => (string) $p['empresa'], 'documento_cifrado' => $p['nit'] ? $this->cif->cifrar((string) $p['nit']) : null,
            'correo' => (string) $p['correo'], 'telefono' => $p['telefono'], 'ciudad' => $p['ciudad'], 'contacto_id' => $p['contacto_id'],
            'responsable_id' => (int) ($p['responsable_id'] ?? $u['id']), 'notas_cifradas' => $this->cif->cifrar($notas)], $this->f());
        $this->d->vincular($id, 'cliente_id', $cliente, $this->f());
        $this->d->cambiarEstado($id, 'cliente', $this->f());
        $this->d->fijarSeguimiento($id, null, $this->f());
        ($this->registrar)('prospecto_cliente', 'prospecto:' . $id);
        ($this->registrar)('crear_cliente', 'cliente:' . $cliente);
        return ['redirigir' => '?vista=cliente&id=' . $cliente . '&ok=1'];
    }

    private function rebote(array $post, array $u): array
    {
        $id = self::id($post, 'id');
        $p = $id ? $this->d->prospecto($id) : null;
        if ($p === null) {
            return self::r('No encontrado', '<p>Ese prospecto no existe.</p>', 404);
        }
        $this->d->registrar(['prospecto_id' => $id, 'correo' => (string) $p['correo'], 'direccion' => 'recibido', 'tipo' => 'rebote', 'estado' => 'registrado',
            'ocurrido_en' => $this->f(), 'usuario_id' => (int) $u['id'], 'creado_en' => $this->f()]);
        $this->d->cambiarEstado($id, 'rebotado', $this->f());
        $this->d->fijarSeguimiento($id, null, $this->f());
        ($this->registrar)('cambio_prospecto', 'prospecto:' . $id);
        return ['redirigir' => '?vista=prospecto&id=' . $id . '&ok=rebote'];
    }

    private function crearFlujo(array $post, array $u): array
    {
        $nombre = self::texto($post, 'nombre', 120);
        if ($nombre === '') {
            return self::r('Falta el nombre', '<p>Ponle un nombre al flujo.</p>', 400);
        }
        $id = $this->d->crearFlujo($nombre, self::texto($post, 'descripcion', 500) ?: null, (int) $u['id'], $this->f());
        ($this->registrar)('crear_flujo', 'flujo:' . $id);
        return ['redirigir' => '?vista=flujo&id=' . $id . '&ok=1'];
    }

    private function guardarFlujo(array $post): array
    {
        $id = self::id($post, 'id');
        $nombre = self::texto($post, 'nombre', 120);
        if ($id === null || $this->d->flujo($id) === null || $nombre === '') {
            return self::r('Datos no válidos', '<p>Revisa el nombre del flujo.</p>', 400);
        }
        $this->d->renombrarFlujo($id, $nombre, self::texto($post, 'descripcion', 500) ?: null, $this->f());
        ($this->registrar)('cambio_flujo', 'flujo:' . $id);
        return ['redirigir' => '?vista=flujo&id=' . $id . '&ok=1'];
    }

    private function guardarPaso(array $post): array
    {
        $fid = self::id($post, 'flujo');
        $f = $fid ? $this->d->flujo($fid) : null;
        $id = self::id($post, 'id');
        $tipo = (string) ($post['tipo'] ?? '');
        if ($f === null || !in_array($tipo, ['correo', 'tarea'], true) || ($id !== null && (int) ($this->d->paso($id)['flujo_id'] ?? 0) !== $fid)) {
            return self::r('Datos no válidos', '<p>Revisa el paso.</p>', 400);
        }
        $d = ['tipo' => $tipo, 'espera_dias' => max(0, min(90, (int) ($post['espera_dias'] ?? 0))), 'asunto' => null, 'cuerpo' => null, 'tarea' => null];
        if ($tipo === 'correo') {
            $d['asunto'] = self::texto($post, 'asunto', 200);
            $d['cuerpo'] = self::texto($post, 'cuerpo', 5000);
            if ($d['asunto'] === '' || $d['cuerpo'] === '') {
                return self::r('Falta el texto', '<p>Un correo necesita asunto y texto. Usa el botón Atrás del navegador.</p>', 400);
            }
        } else {
            $d['tarea'] = self::texto($post, 'tarea', 200);
            if ($d['tarea'] === '') {
                return self::r('Falta la tarea', '<p>Escribe qué debe hacer el equipo. Usa el botón Atrás del navegador.</p>', 400);
            }
        }
        $actual = $id !== null ? $this->d->paso($id) : null;
        if ($actual === null || array_intersect_key($actual, $d) != $d) {
            $nuevoId = $this->d->guardarPaso($fid, $id, $d, $this->f());
            if ($id !== null) {
                $this->flujos->reiniciarPaso($nuevoId);
            }
            ($this->registrar)('cambio_flujo', 'flujo:' . $fid);
        }
        return ['redirigir' => '?vista=flujo&id=' . $fid . '&ok=paso'];
    }

    private function borrarPaso(array $post): array
    {
        $fid = self::id($post, 'flujo');
        $p = ($id = self::id($post, 'id')) ? $this->d->paso($id) : null;
        if ($p === null || (int) $p['flujo_id'] !== $fid) {
            return self::r('Datos no válidos', '<p>Ese paso no existe.</p>', 400);
        }
        $this->d->borrarPaso((int) $fid, (int) $id, $this->f());
        ($this->registrar)('cambio_flujo', 'flujo:' . $fid);
        return ['redirigir' => '?vista=flujo&id=' . $fid . '&ok=borrado'];
    }

    private function aprobarFlujo(array $post, array $u): array
    {
        $id = self::id($post, 'id');
        $f = $id ? $this->d->flujo($id) : null;
        if ($f === null || ($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Marca la casilla para aprobar el flujo.</p>', 400);
        }
        $pasos = $this->d->pasos($id);
        if (!$pasos || $pasos[0]['tipo'] !== 'correo') {
            return self::r('Flujo incompleto', '<p>El flujo necesita al menos un paso y el primero tiene que ser un correo. <a href="?vista=flujo&amp;id=' . $id . '">Volver</a></p>', 400);
        }
        $this->d->aprobarFlujo($id, (int) $u['id'], $this->f());
        ($this->registrar)('aprobar_flujo', 'flujo:' . $id);
        return ['redirigir' => '?vista=flujo&id=' . $id . '&ok=aprobado'];
    }

    /** Aprobar un correo del flujo (#1, #2…). Aprobar el #1 aprueba también los grupos de empresas que esperan, con la base que se ve en la misma página. */
    private function aprobarPaso(array $post, array $u): array
    {
        $fid = self::id($post, 'flujo');
        $pid = self::id($post, 'id');
        $f = $fid ? $this->d->flujo($fid) : null;
        $pasos = $f ? $this->d->pasos($fid) : [];
        $n = null;
        foreach ($pasos as $i => $p) {
            if ((int) $p['id'] === $pid) {
                $n = $i + 1;
            }
        }
        if ($f === null || $n === null) {
            return self::r('No encontrado', '<p>Ese correo no existe.</p>', 404);
        }
        $paso = $pasos[$n - 1];
        $volver = '<p><a href="?vista=flujo&amp;id=' . $fid . '#c' . $n . '">Volver al flujo</a></p>';
        if (($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Marca la casilla para aprobar el email #' . $n . '.</p>' . $volver, 400);
        }
        if ($paso['tipo'] === 'correo' && ($faltan = ProspeccionEnvio::pendientes((string) $paso['asunto'] . "\n" . (string) $paso['cuerpo']))) {
            return self::r('Falta completar', '<p>El email #' . $n . ' todavía tiene ' . self::e(implode(', ', $faltan)) . '. Complétalo (Editar) y apruébalo después.</p>' . $volver, 400);
        }
        if ($n === 1 && $paso['tipo'] !== 'correo') {
            return self::r('Flujo incompleto', '<p>El primer paso del flujo tiene que ser un correo.</p>' . $volver, 400);
        }
        $this->d->aprobarPaso($fid, (int) $pid, (int) $u['id'], $this->f());
        ($this->registrar)('aprobar_correo', 'flujo:' . $fid);
        return ['redirigir' => '?vista=flujo&id=' . $fid . '&ok=correo' . $n . '#c' . $n];
    }

    private function reanudarFlujo(array $post, array $u): array
    {
        $id = self::id($post, 'id');
        $f = $id ? $this->d->flujo($id) : null;
        if ($f === null || $f['estado'] !== 'pausado') {
            return self::r('No disponible', '<p>Ese flujo no está en pausa.</p>', 400);
        }
        $this->d->reanudarFlujo($id, (int) $u['id'], $this->f());
        ($this->registrar)('reanudar_flujo', 'flujo:' . $id);
        return ['redirigir' => '?vista=flujo&id=' . $id . '&ok=reanudado'];
    }

    private function pausarFlujo(array $post): array
    {
        $id = self::id($post, 'id');
        if ($id === null || $this->d->flujo($id) === null) {
            return self::r('No encontrado', '<p>Ese flujo no existe.</p>', 404);
        }
        $this->d->pausarFlujo($id, $this->f());
        ($this->registrar)('pausar_flujo', 'flujo:' . $id);
        return ['redirigir' => '?vista=flujo&id=' . $id . '&ok=pausado'];
    }

    /** Inscribe empresas (o una sola desde su ficha) en un flujo aprobado: el primer correo de cada una queda por aprobar en una tanda. */
    private function inscribir(array $post, array $u): array
    {
        $fid = self::id($post, 'flujo');
        $f = $fid ? $this->d->flujo($fid) : null;
        $pasos = $f ? $this->d->pasos($fid) : [];
        $volver = $f ? '<p><a href="?vista=flujo&amp;id=' . (int) $fid . '">Volver al flujo</a></p>' : '';
        if ($f === null || $f['estado'] === 'pausado' || !$pasos || $pasos[0]['tipo'] !== 'correo') {
            return self::r('No se puede programar', '<p>' . ($f !== null && $f['estado'] === 'pausado' ? 'El flujo está en pausa: reanúdalo primero.' : 'El flujo necesita al menos un correo, y el primero tiene que ser un correo.') . '</p>' . $volver, 400);
        }
        $fecha = self::fechaValida((string) ($post['fecha'] ?? ''));
        if (($post['repetir'] ?? '') === 'toda' && self::id($post, 'prospecto') === null) {
            return $this->programarBase($f, $pasos, $fecha, self::lote($post), $u, $volver);
        }
        $pedido = max(0, min(max(ProspeccionEnvio::CUPOS), (int) ($post['cantidad'] ?? 0)));
        $calentar = ($post['repetir'] ?? '') === 'calentamiento';
        $repetir = $calentar ? count(ProspeccionEnvio::CUPOS) : max(1, min(8, (int) ($post['repetir'] ?? 1)));
        if ($calentar) {
            $pedido = max(ProspeccionEnvio::CUPOS);
        }
        if ($fecha === null || $fecha < $this->hoy || $pedido === 0) {
            return self::r('Datos no válidos', '<p>Revisa la fecha (hoy o después) y la cantidad. Usa el botón Atrás del navegador.</p>', 400);
        }
        $pid = self::id($post, 'prospecto');
        $lote = self::lote($post);
        if ($pid !== null) {
            $repetir = 1;
        }
        // Programar: un envío por semana (la misma cantidad cada vez), desde la fecha elegida. Si una semana cae en domingo o festivo, pasa al siguiente día hábil.
        $tandas = [];
        $omitidas = [];
        $z = new DateTimeZone(self::ZONA);
        $diaCal = new DateTimeImmutable($fecha, $z);
        for ($k = 0; $k < $repetir; $k++) {
            if ($calentar) {
                // Calentamiento: un envío por día hábil seguido (lunes a viernes sin festivos), con el cupo de cada día.
                for ($n = 0; $n < 10 && !self::diaHabil($diaCal); $n++) {
                    $diaCal = $diaCal->modify('+1 day');
                }
                $dia = $diaCal;
                $diaCal = $diaCal->modify('+1 day');
            } else {
                $dia = (new DateTimeImmutable($fecha, $z))->modify('+' . (7 * $k) . ' days');
                for ($n = 0; $k > 0 && $n < 7 && !self::diaHabil($dia); $n++) {
                    $dia = $dia->modify('+1 day');
                }
            }
            $r = $this->programarDia($f, $pasos, $dia->format('Y-m-d'), $pedido, $lote, $pid, $u);
            if (isset($r['tanda'])) {
                $tandas[] = $r['tanda'];
            } elseif ($repetir === 1 || $k === 0) {
                return self::r($r['titulo'], $r['cuerpo'] . $volver, 400);
            } else {
                $omitidas[] = self::fechaLocal($dia->format('Y-m-d')) . ': ' . $r['titulo'];
            }
        }
        ($this->registrar)('inscribir_flujo', 'flujo:' . $fid);
        if (count($tandas) === 1 && !$omitidas) {
            return ['redirigir' => '?vista=tanda&t=' . $tandas[0] . '&ok=creada'];
        }
        $lista = '';
        foreach ($tandas as $t) {
            $lista .= '<li><a href="?vista=tanda&amp;t=' . self::e($t) . '">Envío ' . self::e($t) . '</a></li>';
        }
        return self::r('Envíos programados', '<p class="ok" role="status">Quedaron programados ' . self::n(count($tandas), 'envío', 'envíos') . ($calentar ? ', uno por día hábil' : ', uno por semana') . '. Cada uno queda por aprobar: '
            . 'apruébalos en <a href="?vista=tandas">Envíos</a> (puedes aprobarlos todos hoy o semana a semana).</p><ul class="lista">' . $lista . '</ul>'
            . ($omitidas ? '<p class="alerta">No se pudieron programar: ' . self::e(implode('; ', $omitidas)) . '.</p>' : '') . $volver);
    }

    /**
     * Programa el email #1 a toda la base disponible: un grupo por día hábil desde $fecha, con el cupo del calentamiento de ese día
     * menos los seguimientos que ya se prevén para ese día (de este y de los demás flujos). Así el #2, #3… de cada grupo caben en su fecha.
     */
    private function programarBase(array $f, array $pasos, ?string $fecha, ?string $lote, array $u, string $volver): array
    {
        if ($fecha === null || $fecha < $this->hoy) {
            return self::r('Datos no válidos', '<p>Revisa la fecha (hoy o después).</p>' . $volver, 400);
        }
        $restante = $lote === null ? $this->d->contarInscribibles((int) $f['id']) : (int) ($this->d->disponiblesPorLote((int) $f['id'])[$lote] ?? 0);
        if ($restante === 0) {
            return self::r('Nadie para programar', '<p>En esa base no quedan empresas disponibles para este flujo.</p>' . $volver, 400);
        }
        $previstos = $this->previstosPorDia();
        $z = new DateTimeZone(self::ZONA);
        $dia = new DateTimeImmutable($fecha, $z);
        $grupos = 0;
        $empresas = 0;
        $primero = null;
        $ultimo = null;
        $pausa = '';
        for ($n = 0; $n < 260 && $restante > 0; $n++, $dia = $dia->modify('+1 day')) {
            if (!self::diaHabil($dia)) {
                continue;
            }
            $ymd = $dia->format('Y-m-d');
            $r = $this->programarDia($f, $pasos, $ymd, $restante, $lote, null, $u, $previstos[$ymd] ?? 0);
            if (!isset($r['tanda'])) {
                if ($r['titulo'] === 'Nadie para inscribir') {
                    break;
                }
                if ($r['titulo'] === 'Sin cupo' && str_contains($r['cuerpo'], 'pausa')) {
                    $pausa = strip_tags($r['cuerpo']);
                    break;
                }
                continue;
            }
            $cuantos = count($this->d->tandaDetalle($r['tanda']));
            $grupos++;
            $empresas += $cuantos;
            $restante -= $cuantos;
            $primero ??= $ymd;
            $ultimo = $ymd;
            [$abre] = ProspeccionEnvio::ventanaDe($dia);
            foreach (Flujos::fechasPrevistas($abre->setTimezone(new DateTimeZone('UTC')), $pasos) as $orden => $t) {
                if ($orden >= 2 && $pasos[$orden - 1]['tipo'] === 'correo') {
                    $k = self::localYmd($t->format('Y-m-d H:i:s'));
                    $previstos[$k] = ($previstos[$k] ?? 0) + $cuantos;
                }
            }
        }
        ($this->registrar)('inscribir_flujo', 'flujo:' . (int) $f['id']);
        if ($grupos === 0) {
            return self::r('No se programó nada', '<p>' . ($pausa !== '' ? self::e($pausa) : 'No quedó cupo en los próximos días.') . '</p>' . $volver, 400);
        }
        return ['redirigir' => '?vista=flujo&id=' . (int) $f['id'] . '&ok=programado&g=' . $grupos . '&e=' . $empresas . '&d1=' . $primero . '&d2=' . $ultimo . '#calendario'];
    }

    /** Seguimientos (#2 en adelante) que se prevén cada día (hora de Colombia) para los grupos vivos de todos los flujos. @return array<string,int> */
    private function previstosPorDia(): array
    {
        $r = [];
        $pasos = [];
        foreach ($this->d->gruposVivos() as $g) {
            $fid = (int) $g['flujo_id'];
            $pasos[$fid] ??= array_values($this->d->pasos($fid));
            if (!$g['inicio']) {
                continue;
            }
            foreach (Flujos::fechasPrevistas(new DateTimeImmutable((string) $g['inicio'], new DateTimeZone('UTC')), $pasos[$fid]) as $orden => $t) {
                if ($orden >= 2 && $pasos[$fid][$orden - 1]['tipo'] === 'correo') {
                    $k = self::localYmd($t->format('Y-m-d H:i:s'));
                    $r[$k] = ($r[$k] ?? 0) + (int) $g['n'];
                }
            }
        }
        return $r;
    }

    /** @return array{tanda:string}|array{titulo:string,cuerpo:string} */
    private function programarDia(array $f, array $pasos, string $fecha, int $pedido, ?string $lote, ?int $pid, array $u, int $reservados = 0): array
    {
        $z = new DateTimeZone(self::ZONA);
        $utc = new DateTimeZone('UTC');
        $dia = new DateTimeImmutable($fecha, $z);
        if (!self::diaHabil($dia)) {
            return ['titulo' => 'Día sin envíos', 'cuerpo' => '<p>La prospección sale de lunes a viernes (sin festivos), de ' . ProspeccionEnvio::horario() . ' Elige otro día.</p>'];
        }
        // Ventana del plan de warm-up: lunes a viernes, ProspeccionEnvio::horario().
        [$inicio, $finVentana] = ProspeccionEnvio::ventanaDe($dia);
        $minimo = $this->ahora->setTimezone($z)->modify('+15 minutes');
        if ($inicio < $minimo) {
            $inicio = $minimo;
        }
        if ($inicio >= $finVentana) {
            return ['titulo' => 'Sin horario', 'cuerpo' => '<p>Para ese día ya no queda horario de envío. Elige otro día.</p>'];
        }
        $k = ProspeccionEnvio::cupo($this->d, $inicio > $this->ahora->setTimezone($z) ? $inicio : $this->ahora);
        $desdeUtc = $dia->setTimezone($utc)->format('Y-m-d H:i:s');
        $hastaUtc = $dia->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $libre = max(0, $k['cupo'] - $this->d->enviados($desdeUtc, $hastaUtc) - $this->d->agendados($desdeUtc, $hastaUtc) - $reservados);
        $n = min($pedido, $libre);
        if ($n === 0) {
            return ['titulo' => 'Sin cupo', 'cuerpo' => '<p>Ese día ya está completo según el cupo del calentamiento (' . (int) $k['cupo'] . ' al día).'
                . ($k['alerta'] !== '' ? ' ' . self::e($k['alerta']) : '') . ' Elige otro día.</p>'];
        }
        $lista = $this->d->inscribibles((int) $f['id'], $n, $lote, $pid);
        if (!$lista) {
            return ['titulo' => 'Nadie para inscribir', 'cuerpo' => '<p>' . ($pid ? 'Esa empresa no se puede inscribir: ya estuvo en este flujo, está en otro, tiene correos pendientes, respondió o se cerró.'
                : 'No hay empresas disponibles: sin contactar o sin respuesta, que no estén en otro flujo ni hayan estado en este.') . '</p>'];
        }
        return ['tanda' => $this->flujos->programarTanda($f, $pasos[0], $lista, $fecha, $inicio, $finVentana, (int) $u['id'])];
    }

    /** Primera línea del correo tal como sale (el saludo), para revisar a quién se le habla antes de aprobar. */
    private static function saludoDe(string $texto): string
    {
        $plano = ProspeccionEnvio::textoPlano($texto);
        return mb_substr(trim(strtok($plano, "\n") ?: ''), 0, 80);
    }

    /** Base elegida en el formulario: «*» (o vacío) es todas las bases. */
    private static function lote(array $post): ?string
    {
        $l = self::texto($post, 'lote', 40);
        return $l === '' || $l === '*' ? null : $l;
    }

    private static function diaHabil(DateTimeImmutable $dia): bool
    {
        return ProspeccionEnvio::diaDeEnvio($dia);
    }

    private static function fechaLocal(string $ymd): string
    {
        return substr($ymd, 8, 2) . '/' . substr($ymd, 5, 2) . '/' . substr($ymd, 0, 4);
    }

    private function detenerInscripcion(array $post): array
    {
        $i = ($id = self::id($post, 'id')) ? $this->d->inscripcion($id) : null;
        if ($i === null || !in_array($i['estado'], ['por_aprobar', 'activa'], true)) {
            return self::r('No disponible', '<p>Ese flujo ya no está en curso.</p>', 400);
        }
        $this->d->terminarInscripcion((int) $id, 'detenida', 'manual', $this->f());
        ($this->registrar)('detener_inscripcion', 'prospecto:' . (int) $i['prospecto_id']);
        return ['redirigir' => '?vista=prospecto&id=' . (int) $i['prospecto_id'] . '&ok=detenido'];
    }

    private function aprobarTanda(array $post, array $u): array
    {
        $t = (string) ($post['tanda'] ?? '');
        if (preg_match('/^T[0-9]{8}-[a-f0-9]{6}$/', $t) !== 1 || ($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Marca la casilla de confirmación para aprobar el envío.</p>', 400);
        }
        $n = $this->d->aprobarTanda($t, (int) $u['id'], $this->f());
        ($this->registrar)('aprobar_tanda', null);
        return ['redirigir' => '?vista=tanda&t=' . $t . '&ok=' . ($n > 0 ? 'aprobada' : '1')];
    }

    private function cancelarTanda(array $post): array
    {
        $t = (string) ($post['tanda'] ?? '');
        if (preg_match('/^T[0-9]{8}-[a-f0-9]{6}$/', $t) !== 1) {
            return self::r('Datos no válidos', '<p>Tanda no válida.</p>', 400);
        }
        $this->d->cancelarTanda($t, $this->f());
        ($this->registrar)('cancelar_tanda', null);
        return ['redirigir' => '?vista=tandas&ok=cancelada'];
    }

    /** Envío manual: el equipo lo envió desde info@tegia-legal.com; se aplican las mismas reglas que al automático. */
    private function marcarEnviada(array $post, array $u): array
    {
        $c = ($id = self::id($post, 'id')) ? $this->d->comunicacion($id) : null;
        if ($c === null || $c['estado'] !== 'programado') {
            return self::r('No disponible', '<p>Ese correo no está aprobado o ya se marcó. <a href="?vista=tandas">Volver</a></p>', 400);
        }
        $p = $c['prospecto_id'] ? $this->d->prospecto((int) $c['prospecto_id']) : null;
        $v = $this->envio->verificar($c + ['estado_prospecto' => $p['estado'] ?? '', 'contacto_id' => $p['contacto_id'] ?? null, 'cliente_id' => $p['cliente_id'] ?? null], $this->ahora, true);
        if ($v['accion'] === 'cancelar') {
            $this->d->marcar((int) $id, 'cancelado', $this->f());
            return self::r('Se canceló', '<p>' . self::e($v['motivo']) . ' No lo envíes.</p><p><a href="?vista=tandas">Volver</a></p>', 409);
        }
        if ($v['accion'] === 'esperar') {
            return self::r('Todavía no', '<p>' . self::e($v['motivo']) . ' Si ya lo enviaste, avísale a la administradora. Si no, espera: podrás enviarlo desde el ' . self::local($v['cuando']) . '.</p><p><a href="?vista=tandas">Volver</a></p>', 409);
        }
        $this->d->marcar((int) $id, 'enviado', $this->f(), null, (int) $u['id']);
        ($this->registrar)('envio_manual', $c['prospecto_id'] ? 'prospecto:' . (int) $c['prospecto_id'] : null);
        return ['redirigir' => '?vista=tandas&ok=enviado'];
    }

    private function cancelarComunicacion(array $post): array
    {
        $c = ($id = self::id($post, 'id')) ? $this->d->comunicacion($id) : null;
        if ($c === null || !in_array($c['estado'], ['por_aprobar', 'programado'], true)) {
            return self::r('No disponible', '<p>Ese correo ya no se puede cancelar.</p>', 400);
        }
        $this->d->marcar((int) $id, 'cancelado', $this->f());
        return ['redirigir' => '?vista=tandas&ok=cancelado'];
    }



    /** Si pidió no más correos y además era suscriptor del sitio, se revoca también esa autorización. */
    private function noContactar(array $p): void
    {
        if ($p['contacto_id']) {
            (new Repositorio($this->d->bd()))->revocarCorreos((int) $p['contacto_id'], $this->f());
        }
    }

    // =====================================================================
    // CSV
    // =====================================================================

    /**
     * Lee un CSV de la Cámara de Comercio (o parecido): detecta separador, codificación y columnas.
     * @return array{filas:list<array<string,string>>,columnas:array<string,string>,omitidos:int,error:?string}
     */
    public static function leerCsv(string $contenido, bool $soloSociedades = true): array
    {
        $vacio = ['filas' => [], 'columnas' => [], 'omitidos' => 0];
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido) ?? '';
        if (!mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }
        if (trim($contenido) === '') {
            return $vacio + ['error' => 'El archivo está vacío.'];
        }
        $primera = strtok($contenido, "\n") ?: '';
        $sep = ',';
        $max = -1;
        foreach ([';', ',', "\t", '|'] as $s) {
            if (substr_count($primera, $s) > $max) {
                $max = substr_count($primera, $s);
                $sep = $s;
            }
        }
        $h = fopen('php://memory', 'r+');
        fwrite($h, $contenido);
        rewind($h);
        $cab = fgetcsv($h, 0, $sep, '"', '');
        if (!is_array($cab)) {
            return $vacio + ['error' => 'No se encontró la fila de títulos.'];
        }
        $norm = array_map(static fn($c): string => self::normalizar((string) $c), $cab);
        $buscar = static function (array $patrones, array $evitar = []) use ($norm): ?int {
            foreach ($patrones as $pat) {
                foreach ($norm as $i => $c) {
                    if (preg_match($pat, $c) === 1) {
                        foreach ($evitar as $e) {
                            if (preg_match($e, $c) === 1) {
                                continue 2;
                            }
                        }
                        return $i;
                    }
                }
            }
            return null;
        };
        $mapa = [
            'correo' => $buscar(['/(correo|e ?mail).*comercial/', '/comercial.*(correo|e ?mail)/', '/^(correo|e ?mail|correo electronico)$/', '/(correo|e ?mail)/'], ['/judicial|notificac/']),
            'empresa' => $buscar(['/razon social/', '/^nombre( o razon social)?$/', '/^empresa$/', '/nombre.*(matricula|comerciante|empresa|sociedad)/', '/^nombre/'], ['/representante|propietario/']),
            'nit' => $buscar(['/^nit$/', '/\bnit\b/', '/numero de identificacion/', '/^identificacion$/'], ['/representante/']),
            'contacto' => $buscar(['/representante legal/', '/representante/']),
            'cargo' => $buscar(['/cargo/']),
            'telefono' => $buscar(['/telefono.*comercial/', '/celular.*comercial/', '/telefono/', '/celular/'], ['/judicial|notificac/']),
            'ciudad' => $buscar(['/municipio.*comercial/', '/ciudad.*comercial/', '/municipio/', '/ciudad/'], ['/judicial|notificac/']),
            'sector' => $buscar(['/ciiu/', '/actividad/']),
            'organizacion' => $buscar(['/organizacion juridica/', '/tipo de (persona|organizacion)/', '/^organizacion$/']),
        ];
        if ($mapa['correo'] === null || $mapa['empresa'] === null) {
            fclose($h);
            return $vacio + ['error' => 'No se encontraron las columnas de ' . ($mapa['correo'] === null ? 'correo' : 'razón social o nombre')
                . '. Títulos encontrados: ' . mb_substr(implode(', ', array_map('strval', $cab)), 0, 400)];
        }
        $columnas = [];
        foreach ($mapa as $k => $i) {
            if ($i !== null && $k !== 'organizacion') {
                $columnas[$k] = trim((string) $cab[$i]);
            }
        }
        $filas = [];
        $omitidos = 0;
        $n = 0;
        while (($f = fgetcsv($h, 0, $sep, '"', '')) !== false) {
            if ($f === [null] || $f === []) {
                continue;
            }
            if (++$n > self::MAX_FILAS) {
                fclose($h);
                return $vacio + ['error' => 'El archivo tiene más de ' . number_format(self::MAX_FILAS, 0, ',', '.') . ' filas. Divídelo en partes.'];
            }
            if ($soloSociedades && $mapa['organizacion'] !== null && str_contains(self::normalizar((string) ($f[$mapa['organizacion']] ?? '')), 'persona natural')) {
                $omitidos++;
                continue;
            }
            $fila = [];
            foreach ($columnas as $k => $_) {
                $fila[$k] = trim((string) ($f[$mapa[$k]] ?? ''));
            }
            // Algunas bases traen dos correos en la misma celda: se toma el primero.
            if (preg_match('/[^\s,;]+@[^\s,;]+/', $fila['correo'], $m) === 1) {
                $fila['correo'] = $m[0];
            }
            $filas[] = $fila;
        }
        fclose($h);
        return ['filas' => $filas, 'columnas' => $columnas, 'omitidos' => $omitidos, 'error' => null];
    }

    private static function normalizar(string $v): string
    {
        $v = mb_strtolower(trim($v));
        $v = strtr($v, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $v));
    }

    // =====================================================================
    // Formularios y tablas
    // =====================================================================

    private function subnav(string $activa): string
    {
        $t = ['crm' => 'Resumen', 'prospectos' => 'Empresas', 'flujos' => 'Flujos', 'tandas' => 'Envíos', 'calendario' => 'Calendario', 'bases' => 'Bases e historial'];
        $h = '<nav class="pestanas" aria-label="Prospección">';
        foreach ($t as $k => $n) {
            $h .= '<a href="?vista=' . $k . '"' . ($k === $activa ? ' aria-current="page"' : '') . '>' . $n . '</a>';
        }
        return $h . '</nav>';
    }

    private function formProspecto(?array $p, array $u, string $notas = ''): string
    {
        $v = static fn(string $k): string => self::e((string) ($p[$k] ?? ''));
        $x = $p ? 'e' : 'n';
        $origenes = '';
        foreach (ProspeccionDatos::ORIGENES as $k => $n) {
            $origenes .= '<option value="' . $k . '"' . ($k === 'referido' ? ' selected' : '') . '>' . self::e($n) . '</option>';
        }
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="' . ($p ? 'prospecto_guardar' : 'prospecto_crear') . '">'
            . ($p ? '<input type="hidden" name="id" value="' . (int) $p['id'] . '">' : '')
            . '<div class="fila"><div><label for="' . $x . 'p-empresa">Empresa</label><input id="' . $x . 'p-empresa" name="empresa" maxlength="200" required value="' . $v('empresa') . '"></div>'
            . '<div><label for="' . $x . 'p-nit">NIT</label><input id="' . $x . 'p-nit" name="nit" maxlength="30" value="' . $v('nit') . '"></div></div>'
            . ($p ? '' : '<label for="np-correo">Correo</label><input id="np-correo" name="correo" type="email" maxlength="254" required>')
            . '<div class="fila"><div><label for="' . $x . 'p-contacto">Contacto</label><input id="' . $x . 'p-contacto" name="contacto" maxlength="150" value="' . $v('contacto') . '"></div>'
            . '<div><label for="' . $x . 'p-cargo">Cargo</label><input id="' . $x . 'p-cargo" name="cargo" maxlength="100" value="' . $v('cargo') . '"></div></div>'
            . '<div class="fila"><div><label for="' . $x . 'p-tel">Teléfono</label><input id="' . $x . 'p-tel" name="telefono" maxlength="40" value="' . $v('telefono') . '"></div>'
            . '<div><label for="' . $x . 'p-ciudad">Ciudad</label><input id="' . $x . 'p-ciudad" name="ciudad" maxlength="80" value="' . $v('ciudad') . '"></div>'
            . '<div><label for="' . $x . 'p-sector">Actividad</label><input id="' . $x . 'p-sector" name="sector" maxlength="150" value="' . $v('sector') . '"></div></div>'
            . ($p ? '' : '<div class="fila"><div><label for="np-origen">Origen del dato</label><select id="np-origen" name="origen">' . $origenes . '</select></div>'
                . '<div><label for="np-od">Detalle</label><input id="np-od" name="origen_detalle" maxlength="200" placeholder="Quién lo refirió, qué evento…"></div></div>')
            . '<label for="' . $x . 'p-resp">Responsable</label>' . $this->selectEquipo('responsable_id', $x . 'p-resp', (int) ($p['responsable_id'] ?? $u['id']))
            . '<label for="' . $x . 'p-notas">Notas internas (cifradas)</label><textarea id="' . $x . 'p-notas" name="notas" rows="3" maxlength="4000">' . self::e($notas) . '</textarea>'
            . '<button type="submit">' . ($p ? 'Guardar cambios' : 'Agregar prospecto') . '</button></form>';
    }

    private function formEstado(array $p): string
    {
        $o = '';
        foreach (ProspeccionDatos::ESTADOS as $k => $n) {
            $o .= '<option value="' . $k . '"' . ($p['estado'] === $k ? ' selected' : '') . '>' . self::e($n) . '</option>';
        }
        return '<form method="post" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="prospecto_estado"><input type="hidden" name="id" value="' . (int) $p['id'] . '">'
            . '<label for="pe-estado">Estado</label><select id="pe-estado" name="estado">' . $o . '</select>'
            . '<label for="pe-seg">Próximo seguimiento</label><input id="pe-seg" name="seguimiento" type="date" value="' . self::e((string) ($p['proximo_seguimiento'] ?? '')) . '">'
            . '<p class="sub">"No contactar" cancela lo programado y, si estaba suscrito, también lo da de baja.</p><button type="submit">Guardar</button></form>';
    }

    private function formRegistro(array $p): string
    {
        $tipos = '';
        foreach (self::TIPOS_REGISTRO as $k => $n) {
            $tipos .= '<option value="' . $k . '">' . self::e($n) . '</option>';
        }
        $clas = '<option value="">Sin cambio de estado</option>';
        foreach (self::CLASIFICACION as $k => $n) {
            $clas .= '<option value="' . $k . '">' . self::e($n) . '</option>';
        }
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="prospecto_registro"><input type="hidden" name="id" value="' . (int) $p['id'] . '">'
            . '<div class="fila"><div><label for="pr-tipo">Qué pasó</label><select id="pr-tipo" name="tipo">' . $tipos . '</select></div>'
            . '<div><label for="pr-fecha">Fecha</label><input id="pr-fecha" name="fecha" type="date" value="' . $this->hoy . '" max="' . $this->hoy . '"></div></div>'
            . '<label for="pr-texto">Texto de la respuesta o resumen (se guarda cifrado)</label><textarea id="pr-texto" name="texto" rows="6" maxlength="20000" placeholder="Pega aquí el texto del correo que respondió."></textarea>'
            . '<div class="fila"><div><label for="pr-asunto">Asunto (opcional)</label><input id="pr-asunto" name="asunto" maxlength="250"></div>'
            . '<div><label for="pr-mid">Message-ID (opcional, en Gmail: ⋮ → Mostrar original)</label><input id="pr-mid" name="message_id" maxlength="250" autocomplete="off"></div></div>'
            . '<div class="fila"><div><label for="pr-clas">Resultado</label><select id="pr-clas" name="clasificacion">' . $clas . '</select></div>'
            . '<div><label for="pr-seg">Próximo seguimiento</label><input id="pr-seg" name="seguimiento" type="date"></div></div>'
            . '<p class="sub">"Pidió recibir contenidos" lo suscribe de una vez a los correos del sitio (sin doble confirmación: su respuesta prueba que el correo es suyo). Solo úsalo si lo dice expresamente.</p>'
            . '<button type="submit">Registrar</button></form>';
    }


    private function tablaTandas(array $t): string
    {
        $filas = '';
        foreach ($t as $x) {
            $estado = (int) $x['por_aprobar'] > 0 ? '<span class="estado e-nueva">Por aprobar</span>'
                : ((int) $x['programados'] > 0 ? '<span class="estado e-en_revision">Programada</span>' : ((int) $x['enviados'] > 0 ? '<span class="estado k-en_curso">Enviada</span>' : '<span class="estado e-descartada">Cancelada</span>'));
            $filas .= '<tr><td><a href="?vista=tanda&amp;t=' . self::e((string) $x['tanda']) . '">' . self::fecha(self::localYmd((string) $x['desde'])) . '</a><span class="sub">' . self::e(self::nombreCorreo($x)) . '</span></td>'
                . '<td>' . $estado . '</td><td class="num">' . (int) $x['total'] . '</td><td class="num">' . (int) $x['enviados'] . '</td><td class="num">' . ((int) $x['fallidos'] + (int) $x['cancelados']) . '</td></tr>';
        }
        return '<div class="tabla"><table><thead><tr><th scope="col">Día</th><th scope="col">Estado</th><th scope="col">Correos</th><th scope="col">Enviados</th><th scope="col">Fallidos o cancelados</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    private function tablaSeguimientos(array $seg): string
    {
        $filas = '';
        foreach ($seg as $p) {
            $filas .= '<tr class="' . ((string) $p['proximo_seguimiento'] < $this->hoy ? 'vencido' : 'hoy') . '"><td class="fecha">' . self::fecha((string) $p['proximo_seguimiento']) . '</td>'
                . '<td><a href="?vista=prospecto&amp;id=' . (int) $p['id'] . '">' . self::e((string) $p['empresa']) . '</a><span class="sub">' . self::e((string) $p['correo']) . '</span></td>'
                . '<td>' . self::estado((string) $p['estado']) . '</td><td>' . self::e((string) ($p['responsable'] ?? '—')) . '</td></tr>';
        }
        return '<div class="tabla"><table><thead><tr><th scope="col">Fecha</th><th scope="col">Empresa</th><th scope="col">Etapa</th><th scope="col">Responsable</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    /** Flujos de la empresa: en cuál va, cómo terminó, detenerlo o inscribirla. */
    private function flujosDe(array $p): string
    {
        $h = '<div class="cabecera"><h2>Flujos</h2><a href="?vista=flujos">Ver flujos</a></div>';
        $ins = $this->d->inscripcionesDe((int) $p['id']);
        $li = '';
        $enCurso = false;
        foreach ($ins as $i) {
            $vivo = in_array($i['estado'], ['por_aprobar', 'activa'], true);
            $enCurso = $enCurso || $vivo;
            $li .= '<li><b><a href="?vista=flujo&amp;id=' . (int) $i['flujo_id'] . '">' . self::e((string) $i['flujo']) . '</a></b> · ' . self::e(ProspeccionDatos::ESTADOS_INSCRIPCION[$i['estado']] ?? (string) $i['estado'])
                . ($vivo ? ' · paso ' . (int) $i['paso_orden'] . ' de ' . (int) $i['pasos'] . ($i['proximo_en'] ? ', sigue el ' . self::local((string) $i['proximo_en']) : '')
                    : ' · ' . self::e(ProspeccionDatos::MOTIVOS[$i['motivo_fin']] ?? (string) $i['motivo_fin']))
                . ($vivo ? '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="inscripcion_detener"><input type="hidden" name="id" value="' . (int) $i['id'] . '">'
                    . ' <button type="submit" class="secundario">Detener</button></form>' : '') . '</li>';
        }
        $h .= $li !== '' ? '<ul class="lista-flujos">' . $li . '</ul>' : '<p class="sub">No ha estado en ningún flujo.</p>';
        $aprobados = array_filter($this->d->flujos(), static fn(array $f): bool => $f['estado'] === 'aprobado');
        if (!$enCurso && $aprobados && in_array($p['estado'], ['nuevo', 'contactado'], true) && !$p['contacto_id'] && !$p['cliente_id']) {
            $o = '';
            foreach ($aprobados as $f) {
                $o .= '<option value="' . (int) $f['id'] . '">' . self::e((string) $f['nombre']) . '</option>';
            }
            $h .= '<details class="desplegable"><summary>Inscribir en un flujo</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
                . '<input type="hidden" name="accion" value="flujo_inscribir"><label for="pf-flujo">Flujo</label><select id="pf-flujo" name="flujo">' . $o . '</select>'
                . $this->formInscribir(reset($aprobados), $p) . '<p class="sub">Queda por aprobar, como cualquier envío.</p><button type="submit">Inscribir</button></form></details>';
        }
        return $h;
    }

    private function lineaTiempo(array $com, ?array $p): string
    {
        if (!$com) {
            return '<p class="vacio">Todavía no hay comunicaciones con este correo.</p>';
        }
        $li = '';
        foreach ($com as $c) {
            $cuando = (string) ($c['ocurrido_en'] ?? $c['programado_en'] ?? $c['creado_en']);
            $titulo = match (true) {
                $c['direccion'] === 'enviado' => 'Correo: ' . self::nombreCorreo($c) . ' · ' . self::nombreEnvio((string) $c['estado']),
                $c['tipo'] === 'tarea' => 'Tarea del flujo' . ($c['flujo'] ? ' «' . $c['flujo'] . '»' : ''),
                $c['tipo'] === 'rebote' => 'Rebote: el correo no existe o no recibe',
                default => self::TIPOS_REGISTRO[$c['tipo']] ?? (string) $c['tipo'],
            };
            $texto = $c['direccion'] === 'enviado' ? '' : $this->descifrar($c['texto_cifrado']);
            $suscribir = '';
            if ($p !== null && !$p['contacto_id'] && $c['direccion'] === 'recibido' && $c['tipo'] === 'respuesta' && $c['texto_cifrado'] && (int) $c['prospecto_id'] === (int) $p['id']) {
                $suscribir = '<details class="mini"><summary>Suscribir con esta respuesta</summary><form method="post" class="en-linea">' . $this->campoCsrf()
                    . '<input type="hidden" name="accion" value="prospecto_suscribir"><input type="hidden" name="id" value="' . (int) $p['id'] . '"><input type="hidden" name="comunicacion" value="' . (int) $c['id'] . '">'
                    . '<label class="check"><input type="checkbox" name="confirmo" value="1" required> La respuesta dice expresamente que sí quiere recibir contenidos.</label>'
                    . '<button type="submit" class="chico">Suscribir</button></form></details>';
            }
            $li .= '<li>' . self::local($cuando) . ($c['usuario'] ? ' · ' . self::e((string) $c['usuario']) : '')
                . '<div class="texto"><b>' . self::e($titulo) . '</b>' . ($c['asunto'] ? ' · ' . self::e((string) $c['asunto']) : '')
                . ($c['message_id'] ? '<span class="sub">Message-ID: ' . self::e((string) $c['message_id']) . '</span>' : '')
                . ($texto !== '' ? '<div class="relato">' . nl2br(self::e($texto)) . '</div>' : '') . $suscribir . '</div></li>';
        }
        return '<ul class="linea-tiempo">' . $li . '</ul>';
    }

    // =====================================================================
    // Utilidades
    // =====================================================================

    private function selectEquipo(string $nombre, string $id, int $actual): string
    {
        $o = '<select id="' . $id . '" name="' . $nombre . '">';
        foreach ($this->centro->asignables() as $a) {
            $o .= '<option value="' . (int) $a['id'] . '"' . ((int) $a['id'] === $actual ? ' selected' : '') . '>' . self::e((string) $a['nombre']) . '</option>';
        }
        return $o . '</select>';
    }

    private function responsable(array $post, array $u): int
    {
        $r = self::id($post, 'responsable_id');
        foreach ($this->centro->asignables() as $a) {
            if ((int) $a['id'] === $r) {
                return $r;
            }
        }
        return (int) $u['id'];
    }

    private function descifrar(?string $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        try {
            return $this->cif->descifrar($v);
        } catch (\Throwable) {
            return '(No se pudo descifrar)';
        }
    }

    private function campoCsrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e($this->csrf) . '">';
    }

    private function f(): string
    {
        return $this->ahora->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function r(string $titulo, string $cuerpo, int $codigo = 200): array
    {
        return ['titulo' => $titulo, 'cuerpo' => $cuerpo, 'codigo' => $codigo];
    }

    private static function estado(string $e): string
    {
        $clase = match ($e) {
            'nuevo' => 'e-descartada', 'contactado' => 'e-en_revision', 'respondio', 'interesado', 'reunion' => 'k-en_curso', 'cliente' => 'e-cliente', default => 'e-nueva',
        };
        return '<span class="estado ' . $clase . '">' . self::e(ProspeccionDatos::ESTADOS[$e] ?? $e) . '</span>';
    }

    private static function estadoFlujo(string $e): string
    {
        $clase = ['borrador' => 'e-en_revision', 'aprobado' => 'k-en_curso', 'pausado' => 'e-descartada'][$e] ?? '';
        return '<span class="estado ' . $clase . '">' . self::e(ProspeccionDatos::ESTADOS_FLUJO[$e] ?? $e) . '</span>';
    }

    private static function estadoEnvio(string $e): string
    {
        $clase = ['por_aprobar' => 'e-nueva', 'programado' => 'e-en_revision', 'enviado' => 'k-en_curso', 'fallido' => 'e-nueva', 'cancelado' => 'e-descartada'][$e] ?? '';
        return '<span class="estado ' . $clase . '">' . self::e(self::nombreEnvio($e)) . '</span>';
    }

    private static function nombreEnvio(string $e): string
    {
        return ['por_aprobar' => 'Por aprobar', 'programado' => 'Aprobado, programado', 'enviado' => 'Enviado', 'fallido' => 'Falló', 'cancelado' => 'Cancelado'][$e] ?? $e;
    }

    private static function nombreCorreo(array $c): string
    {
        if (!empty($c['flujo'])) {
            return 'flujo «' . $c['flujo'] . '»' . (!empty($c['paso_orden']) || !empty($c['paso']) ? ', paso ' . (int) ($c['paso_orden'] ?? $c['paso']) : '');
        }
        return ['primer_contacto' => 'Primer contacto', 'seguimiento_1' => 'Seguimiento 1', 'seguimiento_2' => 'Seguimiento 2', 'flujo' => 'Flujo'][$c['tipo'] ?? ''] ?? (string) ($c['tipo'] ?? '');
    }

    private static function nombreLote(array $l): string
    {
        return ($l['origen_detalle'] ?: (ProspeccionDatos::ORIGENES[$l['origen']] ?? $l['origen'])) . ' · ' . self::local((string) $l['creado_en']) . ' (' . (int) $l['total'] . ')';
    }

    private static function nombreCampo(string $c): string
    {
        return ['correo' => 'Correo', 'empresa' => 'Empresa', 'nit' => 'NIT', 'contacto' => 'Contacto', 'cargo' => 'Cargo', 'telefono' => 'Teléfono', 'ciudad' => 'Ciudad', 'sector' => 'Actividad'][$c] ?? $c;
    }

    private static function nombreAutorizacion(string $t): string
    {
        return ['atencion' => 'atención de la consulta', 'correos' => 'correos con contenidos', 'whatsapp' => 'WhatsApp'][$t] ?? $t;
    }

    private static function nombreCanal(string $c): string
    {
        return ['respuesta-prospeccion' => 'respondió a la prospección'][$c] ?? 'formulario del sitio';
    }

    private static function nombrePaso(string $p): string
    {
        return ['bienvenida' => 'Bienvenida', 'guia' => 'Guía', 'como_trabajamos' => 'Cómo trabajamos', 'oferta' => 'Oferta'][$p] ?? $p;
    }

    private static function n(int $n, string $uno, string $varios): string
    {
        return $n . ' ' . ($n === 1 ? $uno : $varios);
    }

    private static function id(array $post, string $k): ?int
    {
        $v = (string) ($post[$k] ?? '');
        return ctype_digit($v) && $v !== '' ? (int) $v : null;
    }

    private static function texto(array $post, string $k, int $max): string
    {
        return trim(mb_substr(str_replace("\r\n", "\n", (string) ($post[$k] ?? '')), 0, $max));
    }

    private static function fechaValida(string $v): ?string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }

    private static function fecha(string $ymd): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
        return $d ? $d->format('d/m/Y') : '';
    }

    private static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONA))->format('d/m/Y H:i');
    }

    private static function localYmd(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONA))->format('Y-m-d');
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
