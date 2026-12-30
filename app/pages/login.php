<?php

use Core\Auth;

page(['title' => 'Ingresar', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/panel');
}

action('login', function () {
    $data = validate(['email' => 'required|email', 'password' => 'required']);

    if (!Auth::attempt($data['email'], (string) $data['password'])) {
        fail('Email o contraseña incorrectos.', ['password' => ['Email o contraseña incorrectos.']]);
    }

    redirect(Auth::intended('/panel'), '¡Bienvenido!');
});
?>
<div class="mx-auto max-w-sm">
    <h1 class="mb-6 text-center page-title">Ingresar</h1>
    <x-card>
        <x-form action="login" loading="Ingresando..." :toast="false">
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-input name="password" label="Contraseña" type="password" autocomplete="current-password" required />
            <x-button type="submit" class="w-full">Ingresar</x-button>
        </x-form>
    </x-card>
    <p class="mt-4 text-center text-sm muted">¿No tenés cuenta? <a href="/register" class="link">Registrate</a></p>
</div>
