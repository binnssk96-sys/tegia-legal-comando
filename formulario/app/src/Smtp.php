<?php
declare(strict_types=1);

namespace Tegia\Formulario;

/**
 * Envío por SMTP (correo de Hostinger) en lugar de la API de SendGrid.
 *
 * `Correo` arma cada mensaje con la forma del cuerpo de SendGrid (personalizations, from, reply_to, subject,
 * content, headers…) y se lo pasa a un "transporte". Este transporte convierte ese mismo cuerpo en un mensaje
 * MIME (texto + HTML, UTF-8) y lo entrega por SMTP con TLS y usuario/contraseña. Así las plantillas no cambian
 * y se puede volver a SendGrid cambiando solo `envio` en config.php.
 *
 * Lo que SendGrid hacía y aquí no aplica: medición de aperturas y clics (tracking_settings se ignora) y
 * las categorías (se ignoran).
 */
final class Smtp
{
    /** @var callable():array{0:callable(string):void,1:callable():string,2:callable():void} */
    private $abrir;

    /** Motivo del último fallo (respuesta del servidor, sin claves), para diagnóstico. */
    public ?string $ultimoError = null;

    /**
     * @param array{smtp_servidor:string,smtp_puerto:int,smtp_usuario:string,smtp_clave:string} $cfg
     * @param null|callable():array{0:callable(string):void,1:callable():string,2:callable():void} $abrir
     *        Devuelve [escribir, leerLinea, cerrar]. Por defecto abre una conexión TLS real (las pruebas pasan una falsa).
     */
    public function __construct(private array $cfg, ?callable $abrir = null)
    {
        $this->abrir = $abrir ?? fn(): array => $this->conectar();
    }

    /** Transporte compatible con Correo: devuelve [202, ''] si el servidor aceptó el mensaje. */
    public function transporte(): callable
    {
        return function (string $url, array $cabeceras, string $cuerpo): array {
            $c = json_decode($cuerpo, true, 512, JSON_THROW_ON_ERROR);
            // 'message_id' es propio (no de SendGrid): la prospección guarda el Message-ID para cruzar respuestas.
            $m = self::mensaje($c, null, isset($c['message_id']) && preg_match('/^[a-f0-9]{16,64}$/', (string) $c['message_id']) === 1 ? (string) $c['message_id'] : null);
            return $this->entregar($m['de'], $m['para'], $m['datos'], $m['copias']);
        };
    }

    /**
     * Convierte el cuerpo con forma de SendGrid en un mensaje MIME listo para DATA.
     * @param array<string,mixed> $c
     * @return array{de:string,para:string,datos:string,copias:list<string>}
     */
    public static function mensaje(array $c, ?string $ahora = null, ?string $id = null): array
    {
        $para = $c['personalizations'][0]['to'][0];
        $de = $c['from'];
        $dominio = substr((string) strrchr($de['email'], '@'), 1) ?: 'localhost';
        $texto = '';
        $html = '';
        foreach ($c['content'] as $parte) {
            if ($parte['type'] === 'text/plain') {
                $texto = $parte['value'];
            } elseif ($parte['type'] === 'text/html') {
                // Atributo propio de SendGrid para no rastrear un enlace: sin SendGrid sobra.
                $html = str_replace(' clicktracking="off"', '', $parte['value']);
            }
        }
        $limite = '=_tegia_' . bin2hex(random_bytes(12));
        $h = [
            'Date' => $ahora ?? date(DATE_RFC2822),
            'From' => self::direccion($de['email'], $de['name'] ?? ''),
            'To' => self::direccion($para['email'], $para['name'] ?? ''),
            'Subject' => self::encabezado($c['subject']),
            'Message-ID' => '<' . ($id ?? bin2hex(random_bytes(16))) . '@' . $dominio . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'multipart/alternative; boundary="' . $limite . '"',
        ];
        if (!empty($c['reply_to']['email'])) {
            $h['Reply-To'] = self::direccion($c['reply_to']['email'], '');
        }
        foreach ($c['headers'] ?? [] as $k => $v) {
            if (preg_match('/^[A-Za-z0-9-]+$/', (string) $k) === 1 && !isset($h[$k])) {
                $h[$k] = self::limpio((string) $v);
            }
        }
        $datos = '';
        foreach ($h as $k => $v) {
            $datos .= "{$k}: {$v}\r\n";
        }
        $datos .= "\r\n";
        foreach (['text/plain' => $texto, 'text/html' => $html] as $tipo => $valor) {
            $datos .= "--{$limite}\r\nContent-Type: {$tipo}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . rtrim(chunk_split(base64_encode($valor), 76, "\r\n")) . "\r\n";
        }
        $datos .= "--{$limite}--\r\n";
        // Copias ocultas (personalizations[0].bcc): van en RCPT TO, nunca en los encabezados.
        $copias = [];
        foreach ($c['personalizations'][0]['bcc'] ?? [] as $b) {
            $e = (string) ($b['email'] ?? '');
            if (filter_var($e, FILTER_VALIDATE_EMAIL) !== false && strcasecmp($e, (string) $para['email']) !== 0) {
                $copias[] = $e;
            }
        }
        return ['de' => $de['email'], 'para' => $para['email'], 'datos' => $datos, 'copias' => array_values(array_unique($copias))];
    }

