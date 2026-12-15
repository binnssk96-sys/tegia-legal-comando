<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Textos de la secuencia para suscriptores (opción B, 01/12/2026).
 * BORRADORES: la secuencia no envía nada hasta que 'secuencia_activa' sea true en config.php,
 * después de que el usuario apruebe estos textos.
 */
final class Plantillas
{
    /** paso => [comercial, espera desde la confirmación, respeta horario] */
    public const PASOS = [
        'bienvenida'      => ['comercial' => false, 'espera' => 'PT0S', 'horario' => false],
        'guia'            => ['comercial' => false, 'espera' => 'PT12H', 'horario' => true],
        'como_trabajamos' => ['comercial' => true,  'espera' => 'P7D', 'horario' => true],
        'oferta'          => ['comercial' => true,  'espera' => 'P14D', 'horario' => true],
    ];

    /**
     * El primer párrafo es el saludo: va en la versión de texto plano; en HTML lo reemplaza el título.
     * @return array{etiqueta:string,titulo:string,asunto:string,parrafos:list<string>,boton:?array{0:string,1:string},boton2:?array{0:string,1:string}}
     */
    public static function paso(string $paso, string $nombre): array
    {
        $n = $nombre;
        return match ($paso) {
            'bienvenida' => [
                'etiqueta' => 'BIENVENIDA',
                'titulo' => "Hola {$n}, ya haces parte de Tegia Legal",
                'asunto' => 'Bienvenida a Tegia Legal',
                'parrafos' => [
                    "Hola {$n}:",
                    'Gracias por confirmar tu suscripción. Desde ahora te escribiremos con contenidos jurídicos prácticos para tu empresa: cambios normativos que te afectan, guías breves y novedades de Tegia Legal.',
                    'En unas horas te llegará nuestra primera guía práctica.',
                    'Si tienes una situación concreta, cuéntanos tu caso: el primer diagnóstico es sin costo.',
                ],
                'boton' => ['Solicitar diagnóstico gratuito', 'https://www.tegialegal.com/diagnostico/'],
                'boton2' => null,
            ],
            'guia' => [
                'etiqueta' => 'GUÍA PRÁCTICA',
                'titulo' => "{$n}, 5 puntos que tu empresa debe revisar por la Reforma Laboral",
                'asunto' => 'Guía práctica: 5 puntos que tu empresa debe revisar por la Reforma Laboral',
                'parrafos' => [
                    "Hola {$n}:",
                    'La Reforma Laboral (Ley 2466 de 2025) cambió reglas que aplican a todas las empresas. Estos son los cinco puntos que te recomendamos revisar primero:',
                    '1. Reglamento Interno de Trabajo: debe reflejar las nuevas reglas, en especial el debido proceso en los procesos disciplinarios.',
                    '2. Contratos: el contrato a término indefinido es la regla general y el contrato a término fijo tiene una nueva limitante en el tiempo.',
                    '3. Jornada: la reducción de la jornada máxima ya es oficial. Verifica que tus horarios y turnos estén al día.',
                    '4. Recargos: cambian el trabajo nocturno y el recargo por domingos y festivos, también de forma gradual. Revisa cómo los liquidas.',
                    '5. Manual de convivencia y protocolos: actualízalos para prevenir conflictos y responder bien ante un requerimiento del Ministerio de Trabajo.',
                    '¿Quieres que revisemos tu Reglamento Interno o tus contratos? Lo hacemos con alcance y precio claros desde el inicio.',
                ],
                'boton' => ['Hablemos de tu empresa', 'https://www.tegialegal.com/diagnostico/?area=Laboral%20y%20seguridad%20social'],
                'boton2' => null,
            ],
            'como_trabajamos' => [
                'etiqueta' => 'CÓMO TRABAJAMOS',
                'titulo' => "{$n}, un acompañamiento a la medida de tu empresa",
                'asunto' => 'Así trabajamos en Tegia Legal',
                'parrafos' => [
                    "Hola {$n}:",
                    'Cada empresa necesita un acompañamiento distinto. Por eso trabajamos de cuatro formas:',
                    '• Abogado de cabecera: un equipo legal externo que conoce tu empresa, con tarifa fija mensual.',
                    '• Proyectos puntuales: constituir una sociedad, registrar tu marca o actualizar tu reglamento, con alcance, tiempo y precio cerrados.',
                    '• Consultoría y conceptos: respuestas por escrito, claras y accionables, para decidir con seguridad.',
                    '• Cobro de cartera: recuperamos lo que te deben, primero con gestión prejurídica.',
                    'Nuestros clientes destacan lo mismo: respuestas claras, en lenguaje sencillo y con acompañamiento de principio a fin.',
                ],
                'boton' => ['Ver servicios y planes', 'https://www.tegialegal.com/#servicios'],
                'boton2' => null,
            ],
            'oferta' => [
                'etiqueta' => 'DIAGNÓSTICO SIN COSTO',
                'titulo' => "{$n}, cuéntanos qué te preocupa de tu empresa",
                'asunto' => 'Tu primer diagnóstico jurídico es sin costo',
                'parrafos' => [
                    "Hola {$n}:",
                    'Si hay algo en tu empresa que te preocupa (un contrato, un trabajador, un socio, tu marca o una cartera que no se recupera), cuéntanoslo.',
                    'Un abogado revisa tu caso sin costo y te responde en menos de 24 horas con una ruta clara de acción.',
                    'Puedes escribirnos por el formulario o directamente por WhatsApp.',
                ],
                'boton' => ['Solicitar diagnóstico gratuito', 'https://www.tegialegal.com/diagnostico/'],
                'boton2' => ['Escríbenos por WhatsApp', 'https://wa.me/573046830354'],
            ],
            default => throw new \InvalidArgumentException('Paso desconocido: ' . $paso),
        };
    }
}
