<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Centro de comandos (fase 1): inicio, clientes, casos, actuaciones, pendientes, cobros y equipo.
 * Devuelve título y cuerpo HTML; Panel pone el marco, la sesión, el CSRF y la bitácora.
 * Todo lo escrito por el equipo se escapa al mostrarse; documento, notas, descripción y actuaciones se guardan cifrados.
 */
final class Centro
{
    public const AREAS = ['Laboral', 'Corporativo', 'Contratos', 'Civil', 'Familia', 'Penal', 'Administrativo', 'Tributario', 'Propiedad intelectual', 'Otra'];

    /** @var callable(string,?string):void */
    private $registrar;
    private string $hoy;
    private string $csrf = '';
    private DateTimeImmutable $ahora;

    public function __construct(private CentroDatos $d, private Cifrado $cif, private array $cfg, private ?Correo $correo, DateTimeImmutable $ahora, callable $registrar)
    {
        $this->registrar = $registrar;
        $this->ahora = $ahora;
        $this->hoy = $ahora->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d');
    }

    // =====================================================================
    // Vistas (GET)
    // =====================================================================

    /** @return array{titulo:string,cuerpo:string,codigo:int}|null null si la vista no es del centro */
    public function vista(string $vista, array $get, array $u, string $csrf): ?array
    {
        $this->csrf = $csrf;
        $id = isset($get['id']) && ctype_digit((string) $get['id']) ? (int) $get['id'] : 0;
        $ok = (string) ($get['ok'] ?? '');
        return match ($vista) {
            'inicio' => $this->inicio($u),
            'clientes' => $this->clientes($u, trim((string) ($get['q'] ?? '')), isset($get['inactivos'])),
            'cliente' => $this->cliente($id, $u, $ok),
            'caso' => $this->caso($id, $u, $ok),
            'pendientes' => $this->pendientesVista($u, (string) ($get['de'] ?? 'mios'), isset($get['hechos'])),
            'cobros' => Permisos::tiene($u, 'facturacion') ? $this->cobros((string) ($get['estado'] ?? 'pendiente')) : $this->prohibido(),
            'cobro' => Permisos::tiene($u, 'facturacion') ? $this->cobro($id, $ok) : $this->prohibido(),
            'equipo' => Permisos::esAdmin($u) ? $this->equipo($ok) : $this->prohibido(),
            default => null,
        };
    }

    private function inicio(array $u): array
    {
        $r = $this->d->resumen($u, $this->hoy, (new DateTimeImmutable($this->hoy))->modify('+7 days')->format('Y-m-d'));
        $cifras = '<div class="cifras">'
            . '<div><b>' . $r['casos_activos'] . '</b><span>Casos activos</span></div>'
            . '<div' . ($r['vencidos'] ? ' class="rojo"' : '') . '><b>' . $r['vencidos'] . '</b><span>Pendientes vencidos</span></div>'
            . '<div><b>' . $r['semana'] . '</b><span>Vencen en 7 días</span></div>'
            . (Permisos::tiene($u, 'facturacion') ? '<div><b>' . self::pesos($r['por_cobrar']) . '</b><span>Por cobrar' . ($r['cobros_vencidos'] ? ' · ' . $r['cobros_vencidos'] . ' vencidos' : '') . '</span></div>' : '')
            . '</div>';
        $mios = $this->d->pendientes($u, 'mios');
        $cuerpo = $cifras . '<div class="cabecera"><h2>Mis pendientes</h2><a href="?vista=pendientes&amp;de=todos">Ver todos</a></div>'
            . $this->tablaPendientes($mios, '?vista=inicio', false, 'No tienes pendientes abiertos.');
        $cuerpo .= '<div class="cabecera"><h2>Casos activos</h2><a href="?vista=clientes">Clientes</a></div>' . $this->tablaCasos(array_slice($this->d->casos($u, null, false), 0, 15), true);
        return self::r('Inicio', $cuerpo);
    }

    private function clientes(array $u, string $q, bool $inactivos): array
    {
        $lista = $this->d->clientes($u, mb_substr($q, 0, 80), $inactivos);
        $filas = '';
        foreach ($lista as $c) {
            $filas .= '<tr><td><a href="?vista=cliente&amp;id=' . (int) $c['id'] . '">' . self::e($c['nombre']) . '</a><span class="sub">' . self::e(($c['tipo'] === 'persona' ? 'Persona' : 'Empresa') . ($c['ciudad'] ? ' · ' . $c['ciudad'] : '')) . '</span></td>'
                . '<td>' . self::e((string) $c['correo']) . '<span class="sub">' . self::e((string) $c['telefono']) . '</span></td>'
                . '<td>' . (int) $c['casos_activos'] . '</td><td>' . self::e((string) ($c['responsable'] ?? '—')) . '</td>'
                . '<td>' . ($c['estado'] === 'activo' ? '' : '<span class="estado e-descartada">Inactivo</span>') . '</td></tr>';
        }
        $buscar = '<form method="get" class="buscar"><input type="hidden" name="vista" value="clientes">'
            . '<label for="q" class="oculto">Buscar cliente</label><input id="q" name="q" type="search" placeholder="Buscar por nombre o correo" value="' . self::e($q) . '">'
            . '<label class="check"><input type="checkbox" name="inactivos" value="1"' . ($inactivos ? ' checked' : '') . '> Incluir inactivos</label><button type="submit">Buscar</button></form>';
        $tabla = $filas === '' ? '<p class="vacio">' . ($q !== '' ? 'Ningún cliente coincide con la búsqueda.' : 'Todavía no hay clientes. Crea el primero abajo o desde una consulta del sitio.') . '</p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Cliente</th><th scope="col">Contacto</th><th scope="col">Casos activos</th><th scope="col">Responsable</th><th scope="col"></th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        $nuevo = '<details class="desplegable"' . ($lista ? '' : ' open') . '><summary>Nuevo cliente</summary>'
            . $this->formCliente(null, $u, 'cliente_crear', 'Crear cliente') . '</details>';
        return self::r('Clientes', $buscar . $tabla . $nuevo);
    }

    private function cliente(int $id, array $u, string $ok): array
    {
        $c = $this->d->cliente($id, $u);
        if ($c === null) {
            return self::r('No encontrado', '<p>Ese cliente no existe o no lo tienes asignado.</p>', 404);
        }
        ($this->registrar)('ver_cliente', 'cliente:' . $id);
        $doc = $this->descifrar($c['documento_cifrado']);
        $notas = $this->descifrar($c['notas_cifradas']);
        $cuerpo = '<p><a href="?vista=clientes" class="volver">← Clientes</a></p>' . self::aviso($ok, self::AVISOS_PORTAL)
            . '<div class="ficha"><div><p class="sub">' . ($c['tipo'] === 'persona' ? 'Persona' : 'Empresa') . ' · cliente #' . $id
            . ($c['estado'] === 'activo' ? '' : ' · inactivo') . '</p><dl>'
            . ($doc !== '' ? '<dt>' . ($c['tipo'] === 'persona' ? 'Documento' : 'NIT') . '</dt><dd>' . self::e($doc) . '</dd>' : '')
            . ($c['correo'] ? '<dt>Correo</dt><dd><a href="mailto:' . self::e($c['correo']) . '">' . self::e($c['correo']) . '</a></dd>' : '')
            . ($c['telefono'] ? '<dt>Teléfono</dt><dd>' . self::e($c['telefono']) . ' · <a href="https://wa.me/' . preg_replace('/\D/', '', (string) $c['telefono']) . '" rel="noopener" target="_blank">WhatsApp</a></dd>' : '')
            . ($c['ciudad'] ? '<dt>Ciudad</dt><dd>' . self::e($c['ciudad']) . '</dd>' : '')
            . self::botonDrive($c['carpeta_drive'] ?? null)
            . '<dt>Responsable</dt><dd>' . self::e((string) ($c['responsable'] ?? '—')) . '</dd>'
            . ($c['contacto_id'] ? '<dt>Origen</dt><dd>Formulario del sitio web</dd>' : '') . '</dl>'
            . ($notas !== '' ? '<h3>Notas</h3><div class="relato">' . nl2br(self::e($notas)) . '</div>' : '') . '</div>'
            . '<details class="desplegable lateral"><summary>Editar datos</summary>' . $this->formCliente($c, $u, 'cliente_guardar', 'Guardar cambios', $doc, $notas) . '</details></div>';
        $cuerpo .= '<div class="cabecera"><h2>Casos</h2></div>' . $this->tablaCasos($this->d->casos($u, $id), false)
            . '<details class="desplegable"><summary>Nuevo caso para este cliente</summary>' . $this->formCaso(null, $id, $u, 'caso_crear', 'Crear caso') . '</details>';
        if (Permisos::tiene($u, 'facturacion')) {
            $cuerpo .= '<div class="cabecera"><h2>Cobros</h2></div>' . $this->tablaCobros($this->d->cobros(null, $id), false)
                . '<details class="desplegable"><summary>Nueva cuenta de cobro</summary>' . $this->formCobro($id, null, $this->d->casos($u, $id)) . '</details>';
        }
        $cuerpo .= $this->seccionPortal($c, $u);
        return self::r((string) $c['nombre'], $cuerpo);
    }

