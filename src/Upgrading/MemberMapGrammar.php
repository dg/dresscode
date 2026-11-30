<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Upgrading;

use DressCode\Config\Layer;
use DressCode\Values;
use Nette\Neon\{Entity, Neon};
use Nette\Schema\{Context, Expect, Schema};
use Nette\Schema\Elements\{AnyOf, Type};
use function is_bool, is_float, is_int, is_string;


/**
 * The grammar of the maps of members, so that every rule fed with one reads a key, a value written as code and a
 * withdrawn entry the same way.
 */
final class MemberMapGrammar
{
	/** The value by which a later layer of the configuration withdraws an entry of an earlier one. */
	public const Keep = 'keep';

	/** The value of replacedCalls by which a call that does nothing is taken away with its statement. */
	public const Removed = 'removed';

	/** the paths of the maps of `upgrading.api` */
	public const ReplacedClasses = 'upgrading.api.replacedClasses';
	public const ReplacedFunctions = 'upgrading.api.replacedFunctions';
	public const ReplacedMembers = 'upgrading.api.replacedMembers';
	public const ReplacedCalls = 'upgrading.api.replacedCalls';
	public const ForbiddenClasses = 'upgrading.api.forbiddenClasses';
	public const ForbiddenFunctions = 'upgrading.api.forbiddenFunctions';
	public const ForbiddenConstants = 'upgrading.api.forbiddenConstants';
	public const ForbiddenMembers = 'upgrading.api.forbiddenMembers';
	public const AttributeForAnnotation = 'upgrading.api.attributeForAnnotation';
	public const AttributeForMember = 'upgrading.api.attributeForMember';


	/**
	 * A map of members, `Class::name`, `Class::name()`, `Class::$name` or `Class::name($argument, ...)`, and where
	 * `$convertFunction` is given of functions too, `name($argument, ...)`, to values of the given schema; a key that
	 * does not read as one is an error of the configuration, and so is a value a convert closure throws for, the same
	 * closure the rule converts it with.
	 * @param  ?\Closure(mixed, MemberPattern): mixed  $convert
	 * @param  ?\Closure(mixed, FunctionPattern): mixed  $convertFunction
	 */
	public static function createMapSchema(
		Schema $value,
		string $description,
		?\Closure $convert = null,
		?\Closure $convertFunction = null,
	): Type
	{
		return Expect::arrayOf(Expect::anyOf(self::Keep, $value), Expect::string())
			->description($description)
			->transform(function (array $map, Context $context) use ($convert, $convertFunction): array {
				foreach ($map as $key => $item) {
					try {
						if ($convertFunction !== null && self::isFunctionKey((string) $key)) {
							$pattern = FunctionPattern::fromKey((string) $key);
							if ($item !== self::Keep) {
								$convertFunction($item, $pattern);
							}

							continue;
						}

						$pattern = MemberPattern::fromKey((string) $key);
						if ($convert !== null && $item !== self::Keep) {
							$convert($item, $pattern);
						}
					} catch (\InvalidArgumentException $e) {
						$context->addError($e->getMessage(), 'dresscode.memberMap');
					}
				}

				return $map;
			});
	}


	/** Whether a key of a map names a function, `name($argument, ...)`, and not a member of a class. */
	public static function isFunctionKey(string $key): bool
	{
		return !preg_match('~::|->~', $key);
	}


	/**
	 * A value written as code: a string holding PHP, or what NEON reads as an entity, `isPaid()`, `get($name)`,
	 * whose arguments are read the way NEON gives them. `$name`, `...$args` and `...` are placeholders, a number,
	 * true, false and null themselves, `Class::NAME` a constant of a class, a nested entity a call, and any other
	 * string a string, whether quoted or not, so `hasMode(debug)` is `hasMode('debug')`. Whatever that cannot say,
	 * a global constant or an operator, is written as a string holding the whole code.
	 */
	public static function createCodeSchema(): AnyOf
	{
		return Expect::anyOf(Expect::string(), Expect::type(Entity::class))
			->transform(function (string|Entity $value, Context $context): string {
				try {
					return is_string($value) ? $value : self::printEntity($value);
				} catch (\InvalidArgumentException $e) {
					$context->addError($e->getMessage(), 'dresscode.codeEntity');
					return '';
				}
			});
	}


	/** @throws \InvalidArgumentException  for an entity holding what is no code */
	private static function printEntity(Entity $entity): string
	{
		if (!is_string($entity->value) || $entity->value === Neon::Chain) {
			throw new \InvalidArgumentException('A value written as code is one call; a chain of them must be written as a string holding the whole code.');
		}

		$arguments = [];
		foreach ($entity->attributes as $name => $argument) {
			$arguments[] = (is_string($name) ? "$name: " : '') . match (true) {
				$argument instanceof Entity => self::printEntity($argument),
				is_string($argument) => preg_match('~^(\.\.\.(\$\w+)?|\$\w+|\\\\?\w+(\\\\\w+)*::\w+)$~D', $argument)
					? $argument
					: "'" . addcslashes($argument, "'\\") . "'",
				$argument === null, is_bool($argument), is_int($argument), is_float($argument)
					=> strtolower(var_export($argument, return: true)),
				default => throw new \InvalidArgumentException("The code `$entity->value(...)` holds an argument that is no code, `" . get_debug_type($argument) . '`; it must be written as a string holding the whole code.'),
			};
		}

		return $entity->value . '(' . implode(', ', $arguments) . ')';
	}


	/**
	 * The classes replacedClasses replaces, each by the end of its chain of replacements, the way a run would get there
	 * pass by pass.
	 * @return array<string, array{string, ?Layer}>  lowercased replaced class => the class written instead, fully qualified,
	 * and the section of the upgrading data that laid the last step of the chain
	 */
	public static function readReplacedClasses(Values $values): array
	{
		$steps = [];
		foreach ($values->readMap(self::ReplacedClasses) as $old => $new) {
			$steps[strtolower(ltrim((string) $old, '\\'))] = [
				ltrim($new, '\\'),
				$values->getEntryOrigin(self::ReplacedClasses, (string) $old),
			];
		}

		$ends = [];
		foreach (array_keys($steps) as $old) {
			$ends[$old] = self::findEnd($steps, $old);
		}

		return $ends;
	}


	/**
	 * The last step of the chain of replacements the class starts, or its first step where the chain goes round in a circle.
	 * @param  array<string, array{string, ?Layer}>  $steps
	 * @return array{string, ?Layer}
	 */
	private static function findEnd(array $steps, string $old): array
	{
		$seen = [$old => true];
		$end = $steps[$old];
		while (isset($steps[$next = strtolower($end[0])])) {
			if (isset($seen[$next])) {
				return $steps[$old]; // a circle, which the lint of the data reports
			}

			$seen[$next] = true;
			$end = $steps[$next];
		}

		return $end;
	}
}
