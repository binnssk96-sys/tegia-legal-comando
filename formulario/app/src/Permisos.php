<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Roles y permisos del centro de comandos.
 * - admin (cuenta madre): todo, incluido el equipo y la bitácora.
 * - equipo: ve los clientes y casos que tiene asignados, más lo que le den estos permisos.
 *   Con "aprobar" aprueba y envía como la administradora, pero no invita, no cambia permisos ni crea llaves de agentes.
 */
final class Permisos
{
    public const LISTA = [
        'todos_clientes' => 'Ver todos los clientes y casos (sin esto, solo los que tiene asignados)',
        'facturacion' => 'Ver y registrar cuentas de cobro y pagos',
        'consultas' => 'Ver las consultas del sitio web y los suscriptores',
        'prospeccion' => 'CRM: empresas, flujos de correo, envíos, seguimientos y analíticas',
        'aprobar' => 'Aprobar como la administradora: flujos y envíos del CRM, borradores de los agentes y ver la actividad (en las secciones que tenga). No puede dar accesos al panel ni llaves a los agentes.',
    ];

    public static function esAdmin(array $u): bool
    {
        return ($u['rol'] ?? '') === 'admin';
    }

    /** Aprobar flujos, envíos y borradores, y ver la actividad. Nunca incluye dar accesos (equipo, llaves de agentes): eso es solo de la administradora. */
    public static function puedeAprobar(array $u): bool
    {
        return self::esAdmin($u) || in_array('aprobar', explode(',', (string) ($u['permisos'] ?? '')), true);
    }

    public static function tiene(array $u, string $permiso): bool
    {
        return self::esAdmin($u) || in_array($permiso, explode(',', (string) ($u['permisos'] ?? '')), true);
    }

    /** @param array<int,string> $lista */
    public static function normalizar(array $lista): string
    {
        return implode(',', array_values(array_intersect(array_keys(self::LISTA), array_map('strval', $lista))));
    }
}
