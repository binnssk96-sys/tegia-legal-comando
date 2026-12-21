<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Aprobaciones: la bandeja donde caen los borradores de los agentes de IA (correos, publicaciones, respuestas, informes),
 * las solicitudes "Pedir a la IA" y las llaves de los agentes. La administradora (o quien tenga el permiso "aprobar") aprueba o descarta; solo la administradora crea llaves;
 * quien tenga el permiso del CRM puede ver, pedir cambios y pedir borradores. Nada se envía desde aquí: aprobar un correo
 * lo agrega a un flujo (que sigue necesitando su aprobación) y aprobar una publicación la deja lista para copiar.
 */
final class Bandeja
{
    public const VISTAS = ['aprobaciones', 'aprobacion'];
    private const ZONA = 'America/Bogota';
    /** canal del filtro => [nombre, canales] */
    private const CANALES_FILTRO = ['todo' => ['Todo', []], 'correos' => ['Correos', ['correo']], 'redes' => ['Redes sociales', ['instagram', 'facebook', 'linkedin']]];

    private const FILTROS = ['pendiente' => ['Por revisar', ['pendiente']], 'cambios' => ['Con cambios pedidos', ['cambios']],
        'aprobados' => ['Aprobados', ['aprobado', 'publicado']], 'archivo' => ['Archivo', ['descartado', 'leido', 'reemplazado']]];

    /** @var callable(string,?string):void */
    private $registrar;

    public function __construct(private BandejaDatos $b, private ProspeccionDatos $pd, private array $cfg, private DateTimeImmutable $ahora,
        callable $registrar, private string $csrf)
    {
        $this->registrar = $registrar;
    }

    public static function puedeVer(array $u): bool
    {
        return Permisos::tiene($u, 'prospeccion');
    }

    // =====================================================================
    // Vistas
    // =====================================================================

    /** @return array{titulo:string,cuerpo:string,codigo:int}|null */
    public function vista(string $vista, array $get, array $u): ?array
    {
        if (!in_array($vista, self::VISTAS, true)) {
            return null;
        }
        if (!self::puedeVer($u)) {
            return self::r('Sin acceso', '<p>No tienes permiso para ver esto. Si lo necesitas, pídeselo a la administradora.</p>', 403);
        }
        $ok = (string) ($get['ok'] ?? '');
        return $vista === 'aprobacion' ? $this->detalle(isset($get['id']) && ctype_digit((string) $get['id']) ? (int) $get['id'] : 0, $u, $ok)
            : $this->lista((string) ($get['estado'] ?? 'pendiente'), $u, $ok, isset($get['flujo']) && ctype_digit((string) $get['flujo']) ? (int) $get['flujo'] : null,
                (string) ($get['canal'] ?? 'todo'));
    }

