import { browserAccount, browserAccountScope, browserInstance, browserLogoutEpoch, validScope } from './browserStorageAccount.ts';
import { clearTusStaging } from './tusStaging.ts';
import { eraseTusRecoveryOnLogout, referencedTusStagesOnLogout } from './tusRecovery.ts';

/** Called only inside the existing browser logout lock, before server sign-out. */
export async function logoutTusStorage(account: number, token: string, retain: boolean): Promise<void> {
    const scope = {instance:browserInstance(),account:browserAccountScope(account)};
    if (!validScope(scope)) return; // older/unbound origins have no scoped TUS staging
    const check = () => {
        if (browserAccount() !== account || browserInstance() !== scope.instance ||
            browserAccountScope(account) !== scope.account || browserLogoutEpoch(account) !== token ||
            localStorage.getItem('roxifile.browser-logout-pending.'+account) !== token)
            throw new Error('Upload account scope changed');
    };
    check();
    // Pending logout aborts other tabs through the existing account event.
    // Wait a bounded interval for their cooperative locks to release.
    const signal = AbortSignal.timeout(10000);
    // Adopted sources are recovery, not temporary staging. Keep referenced
    // files until receipt locks drain and the recovery records are erased.
    await clearTusStaging({scope,check},signal,()=>referencedTusStagesOnLogout(scope,check,signal));
    if (!retain) {
        await eraseTusRecoveryOnLogout(scope,check,signal);
        await clearTusStaging({scope,check},signal);
        check();
        for (const prefix of ['roxifile.tus.cancelled.','roxifile.tus.notices.','roxifile.tus.notify.']) {
            const key = prefix + scope.account;
            await navigator.locks.request(key,{signal},async()=>{
                check();
                localStorage.removeItem(key);
            });
        }
    }
    check();
}
