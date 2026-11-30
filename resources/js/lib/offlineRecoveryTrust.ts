import {
    offlineScopeHeaders,
    browserAccountScope,
} from './browserStorageAccount.ts';
import type { RecoveryBinding } from './offlineRecoveryManifest.ts';

type Anchor = { digest: string | null; revoked: boolean };
const validDigest = (value: unknown): value is string =>
    typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);
async function request(
    account: number,
    binding: RecoveryBinding,
    update?: { expected: string | null; digest: string; revoke: boolean },
): Promise<Anchor> {
    if (!binding.scope || binding.scope !== browserAccountScope(account))
        throw new Error('Offline recovery scope changed.');
    if (navigator.onLine === false)
        throw new Error('Sign in online to verify the recovery manifest.');
    const token =
        typeof document === 'undefined'
            ? ''
            : decodeURIComponent(
                  document.cookie
                      .split('; ')
                      .find((row) => row.startsWith('XSRF-TOKEN='))
                      ?.slice(11) ?? '',
              );
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 10000);
    try {
        const response = await fetch('/offline/recovery-anchor/' + binding.id, {
            method: update ? 'PUT' : 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                ...offlineScopeHeaders(account),
                ...(update
                    ? {
                          'Content-Type': 'application/json',
                          'X-XSRF-TOKEN': token,
                      }
                    : {}),
            },
            ...(update ? { body: JSON.stringify(update) } : {}),
            signal: controller.signal,
        });
        if (!response.ok)
            throw new Error(
                response.status === 409
                    ? 'Offline recovery manifest is stale or revoked.'
                    : 'Sign in online to verify the recovery manifest.',
            );
        const result: Anchor = await response.json();
        if (
            !result ||
            (result.digest !== null && !validDigest(result.digest)) ||
            typeof result.revoked !== 'boolean'
        )
            throw new Error('Invalid offline recovery anchor.');
        return result;
    } finally {
        clearTimeout(timer);
    }
}
export function readRecoveryAnchor(
    account: number,
    binding: RecoveryBinding,
): Promise<Anchor> {
    return request(account, binding);
}
export async function commitRecoveryAnchor(
    account: number,
    binding: RecoveryBinding,
    previous: string | null,
    digest: string,
): Promise<void> {
    const result = await request(account, binding, {
        expected: previous,
        digest,
        revoke: false,
    });
    if (result.revoked || result.digest !== digest)
        throw new Error('Offline recovery manifest is stale or revoked.');
}
export async function verifyRecoveryAnchor(
    account: number,
    binding: RecoveryBinding,
    digest: string,
): Promise<void> {
    const result = await readRecoveryAnchor(account, binding);
    if (result.revoked || result.digest !== digest)
        throw new Error('Offline recovery manifest is stale or revoked.');
}
export async function revokeRecoveryAnchor(
    account: number,
    binding: RecoveryBinding,
    fallbackDigest?: string,
): Promise<void> {
    const result = await readRecoveryAnchor(account, binding);
    if (!result.digest && !fallbackDigest)
        throw new Error('Offline recovery manifest is not registered.');
    // Revocation is idempotent; never resurrect a revoked ID.
    if (!result.revoked)
        await request(account, binding, {
            expected: result.digest,
            digest: result.digest ?? fallbackDigest!,
            revoke: true,
        });
}
