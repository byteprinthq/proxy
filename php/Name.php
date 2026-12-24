<?php

declare(strict_types=1);

namespace WebDomains;

use Spoofchecker;

/** What a person types as a domain. */
final class Name
{
    /** Endings nobody can get a public certificate for. */
    private const string INSIDE = '/\.(local|localhost|internal|intranet|lan|home|corp|arpa|onion|invalid|test|example)$/';

    /** Returns it as DNS writes it. An address pasted from a browser is fine. */
    public static function read(string $typed): string
    {
        $name = mb_strtolower(trim($typed));
        $name = (string) preg_replace(['#^https?://#', '#/$#'], '', $name);
        $name = rtrim($name, '.');
        if ($name === '') {
            throw new Refused('empty');
        }
        if (str_contains($name, '*')) {
            throw new Refused('wildcard');
        }
        if (str_contains($name, '/') || preg_match('/:\d+$/', $name)) {
            throw new Refused('only_name');
        }
        if (! preg_match('/^[\x00-\x7f]*$/', $name)) {
            $name = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46, $info) ?: throw new Refused('not_a_name');
        }
        if (strlen($name) > 186 || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])$/', $name)) {
            throw new Refused('not_a_name');
        }
        if (self::isMixed($name)) {
            throw new Refused('mixed');
        }
        if (Suffixes::isOne($name)) {
            throw new Refused('ending');
        }

        return $name;
    }

    public static function isInside(string $name): bool
    {
        return preg_match(self::INSIDE, $name) === 1;
    }

    public static function shown(string $name): string
    {
        return str_contains($name, 'xn--') && ! self::isMixed($name) ? (idn_to_utf8($name, IDNA_NONTRANSITIONAL_TO_UNICODE) ?: $name) : $name;
    }

    /** Letters of several scripts in one part, such as a Cyrillic a in a Latin word: made to look like another name. */
    private static function isMixed(string $name): bool
    {
        $checker = new Spoofchecker;
        $checker->setRestrictionLevel(Spoofchecker::HIGHLY_RESTRICTIVE);
        $checker->setChecks(Spoofchecker::SINGLE_SCRIPT);

        return str_contains($name, 'xn--') && array_any(explode('.', (string) idn_to_utf8($name, IDNA_NONTRANSITIONAL_TO_UNICODE)), fn (string $part): bool => $part !== '' && $checker->isSuspicious($part));
    }

    /** Is it this domain, or a name below it? */
    public static function isAtOrBelow(string $name, string $domain): bool
    {
        return $domain !== '' && ($name === $domain || str_ends_with($name, ".$domain"));
    }

    /** The part somebody buys, as Let's Encrypt counts it. */
    public static function base(string $name): string
    {
        $ending = Suffixes::of($name);
        if ($name === $ending) {
            return $name;
        }
        $parts = explode('.', substr($name, 0, -strlen($ending) - 1));

        return end($parts).".$ending";
    }

    /** As most providers want it in their form: the part in front of the bought domain, @ for the domain itself. */
    public static function short(string $name): string
    {
        $base = self::base($name);

        return $name === $base ? '@' : substr($name, 0, -strlen($base) - 1);
    }

    /** @return list<string> the names above it, up to the part somebody buys */
    public static function above(string $name): array
    {
        $above = [];
        for ($base = self::base($name); $name !== $base && str_contains($name, '.');) {
            $name = substr($name, strpos($name, '.') + 1);
            $above[] = $name;
        }

        return $above;
    }
}