    /** @return array{0:int,1:string} */
    private function entregar(string $de, string $para, string $datos, array $copias = []): array
    {
        foreach ([$de, $para] as $d) {
            if (filter_var($d, FILTER_VALIDATE_EMAIL) === false) {
                return [0, 'direccion_invalida'];
            }
        }
        try {
            [$escribir, $leer, $cerrar] = ($this->abrir)();
        } catch (\Throwable $e) {
            $this->ultimoError = $e->getMessage();
            return [0, $e->getMessage()];
        }
        try {
            $paso = function (?string $orden, int $espera) use ($escribir, $leer): void {
                if ($orden !== null) {
                    $escribir($orden . "\r\n");
                }
                [$codigo, $texto] = self::respuesta($leer);
                if ($codigo !== $espera) {
                    throw new \RuntimeException("smtp {$codigo}: " . mb_substr($texto, 0, 120));
                }
            };
            $paso(null, 220);
            $paso('EHLO ' . (substr((string) strrchr($de, '@'), 1) ?: 'localhost'), 250);
            $paso('AUTH LOGIN', 334);
            $paso(base64_encode($this->cfg['smtp_usuario']), 334);
            $paso(base64_encode($this->cfg['smtp_clave']), 235);
            $paso("MAIL FROM:<{$de}>", 250);
            $paso("RCPT TO:<{$para}>", 250);
            foreach ($copias as $copia) {
                // Si el servidor rechaza una copia, el correo principal sale igual.
                $escribir("RCPT TO:<{$copia}>\r\n");
                self::respuesta($leer);
            }
            $paso('DATA', 354);
            // Relleno de puntos (RFC 5321 §4.5.2): una línea que empieza con "." lleva otro ".".
            $escribir(preg_replace('/^\./m', '..', $datos) . ".\r\n");
            $paso(null, 250);
            $escribir("QUIT\r\n");
            return [202, ''];
        } catch (\Throwable $e) {
            $this->ultimoError = $e->getMessage();
            return [0, $e->getMessage()];
        } finally {
            $cerrar();
        }
    }

    /** Comprueba usuario y contraseña sin enviar nada: true si el servidor acepta el inicio de sesión. */
    public function probarAcceso(): bool
    {
        try {
            [$escribir, $leer, $cerrar] = ($this->abrir)();
        } catch (\Throwable $e) {
            $this->ultimoError = $e->getMessage();
            return false;
        }
        try {
            $esperados = [[null, 220], ['EHLO tegialegal.com', 250], ['AUTH LOGIN', 334],
                [base64_encode($this->cfg['smtp_usuario']), 334], [base64_encode($this->cfg['smtp_clave']), 235]];
            foreach ($esperados as [$orden, $espera]) {
                if ($orden !== null) {
                    $escribir($orden . "\r\n");
                }
                [$codigo, $texto] = self::respuesta($leer);
                if ($codigo !== $espera) {
                    $this->ultimoError = "smtp {$codigo}: " . mb_substr($texto, 0, 120);
                    return false;
                }
            }
            $escribir("QUIT\r\n");
            return true;
        } finally {
            $cerrar();
        }
    }

    /** Lee una respuesta (posiblemente de varias líneas "250-…") y devuelve [código, texto]. */
    private static function respuesta(callable $leer): array
    {
        $texto = '';
        do {
            $linea = $leer();
            if ($linea === '') {
                return [0, 'sin_respuesta'];
            }
            $texto .= $linea;
        } while (strlen($linea) >= 4 && $linea[3] === '-');
        return [(int) substr($linea, 0, 3), trim($texto)];
    }

    /** @return array{0:callable(string):void,1:callable():string,2:callable():void} */
    private function conectar(): array
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $s = @stream_socket_client(
            'ssl://' . $this->cfg['smtp_servidor'] . ':' . (int) $this->cfg['smtp_puerto'],
            $num, $err, 15, STREAM_CLIENT_CONNECT, $ctx
        );
        if ($s === false) {
            throw new \RuntimeException('smtp_conexion');
        }
        stream_set_timeout($s, 20);
        return [
            static function (string $d) use ($s): void { fwrite($s, $d); },
            static fn(): string => (string) fgets($s, 1024),
            static function () use ($s): void { fclose($s); },
        ];
    }

    private static function direccion(string $correo, string $nombre): string
    {
        $correo = self::limpio($correo);
        return $nombre === '' ? "<{$correo}>" : self::encabezado($nombre) . " <{$correo}>";
    }

    /** Texto de cabecera: ASCII tal cual; con tildes u otros caracteres, codificado en UTF-8 (RFC 2047). */
    private static function encabezado(string $v): string
    {
        $v = self::limpio($v);
        if (preg_match('/^[\x20-\x7E]*$/', $v) === 1 && !str_contains($v, '=?')) {
            return $v;
        }
        // Trozos de hasta 45 bytes sin partir caracteres, para no pasar de 76 columnas por palabra codificada.
        $trozos = [];
        $actual = '';
        foreach (mb_str_split($v) as $car) {
            if (strlen($actual . $car) > 45) {
                $trozos[] = $actual;
                $actual = '';
            }
            $actual .= $car;
        }
        $trozos[] = $actual;
        return implode("\r\n ", array_map(static fn(string $t): string => '=?UTF-8?B?' . base64_encode($t) . '?=', $trozos));
    }

    /** Quita saltos de línea: impide inyectar cabeceras. */
    private static function limpio(string $v): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $v));
    }
}
