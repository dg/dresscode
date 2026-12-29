<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Rules\Namespaces;

use DressCode\Analyses\PhpDoc;
use DressCode\RuleContext;
use DressCode\Rules\NodeHelpers;
use PHPStan\PhpDocParser\Ast\{Attribute, Node as PhpDocAstNode};
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\Doctrine\{DoctrineAnnotation, DoctrineArgument, DoctrineArrayItem};
use PHPStan\PhpDocParser\Ast\PhpDoc\{GenericTagValueNode, PhpDocNode, PhpDocTagNode, PhpDocTextNode};
use PHPStan\PhpDocParser\Ast\Type\{ArrayShapeItemNode, IdentifierTypeNode, ObjectShapeItemNode, UnionTypeNode};
use PHPStan\PhpDocParser\Lexer\Lexer;
use PhpSyntax\Analyses\NameResolver;
use PhpSyntax\{Lexer as CodeLexer, NameForm, SymbolKind, Token, Trivia};
use PhpSyntax\Nodes\{FileNode, NameNode, UseItemNode};
use PhpSyntax\Nodes\Scalar\{BooleanNode, NullNode};
use PhpSyntax\Nodes\Statement\{NamespaceNode, UseNode};
use function count, in_array, is_array, is_string, strlen;


/**
 * What the rules of names share: the references of the names of a namespace with the form each is written in, the
 * class names its doc comments write and the imports.
 * @internal
 */
final class NameReferences
{
	/** a qualified name without its leading backslash */
	public const NamePattern = '[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*';
	private const ClassPattern = '\\\\?' . self::NamePattern;


	/**
	 * The references of global names in the namespace and how each is written: imported, fully qualified, or bare, a
	 * function or a constant reached by the fallback at run time; by kind and name.
	 * @return array<string, array<string, list<array{NameNode, string, string}>>>  name of the kind => key of the
	 *   global name => name, form and global name
	 */
	public static function collectGlobalUses(NamespaceNode $scope, NameResolver $resolver): array
	{
		$uses = [];
		foreach ($scope->find(NameNode::class) as $name) {
			if (!$name->isReference()) {
				continue;
			}

			$kind = $name->symbolKind;
			$global = $resolver->resolve($name);
			if (
				str_contains($global, '\\')
				|| ($kind === SymbolKind::Constant && self::isValue($global))
			) {
				continue;
			}

			// an unqualified class reaches the global namespace only through an import, a function or a constant also bare
			$form = match (true) {
				$name->form === NameForm::FullyQualified => QualificationPolicy::Backslashed,
				$name->form !== NameForm::Unqualified => null,
				$kind === SymbolKind::ClassLike,
				isset($resolver->getImports($kind, $name)[self::toKey($kind, $name->text)]) => QualificationPolicy::Imported,
				default => QualificationPolicy::Bare,
			};
			if ($form !== null) {
				$uses[$kind->name][self::toKey($kind, $global)][] = [$name, $form, $global];
			}
		}

		return $uses;
	}


	/**
	 * The imports of global names in the namespace block, by kind and name.
	 * @return array<string, array<string, list<array{UseNode, UseItemNode}>>>
	 */
	public static function collectGlobalImports(NamespaceNode $scope): array
	{
		$imports = [];
		foreach ($scope->statements->getItems() as $statement) {
			if (!$statement instanceof UseNode) {
				continue;
			}

			foreach ($statement->items->getItems() as $item) {
				if (!str_contains($item->fullName, '\\')) {
					$imports[$item->symbolKind->name][self::toKey($item->symbolKind, $item->fullName)][] = [$statement, $item];
				}
			}
		}

		return $imports;
	}


