<?php declare(strict_types=1);

use DressCode\{Analyses, Config, ConfigurationException, FileResult, NodeRule, Reporter, RuleContext, RuleInfo, Stage};
use DressCode\Engine\{FileProcessors, FileSummary, PhpFileProcessor, ReportPolicy, RunInfo, Runner, RunResult};
use DressCode\Reporters\CollectingReporter;
use PhpSyntax\{Node, Token};
use PhpSyntax\Nodes\Expression\VariableNode;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


#[RuleInfo(Stage::Structure)]
final class EngineRename extends NodeRule
{
	use ProjectDecision;

	public function getVisitedNodes(): array
	{
		return [VariableNode::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if ($node instanceof VariableNode && $node->name instanceof Token && $node->name->text === '$a') {
			if ($context->report($node, 'Rename $a.')) {
				$node->name->setText('$b');
			}
		}
	}
}


#[RuleInfo(Stage::Finishing)]
final class EngineThrower extends NodeRule
{
	use ProjectDecision;

	public function getVisitedNodes(): array
	{
		return [VariableNode::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if ($node instanceof VariableNode && $node->name instanceof Token && $node->name->text === '$x') {
			throw new RuntimeException('boom');
		}
	}
}


#[RuleInfo(Stage::Structure)]
final class EnginePath extends NodeRule
{
	use ProjectDecision;

	public function getVisitedNodes(): array
	{
		return [VariableNode::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if (str_ends_with($context->path, 'b.php')) {
			$context->report($node, 'A variable in b.php.', fixable: false);
		}
	}
}


#[RuleInfo(Stage::Structure)]
final class EngineUnfixable extends NodeRule
{
	use ProjectDecision;

	public function getVisitedNodes(): array
	{
		return [PhpSyntax\Nodes\FileNode::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if (!$node instanceof PhpSyntax\Nodes\FileNode) {
			return;
		}

		$context->report($node, 'A problem no fix removes.', fixable: false);
		foreach ($node->find(VariableNode::class) as $variable) {
			if (
				$variable->name instanceof Token
				&& $variable->name->text === '$a'
				&& $context->report($variable, 'Rename $a.')
			) {
				$variable->name->setText('$b');
			}
		}
	}
}


/** Renames $a and meanwhile saves the file with another text, as an editor would. */
#[RuleInfo(Stage::Structure)]
final class EngineSaver extends NodeRule
{
	use ProjectDecision;

	public function __construct(
		private readonly string $file,
	) {
	}


	public function getVisitedNodes(): array
	{
		return [VariableNode::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if (
			$node instanceof VariableNode
			&& $node->name instanceof Token
			&& $node->name->text === '$a'
			&& $context->report($node, 'Rename $a.')
		) {
			$node->name->setText('$b');
			file_put_contents($this->file, "<?php\n\$saved;\n");
		}
	}
}


#[RuleInfo(Stage::Structure)]
final class EngineTypo extends NodeRule
{
	use ProjectDecision;

	public function getVisitedNodes(): array
	{
		return ['Acme\Shop\NoSuchNode']; // @phpstan-ignore return.type (the typo is the point)
	}
}


final class RecordingReporter implements Reporter
{
	/** @var list<string> */
	public array $events = [];

	/** @var array<string, array{string, ?string}> */
	public array $texts = [];

	/** @var array<string, FileResult> */
	public array $results = [];


	public function start(RunInfo $run): void
	{
		$this->events[] = "start $run->fileCount " . json_encode($run->fix);
	}


	public function reportFile(FileResult $result): void
	{
		$this->results[$result->path] = $result;
		$this->texts[$result->path] = [$result->code, $result->output];
		$this->events[] = "file $result->path " . json_encode($result->changed) . ' ' . json_encode($result->written)
			. ($result->failure === null ? '' : " failure: $result->failure");
	}


