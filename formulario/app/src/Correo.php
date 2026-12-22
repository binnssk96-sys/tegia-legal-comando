<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Arma y envía los correos del formulario por la API de SendGrid.
 * Todos son de servicio (no comerciales) y van sin seguimiento de aperturas ni clics,
 * para que SendGrid no reescriba el enlace de confirmación.
 */
final class Correo
{
    /** @var callable(string,array<int,string>,string):array{0:int,1:string} */
    private $transporte;

    /**
     * @param array{sendgrid_clave?:string,remitente:string,remitente_nombre:string,responder_a:string,
     *   aviso_para:string,url_confirmar:string,url_politica:string,telefono:string,whatsapp:string} $cfg
     */
    public function __construct(private array $cfg, ?callable $transporte = null)
    {
        $this->transporte = $transporte ?? [self::class, 'enviarPorCurl'];
    }

    /** @param array{nombre:string,correo:string,area:string} $d */
    public function acuse(array $d): bool
    {
        $nombre = self::primerNombre($d['nombre']);
        [$introTexto, $introHtml] = self::introAcuse($d['area']);
        $texto = "Hola {$nombre}:\n\n"
            . "{$introTexto} Un abogado de nuestro equipo la revisará y te responderá en menos de 24 horas.\n\n"
            . "Si quieres agregar algo, responde a este correo o escríbenos por WhatsApp: {$this->cfg['whatsapp']}\n\n"
            . "Tu información está protegida por la ley de Habeas Data.\n\n"
            . "Equipo Tegia Legal\n\n" . $this->pieTexto('Recibes este correo porque enviaste una solicitud en tegialegal.com. No es un correo comercial.');
        $html = $this->html(
            '<p>Hola ' . self::e($nombre) . ':</p>'
            . '<p>' . $introHtml . ' Un abogado de nuestro equipo la revisará y te responderá en menos de 24 horas.</p>'
            . '<p>Si quieres agregar algo, responde a este correo o escríbenos por WhatsApp:</p>'
            . '<p><a href="' . self::e($this->cfg['whatsapp']) . '" style="display:inline-block;background:#2a5c44;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">Escríbenos por WhatsApp</a></p>'
            . '<p>Tu información está protegida por la ley de Habeas Data.</p>'
            . '<p>Equipo Tegia Legal</p>',
            'Recibes este correo porque enviaste una solicitud en tegialegal.com. No es un correo comercial.'
        );
        return $this->enviar($d['correo'], $d['nombre'], 'Recibimos tu solicitud — Tegia Legal', $texto, $html, $this->cfg['responder_a'], 'formulario-acuse');
    }

    /**
     * Aviso a la firma. Incluye el relato (decisión A de la propuesta).
     * @param array{id:int,nombre:string,correo:string,telefono:string,area:string,relato:string,correos:bool,whatsapp:bool,fecha:string} $d
     */
    public function aviso(array $d): bool
    {
        $si = static fn(bool $b): string => $b ? 'Sí' : 'No';
        $relato = $d['relato'] !== '' ? $d['relato'] : '(No escribió relato)';
        $filas = [
            'Consulta' => '#' . $d['id'] . ' · ' . $d['fecha'] . ' (hora de Colombia)',
            'Nombre' => $d['nombre'],
            'Correo' => $d['correo'],
            'Teléfono / WhatsApp' => $d['telefono'],
            'Área' => $d['area'],
            'Prefiere WhatsApp' => $si($d['whatsapp']),
            'Autorizó correos comerciales' => $si($d['correos']) . ($d['correos'] ? ' (pendiente de doble confirmación)' : ''),
        ];
        $texto = "Nueva consulta desde el formulario de diagnóstico.\n\n";
        $tabla = '';
        foreach ($filas as $k => $v) {
            $texto .= "{$k}: {$v}\n";
            $tabla .= '<tr><td style="padding:4px 12px 4px 0;color:#3d4543;white-space:nowrap">' . self::e($k) . '</td><td style="padding:4px 0">' . self::e($v) . '</td></tr>';
        }
        $texto .= "\nRelato:\n{$relato}\n\nResponder a este correo le escribe directamente a la persona. Información confidencial: secreto profesional y Ley 1581 de 2012.\n";
        $html = $this->html(
            '<p>Nueva consulta desde el formulario de diagnóstico.</p><table style="border-collapse:collapse;font-size:14px">' . $tabla . '</table>'
            . '<p style="margin-top:16px"><strong>Relato</strong></p><p style="white-space:pre-wrap;background:#f5f8f6;padding:12px;border-radius:8px">' . self::e($relato) . '</p>'
            . '<p style="font-size:12px;color:#919191">Responder a este correo le escribe directamente a la persona.</p>',
            'Información confidencial: secreto profesional y Ley 1581 de 2012. No reenviar fuera de la firma.'
        );
        $asunto = 'Nueva consulta: ' . $d['area'] . ' — ' . $d['nombre'];
        return $this->enviar($this->cfg['aviso_para'], 'Tegia Legal', $asunto, $texto, $html, $d['correo'], 'formulario-aviso');
    }

