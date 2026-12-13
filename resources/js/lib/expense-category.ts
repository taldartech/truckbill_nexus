export type ExpenseCategoryIdentity = {
    name?: string | null;
    system_key?: string | null;
};

export function expenseCategorySystemKey(
    category: ExpenseCategoryIdentity,
): 'fuel' | 'rto' | null {
    if (category.system_key === 'fuel' || category.system_key === 'rto') {
        return category.system_key;
    }

    const name = (category.name ?? '').trim().toLowerCase();
    if (name === 'fuel') {
        return 'fuel';
    }
    if (name === 'rto') {
        return 'rto';
    }

    return null;
}

export function isProtectedExpenseCategory(
    category: ExpenseCategoryIdentity,
): boolean {
    return expenseCategorySystemKey(category) !== null;
}

export function expenseCategoryIsFuel(
    category: ExpenseCategoryIdentity,
): boolean {
    return expenseCategorySystemKey(category) === 'fuel';
}
