<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Workspace') · GatePassQR</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    @if(file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <link rel="stylesheet" href="{{ route('local-assets.css', ['v' => filemtime(resource_path('css/app.css'))]) }}">
        <script type="module" src="{{ route('local-assets.js') }}"></script>
    @endif
    @stack('head')
</head>
<body>
@hasSection('public-content')
    @yield('public-content')
@else
@auth
        <div class="shell {{ auth()->user()->role === 'administrator' ? 'shell-no-sidebar' : '' }}">
        @if(auth()->user()->role !== 'administrator')
        <aside class="sidebar" id="sidebar">
            <a class="brand" href="{{ route('dashboard') }}">
                <img class="brand-logo" src="{{ asset('images/chmsu_logo.jpg') }}" alt="CHMSU official logo">
                <span><strong>GatePass<span>QR</span></strong><small>Campus access</small></span>
            </a>
            <div class="nav-caption">WORKSPACE</div>
            <nav class="main-nav" aria-label="Main navigation">
                <a class="nav-link {{ request()->routeIs('dashboard', 'security.dashboard') ? 'active' : '' }}" href="{{ auth()->user()->role === 'security' ? route('security.dashboard') : route('dashboard') }}"><i data-lucide="layout-dashboard"></i>{{ auth()->user()->role === 'security' ? 'Security dashboard' : 'Overview' }}</a>
                @if(in_array(auth()->user()->role, ['security', 'laboratory', 'office'], true))
                    <a class="nav-link {{ request()->routeIs('scanner') ? 'active' : '' }}" href="{{ route('scanner') }}"><i data-lucide="scan-line"></i>Scan access</a>
                @endif
                @if(auth()->user()->role === 'laboratory' && auth()->user()->laboratory)
                    <a class="nav-link {{ request()->routeIs('laboratory.dashboard') ? 'active' : '' }}" href="{{ route('laboratory.dashboard', ['laboratoryCode' => auth()->user()->laboratory->code]) }}"><i data-lucide="layout-dashboard"></i>Lab dashboard</a>
                    <a class="nav-link {{ request()->routeIs('laboratory.entry.*') ? 'active' : '' }}" href="{{ route('laboratory.entry.create', ['laboratoryCode' => auth()->user()->laboratory->code]) }}"><i data-lucide="log-in"></i>Record entry</a>
                    <a class="nav-link {{ request()->routeIs('laboratory.visitors') ? 'active' : '' }}" href="{{ route('laboratory.visitors') }}"><i data-lucide="contact-round"></i>Lab visitors</a>
                @elseif(auth()->user()->role === 'office' && session('office_workspace_id'))
                    <a class="nav-link {{ request()->routeIs('visitors.*') ? 'active' : '' }}" href="{{ route('visitors.index') }}"><i data-lucide="contact-round"></i>Incoming visitors</a>
                @elseif(auth()->user()->role === 'security')
                    <a class="nav-link {{ request()->routeIs('visitors.*') ? 'active' : '' }}" href="{{ route('visitors.index') }}"><i data-lucide="contact-round"></i>Visitors</a>
                    <a class="nav-link {{ request()->routeIs('security.notifications') ? 'active' : '' }}" href="{{ route('security.notifications') }}"><i data-lucide="bell"></i>Notifications</a>
                @endif
                @if(in_array(auth()->user()->role, ['security', 'laboratory', 'office'], true))
                    <a class="nav-link {{ request()->routeIs('logs.*') ? 'active' : '' }}" href="{{ route('logs.index') }}"><i data-lucide="list-filter"></i>Access log</a>
                    <a class="nav-link {{ request()->routeIs('reports.*') ? 'active' : '' }}" href="{{ route('reports.index') }}"><i data-lucide="chart-no-axes-column-increasing"></i>Reports</a>
                @endif
            </nav>
            <div class="sidebar-bottom">
                <div class="campus-chip"><span class="live-dot"></span><span>Campus network</span><strong>Online</strong></div>
                <div class="profile-mini">
                    <span class="avatar">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>
                    <span class="profile-copy"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->role === 'office' && session('office_workspace_label') ? session('office_workspace_label') : str_replace('_', ' ', ucfirst(auth()->user()->role)) }}</small></span>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="icon-button" type="submit" title="Sign out" aria-label="Sign out"><i data-lucide="log-out"></i></button></form>
                </div>
            </div>
        </aside>
        @endif
        <main class="main-area">
            <header class="topbar">
                @if(auth()->user()->role !== 'administrator')<button class="icon-button menu-button" type="button" data-menu-toggle aria-label="Open navigation"><i data-lucide="menu"></i></button>@endif
                <div class="breadcrumbs"><a href="{{ route('dashboard') }}">GatePassQR</a><i data-lucide="chevron-right"></i><strong>@yield('section', 'Overview')</strong></div>
                <div class="topbar-right"><span class="today-label">{{ now()->format('l, d M Y') }}</span><span class="topbar-separator"></span><span class="topbar-role">{{ auth()->user()->role === 'office' && session('office_workspace_label') ? session('office_workspace_label') : str_replace('_', ' ', ucfirst(auth()->user()->role)) }}</span>
                    @if(auth()->user()->role === 'office' && session('office_workspace_id'))
                        <a class="button button-secondary button-small" href="{{ route('office.password.edit') }}">Change office password</a>
                        <form method="POST" action="{{ route('office.switch') }}" class="office-switch-form">@csrf<button class="button button-secondary button-small" type="submit">Switch office</button></form>
                    @endif
                    @if(auth()->user()->role === 'administrator')<form method="POST" action="{{ route('logout') }}">@csrf<button class="button button-secondary button-small" type="submit">Sign out</button></form>@endif
                </div>
            </header>
            <div class="page-wrap">
                @if(session('status'))<div class="notice notice-success"><i data-lucide="circle-check"></i><span>{{ session('status') }}</span></div>@endif
                @if(session('warning'))<div class="notice notice-warning" role="status"><i data-lucide="triangle-alert"></i><span>{{ session('warning') }}</span></div>@endif
                @if($errors->any())<div class="notice notice-error"><i data-lucide="triangle-alert"></i><span>{{ $errors->first() }}</span></div>@endif
                @yield('content')
            </div>
        </main>
    </div>
@else
    @yield('public-content')
@endauth
@endif
<script src="https://unpkg.com/lucide@0.468.0/dist/umd/lucide.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
@stack('scripts')
</body>
</html>