	public function finish(RunResult $result): void
	{
		$this->events[] = 'finish ' . $result->countViolations();
	}
}


$root = createTempDir('engine');
foreach (
	[
		'src/a.php' => "<?php\n\$a;\n",
		'src/b.php' => "<?php\n\$x;\n",
		// any extension but .phpt: the tree lies under tests/, where the runner collects every .phpt
		'src/c.phtml' => "<?php\n\$a;\n",
		'src/sub/d.php' => "<?php\n\$a;\n",
		'src/fixtures/e.php' => "<?php\n\$a;\n",
		'vendor/f.php' => "<?php\n\$a;\n",
		'src/broken.php' => "<?php\n\$a = ;\n",
		'src/skipped.php' => "<?php\n// skip me\n\$a;\n",
	] as $path => $content
) {
	@mkdir(dirname("$root/$path"), recursive: true); // @ directory may already exist
	file_put_contents("$root/$path", $content);
}


/**
 * @param list<string> $excludePaths
 * @param list<string> $fileExtensions
 * @param ?Closure(string, string): bool $skipWhen
 */
function engine(
	string $root,
	array $excludePaths = ['vendor', 'fixtures*'],
	array $fileExtensions = ['php'],
	?Closure $skipWhen = null,
	bool $thrower = false,
): Runner
{
	$processor = new PhpFileProcessor(
		$thrower ? [new EngineRename, new EngineThrower] : [new EngineRename],
		new Analyses\Registry,
		Config::DefaultPhpVersion,
	);
	return new Runner($processor, $root, $excludePaths, $fileExtensions, $skipWhen);
}


test('a dot path is the root itself and never matches the dot-prefixed exclusion', function () use ($root) {
	$runner = engine($root, excludePaths: ['vendor', 'fixtures*', '.*']);
	Assert::same('', $runner->files->relativize('.'));
	Assert::same('src/a.php', $runner->files->relativize('./src/./a.php'));
	Assert::contains('src/a.php', $runner->files->findFiles(['.']));
	Assert::contains('src/a.php', $runner->files->findFiles(['./src']));
});


test('files are found under the paths, sorted, relative, with slashes, without the excluded ones', function () use ($root) {
	$runner = engine($root);
	Assert::same(
		['src/a.php', 'src/b.php', 'src/broken.php', 'src/skipped.php', 'src/sub/d.php'],
		$runner->files->findFiles([str_replace('/', '\\', $root) . '\src']),
	);
	Assert::same(['src/a.php', 'src/b.php', 'src/broken.php', 'src/skipped.php', 'src/sub/d.php'], $runner->files->findFiles(['src']));
	Assert::same(['src/sub/d.php', 'vendor/f.php'], $runner->files->findFiles(['./src/sub', 'vendor/f.php']));
	Assert::same(['src/sub/d.php'], $runner->files->findFiles(['./src/sub', 'vendor/f.php', 'src/fixtures/e.php'], skipExcluded: true));
	Assert::same(
		['src/c.phtml', 'src/fixtures/e.php'],
		engine($root, excludePaths: [], fileExtensions: ['php', 'phtml'])->files->findFiles(['src/c.phtml', 'src/fixtures']),
	);
	Assert::exception(fn() => $runner->files->findFiles(['missing']), ConfigurationException::class, 'Path `missing` does not exist.');
	$outside = str_replace('\\', '/', (string) realpath(__DIR__ . '/../Config/fixtures/project/src'));
	Assert::same(["$outside/sub/file.php"], engine($root, excludePaths: [])->files->findFiles([$outside]));
	Assert::same(["$outside/sub/file.php"], $runner->files->findFiles(["$outside/sub/file.php"], skipExcluded: true)); // fixtures* matches nothing outside the root

	// with the configured paths, a named file outside them is left out as well
	Assert::same(
		['src/sub/d.php'],
		$runner->files->findFiles(
			['src/sub/d.php', 'src/a.php', 'vendor/f.php', "$outside/sub/file.php"],
			skipExcluded: true,
			configured: ['./src/sub'],
		),
	);
	Assert::same(['src/a.php'], $runner->files->findFiles(['src/a.php'], skipExcluded: true, configured: ['.']));
});


test('the included paths split only a directory with something excluded under it', function () use ($root) {
	$runner = engine($root);
	$base = $runner->files->root;
	Assert::same(
		["$base/src/a.php", "$base/src/b.php", "$base/src/broken.php", "$base/src/skipped.php", "$base/src/sub"],
		$runner->files->findIncludedPaths(['.']),
	);
	Assert::same(["$base/src/sub", "$base/vendor/f.php"], $runner->files->findIncludedPaths(['src/sub', 'vendor/f.php', 'missing']));
	Assert::same([$base], engine($root, excludePaths: [])->files->findIncludedPaths([$root]));
	Assert::same(["$base/src"], engine($root, excludePaths: ['*.phtml'])->files->findIncludedPaths(['src']));
	Assert::contains(
		"$base/src/a.php",
		engine($root, excludePaths: ['*.phtml'], fileExtensions: ['php', 'phtml'])->files->findIncludedPaths(['src']),
	);
});


test('a directory named that holds configured paths is narrowed to them, anything else is taken as named', function () use ($root) {
	$runner = engine($root);
	$configured = ['src/sub', 'vendor/f.php'];
	Assert::same(['src/sub', 'vendor/f.php'], $runner->files->narrowPaths(['.'], $configured));
	Assert::same(['src/sub'], $runner->files->narrowPaths(['src', "$root/src/"], $configured));
	Assert::same(
		['src/sub/d.php', 'src/su', 'src/fixtures'],
		$runner->files->narrowPaths(['src/sub/d.php', 'src/su', 'src/fixtures'], $configured),
	);
	Assert::same(['vendor/f.php'], $runner->files->narrowPaths(['vendor/f.php'], $configured));
	Assert::same(['.'], $runner->files->narrowPaths(['.'], []));
});


test('check reports and writes nothing', function () use ($root) {
	$reporter = new RecordingReporter;
	$runner = engine($root, skipWhen: fn(string $content) => str_contains($content, '// skip me'));
	$result = $runner->run($runner->files->findFiles(['src']), fix: false, reporter: $reporter);
	Assert::same([
		'start 5 false',
		'file src/a.php true false',
		'file src/b.php false false',
		'file src/broken.php false false',
		'file src/sub/d.php true false',
		'finish 2',
	], $reporter->events);
	Assert::same("<?php\n\$a;\n", file_get_contents("$root/src/a.php"));
	Assert::same(1, $result->getExitCode());
	Assert::same(1, $result->countSyntaxErrors());
	Assert::same(2, $result->countChangedFiles());
});


test('fix writes the changed files', function () use ($root) {
	$reporter = new RecordingReporter;
	$runner = engine($root);
	$result = $runner->run(['src/a.php', 'src/b.php'], fix: true, reporter: $reporter);
	Assert::same(['start 2 true', 'file src/a.php true true', 'file src/b.php false false', 'finish 1'], $reporter->events);
	Assert::same("<?php\n\$b;\n", file_get_contents("$root/src/a.php"));
	Assert::same("<?php\n\$x;\n", file_get_contents("$root/src/b.php"));
	Assert::same(0, $result->getExitCode());
});


test('the progress hears of every file as it starts, with its size, and of the end', function () use ($root) {
	$calls = [];
	$onProgress = function (int $done, array $running, ?int $size) use (&$calls): void {
		$calls[] = [$done, array_keys($running), $size];
	};
	engine($root)->run(['src/a.php', 'src/b.php'], fix: false, reporter: new RecordingReporter, onProgress: $onProgress);
	Assert::same([
		[0, ['src/a.php'], filesize("$root/src/a.php")],
		[1, ['src/b.php'], filesize("$root/src/b.php")],
		[2, [], null],
	], $calls);
});


test('a failing rule fails the file, the run goes on, nothing is written', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	$reporter = new RecordingReporter;
	$result = engine($root, thrower: true)->run(['src/a.php', 'src/b.php'], fix: true, reporter: $reporter);
	Assert::same([
		'start 2 true',
		'file src/a.php true true',
		'file src/b.php false false failure: Rule `EngineThrower` failed in `src/b.php`: boom',
		'finish 1',
	], $reporter->events);
	Assert::same("<?php\n\$x;\n", file_get_contents("$root/src/b.php"));
	Assert::same(2, $result->getExitCode());
	Assert::same(1, $result->countFailures());
});


test('fix writes nothing into a file saved by someone else while it was being fixed', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	$reporter = new RecordingReporter;
	$processor = new PhpFileProcessor([new EngineSaver("$root/src/a.php")], new Analyses\Registry, Config::DefaultPhpVersion);

	$result = new Runner($processor, $root)->run(['src/a.php'], fix: true, reporter: $reporter);
	Assert::same([
		'start 1 true',
		'file src/a.php false false failure: The file changed while it was being fixed, so it was not written; run `fix` again.',
		'finish 0',
	], $reporter->events);
	Assert::same("<?php\n\$saved;\n", file_get_contents("$root/src/a.php"));
	Assert::same(2, $result->getExitCode());
});


test('a file that cannot be read or written fails, the run goes on', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	file_put_contents("$root/src/sub/d.php", "<?php\n\$a;\n");
	chmod("$root/src/a.php", 0o444);
	try {
		$reporter = new RecordingReporter;
		$result = engine($root)->run(['src/a.php', 'src/missing.php', 'src/sub/d.php'], fix: true, reporter: $reporter);
	} finally {
		chmod("$root/src/a.php", 0o666);
	}

	Assert::same([
		'start 3 true',
		'file src/a.php false false failure: Cannot write file `src/a.php`.',
		'file src/missing.php false false failure: Cannot read file `src/missing.php`.',
		'file src/sub/d.php true true',
		'finish 1',
	], $reporter->events);
	Assert::same("<?php\n\$a;\n", file_get_contents("$root/src/a.php"));
	Assert::same("<?php\n\$b;\n", file_get_contents("$root/src/sub/d.php"));
	Assert::same(['d.php'], array_values(array_diff(scandir("$root/src/sub") ?: [], ['.', '..'])));
	Assert::same(2, $result->getExitCode());
	Assert::same(2, $result->countFailures());
});


test('rules an override gives that do not fit fail the run before any file is reported', function () use ($root) {
	$reporter = new RecordingReporter;
	$processors = new FileProcessors(
		[['src/sub']],
		fn(array $overrides) => new PhpFileProcessor(
			$overrides ? [new EngineTypo] : [new EngineRename],
			new Analyses\Registry,
			Config::DefaultPhpVersion,
		),
	);
	Assert::exception(
		fn() => new Runner($processors, $root)->run(['src/a.php', 'src/sub/d.php'], fix: false, reporter: $reporter),
		ConfigurationException::class,
		'Rule `EngineTypo` visits `Acme\Shop\NoSuchNode`, which is no class of a node or a token.',
	);
	Assert::same(['start 2 false'], $reporter->events);
});


test('a reporter sees the texts of a file, what the run keeps of it does not', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$x;\n");
	$reporter = new class implements Reporter {
		/** @var list<array{string, ?string}> */
		public array $texts = [];


		public function start(RunInfo $run): void
		{
		}


		public function reportFile(FileResult $result): void
		{
			$this->texts[] = [$result->code, $result->output];
		}


		public function finish(RunResult $result): void
		{
		}
	};

	$result = engine($root)->run(['src/a.php', 'src/b.php'], fix: false, reporter: $reporter);
	Assert::same([["<?php\n\$a;\n", "<?php\n\$b;\n"], ["<?php\n\$x;\n", "<?php\n\$x;\n"]], $reporter->texts);
	Assert::same([true, false], array_map(fn(FileSummary $file) => $file->changed, $result->files));
	Assert::same(1, $result->countChangedFiles());
});


test('a reporter sees the violations of a file, the run only counts them, a large tree having millions', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$a;\n");
	$reporter = new class implements Reporter {
		/** @var list<WeakReference<DressCode\Violation>> */
		public array $seen = [];


		public function start(RunInfo $run): void
		{
		}


		public function reportFile(FileResult $result): void
		{
			array_push($this->seen, ...array_map(WeakReference::create(...), $result->violations));
		}


		public function finish(RunResult $result): void
		{
		}
	};

	$result = engine($root)->run(['src/a.php', 'src/b.php'], fix: false, reporter: $reporter);
	Assert::same(2, $result->countViolations());
	Assert::count(2, $reporter->seen);
	Assert::null($reporter->seen[0]->get()); // the processor may still hold those of the last file
});


