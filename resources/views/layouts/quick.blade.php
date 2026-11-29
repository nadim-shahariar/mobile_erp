<!DOCTYPE html><html lang="{{ app()->getLocale() }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ config('erp.company.name') }} · Quick view</title>
    <x-erp.favicon />@vite(['resources/css/app.css','resources/js/app.js'])@livewireStyles</head><body class="admin-shell bg-slate-50 text-slate-900"><main class="min-w-0 p-3 sm:p-5">@if(session('success'))<p role="status" class="mb-3 rounded-lg bg-green-50 p-3 text-sm text-green-800">{{ session('success') }}</p>@endif @if(session('error'))<p role="alert" class="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{{ session('error') }}</p>@endif @if($errors->any())<div class="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-700">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif{{ $slot }}</main>@livewireScripts
<script>
if(!window.__giQuickInit){
 window.__giQuickInit=true;
 const keepQuick=function(){if(window.parent!==window){const url=new URL(location.href);url.searchParams.set('quick','1');history.replaceState(history.state,'',url.href);}};
 keepQuick(); document.addEventListener('livewire:navigated',keepQuick);
 document.addEventListener('click',function(event){const link=event.target.closest('a[href]');if(!link||link.target==='_blank'||link.hasAttribute('download'))return;const url=new URL(link.href,location.href);if(url.origin===location.origin&&(/^\/invoices\//.test(url.pathname)||/\/memo$/.test(url.pathname))){link.target='_blank';link.rel='noopener';return;}if(url.origin===location.origin){url.searchParams.set('quick','1');link.href=url.href;}},true);
 document.addEventListener('keydown',function(event){if(event.key==='Escape')window.parent.postMessage({type:'gi-close-quick'},location.origin);});
}
</script></body></html>
