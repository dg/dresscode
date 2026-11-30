<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode;

use PhpSyntax;


/**
 * How the code of a project is written: the unit of indentation, the line ending, the width of a tab, the
 * widest line, the shape of the imports and the kinds of construct spread for the width of their line. PhpSyntax
 * measures and writes whitespace with the first three, which `toPhpSyntax()` hands over; the widest line and the
 * kinds are for the rules that break or report long lines, and the imports for a rule adding one.
 */
final readonly class Style
{
	private PhpSyntax\Style $phpSyntax;


	public function __construct(
		public string $indent = "\t",
		public string $lineEnding = "\n",
		public int $tabWidth = 4,
		/** the widest line as the reader sees it, a tab counting to its next stop; null for none */
		public ?int $maxLineLength = null,
		public ImportStyle $imports = new ImportStyle,
		public LineSplits $lineSplits = new LineSplits,
	) {
		$this->phpSyntax = new PhpSyntax\Style($indent, $lineEnding, $tabWidth);
	}


	/** Returns the prevailing line ending of the code; `"\n"` when there is none or the counts are equal. */
	public static function detectLineEnding(string $code): string
	{
		return PhpSyntax\Style::detectLineEnding($code);
	}


	/** Returns the prevailing unit of indentation of the code, a tab or two or four spaces; a tab when the counts are equal. */
	public static function detectIndent(string $code): string
	{
		$tabs = $twos = $fours = 0;
		foreach (explode("\n", $code) as $line) {
			$width = strspn($line, ' ');
			if (($line[0] ?? '') === "\t") {
				$tabs++;
			} elseif ($width > 0 && $width % 2 === 0 && !ctype_space($line[$width] ?? ' ')) {
				$width % 4 === 0 ? $fours++ : $twos++;
			}
		}

		return match (true) {
			$tabs >= $twos + $fours => "\t",
			$twos * 2 > $fours => '  ',
			default => '    ',
		};
	}


	public function withIndent(string $indent): self
	{
		return new self($indent, $this->lineEnding, $this->tabWidth, $this->maxLineLength, $this->imports, $this->lineSplits);
	}


	public function withLineEnding(string $lineEnding): self
	{
		return new self($this->indent, $lineEnding, $this->tabWidth, $this->maxLineLength, $this->imports, $this->lineSplits);
	}


	public function withImports(ImportStyle $imports): self
	{
		return new self($this->indent, $this->lineEnding, $this->tabWidth, $this->maxLineLength, $imports, $this->lineSplits);
	}


	public function withLineSplits(LineSplits $lineSplits): self
	{
		return new self($this->indent, $this->lineEnding, $this->tabWidth, $this->maxLineLength, $this->imports, $lineSplits);
	}


	/** Returns the indentation repeated for the level. */
	public function getIndentation(int $level): string
	{
		return str_repeat($this->indent, $level);
	}


	/** The style PhpSyntax measures and writes whitespace with. */
	public function toPhpSyntax(): PhpSyntax\Style
	{
		return $this->phpSyntax;
	}
}