    /** @param array{nombre:string,correo:string,token:string} $d */
    public function confirmacion(array $d): bool
    {
        $nombre = self::primerNombre($d['nombre']);
        $enlace = $this->cfg['url_confirmar'] . '?t=' . rawurlencode($d['token']);
        $texto = "Hola {$nombre}:\n\n"
            . "Marcaste la casilla para recibir por correo, contenidos jurídicos, invitaciones y novedades de Tegia Legal. Para confirmar que este correo es tuyo, abre este enlace:\n\n{$enlace}\n\n"
            . "Si no fuiste tú o cambiaste de opinión, ignora este mensaje: no te enviaremos correos comerciales. Ten en cuenta que tu consulta sí se atenderá.\n\n"
            . "El enlace vence en 30 días.\n\n" . $this->pieTexto('Recibes este correo porque marcaste la casilla de correos en tegialegal.com.');
        $html = $this->html(
            '<p>Hola ' . self::e($nombre) . ':</p>'
            . '<p>Marcaste la casilla para recibir por correo, contenidos jurídicos, invitaciones y novedades de Tegia Legal. Para confirmar que este correo es tuyo, usa este botón:</p>'
            . '<p><a href="' . self::e($enlace) . '" style="display:inline-block;background:#2a5c44;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">Confirmar mi suscripción</a></p>'
            . '<p>Si no fuiste tú o cambiaste de opinión, ignora este mensaje: no te enviaremos correos comerciales. Ten en cuenta que tu consulta sí se atenderá.</p>'
            . '<p style="font-size:12px;color:#919191">El enlace vence en 30 días.</p>',
            'Recibes este correo porque marcaste la casilla de correos en tegialegal.com.'
        );
        return $this->enviar($d['correo'], $d['nombre'], 'Confirma tu suscripción — Tegia Legal', $texto, $html, $this->cfg['responder_a'], 'formulario-confirmacion');
    }

    /**
     * Correo de la secuencia para suscriptores. Lleva enlace de baja visible, cabeceras de baja con un clic
     * y medición de aperturas y clics (numeral 4 de la política), excepto en el enlace de baja.
     * @param array{contacto_id:int,nombre:string,correo:string,paso:string} $d
     * @param array<string,string> $cabecerasBaja
     */
    public function secuencia(array $d, string $enlaceBaja, array $cabecerasBaja): bool
    {
        $p = Plantillas::paso($d['paso'], self::primerNombre($d['nombre']));
        $boton = static fn(?array $b, bool $claro = false): string => $b === null ? '' :
            '<p style="margin:8px 0 10px"><a href="' . self::e($b[1]) . '" style="display:inline-block;background:' . ($claro ? '#ffffff;color:#2a5c44;border:1.5px solid #2a5c44' : '#2a5c44;color:#ffffff')
            . ';text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">' . self::e($b[0]) . '</a></p>';
        // En HTML el título reemplaza al saludo (primer párrafo); el texto plano conserva el saludo.
        $html = implode('', array_map(static fn(string $x): string => '<p style="margin:0 0 14px">' . self::e($x) . '</p>', array_slice($p['parrafos'], 1)))
            . $boton($p['boton']) . $boton($p['boton2'], true) . '<p style="margin:22px 0 0;color:#111312"><strong>Equipo Tegia Legal</strong></p>';
        $texto = implode("\n\n", $p['parrafos'])
            . ($p['boton'] ? "\n\n{$p['boton'][0]}: {$p['boton'][1]}" : '')
            . ($p['boton2'] ? "\n{$p['boton2'][0]}: {$p['boton2'][1]}" : '') . "\n\nEquipo Tegia Legal\n\n";
        $motivo = 'Recibes este correo porque te suscribiste en tegialegal.com y confirmaste tu correo.';
        $texto .= $this->pieTexto($motivo) . "Darte de baja: {$enlaceBaja}\n";
        $html = $this->html($html, $motivo, $enlaceBaja, $p['etiqueta'], $p['titulo']);
        return $this->enviar($d['correo'], $d['nombre'], $p['asunto'], $texto, $html, $this->cfg['responder_a'],
            'secuencia-' . $d['paso'], $cabecerasBaja, true);
    }

