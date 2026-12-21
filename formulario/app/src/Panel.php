<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Panel privado de Tegia Legal (/panel/).
 * Seguridad: configuración por enlace de un solo uso; contraseña (mín. 12) + código TOTP sin reutilización;
 * límite de intentos por IP y por cuenta; sesión con caducidad por inactividad y absoluta; CSRF en todo POST;
 * bitácora de accesos y cambios; relato y nota descifrados solo en pantalla.
 */
final class Panel
{
    public const INACTIVIDAD_S = 1800;       // 30 min
    public const SESION_MAX_S = 8 * 3600;    // 8 h
    private const MAX_FALLIDOS_IP = 5;       // por 15 min
    private const MAX_FALLIDOS_CUENTA = 10;  // por 15 min

    /** @var callable():DateTimeImmutable */
    private $reloj;
    /** Dirección de la vista actual, para volver a ella tras cambiar el tema. */
    private string $volver = './';
    /** Vista que se está mostrando: decide el ítem activo del menú y el texto de ayuda (ⓘ). */
    private string $vista = '';
    private ?Bandeja $bandeja = null;

    /** Qué es cada página, para el ícono ⓘ junto al título. */
    private const AYUDA = [
        'inicio' => 'Tu resumen del día: casos activos, pendientes que vencen y lo que hay que atender del CRM.',
        'clientes' => 'Todos los clientes de la firma. Entra a uno para ver sus casos, pendientes, cobros y el acceso al portal.',
        'cliente' => 'La ficha del cliente: datos, casos, cuentas de cobro y acceso al portal de clientes.',
        'caso' => 'Un caso: actuaciones (las marcadas como visibles las ve el cliente en el portal), pendientes y honorarios.',
        'pendientes' => 'Las tareas con fecha de los casos. En rojo las vencidas. Márcalas como hechas cuando termines.',
        'cobros' => 'Cuentas de cobro emitidas, pagos registrados y lo que está por cobrar.',
        'crm' => 'El CRM en 5 pasos: carga la base, aprueba el flujo, inscribe empresas, aprueba el envío y atiende a quien responde. El embudo muestra en qué etapa está cada empresa.',
        'prospectos' => 'Todas las empresas del CRM. Filtra por etapa o por base. Entra a una para registrar su respuesta, cambiar su etapa o inscribirla en un flujo.',
        'prospecto' => 'La ficha de la empresa: datos, etapa, flujos en los que está y todo lo que se ha cruzado con su correo. Si respondió, regístralo aquí: el flujo se detiene solo.',
        'flujos' => 'Cada flujo tiene un ID único (FL-002…) y es la serie de correos #1, #2… que recibe una empresa, con los días de espera entre uno y otro. Se detiene solo cuando la empresa responde.',
        'flujo' => 'Todo el flujo en una página: 1. la base a la que le escribes, 2. cada correo (#1, #2…) con su texto, sus fechas y su botón de aprobar, 3. el calendario de cada grupo y 4. el formulario para programar el email #1. Si editas un correo, solo ese vuelve a esperar aprobación.',
        'tandas' => 'La agenda de todo lo que sale, en orden de fecha: qué flujo (FL-002), qué correo (#1, #2…), qué grupo y cuántas empresas. Las fechas con ≈ son previstas.',
        'tanda' => 'Un grupo: las empresas que reciben el email #1 el mismo día, con el saludo de cada correo. Se aprueba desde el email #1 en la página del flujo.',
        'calendario' => 'Qué sale cada día: correos del CRM, de la secuencia del sitio y seguimientos. Domingos y festivos no se envía nada (Ley 2300).',
        'bases' => 'Las bases importadas y los suscriptores del sitio. Busca un correo para ver todo lo que ha recibido por cualquier vía.',
        'historial' => 'Todo lo que se ha cruzado con un correo: CRM, formularios del sitio, secuencia y bajas.',
        'importar' => 'Sube el CSV de la Cámara de Comercio. No envía nada: solo agrega empresas al CRM.',
        'aprobaciones' => 'Todo lo que preparan los agentes de IA (correos, publicaciones, respuestas e informes) llega aquí. Nada se envía ni se publica sin tu aprobación. También puedes pedirle algo a la IA.',
        'aprobacion' => 'Un borrador de un agente: revísalo, ajusta el texto y apruébalo, pide cambios (el agente lo rehace) o descártalo.',
        'analiticas' => 'Cifras de la prospección y de los formularios y secuencias del sitio. No medimos aperturas ni clics: la señal que cuenta es la respuesta.',
        'consultas' => 'Lo que llega por el formulario de diagnóstico del sitio. Entra a una para leer el relato y cambiar su estado.',
        'ver' => 'Una consulta del sitio: relato (cifrado), autorizaciones con su evidencia y correos que ha recibido.',
        'sitio' => 'Lo automático del sitio web: los correos que salen cuando alguien envía el formulario y la secuencia para quien marca la casilla de recibir contenidos. Aquí ves en qué va cada suscriptor.',
        'plantillas' => 'Todos los correos que salen solos, separados por uso: prospección (los de cada flujo), formularios y secuencias del sitio, y avisos de servicio.',
        'plantilla' => 'Una plantilla con datos de ejemplo: asunto, cuándo sale y el texto. «Ver cómo llega» la abre con el diseño completo.',
        'equipo' => 'Las personas con acceso al panel y sus permisos. Solo la administradora invita y cambia permisos; el permiso «Aprobar» no da acceso a esta página.',
        'mi_acceso' => 'Para vincular otro celular a tu cuenta (si cambias de celular o la cuenta pasa a otra persona) y, si quieres, cambiar la contraseña.',
        'actividad' => 'Bitácora de seguridad: quién entró y qué cambió. Las direcciones IP se guardan cifradas.',
    ];

    /** Íconos del menú (trazos de 24×24, sin estilos en línea). */
    private const ICONOS = [
        'inicio' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/><path d="M10 21v-6h4v6"/>',
        'clientes' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M3 13h18"/>',
        'pendientes' => '<rect x="3" y="3" width="18" height="18" rx="3"/><path d="m8 12 3 3 5-6"/>',
        'cobros' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
        'crm' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
        'aprobaciones' => '<path d="M4 13h4l2 3h4l2-3h4"/><path d="M5 5h14l1 8v6H4v-6z"/><path d="m9 8 2 2 4-4"/>',
        'analiticas' => '<path d="M4 20h16"/><path d="M7 16v-5M12 16V6M17 16v-8"/>',
        'consultas' => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5 5h14l2 8v6H3v-6z"/>',
        'suscriptores' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'equipo' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.4-5.5 6.5-5.5s5.7 2 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.8c1.8.8 3 2.6 3.5 5.2"/>',
        'actividad' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'salir' => '<path d="M15 4h4v16h-4"/><path d="M10 8l-4 4 4 4"/><path d="M6 12h10"/>',
        'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/>',
        'barra' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/>',
        'luna' => '<path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/>',
        'sol' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
        'llave' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l8-8"/><path d="M16 7l2 2"/><path d="M14 9l2 2"/>',
    ];

