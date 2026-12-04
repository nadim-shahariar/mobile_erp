@props(['combo' => ''])
@if (filled($combo))
<span {{ $attributes->merge(['class' => 'pos-kbd-group']) }} aria-hidden="true">@foreach (explode('+', $combo) as $keyPart)<kbd class="pos-kbd">{{ $keyPart === 'Meta' ? '⌘' : $keyPart }}</kbd>@endforeach</span>
@endif
