<?php declare(strict_types=1);

use DressCode\{Analyses, Tristate};
use DressCode\Analyses\{Deprecation, Member, MemberKind};
use PhpSyntax\{Builder, Parser, Printer};
use PhpSyntax\Nodes\Expression\{ClassConstantFetchNode, MethodCallNode, StaticMethodCallNode, VariableNode};
use PhpSyntax\Nodes\{ExpressionNode, FileNode};
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


/** The analysis over the code, with the declarations of fixtures/types/stubs; PHPStan reads the file from the disk. */
function analyse(FileNode $file): Analyses\Types
{
	static $dir;
	$dir ??= createTempDir('types');
	$code = Printer::print($file);
	$path = $dir . '/' . hash('xxh128', $code) . '.php';
	file_put_contents($path, $code);
	$stubs = __DIR__ . '/fixtures/types/stubs';
	return new Analyses\Types($file, $path, new Analyses\PhpStan($stubs, [$stubs, $path], "$dir/cache"));
}


/** Calls and constant accesses over `Acme\Shop\Order` of the stubs, which deprecates a method and a constant. */
function orderSample(): FileNode
{
	return (new Parser)->parse(<<<'PHP'
		<?php
		namespace App;

		use Acme\Shop\Order;

		class MyOrder extends Order
		{
			public function check(): void
			{
				$this->recalc();
				$x = self::STATUS_PAID;
			}
		}

		function test(Order $order, MyOrder $my, $unknown): void
		{
			$a = $order::STATUS_PAID;
			$b = MyOrder::StatusPaid;
			$order?->recalculate();
			Order::make();
			$unknown::STATUS_PAID;
			$order::{'STATUS_PAID'};
			[1, 2][0] + strlen('a');
		}
		PHP);
}


test('whether an expression is of a type, and maybe for a node the pass began without', function () {
	$file = orderSample();
	$types = analyse($file);

	// a parameter is no expression PHPStan visits; the variable read in the body is
	[, $order] = array_values(array_filter(
		$file->find(VariableNode::class),
		fn(VariableNode $node) => $node->getFirstToken()->text === '$order',
	));
	Assert::same(Tristate::Yes, $types->isOfType($order, 'Acme\Shop\Order'));
	Assert::same(Tristate::No, $types->isOfType($order, 'string'));
	$sum = $file->find(PhpSyntax\Nodes\Expression\BinaryOpNode::class)[0];
	Assert::same(Tristate::Yes, $types->isOfType($sum, '2'));
	[, , $myConstant] = $file->find(ClassConstantFetchNode::class);
	Assert::same(Tristate::Yes, $types->isOfType($myConstant, "'paid'"));
	Assert::same(Tristate::Yes, $types->isOfType($myConstant, 'non-empty-string'));

	// a node inserted after the pass began has no type
	$inserted = (new Builder)->expression('$order');
	$sum->left->replaceWith($inserted);
	Assert::same(Tristate::Maybe, $types->isOfType($inserted, 'Acme\Shop\Order'));
	Assert::same(Tristate::Yes, $types->isOfType($sum, '2'));
});


test('an expression of type never stands where the code never runs and is maybe of every type', function () {
	$file = (new Parser)->parse(<<<'PHP'
		<?php
		function test(): void
		{
			$dates = [];
			foreach ($dates as $i => $date) {
				$dates[$i] = $date;
			}
		}
		PHP);
	$types = analyse($file);
	$keys = $file->find(VariableNode::class, fn(VariableNode $node) => $node->plainName === 'i');
	Assert::same(Tristate::Maybe, $types->isOfType($keys[count($keys) - 1], 'null'));
	Assert::same(Tristate::Maybe, $types->isOfType($keys[count($keys) - 1], 'float'));
});


test('the member a call or a constant access reaches', function () {
	$file = orderSample();
	$types = analyse($file);

	[$selfConstant, $orderConstant, $myConstant, $unknownConstant, $dynamicName] = $file->find(ClassConstantFetchNode::class);
	[$thisCall, $nullsafeCall] = $file->find(MethodCallNode::class);
	[$staticCall] = $file->find(StaticMethodCallNode::class);
	$memberOf = fn(ExpressionNode $node) => $types->findMember($node) ?? throw new LogicException('No member.');

	$member = $memberOf($thisCall);
	Assert::same([MemberKind::Method, 'recalc', 'Acme\Shop\Order'], [$member->kind, $member->name, $member->declaringClass]);
	Assert::same('Method `Acme\Shop\Order::recalc()`', $member->describe());

	// the constant is decided by the class that declares it, whatever reaches it
	foreach ([$selfConstant, $orderConstant] as $access) {
		$member = $memberOf($access);
		Assert::same([MemberKind::Constant, 'STATUS_PAID', 'Acme\Shop\Order'], [$member->kind, $member->name, $member->declaringClass]);
	}

	$member = $memberOf($myConstant);
	Assert::same(['StatusPaid', 'Acme\Shop\Order'], [$member->name, $member->declaringClass]);
	Assert::same([MemberKind::Method, 'recalculate'], [$memberOf($nullsafeCall)->kind, $memberOf($nullsafeCall)->name]);
	Assert::same([MemberKind::StaticMethod, 'make'], [$memberOf($staticCall)->kind, $memberOf($staticCall)->name]);

	// no member without a known class, or with a name that is an expression
	Assert::null($types->findMember($unknownConstant));
	Assert::null($types->findMember($dynamicName));

	// the declared spelling of a class the project or PHP declares, whatever the letter case of the question
	Assert::same('Acme\Shop\Order', $types->findClassName('acme\shop\ORDER'));
	Assert::same('DateTimeImmutable', $types->findClassName('datetimeimmutable'));
	Assert::null($types->findClassName('Acme\Shop\Missing'));
	Assert::null($types->findClassName('acme\cache\caching'));
	Assert::same('Acme\Cache\Caching', $types->findClassName('acme\cache\caching', traits: true));
});


