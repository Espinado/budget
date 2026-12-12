<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Bottom navigation tab bar
    |--------------------------------------------------------------------------
    |
    | When enabled, authenticated budget screens show a thumb-first bottom tab
    | bar (Plan / Categories / Accounts / More) and move secondary header icons into the More sheet.
    | Set NAV_TABBAR=false for an instant soft rollback.
    |
    */

    'nav_tabbar' => filter_var(env('NAV_TABBAR', true), FILTER_VALIDATE_BOOLEAN),

];
