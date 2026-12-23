<?php

namespace App\Http\Middleware;

use App\Support\AppLocale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /**
     * Prefer the signed-in user's saved language, then a guest session choice,
     * then Latvian when the browser asks for it; otherwise keep Russian.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = AppLocale::detect($request);

        App::setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }
}
