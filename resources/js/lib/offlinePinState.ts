import {
    browserAccount,
    browserLogoutEpoch,
    requireOfflineWrite,
} from './browserStorageAccount.ts';

export type PinKind = 'file' | 'folder' | 'playlist' | 'favorites' | 'chat';
export type OfflinePin = {
    kind: PinKind;
    id: number;
    token: string;
    members: number[];
    status: 'pending' | 'current' | 'unavailable';
};
export type PinState = {
    pins: OfflinePin[];
    budget: number | null;
    paused: boolean;
};
export const pinChanged = 'roxifile-offline-pins';
export const pinSyncRequested = 'roxifile-offline-pin-sync-requested';
export const pinPauseRequested = 'roxifile-offline-pin-pause-requested';
const key = (account: number) => 'roxifile.offline-pins.' + account;
const pauseKey = (account: number) => 'roxifile.offline-pins-paused.' + account;
const empty = (): PinState => ({ pins: [], budget: null, paused: true });

export function pinGuard(account: number): () => void {
    const epoch = browserLogoutEpoch(account);
    const check = () => {
        if (
            browserAccount() !== account ||
            browserLogoutEpoch(account) !== epoch ||
            localStorage.getItem('roxifile.browser-logout-pending.' + account)
        )
            throw new Error(
                'The active account changed. Reopen Offline storage.',
            );
    };
    check();
    return check;
}

export function readPins(account: number): PinState {
    pinGuard(account);
    const raw = localStorage.getItem(key(account));
    if (!raw) return empty();
    const parsed = JSON.parse(raw);
    if (
        parsed?.version !== 1 ||
        !Array.isArray(parsed.pins) ||
        parsed.pins.length > 100 ||
        typeof parsed.paused !== 'boolean' ||
        (parsed.budget !== null &&
            (!Number.isSafeInteger(parsed.budget) || parsed.budget < 0))
    )
        throw new Error('Offline pin settings are invalid.');
    const pins: OfflinePin[] = parsed.pins.map((pin: OfflinePin) => {
        validatePin(pin.kind, pin.id);
        if (
            typeof pin.token !== 'string' ||
            pin.token.length > 64 ||
            !Array.isArray(pin.members) ||
            pin.members.length > 10000 ||
            pin.members.some((id) => !Number.isSafeInteger(id) || id === 0) ||
            !['pending', 'current', 'unavailable'].includes(pin.status)
        )
            throw new Error('Offline pin settings are invalid.');
        return {
            kind: pin.kind,
            id: pin.id,
            token: pin.token,
            members: [...new Set(pin.members)],
            status: pin.status,
        };
    });
    const override = localStorage.getItem(pauseKey(account));
    return {
        pins,
        budget: parsed.budget,
        paused: override === null ? parsed.paused : override === 'yes',
    };
}
function validatePin(kind: PinKind, id: number): void {
    if (
        !['file', 'folder', 'playlist', 'favorites', 'chat'].includes(kind) ||
        !Number.isSafeInteger(id) ||
        (kind === 'favorites' ? id !== 0 : id <= 0)
    )
        throw new Error('Invalid offline pin.');
}
export async function mutatePins(
    account: number,
    update: (state: PinState) => void,
): Promise<PinState> {
    requireOfflineWrite(account);
    const check = pinGuard(account);
    return navigator.locks.request('roxifile-browser-' + account, async () => {
        check();
        const state = readPins(account);
        update(state);
        check();
        if (
            state.pins.reduce((sum, pin) => sum + pin.members.length, 0) > 50000
        )
            throw new Error(
                'Offline pin membership limit reached. Pin smaller selections.',
            );
        localStorage.setItem(
            key(account),
            JSON.stringify({ version: 1, ...state }),
        );
        window.dispatchEvent(new Event(pinChanged));
        return state;
    });
}
export async function setOfflinePin(
    account: number,
    kind: PinKind,
    id: number,
    pinned: boolean,
): Promise<PinState> {
    validatePin(kind, id);
    const state = await mutatePins(account, (state) => {
        const index = state.pins.findIndex(
            (pin) => pin.kind === kind && pin.id === id,
        );
        if (!pinned) {
            if (index !== -1) state.pins.splice(index, 1);
        } else if (index === -1) {
            if (state.pins.length >= 100)
                throw new Error('At most 100 offline pins are supported.');
            if (!state.pins.length) {
                state.paused = false;
                localStorage.setItem(pauseKey(account), 'no');
            }
            state.pins.push({
                kind,
                id,
                token: crypto.randomUUID(),
                members: kind === 'file' ? [id] : kind === 'chat' ? [-id] : [],
                status: 'pending',
            });
        }
    });
    if (pinned && !state.paused)
        window.dispatchEvent(new Event(pinSyncRequested));
    return state;
}
export async function setPinPaused(
    account: number,
    paused: boolean,
): Promise<PinState> {
    requireOfflineWrite(account);
    pinGuard(account);
    localStorage.setItem(pauseKey(account), paused ? 'yes' : 'no');
    if (paused) window.dispatchEvent(new Event(pinPauseRequested));
    const state = await mutatePins(account, (state) => {
        state.paused = paused;
    });
    if (!paused) window.dispatchEvent(new Event(pinSyncRequested));
    return state;
}
export function setPinBudget(
    account: number,
    budget: number | null,
): Promise<PinState> {
    if (budget !== null && (!Number.isSafeInteger(budget) || budget < 0))
        throw new Error('Invalid offline storage budget.');
    return mutatePins(account, (state) => {
        state.budget = budget;
    });
}
export function pinMembers(state: PinState): Set<number> {
    return new Set(state.pins.flatMap((pin) => pin.members));
}
export function clearOfflinePins(account: number): void {
    localStorage.removeItem(key(account));
    localStorage.removeItem(pauseKey(account));
    window.dispatchEvent(new Event(pinChanged));
}
export function assertPinBudget(
    account: number,
    used: number,
    additional: number,
): void {
    const { budget } = readPins(account);
    if (budget !== null && used + additional > budget)
        throw new Error(
            'Offline storage budget reached. Free up space or increase the budget.',
        );
}

export function pinSyncPaused(account: number): boolean {
    const paused = localStorage.getItem(pauseKey(account));
    return paused === null ? readPins(account).paused : paused === 'yes';
}