    /** Enlace de un solo uso para crear el acceso al panel privado. No es comercial. */
    public function enlacePanel(string $para, string $nombre, string $enlace, string $vence): bool
    {
        $n = self::primerNombre($nombre);
        $texto = "Hola {$n}:\n\nEste es tu enlace para crear el acceso al panel privado de Tegia Legal (contraseña + código de tu app de autenticación):\n\n{$enlace}\n\n"
            . "Funciona una sola vez y vence el {$vence} (hora de Colombia). No lo reenvíes: quien lo abra primero crea el acceso.\n\n"
            . "Si no lo pediste, ignora este correo.\n\nEquipo Tegia Legal\n\n" . $this->pieTexto('Correo interno de Tegia Legal. No es comercial.');
        $html = $this->html(
            '<p style="margin:0 0 14px">Este es tu enlace para crear el acceso al panel privado de Tegia Legal: una contraseña y un código de tu app de autenticación.</p>'
            . '<p style="margin:8px 0 10px"><a href="' . self::e($enlace) . '" style="display:inline-block;background:#2a5c44;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">Configurar mi acceso</a></p>'
            . '<p style="margin:0 0 14px">Funciona una sola vez y vence el ' . self::e($vence) . ' (hora de Colombia). No lo reenvíes: quien lo abra primero crea el acceso.</p>'
            . '<p style="margin:0 0 14px">Si no lo pediste, ignora este correo.</p>',
            'Correo interno de Tegia Legal. No es comercial.', null, 'PANEL PRIVADO', "Hola {$n}, configura tu acceso"
        );
        return $this->enviar($para, $nombre, 'Configura tu acceso al panel — Tegia Legal', $texto, $html, $this->cfg['responder_a'], 'panel-configuracion');
    }

    /** Aviso de seguridad: cambió la app de verificación (o la contraseña) de esta cuenta del panel. No es comercial. */
    public function avisoAcceso(string $para, string $nombre, string $cuando, bool $cambioClave): bool
    {
        $n = self::primerNombre($nombre);
        $que = $cambioClave ? 'la app de verificación y la contraseña' : 'la app de verificación';
        $texto = "Hola {$n}:\n\nEl {$cuando} (hora de Colombia) se cambió {$que} de tu acceso al panel privado de Tegia Legal. "
            . "Desde ahora solo funciona el código del celular que se vinculó en ese momento; el anterior dejó de servir y las sesiones abiertas se cerraron.\n\n"
            . "Si no fuiste tú ni alguien de tu confianza, avísale de inmediato a la administradora.\n\nEquipo Tegia Legal\n\n" . $this->pieTexto('Correo interno de Tegia Legal. No es comercial.');
        $html = $this->html(
            '<p style="margin:0 0 14px">El ' . self::e($cuando) . ' (hora de Colombia) se cambió <strong>' . self::e($que) . '</strong> de tu acceso al panel privado de Tegia Legal.</p>'
            . '<p style="margin:0 0 14px">Desde ahora solo funciona el código del celular que se vinculó en ese momento; el anterior dejó de servir y las sesiones abiertas se cerraron.</p>'
            . '<p style="margin:0 0 14px">Si no fuiste tú ni alguien de tu confianza, avísale de inmediato a la administradora.</p>',
            'Correo interno de Tegia Legal. No es comercial.', null, 'PANEL PRIVADO', "Hola {$n}, tu acceso cambió"
        );
        return $this->enviar($para, $nombre, 'Cambió tu acceso al panel — Tegia Legal', $texto, $html, $this->cfg['responder_a'], 'panel-acceso');
    }

