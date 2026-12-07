<?php

use Core\Auth;
use Models\Note;

/** @var string $id Route parameter from the file name [id].php (also param('id')). */

page(['layout' => 'admin', 'middleware' => [Middleware\Auth::class]]);

$note = Note::find((int) $id);
if ($note === null || (string) $note->user_id !== (string) Auth::id()) {
    abort(404, 'La nota no existe.');
}

page(['title' => 'Editar: ' . $note->title]);

action('guardar', function () use ($note) {
    $data = validate(['title' => 'required|max_length:120', 'body' => 'max_length:5000']);
    $note->fill($data + ['done' => input('done') ? 1 : 0])->save();
    redirect('/panel/notas', 'Cambios guardados');
});
?>
<a href="/panel/notas" class="text-sm text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100 transition-colors">← Volver</a>
<h1 class="mt-2 mb-6 text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Editar nota #<?= e($note->id) ?></h1>

<div class="max-w-2xl">
    <x-card>
        <x-form action="guardar" loading="Guardando...">
            <x-input name="title" label="Título" :value="$note->title" required />
            <x-textarea name="body" label="Contenido" :value="$note->body" />
            <x-checkbox name="done" label="Completada" :checked="(bool) $note->done" />
            <x-button type="submit">Guardar cambios</x-button>
        </x-form>
    </x-card>
</div>
