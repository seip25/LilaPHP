<?php

use Core\Auth;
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
        <p class="text-sm text-zinc-500 dark:text-zinc-400">CRUD completo con <code>action()</code>, <code>&lt;x-datatable&gt;</code> y <code>&lt;x-modal&gt;</code>.</p>
    </div>
    <x-button modal="nueva-nota">Nueva nota</x-button>
</div>

<?php if ($notes === []): ?>
    <x-empty message="Todavía no tenés notas.">
        <x-button modal="nueva-nota">Crear la primera</x-button>
    </x-empty>
<?php else: ?>
    <x-datatable
        :rows="$notes"
        :columns="['id' => '#', 'title' => 'Título', 'estado' => 'Estado', 'created_at' => 'Creada']"
        :summaryFields="['title']"
        :edit="['href' => '/panel/notas/{id}']"
        :delete="['action' => 'eliminar', 'confirm' => '¿Eliminar la nota #{id}?']"
    />
<?php endif; ?>

<x-modal id="nueva-nota" title="Nueva nota">
    <x-form action="crear" loading="Guardando...">
        <x-input name="title" label="Título" required />
        <x-textarea name="body" label="Contenido" />
        <div class="flex justify-end gap-2">
            <x-button variant="secondary" data-close-modal="true">Cancelar</x-button>
            <x-button type="submit">Guardar</x-button>
        </div>
    </x-form>
</x-modal>
