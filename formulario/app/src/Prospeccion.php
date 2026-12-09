<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Prospección (centro de comandos, fase 3): bases de la Cámara de Comercio, tandas 1 a 1 con aprobación,
 * calendario mensual, calentamiento, seguimiento de interesados, suscripción directa con evidencia e historial por correo.
 * Nada sale sin que la administradora apruebe la tanda; el envío automático además exige `prospeccion_activa` en config.php.
 */
final class Prospeccion
{
    private const ZONA = 'America/Bogota';
    private const MAX_FILAS = 20000;
    private const PAGINA = 200;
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

    public function __construct(private ProspeccionDatos $d, private ProspeccionEnvio $envio, private CentroDatos $centro, private Cifrado $cif,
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
        if (!in_array($vista, ['prospeccion', 'prospectos', 'prospecto', 'tandas', 'tanda', 'calendario', 'plantillas', 'bases', 'historial', 'importar'], true)) {
            return null;
        }
        if (!Permisos::tiene($u, 'prospeccion')) {
            return self::r('Sin acceso', '<p>No tienes permiso para ver la prospección. Si lo necesitas, pídeselo a la administradora.</p>', 403);
        }
        $id = isset($get['id']) && ctype_digit((string) $get['id']) ? (int) $get['id'] : 0;
        $ok = (string) ($get['ok'] ?? '');
        return match ($vista) {
            'prospeccion' => $this->resumen($u),
            'prospectos' => $this->prospectos($get, $u),
            'prospecto' => $this->prospecto($id, $u, $ok),
            'tandas' => $this->tandas($u, $ok),
            'tanda' => $this->tanda((string) ($get['t'] ?? ''), $u, $ok),
            'calendario' => $this->calendario((string) ($get['mes'] ?? '')),
            'plantillas' => $this->plantillas($u, $ok),
            'bases' => $this->bases(trim((string) ($get['q'] ?? ''))),
            'historial' => $this->historial(mb_strtolower(trim((string) ($get['correo'] ?? '')))),
            'importar' => $this->importarVista(),
        };
    }

    /** Bloque para el inicio del panel: tandas por aprobar y seguimientos del día. */
    public function bloqueInicio(array $u): string
    {
        if (!Permisos::tiene($u, 'prospeccion')) {
            return '';
        }
        $por = array_filter($this->d->tandas(), static fn(array $t): bool => (int) $t['por_aprobar'] > 0);
        $seg = $this->d->seguimientos($this->hoy, 10);
        if (!$por && !$seg) {
            return '';
        }
        $h = '<div class="cabecera"><h2>Prospección</h2><a href="?vista=prospeccion">Ver prospección</a></div>';
        if ($por) {
            $h .= '<p class="alerta">' . count($por) . ' tanda' . (count($por) === 1 ? '' : 's') . ' de prospección esperando aprobación. <a href="?vista=tandas">Revisar</a></p>';
        }
        return $h . ($seg ? $this->tablaSeguimientos($seg) : '');
    }

    private function resumen(array $u): array
    {
        $c = $this->d->conteos();
        $conv = $c['respondio'] + $c['interesado'] + $c['reunion'];
        $cuerpo = $this->subnav('prospeccion') . '<div class="cifras">'
            . '<div><b>' . $c['nuevo'] . '</b><span>Sin contactar</span></div>'
            . '<div><b>' . $c['contactado'] . '</b><span>Contactados sin respuesta</span></div>'
            . '<div' . ($conv ? ' class="verde"' : '') . '><b>' . $conv . '</b><span>En conversación</span></div>'
            . '<div><b>' . $c['cliente'] . '</b><span>Clientes</span></div>'
            . '<div><b>' . $c['suscritos'] . '</b><span>Suscritos desde prospección</span></div>'
            . '<div><b>' . ($c['no_contactar'] + $c['rebotado'] + $c['no_interesado']) . '</b><span>Cerrados (no, baja o inválido)</span></div></div>';
        $cuerpo .= $this->estadoCalentamiento();
        $por = array_filter($this->d->tandas(), static fn(array $t): bool => (int) $t['por_aprobar'] > 0);
        if ($por) {
            $cuerpo .= '<div class="cabecera"><h2>Tandas por aprobar</h2><a href="?vista=tandas">Tandas y envíos</a></div>' . $this->tablaTandas($por);
        }
        $cuerpo .= '<div class="cabecera"><h2>Seguimientos para hoy o vencidos</h2><a href="?vista=prospectos&amp;seguimiento=vencidos">Ver todos</a></div>';
        $seg = $this->d->seguimientos($this->hoy, 30);
        $cuerpo .= $seg ? $this->tablaSeguimientos($seg) : '<p class="vacio">No hay seguimientos pendientes. Cuando alguien responda con interés, ponle fecha de seguimiento en su ficha.</p>';
        return self::r('Prospección', $cuerpo);
    }

