<?php

declare(strict_types=1);

namespace WebDomains;

/** The endings under which people buy domains, such as com and co.uk: the Public Suffix List, unchanged in data/public_suffix_list.dat with its date and licence. */
final class Suffixes
{
    private const string PRIVATE = '===BEGIN PRIVATE DOMAINS===';

    private static ?string $all = null;

    /**
     * The ending of a name. One that nobody knows counts with its last part.
     *
     * @param  bool  $private  also the names below which a company gives names away, such as github.io
     */
    public static function of(string $name, bool $private = true): string
    {
        self::$all ??= "\n".str_replace("\r", '', (string) file_get_contents(dirname(__DIR__).'/data/public_suffix_list.dat'));
        $list = $private ? self::$all : (string) strstr(self::$all, self::PRIVATE, true);
        // The list has other scripts as people read them.
        $shown = explode('.', str_contains($name, 'xn--') ? (idn_to_utf8($name, IDNA_NONTRANSITIONAL_TO_UNICODE) ?: $name) : $name);
        $parts = explode('.', $name);
        for ($at = 0; $at < count($parts) - 1; $at++) {
            $above = implode('.', array_slice($shown, $at + 1));
            if (str_contains($list, "\n!$shown[$at].$above\n")) {
                return implode('.', array_slice($parts, $at + 1));
            }
            if (str_contains($list, "\n$shown[$at].$above\n") || str_contains($list, "\n*.$above\n")) {
                return implode('.', array_slice($parts, $at));
            }
        }

        return end($parts);
    }

    /** Is it an ending itself, which nobody can own? */
    public static function isOne(string $name): bool
    {
        return self::of($name, private: false) === $name;
    }
}
