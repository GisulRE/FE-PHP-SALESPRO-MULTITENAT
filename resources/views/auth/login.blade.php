<?php
$initialCompany = $initialCompany ?? null;
$initialNit = $initialNit ?? (old('nit_login') ?? \Illuminate\Support\Facades\Cookie::get('remember_nit') ?? session('login_nit') ?? '');
$defaultLogoUrl = $defaultLogoUrl ?? (file_exists(public_path('logo/logo.png')) ? url('public/logo/logo.png') : null);

$activeTheme = ($initialCompany && !empty($initialCompany['theme'])) ? $initialCompany['theme'] : 'default.css';
$activeTitle = ($initialCompany && !empty($initialCompany['site_title'])) ? $initialCompany['site_title'] : 'GISUL POS';
$activeLogoUrl = ($initialCompany && !empty($initialCompany['logo_url'])) ? $initialCompany['logo_url'] : $defaultLogoUrl;
$activeCompanyName = ($initialCompany && !empty($initialCompany['name'])) ? $initialCompany['name'] : null;
$hasInitialCompany = !empty($initialCompany);
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title id="page-title">{{ $activeTitle }} - Iniciar Sesión</title>
    <meta name="description" content="">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="all,follow">
    <!-- Bootstrap CSS-->
    <link rel="stylesheet" href="/public/vendor/bootstrap/css/bootstrap.min.css" type="text/css">
    <!-- Font Awesome CSS-->
    <link rel="stylesheet" href="/public/vendor/font-awesome/css/font-awesome.min.css" type="text/css">
    <!-- Google fonts - Inter -->
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap">
    <!-- theme stylesheet-->
    <link rel="stylesheet" href="/public/css/style.default.css" id="theme-stylesheet" type="text/css">
    <link rel="stylesheet" href="/public/css/custom-{{ $activeTheme }}" type="text/css">
    <link rel="stylesheet" href="/public/css/dark-mode.css" type="text/css" id="dark-mode-style">
    <script>
        (function() {
            var theme = localStorage.getItem('theme');
            if (theme === 'dark' || (!theme && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.classList.add('dark-mode');
                document.addEventListener('DOMContentLoaded', function() {
                    document.body.classList.add('dark-mode');
                });
            }
        })();
    </script>
    <!-- Favicon-->
    @if(!empty($activeLogoUrl))
        <link id="dynamic-favicon" rel="icon" type="image/png" href="{{ $activeLogoUrl }}" />
    @else
        <link id="dynamic-favicon" rel="icon" type="image/png" href="/public/logo/logo.png" />
    @endif

    <style>
        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background-color: #f1f5f9;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0;
            transition: background-color 0.3s ease, color 0.3s ease;
        }

        .login-card-container {
            width: 100%;
            max-width: 440px;
            padding: 15px;
        }

        .login-card {
            background: #ffffff;
            border-radius: 16px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08), 0 4px 6px rgba(0, 0, 0, 0.04);
            border: 1px solid #e2e8f0;
            padding: 2.5rem 2rem;
            position: relative;
            transition: all 0.3s ease;
        }

        .login-brand {
            margin-bottom: 1.75rem;
            text-align: center;
        }

        .brand-logo-wrap {
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
            min-height: 64px;
        }

        .login-brand .logo-img {
            max-height: 68px;
            max-width: 220px;
            object-fit: contain;
            border-radius: 10px;
            transition: opacity 0.25s ease, transform 0.25s ease;
        }

        .brand-logo-fallback {
            width: 62px;
            height: 62px;
            border-radius: 14px;
            background: linear-gradient(135deg, #0284c7 0%, #2563eb 100%);
            color: #ffffff;
            font-size: 1.45rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            letter-spacing: 0.5px;
            box-shadow: 0 6px 16px rgba(2, 132, 199, 0.25);
        }

        .login-brand h2 {
            font-size: 1.55rem;
            font-weight: 700;
            color: #0f172a;
            letter-spacing: -0.4px;
            margin: 0;
            line-height: 1.25;
        }

        .login-brand p {
            color: #64748b;
            font-size: 0.88rem;
            margin-top: 5px;
            margin-bottom: 0;
        }

        /* Company selector bar inside login form */
        .company-selector-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 14px;
            border-radius: 12px;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            transition: all 0.2s ease;
        }

        .company-selector-box.is-identified {
            border-color: rgba(2, 132, 199, 0.35);
            background: rgba(2, 132, 199, 0.05);
        }

        .company-selector-box.is-empty {
            border-style: dashed;
            border-color: #94a3b8;
            cursor: pointer;
        }

        .company-selector-box.is-empty:hover {
            border-color: #0284c7;
            background: rgba(2, 132, 199, 0.05);
        }

        .company-selector-info {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }

        .company-selector-icon {
            width: 34px;
            height: 34px;
            border-radius: 9px;
            background: #e0f2fe;
            color: #0284c7;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 0.95rem;
        }

        .company-selector-box.is-identified .company-selector-icon {
            background: #dcfce7;
            color: #16a34a;
        }

        .company-selector-text {
            min-width: 0;
        }

        .company-selector-nit {
            font-size: 0.92rem;
            font-weight: 600;
            color: #0f172a;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .company-selector-meta {
            font-size: 0.76rem;
            color: #64748b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .btn-change-company {
            flex-shrink: 0;
            border-radius: 8px;
            font-size: 0.78rem;
            font-weight: 600;
            padding: 6px 11px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #0284c7;
            cursor: pointer;
            transition: all 0.18s ease;
        }

        .btn-change-company:hover {
            background: #0284c7;
            border-color: #0284c7;
            color: #ffffff;
        }

        .modern-form-group {
            margin-bottom: 1.3rem;
            text-align: left;
        }

        .modern-form-group label {
            display: block;
            font-size: 0.85rem;
            font-weight: 600;
            color: #334155;
            margin-bottom: 6px;
        }

        .modern-input-group {
            position: relative;
            display: flex;
            align-items: center;
        }

        .modern-input-group .input-icon {
            position: absolute;
            left: 14px;
            color: #94a3b8;
            font-size: 1.1rem;
            pointer-events: none;
            z-index: 5;
        }

        .modern-input-group input.form-control {
            height: 48px;
            padding-left: 44px;
            padding-right: 40px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background-color: #f8fafc;
            color: #0f172a;
            font-size: 0.95rem;
            font-weight: 500;
            transition: all 0.2s ease;
        }

        .modern-input-group input.form-control:focus {
            background-color: #ffffff;
            border-color: #0284c7;
            box-shadow: 0 0 0 4px rgba(2, 132, 199, 0.15);
            outline: none;
        }

        .toggle-pwd-btn {
            position: absolute;
            right: 12px;
            background: none;
            border: none;
            color: #94a3b8;
            padding: 4px 8px;
            cursor: pointer;
            z-index: 5;
        }

        .toggle-pwd-btn:hover {
            color: #0284c7;
        }

        .btn-modern-submit {
            height: 48px;
            border-radius: 10px;
            background: linear-gradient(135deg, #0284c7 0%, #2563eb 100%);
            border: none;
            color: #ffffff;
            font-weight: 600;
            font-size: 1rem;
            letter-spacing: 0.3px;
            width: 100%;
            box-shadow: 0 4px 12px rgba(2, 132, 199, 0.3);
            transition: all 0.2s ease;
            margin-top: 0.75rem;
        }

        .btn-modern-submit:hover {
            background: linear-gradient(135deg, #0369a1 0%, #1d4ed8 100%);
            box-shadow: 0 6px 16px rgba(2, 132, 199, 0.4);
            transform: translateY(-1px);
            color: #fff;
        }

        .login-theme-btn {
            position: absolute;
            top: 20px;
            right: 20px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            color: #475569;
            border-radius: 50%;
            width: 38px;
            height: 38px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .login-theme-btn:hover {
            background: #e2e8f0;
            color: #0284c7;
        }

        /* NIT Identification Modal Styles */
        .nit-modal .modal-content {
            border-radius: 16px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 24px 48px rgba(15, 23, 42, 0.22);
            overflow: hidden;
        }

        .nit-modal .modal-header {
            border-bottom: 1px solid #e2e8f0;
            padding: 1.25rem 1.5rem 1rem;
            align-items: center;
        }

        .nit-modal-title-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .nit-modal-badge-icon {
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: linear-gradient(135deg, #0284c7 0%, #2563eb 100%);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            flex-shrink: 0;
        }

        .nit-modal .modal-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: #0f172a;
            margin: 0;
        }

        .nit-modal-subtitle {
            font-size: 0.82rem;
            color: #64748b;
            margin: 2px 0 0;
        }

        .nit-modal .modal-body {
            padding: 1.4rem 1.5rem 1.5rem;
        }

        .nit-search-row {
            display: flex;
            gap: 8px;
        }

        .nit-search-row .modern-input-group {
            flex: 1;
        }

        .nit-search-row input.form-control {
            padding-right: 14px;
        }

        .btn-nit-search {
            height: 48px;
            padding: 0 18px;
            border-radius: 10px;
            background: #0f172a;
            color: #ffffff;
            border: none;
            font-weight: 600;
            font-size: 0.9rem;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.18s ease;
        }

        .btn-nit-search:hover {
            background: #1e293b;
            color: #ffffff;
        }

        .btn-nit-search:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        .nit-preview-box {
            margin-top: 1.15rem;
            border-radius: 14px;
            padding: 1.15rem;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            display: none;
        }

        .nit-preview-box.is-found {
            display: block;
            border-color: rgba(22, 163, 74, 0.35);
            background: linear-gradient(180deg, rgba(240, 253, 244, 0.9) 0%, #ffffff 100%);
        }

        .nit-preview-box.is-loading {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            color: #475569;
            font-size: 0.9rem;
            padding: 1.25rem;
        }

        .nit-preview-box.is-error {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            border-color: rgba(220, 38, 38, 0.3);
            background: #fef2f2;
            color: #b91c1c;
            font-size: 0.88rem;
        }

        .nit-preview-company {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .nit-preview-logo-wrap {
            width: 64px;
            height: 64px;
            border-radius: 12px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            flex-shrink: 0;
            padding: 6px;
        }

        .nit-preview-logo-wrap img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }

        .nit-preview-logo-fallback {
            width: 100%;
            height: 100%;
            border-radius: 8px;
            background: linear-gradient(135deg, #0284c7 0%, #2563eb 100%);
            color: #ffffff;
            font-weight: 700;
            font-size: 1.2rem;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .nit-preview-details {
            min-width: 0;
            flex: 1;
        }

        .nit-verified-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.72rem;
            font-weight: 600;
            color: #15803d;
            background: #dcfce7;
            padding: 2px 8px;
            border-radius: 999px;
            margin-bottom: 4px;
        }

        .nit-preview-title {
            font-size: 1.05rem;
            font-weight: 700;
            color: #0f172a;
            margin: 0;
            word-break: break-word;
        }

        .nit-preview-sub {
            font-size: 0.8rem;
            color: #64748b;
            margin: 2px 0 0;
        }

        .btn-confirm-company {
            margin-top: 1rem;
            height: 44px;
            border-radius: 10px;
            background: linear-gradient(135deg, #16a34a 0%, #059669 100%);
            border: none;
            color: #ffffff;
            font-weight: 600;
            font-size: 0.94rem;
            width: 100%;
            box-shadow: 0 4px 12px rgba(22, 163, 74, 0.28);
            transition: all 0.2s ease;
            cursor: pointer;
        }

        .btn-confirm-company:hover {
            background: linear-gradient(135deg, #15803d 0%, #047857 100%);
            transform: translateY(-1px);
            color: #ffffff;
        }

        /* DARK MODE STYLES FOR MODERN LOGIN & MODAL */
        body.dark-mode {
            background-color: #090d16 !important;
            color: #f8fafc !important;
        }

        body.dark-mode .login-card {
            background: #0f172a !important;
            border-color: #1e293b !important;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.6) !important;
        }

        body.dark-mode .login-brand h2 {
            color: #f8fafc !important;
        }

        body.dark-mode .login-brand p {
            color: #94a3b8 !important;
        }

        body.dark-mode .company-selector-box {
            background: #1e293b !important;
            border-color: #334155 !important;
        }

        body.dark-mode .company-selector-box.is-identified {
            background: rgba(2, 132, 199, 0.12) !important;
            border-color: rgba(56, 189, 248, 0.35) !important;
        }

        body.dark-mode .company-selector-nit {
            color: #f8fafc !important;
        }

        body.dark-mode .company-selector-meta {
            color: #94a3b8 !important;
        }

        body.dark-mode .btn-change-company {
            background: #0f172a !important;
            border-color: #334155 !important;
            color: #38bdf8 !important;
        }

        body.dark-mode .btn-change-company:hover {
            background: #0284c7 !important;
            border-color: #0284c7 !important;
            color: #ffffff !important;
        }

        body.dark-mode .modern-form-group label {
            color: #cbd5e1 !important;
        }

        body.dark-mode .modern-input-group input.form-control {
            background-color: #1e293b !important;
            border-color: #334155 !important;
            color: #ffffff !important;
        }

        body.dark-mode .modern-input-group input.form-control:focus {
            background-color: #162032 !important;
            border-color: #38bdf8 !important;
            box-shadow: 0 0 0 4px rgba(56, 189, 248, 0.2) !important;
        }

        body.dark-mode .modern-input-group input:-webkit-autofill,
        body.dark-mode .modern-input-group input:-webkit-autofill:hover,
        body.dark-mode .modern-input-group input:-webkit-autofill:focus,
        body.dark-mode .modern-input-group input:-webkit-autofill:active {
            -webkit-text-fill-color: #ffffff !important;
            -webkit-box-shadow: 0 0 0px 1000px #1e293b inset !important;
            transition: background-color 5000s ease-in-out 0s;
        }

        body.dark-mode .login-theme-btn {
            background: #1e293b !important;
            border-color: #334155 !important;
            color: #f8fafc !important;
        }

        body.dark-mode .login-theme-btn:hover {
            background: #334155 !important;
            color: #38bdf8 !important;
        }

        body.dark-mode .custom-control-label {
            color: #cbd5e1 !important;
        }

        body.dark-mode .forgot-pass-link {
            color: #38bdf8 !important;
        }

        body.dark-mode .nit-modal .modal-content {
            background: #0f172a !important;
            border-color: #1e293b !important;
            color: #f8fafc !important;
        }

        body.dark-mode .nit-modal .modal-header {
            border-bottom-color: #1e293b !important;
        }

        body.dark-mode .nit-modal .modal-title {
            color: #f8fafc !important;
        }

        body.dark-mode .nit-modal-subtitle {
            color: #94a3b8 !important;
        }

        body.dark-mode .nit-modal .close {
            color: #94a3b8 !important;
            text-shadow: none !important;
        }

        body.dark-mode .btn-nit-search {
            background: #0284c7 !important;
        }

        body.dark-mode .btn-nit-search:hover {
            background: #0369a1 !important;
        }

        body.dark-mode .nit-preview-box {
            background: #1e293b !important;
            border-color: #334155 !important;
            color: #cbd5e1 !important;
        }

        body.dark-mode .nit-preview-box.is-found {
            background: linear-gradient(180deg, rgba(22, 163, 74, 0.14) 0%, #1e293b 100%) !important;
            border-color: rgba(34, 197, 94, 0.35) !important;
        }

        body.dark-mode .nit-preview-box.is-error {
            background: rgba(220, 38, 38, 0.14) !important;
            border-color: rgba(248, 113, 113, 0.35) !important;
            color: #fca5a5 !important;
        }

        body.dark-mode .nit-preview-logo-wrap {
            background: #0f172a !important;
            border-color: #334155 !important;
        }

        body.dark-mode .nit-preview-title {
            color: #f8fafc !important;
        }

        body.dark-mode .nit-preview-sub {
            color: #94a3b8 !important;
        }
    </style>

    <script type="text/javascript" src="/public/vendor/jquery/jquery.min.js"></script>
    <script type="text/javascript" src="/public/vendor/jquery/bootstrap-datepicker.min.js"></script>
    <script type="text/javascript" src="/public/vendor/popper.js/umd/popper.min.js"></script>
    <script type="text/javascript" src="/public/vendor/bootstrap/js/bootstrap.min.js"></script>
    <script type="text/javascript" src="/public/vendor/jquery.cookie/jquery.cookie.js"></script>
    {!! RecaptchaV3::initJs() !!}
</head>

<body>
    <div class="login-card-container">
        <div class="login-card">
            <button type="button" id="login-theme-toggle" class="login-theme-btn" title="Cambiar Tema (Modo Nocturno)">
                <i class="fa fa-moon-o" id="login-theme-icon"></i>
            </button>

            <div class="login-brand">
                <div class="brand-logo-wrap">
                    <img id="brand-logo-img"
                        src="{{ $activeLogoUrl ?: '' }}"
                        class="logo-img"
                        alt="Logo {{ $activeTitle }}"
                        style="{{ empty($activeLogoUrl) ? 'display:none;' : '' }}">
                    <div id="brand-logo-fallback"
                        class="brand-logo-fallback"
                        style="{{ !empty($activeLogoUrl) ? 'display:none;' : '' }}">
                        {{ strtoupper(substr($activeTitle, 0, 2)) }}
                    </div>
                </div>
                <h2 id="brand-company-name">{{ $activeTitle }}</h2>
                <p id="brand-company-subtitle">
                    @if($activeCompanyName && strcasecmp($activeCompanyName, $activeTitle) !== 0)
                        {{ $activeCompanyName }}
                    @else
                        Ingresa tus credenciales para acceder al sistema
                    @endif
                </p>
            </div>

            @if (session()->has('delete_message'))
                <div class="alert alert-danger alert-dismissible fade show text-center mb-4">
                    <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                    {{ session()->get('delete_message') }}
                </div>
            @endif

            @if ($errors->has('nit_login') && strpos($errors->first('nit_login'), 'suspendido') !== false)
                <div class="alert alert-danger alert-dismissible fade show text-center mb-4">
                    <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                    <strong>Acceso bloqueado:</strong> {{ $errors->first('nit_login') }}
                </div>
            @endif

            <form method="POST" action="{{ route('login') }}" id="login-form">
                @csrf

                <!-- COMPONENTE EMPRESA / NIT IDENTIFICADO -->
                <div class="modern-form-group">
                    <label>Empresa (NIT) *</label>
                    <input id="login-nit" type="hidden" name="nit_login" value="{{ $initialNit }}">

                    <div id="company-selector-box" class="company-selector-box {{ $hasInitialCompany ? 'is-identified' : 'is-empty' }}">
                        <div class="company-selector-info">
                            <div class="company-selector-icon">
                                <i id="company-selector-icon-i" class="fa {{ $hasInitialCompany ? 'fa-check-circle' : 'fa-building-o' }}"></i>
                            </div>
                            <div class="company-selector-text">
                                <div id="company-selector-nit" class="company-selector-nit">
                                    @if($hasInitialCompany)
                                        NIT: {{ $initialCompany['nit'] }}
                                    @elseif(!empty($initialNit))
                                        NIT: {{ $initialNit }}
                                    @else
                                        Seleccionar empresa
                                    @endif
                                </div>
                                <div id="company-selector-meta" class="company-selector-meta">
                                    @if($hasInitialCompany)
                                        {{ $initialCompany['name'] }}
                                    @else
                                        Digita tu NIT para cargar logo y nombre
                                    @endif
                                </div>
                            </div>
                        </div>
                        <button type="button" id="btn-open-nit-modal" class="btn-change-company">
                            <i class="fa fa-exchange mr-1"></i>
                            <span id="btn-open-nit-modal-text">{{ $hasInitialCompany ? 'Cambiar' : 'Ingresar NIT' }}</span>
                        </button>
                    </div>

                    @if ($errors->has('nit_login'))
                        <small class="text-danger font-weight-bold mt-1 d-block">{{ $errors->first('nit_login') }}</small>
                    @endif
                </div>

                <!-- CAMPO USUARIO -->
                <div class="modern-form-group">
                    <label for="login-username">{{ trans('file.UserName') }} *</label>
                    <div class="modern-input-group">
                        <i class="fa fa-user-o input-icon"></i>
                        <input id="login-username" type="text" name="name" required class="form-control"
                            placeholder="Nombre de usuario" value="{{ old('name') ?? \Illuminate\Support\Facades\Cookie::get('remember_username') }}">
                    </div>
                    @if ($errors->has('name'))
                        <small class="text-danger font-weight-bold mt-1 d-block">{{ $errors->first('name') }}</small>
                    @endif
                </div>

                <!-- CAMPO CONTRASEÑA -->
                <div class="modern-form-group">
                    <label for="login-password">{{ trans('file.Password') }} *</label>
                    <div class="modern-input-group">
                        <i class="fa fa-lock input-icon"></i>
                        <input id="login-password" type="password" name="password" required class="form-control"
                            placeholder="••••••••" value="">
                        <button type="button" id="toggle-password" class="toggle-pwd-btn" title="Mostrar/Ocultar contraseña">
                            <i class="fa fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="form-group mt-2 mb-3">
                    {!! RecaptchaV3::field('login') !!}
                    @if ($errors->has('g-recaptcha-response'))
                        <small class="text-danger font-weight-bold d-block">{{ $errors->first('g-recaptcha-response') }}</small>
                    @endif
                </div>

                <div class="d-flex align-items-center justify-content-between mb-4">
                    <div class="custom-control custom-checkbox">
                        <input type="checkbox" name="remember" class="custom-control-input" id="remember" {{ old('remember') || true ? 'checked' : '' }}>
                        <label class="custom-control-label" for="remember" style="font-size: 0.85rem; cursor: pointer;">Recordar sesión</label>
                    </div>
                    <div>
                        <a href="{{ route('password.request') }}" class="forgot-pass-link" style="font-size: 0.85rem; text-decoration: none; font-weight: 500;">{{ trans('file.Forgot Password?') }}</a>
                    </div>
                </div>

                <button type="submit" class="btn btn-modern-submit">{{ trans('file.LogIn') }}</button>
            </form>

            <div class="text-center mt-4 pt-3 border-top" style="border-color: rgba(148, 163, 184, 0.15) !important;">
                <p class="mb-1" style="font-size: 0.82rem; color: #94a3b8;">
                    {{ trans('file.Developed By') }} <a href="http://www.gisul.com.bo/" class="external font-weight-bold" style="color: #0284c7; text-decoration: none;">Gisul S.R.L.</a>
                </p>
                <span class="badge badge-secondary px-2 py-1 mt-1" style="font-size: 0.75rem; background-color: #334155; color: #cbd5e1;">v2.5.2-20261113</span>
            </div>
        </div>
    </div>

    <!-- MODAL DE IDENTIFICACIÓN DE EMPRESA POR NIT -->
    <div class="modal fade nit-modal" id="nit-company-modal" tabindex="-1" role="dialog" aria-labelledby="nitCompanyModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document" style="max-width: 440px;">
            <div class="modal-content">
                <div class="modal-header">
                    <div class="nit-modal-title-wrap">
                        <div class="nit-modal-badge-icon">
                            <i class="fa fa-building"></i>
                        </div>
                        <div>
                            <h5 class="modal-title" id="nitCompanyModalLabel">Identificar Empresa</h5>
                            <p class="nit-modal-subtitle">Ingresa el NIT para cargar el nombre y logo de tu empresa</p>
                        </div>
                    </div>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Cerrar" id="nit-modal-close-btn">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="modern-form-group mb-0">
                        <label for="modal-nit-input">Número de NIT</label>
                        <div class="nit-search-row">
                            <div class="modern-input-group">
                                <i class="fa fa-id-card-o input-icon"></i>
                                <input id="modal-nit-input" type="text" class="form-control" placeholder="Ej: 1020304050" maxlength="30" autocomplete="off">
                            </div>
                            <button type="button" id="modal-nit-search-btn" class="btn-nit-search">
                                <i class="fa fa-search mr-1"></i>Buscar
                            </button>
                        </div>
                    </div>

                    <!-- Estado de carga -->
                    <div id="nit-preview-loading" class="nit-preview-box">
                        <i class="fa fa-spinner fa-spin"></i>
                        <span>Buscando empresa...</span>
                    </div>

                    <!-- Estado de error -->
                    <div id="nit-preview-error" class="nit-preview-box">
                        <i class="fa fa-exclamation-circle mt-1"></i>
                        <span id="nit-preview-error-text">No se encontró ninguna empresa con ese NIT.</span>
                    </div>

                    <!-- Vista previa de empresa encontrada -->
                    <div id="nit-preview-found" class="nit-preview-box">
                        <div class="nit-preview-company">
                            <div class="nit-preview-logo-wrap">
                                <img id="modal-preview-logo" src="" alt="Logo empresa" style="display:none;">
                                <div id="modal-preview-logo-fallback" class="nit-preview-logo-fallback" style="display:none;">EP</div>
                            </div>
                            <div class="nit-preview-details">
                                <div class="nit-verified-pill">
                                    <i class="fa fa-check-circle"></i> Empresa identificada
                                </div>
                                <h6 id="modal-preview-title" class="nit-preview-title"></h6>
                                <p id="modal-preview-sub" class="nit-preview-sub"></p>
                            </div>
                        </div>
                        <button type="button" id="modal-confirm-company-btn" class="btn-confirm-company">
                            <i class="fa fa-arrow-right mr-1"></i> Continuar a Iniciar Sesión
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script type="text/javascript">
        $(document).ready(function() {
            var lookupUrl = @json(route('login.company_by_nit'));
            var defaultLogoUrl = @json($defaultLogoUrl);
            var activeCompany = @json($initialCompany);
            var pendingCompany = null;
            var lookupDebounceTimer = null;
            var currentLookupRequest = null;

            function getInitials(text) {
                if (!text) return 'GP';
                var words = $.trim(text).split(/\s+/);
                if (words.length >= 2) {
                    return (words[0].charAt(0) + words[1].charAt(0)).toUpperCase();
                }
                return words[0].substring(0, 2).toUpperCase();
            }

            function setLogoElement($img, $fallback, logoUrl, label) {
                $fallback.text(getInitials(label));
                if (logoUrl) {
                    $img.off('error load')
                        .on('error', function() {
                            $img.hide();
                            $fallback.css('display', 'inline-flex');
                        })
                        .on('load', function() {
                            $fallback.hide();
                            $img.show();
                        })
                        .attr('src', logoUrl)
                        .attr('alt', 'Logo ' + (label || ''))
                        .show();
                    $fallback.hide();
                } else {
                    $img.hide().attr('src', '');
                    $fallback.css('display', 'inline-flex');
                }
            }

            function applyCompanyBranding(company) {
                activeCompany = company;
                var title = company.site_title || company.name || 'GISUL POS';
                var legalName = company.name || '';
                var logoToUse = company.logo_url || defaultLogoUrl;

                // Update login card branding
                setLogoElement($('#brand-logo-img'), $('#brand-logo-fallback'), logoToUse, title);
                $('#brand-company-name').text(title);
                if (legalName && legalName.toLowerCase() !== title.toLowerCase()) {
                    $('#brand-company-subtitle').text(legalName);
                } else {
                    $('#brand-company-subtitle').text('Ingresa tus credenciales para acceder al sistema');
                }

                // Update page title & favicon
                document.title = title + ' - Iniciar Sesión';
                if (logoToUse) {
                    $('#dynamic-favicon').attr('href', logoToUse);
                }

                // Update hidden NIT input & selector bar
                $('#login-nit').val(company.nit);
                $('#company-selector-box').removeClass('is-empty').addClass('is-identified');
                $('#company-selector-icon-i').removeClass('fa-building-o').addClass('fa-check-circle');
                $('#company-selector-nit').text('NIT: ' + company.nit);
                $('#company-selector-meta').text(legalName || title);
                $('#btn-open-nit-modal-text').text('Cambiar');

                // Persist NIT for convenience on reload
                try {
                    localStorage.setItem('login_nit', company.nit);
                    if (typeof $.cookie === 'function') {
                        $.cookie('remember_nit', company.nit, { expires: 365, path: '/' });
                    }
                } catch (e) {}
            }

            function resetModalPreview() {
                pendingCompany = null;
                $('#nit-preview-loading').removeClass('is-loading').hide();
                $('#nit-preview-error').removeClass('is-error').hide();
                $('#nit-preview-found').removeClass('is-found').hide();
            }

            function showModalLoading() {
                pendingCompany = null;
                $('#nit-preview-error').removeClass('is-error').hide();
                $('#nit-preview-found').removeClass('is-found').hide();
                $('#nit-preview-loading').addClass('is-loading').show();
            }

            function showModalError(msg) {
                pendingCompany = null;
                $('#nit-preview-loading').removeClass('is-loading').hide();
                $('#nit-preview-found').removeClass('is-found').hide();
                $('#nit-preview-error-text').text(msg || 'No se encontró ninguna empresa con ese NIT.');
                $('#nit-preview-error').addClass('is-error').show();
            }

            function showModalFound(company) {
                pendingCompany = company;
                $('#nit-preview-loading').removeClass('is-loading').hide();
                $('#nit-preview-error').removeClass('is-error').hide();

                var title = company.site_title || company.name;
                var subParts = ['NIT: ' + company.nit];
                if (company.name && company.name.toLowerCase() !== title.toLowerCase()) {
                    subParts.unshift(company.name);
                }

                setLogoElement(
                    $('#modal-preview-logo'),
                    $('#modal-preview-logo-fallback'),
                    company.logo_url || null,
                    title
                );
                $('#modal-preview-title').text(title);
                $('#modal-preview-sub').text(subParts.join(' · '));
                $('#nit-preview-found').addClass('is-found').show();
            }

            function lookupNit(nit, options) {
                options = options || {};
                var cleanNit = $.trim(nit || '');

                if (currentLookupRequest && currentLookupRequest.readyState !== 4) {
                    currentLookupRequest.abort();
                }

                if (!cleanNit) {
                    if (!options.silent) {
                        showModalError('Por favor ingresa un número de NIT.');
                    }
                    return;
                }

                if (!options.silent) {
                    showModalLoading();
                    $('#modal-nit-search-btn').prop('disabled', true);
                }

                currentLookupRequest = $.ajax({
                    url: lookupUrl,
                    method: 'GET',
                    dataType: 'json',
                    data: { nit: cleanNit }
                }).done(function(res) {
                    if (res && res.found && res.company) {
                        if (options.autoApply) {
                            applyCompanyBranding(res.company);
                        } else {
                            showModalFound(res.company);
                        }
                    } else {
                        if (options.silent) {
                            openNitModal(cleanNit);
                        } else {
                            showModalError((res && res.message) ? res.message : 'No se encontró ninguna empresa con ese NIT.');
                        }
                    }
                }).fail(function(xhr, status) {
                    if (status === 'abort') return;
                    if (!options.silent) {
                        showModalError('No se pudo consultar el NIT en este momento. Intenta nuevamente.');
                    }
                }).always(function() {
                    if (!options.silent) {
                        $('#modal-nit-search-btn').prop('disabled', false);
                    }
                });
            }

            function openNitModal(prefillNit) {
                resetModalPreview();
                var nitToFill = typeof prefillNit === 'string' ? prefillNit : ($('#login-nit').val() || '');
                $('#modal-nit-input').val(nitToFill);
                $('#nit-company-modal').modal('show');
                if (activeCompany && $.trim(nitToFill) === String(activeCompany.nit)) {
                    showModalFound(activeCompany);
                }
            }

            // Focus input when modal opens
            $('#nit-company-modal').on('shown.bs.modal', function() {
                $('#modal-nit-input').trigger('focus').select();
            });

            // Open modal triggers
            $('#btn-open-nit-modal').on('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                openNitModal();
            });

            $('#company-selector-box').on('click', function() {
                if ($(this).hasClass('is-empty')) {
                    openNitModal();
                }
            });

            // Search button click
            $('#modal-nit-search-btn').on('click', function() {
                lookupNit($('#modal-nit-input').val());
            });

            // Debounced live search while typing NIT in modal
            $('#modal-nit-input').on('input', function() {
                clearTimeout(lookupDebounceTimer);
                var val = $.trim($(this).val());
                if (val.length < 4) {
                    resetModalPreview();
                    return;
                }
                lookupDebounceTimer = setTimeout(function() {
                    lookupNit(val);
                }, 500);
            });

            // Enter key inside modal input: search or confirm if already matched
            $('#modal-nit-input').on('keydown', function(e) {
                if (e.key === 'Enter' || e.keyCode === 13) {
                    e.preventDefault();
                    clearTimeout(lookupDebounceTimer);
                    var currentVal = $.trim($(this).val());
                    if (pendingCompany && String(pendingCompany.nit) === currentVal) {
                        $('#modal-confirm-company-btn').trigger('click');
                    } else {
                        lookupNit(currentVal);
                    }
                }
            });

            // Confirm identified company
            $('#modal-confirm-company-btn').on('click', function() {
                if (!pendingCompany) return;
                applyCompanyBranding(pendingCompany);
                $('#nit-company-modal').modal('hide');
                setTimeout(function() {
                    $('#login-username').trigger('focus');
                }, 250);
            });

            // Toggle password visibility
            $(document).on('click', '#toggle-password', function(e) {
                e.preventDefault();
                e.stopPropagation();
                var $input = $('#login-password');
                var currentType = $input.attr('type');
                var newType = currentType === 'password' ? 'text' : 'password';
                $input.attr('type', newType);
                $(this).find('i').toggleClass('fa-eye fa-eye-slash');
            });

            // Remember session & prefill NIT + Username
            var isRemembered = localStorage.getItem('login_remember') === 'true' || (typeof $.cookie === 'function' && $.cookie('login_remember') === 'true');
            var savedNit = localStorage.getItem('login_nit') || (typeof $.cookie === 'function' ? $.cookie('remember_nit') : '');
            var savedUser = localStorage.getItem('login_username') || (typeof $.cookie === 'function' ? $.cookie('remember_username') : '');

            if (savedUser && !$('#login-username').val()) {
                $('#login-username').val(savedUser);
            }
            if (isRemembered || savedNit || savedUser) {
                $('#remember').prop('checked', true);
            }

            // Initial company resolution on page load
            var hasNitErrors = {{ $errors->has('nit_login') ? 'true' : 'false' }};
            if (activeCompany) {
                // Already preloaded server-side; ensure logo error fallback is bound
                applyCompanyBranding(activeCompany);
            } else if ($('#login-nit').val()) {
                lookupNit($('#login-nit').val(), { silent: true, autoApply: true });
            } else if (savedNit) {
                $('#login-nit').val(savedNit);
                lookupNit(savedNit, { silent: true, autoApply: true });
            } else if (!hasNitErrors) {
                // First-time visitor without NIT: automatically open the NIT modal
                setTimeout(function() {
                    openNitModal('');
                }, 150);
            }

            // Ensure NIT is set before submitting login form
            $('#login-form').on('submit', function(e) {
                var nit = $.trim($('#login-nit').val());
                if (!nit) {
                    e.preventDefault();
                    openNitModal('');
                    return false;
                }

                var isChecked = $('#remember').is(':checked');
                var user = $('#login-username').val();

                if (isChecked) {
                    localStorage.setItem('login_remember', 'true');
                    if (nit) localStorage.setItem('login_nit', nit);
                    if (user) localStorage.setItem('login_username', user);

                    if (typeof $.cookie === 'function') {
                        $.cookie('login_remember', 'true', { expires: 365, path: '/' });
                        if (nit) $.cookie('remember_nit', nit, { expires: 365, path: '/' });
                        if (user) $.cookie('remember_username', user, { expires: 365, path: '/' });
                    }
                } else {
                    localStorage.removeItem('login_remember');
                    localStorage.removeItem('login_nit');
                    localStorage.removeItem('login_username');

                    if (typeof $.cookie === 'function') {
                        $.cookie('login_remember', null, { path: '/' });
                        $.cookie('remember_nit', null, { path: '/' });
                        $.cookie('remember_username', null, { path: '/' });
                    }
                }
            });

            // Theme Toggle Handler on Login
            function updateLoginThemeIcon() {
                var icon = document.getElementById('login-theme-icon');
                if (!icon) return;
                if (document.documentElement.classList.contains('dark-mode') || document.body.classList.contains('dark-mode')) {
                    icon.className = 'fa fa-sun-o';
                } else {
                    icon.className = 'fa fa-moon-o';
                }
            }
            updateLoginThemeIcon();

            $('#login-theme-toggle').on('click', function(e) {
                e.preventDefault();
                var isDark = $('body').toggleClass('dark-mode').hasClass('dark-mode');
                $('html').toggleClass('dark-mode', isDark);
                localStorage.setItem('theme', isDark ? 'dark' : 'light');
                updateLoginThemeIcon();
            });
        });
    </script>
</body>

</html>