test('a class a .phpt declares is named only by that file, one under tests by every test', function () {
	$dir = createTempDir('test-classes');
	mkdir("$dir/tests");
	file_put_contents("$dir/tests/Helper.php", "<?php\nnamespace App\\Tests;\n\nclass Helper\n{\n}\n");
	file_put_contents("$dir/tests/a.phpt", "<?php\nnamespace App\\Tests;\n\nclass Script\n{\n}\n");
	file_put_contents("$dir/tests/b.phpt", "<?php\n");
	file_put_contents("$dir/Model.php", "<?php\n");
	$phpstan = new Analyses\PhpStan(
		$dir,
		["$dir/tests/Helper.php", "$dir/tests/a.phpt", "$dir/tests/b.phpt", "$dir/Model.php"],
		dirname($dir) . '/cache',
	);
	$canName = function (string $file) use ($dir, $phpstan): array {
		$types = new Analyses\Types((new Parser)->parse((string) file_get_contents("$dir/$file")), "$dir/$file", $phpstan);
		return [$types->canNameClass('App\Tests\Script'), $types->canNameClass('App\Tests\Helper')];
	};

	Assert::same([true, true], $canName('tests/a.phpt'));
	Assert::same([false, true], $canName('tests/b.phpt'));
	Assert::same([false, false], $canName('Model.php'));
});


test('what the declaration of a member deprecates, and the class the member is reached through', function () {
	$file = orderSample();
	$types = analyse($file);

	[$selfConstant, $orderConstant, $myConstant] = $file->find(ClassConstantFetchNode::class);
	[$thisCall] = $file->find(MethodCallNode::class);
	$memberOf = fn(ExpressionNode $node) => $types->findMember($node) ?? throw new LogicException('No member.');

	Assert::equal(
		new Deprecation('use recalculate()', null, 'recalculate', replacementIsCall: true),
		$types->findDeprecation($memberOf($thisCall)),
	);
	foreach ([$selfConstant, $orderConstant] as $access) {
		Assert::equal(new Deprecation('use Order::StatusPaid', 'Order', 'StatusPaid'), $types->findDeprecation($memberOf($access)));
	}

	Assert::null($types->findDeprecation($memberOf($myConstant)));
	Assert::null($types->findDeprecation(new Analyses\Member(MemberKind::Constant, 'X', 'Y')));
});


/** Accesses over `Acme\Cache\FileStorage` of the stubs, a child of it, and classes nothing declares. */
function storageSample(): FileNode
{
	return (new Parser)->parse(<<<'PHP'
		<?php
		namespace App;

		use Acme\Cache\OldStorage;
		use Acme\Cache\FileStorage;
		use Acme\Cache\Unrelated;

		class MyStorage extends FileStorage
		{
			public function getCacheKey(string ...$parts): array
			{
				self::RetryLimit;
				static::$count;
				return parent::getCacheKey();
			}
		}

		function test(FileStorage $storage, MyStorage $my, ?FileStorage $nullable, FileStorage|Unrelated $union, MyStorage|OldStorage $alike, int $number, $unknown, string $class): void
		{
			$storage->removedMethod(1);
			$my->getCacheKey();
			$nullable?->tempDirectory;
			$union->getCacheKey();
			$alike->getCacheKey();
			$storage->magic;
			new MyStorage('temp');
			$number->getCacheKey();
			$unknown->getCacheKey();
			$storage->{'getCacheKey'}();
			$my->getCacheKey(...);
			new $class;
			new class extends FileStorage {
				public function run(): void
				{
				}
			};
		}
		PHP);
}