    private function caso(int $id, array $u, string $ok): array
    {
        $k = $this->d->caso($id, $u);
        if ($k === null) {
            return self::r('No encontrado', '<p>Ese caso no existe o no lo tienes asignado.</p>', 404);
        }
        ($this->registrar)('ver_caso', 'caso:' . $id);
        $desc = $this->descifrar($k['descripcion_cifrada']);
        $fact = Permisos::tiene($u, 'facturacion');
        $miembros = implode(', ', array_map(static fn(array $m): string => (string) $m['nombre'], $k['miembros']));
        $cuerpo = '<p><a href="?vista=cliente&amp;id=' . (int) $k['cliente_id'] . '" class="volver">← ' . self::e($k['cliente']) . '</a></p>' . self::aviso($ok, self::AVISOS_PORTAL)
            . '<div class="ficha"><div><p class="sub">' . self::e($k['area']) . ' · caso #' . $id . '</p>'
            . '<p>' . self::estadoCaso((string) $k['estado']) . '</p><dl>'
            . '<dt>Cliente</dt><dd><a href="?vista=cliente&amp;id=' . (int) $k['cliente_id'] . '">' . self::e($k['cliente']) . '</a></dd>'
            . ($k['radicado'] ? '<dt>Radicado</dt><dd>' . self::e($k['radicado']) . '</dd>' : '')
            . self::botonDrive($k['carpeta_drive'] ?? null)
            . '<dt>Responsable</dt><dd>' . self::e((string) ($k['responsable'] ?? '—')) . '</dd>'
            . ($miembros !== '' ? '<dt>Equipo</dt><dd>' . self::e($miembros) . '</dd>' : '')
            . '<dt>Abierto</dt><dd>' . self::fecha((string) $k['abierto_en']) . '</dd>'
            . ($k['cerrado_en'] ? '<dt>Cerrado</dt><dd>' . self::fecha((string) $k['cerrado_en']) . '</dd>' : '')
            . ($fact && $k['honorarios_modalidad'] ? '<dt>Honorarios</dt><dd>' . self::e(CentroDatos::MODALIDADES[$k['honorarios_modalidad']] ?? $k['honorarios_modalidad'])
                . ($k['honorarios_valor'] !== null ? ' · ' . self::pesos((int) $k['honorarios_valor']) : '') . '</dd>' : '')
            . '</dl>' . ($desc !== '' ? '<h3>Descripción</h3><div class="relato">' . nl2br(self::e($desc)) . '</div>' : '') . '</div>'
            . '<details class="desplegable lateral"><summary>Editar caso</summary>' . $this->formCaso($k, (int) $k['cliente_id'], $u, 'caso_guardar', 'Guardar cambios', $desc) . '</details></div>';

        // Pendientes
        $volver = '?vista=caso&id=' . $id;
        $cuerpo .= '<div class="cabecera"><h2>Pendientes</h2></div>' . $this->tablaPendientes($this->d->pendientes($u, 'todos', $id, true), $volver, true, 'Sin pendientes.', false)
            . '<details class="desplegable"><summary>Nuevo pendiente</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="pendiente_crear"><input type="hidden" name="caso_id" value="' . $id . '">'
            . '<label for="p-titulo">Qué hay que hacer</label><input id="p-titulo" name="titulo" maxlength="200" required>'
            . '<div class="fila"><div><label for="p-vence">Vence</label><input id="p-vence" name="vence_en" type="date"></div>'
            . '<div><label for="p-prio">Prioridad</label><select id="p-prio" name="prioridad"><option value="normal">Normal</option><option value="alta">Alta</option></select></div>'
            . '<div><label for="p-resp">Responsable</label>' . $this->selectEquipo('responsable_id', 'p-resp', (int) $u['id']) . '</div></div>'
            . '<label class="check"><input type="checkbox" name="visible_cliente" value="1"> El cliente podrá verlo en su portal</label>'
            . '<button type="submit">Agregar pendiente</button></form></details>';

        // Actuaciones
        $filas = '';
        foreach ($this->d->actuaciones($id) as $a) {
            $filas .= '<li><span class="fecha">' . self::fecha((string) $a['fecha']) . '</span> · ' . self::e((string) ($a['autor'] ?? '—'))
                . ((int) $a['visible_cliente'] ? ' <span class="etiqueta">Visible al cliente</span>' : '')
                . '<div class="texto">' . nl2br(self::e($this->descifrar($a['descripcion_cifrada']))) . '</div></li>';
        }
        $cuerpo .= '<div class="cabecera"><h2>Actuaciones</h2></div>'
            . ($filas === '' ? '<p class="vacio">Todavía no hay actuaciones registradas.</p>' : '<ul class="linea-tiempo">' . $filas . '</ul>')
            . '<details class="desplegable"><summary>Registrar actuación</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="actuacion_crear"><input type="hidden" name="caso_id" value="' . $id . '">'
            . '<label for="a-fecha">Fecha</label><input id="a-fecha" name="fecha" type="date" value="' . $this->hoy . '" required>'
            . '<label for="a-desc">Qué se hizo</label><textarea id="a-desc" name="descripcion" rows="4" maxlength="4000" required></textarea>'
            . '<label class="check"><input type="checkbox" name="visible_cliente" value="1"> El cliente podrá verla en su portal</label>'
            . '<label class="check"><input type="checkbox" name="avisar" value="1"> Avisar al cliente por correo que hay una novedad (solo si es visible; el correo no incluye el texto)</label>'
            . '<button type="submit">Registrar</button></form></details>';

        if ($fact) {
            $cuerpo .= '<div class="cabecera"><h2>Cobros del caso</h2></div>' . $this->tablaCobros($this->d->cobros(null, null, $id), false)
                . '<details class="desplegable"><summary>Nueva cuenta de cobro</summary>' . $this->formCobro((int) $k['cliente_id'], $id, []) . '</details>';
        }
        return self::r((string) $k['titulo'], $cuerpo);
    }

    private function pendientesVista(array $u, string $de, bool $hechos): array
    {
        $de = $de === 'todos' ? 'todos' : 'mios';
        $q = '?vista=pendientes';
        $filtros = '<nav class="filtros" aria-label="Filtrar pendientes"><a href="' . $q . '&amp;de=mios"' . ($de === 'mios' ? ' aria-current="page"' : '') . '>Míos</a>'
            . '<a href="' . $q . '&amp;de=todos"' . ($de === 'todos' ? ' aria-current="page"' : '') . '>Todos</a>'
            . '<a href="' . $q . '&amp;de=' . $de . ($hechos ? '' : '&amp;hechos=1') . '">' . ($hechos ? 'Ocultar hechos' : 'Mostrar hechos') . '</a></nav>';
        $volver = $q . '&de=' . $de . ($hechos ? '&hechos=1' : '');
        return self::r('Pendientes', $filtros . $this->tablaPendientes($this->d->pendientes($u, $de, null, $hechos), $volver, false, 'No hay pendientes aquí.'));
    }

    private function cobros(string $estado): array
    {
        $estado = in_array($estado, ['pendiente', 'pagado', 'anulado', 'todos'], true) ? $estado : 'pendiente';
        $filtros = '<nav class="filtros" aria-label="Filtrar cobros">';
        foreach (['pendiente' => 'Por cobrar', 'pagado' => 'Pagados', 'anulado' => 'Anulados', 'todos' => 'Todos'] as $k => $v) {
            $filtros .= '<a href="?vista=cobros&amp;estado=' . $k . '"' . ($estado === $k ? ' aria-current="page"' : '') . '>' . $v . '</a>';
        }
        $filtros .= '</nav>';
        $lista = $this->d->cobros($estado === 'todos' ? null : $estado);
        $saldo = array_sum(array_map(static fn(array $c): int => $c['estado'] === 'pendiente' ? (int) $c['valor'] - (int) $c['pagado'] : 0, $lista));
        $cuerpo = ($estado === 'pendiente' ? '<div class="cifras"><div><b>' . self::pesos($saldo) . '</b><span>Saldo por cobrar</span></div><div><b>' . count($lista) . '</b><span>Cuentas abiertas</span></div></div>' : '')
            . $filtros . $this->tablaCobros($lista, true)
            . '<p class="sub">Las cuentas de cobro nuevas se crean desde la ficha del cliente o del caso. La factura electrónica de la DIAN se emite por fuera; su número se anota en la cuenta.</p>';
        return self::r('Facturación', $cuerpo);
    }

