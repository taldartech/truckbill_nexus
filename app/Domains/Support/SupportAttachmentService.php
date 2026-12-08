<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketAttachment;
use App\Models\Support\SupportTicketMessage;
use App\Models\User;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\Exceptions\FileValidationException;
use App\Support\Files\PrivateFileService;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Secure Support ticket message attachments (platform-scoped stored files).
 */
final class SupportAttachmentService
{
    public const MAX_ATTACHMENTS_PER_MESSAGE = 5;

    public function __construct(
        private readonly PrivateFileService $files = new PrivateFileService,
        private readonly SupportTicketAccess $access = new SupportTicketAccess,
    ) {}

    /**
     * @param  list<UploadedFile>  $uploads
     * @return list<SupportTicketAttachment>
     */
    public function attachToMessage(
        SupportTicket $ticket,
        SupportTicketMessage $message,
        User $actor,
        array $uploads,
    ): array {
        if ($uploads === []) {
            return [];
        }

        if (count($uploads) > self::MAX_ATTACHMENTS_PER_MESSAGE) {
            throw new SupportDomainException(sprintf(
                'A maximum of %d attachments is allowed per message.',
                self::MAX_ATTACHMENTS_PER_MESSAGE,
            ));
        }

        if ($message->ticket_id !== $ticket->id) {
            throw new SupportDomainException('Attachment message does not belong to this ticket.');
        }

        $created = [];

        foreach ($uploads as $upload) {
            if (! $upload instanceof UploadedFile) {
                throw new SupportDomainException('Invalid support attachment upload.');
            }

            try {
                $stored = $this->files->storeSupportAttachment($upload);
            } catch (FileValidationException $e) {
                throw new SupportDomainException($e->getMessage(), previous: $e);
            } catch (FileNotAvailableException $e) {
                throw new SupportDomainException($e->getMessage(), previous: $e);
            }

            $created[] = SupportTicketAttachment::query()->create([
                'ticket_id' => $ticket->id,
                'message_id' => $message->id,
                'stored_file_id' => $stored->id,
                'original_name' => $stored->original_name,
                'uploaded_by_user_id' => $actor->id,
            ]);
        }

        return $created;
    }

    /**
     * @return list<array{id: string, original_name: string, mime_type: string|null, size_bytes: int|null, download_url: string, preview_url: string|null}>
     */
    public function presentForMessage(
        SupportTicketMessage $message,
        bool $includeInternal,
        string $downloadRouteName,
        array $downloadRouteParams = [],
    ): array {
        if (! $includeInternal && $message->visibility === SupportMessageVisibility::Internal) {
            return [];
        }

        $message->loadMissing(['attachments.storedFile']);

        $rows = [];
        foreach ($message->attachments as $attachment) {
            $file = $attachment->storedFile;
            $params = array_merge($downloadRouteParams, ['attachment' => $attachment->id]);
            $mime = $file?->mime_type;
            $previewable = is_string($mime) && (
                str_starts_with($mime, 'image/') || $mime === 'application/pdf'
            );

            $rows[] = [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $mime,
                'size_bytes' => $file?->size_bytes,
                'download_url' => route($downloadRouteName, $params),
                'preview_url' => $previewable
                    ? route($downloadRouteName, array_merge($params, ['inline' => 1]))
                    : null,
            ];
        }

        return $rows;
    }

    public function downloadForCustomer(
        User $actor,
        Company $company,
        ?Branch $branch,
        SupportTicketAttachment $attachment,
        bool $inline = false,
    ): StreamedResponse {
        $attachment->loadMissing(['ticket', 'message', 'storedFile']);
        $ticket = $attachment->ticket;
        if ($ticket === null) {
            abort(404);
        }

        $this->access->assertCustomerCanView($actor, $company, $branch, $ticket);

        $message = $attachment->message;
        if ($message === null || $message->visibility !== SupportMessageVisibility::Customer) {
            abort(404);
        }

        return $this->stream($attachment, $inline);
    }

    public function downloadForInternal(
        User $actor,
        SupportTicketAttachment $attachment,
        bool $inline = false,
    ): StreamedResponse {
        $this->access->assertInternalCanView($actor);

        $attachment->loadMissing(['ticket', 'message', 'storedFile']);
        if ($attachment->ticket === null) {
            abort(404);
        }

        return $this->stream($attachment, $inline);
    }

    /**
     * @return list<UploadedFile>
     */
    public function normalizeUploads(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }

        if ($raw instanceof UploadedFile) {
            return [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $uploads = [];
        foreach ($raw as $item) {
            if ($item instanceof UploadedFile && $item->isValid()) {
                $uploads[] = $item;
            }
        }

        return $uploads;
    }

    private function stream(SupportTicketAttachment $attachment, bool $inline): StreamedResponse
    {
        $file = $attachment->storedFile;
        if ($file === null) {
            throw new SupportDomainException('Support attachment file is missing.');
        }

        try {
            return $this->files->streamAuthorizedSupportFile($file, $inline);
        } catch (FileNotAvailableException $e) {
            throw new SupportDomainException($e->getMessage(), previous: $e);
        }
    }
}
