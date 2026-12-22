<x-auth-layout title="Create Account">
    @include('auth.partials.switcher', ['active' => 'register'])

    <h1 class="auth-title">Create your account</h1>
    <p class="auth-subtitle">It takes less than a minute. Check out faster and track every order in one place.</p>

    @if ($errors->any())
        <div class="alert alert-danger small d-flex gap-2" role="alert" tabindex="-1" data-auth-error-summary>
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
            <span>Please fix the {{ $errors->count() === 1 ? 'highlighted field' : 'highlighted fields' }} below to create your account.</span>
        </div>
    @endif

    <form method="POST" action="{{ route('register') }}" novalidate data-auth-form>
        @csrf

        <div class="auth-field">
            <label for="name" class="form-label">Full name</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}"
                   class="form-control @error('name') is-invalid @enderror"
                   placeholder="e.g. Jordan Smith"
                   autocomplete="name" autocapitalize="words" maxlength="255"
                   required
                   @if (! $errors->any() || $errors->has('name')) autofocus @endif
                   @error('name') aria-invalid="true" aria-describedby="name-error" @enderror>
            @error('name')
                <div id="name-error" class="auth-error"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> {{ $message }}</div>
            @enderror
        </div>

        <div class="auth-field">
            <label for="email" class="form-label">Email address</label>
            <input id="email" type="email" name="email" value="{{ old('email', request('email')) }}"
                   class="form-control @error('email') is-invalid @enderror"
                   placeholder="you@example.com"
                   inputmode="email" autocomplete="email" autocapitalize="none" spellcheck="false" maxlength="255"
                   required
                   @if ($errors->has('email') && ! $errors->has('name')) autofocus @endif
                   aria-describedby="email-hint @error('email') email-error @enderror"
                   @error('email') aria-invalid="true" @enderror>
            <div id="email-hint" class="auth-hint">We'll send your order updates here.</div>
            @error('email')
                <div id="email-error" class="auth-error">
                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i> {{ $message }}
                    @if (str_contains($message, 'already been taken'))
                        <a href="{{ route('login') }}" class="auth-link fw-semibold">Sign in instead</a>
                    @endif
                </div>
            @enderror
        </div>

        <x-auth.password-input id="password" label="Password" autocomplete="new-password"
                               placeholder="Create a password"
                               hint="Use at least 8 characters." />

        <x-auth.password-input id="password_confirmation" label="Confirm password" autocomplete="new-password"
                               placeholder="Type the same password again" />

        <div class="auth-field">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="terms" id="agree_terms" value="1" required @checked(old('terms'))>
                <label class="form-check-label" for="agree_terms">
                    I agree to the <a href="{{ route('policies.terms') }}" class="auth-link" target="_blank" rel="noopener">Terms of Service</a>
                    and <a href="{{ route('policies.privacy') }}" class="auth-link" target="_blank" rel="noopener">Privacy Policy</a>
                </label>
            </div>
        </div>

        <button type="submit" class="btn btn-accent w-100 btn-lg auth-submit" data-loading-text="Creating your account…">
            Create account
        </button>
    </form>

    @include('auth.partials.social')

    <p class="auth-footer">
        Already have an account? <a href="{{ route('login') }}" class="auth-link fw-semibold">Sign in</a>
    </p>
</x-auth-layout>
