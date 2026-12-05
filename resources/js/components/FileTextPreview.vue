<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { useLocalization } from '@/composables/useLocalization';
import { codeTokens, TEXT_EDITOR_PREVIEW_CHARS } from '@/lib/textEditor';
import { decodePreviewText, readPreviewBytes, safePreviewUrl, TEXT_PREVIEW_BYTES, type PreviewSource } from '@/lib/filePreview';
const props=defineProps<{file:PreviewSource;url:string;accountScope?:string}>();
const {t}=useLocalization();
const text=ref('');
const loading=ref(false),error=ref(false),wrap=ref(true),highlight=ref(true);
const tokens=computed(()=>highlight.value?codeTokens(text.value):[]);
const lineCount=computed(()=>{let count=1;for(let i=0;i<text.value.length;i++)if(text.value.charCodeAt(i)===10)count++;return count;});
let request:AbortController|undefined;
function release():void{request?.abort();request=undefined;text.value='';loading.value=false;error.value=false;}
async function load():Promise<void>{
    release();
    const controller=new AbortController();request=controller;
    loading.value=true;
    try{
        if(!safePreviewUrl(props.url,window.location.origin))throw new Error('Invalid source');
        const signal=AbortSignal.any([controller.signal,AbortSignal.timeout(30000)]);
        const headers:Record<string,string>={};
        if(!props.url.startsWith('blob:')&&props.accountScope)headers['X-Roxifile-Offline-Scope']=props.accountScope;
        const response=await fetch(props.url,{headers,cache:'no-store',redirect:'error',signal});
        const bytes=await readPreviewBytes(response,TEXT_PREVIEW_BYTES,signal,props.file.size);
        signal.throwIfAborted();
        if(request===controller)text.value=decodePreviewText(bytes);
    }catch{if(request===controller&&!controller.signal.aborted)error.value=true;}
    finally{if(request===controller)loading.value=false;}
}
watch(()=>[props.url,props.file.id,props.file.size,props.accountScope],()=>{void load();},{immediate:true});
onBeforeUnmount(release);
const tokenClass={plain:'',keyword:'text-violet-600 dark:text-violet-400',string:'text-emerald-700 dark:text-emerald-400',number:'text-orange-600 dark:text-orange-400',comment:'text-muted-foreground',strong:'',emphasis:'',code:''};
</script>
<template>
    <div class="min-w-0 space-y-2" data-test="file-text-preview">
        <p v-if="loading" role="status" class="text-sm">{{ t('Preparing preview…') }}</p>
        <p v-else-if="error" role="alert" class="text-sm">{{ t('Text preview requires a complete UTF-8 file of up to 1 MiB. Use Download.') }}</p>
        <template v-else>
            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" :variant="wrap?'secondary':'outline'" :aria-pressed="wrap" @click="wrap=!wrap">{{ t('Wrap lines') }}</Button>
                <Button size="sm" :variant="highlight?'secondary':'outline'" :aria-pressed="highlight" @click="highlight=!highlight">{{ t('Highlight code') }}</Button>
                <span class="text-muted-foreground text-xs">{{ lineCount }} {{ t('Lines') }}</span>
            </div>
            <pre dir="auto" class="max-h-[55dvh] overflow-auto rounded-md border bg-background p-3 font-mono text-xs leading-relaxed" :class="wrap?'whitespace-pre-wrap break-all':'whitespace-pre'" data-test="text-preview-content"><template v-if="highlight"><span v-for="(token,index) in tokens" :key="index" :class="tokenClass[token.kind]">{{ token.text }}</span>{{ text.slice(TEXT_EDITOR_PREVIEW_CHARS) }}</template><template v-else>{{ text }}</template></pre>
        </template>
    </div>
</template>
