<x-layouts.site title="Sign-up received">
    <div class="wrap py-5" style="max-width:640px">
        <h1>{{ $approved ? 'Your account is ready' : 'We received your sign-up' }}</h1>
        <p>{{ $approved ? "Open the email we sent to $email. Its link lets you choose a password and sign in." : "We will review $company and email $email. When the account is approved, that email has a link to choose your password." }}</p>
        <p class="soft">No email after a few minutes? Check the spam folder.</p>
        <a class="btn btn-plain" href="{{ route('central.home') }}">Back to the start page</a>
    </div>
</x-layouts.site>
