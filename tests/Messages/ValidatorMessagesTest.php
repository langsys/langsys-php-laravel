<?php

namespace Langsys\Laravel\Tests\Messages;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Langsys\Laravel\Messages\ValidatorMessages;
use Langsys\Laravel\Tests\TestCase;
use Langsys\SDK\Messages\MessageTemplate;

/**
 * MSG-9 and MSG-10: entries are built from the rules that failed and their parameters, never by
 * parsing the message Laravel rendered. The label comes from Laravel's own label concept and is
 * written into the sentence (MSG-3); a value that cannot be translated stays outside it as a
 * `{name}` marker (MSG-11).
 *
 * The load-bearing test is the equivalence one: filling a template with its params has to
 * reproduce Laravel's own message exactly. That is what keeps the wording Laravel's, and what
 * would catch a rule this package words differently from the framework.
 */
class ValidatorMessagesTest extends TestCase
{
    /** @return array<string, array{rules: array, data: array, attributes: array, field: string}> */
    private function _cases(): array
    {
        return [
            'required'                 => ['rules' => ['cc_number' => 'required'], 'data' => [], 'attributes' => ['cc_number' => 'card number'], 'field' => 'cc_number'],
            'min on text'              => ['rules' => ['password' => 'string|min:8'], 'data' => ['password' => 'short'], 'attributes' => [], 'field' => 'password'],
            'min on a number'          => ['rules' => ['age' => 'numeric|min:18'], 'data' => ['age' => 12], 'attributes' => [], 'field' => 'age'],
            'between on a list'        => ['rules' => ['tags' => 'array|between:1,3'], 'data' => ['tags' => ['a', 'b', 'c', 'd']], 'attributes' => [], 'field' => 'tags'],
            'same as another field'    => ['rules' => ['password' => 'same:password_confirmation'], 'data' => ['password' => 'a', 'password_confirmation' => 'b'], 'attributes' => ['password_confirmation' => 'password confirmation'], 'field' => 'password'],
            'required_if on a value'   => ['rules' => ['vat_id' => 'required_if:type,business'], 'data' => ['type' => 'business'], 'attributes' => ['vat_id' => 'VAT number'], 'field' => 'vat_id'],
            'before a literal date'    => ['rules' => ['born_on' => 'date|before:2020-01-01'], 'data' => ['born_on' => '2024-05-05'], 'attributes' => [], 'field' => 'born_on'],
            'before another field'     => ['rules' => ['starts_at' => 'date|before:ends_at'], 'data' => ['starts_at' => '2024-05-05', 'ends_at' => '2024-01-01'], 'attributes' => ['ends_at' => 'end date'], 'field' => 'starts_at'],
            'before a field left empty' => ['rules' => ['starts_at' => 'date|before:ends_at', 'ends_at' => 'nullable|date'], 'data' => ['starts_at' => '2024-05-05'], 'attributes' => ['ends_at' => 'end date'], 'field' => 'starts_at'],
            'before a field nothing declares' => ['rules' => ['starts_at' => 'date|before:ends_at'], 'data' => ['starts_at' => '2024-05-05'], 'attributes' => ['ends_at' => 'end date'], 'field' => 'starts_at'],
            'gt another field holding a value' => ['rules' => ['price' => 'numeric|gt:min_price'], 'data' => ['price' => 5, 'min_price' => 10], 'attributes' => ['min_price' => 'minimum price'], 'field' => 'price'],
            'gt another field left empty' => ['rules' => ['price' => 'numeric|gt:min_price'], 'data' => ['price' => 5], 'attributes' => ['min_price' => 'minimum price'], 'field' => 'price'],
            'gt a number'              => ['rules' => ['qty' => 'numeric|gt:0'], 'data' => ['qty' => -1], 'attributes' => [], 'field' => 'qty'],
            'a list of file types'     => ['rules' => ['avatar' => 'mimes:pdf,png'], 'data' => ['avatar' => 'x'], 'attributes' => [], 'field' => 'avatar'],
            'digits'                   => ['rules' => ['pin' => 'digits:4'], 'data' => ['pin' => '123'], 'attributes' => [], 'field' => 'pin'],
            'required_with'            => ['rules' => ['city' => 'required_with:street,zip'], 'data' => ['street' => 'Main'], 'attributes' => ['street' => 'street name'], 'field' => 'city'],
            'in'                       => ['rules' => ['status' => 'in:draft,published'], 'data' => ['status' => 'archived'], 'attributes' => [], 'field' => 'status'],
        ];
    }

