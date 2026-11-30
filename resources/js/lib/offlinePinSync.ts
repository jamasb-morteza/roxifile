import { requireOfflineWrite } from './browserStorageAccount.ts';
import type { ChatTrack } from './chatMusic';
import type { BrowserCopy } from './browserDownloads';
import type { OfflineStorageDriverId } from './offlineStorage';
import {
    mutatePins,
    pinGuard,
    pinSyncPaused,
    pinMembers,
    readPins,
    assertPinBudget,
    type OfflinePin,
} from './offlinePinState.ts';

export type PinMember = { id: number; size: number; track?: ChatTrack };
export type PinProgress = {
    phase: 'membership' | 'download';
    position: number;
    count: number;
    id?: number;
    bytes: number;
    total: number;
};
export type PinSyncResult = {
    resolved: number;
    saved: number;
    reused: number;
    failures: { key: string; message: string }[];
    cancelled: boolean;
};
export type PinSyncDependencies = {
    resolve: (pin: OfflinePin, signal: AbortSignal) => Promise<PinMember[]>;
    list: (ids: ReadonlySet<number>) => Promise<BrowserCopy[]>;
    driver: () => Promise<OfflineStorageDriverId>;
    download: (
        member: PinMember,
        driver: OfflineStorageDriverId,
        signal: AbortSignal,
        progress: (bytes: number, total: number) => void,
    ) => Promise<{ reused?: boolean } | void>;
};
function message(cause: unknown): string {
    return cause instanceof Error
        ? cause.message
        : 'Offline pin synchronization failed.';
}
function validateMembers(pin: OfflinePin, members: PinMember[]): PinMember[] {
    if (!Array.isArray(members) || members.length > 10000)
        throw new Error('Invalid offline pin membership.');
    const result = new Map<number, PinMember>();
    for (const member of members) {
        if (
            !member ||
            !Number.isSafeInteger(member.id) ||
            member.id === 0 ||
            !Number.isSafeInteger(member.size) ||
            member.size < 0 ||
            (pin.kind === 'file' && member.id !== pin.id) ||
            (pin.kind === 'chat' && member.id !== -pin.id) ||
            (pin.kind === 'folder' && member.id < 0) ||
            (member.id < 0 &&
                (!member.track ||
                    member.track.id !== -member.id ||
                    member.track.size !== member.size ||
                    typeof member.track.name !== 'string' ||
                    member.track.name.length > 255 ||
                    typeof member.track.mime_type !== 'string' ||
                    !member.track.mime_type.startsWith('audio/')))
        )
            throw new Error('Invalid offline pin membership.');
        result.set(member.id, member);
    }
    return [...result.values()];
}

export async function runOfflinePinSync(
    account: number,
    signal: AbortSignal,
    dependencies: PinSyncDependencies,
    progress: (update: PinProgress) => void,
): Promise<PinSyncResult> {
    requireOfflineWrite(account);
    const guard = pinGuard(account);
    const check = () => {
        guard();
        requireOfflineWrite(account);
        signal.throwIfAborted();
        if (pinSyncPaused(account))
            throw new DOMException('Paused', 'AbortError');
    };
    const result: PinSyncResult = {
        resolved: 0,
        saved: 0,
        reused: 0,
        failures: [],
        cancelled: false,
    };
    // Separate coordinator lock; downloads/state writes take the catalog lock.
    return navigator.locks.request(
        'roxifile-pin-sync-' + account,
        { signal },
        async () => {
            try {
                check();
                const pins = readPins(account).pins;
                const resolved = new Map<number, PinMember>();
                for (const [index, pin] of pins.entries()) {
                    check();
                    progress({
                        phase: 'membership',
                        position: index + 1,
                        count: pins.length,
                        bytes: 0,
                        total: 0,
                    });
                    try {
                        const members = validateMembers(
                            pin,
                            await dependencies.resolve(pin, signal),
                        );
                        check();
                        let accepted = false;
                        await mutatePins(account, (state) => {
                            const current = state.pins.find(
                                (item) => item.token === pin.token,
                            );
                            if (!current || state.paused) return;
                            current.members = members.map(
                                (member) => member.id,
                            );
                            current.status = 'current';
                            accepted = true;
                        });
                        check();
                        if (accepted) {
                            result.resolved++;
                            for (const member of members)
                                resolved.set(member.id, member);
                        }
                    } catch (cause) {
                        check();
                        await mutatePins(account, (state) => {
                            const current = state.pins.find(
                                (item) => item.token === pin.token,
                            );
                            if (current) current.status = 'unavailable';
                        });
                        result.failures.push({
                            key: pin.kind + ':' + pin.id,
                            message: message(cause),
                        });
                    }
                }
                check();
                if (!resolved.size) return result;
                const copies = await dependencies.list(
                    new Set(resolved.keys()),
                );
                let used = copies.reduce((sum, copy) => sum + copy.size, 0);
                check();
                const available = new Set(
                    copies
                        .filter((copy) => copy.available)
                        .map((copy) => copy.id),
                );
                const pending = [...resolved.values()].filter((member) => {
                    if (available.has(member.id)) {
                        result.reused++;
                        return false;
                    }
                    return true;
                });
                if (!pending.length) return result;
                const driver = await dependencies.driver();
                check();
                for (const [index, member] of pending.entries()) {
                    check();
                    if (!pinMembers(readPins(account)).has(member.id)) continue;
                    const report = (bytes: number, total: number) => {
                        check();
                        progress({
                            phase: 'download',
                            position: index + 1,
                            count: pending.length,
                            id: member.id,
                            bytes,
                            total,
                        });
                    };
                    try {
                        assertPinBudget(account, used, member.size);
                        report(0, member.size);
                        const outcome = await dependencies.download(
                            member,
                            driver,
                            signal,
                            report,
                        );
                        check();
                        if (outcome?.reused) result.reused++;
                        else {
                            result.saved++;
                            // Conservative estimate for this batch; actual enforcement
                            // inside the catalog lock includes other tabs/manual saves.
                            used += member.size;
                        }
                    } catch (cause) {
                        check();
                        result.failures.push({
                            key: String(member.id),
                            message: message(cause),
                        });
                    }
                }
                return result;
            } catch (cause) {
                if (
                    signal.aborted ||
                    (cause instanceof DOMException &&
                        cause.name === 'AbortError')
                ) {
                    result.cancelled = true;
                    return result;
                }
                // Account changes must not publish a prior account's state.
                guard();
                result.failures.push({ key: 'sync', message: message(cause) });
                return result;
            }
        },
    );
}