    /**
     * Aviso diario por correo (lo llama el cron cada 10 minutos): una vez al día, entre 8:00 y 18:00 de Colombia,
     * si hay borradores por revisar. Devuelve true si envió.
     */
    public static function avisoDiario(BandejaDatos $b, Correo $correo, array $cfg, DateTimeImmutable $ahora): bool
    {
        $local = $ahora->setTimezone(new DateTimeZone(self::ZONA));
        $hora = (int) $local->format('G');
        $hoy = $local->format('Y-m-d');
        if ($hora < 8 || $hora >= 18 || $b->marca('aviso_bandeja') === $hoy || ($n = $b->porRevisar()) === 0 || (string) ($cfg['panel_correo'] ?? '') === '') {
            return false;
        }
        $b->fijarMarca('aviso_bandeja', $hoy, $ahora->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $enlace = rtrim((string) ($cfg['url_panel'] ?? 'https://www.tegialegal.com/panel/'), '/') . '/?vista=aprobaciones';
        return $correo->avisoBandeja((string) $cfg['panel_correo'], (string) ($cfg['panel_nombre'] ?? ''), $n, $enlace);
    }

    /** Aviso para el inicio del panel. */
    public function bloqueInicio(array $u): string
    {
        if (!self::puedeVer($u) || ($n = $this->b->porRevisar()) === 0) {
            return '';
        }
        return '<p class="alerta">' . self::n($n, 'borrador de los agentes espera', 'borradores de los agentes esperan') . ' tu revisión. <a href="?vista=aprobaciones">Revisar</a></p>';
    }

    private function lista(string $filtro, array $u, string $ok, ?int $flujo = null, string $canal = 'todo'): array
    {
        $filtro = isset(self::FILTROS[$filtro]) ? $filtro : 'pendiente';
        $canal = isset(self::CANALES_FILTRO[$canal]) ? $canal : 'todo';
        $c = $this->b->conteos();
        $avisos = ['aprobado' => 'Aprobado.', 'descartado' => 'Descartado.', 'cambios' => 'Listo: el agente lo rehace en su próximo turno y te llega la versión nueva.',
            'solicitud' => 'Solicitud enviada. El agente la responde en su próximo turno y el borrador te llega aquí.', 'cancelada' => 'Solicitud cancelada.',
            'revocada' => 'Llave revocada: ese agente ya no puede conectarse.', 'leido' => 'Marcado como leído.', 'publicado' => 'Marcado como publicado.'];
        $cuerpo = ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '')
            . '<p class="lead">Aquí llega todo lo que preparan los agentes: correos para los flujos del CRM, publicaciones para redes, respuestas e informes. '
            . 'Nada se envía ni se publica sin que lo apruebes.</p>'
            . '<div class="cifras cuatro"><div' . ($c['pendiente'] ? ' class="rojo"' : '') . '><b>' . $c['pendiente'] . '</b><span>Por revisar</span></div>'
            . '<div><b>' . $c['cambios'] . '</b><span>Con cambios pedidos</span></div><div class="verde"><b>' . ($c['aprobado'] + $c['publicado']) . '</b><span>Aprobados</span></div>'
            . '<div><b>' . count($this->b->solicitudes('abierta')) . '</b><span>Pedidos a la IA en cola</span></div></div>';
        $cuerpo .= '<nav class="filtros" aria-label="Estado">';
        foreach (self::FILTROS as $k => [$nombre]) {
            $cuerpo .= '<a href="?vista=aprobaciones&amp;estado=' . $k . ($canal !== 'todo' ? '&amp;canal=' . $canal : '') . '"' . ($k === $filtro ? ' aria-current="page"' : '') . '>' . $nombre . '</a>';
        }
        $cuerpo .= '</nav><nav class="filtros canales" aria-label="Canal">';
        foreach (self::CANALES_FILTRO as $k => [$nombre]) {
            $cuerpo .= '<a href="?vista=aprobaciones&amp;estado=' . $filtro . ($k !== 'todo' ? '&amp;canal=' . $k : '') . '"' . ($k === $canal ? ' aria-current="page"' : '') . '>' . $nombre . '</a>';
        }
        $cuerpo .= '</nav>';
        $lista = $this->b->lista(self::FILTROS[$filtro][1], 100, self::CANALES_FILTRO[$canal][1]);
        if (!$lista) {
            $cuerpo .= '<p class="vacio">' . ($filtro === 'pendiente' ? 'No hay nada por revisar. Cuando un agente prepare algo, aparece aquí.' : 'No hay nada en esta lista.') . '</p>';
        } else {
            $cuerpo .= '<div class="tarjetas">';
            foreach ($lista as $x) {
                $cuerpo .= '<a class="tarjeta" href="?vista=aprobacion&amp;id=' . (int) $x['id'] . '"><span class="tarjeta-cab"><b>' . self::e((string) $x['titulo']) . '</b>'
                    . self::estado((string) $x['estado']) . '</span>'
                    . ($x['asunto'] ? '<span class="sub">Asunto: ' . self::e((string) $x['asunto']) . '</span>' : '')
                    . '<span class="datos"><span>' . self::e(BandejaDatos::TIPOS[$x['tipo']] ?? (string) $x['tipo']) . ' · ' . self::e(BandejaDatos::CANALES[$x['canal']] ?? (string) $x['canal']) . '</span>'
                    . '<span>' . self::e((string) $x['agente']) . '</span><span>' . self::local((string) $x['creado_en']) . '</span>'
                    . ($x['fecha_sugerida'] ? '<span class="pend">Para el ' . self::e(self::fechaCorta((string) $x['fecha_sugerida'])) . '</span>' : '') . '</span></a>';
            }
            $cuerpo .= '</div>';
        }
        $cuerpo .= $this->pedir($u, $flujo) . $this->solicitudesAbiertas($u);
        if (Permisos::esAdmin($u)) {
            $cuerpo .= $this->llaves();
        }
        return self::r('Aprobaciones', $cuerpo);
    }

