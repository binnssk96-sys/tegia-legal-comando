<?php
declare(strict_types=1);

namespace Tegia\Formulario;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Horario permitido para comunicaciones (Ley 2300 de 2023, numeral 11 de la política):
 * lunes a viernes 7:00–19:00 y sábados 8:00–15:00, hora de Colombia; nunca domingos ni festivos.
 * Los festivos se calculan para cualquier año (Ley 51 de 1983 "Emiliani" y fechas de Semana Santa).
 */
final class Calendario
{
    public const ZONA = 'America/Bogota';

    /** @return list<string> fechas 'Y-m-d' de los festivos de Colombia en ese año */
    public static function festivos(int $anio): array
    {
        $z = new DateTimeZone(self::ZONA);
        $f = static fn(int $m, int $d): DateTimeImmutable => new DateTimeImmutable(sprintf('%04d-%02d-%02d', $anio, $m, $d), $z);
        $lunes = static function (DateTimeImmutable $d): DateTimeImmutable {
            $dow = (int) $d->format('N');
            return $dow === 1 ? $d : $d->modify('next monday');
        };
        $pascua = self::pascua($anio, $z);

        $dias = [
            // Fijos
            $f(1, 1), $f(5, 1), $f(7, 20), $f(8, 7), $f(12, 8), $f(12, 25),
            // Ley Emiliani: se pasan al lunes siguiente
            $lunes($f(1, 6)), $lunes($f(3, 19)), $lunes($f(6, 29)), $lunes($f(8, 15)),
            $lunes($f(10, 12)), $lunes($f(11, 1)), $lunes($f(11, 11)),
            // Semana Santa y fiestas móviles
            $pascua->modify('-3 days'),            // Jueves Santo
            $pascua->modify('-2 days'),            // Viernes Santo
            $pascua->modify('+43 days'),           // Ascensión (lunes)
            $pascua->modify('+64 days'),           // Corpus Christi (lunes)
            $pascua->modify('+71 days'),           // Sagrado Corazón (lunes)
        ];
        $out = array_map(static fn(DateTimeImmutable $d): string => $d->format('Y-m-d'), $dias);
        sort($out);
        return array_values(array_unique($out));
    }

    /** Domingo de Pascua (algoritmo gregoriano anónimo). */
    private static function pascua(int $a, DateTimeZone $z): DateTimeImmutable
    {
        $b = intdiv($a, 100); $c = $a % 100; $d = intdiv($b, 4); $e = $b % 4;
        $g = intdiv(8 * $b + 13, 25); $h = (19 * ($a % 19) + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv(($a % 19) + 11 * $h + 19 * $l, 433);
        $mes = intdiv($h + $l - 7 * $m + 90, 25); $dia = ($h + $l - 7 * $m + 33 * $mes + 19) % 32;
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $a, $mes, $dia), $z);
    }

    /** ¿Se puede enviar en este instante? */
    public static function permitido(DateTimeImmutable $instante): bool
    {
        $l = $instante->setTimezone(new DateTimeZone(self::ZONA));
        if (in_array($l->format('Y-m-d'), self::festivos((int) $l->format('Y')), true)) {
            return false;
        }
        [$ini, $fin] = self::ventana((int) $l->format('N'));
        if ($ini === null) {
            return false;
        }
        $min = (int) $l->format('G') * 60 + (int) $l->format('i');
        return $min >= $ini && $min < $fin;
    }

    /** El primer instante permitido igual o posterior al dado (se devuelve en UTC). */
    public static function siguientePermitido(DateTimeImmutable $instante): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        if (self::permitido($instante)) {
            return $instante->setTimezone($utc);
        }
        $z = new DateTimeZone(self::ZONA);
        $l = $instante->setTimezone($z);
        for ($n = 0; $n < 20; $n++) {
            $dia = $l->modify("+{$n} days");
            if (in_array($dia->format('Y-m-d'), self::festivos((int) $dia->format('Y')), true)) {
                continue;
            }
            [$ini, $fin] = self::ventana((int) $dia->format('N'));
            if ($ini === null) {
                continue;
            }
            $apertura = $dia->setTime(intdiv($ini, 60), $ini % 60);
            if ($n === 0 && $l >= $dia->setTime(intdiv($fin, 60), $fin % 60)) {
                continue;                                   // hoy ya cerró
            }
            return ($n === 0 && $l > $apertura ? $l : $apertura)->setTimezone($utc);
        }
        throw new \RuntimeException('No se encontró un horario permitido en 20 días');
    }

    /** @return array{0:?int,1:?int} minutos de apertura y cierre según el día (1 = lunes … 7 = domingo) */
    private static function ventana(int $dow): array
    {
        return match (true) {
            $dow <= 5 => [7 * 60, 19 * 60],
            $dow === 6 => [8 * 60, 15 * 60],
            default => [null, null],
        };
    }
}
