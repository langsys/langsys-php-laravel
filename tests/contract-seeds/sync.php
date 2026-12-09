<?php

/*
 * The worlds of tests/Contract/SyncContractTest.php. Every case runs `langsys:sync` against a
 * project that already holds one phrase, and two cases then render a page from a project whose
 * catalog holds the tokenized form the sync registered, translated. Nothing in them reaches
 * machine translation.
 */

$keys = ['write' => ['project' => 'p1', 'type' => 'write']];

return [
    'index' => 1,
    // A reseed serves the suite's run and one for each mutant re-run on the clone.
    'runs'  => 30,
    'worlds' => [
        'writer' => [
            'count'    => 18,
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [['category' => null, 'phrase' => 'Total', 'translations' => ['es-es' => 'Total']]]]],
            'keys'     => $keys,
        ],
        'rich-line' => [
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [['category' => null, 'phrase' => 'Read our {m0o}terms{m0c} today', 'translations' => ['es-es' => 'Lee hoy nuestros {m0o}términos{m0c}']]]]],
            'keys'     => $keys,
        ],
        'rich-plural' => [
            'projects' => ['p1' => ['target_locales' => ['es-es'], 'phrases' => [[
                'category'     => null,
                'phrase'       => '{count, plural, one {# {m0o}item{m0c} left} other {# {m1o}items{m1c} left}}',
                'translations' => ['es-es' => '{count, plural, one {Queda # {m0o}artículo{m0c}} other {Quedan # {m1o}artículos{m1c}}}'],
            ]]]],
            'keys' => $keys,
        ],
    ],
];
