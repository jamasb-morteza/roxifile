export const browserStorageAccountKey = 'roxifile.browser-account';

export function browserAccount(): number | null {
    try {
        const id = Number(localStorage.getItem(browserStorageAccountKey));
        return Number.isSafeInteger(id) && id > 0 ? id : null;
    } catch {
        return null;
    }
}
export function browserLogoutEpoch(account: number): string | null {
    try {
        return localStorage.getItem(`roxifile.browser-epoch.${account}`);
    } catch {
        return null;
    }
}
