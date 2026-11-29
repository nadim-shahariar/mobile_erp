@php
    $shopLogo = (string) config('erp.company.logo_path');
    if ($shopLogo) {
        $tabIcon = route('branding.logo', ['v' => substr(hash('sha256', $shopLogo), 0, 12)]);
    } else {
        $shopInitials = collect(preg_split('/\s+/', trim((string) config('erp.company.name'))))->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#5954d6"/><text x="32" y="40" text-anchor="middle" font-family="sans-serif" font-size="25" font-weight="700" fill="white">'.htmlspecialchars($shopInitials, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</text></svg>';
        $tabIcon = 'data:image/svg+xml,'.rawurlencode($svg);
    }
@endphp
<link rel="icon" href="{{ $tabIcon }}">
