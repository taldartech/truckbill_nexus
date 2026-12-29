<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Time\PersistsUtcTimestamps;
use Illuminate\Database\Eloquent\Model as EloquentModel;

/**
 * Application Eloquent base. Timestamps persist in UTC; date-only fields stay calendar dates.
 */
abstract class Model extends EloquentModel
{
    use PersistsUtcTimestamps;
}
