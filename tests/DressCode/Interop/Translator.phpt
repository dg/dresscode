<?php declare(strict_types=1);

use DressCode\Config\{ConfigResolver, Loader, PluginRegistry};
use DressCode\ConfigurationException;
use DressCode\Engine\ProcessRunner;
use DressCode\Interop\{ForeignRules, PhpCodeSniffer, PhpCsFixer, Translation, Translator};
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


/** @return array<string, array<string, mixed>|Closure(array<string, mixed>, Translation): mixed> */
function allTranslations(): array
{
	return PhpCsFixer::getTranslations() + PhpCodeSniffer::getTranslations();
}


/** Resolves the configuration the translation prints, which throws on a decision or a value the catalogue does not accept. */
function resolveTranslation(Translation $translation): DressCode\Config\ResolvedConfig
{
	$file = createTempDir('translator') . '/dresscode.php';
	file_put_contents($file, $translation->toDraft()->toPhp());
	return new ConfigResolver(new PluginRegistry)->resolve(Loader::loadFile($file), DressCode\Config::DefaultPhpVersion);
}


/**
 * @param  array<string, mixed>  $places  place => value
 * @return array<string, mixed>  path => value
 */
function commaPlaces(array $places): array
{
	$paths = [];
	foreach ($places as $place => $value) {
		$paths["multiline.trailingComma.$place"] = $value;
	}

	return $paths;
}


test('a translation names a decision that exists and values it accepts', function () {
	$catalogue = (new PluginRegistry)->getCatalogue();
	$translator = new Translator;
	foreach (array_keys(allTranslations()) as $foreign) {
		$paths = $translator->findPaths($foreign);
		Assert::true(
			$paths !== [] || noteMessages($translator->translate([$foreign => true])) !== [],
			"$foreign translates to nothing and says nothing",
		);
		foreach ($paths as $path) {
			Assert::notNull($catalogue->find($path), "$foreign names the unknown decision $path");
		}

		Assert::noError(fn() => resolveTranslation($translator->translate([$foreign => true])));
	}
});


test('the two name spaces do not overlap', function () {
	Assert::same([], array_intersect_key(PhpCsFixer::getTranslations(), PhpCodeSniffer::getTranslations()));
	Assert::same([], array_intersect_key(PhpCsFixer::getSets(), PhpCodeSniffer::getSets()));
	foreach (array_keys(PhpCsFixer::getTranslations()) as $fixer) {
		Assert::false(str_contains($fixer, '.'), "$fixer is not a fixer name");
	}

	foreach (array_keys(PhpCodeSniffer::getTranslations()) as $sniff) {
		Assert::true((bool) preg_match('~^\w+(\.\w+)+$~D', $sniff), "$sniff is not a sniff code");
	}
});


test('a set becomes a preset, an unknown rule a warning', function () {
	$translation = (new Translator)->translate([
		'@PSR12' => true, 'PSR12' => true, '@Symfony' => true, '@PhpCsFixer' => true, 'no_such_fixer' => true,
		'Squiz' => true, 'Generic.Files.LineLength.TooLong' => true, 'Acme.Cat.Name.Code' => true,
	]);
	Assert::same(['dresscode/psr12', 'dresscode/symfony'], $translation->presets);
	Assert::same([], $translation->decisions);
	Assert::same([
		'The rule set `@PhpCsFixer` has no DressCode preset; start from the preset `symfony`, the nearest one.',
		'No DressCode rule covers `no_such_fixer`.',
		'The standard `Squiz` has no DressCode preset; start from the preset `perCs` or `psr12`.',
		'`Generic.Files.LineLength.TooLong` is one message of `Generic.Files.LineLength`, which DressCode cannot enable alone.',
		'No DressCode rule covers `Acme.Cat.Name.Code`.',
	], noteMessages($translation));
});


test('every rule read is counted once under the worst said of it', function () {
	$translation = (new Translator)->translate([
		'cast_spaces' => true,
		'phpdoc_trim' => false,
		'void_return' => true,
		'no_spaces_around_offset' => ['positions' => ['inside']],
		'no_extra_blank_lines' => ['tokens' => ['break', 'switch']],
		'no_such_fixer' => true,
		'another_such_fixer' => true,
	]);
	Assert::same(
		['whole' => 2, 'off' => 1, 'difference' => 1, 'request' => 2, 'uncovered' => 2, 'general' => 1],
		$translation->countRules(),
	);
	Assert::same(
		['kind' => 'uncovered', 'rules' => ['no_such_fixer'], 'message' => 'No DressCode rule covers `no_such_fixer`.'],
		array_find($translation->listNotes(), fn(array $note) => $note['kind'] === 'uncovered'),
	);

	// a decision no rule can give counts against every rule that gave it a value, in the order of neither
	$translation = (new Translator)->translate(['single_import_per_statement' => true, 'group_import' => true]);
	Assert::same(
		['whole' => 0, 'off' => 0, 'difference' => 0, 'request' => 2, 'uncovered' => 0, 'general' => 1],
		$translation->countRules(),
	);
	Assert::same(['group_import', 'single_import_per_statement'], $translation->listNotes()[0]['rules'] ?? null);

	// and so does one that gives it a value after the contradiction, which the one note names too
	$translation = (new Translator)->translate([
		'single_import_per_statement' => true,
		'group_import' => true,
		'SlevomatCodingStandard.Namespaces.DisallowGroupUse' => true,
	]);
	Assert::same(
		['whole' => 0, 'off' => 0, 'difference' => 0, 'request' => 3, 'uncovered' => 0, 'general' => 1],
		$translation->countRules(),
	);
	Assert::contains(
		'`SlevomatCodingStandard.Namespaces.DisallowGroupUse`, `group_import`, `single_import_per_statement`: the values given to `imports.grouping.class` contradict each other; DressCode leaves it out, for the configuration to set by hand.',
		noteMessages($translation),
	);

	// two line lengths are said of both rules that named them
	$translation = (new Translator)->translate([
		'SlevomatCodingStandard.Files.LineLength' => ['lineLengthLimit' => 100],
		'Generic.Files.LineLength' => ['lineLimit' => 80],
	]);
	Assert::contains(
		'`Generic.Files.LineLength`, `SlevomatCodingStandard.Files.LineLength`: the line lengths `80` and `100` are named; DressCode has one and keeps the narrower.',
		noteMessages($translation),
	);

	// a rule set names rules and is none, a set for a version of PHP stands for its rules
	Assert::same(1, (new Translator)->translate(['@PSR12' => true, 'cast_spaces' => true])->ruleCount);
	Assert::same(14, (new Translator)->translate(['@PHP84Migration' => true])->ruleCount);
});


test('what was not carried over closes the configuration in one block, the uncovered rules in order', function () {
	$translation = (new Translator)->translate([
		'void_return' => true,
		'no_spaces_around_offset' => ['positions' => ['inside']],
		'zeta_fixer' => true,
		'alpha_fixer' => true,
	]);
	Assert::match(<<<'XX'
		Left behind by the translation. Delete this block and the comment at the top once it is dealt with.

		Waiting for you
		  ! The indentation and the line ending are not translated; set them with `indentation.unit` and
		      `file.lineEnding`.
		  ! `no_spaces_around_offset`: its options were not translated; set them by hand,
		      `dresscode explain spacing.padding.offset` describes them.

		Works a little differently
		  ~ `void_return` adds only `void`; `types.declaration.return` also takes the type of `@return`.

		No DressCode rule, so nothing checks these now
		  ✗ alpha_fixer, zeta_fixer
		XX, $translation->formatNotes());
	Assert::match(
		"# Where it comes from\n# What could not be carried over is at the end of this file.\n%A%\n\n# Left behind %a%\n#\n# Waiting for you\n#   ! The indentation %A%\n#   ✗ alpha_fixer, zeta_fixer\n",
		$translation->toDraft('Where it comes from')->toNeon(),
	);
	// with nothing left behind the file has no reason to point at it
	Assert::same(
		"# Where it comes from\nuse: psr12\n",
		(new Translator)->translate(['@PSR12' => true])->toDraft('Where it comes from')->toNeon(),
	);

	Assert::same('', (new Translator)->translate(['@PSR12' => true])->formatNotes());
});


test('a set moving the code to a version of PHP stands for its rules, which a later rule overrides', function () {
	$translation = (new Translator)->translate(['@PHP84Migration' => true, 'array_syntax' => false]);
	Assert::same([], $translation->presets);
	Assert::same('keep', $translation->decisions['literals.arraySyntax.array']);
	Assert::same('short', $translation->decisions['literals.arraySyntax.list']);
	Assert::same('forbidden', $translation->decisions['classes.instantiationWrapping']);
	Assert::same('forbidden', $translation->decisions['upgrading.php.implicitNullable']);
	// what PHP 8.0 no longer parses has nothing to translate
	Assert::false(array_any(noteMessages($translation), fn(string $warning) => str_contains($warning, 'normalize_index_brace')));

	// a set turned off turns its rules off
	Assert::same('keep', (new Translator)->translate(['@PHP8x4Migration' => false])->decisions['classes.instantiationWrapping']);
});


test('the tags of final_internal_class are annotations, and the translation says they may be attributes', function () {
	$translation = (new Translator)->translate(['final_internal_class' => ['include' => ['internal', '@Custom'], 'exclude' => ['Entity']]]);
	Assert::same(['@internal', '@Custom'], $translation->decisions['classes.internalClass.markers']);
	Assert::same(['@Entity'], $translation->decisions['classes.internalClass.except']);
	Assert::contains('reads `internal`, `@Custom`, `Entity` as attributes too', implode("\n", noteMessages($translation)));

	// an empty include makes every class final, which the markers cannot say
	$translation = (new Translator)->translate(
		['final_internal_class' => ['include' => [], 'consider_absent_docblock_as_internal_class' => true]],
	);
	Assert::false(isset($translation->decisions['classes.internalClass.markers']));
	Assert::same([
		'`final_internal_class` with an empty `include` makes every class final; `classes.internalClass.markers` cannot be empty, so it stays `@internal`.',
		'`final_internal_class` makes a class without a doc comment final too, which DressCode does not.',
	], noteMessages($translation));
});