    private function _entry(array $case): \Langsys\SDK\Messages\ServerMessage
    {
        $validator = Validator::make($case['data'], $case['rules'], [], $case['attributes']);
        $this->assertTrue($validator->fails(), 'The case must fail, or it proves nothing.');

        $entries = ValidatorMessages::fromValidator($validator, 'en');
        $this->assertNotSame([], $entries);

        return $entries[0];
    }

    /**
     * The template is Laravel's sentence: filling it with its own params gives back, byte for byte,
     * the message Laravel rendered for that failure.
     */
    public function testAFilledTemplateReproducesLaravelsOwnMessage(): void
    {
        foreach ($this->_cases() as $name => $case) {
            $validator = Validator::make($case['data'], $case['rules'], [], $case['attributes']);
            $validator->fails();

            $entry = ValidatorMessages::fromValidator($validator, 'en')[0];

            $this->assertSame(
                $validator->errors()->first($case['field']),
                MessageTemplate::fill($entry->getTemplate(), $entry->getParams()),
                "Case: {$name}"
            );
        }
    }

    /** MSG-3: the label is part of the sentence, never a marker, and no Laravel placeholder survives. */
    public function testLabelsAreWrittenInAndNoPlaceholderSurvives(): void
    {
        foreach ($this->_cases() as $name => $case) {
            $template = $this->_entry($case)->getTemplate();

            $this->assertDoesNotMatchRegularExpression('/(?<![\w:]):[a-z][a-z_]*/', $template, "Case: {$name}");
        }

        $this->assertStringContainsString('card number', $this->_entry($this->_cases()['required'])->getTemplate());
        $this->assertStringContainsString('password confirmation', $this->_entry($this->_cases()['same as another field'])->getTemplate());
        $this->assertStringContainsString('end date', $this->_entry($this->_cases()['before another field'])->getTemplate());
        $this->assertStringContainsString('end date', $this->_entry($this->_cases()['before a field left empty'])->getTemplate(), 'A field the request declares names a field, sent or not.');
        $this->assertSame('The starts at field must be a date before end date.', $this->_entry($this->_cases()['before a field nothing declares'])->getTemplate(), 'An operand that is no date names a field, as Laravel reads it.');
        $this->assertSame('The price field must be greater than minimum price.', $this->_entry($this->_cases()['gt another field left empty'])->getTemplate(), 'An empty field is written in by its label.');

        $holding = $this->_entry($this->_cases()['gt another field holding a value']);
        $this->assertSame('The price field must be greater than {value}.', $holding->getTemplate(), "A field holding a value is compared by that value's size, a number.");
        $this->assertSame(['value' => 10], $holding->getParams());

        $number = $this->_entry($this->_cases()['gt a number']);
        $this->assertSame('The qty field must be greater than {value}.', $number->getTemplate(), 'A number is a value, never a label.');
        $this->assertSame(['value' => 0], $number->getParams());
    }

    /** MSG-11 and MSG-4: a value that cannot be translated stays outside the phrase, and a number stays a number. */
    public function testValuesStayOutsideThePhraseAsMarkers(): void
    {
        $entry = $this->_entry($this->_cases()['min on text']);

        $this->assertSame('The password field must be at least {min} characters.', $entry->getTemplate());
        $this->assertSame(['min' => 8], $entry->getParams());
        $this->assertIsInt($entry->getParams()['min']);

        $this->assertSame('The avatar field must be a file of type: {values}.', $this->_entry($this->_cases()['a list of file types'])->getTemplate());
        $this->assertSame('The born on field must be a date before {date}.', $this->_entry($this->_cases()['before a literal date'])->getTemplate());
    }

    /** MSG-2: the code is Laravel's own name for the rule that failed, whatever the field's type. */
    public function testTheCodeIsLaravelsRuleName(): void
    {
        $this->assertSame('min', $this->_entry($this->_cases()['min on text'])->getCode());
        $this->assertSame('min', $this->_entry($this->_cases()['min on a number'])->getCode());
        $this->assertSame('between', $this->_entry($this->_cases()['between on a list'])->getCode());
        $this->assertSame('required', $this->_entry($this->_cases()['required'])->getCode());
        $this->assertSame('same', $this->_entry($this->_cases()['same as another field'])->getCode());
        $this->assertSame('in', $this->_entry($this->_cases()['in'])->getCode());
    }

