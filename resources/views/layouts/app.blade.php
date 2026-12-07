<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', config('app.name', 'Mailer'))</title>

    {{--
        Self-contained admin chrome. The package ships markup using Bootstrap 4
        classes; this CDN stylesheet keeps the admin UI working out of the box.
        Publish `mailer.views` and override this layout to integrate with the
        host app's own styling.
    --}}
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css" integrity="sha384-xOolHFLEh07PJGoPkLv1IbcEPTNtaed2xpHsD9ESMhqIYd0nLMwNLD69Npy4HI+N" crossorigin="anonymous">

    @stack('styles')
</head>
<body>
    <main class="py-4">
        @yield('content')
    </main>

    @stack('scripts')
</body>
</html>
