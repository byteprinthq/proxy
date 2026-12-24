<?php

declare(strict_types=1);

namespace WebDomains;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The panel sets the language of a person for its pages, but not for its API. Our reasons and those of the node come from there. */
final class Language
{
    public function handle(Request $request, Closure $next): Response
    {
        $before = app()->getLocale();
        app()->setLocale($request->user()->language ?? $before);
        try {
            return $next($request);
        } finally {
            app()->setLocale($before);
        }
    }
}
