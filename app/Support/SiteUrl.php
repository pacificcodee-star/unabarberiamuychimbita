<?php

namespace App\Support;

/**
 * Enlaces del sitio que ve el cliente (bot, avisos y encuestas).
 * Siempre salen con el dominio oficial, sin importar el host de la petición ni APP_URL.
 */
final class SiteUrl
{
    public const DEFAULT = 'https://unabarberiamuychimbita.tech';

    public static function base(): string
    {
        return rtrim((string) (config('sitio.public_url') ?: self::DEFAULT), '/');
    }

    public static function root(): string
    {
        return self::base().'/';
    }

    public static function route(string $name, mixed $parameters = [], bool $absolute = true): string
    {
        $path = route($name, $parameters, false);

        return $absolute ? self::base().$path : $path;
    }

    /** Corrige enlaces del propio sitio que la IA escriba con otro esquema, www o dominio. */
    public static function canonicalize(string $text): string
    {
        $text = (string) preg_replace_callback(
            '~https?://[^\s<>()"\']+~iu',
            fn (array $match): string => self::replaceUrl($match[0]),
            $text,
        );

        return (string) preg_replace_callback(
            '~(?<![a-z0-9@./-])(?:www\.)?unabarberiamuychimbita\.tech(?::\d+)?(?:[/?#][^\s<>()"\']*)?~iu',
            fn (array $match): string => self::base().self::pathFrom($match[0], bare: true),
            $text,
        );
    }

    private static function replaceUrl(string $url): string
    {
        $trailing = '';
        while ($url !== '' && str_contains('.,;:!?', substr($url, -1))) {
            $trailing = substr($url, -1).$trailing;
            $url = substr($url, 0, -1);
        }

        $parts = parse_url(str_contains($url, '://') ? $url : 'https://'.$url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($host, [
            'unabarberiamuychimbita.tech',
            'www.unabarberiamuychimbita.tech',
            'localhost',
            '127.0.0.1',
            '0.0.0.0',
            'web',
        ], true)) {
            return $url.$trailing;
        }

        return self::base().self::pathFrom($url).$trailing;
    }

    private static function pathFrom(string $url, bool $bare = false): string
    {
        if ($bare && ! str_contains($url, '://')) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);
        $path = (string) ($parts['path'] ?? '');
        $path = $path === '' ? '' : '/'.ltrim($path, '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $path.$query.$fragment;
    }
}
