<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Langsys project credentials
    |--------------------------------------------------------------------------
    |
    | `php artisan langsys:sync` needs a WRITE key to register your phrases;
    | serve with a READ-ONLY key. The key type is detected server-side — there
    | is no local toggle.
    |
    */

    'api_key'    => env('LANGSYS_API_KEY'),
    'project_id' => env('LANGSYS_PROJECT_ID'),
    'api_url'    => env('LANGSYS_API_URL', 'https://api.langsys.dev/api'),

    /*
    |--------------------------------------------------------------------------
    | Require credentials
    |--------------------------------------------------------------------------
    |
    | Without a key or a project id, every translate call returns what Laravel
    | returns on its own, which is what your tests, CI and a fresh checkout
    | want. Turn this on where a missing key is a mistake, such as production:
    | the first request that translates anything then throws the core's
    | ConfigurationException. Booting never throws, so `config:cache`,
    | `package:discover` and an image build without secrets still complete.
    |
    */

    'require_credentials' => env('LANGSYS_REQUIRE_CREDENTIALS', false),

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | Once installed, Langsys answers Laravel's own translate function:
    | `__()`, `trans()`, `trans_choice()` and `@lang` return the catalog's
    | translation, else your lang files' translation, else the source. With
    | nothing in the catalog that is exactly what Laravel returns on its own.
    | Validation failures also carry entries a client SDK can translate. Turn
    | it off to debug with plain Laravel: every request is answered as it would
    | be without this package.
    |
    */

    'enabled' => env('LANGSYS_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Response kinds
    |--------------------------------------------------------------------------
    |
    | What `__()` returns depends on who reads the response next. A page the
    | server renders gets the translation; an Inertia page gets the source,
    | because its own browser SDK translates it; mail and notifications always
    | get the translation, in the recipient's language. This is read from
    | Laravel's own structure. Name a route group here to decide it yourself:
    | 'auto', 'server' or 'client', e.g. ['admin' => 'server'].
    |
    */

    'response_kinds' => [],

    /*
    |--------------------------------------------------------------------------
    | Declared value sets
    |--------------------------------------------------------------------------
    |
    | A sentence that names a translatable value — a status, a category — is
    | registered once per value, with the word written in, so it is translated
    | whole: `The order is Shipped.` A backed enum marked
    | #[\Langsys\SDK\Messages\TranslatesAs('status')], and any class
    | implementing \Langsys\SDK\Messages\TranslatableValues, is found in
    | app/ without listing it. List classes kept elsewhere here.
    |
    */

    'value_sets' => [],

    /*
    |--------------------------------------------------------------------------
    | Sync
    |--------------------------------------------------------------------------
    |
    | `php artisan langsys:sync` registers every literal `__()`, `trans()`,
    | `trans_choice()`, `@lang` and `t()` in your PHP and Blade, and every line
    | of your base-language files, with the translations your other lang
    | files already have. `__()` registers nothing while serving a request,
    | apart from a sentence built from a declared value the last sync did not
    | see. It reads
    | app/, routes/ and resources/views/; list other directories here to
    | replace them.
    |
    */

    'sync_paths' => [],

    /*
    |--------------------------------------------------------------------------
    | Moved categories
    |--------------------------------------------------------------------------
    |
    | A key group is its lines' category, so moving lines from lang/en/header.php
    | to lang/en/checkout.php moves them to `checkout`. Say where they came
    | from, ['checkout' => 'header'], and langsys:sync registers them with the
    | move, so the API copies the `header` translations rather than having
    | them translated and charged again; until the catalog has them under
    | `checkout`, a page shows the `header` translation rather than the
    | source. An entry covers everything under its category: every key in the
    | group, and a `Langsys::translate()` call naming it. `''` is no
    | category: your JSON lang file's lines and every bare sentence. A vendor
    | package's group shares the name of the app's group of the same name, and
    | one entry covers both.
    |
    | Remove the entry once the move has registered: left in, a line added to
    | the group later would show, and register with, the old category's
    | translation of the same text.
    |
    */

    'previous_categories' => [],

    /*
    |--------------------------------------------------------------------------
    | Catalog snapshot
    |--------------------------------------------------------------------------
    |
    | A snapshot file exported from Langsys. The client reads it before the
    | network, so a render has translations with no API call, and a phrase it
    | lacks falls back to the live catalog. It is a cache: export it again to
    | refresh it, never edit it. A file that fails to load is reported and
    | skipped.
    |
    */

    'snapshot' => env('LANGSYS_SNAPSHOT'),

    /*
    |--------------------------------------------------------------------------
    | Server messages
    |--------------------------------------------------------------------------
    |
    | The category every message template is registered and looked up under. It
    | has to match what your JS SDKs pass to t(), or a client looks up a phrase
    | the server filed elsewhere and always falls back to the source text.
    |
    */

    'messages' => [
        'category' => env('LANGSYS_MESSAGES_CATEGORY', 'Errors'),

        /*
         * The category the templates were under before `category` was renamed,
         * so each registers with the move and renders the old translation
         * until it is translated under the new one. Set it, as the category,
         * identically on every client SDK that renders the entries. It wins
         * over a `previous_categories` entry for the messages category. An
         * empty env var means not renamed; set `''` here to say the templates
         * had no category before.
         */
        'previous_category' => env('LANGSYS_MESSAGES_PREVIOUS_CATEGORY') === '' ? null : env('LANGSYS_MESSAGES_PREVIOUS_CATEGORY'),

        /*
         * Where the entries sit in your error responses. Laravel's own body is
         * untouched — `message` and `errors` keep their shape and their text —
         * and the entries travel beside them under this key, for a client SDK
         * to render translated. Set it empty when your API has its own error
         * envelope: nothing is attached, and your handler reads the entries from
         * the ValidationException's validator — it implements
         * \Langsys\Laravel\Messages\HasServerMessages — and translates them with
         * `Client::translateMessage()` when
         * \Langsys\Laravel\Support\ClientState::buildable() says a client exists.
         */
        'response_key' => env('LANGSYS_MESSAGES_RESPONSE_KEY', 'langsys_errors'),

        /*
         * The names of an entry's pieces, where your client expects others:
         * ['template' => 'text', 'field' => 'path']. Unlisted pieces keep
         * their names: field, code, message, template, params.
         */
        'pieces' => [],

        /*
         * Messages your app defines itself — an API error, a notice — implement
         * \Langsys\SDK\Messages\HasAppMessageTemplate: template() returns the
         * sentence with a {name} marker per value, code() its identifier. Those
         * in app/ are found without listing them; list classes kept elsewhere.
         */
        'classes' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Translation catalog cache
    |--------------------------------------------------------------------------
    |
    | The catalog is cached through Laravel's cache. `store` selects a store
    | from config/cache.php (null = the default store). The SDK's own file and
    | redis drivers are bypassed entirely. `ttl` is how long a catalog stays
    | fresh, in seconds. Once it has passed, or after the app registers
    | phrases, the SDK asks the API again: whether the catalog changed when the
    | API gave it an ETag, else for the whole catalog. A catalog is kept a week
    | past its TTL, so one whose refresh fails keeps serving. With 0 a catalog
    | is asked for again only after the app registers phrases. What the SDK
    | caches with no lifetime of its own, such as the project's settings and
    | the reference lists, lasts `ttl` too (0: until evicted).
    |
    */

    'cache' => [
        'store'  => env('LANGSYS_CACHE_STORE'),
        'prefix' => env('LANGSYS_CACHE_PREFIX', 'langsys:'),
        'ttl'    => (int) env('LANGSYS_CACHE_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Locale detection (DetectLocale middleware)
    |--------------------------------------------------------------------------
    |
    | Laravel's locale comes first: when your app has already set it (its own
    | middleware, a user preference), that locale is used. Otherwise the
    | sources are tried in order, the first usable one wins, and the response
    | carries the Vary header that choice requires. A candidate must be a
    | locale your Langsys project serves; `supported` narrows that further
    | (empty accepts every project locale). `persist` keeps a query-string
    | choice for later requests: 'cookie', 'session', or null.
    |
    */

    'locale' => [
        'sources'        => ['query', 'cookie', 'session', 'header'],
        'query_param'    => 'locale',
        'cookie'         => 'langsys_locale',
        'session_key'    => 'langsys_locale',
        'persist'        => 'cookie',
        'supported'      => [],
        'cookie_minutes' => 525600,
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic response translation (TranslateResponse middleware)
    |--------------------------------------------------------------------------
    |
    | Opt-in. Applies the `langsys.translate-page` middleware to translate every
    | text node and translatable attribute of a rendered HTML response, with no
    | `__()` needed. This is the only way to cover text Alpine injects from a JS
    | expression (`x-text="'Save changes'"`), which never becomes a DOM node you
    | can wrap.
    |
    | PICK ONE PER ROUTE — this, OR text translated through `__()` / `@lang`,
    | never both. If both run, this middleware re-walks text `__()` already
    | translated, looks the TRANSLATED string up as a source phrase, misses, and
    | registers it: a Spanish "Guardar" enters the catalog every Langsys SDK
    | shares as though it were source text. Mark any already-resolved subtree
    | `translate="no"`.
    |
    | If you server-render with this AND hydrate with a Langsys JS SDK, pair it
    | with a JS version whose tokenizer recognises `data-langsys-phrase`; older
    | versions re-walk server-tokenized subtrees and split phrases at tag
    | boundaries, fragmenting the shared catalog silently.
    |
    | `only`/`except` take Laravel path patterns (`admin/*`); `except` wins.
    |
    */

    'translate_response' => [
        'enabled'  => (bool) env('LANGSYS_TRANSLATE_RESPONSE', false),
        'category' => env('LANGSYS_TRANSLATE_RESPONSE_CATEGORY'),
        'only'     => [],
        'except'   => [],
    ],

];
