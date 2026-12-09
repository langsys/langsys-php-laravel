<?php

/*
 * The worlds of tests/Contract/MoveContractTest.php: content translated under one category, which
 * the app now renders and registers under another, naming the first as its previous category, and
 * beside it, translated the same way, content that did not move. Nothing in them reaches machine
 * translation, so an item the new category holds with a translation of its own got it from the
 * move.
 */

$write = ['write' => ['project' => 'p1', 'type' => 'write']];

return [
    'index' => 4,
    'runs'  => 6,
    'worlds' => [
        'moved-group' => [
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [
                ['category' => 'header', 'phrase' => 'Buy now', 'translations' => ['es-es' => 'Comprá ya']],
                ['category' => 'header', 'phrase' => 'Read our {m0o}terms{m0c}', 'translations' => ['es-es' => 'Lee nuestros {m0o}términos{m0c}']],
                ['category' => 'header', 'phrase' => 'Welcome', 'translations' => ['es-es' => 'Bienvenido']],
            ]]],
            'keys' => $write,
        ],
        'renamed-messages' => [
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [
                ['category' => 'Errors', 'phrase' => 'The name field is required.', 'translations' => ['es-es' => 'El nombre es obligatorio.']],
                ['category' => 'Errors', 'phrase' => 'The code field is required.', 'translations' => ['es-es' => 'El código es obligatorio.']],
            ]]],
            'keys' => $write,
        ],
        'moved-page' => [
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [
                ['category' => 'Header', 'phrase' => 'Add to cart', 'translations' => ['es-es' => 'Agregar al carrito']],
                ['category' => 'Header', 'phrase' => 'Not moved', 'translations' => ['es-es' => 'No movida']],
            ]]],
            'keys' => $write,
        ],
    ],
];
