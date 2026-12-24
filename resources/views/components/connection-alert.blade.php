{{-- Panel 20 saniye boyunca sunucudan yanıt alamazsa ekrandaki değerlerin eski olduğunu söyler. --}}
<div
    wire:ignore
    x-data="{ lastResponseAt: Date.now(), now: Date.now() }"
    x-init="
        setInterval(() => now = Date.now(), 1000);
        Livewire.hook('commit', ({ succeed }) => succeed(() => lastResponseAt = Date.now()));
        document.addEventListener('visibilitychange', () => { if (! document.hidden) { lastResponseAt = now = Date.now() } });
    "
>
    <div x-show="now - lastResponseAt > 20000" style="display: none" role="alert" class="fixed inset-x-4 bottom-4 z-50 mx-auto max-w-xl rounded-lg border border-red-400/60 bg-red-950 px-4 py-3 text-sm font-semibold text-red-100 shadow-2xl">
        Sunucuya ulaşılamıyor. Ekrandaki değerler güncel değil; gönderilen komutlar iletilmemiş olabilir.
    </div>
</div>
