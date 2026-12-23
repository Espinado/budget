<?php

namespace App\Http\Controllers;

use App\Support\AppLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;

class LocaleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'in:'.implode(',', AppLocale::supported())],
        ], [
            'locale.required' => __('Выберите язык интерфейса.'),
            'locale.in' => __('Выберите русский или латышский.'),
        ]);

        $locale = $data['locale'];
        $request->session()->put(AppLocale::SessionKey, $locale);

        $user = $request->user();

        if ($user !== null) {
            $user->update(['locale' => $locale]);
        }

        App::setLocale($locale);
        Carbon::setLocale($locale);

        return back();
    }
}
