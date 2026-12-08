<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Domains\Support\SupportAttachmentService;
use Illuminate\Validation\Rules\File;

trait ValidatesSupportAttachments
{
    /**
     * @return array<string, list<string|File>>
     */
    protected function supportAttachmentRules(): array
    {
        $maxKb = (int) ceil(((int) config('files.max_bytes', 2 * 1024 * 1024)) / 1024);

        return [
            'attachments' => ['nullable', 'array', 'max:'.SupportAttachmentService::MAX_ATTACHMENTS_PER_MESSAGE],
            'attachments.*' => ['file', 'max:'.$maxKb],
        ];
    }
}
