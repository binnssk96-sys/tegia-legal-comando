<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Roles y permisos del centro de comandos.
 * - admin (cuenta madre): todo, incluido el equipo y la bitácora.
 * - equipo: ve los clientes y casos que tiene asignados, más lo que le den estos permisos.
 */
final class Permisos
{
    public const LISTA = [
        'todos_clientes' => 'Ver todos los clientes y casos (sin esto, solo los que tiene asignados)',
        'facturacion' => 'Ver y registrar cuentas de cobro y pagos',
        'consultas' => 'Ver las consultas del sitio web y los suscriptores',
        'prospeccion' => 'Prospección: bases de la Cámara, tandas, seguimientos e historial por correo',
    ];

    public static function esAdmin(array $u): bool
    {
        return ($u['rol'] ?? '') === 'admin';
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