    private function estadoCalentamiento(): string
    {
        $k = ProspeccionEnvio::cupo($this->d, $this->ahora);
        $auto = $this->envio->automatico();
        $primero = $this->d->primerEnvio();
        return '<div class="ficha"><div><h2>Calentamiento del buzón info@tegia-legal.com</h2>'
            . '<p class="sub">Adaptado del plan de la campaña RIT: 1 a 1, poco volumen al principio y nunca más de un correo comercial por semana a cada dirección.</p><dl>'
            . '<dt>Semana</dt><dd>' . ($primero === null ? 'Aún no empieza (empieza con el primer correo enviado)' : (int) $k['semana']) . '</dd>'
            . '<dt>Cupo de hoy</dt><dd>' . (int) $k['enviados_hoy'] . ' de ' . (int) $k['cupo'] . ' enviados</dd>'
            . '<dt>Rebotes (7 días)</dt><dd>' . number_format($k['rebote'] * 100, 1, ',', '.') . ' %</dd>'
            . '<dt>Envío</dt><dd>' . ($auto ? 'Automático desde el servidor (solo tandas aprobadas)' : 'Manual: nada sale solo. Cada correo aprobado se envía desde info@tegia-legal.com y se marca como enviado.') . '</dd></dl>'
            . ($k['alerta'] !== '' ? '<p class="alerta">' . self::e($k['alerta']) . '</p>' : '') . '</div>'
            . '<div><h3 class="sin-margen">Plan</h3><table><tbody>'
            . implode('', array_map(static fn(int $i, int $n): string => '<tr><td>Semana ' . ($i + 1) . ($i === count(ProspeccionEnvio::CUPOS) - 1 ? ' en adelante' : '') . '</td><td class="num">' . $n . ' al día</td></tr>',
                array_keys(ProspeccionEnvio::CUPOS), ProspeccionEnvio::CUPOS))
            . '</tbody></table><p class="sub">Solo sube si los rebotes siguen bajo el 3 %. Por encima del 5 % se pausa.</p></div></div>';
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
        $tabla = $filas === '' ? '<p class="vacio">' . ($conteos['nuevo'] + $conteos['contactado'] === 0 && $f['q'] === '' ? 'Todavía no hay prospectos. Importa la base de la Cámara de Comercio en <a href="?vista=importar">Importar</a>.' : 'Ningún prospecto coincide.') . '</p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Empresa</th><th scope="col">Estado</th><th scope="col">Enviados / recibidos</th><th scope="col">Último contacto</th><th scope="col">Seguimiento</th><th scope="col">Responsable</th></tr></thead><tbody>'
            . $filas . '</tbody></table></div>';
        $paginas = '';
        if ($res['total'] > self::PAGINA) {
            $base = '?' . http_build_query(['vista' => 'prospectos'] + array_filter($f, static fn($v): bool => $v !== ''));
            $paginas = '<p class="sub">' . number_format($res['total'], 0, ',', '.') . ' prospectos · página ' . ($pag + 1) . ' de ' . (int) ceil($res['total'] / self::PAGINA) . ' '
                . ($pag > 0 ? '<a href="' . self::e($base . '&p=' . ($pag - 1)) . '">← Anterior</a> ' : '')
                . (($pag + 1) * self::PAGINA < $res['total'] ? '<a href="' . self::e($base . '&p=' . ($pag + 1)) . '">Siguiente →</a>' : '') . '</p>';
        }
        $nuevo = '<details class="desplegable"><summary>Agregar un prospecto a mano</summary>' . $this->formProspecto(null, $u) . '</details>';
        return self::r('Prospectos', $this->subnav('prospectos') . $chips . $buscar . $tabla . $paginas . $nuevo);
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
            'rebote' => 'Rebote registrado: el correo quedó como inválido y no se le enviará nada más.'];
        $cuerpo = '<p><a href="?vista=prospectos" class="volver">← Prospectos</a></p>'
            . ($ok !== '' ? '<p class="' . ($ok === 'suprimido' ? 'alerta' : 'ok') . '" role="status">' . self::e($avisos[$ok] ?? 'Cambios guardados.') . '</p>' : '')
            . '<div class="ficha"><div><p class="sub">Prospecto #' . $id . ' · ' . self::e(ProspeccionDatos::ORIGENES[$p['origen']] ?? (string) $p['origen'])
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