test('processCode processes a text for the given path and writes nothing', function () use ($root) {
	$runner = engine($root);
	Assert::true($runner->processCode("$root/src/x.php", "<?php\n\$a;\n")->changed);
	Assert::false(is_file("$root/src/x.php"));
	Assert::same('src/x.php', $runner->processCode("$root/src/x.php", '<?php')->path);

	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	Assert::true($runner->processCode("$root/src/a.php", "<?php\n\$a;\n")->changed);
	Assert::same("<?php\n\$a;\n", file_get_contents("$root/src/a.php"));
});


test('the baseline keeps what it holds from being reported, and the run counts it', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$x;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$x;\n");
	$processor = fn(?DressCode\Engine\Baseline $baseline) => new PhpFileProcessor(
		[new EngineUnfixable],
		new Analyses\Registry,
		Config::DefaultPhpVersion,
		policy: new ReportPolicy(baseline: $baseline),
	);
	$generated = new CollectingReporter;
	new Runner($processor(null), $root)->run(['src/a.php'], false, $generated);
	$baseline = DressCode\Engine\Baseline::fromViolations($generated->violations);
	Assert::same(1, $baseline->count());

	$run = new Runner($processor($baseline), $root, baseline: $baseline)->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);
	Assert::same(1, $run->countViolations()); // the one of src/b.php, which the baseline does not know
	Assert::same(1, $run->baselined);
	Assert::same(0, $run->files[0]->violations->count());
	Assert::same([], $run->warnings);
});