	/**
	 * What each unqualified class name of the namespace resolves to, and what the first part of each qualified name
	 * and of each class name its doc comments write does, all of which an import of a global class of that name would
	 * redirect.
	 * @return array<string, array<string, true>>  lowercased short name => lowercased resolved names
	 */
	public static function collectClassTargets(NamespaceNode $scope, NameResolver $resolver, PhpDoc $phpDoc): array
	{
		$targets = self::collectDocClassTargets($scope, $resolver, $phpDoc);
		foreach ($scope->find(NameNode::class) as $name) {
			if (!$name->isReference()) {
				continue;
			} elseif ($name->symbolKind === SymbolKind::ClassLike && $name->form === NameForm::Unqualified) {
				$targets[strtolower($name->text)][strtolower($resolver->resolveClass($name))] = true;
			} elseif ($name->form === NameForm::Qualified) {
				$targets[strtolower($name->parts[0])][strtolower(self::resolvePrefix($resolver, $name))] = true;
			}
		}

		return $targets;
	}


	/**
	 * What the first part of each class name the doc comments of the scope write resolves to, which an import of
	 * that name would redirect as it would a name of the code.
	 * @return array<string, array<string, true>>  lowercased short name => lowercased resolved names
	 */
	public static function collectDocClassTargets(FileNode|NamespaceNode $scope, NameResolver $resolver, PhpDoc $phpDoc): array
	{
		$targets = [];
		foreach (self::collectDocClassNames($scope, $phpDoc) as $docName) {
			$name = NameNode::tryFromText(explode('\\', $docName)[0]);
			if ($name !== null && !$name->isKeyword()) {
				$targets[strtolower($name->text)][strtolower($resolver->resolveClass($name, $scope))] = true;
			}
		}

		return $targets;
	}


	/**
	 * The class names the doc comments of the scope write the way an import reaches them: in a type, in a class
	 * constant, as the name of an annotation and as the target of a tag or of an inline tag.
	 * @return list<string>
	 */
	public static function collectDocClassNames(FileNode|NamespaceNode $scope, PhpDoc $phpDoc): array
	{
		$names = [];
		foreach ([...$scope->getLeadingComments(), ...$scope->getInnerComments(), ...$scope->getTrailingComments()] as $trivia) {
			if ($trivia->is(Trivia::DocComment)) {
				foreach (self::collectIdentifiers($phpDoc->parse($trivia)) as $identifier) {
					if ($identifier !== '' && $identifier[0] !== '\\' && $identifier[0] !== '$') {
						$names[] = $identifier;
					}
				}
			}
		}

		return $names;
	}


	/** @return list<string> */
	private static function collectIdentifiers(PhpDocAstNode $node): array
	{
		$result = [];
		if ($node instanceof IdentifierTypeNode) {
			$result[] = $node->name;
		} elseif ($node instanceof ConstFetchNode && $node->className !== '') {
			// `Shape::TYPE_*` as a type or a constant as the argument of an annotation
			$result[] = $node->className;
		} elseif ($node instanceof GenericTagValueNode) {
			// a tag the parser knows no type for, such as `@see Foo::bar()`; the target is the first word
			$result = self::findReferences($node->value, target: true);
		} elseif ($node instanceof PhpDocTextNode) {
			$result = self::findReferences($node->text, target: false);
		} elseif (
			($node instanceof PhpDocTagNode || $node instanceof DoctrineAnnotation)
			&& preg_match('~^@([A-Z]|.*\\\\)~', $node->name)
		) {
			// an annotation such as `@DB\Entity`, `@Endpoint` or `@Index` nested in another, unlike `@param` or `@phpstan-return`
			$result[] = substr($node->name, 1);
		}

		foreach (get_object_vars($node) as $property => $value) {
			if ($property === 'description' && is_string($value)) {
				// the description of a tag the parser knows, such as `@param int $x {@see Foo}`
				$result = [...$result, ...self::findReferences($value, target: false)];
			}

			foreach (is_array($value) ? $value : [$value] as $child) {
				if ($child instanceof PhpDocAstNode) {
					$result = [...$result, ...self::collectIdentifiers($child)];
				}
			}
		}

		return $result;
	}


	/**
	 * The names a piece of a doc comment the parser left as text refers to: the target of every inline tag
	 * (`{@link Foo}`) and, when the piece is the value of a tag, the word it starts with. A member behind
	 * `::` and the parentheses of a method are cut off, so that `Foo::bar()` counts as a use of `Foo`.
	 * @return list<string>
	 */
	private static function findReferences(string $text, bool $target): array
	{
		$name = self::ClassPattern;
		$result = [];
		if ($target && preg_match("~^$name~", $text, $m)) {
			$result[] = $m[0];
		}

		preg_match_all("~\\{@\\w+\\s+($name)~", $text, $matches);
		return [...$result, ...$matches[1]];
	}


