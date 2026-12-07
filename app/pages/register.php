<?php

use Core\Auth;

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
    <h1 class="mb-6 text-center text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Crear cuenta</h1>
    <x-card>
        <x-form action="register" loading="Creando..." :toast="false">
            <x-input name="name" label="Nombre" autocomplete="name" required />
            <x-input name="email" label="Email" type="email" autocomplete="email" required />
            <x-input name="password" label="Contraseña" type="password" autocomplete="new-password" hint="Mínimo 8 caracteres" required />
            <x-input name="password_confirmation" label="Repetir contraseña" type="password" autocomplete="new-password" required />
            <x-button type="submit" class="w-full">Crear cuenta</x-button>
        </x-form>
    </x-card>
    <p class="mt-4 text-center text-sm text-zinc-500 dark:text-zinc-400">¿Ya tenés cuenta? <a href="/login" class="font-medium text-zinc-900 underline underline-offset-4 dark:text-zinc-100">Ingresá</a></p>
</div>
