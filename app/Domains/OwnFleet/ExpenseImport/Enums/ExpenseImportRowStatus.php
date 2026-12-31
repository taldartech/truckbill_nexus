<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport\Enums;

enum ExpenseImportRowStatus: string
{
    case Valid = 'valid';
    case Invalid = 'invalid';
    case Duplicate = 'duplicate';
    case PotentialDuplicate = 'potential_duplicate';
    case Unmatched = 'unmatched';
    case Imported = 'imported';
    case Failed = 'failed';
}