    /** Aviso diario: hay borradores de los agentes esperando revisión en el panel. No incluye el contenido. No es comercial. */
    public function avisoBandeja(string $para, string $nombre, int $n, string $enlace): bool
    {
        $nn = self::primerNombre($nombre);
        $que = $n === 1 ? 'Hay 1 borrador de los agentes esperando tu revisión' : "Hay {$n} borradores de los agentes esperando tu revisión";
        $texto = "Hola {$nn}:\n\n{$que} en el panel de Tegia Legal (Aprobaciones). Nada se envía ni se publica hasta que lo apruebes.\n\n"
            . "Revisar: {$enlace}\n\nEquipo Tegia Legal\n\n" . $this->pieTexto('Correo interno de Tegia Legal. No es comercial.');
        $html = $this->html('<p style="margin:0 0 14px">' . self::e($que) . ' en el panel. Nada se envía ni se publica hasta que lo apruebes.</p>'
            . '<p style="margin:8px 0 10px"><a href="' . self::e($enlace) . '" style="display:inline-block;background:#2a5c44;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">Revisar en el panel</a></p>',
            'Correo interno de Tegia Legal. No es comercial.', null, 'PANEL PRIVADO', "Hola {$nn}, tienes cosas por aprobar");
        return $this->enviar($para, $nombre, $que . ' — Tegia Legal', $texto, $html, $this->cfg['responder_a'], 'panel-bandeja');
    }

    /** Resumen diario de la prospección para el equipo. Solo cifras. No es comercial. @param list<string> $destinos */
    public function resumenProspeccion(array $destinos, string $asunto, string $texto, string $htmlCuerpo): bool
    {
        $html = $this->html($htmlCuerpo, 'Correo interno de Tegia Legal. No es comercial.', null, 'CRM', $asunto);
        $ok = true;
        foreach ($destinos as $para) {
            $ok = $this->enviar($para, '', $asunto . ' — Tegia Legal', $texto . "\n" . $this->pieTexto('Correo interno de Tegia Legal. No es comercial.'), $html, $this->cfg['responder_a'], 'crm-resumen') && $ok;
        }
        return $ok;
    }

    // ---------- Portal de clientes (correos de servicio, no comerciales) ----------

    private const MOTIVO_PORTAL = 'Correo de servicio para clientes de Tegia Legal. No es comercial.';

    /** Enlace para crear la contraseña del portal (o cambiarla, si $recuperar). */
    public function portalEnlace(string $para, string $nombre, string $cliente, string $enlace, string $vence, bool $recuperar = false): bool
    {
        $n = self::primerNombre($nombre);
        $intro = $recuperar ? 'Pediste cambiar la contraseña de tu portal de clientes de Tegia Legal. Usa este enlace para crear una nueva:'
            : 'Te damos acceso al portal de clientes de Tegia Legal' . ($cliente !== '' ? ' para ' . $cliente : '') . '. Allí puedes ver en qué va tu caso, lo que hemos hecho y los próximos pasos.';
        $boton = $recuperar ? 'Crear una contraseña nueva' : 'Crear mi contraseña';
        $texto = "Hola {$n}:\n\n{$intro}\n\n{$boton}: {$enlace}\n\nEl enlace funciona una sola vez y vence el {$vence} (hora de Colombia).\n"
            . ($recuperar ? "Si no lo pediste, ignora este correo: tu contraseña actual sigue igual.\n" : "Cada vez que entres te enviaremos a este correo un código de 6 dígitos para confirmar que eres tú.\n")
            . "\nEquipo Tegia Legal\n\n" . $this->pieTexto(self::MOTIVO_PORTAL);
        $html = $this->html('<p style="margin:0 0 14px">' . self::e($intro) . '</p>'
            . '<p style="margin:8px 0 10px"><a href="' . self::e($enlace) . '" style="display:inline-block;background:#2a5c44;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">' . self::e($boton) . '</a></p>'
            . '<p style="margin:0 0 14px">El enlace funciona una sola vez y vence el ' . self::e($vence) . ' (hora de Colombia).</p>'
            . '<p style="margin:0 0 14px">' . ($recuperar ? 'Si no lo pediste, ignora este correo: tu contraseña actual sigue igual.' : 'Cada vez que entres te enviaremos a este correo un código de 6 dígitos para confirmar que eres tú.') . '</p>'
            . '<p style="margin:22px 0 0;color:#111312"><strong>Equipo Tegia Legal</strong></p>',
            self::MOTIVO_PORTAL, null, 'PORTAL DE CLIENTES', $recuperar ? "Hola {$n}, cambia tu contraseña" : "Hola {$n}, este es tu acceso al portal");
        return $this->enviar($para, $nombre, $recuperar ? 'Cambia tu contraseña del portal — Tegia Legal' : 'Tu acceso al portal de clientes — Tegia Legal',
            $texto, $html, $this->cfg['responder_a'], $recuperar ? 'portal-recuperar' : 'portal-invitacion');
    }

