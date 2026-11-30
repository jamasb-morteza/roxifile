export const browserStorageAccountKey = 'roxifile.browser-account';
export const offlineScopeKey = 'roxifile.offline-scope';
const blockedKey = 'roxifile.offline-scope-blocked';
const accountScopeKey = (account: number) =>
    'roxifile.offline-account-scope.' + account;
const scopeDatabase = 'roxifile-offline-scope';
const retainedKey = (account: number) =>
    'roxifile.offline-retained-logout.' + account;

export type OfflineScope = { instance: string; account: string };
export function validScope(value: unknown): value is OfflineScope {
    if (!value || typeof value !== 'object') return false;
    const scope = value as OfflineScope;
    return (
        /^[0-9a-f]{64}$/.test(scope.instance) &&
        /^[0-9a-f]{64}$/.test(scope.account)
    );
}

export function browserAccount(): number | null {
    try {
        if (localStorage.getItem(blockedKey)) return null;
        const id = Number(localStorage.getItem(browserStorageAccountKey));
        if (!Number.isSafeInteger(id) || id <= 0) return null;
        if (
            localStorage.getItem(offlineScopeKey) &&
            !localStorage.getItem(accountScopeKey(id))
        )
            return null;
        return id;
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
export function offlineScopeBlocked(): boolean {
    try {
        return !!localStorage.getItem(blockedKey);
    } catch {
        return false;
    }
}
export function browserInstance(): string | null {
    try {
        return localStorage.getItem(offlineScopeKey);
    } catch {
        return null;
    }
}
export function browserAccountScope(account: number): string | null {
    try {
        if (browserAccount() !== account) return null;
        return localStorage.getItem(accountScopeKey(account));
    } catch {
        return null;
    }
}
export function offlineScopeHeaders(account: number): Record<string, string> {
    const scope = browserAccountScope(account);
    if (browserInstance() && !scope)
        throw new Error('The active account changed. Reopen Offline storage.');
    return scope ? { 'X-Roxifile-Offline-Scope': scope } : {};
}
export function isRetainedLogout(account: number): boolean {
    try {
        return localStorage.getItem(retainedKey(account)) === 'yes';
    } catch {
        return false;
    }
}
export function setRetainedLogout(account: number, retained: boolean): void {
    if (retained) localStorage.setItem(retainedKey(account), 'yes');
    else localStorage.removeItem(retainedKey(account));
}
export function requireOfflineWrite(account: number): void {
    if (browserAccount() !== account)
        throw new Error('The active account changed. Reopen Offline storage.');
    if (
        isRetainedLogout(account) ||
        localStorage.getItem('roxifile.browser-logout-pending.' + account)
    )
        throw new Error('Sign in to change offline storage.');
}

// A second, persistent anchor prevents accidental reassignment when only
// localStorage is lost. The origin's old data is quarantined, not deleted.
async function scopeRecord(
    id: string,
    value?: string,
): Promise<string | undefined> {
    const db = await new Promise<IDBDatabase>((resolve, reject) => {
        const request = indexedDB.open(scopeDatabase, 1);
        request.onupgradeneeded = () =>
            request.result.createObjectStore('scopes', { keyPath: 'id' });
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
        request.onblocked = () =>
            reject(new Error('Offline scope database is blocked.'));
    });
    try {
        return await new Promise((resolve, reject) => {
            const tx = db.transaction(
                'scopes',
                value === undefined ? 'readonly' : 'readwrite',
            );
            const store = tx.objectStore('scopes');
            const request =
                value === undefined ? store.get(id) : store.put({ id, value });
            tx.oncomplete = () =>
                resolve(value === undefined ? request.result?.value : value);
            tx.onabort = tx.onerror = () => reject(tx.error ?? request.error);
        });
    } finally {
        db.close();
    }
}

export function rejectMismatchedBrowserScope(
    account: number,
    scope: OfflineScope,
): void {
    const instance = localStorage.getItem(offlineScopeKey);
    const priorAccount = localStorage.getItem(accountScopeKey(account));
    if (
        (instance && instance !== scope.instance) ||
        (priorAccount && priorAccount !== scope.account)
    ) {
        localStorage.setItem(blockedKey, 'yes');
        localStorage.removeItem(browserStorageAccountKey);
        window.dispatchEvent(new Event('roxifile-browser-copies'));
        throw new Error(
            'Offline storage belongs to a different server or account. Use its original origin.',
        );
    }
}

export async function bindBrowserScope(
    account: number,
    scope: OfflineScope,
    valid: () => boolean = () => true,
): Promise<void> {
    if (
        !Number.isSafeInteger(account) ||
        account <= 0 ||
        !validScope(scope) ||
        !navigator.locks ||
        !globalThis.indexedDB
    )
        throw new Error('Offline storage scope is unavailable.');
    rejectMismatchedBrowserScope(account, scope);
    await navigator.locks.request('roxifile-offline-scope', async () => {
        if (!valid()) return;
        const storedInstance = localStorage.getItem(offlineScopeKey);
        const storedAccount = localStorage.getItem(accountScopeKey(account));
        const durableInstance = await scopeRecord('instance');
        const durableAccount = await scopeRecord('account:' + account);
        if (!valid()) return;
        if (
            (storedInstance && storedInstance !== scope.instance) ||
            (durableInstance && durableInstance !== scope.instance) ||
            (storedAccount && storedAccount !== scope.account) ||
            (durableAccount && durableAccount !== scope.account)
        ) {
            localStorage.setItem(blockedKey, 'yes');
            localStorage.removeItem(browserStorageAccountKey);
            window.dispatchEvent(new Event('roxifile-browser-copies'));
            throw new Error(
                'Offline storage belongs to a different server or account. Use its original origin.',
            );
        }
        await scopeRecord('instance', scope.instance);
        await scopeRecord('account:' + account, scope.account);
        if (!valid()) return;
        localStorage.setItem(offlineScopeKey, scope.instance);
        localStorage.setItem(accountScopeKey(account), scope.account);
        localStorage.removeItem(blockedKey);
    });
}

export async function verifyAuthenticatedScope(
    scope: OfflineScope,
): Promise<void> {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 8000);
    try {
        const response = await fetch('/offline/scope', {
            headers: {
                Accept: 'application/json',
                'X-Roxifile-Offline-Scope': scope.account,
            },
            credentials: 'same-origin',
            cache: 'no-store',
            signal: controller.signal,
        });
        if (!response.ok) throw new Error('Sign in to change offline storage.');
        const actual: unknown = await response.json();
        if (
            !validScope(actual) ||
            actual.instance !== scope.instance ||
            actual.account !== scope.account
        )
            throw new Error(
                'Offline storage belongs to a different server or account. Use its original origin.',
            );
    } finally {
        clearTimeout(timer);
    }
}
