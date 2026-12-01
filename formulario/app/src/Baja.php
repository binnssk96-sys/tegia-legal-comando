<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Enlace de baja firmado: https://…/formulario/baja.php?c=<contacto>&f=<firma>.
 * La firma es un HMAC del id del contacto: nadie puede dar de baja a otra persona cambiando el número.
 */
final class Baja
{
    public function __construct(private string $secreto, private string $urlBaja)
    {
        if (strlen($secreto) < 32) {
            throw new \InvalidArgumentException('Secreto de baja demasiado corto');
        }
    }

    public function firma(int $contactoId): string
    {
        return substr(hash_hmac('sha256', 'baja|' . $contactoId, $this->secreto), 0, 32);
    }

    public function enlace(int $contactoId): string
    {
        return $this->urlBaja . '?c=' . $contactoId . '&f=' . $this->firma($contactoId);
    }

    public function valida(string $contacto, string $firma): ?int
    {
        if (!ctype_digit($contacto) || !preg_match('/^[0-9a-f]{32}$/', $firma)) {
            return null;
        }
        $id = (int) $contacto;
        return hash_equals($this->firma($id), $firma) ? $id : null;
    }

    /** Cabeceras para que Gmail, Yahoo y Outlook muestren "Cancelar suscripción" con un clic (RFC 8058). */
    public function cabeceras(int $contactoId, string $correoBaja): array
    {
        return [
            'List-Unsubscribe' => '<' . $this->enlace($contactoId) . '>, <mailto:' . $correoBaja . '?subject=Baja>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }
}
