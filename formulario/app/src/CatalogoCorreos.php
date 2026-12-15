<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Catálogo de las plantillas de correo automáticas, para verlas en el panel (CRM → Plantillas).
 * Las muestras se arman con la clase Correo real y datos de ejemplo, con un transporte que no envía nada:
 * lo que se ve es exactamente lo que sale.
 */
final class CatalogoCorreos
{
    /** grupo => [título, explicación] */
    public const GRUPOS = [
        'sitio' => ['Formularios y secuencias del sitio', 'Correos automáticos para personas que llegan por tegialegal.com. Salen desde info@tegialegal.com.'],
        'servicio' => ['Avisos de servicio', 'Correos de funcionamiento del portal de clientes y del panel. No son marketing.'],
    ];

    /** clave => [grupo, nombre, cuándo sale, para quién] */
    public const PLANTILLAS = [
        'acuse' => ['sitio', 'Acuse de recibo del formulario', 'Al instante, cuando alguien envía el formulario de diagnóstico o de consulta.', 'La persona que escribió'],
        'aviso' => ['sitio', 'Aviso interno de consulta nueva', 'Al instante, con cada formulario recibido.', 'El equipo de Tegia Legal'],
        'confirmacion' => ['sitio', 'Secuencia 1/5 · Confirma tu suscripción', 'Al instante, si marcó la casilla «Quiero recibir contenidos e invitaciones por correo».', 'La persona que marcó la casilla'],
        'bienvenida' => ['sitio', 'Secuencia 2/5 · Bienvenida', 'Cuando confirma su correo.', 'Suscriptores confirmados'],
        'guia' => ['sitio', 'Secuencia 3/5 · Guía práctica', '12 horas después de confirmar, en horario hábil.', 'Suscriptores confirmados'],
        'como_trabajamos' => ['sitio', 'Secuencia 4/5 · Cómo trabajamos', '7 días después de confirmar, en horario hábil.', 'Suscriptores confirmados'],
        'oferta' => ['sitio', 'Secuencia 5/5 · Oferta', '14 días después de confirmar, en horario hábil.', 'Suscriptores confirmados'],
        'portal_enlace' => ['servicio', 'Portal: acceso para un cliente', 'Cuando le das acceso al portal a un cliente o le reenvías el enlace.', 'El cliente'],
        'portal_codigo' => ['servicio', 'Portal: código de ingreso', 'Cada vez que un cliente entra al portal.', 'El cliente'],
        'portal_novedad' => ['servicio', 'Portal: novedad en el caso', 'Cuando avisas al cliente de una actuación visible.', 'El cliente'],
        'panel_enlace' => ['servicio', 'Panel: invitación al equipo', 'Cuando invitas a alguien al panel.', 'La persona invitada'],
        'panel_acceso' => ['servicio', 'Panel: cambió tu acceso', 'Cuando alguien vincula otro celular o cambia su contraseña.', 'La persona del equipo'],
        'panel_bandeja' => ['servicio', 'Panel: borradores por revisar', 'Una vez al día, si hay borradores de los agentes en Aprobaciones.', 'La administradora'],
    ];

    /** Pasos de la secuencia del sitio, en orden, con la clave de su plantilla. */
    public const SECUENCIA = ['confirmacion' => 'Al marcar la casilla', 'bienvenida' => 'Al confirmar', 'guia' => '12 horas después',
        'como_trabajamos' => 'Día 7', 'oferta' => 'Día 14'];

    public function __construct(private array $cfg)
    {
    }

    /**
     * Arma la plantilla con datos de ejemplo, sin enviar nada.
     * @return array{asunto:string,texto:string,html:string,desde:string}|null
     */
    public function muestra(string $clave): ?array
    {
        if (!isset(self::PLANTILLAS[$clave])) {
            return null;
        }
        $capturado = null;
        $c = new Correo($this->cfg, static function (string $url, array $cab, string $cuerpo) use (&$capturado): array {
            $capturado = json_decode($cuerpo, true);
            return [202, ''];
        });
        $para = 'ejemplo@correo.com';
        $panel = rtrim((string) ($this->cfg['url_panel'] ?? 'https://www.tegialegal.com/panel/'), '/') . '/';
        $portal = 'https://www.tegialegal.com/portal/';
        match ($clave) {
            'acuse' => $c->acuse(['nombre' => 'Laura Gómez', 'correo' => $para, 'area' => Textos::DIAGNOSTICO]),
            'aviso' => $c->aviso(['id' => 123, 'nombre' => 'Laura Gómez (ejemplo)', 'correo' => $para, 'telefono' => '300 000 0000', 'area' => Textos::DIAGNOSTICO,
                'relato' => '(Aquí va el relato que escribió la persona.)', 'correos' => true, 'whatsapp' => false, 'fecha' => '15/12/2026 09:30']),
            'confirmacion' => $c->confirmacion(['nombre' => 'Laura Gómez', 'correo' => $para, 'token' => 'ejemplo']),
            'bienvenida', 'guia', 'como_trabajamos', 'oferta' => $c->secuencia(['contacto_id' => 0, 'nombre' => 'Laura Gómez', 'correo' => $para, 'paso' => $clave],
                'https://www.tegialegal.com/baja', []),
            'portal_enlace' => $c->portalEnlace($para, 'Laura Gómez', 'Empresa de ejemplo S.A.S.', $portal, '22/12/2026'),
            'portal_codigo' => $c->portalCodigo($para, 'Laura Gómez', '123456'),
            'portal_novedad' => $c->portalNovedad($para, 'Laura Gómez', 'Caso de ejemplo', $portal),
            'panel_enlace' => $c->enlacePanel($para, 'Laura', $panel, '16/12/2026 09:30'),
            'panel_acceso' => $c->avisoAcceso($para, 'Laura', '15/12/2026 09:30', false),
            'panel_bandeja' => $c->avisoBandeja($para, 'Laura', 3, $panel . '?vista=aprobaciones'),
        };
        if (!is_array($capturado)) {
            return null;
        }
        $partes = array_column((array) ($capturado['content'] ?? []), 'value', 'type');
        return ['asunto' => (string) ($capturado['subject'] ?? ''), 'texto' => (string) ($partes['text/plain'] ?? ''),
            'html' => (string) ($partes['text/html'] ?? ''), 'desde' => (string) ($capturado['from']['email'] ?? '')];
    }
}