	/**
	 * The indexes of the tokens of a doc comment that name a class: in a type, in a class constant, as the target of
	 * a tag the parser knows no type for, `@see Foo::bar()`, and of every inline tag, `{@link Foo}`; each with the
	 * indexes of the other names of the union type it stands in.
	 * @param  list<array{string, int, int}>  $tokens
	 * @return array<int, list<int>>
	 */
	public static function findDocNames(PhpDocNode $tree, array $tokens): array
	{
		$type = fn(int $index) => $tokens[$index][Lexer::TYPE_OFFSET] ?? null;
		// the target of a tag stands after it on the same line
		$target = fn(int $tag) => $type($tag + 1) === Lexer::TOKEN_HORIZONTAL_WS ? $tag + 2 : -1;
		// a type in parentheses starts at the opening one
		$start = function (PhpDocAstNode $node) use ($type): int {
			$index = $node->getAttribute(Attribute::START_INDEX);
			while (in_array($type($index), [Lexer::TOKEN_OPEN_PARENTHESES, Lexer::TOKEN_HORIZONTAL_WS], true)) {
				$index++;
			}

			return $index;
		};
		$indexes = $unions = [];
		$walk = function (PhpDocAstNode $node) use (&$walk, &$indexes, &$unions, $target, $start): void {
			if ($node instanceof IdentifierTypeNode || ($node instanceof ConstFetchNode && $node->className !== '')) {
				$indexes[] = $start($node);
			} elseif ($node instanceof PhpDocTagNode && $node->value instanceof GenericTagValueNode) {
				$indexes[] = $target($node->getAttribute(Attribute::START_INDEX));
			} elseif ($node instanceof UnionTypeNode) {
				$names = array_map(
					$start,
					array_filter($node->types, fn($type) => $type instanceof IdentifierTypeNode),
				);
				foreach ($names as $name) {
					$unions[$name] = array_values(array_diff($names, [$name]));
				}
			}

			foreach (get_object_vars($node) as $value) {
				foreach (is_array($value) ? $value : [$value] as $child) {
					// the key of a shape and of a Doctrine argument or array item is a name, not a type
					if (
						$child instanceof PhpDocAstNode
						&& !(($node instanceof ArrayShapeItemNode || $node instanceof ObjectShapeItemNode) && $child === $node->keyName)
						&& !(($node instanceof DoctrineArgument || $node instanceof DoctrineArrayItem)
							&& $child === $node->key
							&& $child instanceof IdentifierTypeNode)
					) {
						$walk($child);
					}
				}
			}
		};
		$walk($tree);

		foreach ($tokens as $index => $token) {
			if ($token[Lexer::TYPE_OFFSET] === Lexer::TOKEN_OPEN_CURLY_BRACKET && $type($index + 1) === Lexer::TOKEN_PHPDOC_TAG) {
				$indexes[] = $target($index + 1);
			}
		}

		$isName = fn(int $index) => $type($index) === Lexer::TOKEN_IDENTIFIER
			&& preg_match('~^' . self::ClassPattern . '$~D', $tokens[$index][Lexer::VALUE_OFFSET]);
		$result = [];
		foreach (array_filter(array_unique($indexes), $isName) as $index) {
			$result[$index] = array_values(array_filter($unions[$index] ?? [], $isName));
		}

		return $result;
	}


	/** What the first part of a qualified name stands for, which the class imports decide whatever the name is of. */
	public static function resolvePrefix(NameResolver $resolver, NameNode $name): string
	{
		$resolved = $resolver->resolve($name);
		return substr($resolved, 0, strlen($resolved) - strlen($name->text) + strlen($name->parts[0]));
	}