    /** Formulario "Pedir a la IA". */
    private function pedir(array $u, ?int $flujo = null): string
    {
        $tipos = '';
        foreach (['correo' => 'Un correo para un flujo del CRM', 'publicacion' => 'Una publicación para redes', 'otro' => 'Otra cosa (boletín, texto para el sitio…)'] as $k => $n) {
            $tipos .= '<option value="' . $k . '">' . $n . '</option>';
        }
        $canales = '';
        foreach (BandejaDatos::CANALES as $k => $n) {
            if ($k !== 'panel') {
                $canales .= '<option value="' . $k . '">' . $n . '</option>';
            }
        }
        $flujos = '<option value="">Ninguno</option>';
        foreach ($this->pd->flujos() as $f) {
            $flujos .= '<option value="' . (int) $f['id'] . '"' . ($flujo === (int) $f['id'] ? ' selected' : '') . '>' . self::e((string) $f['nombre']) . '</option>';
        }
        return '<details class="desplegable"' . ($flujo !== null ? ' open' : '') . '><summary>Pedir a la IA</summary><form method="post" action="./" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="solicitud_crear">'
            . '<p class="sub">Escribe qué necesitas. El agente lo prepara en su próximo turno (menos de una hora en horario laboral) y el borrador te llega a esta bandeja. '
            . 'No escribas datos de clientes ni de casos.</p>'
            . '<div class="fila"><div><label for="so-tipo">Qué necesitas</label><select id="so-tipo" name="tipo">' . $tipos . '</select></div>'
            . '<div><label for="so-canal">Para dónde</label><select id="so-canal" name="canal">' . $canales . '</select></div></div>'
            . '<label for="so-flujo">Flujo del CRM relacionado (opcional)</label><select id="so-flujo" name="flujo">' . $flujos . '</select>'
            . '<label for="so-pedido">Tu pedido</label><textarea id="so-pedido" name="pedido" rows="4" maxlength="2000" required placeholder="Ej.: Un correo de seguimiento para las empresas interesadas en el RIT, invitándolas a una llamada de 20 minutos."></textarea>'
            . '<button type="submit">Enviar a la IA</button></form></details>';
    }

