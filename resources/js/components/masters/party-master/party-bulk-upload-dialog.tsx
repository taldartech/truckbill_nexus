import { Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { getCsrfToken } from '@/lib/csrf';

type BulkUploadColumn = {
    label: string;
    required: boolean;
    description?: string;
};

type BulkUploadError = {
    row: number;
    field: string;
    value: string;
    message: string;
};

type BulkUploadResult = {
    success: boolean;
    successful: number;
    failed: number;
    summary: {
        total: number;
        successful: number;
        failed: number;
        skipped: number;
    };
    errors: BulkUploadError[];
    message: string;
};

const COLUMNS: BulkUploadColumn[] = [
    { label: 'Party Name', required: true },
    { label: 'Address', required: true },
    {
        label: 'State',
        required: true,
        description: 'State name or code from master list',
    },
    {
        label: 'City',
        required: true,
        description: 'City name from master list',
    },
    { label: 'Mobile', required: true, description: '10-digit Indian mobile' },
    { label: 'Email', required: false },
    { label: 'GST Number', required: false },
    {
        label: 'Group',
        required: false,
        description: 'Ignored in Nexus (no party groups master)',
    },
    {
        label: 'Bilty Charge',
        required: false,
        description: 'Default bilty charge when entitled',
    },
];

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    templateUrl: string;
    uploadUrl: string;
    onSuccess?: () => void;
};

export function PartyBulkUploadDialog({
    open,
    onOpenChange,
    templateUrl,
    uploadUrl,
    onSuccess,
}: Props) {
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [isDownloading, setIsDownloading] = useState(false);
    const [isUploading, setIsUploading] = useState(false);
    const [uploadResult, setUploadResult] = useState<BulkUploadResult | null>(
        null,
    );
    const [requestError, setRequestError] = useState<string | null>(null);

    const resetState = () => {
        setSelectedFile(null);
        setUploadResult(null);
        setRequestError(null);
        setIsUploading(false);
        if (fileInputRef.current) {
            fileInputRef.current.value = '';
        }
    };

    const close = () => {
        if (isUploading) {
            return;
        }
        onOpenChange(false);
        resetState();
    };

    const downloadTemplate = async () => {
        setIsDownloading(true);
        try {
            const response = await fetch(templateUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'text/csv' },
            });
            if (!response.ok) {
                throw new Error('Template download failed.');
            }
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = 'parties_bulk_upload_template.csv';
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            URL.revokeObjectURL(url);
        } catch {
            setRequestError('Could not download the template. Try again.');
        } finally {
            setIsDownloading(false);
        }
    };

    const uploadFile = async () => {
        if (!selectedFile) {
            setRequestError('Select a CSV file to upload.');
            return;
        }

        setIsUploading(true);
        setRequestError(null);
        setUploadResult(null);

        const body = new FormData();
        body.append('file', selectedFile);

        try {
            const response = await fetch(uploadUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body,
            });

            const json = (await response.json()) as BulkUploadResult & {
                message?: string;
            };

            if (!response.ok && !json.summary) {
                throw new Error(
                    typeof json.message === 'string'
                        ? json.message
                        : 'Upload failed.',
                );
            }

            setUploadResult(json);

            if (json.success) {
                onSuccess?.();
            }
        } catch (error) {
            setRequestError(
                error instanceof Error ? error.message : 'Upload failed.',
            );
        } finally {
            setIsUploading(false);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    close();
                    return;
                }
                onOpenChange(true);
            }}
        >
            <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>Bulk upload parties</DialogTitle>
                </DialogHeader>

                {!uploadResult ? (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-muted/40 p-3">
                            <div>
                                <p className="text-sm font-medium">
                                    Step 1: Download template
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    CSV with legacy column headers (Excel
                                    compatible).
                                </p>
                            </div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={isDownloading || isUploading}
                                onClick={() => void downloadTemplate()}
                            >
                                {isDownloading
                                    ? 'Downloading…'
                                    : 'Download template'}
                            </Button>
                        </div>

                        <div className="overflow-x-auto rounded-md border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/50 text-xs text-muted-foreground uppercase">
                                    <tr>
                                        <th className="px-3 py-2">Column</th>
                                        <th className="px-3 py-2">Required</th>
                                        <th className="px-3 py-2">Notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {COLUMNS.map((col) => (
                                        <tr
                                            key={col.label}
                                            className="border-t"
                                        >
                                            <td className="px-3 py-2 font-mono text-xs">
                                                {col.label}
                                            </td>
                                            <td className="px-3 py-2">
                                                {col.required ? 'Yes' : 'No'}
                                            </td>
                                            <td className="px-3 py-2 text-xs text-muted-foreground">
                                                {col.description ?? '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <div className="space-y-2">
                            <p className="text-sm font-medium">
                                Step 2: Select CSV file
                            </p>
                            <input
                                ref={fileInputRef}
                                type="file"
                                accept=".csv,text/csv"
                                disabled={isUploading}
                                className="block w-full text-sm"
                                onChange={(event) => {
                                    setSelectedFile(
                                        event.target.files?.[0] ?? null,
                                    );
                                    setRequestError(null);
                                }}
                            />
                            {selectedFile ? (
                                <p className="text-xs text-muted-foreground">
                                    Selected: {selectedFile.name}
                                </p>
                            ) : null}
                        </div>

                        {requestError ? (
                            <p
                                className="text-sm text-destructive"
                                role="alert"
                            >
                                {requestError}
                            </p>
                        ) : null}
                    </div>
                ) : (
                    <div className="space-y-3">
                        <p className="text-sm">{uploadResult.message}</p>
                        <p className="text-sm text-muted-foreground">
                            Successful: {uploadResult.successful} · Failed:{' '}
                            {uploadResult.failed}
                        </p>
                        {uploadResult.errors.length > 0 ? (
                            <div className="max-h-64 overflow-y-auto rounded-md border">
                                <table className="w-full text-left text-xs">
                                    <thead className="sticky top-0 bg-muted/80">
                                        <tr>
                                            <th className="px-2 py-1">Row</th>
                                            <th className="px-2 py-1">Field</th>
                                            <th className="px-2 py-1">Value</th>
                                            <th className="px-2 py-1">
                                                Message
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {uploadResult.errors.map(
                                            (error, index) => (
                                                <tr
                                                    key={`${error.row}-${error.field}-${index}`}
                                                    className="border-t align-top"
                                                >
                                                    <td className="px-2 py-1">
                                                        {error.row}
                                                    </td>
                                                    <td className="px-2 py-1">
                                                        {error.field}
                                                    </td>
                                                    <td className="px-2 py-1 font-mono">
                                                        {error.value}
                                                    </td>
                                                    <td className="px-2 py-1">
                                                        {error.message}
                                                    </td>
                                                </tr>
                                            ),
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        ) : null}
                    </div>
                )}

                <DialogFooter className="gap-2 sm:gap-0">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={isUploading}
                        onClick={close}
                    >
                        {uploadResult ? 'Close' : 'Cancel'}
                    </Button>
                    {!uploadResult ? (
                        <Button
                            type="button"
                            disabled={isUploading || !selectedFile}
                            onClick={() => void uploadFile()}
                        >
                            <Upload className="mr-1 h-4 w-4" />
                            {isUploading ? 'Uploading…' : 'Upload'}
                        </Button>
                    ) : (
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={resetState}
                        >
                            Upload another file
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