test('what the declaration deprecates for a member built by hand and for one an override found', function () {
	$file = (new Parser)->parse(<<<'PHP'
		<?php
		namespace App;

		use Acme\Shop\Order;

		class Child extends Order
		{
			public function recalc(): void
			{
			}
		}
		PHP);
	$types = analyse($file);
	$order = 'Acme\Shop\Order';

	Assert::equal(
		new Deprecation('use recalculate()', null, 'recalculate', replacementIsCall: true),
		$types->findDeprecation(
			$types->findOverridden($file->find(PhpSyntax\Nodes\Member\MethodNode::class)[0]) ?? throw new LogicException('No member.'),
		),
	);
	Assert::same('recalculate', $types->findDeprecation(new Analyses\Member(MemberKind::Method, 'recalc', $order))?->replacementName);
	Assert::same('make', $types->findDeprecation(new Analyses\Member(MemberKind::StaticMethod, 'build', $order))?->replacementName);
	Assert::same('$count', $types->findDeprecation(new Analyses\Member(MemberKind::StaticProperty, 'counter', $order))?->replacementName);
	Assert::same('$items', $types->findDeprecation(new Analyses\Member(MemberKind::Property, 'legacy', $order))?->replacementName);

	// a member that is not deprecated, and a name nothing declares
	Assert::null($types->findDeprecation(new Analyses\Member(MemberKind::Method, 'recalculate', $order)));
	Assert::null($types->findDeprecation(new Analyses\Member(MemberKind::Method, 'missing', $order)));
	Assert::null($types->findDeprecation(new Analyses\Member(MemberKind::Method, 'recalc', 'Acme\Shop\Missing')));
});


test('the access a node makes is decided by the receiver, whether or not anything declares the member', function () {
	$file = storageSample();
	$types = analyse($file);
	[$removed, $overridden, $ofUnion, $ofAlike, $onNumber, $onUnknown, $dynamicName, $callable] = $file->find(MethodCallNode::class);
	[$constant] = $file->find(ClassConstantFetchNode::class);
	[$staticProperty] = $file->find(PhpSyntax\Nodes\Expression\StaticPropertyFetchNode::class);
	[$parentCall] = $file->find(StaticMethodCallNode::class);
	[$property, $magicProperty] = $file->find(PhpSyntax\Nodes\Expression\PropertyFetchNode::class);
	[$new, $newDynamic, $newAnonymous] = $file->find(PhpSyntax\Nodes\Expression\NewNode::class);
	$accessOf = function (ExpressionNode $node) use ($types): ?array {
		$access = $types->findMemberAccess($node);
		return $access === null ? null : [$access->kind, $access->name, $access->classes, $access->declared];
	};

	// a member no class declares any more has no member, and an access all the same
	Assert::same([MemberKind::Method, 'removedMethod', ['Acme\Cache\FileStorage'], false], $accessOf($removed));
	Assert::null($types->findMember($removed));

	// a member the child overrides is an access of the child, which the map of the parent is asked about
	Assert::same([MemberKind::Method, 'getCacheKey', ['App\MyStorage'], true], $accessOf($overridden));
	Assert::same('App\MyStorage', $types->findMember($overridden)?->declaringClass);

	Assert::same([MemberKind::Constant, 'RetryLimit', ['App\MyStorage'], true], $accessOf($constant));
	Assert::same([MemberKind::StaticProperty, 'count', ['App\MyStorage'], true], $accessOf($staticProperty));
	Assert::same([MemberKind::StaticMethod, 'getCacheKey', ['Acme\Cache\FileStorage'], true], $accessOf($parentCall));
	Assert::same([MemberKind::Property, 'tempDirectory', ['Acme\Cache\FileStorage'], true], $accessOf($property));
	Assert::same([MemberKind::Property, 'magic', ['Acme\Cache\FileStorage'], false], $accessOf($magicProperty));
	Assert::same([MemberKind::Constructor, '__construct', ['App\MyStorage'], true], $accessOf($new));
	Assert::same('Constructor `Acme\Cache\FileStorage::__construct()`', $types->findMember($new)?->describe());

	// the constructor runs as the class that declares it, which a child without its own does not
	$constructor = $types->findConstructorAccess($new);
	Assert::same(
		[MemberKind::Constructor, '__construct', ['Acme\Cache\FileStorage'], true],
		$constructor === null ? null : [$constructor->kind, $constructor->name, $constructor->classes, $constructor->declared],
	);
	Assert::null($types->findConstructorAccess($parentCall)); // parent::getCacheKey() is no constructor

	// a first-class callable reaches the member as a call does
	Assert::same([MemberKind::Method, 'getCacheKey', ['App\MyStorage'], true], $accessOf($callable));
	Assert::same('App\MyStorage', $types->findMember($callable)?->declaringClass);

	// every class of a union is there for the asker to refuse the one it does not know
	Assert::same([MemberKind::Method, 'getCacheKey', ['Acme\Cache\FileStorage', 'Acme\Cache\Unrelated'], true], $accessOf($ofUnion));

	// no access without an object to receive it, with a name that is an expression, or of a class that has no name
	foreach ([$onNumber, $onUnknown, $dynamicName, $newDynamic, $newAnonymous] as $node) {
		Assert::null($types->findMemberAccess($node));
	}

	$parametersOf = function (ExpressionNode $node) use ($types): ?array {
		$parameters = $types->findParameters($types->findMemberAccess($node) ?? throw new LogicException('No access.'));
		return $parameters === null ? null : array_map(fn(Analyses\Parameter $parameter) => get_object_vars($parameter), $parameters);
	};
	Assert::same([
		[
			'name' => 'tempDirectory', 'type' => 'string|null', 'optional' => true, 'variadic' => false, 'byReference' => false,
			'default' => 'null',
		],
		['name' => 'autoRebuild', 'type' => 'bool', 'optional' => true, 'variadic' => false, 'byReference' => false, 'default' => 'false'],
	], $parametersOf($new));
	Assert::same(
		[['name' => 'parts', 'type' => 'string', 'optional' => true, 'variadic' => true, 'byReference' => false, 'default' => null]],
		$parametersOf($overridden),
	);
	Assert::null($parametersOf($removed)); // nothing declares it
	Assert::null($parametersOf($ofUnion)); // the classes of the union declare it differently
	Assert::same(['App\MyStorage', 'Acme\Cache\OldStorage'], $types->findMemberAccess($ofAlike)?->classes);
	Assert::same($parametersOf($overridden), $parametersOf($ofAlike)); // and these two alike
	Assert::null($parametersOf($constant));
	Assert::same(
		$parametersOf($new),
		array_map(get_object_vars(...), $types->findMethodParameters('Acme\Cache\FileStorage', '__construct') ?? []),
	);
	Assert::null($types->findMethodParameters('Acme\Cache\FileStorage', 'noSuchMethod'));
	Assert::null($types->findMethodParameters('Acme\NoSuchClass', '__construct'));

	// a parameter is no expression PHPStan visits; the variable read in the body is
	[, $union] = array_values(array_filter(
		$file->find(VariableNode::class),
		fn(VariableNode $node) => $node->getFirstToken()->text === '$union',
	));
	Assert::same(['Acme\Cache\FileStorage', 'Acme\Cache\Unrelated'], $types->findClasses($union));
	[, $number] = array_values(array_filter(
		$file->find(VariableNode::class),
		fn(VariableNode $node) => $node->getFirstToken()->text === '$number',
	));
	Assert::same([], $types->findClasses($number));
});


