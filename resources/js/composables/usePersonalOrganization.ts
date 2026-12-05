import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { changeOrganization, type OrganizationCommand } from '@/lib/personalOrganization';
import { validScope } from '@/lib/browserStorageAccount';

export function usePersonalOrganization() {
    const page=usePage();
    const account=computed(()=>Number(page.props.auth.user?.id));
    const scope=computed(()=>validScope(page.props.offlineScope)?page.props.offlineScope.account:null);
    const busy=ref(false);
    const requests=new Set<AbortController>();
    let generation=0;
    function abort():void{
        generation++;
        for(const request of requests)request.abort();
        requests.clear();busy.value=false;
    }
    watch([account,scope],abort,{flush:'sync'});
    onBeforeUnmount(abort);
    async function submit(command:OrganizationCommand,quiet=false):Promise<boolean>{
        if(!scope.value||!account.value||(!quiet&&busy.value))return false;
        const captured=scope.value,owner=account.value,sequence=generation;
        const controller=new AbortController();requests.add(controller);
        if(!quiet)busy.value=true;
        const valid=()=>!controller.signal.aborted&&sequence===generation&&account.value===owner&&scope.value===captured;
        try{
            await changeOrganization(command,captured,controller.signal);
            return valid();
        }catch{return false;}
        finally{
            requests.delete(controller);
            if(!quiet&&valid())busy.value=false;
        }
    }
    return {busy,submit,abort,account,scope};
}