    private function cobro(int $id, string $ok): array
    {
        $c = $this->d->cobro($id);
        if ($c === null) {
            return self::r('No encontrado', '<p>Esa cuenta de cobro no existe.</p>', 404);
        }
        $saldo = (int) $c['valor'] - (int) $c['pagado'];
        $pagos = '';
        foreach ($c['pagos'] as $p) {
            $pagos .= '<tr><td class="fecha">' . self::fecha((string) $p['fecha']) . '</td><td class="num">' . self::pesos((int) $p['valor']) . '</td><td>'
                . self::e(CentroDatos::MEDIOS_PAGO[$p['medio']] ?? $p['medio']) . '</td><td>' . self::e((string) ($p['registro'] ?? '—')) . '</td></tr>';
        }
        $medios = '';
        foreach (CentroDatos::MEDIOS_PAGO as $k => $v) {
            $medios .= '<option value="' . $k . '">' . $v . '</option>';
        }
        $cuerpo = '<p><a href="?vista=cobros" class="volver">← Facturación</a></p>' . self::aviso($ok)
            . '<div class="ficha"><div><p class="sub">' . self::e($c['concepto']) . '</p>'
            . '<p>' . self::estadoCobro($c, $this->hoy) . '</p><dl>'
            . '<dt>Cliente</dt><dd><a href="?vista=cliente&amp;id=' . (int) $c['cliente_id'] . '">' . self::e($c['cliente']) . '</a></dd>'
            . ($c['caso_id'] ? '<dt>Caso</dt><dd><a href="?vista=caso&amp;id=' . (int) $c['caso_id'] . '">' . self::e((string) $c['caso']) . '</a></dd>' : '')
            . '<dt>Valor</dt><dd>' . self::pesos((int) $c['valor']) . '</dd><dt>Pagado</dt><dd>' . self::pesos((int) $c['pagado']) . '</dd>'
            . '<dt>Saldo</dt><dd><strong>' . self::pesos(max(0, $saldo)) . '</strong></dd>'
            . '<dt>Emitida</dt><dd>' . self::fecha((string) $c['emitido_en']) . '</dd>'
            . ($c['vence_en'] ? '<dt>Vence</dt><dd>' . self::fecha((string) $c['vence_en']) . '</dd>' : '')
            . ($c['referencia'] ? '<dt>Factura DIAN</dt><dd>' . self::e($c['referencia']) . '</dd>' : '') . '</dl>'
            . ($pagos ? '<h3>Pagos</h3><div class="tabla"><table><thead><tr><th scope="col">Fecha</th><th scope="col">Valor</th><th scope="col">Medio</th><th scope="col">Registró</th></tr></thead><tbody>' . $pagos . '</tbody></table></div>' : '')
            . '</div>';
        if ($c['estado'] === 'pendiente') {
            $cuerpo .= '<div class="columna"><form method="post" class="tarjeta-form lateral">' . $this->campoCsrf()
                . '<input type="hidden" name="accion" value="pago_crear"><input type="hidden" name="cobro_id" value="' . $id . '"><h3 class="sin-margen">Registrar pago</h3>'
                . '<label for="g-fecha">Fecha</label><input id="g-fecha" name="fecha" type="date" value="' . $this->hoy . '" required>'
                . '<label for="g-valor">Valor (pesos)</label><input id="g-valor" name="valor" inputmode="numeric" value="' . max(0, $saldo) . '" required>'
                . '<label for="g-medio">Medio</label><select id="g-medio" name="medio">' . $medios . '</select>'
                . '<button type="submit">Registrar pago</button></form>'
                . '<form method="post" class="anular">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="cobro_anular"><input type="hidden" name="cobro_id" value="' . $id . '">'
                . '<button type="submit" class="secundario">Anular esta cuenta</button></form></div>';
        }
        return self::r('Cuenta de cobro ' . $c['numero'], $cuerpo . '</div>');
    }

    private function equipo(string $ok): array
    {
        $filas = '';
        foreach ($this->d->equipo() as $m) {
            $permisos = array_filter(explode(',', (string) $m['permisos']));
            $estado = $m['rol'] === 'admin' ? 'Administradora' : (!(int) $m['activo'] ? 'Desactivado' : ((int) $m['sin_configurar'] ? 'Invitación enviada' : 'Activo'));
            $detalle = $m['rol'] === 'admin' ? 'Todos los permisos' : ($permisos ? implode(' · ', array_map(static fn(string $p): string => self::corto($p), $permisos)) : 'Solo sus clientes y casos asignados');
            $filas .= '<tr><td>' . self::e($m['nombre']) . '<span class="sub">' . self::e($m['correo']) . '</span></td><td>' . self::e($estado) . '</td><td>' . self::e($detalle) . '</td>'
                . '<td class="fecha">' . ($m['ultimo_ingreso'] ? self::local((string) $m['ultimo_ingreso']) : '—') . '</td><td>'
                . ($m['rol'] === 'admin' ? '' : '<details class="mini"><summary>Editar</summary>' . $this->formMiembro($m) . '</details>') . '</td></tr>';
        }
        $permisos = '';
        foreach (Permisos::LISTA as $k => $v) {
            $permisos .= '<label class="check"><input type="checkbox" name="permisos[]" value="' . $k . '"> ' . self::e($v) . '</label>';
        }
        $cuerpo = self::aviso($ok, ['invitado' => 'Invitación enviada. La persona tiene 48 horas para crear su acceso.', 'reinvitado' => 'Se envió un enlace nuevo. El acceso anterior quedó anulado.',
                'sin_correo' => 'Se guardó, pero el correo no salió. Usa “Enviar enlace nuevo” para intentarlo otra vez.'])
            . '<p class="lead">Cada persona entra con su correo, su contraseña y el código de su app de verificación. Sin permisos extra, solo ve los clientes y casos donde es responsable o hace parte del equipo.</p>'
            . '<div class="tabla"><table><thead><tr><th scope="col">Persona</th><th scope="col">Estado</th><th scope="col">Permisos</th><th scope="col">Último ingreso</th><th scope="col"></th></tr></thead><tbody>' . $filas . '</tbody></table></div>'
            . '<details class="desplegable"><summary>Invitar a alguien del equipo</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="equipo_invitar">'
            . '<label for="i-nombre">Nombre</label><input id="i-nombre" name="nombre" maxlength="120" required>'
            . '<label for="i-correo">Correo</label><input id="i-correo" name="correo" type="email" maxlength="254" required>'
            . '<fieldset><legend>Permisos</legend>' . $permisos . '</fieldset>'
            . '<button type="submit">Enviar invitación</button></form></details>';
        return self::r('Equipo', $cuerpo);
    }

    // =====================================================================
    // Acciones (POST)
    // =====================================================================

    /** @return array{redirigir:string}|array{titulo:string,cuerpo:string,codigo:int}|null */
    public function accion(string $accion, array $post, array $u, string $csrf): ?array
    {
        $this->csrf = $csrf;
        return match ($accion) {
            'cliente_crear' => $this->guardarCliente(null, $post, $u),
            'cliente_guardar' => $this->guardarCliente(self::id($post, 'id'), $post, $u),
            'caso_crear' => $this->guardarCaso(null, $post, $u),
            'caso_guardar' => $this->guardarCaso(self::id($post, 'id'), $post, $u),
            'actuacion_crear' => $this->crearActuacion($post, $u),
            'pendiente_crear' => $this->crearPendiente($post, $u),
            'pendiente_marcar' => $this->marcarPendiente($post, $u),
            'cobro_crear' => Permisos::tiene($u, 'facturacion') ? $this->crearCobro($post, $u) : $this->prohibido(),
            'pago_crear' => Permisos::tiene($u, 'facturacion') ? $this->crearPago($post, $u) : $this->prohibido(),
            'cobro_anular' => Permisos::tiene($u, 'facturacion') ? $this->anularCobro($post) : $this->prohibido(),
            'equipo_invitar' => Permisos::esAdmin($u) ? $this->invitar($post) : $this->prohibido(),
            'equipo_guardar' => Permisos::esAdmin($u) ? $this->guardarMiembro($post) : $this->prohibido(),
            'equipo_reinvitar' => Permisos::esAdmin($u) ? $this->reinvitar($post) : $this->prohibido(),
            'portal_invitar' => $this->portalInvitar($post, $u),
            'portal_reinvitar', 'portal_quitar' => $this->portalCambiar($accion, $post, $u),
            'portal_cobros' => $this->portalCobros($post, $u),
            default => null,
        };
    }

