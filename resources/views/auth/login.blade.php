<x-auth-layout title="Sign In">
    @include('auth.partials.switcher', ['active' => 'login'])

    <h1 class="auth-title">Welcome back</h1>
    <p class="auth-subtitle">Sign in to track orders, check out faster and see your saved items.</p>

    @if (session('status'))
        <div class="alert alert-success small d-flex gap-2" role="status">
            <i class="bi bi-check-circle" aria-hidden="true"></i><span>{{ session('status') }}</span>
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger small d-flex gap-2" role="alert">
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i><span>{{ session('error') }}</span>
        </div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger small d-flex gap-2" role="alert" tabindex="-1" data-auth-error-summary>
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <span>We couldn't sign you in. Please check the details below and try again.</span>
        </div>
    @endif

    <form method="POST" action="{{ route('login') }}" novalidate data-auth-form>
        @csrf

        <div class="auth-field">
            <label for="email" class="form-label">Email address</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}"
                   class="form-control @error('email') is-invalid @enderror"
                   placeholder="you@example.com"
                   inputmode="email" autocomplete="username" autocapitalize="none" spellcheck="false"
                   required
                   @if (! $errors->any() || $errors->has('email')) autofocus @endif
                   @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            @error('email')
                <div id="email-error" class="auth-error"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> {{ $message }}</div>
            @enderror
        </div>

        <x-auth.password-input id="password" label="Password" autocomplete="current-password"
                               placeholder="Enter your password" />

        <div class="auth-row">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="remember" id="remember_me" value="1" @checked(old('remember'))>
                <label class="form-check-label" for="remember_me">Keep me signed in</label>
            </div>
            @if (Route::has('password.request'))
                <a href="{{ route('password.request') }}" class="auth-link">Forgot password?</a>
            @endif
        </div>

        <button type="submit" class="btn btn-accent w-100 btn-lg auth-submit" data-loading-text="Signing in…">
            Sign in
        </button>
    </form>

    @include('auth.partials.social')

    <p class="auth-footer">
        New to {{ config('store.name') }}? <a href="{{ route('register') }}" class="auth-link fw-semibold">Create an account</a>
    </p>
</x-auth-layout>