test('what a class has, a maybe where nothing declares an ancestor of it', function () {
	$types = analyse(storageSample());

	Assert::same(Tristate::Yes, $types->isSubtype('App\MyStorage', 'acme\cache\FILESTORAGE'));
	Assert::same(Tristate::Yes, $types->isSubtype('App\MyStorage', 'Acme\Cache\Storage'));
	Assert::same(Tristate::Yes, $types->isSubtype('Acme\Cache\FileStorage', 'Acme\Cache\FileStorage'));
	Assert::same(Tristate::No, $types->isSubtype('Acme\Cache\FileStorage', 'App\MyStorage'));
	Assert::same(Tristate::No, $types->isSubtype('Acme\Cache\Unrelated', 'Acme\Cache\FileStorage'));
	Assert::same(Tristate::Yes, $types->isSubtype('Acme\Removed', 'acme\removed'));
	Assert::same(Tristate::Maybe, $types->isSubtype('App\MyStorage', 'Acme\Removed'));
	Assert::same(Tristate::Yes, $types->isSubtype('App\MyStorage', 'acme\cache\caching')); // the trait of the parent
	Assert::same(Tristate::No, $types->isSubtype('Acme\Cache\Unrelated', 'Acme\Cache\Caching'));

	Assert::true($types->hasMember('App\MyStorage', MemberKind::Property, 'tempDirectory'));
	Assert::false($types->hasMember('App\MyStorage', MemberKind::Property, 'magic'));
	Assert::false($types->hasMember('Acme\Removed', MemberKind::Property, 'any'));

	Assert::same(Tristate::Yes, $types->isInterface('Acme\Cache\Storage'));
	Assert::same(Tristate::No, $types->isInterface('Acme\Cache\FileStorage'));
	Assert::same(Tristate::Maybe, $types->isInterface('Acme\Removed'));
	Assert::same(Tristate::Yes, $types->isAbstract(new Member(MemberKind::Method, 'lock', 'Acme\Cache\Lockable')));
	Assert::same(Tristate::Yes, $types->isAbstract(new Member(MemberKind::Property, 'locked', 'Acme\Cache\Lockable')));
	Assert::same(Tristate::No, $types->isAbstract(new Member(MemberKind::Method, 'getCacheKey', 'Acme\Cache\FileStorage')));
	Assert::same(Tristate::No, $types->isAbstract(new Member(MemberKind::Constant, 'RetryLimit', 'Acme\Cache\FileStorage')));
	Assert::same(Tristate::Maybe, $types->isAbstract(new Member(MemberKind::Method, 'any', 'Acme\Removed')));
	Assert::same(Tristate::No, $types->isFinalClass('Acme\Cache\FileStorage'));
	Assert::same(Tristate::Maybe, $types->isFinalClass('Acme\Removed'));
	Assert::same(Tristate::Yes, $types->isAttributeClass('Attribute'));
	Assert::same(Tristate::No, $types->isAttributeClass('Acme\Cache\FileStorage'));
	Assert::same(Tristate::Maybe, $types->isAttributeClass('Acme\Removed'));

	Assert::same(Tristate::No, $types->isStaticMethod('App\MyStorage', 'GETCACHEKEY'));
	Assert::same(Tristate::Yes, $types->isStaticMethod('Acme\Cache\FileStorage', 'create'));
	Assert::same(Tristate::No, $types->isStaticMethod('Acme\Cache\FileStorage', 'removedMethod'));
	Assert::same(Tristate::Maybe, $types->isStaticMethod('Acme\Removed', 'run'));
});