test('a violation the baseline holds is fixed by a rule that can fix it, and its entry turns stale', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$a;\n");
	$processor = fn(?DressCode\Engine\Baseline $baseline) => new PhpFileProcessor(
		[new EngineRename],
		new Analyses\Registry,
		Config::DefaultPhpVersion,
		policy: new ReportPolicy(baseline: $baseline),
	);
	$generated = new CollectingReporter;
	new Runner($processor(null), $root)->run(['src/a.php'], false, $generated);
	// every run loads the baseline anew, and an instance remembers the entries its runs matched
	$runner = function () use ($processor, $root, $generated): Runner {
		$baseline = DressCode\Engine\Baseline::fromViolations($generated->violations);
		return new Runner($processor($baseline), $root, baseline: $baseline);
	};

	// check reports only what the baseline does not know, and fix reports the same
	$fingerprints = fn(CollectingReporter $reporter) => array_map(
		fn(array $violations) => array_column($violations, 'fingerprint'),
		$reporter->violations,
	);
	$checked = new CollectingReporter;
	$check = $runner()->run(['src/a.php', 'src/b.php'], false, $checked);
	Assert::same(1, $check->countViolations());
	Assert::same(1, $check->baselined);
	$fixed = new CollectingReporter;
	$fix = $runner()->run(['src/a.php', 'src/b.php'], true, $fixed);
	Assert::same($fingerprints($checked), $fingerprints($fixed));
	Assert::same(0, $fix->getExitCode());
	Assert::same([], $fix->warnings); // the first round matched the entry

	// and it fixes what the baseline holds too, which leaves the entry stale for the next run
	Assert::same([true, true], array_map(fn(FileSummary $file) => $file->written, $fix->files));
	Assert::same("<?php\n\$b;\n", (string) file_get_contents("$root/src/a.php"));
	$next = $runner()->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);
	Assert::same(['1 entry of the baseline no longer matches a violation; regenerate it with `dresscode baseline`.'], $next->warnings);
});


