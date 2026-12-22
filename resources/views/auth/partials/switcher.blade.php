{{-- Sign in / Create account switch at the top of the auth card. --}}
<nav class="auth-switch" aria-label="Account">
    <a href="{{ route('login') }}" class="auth-switch__link @if ($active === 'login') is-active @endif"
       @if ($active === 'login') aria-current="page" @endif>Sign in</a>
    <a href="{{ route('register') }}" class="auth-switch__link @if ($active === 'register') is-active @endif"
       @if ($active === 'register') aria-current="page" @endif>Create account</a>
</nav>
