<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->isLocale('fa') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('Shared files') }} · RoxiFile</title>
    <style nonce="{{ $nonce }}">
        :root{color-scheme:light dark;font-family:system-ui,sans-serif;--bg:#f4f5f7;--card:#fff;--text:#182133;--muted:#677184;--line:#e1e5eb;--accent:#365dc4}
        @media(prefers-color-scheme:dark){:root{--bg:#10141d;--card:#171e2a;--text:#eef2f8;--muted:#aab5c5;--line:#2d3747;--accent:#7e9fff}}
        *{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text)}main{max-width:880px;margin:3rem auto;padding:0 1rem}header{display:flex;align-items:center;gap:1rem;margin-bottom:1.5rem}.logo{background:var(--accent);color:white;border-radius:12px;width:44px;height:44px;display:grid;place-items:center;font-weight:800}h1{font-size:1.55rem;margin:.25rem 0;overflow-wrap:anywhere}p{color:var(--muted);line-height:1.55;margin:.4rem 0}.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:1.25rem;margin-bottom:1rem}a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}button,.button{display:inline-flex;align-items:center;justify-content:center;gap:.4rem;border:1px solid var(--line);border-radius:8px;background:var(--card);color:var(--text);padding:.55rem .8rem;cursor:pointer;font:inherit;text-decoration:none}button.primary{background:var(--accent);color:#fff;border-color:transparent}button:disabled{opacity:.5;cursor:not-allowed}select,input{padding:.65rem;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--text);font:inherit;min-width:0}label{display:block;margin:.75rem 0 .3rem}.row{display:flex;align-items:center;gap:.75rem;padding:.8rem 0;border-bottom:1px solid var(--line);flex-wrap:wrap}.row:last-child{border-bottom:0}.name{flex:1;min-width:150px;overflow-wrap:anywhere}.muted{font-size:.85rem;color:var(--muted)}.actions{display:flex;gap:.4rem;flex-wrap:wrap}.notice{color:var(--muted);font-size:.9rem;margin-top:.8rem}#message{white-space:pre-wrap;overflow-wrap:anywhere}nav{display:flex;gap:1rem;margin:.8rem 0}footer{font-size:.8rem;color:var(--muted);text-align:center;margin-top:2rem}
    </style>
</head>
<body>
<main>
    <header><div class="logo">R</div><div><strong>RoxiFile</strong><p class="muted">{{ __('Secure sharing') }}</p></div></header>
    @if (!$authorized)
        <section class="card">
            <h1>{{ __('Protected share') }}</h1>
            @if ($recipientDenied)
                <p>{{ __('Sign in with the invited, verified RoxiFile account to access this share.') }}</p>
                <a class="button" href="{{ route('login') }}">{{ __('Log in') }}</a>
            @else
                <p>{{ __('Enter the password provided by the sender.') }}</p>
                <form id="unlock" action="{{ route('public-shares.unlock', $token) }}" method="post">
                    @csrf
                    <label for="password">{{ __('Password') }}</label>
                    <input type="password" id="password" name="password" required maxlength="72" autocomplete="current-password">
                    <button type="submit" class="primary">{{ __('Unlock') }}</button>
                </form>
            @endif
        </section>
    @else
        <section class="card">
            <h1 dir="auto">{{ $shareName }}</h1>
            <p>{{ $permission === 'viewer' ? __('Preview access') : __('Preview and download access') }}</p>
            <div class="actions">
                <p role="status" aria-live="polite">{{ __('Remaining transfers') }}: <strong id="remaining-transfers">{{ $remaining ?? __('Unlimited') }}</strong></p>
                <button type="button" id="refresh-quota">{{ __('Refresh remaining transfers') }}</button>
            </div>
            <p id="quota-message" class="muted" role="status" aria-live="polite"></p>
            @if ($directory)
                <nav aria-label="{{ __('Shared folder') }}">
                    <a href="{{ route('public-shares.show', $token) }}">{{ __('Shared folder') }}</a>
                    @if ($directory->id !== $root_id)<span> / </span><span dir="auto">{{ $directory->name }}</span>@endif
                </nav>
            @endif
            @foreach ($folders as $folder)
                <div class="row"><span aria-hidden="true">📁</span><a class="name" dir="auto" href="{{ route('public-shares.show', ['token' => $token, 'directory_id' => $folder->id]) }}">{{ $folder->name }}</a></div>
            @endforeach
            @if ($directory && $folders->hasPages())
                <nav>@if ($folders->previousPageUrl())<a href="{{ $folders->appends(['directory_id' => $directory->id])->previousPageUrl() }}">{{ __('Previous') }}</a>@endif
                    @if ($folders->nextPageUrl())<a href="{{ $folders->appends(['directory_id' => $directory->id])->nextPageUrl() }}">{{ __('Next') }}</a>@endif</nav>
            @endif
            @foreach ($files as $file)
                <div class="row">
                    <span aria-hidden="true">📄</span><div class="name"><strong dir="auto">{{ $file->name }}</strong><div class="muted">{{ number_format($file->size / 1024, 1) }} KiB · {{ $file->mime_type }}</div></div>
                    <div class="actions">
                        @if ($access->canPreview($file))
                            <button type="button" data-transfer data-preview="1" data-prepare="{{ route('public-shares.prepare', [$token, $file->id]) }}" data-status="{{ route('public-shares.status', [$token, $file->id]) }}" data-download="{{ route('public-shares.download', [$token, $file->id]) }}" @disabled($remaining === 0)>{{ __('Preview') }}</button>
                        @endif
                        @if ($permission === 'downloader')
                            <button type="button" class="primary" data-transfer data-preview="0" data-prepare="{{ route('public-shares.prepare', [$token, $file->id]) }}" data-status="{{ route('public-shares.status', [$token, $file->id]) }}" data-download="{{ route('public-shares.download', [$token, $file->id]) }}" @disabled($remaining === 0)>{{ __('Download') }}</button>
                        @endif
                        @if ($canSave)
                            <button type="button" data-save-url="{{ route('shared-copies.link', [$token, $file->id]) }}" data-name="{{ $file->name }}" @disabled($remaining === 0)>{{ __('Save to my library') }}</button>
                        @elseif ($permission === 'downloader' && $guest && $remaining !== 0)
                            <a class="button" href="{{ route('login') }}">{{ __('Sign in to save to your library') }}</a>
                        @elseif ($permission === 'downloader' && !$guest && !$canSave)
                            <a class="button" href="{{ route('verification.notice') }}">{{ __('Verify your email to save files') }}</a>
                        @endif
                    </div>
                </div>
            @endforeach
            @if ($files->hasPages())
                <nav>@if ($files->previousPageUrl())<a href="{{ $files->appends(['directory_id' => $directory?->id])->previousPageUrl() }}">{{ __('Previous') }}</a>@endif
                    @if ($files->nextPageUrl())<a href="{{ $files->appends(['directory_id' => $directory?->id])->nextPageUrl() }}">{{ __('Next') }}</a>@endif</nav>
            @endif
            @if ($files->isEmpty() && count($folders) === 0)<p>{{ __('No available files.') }}</p>@endif
            <p class="notice">{{ __('Each preview, download or accepted library copy consumes one transfer. Access may be revoked at any time.') }}</p>
            <p class="notice">{{ __('Preparation and status checks are free. A transfer is counted when delivery is authorized or a library copy is accepted, even if delivery later fails or is interrupted.') }}</p>
            <p class="notice">{{ __('Preview is not copy protection. Recipients can retain received content. Revocation does not recall existing copies or interrupt an already authorized response.') }}</p>
        </section>
    @endif
    @if ($canSave)
        <section class="card" id="save-panel" hidden>
            <h1>{{ __('Save to my library') }}</h1>
            <p>{{ __('Create an independent copy in your own Telegram storage. Your storage and temporary transfer quotas apply.') }}</p>
            <form id="save-form">
                <label for="save-name">{{ __('Name') }}</label><input id="save-name" maxlength="255" required>
                <label for="save-folder">{{ __('Destination folder') }}</label><select id="save-folder"></select>
                <label for="save-connection">{{ __('Upload storage source') }}</label><select id="save-connection" required></select>
                <p class="muted">{{ __('Only connected, unencrypted destinations are supported.') }}</p>
                <button type="submit" class="primary" id="save-submit">{{ __('Save') }}</button>
                <button type="button" id="save-cancel">{{ __('Cancel') }}</button>
            </form>
            <p id="save-message" role="status" aria-live="polite"></p>
            <a href="{{ route('files.index') }}" id="save-library" hidden>{{ __('Open File Manager') }}</a>
        </section>
    @endif
    <p id="message" role="status" aria-live="polite"></p>
    <footer>{{ __('Files are delivered by RoxiFile without sharing Telegram credentials.') }}</footer>
</main>
<script nonce="{{ $nonce }}">
    const csrf = {{ Illuminate\Support\Js::from($csrf) }};
    const message = document.getElementById('message');
    async function json(url, method = 'GET', body = undefined) {
        const response = await fetch(url, {method, credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf}, body:body === undefined ? undefined : JSON.stringify(body)});
        if (!response.ok) throw new Error(response.status === 429 ? {{ Illuminate\Support\Js::from(__('Too many requests. Try again later.')) }} : {{ Illuminate\Support\Js::from(__('Access denied or file unavailable.')) }});
        return response.json();
    }
    @if ($authorized)
    let remainingTransfers = {{ Illuminate\Support\Js::from($remaining) }};
    let quotaBusy = false, transferBusy = false, accessLost = false;
    const quotaMessage = document.getElementById('quota-message');
    const refreshButton = document.getElementById('refresh-quota');
    const exhausted = () => accessLost || remainingTransfers === 0;
    function syncQuotaButtons() {
        document.querySelectorAll('[data-transfer]').forEach(button => button.disabled = exhausted() || transferBusy);
        document.querySelectorAll('[data-save-url], [data-prepared-submit]').forEach(button => button.disabled = exhausted() || button.dataset.submitted === '1');
    }
    async function refreshQuota() {
        if (quotaBusy) return;
        quotaBusy = true; refreshButton.disabled = true;
        try {
            const response = await fetch({{ Illuminate\Support\Js::from(route('public-shares.quota', $token)) }}, {credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json'}});
            if (response.status === 403 || response.status === 404) {
                accessLost = true;
                document.getElementById('remaining-transfers').textContent = '—';
                throw new Error({{ Illuminate\Support\Js::from(__('Access denied or file unavailable.')) }});
            }
            if (!response.ok) throw new Error({{ Illuminate\Support\Js::from(__('Could not refresh the transfer limit. Try again.')) }});
            const data = await response.json();
            if (!(data.remaining === null || Number.isSafeInteger(data.remaining) && data.remaining >= 0)) throw new Error({{ Illuminate\Support\Js::from(__('Could not refresh the transfer limit. Try again.')) }});
            accessLost = false;
            remainingTransfers = data.remaining;
            document.getElementById('remaining-transfers').textContent = remainingTransfers === null ? {{ Illuminate\Support\Js::from(__('Unlimited')) }} : String(remainingTransfers);
            quotaMessage.textContent = exhausted() ? {{ Illuminate\Support\Js::from(__('Transfer limit reached.')) }} : '';
        } catch(error) {
            quotaMessage.textContent = error.message;
        } finally {
            quotaBusy = false; refreshButton.disabled = false;
            syncQuotaButtons();
        }
    }
    refreshButton.addEventListener('click', refreshQuota);
    // Refresh on return to the share after opening a prepared file. The
    // snapshot is advisory; the server always rechecks quota at dispatch.
    let transferRequested = false;
    window.addEventListener('focus', () => { if (transferRequested) { transferRequested = false; refreshQuota(); } });
    @endif
    @if ($canSave)
    const savePanel = document.getElementById('save-panel');
    const saveForm = document.getElementById('save-form');
    const saveName = document.getElementById('save-name');
    const saveFolder = document.getElementById('save-folder');
    const saveConnection = document.getElementById('save-connection');
    const saveSubmit = document.getElementById('save-submit');
    const saveMessage = document.getElementById('save-message');
    const saveLibrary = document.getElementById('save-library');
    let saveUrl = '', requestId = '', saveGeneration = 0, saveBusy = false;
    async function saveJson(url, method = 'GET', data = undefined) {
        const response = await fetch(url,{method,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},body:data===undefined?undefined:JSON.stringify(data)});
        const body = await response.json().catch(()=>({}));
        if (!response.ok) throw new Error(response.status === 422 && body.errors ? Object.values(body.errors).flat().join(' ') : {{ Illuminate\Support\Js::from(__('Access denied or file unavailable.')) }});
        return body;
    }
    document.querySelectorAll('[data-save-url]').forEach(button=>button.addEventListener('click',async()=>{
        if(saveBusy||exhausted())return;
        const generation=++saveGeneration;
        saveUrl=button.dataset.saveUrl; saveName.value=button.dataset.name; requestId='';
        savePanel.hidden=false; saveForm.hidden=false; saveLibrary.hidden=true;
        saveSubmit.disabled=true; saveMessage.textContent={{ Illuminate\Support\Js::from(__('Loading…')) }};
        saveFolder.replaceChildren(); saveConnection.replaceChildren();
        savePanel.scrollIntoView({block:'nearest'});
        try{
            const options=await saveJson({{ Illuminate\Support\Js::from(route('shared-copies.options')) }});
            if(generation!==saveGeneration)return;
            requestId=options.request_id;
            saveFolder.add(new Option({{ Illuminate\Support\Js::from(__('Root folder')) }},''));
            for(const folder of options.directories)saveFolder.add(new Option(folder.path,String(folder.id)));
            for(const connection of options.connections)saveConnection.add(new Option(connection.name,String(connection.id)));
            saveSubmit.disabled=!options.connections.length;
            saveMessage.textContent=options.connections.length?'':{{ Illuminate\Support\Js::from(__('A connected, unencrypted storage source is required.')) }};
        }catch(error){if(generation===saveGeneration)saveMessage.textContent=error.message;}
    }));
    document.getElementById('save-cancel').addEventListener('click',()=>{if(!saveBusy){++saveGeneration;savePanel.hidden=true;}});
    saveForm.addEventListener('submit',async event=>{
        event.preventDefault();
        // An already opened form must permit idempotent retry of an ambiguous copy request. The server rechecks authorization and quota for new copies.
        if(saveBusy||!requestId||!saveConnection.value)return;
        saveBusy=true; saveSubmit.disabled=true;
        let accepted=false;
        try{
            const result=await saveJson(saveUrl,'POST',{request_id:requestId,name:saveName.value,directory_id:saveFolder.value?Number(saveFolder.value):null,connection_id:Number(saveConnection.value)});
            accepted=true;
            void refreshQuota();
            saveForm.hidden=true;saveLibrary.hidden=false;
            saveMessage.textContent={{ Illuminate\Support\Js::from(__('Copy accepted. Track progress in File Manager.')) }};
            const operationsUrl={{ Illuminate\Support\Js::from(route('file-operations.index')) }};
            for(let i=0;i<60;i++){
                const data=await saveJson(operationsUrl+'?ids[]='+encodeURIComponent(result.operation_id));
                const operation=data.operations.find(item=>item.operation_id===result.operation_id);
                if(!operation)break;
                if(operation.status==='completed'){saveMessage.textContent={{ Illuminate\Support\Js::from(__('File saved to your library.')) }};break;}
                if(['failed','cancelled','needs_review'].includes(operation.status)){saveMessage.textContent={{ Illuminate\Support\Js::from(__('Copy requires attention. Open File Manager for details.')) }};break;}
                saveMessage.textContent={{ Illuminate\Support\Js::from(__('Copy in progress')) }}+' · '+operation.status+' · '+operation.progress+'%';
                await new Promise(resolve=>setTimeout(resolve,2500));
            }
        }catch(error){saveMessage.textContent=accepted?{{ Illuminate\Support\Js::from(__('Copy accepted. Track progress in File Manager.')) }}:error.message;}
        finally{saveBusy=false;if(!accepted)saveSubmit.disabled=false;}
    });
    @endif
    document.getElementById('unlock')?.addEventListener('submit', async event => {
        event.preventDefault();
        const button = event.target.querySelector('button');
        button.disabled = true;
        try { await json(event.target.action, 'POST', {password: document.getElementById('password').value}); location.reload(); }
        catch { message.textContent = {{ Illuminate\Support\Js::from(__('Incorrect password or access unavailable.')) }}; button.disabled = false; }
    });
    @if ($authorized)
    document.querySelectorAll('[data-transfer]').forEach(button => button.addEventListener('click', async () => {
        if (button.disabled || exhausted()) return;
        const preview = button.dataset.preview === '1';
        transferBusy = true; syncQuotaButtons();
        message.textContent = {{ Illuminate\Support\Js::from(__('Preparing file…')) }};
        try {
            await json(button.dataset.prepare, 'POST', {preview});
            let ready = false;
            for (let i = 0; i < 60; i++) {
                const state = await json(button.dataset.status + '?preview=' + (preview ? '1' : '0'));
                if (state.ready) { ready = true; break; }
                if (['failed','cancelled','needs_review'].includes(state.status)) break;
                await new Promise(resolve => setTimeout(resolve, 2500));
            }
            if (!ready) throw new Error({{ Illuminate\Support\Js::from(__('File is not ready. Try again later.')) }});
            // A deliberate second click avoids popup blockers and makes transfer counting explicit.
            const form = document.createElement('form');
            form.method = 'POST'; form.action = button.dataset.download; form.target = '_blank'; form.rel = 'noopener noreferrer';
            for (const [name,value] of [['_token',csrf],['preview',preview ? '1' : '0']]) {
                const input = document.createElement('input'); input.type='hidden'; input.name=name; input.value=value; form.append(input);
            }
            const submit = document.createElement('button'); submit.type='submit'; submit.className='primary'; submit.textContent = {{ Illuminate\Support\Js::from(__('Open prepared file')) }};
            submit.dataset.preparedSubmit = '1';
            submit.disabled = exhausted();
            form.append(submit);
            message.textContent = {{ Illuminate\Support\Js::from(__('File ready.')) }} + ' ';
            message.append(form);
            form.addEventListener('submit', event => {
                if (exhausted() || submit.disabled) { event.preventDefault(); return; }
                submit.dataset.submitted = '1';
                submit.disabled = true;
                transferRequested = true;
                setTimeout(() => { message.textContent = {{ Illuminate\Support\Js::from(__('Transfer requested. Refresh the remaining limit after delivery.')) }}; }, 0);
            });
        } catch(error) { message.textContent = error.message; }
        finally { transferBusy = false; syncQuotaButtons(); }
    }));
    @endif
</script>
</body>
</html>
