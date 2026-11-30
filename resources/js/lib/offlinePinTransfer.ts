import {
    browserAccount,
    browserLogoutEpoch,
    listBrowserCopies,
    selectedDownloadDriver,
} from './browserDownloads';
import { offlineScopeHeaders, isRetainedLogout } from './browserStorageAccount';
import { downloadToBrowser } from './browserDownloadTransfer';
import { saveChatMusicOffline } from './chatMusic';
import {
    pinChanged,
    pinPauseRequested,
    pinSyncRequested,
    readPins,
    type OfflinePin,
} from './offlinePinState';
import {
    runOfflinePinSync,
    type PinMember,
    type PinProgress,
    type PinSyncResult,
} from './offlinePinSync';
import { ref, shallowRef } from 'vue';

export const pinSyncProgress = shallowRef<PinProgress>();
export const pinSyncResult = shallowRef<PinSyncResult>();
export const pinSyncRunning = ref(false);
export const pinSyncAccount = ref<number | null>(null);

async function resolvePin(
    account: number,
    pin: OfflinePin,
    signal: AbortSignal,
): Promise<PinMember[]> {
    const response = await fetch(
        '/offline/pin-members/' + pin.kind + '/' + pin.id,
        {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                ...offlineScopeHeaders(account),
            },
            signal,
        },
    );
    if (!response.ok)
        throw new Error(
            response.status === 404
                ? 'Offline selection is no longer available.'
                : 'Could not refresh offline pin membership.',
        );
    const data = await response.json();
    if (data.account !== account)
        throw new Error('The active account changed. Reopen Offline storage.');
    return data.members;
}

let owner: symbol | undefined;
export function startForegroundPinSync(
    account: () => number | null,
): () => void {
    const instance = Symbol();
    owner = instance;
    let controller: AbortController | undefined;
    let disposed = false;
    let refreshRequested = false;
    let epoch: string | null = null;
    let lastAccount: number | null = null;
    const abort = () => controller?.abort();
    const refreshGuard = () => {
        if (owner !== instance) return;
        const id = account();
        if (
            id !== lastAccount ||
            (id !== null && browserLogoutEpoch(id) !== epoch) ||
            browserAccount() !== id
        ) {
            abort();
            pinSyncProgress.value = undefined;
            pinSyncResult.value = undefined;
        }
        try {
            if (id !== null && (isRetainedLogout(id) || readPins(id).paused))
                abort();
        } catch {
            abort();
        }
    };
    async function sync(): Promise<void> {
        if (
            disposed ||
            owner !== instance ||
            controller ||
            !navigator.onLine ||
            document.visibilityState !== 'visible' ||
            !navigator.locks
        )
            return;
        const id = account();
        if (!id || browserAccount() !== id || isRetainedLogout(id)) return;
        try {
            const state = readPins(id);
            if (state.paused || !state.pins.length) return;
        } catch {
            return;
        }
        const request = new AbortController();
        controller = request;
        lastAccount = id;
        epoch = browserLogoutEpoch(id);
        pinSyncAccount.value = id;
        pinSyncRunning.value = true;
        pinSyncResult.value = undefined;
        pinSyncProgress.value = undefined;
        const valid = () =>
            !disposed &&
            owner === instance &&
            account() === id &&
            browserAccount() === id &&
            browserLogoutEpoch(id) === epoch;
        try {
            const result = await runOfflinePinSync(
                id,
                request.signal,
                {
                    resolve: (pin, signal) => resolvePin(id, pin, signal),
                    list: (ids) => listBrowserCopies(id, ids),
                    driver: () => selectedDownloadDriver(id),
                    async download(member, driver, signal, progress) {
                        if (member.id > 0)
                            return downloadToBrowser(
                                id,
                                member.id,
                                signal,
                                progress,
                                driver,
                                true,
                            );
                        return saveChatMusicOffline(
                            id,
                            member.track!,
                            signal,
                            progress,
                            driver,
                            true,
                        );
                    },
                },
                (progress) => {
                    if (valid()) pinSyncProgress.value = progress;
                    else request.abort();
                },
            );
            if (valid()) pinSyncResult.value = result;
        } catch (cause) {
            if (valid() && !request.signal.aborted)
                pinSyncResult.value = {
                    resolved: 0,
                    saved: 0,
                    reused: 0,
                    cancelled: false,
                    failures: [
                        {
                            key: 'sync',
                            message:
                                cause instanceof Error
                                    ? cause.message
                                    : 'Offline pin synchronization failed.',
                        },
                    ],
                };
        } finally {
            if (controller === request) {
                controller = undefined;
                if (owner === instance) {
                    pinSyncRunning.value = false;
                    pinSyncProgress.value = undefined;
                    if (refreshRequested) {
                        refreshRequested = false;
                        queueMicrotask(() => void sync());
                    }
                }
            }
        }
    }
    const requested = () => {
        if (controller) refreshRequested = true;
        else void sync();
    };
    const tick = () => {
        void sync();
    };
    const visibility = () => {
        if (document.visibilityState === 'visible') tick();
        else abort();
    };
    const timer = window.setInterval(tick, 120000);
    window.addEventListener('focus', tick);
    window.addEventListener('online', tick);
    window.addEventListener('offline', abort);
    window.addEventListener('storage', refreshGuard);
    window.addEventListener('roxifile-browser-copies', refreshGuard);
    window.addEventListener(pinChanged, refreshGuard);
    window.addEventListener(pinSyncRequested, requested);
    window.addEventListener(pinPauseRequested, abort);
    document.addEventListener('visibilitychange', visibility);
    tick();
    return () => {
        disposed = true;
        abort();
        if (owner === instance) {
            owner = undefined;
            pinSyncRunning.value = false;
            pinSyncProgress.value = undefined;
            pinSyncResult.value = undefined;
            pinSyncAccount.value = null;
        }
        window.clearInterval(timer);
        window.removeEventListener('focus', tick);
        window.removeEventListener('online', tick);
        window.removeEventListener('offline', abort);
        window.removeEventListener('storage', refreshGuard);
        window.removeEventListener('roxifile-browser-copies', refreshGuard);
        window.removeEventListener(pinChanged, refreshGuard);
        window.removeEventListener(pinSyncRequested, requested);
        window.removeEventListener(pinPauseRequested, abort);
        document.removeEventListener('visibilitychange', visibility);
    };
}
