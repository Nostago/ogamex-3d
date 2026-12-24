@php
    $liveVite = clone app(\Illuminate\Foundation\Vite::class);
    $liveVite->useScriptTagAttributes(['type' => 'module']);
    $registerErrors = $errors->getBag('register');
    $languages = ['de' => 'DE', 'en' => 'EN', 'it' => 'IT', 'nl' => 'NL', 'fr' => 'FR', 'zh-TW' => '繁體中文'];
    $info = ['legal' => route('legal.ajax'), 'privacy_policy' => route('privacypolicy.ajax'), 'terms' => route('terms.ajax'), 'contact' => route('contact.ajax'), 'rules' => route('rules.ajax')];
    // The translated sentences contain placeholder links, always terms first and privacy policy second.
    $linkTerms = function (string $html) use ($info): string {
        foreach (['terms', 'privacy_policy'] as $key) {
            $html = \Illuminate\Support\Str::replaceFirst('href="#"', 'href="'.e($info[$key]).'" data-login-info', $html);
        }
        return $html;
    };
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="OGameX - The legendary game in the space! Discover the universe together with thousands of players.">
    <meta name="theme-color" content="#020810">
    <title>{{ config('app.name', 'OGameX') }} · {{ __('t_external.login.btn') }}</title>
    <link rel="apple-touch-icon" href="/img/outgame/20da7e6c416e6cd5f8544a73f588e5.png">
    {{ $liveVite('resources/js/live3d/login.js') }}
</head>
<body class="login-page">
<div id="login-scene" aria-hidden="true"></div>
<header class="login-header">
    <a class="login-brand" href="{{ route('login') }}"><span class="login-orbit" aria-hidden="true">◈</span><span>OGameX <b>3D</b><small>ORBITAL COMMAND</small></span></a>
    <nav class="login-languages" aria-label="Language">
        @foreach($languages as $code => $label)
            <a href="{{ route('language.switch', ['lang' => $code]) }}" lang="{{ $code }}" @if(app()->getLocale() === $code) aria-current="true" @endif>{{ $label }}</a>
        @endforeach
    </nav>
</header>
<main class="login-main">
    <section class="login-intro">
        <h1>{{ __('t_external.home.title') }}</h1>
        <p>{!! __('t_external.home.description_html') !!}</p>
    </section>
    <section class="login-card" data-login-view="{{ $registerErrors->any() ? 'register' : 'login' }}">
        <div class="login-tabs" role="tablist" hidden>
            <button type="button" role="tab" id="loginTab" data-login-tab="login" aria-controls="loginForm">{{ __('t_external.login.btn') }}</button>
            <button type="button" role="tab" id="registerTab" data-login-tab="register" aria-controls="subscribeForm">{{ __('t_external.register.submit') }}</button>
        </div>
        <form id="loginForm" name="loginForm" method="post" action="{{ route('login') }}" aria-label="{{ __('t_external.login.btn') }}">
            @csrf
            @foreach(array_filter([session('ban_message'), $errors->first('email'), $errors->first('password')]) as $message)
                <p class="login-error" role="alert">{{ $message }}</p>
            @endforeach
            <label for="usernameLogin">{{ __('t_external.login.email_label') }}</label>
            <input id="usernameLogin" name="email" type="email" value="{{ old('email') }}" required autocomplete="username">
            <label for="passwordLogin">{{ __('t_external.login.password_label') }}</label>
            <input id="passwordLogin" name="password" type="password" maxlength="128" required autocomplete="current-password">
            <button type="submit" id="loginSubmit">{{ __('t_external.login.submit') }}</button>
            <p class="login-terms">{!! $linkTerms(__('t_external.login.terms_accept_html')) !!}</p>
        </form>
        <form id="subscribeForm" name="subscribeForm" method="post" action="{{ route('register') }}" aria-label="{{ __('t_external.register.submit') }}">
            @csrf
            @foreach($registerErrors->all() as $message)
                <p class="login-error" role="alert">{{ $message }}</p>
            @endforeach
            <label for="email">{{ __('t_external.register.email_label') }}</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="255" required autocomplete="username">
            <label for="password">{{ __('t_external.register.password_label') }}</label>
            <input id="password" name="password" type="password" minlength="8" maxlength="128" required autocomplete="new-password">
            <button type="submit" id="regSubmit">{{ __('t_external.register.submit') }}</button>
            <p class="login-terms">{!! $linkTerms(__('t_external.register.terms_html')) !!}</p>
        </form>
    </section>
</main>
<footer class="login-footer">
    <nav>
        @foreach($info as $key => $url)
            <a href="{{ $url }}" data-login-info>{{ __('t_external.footer.'.$key) }}</a>
        @endforeach
    </nav>
    <p>{{ __('t_external.footer.copyright') }} {{ \OGame\Facades\GitInfoUtil::getAppVersion() }}</p>
</footer>
<dialog id="login-info" aria-labelledby="login-info-title">
    <header><h2 id="login-info-title"></h2><button type="button" id="login-info-close" aria-label="{{ __('t_external.js.close') }}">×</button></header>
    <div id="login-info-content"></div>
</dialog>
</body>
</html>
