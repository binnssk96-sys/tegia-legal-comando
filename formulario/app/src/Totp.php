<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/** Códigos de verificación en dos pasos (TOTP, RFC 6238): 6 dígitos que cambian cada 30 segundos. */
final class Totp
{
    private const ALFABETO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function nuevoSecreto(): string
    {
        return self::base32(random_bytes(20));
    }

    public static function paso(int $ts): int
    {
        return intdiv($ts, 30);
    }

    public static function codigo(string $secreto, int $paso): string
    {
        $h = hash_hmac('sha1', pack('J', $paso), self::desdeBase32($secreto), true);
        $o = ord($h[19]) & 0x0f;
        $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string) ($n % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Acepta el código del paso actual o de uno vecino (desfase de reloj), pero nunca uno ya usado.
     * @return ?int el paso que coincidió (se guarda para impedir reutilizar el código), o null
     */
    public static function verificar(string $secreto, string $codigo, int $ts, ?int $ultimoPaso): ?int
    {
        $codigo = preg_replace('/\s+/', '', $codigo) ?? '';
        if (!preg_match('/^\d{6}$/', $codigo)) {
            return null;
        }
        $actual = self::paso($ts);
        foreach ([$actual, $actual - 1, $actual + 1] as $p) {
            if (($ultimoPaso === null || $p > $ultimoPaso) && hash_equals(self::codigo($secreto, $p), $codigo)) {
                return $p;
            }
        }
        return null;
    }

    /** Dirección otpauth:// que leen las apps de verificación (se muestra como código QR). */
    public static function uri(string $secreto, string $cuenta, string $emisor = 'Tegia Legal'): string
    {
        return 'otpauth://totp/' . rawurlencode($emisor . ':' . $cuenta) . '?secret=' . $secreto
            . '&issuer=' . rawurlencode($emisor) . '&algorithm=SHA1&digits=6&period=30';
    }

    public static function base32(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $g) {
            $out .= self::ALFABETO[bindec(str_pad($g, 5, '0'))];
        }
        return $out;
    }

    public static function desdeBase32(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[\s=]+/', '', $b32) ?? '');
        $bits = '';
        foreach (str_split($b32) as $c) {
            $i = strpos(self::ALFABETO, $c);
            if ($i === false) {
                throw new \InvalidArgumentException('Secreto TOTP inválido');
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
