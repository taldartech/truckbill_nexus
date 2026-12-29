<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport\Enums;

enum ExpenseImportBatchStatus: string
{
    case Uploaded = 'uploaded';
    case Previewed = 'previewed';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
}