test('ordered_class_elements takes the kinds of any visibility, and stands an abstract or readonly one for its visibility', function () {
	$translation = (new Translator)->translate(['ordered_class_elements' => ['order' => [
		'use_trait', 'constant', 'property_static', 'property', 'method_public_abstract', 'method_public', 'method_abstract', 'phpunit',
	]]]);
	Assert::same(
		['traitUse', 'constant', 'publicStaticProperty', 'protectedStaticProperty', 'privateStaticProperty', 'property', 'publicMethod'],
		$translation->decisions['classes.members.order'],
	);
	Assert::same([
		'`ordered_class_elements` with `method_public_abstract` has no kind of its own; DressCode orders an abstract or a readonly member with the others of its visibility.',
		'`ordered_class_elements` with `method_abstract`, `phpunit` has no equivalent in `classes.members.order`; those are left out.',
	], noteMessages($translation));
});


test('a format of type hints told to check the doc comments sets their notation too', function () {
	$sniff = 'SlevomatCodingStandard.TypeHints.UnionTypeHintFormat';
	$translation = (new Translator)->translate(
		[$sniff => ['shortNullable' => 'no', 'nullPosition' => 'last', 'enableForDocComments' => true]],
	);
	Assert::same(
		[
			'types.nullable' => 'union',
			'types.nullPosition' => 'last',
			'phpdoc.types.nullable' => 'union',
			'phpdoc.types.nullPosition' => 'last',
		],
		$translation->decisions,
	);
	Assert::same(['types.nullable' => 'questionMark'], (new Translator)->translate([$sniff => ['shortNullable' => 'yes']])->decisions);

	Assert::contains(
		'`ordered_types` with `case_sensitive`',
		implode("\n", noteMessages((new Translator)->translate(['ordered_types' => ['case_sensitive' => true]]))),
	);
});


test('single_line_empty_body collapses an empty anonymous class braces_position would expand, in either order, and a closure', function () {
	$expanded = ['braces_position' => ['allow_single_line_empty_anonymous_classes' => false]];
	Assert::same('expanded', (new Translator)->translate($expanded)->decisions['braces.emptyBody.anonymousClass']);
	foreach ([[...$expanded, 'single_line_empty_body' => true], ['single_line_empty_body' => true, ...$expanded]] as $rules) {
		Assert::same('collapsed', (new Translator)->translate($rules)->decisions['braces.emptyBody.anonymousClass']);
	}

	// a closure is a function too
	Assert::same('collapsed', (new Translator)->translate(['single_line_empty_body' => true])->decisions['braces.emptyBody.closure']);
});


test('the space after `!` is not_operator_with_successor_space beside unary_operator_spaces, in either order', function () {
	foreach ([
		['unary_operator_spaces', 'not_operator_with_successor_space'],
		['not_operator_with_successor_space', 'unary_operator_spaces'],
	] as $order) {
		$decisions = (new Translator)->translate(array_fill_keys($order, true))->decisions;
		Assert::same('spaced', $decisions['spacing.logicalNot']);
		Assert::same('compact', $decisions['spacing.unaryOperator']);
	}

	Assert::same('compact', (new Translator)->translate(['unary_operator_spaces' => true])->decisions['spacing.logicalNot']);
});


test('PER Coding Style of PHP CS Fixer leaves the parentheses around `new` alone unless a rule removes them', function () {
	Assert::same('keep', (new Translator)->translate(['@PER-CS' => true])->decisions['classes.instantiationWrapping']);
	Assert::same(
		'forbidden',
		(new Translator)->translate(['@PER-CS' => true, '@PHP84Migration' => true])->decisions['classes.instantiationWrapping'],
	);
	Assert::false(isset((new Translator)->translate(['@PSR12' => true])->decisions['classes.instantiationWrapping']));
});


test('an element with no rule of its own is dropped from the list, not passed on', function () {
	// @Symfony asks for array_destructuring, which dresscode/trailingComma does not know
	$translation = (new Translator)->translate([
		'trailing_comma_in_multiline' => ['elements' => ['array_destructuring', 'arrays', 'match', 'parameters']],
	]);
	Assert::same(
		commaPlaces([
			'array' => 'required', 'parameter' => 'required', 'matchArm' => 'required', 'argument' => 'keep', 'closureUse' => 'keep',
			'import' => 'keep', 'list' => 'keep',
		]),
		$translation->decisions,
	);
	Assert::same(
		['`trailing_comma_in_multiline` with `array_destructuring` is translated only for the short `[...]`, which `trailingComma` sets under the key `array`; a multi-line `list()` keeps its comma as written.'],
		noteMessages($translation),
	);
});


test('a set of aliases PHP 8 no longer has is dropped from the list', function () {
	$translation = (new Translator)->translate([
		'no_alias_functions' => ['sets' => ['@internal', '@mbreg', '@exif']],
	]);
	Assert::same(['hygiene.aliasFunctions' => ['core']], $translation->decisions);
	Assert::same([
		'`no_alias_functions` with `@mbreg` has no equivalent; PHP 8 has none of the aliases it replaces.',
		'`no_alias_functions` with `@exif` has no equivalent; PHP 8 has none of the aliases it replaces.',
	], noteMessages($translation));
});


test('options are translated, a rule switched off is turned off', function () {
	$translation = (new Translator)->translate([
		'cast_spaces' => ['space' => 'none'],
		'concat_space' => ['spacing' => 'one'],
		'yoda_style' => ['less_and_greater' => true],
		'elseif' => false,
		'multiline_whitespace_before_semicolons' => ['strategy' => 'new_line_for_chained_calls'],
	]);
	Assert::same([
		'spacing.cast' => 'compact',
		'spacing.concatenation' => 'spaced',
		'expressions.comparison.yoda' => 'required',
		'controlFlow.elseif' => 'keep',
		'multiline.semicolon' => 'nextLine',
	], $translation->decisions);
	Assert::same(
		['`yoda_style` decides `==`, `===`, `<` and `>` one by one, which DressCode decides together for the equality comparisons alone.'],
		noteMessages($translation),
	);
	Assert::same(
		['literals.arraySyntax.array' => 'long', 'literals.arraySyntax.list' => 'long', 'expressions.assignment.increment' => 'postfix'],
		(new Translator)->translate([
			'array_syntax' => ['syntax' => 'long'],
			'list_syntax' => ['syntax' => 'long'],
			'increment_style' => ['style' => 'post'],
		])->decisions,
	);
	// the visibility of the elements the fixer names alone, as Pint names methods and properties
	Assert::same(
		[
			'classes.visibility.property' => 'required',
			'classes.visibility.method' => 'required',
			'classes.visibility.interfaceMethod' => 'required',
			'classes.modifiers.order' => 'canonical',
		],
		(new Translator)->translate(['modifier_keywords' => ['elements' => ['method', 'property']]])->decisions,
	);
});


test('a decision that needs the types of the code is left out and said so, a keep of it is not', function () {
	$translation = (new Translator)->translate(['class_keyword' => true, 'array_syntax' => true]);
	Assert::same(['literals.arraySyntax.array' => 'short'], $translation->decisions);
	Assert::same(
		['`class_keyword`: `literals.classNameInString` needs the types of the code, so it is left out; set it together with `typeAnalysis: phpstan` where the project has PHPStan.'],
		noteMessages($translation),
	);
	Assert::noError(fn() => resolveTranslation($translation));
	Assert::same(['literals.classNameInString' => 'keep'], (new Translator)->translate(['class_keyword' => false])->decisions);
});


test('the kinds of ordered_class_elements are translated to the kinds of memberOrder', function () {
	$translation = (new Translator)->translate(
		['ordered_class_elements' => ['order' => ['use_trait', 'constant_public', 'method_public_static', 'construct', 'magic']]],
	);
	Assert::same(
		['classes.members.order' => ['traitUse', 'publicConstant', 'publicStaticMethod', 'constructor', 'magicMethod']],
		$translation->decisions,
	);
});


test('the kinds of ordered_class_elements without an equivalent are left out and named', function () {
	$translation = (new Translator)->translate(
		['ordered_class_elements' => ['order' => [
			'use_trait', 'case', 'method:__construct', 'public', 'method_public',
		]]],
	);
	Assert::same(
		['classes.members.order' => ['traitUse', 'enumCase', 'publicMethod']],
		$translation->decisions,
	);
	Assert::same(
		['`ordered_class_elements` with `method:__construct`, `public` has no equivalent in `classes.members.order`; those are left out.'],
		noteMessages($translation),
	);
});


test('foreign rules covering one rule are merged, not overwritten', function () {
	$translation = (new Translator)->translate([
		'SlevomatCodingStandard.Arrays.TrailingArrayComma' => true,
		'SlevomatCodingStandard.Functions.RequireTrailingCommaInCall' => true,
		'no_trailing_comma_in_singleline' => true,
		'SlevomatCodingStandard.TypeHints.ParameterTypeHint' => true,
		'SlevomatCodingStandard.TypeHints.ReturnTypeHint' => true,
	]);
	Assert::same(
		commaPlaces([
			'array' => 'required', 'argument' => 'required', 'list' => 'optional', 'import' => 'optional', 'parameter' => 'keep',
			'matchArm' => 'keep', 'closureUse' => 'keep',
		]),
		array_filter($translation->decisions, fn(string $path) => str_starts_with($path, 'multiline.trailingComma.'), ARRAY_FILTER_USE_KEY),
	);
	Assert::same(
		[
			'types.declaration.parameter' => 'required',
			'types.declaration.return' => 'required',
			'types.declaration.anonymousFunction' => 'required',
		],
		array_filter($translation->decisions, fn(string $path) => str_starts_with($path, 'types.'), ARRAY_FILTER_USE_KEY),
	);

	// a place one of them requires stays required whichever comes first
	$translation = (new Translator)->translate([
		'no_trailing_comma_in_singleline' => true,
		'SlevomatCodingStandard.Arrays.TrailingArrayComma' => true,
	]);
	Assert::same(
		commaPlaces([
			'argument' => 'optional', 'array' => 'required', 'list' => 'optional', 'import' => 'optional', 'parameter' => 'keep',
			'matchArm' => 'keep', 'closureUse' => 'keep',
		]),
		$translation->decisions,
	);
});