test('what the deprecation of a class says', function () {
	$types = analyse(storageSample());

	Assert::equal(
		new Deprecation('use Acme\Cache\FileStorage', 'Acme\Cache\FileStorage'),
		$types->findClassDeprecation('acme\cache\oldstorage'),
	);
	Assert::null($types->findClassDeprecation('Acme\Cache\FileStorage'));
	Assert::null($types->findClassDeprecation('Acme\Removed'));
});


test('a deprecation of a package installed newer than the oldest version the project supports says nothing', function () {
	$file = orderSample();
	$dir = createTempDir('types-newer');
	$path = "$dir/sample.php";
	file_put_contents($path, Printer::print($file));
	$stubs = __DIR__ . '/fixtures/types/stubs';
	$types = new Analyses\Types($file, $path, new Analyses\PhpStan($stubs, [$stubs, $path], "$dir/cache", aheadPackagePaths: [$stubs]));

	[$thisCall] = $file->find(MethodCallNode::class);
	Assert::null($types->findDeprecation($types->findMember($thisCall) ?? throw new LogicException('No member.')));
	Assert::null($types->findClassDeprecation('Acme\Cache\OldStorage'));
});


test('a class only the installation DressCode runs from declares is unknown to the project', function () {
	$file = orderSample();
	$dir = createTempDir('types-foreign');
	$path = "$dir/sample.php";
	file_put_contents($path, Printer::print($file));
	$stubs = __DIR__ . '/fixtures/types/stubs';
	$types = new Analyses\Types($file, $path, new Analyses\PhpStan($stubs, [$stubs, $path], "$dir/cache", foreignPaths: [$stubs]));

	[$thisCall] = $file->find(MethodCallNode::class);
	Assert::null($types->findDeprecation($types->findMember($thisCall) ?? throw new LogicException('No member.')));
	Assert::null($types->findClassDeprecation('Acme\Cache\OldStorage'));
	Assert::null($types->findClassName('acme\shop\order'));
});


test('a class the process made an alias of at run time is deprecated by its own declaration', function () {
	// PHPStan reflects such a name as the class aliased, as it does the old names of a nikic/php-parser it carries itself
	$root = __DIR__ . '/fixtures/types-alias';
	require_once "$root/src/Current.php";
	$file = (new Parser)->parse("<?php\nnew Acme\\Alias\\Old;\n");
	$dir = createTempDir('types-alias');
	$path = "$dir/sample.php";
	file_put_contents($path, Printer::print($file));
	$types = new Analyses\Types($file, $path, new Analyses\PhpStan($root, ["$root/src", $path], "$dir/cache"));

	Assert::equal(new Deprecation('use Current', 'Acme\Alias\Current'), $types->findClassDeprecation('Acme\Alias\Old'));
	Assert::true($types->isAlias('Acme\Alias\Old', 'Acme\Alias\Current'));
});


test('code PHP would not compile is a syntax error of the file, not a failure of the rule asking for the types', function () {
	$stubs = __DIR__ . '/fixtures/types/stubs';
	$phpstan = new Analyses\PhpStan($stubs, [$stubs], createTempDir('types-compile') . '/cache');
	Assert::exception(
		fn() => $phpstan->parse("<?php\nnamespace A;\nuse B\\C;\nuse D\\C;\n"),
		Analyses\UncompilableCodeException::class,
		'Cannot use D\C as C because the name is already in use',
	);
});


