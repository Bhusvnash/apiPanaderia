<?php

declare(strict_types=1);

namespace App\Core;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT as FirebaseJwt;
use Firebase\JWT\Key;

final class Jwt
{
    public const ALGORITMO = 'HS256';
    public const LONGITUD_MINIMA_SECRETO = 32;

    /**
     * Emite un JWT HS256 con claims sub, rol, iat y exp.
     *
     * @return array{token: string, expira_en: string}
     */
    public static function emitir(int $usuarioId, string $rol): array
    {
        $secreto = self::obtenerSecreto();
        $ttlHoras = (int) Env::get('JWT_TTL_HORAS', 8);
        if ($ttlHoras <= 0) {
            $ttlHoras = 8;
        }

        $ahora = time();
        $exp = $ahora + ($ttlHoras * 3600);

        $payload = [
            'sub' => $usuarioId,
            'rol' => $rol,
            'iat' => $ahora,
            'exp' => $exp,
        ];

        $token = FirebaseJwt::encode($payload, $secreto, self::ALGORITMO);

        return [
            'token' => $token,
            'expira_en' => date('Y-m-d H:i:s', $exp),
        ];
    }

    /**
     * Verifica firma HS256, algoritmo exacto y expiración del token.
     *
     * @return array<string, mixed>
     */
    public static function verificar(string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }

        self::validarCabeceraHs256($token);
        $secreto = self::obtenerSecreto();

        try {
            $decoded = FirebaseJwt::decode($token, new Key($secreto, self::ALGORITMO));
        } catch (ExpiredException) {
            throw new HttpError(401, 'TOKEN_VENCIDO', 'El token ha expirado.');
        } catch (\Throwable) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }

        $claims = (array) $decoded;
        if (!isset($claims['sub']) || !is_numeric($claims['sub']) || (int) $claims['sub'] <= 0) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }

        return $claims;
    }

    private static function validarCabeceraHs256(string $token): void
    {
        $partes = explode('.', $token);
        if (count($partes) !== 3) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }

        $headerJson = self::base64UrlDecode($partes[0]);
        if ($headerJson === null) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }

        try {
            $header = json_decode($headerJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }

        if (!is_array($header) || ($header['alg'] ?? null) !== self::ALGORITMO) {
            throw new HttpError(401, 'TOKEN_INVALIDO', 'Token inválido.');
        }
    }

    private static function obtenerSecreto(): string
    {
        $secreto = Env::requerir('JWT_SECRET');
        if (strlen($secreto) < self::LONGITUD_MINIMA_SECRETO) {
            throw new \RuntimeException('JWT_SECRET debe tener al menos 32 caracteres.');
        }

        return $secreto;
    }

    private static function base64UrlDecode(string $datos): ?string
    {
        $resto = strlen($datos) % 4;
        if ($resto > 0) {
            $datos .= str_repeat('=', 4 - $resto);
        }

        $decodificado = base64_decode(strtr($datos, '-_', '+/'), true);
        return $decodificado === false ? null : $decodificado;
    }
}