test('foreign rules deciding one thing come to the same translation in either order', function () {
	$translate = fn(array $rules) => [
		(new Translator)->translate($rules),
		(new Translator)->translate(array_reverse($rules, preserve_keys: true)),
	];

	// a fixer of the space before a comma leaves its alignment to the one of the space after it
	foreach ($translate(['no_whitespace_before_comma_in_array' => true, 'whitespace_after_comma_in_array' => true]) as $translation) {
		Assert::same(['spacing.comma' => 'spaced', 'spacing.alignment.comma' => 'optional'], $translation->decisions);
	}

	// an order set in full wins over the one place another rule only prefers, and two different orders contradict
	foreach ($translate([
		'ordered_class_elements' => ['order' => ['constant_public', 'use_trait']],
		'PSR12.Traits.UseDeclaration' => true,
	]) as $translation) {
		Assert::same(['publicConstant', 'traitUse'], $translation->decisions['classes.members.order']);
	}

	$translator = new Translator([
		'a_order' => fn(array $o, Translation $t) => $t->setOrder('acme.order', ['a', 'b']),
		'b_order' => fn(array $o, Translation $t) => $t->setOrder('acme.order', ['b', 'a']),
	]);
	foreach ([['a_order', 'b_order'], ['b_order', 'a_order']] as $order) {
		Assert::same([], $translator->translate(array_fill_keys($order, true))->decisions);
	}

	// what each rule separates adds up
	foreach ($translate([
		'SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition' => true,
		'SlevomatCodingStandard.Classes.DisallowMultiPropertyDefinition' => true,
	]) as $translation) {
		Assert::equal(
			['classes.members.grouping.constant' => 'separated', 'classes.members.grouping.property' => 'separated'],
			array_intersect_key(
				$translation->decisions,
				[
					'classes.members.grouping.constant' => 1,
					'classes.members.grouping.property' => 1,
					'classes.members.grouping.traitUse' => 1,
				],
			),
		);
	}

	// counts of blank lines widen to the range of both, a count a map gives included
	foreach ($translate(['class_attributes_separation' => true, 'Squiz.WhiteSpace.FunctionSpacing' => true]) as $translation) {
		Assert::same([1, 2], $translation->decisions['blankLines.aroundMethods']);
	}

	foreach ($translate([
		'blank_line_before_statement' => true,
		'SlevomatCodingStandard.ControlStructures.JumpStatementsSpacing' => true,
	]) as $translation) {
		Assert::same([1, null], $translation->decisions['blankLines.beforeStatement']['return']);
		Assert::same(1, $translation->decisions['blankLines.beforeStatement']['yield']);
	}

	// values that contradict each other leave the decision out, and a keep a table writes gives way
	foreach ($translate(['group_import' => true, 'single_import_per_statement' => true]) as $translation) {
		Assert::false(isset($translation->decisions['imports.grouping.class']));
		Assert::contains(
			'`group_import`, `single_import_per_statement`: the values given to `imports.grouping.class` contradict each other; DressCode leaves it out, for the configuration to set by hand.',
			noteMessages($translation),
		);
	}

	$translator = new Translator([
		'a_keep' => ['acme.foo' => 'keep'],
		'a_set' => ['acme.foo' => 'x'],
		'a_other' => ['acme.foo' => 'y'],
	]);
	Assert::same(['acme.foo' => 'x'], $translator->translate(['a_keep' => true, 'a_set' => true])->decisions);
	Assert::same(['acme.foo' => 'x'], $translator->translate(['a_set' => true, 'a_keep' => true])->decisions);
	foreach ([['a_set', 'a_keep', 'a_other'], ['a_other', 'a_set', 'a_keep'], ['a_keep', 'a_other', 'a_set']] as $order) {
		Assert::same([], $translator->translate(array_fill_keys($order, true))->decisions);
	}
});


test('an option with no value of DressCode to write is left out and said so, not written to be refused', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules);

	$translation = $translate(
		['SlevomatCodingStandard.ControlStructures.BlockControlStructureSpacing' => ['controlStructures' => ['if', 'case', 'default']]],
	);
	Assert::same(['blankLines.beforeStatement' => ['if' => 1], 'blankLines.afterStatement' => ['if' => 1]], $translation->decisions);
	Assert::same(
		['`SlevomatCodingStandard.ControlStructures.BlockControlStructureSpacing` with `case`, `default` has no equivalent; DressCode counts the blank lines before a `case` in `blankLines.betweenCases`.'],
		noteMessages($translation),
	);
	Assert::noError(fn() => resolveTranslation($translation));

	$translation = $translate(
		['SlevomatCodingStandard.ControlStructures.BlockControlStructureSpacing' => ['controlStructures' => ['case', 'default']]],
	);
	Assert::same([], $translation->decisions);
	Assert::count(1, noteMessages($translation));

	foreach ([
		'SlevomatCodingStandard.Classes.RequireMultiLineMethodSignature',
		'SlevomatCodingStandard.ControlStructures.RequireMultiLineCondition',
	] as $sniff) {
		$translation = $translate([$sniff => ['minLineLength' => 0]]);
		Assert::null($translation->lineLength);
		Assert::match("`$sniff` with `minLineLength=0` has no equivalent; %a%", noteMessages($translation)[0] ?? '');
		Assert::noError(fn() => resolveTranslation($translation));
	}

	$translation = $translate(['no_alias_functions' => ['sets' => ['@snmp', '@IMAP']]]);
	Assert::same(['hygiene.aliasFunctions' => ['imap']], $translation->decisions);
	Assert::same(
		['`no_alias_functions` with `@snmp` has no equivalent; DressCode leaves the aliases of the SNMP functions alone.'],
		noteMessages($translation),
	);
	Assert::noError(fn() => resolveTranslation($translation));

	$translation = $translate(['numeric_literal_separator' => ['strategy' => 'no_separator']]);
	Assert::same(
		['literals.digitSeparator.integer' => 'forbidden', 'literals.digitSeparator.fraction' => 'forbidden'],
		$translation->decisions,
	);
	Assert::same([], noteMessages($translation));

	// an alias of PHP is written as its function, any other replacement is advice, and a ruleset writes no value as the
	// text `null`; the default of the sniff without `delete`, which PHP has no function of
	$translation = $translate(['Generic.PHP.ForbiddenFunctions' => ['forbiddenFunctions' => [
		'delete' => 'null',
		'sizeof' => 'count',
		'mysql_query' => 'mysqli_query',
		'mktime' => 'time',
	]]]);
	Assert::same(
		[
			'upgrading.api.replacedFunctions' => ['sizeof' => 'count'],
			'upgrading.api.forbiddenFunctions' => [
				'delete',
				'mysql_query' => 'use `mysqli_query()` instead',
				'mktime' => 'use `time()` instead',
			],
		],
		$translation->decisions,
	);
	Assert::same(
		['upgrading.api.replacedFunctions' => ['sizeof' => 'count']],
		$translate(['Generic.PHP.ForbiddenFunctions' => true])->decisions,
	);

	// the debugging functions are the rule of debugging output, and the names standing alone of two sniffs join the
	// entries of a third one
	$translation = $translate([
		'Generic.PHP.ForbiddenFunctions' => ['forbiddenFunctions' => ['print_r' => 'null', 'acme_dump' => 'null']],
		'Squiz.PHP.DiscouragedFunctions' => true,
		'Generic.PHP.SAPIUsage' => true,
	]);
	Assert::same(
		[
			'upgrading.api.forbiddenFunctions' => ['print_r', 'acme_dump', 'error_log', 'php_sapi_name' => 'use `PHP_SAPI` instead'],
			'mistakes.debugOutput' => 'forbidden',
		],
		$translation->decisions,
	);
	Assert::same([], noteMessages($translation));

	// a name standing alone gives way to an entry of the name, in either order and in any letter case
	$forbidden = ['forbiddenFunctions' => ['Error_Log' => 'syslog']];
	foreach ([
		['Generic.PHP.ForbiddenFunctions' => $forbidden, 'Squiz.PHP.DiscouragedFunctions' => true],
		['Squiz.PHP.DiscouragedFunctions' => true, 'Generic.PHP.ForbiddenFunctions' => $forbidden],
	] as $rules) {
		$translation = $translate($rules);
		Assert::same(['error_log' => 'use `syslog()` instead'], $translation->decisions['upgrading.api.forbiddenFunctions']);
		Assert::noError(fn() => resolveTranslation($translation));
	}
});


test('a translation of the trailing comma leaves the places it does not name as they are', function () {
	$places = ['array', 'argument', 'parameter', 'matchArm', 'closureUse', 'import', 'list'];
	$translation = (new Translator)->translate(['SlevomatCodingStandard.Functions.RequireTrailingCommaInDeclaration' => true]);
	Assert::same(commaPlaces(['parameter' => 'required'] + array_fill_keys($places, 'keep')), $translation->decisions);

	$rules = [
		'no_trailing_comma_in_singleline' => true,
		'trailing_comma_in_multiline' => ['elements' => ['arguments']],
		'SlevomatCodingStandard.Arrays.TrailingArrayComma' => true,
	];
	$expected = ['array' => 'required', 'argument' => 'required', 'list' => 'optional', 'import' => 'optional'] + array_fill_keys(
		$places, 'keep',
	);
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::equal(commaPlaces($expected), (new Translator)->translate($order)->decisions);
	}
});


test('a translation of empty parentheses leaves the places it does not name as they are', function () {
	$translation = (new Translator)->translate(['attribute_empty_parentheses' => true]);
	Assert::equal(['classes.emptyParentheses.attribute' => 'forbidden'], $translation->decisions);

	$rules = ['new_with_parentheses' => ['anonymous_class' => false], 'attribute_empty_parentheses' => ['use_parentheses' => true]];
	$expected = [
		'classes.emptyParentheses.instantiation' => 'required',
		'classes.emptyParentheses.anonymousClass' => 'forbidden',
		'classes.emptyParentheses.attribute' => 'required',
	];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::equal($expected, (new Translator)->translate($order)->decisions);
	}

	// the sniff removes the parentheses of a named class and passes an anonymous one by
	$translation = (new Translator)->translate(['SlevomatCodingStandard.ControlStructures.NewWithoutParentheses' => true]);
	Assert::equal(['classes.emptyParentheses.instantiation' => 'forbidden'], $translation->decisions);
});


test('a sniff of the class declaration puts each interface of a multiline list on its own line', function () {
	foreach (['PSR2.Classes.ClassDeclaration', 'PSR12.Classes.AnonClassDeclaration'] as $sniff) {
		$translation = (new Translator)->translate([$sniff => true]);
		Assert::same('perLine', $translation->decisions['multiline.items.implements']);
		Assert::same('apart', $translation->decisions['multiline.edges.implements']);
		Assert::same([], noteMessages($translation));
	}
});


