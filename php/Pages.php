<?php

declare(strict_types=1);

namespace WebDomains;

/** What a visitor reads instead of a bare error, in seven languages. Names no server, node or port. */
final class Pages
{
    private const array LANGUAGES = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'];

    /**
     * @param  'paused'|'silent'  $what
     * @return array<string, string> the page for every language. Without { }, which are placeholders of Caddy, so all styles stand at the parts themselves
     */
    public static function of(string $what): array
    {
        $pages = [];
        foreach (self::LANGUAGES as $language) {
            $say = fn (string $key): string => e((string) trans("ext-proxy::ui.visitor.$key", [], $language));
            $side = $language === 'ar' ? 'rtl' : 'ltr';
            $pages[$language === 'zh-Hans' ? 'zh' : $language] = '<!doctype html><html lang="'.$language.'" dir="'.$side.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="robots" content="noindex"><title>'.$say($what)
                .'</title></head><body style="margin:0;min-height:100vh;display:grid;place-content:center;font:1rem/1.6 system-ui,sans-serif"><main style="max-width:34rem;padding:2rem"><h1 style="margin:0 0 .5rem;font-size:1.5rem;line-height:1.3">'.$say($what)
                .'</h1><p style="margin:0">'.$say("{$what}_text").'</p></main></body></html>';
        }

        return $pages;
    }
}
