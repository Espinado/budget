<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class ContactsController extends Controller
{
    public function __invoke(): View
    {
        return view('contacts', [
            'title' => __('Помощь и контакты — Family Money'),
        ]);
    }
}