test('clean contents are remembered and skipped next time, a fixed file too', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$x;\n");
	$file = "$root/cache.json";
	$runner = fn() => new Runner(
		new PhpFileProcessor([new EngineRename], new Analyses\Registry, Config::DefaultPhpVersion),
		$root,
		cache: DressCode\Engine\ResultCache::load($file, 'cfg'),
	);
	$cached = fn(RunResult $run) => array_map(fn(FileSummary $r) => $r->cached, $run->files);

	$run = $runner()->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);
	Assert::same([false, false], $cached($run));
	$run = $runner()->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);
	Assert::same([false, true], $cached($run));
	Assert::same(1, $run->countViolations());

	$run = $runner()->run(['src/a.php'], true, new RecordingReporter);
	Assert::true($run->files[0]->written);
	$run = $runner()->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);
	Assert::same([true, true], $cached($run));
	Assert::same(0, $run->countViolations());
	Assert::same(0, DressCode\Engine\ResultCache::load($file, 'other')->count());
});


test('a file served by the cache is reported with its text, read when its turn comes', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$x;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$x;\n");
	$file = "$root/cache-text.json";
	$runner = fn() => new Runner(
		new PhpFileProcessor([new EngineRename], new Analyses\Registry, Config::DefaultPhpVersion),
		$root,
		cache: DressCode\Engine\ResultCache::load($file, 'cfg'),
	);
	$runner()->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);

	$reporter = new RecordingReporter;
	$run = $runner()->run(['src/a.php', 'src/b.php'], false, $reporter);
	Assert::same([true, true], array_map(fn(FileSummary $r) => $r->cached, $run->files));
	Assert::same("<?php\n\$x;\n", $reporter->texts['src/a.php'][0]);
	Assert::same($reporter->texts['src/b.php'][0], $reporter->texts['src/b.php'][1]);
	Assert::same(
		['start 2 false', 'file src/a.php false false', 'file src/b.php false false', 'finish 0'],
		$reporter->events,
	);
});