    public function __construct(private PanelDatos $datos, private Cifrado $cifrado, private array $cfg, ?callable $reloj = null,
        private ?CentroDatos $centroDatos = null, private ?Correo $correo = null,
        private ?ProspeccionDatos $prospeccionDatos = null, private ?ProspeccionEnvio $prospeccionEnvio = null, private mixed $alSuscribir = null)
    {
        $this->reloj = $reloj ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * @param array<string,mixed> $get @param array<string,mixed> $post @param array<string,mixed> $s sesión (por referencia)
     * @param array<string,array{contenido?:string}> $archivos archivos subidos, ya leídos
     * @return array{codigo:int,html:string,redirigir:?string,regenerar:bool}
     */
    public function atender(array $get, array $post, array &$s, string $ip, string $metodo, array $archivos = []): array
    {
        $ahora = ($this->reloj)();
        $ipH = hash_hmac('sha256', $ip, (string) $this->cfg['secreto_ip']);
        $s['csrf'] ??= bin2hex(random_bytes(32));
        $accion = (string) ($get['accion'] ?? '');

        if ($metodo === 'POST' && !hash_equals((string) $s['csrf'], (string) ($post['csrf'] ?? ''))) {
            return $this->pagina(400, 'Solicitud no válida', '<p>La sesión cambió. Vuelve a cargar la página e inténtalo de nuevo.</p>', null, $s);
        }

        // 1. Configuración inicial (solo mientras no exista ningún usuario)
        if ($accion === 'configurar') {
            return $this->configurar($get, $post, $s, $ipH, $metodo, $ahora);
        }
        if ($accion === 'invitacion') {
            return $this->invitacion($get, $post, $s, $ipH, $metodo, $ahora);
        }
        if (!$this->datos->hayUsuarios()) {
            return $this->pagina(200, 'Panel sin configurar', '<p>Usa el enlace de configuración que llegó a tu correo.</p>', null, $s);
        }

        // 2. Sesión vigente
        $uid = $this->usuarioEnSesion($s, $ahora);
        if ($uid === null) {
            if ($metodo === 'POST' && ($post['accion'] ?? '') === 'entrar') {
                return $this->entrar($post, $s, $ipH, $ahora);
            }
            return $this->login($s, null, isset($get['listo']), isset($get['acceso']));
        }
        $usuario = $this->datos->usuario($uid);
        if ($usuario === null || !(int) ($usuario['activo'] ?? 1) || !hash_equals($this->datos->huellaAcceso($uid), (string) ($s['huella'] ?? ''))) {
            $s = ['csrf' => bin2hex(random_bytes(32))];
            return $this->login($s, null);
        }
        $centro = $this->centroDatos === null ? null : new Centro($this->centroDatos, $this->cifrado, $this->cfg, $this->correo, $ahora,
            fn(string $a, ?string $o) => $this->datos->registrar($uid, $a, $o, $ipH, self::f($ahora)));
        $prosp = $this->centroDatos === null || $this->prospeccionDatos === null || $this->prospeccionEnvio === null ? null
            : new Prospeccion($this->prospeccionDatos, $this->prospeccionEnvio, new Flujos($this->prospeccionDatos, $this->cifrado, static fn(): DateTimeImmutable => $ahora),
                $this->centroDatos, $this->cifrado, $this->cfg, $ahora,
                fn(string $a, ?string $o) => $this->datos->registrar($uid, $a, $o, $ipH, self::f($ahora)), is_callable($this->alSuscribir) ? $this->alSuscribir : null);
        $bandeja = $this->prospeccionDatos === null ? null : new Bandeja(new BandejaDatos($this->prospeccionDatos->bd()), $this->prospeccionDatos, $this->cfg, $ahora,
            fn(string $a, ?string $o) => $this->datos->registrar($uid, $a, $o, $ipH, self::f($ahora)), (string) $s['csrf']);
        $this->bandeja = $bandeja;
        $verConsultas = Permisos::tiene($usuario, 'consultas');
        $sinAcceso = fn(): array => $this->pagina(403, 'Sin acceso', '<p>No tienes permiso para ver esto. Si lo necesitas, pídeselo a la administradora.</p>', $usuario, $s);

        // 3. Acciones con sesión
        if ($metodo === 'POST') {
            $acc = (string) ($post['accion'] ?? '');
            if ($acc === 'salir') {
                return $this->salir($s, $uid, $ipH, $ahora);
            }
            if ($acc === 'barra') {
                $s['barra_oculta'] = ($post['barra'] ?? '') === 'ocultar';
                $v = (string) ($post['volver'] ?? '');
                return ['codigo' => 303, 'html' => '', 'redirigir' => preg_match('/^\?[A-Za-z0-9_=&%.+\-]{0,300}$/', $v) === 1 && !str_contains($v, 'accion=') ? $v : './', 'regenerar' => false];
            }
            if ($acc === 'tema') {
                $tema = (string) ($post['tema'] ?? '');
                if (in_array($tema, ['claro', 'oscuro'], true)) {
                    $this->datos->guardarTema($uid, $tema);
                }
                $v = (string) ($post['volver'] ?? '');
                return ['codigo' => 303, 'html' => '', 'redirigir' => preg_match('/^\?[A-Za-z0-9_=&%.+\-]{0,300}$/', $v) === 1 && !str_contains($v, 'accion=') ? $v : './', 'regenerar' => false];
            }
            if ($acc === 'mi_acceso') {
                return $this->guardarMiAcceso($post, $s, $usuario, $ipH, $ahora);
            }
            if ($acc === 'guardar' || $acc === 'cliente_desde_consulta') {
                if (!$verConsultas) {
                    return $sinAcceso();
                }
                return $acc === 'guardar' ? $this->guardar($post, $s, $uid, $ipH, $ahora) : $this->clienteDesdeConsulta($post, $s, $usuario, $centro, $ahora);
            }
            $r = $bandeja?->accion($acc, $post, $usuario) ?? $prosp?->accion($acc, $post, $usuario, (string) $s['csrf'], $archivos) ?? $centro?->accion($acc, $post, $usuario, (string) $s['csrf']);
            if ($r === null) {
                return $this->pagina(400, 'Acción no válida', '<p>Acción no reconocida.</p>', $usuario, $s);
            }
            return isset($r['redirigir']) ? ['codigo' => 303, 'html' => '', 'redirigir' => $r['redirigir'], 'regenerar' => false]
                : $this->pagina($r['codigo'], $r['titulo'], $r['cuerpo'], $usuario, $s);
        }
        $this->volver = $get ? '?' . http_build_query(array_intersect_key($get, array_flip(['vista', 'id', 'ver', 'de', 'estado', 'q', 'p', 'hechos', 'seguimiento', 'lote', 'mes', 'inactivos', 'flujo', 't', 'canal']))) : './';
        $vista = (string) ($get['vista'] ?? ($centro ? 'inicio' : 'consultas'));
        $this->vista = isset($get['ver']) ? 'ver' : ($vista === 'prospeccion' ? 'crm' : $vista);
        if (isset($get['ver']) && ctype_digit((string) $get['ver'])) {
            return $verConsultas ? $this->verConsulta((int) $get['ver'], $s, $usuario, $ipH, $ahora, (string) ($get['ok'] ?? ''), $centro !== null) : $sinAcceso();
        }
        if ($vista === 'suscriptores') {
            $vista = $this->vista = 'sitio';   // enlaces viejos
        }
        if (in_array($vista, ['consultas', 'sitio'], true) && !$verConsultas) {
            return $sinAcceso();
        }
        if ($vista === 'mi_acceso') {
            return $this->miAcceso($s, $usuario, null);
        }
        if ($vista === 'actividad') {
            return Permisos::puedeAprobar($usuario) ? $this->actividad($s, $usuario) : $sinAcceso();
        }
        if ($vista === 'consultas') {
            return $this->consultas($get, $s, $usuario);
        }
        if ($vista === 'sitio') {
            return $this->sitio($s, $usuario);
        }
        if ($vista === 'plantillas' || $vista === 'plantilla') {
            if (!$this->veCrm($usuario)) {
                return $sinAcceso();
            }
            return $vista === 'plantillas' ? $this->plantillas($s, $usuario) : $this->plantilla((string) ($get['id'] ?? ''), isset($get['html']), $s, $usuario);
        }
        if ($vista === 'analiticas' && $this->prospeccionDatos !== null) {
            $r = (new Analiticas(new AnaliticasDatos($this->prospeccionDatos->bd()), $ahora))->vista($get, $usuario);
            return $this->pagina($r['codigo'], $r['titulo'], $r['cuerpo'], $usuario, $s);
        }
        $r = $bandeja?->vista($vista, $get, $usuario) ?? $prosp?->vista($vista, $get, $usuario, (string) $s['csrf']) ?? $centro?->vista($vista, $get, $usuario, (string) $s['csrf']);
        if ($r === null) {
            return $this->pagina(404, 'No encontrado', '<p>Esa página no existe. <a href="./">Ir al inicio</a></p>', $usuario, $s);
        }
        if ($vista === 'inicio' && $bandeja !== null) {
            $r['cuerpo'] .= $bandeja->bloqueInicio($usuario);
        }
        if ($vista === 'inicio' && $prosp !== null) {
            $r['cuerpo'] .= $prosp->bloqueInicio($usuario);
        }
        return $this->pagina($r['codigo'], $r['titulo'], $r['cuerpo'], $usuario, $s);
    }

    // ---------- Configuración inicial ----------

    private function configurar(array $get, array $post, array &$s, string $ipH, string $metodo, DateTimeImmutable $ahora): array
    {
        $hash = (string) ($this->cfg['panel_config_token_sha256'] ?? '');
        $expira = (string) ($this->cfg['panel_config_expira'] ?? '');
        $token = (string) ($get['t'] ?? '');
        $valido = $hash !== '' && $token !== '' && hash_equals($hash, hash('sha256', $token))
            && $expira !== '' && $ahora < new DateTimeImmutable($expira, new DateTimeZone('UTC'));
        if ($this->datos->hayUsuarios() || !$valido) {
            return $this->pagina(404, 'Enlace no válido', '<p>Este enlace de configuración ya se usó o venció. Pide uno nuevo.</p>', null, $s);
        }
        $correo = (string) $this->cfg['panel_correo'];
        $s['config_secreto'] ??= Totp::nuevoSecreto();
        $error = null;
        if ($metodo === 'POST') {
            $c1 = (string) ($post['clave'] ?? '');
            $c2 = (string) ($post['clave2'] ?? '');
            if (mb_strlen($c1) < 12) {
                $error = 'La contraseña debe tener al menos 12 caracteres.';
            } elseif ($c1 !== $c2) {
                $error = 'Las dos contraseñas no coinciden.';
            } elseif (($paso = Totp::verificar($s['config_secreto'], (string) ($post['codigo'] ?? ''), $ahora->getTimestamp(), null)) === null) {
                $error = 'El código no coincide. Revisa que la hora de tu celular esté en automático y usa el código que aparece ahora.';
            } else {
                $id = $this->datos->crearUsuario($correo, (string) $this->cfg['panel_nombre'], password_hash($c1, PASSWORD_DEFAULT),
                    $this->cifrado->cifrar($s['config_secreto']), self::f($ahora));
                $this->datos->ingresoCorrecto($id, $paso, self::f($ahora));
                $this->datos->registrar($id, 'configuracion', null, $ipH, self::f($ahora));
                unset($s['config_secreto']);
                return ['codigo' => 303, 'html' => '', 'redirigir' => './?listo=1', 'regenerar' => true];
            }
        }
        return $this->pagina(200, 'Configura tu acceso', $this->formAcceso($s, $correo, $s['config_secreto'], $error), null, $s);
    }

    /** Equipo invitado por la administradora: crea su contraseña y su app de verificación con el enlace de 48 h. */
    private function invitacion(array $get, array $post, array &$s, string $ipH, string $metodo, DateTimeImmutable $ahora): array
    {
        $token = (string) ($get['t'] ?? '');
        $m = $this->centroDatos !== null && $token !== '' ? $this->centroDatos->usuarioPorInvitacion(hash('sha256', $token), self::f($ahora)) : null;
        if ($m === null) {
            return $this->pagina(404, 'Enlace no válido', '<p>Este enlace ya se usó o venció. Pide uno nuevo a la administradora.</p>', null, $s);
        }
        if (($s['inv']['id'] ?? null) !== (int) $m['id']) {
            $s['inv'] = ['id' => (int) $m['id'], 'sec' => Totp::nuevoSecreto()];
        }
        $sec = (string) $s['inv']['sec'];
        $error = null;
        if ($metodo === 'POST') {
            $error = $this->validarAcceso($post, $sec, $ahora, $paso);
            if ($error === null) {
                $this->centroDatos->completarInvitacion((int) $m['id'], password_hash((string) $post['clave'], PASSWORD_DEFAULT), $this->cifrado->cifrar($sec));
                $this->datos->ingresoCorrecto((int) $m['id'], (int) $paso, self::f($ahora));
                $this->datos->registrar((int) $m['id'], 'configuracion', null, $ipH, self::f($ahora));
                unset($s['inv']);
                return ['codigo' => 303, 'html' => '', 'redirigir' => './?listo=1', 'regenerar' => true];
            }
        }
        return $this->pagina(200, 'Hola ' . explode(' ', (string) $m['nombre'])[0] . ', crea tu acceso', $this->formAcceso($s, (string) $m['correo'], $sec, $error), null, $s);
    }

    private function validarAcceso(array $post, string $sec, DateTimeImmutable $ahora, ?int &$paso): ?string
    {
        $c1 = (string) ($post['clave'] ?? '');
        if (mb_strlen($c1) < 12) {
            return 'La contraseña debe tener al menos 12 caracteres.';
        }
        if ($c1 !== (string) ($post['clave2'] ?? '')) {
            return 'Las dos contraseñas no coinciden.';
        }
        $paso = Totp::verificar($sec, (string) ($post['codigo'] ?? ''), $ahora->getTimestamp(), null);
        return $paso === null ? 'El código no coincide. Revisa que la hora de tu celular esté en automático y usa el código que aparece ahora.' : null;
    }

    private function formAcceso(array $s, string $correo, string $sec, ?string $error): string
    {
        $uri = Totp::uri($sec, $correo);
        $grupos = trim(chunk_split($sec, 4, ' '));
        return '<p class="lead">Vas a crear el acceso de <strong>' . self::e($correo) . '</strong>. Este enlace funciona una sola vez.</p>'
            . ($error ? '<p class="alerta" role="alert">' . self::e($error) . '</p>' : '')
            . '<ol class="pasos"><li><strong>Instala una app de verificación</strong> en tu celular (Google Authenticator o Microsoft Authenticator).</li>'
            . '<li><strong>Escanea este código</strong> con la app, o escribe la clave a mano.</li></ol>'
            . '<div class="qr" id="qr" data-uri="' . self::e($uri) . '" role="img" aria-label="Código QR para la app de verificación"></div>'
            . '<p class="clave-manual">Clave: <code>' . self::e($grupos) . '</code></p>'
            . '<form method="post" class="tarjeta-form">' . $this->csrf($s)
            . '<label for="clave">Crea tu contraseña (mínimo 12 caracteres)</label><input id="clave" name="clave" type="password" autocomplete="new-password" minlength="12" required>'
            . '<label for="clave2">Repítela</label><input id="clave2" name="clave2" type="password" autocomplete="new-password" minlength="12" required>'
            . '<label for="codigo">Código de 6 dígitos que muestra la app</label><input id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required>'
            . '<button type="submit">Crear mi acceso</button></form>';
    }

    // ---------- Mi acceso: pasar la app de verificación a otro celular ----------

    private function miAcceso(array &$s, array $usuario, ?string $error): array
    {
        $this->vista = 'mi_acceso';
        $s['nuevo_totp'] ??= Totp::nuevoSecreto();
        $sec = (string) $s['nuevo_totp'];
        $correo = (string) $usuario['correo'];
        $cuerpo = '<p class="lead">Aquí vinculas <strong>otro celular</strong> a la cuenta <strong>' . self::e($correo) . '</strong>. Úsalo si cambias de celular o si esta cuenta pasa a otra persona: '
            . 'esa persona hace los pasos con <strong>su</strong> celular y, si quieres, crea su propia contraseña.</p>'
            . ($error ? '<p class="alerta" role="alert">' . self::e($error) . '</p>' : '')
            . '<div class="tarjeta-form ancho"><ol class="pasos"><li><strong>En el celular nuevo, instala una app de verificación</strong> (Google Authenticator o Microsoft Authenticator).</li>'
            . '<li><strong>Escanea este código</strong> con esa app, o escribe la clave a mano.</li>'
            . '<li><strong>Escribe abajo</strong> la contraseña actual y el código de 6 dígitos que muestra la app <strong>nueva</strong>.</li></ol>'
            . '<div class="qr" id="qr" data-uri="' . self::e(Totp::uri($sec, $correo)) . '" role="img" aria-label="Código QR para la app de verificación"></div>'
            . '<p class="clave-manual">Clave: <code>' . self::e(trim(chunk_split($sec, 4, ' '))) . '</code></p>'
            . '<form method="post">' . $this->csrf($s) . '<input type="hidden" name="accion" value="mi_acceso">'
            . '<input type="email" name="usuario" value="' . self::e($correo) . '" autocomplete="username" hidden readonly>'
            . '<label for="actual">Contraseña actual</label><input id="actual" name="actual" type="password" autocomplete="current-password" required>'
            . '<label for="clave">Contraseña nueva (opcional, mínimo 12 caracteres)</label><input id="clave" name="clave" type="password" autocomplete="new-password" minlength="12">'
            . '<label for="clave2">Repite la contraseña nueva</label><input id="clave2" name="clave2" type="password" autocomplete="new-password" minlength="12">'
            . '<p class="sub">Si la cuenta pasa a otra persona, que escriba aquí su propia contraseña: así solo ella la conoce.</p>'
            . '<label for="codigo">Código de 6 dígitos de la app nueva</label><input id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required>'
            . '<button type="submit">Vincular este celular</button></form>'
            . '<p class="sub">Al guardar, el celular anterior deja de servir, se cierran todas las sesiones abiertas de esta cuenta y llega un aviso a ' . self::e($correo) . '.</p></div>';
        return $this->pagina($error ? 400 : 200, 'Mi acceso', $cuerpo, $usuario, $s);
    }

    private function guardarMiAcceso(array $post, array &$s, array $usuario, string $ipH, DateTimeImmutable $ahora): array
    {
        $uid = (int) $usuario['id'];
        if ($this->datos->fallidosCambio($uid, self::f($ahora->modify('-15 minutes'))) >= 5) {
            $this->datos->registrar($uid, 'salida', 'cambio_acceso_bloqueado', $ipH, self::f($ahora));
            $s = ['csrf' => bin2hex(random_bytes(32))];
            return $this->login($s, 'Demasiados intentos con una contraseña equivocada. Por seguridad se cerró la sesión.');
        }
        $u = $this->datos->usuarioPorCorreo((string) $usuario['correo']);
        if ($u === null || !password_verify((string) ($post['actual'] ?? ''), (string) $u['clave_hash'])) {
            $this->datos->registrar($uid, 'cambio_acceso_fallido', null, $ipH, self::f($ahora));
            return $this->miAcceso($s, $usuario, 'La contraseña actual no coincide.');
        }
        $c1 = (string) ($post['clave'] ?? '');
        if ($c1 !== '' && mb_strlen($c1) < 12) {
            return $this->miAcceso($s, $usuario, 'La contraseña nueva debe tener al menos 12 caracteres.');
        }
        if ($c1 !== (string) ($post['clave2'] ?? '')) {
            return $this->miAcceso($s, $usuario, 'Las dos contraseñas nuevas no coinciden.');
        }
        $sec = (string) ($s['nuevo_totp'] ?? '');
        $paso = $sec === '' ? null : Totp::verificar($sec, (string) ($post['codigo'] ?? ''), $ahora->getTimestamp(), null);
        if ($paso === null) {
            return $this->miAcceso($s, $usuario, 'El código no coincide. Usa el código que muestra ahora la app del celular nuevo y revisa que su hora esté en automático.');
        }
        $this->datos->cambiarAcceso($uid, $this->cifrado->cifrar($sec), $paso, $c1 !== '' ? password_hash($c1, PASSWORD_DEFAULT) : null);
        $this->datos->registrar($uid, $c1 !== '' ? 'cambio_acceso_clave' : 'cambio_acceso', null, $ipH, self::f($ahora));
        try {
            $this->correo?->avisoAcceso((string) $usuario['correo'], (string) $usuario['nombre'],
                $ahora->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y \a \l\a\s g:i a'), $c1 !== '');
        } catch (\Throwable) {
            // el aviso no debe impedir el cambio
        }
        $s = ['csrf' => bin2hex(random_bytes(32))];
        return ['codigo' => 303, 'html' => '', 'redirigir' => './?acceso=1', 'regenerar' => true];
    }

    // ---------- Ingreso y sesión ----------

    private function login(array &$s, ?string $error, bool $listo = false, bool $cambio = false): array
    {
        $cuerpo = ($listo ? '<p class="ok" role="status">Tu acceso quedó creado. Ingresa con tu correo, tu contraseña y el código de la app.</p>' : '')
            . ($cambio ? '<p class="ok" role="status">Tu acceso cambió. Ingresa con el código del celular que acabas de vincular.</p>' : '')
            . ($error ? '<p class="alerta" role="alert">' . self::e($error) . '</p>' : '')
            . '<form method="post" class="tarjeta-form">' . $this->csrf($s) . '<input type="hidden" name="accion" value="entrar">'
            . '<label for="correo">Correo</label><input id="correo" name="correo" type="email" autocomplete="username" required>'
            . '<label for="clave">Contraseña</label><input id="clave" name="clave" type="password" autocomplete="current-password" required>'
            . '<label for="codigo">Código de verificación</label><input id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required>'
            . '<button type="submit">Ingresar</button></form>';
        return $this->pagina($error ? 401 : 200, 'Ingresar al panel', $cuerpo, null, $s);
    }

    private function entrar(array $post, array &$s, string $ipH, DateTimeImmutable $ahora): array
    {
        $correo = mb_strtolower(trim((string) ($post['correo'] ?? '')));
        $cuentaH = 'cuenta:' . substr(hash('sha256', $correo), 0, 24);
        $desde = self::f($ahora->modify('-15 minutes'));
        if ($this->datos->fallidos('ip', $ipH, $desde) >= self::MAX_FALLIDOS_IP || $this->datos->fallidos('cuenta', $cuentaH, $desde) >= self::MAX_FALLIDOS_CUENTA) {
            $this->datos->registrar(null, 'ingreso_bloqueado', $cuentaH, $ipH, self::f($ahora));
            return $this->login($s, 'Demasiados intentos fallidos. Espera 15 minutos e inténtalo de nuevo.');
        }
        $u = $this->datos->usuarioPorCorreo($correo);
        $okClave = $u !== null && (string) $u['clave_hash'] !== '' && (int) ($u['activo'] ?? 1) === 1 && password_verify((string) ($post['clave'] ?? ''), (string) $u['clave_hash']);
        if (!$okClave) {
            password_verify('x', '$2y$10$' . str_repeat('a', 53));  // tiempo parecido aunque el correo no exista
        }
        $paso = null;
        if ($okClave) {
            $secreto = $this->cifrado->descifrar((string) $u['totp_cifrado']);
            $ultimo = $u['ultimo_paso_totp'] !== null ? (int) $u['ultimo_paso_totp'] : null;
            $paso = Totp::verificar($secreto, (string) ($post['codigo'] ?? ''), $ahora->getTimestamp(), $ultimo);
        }
        if ($paso === null) {
            $this->datos->registrar(null, 'ingreso_fallido', $cuentaH, $ipH, self::f($ahora));
            return $this->login($s, 'Los datos no coinciden. Revisa el correo, la contraseña y el código.');
        }
        $nuevoHash = password_needs_rehash((string) $u['clave_hash'], PASSWORD_DEFAULT) ? password_hash((string) $post['clave'], PASSWORD_DEFAULT) : null;
        $this->datos->ingresoCorrecto((int) $u['id'], $paso, self::f($ahora), $nuevoHash);
        $this->datos->registrar((int) $u['id'], 'ingreso', null, $ipH, self::f($ahora));
        $s = ['uid' => (int) $u['id'], 'inicio' => $ahora->getTimestamp(), 'ultimo' => $ahora->getTimestamp(), 'csrf' => bin2hex(random_bytes(32)),
            'huella' => $this->datos->huellaAcceso((int) $u['id'])];
        return ['codigo' => 303, 'html' => '', 'redirigir' => './', 'regenerar' => true];
    }

    private function usuarioEnSesion(array &$s, DateTimeImmutable $ahora): ?int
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

    private function salir(array &$s, int $uid, string $ipH, DateTimeImmutable $ahora): array
    {
        $this->datos->registrar($uid, 'salida', null, $ipH, self::f($ahora));
        $s = [];
        return ['codigo' => 303, 'html' => '', 'redirigir' => './', 'regenerar' => true];
    }

    // ---------- Vistas ----------

    private function consultas(array $get, array &$s, array $usuario): array
    {
        $estado = isset($get['estado']) && isset(PanelDatos::ESTADOS[(string) $get['estado']]) ? (string) $get['estado'] : null;
        $r = $this->datos->resumen();
        $filtros = '<nav class="filtros" aria-label="Filtrar por estado"><a href="?vista=consultas"' . ($estado === null ? ' aria-current="page"' : '') . '>Todas</a>';
        foreach (PanelDatos::ESTADOS as $k => $v) {
            $filtros .= '<a href="?vista=consultas&amp;estado=' . $k . '"' . ($estado === $k ? ' aria-current="page"' : '') . '>' . self::e($v) . '</a>';
        }
        $filtros .= '</nav>';
        $filas = '';
        foreach ($this->datos->consultas($estado) as $q) {
            $filas .= '<tr><td class="fecha">' . self::e(self::local($q['creada_en'])) . '</td>'
                . '<td><a href="?ver=' . (int) $q['id'] . '">' . self::e($q['nombre']) . '</a><span class="sub">' . self::e($q['correo']) . '</span></td>'
                . '<td>' . self::e($q['area']) . '</td>'
                . '<td><span class="estado e-' . self::e($q['estado']) . '">' . self::e(PanelDatos::ESTADOS[$q['estado']] ?? $q['estado']) . '</span></td>'
                . '<td class="iconos">' . ((int) $q['prefiere_whatsapp'] ? '<span title="Prefiere WhatsApp">WhatsApp</span>' : '') . ((int) $q['pidio_correos'] ? '<span title="Pidió correos">Correos</span>' : '') . '</td></tr>';
        }
        $tabla = $filas === '' ? '<p class="vacio">No hay consultas' . ($estado ? ' en este estado' : ' todavía') . '.</p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Fecha</th><th scope="col">Persona</th><th scope="col">Área</th><th scope="col">Estado</th><th scope="col">Preferencias</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        $cifras = '<div class="cifras"><div><b>' . $r['nuevas'] . '</b><span>Nuevas</span></div><div><b>' . $r['total'] . '</b><span>Consultas</span></div>'
            . '<div><b>' . $r['suscritos'] . '</b><span>Suscritos confirmados</span></div><div><b>' . $r['bajas'] . '</b><span>Bajas</span></div></div>';
        return $this->pagina(200, 'Consultas', $cifras . $filtros . $tabla, $usuario, $s);
    }

    private function verConsulta(int $id, array &$s, array $usuario, string $ipH, DateTimeImmutable $ahora, string $ok, bool $conCentro = false): array
    {
        $q = $this->datos->consulta($id);
        if ($q === null) {
            return $this->pagina(404, 'No encontrada', '<p>Esa consulta no existe.</p>', $usuario, $s);
        }
        $this->datos->registrar((int) $usuario['id'], 'ver_consulta', 'consulta:' . $id, $ipH, self::f($ahora));
        $relato = '(No escribió relato)';
        $nota = '';
        try {
            if ($q['relato_cifrado']) {
                $relato = $this->cifrado->descifrar((string) $q['relato_cifrado']);
            }
            if ($q['nota_cifrada']) {
                $nota = $this->cifrado->descifrar((string) $q['nota_cifrada']);
            }
        } catch (\Throwable) {
            $relato = '(No se pudo descifrar: revisa la clave de cifrado)';
        }
        $opts = '';
        foreach (PanelDatos::ESTADOS as $k => $v) {
            $opts .= '<option value="' . $k . '"' . ($q['estado'] === $k ? ' selected' : '') . '>' . self::e($v) . '</option>';
        }
        $auts = '';
        foreach ($q['autorizaciones'] as $a) {
            $est = $a['revocada_en'] ? 'Revocada el ' . self::local($a['revocada_en']) : ($a['tipo'] === 'correos' ? ($a['confirmada_en'] ? 'Confirmada el ' . self::local($a['confirmada_en']) : 'Sin confirmar') : 'Vigente');
            $auts .= '<tr><td>' . self::e(['atencion' => 'Atención de la consulta', 'correos' => 'Correos comerciales', 'whatsapp' => 'Seguimiento por WhatsApp'][$a['tipo']] ?? $a['tipo'])
                . '</td><td>' . self::e(self::local($a['otorgada_en'])) . '</td><td>' . self::e($est) . '</td><td class="sub">' . self::e($a['version_texto']) . '</td></tr>';
        }
        $env = '';
        foreach ($q['envios'] as $e) {
            $env .= '<li>' . self::e(['bienvenida' => 'Bienvenida', 'guia' => 'Guía práctica', 'como_trabajamos' => 'Cómo trabajamos', 'oferta' => 'Oferta de diagnóstico'][$e['paso']] ?? $e['paso'])
                . ': ' . self::e(['pendiente' => 'programado para ' . self::local($e['programado_en']), 'enviado' => 'enviado el ' . self::local((string) $e['enviado_en']), 'cancelado' => 'cancelado', 'error' => 'no se pudo enviar'][$e['estado']] ?? $e['estado']) . '</li>';
        }
        $evs = '';
        foreach ($q['eventos'] as $e) {
            $evs .= '<li>' . self::e(self::local($e['ocurrido_en'])) . ' · ' . self::e($e['evento']) . ($e['categoria'] ? ' · ' . self::e($e['categoria']) : '') . '</li>';
        }
        $otras = '';
        foreach ($q['otras'] as $o) {
            $otras .= '<li><a href="?ver=' . (int) $o['id'] . '">' . self::e(self::local($o['creada_en'])) . ' · ' . self::e($o['area']) . '</a></li>';
        }
        $tel = preg_replace('/\D/', '', (string) $q['telefono']);
        $cliente = $conCentro ? $this->centroDatos->clientePorContacto((int) $q['contacto_id']) : null;
        $botonCliente = !$conCentro ? '' : ($cliente !== null ? '<p><a href="?vista=cliente&amp;id=' . $cliente . '">Ver la ficha de cliente →</a></p>'
            : '<form method="post" class="en-linea">' . $this->csrf($s) . '<input type="hidden" name="accion" value="cliente_desde_consulta"><input type="hidden" name="id" value="' . $id . '">'
            . '<button type="submit" class="secundario">Crear cliente con estos datos</button></form>');
        $cuerpo = '<p><a href="?vista=consultas" class="volver">← Todas las consultas</a></p>'
            . ($ok === '1' ? '<p class="ok" role="status">Cambios guardados.</p>' : '')
            . '<div class="ficha"><div><h2>' . self::e($q['nombre']) . '</h2>'
            . '<p class="sub">' . self::e(self::local($q['creada_en'])) . ' · ' . self::e($q['area']) . ' · consulta #' . $id . '</p>'
            . '<dl><dt>Correo</dt><dd><a href="mailto:' . self::e($q['correo']) . '">' . self::e($q['correo']) . '</a></dd>'
            . '<dt>Teléfono</dt><dd>' . self::e($q['telefono']) . ' · <a href="https://wa.me/' . self::e((string) $tel) . '" rel="noopener" target="_blank">Abrir WhatsApp</a></dd>'
            . '<dt>Prefiere WhatsApp</dt><dd>' . ((int) $q['prefiere_whatsapp'] ? 'Sí' : 'No') . '</dd>'
            . ($q['suprimido_en'] ? '<dt>Correos</dt><dd>Suprimido (' . self::e((string) $q['motivo_supresion']) . ')</dd>' : '') . '</dl>'
            . '<h3>Relato</h3><div class="relato">' . nl2br(self::e($relato)) . '</div></div>'
            . '<form method="post" class="tarjeta-form lateral">' . $this->csrf($s)
            . '<input type="hidden" name="accion" value="guardar"><input type="hidden" name="id" value="' . $id . '">'
            . '<label for="estado">Estado</label><select id="estado" name="estado">' . $opts . '</select>'
            . '<label for="nota">Nota interna (cifrada)</label><textarea id="nota" name="nota" rows="6" maxlength="4000">' . self::e($nota) . '</textarea>'
            . '<button type="submit">Guardar</button>' . '</form>' . $botonCliente . '</div>'
            . '<h3>Autorizaciones</h3><div class="tabla"><table><thead><tr><th scope="col">Autorización</th><th scope="col">Otorgada</th><th scope="col">Estado</th><th scope="col">Versión del texto</th></tr></thead><tbody>' . $auts . '</tbody></table></div>'
            . ($env ? '<h3>Secuencia de correos</h3><ul class="lista">' . $env . '</ul>' : '')
            . ($evs ? '<h3>Actividad de correos</h3><ul class="lista">' . $evs . '</ul>' : '')
            . ($otras ? '<h3>Otras consultas de esta persona</h3><ul class="lista">' . $otras . '</ul>' : '');
        return $this->pagina(200, 'Consulta de ' . (string) $q['nombre'], $cuerpo, $usuario, $s);
    }

    private function guardar(array $post, array &$s, int $uid, string $ipH, DateTimeImmutable $ahora): array
    {
        $id = (string) ($post['id'] ?? '');
        $estado = (string) ($post['estado'] ?? '');
        if (!ctype_digit($id) || !isset(PanelDatos::ESTADOS[$estado]) || $this->datos->consulta((int) $id) === null) {
            return $this->pagina(400, 'Datos no válidos', '<p>No se pudo guardar.</p>', $this->datos->usuario($uid), $s);
        }
        $nota = trim(mb_substr((string) ($post['nota'] ?? ''), 0, 4000));
        $this->datos->actualizarConsulta((int) $id, $estado, $nota === '' ? null : $this->cifrado->cifrar($nota), self::f($ahora));
        $this->datos->registrar($uid, 'cambio_consulta', 'consulta:' . $id . ':' . $estado, $ipH, self::f($ahora));
        return ['codigo' => 303, 'html' => '', 'redirigir' => '?ver=' . $id . '&ok=1', 'regenerar' => false];
    }

    private function clienteDesdeConsulta(array $post, array &$s, array $usuario, ?Centro $centro, DateTimeImmutable $ahora): array
    {
        $id = (string) ($post['id'] ?? '');
        $q = ctype_digit($id) ? $this->datos->consulta((int) $id) : null;
        if ($q === null || $centro === null) {
            return $this->pagina(400, 'Datos no válidos', '<p>No se pudo crear el cliente.</p>', $usuario, $s);
        }
        $cliente = $centro->clienteDesdeConsulta($q, $usuario);
        if ($q['estado'] !== 'cliente') {
            $this->datos->actualizarConsulta((int) $id, 'cliente', $q['nota_cifrada'] ?: null, self::f($ahora));
        }
        return ['codigo' => 303, 'html' => '', 'redirigir' => '?vista=cliente&id=' . $cliente . '&ok=1', 'regenerar' => false];
    }

    /** CRM → Formularios y secuencias: lo automático del sitio web (formulario y secuencia de suscriptores). */
    private function sitio(array &$s, array $usuario): array
    {
        $activa = ($this->cfg['secuencia_activa'] ?? false) === true;
        $ver = static fn(string $k): string => '<a href="?vista=plantilla&amp;id=' . $k . '">Ver plantilla</a>';
        $form = '<div class="cabecera"><h2>Formulario de diagnóstico</h2><a href="?vista=consultas">Ver consultas</a></div>'
            . '<p class="sub">Cuando alguien envía el formulario del sitio salen dos correos al instante, sean o no suscriptores.</p>'
            . '<div class="tabla"><table><thead><tr><th scope="col">Correo</th><th scope="col">Para quién</th><th scope="col">Cuándo</th><th scope="col"><span class="oculto">Plantilla</span></th></tr></thead><tbody>';
        foreach (['acuse', 'aviso'] as $k) {
            [, $nombre, $cuando, $para] = CatalogoCorreos::PLANTILLAS[$k];
            $form .= '<tr><td>' . self::e($nombre) . '</td><td>' . self::e($para) . '</td><td>' . self::e($cuando) . '</td><td>' . $ver($k) . '</td></tr>';
        }
        $form .= '</tbody></table></div>';
        $sec = '<div class="cabecera"><h2>Secuencia para suscriptores</h2>' . $ver('confirmacion') . '</div>'
            . '<p class="sub">Para quien marca la casilla «Quiero recibir contenidos e invitaciones por correo» en el formulario. Primero confirma su correo y luego recibe estos correos.</p>'
            . '<p class="pastilla ' . ($activa ? 'encendido' : 'apagado') . '">' . ($activa ? 'Secuencia encendida: los correos salen solos' : 'Secuencia en pausa: solo sale la confirmación, hasta que apruebes los textos') . '</p>'
            . '<ol class="guia" aria-label="Correos de la secuencia">';
        $i = 1;
        foreach (CatalogoCorreos::SECUENCIA as $k => $cuando) {
            $nombre = (string) preg_replace('/^Secuencia \d\/\d · /', '', CatalogoCorreos::PLANTILLAS[$k][1]);
            $sec .= '<li><span class="num" aria-hidden="true">' . $i++ . '</span><b>' . self::e($nombre) . '</b><span>' . self::e($cuando) . '</span>' . $ver($k) . '</li>';
        }
        $sec .= '</ol>';
        $filas = '';
        foreach ($this->datos->suscriptores() as $x) {
            $estado = $x['suprimido_en'] ? 'Suprimido (' . $x['motivo_supresion'] . ')' : ($x['revocada_en'] ? 'Se dio de baja' : ($x['confirmada_en'] ? 'Confirmado' : 'Sin confirmar'));
            $filas .= '<tr><td>' . self::e($x['nombre']) . '<span class="sub">' . self::e($x['correo']) . '</span></td><td>' . self::e(self::local($x['otorgada_en'])) . '</td>'
                . '<td>' . self::e($estado) . '</td><td>' . (int) $x['enviados'] . '</td><td>' . self::e($x['proximo'] ? self::local($x['proximo']) : '—') . '</td></tr>';
        }
        $sus = '<div class="cabecera"><h2>Suscriptores</h2></div>' . ($filas === '' ? '<p class="vacio">Todavía no hay suscriptores.</p>'
            : '<div class="tabla"><table><thead><tr><th scope="col">Persona</th><th scope="col">Se suscribió</th><th scope="col">Estado</th><th scope="col">Correos enviados</th><th scope="col">Próximo envío</th></tr></thead><tbody>' . $filas . '</tbody></table></div>');
        $cuerpo = '<p class="lead">Correos automáticos para personas que llegan por tegialegal.com y nos escriben o piden recibir contenidos. Es distinto de Prospección, donde nosotros les escribimos a empresas.</p>'
            . $sec . $form . $sus;
        return $this->pagina(200, 'Formularios y secuencias', $cuerpo, $usuario, $s);
    }

    private function veCrm(array $u): bool
    {
        return ($this->prospeccionDatos !== null && Permisos::tiene($u, 'prospeccion')) || Permisos::tiene($u, 'consultas');
    }

    /** CRM → Plantillas: todos los correos que usa cada cosa, separados por uso. */
    private function plantillas(array &$s, array $usuario): array
    {
        $cuerpo = '<p class="lead">Todos los correos que salen solos, separados por uso. Entra a uno para ver el asunto y el texto tal como llega.</p>';
        if ($this->prospeccionDatos !== null && Permisos::tiene($usuario, 'prospeccion')) {
            $cuerpo .= '<div class="cabecera"><h2>Prospección</h2><a href="?vista=flujos">Ir a los flujos</a></div>'
                . '<p class="sub">Correos 1 a 1 desde info@tegia-legal.com. Cada flujo tiene sus propios correos: se escriben y se aprueban en el flujo.</p>';
            $flujos = $this->prospeccionDatos->flujos();
            if (!$flujos) {
                $cuerpo .= '<p class="vacio">Todavía no hay flujos. Crea uno en Prospección → Flujos o pídeselo a la IA en Aprobaciones.</p>';
            }
            foreach ($flujos as $f) {
                $filas = '';
                foreach ($this->prospeccionDatos->pasos((int) $f['id']) as $p) {
                    $filas .= '<tr><td class="num">' . (int) $p['orden'] . '</td><td>' . ($p['tipo'] === 'tarea' ? 'Tarea del equipo' : 'Correo') . '</td>'
                        . '<td>' . ((int) $p['espera_dias'] === 0 ? 'Al inscribir' : 'Día ' . (int) $p['espera_dias'] . ' después del anterior') . '</td>'
                        . '<td>' . self::e((string) ($p['tipo'] === 'tarea' ? ($p['tarea'] ?? '') : ($p['asunto'] ?? ''))) . '</td></tr>';
                }
                $cuerpo .= '<div class="plantilla-flujo"><p class="tarjeta-cab"><a href="?vista=flujo&amp;id=' . (int) $f['id'] . '"><b>' . self::e((string) $f['nombre']) . '</b></a> '
                    . '<span class="iconos"><span>' . self::e(ProspeccionDatos::ESTADOS_FLUJO[$f['estado']] ?? (string) $f['estado']) . '</span></span></p>'
                    . ($filas === '' ? '<p class="vacio">Este flujo no tiene pasos.</p>'
                        : '<div class="tabla"><table><thead><tr><th scope="col">Paso</th><th scope="col">Tipo</th><th scope="col">Cuándo</th><th scope="col">Asunto</th></tr></thead><tbody>' . $filas . '</tbody></table></div>')
                    . '</div>';
            }
        }
        foreach (CatalogoCorreos::GRUPOS as $g => [$titulo, $texto]) {
            if ($g === 'sitio' && !Permisos::tiene($usuario, 'consultas')) {
                continue;
            }
            $filas = '';
            foreach (CatalogoCorreos::PLANTILLAS as $k => [$grupo, $nombre, $cuando, $para]) {
                if ($grupo === $g) {
                    $filas .= '<tr><td><a href="?vista=plantilla&amp;id=' . $k . '">' . self::e($nombre) . '</a></td><td>' . self::e($para) . '</td><td>' . self::e($cuando) . '</td></tr>';
                }
            }
            $cuerpo .= '<div class="cabecera"><h2>' . self::e($titulo) . '</h2>' . ($g === 'sitio' ? '<a href="?vista=sitio">Ir a Formularios y secuencias</a>' : '') . '</div>'
                . '<p class="sub">' . self::e($texto) . '</p>'
                . '<div class="tabla"><table><thead><tr><th scope="col">Correo</th><th scope="col">Para quién</th><th scope="col">Cuándo sale</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        }
        return $this->pagina(200, 'Plantillas de correo', $cuerpo, $usuario, $s);
    }

    /** Una plantilla con datos de ejemplo. Con ?html=1 devuelve el correo tal cual (en una pestaña aparte, con su propia política de seguridad). */
    private function plantilla(string $clave, bool $html, array &$s, array $usuario): array
    {
        $info = CatalogoCorreos::PLANTILLAS[$clave] ?? null;
        $m = $info === null || ($info[0] === 'sitio' && !Permisos::tiene($usuario, 'consultas')) ? null : (new CatalogoCorreos($this->cfg))->muestra($clave);
        if ($m === null) {
            return $this->pagina(404, 'No encontrado', '<p>Esa plantilla no existe. <a href="?vista=plantillas">Volver</a></p>', $usuario, $s);
        }
        if ($html) {
            return ['codigo' => 200, 'html' => $m['html'], 'redirigir' => null, 'regenerar' => false,
                'csp' => "default-src 'none'; style-src 'unsafe-inline'; img-src https: data:; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"];
        }
        [$grupo, $nombre, $cuando, $para] = $info;
        $cuerpo = '<p><a href="?vista=plantillas" class="volver">← Plantillas de correo</a></p>'
            . '<div class="tabla"><table><tbody>'
            . '<tr><th scope="row">Asunto</th><td><b>' . self::e($m['asunto']) . '</b></td></tr>'
            . '<tr><th scope="row">Cuándo sale</th><td>' . self::e($cuando) . '</td></tr>'
            . '<tr><th scope="row">Para quién</th><td>' . self::e($para) . '</td></tr>'
            . '<tr><th scope="row">Sale desde</th><td>' . self::e($m['desde']) . '</td></tr>'
            . '</tbody></table></div>'
            . '<p><a class="boton" href="?vista=plantilla&amp;id=' . self::e($clave) . '&amp;html=1" target="_blank" rel="noopener">Ver cómo llega (diseño completo)</a></p>'
            . '<div class="cabecera"><h2>Texto del correo</h2></div><p class="sub">Con datos de ejemplo (Laura Gómez). Para cambiar este texto, pídeselo a Claude.</p>'
            . '<div class="texto-correo">' . self::e($m['texto']) . '</div>';
        return $this->pagina(200, $nombre, $cuerpo, $usuario, $s);
    }

    private function actividad(array &$s, array $usuario): array
    {
        $nombres = ['ingreso' => 'Ingresó', 'salida' => 'Salió', 'ingreso_fallido' => 'Intento fallido de ingreso', 'ingreso_bloqueado' => 'Ingreso bloqueado por intentos',
            'ver_consulta' => 'Vio una consulta', 'cambio_consulta' => 'Cambió una consulta', 'configuracion' => 'Creó su acceso',
            'ver_cliente' => 'Vio un cliente', 'crear_cliente' => 'Creó un cliente', 'cambio_cliente' => 'Cambió un cliente',
            'ver_caso' => 'Vio un caso', 'crear_caso' => 'Creó un caso', 'cambio_caso' => 'Cambió un caso', 'crear_actuacion' => 'Registró una actuación',
            'crear_pendiente' => 'Creó un pendiente', 'pendiente_hecho' => 'Cerró un pendiente', 'pendiente_reabierto' => 'Reabrió un pendiente',
            'crear_cobro' => 'Creó una cuenta de cobro', 'crear_pago' => 'Registró un pago', 'anular_cobro' => 'Anuló una cuenta de cobro',
            'invitar_usuario' => 'Invitó a alguien del equipo', 'cambio_usuario' => 'Cambió permisos del equipo', 'reinvitar_usuario' => 'Envió un enlace de acceso nuevo', 'cambio_acceso' => 'Vinculó otro celular a su cuenta', 'cambio_acceso_clave' => 'Vinculó otro celular y cambió su contraseña', 'cambio_acceso_fallido' => 'Intentó cambiar su acceso con una contraseña equivocada',
            'portal_dar_acceso' => 'Dio acceso al portal a un cliente', 'portal_reenviar' => 'Reenvió el acceso al portal', 'portal_quitar_acceso' => 'Quitó un acceso al portal',
            'portal_cobros' => 'Cambió si el portal muestra cobros', 'aviso_portal' => 'Avisó al cliente de una novedad',
            'portal_ingreso' => 'Portal: un cliente entró', 'portal_salida' => 'Portal: un cliente salió', 'portal_fallido' => 'Portal: intento fallido',
            'portal_codigo_enviado' => 'Portal: se envió un código de ingreso', 'portal_codigo_fallido' => 'Portal: código equivocado', 'portal_bloqueado' => 'Portal: ingreso bloqueado por intentos',
            'portal_clave' => 'Portal: un cliente creó su contraseña', 'portal_recuperar' => 'Portal: un cliente pidió cambiar su contraseña', 'portal_ver_caso' => 'Portal: un cliente vio su caso',
            'ver_prospecto' => 'Vio una empresa del CRM', 'importar_prospectos' => 'Importó una base al CRM', 'crear_prospecto' => 'Agregó una empresa al CRM', 'cambio_prospecto' => 'Cambió una empresa del CRM',
            'respuesta_prospecto' => 'Registró una respuesta o contacto', 'suscribir_prospecto' => 'Suscribió a un prospecto con su respuesta', 'prospecto_cliente' => 'Convirtió un prospecto en cliente',
            'preparar_tanda' => 'Preparó una tanda de prospección', 'aprobar_tanda' => 'Aprobó un envío del CRM', 'cancelar_tanda' => 'Canceló un envío del CRM',
            'envio_manual' => 'Marcó un correo del CRM como enviado', 'cambio_plantilla' => 'Cambió una plantilla de prospección', 'aprobar_plantilla' => 'Aprobó una plantilla de prospección',
            'ver_historial' => 'Consultó el historial de un correo',
            'crear_flujo' => 'Creó un flujo del CRM', 'cambio_flujo' => 'Cambió un flujo del CRM', 'aprobar_flujo' => 'Aprobó un flujo del CRM', 'aprobar_correo' => 'Aprobó un correo de un flujo del CRM', 'reanudar_flujo' => 'Reanudó un flujo del CRM', 'pausar_flujo' => 'Pausó un flujo del CRM',
            'inscribir_flujo' => 'Inscribió empresas en un flujo', 'detener_inscripcion' => 'Detuvo el flujo de una empresa',
            'agente_borrador' => 'Un agente dejó un borrador', 'agente_fallido' => 'Agente: intento con llave no válida', 'aprobar_borrador' => 'Aprobó un borrador de la IA',
            'cambios_borrador' => 'Pidió cambios a un borrador de la IA', 'descartar_borrador' => 'Descartó un borrador de la IA', 'publicar_borrador' => 'Marcó una publicación como publicada',
            'leer_informe' => 'Leyó un informe de los agentes', 'pedir_ia' => 'Le pidió algo a la IA', 'crear_llave_agente' => 'Creó una llave para los agentes', 'revocar_llave_agente' => 'Revocó una llave de los agentes'];
        $filas = '';
        foreach ($this->datos->actividad() as $a) {
            $obj = $a['objeto'] && preg_match('/^(consulta|cliente|caso|cobro|usuario|portal|prospecto|plantilla|flujo|bandeja|solicitud):(\d+)/', (string) $a['objeto'], $mm) ? '#' . $mm[2] : '';
            $filas .= '<tr><td class="fecha">' . self::e(self::local($a['creado_en'])) . '</td><td>' . self::e($nombres[$a['accion']] ?? $a['accion']) . ' ' . self::e($obj) . '</td><td>' . self::e((string) ($a['nombre'] ?? '—')) . '</td></tr>';
        }
        $cuerpo = '<p class="lead">Últimos 100 movimientos del panel. Las direcciones IP se guardan cifradas.</p>'
            . '<div class="tabla"><table><thead><tr><th scope="col">Fecha</th><th scope="col">Acción</th><th scope="col">Usuario</th></tr></thead><tbody>' . $filas . '</tbody></table></div>';
        return $this->pagina(200, 'Actividad', $cuerpo, $usuario, $s);
    }

    // ---------- Utilidades ----------

    private function pagina(int $codigo, string $titulo, string $cuerpo, ?array $usuario, array &$s): array
    {
        $oscuro = ($usuario['tema'] ?? '') === 'oscuro';
        $cabeza = '<!doctype html><html lang="es"' . ($oscuro ? ' data-tema="oscuro"' : '') . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . self::e($titulo) . ' · Panel Tegia Legal</title><link rel="icon" href="caballo.svg" type="image/svg+xml">'
            . '<link rel="stylesheet" href="panel.css?v=20261221a"><script src="qrcode.js" defer></script><script src="panel.js" defer></script></head>';
        $pie = '<footer class="pie">Información confidencial: secreto profesional y Ley 1581 de 2012. La sesión se cierra tras 30 minutos sin uso.</footer>';
        if ($usuario === null) {
            $html = $cabeza . '<body class="acceso"><main class="acceso-caja"><img src="logo.svg" alt="Tegia Legal" class="acceso-logo" width="220" height="34">'
                . '<h1>' . self::e($titulo) . '</h1>' . $cuerpo . '</main>' . $pie . '</body></html>';
            return ['codigo' => $codigo, 'html' => $html, 'redirigir' => null, 'regenerar' => false];
        }
        $items = $this->centroDatos !== null ? ['inicio' => ['./', 'Inicio'], 'clientes' => ['?vista=clientes', 'Clientes'], 'pendientes' => ['?vista=pendientes', 'Pendientes']] : [];
        if ($this->centroDatos !== null && Permisos::tiene($usuario, 'facturacion')) {
            $items['cobros'] = ['?vista=cobros', 'Facturación'];
        }
        // CRM: todo lo de correos y redes en un solo lugar (prospección, formularios y secuencias, aprobaciones, plantillas y analíticas).
        $crm = $this->prospeccionDatos !== null && Permisos::tiene($usuario, 'prospeccion');
        $secciones = [];
        if ($crm) {
            $secciones['prospeccion'] = ['?vista=crm', 'Prospección'];
        }
        if (Permisos::tiene($usuario, 'consultas')) {
            $secciones['sitio'] = ['?vista=sitio', 'Formularios y secuencias'];
        }
        if ($crm) {
            $secciones['aprobaciones'] = ['?vista=aprobaciones', 'Aprobaciones'];
        }
        if ($secciones) {
            $secciones['plantillas'] = ['?vista=plantillas', 'Plantillas de correo'];
            if ($this->prospeccionDatos !== null) {
                $secciones['analiticas'] = ['?vista=analiticas', 'Analíticas'];
            }
            $items['crm'] = [reset($secciones)[0], 'CRM'];
        }
        if (Permisos::tiene($usuario, 'consultas')) {
            $items['consultas'] = ['?vista=consultas', 'Consultas'];
        }
        if (Permisos::esAdmin($usuario) && $this->centroDatos !== null) {
            $items['equipo'] = ['?vista=equipo', 'Equipo'];
        }
        if (Permisos::puedeAprobar($usuario)) {
            $items['actividad'] = ['?vista=actividad', 'Actividad'];
        }
        $seccion = match (true) {
            in_array($this->vista, Prospeccion::VISTAS, true) => 'prospeccion',
            in_array($this->vista, ['sitio', 'suscriptores'], true) => 'sitio',
            in_array($this->vista, Bandeja::VISTAS, true) => 'aprobaciones',
            in_array($this->vista, ['plantillas', 'plantilla'], true) => 'plantillas',
            $this->vista === 'analiticas' => 'analiticas',
            default => null,
        };
        $grupo = match (true) {
            $seccion !== null => 'crm',
            in_array($this->vista, ['cliente', 'caso'], true) => 'clientes',
            $this->vista === 'ver' => 'consultas',
            in_array($this->vista, ['cobro'], true) => 'cobros',
            default => $this->vista,
        };
        $nav = '<nav class="menu" aria-label="Panel">';
        $porRevisar = isset($secciones['aprobaciones']) ? (new BandejaDatos($this->prospeccionDatos->bd()))->porRevisar() : 0;
        $contador = $porRevisar > 0 ? '<em class="contador" aria-label="' . $porRevisar . ' por revisar">' . $porRevisar . '</em>' : '';
        foreach ($items as $k => [$href, $texto]) {
            $nav .= '<a href="' . self::e($href) . '"' . ($k === $grupo ? ' aria-current="page"' : '') . '>' . self::icono($k) . '<span>' . $texto . '</span>'
                . ($k === 'crm' ? $contador : '') . '</a>';
        }
        $nav .= '</nav>';
        $navCrm = '';
        if ($grupo === 'crm' && $secciones) {
            $navCrm = '<nav class="secciones" aria-label="Secciones del CRM">';
            foreach ($secciones as $k => [$href, $texto]) {
                $navCrm .= '<a href="' . self::e($href) . '"' . ($k === $seccion ? ' aria-current="page"' : '') . '>' . $texto . ($k === 'aprobaciones' ? $contador : '') . '</a>';
            }
            $navCrm .= '</nav>';
        }
        $oculta = !empty($s['barra_oculta']);
        $volver = '<input type="hidden" name="volver" value="' . self::e($this->volver) . '">';
        $arriba = '<div class="barra-sup">'
            . '<form method="post" class="barra-boton">' . $this->csrf($s) . '<input type="hidden" name="accion" value="barra"><input type="hidden" name="barra" value="' . ($oculta ? 'mostrar' : 'ocultar') . '">' . $volver
            . '<button type="submit" class="icono-boton" aria-label="' . ($oculta ? 'Mostrar el menú' : 'Esconder el menú') . '" title="' . ($oculta ? 'Mostrar el menú' : 'Esconder el menú') . '">' . self::icono('barra') . '</button></form>'
            . '<form method="post" class="tema">' . $this->csrf($s) . '<input type="hidden" name="accion" value="tema"><input type="hidden" name="tema" value="' . ($oscuro ? 'claro' : 'oscuro') . '">' . $volver
            . '<button type="submit" class="icono-boton" aria-label="' . ($oscuro ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro') . '" title="' . ($oscuro ? 'Modo claro' : 'Modo oscuro') . '">'
            . self::icono($oscuro ? 'sol' : 'luna') . '</button></form></div>';
        $ayuda = self::AYUDA[$this->vista] ?? null;
        $ayudaHtml = $ayuda === null ? '' : '<details class="ayuda"><summary title="¿Qué es esta página?">' . self::icono('info') . '<span class="oculto">¿Qué es esta página?</span></summary>'
            . '<div class="ayuda-texto" role="note">' . self::e($ayuda) . '</div></details>';
        $html = $cabeza . '<body class="app' . ($oculta ? ' barra-oculta' : '') . '"><a class="saltar" href="#contenido">Saltar al contenido</a>'
            . '<aside class="barra-lateral"><a class="logo" href="./"><img class="logo-claro" src="logo.svg" alt="Tegia Legal" width="164" height="25">'
            . '<img class="logo-oscuro" src="logo-oscuro.svg" alt="Tegia Legal" width="164" height="25"></a>' . $nav
            . '<div class="usuario"><span class="quien">' . self::e((string) $usuario['nombre']) . '</span>'
            . '<a class="mi-acceso" href="?vista=mi_acceso" aria-label="Mi acceso"' . ($this->vista === 'mi_acceso' ? ' aria-current="page"' : '') . '>' . self::icono('llave') . '<span>Mi acceso</span></a>'
            . '<form method="post" class="salir">' . $this->csrf($s) . '<input type="hidden" name="accion" value="salir"><button type="submit">' . self::icono('salir') . '<span>Salir</span></button></form></div></aside>'
            . '<div class="principal">' . $arriba . '<main id="contenido">' . $navCrm . '<div class="titulo"><h1>' . self::e($titulo) . '</h1>' . $ayudaHtml . '</div>' . $cuerpo . '</main>' . $pie . '</div></body></html>';
        return ['codigo' => $codigo, 'html' => $html, 'redirigir' => null, 'regenerar' => false];
    }

    private static function icono(string $k): string
    {
        return '<svg class="icono" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . (self::ICONOS[$k] ?? self::ICONOS['inicio']) . '</svg>';
    }

    private function csrf(array $s): string
    {
        return '<input type="hidden" name="csrf" value="' . self::e((string) $s['csrf']) . '">';
    }

    private static function local(string $utc): string
    {
        if ($utc === '') {
            return '';
        }
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Bogota'))->format('d/m/Y H:i');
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