    /** Crea un cliente a partir de una consulta del sitio (lo llama Panel, que tiene la consulta). */
    public function clienteDesdeConsulta(array $q, array $u): int
    {
        $existente = $this->d->clientePorContacto((int) $q['contacto_id']);
        if ($existente !== null) {
            return $existente;
        }
        $id = $this->d->crearCliente(['tipo' => 'persona', 'nombre' => (string) $q['nombre'], 'documento_cifrado' => null, 'correo' => (string) $q['correo'],
            'telefono' => (string) $q['telefono'], 'ciudad' => null, 'contacto_id' => (int) $q['contacto_id'], 'responsable_id' => (int) $u['id'], 'notas_cifradas' => null], $this->f());
        ($this->registrar)('crear_cliente', 'cliente:' . $id);
        return $id;
    }

    private function guardarCliente(?int $id, array $post, array $u): array
    {
        if ($id !== null && $this->d->cliente($id, $u) === null) {
            return $this->prohibido();
        }
        $nombre = self::texto($post, 'nombre', 200);
        $correo = self::texto($post, 'correo', 254);
        $drive = self::enlaceDrive($post);
        if ($nombre === '' || ($correo !== '' && !filter_var($correo, FILTER_VALIDATE_EMAIL)) || $drive === false) {
            return self::r('Datos no válidos', '<p>Revisa el nombre, el correo y el enlace de Drive (debe empezar por https://drive.google.com/). Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $doc = self::texto($post, 'documento', 40);
        $notas = self::texto($post, 'notas', 4000);
        $d = ['tipo' => ($post['tipo'] ?? '') === 'persona' ? 'persona' : 'empresa', 'nombre' => $nombre,
            'documento_cifrado' => $doc === '' ? null : $this->cif->cifrar($doc), 'correo' => $correo === '' ? null : mb_strtolower($correo),
            'telefono' => self::texto($post, 'telefono', 40) ?: null, 'ciudad' => self::texto($post, 'ciudad', 80) ?: null,
            'responsable_id' => $this->responsable($post, $u), 'notas_cifradas' => $notas === '' ? null : $this->cif->cifrar($notas)];
        if ($id === null) {
            $id = $this->d->crearCliente($d, $this->f());
            ($this->registrar)('crear_cliente', 'cliente:' . $id);
        } else {
            $this->d->actualizarCliente($id, $d, ($post['estado'] ?? '') === 'inactivo' ? 'inactivo' : 'activo', $this->f());
            ($this->registrar)('cambio_cliente', 'cliente:' . $id);
        }
        $this->d->fijarCarpetaDrive('clientes', $id, $drive, $this->f());
        return ['redirigir' => '?vista=cliente&id=' . $id . '&ok=1'];
    }

    private function guardarCaso(?int $id, array $post, array $u): array
    {
        $previo = $id !== null ? $this->d->caso($id, $u) : null;
        $clienteId = $previo !== null ? (int) $previo['cliente_id'] : (int) (self::id($post, 'cliente_id') ?? 0);
        if (($id !== null && $previo === null) || $this->d->cliente($clienteId, $u) === null) {
            return $this->prohibido();
        }
        $titulo = self::texto($post, 'titulo', 200);
        $abierto = self::fechaValida((string) ($post['abierto_en'] ?? '')) ?? $this->hoy;
        $drive = self::enlaceDrive($post);
        if ($titulo === '' || $drive === false) {
            return self::r('Datos no válidos', '<p>El caso necesita un título y, si pones enlace de Drive, debe empezar por https://drive.google.com/. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $estado = isset(CentroDatos::ESTADOS_CASO[(string) ($post['estado'] ?? '')]) ? (string) $post['estado'] : 'abierto';
        $desc = self::texto($post, 'descripcion', 8000);
        $fact = Permisos::tiene($u, 'facturacion');
        $modalidad = (string) ($post['honorarios_modalidad'] ?? '');
        $d = ['titulo' => $titulo, 'area' => in_array($post['area'] ?? '', self::AREAS, true) ? (string) $post['area'] : 'Otra', 'estado' => $estado,
            'radicado' => self::texto($post, 'radicado', 60) ?: null, 'descripcion_cifrada' => $desc === '' ? null : $this->cif->cifrar($desc),
            'responsable_id' => $this->responsable($post, $u),
            'honorarios_modalidad' => $fact ? (isset(CentroDatos::MODALIDADES[$modalidad]) ? $modalidad : null) : ($previo['honorarios_modalidad'] ?? null),
            'honorarios_valor' => $fact ? self::valor($post, 'honorarios_valor') : ($previo['honorarios_valor'] ?? null), 'abierto_en' => $abierto];
        $miembros = array_values(array_intersect(array_map('intval', (array) ($post['miembros'] ?? [])), array_map(static fn(array $a): int => (int) $a['id'], $this->d->asignables())));
        if ($id === null) {
            $id = $this->d->crearCaso($clienteId, $d, $this->f());
            ($this->registrar)('crear_caso', 'caso:' . $id);
        } else {
            $cerrado = $estado === 'cerrado' ? ($previo['cerrado_en'] ?: $this->hoy) : null;
            $this->d->actualizarCaso($id, $d, $cerrado, $this->f());
            ($this->registrar)('cambio_caso', 'caso:' . $id);
        }
        // Quien no ve todos los casos no puede quitarse a sí mismo el acceso.
        if (!Permisos::tiene($u, 'todos_clientes') && $d['responsable_id'] !== (int) $u['id']) {
            $miembros[] = (int) $u['id'];
        }
        $this->d->ponerMiembros($id, $miembros);
        $this->d->fijarCarpetaDrive('casos', $id, $drive, $this->f());
        return ['redirigir' => '?vista=caso&id=' . $id . '&ok=1'];
    }

    private function crearActuacion(array $post, array $u): array
    {
        $casoId = self::id($post, 'caso_id') ?? 0;
        $desc = self::texto($post, 'descripcion', 4000);
        $fecha = self::fechaValida((string) ($post['fecha'] ?? ''));
        if ($this->d->caso($casoId, $u) === null) {
            return $this->prohibido();
        }
        if ($desc === '' || $fecha === null) {
            return self::r('Datos no válidos', '<p>Escribe qué se hizo y una fecha válida. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $visible = isset($post['visible_cliente']);
        $this->d->crearActuacion($casoId, $fecha, $this->cif->cifrar($desc), $visible, (int) $u['id'], $this->f());
        ($this->registrar)('crear_actuacion', 'caso:' . $casoId);
        $ok = '1';
        if ($visible && isset($post['avisar'])) {
            $caso = $this->d->caso($casoId, $u);
            $dest = $this->d->destinatariosPortal((int) $caso['cliente_id']);
            $enviados = 0;
            foreach ($dest as $p) {
                try {
                    $enviados += $this->correo !== null && $this->correo->portalNovedad((string) $p['correo'], (string) $p['nombre'], (string) $caso['titulo'], $this->urlPortal() . '?vista=caso&id=' . $casoId) ? 1 : 0;
                } catch (\Throwable) {
                }
            }
            ($this->registrar)('aviso_portal', 'caso:' . $casoId);
            $ok = $dest === [] ? 'sin_portal' : ($enviados === count($dest) ? 'avisado' : 'sin_correo');
        }
        return ['redirigir' => '?vista=caso&id=' . $casoId . '&ok=' . $ok];
    }

    private function crearPendiente(array $post, array $u): array
    {
        $casoId = self::id($post, 'caso_id') ?? 0;
        $titulo = self::texto($post, 'titulo', 200);
        if ($this->d->caso($casoId, $u) === null) {
            return $this->prohibido();
        }
        if ($titulo === '') {
            return self::r('Datos no válidos', '<p>Escribe qué hay que hacer. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $resp = $this->responsable($post, $u);
        $this->d->crearPendiente($casoId, $titulo, self::fechaValida((string) ($post['vence_en'] ?? '')), ($post['prioridad'] ?? '') === 'alta' ? 'alta' : 'normal',
            $resp, isset($post['visible_cliente']), (int) $u['id'], $this->f());
        $this->d->agregarMiembro($casoId, $resp);  // quien recibe el pendiente debe poder ver el caso
        ($this->registrar)('crear_pendiente', 'caso:' . $casoId);
        return ['redirigir' => '?vista=caso&id=' . $casoId . '&ok=1'];
    }

    private function marcarPendiente(array $post, array $u): array
    {
        $p = $this->d->pendiente(self::id($post, 'id') ?? 0, $u);
        if ($p === null) {
            return $this->prohibido();
        }
        $hecho = ($post['hecho'] ?? '') === '1';
        $this->d->marcarPendiente((int) $p['id'], $hecho, $this->f());
        ($this->registrar)($hecho ? 'pendiente_hecho' : 'pendiente_reabierto', 'caso:' . $p['caso_id']);
        $volver = (string) ($post['volver'] ?? '');
        return ['redirigir' => preg_match('/^\?vista=[a-z]+(&[a-z_]+=[a-z0-9_]+)*$/', $volver) ? $volver : '?vista=pendientes'];
    }

    private function crearCobro(array $post, array $u): array
    {
        $clienteId = self::id($post, 'cliente_id') ?? 0;
        $casoId = self::id($post, 'caso_id');
        $concepto = self::texto($post, 'concepto', 200);
        $valor = self::valor($post, 'valor');
        $emitido = self::fechaValida((string) ($post['emitido_en'] ?? ''));
        $todo = ['rol' => 'admin', 'id' => 0];  // facturación ve todos los clientes
        $caso = $casoId !== null ? $this->d->caso($casoId, $todo) : null;
        if ($this->d->cliente($clienteId, $todo) === null || ($casoId !== null && ($caso === null || (int) $caso['cliente_id'] !== $clienteId))) {
            return $this->prohibido();
        }
        if ($concepto === '' || $valor === null || $valor <= 0 || $emitido === null) {
            return self::r('Datos no válidos', '<p>Revisa el concepto, el valor y la fecha. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $id = $this->d->crearCobro($clienteId, $casoId, $concepto, $valor, $emitido, self::fechaValida((string) ($post['vence_en'] ?? '')),
            self::texto($post, 'referencia', 40) ?: null, (int) $u['id'], $this->f());
        ($this->registrar)('crear_cobro', 'cobro:' . $id);
        return ['redirigir' => '?vista=cobro&id=' . $id . '&ok=1'];
    }

    private function crearPago(array $post, array $u): array
    {
        $c = $this->d->cobro(self::id($post, 'cobro_id') ?? 0);
        $valor = self::valor($post, 'valor');
        $fecha = self::fechaValida((string) ($post['fecha'] ?? ''));
        if ($c === null || $c['estado'] !== 'pendiente') {
            return $this->prohibido();
        }
        if ($valor === null || $valor <= 0 || $fecha === null) {
            return self::r('Datos no válidos', '<p>Revisa el valor y la fecha del pago. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        $medio = isset(CentroDatos::MEDIOS_PAGO[(string) ($post['medio'] ?? '')]) ? (string) $post['medio'] : 'otro';
        $this->d->registrarPago((int) $c['id'], $fecha, $valor, $medio, (int) $u['id'], $this->f());
        ($this->registrar)('crear_pago', 'cobro:' . $c['id']);
        return ['redirigir' => '?vista=cobro&id=' . $c['id'] . '&ok=1'];
    }

    private function anularCobro(array $post): array
    {
        $id = self::id($post, 'cobro_id') ?? 0;
        $this->d->anularCobro($id);
        ($this->registrar)('anular_cobro', 'cobro:' . $id);
        return ['redirigir' => '?vista=cobro&id=' . $id . '&ok=1'];
    }

    private function invitar(array $post): array
    {
        $nombre = self::texto($post, 'nombre', 120);
        $correo = mb_strtolower(self::texto($post, 'correo', 254));
        if ($nombre === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return self::r('Datos no válidos', '<p>Revisa el nombre y el correo. <a href="?vista=equipo">Volver</a></p>', 400);
        }
        foreach ($this->d->equipo() as $m) {
            if ($m['correo'] === $correo) {
                return self::r('Ya existe', '<p>Esa persona ya está en el equipo. Usa “Enviar enlace nuevo” en su fila. <a href="?vista=equipo">Volver</a></p>', 409);
            }
        }
        [$token, $sha, $expira] = $this->nuevoToken();
        $id = $this->d->invitar($correo, $nombre, Permisos::normalizar((array) ($post['permisos'] ?? [])), $sha, $expira, $this->f());
        ($this->registrar)('invitar_usuario', 'usuario:' . $id);
        return ['redirigir' => '?vista=equipo&ok=' . ($this->enviarInvitacion($correo, $nombre, $token, $expira) ? 'invitado' : 'sin_correo')];
    }

    private function guardarMiembro(array $post): array
    {
        $m = $this->d->miembroEquipo(self::id($post, 'id') ?? 0);
        if ($m === null || $m['rol'] === 'admin') {
            return $this->prohibido();
        }
        $nombre = self::texto($post, 'nombre', 120) ?: (string) $m['nombre'];
        $this->d->actualizarMiembro((int) $m['id'], $nombre, Permisos::normalizar((array) ($post['permisos'] ?? [])), isset($post['activo']));
        ($this->registrar)('cambio_usuario', 'usuario:' . $m['id']);
        return ['redirigir' => '?vista=equipo&ok=1'];
    }

    private function reinvitar(array $post): array
    {
        $m = $this->d->miembroEquipo(self::id($post, 'id') ?? 0);
        if ($m === null || $m['rol'] === 'admin' || !(int) $m['activo']) {
            return $this->prohibido();
        }
        [$token, $sha, $expira] = $this->nuevoToken();
        $this->d->reinvitar((int) $m['id'], $sha, $expira);
        ($this->registrar)('reinvitar_usuario', 'usuario:' . $m['id']);
        return ['redirigir' => '?vista=equipo&ok=' . ($this->enviarInvitacion((string) $m['correo'], (string) $m['nombre'], $token, $expira) ? 'reinvitado' : 'sin_correo')];
    }

    // ---------- Portal de clientes ----------

    private const AVISOS_PORTAL = [
        'portal_invitado' => 'Acceso creado. Le enviamos un correo con el enlace para crear su contraseña (vence en 72 horas).',
        'portal_reinvitado' => 'Enviamos un enlace nuevo. La contraseña anterior quedó anulada.',
        'portal_quitado' => 'Acceso quitado. Esa persona ya no puede entrar al portal.',
        'avisado' => 'Actuación registrada y aviso enviado al cliente.',
        'sin_portal' => 'Actuación registrada. No se envió aviso: nadie de este cliente tiene acceso activo al portal todavía.',
        'sin_correo' => 'Se guardó, pero algún correo no salió. Intenta de nuevo en unos minutos.',
    ];

    /** Dar o quitar acceso al portal: administradora o responsable del cliente. */
    private static function gestionaPortal(array $c, array $u): bool
    {
        return Permisos::esAdmin($u) || (int) ($c['responsable_id'] ?? 0) === (int) $u['id'];
    }

    private function seccionPortal(array $c, array $u): string
    {
        $id = (int) $c['id'];
        $gestiona = self::gestionaPortal($c, $u);
        $filas = '';
        foreach ($this->d->accesosPortal($id) as $a) {
            $estado = !(int) $a['activo'] ? 'Sin acceso' : ((int) $a['sin_clave'] ? 'Esperando que cree su contraseña' : 'Activo');
            $botones = '';
            if ($gestiona) {
                $botones = '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="portal_reinvitar"><input type="hidden" name="id" value="' . (int) $a['id'] . '">'
                    . '<button type="submit" class="secundario">' . ((int) $a['activo'] ? 'Enviar enlace nuevo' : 'Devolver acceso') . '</button></form>'
                    . ((int) $a['activo'] ? '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="portal_quitar"><input type="hidden" name="id" value="' . (int) $a['id'] . '">'
                        . '<button type="submit" class="secundario">Quitar acceso</button></form>' : '');
            }
            $filas .= '<tr><td>' . self::e($a['nombre']) . '<span class="sub">' . self::e($a['correo']) . '</span></td><td>' . self::e($estado) . '</td>'
                . '<td class="fecha">' . ($a['ultimo_ingreso'] ? self::local((string) $a['ultimo_ingreso']) : '—') . '</td><td class="botones">' . $botones . '</td></tr>';
        }
        $html = '<div class="cabecera"><h2>Portal del cliente</h2><a href="' . self::e($this->urlPortal()) . '" rel="noopener" target="_blank">Abrir el portal</a></div>'
            . '<p class="sub">En el portal el cliente ve sus casos, el estado, el responsable y solo las actuaciones y pendientes marcados como «visible al cliente». Nunca ve la descripción interna, las notas ni los honorarios.</p>'
            . ($filas === '' ? '<p class="vacio">Nadie de este cliente tiene acceso al portal todavía.</p>'
                : '<div class="tabla"><table><thead><tr><th scope="col">Persona</th><th scope="col">Estado</th><th scope="col">Último ingreso</th><th scope="col"><span class="oculto">Acciones</span></th></tr></thead><tbody>' . $filas . '</tbody></table></div>');
        if (!$gestiona) {
            return $html . '<p class="sub">Solo la administradora o el responsable del cliente pueden dar o quitar acceso.</p>';
        }
        if (Permisos::tiene($u, 'facturacion')) {
            $html .= '<form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="portal_cobros"><input type="hidden" name="cliente_id" value="' . $id . '">'
                . '<input type="hidden" name="mostrar" value="' . ((int) ($c['portal_cobros'] ?? 0) ? '0' : '1') . '">'
                . '<p class="sub">Cuentas de cobro en el portal: <strong>' . ((int) ($c['portal_cobros'] ?? 0) ? 'se muestran' : 'no se muestran') . '</strong> '
                . '<button type="submit" class="secundario">' . ((int) ($c['portal_cobros'] ?? 0) ? 'Ocultarlas' : 'Mostrarlas') . '</button></p></form>';
        }
        return $html . '<details class="desplegable"><summary>Dar acceso al portal</summary><form method="post" class="tarjeta-form ancho">' . $this->campoCsrf()
            . '<input type="hidden" name="accion" value="portal_invitar"><input type="hidden" name="cliente_id" value="' . $id . '">'
            . '<div class="fila"><div><label for="pt-nombre">Nombre de la persona</label><input id="pt-nombre" name="nombre" maxlength="120" required value="' . ($c['tipo'] === 'persona' ? self::e((string) $c['nombre']) : '') . '"></div>'
            . '<div><label for="pt-correo">Su correo</label><input id="pt-correo" name="correo" type="email" maxlength="254" required value="' . self::e((string) ($c['correo'] ?? '')) . '"></div></div>'
            . '<p class="sub">Le llegará un correo desde info@tegialegal.com con un enlace para crear su contraseña. Cada vez que entre recibirá un código en ese mismo correo.</p>'
            . '<button type="submit">Dar acceso y enviar el correo</button></form></details>';
    }

    private function portalInvitar(array $post, array $u): array
    {
        $c = $this->d->cliente(self::id($post, 'cliente_id') ?? 0, $u);
        if ($c === null || !self::gestionaPortal($c, $u)) {
            return $this->prohibido();
        }
        $nombre = self::texto($post, 'nombre', 120);
        $correo = mb_strtolower(self::texto($post, 'correo', 254));
        if ($nombre === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            return self::r('Datos no válidos', '<p>Revisa el nombre y el correo. Usa el botón Atrás del navegador para corregirlo.</p>', 400);
        }
        if ($this->d->correoPortalEnUso($correo)) {
            return self::r('Ese correo ya tiene acceso', '<p>Ese correo ya tiene una cuenta en el portal (de este u otro cliente). Usa «Enviar enlace nuevo» en su fila o escribe otro correo.</p>', 409);
        }
        [$token, $sha, $expira] = $this->nuevoToken(72);
        $id = $this->d->invitarPortal((int) $c['id'], $correo, $nombre, $sha, $expira, (int) $u['id'], $this->f());
        ($this->registrar)('portal_dar_acceso', 'cliente:' . $c['id']);
        $ok = $this->enviarPortal($correo, $nombre, (string) $c['nombre'], $token, $expira);
        return ['redirigir' => '?vista=cliente&id=' . $c['id'] . '&ok=' . ($ok ? 'portal_invitado' : 'sin_correo')];
    }

    private function portalCambiar(string $accion, array $post, array $u): array
    {
        $a = $this->d->accesoPortal(self::id($post, 'id') ?? 0);
        $c = $a !== null ? $this->d->cliente((int) $a['cliente_id'], $u) : null;
        if ($c === null || !self::gestionaPortal($c, $u)) {
            return $this->prohibido();
        }
        if ($accion === 'portal_quitar') {
            $this->d->quitarPortal((int) $a['id']);
            ($this->registrar)('portal_quitar_acceso', 'cliente:' . $c['id']);
            return ['redirigir' => '?vista=cliente&id=' . $c['id'] . '&ok=portal_quitado'];
        }
        [$token, $sha, $expira] = $this->nuevoToken(72);
        $this->d->reinvitarPortal((int) $a['id'], $sha, $expira);
        ($this->registrar)('portal_reenviar', 'cliente:' . $c['id']);
        $ok = $this->enviarPortal((string) $a['correo'], (string) $a['nombre'], (string) $c['nombre'], $token, $expira);
        return ['redirigir' => '?vista=cliente&id=' . $c['id'] . '&ok=' . ($ok ? 'portal_reinvitado' : 'sin_correo')];
    }

    private function portalCobros(array $post, array $u): array
    {
        $c = $this->d->cliente(self::id($post, 'cliente_id') ?? 0, $u);
        if ($c === null || !self::gestionaPortal($c, $u) || !Permisos::tiene($u, 'facturacion')) {
            return $this->prohibido();
        }
        $this->d->ponerPortalCobros((int) $c['id'], ($post['mostrar'] ?? '') === '1');
        ($this->registrar)('portal_cobros', 'cliente:' . $c['id']);
        return ['redirigir' => '?vista=cliente&id=' . $c['id'] . '&ok=1'];
    }

    private function enviarPortal(string $correo, string $nombre, string $cliente, string $token, string $expira): bool
    {
        if ($this->correo === null) {
            return false;
        }
        $vence = (new DateTimeImmutable($expira, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y \a \l\a\s g:i a');
        try {
            return $this->correo->portalEnlace($correo, $nombre, $cliente, $this->urlPortal() . '?accion=clave&t=' . $token, $vence);
        } catch (\Throwable) {
            return false;
        }
    }

    private function urlPortal(): string
    {
        return rtrim((string) ($this->cfg['url_portal'] ?? 'https://www.tegialegal.com/portal/'), '/') . '/';
    }

    // =====================================================================
    // Formularios y tablas
    // =====================================================================

    /** Enlace de Google Drive válido o null; false si escribieron algo que no es de Drive. */
    private static function enlaceDrive(array $post): string|false|null
    {
        $u = self::texto($post, 'carpeta_drive', 300);
        if ($u === '') {
            return null;
        }
        return preg_match('#^https://(drive|docs)\.google\.com/[A-Za-z0-9/_\-?=&.%]+$#', $u) === 1 ? $u : false;
    }

    private static function botonDrive(?string $url): string
    {
        return $url ? '<dt>Carpeta en Drive</dt><dd><a href="' . self::e($url) . '" target="_blank" rel="noopener noreferrer">Abrir en Google Drive ↗</a></dd>' : '';
    }

    private function formCliente(?array $c, array $u, string $accion, string $boton, string $doc = '', string $notas = ''): string
    {
        $v = static fn(string $k): string => self::e((string) ($c[$k] ?? ''));
        $p = $c ? 'e' : 'n';
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="' . $accion . '">'
            . ($c ? '<input type="hidden" name="id" value="' . (int) $c['id'] . '">' : '')
            . '<label for="' . $p . 'c-tipo">Tipo</label><select id="' . $p . 'c-tipo" name="tipo"><option value="empresa">Empresa</option><option value="persona"' . (($c['tipo'] ?? '') === 'persona' ? ' selected' : '') . '>Persona</option></select>'
            . '<label for="' . $p . 'c-nombre">Nombre o razón social</label><input id="' . $p . 'c-nombre" name="nombre" maxlength="200" required value="' . $v('nombre') . '">'
            . '<label for="' . $p . 'c-doc">NIT o documento (se guarda cifrado)</label><input id="' . $p . 'c-doc" name="documento" maxlength="40" value="' . self::e($doc) . '" autocomplete="off">'
            . '<div class="fila"><div><label for="' . $p . 'c-correo">Correo</label><input id="' . $p . 'c-correo" name="correo" type="email" maxlength="254" value="' . $v('correo') . '"></div>'
            . '<div><label for="' . $p . 'c-tel">Teléfono</label><input id="' . $p . 'c-tel" name="telefono" maxlength="40" value="' . $v('telefono') . '"></div>'
            . '<div><label for="' . $p . 'c-ciudad">Ciudad</label><input id="' . $p . 'c-ciudad" name="ciudad" maxlength="80" value="' . $v('ciudad') . '"></div></div>'
            . '<label for="' . $p . 'c-drive">Carpeta en Google Drive (enlace)</label><input id="' . $p . 'c-drive" name="carpeta_drive" type="url" maxlength="300" placeholder="https://drive.google.com/drive/folders/…" value="' . $v('carpeta_drive') . '">'
            . '<label for="' . $p . 'c-resp">Responsable</label>' . $this->selectEquipo('responsable_id', $p . 'c-resp', (int) ($c['responsable_id'] ?? $u['id']))
            . '<label for="' . $p . 'c-notas">Notas internas (cifradas)</label><textarea id="' . $p . 'c-notas" name="notas" rows="3" maxlength="4000">' . self::e($notas) . '</textarea>'
            . ($c ? '<label class="check"><input type="checkbox" name="estado" value="inactivo"' . ($c['estado'] === 'inactivo' ? ' checked' : '') . '> Cliente inactivo</label>' : '')
            . '<button type="submit">' . $boton . '</button></form>';
    }

    private function formCaso(?array $k, int $clienteId, array $u, string $accion, string $boton, string $desc = ''): string
    {
        $p = $k ? 'e' : 'n';
        $areas = '';
        foreach (self::AREAS as $a) {
            $areas .= '<option' . (($k['area'] ?? '') === $a ? ' selected' : '') . '>' . self::e($a) . '</option>';
        }
        $estados = '';
        foreach (CentroDatos::ESTADOS_CASO as $kk => $vv) {
            $estados .= '<option value="' . $kk . '"' . (($k['estado'] ?? 'abierto') === $kk ? ' selected' : '') . '>' . $vv . '</option>';
        }
        $honorarios = '';
        if (Permisos::tiene($u, 'facturacion')) {
            $mods = '<option value="">—</option>';
            foreach (CentroDatos::MODALIDADES as $kk => $vv) {
                $mods .= '<option value="' . $kk . '"' . (($k['honorarios_modalidad'] ?? '') === $kk ? ' selected' : '') . '>' . $vv . '</option>';
            }
            $honorarios = '<div class="fila"><div><label for="' . $p . 'k-mod">Honorarios</label><select id="' . $p . 'k-mod" name="honorarios_modalidad">' . $mods . '</select></div>'
                . '<div><label for="' . $p . 'k-val">Valor (pesos)</label><input id="' . $p . 'k-val" name="honorarios_valor" inputmode="numeric" value="' . self::e((string) ($k['honorarios_valor'] ?? '')) . '"></div></div>';
        }
        $miembrosActuales = array_map(static fn(array $m): int => (int) $m['id'], $k['miembros'] ?? []);
        $checks = '';
        foreach ($this->d->asignables() as $a) {
            $checks .= '<label class="check"><input type="checkbox" name="miembros[]" value="' . (int) $a['id'] . '"' . (in_array((int) $a['id'], $miembrosActuales, true) ? ' checked' : '') . '> ' . self::e($a['nombre']) . '</label>';
        }
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="' . $accion . '">'
            . ($k ? '<input type="hidden" name="id" value="' . (int) $k['id'] . '">' : '<input type="hidden" name="cliente_id" value="' . $clienteId . '">')
            . '<label for="' . $p . 'k-titulo">Título del caso</label><input id="' . $p . 'k-titulo" name="titulo" maxlength="200" required value="' . self::e((string) ($k['titulo'] ?? '')) . '">'
            . '<div class="fila"><div><label for="' . $p . 'k-area">Área</label><select id="' . $p . 'k-area" name="area">' . $areas . '</select></div>'
            . '<div><label for="' . $p . 'k-estado">Estado</label><select id="' . $p . 'k-estado" name="estado">' . $estados . '</select></div>'
            . '<div><label for="' . $p . 'k-abierto">Abierto el</label><input id="' . $p . 'k-abierto" name="abierto_en" type="date" value="' . self::e((string) ($k['abierto_en'] ?? $this->hoy)) . '"></div></div>'
            . '<label for="' . $p . 'k-rad">Radicado o número de proceso</label><input id="' . $p . 'k-rad" name="radicado" maxlength="60" value="' . self::e((string) ($k['radicado'] ?? '')) . '">'
            . '<label for="' . $p . 'k-drive">Carpeta del caso en Google Drive (enlace)</label><input id="' . $p . 'k-drive" name="carpeta_drive" type="url" maxlength="300" placeholder="https://drive.google.com/drive/folders/…" value="' . self::e((string) ($k['carpeta_drive'] ?? '')) . '">'
            . '<label for="' . $p . 'k-resp">Responsable</label>' . $this->selectEquipo('responsable_id', $p . 'k-resp', (int) ($k['responsable_id'] ?? $u['id']))
            . '<fieldset><legend>Equipo del caso</legend>' . $checks . '</fieldset>'
            . '<label for="' . $p . 'k-desc">Descripción (cifrada)</label><textarea id="' . $p . 'k-desc" name="descripcion" rows="4" maxlength="8000">' . self::e($desc) . '</textarea>'
            . $honorarios . '<button type="submit">' . $boton . '</button></form>';
    }

    private function formCobro(int $clienteId, ?int $casoId, array $casos): string
    {
        $selCaso = '';
        if ($casoId === null && $casos) {
            $selCaso = '<label for="b-caso">Caso (opcional)</label><select id="b-caso" name="caso_id"><option value="">—</option>';
            foreach ($casos as $k) {
                $selCaso .= '<option value="' . (int) $k['id'] . '">' . self::e($k['titulo']) . '</option>';
            }
            $selCaso .= '</select>';
        }
        $vence = (new DateTimeImmutable($this->hoy))->modify('+15 days')->format('Y-m-d');
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="cobro_crear">'
            . '<input type="hidden" name="cliente_id" value="' . $clienteId . '">' . ($casoId !== null ? '<input type="hidden" name="caso_id" value="' . $casoId . '">' : '')
            . $selCaso . '<label for="b-concepto">Concepto</label><input id="b-concepto" name="concepto" maxlength="200" required>'
            . '<div class="fila"><div><label for="b-valor">Valor (pesos)</label><input id="b-valor" name="valor" inputmode="numeric" required></div>'
            . '<div><label for="b-emitido">Emitida</label><input id="b-emitido" name="emitido_en" type="date" value="' . $this->hoy . '" required></div>'
            . '<div><label for="b-vence">Vence</label><input id="b-vence" name="vence_en" type="date" value="' . $vence . '"></div></div>'
            . '<label for="b-ref">Número de factura electrónica (si ya se emitió)</label><input id="b-ref" name="referencia" maxlength="40">'
            . '<button type="submit">Crear cuenta de cobro</button></form>';
    }

    private function formMiembro(array $m): string
    {
        $actuales = explode(',', (string) $m['permisos']);
        $checks = '';
        foreach (Permisos::LISTA as $k => $v) {
            $checks .= '<label class="check"><input type="checkbox" name="permisos[]" value="' . $k . '"' . (in_array($k, $actuales, true) ? ' checked' : '') . '> ' . self::e($v) . '</label>';
        }
        $id = (int) $m['id'];
        return '<form method="post" class="tarjeta-form ancho">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="equipo_guardar"><input type="hidden" name="id" value="' . $id . '">'
            . '<label for="m' . $id . '-nombre">Nombre</label><input id="m' . $id . '-nombre" name="nombre" maxlength="120" value="' . self::e($m['nombre']) . '">'
            . '<fieldset><legend>Permisos</legend>' . $checks . '</fieldset>'
            . '<label class="check"><input type="checkbox" name="activo" value="1"' . ((int) $m['activo'] ? ' checked' : '') . '> Acceso activo (desmárcalo para bloquearlo de inmediato)</label>'
            . '<button type="submit">Guardar</button></form>'
            . ((int) $m['activo'] ? '<form method="post" class="anular">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="equipo_reinvitar"><input type="hidden" name="id" value="' . $id . '">'
                . '<button type="submit" class="secundario">Enviar enlace nuevo (anula su contraseña y su app)</button></form>' : '');
    }

    private function tablaPendientes(array $lista, string $volver, bool $enCaso, string $vacio, bool $mostrarCaso = true): string
    {
        if (!$lista) {
            return '<p class="vacio">' . self::e($vacio) . '</p>';
        }
        $filas = '';
        foreach ($lista as $p) {
            $hecho = $p['estado'] === 'hecho';
            $vence = $p['vence_en'] ? (string) $p['vence_en'] : '';
            $clase = $hecho ? 'hecho' : ($vence !== '' && $vence < $this->hoy ? 'vencido' : ($vence === $this->hoy ? 'hoy' : ''));
            $filas .= '<tr' . ($clase ? ' class="' . $clase . '"' : '') . '><td class="fecha">' . ($vence ? self::fecha($vence) : 'Sin fecha')
                . ($clase === 'vencido' ? '<span class="sub">Vencido</span>' : ($clase === 'hoy' ? '<span class="sub">Hoy</span>' : '')) . '</td>'
                . '<td>' . ($p['prioridad'] === 'alta' ? '<span class="etiqueta alta">Alta</span> ' : '') . self::e($p['titulo'])
                . ((int) $p['visible_cliente'] ? ' <span class="etiqueta">Visible al cliente</span>' : '')
                . ($mostrarCaso && !$enCaso ? '<span class="sub"><a href="?vista=caso&amp;id=' . (int) $p['caso_id'] . '">' . self::e($p['caso']) . '</a> · ' . self::e($p['cliente']) . '</span>' : '') . '</td>'
                . '<td>' . self::e((string) ($p['responsable'] ?? '—')) . '</td>'
                . '<td><form method="post" class="en-linea">' . $this->campoCsrf() . '<input type="hidden" name="accion" value="pendiente_marcar"><input type="hidden" name="id" value="' . (int) $p['id'] . '">'
                . '<input type="hidden" name="hecho" value="' . ($hecho ? '0' : '1') . '"><input type="hidden" name="volver" value="' . self::e($volver) . '">'
                . '<button type="submit" class="' . ($hecho ? 'secundario' : 'chico') . '">' . ($hecho ? 'Reabrir' : 'Hecho') . '</button></form></td></tr>';
        }
        return '<div class="tabla"><table><thead><tr><th scope="col">Vence</th><th scope="col">Pendiente</th><th scope="col">Responsable</th><th scope="col"><span class="oculto">Acción</span></th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    private function tablaCasos(array $lista, bool $conCliente): string
    {
        if (!$lista) {
            return '<p class="vacio">No hay casos aquí.</p>';
        }
        $filas = '';
        foreach ($lista as $k) {
            $filas .= '<tr><td><a href="?vista=caso&amp;id=' . (int) $k['id'] . '">' . self::e($k['titulo']) . '</a><span class="sub">' . self::e($k['area'])
                . ($k['radicado'] ? ' · ' . self::e($k['radicado']) : '') . '</span></td>'
                . ($conCliente ? '<td><a href="?vista=cliente&amp;id=' . (int) $k['cliente_id'] . '">' . self::e($k['cliente']) . '</a></td>' : '')
                . '<td>' . self::estadoCaso((string) $k['estado']) . '</td><td>' . (int) $k['pendientes'] . '</td><td>' . self::e((string) ($k['responsable'] ?? '—')) . '</td></tr>';
        }
        return '<div class="tabla"><table><thead><tr><th scope="col">Caso</th>' . ($conCliente ? '<th scope="col">Cliente</th>' : '')
            . '<th scope="col">Estado</th><th scope="col">Pendientes</th><th scope="col">Responsable</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    private function tablaCobros(array $lista, bool $conCliente): string
    {
        if (!$lista) {
            return '<p class="vacio">No hay cuentas de cobro aquí.</p>';
        }
        $filas = '';
        foreach ($lista as $c) {
            $filas .= '<tr><td><a href="?vista=cobro&amp;id=' . (int) $c['id'] . '">' . self::e($c['numero']) . '</a><span class="sub">' . self::e($c['concepto']) . '</span></td>'
                . ($conCliente ? '<td>' . self::e($c['cliente']) . '</td>' : '')
                . '<td class="fecha">' . self::fecha((string) $c['emitido_en']) . '</td><td class="num">' . self::pesos((int) $c['valor']) . '</td>'
                . '<td class="num">' . self::pesos($c['estado'] === 'pendiente' ? max(0, (int) $c['valor'] - (int) $c['pagado']) : 0) . '</td><td>' . self::estadoCobro($c, $this->hoy) . '</td></tr>';
        }
        return '<div class="tabla"><table><thead><tr><th scope="col">Cuenta</th>' . ($conCliente ? '<th scope="col">Cliente</th>' : '')
            . '<th scope="col">Emitida</th><th scope="col">Valor</th><th scope="col">Saldo</th><th scope="col">Estado</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
    }

    // =====================================================================
    // Utilidades
    // =====================================================================

    private function selectEquipo(string $nombre, string $id, int $actual): string
    {
        $o = '<select id="' . $id . '" name="' . $nombre . '">';
        foreach ($this->d->asignables() as $a) {
            $o .= '<option value="' . (int) $a['id'] . '"' . ((int) $a['id'] === $actual ? ' selected' : '') . '>' . self::e($a['nombre']) . '</option>';
        }
        return $o . '</select>';
    }

    /** Responsable elegido si es del equipo activo; si no, quien hace el cambio. */
    private function responsable(array $post, array $u): int
    {
        $r = self::id($post, 'responsable_id');
        foreach ($this->d->asignables() as $a) {
            if ((int) $a['id'] === $r) {
                return $r;
            }
        }
        return (int) $u['id'];
    }

    /** @return array{0:string,1:string,2:string} token, su huella y su vencimiento (UTC, 48 h) */
    private function nuevoToken(int $horas = 48): array
    {
        $token = bin2hex(random_bytes(32));
        return [$token, hash('sha256', $token), $this->ahora->setTimezone(new DateTimeZone('UTC'))->modify('+' . $horas . ' hours')->format('Y-m-d H:i:s')];
    }

    private function enviarInvitacion(string $correo, string $nombre, string $token, string $expira): bool
    {
        if ($this->correo === null) {
            return false;
        }
        $enlace = rtrim((string) ($this->cfg['url_panel'] ?? 'https://www.tegialegal.com/panel/'), '/') . '/?accion=invitacion&t=' . $token;
        $vence = (new DateTimeImmutable($expira, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y \a \l\a\s g:i a');
        try {
            return $this->correo->enlacePanel($correo, $nombre, $enlace, $vence);
        } catch (\Throwable) {
            return false;
        }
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

    private function prohibido(): array
    {
        return self::r('Sin acceso', '<p>No tienes permiso para ver o cambiar esto. Si lo necesitas, pídeselo a la administradora.</p>', 403);
    }

    private function f(): string
    {
        return $this->ahora->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function r(string $titulo, string $cuerpo, int $codigo = 200): array
    {
        return ['titulo' => $titulo, 'cuerpo' => $cuerpo, 'codigo' => $codigo];
    }

    private static function aviso(string $ok, array $mensajes = []): string
    {
        if ($ok === '') {
            return '';
        }
        $m = $mensajes[$ok] ?? 'Cambios guardados.';
        return '<p class="' . (in_array($ok, ['sin_correo', 'sin_portal'], true) ? 'alerta' : 'ok') . '" role="status">' . self::e($m) . '</p>';
    }

    private static function estadoCaso(string $e): string
    {
        return '<span class="estado k-' . self::e($e) . '">' . self::e(CentroDatos::ESTADOS_CASO[$e] ?? $e) . '</span>';
    }

    private static function estadoCobro(array $c, string $hoy): string
    {
        if ($c['estado'] === 'pendiente' && $c['vence_en'] && (string) $c['vence_en'] < $hoy) {
            return '<span class="estado e-nueva">Vencida</span>';
        }
        return '<span class="estado b-' . self::e((string) $c['estado']) . '">' . self::e(['pendiente' => 'Por cobrar', 'pagado' => 'Pagada', 'anulado' => 'Anulada'][$c['estado']] ?? $c['estado']) . '</span>';
    }

    private static function corto(string $p): string
    {
        return ['todos_clientes' => 'Todos los clientes', 'facturacion' => 'Facturación', 'consultas' => 'Consultas del sitio', 'prospeccion' => 'CRM', 'aprobar' => 'Aprueba'][$p] ?? $p;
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

    /** Pesos sin decimales: acepta "1.500.000", "$ 1500000" o "1500000". */
    private static function valor(array $post, string $k): ?int
    {
        $v = preg_replace('/[^\d]/', '', (string) ($post[$k] ?? ''));
        return $v === '' || strlen($v) > 15 ? null : (int) $v;
    }

    private static function fechaValida(string $v): ?string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }

    public static function pesos(int $v): string
    {
        return '$ ' . number_format($v, 0, ',', '.');
    }

    private static function fecha(string $ymd): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
        return $d ? $d->format('d/m/Y') : '';
    }

    private static function local(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i');
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
