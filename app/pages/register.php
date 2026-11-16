<?php

use Core\Auth;
use Core\UI;

page(['title' => 'Crear cuenta', 'robots' => 'noindex']);

if (Auth::check()) {
    redirect('/panel');
}

action('register', function () {
    $data = validate([
        'name' => 'required|min_length:2|max_length:100',
        'email' => 'required|email|max_length:150|unique:users,email',
        'password' => 'required|min_length:8|confirmed',
    ]);

    $id = DB::insert('users', [
        'name' => $data['name'],
        'email' => strtolower((string) $data['email']),
        'password' => password_hash((string) $data['password'], PASSWORD_DEFAULT),
        'role' => 'user',
    ]);

    Auth::login(DB::fetch('SELECT * FROM users WHERE id = ?', [$id]) ?? []);
    redirect('/panel', 'Cuenta creada. ¡Bienvenido!');
});
?>
<div class="mx-auto max-w-sm">
    <h1 class="mb-6 text-center text-2xl font-semibold text-slate-900 dark:text-white">Crear cuenta</h1>
    <?= UI::card('', function () { ?>
        <?= UI::form(['action' => 'register', 'loading' => 'Creando...', 'toast' => false], function () { ?>
            <?= UI::input('name', 'Nombre', ['required' => true, 'autocomplete' => 'name']) ?>
            <?= UI::input('email', 'Email', ['type' => 'email', 'required' => true, 'autocomplete' => 'email']) ?>
            <?= UI::input('password', 'Contraseña', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'hint' => 'Mínimo 8 caracteres']) ?>
            <?= UI::input('password_confirmation', 'Repetir contraseña', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password']) ?>
            <?= UI::button('Crear cuenta', ['type' => 'submit', 'class' => 'w-full']) ?>
        <?php }) ?>
    <?php }) ?>
    <p class="mt-4 text-center text-sm text-slate-500">¿Ya tenés cuenta? <a href="/login" class="text-violet-400 hover:underline">Ingresá</a></p>
</div>