test('a fixer of the case of one kind of native names leaves the other kinds as they are', function () {
	Assert::equal(
		['casing.type' => 'lowercase'],
		(new Translator)->translate(['native_type_declaration_casing' => true])->decisions,
	);

	$rules = ['native_function_casing' => true, 'class_reference_name_casing' => true];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::equal(
			['casing.class' => 'declared', 'casing.function' => 'declared'],
			(new Translator)->translate($order)->decisions,
		);
	}
});


test('a fixer of the imports leaves the names of the global namespace to a fixer of those', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules)->decisions;
	Assert::same(['imports.leadingBackslash' => 'forbidden'], $translate(['no_leading_import_slash' => true]));

	$rules = ['no_leading_import_slash' => true, 'PhpCsFixerCustomFixers/no_leading_slash_in_global_namespace' => true];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::equal(
			['imports.leadingBackslash' => 'forbidden', 'qualification.leadingBackslash' => 'forbidden'],
			$translate($order),
		);
	}
});


test('a fixer of the case of constants leaves the keywords alone', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules)->decisions;
	Assert::equal(['casing.trueFalseNull' => 'uppercase'], $translate(['constant_case' => ['case' => 'upper']]));
	Assert::equal(
		['casing.keyword' => 'lowercase', 'casing.magicConstant' => 'uppercase'],
		$translate(['magic_constant_casing' => true, 'lowercase_keywords' => true]),
	);
});


test('the order of the types of a doc comment translates to the options typeNotation has too', function () {
	Assert::equal(
		['phpdoc.types.unionOrder' => 'keep', 'phpdoc.types.nullPosition' => 'last'],
		(new Translator)->translate(['phpdoc_types_order' => ['null_adjustment' => 'always_last', 'sort_algorithm' => 'none']])->decisions,
	);
	Assert::equal(
		['types.unionOrder' => 'alphabetical', 'types.nullPosition' => 'keep'],
		(new Translator)->translate(['ordered_types' => ['null_adjustment' => 'none']])->decisions,
	);
});


test('a fixer of the names of doc types leaves the notation of an array alone, unless another one sets it', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules)->decisions['phpdoc.types.array'] ?? null;
	Assert::null($translate(['phpdoc_scalar' => true]));

	$rules = ['phpdoc_types' => true, 'phpdoc_array_type' => true];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same('generic', $translate($order));
	}
});


test('the groups of annotations are the names set apart from the others, a pattern left out with a warning', function () {
	$translation = (new Translator)->translate(['phpdoc_separation' => [
		'groups' => [['param', 'return'], ['throws'], ['ORM*', 'Id']],
		'skip_unlisted_annotations' => true,
	]]);
	Assert::same([
		'blankLines.afterPhpdocDescription' => 1,
		'blankLines.betweenAnnotationGroups' => 1,
		'blankLines.annotationGroups' => [['@param', '@return']],
	], $translation->decisions);
	Assert::contains('skip_unlisted_annotations=true', $translation->formatNotes());
	Assert::contains('`*` in `groups`', $translation->formatNotes());

	$translation = (new Translator)->translate(['phpdoc_separation' => true]);
	Assert::contains(['@deprecated', '@link', '@see', '@since'], $translation->decisions['blankLines.annotationGroups']);
});


test('a fixer keeping group uses gives way to one making them', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules)->decisions['imports.grouping.class'] ?? null;
	Assert::same(['separated', 'grouped'], $translate(['single_import_per_statement' => ['group_to_single_imports' => false]]));
	Assert::same('separated', $translate(['single_import_per_statement' => true]));

	// the sniffs expand a group use, or forbid the comma between its names
	Assert::same('separated', $translate(['PSR2.Namespaces.UseDeclaration' => true]));
	Assert::same('separated', $translate(['SlevomatCodingStandard.Namespaces.MultipleUsesPerLine' => true]));
	Assert::same(['separated', 'combined'], $translate(['SlevomatCodingStandard.Namespaces.DisallowGroupUse' => true]));

	// a sniff setting one form narrows what another one allows, in either order
	$rules = [
		'SlevomatCodingStandard.Namespaces.DisallowGroupUse' => true,
		'SlevomatCodingStandard.Namespaces.MultipleUsesPerLine' => true,
	];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same('separated', $translate($order));
	}

	$rules = ['SlevomatCodingStandard.Namespaces.DisallowGroupUse' => true, 'PSR2.Namespaces.UseDeclaration' => true];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same('separated', $translate($order));
	}

	// a value outside what the other one allows still contradicts it
	$rules = ['SlevomatCodingStandard.Namespaces.DisallowGroupUse' => true, 'group_import' => true];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		$translation = (new Translator)->translate($order);
		Assert::false(isset($translation->decisions['imports.grouping.class']));
		Assert::contains(
			'`SlevomatCodingStandard.Namespaces.DisallowGroupUse`, `group_import`: the values given to `imports.grouping.class` contradict each other; DressCode leaves it out, for the configuration to set by hand.',
			noteMessages($translation),
		);
	}

	$rules = ['group_import' => true, 'single_import_per_statement' => ['group_to_single_imports' => false]];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same('grouped', (new Translator)->translate($order)->decisions['imports.grouping.class']);
	}
});


test('a place the translation does not name keeps what the preset of the translation gives it', function () {
	$preset = [
		'array' => 'required', 'argument' => 'required', 'parameter' => 'required', 'matchArm' => 'required', 'closureUse' => 'required',
		'import' => 'optional', 'list' => 'optional',
	];
	$translate = fn(array $rules) => array_diff_key(
		(new Translator)->translate($rules)->decisions,
		['classes.instantiationWrapping' => true],
	);

	// the set still asks for the comma of a multi-line list, the rule of one line adds nothing to that
	Assert::equal(commaPlaces($preset), $translate(['@PER-CS' => true, 'no_trailing_comma_in_singleline' => true]));

	// the fixer named replaces what the set says of a multi-line list, and the set still removes the comma on one line
	Assert::equal(
		commaPlaces(['array' => 'required'] + array_fill_keys(array_keys($preset), 'optional')),
		$translate(['@PER-CS' => true, 'trailing_comma_in_multiline' => ['elements' => ['arrays']]]),
	);

	// a standard that does not run the rule leaves the places alone
	Assert::equal(
		commaPlaces(['argument' => 'required'] + array_fill_keys(array_keys($preset), 'keep')),
		$translate(['PSR12' => true, 'SlevomatCodingStandard.Functions.RequireTrailingCommaInCall' => true]),
	);
});


test('options of a rule that takes none are reported, not dropped in silence', function () {
	$translation = (new Translator)->translate(['no_spaces_around_offset' => ['positions' => ['inside']]]);
	Assert::same(['spacing.padding.offset' => 'forbidden'], $translation->decisions);
	Assert::same(
		['`no_spaces_around_offset`: its options were not translated; set them by hand, `dresscode explain spacing.padding.offset` describes them.'],
		noteMessages($translation),
	);
});


test('a rule of blank lines translates to the places it counts, with the counts its options give', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules);
	Assert::same(
		['blankLines.afterNamespace' => 1, 'blankLines.beforeDeclaration' => 1],
		$translate(['PSR2.Namespaces.NamespaceDeclaration' => true])->decisions,
	);
	Assert::same(
		['blankLines.afterImports' => 1, 'blankLines.beforeDeclaration' => 1],
		$translate(['single_line_after_imports' => true])->decisions,
	);
	Assert::same(
		['blankLines.aroundMethods' => [1, 2], 'blankLines.aroundInterfaceMethods' => [1, 2]],
		$translate(['SlevomatCodingStandard.Classes.MethodSpacing' => ['maxLinesCount' => 2]])->decisions,
	);
	Assert::same(
		[
			'blankLines.betweenMembers.constant' => [0, 1],
			'blankLines.betweenMemberKinds' => [0, 1],
			'blankLines.beforeDocumentedMember' => 2,
		],
		$translate(
			['SlevomatCodingStandard.Classes.ConstantSpacing' => [
				'minLinesCountBeforeWithComment' => 2,
				'maxLinesCountBeforeWithComment' => 2,
			]],
		)->decisions,
	);

	$translation = $translate(
		['class_attributes_separation' => ['elements' => ['method' => 'one', 'property' => 'only_if_meta', 'trait_import' => 'none']]],
	);
	Assert::same([
		'blankLines.aroundMethods' => 1,
		'blankLines.aroundInterfaceMethods' => 1,
		'blankLines.betweenTraitUses' => 0,
		'blankLines.betweenMembers.property' => 0, 'blankLines.betweenMemberKinds' => 0,
		'blankLines.beforeDocumentedMember' => 1,
	], $translation->decisions);
	Assert::same([], noteMessages($translation));

	$translation = $translate(['no_extra_blank_lines' => ['tokens' => ['curly_brace_block', 'return', 'use_trait', 'extra']]]);
	Assert::same([
		'blankLines.bodyStart.function' => 0,
		'blankLines.bodyStart.closure' => 0,
		'blankLines.bodyStart.propertyHook' => 0,
		'blankLines.bodyStart.controlStructure' => 0,
		'blankLines.bodyEnd.function' => 0,
		'blankLines.bodyEnd.closure' => 0,
		'blankLines.bodyEnd.propertyHook' => 0,
		'blankLines.bodyEnd.controlStructure' => 0,
		'blankLines.betweenTraitUses' => 0,
	], $translation->decisions);
	Assert::same([
		'`no_extra_blank_lines` with `return` removes the blank lines after the jump, which stand only before the closing brace or the next `case`, what follows a jump in its block being unreachable; set `blankLines.bodyEnd.controlStructure` and `blankLines.bodyEnd.switchCase` for those.',
		'`no_extra_blank_lines` with `extra` has no equivalent; DressCode counts the blank lines place by place in `blankLines`, with no limit of their own for these.',
	], noteMessages($translation));

	$translation = $translate(['no_extra_blank_lines' => ['tokens' => ['attribute']]]);
	Assert::same(['blankLines.afterAttributes' => 0], $translation->decisions);
	Assert::same([], noteMessages($translation));

	// a sniff of control structures asks for a blank line after one at least, and checks only their own braces and parentheses
	$translation = $translate(['Squiz.WhiteSpace.ControlStructureSpacing' => true]);
	Assert::same([1, null], $translation->decisions['blankLines.afterStatement']['if']);
	Assert::same([0, 'forbidden'], [
		$translation->decisions['blankLines.bodyStart.controlStructure'],
		$translation->decisions['spacing.padding.controlStructure'],
	]);
	Assert::same([], noteMessages($translation));

	// the defaults of the fixer keep enum cases together, which is not worth a warning, a separation chosen is
	$translation = $translate(['class_attributes_separation' => true]);
	$members = [
		'blankLines.betweenMembers.enumCase' => 0, 'blankLines.betweenMembers.constant' => 1, 'blankLines.betweenMembers.property' => 1,
		'blankLines.betweenMemberKinds' => [0, 1], 'blankLines.beforeDocumentedMember' => [0, 1],
	];
	Assert::same($members, array_intersect_key($translation->decisions, $members));
	Assert::same([], noteMessages($translation));
	$translation = $translate(['class_attributes_separation' => ['elements' => ['const' => 'none', 'property' => 'one']]]);
	Assert::same([
		'blankLines.betweenMembers.constant' => 0, 'blankLines.betweenMembers.property' => 1,
		'blankLines.betweenMemberKinds' => [0, 1], 'blankLines.beforeDocumentedMember' => [0, 1],
	], $translation->decisions);
	Assert::match(
		'`class_attributes_separation` separates constants, properties and enum cases differently, %a%',
		noteMessages($translation)[0] ?? '',
	);

	// two sniffs counting the members differently keep a count each, and widen the one they share to the range of both,
	// in either order
	$rules = [
		'SlevomatCodingStandard.Classes.ConstantSpacing' => true,
		'SlevomatCodingStandard.Classes.PropertySpacing' => [
			'minLinesCountBeforeWithoutComment' => 1,
			'maxLinesCountBeforeWithoutComment' => 2,
		],
	];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		$translation = $translate($order);
		$decisions = $translation->decisions;
		ksort($decisions);
		Assert::same([
			'blankLines.beforeDocumentedMember' => 1, 'blankLines.betweenMemberKinds' => [0, 2],
			'blankLines.betweenMembers.constant' => [0, 1], 'blankLines.betweenMembers.property' => [1, 2],
		], $decisions);
		Assert::same(
			['`SlevomatCodingStandard.Classes.ConstantSpacing`, `SlevomatCodingStandard.Classes.PropertySpacing`: the blank lines of `blankLines.betweenMemberKinds` are counted differently; DressCode has one count there and takes the range of them all.'],
			noteMessages($translation),
		);
	}

	$translation = $translate([
		'SlevomatCodingStandard.Classes.ConstantSpacing' => true,
		'SlevomatCodingStandard.Classes.PropertySpacing' => true,
	]);
	Assert::same([
		'blankLines.betweenMembers.constant' => [0, 1], 'blankLines.betweenMemberKinds' => [0, 1],
		'blankLines.beforeDocumentedMember' => 1, 'blankLines.betweenMembers.property' => [0, 1],
	], $translation->decisions);
	Assert::same([], noteMessages($translation));

	// imports of different kinds keep the blank line another fixer asks for, in either order
	$rules = ['no_extra_blank_lines' => ['tokens' => ['use']], 'blank_line_between_import_groups' => true];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same(1, $translate($order)->decisions['blankLines.betweenImportKinds']);
	}
});