    /** A rule object or a closure fails under the class Laravel records it by, and that is its code. */
    public function testARuleObjectOrClosureCarriesTheClassLaravelRecords(): void
    {
        $validator = Validator::make(['code' => 'abc', 'name' => 'x'], [
            'code' => [new Fixtures\Uppercase()],
            'name' => [fn (string $attribute, mixed $value, \Closure $fail) => $fail('The :attribute is taken.')],
        ]);
        $validator->fails();

        $entries = ValidatorMessages::fromValidator($validator, 'en');

        $this->assertSame([Fixtures\Uppercase::class, \Illuminate\Validation\ClosureValidationRule::class], array_map(fn ($entry) => $entry->getCode(), $entries));
    }

    /**
     * A rule object's entry carries its own message, even when an earlier rule on the same field
     * failed too: Laravel keeps a field's messages in the order its rules failed.
     */
    public function testARuleObjectCarriesItsOwnMessageBesideAnotherFailure(): void
    {
        $validator = Validator::make(['code' => 'abc'], ['code' => ['in:ABC,DEF', new Fixtures\Uppercase()]]);
        $validator->fails();

        $entries = ValidatorMessages::fromValidator($validator, 'en');

        $this->assertSame(['in', Fixtures\Uppercase::class], array_map(fn ($entry) => $entry->getCode(), $entries));
        $this->assertSame('The code must be uppercase.', $entries[1]->getTemplate());
    }

    /**
     * FRM-2: a rule object that states its template is sent from it — the label written in, the
     * value a marker filled from its public property — not from the text Laravel filled.
     */
    public function testARuleObjectWithATemplateIsSentFromIt(): void
    {
        $validator = Validator::make(['reference' => 'one two three four'], ['reference' => [new \Langsys\Laravel\Tests\Fixtures\Http\MaxWords(3)]], [], ['reference' => 'payment reference']);
        $validator->fails();

        [$entry] = ValidatorMessages::fromValidator($validator, 'en');

        $this->assertSame('The payment reference may not be more than {max} words.', $entry->getTemplate());
        $this->assertSame(['max' => 3], $entry->getParams());
        $this->assertSame('The payment reference may not be more than 3 words.', $validator->errors()->first('reference'), "Laravel's own message is untouched.");
    }

    /** A rule object that fails twice sends both messages, one entry each, after the built-in rule's. */
    public function testEachFailureOfARuleObjectIsItsOwnEntry(): void
    {
        $validator = Validator::make(['secret' => 'ab'], ['secret' => ['min:5', new Fixtures\TwoFailures()]]);
        $validator->fails();

        $templates = array_map(fn ($entry) => $entry->getTemplate(), ValidatorMessages::fromValidator($validator, 'en'));

        $this->assertSame([
            'The secret field must be at least {min} characters.',
            'The secret is too plain.',
            'The secret is too short to be safe.',
        ], $templates);
    }

    /** One entry per failed rule, in order, each carrying its own field. */
    public function testOneEntryPerFailedRule(): void
    {
        $validator = Validator::make(['email' => 'no'], ['email' => 'email|min:5', 'name' => 'required']);
        $validator->fails();

        $entries = ValidatorMessages::fromValidator($validator, 'en');

        $this->assertSame(['email', 'min', 'required'], array_map(fn ($entry) => $entry->getCode(), $entries));
        $this->assertSame(['email', 'email', 'name'], array_map(fn ($entry) => $entry->getField(), $entries));
    }

    /**
     * The template is the source sentence, so it is read in the language the templates are written
     * in — not in the language of the request. An application in fill mode has lang files for the
     * request locale, and translating those would register a Spanish sentence as source text.
     */
    public function testTheSentenceIsReadInTheSourceLanguageNotTheRequestLocale(): void
    {
        app()->setLocale('es');
        Lang::addLines(['validation.required' => 'El campo :attribute es obligatorio.'], 'es');

        $validator = Validator::make([], ['cc_number' => 'required'], [], ['cc_number' => 'card number']);
        $validator->fails();

        $this->assertSame('El campo card number es obligatorio.', $validator->errors()->first('cc_number'), 'Control: Laravel itself renders the Spanish line.');
        $this->assertSame('The card number field is required.', ValidatorMessages::fromValidator($validator, 'en')[0]->getTemplate());
    }

