<?php declare(strict_types=1);

use DressCode\{ConfigurationException, Decision, DecisionKind, Domain};
use DressCode\Domains\{Count, Flag, GrammarEntry, Groups, Map, Names, Shapes, Text, Words};
use DressCode\Upgrading\MemberPattern;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('a word is one of the words, a tolerance a list of them with the first written', function () {
	$words = new Words(['LF' => 'LF', 'CRLF' => 'CRLF']);
	Assert::same('CRLF', $words->accept('CRLF', 'file.lineEnding')->getWord());
	Assert::exception(
		fn() => $words->accept('cr', 'file.lineEnding', keep: true),
		ConfigurationException::class,
		'Key `file.lineEnding` does not take `cr`; write `LF`, `CRLF` or `keep`.',
	);
	Assert::exception(
		fn() => $words->accept(['LF'], 'file.lineEnding'),
		ConfigurationException::class,
		'Key `file.lineEnding` does not take `["LF"]`; write `LF` or `CRLF`.',
	);

	$tolerance = new Words(['perLine' => '', 'compact' => ''], tolerance: true);
	Assert::same(['compact', 'perLine'], $tolerance->accept(['compact', 'perLine'], 'multiline.condition')->getWords());
	Assert::same('compact', $tolerance->accept(['compact', 'perLine'], 'multiline.condition')->getWord());
	Assert::same(['perLine'], $tolerance->accept('perLine', 'multiline.condition')->getWords());
	Assert::exception(
		fn() => $tolerance->accept(['compact', 'compact'], 'multiline.condition'),
		ConfigurationException::class,
		'Key `multiline.condition` does not take `["compact","compact"]`, a word given twice; write each word once.',
	);
	Assert::exception(
		fn() => $tolerance->accept(['compact', 'frame'], 'multiline.condition'),
		ConfigurationException::class,
		'Key `multiline.condition` does not take `frame`; write `perLine`, `compact` or a list of them.',
	);

	// a word passing another makes it useless after it, while before it the other one is the one written
	$passing = new Words(['perLine' => '', 'fill' => ''], tolerance: true, passes: ['fill' => 'perLine']);
	Assert::same(['perLine', 'fill'], $passing->accept(['perLine', 'fill'], 'multiline.items.array')->getWords());
	Assert::exception(
		fn() => $passing->accept(['fill', 'perLine'], 'multiline.items.array'),
		ConfigurationException::class,
		'Key `multiline.items.array` does not take `["fill","perLine"]`, `fill` passing `perLine` too; write the list without `perLine`.',
	);

	Assert::exception(fn() => new Words([]), InvalidArgumentException::class);
	Assert::exception(fn() => new Words(['keep' => '']), InvalidArgumentException::class);
});


test('a shape is written by its example, one of the known ones and never read', function () {
	$shapes = new Shapes(['compact' => ['foo($a, $b)', 'no space'], 'spaced' => ['foo ($a, $b)', 'a single space']]);
	$value = $shapes->accept('foo ($a, $b)', 'spacing.call');
	Assert::same(['spaced', 'foo ($a, $b)', "'foo (\$a, \$b)'"], [$value->getShape(), $value->toWrittenData(), $value->toWrittenText()]);
	Assert::exception(
		fn() => $shapes->accept('foo( $a )', 'spacing.call', keep: true),
		ConfigurationException::class,
		"Key `spacing.call` does not take `foo( \$a )`; write `'foo(\$a, \$b)'`, `'foo (\$a, \$b)'` or `keep`.",
	);
	Assert::exception(
		fn() => $shapes->accept('spaced', 'spacing.call'),
		ConfigurationException::class,
		"Key `spacing.call` does not take `spaced`, a word where the shape is written by its example; write `'foo(\$a, \$b)'` or `'foo (\$a, \$b)'`.",
	);
	Assert::exception(
		fn() => $shapes->accept(new Nette\Neon\Entity('foo', ['$a', '$b']), 'spacing.call'),
		ConfigurationException::class,
		"Key `spacing.call` does not take %a%, which NEON read as no text; an example is written in quotes; write `'foo(\$a, \$b)'` or `'foo (\$a, \$b)'`.",
	);
	Assert::exception(fn() => $shapes->accept(['foo($a, $b)'], 'spacing.call'), ConfigurationException::class);
});


