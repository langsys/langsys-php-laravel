<?php

namespace Langsys\Laravel\Tests\Messages;

use Langsys\Laravel\Messages\AppMessageSource;
use Langsys\Laravel\Messages\FormRequestSource;
use Langsys\Laravel\Tests\Fakes\FakeClient;
use Langsys\Laravel\Tests\Fixtures\Http\FormController;
use Langsys\Laravel\Tests\Fixtures\Http\SlugRule;
use Langsys\Laravel\Tests\TestCase;
use Langsys\SDK\Client;
use Langsys\SDK\Messages\MessageCatalog;
use Langsys\SDK\Messages\MessageCatalogCommand;

/**
 * MSG-7: `php artisan langsys:messages` lists every validation message the application's
 * FormRequests can send, from the code, so each can be registered before anyone sees it. A listed
 * template is built by the same code as the entry a failing request emits, so the two agree.
 */
class MessagesCommandTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), \Spatie\LaravelData\LaravelDataServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('api')->post('/pay', [FormController::class, 'pay']);
        $router->post('/odd', [FormController::class, 'odd']);
        $router->post('/teams/{team}', [FormController::class, 'team']);
        $router->post('/orders', [FormController::class, 'order']);
        $router->post('/plans', [FormController::class, 'hooked']);
        $router->post('/imports', [FormController::class, 'import']);
        $router->get('/closure', fn () => 'no request class');
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Validator::extend('phone_number', fn ($attribute, $value) => is_string($value));
    }

    private function _catalog(): MessageCatalog
    {
        // The sources the commands list, as they list them.
        return MessageCatalogCommand::collect([FormRequestSource::fromRoutes($this->app['router']), AppMessageSource::discovered()]);
    }

    private function _templates(): array
    {
        return array_column($this->_catalog()->templates(), 'template');
    }

    public function testEveryRuleOfARoutesFormRequestIsListedWithItsLabelWrittenIn(): void
    {
        $templates = $this->_templates();

        foreach ([
            'The card number field is required.',
            'The card number field must be between {min} and {max} digits.',
            'The holder field is required.',
            'The holder field must be a string.',
            'The type field is required.',
            'The selected type is invalid.',
            'The VAT number field is required when type is business.',
            'The VAT number field is required when type is nonprofit.',
            'The amount field must be greater than deposit.',
            'The amount field must be greater than {value}.',
            'Line #{position} needs at least {min}.',
            '{input} is not a valid email address.',
            'The item code field is required.',
            'The item code field must be a string.',
        ] as $template) {
            $this->assertContains($template, $templates);
        }
    }

    /**
     * A laravel-data request DTO is listed as a FormRequest is: each rule of each field, the
     * DTO's own labels written in, a nested data object's fields under their own labels.
     */
    public function testALaravelDataRequestIsListedLikeAFormRequest(): void
    {
        $templates = $this->_templates();

        foreach ([
            'The customer name field is required.',
            'The customer name field must not be greater than {max} characters.',
            'The ZIP code field is required.',
        ] as $template) {
            $this->assertContains($template, $templates);
        }
    }

    /** A rule object that declares its message (Laravel's `Rule` contract) is listed once per field, the label written in. */
    public function testARuleObjectWithAMessageIsListedForEachField(): void
    {
        $this->assertContains('The coupon code must be uppercase.', $this->_templates());
    }

    /**
     * FRM-2: a rule object that states its template is listed from it, once per field, the value a
     * marker — never the number its filled message carries.
     */
    public function testARuleObjectWithATemplateIsListedWithItsMarkers(): void
    {
        $templates = $this->_templates();

        $this->assertContains('The payment reference may not be more than {max} words.', $templates);
        $this->assertNotContains('The payment reference may not be more than 3 words.', $templates);
    }

    /** One without a template is listed from its filled message, and the listing names the interface. */
    public function testARuleObjectWithoutATemplateIsNamedWithTheInterface(): void
    {
        $this->assertContains('The coupon code must be uppercase.', $this->_templates());

        $problems = implode("\n", $this->_catalog()->problems());
        $this->assertStringContainsString('StoreOrderData.coupon: is a rule object without a template', $problems);
        $this->assertStringContainsString(\Langsys\SDK\Messages\HasMessageTemplate::class, $problems);
        $this->assertStringNotContainsString('reference: is a rule object without a template', $problems, 'Control: a rule with a template is not named.');
    }

    /**
     * Laravel's own rule objects are listed from Laravel's line, which the app cannot give a
     * template: `Rules\Enum`, which laravel-data infers for an enum property, reads its line
     * through the validator it is handed.
     */
    public function testLaravelsOwnRuleObjectsAreListedFromLaravelsLine(): void
    {
        $this->assertContains('The selected order status is invalid.', $this->_templates());
        $this->assertStringNotContainsString('StoreOrderData.status', implode("\n", $this->_catalog()->problems()));
    }

    /** A rule that throws while being listed is reported, and the listing carries on past it. */
    public function testARuleThatThrowsIsReportedAndTheListingContinues(): void
    {
        $problems = implode("\n", $this->_catalog()->problems());

        $this->assertStringContainsString('UnlistableRequest.broken: cannot be listed: needs the request', $problems);
        $this->assertStringContainsString('UnlistableRequest.code: uses the rule object', $problems, 'The next field in the class is listed.');
        $this->assertContains('The card number field is required.', $this->_templates(), 'The other classes are listed.');
    }

    /** An application's own message is its template, with the label written in and values as markers. */
    public function testACustomMessageIsListedAsTheAppWroteIt(): void
    {
        $this->assertContains('Keep the holder under {max} letters.', $this->_templates());
        $this->assertNotContains('The holder field must not be greater than {max} characters.', $this->_templates());
    }

    /**
     * The point of the listing: what a failing request sends is what was registered ahead of it.
     * Every entry the runtime builds for this request is in the list.
     */
    public function testWhatARequestSendsIsWhatWasListed(): void
    {
        $response = $this->postJson('/pay', [
            'cc_number' => '12',
            'holder'    => str_repeat('x', 81),
            'type'      => 'business',
            'items'     => [['sku' => ''], ['sku' => 5]],
            'reference' => 'one two three four',
        ]);

        $sent = array_column($response->json('langsys_errors'), 'template');
        $this->assertNotEmpty($sent, 'Control: the request must fail.');
        $this->assertContains('The payment reference may not be more than {max} words.', $sent);
        $this->assertSame([], array_values(array_diff($sent, $this->_templates())));

        // A conditional rule naming several values sends the sentence for the one the request holds,
        // and a comparison with another field the form for whether that field holds a value.
        $sent = array_column($this->postJson('/pay', ['type' => 'nonprofit', 'amount' => 5, 'deposit' => 10, 'lines' => [['qty' => 1], ['qty' => 0]], 'contact' => 'bob@@nowhere'])->json('langsys_errors'), 'template');
        $this->assertContains('The VAT number field is required when type is nonprofit.', $sent);
        $this->assertContains('The amount field must be greater than {value}.', $sent);
        $this->assertContains('Line #{position} needs at least {min}.', $sent, 'A position is a value, never part of the sentence.');
        $this->assertContains('{input} is not a valid email address.', $sent, "The user's input is a value too.");
        $this->assertSame([], array_values(array_diff($sent, $this->_templates())));
    }

    public function testWhatCannotBeListedIsNamedWithItsFix(): void
    {
        $problems = implode("\n", $this->_catalog()->problems());

        $this->assertStringContainsString('UnlistableRequest.code: uses the rule object', $problems, 'A rule object declares no template.');
        $this->assertStringContainsString('UnlistableRequest.lines.*.qty: has no label, so each index', $problems, 'A wildcard field with no label is a template per index.');
        $this->assertStringContainsString(':thing', $problems, "The core refuses a placeholder Laravel never filled (MSG-11).");
        $this->assertStringContainsString('RouteBoundRequest', $problems, 'Rules that need the request cannot be listed without one.');
        $this->assertStringContainsString("UnlistableRequest.contact: uses the rule 'phone_number'", $problems, 'An extension rule has no line of Laravel\'s.');
        $this->assertStringNotContainsString("'nullable'", $problems, 'A rule that never fails on its own has nothing to list.');
    }

    /**
     * Laravel's `Password` states its message only once it has failed, and no app can give it a
     * template. Laravel 12.6 and later say which rules a Password applies: each line it can print —
     * its nested rules', and one per requirement it checks — is listed from Laravel's own lines, a
     * value as a marker, and nothing is reported. Earlier releases don't say, so the field is
     * reported with the message to declare for it, as `Rules\File` is, and nothing of the rule's is
     * listed.
     */
    public function testLaravelsPasswordIsListedFromItsLines(): void
    {
        $templates = $this->_templates();

        if (!method_exists(\Illuminate\Validation\Rules\Password::class, 'appliedRules')) {
            $this->assertContains("StorePaymentRequest.pin: uses the rule object Illuminate\\Validation\\Rules\\Password, which declares no message ahead of time — declare its message in messages() as 'pin.Illuminate\\Validation\\Rules\\Password'", $this->_catalog()->problems());
            $this->assertNotContains('The pin field must contain at least one letter.', $templates);

            return;
        }

        foreach (['The pin field must be a string.', 'The pin field must be at least {min} characters.', 'The pin field must contain at least one letter.'] as $template) {
            $this->assertContains($template, $templates);
        }

        $this->assertNotContains('The pin field must contain at least one number.', $templates, 'A requirement the rule does not check is not listed.');
        $this->assertStringNotContainsString('StorePaymentRequest.pin', implode("\n", $this->_catalog()->problems()));
    }

    /**
     * A rule object of Laravel's that states its message only once it has failed, such as
     * `Rules\File`, takes no template from the app: it is reported with the fix an app can apply,
     * a message declared for the field, and listed from that message once declared.
     */
    public function testLaravelsRuleObjectWithNoMessageIsReportedWithAFixAnAppCanApply(): void
    {
        $catalog = MessageCatalogCommand::collect([new FormRequestSource([\Langsys\Laravel\Tests\Fixtures\Http\UploadRequest::class])]);

        $this->assertSame(["UploadRequest.doc: uses the rule object Illuminate\\Validation\\Rules\\File, which declares no message ahead of time — declare its message in messages() as 'doc.Illuminate\\Validation\\Rules\\File'"], $catalog->problems());
        $this->assertContains('Upload the scan as a PDF.', array_column($catalog->templates(), 'template'));
    }

    /** In migrate mode the listing also names what the lang files cannot carry as they stand (MIG-4). */
    public function testMigrateModeListsTheLangFilesProblems(): void
    {
        $this->app->useLangPath(__DIR__ . '/../Fixtures/lang');
        config()->set('langsys.api_url', self::UNREACHABLE_API);
        $this->app->forgetInstance(Client::class);

        $this->artisan('langsys:messages')->expectsOutputToContain('messages.shout')->assertExitCode(0);
    }

    /** MSG-10: a field with no declared label is named, with the name Laravel prints for it instead. */
    public function testAFieldWithNoDeclaredLabelIsNamed(): void
    {
        $advice = implode("\n", $this->_catalog()->advice());

        $this->assertStringContainsString('StorePaymentRequest.holder: has no declared label, so Laravel prints "holder"', $advice);
        $this->assertStringNotContainsString('StorePaymentRequest.cc_number: has no declared label', $advice);
        $this->assertStringNotContainsString('has no declared label', implode("\n", $this->_catalog()->problems()), 'Advice, not a problem.');
    }

    /**
     * MSG-10: the validator is configured as the framework configures it — a FormRequest's
     * `withValidator()`, and laravel-data's, which labels the concrete keys it hands Laravel — so
     * those labels are written in and the fields are not named as unlabelled.
     */
    public function testLabelsSetInWithValidatorAreWrittenIn(): void
    {
        $templates = $this->_templates();
        $advice = implode("\n", $this->_catalog()->advice());

        $this->assertContains('The billing plan field is required.', $templates);
        $this->assertContains('The phrase field is required.', $templates);
        $this->assertNotContains('The items.0.phrase field is required.', $templates);
        $this->assertStringNotContainsString('HookedRequest.plan: has no declared label', $advice);
        $this->assertStringNotContainsString('ImportData.items.0.phrase: has no declared label', $advice);
    }

    /** A `withValidator()` that needs the request is skipped and said once; the fields are still listed. */
    public function testAWithValidatorThatNeedsTheRequestIsSkippedAndSaid(): void
    {
        $this->assertStringContainsString('UnlistableRequest: withValidator() cannot run outside a request', implode("\n", $this->_catalog()->advice()));
        $this->assertStringContainsString('UnlistableRequest.code: uses the rule object', implode("\n", $this->_catalog()->problems()), 'The fields are still listed.');
    }

    /**
     * MSG-7: a message the app defines itself is listed once under the category with its template
     * and code; a class that is also a validation rule is listed per field only, as a rule.
     */
    public function testAnAppMessageIsListedOnceWithItsCode(): void
    {
        config()->set('langsys.messages.classes', [\Langsys\Laravel\Tests\Fixtures\sync\app\QuotaExceeded::class, \Langsys\Laravel\Tests\Fixtures\sync\app\ApiErrors::class, SlugRule::class, \Langsys\Laravel\Tests\Fixtures\Http\PlainSlugRule::class]);
        $catalog = $this->_catalog();
        $listed = array_column($catalog->templates(), null, 'template');

        $this->assertSame('quota_exceeded', $listed['You have used all {limit} requests this month.']['code'] ?? null);
        $this->assertArrayHasKey('The profile handle must be a slug.', $listed, 'The rule is listed per field.');
        $this->assertArrayNotHasKey('The :attribute must be a slug.', $listed, 'And never as an app message.');
        $this->assertArrayNotHasKey('Must be a slug.', $listed, 'A Laravel rule is a rule, whatever else it implements.');
        $this->assertSame('not_found', $listed['That record does not exist.']['code'] ?? null, 'An enum lists each case.');
        $this->assertSame('forbidden', $listed['You may not change this record.']['code'] ?? null);
        $this->assertSame([], array_values(array_filter($catalog->problems(), fn (string $p) => str_contains($p, 'QuotaExceeded') || str_contains($p, 'ApiErrors'))), 'A typed property fills its marker.');

        $this->artisan('langsys:messages', ['-v' => true])->expectsOutputToContain('You have used all {limit} requests this month.')->assertExitCode(0);
    }

    /** MSG-10: the listing names the unlabelled field and passes, `--strict` included. */
    public function testAFieldWithNoDeclaredLabelNeverFailsTheBuild(): void
    {
        $this->app['router']->setRoutes(new \Illuminate\Routing\RouteCollection());
        $this->app['router']->post('/devices', [FormController::class, 'device']);

        $this->artisan('langsys:messages', ['--strict' => true])
            ->expectsOutputToContain('UnlabelledRequest.device_name: has no declared label, so Laravel prints "device name"')
            ->assertExitCode(0);
    }

    /** MSG-7: problems are reported and the build passes; `--strict` fails it. */
    public function testTheCommandReportsByDefaultAndFailsUnderStrict(): void
    {
        $this->artisan('langsys:messages')
            ->expectsOutputToContain('message templates')
            ->expectsOutputToContain('UnlistableRequest.code')
            ->assertExitCode(0);

        $this->artisan('langsys:messages', ['--strict' => true])->assertExitCode(1);
    }

    public function testVerboseListsEachTemplate(): void
    {
        $this->artisan('langsys:messages', ['-v' => true])
            ->expectsOutputToContain('The card number field is required.')
            ->assertExitCode(0);
    }

    public function testRegisterSendsWhatTheCatalogLacks(): void
    {
        $client = new class extends FakeClient {
            public array $registered = [];

            public function canWrite()
            {
                return true;
            }

            public function registerPhrases(array $phrases)
            {
                $this->registered = array_merge($this->registered, $phrases);

                return ['success' => true];
            }
        };
        $client->setLocale('en');
        $client->seed('en', 'Errors', ['The card number field is required.' => null]);
        $this->app->instance(Client::class, $client);

        $this->artisan('langsys:messages', ['--register' => true])->assertExitCode(0);

        $registered = array_column($client->registered, 'phrase');
        $this->assertContains('The holder field is required.', $registered);
        $this->assertNotContains('The card number field is required.', $registered, 'Already in the catalog.');
        $this->assertSame(['Errors'], array_values(array_unique(array_column($client->registered, 'category'))));
    }
}
