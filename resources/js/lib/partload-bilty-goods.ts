import { DEFAULT_FREIGHT_RATE_TYPE } from '@/lib/freight-rate-type-options';
import {
    formatPackageCount,
    normalizeEditableDecimal,
    parseNumeric,
} from '@/lib/operational-weight';
import type {
    BiltyGoodsFieldSource,
    BiltyGoodsRow,
    PersistedBiltyGoodsRow,
} from '@/lib/bilty-goods';
import {
    emptyBiltyGoods as emptySharedBiltyGoods,
    isUnitsRequired,
    packageCountError,
} from '@/lib/bilty-goods';

export type { BiltyGoodsFieldSource, BiltyGoodsRow, PersistedBiltyGoodsRow };
export { isUnitsRequired, packageCountError };

/**
 * Partload goods rows are edited and submitted in KG (legacy Actual Wt(Kg) / Charged Wt(Kg)).
 * Broker / OwnFleet continue to use MT UI helpers in `@/lib/bilty-goods`.
 */
export function emptyPartloadBiltyGoods(): BiltyGoodsRow {
    return {
        ...emptySharedBiltyGoods(),
        rate_semantics: 'weight_kg',
    };
}

/** Actual Weight (KG) = Units × Wt./Unit (KG). */
export function actualKgFromUnitsAndWpuKg(
    units: string | number | null | undefined,
    wpuKg: string | number | null | undefined,
): string {
    const u = parseNumeric(units);
    const w = parseNumeric(wpuKg);
    if (u === null || w === null) {
        return '';
    }

    return normalizeEditableDecimal(u * w, 3);
}

/** Wt./Unit (KG) = Actual Weight (KG) ÷ Units. */
export function wpuKgFromActualKg(
    actualKg: string | number | null | undefined,
    units: string | number | null | undefined,
): string {
    const a = parseNumeric(actualKg);
    const u = parseNumeric(units);
    if (a === null || u === null || u === 0) {
        return '';
    }

    return normalizeEditableDecimal(a / u, 3);
}

/**
 * Client freight preview for Partload KG weights.
 * `weight_mt` semantics (historical Nexus Partload rows) still divide by 1000 until migrated.
 */
export function computePartloadFreightPreview(row: BiltyGoodsRow): number | null {
    const rate = parseNumeric(row.freight_rate);
    if (rate === null) {
        return null;
    }

    const units = parseNumeric(row.package_count);
    const actualKg = parseNumeric(row.actual_weight);
    const chargedKg = parseNumeric(row.charged_weight);
    const asMt = row.rate_semantics === 'weight_mt';

    switch (row.freight_rate_type) {
        case 'fixed_amount':
            return rate;
        case 'per_package_unit':
            return units === null ? null : rate * units;
        case 'per_kg':
            return actualKg === null ? null : rate * actualKg;
        case 'per_actual_weight':
            if (actualKg === null) {
                return null;
            }

            return asMt ? rate * (actualKg / 1000) : rate * actualKg;
        case 'per_mt':
            return actualKg === null ? null : rate * (actualKg / 1000);
        case 'per_charged_weight':
            if (chargedKg === null) {
                return null;
            }

            return asMt ? rate * (chargedKg / 1000) : rate * chargedKg;
        default:
            return null;
    }
}

export function syncPartloadGoodsRow(
    row: BiltyGoodsRow,
    patch: Partial<BiltyGoodsRow>,
    source: BiltyGoodsFieldSource,
    chargedWeightTouched: boolean,
): BiltyGoodsRow {
    const next: BiltyGoodsRow = { ...row, ...patch };

    if (source === 'package_count') {
        next.package_count = formatPackageCount(next.package_count);
    }

    const derivedActual = actualKgFromUnitsAndWpuKg(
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
            next.weight_per_unit = wpuKgFromActualKg(
                next.actual_weight,
                next.package_count,
            );
        }
    } else if (source === 'actual_weight' && next.package_count !== '') {
        next.weight_per_unit = wpuKgFromActualKg(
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

/** Hydrate Partload form rows from persisted KG weights (no MT conversion). */
export function mapPartloadGoodsFromReceipt(
    goods: PersistedBiltyGoodsRow[],
): BiltyGoodsRow[] {
    if (goods.length === 0) {
        return [emptyPartloadBiltyGoods()];
    }

    return goods.map((row) => {
        const packageCount = String(row.package_count ?? '');
        const actualKg = normalizeEditableDecimal(row.actual_weight, 3);
        const chargedKg = normalizeEditableDecimal(row.charged_weight, 3);

        return {
            id: row.id ?? undefined,
            goods_type_id: row.goods_type_id ?? '',
            package_type_id: row.package_type_id ?? '',
            goods_description: row.goods_description ?? '',
            package_count: formatPackageCount(packageCount),
            weight_per_unit: wpuKgFromActualKg(actualKg, packageCount),
            actual_weight: actualKg,
            charged_weight: chargedKg,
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

/** Submission shape: weights already KG; new rows use weight_kg semantics. */
export function partloadGoodsRowsToPayload(
    rows: BiltyGoodsRow[],
): Array<Record<string, string>> {
    return rows.map((row) => {
        const payload: Record<string, string> = {
            goods_type_id: row.goods_type_id,
            package_type_id: row.package_type_id,
            goods_description: row.goods_description,
            package_count: row.package_count,
            actual_weight: row.actual_weight,
            charged_weight: row.charged_weight,
            freight_rate_type: row.freight_rate_type,
            rate_semantics: row.rate_semantics || 'weight_kg',
            freight_rate: row.freight_rate,
            goods_value: row.goods_value,
        };
        if (row.id) {
            payload.id = row.id;
        }

        return payload;
    });
}
