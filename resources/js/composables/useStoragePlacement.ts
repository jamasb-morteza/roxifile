import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { validScope } from '@/lib/browserStorageAccount';
import { index, update } from '@/routes/storage-placement';
import type { PlacementRule, PlacementSnapshot } from '@/lib/storagePlacement';

export function useStoragePlacement(){
    const page=usePage();
    const account=computed(()=>Number(page.props.auth?.user?.id));
    const scope=computed(()=>validScope(page.props.offlineScope)?page.props.offlineScope.account:null);
    const busy=ref(false),error=ref<'conflict'|'failed'|null>(null);
    const snapshot=ref<PlacementSnapshot|null>(null);
    let request:AbortController|undefined;
    function clear(){request?.abort();request=undefined;busy.value=false;error.value=null;snapshot.value=null;}
    watch([account,scope],clear,{flush:'sync'});onBeforeUnmount(clear);
    async function run(rules?:PlacementRule[],revision?:number):Promise<boolean>{
        if(!scope.value||!account.value||busy.value)return false;
        const captured=scope.value,owner=account.value,controller=new AbortController();request=controller;busy.value=true;error.value=null;
        const valid=()=>request===controller&&!controller.signal.aborted&&scope.value===captured&&account.value===owner;
        try{
            const headers:Record<string,string>={Accept:'application/json','X-Roxifile-Offline-Scope':captured};
            if(rules!==undefined){
                headers['Content-Type']='application/json';
                headers['X-XSRF-TOKEN']=decodeURIComponent(document.cookie.split('; ').find(row=>row.startsWith('XSRF-TOKEN='))?.slice(11)??'');
            }
            const response=await fetch(rules===undefined?index.url():update.url(),{method:rules===undefined?'GET':'PUT',headers,body:rules===undefined?undefined:JSON.stringify({rules,revision}),cache:'no-store',redirect:'error',signal:AbortSignal.any([controller.signal,AbortSignal.timeout(30000)])});
            if(!valid())return false;
            if(response.status===409){error.value='conflict';return false;}
            if(rules!==undefined){if(response.status!==204)throw Error('Save failed');return true;}
            if(!response.ok)throw Error('Load failed');
            const value=await response.json() as PlacementSnapshot;
            if(!valid())return false;
            if(!Array.isArray(value.rules)||!Array.isArray(value.connections)||!Array.isArray(value.folders)||!Number.isSafeInteger(value.revision))throw Error('Invalid snapshot');
            snapshot.value=value;return true;
        }catch{if(valid())error.value='failed';return false;}
        finally{if(request===controller){request=undefined;busy.value=false;}}
    }
    return {snapshot,busy,error,account,scope,clear,load:()=>run(),save:(rules:PlacementRule[],revision:number)=>run(rules,revision)};
}