test('syntax PHPStan fails on costs the file its types where PHPStan stopped, not the rule asking for them', function () {
	$file = (new Parser)->parse(<<<'PHP'
		<?php
		function test(string $s): void
		{
			$object = new class(...) {};
			$s;
		}
		PHP);
	$types = analyse($file);
	$variables = $file->find(VariableNode::class, fn(VariableNode $node) => $node->plainName === 's');
	Assert::same(Tristate::Maybe, $types->isOfType($variables[count($variables) - 1], 'string'));
	Assert::notNull($types->failure);

	$file = orderSample();
	$types = analyse($file);
	Assert::same(['App\MyOrder'], $types->findClasses($file->find(VariableNode::class)[0])); // $this

	Assert::null($types->failure);
});


/** Fails while PHPStan parses the name `unsupported`, as its own visitors do on syntax they do not support yet. */
class FailingVisitor extends PhpParser\NodeVisitorAbstract
{
	public function enterNode(PhpParser\Node $node): null
	{
		return $node instanceof PhpParser\Node\Name && $node->toString() === 'unsupported'
			? throw new AssertionError('unsupported syntax')
			: null;
	}
}


test('syntax the parser of PHPStan fails on costs the file its types, not the rule asking for them', function () {
	$root = createTempDir('types-parser');
	file_put_contents("$root/phpstan.neon", <<<'XX'
		services:
			-
				class: FailingVisitor
				tags: [phpstan.parser.richParserNodeVisitor]
		XX);
	$phpstan = new Analyses\PhpStan($root, [$root], "$root/cache");
	$code = "<?php\n/** @deprecated */\nclass Order {}\n\$s = 'a';\n\$s;\nunsupported();\n";
	file_put_contents("$root/same.php", $code);
	file_put_contents("$root/changed.php", "<?php\n");
	file_put_contents("$root/fixed.php", $code);

	foreach (['same.php', 'changed.php'] as $name) {
		$file = (new Parser)->parse($code);
		$types = new Analyses\Types($file, $name, $phpstan);
		Assert::null($types->failure);
		$variable = $file->find(VariableNode::class)[1];
		Assert::same(Tristate::Maybe, $types->isOfType($variable, 'string'));
		Assert::same('unsupported syntax', $types->failure);
		Assert::same(Tristate::Maybe, $types->isOfType($variable, 'string'));
	}

	$file = (new Parser)->parse("<?php\n\$s = 'a';\n\$s;\n");
	$types = new Analyses\Types($file, 'fixed.php', $phpstan);
	Assert::same(Tristate::Yes, $types->isOfType($file->find(VariableNode::class)[1], 'string'));
	Assert::null($types->failure);

	Assert::null($phpstan->findDeclaredDeprecation('Order', "$root/same.php"));
});


test('a failure of the callback is its own, not one of PHPStan', function () {
	$stubs = __DIR__ . '/fixtures/types/stubs';
	$path = createTempDir('types-callback') . '/callback.php';
	$code = "<?php\n\$a = 1;\n";
	file_put_contents($path, $code);
	$phpstan = new Analyses\PhpStan($stubs, [$stubs, $path], dirname($path) . '/cache');
	Assert::exception(
		fn() => $phpstan->resolveScopes($path, $code, $phpstan->parse($code), fn() => throw new LogicException('in the callback')),
		LogicException::class,
		'in the callback',
	);
});


test('the class a declaration stands in', function () {
	$file = storageSample();
	$types = analyse($file);

	[$override, $anonymous] = $file->find(PhpSyntax\Nodes\Member\MethodNode::class);
	Assert::same('App\MyStorage', $types->findDeclaringClass($override));
	Assert::same(Tristate::Yes, $types->isSubtype((string) $types->findDeclaringClass($anonymous), 'Acme\Cache\Storage'));
});


test('a declaration with the signature of the parent declaration', function () {
	$file = (new Parser)->parse(<<<'PHP'
		<?php
		namespace App;

		class Base
		{
			public function same(int $a, string ...$rest): string { return ''; }
			protected function visibility($a) {}
			public function type(int $a) {}
			public function name(int $a) {}
			public function defaultValue(int $a = 1) {}
			public function reference(array &$a) {}
			public function returnType(): string { return ''; }
			public static function staticness() {}
			private function hidden() {}
			public function self(): self { return $this; }
		}

		class Child extends Base
		{
			public function same(int $a, string ...$rest): string { return ''; }
			public function visibility($a) {}
			public function type(string $a) {}
			public function name(int $b) {}
			public function defaultValue(int $a = 2) {}
			public function reference(array $a) {}
			public function returnType(): ?string { return ''; }
			public function staticness() {}
			public function hidden() {}
			public function self(): self { return $this; }
			public function own() {}
		}
		PHP);
	$types = analyse($file);
	$methods = [];
	foreach ($file->find(PhpSyntax\Nodes\Member\MethodNode::class) as $method) {
		if ($method->findAncestor(PhpSyntax\Nodes\Statement\ClassNode::class)?->name->text === 'Child') {
			$methods[$method->name->text] = $types->matchesParentSignature($method);
		}
	}

	Assert::same([
		'same' => true,
		'visibility' => false,
		'type' => false,
		'name' => false,
		'defaultValue' => false,
		'reference' => false,
		'returnType' => false,
		'staticness' => false,
		'hidden' => false,
		'self' => false,
		'own' => false,
	], $methods);
});