	/**
	 * Whether the text written in place of the name is read as a name reaching what it spells: a keyword is not (`match`),
	 * nor is `Enum` before a word (`use Enum as Base`), `Namespace\Foo` is a name relative to the namespace, and `true`
	 * in place of a constant is a value.
	 */
	public static function isReadAsName(string $text, NameNode $place): bool
	{
		$next = $place->token->getNext();
		$tokens = new CodeLexer()->tokenize("<?php $text $next?->text", withPositions: false);
		return $tokens[0]->is([Token::Identifier, Token::NameQualified])
			&& ($place->isDeclaration() || $place->symbolKind !== SymbolKind::Constant || !self::isValue($text));
	}


	/** Whether the bare name of a constant is read as `true`, `false` or `null`. */
	private static function isValue(string $name): bool
	{
		return in_array(strtolower($name), ['true', 'false', 'null'], true);
	}


	/** How a report names a symbol of the global namespace. */
	public static function describe(SymbolKind $kind, string $global): string
	{
		return match ($kind) {
			SymbolKind::Function => "Global function `$global()`",
			SymbolKind::Constant => "Global constant `$global`",
			SymbolKind::ClassLike => "Global class `$global`",
		};
	}


	/**
	 * The aliases the code of the scope uses: the first part of every name it writes unqualified or qualified.
	 * @return array<string, array<string, true>>  the name of the kind => the key of the alias => used
	 */
	public static function collectAliasUsages(FileNode|NamespaceNode $scope): array
	{
		$used = [SymbolKind::ClassLike->name => [], SymbolKind::Function->name => [], SymbolKind::Constant->name => []];
		foreach ($scope->find(NameNode::class) as $name) {
			if (
				$name->isDeclaration()
				|| $name->form === NameForm::FullyQualified
				|| $name->form === NameForm::Relative
				|| ($scope instanceof FileNode && $name->findAncestor(NamespaceNode::class))
			) {
				continue;
			}

			$parts = $name->parts;
			$kind = count($parts) > 1 ? SymbolKind::ClassLike : $name->symbolKind;
			$used[$kind->name][self::toKey($kind, $parts[0])] = true;
		}

		// an import can give the name `true` to a constant
		foreach ([...$scope->find(BooleanNode::class), ...$scope->find(NullNode::class)] as $value) {
			$used[SymbolKind::Constant->name][$value->token->text] = true;
		}

		return $used;
	}


	/**
	 * The aliases of classes the doc comments of the scope use.
	 * @return array<string, true>  lowercased alias => used
	 */
	public static function collectDocAliasUsages(FileNode|NamespaceNode $scope, PhpDoc $phpDoc): array
	{
		$used = [];
		foreach (self::collectDocClassNames($scope, $phpDoc) as $name) {
			$used[strtolower(explode('\\', $name)[0])] = true;
		}

		return $used;
	}


	/**
	 * Removes the imports of the aliases a qualification has written out, where neither the code nor a doc comment
	 * uses them any more, each reported under the decision of the qualification.
	 * @param  array<string, array<string, true>>  $aliases  the name of the kind => the key of the alias
	 */
	public static function removeUnusedImports(FileNode|NamespaceNode $scope, array $aliases, string $decision, RuleContext $context): void
	{
		$used = self::collectAliasUsages($scope);
		$used[SymbolKind::ClassLike->name] += self::collectDocAliasUsages($scope, $context->getAnalysis(PhpDoc::class));
		foreach ($scope->statements->getItems() as $stmt) {
			foreach ($stmt instanceof UseNode ? $stmt->items->getItems() : [] as $item) {
				$alias = $item->alias === null ? $item->name->shortName : $item->alias->text;
				$key = self::toKey($item->symbolKind, $alias);
				if (
					isset($aliases[$item->symbolKind->name][$key])
					&& !isset($used[$item->symbolKind->name][$key])
					&& $context->report(
						$item,
						'The import of `' . ($item->symbolKind === SymbolKind::Function ? "$alias()" : $alias) . '` is unused.',
						decision: $decision,
					)
				) {
					NodeHelpers::removeMergingGaps($item, $context->style->lineEnding);
				}
			}
		}
	}


	/** The key a name is looked up by: a constant is case-sensitive, a class and a function are not. */
	public static function toKey(SymbolKind $kind, string $name): string
	{
		return $kind === SymbolKind::Constant ? $name : strtolower($name);
	}
}
