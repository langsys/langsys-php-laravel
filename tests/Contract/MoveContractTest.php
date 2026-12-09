<?php

namespace Langsys\Laravel\Tests\Contract;

use Illuminate\Support\Facades\Blade;
use Langsys\Laravel\Tests\Fixtures\SyncMoved\Requests\CodeRequest;
use Langsys\Laravel\Tests\Fixtures\SyncMoved\Requests\NameRequest;

/**
 * Content that moved between categories, against the contract fixture: MOVE-1, MOVE-3, MOVE-4 and
 * MOVE-5 on the routes an application takes, and MSG-6's renamed messages category.
 *
 * Each world holds content translated under its old category and nothing under the new one, as on
 * the first deploy after a move. Rendered under the new category, it shows the old category's
 * translation (MOVE-4); registered under the new one, naming the old (MOVE-1), the API copies that
 * translation onto the new item as its own. The control in each case is content translated the
 * same way and registered naming no previous category, which the API copies nothing onto. The
 * catalog's data form tells a copy from a translation-memory match of the same text, which it flags
 * `memory_translated` (own()).
 */
class MoveContractTest extends ContractTestCase
{
    protected static string $seed = 'move';

    private const APP = __DIR__ . '/../Fixtures/SyncMoved';

    private const PAGE = '<html><body>'
        . '<section data-langsys-category="Checkout" data-langsys-previous-category="Header"><p>Add to cart</p></section>'
        . '<section data-langsys-category="Checkout"><p>Not moved</p></section>'
        . '</body></html>';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->useLangPath(dirname(__DIR__) . '/Fixtures/lang-moved');
        $app['config']->set('langsys.translate_response.enabled', true);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(['api', 'langsys.flush'])->post('/api/names', fn (NameRequest $request) => []);
        $router->middleware(['web', 'langsys.locale', 'langsys.translate-page', 'langsys.flush'])->get('/walk/moved', fn () => self::PAGE);
    }

    /**
     * A key group renamed by configuration: `checkout`'s lines were translated under `header`.
     * Before the sync, a `checkout` key renders `header`'s translation, a line holding markup
     * through `@lang` too; the sync registers every `checkout` line naming `header`, the line a view
     * prints through `@lang` in the tokenized form the page looks it up by, and the API then holds
     * each with `header`'s translation as its own. The JSON line, in no mapped group, is registered
     * and copies nothing. Once the catalog holds the moved lines, a second sync registers nothing
     * (MOVE-3).
     */
    public function testARenamedGroupRendersFromItsPreviousCategoryAndTheSyncMovesItsLines(): void
    {
        config()->set('langsys.previous_categories', ['checkout' => 'header']);
        config()->set('langsys.sync_paths', [self::APP . '/views']);
        $this->useWorld($world = $this->world('moved-group'));
        $this->app->setLocale('es-ES');

        $this->assertSame('Comprá ya', __('checkout.buy'));
        $this->assertSame('<p>Lee nuestros <a href="/terms">términos</a></p>', trim(Blade::render("<p>@lang('checkout.terms')</p>")));
        $this->assertSame('Welcome', __('Welcome'), 'Control: a line in no mapped group renders its source.');

        $this->artisan('langsys:sync')->assertExitCode(0);

        $own = $this->ownOnceHeld($world, 'es-es', ['checkout|Buy now', 'checkout|Read our {m0o}terms{m0c}', '|Welcome']);
        $this->assertSame('Comprá ya', $own['checkout|Buy now']);
        $this->assertSame('Lee nuestros {m0o}términos{m0c}', $own['checkout|Read our {m0o}terms{m0c}'], 'A rich line moves in the form the page looks it up by.');
        $this->assertNull($own['|Welcome'], 'Registered naming no previous category, it copies nothing.');

        $this->useWorld($world);
        $this->artisan('langsys:sync')->expectsOutputToContain('0 new')->assertExitCode(0);
    }

    /**
     * MSG-6 with the messages category renamed from `Errors` to `Messages`: a failure's entry renders
     * the template's `Errors` translation while `Messages` holds nothing. `langsys:sync` registers
     * the template its form request lists under `Messages` naming `Errors`, so the API copies the
     * translation. The control's route is added once that sync has run: with no previous category
     * configured, its failure renders its source, and its template, listed and registered the same
     * way, copies nothing.
     */
    public function testARenamedMessagesCategoryRendersFromThePreviousOneAndTheListedTemplateMovesIt(): void
    {
        config()->set('langsys.messages.category', 'Messages');
        config()->set('langsys.messages.previous_category', 'Errors');
        config()->set('langsys.sync_paths', [self::APP . '/Requests']);
        $this->useWorld($world = $this->world('renamed-messages'));

        $moved = $this->postJson('/api/names', [], ['Accept-Language' => 'es'])->assertStatus(422);
        $this->assertSame('El nombre es obligatorio.', $moved->json('langsys_errors.0.message'));

        $this->useWorld($world);
        $this->artisan('langsys:sync')->assertExitCode(0);

        config()->set('langsys.messages.previous_category', null);
        $this->app['router']->middleware(['api', 'langsys.flush'])->post('/api/codes', fn (CodeRequest $request) => []);
        $this->useWorld($world);

        $unmoved = $this->postJson('/api/codes', [], ['Accept-Language' => 'es'])->assertStatus(422);
        $this->assertSame('The code field is required.', $unmoved->json('langsys_errors.0.message'), 'Control: with no previous category the old translation is not read.');

        $this->useWorld($world);
        $this->artisan('langsys:sync')->assertExitCode(0);

        $own = $this->ownOnceHeld($world, 'es-es', ['Messages|The name field is required.', 'Messages|The code field is required.']);
        $this->assertSame('El nombre es obligatorio.', $own['Messages|The name field is required.']);
        $this->assertNull($own['Messages|The code field is required.'], 'Registered naming no previous category, it copies nothing.');
    }

    /**
     * MOVE-1 and MOVE-5 on the page walk: a host naming its previous category renders that
     * category's translation, stamped with where it was filled from, and registers under its
     * current category naming the previous one, so the API copies the translation. A host naming no
     * previous category renders its source, is stamped with nothing and copies nothing.
     */
    public function testAPageNamingAPreviousCategoryRendersFromItAndTheWalkMovesIt(): void
    {
        $this->useWorld($world = $this->world('moved-page'));

        $page = $this->get('/walk/moved?locale=es-ES')->assertOk()->getContent();
        $this->assertStringContainsString('<p data-ls-previous-category="Header">Agregar al carrito</p>', $page);
        $this->assertStringContainsString('Not moved', $page, 'Control: a host naming no move renders its source.');
        $this->assertStringNotContainsString('No movida', $page);
        $this->assertSame(1, substr_count($page, 'data-ls-previous-category'), 'Only the host filled from its previous category is stamped.');

        $own = $this->ownOnceHeld($world, 'es-es', ['Checkout|Add to cart', 'Checkout|Not moved']);
        $this->assertSame('Agregar al carrito', $own['Checkout|Add to cart']);
        $this->assertNull($own['Checkout|Not moved'], 'Registered naming no previous category, it copies nothing.');
    }
}
