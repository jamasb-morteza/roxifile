import type { TusReceipt } from './tusIngress.ts';
import { validScope } from './browserStorageAccount.ts';
import type { TranslationKey } from './localization.js';

export type TusUploadModes = { plaintext: boolean; encrypted: boolean };
export type TusUploadMode = 'none' | 'contents' | 'contents_and_metadata';
export type TusBrowserPhase = 'queued' | 'uploading' | 'paused' | 'failed' | 'source_required' | 'checking' | 'backpressure';
export type TusBrowserRow = { phase: TusBrowserPhase; error?: TranslationKey; retryAt?: number };
export type TusQueueState = { receipt: TusReceipt; phase: TusBrowserPhase; error?: TranslationKey; retryAt?: number };

// Only connected destinations from the existing owner-scoped upload picker
// reach this helper. The backend still reauthorizes every request.
export function tusModeEnabled(modes: TusUploadModes | undefined, connection: {method:string; encryption_mode:string} | undefined, length: number): boolean {
    if (!modes || !connection || connection.method === 'bot') return false;
    if (!['personal','roxi','invite'].includes(connection.method)) return false;
    if (connection.encryption_mode === 'none') return modes.plaintext === true && length > 0;
    return ['contents','contents_and_metadata'].includes(connection.encryption_mode) && modes.encrypted === true;
}

export function useTusUpload(modes: TusUploadModes | undefined, connection: {method:string; encryption_mode:string} | undefined, scope: unknown, length: number): boolean {
    return validScope(scope) && tusModeEnabled(modes,connection,length);
}

export function browserTransferError(status?: number): TranslationKey {
    if (status === 423) return 'Transfer is active in another browser tab';
    if (status === 503 || status === 429) return 'Browser upload waiting for capacity. Resume to retry.';
    if (status === 401 || status === 403 || status === 419 || status === 404 || status === 410) return 'Transfer no longer available';
    if (status === 460) return 'Upload checksum rejected. Verify the original source.';
    if (status === 409) return 'Transfer state changed or action is unsafe';
    return 'Browser upload interrupted. Resume using the original source.';
}
