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
import { fileInputHighlightClassName } from '@/components/ui/input';
import { getCsrfToken } from '@/lib/csrf';
import { cn } from '@/lib/utils';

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

export type MasterBulkUploadField = {
    label: string;
    format: string;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    templateUrl: string;
    uploadUrl: string;
    templateFileName: string;
    requiredFields: MasterBulkUploadField[];
    roleMandatoryFields?: MasterBulkUploadField[];
    optionalFields: MasterBulkUploadField[];
    hint?: string;
    onSuccess?: () => void;
};

export function MasterBulkUploadDialog({
    open,
    onOpenChange,
    title,
    templateUrl,
    uploadUrl,
    templateFileName,
    requiredFields,
    roleMandatoryFields = [],
    optionalFields,
    hint,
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
                headers: {
                    Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/octet-stream,*/*',
                },
            });
            if (!response.ok) {
                throw new Error('Template download failed.');
            }
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = templateFileName;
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
            setRequestError('Select a CSV or Excel file to upload.');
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
            <DialogContent className="max-h-[90vh] w-[95vw] max-w-4xl overflow-y-auto sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                </DialogHeader>

                {!uploadResult ? (
                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-muted/40 p-3">
                            <div>
                                <p className="text-sm font-medium">
                                    Step 1: Download Excel template
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    Excel template (.xlsx). Upload the .xlsx
                                    file directly, or save as CSV.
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

                        {hint ? (
                            <p className="text-xs text-muted-foreground">
                                {hint}
                            </p>
                        ) : null}

                        <div className="grid gap-4 md:grid-cols-2">
                            <div className="overflow-hidden rounded-md border border-rose-200">
                                <div className="border-b border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">
                                    * Required Fields
                                </div>
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 text-slate-600">
                                        <tr>
                                            <th className="px-3 py-1.5">
                                                Column Name
                                            </th>
                                            <th className="px-3 py-1.5">
                                                Expected Value / Format
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {requiredFields.map((col) => (
                                            <tr
                                                key={`req-${col.label}`}
                                                className="border-t"
                                            >
                                                <td className="px-3 py-1.5 font-medium text-rose-800">
                                                    {col.label}
                                                </td>
                                                <td className="px-3 py-1.5 text-muted-foreground">
                                                    {col.format}
                                                </td>
                                            </tr>
                                        ))}
                                        {roleMandatoryFields.map((col) => (
                                            <tr
                                                key={`role-${col.label}`}
                                                className="border-t"
                                            >
                                                <td className="px-3 py-1.5 font-medium text-rose-800">
                                                    {col.label}
                                                </td>
                                                <td className="px-3 py-1.5 text-muted-foreground">
                                                    {col.format}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="overflow-hidden rounded-md border border-sky-200">
                                <div className="border-b border-sky-200 bg-sky-50 px-3 py-2 text-xs font-semibold text-sky-700">
                                    ⓘ Optional Fields
                                </div>
                                <table className="w-full text-left text-xs">
                                    <thead className="bg-slate-50 text-slate-600">
                                        <tr>
                                            <th className="px-3 py-1.5">
                                                Column Name
                                            </th>
                                            <th className="px-3 py-1.5">
                                                Expected Value / Format
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {optionalFields.map((col) => (
                                            <tr
                                                key={`opt-${col.label}`}
                                                className="border-t"
                                            >
                                                <td className="px-3 py-1.5 font-medium">
                                                    {col.label}
                                                </td>
                                                <td className="px-3 py-1.5 text-muted-foreground">
                                                    {col.format}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="space-y-2">
                            <p className="text-sm font-medium">
                                Step 2: Select CSV or Excel file
                            </p>
                            <input
                                ref={fileInputRef}
                                type="file"
                                accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                disabled={isUploading}
                                className={cn(
                                    'block w-full text-sm',
                                    fileInputHighlightClassName,
                                )}
                                onChange={(event) => {
                                    const file =
                                        event.target.files?.[0] ?? null;
                                    const name = file?.name.toLowerCase() ?? '';
                                    if (
                                        file &&
                                        !name.endsWith('.csv') &&
                                        !name.endsWith('.xlsx')
                                    ) {
                                        setSelectedFile(null);
                                        setRequestError(
                                            'Select a CSV (.csv) or Excel (.xlsx) file.',
                                        );
                                        event.target.value = '';
                                        return;
                                    }
                                    setSelectedFile(file);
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
