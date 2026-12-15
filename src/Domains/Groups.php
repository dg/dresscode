<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Domains;

use DressCode\{ConfigurationException, Domain, Value};
use function count, is_array;


/**
 * Groups of names that belong together, `[[@param, @return], [@throws]]`, each name in one group at most. A list
 * replaces the one below it.
 */
final readonly class Groups extends Domain
{
	public function __construct(
		/** what one group takes */
		public Names $names = new Names(empty: false),
	) {
	}


	public function toArray(): array
	{
		return [
			'kind' => 'groups',
			'names' => $this->names->toArray(),
		];
	}


	public function describe(): string
	{
		return 'a list of groups, each ' . $this->names->describe();
	}


	protected function normalize(mixed $raw, string $path, bool $keep): Value
	{
		if (!is_array($raw) || !array_is_list($raw)) {
			self::refuse($raw, $path, [$this->describe()], $keep);
		} elseif (count(array_keys($raw, self::Spread, strict: true)) > 1) {
			self::refuse($raw, $path, [$this->describe()], $keep, '`...` standing for the list below it once only');
		}

		$groups = [];
		foreach ($raw as $group) {
			if ($group === self::Spread) {
				$groups[] = $group;
				continue;
			}

			$names = $this->names->accept($group, $path)->getNames();
			if (in_array(self::Spread, $names, true)) {
				self::refuse($group, $path, [$this->describe()], $keep, '`...` standing for whole groups, beside them');
			}

			$groups[] = $names;
		}

		self::checkUnique($groups, $path);
		return new Value($this, $groups, $raw);
	}


	public function merge(Value $below, Value $above, string $path = ''): Value
	{
		/** @var list<list<string>|string> $groups */
		$groups = $above->content ?? [];
		$at = array_search(self::Spread, $groups, strict: true);
		if ($at === false) {
			return $above;
		}

		array_splice($groups, $at, 1, $below->isKept() ? [] : $below->getGroups());
		self::checkUnique($groups, $path);
		return new Value($this, $groups, $above->raw, $above->origin);
	}


	/**
	 * @param  list<list<string>|string>  $groups
	 * @throws ConfigurationException  where a name stands in two groups
	 */
	private static function checkUnique(array $groups, string $path): void
	{
		$names = array_merge(...array_filter($groups, is_array(...)));
		$twice = array_diff_key($names, array_unique($names));
		if ($twice !== []) {
			throw new ConfigurationException("Key `$path` gives `" . reset($twice) . '` in two groups; write it in one.');
		}
	}
}
