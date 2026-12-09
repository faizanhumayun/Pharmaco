{{--
    Pharmaco's icon, and what makes it installable as an app of its own.

    The manifest (public/manifest.webmanifest) lets Edge or Chrome offer
    "Install this site as an app": Pharmaco then opens in its own window,
    with its own icon in the Start menu and on the taskbar, and no address
    bar. The kit's shortcuts open the same window directly (--app).

    Every icon here, and the shop kits' Pharmaco.ico and AppIcon.icns, is
    drawn from marketing/logo/pharmaco-mark.svg by marketing/logo/icons.mjs.
    In a page the mark is <x-logo-mark>.
--}}
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
<link rel="icon" type="image/png" href="{{ asset('icons/pharmaco-192.png') }}" sizes="192x192">
<link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
<link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
