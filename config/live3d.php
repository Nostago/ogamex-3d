<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Classic interface
    |--------------------------------------------------------------------------
    |
    | The 3D interface is the only regular interface. Opening an address of the
    | classic pages leads to the matching 3D area. Set CLASSIC_INTERFACE=true in
    | the .env file to make the classic pages directly available again, for
    | example while diagnosing a problem.
    |
    */

    'classic_interface' => (bool)env('CLASSIC_INTERFACE', false),
];
