export const mediaPageSizes = [10, 20, 30, 40, 50, 100, 500] as const;

export function mediaPageSize(value: number | string | null): number {
    const size = Number(value);
    return mediaPageSizes.some(option => option === size) ? size : 50;
}

export function lastMediaPage(total: number, size: number): number {
    return Math.max(1, Math.ceil(total / size));
}

export function mediaPageNumbers(page: number, last: number): (number | string)[] {
    const numbers = [...new Set([1, page - 1, page, page + 1, last])]
        .filter(n => n >= 1 && n <= last).sort((a, b) => a - b);
    return numbers.flatMap((n, i) => i > 0 && n - numbers[i - 1] > 1 ? ['gap-' + n, n] : [n]);
}

/** Accept only whole, in-range page numbers, including Persian/Arabic digits. */
export function parseMediaPage(input: string, last: number): number | null {
    const normalized = input.trim().replace(/[۰-۹٠-٩]/g, digit =>
        String(digit.charCodeAt(0) - (digit >= '۰' ? 0x06f0 : 0x0660)),
    );
    if (!/^[0-9]+$/.test(normalized)) return null;
    const page = Number(normalized);
    return Number.isSafeInteger(page) && page >= 1 && page <= last ? page : null;
}
