<?php

namespace App\View\Components;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class Meter extends Component
{
    /**
     * Create a new component instance.
     */
    public function __construct(public int|float|string $percent = 0, public bool $done = false) {}

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        return view('components.meter');
    }
}
