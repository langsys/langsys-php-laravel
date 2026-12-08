# Testing this branch locally

How to try every feature of this branch in a Laravel app on your machine, before the release. Each section says what to set up, what to run, and what you should see.

## 1. Install from your checkouts

Keep `langsys-php-laravel` and `langsys-php-sdk` side by side, and point a Laravel app at both through Composer path repositories. In the app's `composer.json`:

```json
"repositories": [
    { "type": "path", "url": "../langsys-php-sdk", "options": { "symlink": true, "versions": { "langsys/langsys-php": "2.3.0" } } },
    { "type": "path", "url": "../langsys-php-laravel", "options": { "symlink": true } }
],
"require": {
    "langsys/langsys-php-laravel": "@dev"
}
```

The `versions` entry lets the core's feature branch satisfy this package's `^2.3.0`. Then:

```bash
composer update langsys/langsys-php-laravel langsys/langsys-php
php artisan vendor:publish --tag=langsys-config
```

In `.env`, a project and a key, and the local API if you run one:

```dotenv
LANGSYS_PROJECT_ID=your-project-id
LANGSYS_API_KEY=a-write-key          # sync registers with it; serve with a read-only key
LANGSYS_API_URL=http://langsys2.test/api
```

**Check:**
- With the key commented out, every page still renders exactly as plain Laravel, and `storage/logs` has one debug line per request naming the missing key (PHP-FPM starts every request afresh; under Octane, one per worker).
- Add `LANGSYS_REQUIRE_CREDENTIALS=true` as well: `php artisan config:cache` still completes, and the first page that translates anything fails with `API key is required`. Run `php artisan config:clear` afterwards.

## 2. `langsys:sync`

```bash
php artisan langsys:sync --dry-run -v     # what would register, per phrase; registers nothing
php artisan langsys:sync --dry-run --strict   # exits 1 on a call it cannot read as a literal
php artisan langsys:sync                  # registers, with your lang files' translations
php artisan langsys:sync --watch          # syncs again whenever a scanned or lang file changes; rerun after editing a class or routes
```

**Check:**
- Add `{{ __('Checkout now') }}` to a view and run the dry run: it lists `Checkout now` as new.
- `__($variable)` is reported with its file and line, and fails `--strict`; `__("validation.$key")` is listed as covered by its group and passes.
- A line in `lang/es.json` that translates an English line registers with that translation, and appears translated in the Translation Manager without machine translation.
- A second real run registers nothing new.
- With no key, `--dry-run` still runs, says nothing is compared with the catalog, and `--strict` still fails on a non-literal call.

## 3. What each response gets

**Check:**
- A Blade page served in Spanish (`?locale=es-ES`) shows the catalog's translations, and its `<html>` carries `data-ls-resolved="es-es"`.
- The same `__()` on an Inertia route returns the English source: the page's JS SDK translates it.
- `config('langsys.response_kinds')` set to `['web' => 'client']` makes the Blade page return the source; `'server'` makes the Inertia route translate.
- A notification to a user whose `preferredLocale()` is `es-ES` arrives in Spanish, sent from an Inertia route or a queued job.

## 4. A JSON error in the reader's language

Post an invalid form to an API route:

```bash
curl -s -i -X POST http://your-app.test/api/orders \
  -H 'Accept: application/json' -H 'Accept-Language: es;q=0.9, en;q=0.8' | less
```

**Check:**
- `Content-Language: es-es` and `Vary: Accept-Language` on the response.
- Laravel's own `message` and `errors` in English; beside them `langsys_errors`, each entry with `message` in Spanish and `template`, `params` and `code`.
- `Accept-Language: ja` gives `message` in English and `Content-Language` the project's base locale.
- A `403` or `abort(404, __('…'))` JSON response whose `message` `__()` wrote carries `Content-Language` too; one with Laravel's own wording, such as `Server Error`, carries none.
- With `LANGSYS_MESSAGES_RESPONSE_KEY=` (empty) nothing is added to the body.

## 5. Values Blade prints

In a view: `<p>Hello {{ $user->name }}, welcome back</p>`.

**Check:**
- View the page source: `<p>Hello <!--ls:name-->Ana<!--/ls-->, welcome back</p>`.
- An attribute (`<input value="{{ $user->name }}">`), `<title>`, `<script>`, `{!! !!}` and `{{ __('…') }}` carry no marker.
- On a route with `langsys.translate-page`, two users' visits register one phrase, `Hello {name}, welcome back`, in the Translation Manager, and neither name.

After changing Blade output while testing, run `php artisan view:clear`: compiled views keep the markers they were compiled with.

## 6. Mail sent from an Inertia page

With `MAIL_MAILER=log`, send a Mailable from a controller on an Inertia route, with the app locale Spanish and the subject and body written with `__()`.