    /** Código de 6 dígitos para entrar al portal. */
    public function portalCodigo(string $para, string $nombre, string $codigo): bool
    {
        $n = self::primerNombre($nombre);
        $texto = "Hola {$n}:\n\nTu código para entrar al portal de clientes de Tegia Legal es:\n\n{$codigo}\n\nVence en 10 minutos. Si no estabas entrando al portal, cambia tu contraseña y avísanos.\n\nEquipo Tegia Legal\n\n"
            . $this->pieTexto(self::MOTIVO_PORTAL);
        $html = $this->html('<p style="margin:0 0 14px">Tu código para entrar al portal de clientes es:</p>'
            . '<p style="margin:6px 0 18px;font-size:32px;letter-spacing:8px;font-weight:700;color:#111312;font-family:Menlo,Consolas,monospace">' . self::e($codigo) . '</p>'
            . '<p style="margin:0 0 14px">Vence en 10 minutos. Si no estabas entrando al portal, cambia tu contraseña y avísanos.</p>',
            self::MOTIVO_PORTAL, null, 'PORTAL DE CLIENTES', 'Tu código de ingreso');
        return $this->enviar($para, $nombre, "{$codigo} es tu código del portal — Tegia Legal", $texto, $html, $this->cfg['responder_a'], 'portal-codigo');
    }

    /** Aviso de novedad. No incluye el contenido (secreto profesional): solo invita a entrar al portal. */
    public function portalNovedad(string $para, string $nombre, string $caso, string $enlace): bool
    {
        $n = self::primerNombre($nombre);
        $texto = "Hola {$n}:\n\nHay una novedad en tu caso «{$caso}». Entra al portal para verla:\n\n{$enlace}\n\nEquipo Tegia Legal\n\n" . $this->pieTexto(self::MOTIVO_PORTAL);
        $html = $this->html('<p style="margin:0 0 14px">Hay una novedad en tu caso <strong>' . self::e($caso) . '</strong>. Por confidencialidad no la incluimos en el correo: entra al portal para verla.</p>'
            . '<p style="margin:8px 0 10px"><a href="' . self::e($enlace) . '" style="display:inline-block;background:#2a5c44;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:10px;font-weight:600">Ver mi caso</a></p>'
            . '<p style="margin:22px 0 0;color:#111312"><strong>Equipo Tegia Legal</strong></p>',
            self::MOTIVO_PORTAL, null, 'NOVEDAD EN TU CASO', "{$n}, hay una novedad en tu caso");
        return $this->enviar($para, $nombre, 'Novedad en tu caso — Tegia Legal', $texto, $html, $this->cfg['responder_a'], 'portal-novedad');
    }