test('a fixer of a declaration translates the parentheses, the comma and the brace of a function', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules);
	$translation = $translate(['function_declaration' => true]);
	Assert::same('forbidden', $translation->decisions['spacing.padding.argument']);
	Assert::same('optional', $translation->decisions['multiline.trailingComma.parameter']);
	Assert::same('spaced', $translation->decisions['spacing.anonymousFunction']);
	Assert::same([], noteMessages($translation));

	// a closure without the space keeps the space after every other keyword
	$translation = $translate(['function_declaration' => ['closure_function_spacing' => 'none']]);
	Assert::same('compact', $translation->decisions['spacing.anonymousFunction']);
	Assert::same('required', $translation->decisions['spacing.keyword']);
	Assert::same([], noteMessages($translation));

	// a comma another fixer requires stays, in either order
	$rules = ['function_declaration' => true, 'trailing_comma_in_multiline' => ['elements' => ['parameters']]];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same('required', $translate($order)->decisions['multiline.trailingComma.parameter']);
	}

	$translation = $translate(['function_declaration' => ['trailing_comma_single_line' => true]]);
	Assert::false(isset($translation->decisions['multiline.trailingComma.parameter']));
	Assert::same(
		['`function_declaration` with `trailing_comma_single_line=true` has no equivalent; DressCode removes the trailing comma of parameters on one line.'],
		noteMessages($translation),
	);

	$translation = $translate(['braces_position' => true]);
	Assert::same(
		['nextLine', 'sameLine'],
		[$translation->decisions['braces.position.function'], $translation->decisions['braces.position.multilineSignature']],
	);
	$translation = $translate(['braces_position' => ['functions_opening_brace' => 'same_line']]);
	Assert::same(
		['sameLine', 'sameLine'],
		[$translation->decisions['braces.position.function'], $translation->decisions['braces.position.multilineSignature']],
	);
	// the older name of the fixer
	$translation = $translate(
		['curly_braces_position' => ['functions_opening_brace' => 'same_line', 'classes_opening_brace' => 'same_line']],
	);
	Assert::same(
		['sameLine', 'sameLine'],
		[$translation->decisions['braces.position.function'], $translation->decisions['braces.position.class']],
	);

	// the destructuring of the fixer alone has no place of its own
	$translation = $translate(['trailing_comma_in_multiline' => ['elements' => ['array_destructuring']]]);
	Assert::same([], $translation->decisions);
	Assert::match(
		'`trailing_comma_in_multiline` with `array_destructuring` and without `arrays` has no equivalent; %a%',
		noteMessages($translation)[0] ?? '',
	);

	Assert::match(
		'`Squiz.ControlStructures.ForEachLoopDeclaration` also puts a single space around the `=>` of a `foreach`, %a%',
		noteMessages($translate(['Squiz.ControlStructures.ForEachLoopDeclaration' => true]))[0] ?? '',
	);
});


test('the fixers of the indentation and the line ending write those of the configuration object', function () {
	$translation = (new Translator)->translate(['indentation_type' => true, 'statement_indentation' => true, 'line_ending' => true]);
	Assert::same(['indentation.unit' => '4 spaces', 'file.lineEnding' => 'LF'], $translation->decisions);
	Assert::same([], noteMessages($translation));

	$translation = (new Translator)->translate(['indentation_type' => true, 'line_ending' => true], "\t", "\r\n");
	Assert::same(['indentation.unit' => 'tab', 'file.lineEnding' => 'CRLF'], $translation->decisions);

	$translation = (new Translator)->translate(['indentation_type' => true], '   ');
	Assert::same([], $translation->decisions);
	Assert::same(
		["The fixers of the indentation indent by the `indent` '   ' of the configuration, which has no equivalent; DressCode indents by a tab, four spaces or two."],
		noteMessages($translation),
	);

	$dir = createTempDir('translator');
	file_put_contents(
		"$dir/fixer.php",
		"<?php\nreturn new class {\n\tpublic function getRules(): array { return ['indentation_type' => true]; }\n\tpublic function getIndent(): string { return \"\\t\"; }\n\tpublic function getLineEnding(): string { return \"\\r\\n\"; }\n};\n",
	);
	Assert::equal(
		new ForeignRules(['indentation_type' => true], indent: "\t", lineEnding: "\r\n"),
		PhpCsFixer::readConfig("$dir/fixer.php"),
	);
	file_put_contents("$dir/fixer.php", "<?php\nreturn ['indentation_type' => true];\n");
	Assert::equal(new ForeignRules(['indentation_type' => true]), PhpCsFixer::readConfig("$dir/fixer.php"));
});


test('a sniff of the indentation translates to the unit it names, in either order', function () {
	$translate = fn(array $rules) => (new Translator)->translate($rules)->decisions;
	Assert::same(['indentation.unit' => 'tab'], $translate(['Generic.WhiteSpace.DisallowSpaceIndent' => true]));
	Assert::same(['indentation.unit' => '4 spaces'], $translate(['Generic.WhiteSpace.DisallowTabIndent' => true]));
	$rules = ['Generic.WhiteSpace.DisallowTabIndent' => true, 'Generic.WhiteSpace.ScopeIndent' => ['indent' => 2]];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		Assert::same(['indentation.unit' => '2 spaces'], $translate($order));
	}

	// a ruleset that trades the sniff of PSR12 against tabs keeps the scope indent with its defaults, which say no unit
	$rules = [
		'PSR12' => true,
		'Generic.WhiteSpace.DisallowTabIndent' => false,
		'Generic.WhiteSpace.ScopeIndent' => ['ignoreIndentationTokens' => ['T_OPEN_TAG']],
		'Generic.WhiteSpace.DisallowSpaceIndent' => true,
	];
	Assert::same('tab', $translate($rules)['indentation.unit'] ?? null);
	Assert::same('tab', $translate(['Generic.WhiteSpace.ScopeIndent' => ['tabIndent' => true]])['indentation.unit'] ?? null);
});


test('a line limit given alone is the widest line, the absolute limit given beside it wins', function () {
	$lineLength = fn(array $properties) => (new Translator)->translate(['Generic.Files.LineLength' => $properties])->lineLength;
	Assert::same(100, $lineLength([]));
	Assert::same(200, $lineLength(['lineLimit' => 200]));
	Assert::same(150, $lineLength(['lineLimit' => 120, 'absoluteLineLimit' => 150]));
	Assert::same(120, $lineLength(['lineLimit' => 120, 'absoluteLineLimit' => 0]));
});


test('a name of another tool stands for the decisions it sets', function () {
	$translator = new Translator;
	Assert::same(['spacing.cast'], $translator->findPaths('cast_spaces'));
	Assert::same(['literals.arraySyntax.array'], $translator->findPaths('array_syntax'));
	Assert::same([], $translator->findPaths('no_such_fixer'));
	// and for those it sets under other options than its defaults
	Assert::same(
		['upgrading.api.replacedFunctions', 'upgrading.api.forbiddenFunctions'],
		$translator->findPaths('Generic.PHP.ForbiddenFunctions'),
	);
	Assert::contains('Squiz.Scope.MethodScope', $translator->findForeignNames($translator->findPaths('Squiz.Scope.MethodScope')));
	Assert::contains('cast_spaces', $translator->findForeignNames(['spacing.cast']));
	Assert::same([], $translator->findForeignNames(['no.such.decision']));
});


