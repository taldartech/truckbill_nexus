import { useId, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { fileInputHighlightClassName } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

export type SupportAttachmentLimits = {
    max_files: number;
    max_bytes: number;
};

type PendingFile = {
    key: string;
    file: File;
    previewUrl: string | null;
};

type Props = {
    limits: SupportAttachmentLimits;
    error?: string;
    inputName?: string;
};

function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function SupportAttachmentField({
    limits,
    error,
    inputName = 'attachments[]',
}: Props) {
    const inputId = useId();
    const [pending, setPending] = useState<PendingFile[]>([]);
    const [localError, setLocalError] = useState<string | null>(null);

    function onSelect(files: FileList | null) {
        if (!files || files.length === 0) {
            return;
        }

        const next = [...pending];
        setLocalError(null);

        for (const file of Array.from(files)) {
            if (next.length >= limits.max_files) {
                setLocalError(
                    `You can attach at most ${limits.max_files} files.`,
                );
                break;
            }

            if (file.size > limits.max_bytes) {
                setLocalError(
                    `${file.name} exceeds the ${formatBytes(limits.max_bytes)} limit.`,
                );
                continue;
            }

            const previewUrl = file.type.startsWith('image/')
                ? URL.createObjectURL(file)
                : null;

            next.push({
                key: `${file.name}-${file.size}-${file.lastModified}-${next.length}`,
                file,
                previewUrl,
            });
        }

        setPending(next);
    }

    function removeAt(index: number) {
        setPending((current) => {
            const copy = [...current];
            const [removed] = copy.splice(index, 1);
            if (removed?.previewUrl) {
                URL.revokeObjectURL(removed.previewUrl);
            }
            return copy;
        });
        setLocalError(null);
    }

    return (
        <div className="space-y-2">
            <Label htmlFor={inputId}>Attachments (optional)</Label>
            <p className="text-xs text-muted-foreground">
                Up to {limits.max_files} files, {formatBytes(limits.max_bytes)}{' '}
                each. Images and documents only.
            </p>
            <input
                id={inputId}
                type="file"
                multiple
                className={cn(
                    'block w-full text-sm',
                    fileInputHighlightClassName,
                )}
                accept=".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx,image/*,application/pdf"
                onChange={(event) => {
                    onSelect(event.target.files);
                    event.target.value = '';
                }}
            />
            {pending.map((entry, index) => (
                <div
                    key={entry.key}
                    className="flex items-center gap-3 rounded-md border p-2 text-sm"
                >
                    {entry.previewUrl ? (
                        <img
                            src={entry.previewUrl}
                            alt=""
                            className="h-12 w-12 rounded object-cover"
                        />
                    ) : (
                        <div className="flex h-12 w-12 items-center justify-center rounded bg-muted text-xs">
                            File
                        </div>
                    )}
                    <div className="min-w-0 flex-1">
                        <div className="truncate font-medium">
                            {entry.file.name}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            {formatBytes(entry.file.size)}
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => removeAt(index)}
                    >
                        Remove
                    </Button>
                    <input
                        type="file"
                        name={inputName}
                        className="hidden"
                        // Refilled via DataTransfer so FormData includes only selected files.
                        ref={(node) => {
                            if (!node) {
                                return;
                            }
                            const transfer = new DataTransfer();
                            transfer.items.add(entry.file);
                            node.files = transfer.files;
                        }}
                    />
                </div>
            ))}
            <InputError message={localError ?? error} />
        </div>
    );
}

export type SupportMessageAttachment = {
    id: string;
    original_name: string;
    mime_type: string | null;
    size_bytes: number | null;
    download_url: string;
    preview_url: string | null;
};

export function SupportAttachmentList({
    attachments,
}: {
    attachments: SupportMessageAttachment[];
}) {
    if (attachments.length === 0) {
        return null;
    }

    return (
        <ul className="mt-3 space-y-2">
            {attachments.map((attachment) => (
                <li
                    key={attachment.id}
                    className="flex flex-wrap items-center gap-3 text-sm"
                >
                    {attachment.preview_url &&
                    attachment.mime_type?.startsWith('image/') ? (
                        <a
                            href={attachment.preview_url}
                            target="_blank"
                            rel="noreferrer"
                            className="block"
                        >
                            <img
                                src={attachment.preview_url}
                                alt={attachment.original_name}
                                className="h-16 w-16 rounded object-cover"
                            />
                        </a>
                    ) : null}
                    <a
                        href={attachment.download_url}
                        className="text-primary underline-offset-2 hover:underline"
                    >
                        {attachment.original_name}
                    </a>
                    {attachment.size_bytes != null ? (
                        <span className="text-xs text-muted-foreground">
                            {formatBytes(attachment.size_bytes)}
                        </span>
                    ) : null}
                </li>
            ))}
        </ul>
    );
}
