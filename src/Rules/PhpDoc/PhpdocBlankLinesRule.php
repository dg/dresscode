<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Rules\PhpDoc;

use DressCode\{Decision, DecisionKind, NodeRule, RuleContext, RuleInfo, Stage, Values};
use DressCode\Domains\{Count, Groups, Names, Words};
use PhpSyntax\{Node, Token};
use function count, strlen;


/**
 * The blank lines of a doc comment: none after its `/**` or before its `*` + `/` and at most one in a row inside,
 * a count of them between the description and the first annotation, and one between two annotations that do not
 * belong together; those of one name or of one group stand right below each other. The gap above an annotation is
 * left alone where a paragraph of its own stands in it.
 */
#[RuleInfo(Stage::Finishing, modifiesComments: true)]
final class PhpdocBlankLinesRule extends NodeRule
{
	private const Edges = 'phpdoc.blankLines';
	private const AfterDescription = 'blankLines.afterPhpdocDescription';
	private const BetweenGroups = 'blankLines.betweenAnnotationGroups';
	private const AnnotationGroups = 'blankLines.annotationGroups';

	private bool $trimmed = false;

	/** @var array<string, array{int, ?int}>  decision => the range of blank lines */
	private array $counts = [];

	/** @var array<string, int>  annotation => the group it belongs to */
	private array $groups = [];


	public static function getDecisions(): array
	{
		return [
			new Decision(
				self::Edges,
				new Words(['trimmed' => 'none at the start or the end, at most one in a row inside']),
				'The blank lines inside a doc comment',
			),
			new Decision(
				self::AfterDescription,
				new Count(max: 1),
				'Between the description of a doc comment and its first annotation',
			),
			new Decision(
				self::BetweenGroups,
				new Count(max: 1),
				'Between two annotations of a doc comment that differ in name and share no group',
			),
			new Decision(
				self::AnnotationGroups,
				new Groups(new Names(empty: false, annotations: true)),
				'Annotations that stand right below each other though they differ in name',
				kind: DecisionKind::Parameter,
				default: [],
			),
		];
	}


	public function configure(Values $values): void
	{
		$this->trimmed = !$values->isKept(self::Edges);
		foreach ([self::AfterDescription, self::BetweenGroups] as $decision) {
			$range = $values->find($decision)?->getCountRange();
			if ($range !== null) {
				$this->counts[$decision] = $range;
			}
		}

		foreach ($values->get(self::AnnotationGroups)->getGroups() as $i => $names) {
			$this->groups += array_fill_keys($names, $i);
		}
	}


