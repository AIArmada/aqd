<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('staff.mfa_title') }} · iPromise</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-gray-50 text-gray-900">
    <main class="mx-auto flex min-h-screen max-w-lg items-center px-6 py-12">
        <section class="w-full rounded-xl bg-white p-8 shadow" aria-labelledby="staff-mfa-heading">
            <h1 id="staff-mfa-heading" class="text-xl font-semibold">{{ __('staff.mfa_heading') }}</h1>
            <p class="mt-2 text-sm text-gray-600">{{ __('staff.mfa_instruction') }}</p>
            <form method="POST" action="{{ route('staff.mfa.verify') }}" class="mt-6 space-y-4">
                @csrf
                <div>
                    <label for="code" class="block text-sm font-medium">{{ __('staff.mfa_code') }}</label>
                    <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" class="mt-1 block min-h-11 w-full rounded-md border-gray-300" @error('code') aria-invalid="true" aria-describedby="code-error" @enderror />
                    @error('code') <p id="code-error" role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="recovery_code" class="block text-sm font-medium">{{ __('staff.mfa_recovery_code') }}</label>
                    <input id="recovery_code" name="recovery_code" autocomplete="off" class="mt-1 block min-h-11 w-full rounded-md border-gray-300" @error('recovery_code') aria-invalid="true" aria-describedby="recovery-code-error" @enderror />
                    @error('recovery_code') <p id="recovery-code-error" role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
                </div>
                <button type="submit" class="min-h-11 w-full rounded-md bg-amber-700 px-4 py-2 font-medium text-white">{{ __('staff.mfa_continue') }}</button>
            </form>
        </section>
    </main>
</body>
</html>
