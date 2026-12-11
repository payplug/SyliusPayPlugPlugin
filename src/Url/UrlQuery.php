<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

final class UrlQuery
{
    /**
     * Adds the parameters to the query of the URL, before its fragment.
     *
     * @param array<string, string> $parameters
     */
    public static function append(string $url, array $parameters): string
    {
        $fragment = '';
        $hashPosition = strpos($url, '#');
        if (false !== $hashPosition) {
            $fragment = substr($url, $hashPosition);
            $url = substr($url, 0, $hashPosition);
        }

        $separator = match (true) {
            !str_contains($url, '?') => '?',
            str_ends_with($url, '?') || str_ends_with($url, '&') => '',
            default => '&',
        };

        return $url . $separator . http_build_query($parameters) . $fragment;
    }
}
