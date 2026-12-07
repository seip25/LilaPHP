<?php

use Core\Auth;
use Core\UI;
use Models\Note;

page([
    'title' => 'Notas',
    'layout' => 'admin',
    'middleware' => [Middleware\Auth::class],
]);

// Create (form in the modal below). redirect() works with and without JavaScript.
action('crear', function () {
    $data = validate(['title' => 'required|max_length:120', 'body' => 'max_length:5000']);
    (new Note($data + ['user_id' => Auth::id(), 'done' => 0]))->save();
    redirect('/panel/notas', 'Nota creada');
});

// Delete (called from the DataTable row button with {id}). Returns JSON → toast.
action('eliminar', function (array $input) {
    $note = Note::find((int) ($input['id'] ?? 0));
    if ($note === null || (string) $note->user_id !== (string) Auth::id()) {
        fail('La nota no existe.', [], 404);
    }
    $note->delete();
    return ['message' => 'Nota eliminada'];
});

$notes = array_map(static fn (Note $n) => [
    'id' => $n->id,
    'title' => $n->title,
    'estado' => $n->done ? 'Completada' : 'Pendiente',
    'created_at' => substr((string) $n->created_at, 0, 16),
], Note::ofUser(Auth::id()));
?>
<div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight text-zinc-950 dark:text-zinc-50">Notas</h1>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">CRUD completo con <code>action()</code>, <code>UI::datatable()</code> y <code>UI::modal()</code>.</p>
    </div>
    <?= UI::button('Nueva nota', ['modal' => 'nueva-nota']) ?>
</div>

<?php if ($notes === []): ?>
    <?= UI::empty('Todavía no tenés notas.', UI::button('Crear la primera', ['modal' => 'nueva-nota'])) ?>
<?php else: ?>
    <?= UI::datatable($notes, [
        'id' => '#',
        'title' => 'Título',
        'estado' => 'Estado',
        'created_at' => 'Creada',
    ], [
        'summaryFields' => ['title'],
        'edit' => ['href' => '/panel/notas/{id}'],
        'delete' => ['action' => 'eliminar', 'confirm' => '¿Eliminar la nota #{id}?'],
    ]) ?>
<?php endif; ?>

<?= UI::modal('nueva-nota', 'Nueva nota', UI::form(['action' => 'crear', 'loading' => 'Guardando...'], function () { ?>
    <?= UI::input('title', 'Título', ['required' => true]) ?>
    <?= UI::textarea('body', 'Contenido') ?>
    <div class="flex justify-end gap-2">
        <?= UI::button('Cancelar', ['variant' => 'secondary', 'attrs' => ['data-close-modal' => true]]) ?>
        <?= UI::button('Guardar', ['type' => 'submit']) ?>
    </div>
<?php })) ?>
