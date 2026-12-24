@props(['target'])

{{-- Komut sunucuya giderken düğme yazısını değiştirir; düğmeyi devre dışı bırakmaz. --}}
<span wire:loading.remove wire:target="{{ $target }}">{{ $slot }}</span>
<span wire:loading wire:target="{{ $target }}">Gönderiliyor…</span>
