<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->isLocale('fa') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer"><meta name="robots" content="noindex,nofollow">
    <title>{{ $playlist['name'] }} · RoxiFile</title>
    <meta property="og:type" content="music.playlist"><meta property="og:title" content="{{ $playlist['name'] }}">
    <meta property="og:description" content="{{ $playlist['description'] ?: __('Shared playlists') }}">
    <meta property="og:url" content="{{ $playlist['guest_url'] }}">
    @if ($playlist['cover_url'])<meta property="og:image" content="{{ $playlist['cover_url'] }}">@endif
    <style nonce="{{ $nonce }}">
        :root{color-scheme:light dark;font-family:system-ui,sans-serif;--bg:#f4f5f7;--card:#fff;--text:#182133;--muted:#677184;--line:#e1e5eb;--accent:#365dc4}
        @media(prefers-color-scheme:dark){:root{--bg:#10141d;--card:#171e2a;--text:#eef2f8;--muted:#aab5c5;--line:#2d3747;--accent:#7e9fff}}
        *{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text)}main{max-width:780px;margin:2rem auto;padding:0 1rem 8rem}header,.card{border:1px solid var(--line);border-radius:16px;background:var(--card);padding:1rem;margin-bottom:1rem}header{display:flex;align-items:center;gap:1rem;flex-wrap:wrap}img{width:108px;height:108px;border-radius:12px;object-fit:cover}h1{font-size:1.4rem;overflow-wrap:anywhere;margin:.2rem 0}p{color:var(--muted);line-height:1.5}.row{display:flex;align-items:center;gap:.6rem;padding:.7rem 0;border-bottom:1px solid var(--line)}.row:last-child{border:0}.name{flex:1;overflow-wrap:anywhere}button{font:inherit;background:var(--accent);color:white;border:0;border-radius:8px;padding:.6rem .9rem;cursor:pointer}button:disabled{opacity:.5}a{color:var(--accent)}audio,video{width:100%;max-height:230px}#player{position:sticky;bottom:1rem;box-shadow:0 5px 20px #0002}#message{overflow-wrap:anywhere}
    </style>
</head><body><main>
<header>
    @if ($playlist['cover_url'])<img src="{{ $playlist['cover_url'] }}" alt="">@endif
    <div><p>RoxiFile · {{ __('Shared playlists') }}</p><h1 dir="auto">{{ $playlist['name'] }}</h1><p dir="auto">{{ $playlist['description'] }}</p><p>{{ count($entries) }} {{ __('Tracks') }} · {{ __('Guest listening') }}</p><a href="{{ $playlist['url'] }}">{{ __('Open in RoxiFile') }}</a></div>
</header>
<section class="card">
    @forelse ($entries as $entry)
        <div class="row"><span>{{ $loop->iteration }}</span><span class="name" dir="auto">{{ $entry['name'] }}</span>
            <button type="button" data-track data-name="{{ $entry['name'] }}" data-mime="{{ $entry['mime_type'] }}" data-prepare="{{ route('shared-playlist-extras.guest.prepare',[$token,$entry['id']]) }}" data-status="{{ route('shared-playlist-extras.guest.status',[$token,$entry['id']]) }}" data-stream="{{ route('shared-playlist-extras.guest.stream',[$token,$entry['id']]) }}">{{ __('Play') }}</button>
        </div>
    @empty<p>{{ __('No available tracks.') }}</p>@endforelse
</section>
<section id="player" class="card" hidden><strong id="title"></strong><p id="message" role="status" aria-live="polite"></p><audio id="audio" controls controlslist="nodownload" hidden></audio><video id="video" controls controlslist="nodownload" hidden></video><div><button id="previous" type="button">{{ __('Previous') }}</button> <button id="next" type="button">{{ __('Next') }}</button></div></section>
</main>
<script nonce="{{ $nonce }}">
    const csrf={{ Illuminate\Support\Js::from($csrf) }};
    const buttons=[...document.querySelectorAll('[data-track]')],audio=document.getElementById('audio'),video=document.getElementById('video'),message=document.getElementById('message'),panel=document.getElementById('player');
    let generation=0,current=-1,controller;
    async function json(url,method='GET',signal){
        const res=await fetch(url,{method,signal,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','X-CSRF-TOKEN':csrf}});
        if(!res.ok)throw new Error({{ Illuminate\Support\Js::from(__('Access denied or file unavailable.')) }});
        return res.json();
    }
    async function play(index){
        const button=buttons[index];if(!button)return;
        current=index;const own=++generation;controller?.abort();controller=new AbortController();const signal=controller.signal;
        for(const media of [audio,video]){media.pause();media.removeAttribute('src');media.load();media.hidden=true;}
        panel.hidden=false;document.getElementById('title').textContent=button.dataset.name;
        document.getElementById('previous').disabled=index===0;document.getElementById('next').disabled=index===buttons.length-1;
        message.textContent={{ Illuminate\Support\Js::from(__('Preparing file…')) }};
        try{
            let state=await json(button.dataset.prepare,'POST',signal);
            for(let i=0;!state.ready&&i<60;i++){
                if(signal.aborted)return;if(['failed','cancelled','needs_review'].includes(state.status))break;
                await new Promise(resolve=>setTimeout(resolve,2500));if(signal.aborted)return;
                state=await json(button.dataset.status,'GET',signal);
            }
            if(own!==generation)return;
            if(!state.ready)throw new Error({{ Illuminate\Support\Js::from(__('File is not ready. Try again later.')) }});
            const media=button.dataset.mime.startsWith('video/')?video:audio;media.src=button.dataset.stream;media.hidden=false;message.textContent='';
            await media.play().catch(()=>{});
        }catch(error){if(own===generation)message.textContent=error.message;}
    }
    buttons.forEach((button,index)=>button.addEventListener('click',()=>play(index)));
    document.getElementById('previous').addEventListener('click',()=>play(current-1));document.getElementById('next').addEventListener('click',()=>play(current+1));
    for(const media of [audio,video]){
        media.addEventListener('error',()=>{
            if(!media.hidden&&media.hasAttribute('src')&&media.error){
                message.textContent={{ Illuminate\Support\Js::from(__('Access denied or file unavailable.')) }};
            }
        });
        media.addEventListener('ended',()=>{
            if(!media.hidden&&media.ended)void play(current+1);
        });
    }
</script></body></html>