test('an overriding declaration is read from the text of the pass, while the disk still has the text of the first one', function () {
	$code = "<?php\nnamespace App;\n\nabstract class Base\n{\n\tabstract protected function run(string \$name): int;\n}\n\nclass Child extends Base\n{\n\tprotected function %s\n\t{\n\t\treturn 1;\n\t}\n}\n";
	$dir = createTempDir('stale');
	$path = "$dir/Child.php";
	file_put_contents($path, sprintf($code, 'run(int $name)'));
	$phpstan = new Analyses\PhpStan($dir, [$path], "$dir/cache");

	$signatureOf = function (string $declaration) use ($code, $path, $phpstan): Analyses\OverriddenSignature {
		$file = (new Parser)->parse(sprintf($code, $declaration));
		$method = $file->find(PhpSyntax\Nodes\Member\MethodNode::class)[1];
		return new Analyses\Types($file, $path, $phpstan)->findOverriddenSignature($method) ?? throw new LogicException('No signature.');
	};

	$first = $signatureOf('run(int $name)');
	Assert::true($first->returnWidened);
	Assert::same([0], $first->narrowedParameters);

	$fixed = $signatureOf('run(string $name): int');
	Assert::false($fixed->returnWidened);
	Assert::same([], $fixed->narrowedParameters);
});


test(
	'a class whose parent the pass renamed has the hierarchy of the text of the pass, while the disk still has the old parent',
	function () {
		$code = "<?php\nnamespace App;\n\nclass Child extends %s\n{\n\tpublic function run(): string\n\t{\n\t\treturn \$this->greet() . get_class(new class {});\n\t}\n}\n";
		$dir = createTempDir('renamed');
		file_put_contents(
			"$dir/Base.php",
			"<?php\nnamespace App;\n\nclass NewBase\n{\n\tpublic function greet(): string\n\t{\n\t\treturn '';\n\t}\n}\n",
		);
		$path = "$dir/Child.php";
		file_put_contents($path, sprintf($code, 'OldBase'));
		$phpstan = new Analyses\PhpStan($dir, [$dir], dirname($dir) . '/cache');

		$hierarchyOf = function (string $parent) use ($code, $path, $phpstan): array {
			$file = (new Parser)->parse(sprintf($code, $parent));
			$types = new Analyses\Types($file, $path, $phpstan);
			return [
				$types->isSubtype('App\Child', 'App\NewBase'),
				$types->findMemberAccess($file->find(MethodCallNode::class)[0])?->declared,
			];
		};

		Assert::same([Tristate::Maybe, false], $hierarchyOf('OldBase')); // a parent nothing declares hides the rest of the hierarchy
		Assert::same([Tristate::Yes, true], $hierarchyOf('NewBase'));
		Assert::same([Tristate::Maybe, false], $hierarchyOf('OldBase'));
	},
);


test('a member the pass added is one the class has, while the disk still has the class without it', function () {
	$code = "<?php\nnamespace App;\n\nclass Widget\n{\n%s}\n";
	$dir = createTempDir('added');
	$path = "$dir/Widget.php";
	file_put_contents($path, sprintf($code, ''));
	$phpstan = new Analyses\PhpStan($dir, [$dir], dirname($dir) . '/cache');

	$has = function (string $members) use ($code, $path, $phpstan): array {
		$types = new Analyses\Types((new Parser)->parse(sprintf($code, $members)), $path, $phpstan);
		return [
			$types->hasMember('App\Widget', MemberKind::Constructor, '__construct'),
			$types->hasMember('App\Widget', MemberKind::Property, 'size'),
		];
	};

	Assert::same([false, false], $has(''));
	Assert::same([true, true], $has("\tpublic function __construct(\n\t\tprivate int \$size,\n\t) {\n\t}\n"));
});


test('a class the pass moved down has its types, while the disk still has it higher and shorter', function () {
	$code = "<?php\nnamespace App;\n%s\nclass Sheet\n{\n\tpublic function run(): void\n\t{\n\t\t\$this->log(true);\n\t}\n\n\n\tpublic function log(bool \$verbose): void {}\n}\n";
	$dir = createTempDir('moved');
	$path = "$dir/Sheet.php";
	file_put_contents($path, sprintf($code, ''));
	$phpstan = new Analyses\PhpStan($dir, [$path], "$dir/cache");

	$file = (new Parser)->parse(sprintf($code, "use Acme\\Shop\\Order;\n"));
	$types = new Analyses\Types($file, $path, $phpstan);
	$access = $types->findMemberAccess($file->find(MethodCallNode::class)[0]);
	Assert::same([['App\Sheet'], 'log', true], [$access?->classes, $access?->name, $access?->declared]);
	Assert::null($types->failure);
});