test('a translator over tables of its own', function () {
	$translator = new Translator(
		[
			'foo_bar' => ['acme.foo' => 'x'],
			'Acme.Bar' => fn(array $options, Translation $t) => $t
				->set('acme.bar', $options['x'] ?? 1)
				->set('acme.foo', 'x'),
		],
		['@Acme' => 'acme/preset'],
	);
	$translation = $translator->translate(['@Acme' => true, 'Acme.Bar' => ['x' => 2], 'cast_spaces' => true]);
	Assert::same(['acme/preset'], $translation->presets);
	Assert::same(['acme.bar' => 2, 'acme.foo' => 'x'], $translation->decisions);
	Assert::same(['No DressCode rule covers `cast_spaces`.'], noteMessages($translation));
	Assert::same(['acme.bar', 'acme.foo'], $translator->findPaths('Acme.Bar'));
	Assert::same(['foo_bar', 'Acme.Bar'], $translator->findForeignNames(['acme.foo']));
});


test('a rule switched off makes what only it stands for keep, and leaves what another rule of the tool stands for too', function () {
	$translator = new Translator(
		[
			'a_one' => ['controlFlow.elseif' => 'oneWord'],
			'a_two' => ['controlFlow.elseif' => 'oneWord'],
			'b_only' => ['file.closingTagAtEnd' => 'forbidden'],
			'Acme.Cat.A' => ['controlFlow.elseif' => 'oneWord'],
		],
		['@Acme' => 'dresscode/psr12'], // a preset that exists, which the file is written over
	);
	$translation = $translator->translate(['@Acme' => true, 'a_one' => false, 'b_only' => false]);
	Assert::same(['file.closingTagAtEnd' => 'keep'], $translation->decisions);
	Assert::same(
		['`a_one` is turned off, but `controlFlow.elseif` also stands for `a_two`, so it stays; set it to `keep` if none of them applies.'],
		noteMessages($translation),
	);
	Assert::contains('closingTagAtEnd', $translation->toDraft()->toPhp());
	Assert::notContains("'elseif'", $translation->toDraft()->toPhp());

	// a sniff shares nothing with a fixer, and what some foreign rule sets stays set in either order
	Assert::same(['controlFlow.elseif' => 'keep'], $translator->translate(['Acme.Cat.A' => false])->decisions);
	Assert::same(['controlFlow.elseif' => 'oneWord'], $translator->translate(['a_one' => true, 'Acme.Cat.A' => false])->decisions);
	Assert::same(['controlFlow.elseif' => 'oneWord'], $translator->translate(['Acme.Cat.A' => false, 'a_one' => true])->decisions);

	// an exclusion of one message of a sniff cannot narrow what the sniff stands for
	$translation = $translator->translate(['Acme.Cat.A.Message' => false]);
	Assert::same([], $translation->decisions);
	Assert::same(
		['`Acme.Cat.A.Message` is excluded, but `controlFlow.elseif` cannot leave out that check alone, so it stays as the rest of the configuration sets it.'],
		noteMessages($translation),
	);
});


test('a rule switched off under a set stays off in the configuration the translation writes', function () {
	$resolved = resolveTranslation((new Translator)->translate(['@PSR12' => true, 'no_closing_tag' => false]));
	Assert::true($resolved->decisions['file.closingTagAtEnd']->value->isKept());
	Assert::false(resolveTranslation((new Translator)->translate(['@PSR12' => true]))->decisions['file.closingTagAtEnd']->value->isKept());

	// declare_equal_normalize shares its decision with declare_parentheses, so it is said, not done
	$translation = (new Translator)->translate(['@PSR12' => true, 'declare_equal_normalize' => false]);
	Assert::same([], $translation->decisions);
	Assert::match(
		'`declare_equal_normalize` is turned off, but `spacing.declare` also stands for `declare_parentheses%a%',
		noteMessages($translation)[0] ?? '',
	);
});


