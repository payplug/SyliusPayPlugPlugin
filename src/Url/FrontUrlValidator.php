<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;

/**
 * Checks a front URL against the bases allowed for a channel: same scheme, host and port as a
 * base, and a path equal to the base path or under it on a segment boundary.
 */
final class FrontUrlValidator
{
    private const MAX_LENGTH = 2048;

    private const DEFAULT_PORTS = ['https' => 443, 'http' => 80];

    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1'];

    /**
     * @param array<string, list<string>> $allowedReturnUrls bases keyed by channel code
     */
    public function __construct(private array $allowedReturnUrls)
    {
    }

    /**
     * @throws InvalidFrontUrlException
     */
    public function assertAllowed(mixed $url, ?string $channelCode, string $field): string
    {
        if (!\is_string($url)) {
            throw new InvalidFrontUrlException($field, InvalidFrontUrlException::REASON_NOT_A_STRING);
        }

        $candidate = self::parse($url);
        if (null === $candidate || null !== $candidate['user']) {
            throw new InvalidFrontUrlException($field, InvalidFrontUrlException::REASON_INVALID_URL);
        }

        $bases = null !== $channelCode ? ($this->allowedReturnUrls[$channelCode] ?? []) : [];
        if ([] === $bases) {
            throw new InvalidFrontUrlException($field, InvalidFrontUrlException::REASON_NO_ALLOWLIST);
        }

        foreach ($bases as $base) {
            if ($this->matches($candidate, $base)) {
                return $url;
            }
        }

        throw new InvalidFrontUrlException($field, InvalidFrontUrlException::REASON_NOT_ALLOWED);
    }

    /**
     * Why a base cannot be allowed, as the end of a sentence starting with the base, or null when
     * it can.
     */
    public static function invalidBaseReason(string $base): ?string
    {
        return self::invalidParsedBaseReason(self::parse($base));
    }

    /**
     * @param array{scheme: string, host: string, port: int, path: string, user: ?string, query: ?string}|null $allowed
     */
    private static function invalidParsedBaseReason(?array $allowed): ?string
    {
        return match (true) {
            null === $allowed => 'is not an absolute http or https URL',
            null !== $allowed['user'] => 'must not contain user info',
            null !== $allowed['query'] => 'must not contain a query or a fragment',
            'http' === $allowed['scheme'] && !\in_array($allowed['host'], self::LOOPBACK_HOSTS, true) => 'must use https (http is only allowed for localhost and 127.0.0.1)',
            default => null,
        };
    }

    /**
     * @param array{scheme: string, host: string, port: int, path: string, user: ?string, query: ?string} $candidate
     */
    private function matches(array $candidate, string $base): bool
    {
        $allowed = self::parse($base);
        if (null === $allowed || null !== self::invalidParsedBaseReason($allowed)) {
            return false;
        }

        if (
            $candidate['scheme'] !== $allowed['scheme'] ||
            $candidate['host'] !== $allowed['host'] ||
            $candidate['port'] !== $allowed['port']
        ) {
            return false;
        }

        $basePath = rtrim($allowed['path'], '/') . '/';

        return str_starts_with($candidate['path'] . '/', $basePath);
    }

    /**
     * @return array{scheme: string, host: string, port: int, path: string, user: ?string, query: ?string}|null
     */
    private static function parse(string $url): ?array
    {
        $parts = self::hasForbiddenCharacters($url) ? false : parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = self::normaliseScheme($url, $parts['scheme']);
        $host = self::normaliseHost($parts['host']);
        $path = $parts['path'] ?? '';
        if (null === $scheme || null === $host || !self::isSafePath($path)) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $parts['port'] ?? self::DEFAULT_PORTS[$scheme],
            'path' => '' === $path ? '/' : $path,
            'user' => $parts['user'] ?? $parts['pass'] ?? null,
            'query' => $parts['query'] ?? $parts['fragment'] ?? null,
        ];
    }

    private static function hasForbiddenCharacters(string $url): bool
    {
        return '' === $url || \strlen($url) > self::MAX_LENGTH || 1 === preg_match('/[\x00-\x20\x7f\\\\]/', $url);
    }

    /**
     * @return 'https'|'http'|null
     */
    private static function normaliseScheme(string $url, string $scheme): ?string
    {
        $scheme = strtolower($scheme);
        if (!isset(self::DEFAULT_PORTS[$scheme]) || 0 !== stripos($url, $scheme . '://')) {
            return null;
        }

        return $scheme;
    }

    private static function normaliseHost(string $host): ?string
    {
        $ascii = 1 === preg_match('/[^\x21-\x7e]/', $host) ? self::toAscii($host) : $host;

        return null === $ascii || '' === $ascii ? null : strtolower($ascii);
    }

    private static function toAscii(string $host): ?string
    {
        $ascii = \function_exists('idn_to_ascii') ? idn_to_ascii($host, \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46) : false;

        return false === $ascii ? null : $ascii;
    }

    private static function isSafePath(string $path): bool
    {
        if (1 === preg_match('/%(2e|2f|5c)/i', $path)) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ('.' === $segment || '..' === $segment) {
                return false;
            }
        }

        return true;
    }
}