    /**
     * MSG-9 and MSG-2: a failure that arrives with text and no rule keeps the text as its template,
     * and carries no code — Laravel has no identifier for it, and the entry invents none.
     */
    public function testATextOnlyFailureCarriesNoCode(): void
    {
        $exception = ValidationException::withMessages(['token' => 'This link has expired.']);

        $entries = ValidatorMessages::fromValidator($exception->validator, 'en');

        $this->assertCount(1, $entries);
        $this->assertNull($entries[0]->getCode());
        $this->assertArrayNotHasKey('code', $entries[0]->toArray());
        $this->assertSame('This link has expired.', $entries[0]->getTemplate());
        $this->assertSame('token', $entries[0]->getField());
    }

    /**
     * MSG-3: what Laravel fills into any message — the user's input, a list item's position — is a
     * value, a marker in the template, so one sentence serves every input and every item.
     */
    public function testTheInputAndAPositionAreMarkers(): void
    {
        $validator = Validator::make(
            ['contact' => 'bob@@nowhere', 'lines' => [['qty' => 1], ['qty' => 0]]],
            ['contact' => 'email', 'lines.*.qty' => 'integer|min:1'],
            ['contact.email' => ':input is not a valid email address.', 'lines.*.qty.min' => 'Line #:position needs at least :min.']
        );
        $validator->fails();

        $entries = array_map(fn ($entry) => [$entry->getTemplate(), $entry->getParams()], $validator->serverMessages());

        $this->assertContains(['{input} is not a valid email address.', ['input' => 'bob@@nowhere']], $entries);
        $this->assertContains(['Line #{position} needs at least {min}.', ['position' => 2, 'min' => 1]], $entries);

        $nested = Validator::make(['groups' => [['items' => [['qty' => 1]]], ['items' => [['qty' => 0]]]]], ['groups.*.items.*.qty' => 'integer|min:1'], ['groups.*.items.*.qty.min' => 'Group :first-position, item :second-position: at least :min.']);
        $nested->fails();

        $this->assertSame([['Group {first_position}, item {second_position}: at least {min}.', ['first_position' => 2, 'second_position' => 1, 'min' => 1]]], array_map(fn ($entry) => [$entry->getTemplate(), $entry->getParams()], $nested->serverMessages()), "A marker's name is a word: Laravel's dashed placeholders take an underscore.");
    }

    /**
     * MSG-3: each spelling of a placeholder Laravel fills is a marker and no other — `:index` and
     * `:Index` alike, since Laravel reads a list item's index, position and ordinal position
     * whatever their case, while `:Input` and `:MIN` stay as written, as Laravel prints them — so
     * filling the template gives back Laravel's message byte for byte.
     */
    public function testEachSpellingLaravelFillsIsAMarkerAndOnlyThose(): void
    {
        $ordinals = method_exists(\Illuminate\Validation\Validator::class, 'replaceOrdinalPositionPlaceholder');
        $validator = Validator::make(
            ['groups' => [['items' => [['qty' => 1]]], ['items' => [['qty' => 0]]]]],
            ['groups.*.items.*.qty' => 'integer|min:1'],
            ['groups.*.items.*.qty.min' => 'Group :index (:Index, :first-index, :ordinal-position, :FIRST-ORDINAL-POSITION), item :second-index (:second-ordinal-position): at least :min, not :MIN or :Min; :Input stays.']
        );
        $validator->fails();

        [$entry] = $validator->serverMessages();

        $this->assertSame($validator->errors()->first('groups.1.items.0.qty'), MessageTemplate::fill($entry->getTemplate(), $entry->getParams()));
        $this->assertSame(
            $ordinals
                ? 'Group {index} ({index}, {first_index}, {ordinal_position}, {first_ordinal_position}), item {second_index} ({second_ordinal_position}): at least {min}, not :MIN or :Min; :Input stays.'
                : 'Group {index} ({index}, {first_index}, :ordinal-position, :FIRST-ORDINAL-POSITION), item {second_index} (:second-ordinal-position): at least {min}, not :MIN or :Min; :Input stays.',
            $entry->getTemplate()
        );
        $expected = ['index' => 1, 'first_index' => 1, 'second_index' => 0, 'min' => 1] + ($ordinals ? ['ordinal_position' => '2nd', 'first_ordinal_position' => '2nd', 'second_ordinal_position' => '1st'] : []);
        $params = $entry->getParams();
        ksort($expected);
        ksort($params);
        $this->assertSame($expected, $params);
    }