test('a shape with a tolerance takes a list of examples, each passing and the first written', function () {
	$shapes = new Shapes(['compact' => ['!$x', ''], 'spaced' => ['! $x', '']], tolerance: true);
	$value = $shapes->accept(['! $x', '!$x'], 'spacing.logicalNot');
	Assert::same(
		[['spaced', 'compact'], 'spaced', ['! $x', '!$x'], "['! \$x', '!\$x']"],
		[$value->getShapes(), $value->getShape(), $value->toWrittenData(), $value->toWrittenText()],
	);
	Assert::same(['compact'], $shapes->accept('!$x', 'spacing.logicalNot')->getShapes());
	Assert::exception(
		fn() => $shapes->accept(['!$x', '!$x'], 'spacing.logicalNot'),
		ConfigurationException::class,
		'%a%a shape given twice%a%',
	);
	Assert::exception(
		fn() => $shapes->accept(['!$x', '!  $x'], 'spacing.logicalNot'),
		ConfigurationException::class,
		"Key `spacing.logicalNot` does not take `!  \$x`; write `'!\$x'`, `'! \$x'` or a list of them.",
	);
});


test('a count is a number, a range in any notation, an open one, or a word', function () {
	$count = new Count(words: ['none' => 'no limit']);
	Assert::same([2, 2], $count->accept(2, 'x.y')->getCountRange());
	Assert::same([1, 2], $count->accept("1\u{2013}2", 'x.y')->getCountRange());
	Assert::same([0, 1], $count->accept('0-1', 'x.y')->getCountRange());
	Assert::same([1, null], $count->accept('1+', 'x.y')->getCountRange());
	Assert::same([2, '0-1', '1+', 2], array_map(
		fn($raw) => $count->accept($raw, 'x.y')->toWrittenData(),
		[2, "0\u{2013}1", '1+', '2-2'],
	));
	Assert::exception(
		fn() => $count->accept([1, null], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `[1,null]`, a list being no count; write a count from `0`, a range such as `1-2` or `1+` or `none`.',
	);
	Assert::same('none', $count->accept('none', 'x.y')->getWord());
	Assert::exception(fn() => $count->accept('none', 'x.y')->getCountRange(), LogicException::class, 'The count is the word `none`.');
	Assert::exception(
		fn() => $count->accept('2-1', 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `2-1`, whose end lies below its start; write a count from `0`, a range such as `1-2` or `1+` or `none`.',
	);
	Assert::exception(fn() => $count->accept(-1, 'x.y'), ConfigurationException::class);
	Assert::exception(fn() => $count->accept('many', 'x.y'), ConfigurationException::class);
	Assert::same([PHP_INT_MAX, null], $count->accept(PHP_INT_MAX . '+', 'x.y')->getCountRange());
	Assert::same([7, 7], $count->accept('007-7', 'x.y')->getCountRange());
	Assert::exception(fn() => $count->accept('9223372036854775808+', 'x.y'), ConfigurationException::class);
	Assert::exception(fn() => $count->accept('1-999999999999999999999999999999', 'x.y'), ConfigurationException::class);

	$exact = new Count(1, 3, range: false);
	Assert::same([3, 3], $exact->accept(3, 'x.y')->getCountRange());
	Assert::exception(
		fn() => $exact->accept(4, 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `4`, which lies outside 1 to 3; write a count from `1` to `3`.',
	);
	Assert::exception(fn() => $exact->accept('1+', 'x.y'), ConfigurationException::class);
	Assert::exception(fn() => new Count(2, 1), InvalidArgumentException::class);
});


test('a flag is yes or no', function () {
	Assert::true(new Flag()->accept(true, 'imports.order.caseSensitive')->getFlag());
	Assert::exception(
		fn() => new Flag()->accept('yes', 'imports.order.caseSensitive'),
		ConfigurationException::class,
		'Key `imports.order.caseSensitive` does not take `yes`; write `yes` or `no`.',
	);
});


test('a text is the text of the project, written as it is given', function () {
	Assert::same('break omitted', new Text()->accept('break omitted', 'controlFlow.switch.fallThroughComment')->getText());
	Assert::exception(
		fn() => new Text()->accept(' ', 'controlFlow.switch.fallThroughComment', keep: true),
		ConfigurationException::class,
		'Key `controlFlow.switch.fallThroughComment` does not take ` `; write a text or `keep`.',
	);
	Assert::same(['kind' => 'text', 'tolerance' => false], new Text()->toArray());

	// a tolerance takes a list of them, each passing and the first written
	$value = new Text(tolerance: true)->accept(['no break', 'falls through'], 'controlFlow.switch.fallThroughComment');
	Assert::same(
		[['no break', 'falls through'], 'no break', ['no break', 'falls through'], '[no break, falls through]'],
		[$value->getTexts(), $value->getText(), $value->toWrittenData(), $value->toWrittenText()],
	);
	Assert::same('no break', new Text(tolerance: true)->accept('no break', 'x.y')->toWrittenData());
	Assert::exception(
		fn() => new Text()->accept(['no break'], 'controlFlow.switch.fallThroughComment'),
		ConfigurationException::class,
		'Key `controlFlow.switch.fallThroughComment` does not take %a%; write a text.',
	);
	Assert::exception(
		fn() => new Text(tolerance: true)->accept(['no break', 'no break'], 'x.y'),
		ConfigurationException::class,
		'%a%a text given twice%a%',
	);
});


test('names are free, patterns are regular expressions, allowed ones are words', function () {
	Assert::same(['password'], new Names()->accept(['password'], 'x.y')->getNames());
	Assert::same([], new Names()->accept([], 'x.y')->getNames());
	Assert::exception(
		fn() => new Names()->accept('password', 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `password`; write a list of names.',
	);
	Assert::exception(fn() => new Names()->accept(['a', 'a'], 'x.y'), ConfigurationException::class);
	Assert::exception(
		fn() => new Names()->accept(['a', 'keep'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `["a","keep"]`, `keep` being no item of a list; write a list of names.',
	);
	Assert::exception(
		fn() => new Names(empty: false)->accept([], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `[]`, which leaves the decision nothing to act on; write a list of names.',
	);
	Assert::exception(
		fn() => new Names(annotations: true)->accept(['@author', 'package'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `package`, an annotation being written with its `@`; write `@package`.',
	);
	Assert::exception(
		fn() => new Names(regularExpressions: true)->accept(['~^__'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `~^__`; write a regular expression.',
	);

	$order = new Names(['traitUse' => '', 'method' => ''], ordered: true);
	Assert::same(['method', 'traitUse'], $order->accept(['method', 'traitUse'], 'x.y')->getNames());
	Assert::exception(
		fn() => $order->accept(['property'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `property`; write `traitUse` or `method`.',
	);
	Assert::exception(
		fn() => $order->accept([], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `[]`, an order of nothing; write an order of `traitUse`; `method`.',
	);

	$mixed = new Names(['imports' => '', 'call' => ''], regularExpressions: true);
	Assert::same(['call', '~^\s*throw ~'], $mixed->accept(['call', '~^\s*throw ~'], 'x.y')->getNames());
	Assert::exception(
		fn() => $mixed->accept(['chain'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `chain`; write `imports`, `call` or a regular expression.',
	);
	Assert::same('a list of `imports`; `call`; regular expressions', $mixed->describe());

	// a word the others listed leave nothing to name is refused beside them
	$order = new Names(['constant' => '', 'publicConstant' => '', 'privateConstant' => ''], ordered: true, coveredBy: [
		'constant' => ['publicConstant', 'privateConstant'],
	]);
	Assert::same(['constant', 'publicConstant'], $order->accept(['constant', 'publicConstant'], 'x.y')->getNames());
	Assert::exception(
		fn() => $order->accept(['publicConstant', 'constant', 'privateConstant'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take %a%, `constant` naming nothing beside `publicConstant`, `privateConstant`; write the list without `constant`.',
	);
});


test('a count with a limit shows a range within it', function () {
	$count = new Count(max: 1);
	Assert::same('a count from 0 to 1, a range `0-1`', $count->describe());
	Assert::same([0, 1], $count->accept('0-1', 'x.y')->getCountRange());
	Assert::exception(
		fn() => $count->accept('two', 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `two`; write a count from `0` to `1` or a range such as `0-1`.',
	);
});


test('groups are lists of names, each name in one of them, and `...` stands for the groups below', function () {
	$groups = new Groups(new Names(empty: false, annotations: true));
	$below = $groups->accept([['@param', '@return']], 'x.y');
	Assert::same([['@param', '@return']], $below->getGroups());
	Assert::same('[[@param, @return]]', preg_replace('~["\']~', '', $below->toWrittenText()));
	Assert::same([], $groups->accept([], 'x.y')->getGroups());
	Assert::same('a list of groups, each a list of annotations, each with its `@`', $groups->describe());

	$merge = fn(array $above) => $groups->merge($below, $groups->accept($above, 'x.y'), 'x.y')->getGroups();
	Assert::same([['@see', '@link']], $merge([['@see', '@link']]));
	Assert::same([['@param', '@return'], ['@see', '@link']], $merge(['...', ['@see', '@link']]));
	Assert::exception(
		fn() => $merge(['...', ['@return', '@throws']]),
		ConfigurationException::class,
		'Key `x.y` gives `@return` in two groups; write it in one.',
	);

	Assert::exception(
		fn() => $groups->accept([['@param', '@return'], ['@return']], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` gives `@return` in two groups; write it in one.',
	);
	Assert::exception(
		fn() => $groups->accept(['@param', '@return'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `@param`; write a list of annotations, each with its `@`.',
	);
	Assert::exception(
		fn() => $groups->accept([['param']], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `param`, an annotation being written with its `@`; write `@param`.',
	);
	Assert::exception(fn() => $groups->accept([[]], 'x.y'), ConfigurationException::class);
	Assert::exception(fn() => $groups->accept([['...', '@see']], 'x.y'), ConfigurationException::class);
	Assert::exception(fn() => $groups->accept('@param', 'x.y'), ConfigurationException::class);
});


test('a map of a set of words takes those keys alone', function () {
	$map = new Map(new Count, wildcards: false, words: ['return' => '', 'yield' => '']);
	Assert::same([1, null], $map->accept(['return' => '1+'], 'blankLines.beforeStatement')->getEntries()['return']->getCountRange());
	Assert::same(['return' => 1], $map->accept(['return' => 1], 'blankLines.beforeStatement')->toWrittenData());
	Assert::exception(
		fn() => $map->accept(['echo' => 1], 'blankLines.beforeStatement'),
		ConfigurationException::class,
		'Key `blankLines.beforeStatement` does not take `echo`; write `return` or `yield`.',
	);
	Assert::same(
		'a map of `return`, `yield` to a count from 0, a range `1-2`, an open one `1+`, an entry withdrawn with `keep`',
		$map->describe(),
	);
	Assert::exception(fn() => new Map(new Count, words: ['return' => '']), InvalidArgumentException::class);
});


test('a map maps names to values of its domain, keep withdraws an entry or the whole map', function () {
	$map = new Map(new Words(['backslashed' => '', 'imported' => '']));
	$value = $map->accept(['assert' => 'backslashed', 'strlen' => 'keep'], 'x.except');
	Assert::same('backslashed', $value->getEntries()['assert']->getWord());
	Assert::true($value->getEntries()['strlen']->isKept());
	Assert::same(['strlen' => 'imported'], $map->accept(['strlen' => 'imported'], 'x.except')->toWrittenData());
	Assert::same([], $map->accept([], 'x.except')->getEntries());
	$kept = $map->accept('keep', 'x.except', keep: true);
	Assert::true($kept->isKept());
	// an entry a later layer writes stands alone, what the layers below said staying withdrawn
	Assert::same(
		['strlen' => 'imported'],
		$map->merge($map->merge($value, $kept), $map->accept(['strlen' => 'imported'], 'x.except'))->toWrittenData(),
	);
	Assert::exception(fn() => $map->accept(['a'], 'x.except'), ConfigurationException::class);
	Assert::exception(
		fn() => $map->accept(['assert' => 'bare'], 'x.except'),
		ConfigurationException::class,
		'Key `x.except.assert` does not take `bare`; write `backslashed` or `imported`.',
	);
});


test('a map of names read in any letter case merges a name with the one spelled otherwise below', function () {
	$map = new Map(new Words(['backslashed' => '', 'imported' => '']), caseInsensitive: true);
	$merged = $map->merge(
		$map->accept(['StrLen' => 'imported', 'count' => 'imported'], 'x.except'),
		$map->accept(['strlen' => 'keep'], 'x.except'),
	);
	Assert::same(['count' => ['imported'], 'strlen' => 'keep'], $merged->toData());

	$merged = $map->merge($map->accept(['\Acme\Old' => 'imported'], 'x.except'), $map->accept(['acme\old' => 'keep'], 'x.except'));
	Assert::same(['acme\old' => 'keep'], $merged->toData());

	$map = new Map(new Words(['backslashed' => '', 'imported' => '']));
	$merged = $map->merge($map->accept(['FOO' => 'imported'], 'x.except'), $map->accept(['foo' => 'keep'], 'x.except'));
	Assert::same(['FOO' => ['imported'], 'foo' => 'keep'], $merged->toData());
});


test('a map of names read in any letter case names each of them once in one layer', function () {
	$map = new Map(new Words(['backslashed' => '', 'imported' => '']), caseInsensitive: true);
	Assert::exception(
		fn() => $map->accept(['OLD' => 'imported', '\old' => 'backslashed'], 'x.except'),
		DressCode\ConfigurationException::class,
		'Key `x.except` names `OLD` and `\old`, which are one name; keep one of them.',
	);
});


test('a map of bare names takes a name alone for an entry without a value, and writes it so', function () {
	$map = new Map(new GrammarEntry, bareNames: true);
	$value = $map->accept(['var_dump', 'sizeof' => 'use `count()` instead', 'print_r'], 'x.forbidden');
	Assert::same(['var_dump' => null, 'sizeof' => 'use `count()` instead', 'print_r' => null], $value->toData());
	Assert::same(['var_dump', 'sizeof' => 'use `count()` instead', 'print_r'], $value->toWrittenData());
	Assert::same("[var_dump, sizeof: 'use `count()` instead', print_r]", $value->toWrittenText());
	Assert::same('[var_dump, print_r]', $map->accept(['var_dump', 'print_r'], 'x.forbidden')->toWrittenText());

	$merged = $map->merge($value, $map->accept(['print_r' => 'keep'], 'x.forbidden'));
	Assert::same(['var_dump' => null, 'sizeof' => 'use `count()` instead', 'print_r' => 'keep'], $merged->toData());

	Assert::exception(
		fn() => $map->accept(['var_dump' => null], 'x.forbidden'),
		ConfigurationException::class,
		'Key `x.forbidden.var_dump` does not take `null`; write a text, `[var_dump]` for none or `keep`.',
	);
	Assert::exception(
		fn() => $map->accept(['var_dump', 'var_dump' => 'use the logger instead'], 'x.forbidden'),
		ConfigurationException::class,
		'Key `x.forbidden` names `var_dump` twice; keep one of them.',
	);
	Assert::exception(
		fn() => new Map(new GrammarEntry)->accept(['var_dump'], 'x.forbidden'),
		ConfigurationException::class,
		'Key `x.forbidden` does not take `["var_dump"]`; write a map of names.',
	);
});


test('a getter of another domain is a mistake of the rule', function () {
	$value = new Shapes(['compact' => ['foo()', '']])->accept('foo()', 'x.y');
	Assert::exception(
		fn() => $value->getWord(),
		LogicException::class,
		'The value is of DressCode\Domains\Shapes, not of DressCode\Domains\Words.',
	);
	Assert::exception(
		fn() => new Shapes(['compact' => ['foo()', '']])->accept('keep', 'x.y', keep: true)->getShape(),
		LogicException::class,
		'The value is `keep`; ask isKept() first.',
	);
});


test('the helpers keep the vocabulary of states, placements and counts', function () {
	Assert::same(['forbidden' => 'never there'], Domain::state()->words);
	Assert::same(['forbidden', 'required'], array_keys(Domain::state('forbidden', 'required')->words));
	Assert::same(['forbidden', 'optional'], array_keys(Domain::state('forbidden', 'optional')->words));
	Assert::same(['sameLine', 'nextLine'], array_keys(Domain::placement()->words));
	Assert::same([1, 2], Domain::blankLines()->accept('1-2', 'blankLines.betweenMembers')->getCountRange());
	Assert::exception(
		fn() => Domain::state('allowed'),
		InvalidArgumentException::class,
		'Word `allowed` is none of `forbidden`, `required`, `optional`.',
	);
});


test('a state takes no `warning`, which is a severity and not a value', function () {
	Assert::exception(
		fn() => Domain::state('required')->accept('warning', 'hygiene.x'),
		ConfigurationException::class,
		'Key `hygiene.x` does not take `warning`; write `required`.',
	);
});


test('a domain is data and prose', function () {
	Assert::same(
		['kind' => 'words', 'words' => ['LF' => 'LF'], 'tolerance' => false],
		new Words(['LF' => 'LF'])->toArray(),
	);
	Assert::same(
		[
			'kind' => 'map',
			'values' => ['kind' => 'count', 'min' => 0, 'max' => null, 'range' => true, 'words' => []],
			'wildcards' => true,
			'words' => null,
			'caseInsensitive' => false,
		],
		new Map(new Count)->toArray(),
	);
	Assert::same('`LF` (every line ends with LF); `CRLF`', new Words(['LF' => 'every line ends with LF', 'CRLF' => ''])->describe());
	Assert::same(
		"`'foo(\$a, \$b)'`; `'foo (\$a, \$b)'` (one space)",
		new Shapes(['compact' => ['foo($a, $b)', ''], 'spaced' => ['foo ($a, $b)', 'one space']])->describe(),
	);
	Assert::same(
		'a count from 0, a range `1-2`, an open one `1+`; `none` (no limit)',
		new Count(words: ['none' => 'no limit'])->describe(),
	);
	Assert::same('exactly 1', new Count(1, 1, range: false)->describe());
	Assert::exception(
		fn() => new Count(1, 1, range: false)->accept(2, 'x.y'),
		ConfigurationException::class,
		'Key `x.y` does not take `2`, which is not 1; write exactly `1`.',
	);
	Assert::same('an order of `traitUse`; `method`', new Names(['traitUse' => '', 'method' => ''], ordered: true)->describe());
});


test('a requirement takes keep, a parameter does not', function () {
	$requirement = new Decision('hygiene.is_null', Domain::state(), '`is_null($x)` is `$x === null`');
	Assert::true($requirement->isRequirement());
	Assert::true($requirement->accept('keep')->isKept());
	Assert::true($requirement->takesKeep());
	Assert::same(
		'`forbidden` (never there); `keep`',
		$requirement->describeValues(),
	);

	$parameter = new Decision(
		'mistakes.debugOutputFunctions',
		new Names,
		'The functions printing debug output',
		kind: DecisionKind::Parameter,
		default: ['var_dump'],
	);
	Assert::false($parameter->isRequirement());
	Assert::false($parameter->takesKeep());
	Assert::exception(
		fn() => $parameter->accept('keep'),
		ConfigurationException::class,
		'Key `mistakes.debugOutputFunctions` does not take `keep`; write a list of names.',
	);

	// a map withdraws its entries one by one, and itself as a whole
	$map = new Decision('upgrading.replacedFunctions', new Map(new Text), 'A function written instead of another one');
	Assert::true($map->isRequirement());
	Assert::true($map->takesKeep());
	Assert::same('a map of names and patterns with `*` to a text, an entry withdrawn with `keep`; `keep`', $map->describeValues());
	Assert::true($map->toArray()['keep']);

	Assert::exception(
		fn() => new Decision('calls', Domain::state(), ''),
		InvalidArgumentException::class,
		'Decision path `calls` is not `section.key`, every link an identifier.',
	);
	Assert::exception(fn() => new Decision('calls.is-null', Domain::state(), ''), InvalidArgumentException::class);
	Assert::noError(fn() => new Decision('mistakes.staticSetState', Domain::state(), ''));
});


test('a map of members finds a key in any writing the lookup reads as the same', function () {
	$map = new Map(new Text, wildcards: false, canonicalize: MemberPattern::canonicalizeKey(...));
	$below = $map->accept(['Acme\Mail\Mailer::send()' => 'sendMessage()'], 'x.y');
	$above = $map->accept(['\acme\mail\mailer::SEND( )' => 'keep'], 'x.y');
	Assert::same(['\acme\mail\mailer::SEND( )'], array_keys($map->merge($below, $above)->getEntries()));
	Assert::same('acme\mail\mailer::send($a, true)', MemberPattern::canonicalizeKey('\Acme\Mail\Mailer::Send( $a ,true )'));
	Assert::same('acme\a::$B', MemberPattern::canonicalizeKey('Acme\A::$B'));
	Assert::exception(
		fn() => $map->accept(['Acme\A::$b' => 'x', '\acme\a::$b' => 'y'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` names %a% which are one name; keep one of them.',
	);
});


test('a map of members tells keys apart by what their literals hold', function () {
	Assert::same("acme\\a::run('a  b')", MemberPattern::canonicalizeKey("Acme\\A::run('a  b')"));
	Assert::same("acme\\a::run('a,b', \"x\\\" ,y\")", MemberPattern::canonicalizeKey("Acme\\A::run( 'a,b' ,\"x\\\" ,y\" )"));
	Assert::same("acme\\a::run(['a,b' => [1, 'c d']], \$x)", MemberPattern::canonicalizeKey("Acme\\A::run(['a,b' => [1,'c d']],\$x)"));
	Assert::same('acme\a::run($x, $y)', MemberPattern::canonicalizeKey('Acme\A::run( $x ,$y)'));

	$map = new Map(new Text, wildcards: false, canonicalize: MemberPattern::canonicalizeKey(...));
	$pairs = [["Acme\\A::run('a  b')", "Acme\\A::run('a b')"], ["Acme\\A::run('a,b')", "Acme\\A::run('a, b')"]];
	foreach ($pairs as [$first, $second]) {
		$value = $map->accept([$first => 'x()', $second => 'y()'], 'x.y');
		Assert::same([$first, $second], array_keys($value->getEntries()));

		$merged = $map->merge($map->accept([$first => 'x()'], 'x.y'), $map->accept([$second => 'y()'], 'x.y'));
		Assert::same([$first, $second], array_keys($merged->getEntries()));
	}

	Assert::exception(
		fn() => $map->accept(['Acme\A::run( $x ,$y)' => 'x()', 'Acme\A::run($x, $y)' => 'y()'], 'x.y'),
		ConfigurationException::class,
		'Key `x.y` names %a% which are one name; keep one of them.',
	);
});