    private function solicitudesAbiertas(array $u): string
    {
        $s = $this->b->solicitudes('abierta');
        if (!$s) {
            return '';
        }
        $filas = '';
        foreach ($s as $x) {
            $filas .= '<tr><td>' . nl2br(self::e((string) $x['pedido'])) . '<span class="sub">' . self::e(BandejaDatos::TIPOS[$x['tipo']] ?? (string) $x['tipo']) . ' · '
                . self::e(BandejaDatos::CANALES[$x['canal']] ?? (string) $x['canal']) . ($x['flujo_nombre'] ? ' · ' . self::e((string) $x['flujo_nombre']) : '') . '</span></td>'
                . '<td>' . self::e((string) ($x['creado_por_nombre'] ?? '')) . '</td><td class="fecha">' . self::local((string) $x['creado_en']) . '</td><td>'
                . (Permisos::esAdmin($u) || (int) $x['creado_por'] === (int) $u['id'] ? '<form method="post" action="./" class="anular">' . $this->campoCsrf()
                    . '<input type="hidden" name="accion" value="solicitud_cancelar"><input type="hidden" name="id" value="' . (int) $x['id'] . '"><button type="submit" class="secundario">Cancelar</button></form>' : '')
                . '</td></tr>';
        }
        return '<div class="cabecera"><h2>Pedidos a la IA en cola</h2></div><div class="tabla"><table><thead><tr><th scope="col">Pedido</th><th scope="col">Quién</th>'
            . '<th scope="col">Cuándo</th><th scope="col"></th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    private function llaves(): string
    {
        $filas = '';
        foreach ($this->b->llaves() as $k) {
            $filas .= '<tr><td>' . self::e((string) $k['nombre']) . '</td><td class="fecha">' . self::local((string) $k['creada_en']) . '</td>'
                . '<td class="fecha">' . ($k['ultimo_uso'] ? self::local((string) $k['ultimo_uso']) : 'Nunca') . '</td><td>'
                . ($k['revocada_en'] ? '<span class="estado e-descartada">Revocada</span>' : '<form method="post" action="./" class="anular">' . $this->campoCsrf()
                    . '<input type="hidden" name="accion" value="llave_revocar"><input type="hidden" name="id" value="' . (int) $k['id'] . '"><button type="submit" class="secundario">Revocar</button></form>')
                . '</td></tr>';
        }
        return '<div class="cabecera"><h2>Agentes conectados</h2></div>'
            . '<p class="sub">Cada llave permite a los agentes leer cifras generales del CRM (sin nombres, correos ni casos) y dejar borradores aquí. No pueden enviar ni aprobar nada. '
            . 'Si sospechas que una llave se filtró, revócala y crea otra.</p>'
            . ($filas === '' ? '<p class="vacio">Todavía no hay ninguna llave.</p>' : '<div class="tabla"><table><thead><tr><th scope="col">Nombre</th><th scope="col">Creada</th>'
                . '<th scope="col">Último uso</th><th scope="col"></th></tr></thead><tbody>' . $filas . '</tbody></table></div>')
            . '<details class="desplegable"><summary>Crear una llave</summary><form method="post" action="./" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="llave_crear"><label for="ll-nombre">Nombre</label><input id="ll-nombre" name="nombre" maxlength="80" required value="Agentes de Claude">'
            . '<p class="sub">La llave se muestra una sola vez. Pégala únicamente en el formulario seguro que te abre Claude, nunca en el chat ni en un correo.</p>'
            . '<button type="submit">Crear llave</button></form></details>';
    }

    private function detalle(int $id, array $u, string $ok): array
    {
        $x = $id ? $this->b->borrador($id) : null;
        if ($x === null) {
            return self::r('No encontrado', '<p>Ese borrador no existe. <a href="?vista=aprobaciones">Volver</a></p>', 404);
        }
        $admin = Permisos::puedeAprobar($u);
        $esCorreo = $x['tipo'] === 'correo';
        $avisos = ['aprobado' => 'Aprobado.', 'flujo' => 'Aprobado y agregado al flujo como su último correo. Apruébalo en la página del flujo para que empiece a salir.',
            'nuevo' => 'Aprobado. Se creó un flujo nuevo con este correo: revísalo y apruébalo.', 'publicado' => 'Marcado como publicado.'];
        $cuerpo = '<p><a href="?vista=aprobaciones" class="volver">← Aprobaciones</a></p>' . ($ok !== '' ? '<p class="ok" role="status">' . self::e($avisos[$ok] ?? 'Listo.') . '</p>' : '')
            . '<p>' . self::estado((string) $x['estado']) . ' <span class="sub en-linea">' . self::e(BandejaDatos::TIPOS[$x['tipo']] ?? (string) $x['tipo']) . ' · '
            . self::e(BandejaDatos::CANALES[$x['canal']] ?? (string) $x['canal']) . ' · preparado por ' . self::e((string) $x['agente']) . ' el ' . self::local((string) $x['creado_en'])
            . ($x['fecha_sugerida'] ? ' · sugerido para el ' . self::e(self::fechaCorta((string) $x['fecha_sugerida'])) : '')
            . ($x['flujo_nombre'] ? ' · flujo «' . self::e((string) $x['flujo_nombre']) . '»' : '') . '</span></p>';
        if ($x['decidido_en'] && $x['decidido_por_nombre']) {
            $cuerpo .= '<p class="sub">' . self::e(BandejaDatos::ESTADOS[$x['estado']] ?? '') . ' por ' . self::e((string) $x['decidido_por_nombre']) . ' el ' . self::local((string) $x['decidido_en']) . '.</p>';
        }
        if ($x['nota_agente']) {
            $cuerpo .= '<details class="mini" open><summary>Por qué lo propone el agente</summary><p>' . nl2br(self::e((string) $x['nota_agente'])) . '</p></details>';
        }
        if ($x['reemplaza_id']) {
            $ant = $this->b->borrador((int) $x['reemplaza_id']);
            $cuerpo .= '<p class="sub">Versión nueva de <a href="?vista=aprobacion&amp;id=' . (int) $x['reemplaza_id'] . '">un borrador anterior</a>'
                . ($ant && $ant['comentario'] ? '. Pediste: «' . self::e((string) $ant['comentario']) . '»' : '') . '.</p>';
        }
        if ($x['comentario'] && $x['estado'] === 'cambios') {
            $cuerpo .= '<p class="alerta">Pediste: «' . self::e((string) $x['comentario']) . '». El agente lo rehace en su próximo turno.</p>';
        }
        $texto = (string) $x['cuerpo'];
        $ejemplo = ['empresa' => 'Ejemplo S.A.S.', 'contacto' => 'Ana Pérez', 'ciudad' => 'Envigado'];
        $vista = $esCorreo ? '<p><b>Asunto:</b> ' . self::e(ProspeccionEnvio::renderizar((string) $x['asunto'], $ejemplo)) . '</p>'
            . '<div class="relato correo">' . nl2br(self::e(ProspeccionEnvio::renderizar($texto, $ejemplo) . ProspeccionEnvio::pieTexto($this->cfg, 'camara'))) . '</div>'
            . '<p class="sub">Vista previa con una empresa de ejemplo. La firma y la línea del origen del dato se agregan solas.</p>'
            : '<div class="relato" id="texto-bandeja">' . nl2br(self::e($texto)) . '</div>';
        $izq = '<h2>' . ($esCorreo ? 'Así se verá' : 'Texto') . '</h2>' . $vista;
        if ($x['estado'] === 'aprobado' && $x['tipo'] === 'publicacion') {
            $izq .= '<p class="botones"><button type="button" class="secundario" data-copiar="texto-bandeja">Copiar el texto</button></p>';
        }
        $der = '';
        if ($x['estado'] === 'pendiente') {
            $der .= $admin ? $this->formAprobar($x) : '<p class="alerta">La administradora aprueba o descarta. Tú puedes pedir cambios.</p>';
            $der .= '<form method="post" action="./" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="bandeja_cambios"><input type="hidden" name="id" value="' . (int) $x['id'] . '">'
                . '<h3 class="sin-margen">Pedir cambios</h3><label for="bc-com">Qué quieres que cambie</label><textarea id="bc-com" name="comentario" rows="3" maxlength="2000" required placeholder="Ej.: más corto, menciona la reunión de 20 minutos."></textarea>'
                . '<button type="submit" class="secundario">Pedir cambios</button></form>';
            if ($admin) {
                $der .= '<form method="post" action="./" class="anular">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="bandeja_descartar"><input type="hidden" name="id" value="' . (int) $x['id'] . '">'
                    . '<button type="submit" class="secundario">Descartar</button></form>';
            }
        } elseif ($x['estado'] === 'aprobado' && $x['tipo'] === 'publicacion' && $admin) {
            $der .= '<form method="post" action="./" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="bandeja_publicado"><input type="hidden" name="id" value="' . (int) $x['id'] . '">'
                . '<h3 class="sin-margen">¿Ya la publicaste?</h3><p class="sub">Copia el texto, publícalo en ' . self::e(BandejaDatos::CANALES[$x['canal']] ?? 'la red') . ' y márcalo aquí para llevar la cuenta.</p>'
                . '<button type="submit">Marcar como publicada</button></form>';
        } elseif (in_array($x['estado'], ['aprobado', 'publicado'], true) && $x['destino'] && preg_match('/^flujo:(\d+)$/', (string) $x['destino'], $m)) {
            $der .= '<p><a href="?vista=flujo&amp;id=' . (int) $m[1] . '">Ver el flujo donde quedó este correo</a></p>';
        }
        $cuerpo .= '<div class="ficha"><div>' . $izq . '</div><div class="columna">' . $der . '</div></div>';
        return self::r((string) $x['titulo'], $cuerpo);
    }

    private function formAprobar(array $x): string
    {
        $id = (int) $x['id'];
        $h = '<form method="post" action="./" class="tarjeta-form lateral">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="bandeja_aprobar"><input type="hidden" name="id" value="' . $id . '">';
        if ($x['tipo'] === 'informe') {
            return $h . '<h3 class="sin-margen">¿Ya lo leíste?</h3><p class="sub">Los informes no se envían a nadie: solo quedan en el archivo.</p><input type="hidden" name="destino" value="leido">'
                . '<button type="submit">Marcar como leído</button></form>';
        }
        $h .= '<h3 class="sin-margen">Aprobar</h3><p class="sub">Puedes ajustar el texto antes de aprobar.</p>';
        if ($x['tipo'] === 'correo') {
            $opc = '<option value="">Solo aprobar (lo uso yo)</option>';
            foreach ($this->pd->flujos() as $f) {
                $opc .= '<option value="flujo:' . (int) $f['id'] . '"' . ((int) $x['flujo_id'] === (int) $f['id'] ? ' selected' : '') . '>Agregar como último paso de «' . self::e((string) $f['nombre']) . '»</option>';
            }
            $opc .= '<option value="nuevo"' . ($x['flujo_id'] ? '' : ' selected') . '>Crear un flujo nuevo con este correo</option>';
            $h .= '<label for="ba-asunto">Asunto</label><input id="ba-asunto" name="asunto" maxlength="200" required value="' . self::e((string) $x['asunto']) . '">'
                . '<label for="ba-dest">Qué hacer con él</label><select id="ba-dest" name="destino">' . $opc . '</select>'
                . '<p class="sub">Al agregarlo a un flujo, el flujo vuelve a borrador y necesita tu aprobación para seguir. Nada sale solo.</p>';
        }
        return $h . '<label for="ba-cuerpo">Texto</label><textarea id="ba-cuerpo" name="cuerpo" rows="12" maxlength="20000" required>' . self::e((string) $x['cuerpo']) . '</textarea>'
            . '<label class="check"><input type="checkbox" name="confirmo" value="1" required> Lo revisé y lo apruebo.</label><button type="submit">Aprobar</button></form>';
    }

    // =====================================================================
    // Acciones
    // =====================================================================

    /** @return array<string,mixed>|null */
    public function accion(string $accion, array $post, array $u): ?array
    {
        $acciones = ['bandeja_aprobar', 'bandeja_cambios', 'bandeja_descartar', 'bandeja_publicado', 'solicitud_crear', 'solicitud_cancelar', 'llave_crear', 'llave_revocar'];
        if (!in_array($accion, $acciones, true)) {
            return null;
        }
        if (!self::puedeVer($u)) {
            return self::r('Sin acceso', '<p>No tienes permiso para esto.</p>', 403);
        }
        $soloAdmin = ['llave_crear', 'llave_revocar'];   // dar acceso a un agente: solo la administradora
        if (in_array($accion, $soloAdmin, true) && !Permisos::esAdmin($u)) {
            return self::r('Sin acceso', '<p>Solo la administradora puede hacer esto.</p>', 403);
        }
        if (in_array($accion, ['bandeja_aprobar', 'bandeja_descartar', 'bandeja_publicado'], true) && !Permisos::puedeAprobar($u)) {
            return self::r('Sin acceso', '<p>Solo la administradora o quien tenga el permiso de aprobar puede hacer esto.</p>', 403);
        }
        return match ($accion) {
            'bandeja_aprobar' => $this->aprobar($post, $u),
            'bandeja_cambios' => $this->cambios($post, $u),
            'bandeja_descartar' => $this->simple($post, $u, 'pendiente', 'descartado', 'descartar_borrador'),
            'bandeja_publicado' => $this->simple($post, $u, 'aprobado', 'publicado', 'publicar_borrador'),
            'solicitud_crear' => $this->crearSolicitud($post, $u),
            'solicitud_cancelar' => $this->cancelarSolicitud($post, $u),
            'llave_crear' => $this->crearLlave($post, $u),
            'llave_revocar' => $this->revocarLlave($post),
        };
    }

    private function aprobar(array $post, array $u): array
    {
        $x = ($id = self::id($post)) ? $this->b->borrador($id) : null;
        if ($x === null || $x['estado'] !== 'pendiente') {
            return self::r('No disponible', '<p>Ese borrador ya se revisó. <a href="?vista=aprobaciones">Volver</a></p>', 409);
        }
        if ($x['tipo'] === 'informe') {
            $this->b->decidir($id, 'leido', (int) $u['id'], $this->f());
            ($this->registrar)('leer_informe', 'bandeja:' . $id);
            return ['redirigir' => '?vista=aprobaciones&ok=leido'];
        }
        if (($post['confirmo'] ?? '') !== '1') {
            return self::r('Falta confirmar', '<p>Marca la casilla de confirmación para aprobar. Usa el botón Atrás del navegador.</p>', 400);
        }
        $cuerpo = self::texto($post, 'cuerpo', 20000);
        $asunto = $x['tipo'] === 'correo' ? self::texto($post, 'asunto', 200) : null;
        if ($cuerpo === '' || $asunto === '') {
            return self::r('Falta el texto', '<p>El texto (y el asunto, si es un correo) no puede quedar vacío. Usa el botón Atrás del navegador.</p>', 400);
        }
        $this->b->editar($id, $asunto, $cuerpo);
        $destino = (string) ($post['destino'] ?? '');
        $ok = 'aprobado';
        $dest = null;
        if ($x['tipo'] === 'correo' && $destino !== '') {
            if ($destino === 'nuevo') {
                $fid = $this->pd->crearFlujo(mb_substr((string) $x['titulo'], 0, 120), 'Creado desde la bandeja de aprobaciones.', (int) $u['id'], $this->f());
                ($this->registrar)('crear_flujo', 'flujo:' . $fid);
                $ok = 'nuevo';
            } elseif (preg_match('/^flujo:(\d+)$/', $destino, $m) === 1 && $this->pd->flujo((int) $m[1]) !== null) {
                $fid = (int) $m[1];
                $ok = 'flujo';
            } else {
                return self::r('Destino no válido', '<p>Ese flujo no existe. Usa el botón Atrás del navegador.</p>', 400);
            }
            $primero = !$this->pd->pasos($fid);
            $this->pd->guardarPaso($fid, null, ['tipo' => 'correo', 'espera_dias' => $primero ? 0 : 7, 'asunto' => $asunto, 'cuerpo' => mb_substr($cuerpo, 0, 5000), 'tarea' => null], $this->f());
            ($this->registrar)('cambio_flujo', 'flujo:' . $fid);
            $dest = 'flujo:' . $fid;
        }
        $this->b->decidir($id, 'aprobado', (int) $u['id'], $this->f(), null, $dest);
        ($this->registrar)('aprobar_borrador', 'bandeja:' . $id);
        return ['redirigir' => $dest !== null ? '?vista=flujo&id=' . substr($dest, 6) . '&ok=paso' : '?vista=aprobacion&id=' . $id . '&ok=' . $ok];
    }

    private function cambios(array $post, array $u): array
    {
        $x = ($id = self::id($post)) ? $this->b->borrador($id) : null;
        $com = self::texto($post, 'comentario', 2000);
        if ($x === null || $x['estado'] !== 'pendiente' || $com === '') {
            return self::r('Datos no válidos', '<p>Escribe qué quieres que cambie (o ese borrador ya se revisó). Usa el botón Atrás del navegador.</p>', 400);
        }
        $this->b->decidir($id, 'cambios', (int) $u['id'], $this->f(), $com);
        ($this->registrar)('cambios_borrador', 'bandeja:' . $id);
        return ['redirigir' => '?vista=aprobaciones&ok=cambios'];
    }

    private function simple(array $post, array $u, string $desde, string $hacia, string $registro): array
    {
        $x = ($id = self::id($post)) ? $this->b->borrador($id) : null;
        if ($x === null || $x['estado'] !== $desde) {
            return self::r('No disponible', '<p>Ese borrador ya cambió de estado. <a href="?vista=aprobaciones">Volver</a></p>', 409);
        }
        $this->b->decidir($id, $hacia, (int) $u['id'], $this->f());
        ($this->registrar)($registro, 'bandeja:' . $id);
        return ['redirigir' => $hacia === 'publicado' ? '?vista=aprobacion&id=' . $id . '&ok=publicado' : '?vista=aprobaciones&ok=' . $hacia];
    }

    private function crearSolicitud(array $post, array $u): array
    {
        $tipo = (string) ($post['tipo'] ?? '');
        $canal = (string) ($post['canal'] ?? '');
        $pedido = self::texto($post, 'pedido', 2000);
        $flujo = self::id($post, 'flujo');
        if (!in_array($tipo, ['correo', 'publicacion', 'otro'], true) || !isset(BandejaDatos::CANALES[$canal]) || $pedido === ''
            || ($flujo !== null && $this->pd->flujo($flujo) === null)) {
            return self::r('Datos no válidos', '<p>Revisa el pedido. Usa el botón Atrás del navegador.</p>', 400);
        }
        if (count($this->b->solicitudes('abierta', 200)) >= 30) {
            return self::r('Demasiados pedidos', '<p>Ya hay 30 pedidos en cola. Espera a que el agente los atienda o cancela alguno.</p>', 429);
        }
        $id = $this->b->crearSolicitud($tipo, $canal, $pedido, $flujo, (int) $u['id'], $this->f());
        ($this->registrar)('pedir_ia', 'solicitud:' . $id);
        return ['redirigir' => '?vista=aprobaciones&ok=solicitud'];
    }

    private function cancelarSolicitud(array $post, array $u): array
    {
        $s = ($id = self::id($post)) ? $this->b->solicitud($id) : null;
        if ($s === null || $s['estado'] !== 'abierta' || (!Permisos::esAdmin($u) && (int) $s['creado_por'] !== (int) $u['id'])) {
            return self::r('No disponible', '<p>Ese pedido ya se atendió o no es tuyo.</p>', 400);
        }
        $this->b->cerrarSolicitud($id, 'cancelada', $this->f());
        return ['redirigir' => '?vista=aprobaciones&ok=cancelada'];
    }

    private function crearLlave(array $post, array $u): array
    {
        $nombre = self::texto($post, 'nombre', 80) ?: 'Agentes de Claude';
        $llave = 'tga_' . bin2hex(random_bytes(24));
        $this->b->crearLlave($nombre, hash('sha256', $llave), (int) $u['id'], $this->f());
        ($this->registrar)('crear_llave_agente', null);
        return self::r('Llave creada', '<p class="lead">Esta es la llave de «' . self::e($nombre) . '». <strong>Se muestra una sola vez.</strong></p>'
            . '<div class="tarjeta-form ancho"><p class="clave-manual"><code id="llave-agente">' . self::e($llave) . '</code></p>'
            . '<p class="botones"><button type="button" class="secundario" data-copiar="llave-agente">Copiar la llave</button></p>'
            . '<p class="sub">Pégala solo en el formulario seguro que te abre Claude. No la pegues en el chat, en un correo ni en un documento. '
            . 'Si se pierde, revócala y crea otra.</p></div><p><a href="?vista=aprobaciones">Volver a Aprobaciones</a></p>');
    }

    private function revocarLlave(array $post): array
    {
        if (($id = self::id($post)) === null) {
            return self::r('Datos no válidos', '<p>Llave no válida.</p>', 400);
        }
        $this->b->revocarLlave($id, $this->f());
        ($this->registrar)('revocar_llave_agente', null);
        return ['redirigir' => '?vista=aprobaciones&ok=revocada'];
    }

    // =====================================================================
    // Utilidades
    // =====================================================================

    private function campoCsrf(): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e($this->csrf) . '">';
    }