    /**
     * Laravel's `Password` sends each line it printed as the listing lists it: a nested rule's with
     * its value as a marker, a requirement's as Laravel's line, so filling the template gives back
     * Laravel's message. That needs Laravel 12.6 or later, which says which rules a Password
     * applies. Before it, the listing reports the field with the message to declare for it, and
     * the lines go out without markers, as Laravel printed them in the source language.
     */
    public function testLaravelsPasswordSendsTheTemplatesTheListingLists(): void
    {
        $request = new \Langsys\Laravel\Tests\Fixtures\Http\PasswordRequest();
        $validator = Validator::make(['pin' => 'ab cd'], $request->rules(), $request->messages());
        $validator->fails();

        $entries = $validator->serverMessages();

        if (!method_exists(\Illuminate\Validation\Rules\Password::class, 'appliedRules')) {
            $this->assertSame(array_map(fn (string $text) => [$text, []], $validator->errors()->get('pin')), array_map(fn ($entry) => [$entry->getTemplate(), $entry->getParams()], $entries));
            $this->assertSame(array_fill(0, count($entries), \Illuminate\Validation\Rules\Password::class), array_map(fn ($entry) => $entry->getCode(), $entries), 'The code is the class Laravel records the failure under.');

            $catalog = \Langsys\SDK\Messages\MessageCatalogCommand::collect([new \Langsys\Laravel\Messages\FormRequestSource([\Langsys\Laravel\Tests\Fixtures\Http\PasswordRequest::class])]);

            $this->assertSame([], array_column($catalog->templates(), 'template'));
            $this->assertSame(["PasswordRequest.pin: uses the rule object Illuminate\\Validation\\Rules\\Password, which declares no message ahead of time — declare its message in messages() as 'pin.Illuminate\\Validation\\Rules\\Password'"], $catalog->problems());

            return;
        }

        $this->assertSame([
            ['The pin field must be at least {min} characters.', ['min' => 8]],
            ['The pin field confirmation does not match.', []],
            ['The pin may not be more than {max} words.', ['max' => 1]],
            ['Enter a valid code.', []],
            ['The pin field must contain at least one uppercase and one lowercase letter.', []],
            ['Add a number to pin.', []],
        ], array_map(fn ($entry) => [$entry->getTemplate(), $entry->getParams()], $entries));
        $this->assertSame($validator->errors()->get('pin'), array_map(fn ($entry) => MessageTemplate::fill($entry->getTemplate(), $entry->getParams()), $entries));
        $this->assertSame(array_fill(0, 6, \Illuminate\Validation\Rules\Password::class), array_map(fn ($entry) => $entry->getCode(), $entries), 'The code is the class Laravel records the failure under.');

        $catalog = \Langsys\SDK\Messages\MessageCatalogCommand::collect([new \Langsys\Laravel\Messages\FormRequestSource([\Langsys\Laravel\Tests\Fixtures\Http\PasswordRequest::class])]);

        $this->assertEqualsCanonicalizing([
            'The pin field must be a string.',
            'The pin field must be at least {min} characters.',
            'The pin field must not be greater than {max} characters.',
            'The pin field confirmation does not match.',
            'The pin may not be more than {max} words.',
            'Enter a valid code.',
            'The pin field must contain at least one uppercase and one lowercase letter.',
            'The pin field must contain at least one letter.',
            'The pin field must contain at least one symbol.',
            'Add a number to pin.',
            'The given pin has appeared in a data leak. Please choose a different pin.',
        ], array_column($catalog->templates(), 'template'), 'The listing lists every line it can print, a requirement the app worded as the app worded it.');
        $this->assertStringContainsString('PasswordRequest.pin: is a rule object without a template', implode("\n", $catalog->problems()), 'A rule object given to Password with no template is reported, as anywhere else.');
    }

