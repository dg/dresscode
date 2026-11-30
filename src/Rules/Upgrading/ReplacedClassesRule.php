<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Rules\Upgrading;

use DressCode\Analyses\{MemberAccess, MemberKind, PhpDoc, Types};
use DressCode\{CodeWriter, NodeRule, RuleContext, RuleInfo, Stage, Values};
use DressCode\Config\Layer;
use DressCode\Upgrading\{MemberMap, MemberMapGrammar};
use PhpSyntax\Analyses\NameResolver;
use PhpSyntax\{Node, Token};
use PhpSyntax\Nodes\Expression\{ClassConstantFetchNode, StaticMethodCallNode, StaticPropertyFetchNode};
use PhpSyntax\Nodes\{FileNode, NameNode};
use PhpSyntax\Nodes\Statement\NamespaceNode;


/**
 * A tool for replacing a class across a codebase: the project, or a library it stands on, maps a class, interface or
 * enum to the one it wants written instead, and the rule rewrites every reference, an import, a type, an instantiation,
 * a static access, an attribute, a type or a reference in a doc comment, importing the new name the way the scope
 * imports; a class a comment only mentions in its text is left as it is. The fix changes exactly what the map asked
 * for, and is risky only where `::class` of the name is data, compared or a key of an array: it is the name as
 * written, which the alias of the old class does not change. Where the run has the types of the code, a class the
 * project does not have is reported and not written.
 *
 * Where the run has the types, the class of an access to a member `forbiddenMembers` names stays as it is, its import
 * with it: such a member has no place in the class written instead, so writing that class there would name a member it
 * never had. The ban is the only thing said of the access; every other reference of the class is rewritten as usual.
 */
#[RuleInfo(
	Stage::Structure,
	modifiesComments: true,
	decisions: ['upgrading.packages', 'upgrading.api.replacedClasses'],
	reads: [MemberMapGrammar::ForbiddenMembers, MemberMapGrammar::AttributeForAnnotation],
	analyses: [PhpDoc::class, Types::class, NameResolver::class],
)]
final class ReplacedClassesRule extends NodeRule
{
	public const Map = MemberMapGrammar::ReplacedClasses;

	/**
	 * @var array<string, array{string, ?Layer}>  lowercased replaced name => the name written instead, the end of a chain
	 * of replacements, both fully qualified, and the section of the upgrading data that laid its last step
	 */
	private array $classes = [];

	/** @var MemberMap<mixed> */
	private MemberMap $forbiddenMembers;

	private AnnotationMap $annotations;


	public function configure(Values $values): void
	{
		$steps = [];
		foreach ($values->readMap(self::Map) as $old => $new) {
			$steps[strtolower(ltrim((string) $old, '\\'))] = [ltrim($new, '\\'), $values->getEntryOrigin(self::Map, (string) $old)];
		}

		$this->classes = [];
		foreach (array_keys($steps) as $old) {
			$this->classes[$old] = self::findEnd($steps, $old);
		}

		$this->forbiddenMembers = MemberMap::fromValues($values, MemberMapGrammar::ForbiddenMembers);
		$this->annotations = AnnotationMap::fromValues($values);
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


	public function getVisitedNodes(): array
	{
		return [FileNode::class, NamespaceNode::class];
	}


	public function enter(Node|Token $node, RuleContext $context): void
	{
		if (
			($node instanceof FileNode || $node instanceof NamespaceNode)
			&& $this->classes !== []
			&& CodeWriter::findImportScope($node) === $node
		) {
			$types = $context->findAnalysis(Types::class);
			$find = function (string $class) use ($types): ?array {
				[$new, $source] = $this->classes[strtolower($class)] ?? [null, null];
				return match (true) {
					$new === null => null,
					$types !== null && $types->findClassName($new, traits: true) === null => [
						"Class `$class` is replaced by `$new`, but class `$new` does not exist in the project",
						null,
						null,
						$source,
					],
					default => ["Class `$class` is replaced by `$new`", $new, null, $source],
				};
			};
			ClassReplacement::rewriteReferences(
				$node,
				$context,
				$find,
				fn(string $class, ?array $member) => $types !== null
					&& $member !== null
					&& $this->isForbiddenMember($class, ...$member, types: $types)
					? false
					: $find($class),
				$types === null ? null : fn(NameNode $name) => $this->isForbiddenAccess($name, $types),
				$this->annotations,
			);
		}
	}


	/**
	 * Whether the name is the class of an access to a member forbiddenMembers names.
	 */
	private function isForbiddenAccess(NameNode $name, Types $types): bool
	{
		$node = $name->parent;
		if (
			!($node instanceof ClassConstantFetchNode || $node instanceof StaticMethodCallNode || $node instanceof StaticPropertyFetchNode)
			|| $node->class !== $name
		) {
			return false;
		}

		// the types are asked only about a name the map knows
		$lookup = MemberMap::findLookupName($node);
		if ($lookup === null || $this->forbiddenMembers->getEntries($lookup) === []) {
			return false;
		}

		$access = $types->findMemberAccess($node);
		return $access !== null && $this->forbiddenMembers->has($access, $types);
	}


	/** The same for a member of the class a doc comment names. */
	private function isForbiddenMember(string $class, string $member, MemberKind $kind, Types $types): bool
	{
		return $this->forbiddenMembers->getEntries($member) !== []
			&& $this->forbiddenMembers->has(new MemberAccess($kind, $member, [$class], $types->hasMember($class, $kind, $member)), $types);
	}
}