**Check:** the log shows the subject and body in Spanish, while the Inertia page's own `__()` returns the English source. A `Mail::send('emails.x', …)` of a plain view, and `(new YourMailable)->render()`, are translated the same way.

## 7. The app's own messages

Add a class in `app/` implementing `Langsys\SDK\Messages\HasAppMessageTemplate`:

```php
final class QuotaExceeded implements HasAppMessageTemplate
{
    public function __construct(public int $limit) {}

    public function template(): string { return 'You have used all {limit} requests this month.'; }

    public function code(): string { return 'quota_exceeded'; }
}
```

**Check:**
- `php artisan langsys:messages -v` lists its template beside the class it comes from; a backed enum implementing the contract lists each case.
- `php artisan langsys:sync` registers it under `Errors`, and the `__()` inside a `template()` never registers again as an uncategorised phrase.
- A field with no declared label is printed under `Advice:` and does not fail `--strict`.

## 8. Laravel 10, 11 and 12

The suite passes on all three, and on CI's lowest-dependencies leg (Laravel 10.0, Testbench 8.0, PHP 8.1). To run it as CI does, in a copy of this package (Testbench 8 for Laravel 10, 9 for 11, 10 for 12):

```bash
composer config audit.block-insecure false   # Laravel 10 and 11 only: Composer blocks their advisories
composer require --dev -W "laravel/framework:10.*" "orchestra/testbench:8.*"
vendor/bin/phpunit --testsuite no-clone --fail-on-skipped --fail-on-incomplete
```

For the lowest-dependencies leg, run the Laravel 10 lines on PHP 8.1 with `composer update --prefer-lowest --prefer-stable` after the `require`. A skipped test fails CI, so a test whose answer differs between Laravel versions asserts what each version does rather than skipping.

## 9. Contract tests

`phpunit.xml` lists two suites. `no-clone` is everything but `tests/Contract` and needs nothing but this repository; CI runs it alone. `clone` is `tests/Contract`, which runs against a real Langsys API on an **SDK test clone**: a local langsys instance running the product's code, with a langsys-ai of its own, seeded before the run (langsys `docs/sdk-test-clone.md`). It fails without one, so `vendor/bin/phpunit` with no clone fails too. The Client under test is the one the provider builds from Laravel's config, over real HTTP, and every request reaches the clone through `tests/contract-fixture/forwarder.mjs`, vendored byte for byte from langsys-js-typescript and cited by git tree in `CONFORMANCE.md`. Never edit it; re-vendor it with `git -C ../langsys-js-typescript archive <tag> contract-fixture | tar -x -C tests` after removing the old files.

- **The world.** `tests/contract-seeds/<slug>.php` declares each test file's worlds, and `<slug>.json` beside it is what the clone seeds, rendered from it. `tests/CloneSeedFilesTest.php` fails when the two differ or an id leaves this package's ranges on the clone (ids `8000xxxx-…`, raw keys `laravel-…`, user token ids 150000 to 159999, addresses in 10.80.0.0/16), and `LANGSYS_WRITE_SEEDS=1 vendor/bin/phpunit tests/CloneSeedFilesTest.php` writes the JSON again. The clone's `SDK_TEST_SEED_PATHS` names this folder, and one file its seeder refuses stops the reseed for every SDK sharing the clone, so a changed file goes to the clone's owner for a dry run before the next reseed.
- **One run per reseed.** What a test writes stays until the next reseed. Each case takes a world instance of its own, and a module's `runs` sets how many runs one reseed serves; `LANGSYS_CONTRACT_RUN` (from 0) picks the run, so a mutant runs on instances no earlier run wrote to. Before a case acts it reads its world back through the API, and fails as `seed not landed` if anything differs, a run's leftovers included.
- **What a test asserts.** What the API holds afterwards: the phrases the project's catalog holds, the translations each holds as its own (a translation-memory match is not its own), and what the page or the response showed. Never what the SDK sent.

A reseed rebuilds the clone for every SDK sharing it, so take the clone's run slot from its owner first, then:

```bash
php ~/Documents/dev/langsys5/tests/Sdk/reseed.php
(cd ~/Documents/dev/langsys-ai-5 && php artisan migrate:fresh --seed --force)

LANGSYS_CONTRACT_TARGET=https://api.langsys5.test \
LANGSYS_CONTRACT_CLONE_ROOT=~/Documents/dev/langsys5 \
NODE_EXTRA_CA_CERTS=~/.config/valet/CA/LaravelValetCASelfSigned.pem \
vendor/bin/phpunit --testsuite clone
```

The forwarder needs Node 18 or later. `LANGSYS_CONTRACT_LOG` names a file it logs to.