    private function f(): string
    {
        return $this->ahora->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function estado(string $e): string
    {
        $clase = ['pendiente' => 'e-nueva', 'cambios' => 'e-en_revision', 'aprobado' => 'e-respondida', 'publicado' => 'e-cliente', 'leido' => 'e-descartada',
            'descartado' => 'e-descartada', 'reemplazado' => 'e-descartada'][$e] ?? 'e-descartada';
        return '<span class="estado ' . $clase . '">' . self::e(BandejaDatos::ESTADOS[$e] ?? $e) . '</span>';
    }

    private static function texto(array $post, string $k, int $max): string
    {
        return trim(mb_substr(str_replace("\r\n", "\n", (string) ($post[$k] ?? '')), 0, $max));
    }

    private static function id(array $post, string $k = 'id'): ?int
    {
        $v = (string) ($post[$k] ?? '');
        return ctype_digit($v) && (int) $v > 0 ? (int) $v : null;
    }

    private static function n(int $n, string $uno, string $varios): string
    {
        return $n . ' ' . ($n === 1 ? $uno : $varios);
    }

    private static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::ZONA))->format('d/m/Y H:i');
    }

    private static function fechaCorta(string $ymd): string
    {
        return substr($ymd, 8, 2) . '/' . substr($ymd, 5, 2) . '/' . substr($ymd, 0, 4);
    }

    private static function r(string $titulo, string $cuerpo, int $codigo = 200): array
    {
        return ['titulo' => $titulo, 'cuerpo' => $cuerpo, 'codigo' => $codigo];
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