test('a file the cache served but whose text changed before it was read again is processed as a pending one', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$x;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$x;\n");
	$file = "$root/cache-changed.json";
	$runner = fn(?Closure $skipWhen = null) => new Runner(
		new PhpFileProcessor([new EngineRename], new Analyses\Registry, Config::DefaultPhpVersion),
		$root,
		skipWhen: $skipWhen,
		cache: DressCode\Engine\ResultCache::load($file, 'cfg'),
	);
	$runner()->run(['src/a.php', 'src/b.php'], false, new RecordingReporter);

	$edit = function (string $code, string $path) use ($root): bool {
		if ($path === 'src/b.php') {
			file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
		}
		return false;
	};
	$started = [];
	$onProgress = function (int $done, array $running) use (&$started): void {
		$started = [...$started, ...array_keys($running)];
	};
	$run = $runner($edit)->run(['src/a.php', 'src/b.php'], false, new RecordingReporter, onProgress: $onProgress);
	Assert::same([false, true], array_map(fn(FileSummary $r) => $r->cached, $run->files));
	Assert::same(1, $run->countViolations());
	Assert::same(['src/a.php'], $started); // the loop of the pending files processed it, as it would a worker
});


test(
	'the cache knows a content by its path, because a rule may give two files of the same text different verdicts',
	function () use ($root) {
		file_put_contents("$root/src/a.php", "<?php\n\$x;\n");
		file_put_contents("$root/src/b.php", "<?php\n\$x;\n");
		$file = "$root/cache-path.json";
		$runner = fn() => new Runner(
			new PhpFileProcessor([new EnginePath], new Analyses\Registry, Config::DefaultPhpVersion),
			$root,
			cache: DressCode\Engine\ResultCache::load($file, 'cfg'),
		);

		Assert::same(0, $runner()->run(['src/a.php'], false, new RecordingReporter)->countViolations());
		$run = $runner()->run(['src/b.php'], false, new RecordingReporter);
		Assert::false($run->files[0]->cached);
		Assert::same(1, $run->countViolations());
	},
);


