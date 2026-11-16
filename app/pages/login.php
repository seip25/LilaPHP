<?php

use Core\Auth;
use Core\UI;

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
    <h1 class="mb-6 text-center text-2xl font-semibold text-slate-900 dark:text-white">Ingresar</h1>
    <?= UI::card('', function () { ?>
        <?= UI::form(['action' => 'login', 'loading' => 'Ingresando...', 'toast' => false], function () { ?>
            <?= UI::input('email', 'Email', ['type' => 'email', 'required' => true, 'autocomplete' => 'email']) ?>
            <?= UI::input('password', 'Contraseña', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
            <?= UI::button('Ingresar', ['type' => 'submit', 'class' => 'w-full']) ?>
        <?php }) ?>
    <?php }) ?>
    <p class="mt-4 text-center text-sm text-slate-500">¿No tenés cuenta? <a href="/register" class="text-violet-400 hover:underline">Registrate</a></p>
</div>
