<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Portal de clientes (/portal/). El cliente ve sus casos: estado, lo hecho y los próximos pasos que el equipo marcó como visibles,
 * y sus cuentas de cobro si el equipo lo activó.
 * Seguridad: acceso creado por el equipo con enlace de un solo uso; ingreso con contraseña (mín. 10) + código de 6 dígitos al correo
 * (10 min, 5 intentos); límite de intentos por IP y por cuenta; sesión con caducidad; CSRF; bitácora; respuestas que no revelan
 * si un correo tiene acceso.
 */
final class Portal
{
    public const INACTIVIDAD_S = 1800;
    public const SESION_MAX_S = 8 * 3600;
    private const MAX_FALLIDOS_IP = 8;       // por 15 min
    private const MAX_FALLIDOS_CUENTA = 5;   // por 15 min
    private const CODIGO_MIN = 10;
    private const CODIGO_INTENTOS = 5;
    private const MIN_CLAVE = 10;

    /** @var callable():DateTimeImmutable */
    private $reloj;

    public function __construct(private PortalDatos $datos, private Cifrado $cifrado, private array $cfg, private ?Correo $correo = null, ?callable $reloj = null)
    {
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{codigo:int,html:string,redirigir:?string,regenerar:bool} */
    public function atender(array $get, array $post, array &$s, string $ip, string $metodo): array
    {
        $ahora = ($this->reloj)();
        $ipH = hash_hmac('sha256', $ip, (string) $this->cfg['secreto_ip']);
        $s['csrf'] ??= bin2hex(random_bytes(32));
        $accion = (string) ($get['accion'] ?? '');
        if ($metodo === 'POST' && !hash_equals((string) $s['csrf'], (string) ($post['csrf'] ?? ''))) {
            return $this->pagina(400, 'Solicitud no válida', '<p>La página cambió. Vuelve a cargarla e inténtalo de nuevo.</p>', null, $s);
        }
        if ($accion === 'clave') {
            return $this->crearClave($get, $post, $s, $ipH, $metodo, $ahora);
        }
        if ($accion === 'olvide') {
            return $this->olvide($post, $s, $ipH, $metodo, $ahora);
        }

        $uid = $this->enSesion($s, $ahora);
        $u = $uid !== null ? $this->datos->porId($uid) : null;
        if ($uid !== null && $u === null) {
            $s = ['csrf' => bin2hex(random_bytes(32))];
        }
        if ($u === null) {
            if ($metodo === 'POST' && ($post['accion'] ?? '') === 'entrar') {
                return $this->entrar($post, $s, $ipH, $ahora);
            }
            if ($metodo === 'POST' && ($post['accion'] ?? '') === 'codigo') {
                return $this->verificarCodigo($post, $s, $ipH, $ahora);
            }
            if (isset($s['pre'])) {
                return $this->formCodigo($s, null);
            }
            return $this->login($s, null, isset($get['listo']) ? 'Tu contraseña quedó guardada. Ya puedes entrar.' : null);
        }

        if ($metodo === 'POST') {
            if (($post['accion'] ?? '') === 'salir') {
                $this->datos->registrar('portal_salida', 'portal:' . $uid, $ipH, self::f($ahora));
                $s = [];
                return ['codigo' => 303, 'html' => '', 'redirigir' => './', 'regenerar' => true];
            }
            return $this->pagina(400, 'Acción no válida', '<p>Acción no reconocida.</p>', $u, $s);
        }
        if (($get['vista'] ?? '') === 'caso' && ctype_digit((string) ($get['id'] ?? ''))) {
            return $this->caso((int) $get['id'], $u, $s, $ipH, $ahora);
        }
        if (($get['vista'] ?? '') === 'cobros' && (int) $u['portal_cobros']) {
            return $this->cobros($u, $s, $ahora);
        }
        return $this->inicio($u, $s);
    }

    // ---------- Ingreso en dos pasos ----------

    private function login(array &$s, ?string $error, ?string $ok = null): array
    {
        $cuerpo = '<p class="lead">Aquí puedes ver en qué va tu caso, lo que hemos hecho y los próximos pasos.</p>'
            . ($ok ? '<p class="ok" role="status">' . self::e($ok) . '</p>' : '')
            . ($error ? '<p class="alerta" role="alert">' . self::e($error) . '</p>' : '')
            . '<form method="post" class="tarjeta-form">' . $this->csrf($s) . '<input type="hidden" name="accion" value="entrar">'
            . '<label for="correo">Correo</label><input id="correo" name="correo" type="email" autocomplete="username" required>'
            . '<label for="clave">Contraseña</label><input id="clave" name="clave" type="password" autocomplete="current-password" required>'
            . '<button type="submit">Continuar</button></form>'
            . '<p class="enlaces"><a href="?accion=olvide">Olvidé mi contraseña</a></p>'
            . '<p class="sub">¿Aún no tienes acceso? Pídelo a tu abogado en Tegia Legal.</p>';
        return $this->pagina($error ? 401 : 200, 'Portal de clientes', $cuerpo, null, $s);
    }

    private function entrar(array $post, array &$s, string $ipH, DateTimeImmutable $ahora): array
    {
        $correo = mb_strtolower(trim((string) ($post['correo'] ?? '')));
        $cuentaH = 'cuenta:' . substr(hash('sha256', 'portal|' . $correo), 0, 24);
        if ($this->bloqueado($ipH, $cuentaH, $ahora)) {
            $this->datos->registrar('portal_bloqueado', $cuentaH, $ipH, self::f($ahora));
            return $this->login($s, 'Demasiados intentos. Espera 15 minutos e inténtalo de nuevo.');
        }
        $u = $this->datos->porCorreo($correo);
        $ok = $u !== null && (string) $u['clave_hash'] !== '' && password_verify((string) ($post['clave'] ?? ''), (string) $u['clave_hash']);
        if (!$ok) {
            password_verify('x', '$2y$10$' . str_repeat('a', 53));
            $this->datos->registrar('portal_fallido', $cuentaH, $ipH, self::f($ahora));
            return $this->login($s, 'El correo o la contraseña no coinciden.');
        }
        $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->datos->guardarCodigo((int) $u['id'], $this->huellaCodigo((int) $u['id'], $codigo), self::f($ahora->modify('+' . self::CODIGO_MIN . ' minutes')));
        $enviado = $this->correo !== null && $this->correo->portalCodigo((string) $u['correo'], (string) $u['nombre'], $codigo);
        if (!$enviado) {
            return $this->login($s, 'No pudimos enviarte el código. Inténtalo de nuevo en unos minutos.');
        }
        $s = ['csrf' => bin2hex(random_bytes(32)), 'pre' => ['id' => (int) $u['id'], 'hasta' => $ahora->getTimestamp() + self::CODIGO_MIN * 60]];
        $this->datos->registrar('portal_codigo_enviado', 'portal:' . $u['id'], $ipH, self::f($ahora));
        return ['codigo' => 303, 'html' => '', 'redirigir' => './', 'regenerar' => true];
    }

    private function formCodigo(array &$s, ?string $error): array
    {
        $cuerpo = '<p class="lead">Te enviamos un código de 6 dígitos a tu correo. Escríbelo aquí; vence en 10 minutos.</p>'
            . ($error ? '<p class="alerta" role="alert">' . self::e($error) . '</p>' : '')
            . '<form method="post" class="tarjeta-form">' . $this->csrf($s) . '<input type="hidden" name="accion" value="codigo">'
            . '<label for="codigo">Código</label><input id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required>'
            . '<button type="submit">Entrar</button></form>'
            . '<form method="post" class="en-linea">' . $this->csrf($s) . '<input type="hidden" name="accion" value="codigo"><input type="hidden" name="cancelar" value="1">'
            . '<button type="submit" class="secundario">Volver a empezar</button></form>';
        return $this->pagina($error ? 401 : 200, 'Revisa tu correo', $cuerpo, null, $s);
    }

    private function verificarCodigo(array $post, array &$s, string $ipH, DateTimeImmutable $ahora): array
    {
        $pre = $s['pre'] ?? null;
        if (isset($post['cancelar']) || !is_array($pre) || $ahora->getTimestamp() > (int) $pre['hasta']) {
            $s = ['csrf' => bin2hex(random_bytes(32))];
            return isset($post['cancelar']) ? $this->login($s, null) : $this->login($s, 'El código venció. Vuelve a escribir tu correo y tu contraseña.');
        }
        $id = (int) $pre['id'];
        $u = $this->datos->porId($id);
        $codigo = preg_replace('/\D/', '', (string) ($post['codigo'] ?? ''));
        $valido = $u !== null && $u['codigo_hmac'] && $u['codigo_expira'] && self::f($ahora) <= (string) $u['codigo_expira']
            && (int) $u['codigo_intentos'] < self::CODIGO_INTENTOS && hash_equals((string) $u['codigo_hmac'], $this->huellaCodigo($id, (string) $codigo));
        if (!$valido) {
            if ($u !== null) {
                $this->datos->codigoFallido($id);
            }
            $this->datos->registrar('portal_codigo_fallido', 'portal:' . $id, $ipH, self::f($ahora));
            if ($u === null || (int) $u['codigo_intentos'] + 1 >= self::CODIGO_INTENTOS) {
                $s = ['csrf' => bin2hex(random_bytes(32))];
                return $this->login($s, 'Demasiados códigos equivocados. Vuelve a escribir tu correo y tu contraseña para recibir uno nuevo.');
            }
            return $this->formCodigo($s, 'El código no coincide. Revisa el último correo que te enviamos.');
        }
        $this->datos->ingresoCorrecto($id, self::f($ahora));
        $this->datos->registrar('portal_ingreso', 'portal:' . $id, $ipH, self::f($ahora));
        $s = ['uid' => $id, 'inicio' => $ahora->getTimestamp(), 'ultimo' => $ahora->getTimestamp(), 'csrf' => bin2hex(random_bytes(32))];
        return ['codigo' => 303, 'html' => '', 'redirigir' => './', 'regenerar' => true];
    }

    private function enSesion(array &$s, DateTimeImmutable $ahora): ?int
    {
        if (!isset($s['uid'], $s['inicio'], $s['ultimo'])) {
            return null;
        }
        $t = $ahora->getTimestamp();
        if ($t - (int) $s['ultimo'] > self::INACTIVIDAD_S || $t - (int) $s['inicio'] > self::SESION_MAX_S) {
            $s = ['csrf' => bin2hex(random_bytes(32))];
            return null;
        }
        $s['ultimo'] = $t;
        return (int) $s['uid'];
    }

    private function bloqueado(string $ipH, string $cuentaH, DateTimeImmutable $ahora): bool
    {
        $desde = self::f($ahora->modify('-15 minutes'));
        return $this->datos->fallidos('ip', $ipH, $desde) >= self::MAX_FALLIDOS_IP || $this->datos->fallidos('cuenta', $cuentaH, $desde) >= self::MAX_FALLIDOS_CUENTA;
    }

    private function huellaCodigo(int $id, string $codigo): string
    {
        return hash_hmac('sha256', 'portal-codigo|' . $id . '|' . $codigo, (string) $this->cfg['secreto_ip']);
    }

    // ---------- Crear o cambiar la contraseña ----------

    private function crearClave(array $get, array $post, array &$s, string $ipH, string $metodo, DateTimeImmutable $ahora): array
    {
        $t = (string) ($get['t'] ?? '');
        $u = $t !== '' ? $this->datos->porInvitacion(hash('sha256', $t), self::f($ahora)) : null;
        if ($u === null) {
            return $this->pagina(404, 'Enlace no válido', '<p>Este enlace ya se usó o venció. Pide uno nuevo en <a href="?accion=olvide">Olvidé mi contraseña</a> o a tu abogado.</p>', null, $s);
        }
        $error = null;
        if ($metodo === 'POST') {
            $c1 = (string) ($post['clave'] ?? '');
            if (mb_strlen($c1) < self::MIN_CLAVE) {
                $error = 'La contraseña debe tener al menos ' . self::MIN_CLAVE . ' caracteres.';
            } elseif ($c1 !== (string) ($post['clave2'] ?? '')) {
                $error = 'Las dos contraseñas no coinciden.';
            } else {
                $this->datos->fijarClave((int) $u['id'], password_hash($c1, PASSWORD_DEFAULT));
                $this->datos->registrar('portal_clave', 'portal:' . $u['id'], $ipH, self::f($ahora));
                $s = ['csrf' => bin2hex(random_bytes(32))];
                return ['codigo' => 303, 'html' => '', 'redirigir' => './?listo=1', 'regenerar' => true];
            }
        }
        $cuerpo = '<p class="lead">Vas a crear la contraseña de <strong>' . self::e((string) $u['correo']) . '</strong> para el portal de ' . self::e((string) $u['cliente']) . '.</p>'
            . ($error ? '<p class="alerta" role="alert">' . self::e($error) . '</p>' : '')
            . '<form method="post" class="tarjeta-form">' . $this->csrf($s)
            . '<label for="clave">Contraseña (mínimo ' . self::MIN_CLAVE . ' caracteres)</label><input id="clave" name="clave" type="password" autocomplete="new-password" minlength="' . self::MIN_CLAVE . '" required>'
            . '<label for="clave2">Repítela</label><input id="clave2" name="clave2" type="password" autocomplete="new-password" minlength="' . self::MIN_CLAVE . '" required>'
            . '<button type="submit">Guardar contraseña</button></form>'
            . '<p class="sub">Consejo: usa una frase fácil de recordar para ti, por ejemplo tres o cuatro palabras.</p>';
        return $this->pagina(200, 'Hola ' . explode(' ', (string) $u['nombre'])[0] . ', crea tu contraseña', $cuerpo, null, $s);
    }

    private function olvide(array $post, array &$s, string $ipH, string $metodo, DateTimeImmutable $ahora): array
    {
        if ($metodo === 'POST') {
            $correo = mb_strtolower(trim((string) ($post['correo'] ?? '')));
            $cuentaH = 'cuenta:' . substr(hash('sha256', 'portal|' . $correo), 0, 24);
            if (!$this->bloqueado($ipH, $cuentaH, $ahora)) {
                // Cuenta como intento para que no se use para mandar correos sin límite.
                $this->datos->registrar('portal_fallido', $cuentaH, $ipH, self::f($ahora));
                $u = $this->datos->porCorreo($correo);
                if ($u !== null && $this->correo !== null) {
                    $token = bin2hex(random_bytes(32));
                    $expira = $ahora->modify('+2 hours');
                    $this->datos->ponerInvitacion((int) $u['id'], hash('sha256', $token), self::f($expira));
                    $this->correo->portalEnlace((string) $u['correo'], (string) $u['nombre'], (string) $u['cliente'], $this->url() . '?accion=clave&t=' . $token,
                        self::local(self::f($expira), 'd/m/Y \a \l\a\s g:i a'), true);
                    $this->datos->registrar('portal_recuperar', 'portal:' . $u['id'], $ipH, self::f($ahora));
                }
            }
            // Misma respuesta exista o no la cuenta.
            return $this->pagina(200, 'Revisa tu correo', '<p class="ok" role="status">Si ese correo tiene acceso al portal, te enviamos un enlace para crear una contraseña nueva. Vence en 2 horas.</p><p><a href="./">Volver al ingreso</a></p>', null, $s);
        }
        $cuerpo = '<p class="lead">Escribe el correo con el que entras al portal y te enviaremos un enlace para crear una contraseña nueva.</p>'
            . '<form method="post" class="tarjeta-form">' . $this->csrf($s)
            . '<label for="correo">Correo</label><input id="correo" name="correo" type="email" autocomplete="username" required>'
            . '<button type="submit">Enviar enlace</button></form><p class="enlaces"><a href="./">Volver al ingreso</a></p>';
        return $this->pagina(200, 'Olvidé mi contraseña', $cuerpo, null, $s);
    }

    // ---------- Vistas del cliente ----------

    private function inicio(array $u, array &$s): array
    {
        $casos = $this->datos->casos((int) $u['cliente_id']);
        $tarjetas = '';
        foreach ($casos as $k) {
            $tarjetas .= '<a class="tarjeta-caso" href="?vista=caso&amp;id=' . (int) $k['id'] . '"><span class="estado k-' . self::e($k['estado']) . '">' . self::e(CentroDatos::ESTADOS_CASO[$k['estado']] ?? $k['estado']) . '</span>'
                . '<strong>' . self::e($k['titulo']) . '</strong><span class="sub">' . self::e($k['area']) . ($k['responsable'] ? ' · Abogado/a: ' . self::e($k['responsable']) : '') . '</span>'
                . '<span class="sub">' . ($k['ultima_novedad'] ? 'Última novedad: ' . self::fecha((string) $k['ultima_novedad']) : 'Sin novedades publicadas todavía')
                . ((int) $k['proximos'] ? ' · ' . (int) $k['proximos'] . ' próximo' . ((int) $k['proximos'] === 1 ? ' paso' : 's pasos') : '') . '</span></a>';
        }
        $cuerpo = '<p class="lead">Hola ' . self::e(explode(' ', (string) $u['nombre'])[0]) . '. Estos son los casos de <strong>' . self::e((string) $u['cliente']) . '</strong> con Tegia Legal.</p>'
            . ($tarjetas === '' ? '<p class="vacio">Todavía no hay casos publicados en tu portal.</p>' : '<div class="casos">' . $tarjetas . '</div>')
            . ((int) $u['portal_cobros'] ? '<p class="enlaces"><a href="?vista=cobros">Ver mis cuentas de cobro →</a></p>' : '')
            . $this->contacto();
        return $this->pagina(200, 'Mis casos', $cuerpo, $u, $s);
    }

    private function caso(int $id, array $u, array &$s, string $ipH, DateTimeImmutable $ahora): array
    {
        $k = $this->datos->caso($id, (int) $u['cliente_id']);
        if ($k === null) {
            return $this->pagina(404, 'No encontrado', '<p>Ese caso no existe en tu portal. <a href="./">Volver a mis casos</a></p>', $u, $s);
        }
        $this->datos->registrar('portal_ver_caso', 'portal:' . $u['id'] . ':caso:' . $id, $ipH, self::f($ahora));
        $proximos = '';
        $hechos = '';
        foreach ($this->datos->pendientes($id) as $p) {
            if ($p['estado'] === 'hecho') {
                $hechos .= '<li class="hecho"><span class="marca-ok" aria-hidden="true">✓</span> ' . self::e($p['titulo']) . '</li>';
            } else {
                $proximos .= '<li><span class="fecha">' . ($p['vence_en'] ? self::fecha((string) $p['vence_en']) : 'Por definir') . '</span> ' . self::e($p['titulo']) . '</li>';
            }
        }
        $linea = '';
        foreach ($this->datos->actuaciones($id) as $a) {
            try {
                $txt = $this->cifrado->descifrar((string) $a['descripcion_cifrada']);
            } catch (\Throwable) {
                continue;
            }
            $linea .= '<li><span class="fecha">' . self::fecha((string) $a['fecha']) . '</span><div class="texto">' . nl2br(self::e($txt)) . '</div></li>';
        }
        $cuerpo = '<p><a href="./" class="volver">← Mis casos</a></p>'
            . '<div class="resumen-caso"><span class="estado k-' . self::e($k['estado']) . '">' . self::e(CentroDatos::ESTADOS_CASO[$k['estado']] ?? $k['estado']) . '</span><dl>'
            . '<dt>Área</dt><dd>' . self::e($k['area']) . '</dd>'
            . ($k['radicado'] ? '<dt>Radicado</dt><dd>' . self::e($k['radicado']) . '</dd>' : '')
            . ($k['responsable'] ? '<dt>Tu abogado/a</dt><dd>' . self::e($k['responsable']) . '</dd>' : '')
            . '<dt>Inicio</dt><dd>' . self::fecha((string) $k['abierto_en']) . '</dd>'
            . ($k['cerrado_en'] ? '<dt>Cierre</dt><dd>' . self::fecha((string) $k['cerrado_en']) . '</dd>' : '') . '</dl></div>'
            . '<h2>Próximos pasos</h2>' . ($proximos === '' ? '<p class="vacio">No hay próximos pasos publicados.</p>' : '<ul class="pasos-lista">' . $proximos . '</ul>')
            . ($hechos !== '' ? '<ul class="pasos-lista">' . $hechos . '</ul>' : '')
            . '<h2>Lo que hemos hecho</h2>' . ($linea === '' ? '<p class="vacio">Todavía no hay novedades publicadas.</p>' : '<ul class="linea-tiempo">' . $linea . '</ul>')
            . $this->contacto();
        return $this->pagina(200, (string) $k['titulo'], $cuerpo, $u, $s);
    }

    private function cobros(array $u, array &$s, DateTimeImmutable $ahora): array
    {
        $hoy = $ahora->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d');
        $filas = '';
        foreach ($this->datos->cobros((int) $u['cliente_id']) as $c) {
            $saldo = $c['estado'] === 'pendiente' ? max(0, (int) $c['valor'] - (int) $c['pagado']) : 0;
            $estado = $c['estado'] === 'pagado' ? 'Pagada' : ($c['vence_en'] && (string) $c['vence_en'] < $hoy ? 'Vencida' : 'Por pagar');
            $filas .= '<tr><td>' . self::e($c['numero']) . '<span class="sub">' . self::e($c['concepto']) . ($c['caso'] ? ' · ' . self::e((string) $c['caso']) : '') . '</span></td>'
                . '<td class="fecha">' . self::fecha((string) $c['emitido_en']) . '</td><td class="num">' . Centro::pesos((int) $c['valor']) . '</td>'
                . '<td class="num">' . Centro::pesos($saldo) . '</td><td>' . $estado . ($c['vence_en'] && $c['estado'] === 'pendiente' ? '<span class="sub">Vence ' . self::fecha((string) $c['vence_en']) . '</span>' : '') . '</td></tr>';
        }
        $cuerpo = '<p><a href="./" class="volver">← Mis casos</a></p>'
            . ($filas === '' ? '<p class="vacio">No tienes cuentas de cobro.</p>' : '<div class="tabla"><table><thead><tr><th scope="col">Cuenta</th><th scope="col">Fecha</th><th scope="col">Valor</th><th scope="col">Saldo</th><th scope="col">Estado</th></tr></thead><tbody>' . $filas . '</tbody></table></div>')
            . $this->contacto();
        return $this->pagina(200, 'Mis cuentas de cobro', $cuerpo, $u, $s);
    }

    private function contacto(): string
    {
        $correo = (string) ($this->cfg['remitente'] ?? 'info@tegialegal.com');
        $wa = (string) ($this->cfg['whatsapp'] ?? 'https://wa.me/573046830354');
        return '<div class="contacto"><strong>¿Tienes preguntas?</strong> Escríbenos a <a href="mailto:' . self::e($correo) . '">' . self::e($correo) . '</a> o por <a href="' . self::e($wa) . '" rel="noopener" target="_blank">WhatsApp</a>.</div>';
    }

    // ---------- Utilidades ----------

    private function pagina(int $codigo, string $titulo, string $cuerpo, ?array $u, array &$s): array
    {
        $barra = $u === null ? '' : '<span class="quien">' . self::e((string) $u['cliente']) . '</span><nav class="menu" aria-label="Portal"><a href="./">Mis casos</a>'
            . ((int) $u['portal_cobros'] ? '<a href="?vista=cobros">Cuentas de cobro</a>' : '')
            . '<form method="post" class="salir">' . $this->csrf($s) . '<input type="hidden" name="accion" value="salir"><button type="submit">Salir</button></form></nav>';
        $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . self::e($titulo) . ' · Portal de clientes · Tegia Legal</title>'
            . '<link rel="stylesheet" href="portal.css?v=20261209"></head><body>'
            . '<header class="barra"><span class="marca">TEGIA LEGAL <small>Portal de clientes</small></span>' . $barra . '</header>'
            . '<main><h1>' . self::e($titulo) . '</h1>' . $cuerpo . '</main>'
            . '<footer class="pie">Información confidencial, protegida por el secreto profesional y la Ley 1581 de 2012. La sesión se cierra tras 30 minutos sin uso. '
            . '<a href="' . self::e((string) ($this->cfg['url_politica'] ?? 'https://www.tegialegal.com/politica-de-tratamiento-de-datos/')) . '">Política de tratamiento de datos</a></footer></body></html>';
        return ['codigo' => $codigo, 'html' => $html, 'redirigir' => null, 'regenerar' => false];
    }

    private function url(): string
    {
        return rtrim((string) ($this->cfg['url_portal'] ?? 'https://www.tegialegal.com/portal/'), '/') . '/';
    }

    private function csrf(array $s): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e((string) $s['csrf']) . '">';
    }

    private static function fecha(string $ymd): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
        return $d ? $d->format('d/m/Y') : '';
    }

    private static function local(string $utc, string $formato): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format($formato);
    }

    private static function f(DateTimeImmutable $d): string
    {
        return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