    /** @param array<string,string> $cabeceras */
    private function enviar(string $para, string $paraNombre, string $asunto, string $texto, string $html, string $responderA, string $categoria,
        array $cabeceras = [], bool $medir = false): bool
    {
        $cuerpo = [
            'personalizations' => [['to' => [['email' => $para, 'name' => $paraNombre]]]],
            // Remitente técnico (buzón solo para envíos); el pie sigue mostrando 'remitente' (info@) y las respuestas van a responder_a.
            'from' => ['email' => $this->cfg['remitente_envio'] ?? $this->cfg['remitente'], 'name' => $this->cfg['remitente_nombre']],
            'reply_to' => ['email' => $responderA],
            'subject' => $asunto,
            'content' => [['type' => 'text/plain', 'value' => $texto], ['type' => 'text/html', 'value' => $html]],
            'categories' => [$categoria],
            'tracking_settings' => [
                'click_tracking' => ['enable' => $medir, 'enable_text' => false],
                'open_tracking' => ['enable' => $medir],
                'subscription_tracking' => ['enable' => false],
            ],
        ];
        if ($cabeceras) {
            $cuerpo['headers'] = $cabeceras;
        }
        try {
            [$estado] = ($this->transporte)(
                'https://api.sendgrid.com/v3/mail/send',
                ['Authorization: Bearer ' . ($this->cfg['sendgrid_clave'] ?? ''), 'Content-Type: application/json'],
                json_encode($cuerpo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            );
        } catch (\Throwable) {
            return false;
        }
        return $estado === 202;
    }

    /** @param array<int,string> $cabeceras @return array{0:int,1:string} */
    public static function enviarPorCurl(string $url, array $cabeceras, string $cuerpo): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $cuerpo, CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $respuesta = curl_exec($ch);
        $estado = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$estado, is_string($respuesta) ? $respuesta : ''];
    }

    private function pieTexto(string $motivo): string
    {
        return "—\nTEGIA LEGAL · Business Services\nwww.tegialegal.com\n"
            . "WhatsApp: {$this->cfg['telefono']} · Correo: {$this->cfg['remitente']}\n"
            . "LinkedIn · Instagram · Facebook: @tegialegal\n\n"
            . "{$motivo}\nPolítica de tratamiento de datos: {$this->cfg['url_politica']}\n";
    }

    /**
     * Plantilla común: barra verde, logo, etiqueta y título opcionales, contenido y pie.
     * Pie (rediseño 15/12/2026, sin recuadro de color): marca con la web debajo y los íconos de redes a la derecha,
     * WhatsApp y correo en columnas que se apilan en el celular, y debajo de la tarjeta la letra pequeña (motivo, política y baja).
     * Hecha con tablas y estilos en línea para que se vea igual en Gmail, Outlook y Apple Mail;
     * se lee completa aunque no carguen las imágenes.
     */
    private function html(string $contenido, string $motivo, ?string $enlaceBaja = null, ?string $etiqueta = null, ?string $titulo = null): string
    {
        $img = rtrim($this->cfg['url_imagenes'] ?? 'https://www.tegialegal.com/assets/img/correo', '/');
        $verde = '#2a5c44';
        $enlace = static fn(string $href, string $texto, string $extra = ''): string =>
            '<a href="' . self::e($href) . '" style="color:' . $verde . ';text-decoration:none;font-weight:600' . $extra . '">' . self::e($texto) . '</a>';
        $dato = static fn(string $etiqueta, string $valor): string =>
            '<div style="display:inline-block;vertical-align:top;width:172px;margin:0 0 14px">'
            . '<div style="font-size:10px;line-height:1.4;letter-spacing:1.5px;font-weight:700;color:#8a938f">' . $etiqueta . '</div>'
            . '<div style="font-size:13px;line-height:1.5;padding-top:3px">' . $valor . '</div></div>';
        $sep = '<span style="color:#c9d1cd">&nbsp;&nbsp;·&nbsp;&nbsp;</span>';
        $cabeza = ($etiqueta !== null ? '<p style="margin:0 0 6px;font-size:11px;letter-spacing:2px;font-weight:700;color:' . $verde . '">' . self::e($etiqueta) . '</p>' : '')
            . ($titulo !== null ? '<h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;font-weight:700;color:#111312">' . self::e($titulo) . '</h1>' : '');
        $red = static fn(string $href, string $nombre, string $archivo): string =>
            '<a href="' . self::e($href) . '" style="display:inline-block;margin-left:8px;text-decoration:none">'
            . '<img src="' . $img . '/' . $archivo . '" width="32" height="32" alt="' . $nombre . '" style="display:block;width:32px;height:32px;border:0;font-size:11px;color:' . $verde . '"></a>';
        $pie = '<tr><td style="padding:30px 32px 0"><div style="border-top:1px solid #dfe6e2;font-size:0;line-height:0">&nbsp;</div></td></tr>'
            . '<tr><td style="padding:22px 32px 4px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td valign="top">'
            . '<p style="margin:0;font-size:12px;letter-spacing:3px;font-weight:700;color:#111312">TEGIA LEGAL</p>'
            . '<p style="margin:3px 0 0;font-size:12px;line-height:1.5;color:#6f7673">Business Services</p>'
            . '<p style="margin:2px 0 0;font-size:13px;line-height:1.5">' . $enlace('https://www.tegialegal.com/', 'www.tegialegal.com') . '</p></td>'
            . '<td valign="top" align="right" style="white-space:nowrap">'
            . $red('https://www.linkedin.com/company/tegialegal/', 'LinkedIn', 'red-linkedin.png')
            . $red('https://instagram.com/tegialegal', 'Instagram', 'red-instagram.png')
            . $red('https://facebook.com/tegialegal', 'Facebook', 'red-facebook.png') . '</td>'
            . '</tr></table></td></tr>'
            . '<tr><td style="padding:16px 32px 14px">'
            . $dato('WHATSAPP', $enlace((string) ($this->cfg['whatsapp'] ?? 'https://wa.me/573046830354'), (string) $this->cfg['telefono']))
            . $dato('CORREO', $enlace('mailto:' . $this->cfg['remitente'], (string) $this->cfg['remitente']))
            . '</td></tr>';
        // clicktracking="off": SendGrid no reescribe el enlace de baja (debe funcionar siempre y sin rastreo).
        $letraPequena = self::e($motivo) . '<br>'
            . '<a href="' . self::e($this->cfg['url_politica']) . '" style="color:#6f7673;text-decoration:underline">Política de tratamiento de datos</a>'
            . ($enlaceBaja === null ? '' : $sep . '<a clicktracking="off" href="' . self::e($enlaceBaja) . '" style="color:#6f7673;text-decoration:underline">Darme de baja</a>');
        return '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:0;background:#f2f5f3">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f5f3"><tr><td align="center" style="padding:28px 12px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:14px;font-family:Montserrat,Arial,sans-serif;color:#111312">'
            . '<tr><td style="height:6px;background:' . $verde . ';border-radius:14px 14px 0 0;font-size:0;line-height:0">&nbsp;</td></tr>'
            . '<tr><td style="padding:26px 32px 18px"><img src="' . $img . '/logo-tegia-legal.png" width="190" alt="Tegia Legal" style="display:block;width:190px;height:auto;border:0;font-size:18px;letter-spacing:4px;color:#111312"></td></tr>'
            . '<tr><td style="padding:0 32px"><div style="border-top:1px solid #dfe6e2;font-size:0;line-height:0">&nbsp;</div></td></tr>'
            . '<tr><td style="padding:26px 32px 8px;font-size:15px;line-height:1.6;color:#3d4543">' . $cabeza . $contenido . '</td></tr>'
            . $pie . '</table>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;font-family:Montserrat,Arial,sans-serif">'
            . '<tr><td align="center" style="padding:18px 24px 0;font-size:11px;line-height:1.7;color:#8a938f">' . $letraPequena . '</td></tr></table>'
            . '</td></tr></table></body></html>';
    }

    /**
     * Primera frase del acuse. El diagnóstico revisa varias áreas, así que no nombra ninguna;
     * una consulta sí dice el tema elegido en el menú.
     * @return array{0:string,1:string} [texto plano, HTML]
     */
    public static function introAcuse(string $area): array
    {
        if ($area === Textos::DIAGNOSTICO) {
            return ['Recibimos tu solicitud de diagnóstico jurídico.', 'Recibimos tu solicitud de diagnóstico jurídico.'];
        }
        if ($area === 'Otro') {
            return ['Recibimos tu consulta.', 'Recibimos tu consulta.'];
        }
        $tema = str_starts_with($area, 'Plan ') ? 'el ' . $area : $area;
        return ["Recibimos tu consulta sobre {$tema}.", 'Recibimos tu consulta sobre <strong>' . self::e($tema) . '</strong>.'];
    }

    private static function primerNombre(string $nombre): string
    {
        return explode(' ', trim($nombre))[0] ?: $nombre;
    }

    public static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
