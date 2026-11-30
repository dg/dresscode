<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Analyses;

use DressCode\Style;
use PhpSyntax\Analyses\{NameResolver, NamespacedSymbols};
use PhpSyntax\Nodes\FileNode;


/**
 * Creates analyses on demand and keeps them per file until the file mutates, or until the pass ends for
 * a PassAnalysis. An analysis is any class that can be built from the file (and its path and style), or from nothing;
 * a rule asks for one through `RuleContext::getAnalysis()`. What the namespaces of the project declare outside
 * the file is one of them, and the resolver of names is built with it.
 * @internal
 */
final class Registry
{
	/** @var array<class-string, \Closure(FileNode, string, Style): object> */
	private array $factories = [];

	/** @var \WeakMap<FileNode, array{int, array<class-string, object>}>  revision and analyses of the file */
	private \WeakMap $cache;

	/** @var \WeakMap<FileNode, array<class-string, object>>  the analyses of the pass, kept over its mutations */
	private \WeakMap $passCache;


	public function __construct(NamespacedSymbols $namespacedSymbols = new NamespacedSymbols)
	{
		$this->cache = new \WeakMap;
		$this->passCache = new \WeakMap;
		$this->factories[NamespacedSymbols::class] = fn() => $namespacedSymbols;
		$this->factories[NameResolver::class] = fn(FileNode $file) => new NameResolver($file, $namespacedSymbols);
	}


	/**
	 * Registers an analysis; without a factory it is created as `new $class($file)`, or `new $class` when
	 * its constructor takes no parameter.
	 * @param  class-string  $class
	 * @param  ?\Closure(FileNode, string, Style): object  $factory  given the file, its path and the style it is written in
	 */
	public function register(string $class, ?\Closure $factory = null): void
	{
		$takesFile = new \ReflectionClass($class)->getConstructor()?->getNumberOfParameters() > 0;
		$this->factories[$class] = $factory ?? ($takesFile ? fn(FileNode $file) => new $class($file) : fn() => new $class);
	}


	/**
	 * @template T of object
	 * @param  class-string<T>  $class
	 * @return T
	 */
	public function get(FileNode $file, string $class, string $path, Style $style): object
	{
		if (!isset($this->factories[$class])) {
			self::isConstructible($class)
				|| throw new \LogicException("Analysis `$class` is not registered and cannot be built from the file.");
			$this->register($class);
		}

		if (is_subclass_of($class, PassAnalysis::class)) {
			$analyses = $this->passCache[$file] ?? [];
			$analysis = $analyses[$class] ??= $this->factories[$class]($file, $path, $style);
			$this->passCache[$file] = $analyses;

		} else {
			[$revision, $analyses] = $this->cache[$file] ?? [null, []];
			if ($revision !== $file->revision) {
				$analyses = [];
			}

			$analysis = $analyses[$class] ??= $this->factories[$class]($file, $path, $style);
			$this->cache[$file] = [$file->revision, $analyses];
		}

		if (!$analysis instanceof $class) {
			throw new \LogicException("The factory of `$class` returned `" . $analysis::class . '`.');
		}

		return $analysis;
	}


	/**
	 * The analysis, or null for one nothing registered that cannot be built from the file alone.
	 * @template T of object
	 * @param  class-string<T>  $class
	 * @return ?T
	 */
	public function find(FileNode $file, string $class, string $path, Style $style): ?object
	{
		return isset($this->factories[$class]) || self::isConstructible($class)
			? $this->get($file, $class, $path, $style)
			: null;
	}


	/**
	 * The analysis a question has already made for the file, or null where none did; it is never created here.
	 * @template T of object
	 * @param  class-string<T>  $class
	 * @return ?T
	 */
	public function findCreated(FileNode $file, string $class): ?object
	{
		$analysis = ($this->passCache[$file] ?? [])[$class] ?? ($this->cache[$file][1] ?? [])[$class] ?? null;
		return $analysis instanceof $class ? $analysis : null;
	}


	/**
	 * Whether the engine can build the analysis itself, which it does with the FileNode or without arguments.
	 * @param class-string $class
	 */
	public static function isConstructible(string $class): bool
	{
		static $known = [];
		if (isset($known[$class])) {
			return $known[$class];
		}

		$reflection = new \ReflectionClass($class);
		$constructor = $reflection->getConstructor();
		$type = ($constructor?->getParameters()[0] ?? null)?->getType();
		return $known[$class] = $reflection->isInstantiable() && (
			$constructor === null
			|| $constructor->getNumberOfParameters() === 0
			|| ($constructor->getNumberOfRequiredParameters() <= 1
				&& $type instanceof \ReflectionNamedType
				&& is_a(FileNode::class, $type->getName(), allow_string: true))
		);
	}


	/** A pass over the file begins: what the previous one computed for the whole pass is dropped. */
	public function beginPass(FileNode $file): void
	{
		unset($this->passCache[$file]);
	}


	/**
	 * Drops what an analysis of the pass computed for the file, which a change it cannot follow made stale; the next
	 * question computes it again.
	 * @param  class-string<PassAnalysis>  $class
	 */
	public function dropPassAnalysis(FileNode $file, string $class): void
	{
		$analyses = $this->passCache[$file] ?? [];
		unset($analyses[$class]);
		$this->passCache[$file] = $analyses;
	}


	/**
	 * The passes over the file are over: what was computed for it is dropped now, and not with the tree, which is cyclic
	 * and lives on until the collector runs.
	 */
	public function endFile(FileNode $file): void
	{
		unset($this->cache[$file], $this->passCache[$file]);
	}
}