    /**
     * A message the app declares for `Password` is what Laravel prints in place of the rule's
     * lines, on every Laravel: the listing lists it and reports nothing, and a failure sends it in
     * the source language, whatever the request's. Before Laravel 12.6 it is how a Password's
     * failure is translated.
     */
    public function testAMessageDeclaredForLaravelsPasswordIsListedAndSent(): void
    {
        Lang::addLines(['validation.min.string' => 'El campo :attribute debe tener al menos :min caracteres.'], 'es');
        $request = new \Langsys\Laravel\Tests\Fixtures\Http\DeclaredPasswordRequest();

        foreach (['en', 'es'] as $locale) {
            app()->setLocale($locale);
            $validator = Validator::make(['pin' => 'ab'], $request->rules(), $request->messages());
            $validator->fails();

            $this->assertSame(['Choose a stronger pin.'], $validator->errors()->get('pin'), "Control: in $locale Laravel prints the declared message alone.");
            $this->assertSame([['Choose a stronger pin.', [], \Illuminate\Validation\Rules\Password::class]], array_map(fn ($entry) => [$entry->getTemplate(), $entry->getParams(), $entry->getCode()], $validator->serverMessages()), "Sent in $locale.");
        }

        $catalog = \Langsys\SDK\Messages\MessageCatalogCommand::collect([new \Langsys\Laravel\Messages\FormRequestSource([\Langsys\Laravel\Tests\Fixtures\Http\DeclaredPasswordRequest::class])]);

        $this->assertSame(['Choose a stronger pin.'], array_column($catalog->templates(), 'template'));
        $this->assertSame([], $catalog->problems());
    }

    /** A rule's message Laravel files under another field is that field's, as text, and the rule's own field sends none. */
    public function testAMessageKeyedToAnotherFieldIsThatFieldsText(): void
    {
        $validator = Validator::make(['code' => 'x'], ['code' => [new \Langsys\Laravel\Tests\Fixtures\Http\OtherFieldRule()]]);
        $validator->fails();

        $this->assertSame(['other' => ['Pick another.']], $validator->errors()->messages(), 'Control: Laravel files it under the other field.');
        $this->assertSame([['other', 'Pick another.']], array_map(fn ($entry) => [$entry->getField(), $entry->getTemplate()], $validator->serverMessages()));
    }

    /**
     * MSG-11: each entry a failure sends is handed to the core's `emitMessage()`, in the locale the
     * request is served in, so the core can warn when a marker carries a value its catalog
     * translates. The warning is the core's.
     */
    public function testEachEntryIsEmittedToTheCoreInTheServedLocale(): void
    {
        $client = new class () extends \Langsys\Laravel\Tests\Fakes\FakeClient {
            /** @var list<array{0: ?string, 1: ?string}> */
            public array $emitted = [];

            public function emitMessage(\Langsys\SDK\Messages\ServerMessage $message)
            {
                $this->emitted[] = [$message->getTemplate(), $this->getLocale()];

                return $message;
            }
        };
        $this->app->instance(\Langsys\SDK\Client::class, $client);
        $this->app->setLocale('es-ES');

        $validator = Validator::make(['password' => 'short'], ['password' => 'string|min:8', 'name' => 'required']);
        $validator->fails();

        $this->assertSame([['The password field must be at least {min} characters.', 'es-es'], ['The name field is required.', 'es-es']], $client->emitted);
        $this->assertSame(array_map(fn ($entry) => $entry->getTemplate(), $validator->serverMessages()), array_column($client->emitted, 0));
    }

    /**
     * An `after()` hook's message on a field its rules also failed is an entry of its own, its text
     * its template (MSG-9): Laravel runs every rule, then the hooks, so the hook's message follows
     * the rules' — and is never filed under a rule object on that field.
     */
    public function testAHooksMessageOnAFailedFieldIsAnEntryOfItsOwn(): void
    {
        $validator = Validator::make(['email' => '', 'nick' => 'x'], [
            'email' => 'required',
            'nick'  => [fn (string $attribute, mixed $value, \Closure $fail) => $fail('That nickname is taken.')],
        ])->after(function ($validator) {
            $validator->errors()->add('email', 'That domain is blocked.');
            $validator->errors()->add('nick', 'Nicknames are closed today.');
        });
        $validator->fails();

        $entries = array_map(fn ($entry) => [$entry->getField(), $entry->getTemplate(), $entry->getCode()], $validator->serverMessages());

        $this->assertCount(4, $validator->errors()->all(), 'Control: the bag holds both rules\' messages and both hooks\'.');
        $this->assertContains(['email', 'The email field is required.', 'required'], $entries);
        $this->assertContains(['email', 'That domain is blocked.', null], $entries);
        $this->assertContains(['nick', 'Nicknames are closed today.', null], $entries);
        $this->assertCount(4, $entries);
    }
}
