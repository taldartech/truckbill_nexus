import { DEFAULT_FREIGHT_RATE_TYPE } from '@/lib/freight-rate-type-options';
import {
    actualMtFromUnitsAndWpuMt,
    formatPackageCount,
    kgToMt,
    mtToKg,
    normalizeEditableDecimal,
    normalizeWpuMtFromFormState,
    parseNumeric,
    wpuMtFromActualMt,
} from '@/lib/operational-weight';

/**
 * Bilty goods row as edited on screen. Weights are MT in the UI; the server stores KG.
 */
export type BiltyGoodsRow = {
    id?: string;
    goods_type_id: string;
    package_type_id: string;
    goods_description: string;
    hsn_code?: string;
    package_count: string;
    weight_per_unit: string;
    actual_weight: string;
    charged_weight: string;
    freight_rate_type: string;
    rate_semantics: string;
    freight_rate: string;
    goods_value: string;
};

export type BiltyGoodsFieldSource =
    | 'weight_per_unit'
    | 'actual_weight'
    | 'package_count'
    | 'charged_weight'
    | 'match_actual'
    | 'other';

/** Persisted goods row as returned by the server (weights in KG). */
export type PersistedBiltyGoodsRow = {
    id?: string | null;
    goods_type_id: string | null;
    package_type_id: string | null;
    goods_description: string | null;
    hsn_code?: string | null;
    package_count: string | number | null;
    actual_weight: string | null;
    charged_weight: string | null;
    freight_rate_type: string;
    rate_semantics?: string | null;
    freight_rate: string | null;
    goods_value: string | null;
};

export function emptyBiltyGoods(): BiltyGoodsRow {
    return {
        goods_type_id: '',
        package_type_id: '',
        goods_description: '',
        hsn_code: '',
        package_count: '',
        weight_per_unit: '',
        actual_weight: '',
        charged_weight: '',
        freight_rate_type: DEFAULT_FREIGHT_RATE_TYPE,
        rate_semantics: 'weight_mt',
        freight_rate: '0',
        goods_value: '',
    };
}

const PER_UNIT_RATE_TYPE = 'per_package_unit';

/** No. of Units is optional except when the Rate Type is Per Unit (freight needs the count). */
export function isUnitsRequired(
    row: Pick<BiltyGoodsRow, 'freight_rate_type'>,
): boolean {
    return row.freight_rate_type === PER_UNIT_RATE_TYPE;
}

/** Client mirror of the server rule: blank, or a positive whole number; mandatory for Per Unit. */
export function packageCountError(
    row: Pick<BiltyGoodsRow, 'package_count' | 'freight_rate_type'>,
): string | null {
    const raw = row.package_count.trim();
    if (raw === '') {
        return isUnitsRequired(row)
            ? 'Enter the No. of Units — it is required when the Rate Type is Per Unit.'
            : null;
    }
    const units = Number(raw);

    return Number.isInteger(units) && units >= 1
        ? null
        : 'No. of Units must be a whole number of at least 1.';
}

/** Client preview only; the server recalculates freight on save. */
export function computeFreightPreview(row: BiltyGoodsRow): number | null {
    const rate = parseNumeric(row.freight_rate);
    if (rate === null) {
        return null;
    }

    const units = parseNumeric(row.package_count);
    const actualMt = parseNumeric(row.actual_weight);
    const chargedMt = parseNumeric(row.charged_weight);

    switch (row.freight_rate_type) {
        case 'fixed_amount':
            return rate;
        case 'per_package_unit':
            return units === null ? null : rate * units;
        case 'per_kg':
            return actualMt === null ? null : rate * actualMt * 1000;
        case 'per_actual_weight':
        case 'per_mt':
            return actualMt === null ? null : rate * actualMt;
        case 'per_charged_weight':
            return chargedMt === null ? null : rate * chargedMt;
        default:
            return null;
    }
}

/**
 * Applies an edit to a goods row and keeps Units, Wt/Unit, Actual and Charged weights in step.
 * Actual weight is derived from Units × Wt/Unit only when both are provided; otherwise the
 * operator's Actual weight stands. Charged weight follows Actual until edited directly.
 */
