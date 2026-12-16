<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\UlipServiceProvider;

return [
    AppServiceProvider::class,
    UlipServiceProvider::class,
    FortifyServiceProvider::class,
];
