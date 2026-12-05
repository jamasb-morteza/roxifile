export type UsageBucket = {count:number;bytes:number};
export type StorageQuota = {
    file_bytes:number;import_bytes:number;unpublished_upload_bytes:number;used_bytes:number;
    operation_temp_bytes:number;ingress_temp_bytes:number;temp_bytes:number;
    active_operations:number;active_file_operations:number;reserved_imports:number;reserved_uploads:number;
    limit_bytes:number;temp_limit_bytes:number;active_limit:number;remaining_bytes:number;remaining_temp_bytes:number;
};
export type StorageGroup = {id:number|string|null;label:string|null;bytes:number;count:number;trash_bytes:number};
export type StorageBreakdown = {rows:StorageGroup[];remaining_groups:number;remaining_bytes:number;remaining_count:number;remaining_trash_bytes:number};
export type ConnectionQuota = {id:number;name:string;status:string;used_bytes:number;limit_bytes:number|null;remaining_bytes:number|null;effective_remaining_bytes:number;warning_percent:number;revision:number};
export type ConnectionQuotaPage = {data:ConnectionQuota[];current_page:number;last_page:number;total:number;prev_page_url:string|null;next_page_url:string|null};
export type QuotaUnit = 'bytes'|'MiB'|'GiB';
export function quotaBytes(value:string,unit:QuotaUnit):number|null {
    if(!/^\d+$/.test(value.trim()))return null;
    const multiplier=unit==='GiB'?1024**3:unit==='MiB'?1024**2:1;
    const bytes=Number(value.trim())*multiplier;
    return Number.isSafeInteger(bytes)&&bytes>0?bytes:null;
}
export function connectionQuotaState(row:ConnectionQuota):'normal'|'near'|'full' {
    if(row.limit_bytes===null)return 'normal';
    if(row.used_bytes>=row.limit_bytes)return 'full';
    return usagePercent(row.used_bytes,row.limit_bytes)>=row.warning_percent?'near':'normal';
}
export type StorageSnapshot = {
    connection_quotas:ConnectionQuotaPage;
    generated_at:string;quota:StorageQuota;stored:UsageBucket;trash:UsageBucket;other:UsageBucket;
    accounts:StorageBreakdown;connections:StorageBreakdown;folders:StorageBreakdown;types:StorageBreakdown;
    largest:{id:number;uuid:string;name:string;bytes:number;type:string}[];
    temporary_operations:{operation:string;bytes:number;count:number}[];
    duplicates:{groups:number;extra_files:number;potential_bytes:number};
};

export function usagePercent(used:number,limit:number):number {
    if(!Number.isFinite(used)||!Number.isFinite(limit)||used<=0)return 0;
    if(limit<=0)return 100;
    return Math.max(0,Math.min(100,used/limit*100));
}
export function quotaState(used:number,limit:number):'normal'|'near'|'full' {
    if(limit<=0||used>=limit)return 'full';
    return usagePercent(used,limit)>=80?'near':'normal';
}
export function usageSegments(values:readonly number[],limit:number):number[] {
    const safe=values.map(value=>Number.isFinite(value)?Math.max(0,value):0);
    const total=safe.reduce((sum,value)=>sum+value,0);
    const denominator=Math.max(limit,total);
    return safe.map(value=>denominator>0?usagePercent(value,denominator):0);
}