	public function getVisitedNodes(): array
	{
		return [Token::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if (!$node instanceof Token || !$node->hasComment()) {
			return;
		}

		foreach ($node->getDocComments() as $trivia) {
			$text = $trivia->text;
			$gaps = $this->counts === [] ? [] : $this->findWrongGaps($text);
			$accepted = array_filter($gaps, fn(array $gap) => $context->report(
				$node,
				$gap['message'],
				decision: $gap['decision'],
				trivia: $trivia,
				lineInTrivia: $gap['line'],
			));
			if ($accepted !== []) {
				$text = self::writeGaps($text, $accepted);
			}

			[$trimmed, $atEdges] = $this->trimmed ? self::trim($text) : [$text, false];
			if (
				$trimmed !== $text
				&& $context->report(
					$node,
					$atEdges
						? 'Expected no blank line at the start or the end of the doc comment.'
						: 'Expected at most one blank line in a row in the doc comment.',
					decision: self::Edges,
					trivia: $trivia,
				)
			) {
				$text = $trimmed;
			}

			if ($text !== $trivia->text) {
				$node->replaceTrivia($trivia, $trivia->withText($text));
			}
		}
	}


	/**
	 * The gaps above annotations whose count of blank lines is not the one decided: the line of the annotation, how
	 * many blank lines stand above it and how many belong there.
	 * @return list<array{line: int, found: int, expected: int, decision: string, message: string}>
	 */
	private function findWrongGaps(string $text): array
	{
		if (!str_contains($text, '@') || !str_contains($text, "\n")) {
			return [];
		}

		$gaps = [];
		$previous = $last = null;
		$fenced = $interrupted = false;
		foreach (self::readLines($text) as $i => $line) {
			if (trim($line) === '') {
				continue;
			}

			if (str_starts_with(ltrim($line), '```')) {
				$fenced = !$fenced;
			}

			// what is indented more belongs to the annotation above it
			$name = !$fenced && preg_match('~^[ \t]?(@[\w\\\\-]+)~', $line, $m) ? $m[1] : null;
			$found = $last === null ? 0 : $i - $last - 1;
			if ($name === null) {
				$interrupted = $interrupted || ($previous !== null && $found > 0);
			} else {
				$decision = $previous === null ? self::AfterDescription : self::BetweenGroups;
				$range = $this->counts[$decision] ?? null;
				if ($range !== null && $last !== null && !$interrupted) {
					[$min, $max] = $previous !== null && $this->belongTogether($previous, $name) ? [0, 0] : $range;
					$expected = max($min, min($found, $max ?? $found));
					if ($expected !== $found) {
						$amount = match (true) {
							$expected === 0 => 'no',
							$found === 0 => 'a',
							default => 'at most one',
						};
						$gaps[] = [
							'line' => $i,
							'found' => $found,
							'expected' => $expected,
							'decision' => $decision,
							'message' => "Expected $amount blank line before `$name` in the doc comment.",
						];
					}
				}

				$previous = $name;
				$interrupted = false;
			}

			$last = $i;
		}

		return $gaps;
	}


	private function belongTogether(string $first, string $second): bool
	{
		return $first === $second
			|| (isset($this->groups[$first], $this->groups[$second]) && $this->groups[$first] === $this->groups[$second]);
	}


	/**
	 * The lines of a doc comment without the stars and the delimiters; a line without a star is indented, so that no
	 * annotation is looked for on it.
	 * @return list<string>
	 */
	private static function readLines(string $text): array
	{
		$lines = explode("\n", rtrim(substr($text, 0, -2), '*'));
		foreach ($lines as $i => $line) {
			$line = ltrim($line);
			$lines[$i] = match (true) {
				$i === 0 => substr($line, 3),
				str_starts_with($line, '*') => substr($line, 1),
				default => "\t\t$line",
			};
		}

		return $lines;
	}


	/** @param  array<array{line: int, found: int, expected: int}>  $gaps */
	private static function writeGaps(string $text, array $gaps): string
	{
		$eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
		$lines = explode("\n", str_replace("\r\n", "\n", $text));
		foreach (array_reverse($gaps) as ['line' => $line, 'found' => $found, 'expected' => $expected]) {
			$indent = substr($lines[$line], 0, strlen($lines[$line]) - strlen(ltrim($lines[$line])));
			array_splice($lines, $line - $found, $found, array_fill(0, $expected, $indent . '*'));
		}

		return implode($eol, $lines);
	}


	/** @return array{string, bool}  the text, and whether a blank line stood at its start or its end */
	private static function trim(string $text): array
	{
		$eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
		$lines = explode("\n", str_replace("\r\n", "\n", $text));
		if (count($lines) < 3) {
			return [$text, false];
		}

		$first = array_shift($lines);
		$last = array_pop($lines);
		// a line of the delimiter that holds text too is no edge
		$startsApart = rtrim($first) === '/**';
		$endsApart = trim($last, " \t*") === '/';
		$start = 0;
		while ($startsApart && $start < count($lines) && self::isBlank($lines[$start])) {
			$start++;
		}

		$end = count($lines);
		while ($endsApart && $end > $start && self::isBlank($lines[$end - 1])) {
			$end--;
		}

		$middle = [];
		$blank = false;
		foreach (array_slice($lines, $start, $end - $start) as $line) {
			$isBlank = self::isBlank($line);
			if (!$isBlank || !$blank) {
				$middle[] = $line;
			}

			$blank = $isBlank;
		}

		return [implode($eol, [$first, ...$middle, $last]), $start > 0 || $end < count($lines)];
	}


	private static function isBlank(string $line): bool
	{
		return preg_match('~^[ \t]*\*?[ \t]*$~D', $line) === 1;
	}
}
