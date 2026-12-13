<?php

namespace App\View\Components;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class Segmented extends Component
{
    public function __construct(
        public string $label,
        public int $columns = 2,
        public bool $wrap = false,
    ) {}

    public function render(): View|Closure|string
    {
        return view('components.segmented');
    }
}