export function syncGoodsRow(
    row: BiltyGoodsRow,
    patch: Partial<BiltyGoodsRow>,
    source: BiltyGoodsFieldSource,
    chargedWeightTouched: boolean,
): BiltyGoodsRow {
    const next: BiltyGoodsRow = { ...row, ...patch };

    if (source === 'package_count') {
        next.package_count = formatPackageCount(next.package_count);
    }

    const derivedActual = actualMtFromUnitsAndWpuMt(
        next.package_count,
        next.weight_per_unit,
    );
    if (source === 'weight_per_unit') {
        if (derivedActual !== '') {
            next.actual_weight = derivedActual;
        }
    } else if (source === 'package_count') {
        if (derivedActual !== '') {
            next.actual_weight = derivedActual;
        } else if (next.package_count !== '') {
            next.weight_per_unit = wpuMtFromActualMt(
                next.actual_weight,
                next.package_count,
            );
        }
    } else if (source === 'actual_weight' && next.package_count !== '') {
        next.weight_per_unit = wpuMtFromActualMt(
            next.actual_weight,
            next.package_count,
        );
    } else if (source === 'match_actual') {
        next.charged_weight = next.actual_weight;
    }

    const followsActual =
        source === 'actual_weight' ||
        source === 'weight_per_unit' ||
        source === 'package_count';
    if (followsActual && !chargedWeightTouched && next.actual_weight !== '') {
        next.charged_weight = next.actual_weight;
    }

    return next;
}

export function mapGoodsFromReceipt(
    goods: PersistedBiltyGoodsRow[],
): BiltyGoodsRow[] {
    if (goods.length === 0) {
        return [emptyBiltyGoods()];
    }

    return goods.map((row) => {
        const packageCount = String(row.package_count ?? '');
        const actualMt = kgToMt(row.actual_weight);
        const chargedMt = kgToMt(row.charged_weight);

        return {
            id: row.id ?? undefined,
            goods_type_id: row.goods_type_id ?? '',
            package_type_id: row.package_type_id ?? '',
            goods_description: row.goods_description ?? '',
            hsn_code: row.hsn_code ?? '',
            package_count: formatPackageCount(packageCount),
            weight_per_unit: normalizeWpuMtFromFormState(
                wpuMtFromActualMt(actualMt, packageCount),
                actualMt,
                packageCount,
            ),
            actual_weight: normalizeEditableDecimal(actualMt, 3),
            charged_weight: normalizeEditableDecimal(chargedMt, 3),
            freight_rate_type: row.freight_rate_type,
            rate_semantics: row.rate_semantics ?? 'weight_kg',
            freight_rate: row.freight_rate
                ? normalizeEditableDecimal(row.freight_rate, 2) || '0'
                : '0',
            goods_value: row.goods_value
                ? normalizeEditableDecimal(row.goods_value, 2)
                : '',
        };
    });
}

/** Submission shape: weights converted from MT to KG, UI-only Wt/Unit dropped. */
export function goodsRowsToPayload(
    rows: BiltyGoodsRow[],
): Array<Record<string, string>> {
    return rows.map((row) => {
        const payload: Record<string, string> = {
            goods_type_id: row.goods_type_id,
            package_type_id: row.package_type_id,
            goods_description: row.goods_description,
            package_count: row.package_count,
            actual_weight: mtToKg(row.actual_weight),
            charged_weight: mtToKg(row.charged_weight),
            freight_rate_type: row.freight_rate_type,
            rate_semantics: row.rate_semantics,
            freight_rate: row.freight_rate,
            goods_value: row.goods_value,
        };
        if (row.id) {
            payload.id = row.id;
        }

        return payload;
    });
}

export function masterHsnCode(
    goodsTypes: Array<{ id: string; hsn_code?: string | null }>,
    goodsTypeId: string,
): string {
    return (
        goodsTypes.find((item) => item.id === goodsTypeId)?.hsn_code?.trim() ??
        ''
    );
}

export function goodsDescriptionWithHsn(
    description: string,
    hsnCode?: string | null,
): string {
    const code = hsnCode?.trim() ?? '';
    if (code === '') {
        return description;
    }

    const trimmed = description.trim();

    return trimmed === '' ? `HSN ${code}` : `${trimmed} (HSN ${code})`;
}

export function partyLocationText(
    party: { city?: string | null; state?: string | null } | null | undefined,
): string {
    const city = party?.city?.trim() ?? '';
    if (city === '') {
        return '';
    }
    const state = party?.state?.trim();

    return state ? `${city}, ${state}` : city;
}
