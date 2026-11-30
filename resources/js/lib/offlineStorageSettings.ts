import { browserAccount, browserLogoutEpoch, requireOfflineWrite } from './browserStorageAccount.ts';
import type { OfflineStorageDriverId } from './offlineStorage.ts';
import type { LocalFilesystemStatus } from './localFilesystemStorage.ts';

const preferenceKey = (account: number) => `roxifile.offline-driver.${account}`;

function requireAccount(account: number): void {
    if (browserAccount() !== account)
        throw new Error('The active account changed. Reopen Offline storage.');
}

export function preferredOfflineDriver(
    account: number,
): OfflineStorageDriverId {
    requireAccount(account);
    return localStorage.getItem(preferenceKey(account)) === 'local'
        ? 'local'
        : 'opfs';
}

// An unavailable local preference must remain local until the user explicitly
// changes it. Existing copies are independent of this preference.
export function setPreferredOfflineDriver(
    account: number,
    driver: OfflineStorageDriverId,
    localStatus: LocalFilesystemStatus,
): void {
    requireOfflineWrite(account);
    requireAccount(account);
    if (driver !== 'opfs' && driver !== 'local')
        throw new Error('Unknown offline storage driver.');
    if (driver === 'local' && localStatus !== 'ready')
        throw new Error('Connect the local offline directory first.');
    localStorage.setItem(preferenceKey(account), driver);
}

export function offlineSettingsGuard(account: number): () => boolean {
    const epoch = browserLogoutEpoch(account);
    return () =>
        browserAccount() === account && browserLogoutEpoch(account) === epoch;
}

export type OfflineUsage = {
    count: number;
    bytes: number;
    available: number;
    availableBytes: number;
};

type UsageCopy = {
    storage_driver?: OfflineStorageDriverId;
    size: number;
    available?: boolean;
};

export function summarizeOfflineUsage(
    copies: readonly UsageCopy[],
): Record<OfflineStorageDriverId, OfflineUsage> {
    const empty = () => ({
        count: 0,
        bytes: 0,
        available: 0,
        availableBytes: 0,
    });
    const usage = { opfs: empty(), local: empty() };
    for (const copy of copies) {
        const driver = copy.storage_driver ?? 'opfs';
        if (driver !== 'opfs' && driver !== 'local') continue;
        const size =
            Number.isSafeInteger(copy.size) && copy.size >= 0 ? copy.size : 0;
        const row = usage[driver];
        row.count++;
        row.bytes += size;
        if (copy.available === true) {
            row.available++;
            row.availableBytes += size;
        }
    }
    return usage;
}