test('a cached file tells the baseline what it matched, so a second run counts the same and warns about nothing', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$x;\n");
	$file = "$root/cache-baseline.json";
	$processor = fn(?DressCode\Engine\Baseline $baseline) => new PhpFileProcessor(
		[new EngineUnfixable],
		new Analyses\Registry,
		Config::DefaultPhpVersion,
		policy: new ReportPolicy(baseline: $baseline),
	);
	$generated = new CollectingReporter;
	new Runner($processor(null), $root)->run(['src/a.php'], false, $generated);
	$run = function () use ($root, $file, $processor, $generated): RunResult {
		$baseline = DressCode\Engine\Baseline::fromViolations($generated->violations);
		return new Runner($processor($baseline), $root, baseline: $baseline, cache: DressCode\Engine\ResultCache::load($file, 'cfg'))
			->run(['src/a.php'], false, new RecordingReporter);
	};

	$first = $run();
	$second = $run();
	Assert::same([false, true], [$first->files[0]->cached, $second->files[0]->cached]);
	Assert::same([1, 1], [$first->baselined, $second->baselined]);
	Assert::same([[], []], [$first->warnings, $second->warnings]);
});


test('an entry of the baseline is stale only when its file was processed and its rule ran there', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	file_put_contents("$root/src/b.php", "<?php\n\$a;\n");
	$processor = fn(bool $rename, ?DressCode\Engine\Baseline $baseline = null) => new PhpFileProcessor(
		$rename ? [new EngineRename] : [],
		new Analyses\Registry,
		Config::DefaultPhpVersion,
		policy: new ReportPolicy(baseline: $baseline),
	);
	$generated = new CollectingReporter;
	new Runner($processor(true), $root)->run(['src/a.php', 'src/b.php'], false, $generated);
	$warnings = function (bool $rename, bool $narrowed, bool $both) use ($root, $processor, $generated): array {
		$baseline = DressCode\Engine\Baseline::fromViolations($generated->violations);
		return new Runner($processor($rename, $baseline), $root, baseline: $baseline, narrowed: $narrowed)
			->run($both ? ['src/a.php', 'src/b.php'] : ['src/a.php'], false, new RecordingReporter)
			->warnings;
	};

	Assert::same([], $warnings(rename: true, narrowed: false, both: false)); // the entry of b.php says nothing about a run over a.php
	Assert::same([], $warnings(rename: false, narrowed: true, both: false)); // nor does one of a rule the run was narrowed away from
	Assert::same(
		['1 entry of the baseline no longer matches a violation; regenerate it with `dresscode baseline`.'],
		$warnings(rename: false, narrowed: false, both: false),
	);
	Assert::same(
		['2 entries of the baseline no longer match a violation; regenerate it with `dresscode baseline`.'],
		$warnings(rename: false, narrowed: false, both: true),
	);
});


test('a fix is judged by the text it leaves, so a problem reported beside a fix in one callback remains', function () use ($root) {
	file_put_contents("$root/src/a.php", "<?php\n\$a;\n");
	$file = "$root/cache-remaining.json";
	$runner = fn() => new Runner(
		new PhpFileProcessor([new EngineUnfixable], new Analyses\Registry, Config::DefaultPhpVersion),
		$root,
		cache: DressCode\Engine\ResultCache::load($file, 'cfg'),
	);

	$reporter = new RecordingReporter;
	$run = $runner()->run(['src/a.php'], true, $reporter);
	Assert::same("<?php\n\$b;\n", file_get_contents("$root/src/a.php"));
	$result = $reporter->results['src/a.php'];
	Assert::same(['A problem no fix removes.', 'Rename $a.'], array_column($result->violations, 'message'));
	Assert::same(['A problem no fix removes.'], array_column($result->remaining, 'message'));
	Assert::same(1, $run->getExitCode());
	Assert::false($runner()->run(['src/a.php'], false, new RecordingReporter)->files[0]->cached); // the fixed text was not clean
});
