<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->isLocale('fa') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ __('File request') }} · RoxiFile</title>
    <style nonce="{{ $nonce }}">
        :root{color-scheme:light dark;font-family:system-ui,sans-serif;--bg:#f4f5f7;--card:#fff;--text:#182133;--muted:#677184;--line:#e1e5eb;--accent:#365dc4}
        @media(prefers-color-scheme:dark){:root{--bg:#10141d;--card:#171e2a;--text:#eef2f8;--muted:#aab5c5;--line:#2d3747;--accent:#7e9fff}}
        *{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text)}main{max-width:620px;margin:3rem auto;padding:0 1rem}header{display:flex;align-items:center;gap:1rem;margin-bottom:1.5rem}.logo{background:var(--accent);color:white;border-radius:12px;width:44px;height:44px;display:grid;place-items:center;font-weight:800}h1{font-size:1.55rem;margin:.25rem 0;overflow-wrap:anywhere}p{color:var(--muted);line-height:1.6;margin:.5rem 0;overflow-wrap:anywhere}.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:1.25rem;margin-bottom:1rem}button{border:0;border-radius:8px;background:var(--accent);color:#fff;padding:.75rem 1rem;cursor:pointer;font:inherit;width:100%;margin-top:1rem}button:disabled{opacity:.5;cursor:not-allowed}input{display:block;width:100%;padding:.75rem;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--text);font:inherit;min-width:0}input[type=file]{border-style:dashed;padding:1rem}label{display:block;margin:1rem 0 .35rem;font-size:.9rem;font-weight:600}.muted{font-size:.85rem;color:var(--muted)}progress{width:100%;accent-color:var(--accent)}#message{white-space:pre-wrap;overflow-wrap:anywhere}footer{text-align:center;font-size:.8rem;color:var(--muted);margin-top:2rem}
    </style>
</head>
<body>
<main>
    <header><div class="logo">R</div><div><strong>RoxiFile</strong><p class="muted">{{ __('File request') }}</p></div></header>
    <section class="card">
        @if (!$authorized)
            <h1>{{ __('Protected file request') }}</h1>
            <p>{{ __('Enter the password provided by the sender.') }}</p>
            <form id="unlock" method="post" action="{{ route('public-file-requests.unlock', $token) }}">
                @csrf
                <label for="password">{{ __('Password') }}</label>
                <input id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required>
                <button type="submit">{{ __('Unlock') }}</button>
            </form>
        @else
            <h1 dir="auto">{{ $title }}</h1>
            @if ($description)<p dir="auto">{{ $description }}</p>@endif
            <p>{{ __('Upload-only access. You cannot view or download any files in the destination folder.') }}</p>
            @if ($remaining > 0 && $maxBytes > 0)
                <p class="muted">{{ __('Remaining submissions') }}: {{ $remaining }} · {{ __('Maximum file size') }}: {{ number_format($maxBytes / 1048576, 2) }} MiB</p>
                <form id="upload" action="{{ route('public-file-requests.submit', $token) }}" method="post" enctype="multipart/form-data">
                    @csrf
                    <label for="sender">{{ __('Your name (optional)') }}</label>
                    <input id="sender" name="sender_name" maxlength="100" autocomplete="name">
                    <label for="file">{{ __('Select file') }}</label>
                    <input id="file" name="file" type="file" required>
                    <p class="muted">{{ __('Each accepted submission consumes the request quota, even if storage fails. Send only files you are authorized to share.') }}</p>
                    <button type="submit">{{ __('Submit file') }}</button>
                </form>
                <progress id="progress" value="0" max="100" hidden aria-label="{{ __('Upload progress') }}"></progress>
            @else
                <p>{{ __('This file request has reached its submission limit.') }}</p>
            @endif
        @endif
        <p id="message" role="status" aria-live="polite"></p>
    </section>
    <footer>{{ __('Files are delivered by RoxiFile without sharing Telegram credentials.') }}</footer>
</main>
<script nonce="{{ $nonce }}">
    const csrf = {{ Illuminate\Support\Js::from($csrf) }};
    const message = document.getElementById('message');
    const genericError = {{ Illuminate\Support\Js::from(__('Upload unavailable. Contact the request owner or try again later.')) }};
    function errorMessage(status, body) {
        if (status === 429) return {{ Illuminate\Support\Js::from(__('Too many requests. Try again later.')) }};
        if (status === 422 && body?.errors) return Object.values(body.errors).flat().join(' ');
        return genericError;
    }
    document.getElementById('unlock')?.addEventListener('submit', async event => {
        event.preventDefault();
        const button = event.target.querySelector('button');
        button.disabled = true;
        try {
            const response = await fetch(event.target.action, {method:'POST', credentials:'same-origin', cache:'no-store', headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf}, body:JSON.stringify({password:document.getElementById('password').value})});
            if (!response.ok) throw new Error({{ Illuminate\Support\Js::from(__('Incorrect password or access unavailable.')) }});
            location.reload();
        } catch(error) { message.textContent = error.message; button.disabled = false; }
    });
    const upload = document.getElementById('upload');
    upload?.addEventListener('submit', async event => {
        event.preventDefault();
        const file = document.getElementById('file').files[0];
        const max = {{ (int) $maxBytes }};
        if (!file || file.size < 1 || file.size > max) { message.textContent = {{ Illuminate\Support\Js::from(__('This file exceeds the remaining request limits.')) }}; return; }
        const button = upload.querySelector('button');
        if (button.disabled) return;
        button.disabled = true;
        const progress = document.getElementById('progress'); progress.hidden = false; progress.value = 0;
        message.textContent = {{ Illuminate\Support\Js::from(__('Submitting file…')) }};
        let reserved = false;
        try {
            const result = await new Promise((resolve,reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST',upload.action);
                xhr.setRequestHeader('Accept','application/json');
                xhr.setRequestHeader('X-CSRF-TOKEN',csrf);
                xhr.upload.onprogress = e => { if (e.lengthComputable) progress.value = Math.round(e.loaded / e.total * 100); };
                xhr.onload = () => {
                    let body; try { body = JSON.parse(xhr.responseText); } catch { body = {}; }
                    if (xhr.status === 202 && /^[a-f0-9]{64}$/.test(body.receipt)) resolve(body);
                    else reject(new Error(errorMessage(xhr.status,body)));
                };
                xhr.onerror = () => reject(new Error({{ Illuminate\Support\Js::from(__('Submission result unknown. Check with the owner before retrying.')) }}));
                xhr.send(new FormData(upload));
            });
            reserved = true;
            progress.value = 0;
            message.textContent = {{ Illuminate\Support\Js::from(__('Submission accepted. Waiting for storage confirmation…')) }};
            const template = {{ Illuminate\Support\Js::from(route('public-file-requests.status', [$token, 'RECEIPT'])) }};
            let state = result;
            for (let attempt=0; attempt<60; attempt++) {
                if (['completed','failed','cancelled','needs_review','unavailable'].includes(state.status)) break;
                await new Promise(resolve => setTimeout(resolve,3000));
                const response = await fetch(template.replace('RECEIPT',result.receipt),{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
                if (!response.ok) throw new Error({{ Illuminate\Support\Js::from(__('Submission accepted. Final storage status is unavailable; contact the owner.')) }});
                state = await response.json();
                progress.value = state.progress || 0;
            }
            message.textContent = state.status === 'completed' ? {{ Illuminate\Support\Js::from(__('File received successfully.')) }} :
                ['failed','cancelled','needs_review','unavailable'].includes(state.status) ? {{ Illuminate\Support\Js::from(__('Submission requires owner attention.')) }} :
                {{ Illuminate\Support\Js::from(__('Submission accepted. Storage is still processing.')) }};
        } catch(error) { message.textContent = error.message; }
        finally {
            // Reload before another attempt to get current quota. No automatic resubmission.
            progress.hidden = true;
            if (reserved) {
                upload.reset();
                const next = document.createElement('button'); next.type = 'button'; next.textContent = {{ Illuminate\Support\Js::from(__('Submit another file')) }};
                next.addEventListener('click',() => location.reload()); message.append(next);
            } else button.disabled = false;
        }
    });
</script>
</body>
</html>
