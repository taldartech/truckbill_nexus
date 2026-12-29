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

const ROLE_OPTIONS = [
    { value: 'customer', label: 'Customer' },
    { value: 'transporter', label: 'Transporter' },
    { value: 'truck_owner', label: 'Truck Owner' },
    { value: 'driver', label: 'Driver' },
    { value: 'pump_vendor', label: 'Pump Vendor' },
    { value: 'general_vendor', label: 'General Vendor' },
];

type FieldGuide = {
    label: string;
    format: string;
    role: 'Common' | 'Driver' | 'Transporter' | 'Customer';
};

function buildRequiredFields(selectedRoles: string[]): FieldGuide[] {
    const fields: FieldGuide[] = [
        { label: 'Party Name', format: 'Name', role: 'Common' },
    ];

    const needsCustomerFamily = selectedRoles.some(
        (role) => role === 'customer',
    );
    const needsDriver = selectedRoles.includes('driver');
    const needsTransporter =
        selectedRoles.includes('transporter') ||
        selectedRoles.includes('truck_owner');
    const needsVendor = selectedRoles.some((role) =>
        ['general_vendor', 'pump_vendor'].includes(role),
    );

    if (needsCustomerFamily || needsTransporter) {
        fields.push(
            {
                label: 'State',
                format: 'Existing state name or code',
                role: 'Common',
            },
            {
                label: 'City',
                format: 'Existing city under the State; missing cities are created automatically',
                role: 'Common',
            },
        );
    }

    if (needsCustomerFamily || needsDriver || needsTransporter || needsVendor) {
        fields.push({
            label: 'Mobile',
            format: '10-digit mobile',
            role: 'Common',
        });
    }

    if (needsVendor) {
        fields.push({
            label: 'Contact Person',
            format: 'Contact person name',
            role: 'Customer',
        });
    }

    if (needsDriver) {
        fields.push(
            {
                label: 'Driver Type',
                format: 'permanent / temporary',
                role: 'Driver',
            },
            {
                label: 'License Number',
                format: 'Driving license number',
                role: 'Driver',
            },
        );
    }

    if (needsTransporter) {
        fields.push(
            { label: 'PAN Number', format: '10-char PAN', role: 'Transporter' },
            { label: 'PAN Active', format: 'Yes / No', role: 'Transporter' },
            {
                label: 'Declaration Given',
                format: 'Yes / No',
                role: 'Transporter',
            },
        );
    }

    return fields;
}

function buildOptionalFields(selectedRoles: string[]): FieldGuide[] {
    const needsCustomerFamily = selectedRoles.some(
        (role) => role === 'customer',
    );
    const needsDriver = selectedRoles.includes('driver');
    const needsTransporter =
        selectedRoles.includes('transporter') ||
        selectedRoles.includes('truck_owner');
    const needsVendor = selectedRoles.some((role) =>
        ['general_vendor', 'pump_vendor'].includes(role),
    );
    const needsBank = needsTransporter || needsDriver || needsVendor;
    const mobileRequired =
        needsCustomerFamily || needsDriver || needsTransporter || needsVendor;

    const fields: FieldGuide[] = [
        { label: 'Short Name', format: 'Short display name', role: 'Common' },
        {
            label: 'Roles',
            format: 'Comma-separated (blank = UI selected)',
            role: 'Common',
        },
        { label: 'Address', format: 'Address text', role: 'Common' },
    ];

    if (!needsCustomerFamily && !needsTransporter) {
        fields.push(
            {
                label: 'State',
                format: 'Existing state (optional for driver / vendor)',
                role: 'Common',
            },
            {
                label: 'City',
                format: 'Existing city (optional for driver / vendor)',
                role: 'Common',
            },
        );
    }

    if (!mobileRequired) {
        fields.push({
            label: 'Mobile',
            format: '10-digit mobile',
            role: 'Common',
        });
    }

    fields.push({ label: 'Email', format: 'Email address', role: 'Common' });

    if (needsCustomerFamily || needsVendor) {
        fields.push(
            { label: 'GST Number', format: '15-char GSTIN', role: 'Common' },
            { label: 'GST Applicable', format: 'Yes / No', role: 'Common' },
        );
    }

    if (!needsTransporter && (needsCustomerFamily || needsVendor)) {
        fields.push({
            label: 'PAN Number',
            format: '10-char PAN',
            role: 'Common',
        });
    }

    if (needsDriver) {
        fields.push(
            {
                label: 'License Expiry',
                format: 'YYYY-MM-DD',
                role: 'Driver',
            },
            {
                label: 'Joining Date',
                format: 'YYYY-MM-DD (permanent driver)',
                role: 'Driver',
            },
            {
                label: 'Aadhaar',
                format: 'Aadhaar number (permanent driver)',
                role: 'Driver',
            },
            {
                label: 'Driver PAN',
                format: '10-char PAN (permanent driver)',
                role: 'Driver',
            },
            {
                label: 'Emergency Contact Name',
                format: 'Permanent driver',
                role: 'Driver',
            },
            {
                label: 'Emergency Contact Mobile',
                format: '10-digit mobile (permanent driver)',
                role: 'Driver',
            },
            {
                label: 'Monthly Payment Base',
                format: 'Numeric amount (permanent driver)',
                role: 'Driver',
            },
        );
    }

    if (needsTransporter) {
        fields.push(
            {
                label: 'Goods Vehicles Count',
                format: 'Non-negative number',
                role: 'Transporter',
            },
            {
                label: 'TDS Percentage',
                format: 'Number 0-100',
                role: 'Transporter',
            },
            {
                label: 'TDS Adjustment Remark',
                format: 'Required when TDS Percentage is filled',
                role: 'Transporter',
            },
        );
    }

    if (needsBank) {
        fields.push(
            { label: 'Bank Name', format: 'Bank name', role: 'Transporter' },
            {
                label: 'Account Holder Name',
                format: 'Account holder',
                role: 'Transporter',
            },
            {
                label: 'Account Number',
                format: 'Account number',
                role: 'Transporter',
            },
            {
                label: 'IFSC Code',
                format: 'e.g. HDFC0001234',
                role: 'Transporter',
            },
            {
                label: 'Bank Short Name',
                format: 'Short bank name',
                role: 'Transporter',
            },
            {
                label: 'Beneficiary ID',
                format: 'Beneficiary id',
                role: 'Transporter',
            },
        );
    }

    if (
        (needsCustomerFamily || needsTransporter || needsVendor) &&
        !needsVendor
    ) {
        fields.push({
            label: 'Contact Person',
            format: 'Contact person name',
            role: 'Customer',
        });
    }

    if (needsCustomerFamily) {
        fields.push({
            label: 'Group',
            format: 'Party group',
            role: 'Customer',
        });
    }

    if (selectedRoles.includes('customer')) {
        fields.push(
            {
                label: 'Bilty Charge',
                format: 'Numeric amount',
                role: 'Customer',
            },
            {
                label: 'Surcharge',
                format: 'Numeric amount',
                role: 'Customer',
            },
            {
                label: 'Handling Charge',
                format: 'Numeric amount',
                role: 'Customer',
            },
        );
    }

    return fields;
}

