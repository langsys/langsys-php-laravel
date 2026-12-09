<?php

/*
 * The worlds of tests/Contract/NegotiatedMessageContractTest.php: a project whose messages
 * category translates a validation message into Spanish.
 */

return [
    'index' => 3,
    'runs'  => 6,
    'worlds' => [
        'errors' => [
            'count'    => 2,
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [['category' => 'Errors', 'phrase' => 'The card number field is required.', 'translations' => ['es-es' => 'El número de tarjeta es obligatorio.']]]]],
            'keys'     => ['write' => ['project' => 'p1', 'type' => 'write']],
        ],
    ],
];
