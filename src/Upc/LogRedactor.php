<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Upc;

/**
 * Keeps credentials (card tokens, bearer tokens, secrets) out of the log context of API calls.
 */
final class LogRedactor
{
    private const REDACTED = '[REDACTED]';

    private const SECRET_KEYS = [
        'hftoken',
        'authorization',
        'access_token',
        'refresh_token',
        'client_secret',
        'secret_key',
        'password',
    ];

    /**
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    public static function redact(array $context): array
    {
        foreach ($context as $key => $value) {
            if (self::isSecret($key)) {
                $context[$key] = self::REDACTED;
            } elseif (\is_array($value)) {
                $context[$key] = self::redact($value);
            }
        }

        return $context;
    }

    /**
     * Masks, in a text derived from a request (its response body, a transport error), the secret
     * values that request carried.
     *
     * @param array<array-key, mixed> $request
     */
    public static function maskValuesOf(array $request, string $text): string
    {
        foreach (self::secretValues($request) as $secret) {
            $jsonEscaped = \trim((string) \json_encode($secret), '"');
            $text = \str_replace([$secret, $jsonEscaped], self::REDACTED, $text);
        }

        return $text;
    }

    /**
     * @param array<array-key, mixed> $context
     *
     * @return list<non-empty-string>
     */
    private static function secretValues(array $context): array
    {
        $values = [];
        foreach ($context as $key => $value) {
            if (\is_array($value)) {
                $values = [...$values, ...self::secretValues($value)];
            } elseif (\is_string($value) && self::isSecret($key)) {
                $values[] = (string) \preg_replace('/^Bearer\s+/i', '', $value);
            }
        }

        return \array_values(\array_filter($values, static fn (string $value): bool => '' !== $value));
    }

    private static function isSecret(int|string $key): bool
    {
        return \in_array(\strtolower((string) $key), self::SECRET_KEYS, true);
    }
}