    private function tandas(array $u, string $ok): array
    {
        $avisos = ['cancelada' => 'Tanda cancelada: no saldrá ninguno de sus correos.', 'enviado' => 'Marcado como enviado.', 'cancelado' => 'Correo cancelado.'];
        $cuerpo = $this->subnav('tandas') . ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '');
        if (!$this->envio->automatico()) {
            $cuerpo .= $this->colaManual();
        }
        $cuerpo .= '<div class="cabecera"><h2>Preparar una tanda</h2></div>' . $this->formTanda();
        $t = $this->d->tandas();
        $cuerpo .= '<div class="cabecera"><h2>Tandas</h2></div>' . ($t ? $this->tablaTandas($t) : '<p class="vacio">Todavía no hay tandas.</p>');
        return self::r('Tandas y envíos', $cuerpo);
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
        $avisos = ['creada' => 'Tanda preparada. Revisa el texto y la lista: no sale nada hasta que la administradora la apruebe.', 'aprobada' => 'Tanda aprobada.'];
        $cuerpo = '<p><a href="?vista=tandas" class="volver">← Tandas</a></p>' . ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '');
        $muestra = $items[0];
        $texto = $this->envio->texto($muestra);
        $cuerpo .= '<div class="ficha"><div><p class="sub">Así llega el primero (' . self::e((string) $muestra['correo']) . ')</p>'
            . '<dl><dt>De</dt><dd>' . self::e((string) ($this->cfg['prospeccion_nombre'] ?? 'María Camila Ramírez Gómez')) . ' &lt;' . self::e((string) ($this->cfg['prospeccion_remitente'] ?? 'info@tegia-legal.com')) . '&gt;</dd>'
            . '<dt>Responder a</dt><dd>' . self::e((string) ($this->cfg['prospeccion_responder_a'] ?? 'info@tegialegal.com')) . '</dd>'
            . '<dt>Asunto</dt><dd>' . self::e((string) $muestra['asunto']) . '</dd></dl>'
            . '<div class="relato correo">' . nl2br(self::e(trim($texto) . ProspeccionEnvio::pieTexto($this->cfg, (string) (($this->d->prospecto((int) $muestra['prospecto_id']) ?? [])['origen'] ?? 'camara')))) . '</div></div><div class="columna">';
        if ($por > 0) {
            $cuerpo .= Permisos::esAdmin($u)
                ? '<form method="post" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="tanda_aprobar"><input type="hidden" name="tanda" value="' . self::e($t) . '">'
                    . '<p class="sin-margen"><b>' . $por . '</b> correos esperan tu aprobación.</p>'
                    . '<label class="check"><input type="checkbox" name="confirmo" value="1" required> Revisé el texto y la lista, y apruebo que se envíen 1 a 1 en las horas indicadas.</label>'
                    . '<button type="submit">Aprobar tanda</button>'
                    . ($this->envio->automatico() ? '' : '<p class="sub">El envío automático está apagado: al aprobar, los correos aparecen en "Para enviar hoy" el día que les toca.</p>') . '</form>'
                : '<p class="alerta">Esta tanda espera la aprobación de la administradora.</p>';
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
                . '<td>' . self::estadoEnvio((string) $c['estado']) . '</td></tr>';
        }
        $cuerpo .= '<div class="cabecera"><h2>' . count($items) . ' correos · ' . self::e(self::nombrePlantilla((string) $items[0]['tipo'])) . '</h2></div>'
            . '<div class="tabla"><table><thead><tr><th scope="col">Hora</th><th scope="col">Para</th><th scope="col">Estado</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        return self::r('Tanda del ' . self::fecha(self::localYmd((string) $items[0]['programado_en'])), $cuerpo);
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

    private function plantillas(array $u, string $ok): array
    {
        $cuerpo = $this->subnav('plantillas') . ($ok !== '' ? '<p class="ok" role="status">' . ($ok === 'aprobada' ? 'Plantilla aprobada.' : 'Plantilla guardada como borrador: necesita aprobación antes de usarse.') . '</p>' : '')
            . '<p class="lead">Las tandas solo pueden usar plantillas aprobadas. Puedes usar <code>{{empresa}}</code>, <code>{{contacto}}</code> y <code>{{ciudad}}</code>. '
            . 'La firma y la línea del origen del dato se agregan siempre al final y no se pueden quitar.</p>';
        $ejemplo = ['empresa' => 'Ejemplo S.A.S.', 'contacto' => 'Ana Pérez', 'ciudad' => 'Envigado'];
        foreach ($this->d->plantillas() as $p) {
            $aprobada = $p['estado'] === 'aprobada';
            $cuerpo .= '<div class="cabecera"><h2>' . self::e((string) $p['nombre']) . '</h2><span class="estado ' . ($aprobada ? 'k-en_curso' : 'e-en_revision') . '">' . ($aprobada ? 'Aprobada' : 'Borrador') . '</span></div>'
                . '<div class="ficha"><div><p class="sub">Asunto</p><p class="sin-margen"><b>' . self::e(ProspeccionEnvio::renderizar((string) $p['asunto'], $ejemplo)) . '</b></p>'
                . '<div class="relato correo">' . nl2br(self::e(ProspeccionEnvio::renderizar((string) $p['cuerpo'], $ejemplo) . ProspeccionEnvio::pieTexto($this->cfg, 'camara'))) . '</div>'
                . ($aprobada && $p['aprobada_en'] ? '<p class="sub">Aprobada el ' . self::local((string) $p['aprobada_en']) . ($p['aprobada_por_nombre'] ? ' por ' . self::e((string) $p['aprobada_por_nombre']) : '') . '</p>' : '')
                . '</div><div class="columna">'
                . (!$aprobada && Permisos::esAdmin($u) ? '<form method="post" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="plantilla_aprobar"><input type="hidden" name="id" value="' . (int) $p['id'] . '">'
                    . '<label class="check"><input type="checkbox" name="confirmo" value="1" required> Revisé el texto y lo apruebo.</label><button type="submit">Aprobar</button></form>' : '')
                . '<details class="desplegable lateral"><summary>Editar</summary><form method="post" class="tarjeta-form lateral">' . $this->campoCsrf()
                . '<input type="hidden" name="accion" value="plantilla_guardar"><input type="hidden" name="id" value="' . (int) $p['id'] . '">'
                . '<label for="pa' . (int) $p['id'] . '">Asunto</label><input id="pa' . (int) $p['id'] . '" name="asunto" maxlength="200" required value="' . self::e((string) $p['asunto']) . '">'
                . '<label for="pc' . (int) $p['id'] . '">Texto</label><textarea id="pc' . (int) $p['id'] . '" name="cuerpo" rows="14" maxlength="5000" required>' . self::e((string) $p['cuerpo']) . '</textarea>'
                . '<p class="sub">Al guardar, la plantilla vuelve a borrador.</p><button type="submit">Guardar</button></form></details></div></div>';
        }
        return self::r('Plantillas de prospección', $cuerpo);
    }

    private function bases(string $q): array
    {
        $q = mb_substr($q, 0, 80);
        $c = $this->d->conteos();
        $camara = array_sum(array_intersect_key($c, ProspeccionDatos::ESTADOS));
        $cuerpo = $this->subnav('bases') . '<div class="cifras"><div><b>' . $camara . '</b><span>Correos en la base de prospección</span></div>';
        $subs = $this->d->suscriptores($q);
        $cuerpo .= '<div><b>' . count($subs) . '</b><span>Suscriptores del sitio' . ($q !== '' ? ' (filtrados)' : '') . '</span></div></div>'
            . '<form method="get" class="buscar"><input type="hidden" name="vista" value="historial"><label for="hc" class="oculto">Correo</label>'
            . '<input id="hc" name="correo" type="search" placeholder="Escribe un correo para ver todo lo que ha recibido"><button type="submit">Ver historial</button></form>'
            . '<div class="cabecera"><h2>Base de la Cámara de Comercio</h2><a href="?vista=prospectos">Ver prospectos</a></div>';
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
        return self::r('Bases y historial', $cuerpo);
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
        $cuerpo .= '<div class="cabecera"><h2>Prospección</h2>' . ($p ? '<a href="?vista=prospecto&amp;id=' . (int) $p['id'] . '">' . self::e((string) $p['empresa']) . '</a>' : '') . '</div>'
            . ($p || $com ? $this->lineaTiempo($com, $p) : '<p class="vacio">Este correo no está en la base de prospección.</p>');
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
        $cuerpo = $this->subnav('importar')
            . '<p class="lead">Sube la base en formato CSV (en Excel: Archivo → Guardar como → CSV UTF-8). Se reconocen columnas como razón social, NIT, correo electrónico comercial, representante legal, teléfono, municipio y CIIU. '
            . 'Los correos repetidos no se duplican, y quien se dio de baja en el sitio queda como "No contactar".</p>'
            . '<p class="alerta">Importar no envía nada. Los correos solo salen en tandas que la administradora aprueba, 1 a 1, en el horario de la Ley 2300 y con el cupo del calentamiento.</p>'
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
            'prospecto_rebote', 'tanda_preparar', 'tanda_aprobar', 'tanda_cancelar', 'comunicacion_enviada', 'comunicacion_cancelar', 'plantilla_guardar', 'plantilla_aprobar'];
        if (!in_array($accion, $acciones, true)) {
            return null;
        }
        if (!Permisos::tiene($u, 'prospeccion')) {
            return self::r('Sin acceso', '<p>No tienes permiso para la prospección.</p>', 403);
        }
        if (in_array($accion, ['tanda_aprobar', 'plantilla_aprobar'], true) && !Permisos::esAdmin($u)) {
            return self::r('Sin acceso', '<p>Solo la administradora puede aprobar.</p>', 403);
        }
        return match ($accion) {
            'prospectos_importar' => $this->importar($post, $u, $archivos['archivo'] ?? null),
            'prospecto_crear', 'prospecto_guardar' => $this->guardarProspecto($accion === 'prospecto_guardar' ? self::id($post, 'id') : null, $post, $u),
            'prospecto_estado' => $this->cambiarEstado($post),
            'prospecto_registro' => $this->registrarContacto($post, $u),
            'prospecto_suscribir' => $this->suscribirConRespuesta($post, $u),
            'prospecto_cliente' => $this->convertir($post, $u),
            'prospecto_rebote' => $this->rebote($post, $u),
            'tanda_preparar' => $this->prepararTanda($post, $u),
            'tanda_aprobar' => $this->aprobarTanda($post, $u),
            'tanda_cancelar' => $this->cancelarTanda($post),
            'comunicacion_enviada' => $this->marcarEnviada($post, $u),
            'comunicacion_cancelar' => $this->cancelarComunicacion($post),
            'plantilla_guardar' => $this->guardarPlantilla($post),
            'plantilla_aprobar' => $this->aprobarPlantilla($post, $u),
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
        $cuerpo = $this->subnav('importar') . '<p class="ok" role="status">Importación terminada. No se envió nada.</p><div class="cifras">'
            . '<div><b>' . $r['nuevos'] . '</b><span>Prospectos nuevos</span></div><div><b>' . $r['duplicados'] . '</b><span>Ya estaban (no se duplicaron)</span></div>'
            . '<div><b>' . $r['invalidos'] . '</b><span>Sin correo o empresa válidos</span></div><div><b>' . $csv['omitidos'] . '</b><span>Personas naturales omitidas</span></div>'
            . '<div><b>' . $r['ya_suscritos'] . '</b><span>Ya suscritos en el sitio</span></div><div><b>' . $r['no_contactar'] . '</b><span>Se dieron de baja: no contactar</span></div></div>'
            . '<h3>Columnas que se usaron</h3><ul class="lista">' . $cols . '</ul>'
            . '<p><a href="?vista=prospectos&amp;lote=' . rawurlencode($lote) . '">Ver los prospectos importados</a></p>';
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

    private function prepararTanda(array $post, array $u): array
    {
        $clave = (string) ($post['plantilla'] ?? '');
        $pl = $this->d->plantilla($clave);
        if ($pl === null || $pl['estado'] !== 'aprobada') {
            return self::r('Plantilla sin aprobar', '<p>Esa plantilla no está aprobada. La administradora debe aprobarla en <a href="?vista=plantillas">Plantillas</a>.</p>', 400);
        }
        $fecha = self::fechaValida((string) ($post['fecha'] ?? ''));
        $pedido = max(0, min(500, (int) ($post['cantidad'] ?? 0)));
        $z = new DateTimeZone(self::ZONA);
        $utc = new DateTimeZone('UTC');
        if ($fecha === null || $fecha < $this->hoy || $pedido === 0) {
            return self::r('Datos no válidos', '<p>Revisa la fecha (hoy o después) y la cantidad. Usa el botón Atrás del navegador.</p>', 400);
        }
        $dia = new DateTimeImmutable($fecha, $z);
        [$abre] = Calendario::ventana((int) $dia->format('N'));
        if ($abre === null || in_array($fecha, Calendario::festivos((int) $dia->format('Y')), true)) {
            return self::r('Día sin envíos', '<p>Ese día es domingo o festivo: la Ley 2300 no permite enviar. Elige otro día.</p>', 400);
        }
        // Ventana de la tanda: 9:00 a 17:30 entre semana y 9:00 a 14:30 el sábado (dentro del horario legal, con margen).
        $inicio = $dia->setTime(9, 0);
        $finVentana = $dia->format('N') === '6' ? $dia->setTime(14, 30) : $dia->setTime(17, 30);
        $minimo = $this->ahora->setTimezone($z)->modify('+15 minutes');
        if ($inicio < $minimo) {
            $inicio = $minimo;
        }
        if ($inicio >= $finVentana) {
            return self::r('Sin horario', '<p>Para ese día ya no queda horario de envío. Elige otro día.</p>', 400);
        }
        $k = ProspeccionEnvio::cupo($this->d, $dia->setTime(9, 0) > $this->ahora->setTimezone($z) ? $dia->setTime(9, 0) : $this->ahora);
        $desdeUtc = $dia->setTimezone($utc)->format('Y-m-d H:i:s');
        $hastaUtc = $dia->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $libre = max(0, $k['cupo'] - $this->d->enviados($desdeUtc, $hastaUtc) - $this->d->agendados($desdeUtc, $hastaUtc));
        $n = min($pedido, $libre);
        if ($n === 0) {
            return self::r('Sin cupo', '<p>Ese día ya está completo según el cupo del calentamiento (' . (int) $k['cupo'] . ' al día).'
                . ($k['alerta'] !== '' ? ' ' . self::e($k['alerta']) : '') . ' Elige otro día.</p>', 400);
        }
        // Seguimientos: a quien recibió el anterior hasta el final del día de hace 7 días; al enviar se verifica la semana exacta.
        $hace7 = $dia->modify('+1 day')->modify('-7 days')->setTimezone($utc)->format('Y-m-d H:i:s');
        $lista = $this->d->candidatos($clave, $n, $hace7, self::texto($post, 'lote', 40) ?: null);
        if (!$lista) {
            return self::r('Nadie para esta tanda', '<p>No hay prospectos que cumplan las condiciones para "' . self::e((string) $pl['nombre']) . '"'
                . ($clave === 'primer_contacto' ? ' (sin contactar, sin suscripción y sin correos pendientes).' : ' (contactados sin respuesta, con el último correo hace 7 días o más).') . '</p><p><a href="?vista=tandas">Volver</a></p>', 400);
        }
        $paso = max(240, intdiv($finVentana->getTimestamp() - $inicio->getTimestamp(), count($lista)));
        $tanda = 'T' . str_replace('-', '', $fecha) . '-' . bin2hex(random_bytes(3));
        foreach (array_values($lista) as $i => $p) {
            $hora = $inicio->modify('+' . ($i * $paso + random_int(0, min(180, intdiv($paso, 3)))) . ' seconds');
            if ($hora >= $finVentana) {
                $hora = $finVentana->modify('-' . random_int(60, 300) . ' seconds');
            }
            $this->d->registrar(['prospecto_id' => (int) $p['id'], 'correo' => (string) $p['correo'], 'direccion' => 'enviado', 'tipo' => $clave, 'comercial' => 1,
                'asunto' => mb_substr(ProspeccionEnvio::renderizar((string) $pl['asunto'], $p), 0, 250), 'plantilla_id' => (int) $pl['id'], 'estado' => 'por_aprobar', 'tanda' => $tanda,
                'programado_en' => $hora->setTimezone($utc)->format('Y-m-d H:i:s'), 'texto_cifrado' => $this->cif->cifrar(ProspeccionEnvio::renderizar((string) $pl['cuerpo'], $p)),
                'usuario_id' => (int) $u['id'], 'creado_en' => $this->f()]);
        }
        ($this->registrar)('preparar_tanda', null);
        return ['redirigir' => '?vista=tanda&t=' . $tanda . '&ok=creada'];
    }

    private function aprobarTanda(array $post, array $u): array
    {
        $t = (string) ($post['tanda'] ?? '');
        if (preg_match('/^T[0-9]{8}-[a-f0-9]{6}$/', $t) !== 1 || ($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Marca la casilla de confirmación para aprobar la tanda.</p>', 400);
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
        $this->d->cancelarTanda($t);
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
        $v = $this->envio->verificar($c + ['estado_prospecto' => $p['estado'] ?? '', 'contacto_id' => $p['contacto_id'] ?? null, 'cliente_id' => $p['cliente_id'] ?? null], $this->ahora);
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

    private function guardarPlantilla(array $post): array
    {
        $p = ($id = self::id($post, 'id')) ? $this->d->plantillaPorId($id) : null;
        $asunto = self::texto($post, 'asunto', 200);
        $cuerpo = self::texto($post, 'cuerpo', 5000);
        if ($p === null || $asunto === '' || $cuerpo === '') {
            return self::r('Datos no válidos', '<p>El asunto y el texto son obligatorios.</p>', 400);
        }
        if ($asunto !== $p['asunto'] || $cuerpo !== $p['cuerpo']) {
            $this->d->guardarPlantilla((int) $id, $asunto, $cuerpo, $this->f());
            ($this->registrar)('cambio_plantilla', 'plantilla:' . $id);
        }
        return ['redirigir' => '?vista=plantillas&ok=1'];
    }

    private function aprobarPlantilla(array $post, array $u): array
    {
        $p = ($id = self::id($post, 'id')) ? $this->d->plantillaPorId($id) : null;
        if ($p === null || ($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Marca la casilla para aprobar.</p>', 400);
        }
        $this->d->aprobarPlantilla((int) $id, (int) $u['id'], $this->f());
        ($this->registrar)('aprobar_plantilla', 'plantilla:' . $id);
        return ['redirigir' => '?vista=plantillas&ok=aprobada'];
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
        $t = ['prospeccion' => 'Resumen', 'prospectos' => 'Prospectos', 'tandas' => 'Tandas y envíos', 'calendario' => 'Calendario', 'plantillas' => 'Plantillas',
            'bases' => 'Bases y historial', 'importar' => 'Importar'];
        $h = '<nav class="filtros subnav" aria-label="Prospección">';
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

    private function formTanda(): string
    {
        $o = '';
        foreach ($this->d->plantillas() as $p) {
            $o .= '<option value="' . self::e((string) $p['clave']) . '"' . ($p['estado'] === 'aprobada' ? '' : ' disabled') . '>' . self::e((string) $p['nombre']) . ($p['estado'] === 'aprobada' ? '' : ' (sin aprobar)') . '</option>';
        }
        $lotes = '<option value="">Todas las bases</option>';
        foreach ($this->d->lotes() as $l) {
            $lotes .= '<option value="' . self::e((string) $l['lote']) . '">' . self::e(self::nombreLote($l)) . '</option>';
        }
        $k = ProspeccionEnvio::cupo($this->d, $this->ahora);
        $manana = Calendario::siguientePermitido($this->ahora->setTimezone(new DateTimeZone(self::ZONA))->modify('+1 day')->setTime(9, 0));
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="tanda_preparar">'
            . '<div class="fila"><div><label for="t-pl">Plantilla</label><select id="t-pl" name="plantilla">' . $o . '</select></div>'
            . '<div><label for="t-fecha">Día de envío</label><input id="t-fecha" name="fecha" type="date" min="' . $this->hoy . '" value="' . self::localYmd($manana->format('Y-m-d H:i:s')) . '" required></div>'
            . '<div><label for="t-n">Cantidad</label><input id="t-n" name="cantidad" type="number" min="1" max="' . max(1, (int) $k['cupo']) . '" value="' . max(1, (int) $k['cupo']) . '" required></div></div>'
            . '<label for="t-lote">Base</label><select id="t-lote" name="lote">' . $lotes . '</select>'
            . '<p class="sub">Cupo actual: ' . (int) $k['cupo'] . ' al día. Los correos se reparten de 9:00 a. m. a 5:30 p. m. (sábados hasta 2:30 p. m.). '
            . 'El primer contacto va a quien no se ha contactado; los seguimientos, a quien no respondió y recibió el anterior hace 7 días o más.</p>'
            . '<button type="submit">Preparar tanda (queda por aprobar)</button></form>';
    }

    private function tablaTandas(array $t): string
    {
        $filas = '';
        foreach ($t as $x) {
            $estado = (int) $x['por_aprobar'] > 0 ? '<span class="estado e-nueva">Por aprobar</span>'
                : ((int) $x['programados'] > 0 ? '<span class="estado e-en_revision">Programada</span>' : ((int) $x['enviados'] > 0 ? '<span class="estado k-en_curso">Enviada</span>' : '<span class="estado e-descartada">Cancelada</span>'));
            $filas .= '<tr><td><a href="?vista=tanda&amp;t=' . self::e((string) $x['tanda']) . '">' . self::fecha(self::localYmd((string) $x['desde'])) . '</a><span class="sub">' . self::e(self::nombrePlantilla((string) $x['tipo'])) . '</span></td>'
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
        return '<div class="tabla"><table><thead><tr><th scope="col">Fecha</th><th scope="col">Prospecto</th><th scope="col">Estado</th><th scope="col">Responsable</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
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
                $c['direccion'] === 'enviado' => 'Correo de prospección: ' . self::nombrePlantilla((string) $c['tipo']) . ' · ' . self::nombreEnvio((string) $c['estado']),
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

    private static function estadoEnvio(string $e): string
    {
        $clase = ['por_aprobar' => 'e-nueva', 'programado' => 'e-en_revision', 'enviado' => 'k-en_curso', 'fallido' => 'e-nueva', 'cancelado' => 'e-descartada'][$e] ?? '';
        return '<span class="estado ' . $clase . '">' . self::e(self::nombreEnvio($e)) . '</span>';
    }

    private static function nombreEnvio(string $e): string
    {
        return ['por_aprobar' => 'Por aprobar', 'programado' => 'Aprobado, programado', 'enviado' => 'Enviado', 'fallido' => 'Falló', 'cancelado' => 'Cancelado'][$e] ?? $e;
    }

    private static function nombrePlantilla(string $c): string
    {
        return ['primer_contacto' => 'Primer contacto', 'seguimiento_1' => 'Seguimiento 1', 'seguimiento_2' => 'Seguimiento 2'][$c] ?? $c;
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