function roleBadgeClass(role: FieldGuide['role']): string {
    if (role === 'Driver') {
        return 'bg-amber-100 text-amber-800';
    }
    if (role === 'Transporter') {
        return 'bg-emerald-100 text-emerald-800';
    }
    if (role === 'Customer') {
        return 'bg-indigo-100 text-indigo-800';
    }
    return 'bg-slate-100 text-slate-600';
}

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
    const [selectedRoles, setSelectedRoles] = useState<string[]>(['customer']);
    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [isDownloading, setIsDownloading] = useState(false);
    const [isUploading, setIsUploading] = useState(false);
    const [uploadResult, setUploadResult] = useState<BulkUploadResult | null>(
        null,
    );
    const [requestError, setRequestError] = useState<string | null>(null);
    const requiredFields = buildRequiredFields(selectedRoles);
    const optionalFields = buildOptionalFields(selectedRoles);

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
            const params = new URLSearchParams();
            selectedRoles.forEach((r) => params.append('roles[]', r));
            const requestUrl = params.toString()
                ? `${templateUrl}${templateUrl.includes('?') ? '&' : '?'}${params.toString()}`
                : templateUrl;
            const response = await fetch(requestUrl, {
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
            anchor.download = 'parties_bulk_upload_template.xlsx';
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
        selectedRoles.forEach((r) => body.append('roles[]', r));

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
                    <DialogTitle>Bulk upload parties</DialogTitle>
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

                        <p className="text-xs text-muted-foreground">
                            In Excel, when a role is selected, mandatory fields
                            for that role are highlighted in pink and optional
                            fields are highlighted in blue, so you can easily
                            identify them.
                        </p>

                        <div className="rounded-lg border bg-muted/30 p-3">
                            <p className="mb-2 text-xs font-semibold text-slate-700">
                                Select Default Role(s) for Import
                            </p>
                            <p className="mb-2 text-[11px] text-muted-foreground">
                                Used when a row&apos;s Roles cell is blank.
                                Per-row Roles (e.g. driver,transporter or
                                customer) control which fields are mandatory on
                                that row.
                            </p>
                            <div className="flex flex-wrap gap-2">
                                {ROLE_OPTIONS.map((role) => {
                                    const checked = selectedRoles.includes(
                                        role.value,
                                    );
                                    return (
                                        <label
                                            key={role.value}
                                            className={`inline-flex cursor-pointer items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition ${
                                                checked
                                                    ? 'border-emerald-600 bg-emerald-50 text-emerald-800'
                                                    : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
                                            }`}
                                        >
                                            <input
                                                type="checkbox"
                                                checked={checked}
                                                onChange={(e) => {
                                                    if (e.target.checked) {
                                                        setSelectedRoles([
                                                            ...selectedRoles,
                                                            role.value,
                                                        ]);
                                                    } else if (
                                                        selectedRoles.length > 1
                                                    ) {
                                                        setSelectedRoles(
                                                            selectedRoles.filter(
                                                                (r) =>
                                                                    r !==
                                                                    role.value,
                                                            ),
                                                        );
                                                    }
                                                }}
                                                className="size-3.5 accent-emerald-600"
                                            />
                                            {role.label}
                                        </label>
                                    );
                                })}
                            </div>
                        </div>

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
                                                    <span>{col.label}</span>
                                                    <span
                                                        className={`ml-1.5 rounded px-1.5 py-0.5 text-[10px] font-medium ${roleBadgeClass(col.role)}`}
                                                    >
                                                        {col.role}
                                                    </span>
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
                                                    <span>{col.label}</span>
                                                    <span
                                                        className={`ml-1.5 rounded px-1.5 py-0.5 text-[10px] font-medium ${roleBadgeClass(col.role)}`}
                                                    >
                                                        {col.role}
                                                    </span>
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
