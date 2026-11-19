<?php

/*
 * The worlds of tests/Contract/ServerRenderContractTest.php: a project whose catalog translates
 * one of the page's two phrases, one that holds nothing, one that holds the tokenized form of a
 * phrase hosting an excluded element, a key allowed to write only from the case's second address,
 * and a project serving two target locales.
 */

$catalog = ['target_locales' => ['es-es'], 'phrases' => [['category' => null, 'phrase' => 'Pricing', 'translations' => ['es-es' => 'Precios']]]];
$write = ['write' => ['project' => 'p1', 'type' => 'write']];

return [
    'index' => 2,
    'runs'  => 6,
    'worlds' => [
        'catalog'  => ['count' => 3, 'projects' => ['p1' => $catalog], 'keys' => $write],
        'empty'    => ['projects' => ['p1' => ['target_locales' => ['es-es']]], 'keys' => $write],
        'excluded' => [
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [['category' => null, 'phrase' => 'Welcome to {m0o}{m0c} today', 'translations' => ['es-es' => 'Bienvenido a {m0o}{m0c} hoy']]]]],
            'keys'     => $write,
        ],
        'drift'       => ['projects' => ['p1' => $catalog], 'keys' => ['ip' => ['project' => 'p1', 'type' => 'ip_write', 'ip_allowlist' => ['@moved']]]],
        'two-targets' => ['projects' => ['p1' => ['target_locales' => ['es-es', 'fr-fr']]], 'keys' => $write],
    ],
];
