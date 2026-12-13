<?php

namespace App\View\Components;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

class SegmentedOption extends Component
{
    public function __construct(public bool $active = false) {}

    public function render(): View|Closure|string
    {
        return view('components.segmented-option');
    }
}