test('a ruleset switches off a sniff it excludes inside a rule, and says it leaves out the paths a set excludes', function () {
	$dir = createTempDir('translator');
	file_put_contents("$dir/phpcs.xml", <<<'XX'
		<?xml version="1.0"?>
		<ruleset name="test">
			<exclude-pattern>tests/*</exclude-pattern>
			<rule ref="PSR12">
				<exclude name="PSR2.Classes.ClassDeclaration"/>
				<exclude-pattern>legacy/*</exclude-pattern>
			</rule>
		</ruleset>
		XX);
	$foreign = PhpCodeSniffer::readConfig("$dir/phpcs.xml");
	Assert::same(['PSR12' => true, 'PSR2.Classes.ClassDeclaration' => false], $foreign->rules);
	Assert::same(['The paths excluded from `PSR12` are not carried over; turn its rules off there with an override.'], $foreign->warnings);

	file_put_contents("$dir/phpcs.xml", '<ruleset><rule ref="Squiz.Scope.MethodScope"><severity>0</severity></rule></ruleset>');
	Assert::equal(new ForeignRules(['Squiz.Scope.MethodScope' => false]), PhpCodeSniffer::readConfig("$dir/phpcs.xml"));
});


test('a ruleset that is missing or broken is said so', function () {
	$dir = createTempDir('translator');
	Assert::exception(
		fn() => PhpCodeSniffer::readConfig("$dir/phpcs.xml"),
		ConfigurationException::class,
		'File `%a%phpcs.xml` does not exist.',
	);

	file_put_contents("$dir/phpcs.xml", "<ruleset>\n<rule ref=\"PSR12\">\n</ruleset>");
	Assert::exception(
		fn() => PhpCodeSniffer::readConfig("$dir/phpcs.xml"),
		ConfigurationException::class,
		'File `%a%phpcs.xml` is not a PHP_CodeSniffer ruleset: Opening and ending tag mismatch: rule line 2 and ruleset on line 3.',
	);

	// well formed XML of another root would migrate as no rules at all
	file_put_contents("$dir/phpcs.xml", '<not-a-ruleset><arg name="extensions" value="inc"/></not-a-ruleset>');
	Assert::exception(
		fn() => PhpCodeSniffer::readConfig("$dir/phpcs.xml"),
		ConfigurationException::class,
		'File `%a%phpcs.xml` is not a PHP_CodeSniffer ruleset: its root is `<not-a-ruleset>`, not `<ruleset>`.',
	);
});


test('the sniffs of PSR12 listed one by one translate, all but four that no rule covers', function () {
	$sniffs = [
		'Generic.ControlStructures.InlineControlStructure', 'Generic.Files.ByteOrderMark', 'Generic.Files.LineEndings',
		'Generic.Files.LineLength', 'Generic.Formatting.DisallowMultipleStatements', 'Generic.Functions.FunctionCallArgumentSpacing',
		'Generic.NamingConventions.UpperCaseConstantName', 'Generic.PHP.DisallowAlternativePHPTags', 'Generic.PHP.DisallowShortOpenTag',
		'Generic.PHP.LowerCaseConstant', 'Generic.PHP.LowerCaseKeyword', 'Generic.PHP.LowerCaseType',
		'Generic.WhiteSpace.DisallowTabIndent', 'Generic.WhiteSpace.IncrementDecrementSpacing', 'Generic.WhiteSpace.ScopeIndent',
		'PEAR.Functions.ValidDefaultValue',
		'PSR1.Classes.ClassDeclaration', 'PSR1.Files.SideEffects', 'PSR1.Methods.CamelCapsMethodName',
		'PSR2.Classes.ClassDeclaration', 'PSR2.Classes.PropertyDeclaration', 'PSR2.ControlStructures.ElseIfDeclaration',
		'PSR2.ControlStructures.SwitchDeclaration', 'PSR2.Files.ClosingTag', 'PSR2.Files.EndFileNewline',
		'PSR2.Methods.FunctionCallSignature', 'PSR2.Methods.FunctionClosingBrace', 'PSR2.Methods.MethodDeclaration',
		'PSR12.Classes.AnonClassDeclaration', 'PSR12.Classes.ClassInstantiation', 'PSR12.Classes.ClosingBrace',
		'PSR12.Classes.OpeningBraceSpace', 'PSR12.ControlStructures.BooleanOperatorPlacement',
		'PSR12.ControlStructures.ControlStructureSpacing', 'PSR12.Files.DeclareStatement', 'PSR12.Files.FileHeader',
		'PSR12.Files.ImportStatement', 'PSR12.Files.OpenTag', 'PSR12.Functions.NullableTypeDeclaration',
		'PSR12.Functions.ReturnTypeDeclaration', 'PSR12.Keywords.ShortFormTypeKeywords', 'PSR12.Namespaces.CompoundNamespaceDepth',
		'PSR12.Operators.OperatorSpacing', 'PSR12.Properties.ConstantVisibility', 'PSR12.Traits.UseDeclaration',
		'Squiz.Classes.ValidClassName', 'Squiz.ControlStructures.ControlSignature', 'Squiz.ControlStructures.ForEachLoopDeclaration',
		'Squiz.ControlStructures.ForLoopDeclaration', 'Squiz.ControlStructures.LowercaseDeclaration', 'Squiz.Functions.FunctionDeclaration',
		'Squiz.Functions.FunctionDeclarationArgumentSpacing', 'Squiz.Functions.LowercaseFunctionKeywords',
		'Squiz.Functions.MultiLineFunctionDeclaration', 'Squiz.Scope.MethodScope', 'Squiz.WhiteSpace.CastSpacing',
		'Squiz.WhiteSpace.ControlStructureSpacing', 'Squiz.WhiteSpace.ScopeClosingBrace', 'Squiz.WhiteSpace.ScopeKeywordSpacing',
		'Squiz.WhiteSpace.SuperfluousWhitespace',
	];
	$translation = (new Translator)->translate(array_fill_keys($sniffs, true));
	$uncovered = [
		'Generic.PHP.DisallowAlternativePHPTags',
		'PSR1.Classes.ClassDeclaration',
		'PSR1.Files.SideEffects',
		'PSR12.Namespaces.CompoundNamespaceDepth',
	];
	Assert::same(
		$uncovered,
		array_values(array_filter($sniffs, fn($sniff) => in_array("No DressCode rule covers `$sniff`.", noteMessages($translation), true))),
	);

	// what this one checks DressCode does by decisions that say more, so it says why instead
	$explained = ['Squiz.WhiteSpace.ScopeClosingBrace'];
	$translator = new Translator;
	foreach ($sniffs as $sniff) {
		Assert::same(in_array($sniff, [...$uncovered, ...$explained], true), $translator->findPaths($sniff) === [], $sniff);
	}

	Assert::noError(fn() => resolveTranslation($translation));
	Assert::same('required', $translation->decisions['classes.emptyParentheses.instantiation']);
	Assert::false(isset($translation->decisions['classes.emptyParentheses.anonymousClass']));
	Assert::same(['traitUse'], $translation->decisions['classes.members.order']);
	Assert::same('separated', $translation->decisions['classes.members.grouping.traitUse']);
	Assert::same('spaced', $translation->decisions['spacing.concatenation']);
});


test('the properties of the sniffs of PSR12 translate, or say they have no equivalent', function () {
	Assert::same(
		['multiline.operatorPosition.condition' => 'lineStart'],
		(new Translator)->translate(['PSR12.ControlStructures.BooleanOperatorPlacement' => ['allowOnly' => 'first']])->decisions,
	);

	// without `allowOnly` either place is allowed, which a preset requiring one does not override
	$translation = (new Translator)->translate(['PSR12' => true, 'PSR12.ControlStructures.BooleanOperatorPlacement' => true]);
	Assert::same(['multiline.operatorPosition.condition' => 'keep'], $translation->decisions);
	Assert::true(resolveTranslation($translation)->decisions['multiline.operatorPosition.condition']->value->isKept());

	Assert::same(
		['multiline.operatorPosition.condition' => 'lineEnd'],
		(new Translator)->translate(['PSR12.ControlStructures.BooleanOperatorPlacement' => ['allowOnly' => 'last']])->decisions,
	);

	$translation = (new Translator)->translate([
		'PSR2.Methods.FunctionCallSignature' => ['allowMultipleArguments' => true, 'requiredSpacesAfterOpen' => 1],
		'Squiz.ControlStructures.ForLoopDeclaration' => ['requiredSpacesBeforeClose' => 1],
	]);
	Assert::same([
		'`PSR2.Methods.FunctionCallSignature` with spaces inside the parentheses has no equivalent; DressCode writes none.',
		'`Squiz.ControlStructures.ForLoopDeclaration` with spaces inside the parentheses has no equivalent; DressCode writes none.',
	], noteMessages($translation));
	Assert::same('fill', $translation->decisions['multiline.items.argument']);

	$translation = (new Translator)->translate(['method_argument_space' => ['on_multiline' => 'ignore']]);
	Assert::same([], noteMessages($translation));
	Assert::false(isset($translation->decisions['multiline.items.argument']));
});


test('a message of a sniff with a row of its own translates alone', function () {
	$translation = (new Translator)->translate(['PSR1.Methods.CamelCapsMethodName.NotCamelCaps' => true]);
	Assert::same(['naming.method' => 'camelCase'], $translation->decisions);
	Assert::same([], noteMessages($translation));
});


test('a message excluded from a sniff turns off its rule, which the sniff covers through that message', function () {
	$translation = (new Translator)->translate(['PSR12' => true, 'PSR2.ControlStructures.SwitchDeclaration.SpaceBeforeColonCASE' => false]);
	Assert::same(['spacing.switchCase' => 'keep'], $translation->decisions);
	Assert::same([], noteMessages($translation));

	// excluded while the configuration turns its sniff on by name, it takes what it stands for from that sniff
	$rules = [
		'PSR2.ControlStructures.SwitchDeclaration' => true,
		'PSR2.ControlStructures.SwitchDeclaration.SpaceBeforeColonCASE' => false,
	];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		$translation = (new Translator)->translate($order);
		Assert::same('keep', $translation->decisions['spacing.switchCase']);
		Assert::same('forbidden', $translation->decisions['upgrading.php.caseSemicolon']);
	}

	$rules = [
		'Squiz.NamingConventions.ValidVariableName' => true,
		'Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps' => false,
	];
	foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $order) {
		$translation = (new Translator)->translate($order);
		Assert::same('keep', $translation->decisions['naming.property']);
		Assert::same('camelCase', $translation->decisions['naming.variable']);
	}

	// the sniff excluded whole turns off what only it and its messages cover, and says what another sniff covers too
	$translation = (new Translator)->translate(['PSR12' => true, 'PSR2.ControlStructures.SwitchDeclaration' => false]);
	Assert::same(
		[
			'upgrading.php.caseSemicolon' => 'keep',
			'spacing.switchCase' => 'keep',
			'controlFlow.switch.fallThroughComment' => 'keep',
			'indentation.switchCase' => 'keep',
		],
		$translation->decisions,
	);
	Assert::match(
		'`PSR2.ControlStructures.SwitchDeclaration` is turned off, but `casing.keyword`, %a% also stand for `Generic.PHP.LowerCaseKeyword`, `Generic.PHP.LowerCaseType`%a%',
		noteMessages($translation)[0] ?? '',
	);

	// a sniff turned off in the configuration stands for nothing there
	$translation = (new Translator)->translate([
		'PSR12' => true,
		'Generic.WhiteSpace.DisallowTabIndent' => false,
		'Generic.WhiteSpace.DisallowSpaceIndent' => false,
	]);
	Assert::same([
		'`Generic.WhiteSpace.DisallowTabIndent` is turned off, but `indentation.unit` also stands for `Generic.WhiteSpace.ScopeIndent`, so it stays; set it to `keep` if none of them applies.',
		'`Generic.WhiteSpace.DisallowSpaceIndent` is turned off, but `indentation.unit` also stands for `Generic.WhiteSpace.ScopeIndent`, so it stays; set it to `keep` if none of them applies.',
	], noteMessages($translation));

	// and without a standard only the sniffs the configuration names run
	$translation = (new Translator)->translate(['Generic.WhiteSpace.DisallowTabIndent' => false, 'Squiz.Scope.MethodScope' => true]);
	Assert::same(['indentation.unit' => 'keep'], array_intersect_key($translation->decisions, ['indentation.unit' => 1]));
	Assert::same([], noteMessages($translation));
});


test('a .php-cs-fixer.php that cannot be run is an error of the configuration, not the end of the run', function () {
	$dir = createTempDir('translator');

	// a class it misses is most likely PHP CS Fixer, which only the dresscode of the project sees
	file_put_contents("$dir/.php-cs-fixer.php", "<?php\nreturn (new Acme\\Missing\\Config)->setRules(['@PSR12' => true]);\n");
	Assert::exception(
		fn() => PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"),
		ConfigurationException::class,
		'File `%a%.php-cs-fixer.php` needs the classes of PHP CS Fixer, which DressCode finds neither in `vendor/` nor in `tools/`: Class "Acme\\Missing\\Config" not found.',
	);

	// any other error of the file is said as it is
	file_put_contents("$dir/.php-cs-fixer.php", "<?php\nreturn [\n");
	Assert::exception(
		fn() => PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"),
		ConfigurationException::class,
		"File `%a%.php-cs-fixer.php` cannot be read: Unclosed '[' on line 2.",
	);

	// what it writes or does to its process stays in its own one
	file_put_contents("$dir/.php-cs-fixer.php", "<?php\necho 'noise';\nchdir('/');\nreturn ['indentation_type' => true];\n");
	$cwd = getcwd();
	Assert::equal(new ForeignRules(['indentation_type' => true]), PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"));
	Assert::same($cwd, getcwd());
	file_put_contents("$dir/.php-cs-fixer.php", "<?php\nexit(5);\n");
	Assert::exception(
		fn() => PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"),
		ConfigurationException::class,
		'File `%a%` cannot be read: %a%.',
	);
});


test('PHP CS Fixer outside the vendor of the project is loaded from its tools, a script there passed over', function () {
	// a project of its own, whose autoload makes it the root the tools are found in
	$project = function (): string {
		$dir = createTempDir('translator');
		mkdir("$dir/vendor");
		file_put_contents("$dir/vendor/autoload.php", "<?php\n");
		file_put_contents("$dir/.php-cs-fixer.php", "<?php\nreturn new PhpCsFixer\\Config;\n");
		return $dir;
	};
	$fixer = '<?php namespace PhpCsFixer; class Config { function getRules() { return ["@PSR12" => true]; } }';

	// installed by Composer into a directory of its own
	$dir = $project();
	mkdir("$dir/tools/php-cs-fixer/vendor", recursive: true);
	file_put_contents("$dir/tools/php-cs-fixer/vendor/autoload.php", $fixer);
	Assert::equal(new ForeignRules(['@PSR12' => true]), PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"));

	// a script running it in a container stands where phive puts the archive
	$dir = $project();
	mkdir("$dir/tools");
	file_put_contents("$dir/tools/php-cs-fixer", "#!/bin/sh\ndocker run --rm php-cs-fixer \"\$@\"\n");
	Assert::exception(
		fn() => PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"),
		ConfigurationException::class,
		'File `%a%.php-cs-fixer.php` needs the classes of PHP CS Fixer, which DressCode finds neither in `vendor/` nor in `tools/`: Class "PhpCsFixer\\Config" not found.',
	);
	mkdir("$dir/vendor-bin/php-cs-fixer/vendor", recursive: true);
	file_put_contents("$dir/vendor-bin/php-cs-fixer/vendor/autoload.php", $fixer);
	Assert::equal(new ForeignRules(['@PSR12' => true]), PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"));

	// an archive of phive
	$dir = $project();
	mkdir("$dir/tools");
	file_put_contents("$dir/fixer.php", $fixer);
	file_put_contents("$dir/build.php", <<<'PHP'
		<?php
		$phar = new Phar("$argv[1].phar");
		$phar->addFile($argv[2], 'vendor/autoload.php');
		$phar->setStub('<?php __HALT_COMPILER();');
		unset($phar);
		rename("$argv[1].phar", $argv[1]);
		PHP);
	$build = [getPhpCliBinary(), '-d', 'phar.readonly=0', "$dir/build.php", "$dir/tools/php-cs-fixer", "$dir/fixer.php"];
	Assert::same(0, ProcessRunner::run($build, $dir, 30)[0]);
	Assert::equal(new ForeignRules(['@PSR12' => true]), PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"));

	// a class it misses beside PHP CS Fixer is that of another package
	file_put_contents("$dir/.php-cs-fixer.php", "<?php\n\$fixers = new Acme\\Fixers;\nreturn new PhpCsFixer\\Config;\n");
	Assert::exception(
		fn() => PhpCsFixer::readConfig("$dir/.php-cs-fixer.php"),
		ConfigurationException::class,
		'File `%a%.php-cs-fixer.php` cannot be read: Class "Acme\\Fixers" not found.',
	);
});


test('the configuration is written as a dresscode.php, a rule written as its decisions by them', function () {
	$translation = (new Translator)->translate(['@PSR12' => true, 'cast_spaces' => ['space' => 'none'], 'elseif' => true]);
	Assert::same(
		"<?php declare(strict_types=1);\n\n"
		. "use DressCode\\Config;\n\n"
		. "return new Config(\n"
		. "\tuse: ['psr12'],\n"
		. "\tdecisions: [\n"
		. "\t\t'spacing' => [\n"
		. "\t\t\t'cast' => '(int)\$x',\n"
		. "\t\t],\n" // `elseif` is not written, PSR-12 saying it already
		. "\t],\n"
		. ");\n",
		$translation->toDraft()->toPhp(),
	);

	// a list of plain values stays on its line, an empty map too
	$translation = (new Translator)->translate(['blank_line_before_statement' => ['statements' => ['return']], 'phpdoc_trim' => true]);
	Assert::contains("\t\t\t'beforeStatement' => [\n\t\t\t\t'return' => '1+',\n\t\t\t],\n", $translation->toDraft()->toPhp());
	$translation->set('blankLines.afterStatement', []);
	Assert::contains("\t\t\t'afterStatement' => [],\n", $translation->toDraft()->toPhp());

	// a map with numbers for keys keeps them
	$translation = new Translation;
	$translation->set('acme.map', [2 => 'a', 5 => 'b']);
	Assert::contains("\t\t\t'map' => [\n\t\t\t\t2 => 'a',\n\t\t\t\t5 => 'b',\n\t\t\t],\n", $translation->toDraft()->toPhp());
});


test('two foreign rules writing names merge into the decisions of the qualification they mean together', function () {
	$translation = (new Translator)->translate(['global_namespace_import' => true, 'native_function_invocation' => true]);
	Assert::equal([
		'globalClass' => 'imported',
		'globalFunction' => 'backslashed',
		'globalConstant' => 'backslashed', // the fixer imports no constant by default
		'optimizedFunction' => 'backslashed',
	], $translation->qualification['shape']);
	Assert::equal(['optimizedFunction' => 'qualified', 'function' => 'bare'], $translation->qualification['fallback']);
	Assert::same([], $translation->decisions);

	Assert::same(
		"<?php declare(strict_types=1);\n\n"
		. "// What could not be carried over is at the end of this file.\n\n"
		. "use DressCode\\Config;\n\n"
		. "return new Config(\n"
		. "\tdecisions: [\n"
		. "\t\t'qualification' => [\n"
		. "\t\t\t'class' => [\n"
		. "\t\t\t\t'global' => 'imported',\n"
		. "\t\t\t],\n"
		. "\t\t\t'function' => [\n"
		. "\t\t\t\t'optimized' => 'backslashed',\n"
		. "\t\t\t\t'global' => 'bare',\n"
		. "\t\t\t],\n"
		. "\t\t\t'constant' => [\n"
		. "\t\t\t\t'global' => ['backslashed', 'bare'],\n"
		. "\t\t\t\t'optimized' => ['backslashed', 'bare'],\n"
		. "\t\t\t],\n"
		. "\t\t],\n"
		. "\t],\n"
		. ");\n"
		. "\n"
		. "// Left behind by the translation. Delete this block and the comment at the top once it is dealt with.\n"
		. "//\n"
		. "// Waiting for you\n"
		. "//   ! The indentation and the line ending are not translated; set them with `indentation.unit` and\n"
		. "//       `file.lineEnding`.\n"
		. "//\n"
		. "// Works a little differently\n"
		. "//   ~ `native_function_invocation` with `scope=all` writes the backslash in the global namespace\n"
		. "//       too, where DressCode writes none.\n",
		$translation->toDraft()->toPhp(),
	);
	Assert::contains('qualification.function.global', $translation->getPaths());
	Assert::noError(fn() => resolveTranslation($translation));
});


test('the casing of the classes and the functions of PHP says the decision covers those of the project too with the types', function () {
	$translation = (new Translator)->translate(['class_reference_name_casing' => true, 'native_function_casing' => true]);
	Assert::same(['casing.class' => 'declared', 'casing.function' => 'declared'], $translation->decisions);
	Assert::same([
		'`class_reference_name_casing` writes the classes PHP declares, while `casing.class` writes those of the project and its packages too where the configuration sets `typeAnalysis`.',
		'`native_function_casing` writes the functions PHP declares, while `casing.function` writes those of the project and its packages too where the configuration sets `typeAnalysis`.',
	], noteMessages($translation));
});


test('fully_qualified_strict_types writes a class of the namespace of the file bare and one of another namespace imported', function () {
	$decisions = resolveTranslation((new Translator)->translate(['fully_qualified_strict_types' => ['import_symbols' => true]]))->decisions;
	Assert::same('imported', $decisions['qualification.class.otherNamespace']->value->toWrittenData());
	Assert::same('bare', $decisions['qualification.class.currentNamespace']->value->toWrittenData());
	Assert::same('imported', $decisions['qualification.class.phpdoc']->value->toWrittenData());

	// a doc comment only where the option leaves it some tags
	$translation = (new Translator)->translate(['fully_qualified_strict_types' => ['phpdoc_tags' => []]]);
	Assert::false(isset($translation->decisions['qualification.class.phpdoc']));
});


test('native_function_invocation takes the backslash from a function it does not write it before only with strict', function () {
	$qualification = function (array $options): array {
		$decisions = resolveTranslation((new Translator)->translate(
			['native_function_invocation' => $options + ['scope' => 'namespaced']],
		))->decisions;
		return [
			$decisions['qualification.function.global']->value->toWrittenData(),
			$decisions['qualification.function.optimized']->value->toWrittenData(),
		];
	};
	Assert::same(['bare', 'backslashed'], $qualification([]));
	Assert::same(['keep', 'backslashed'], $qualification(['strict' => false]));
	Assert::same(['backslashed', 'backslashed'], $qualification(['include' => ['@all']]));
});


test('a function or a constant the fixers and the sniffs name one by one follows its group, which the translation says', function () {
	$cases = [
		[['native_function_invocation' => ['include' => ['@all'], 'exclude' => ['dump'], 'scope' => 'namespaced']],
			['optimizedFunction' => 'backslashed', 'globalFunction' => 'backslashed'],
			['function' => 'qualified'],
			['`native_function_invocation` names functions one by one (`dump`), which DressCode decides by group; a function named follows `qualification.function.global`, or `qualification.function.optimized` where the compiler optimizes it.']],
		[['native_function_invocation' => [
			'include' => ['@compiler_optimized', 'dump'],
			'exclude' => ['var_dump'],
			'strict' => false,
			'scope' => 'namespaced',
		]],
			['optimizedFunction' => 'backslashed'],
			['optimizedFunction' => 'qualified'],
			['`native_function_invocation` names functions one by one (`dump`, `var_dump`), which DressCode decides by group; a function named follows `qualification.function.global`, or `qualification.function.optimized` where the compiler optimizes it.']],
		// fix_built_in asks for the constants PHP declares, qualified where the compiler computes with them, and strict
		// takes the backslash from the rest
		[['native_constant_invocation' => ['scope' => 'namespaced']],
			['optimizedConstant' => 'backslashed'],
			['optimizedConstant' => 'qualified', 'constant' => 'bare'],
			['`native_constant_invocation` with `fix_built_in` writes the backslash before every constant of PHP; DressCode writes it before those the compiler computes with.']],
		[['native_constant_invocation' => [
			'fix_built_in' => false,
			'include' => ['PHP_EOL'],
			'exclude' => ['DEBUG', 'null'],
			'scope' => 'namespaced',
		]],
			['optimizedConstant' => 'backslashed'],
			['constant' => 'bare'],
			['`native_constant_invocation` names constants one by one (`PHP_EOL`, `DEBUG`), which DressCode decides by group; a constant named follows `qualification.constant.global`, or `qualification.constant.optimized` where the compiler computes with it.']],
		// the special functions join an empty include instead of naming every function
		[['SlevomatCodingStandard.Namespaces.FullyQualifiedGlobalFunctions' => ['includeSpecialFunctions' => true]],
			['optimizedFunction' => 'backslashed'],
			['optimizedFunction' => 'qualified'],
			[]],
		// an include names functions one by one, so nothing is translated but the warning
		[['SlevomatCodingStandard.Namespaces.FullyQualifiedGlobalFunctions' => ['include' => ['dump'], 'exclude' => ['var_dump']]],
			[],
			[],
			['`SlevomatCodingStandard.Namespaces.FullyQualifiedGlobalFunctions` names functions one by one (`dump`, `var_dump`), which DressCode decides by group; a function named follows `qualification.function.global`, or `qualification.function.optimized` where the compiler optimizes it.']],
		[['SlevomatCodingStandard.Namespaces.FullyQualifiedGlobalConstants' => ['include' => ['PHP_EOL'], 'exclude' => ['DEBUG']]],
			[],
			[],
			['`SlevomatCodingStandard.Namespaces.FullyQualifiedGlobalConstants` names constants one by one (`PHP_EOL`, `DEBUG`), which DressCode decides by group; a constant named follows `qualification.constant.global`.']],
		[['SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly' => [
			'allowFullyQualifiedGlobalFunctions' => true,
			'allowFallbackGlobalConstants' => false,
		]],
			[
				'class' => 'imported',
				'globalClass' => 'imported',
				'function' => 'imported',
				'globalFunction' => 'keep',
				'constant' => 'imported',
				'globalConstant' => 'imported',
			],
			['constant' => 'qualified'],
			[]],
	];
	foreach ($cases as [$rules, $notation, $fallback, $warnings]) {
		$translation = (new Translator)->translate($rules);
		Assert::equal($notation, $translation->qualification['shape']);
		Assert::equal($fallback, $translation->qualification['fallback']);
		Assert::same($warnings, noteMessages($translation));
		Assert::noError(fn() => resolveTranslation($translation));
	}
});