test('an anonymous class has its types, while the disk still has a shorter text', function () {
	$code = "<?php\nnamespace App;\n\nfunction run(): void\n{\n\t\$name = '%s';\n\t\$logger = new class {\n\t\tpublic function log(bool \$verbose): void {}\n\t};\n\t\$logger->log(true);\n}\n";
	$dir = createTempDir('anonymous');
	$path = "$dir/run.php";
	file_put_contents($path, sprintf($code, ''));
	$phpstan = new Analyses\PhpStan($dir, [$path], "$dir/cache");

	$file = (new Parser)->parse(sprintf($code, str_repeat('x', 60)));
	$types = new Analyses\Types($file, $path, $phpstan);
	$access = $types->findMemberAccess($file->find(MethodCallNode::class)[0]);
	Assert::same(['log', true], [$access?->name, $access?->declared]);
	Assert::null($types->failure);
});


test('the bootstrap files the configuration of PHPStan names run before the analysis, as an extension needs them', function () {
	$dir = createTempDir('bootstrap');
	file_put_contents("$dir/phpstan.neon", "parameters:\n\tbootstrapFiles:\n\t\t- bootstrap.php\n");
	file_put_contents("$dir/bootstrap.php", "<?php\ndefine('DressCodeTestBootstrap', true);\n");
	file_put_contents("$dir/Widget.php", "<?php\nnamespace App;\n\nclass Widget\n{\n}\n");
	$phpstan = new Analyses\PhpStan($dir, [$dir], dirname($dir) . '/cache');

	Assert::false(defined('DressCodeTestBootstrap'));
	$types = new Analyses\Types((new Parser)->parse((string) file_get_contents("$dir/Widget.php")), "$dir/Widget.php", $phpstan);
	Assert::same('App\Widget', $types->findClassName('app\widget'));
	Assert::true(defined('DressCodeTestBootstrap'));
});


test('a deprecation names its replacement in a shape a tool can read, or it does not', function () {
	Assert::equal(new Deprecation('use Order::StatusPaid', 'Order', 'StatusPaid'), Deprecation::fromDescription('use Order::StatusPaid'));
	Assert::equal(
		new Deprecation('use \Acme\Shop\Order::StatusPaid instead.', 'Acme\Shop\Order', 'StatusPaid'),
		Deprecation::fromDescription('use \Acme\Shop\Order::StatusPaid instead.'),
	);
	Assert::equal(
		new Deprecation('use recalculate()', null, 'recalculate', replacementIsCall: true),
		Deprecation::fromDescription('use recalculate()'),
	);
	Assert::equal(new Deprecation('Use $items', null, '$items'), Deprecation::fromDescription('Use $items'));
	Assert::equal(new Deprecation('use something else'), Deprecation::fromDescription('use something else'));
	Assert::equal(new Deprecation('since 3.2'), Deprecation::fromDescription('since 3.2'));
	Assert::equal(new Deprecation(''), Deprecation::fromDescription(''));

	// the words around the code
	$codes = [
		'since Mailer 6.4, use "enableCompression()" instead.' => 'enableCompression()',
		'since acme/mailer 5.3, use DEFAULT_PORT instead.' => 'DEFAULT_PORT',
		'since Mailer 8.1; use Acme\Mail\Transport instead' => 'Acme\Mail\Transport',
		'since Mailer 6.1, to be removed in 7.0, use {@link SmtpTransport} instead' => 'SmtpTransport',
		'use const RETRY_LIMIT instead' => 'RETRY_LIMIT',
		'use protected const RETRY_LIMIT instead' => 'RETRY_LIMIT',
		'use the {@see QueuedMessage} instead' => 'QueuedMessage',
		'use {@see self::getRecipients()} instead' => 'self::getRecipients()',
		'use `getHeaders()` instead' => 'getHeaders()',
		'use "Acme\Mail\Transport\SendmailTransport" instead' => 'Acme\Mail\Transport\SendmailTransport',
		'use the Foo class instead' => 'Foo',
		'use ->send() instead' => 'send()',
		'use the Queued attribute instead' => null,
		'use the #[Queued] attribute instead' => null,
		"use Mailer's TransportFactory instead" => null,
		'use a middleware instead.' => null,
		'since Mailer 7.3, to be removed in 8.0' => null,
	];
	foreach ($codes as $description => $code) {
		Assert::same($code, Deprecation::findReplacementCode($description), $description);
	}

	Assert::equal(
		new Deprecation('use {@see self::getRecipients()} instead', null, 'getRecipients', replacementIsCall: true),
		Deprecation::fromDescription('use {@see self::getRecipients()} instead'),
	);
	Assert::equal(
		new Deprecation('use ->send() instead', null, 'send', replacementIsCall: true),
		Deprecation::fromDescription('use ->send() instead'),
	);
});
