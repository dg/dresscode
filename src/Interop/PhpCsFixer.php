<?php declare(strict_types=1);

/**
 * This file is part of the DressCode, a coding style and upgrade tool for PHP (https://dresscode.run)
 * Copyright (c) 2026 David Grudl (https://davidgrudl.com)
 */

namespace DressCode\Interop;

use DressCode\ConfigurationException;
use DressCode\Engine\{ProcessRunner, WorkerPool};
use Nette\Utils\FileSystem;
use function array_key_exists, count, is_array;


/**
 * What the rules of PHP CS Fixer mean in DressCode: the fixers of friendsofphp/php-cs-fixer and the custom fixers
 * of kubawerlos, which share the snake_case name, the shape of the options and the .php-cs-fixer.php configuration.
 * @internal
 */
final class PhpCsFixer
{
	/** how long the configuration of a project may take to run */
	private const ConfigTimeout = 60;


	/**
	 * @return array<string, array<string, mixed>|\Closure(array<string, mixed>, Translation): mixed>  fixer => its decisions, or what to
	 *     enable for its options; every option is read through `??` so that a fixer enabled with none translates too
	 */
	public static function getTranslations(): array
	{
		// the fixers indent by the indent of the configuration object, which the rules do not carry
		$indentByConfig = function (array $o, Translation $t) {
			$unit = match ($t->indent) {
				"\t" => 'tab',
				'    ' => '4 spaces',
				'  ' => '2 spaces',
				default => null,
			};
			if ($unit === null) {
				$t->warn('The fixers of the indentation indent by the `indent` ' . var_export($t->indent, return: true) . ' of the configuration, which has no equivalent; DressCode indents by a tab, four spaces or two.');
			} else {
				$t->set('indentation.unit', $unit);
			}
		};

		// the visibility of the elements the fixer names, `const`, `method` and `property` by default
		$visibility = function (array $o, Translation $t) {
			$elements = $o['elements'] ?? ['const', 'method', 'property'];
			$t->setAll(array_filter([
				'classes.visibility.constant' => in_array('const', $elements, true) ? 'required' : null,
				'classes.visibility.property' => in_array('property', $elements, true) ? 'required' : null,
				'classes.visibility.method' => in_array('method', $elements, true) ? 'required' : null,
				'classes.visibility.interfaceMethod' => in_array('method', $elements, true) ? 'required' : null,
				'classes.modifiers.order' => 'canonical',
			]));
		};

		// the options of the fixers of the types from the doc comments that reach beyond what `types.declaration` writes
		$phpdocToType = fn(string $fixer, string $path) => function (array $o, Translation $t) use ($fixer, $path) {
			foreach (['scalar_types' => 'a scalar type', 'union_types' => 'a union type'] as $option => $what) {
				if (!($o[$option] ?? true)) {
					$t->warn("`$fixer` with `$option=false` has no equivalent; DressCode also writes $what.");
				}
			}
			$t->set($path, 'required');
		};

		// `braces_position`, which the older versions name `curly_braces_position`
		$bracesPosition = function (array $o, Translation $t) {
			// a function goes below its signature unless the signature ends with a line break, which a multi-line one does
			$t->setAll([
				'braces.position.function' => ($o['functions_opening_brace'] ?? 'next_line_unless_newline_at_signature_end') === 'same_line'
					? 'sameLine'
					: 'nextLine',
				'braces.position.multilineSignature' => 'sameLine',
				'braces.position.class' => ($o['classes_opening_brace'] ?? 'next_line') === 'same_line' ? 'sameLine' : 'nextLine',
				'braces.position.anonymousClass' => ($o['anonymous_classes_opening_brace'] ?? 'same_line') === 'same_line'
					? 'sameLine'
					: 'nextLine',
				'braces.position.closure' => ($o['anonymous_functions_opening_brace'] ?? 'same_line') === 'same_line'
					? 'sameLine'
					: 'nextLine',
				'braces.position.controlStructure' => ($o['control_structures_opening_brace'] ?? 'same_line') === 'same_line'
					? 'sameLine'
					: 'nextLine',
				'braces.singlelineClosure' => ($o['allow_single_line_anonymous_functions'] ?? true) ? 'keep' : 'forbidden',
			]);
			// single_line_empty_body, which runs after it, collapses an empty anonymous class all the same
			$t->prefer(
				'braces.emptyBody.anonymousClass',
				($o['allow_single_line_empty_anonymous_classes'] ?? true) ? 'keep' : 'expanded',
			);
		};

		return [
			'PhpCsFixerCustomFixers/declare_after_opening_tag' => fn(array $o, Translation $t) => $t->set(
				'file.strictTypes.position', 'sameLine',
			),
			'PhpCsFixerCustomFixers/comment_surrounded_by_spaces' => ['spacing.comment.marker' => 'spaced'],
			'PhpCsFixerCustomFixers/commented_out_function' => fn(array $o, Translation $t) => $t->setAll([
				'mistakes.debugOutput' => 'forbidden',
				'mistakes.debugOutputFunctions' => array_values(array_unique($o['functions'] ?? ['print_r', 'var_dump', 'var_export'])),
			]),
			'PhpCsFixerCustomFixers/no_leading_slash_in_global_namespace' => fn(array $o, Translation $t) => $t->setAll([
				'imports.leadingBackslash' => 'forbidden',
				'qualification.leadingBackslash' => 'forbidden',
			]),
			'PhpCsFixerCustomFixers/no_superfluous_concatenation' => [
				'literals.concatenatedLiterals' => 'forbidden',
				'literals.emptyStringConcatenation' => 'forbidden',
			],
			'PhpCsFixerCustomFixers/no_useless_dirname_call' => ['hygiene.dirnameOfFile' => 'forbidden'],
			'PhpCsFixerCustomFixers/no_useless_strlen' => ['hygiene.strlenEmptyTest' => 'forbidden'],
			'PhpCsFixerCustomFixers/numeric_literal_separator' => [
				'literals.digitSeparator.integer' => 'required',
				'literals.digitSeparator.fraction' => 'required',
			],
			'PhpCsFixerCustomFixers/phpdoc_array_style' => fn(array $o, Translation $t) => $t->set('phpdoc.types.array', 'generic'),
			'PhpCsFixerCustomFixers/phpdoc_type_list' => function (array $o, Translation $t) {
				$t->warn('`phpdoc_type_list` turns `array<T>` into `list<T>`, a stronger type, which DressCode does not do.');
				$t->set('phpdoc.types.builtin', 'canonical')->set('phpdoc.types.array', 'generic');
			},
			'align_multiline_comment' => function (array $o, Translation $t) {
				if (($o['comment_type'] ?? 'phpdocs_only') !== 'phpdocs_only') {
					$t->warn('`align_multiline_comment` with `comment_type` other than `phpdocs_only` has no equivalent; DressCode aligns the stars of doc comments only.');
				}
				$t->set('phpdoc.stars', 'aligned');
			},
			'array_indentation' => $indentByConfig,
			'array_syntax' => fn(array $o, Translation $t) => $t->set('literals.arraySyntax.array', $o['syntax'] ?? 'short'),
			'assign_null_coalescing_to_coalesce_equal' => ['expressions.assignment.targetInValue' => 'forbidden'],
			'attribute_block_no_spaces' => ['spacing.attribute' => 'compact'],
			'attribute_empty_parentheses' => fn(array $o, Translation $t) => $t->set(
				'classes.emptyParentheses.attribute',
				($o['use_parentheses'] ?? false) ? 'required' : 'forbidden',
			),
			'backtick_to_shell_exec' => ['upgrading.php.backticks' => 'forbidden'],
			'binary_operator_spaces' => function (array $o, Translation $t) {
				$default = $o['default'] ?? 'single_space';
				if (str_starts_with((string) $default, 'align')) {
					$t->warn('`binary_operator_spaces` aligns operators; DressCode only keeps an alignment that is already there.');
				}
				$t->setAll([
					'spacing.binaryOperator' => 'spaced',
					'spacing.alignment.binaryOperator' => $default === 'single_space' ? 'forbidden' : 'spaces',
				]);
			},
			'blank_line_after_namespace' => fn(array $o, Translation $t) => $t->setAll([
				'blankLines.afterNamespace' => 1,
				'blankLines.beforeDeclaration' => 1,
			]),
			'blank_line_after_opening_tag' => fn(array $o, Translation $t) => $t->set('blankLines.afterOpeningTag', 1),
			'blank_line_before_statement' => function (array $o, Translation $t) {
				$statements = $o['statements'] ?? ['break', 'continue', 'declare', 'return', 'throw', 'try'];
				$supported = ['break', 'continue', 'do', 'for', 'foreach', 'if', 'return', 'switch', 'throw', 'try', 'while', 'yield'];
				if ($unsupported = array_diff($statements, $supported)) {
					$t->warn('`blank_line_before_statement` with `' . implode('`, `', $unsupported) . '` has no equivalent; DressCode knows no such statement kind.');
				}

				$t->set('blankLines.beforeStatement', array_fill_keys(array_intersect($statements, $supported), [1, null]));
			},
			'blank_line_between_import_groups' => fn(array $o, Translation $t) => $t->setAll([
				'blankLines.betweenImports' => 0,
				'blankLines.betweenImportKinds' => 1,
			]),
			'blank_lines_before_namespace' => fn(array $o, Translation $t) => $t->set(
				'blankLines.beforeNamespace',
				max(0, ($o['min_line_breaks'] ?? 2) - 1),
			),
			'braces_position' => $bracesPosition,
			'cast_spaces' => fn(array $o, Translation $t) => $t->set(
				'spacing.cast',
				($o['space'] ?? 'single') === 'single' ? 'spaced' : 'compact',
			),
			'class_definition' => fn(array $o, Translation $t) => $t->set(
				'spacing.anonymousClass',
				($o['space_before_parenthesis'] ?? false) ? 'spaced' : 'compact',
			),
			'class_keyword' => ['literals.classNameInString' => 'forbidden'],
			'class_attributes_separation' => function (array $o, Translation $t) {
				// the blank lines before an element without and with a doc comment or an attribute
				$counts = ['none' => [0, 0], 'one' => [1, 1], 'only_if_meta' => [0, 1]];
				$elements = $o['elements'] ?? [
					'const' => 'one',
					'method' => 'one',
					'property' => 'one',
					'trait_import' => 'none',
					'case' => 'none',
				];
				if (isset($elements['method'])) {
					[$min, $max] = $counts[$elements['method']] ?? [0, 1];
					$t->setBlankLines('blankLines.aroundMethods', $min, $max)
						->setBlankLines('blankLines.aroundInterfaceMethods', $min, $max);
				}

				if (isset($elements['trait_import'])) {
					[$min, $max] = $counts[$elements['trait_import']] ?? [0, 1];
					$t->setBlankLines('blankLines.betweenTraitUses', $min, $max);
				}

				$members = array_intersect_key($elements, array_flip(['case', 'const', 'property']));
				ksort($members);
				if ($members !== []) {
					$plain = array_map(fn(string $value) => ($counts[$value] ?? [0, 1])[0], $members);
					$documented = array_map(fn(string $value) => ($counts[$value] ?? [0, 1])[1], $members);
					// only a separation the configuration chose is worth the warning, not the one of the defaults
					if (count(array_unique($members)) > 1 && $members !== ['case' => 'none', 'const' => 'one', 'property' => 'one']) {
						$t->warn('`class_attributes_separation` separates constants, properties and enum cases differently, while `blankLines` counts the lines between members of different kinds and before a documented one for them together; the translation takes the range of them all there.');
					}

					$places = ['case' => 'enumCase', 'const' => 'constant', 'property' => 'property'];
					foreach ($plain as $element => $count) {
						$t->setBlankLines("blankLines.betweenMembers.{$places[$element]}", $count, $count);
					}

					$t->setBlankLines('blankLines.betweenMemberKinds', min($plain), max($plain));
					$t->setBlankLines('blankLines.beforeDocumentedMember', min($documented), max($documented));
				}
			},
			'class_reference_name_casing' => function (array $o, Translation $t) {
				$t->set('casing.class', 'declared');
				$t->warn('`class_reference_name_casing` writes the classes PHP declares, while `casing.class` writes those of the project and its packages too where the configuration sets `typeAnalysis`.');
			},
			'combine_consecutive_issets' => ['hygiene.separateIssets' => 'forbidden'],
			'combine_nested_dirname' => ['hygiene.dirnameOfFile' => 'forbidden'],
			'combine_consecutive_unsets' => ['hygiene.separateUnsets' => 'forbidden'],
			'compact_nullable_type_declaration' => ['spacing.typeDeclaration' => 'compact'],
			'concat_space' => fn(array $o, Translation $t) => $t->set(
				'spacing.concatenation',
				($o['spacing'] ?? 'none') === 'one' ? 'spaced' : 'compact',
			),
			'constant_case' => fn(array $o, Translation $t) => $t->set(
				'casing.trueFalseNull',
				($o['case'] ?? 'lower') === 'lower' ? 'lowercase' : 'uppercase',
			),
			'control_structure_braces' => ['braces.bracelessBody' => 'forbidden'],
			'curly_braces_position' => $bracesPosition,
			'control_structure_continuation_position' => fn(array $o, Translation $t) => $t->set(
				'braces.position.continuingKeyword',
				($o['position'] ?? 'same_line') === 'next_line' ? 'nextLine' : 'sameLine',
			),
			'declare_equal_normalize' => fn(array $o, Translation $t) => ($o['space'] ?? 'none') === 'none'
				? $t->set('spacing.declare', 'compact')
				: $t->warn('`declare_equal_normalize` with `space=single` has no equivalent; DressCode writes `declare(strict_types=1)` without spaces.'),
			'declare_parentheses' => ['spacing.declare' => 'compact'],
			'declare_strict_types' => fn(array $o, Translation $t) => ($o['strategy'] ?? 'enforce') === 'remove'
				? $t->warn('`declare_strict_types` with `strategy=remove` has no equivalent; DressCode requires the declaration.')
				: $t->setAll(['file.strictTypes.declaration' => 'required', 'file.strictTypes.position' => 'nextLine']),
			'dir_constant' => ['hygiene.dirnameOfFile' => 'forbidden'],
			'elseif' => ['controlFlow.elseif' => 'oneWord'],
			'encoding' => ['file.bom' => 'forbidden'],
			'escape_implicit_backslashes' => ['literals.implicitBackslash' => 'forbidden'],
			// a tag of include and exclude is an annotation, written with or without its @, and since 3.x an attribute by the
			// name the code writes it with, while DressCode names an attribute by its class
			'final_internal_class' => function (array $o, Translation $t) {
				$t->set('classes.internalClass.final', 'required');
				$annotations = fn(array $tags) => array_map(fn(string $tag) => '@' . ltrim($tag, '@'), $tags);
				$include = $o['include'] ?? $o['annotation_include'] ?? null;
				if ($include === []) {
					$t->warn('`final_internal_class` with an empty `include` makes every class final; `classes.internalClass.markers` cannot be empty, so it stays `@internal`.');
				} elseif ($include !== null) {
					$t->set('classes.internalClass.markers', $annotations($include));
				}

				$exclude = $o['exclude'] ?? $o['annotation_exclude'] ?? null;
				if ($exclude !== null) {
					$t->set('classes.internalClass.except', $annotations($exclude));
				}

				$tags = [...$o['include'] ?? [], ...$o['exclude'] ?? []];
				if ($tags) {
					$t->warn('`final_internal_class` reads `' . implode('`, `', $tags) . '` as attributes too, by the name the code writes them with; '
						. 'add an attribute to `classes.internalClass.markers` or `classes.internalClass.except` by its fully qualified class.');
				}

				if ($o['consider_absent_docblock_as_internal_class'] ?? false) {
					$t->warn('`final_internal_class` makes a class without a doc comment final too, which DressCode does not.');
				}
			},
			'full_opening_tag' => ['file.openingTag' => 'required'],
			'fully_qualified_strict_types' => function (array $o, Translation $t) {
				if (!($o['import_symbols'] ?? false)) {
					$t->warn('`fully_qualified_strict_types` without `import_symbols` shortens a name only to an import the file has; DressCode adds the import it lacks.');
				}

				$t->setQualificationShape(['class' => 'imported', 'globalClass' => 'keep']);
				// the tags whose names it shortens are the common ones unless the option names none
				if (($o['phpdoc_tags'] ?? null) !== []) {
					$t->set('qualification.class.phpdoc', 'imported');
				}
			},
			'function_declaration' => function (array $o, Translation $t) {
				// the comma of parameters on one line is removed by every value but `keep`, a value another fixer gave staying
				if ($o['trailing_comma_single_line'] ?? false) {
					$t->warn('`function_declaration` with `trailing_comma_single_line=true` has no equivalent; DressCode removes the trailing comma of parameters on one line.');
				} else {
					$t->prefer('multiline.trailingComma.parameter', 'optional');
				}

				$t->setAll([
					'spacing.keyword' => 'required',
					'spacing.call' => 'compact',
					...Translation::NoSpaceInParentheses,
					'spacing.anonymousFunction' => ($o['closure_function_spacing'] ?? 'one') === 'one' ? 'spaced' : 'compact',
					'spacing.arrowFunction' => ($o['closure_fn_spacing'] ?? 'one') === 'one' ? 'spaced' : 'compact',
				]);
			},
			'general_phpdoc_annotation_remove' => function (array $o, Translation $t) {
				if (!($o['case_sensitive'] ?? true)) {
					$t->warn('`general_phpdoc_annotation_remove` with `case_sensitive=false` has no equivalent; DressCode removes an annotation by the letter case it is written in.');
				}
				$annotations = array_map(fn(string $tag) => '@' . ltrim($tag, '@'), $o['annotations'] ?? []);
				if ($annotations) {
					$t->set('phpdoc.forbiddenAnnotations', $annotations);
				} else {
					$t->keep('phpdoc.forbiddenAnnotations');
				}
			},
			'get_class_to_class_keyword' => ['hygiene.classNameNotation.object' => 'required'],
			'global_namespace_import' => function (array $o, Translation $t) {
				// true imports a name written with the backslash, false writes the backslash, null leaves the name alone, and
				// a bare function or constant stands either way
				$shape = fn(?bool $import) => match ($import) {
					true => 'imported',
					false => 'backslashed',
					null => 'keep',
				};
				$t->setQualificationShape([
					'globalClass' => $shape(array_key_exists('import_classes', $o) ? $o['import_classes'] : true),
					'globalFunction' => $shape(array_key_exists('import_functions', $o) ? $o['import_functions'] : false),
					'globalConstant' => $shape(array_key_exists('import_constants', $o) ? $o['import_constants'] : false),
				]);
			},
			'group_import' => function (array $o, Translation $t) {
				foreach ($o['group_types'] ?? ['classy', 'functions', 'constants'] as $type) {
					$t->set('imports.grouping.' . match ($type) {
						'functions' => 'function',
						'constants' => 'constant',
						default => 'class',
					}, 'grouped');
				}
			},
			'heredoc_indentation' => fn(array $o, Translation $t) => $t->set(
				'indentation.heredoc',
				($o['indentation'] ?? 'start_plus_one') === 'start_plus_one' ? 1 : 0,
			),
			'heredoc_to_nowdoc' => ['literals.heredocWithoutInterpolation' => 'forbidden'],
			'include' => ['expressions.parenthesesAfterConstruct' => 'forbidden'],
			'indentation_type' => $indentByConfig,
			'increment_style' => fn(array $o, Translation $t) => $t->set(
				'expressions.assignment.increment',
				($o['style'] ?? 'pre') === 'pre' ? 'prefix' : 'postfix',
			),
			'integer_literal_case' => ['casing.hexDigit' => 'uppercase'],
			'is_null' => ['hygiene.is_null' => 'forbidden'],
			'linebreak_after_opening_tag' => fn(array $o, Translation $t) => $t->prefer('blankLines.afterOpeningTag', 0),
			'line_ending' => fn(array $o, Translation $t) => match ($t->lineEnding) {
				"\n" => $t->set('file.lineEnding', 'LF'),
				"\r\n" => $t->set('file.lineEnding', 'CRLF'),
				default => $t->warn('`line_ending` writes the `lineEnding` ' . var_export($t->lineEnding, return: true) . ' of the configuration, which has no equivalent; DressCode ends a line with LF or CRLF.'),
			},
			'list_syntax' => fn(array $o, Translation $t) => $t->set('literals.arraySyntax.list', $o['syntax'] ?? 'short'),
			'logical_operators' => ['expressions.wordLogicalOperator' => 'forbidden'],
			'long_to_shorthand_operator' => ['expressions.assignment.targetInValue' => 'forbidden'],
			'lowercase_cast' => ['expressions.cast' => 'canonical'],
			'lowercase_keywords' => ['casing.keyword' => 'lowercase'],
			'lowercase_static_reference' => ['casing.keyword' => 'lowercase'],
			'magic_constant_casing' => ['casing.magicConstant' => 'uppercase'],
			'method_chaining_indentation' => ['indentation.chain' => 'flat'],
			'method_argument_space' => fn(array $o, Translation $t) => match ($o['on_multiline'] ?? 'ensure_fully_multiline') {
				'ensure_fully_multiline' => $t->setAll(['multiline.items.argument' => 'perLine', 'multiline.edges.argument' => 'apart']),
				'ignore' => $t,
				default => $t->warn("`method_argument_space` with `on_multiline={$o['on_multiline']}` has no equivalent; DressCode never joins a multi-line call into one line."),
			},
			'modern_serialization_methods' => function (array $o, Translation $t) {
				$t->warn('`modern_serialization_methods` renames `__sleep()` and `__wakeup()`; DressCode only reports them.');
				$t->set('upgrading.php.sleepAndWakeup', 'forbidden');
			},
			'modernize_strpos' => function (array $o, Translation $t) {
				if ($o['modernize_stripos'] ?? false) {
					$t->warn('`modernize_strpos` with `modernize_stripos` rewrites `stripos()` too, which DressCode leaves alone, because PHP has no case-insensitive `str_contains()`.');
				}

				$t->set('upgrading.functions.substringFunctions', 'required');
			},
			'modernize_types_casting' => ['hygiene.conversionFunction' => 'forbidden'],
			'modifier_keywords' => $visibility,
			'multiline_promoted_properties' => fn(array $o, Translation $t) => $t->set('multiline.spreadAlways', ['promotedProperty']),
			'multiline_whitespace_before_semicolons' => fn(array $o, Translation $t) => $t->set(
				'multiline.semicolon',
				($o['strategy'] ?? 'no_multi_line') === 'new_line_for_chained_calls' ? 'nextLine' : 'sameLine',
			),
			'native_function_casing' => function (array $o, Translation $t) {
				$t->set('casing.function', 'declared');
				$t->warn('`native_function_casing` writes the functions PHP declares, while `casing.function` writes those of the project and its packages too where the configuration sets `typeAnalysis`.');
			},
			'native_type_declaration_casing' => ['casing.type' => 'lowercase'],
			'new_expression_parentheses' => ['classes.instantiationWrapping' => 'forbidden'],
			'new_with_braces' => fn(array $o, Translation $t) => $t->setAll([
				'classes.emptyParentheses.instantiation' => ($o['named_class'] ?? true) ? 'required' : 'forbidden',
				'classes.emptyParentheses.anonymousClass' => ($o['anonymous_class'] ?? true) ? 'required' : 'forbidden',
			]),
			'new_with_parentheses' => fn(array $o, Translation $t) => $t->setAll([
				'classes.emptyParentheses.instantiation' => ($o['named_class'] ?? true) ? 'required' : 'forbidden',
				'classes.emptyParentheses.anonymousClass' => ($o['anonymous_class'] ?? true) ? 'required' : 'forbidden',
			]),
			'native_function_invocation' => function (array $o, Translation $t) {
				if (($o['scope'] ?? 'all') === 'all') {
					$t->warn('`native_function_invocation` with `scope=all` writes the backslash in the global namespace too, where DressCode writes none.');
				}

				$fallback = [];
				$named = [];
				foreach ($o['include'] ?? ['@compiler_optimized'] as $name) {
					if ($name === '@compiler_optimized') {
						$fallback['optimizedFunction'] = 'qualified';

					} elseif ($name === '@internal' || $name === '@all') {
						if ($name === '@internal') {
							$t->warn('`native_function_invocation` with `@internal` writes the backslash before a global function of the project too; DressCode has no set of builtin functions.');
						}

						$fallback['function'] = 'qualified';

					} else {
						$named[] = $name;
					}
				}

				// strict takes the backslash from every function the include does not reach
				if ($o['strict'] ?? true) {
					$fallback['function'] ??= 'bare';
				}

				$named = [...$named, ...$o['exclude'] ?? []];
				if ($named !== []) {
					$t->warn('`native_function_invocation` names functions one by one (`' . implode('`, `', $named) . '`), which DressCode decides by group; a function named follows `qualification.function.global`, or `qualification.function.optimized` where the compiler optimizes it.');
				}

				// the fixer qualifies with the backslash; a function neither the include nor strict reaches stays as it is
				$shape = ['optimizedFunction' => 'backslashed'];
				if (($fallback['function'] ?? null) === 'qualified') {
					$shape['globalFunction'] = 'backslashed';
				}

				$t->setQualificationShape($shape);
				$t->setQualificationFallback($fallback);
			},
			'native_constant_invocation' => function (array $o, Translation $t) {
				if (($o['scope'] ?? 'all') === 'all') {
					$t->warn('`native_constant_invocation` with `scope=all` writes the backslash in the global namespace too, where DressCode writes none.');
				}

				$fallback = [];
				if ($o['fix_built_in'] ?? true) {
					$t->warn('`native_constant_invocation` with `fix_built_in` writes the backslash before every constant of PHP; DressCode writes it before those the compiler computes with.');
					$fallback['optimizedConstant'] = 'qualified';
				}

				// strict takes the backslash from every constant the fixer does not escape
				if ($o['strict'] ?? true) {
					$fallback['constant'] = 'bare';
				}

				// true, false and null are left alone by the rule, so the default exclusion names nothing
				$named = [...$o['include'] ?? [], ...array_diff($o['exclude'] ?? [], ['null', 'false', 'true'])];
				if ($named !== []) {
					$t->warn('`native_constant_invocation` names constants one by one (`' . implode('`, `', $named) . '`), which DressCode decides by group; a constant named follows `qualification.constant.global`, or `qualification.constant.optimized` where the compiler computes with it.');
				}

				// the fixer qualifies with the backslash
				$t->setQualificationShape(['optimizedConstant' => 'backslashed']);
				$t->setQualificationFallback($fallback);
			},
			'no_alias_functions' => function (array $o, Translation $t) {
				$sets = $o['sets'] ?? null;
				foreach (array_intersect($sets ?? [], ['@mbreg', '@exif']) as $set) {
					$t->warn("`no_alias_functions` with `$set` has no equivalent; PHP 8 has none of the aliases it replaces.");
				}

				if (in_array('@snmp', $sets ?? [], true)) {
					$t->warn('`no_alias_functions` with `@snmp` has no equivalent; DressCode leaves the aliases of the SNMP functions alone.');
				}

				$sets = array_map(
					fn(string $set) => $set === '@internal' ? 'core' : strtolower(ltrim($set, '@')),
					array_values(array_diff($sets ?? [], ['@mbreg', '@exif', '@snmp'])),
				);
				$t->set('hygiene.aliasFunctions', ($o['sets'] ?? null) === null ? ['core', 'imap', 'pg'] : $sets);
			},
			'no_alternative_syntax' => ['braces.alternativeSyntax' => 'forbidden'],
			'no_blank_lines_after_class_opening' => ['blankLines.bodyStart.class' => 0, 'blankLines.bodyStart.anonymousClass' => 0],
			'no_blank_lines_after_phpdoc' => fn(array $o, Translation $t) => $t->set('blankLines.afterPhpdoc', 0),
			'no_break_comment' => fn(array $o, Translation $t) => $t->set(
				'controlFlow.switch.fallThroughComment',
				$o['comment_text'] ?? 'no break',
			),
			'no_closing_tag' => ['file.closingTagAtEnd' => 'forbidden'],
			'no_empty_comment' => ['comments.empty' => 'forbidden'],
			'no_empty_phpdoc' => ['phpdoc.empty' => 'forbidden'],
			'no_empty_statement' => ['controlFlow.emptyStatement' => 'forbidden'],
			'no_extra_blank_lines' => function (array $o, Translation $t) {
				$tokens = $o['tokens'] ?? ['extra'];
				$jumps = array_values(array_intersect($tokens, ['break', 'continue', 'return', 'throw']));
				$unsupported = [];
				foreach ($tokens as $token) {
					match ($token) {
						'curly_brace_block' => $t->setAll([
							...Translation::expandBlocks('blankLines.bodyStart', 0),
							...Translation::expandBlocks('blankLines.bodyEnd', 0),
						]),
						'break', 'continue', 'return', 'throw' => null,
						'attribute' => $t->set('blankLines.afterAttributes', 0),
						'use_trait' => $t->set('blankLines.betweenTraitUses', 0),
						// imports of one kind lose the blank lines between them, those of different kinds keep what another
						// fixer gives them
						'use' => $t->set('blankLines.betweenImports', 0)->prefer('blankLines.betweenImportKinds', 0),
						default => $unsupported[] = $token,
					};
				}

				if ($jumps) {
					$t->request('`no_extra_blank_lines` with `' . implode('`, `', $jumps) . '` removes the blank lines after the jump, which stand only before the closing brace or the next `case`, what follows a jump in its block being unreachable; set `blankLines.bodyEnd.controlStructure` and `blankLines.bodyEnd.switchCase` for those.');
				}

				if ($unsupported) {
					$t->warn('`no_extra_blank_lines` with `' . implode('`, `', $unsupported) . '` has no equivalent; DressCode counts the blank lines place by place in `blankLines`, with no limit of their own for these.');
				}
			},
			'no_leading_import_slash' => fn(array $o, Translation $t) => $t->set('imports.leadingBackslash', 'forbidden'),
			'no_leading_namespace_whitespace' => $indentByConfig,
			'no_multiple_statements_per_line' => ['file.statementsPerLine' => 1],
			'no_null_property_initialization' => ['classes.untypedPropertyNullDefault' => 'forbidden'],
			'no_redundant_readonly_property' => ['classes.modifiers.implied' => 'forbidden'],
			'no_short_bool_cast' => ['expressions.doubleNegation' => 'forbidden'],
			'no_singleline_whitespace_before_semicolons' => ['spacing.semicolon.before' => 'compact'],
			'no_space_around_double_colon' => ['spacing.doubleColon' => 'compact'],
			'no_spaces_after_function_name' => ['spacing.call' => 'compact'],
			'no_spaces_around_offset' => ['spacing.padding.offset' => 'forbidden'],
			'no_spaces_inside_parenthesis' => Translation::NoSpaceInParentheses,
			'no_trailing_comma_in_singleline' => function (array $o, Translation $t) {
				// a place another fixer asked to be required stays so, which removes the one-line comma as well
				$places = [
					'arguments' => 'multiline.trailingComma.argument',
					'array' => 'multiline.trailingComma.array',
					'array_destructuring' => 'multiline.trailingComma.list',
					'group_import' => 'multiline.trailingComma.import',
				];
				foreach ($o['elements'] ?? array_keys($places) as $element) {
					if (isset($places[$element])) {
						$t->prefer($places[$element], 'optional');
					}
				}
			},
			'no_trailing_whitespace' => ['file.trailingWhitespace' => 'forbidden'],
			'no_trailing_whitespace_in_comment' => ['file.trailingWhitespace' => 'forbidden'],
			'no_trailing_whitespace_in_string' => ['mistakes.trailingWhitespaceInString' => 'forbidden'],
			'no_unneeded_braces' => function (array $o, Translation $t) {
				if ($o['namespaces'] ?? false) {
					$t->warn('`no_unneeded_braces` with `namespaces=true` also unwraps a braced namespace, which DressCode leaves alone.');
				}
				$t->set('braces.bareStatementGroup', 'forbidden');
			},
			'no_unneeded_control_parentheses' => ['expressions.parenthesesAfterConstruct' => 'forbidden'],
			'no_unneeded_final_method' => function (array $o, Translation $t) {
				if (($o['private_methods'] ?? true) === false) {
					$t->warn('`no_unneeded_final_method` with `private_methods=false` keeps `final` on a private method, which DressCode removes anyway.');
				}

				$t->set('classes.modifiers.implied', 'forbidden');
			},
			'no_unneeded_curly_braces' => function (array $o, Translation $t) {
				if ($o['namespaces'] ?? false) {
					$t->warn('`no_unneeded_curly_braces` with `namespaces=true` also unwraps a braced namespace, which DressCode leaves alone.');
				}
				$t->set('braces.bareStatementGroup', 'forbidden');
			},
			'no_unneeded_import_alias' => ['imports.aliasEqualToName' => 'forbidden'],
			'no_unreachable_default_argument_value' => ['functions.unreachableParameterDefault' => 'forbidden'],
			'no_unused_imports' => ['imports.unused' => 'forbidden'],
			'no_superfluous_elseif' => fn(array $o, Translation $t) => $t->set('controlFlow.elseifAfterReturn', 'forbidden'),
			'no_superfluous_phpdoc_tags' => ['phpdoc.annotation.nativeTypeOnly' => 'forbidden'],
			'no_useless_concat_operator' => ['literals.concatenatedLiterals' => 'forbidden'],
			'no_useless_else' => ['controlFlow.elseAfterReturn' => 'forbidden'],
			'no_useless_return' => ['functions.trailingBareReturn' => 'forbidden'],
			'no_whitespace_before_comma_in_array' => fn(array $o, Translation $t) => $t->set('spacing.comma', 'spaced')
				->prefer('spacing.alignment.comma', 'optional'),
			'no_whitespace_in_blank_line' => ['file.trailingWhitespace' => 'forbidden'],
			'non_printable_character' => function (array $o, Translation $t) {
				if (!($o['use_escape_sequences_in_strings'] ?? true)) {
					$t->warn('`non_printable_character` without escape sequences has no equivalent; DressCode writes the character as an escape sequence to keep the value.');
				}
				$t->set('mistakes.invisibleCharacter', 'forbidden');
			},
			'not_operator_with_successor_space' => ['spacing.logicalNot' => 'spaced'],
			'not_operator_without_successor_space' => ['spacing.logicalNot' => 'compact'],
			'numeric_literal_separator' => function (array $o, Translation $t) {
				$word = ($o['strategy'] ?? 'use_separator') === 'no_separator' ? 'forbidden' : 'required';
				$t->setAll(['literals.digitSeparator.integer' => $word, 'literals.digitSeparator.fraction' => $word]);
			},
			'nullable_type_declaration' => fn(array $o, Translation $t) => $t->set(
				'types.nullable',
				($o['syntax'] ?? 'question_mark') === 'union' ? 'union' : 'questionMark',
			),
			'nullable_type_declaration_for_default_null_value' => fn(array $o, Translation $t) => ($o['use_nullable_type_declaration'] ?? true)
				? $t->set('upgrading.php.implicitNullable', 'forbidden')
				: $t->warn('`nullable_type_declaration_for_default_null_value` with `use_nullable_type_declaration=false` has no equivalent; DressCode adds the `?` instead of removing it.'),
			'object_operator_without_whitespace' => ['spacing.objectOperator' => 'compact'],
			'octal_notation' => ['upgrading.syntax.octalPrefix' => 'required'],
			'operator_linebreak' => function (array $o, Translation $t) {
				$position = ($o['position'] ?? 'beginning') === 'end' ? 'lineEnd' : 'lineStart';
				$places = ($o['only_booleans'] ?? false)
					? ['logical', 'condition']
					: ['logical', 'condition', 'concatenation', 'arithmetic', 'bitwise', 'coalesce', 'pipe', 'comparison', 'ternary'];
				$t->setAll(array_fill_keys(array_map(fn(string $place) => "multiline.operatorPosition.$place", $places), $position));
			},
			'ordered_class_elements' => function (array $o, Translation $t) {
				if (($o['sort_algorithm'] ?? 'none') !== 'none') {
					$t->warn('`ordered_class_elements` sorts members by name; DressCode orders them by kind only.');
				}
				$kinds = [
					'use_trait' => 'traitUse', 'constant' => 'constant', 'constant_public' => 'publicConstant',
					'constant_protected' => 'protectedConstant', 'constant_private' => 'privateConstant', 'property' => 'property',
					'property_public' => 'publicProperty', 'property_protected' => 'protectedProperty',
					'property_private' => 'privateProperty', 'property_public_static' => 'publicStaticProperty',
					'property_protected_static' => 'protectedStaticProperty', 'property_private_static' => 'privateStaticProperty',
					'method' => 'method', 'method_public' => 'publicMethod', 'method_protected' => 'protectedMethod',
					'method_private' => 'privateMethod', 'method_public_static' => 'publicStaticMethod',
					'method_protected_static' => 'protectedStaticMethod', 'method_private_static' => 'privateStaticMethod',
					'construct' => 'constructor', 'destruct' => 'destructor', 'magic' => 'magicMethod', 'case' => 'enumCase',
					// a static member of any visibility is a static one of each, in the place of the kind
					'property_static' => ['publicStaticProperty', 'protectedStaticProperty', 'privateStaticProperty'],
					'method_static' => ['publicStaticMethod', 'protectedStaticMethod', 'privateStaticMethod'],
				];
				$order = $unknown = $approximated = [];
				foreach ($o['order'] ?? [] as $kind) {
					if (isset($kinds[$kind])) {
						array_push($order, ...(array) $kinds[$kind]);
					} elseif (preg_match('~^(property|method)_(public|protected|private)_(abstract|readonly)~', $kind, $m)) {
						$order[] = $m[2] . (str_ends_with($kind, '_static') ? 'Static' : '') . ucfirst($m[1]);
						$approximated[] = $kind;
					} else {
						$unknown[] = $kind;
					}
				}

				$order = array_values(array_unique($order));
				if ($approximated) {
					$t->warn('`ordered_class_elements` with `' . implode('`, `', $approximated) . '` has no kind of its own; DressCode orders an abstract or a readonly member with the others of its visibility.');
				}

				if ($unknown) {
					$t->warn('`ordered_class_elements` with `' . implode('`, `', $unknown) . '` has no equivalent in `classes.members.order`; those are left out.');
				}

				// a kind its three visibilities leave nothing to name is no kind of the order
				foreach (['constant' => 'Constant', 'property' => 'Property', 'method' => 'Method'] as $kind => $word) {
					if (!array_diff(["public$word", "protected$word", "private$word"], $order)) {
						$order = array_values(array_diff($order, [$kind]));
					}
				}

				$t->setOrder('classes.members.order', $order ?: [
					'traitUse', 'enumCase', 'publicConstant', 'protectedConstant', 'privateConstant',
					'publicProperty', 'protectedProperty', 'privateProperty', 'constructor', 'destructor', 'magicMethod',
					'publicMethod', 'protectedMethod', 'privateMethod',
				]);
			},
			'ordered_types' => function (array $o, Translation $t) {
				if ($o['case_sensitive'] ?? false) {
					$t->warn('`ordered_types` with `case_sensitive` sorts capitals first; `types.unionOrder` sorts regardless of case.');
				}

				$t->setAll([
					'types.unionOrder' => ($o['sort_algorithm'] ?? 'alpha') === 'alpha' ? 'alphabetical' : 'keep',
					'types.nullPosition' => match ($o['null_adjustment'] ?? 'always_first') {
						'always_last' => 'last',
						'none' => 'keep',
						default => 'first',
					},
				]);
			},
			'ordered_imports' => function (array $o, Translation $t) {
				$sort = $o['sort_algorithm'] ?? 'alpha';
				if ($sort === 'length') {
					$t->warn('`ordered_imports` with `sort_algorithm=length` has no equivalent; DressCode sorts alphabetically.');
				}
				$kinds = $o['imports_order'] ?? null;
				$t->setAll([
					'imports.order.names' => $sort === 'none' ? 'keep' : 'alphabetical',
					'imports.order.kinds' => $kinds === null
						? 'keep'
						: array_map(fn(string $kind) => $kind === 'const' ? 'constant' : $kind, $kinds),
					'imports.order.caseSensitive' => $o['case_sensitive'] ?? false,
				]);
			},
			'phpdoc_array_type' => fn(array $o, Translation $t) => $t->set('phpdoc.types.array', 'generic'),
			'phpdoc_indent' => ['phpdoc.stars' => 'aligned'],
			'phpdoc_line_span' => function (array $o, Translation $t) {
				// a place given null is left as it is, one not given is spread
				$spanOf = fn(string $place) => array_key_exists($place, $o) ? $o[$place] : 'multi';
				if ($spanOf('const') !== null || $spanOf('method') !== null) {
					$t->warn('`phpdoc_line_span` of a constant or a method has no equivalent; DressCode leaves their doc comments as they are.');
				}

				$span = $spanOf('property');
				if ($span !== null) {
					$t->set('phpdoc.property.lineSpan', $span === 'single' ? 'collapsed' : 'expanded');
				}
			},
			'phpdoc_list_type' => function (array $o, Translation $t) {
				$t->warn('`phpdoc_list_type` turns `array<T>` into `list<T>`, a stronger type, which DressCode does not do.');
				$t->set('phpdoc.types.builtin', 'canonical')->set('phpdoc.types.array', 'generic');
			},
			'phpdoc_no_access' => fn(array $o, Translation $t) => $t->set('phpdoc.forbiddenAnnotations', ['@access']),
			'phpdoc_no_duplicate_types' => ['phpdoc.types.duplicate' => 'forbidden'],
			'phpdoc_no_package' => fn(array $o, Translation $t) => $t->set('phpdoc.forbiddenAnnotations', ['@package', '@subpackage']),
			'phpdoc_no_useless_inheritdoc' => function (array $o, Translation $t) {
				$t->warn('`phpdoc_no_useless_inheritdoc` removes `@inheritdoc` only from a class that inherits nothing; DressCode removes a doc comment of `@inheritDoc` alone everywhere.');
				$t->set('phpdoc.inheritdocOnly', 'forbidden');
			},
			'phpdoc_readonly_class_comment_to_keyword' => ['upgrading.phpdoc.readonly' => 'required'],
			'phpdoc_scalar' => fn(array $o, Translation $t) => $t->set('phpdoc.types.builtin', 'canonical'),
			'phpdoc_separation' => function (array $o, Translation $t) {
				$groups = $o['groups'] ?? [
					['author', 'copyright', 'license'],
					['category', 'package', 'subpackage'],
					['property', 'property-read', 'property-write'],
					['deprecated', 'link', 'see', 'since'],
				];
				if (array_any($groups, fn(array $group) => str_contains(implode(' ', $group), '*'))) {
					$t->warn('`phpdoc_separation` with `*` in `groups` has no equivalent; DressCode groups annotations by their whole names.');
				}

				if ($o['skip_unlisted_annotations'] ?? false) {
					$t->warn('`phpdoc_separation` with `skip_unlisted_annotations=true` has no equivalent; DressCode sets apart the annotations no group names too.');
				}

				$groups = array_map(
					fn(array $group) => array_map(
						fn(string $tag) => "@$tag",
						array_values(array_filter($group, fn(string $tag) => !str_contains($tag, '*'))),
					),
					$groups,
				);
				$t->setAll([
					'blankLines.afterPhpdocDescription' => 1,
					'blankLines.betweenAnnotationGroups' => 1,
					'blankLines.annotationGroups' => array_values(array_filter($groups, fn(array $group) => count($group) > 1)),
				]);
			},
			'phpdoc_tag_casing' => function (array $o, Translation $t) {
				if (array_diff($o['tags'] ?? ['inheritDoc'], ['inheritDoc'])) {
					$t->warn('`phpdoc_tag_casing` with `tags` other than `inheritDoc` has no equivalent; DressCode writes the annotations it knows in their canonical case.');
				}
				$t->set('phpdoc.annotation.casing', 'canonical');
			},
			'phpdoc_to_param_type' => $phpdocToType('phpdoc_to_param_type', 'types.declaration.parameter'),
			'phpdoc_to_property_type' => $phpdocToType('phpdoc_to_property_type', 'types.declaration.property'),
			'phpdoc_to_return_type' => $phpdocToType('phpdoc_to_return_type', 'types.declaration.return'),
			'phpdoc_trim' => ['phpdoc.blankLines' => 'trimmed'],
			'phpdoc_trim_consecutive_blank_line_separation' => ['phpdoc.blankLines' => 'trimmed'],
			'phpdoc_types' => fn(array $o, Translation $t) => $t->set('phpdoc.types.builtin', 'canonical'),
			'phpdoc_types_no_duplicates' => ['phpdoc.types.duplicate' => 'forbidden'],
			'phpdoc_types_order' => function (array $o, Translation $t) {
				if ($o['case_sensitive'] ?? false) {
					$t->warn('`phpdoc_types_order` with `case_sensitive=true` has no equivalent; DressCode sorts case-insensitively.');
				}
				$t->setAll([
					'phpdoc.types.unionOrder' => ($o['sort_algorithm'] ?? 'alpha') === 'alpha' ? 'alphabetical' : 'keep',
					'phpdoc.types.nullPosition' => match ($o['null_adjustment'] ?? 'always_first') {
						'always_last' => 'last',
						'none' => 'keep',
						default => 'first',
					},
				]);
			},
			'protected_to_private' => ['classes.protectedInFinalClass' => 'forbidden', 'classes.protectedInEnum' => 'forbidden'],
			'regular_callable_call' => ['hygiene.call_user_func' => 'forbidden'],
			'return_type_declaration' => fn(array $o, Translation $t) => ($o['space_before'] ?? 'none') === 'none'
				? $t->set('spacing.typeDeclaration', 'compact')
				: $t->warn('`return_type_declaration` with `space_before=one` has no equivalent; DressCode writes no space before the colon.'),
			'self_accessor' => ['qualification.currentClass' => 'self'],
			'self_static_accessor' => fn(array $o, Translation $t) => $t->set('qualification.staticInFinalClass', 'required'),
			'set_type_to_cast' => ['hygiene.settype' => 'forbidden'],
			'short_scalar_cast' => ['expressions.cast' => 'canonical'],
			'simple_to_complex_string_variable' => ['upgrading.php.dollarBraceInterpolation' => 'forbidden'],
			'simplified_if_return' => ['controlFlow.ifReturningTrueFalse' => 'forbidden'],
			'single_blank_line_at_eof' => ['file.finalLineEndings' => 1],
			'single_class_element_per_statement' => fn(array $o, Translation $t) => $t->setAll(array_fill_keys(
				array_map(fn(string $e) => 'classes.members.grouping.' . match ($e) {
					'const' => 'constant',
					'trait' => 'traitUse',
					default => $e,
				}, $o['elements'] ?? ['const', 'property']),
				'separated',
			)),
			'single_import_per_statement' => function (array $o, Translation $t) {
				foreach (['class', 'function', 'constant'] as $kind) {
					if ($o['group_to_single_imports'] ?? true) {
						$t->set("imports.grouping.$kind", 'separated');
					} else { // a group use it lets stay gives way to a fixer making one
						$t->prefer("imports.grouping.$kind", ['separated', 'grouped']);
					}
				}
			},
			'single_line_after_imports' => ['blankLines.afterImports' => 1, 'blankLines.beforeDeclaration' => 1],
			'single_line_comment_spacing' => ['spacing.comment.marker' => 'spaced'],
			'single_line_comment_style' => fn(array $o, Translation $t) => in_array(
				'hash',
				$o['comment_types'] ?? ['asterisk', 'hash'],
				true,
			)
				? $t->set('comments.singleline', 'slashes')
				: $t->warn('`single_line_comment_style` without `hash` has no equivalent; DressCode only rewrites the hash comment.'),
			'single_line_empty_body' => [
				'braces.emptyBody.class' => 'collapsed',
				'braces.emptyBody.anonymousClass' => 'collapsed',
				'braces.emptyBody.function' => 'collapsed',
				'braces.emptyBody.closure' => 'collapsed',
			],
			'single_quote' => fn(array $o, Translation $t) => $t->set('literals.quotes', 'single'),
			'single_space_around_construct' => function (array $o, Translation $t) {
				// the space of a single construct is that of every keyword, which DressCode decides at once
				if (
					($o['constructs_followed_by_a_single_space'] ?? null) !== []
					|| ($o['constructs_preceded_by_a_single_space'] ?? null) !== []
				) {
					$t->set('spacing.keyword', 'required');
				}
			},
			'single_trait_insert_per_statement' => ['classes.members.grouping.traitUse' => 'separated'],
			'space_after_semicolon' => function (array $o, Translation $t) {
				if ($o['remove_in_empty_for_expressions'] ?? false) {
					$t->warn('`space_after_semicolon` with `remove_in_empty_for_expressions=true` removes the space in an empty expression of a `for`, which DressCode does not tell apart.');
				}
				$t->set('spacing.semicolon.after', 'spaced');
			},
			'spaces_inside_parentheses' => fn(array $o, Translation $t) => ($o['space'] ?? 'none') === 'none'
				? $t->setAll(Translation::NoSpaceInParentheses)
				: $t->warn('`spaces_inside_parentheses` with `space=single` has no equivalent; DressCode writes no space inside parentheses.'),
			'standardize_increment' => ['expressions.assignment.addingOne' => 'forbidden'],
			'standardize_not_equals' => ['expressions.comparison.notEquals' => 'exclamation'],
			'statement_indentation' => $indentByConfig,
			'static_lambda' => ['functions.staticClosure' => 'required'],
			'static_private_method' => ['classes.staticMethod' => 'required'],
			'strict_comparison' => ['expressions.comparison.loose' => 'forbidden'],
			'strict_param' => ['mistakes.strictArgument' => 'required'],
			'string_implicit_backslashes' => function (array $o, Translation $t) {
				$modes = [$o['double_quoted'] ?? 'escape', $o['heredoc'] ?? 'escape', $o['single_quoted'] ?? 'unescape'];
				if (in_array('unescape', $modes, true)) {
					$t->warn('`string_implicit_backslashes` unescapes some strings; DressCode always escapes the backslash.');
				}
				$t->set('literals.implicitBackslash', 'forbidden');
			},
			'string_length_to_empty' => ['hygiene.strlenEmptyTest' => 'forbidden'],
			'switch_case_semicolon_to_colon' => ['upgrading.php.caseSemicolon' => 'forbidden'],
			'switch_case_space' => ['spacing.switchCase' => 'compact'],
			'switch_continue_to_break' => function (array $o, Translation $t) {
				$t->warn('`switch_continue_to_break` rewrites the `continue`; DressCode only reports it.');
				$t->set('mistakes.continueInSwitch', 'forbidden');
			},
			'ternary_operator_spaces' => [
				'spacing.ternary' => 'spaced',
				'spacing.alignment.ternary' => 'optional',
			],
			'ternary_to_elvis_operator' => ['expressions.ternary.short' => 'required'],
			'ternary_to_null_coalescing' => ['expressions.coalesce' => 'required'],
			'trailing_comma_in_multiline' => function (array $o, Translation $t) {
				$elements = $o['elements'] ?? ['arrays'];
				if (in_array('array_destructuring', $elements, true)) {
					$t->warn(in_array('arrays', $elements, true)
						? '`trailing_comma_in_multiline` with `array_destructuring` is translated only for the short `[...]`, which `trailingComma` sets under the key `array`; a multi-line `list()` keeps its comma as written.'
						: '`trailing_comma_in_multiline` with `array_destructuring` and without `arrays` has no equivalent; DressCode decides the comma of a short `[...]` together with that of an array, under the key `array` of `trailingComma`, and a multi-line `list()` keeps its comma as written.');
				}
				$places = [
					'arrays' => 'multiline.trailingComma.array',
					'arguments' => 'multiline.trailingComma.argument',
					'parameters' => 'multiline.trailingComma.parameter',
					'match' => 'multiline.trailingComma.matchArm',
				];
				$t->setAll(array_fill_keys(array_values(array_intersect_key($places, array_flip($elements))), 'required'));
			},
			'trim_array_spaces' => Translation::NoSpaceInArrays,
			'type_declaration_spaces' => ['spacing.typeDeclaration' => 'compact'],
			'types_spaces' => fn(array $o, Translation $t) => ($o['space'] ?? 'none') === 'none'
				? $t->set('spacing.typeDeclaration', 'compact')
				: $t->warn('`types_spaces` with `space=single` has no equivalent; DressCode writes a type without whitespace around `|` and `&`.'),
			'unary_operator_spaces' => fn(array $o, Translation $t) => ($o['only_dec_inc'] ?? false)
				? $t->warn('`unary_operator_spaces` with `only_dec_inc=true` has no equivalent; DressCode decides the space after `-`, `+`, `~` and `@` with the one after `++` and `--`, so it leaves them all alone.')
				// the space after `!` is not_operator_with_successor_space's where the configuration has it too
				: $t->set('spacing.unaryOperator', 'compact')->prefer('spacing.logicalNot', 'compact'),
			'use_arrow_functions' => ['functions.arrowFunction.oneExpression' => 'required'],
			'visibility_required' => $visibility,
			'void_return' => function (array $o, Translation $t) {
				$t->warn('`void_return` adds only `void`; `types.declaration.return` also takes the type of `@return`.');
				$t->set('types.declaration.return', 'required');
				if ($o['fix_lambda'] ?? true) {
					$t->set('types.declaration.anonymousFunction', 'required');
				}
			},
			'whitespace_after_comma_in_array' => fn(array $o, Translation $t) => $t->setAll([
				'spacing.comma' => 'spaced',
				'spacing.alignment.comma' => ($o['ensure_single_space'] ?? false) ? 'forbidden' : 'optional',
			]),
			'yoda_style' => function (array $o, Translation $t) {
				$equal = array_key_exists('equal', $o) ? $o['equal'] : true;
				$identical = array_key_exists('identical', $o) ? $o['identical'] : true;
				if ($equal !== $identical || ($o['less_and_greater'] ?? null) !== null) {
					$t->warn('`yoda_style` decides `==`, `===`, `<` and `>` one by one, which DressCode decides together for the equality comparisons alone.');
				}

				$t->set('expressions.comparison.yoda', match ($identical) {
					true => 'required',
					false => 'forbidden',
					default => 'keep',
				});
			},
		];
	}


	/**
	 * Rules of a .php-cs-fixer.php, which returns a configuration object, or of a file returning the rules
	 * themselves, with the indent and the line ending the fixers of whitespace write, those of PHP CS Fixer where the
	 * object does not say. The file is executed in a process of its own, after the autoload of its project and PHP CS
	 * Fixer, which a project migrating from it has installed, in its vendor, among its tools or as an archive.
	 * @throws ConfigurationException
	 */
	public static function readConfig(string $file): ForeignRules
	{
		if (!is_file($file)) {
			throw new ConfigurationException("File `$file` does not exist.");
		}

		// the script is copied out, as a phar holding it is no file PHP runs a script of
		$temp = sys_get_temp_dir() . '/dresscode-fixer-config-' . bin2hex(random_bytes(6));
		FileSystem::copy(__DIR__ . '/read-php-cs-fixer-config.php', "$temp.php");
		try {
			[$exit, $output] = ProcessRunner::run(
				[...WorkerPool::buildPhpCommand() ?? [PHP_BINARY], "$temp.php", $file, "$temp.json"],
				dirname($file),
				self::ConfigTimeout,
			);
			$data = json_decode((string) @file_get_contents("$temp.json"), associative: true); // @ the process may have written nothing
		} finally {
			@unlink("$temp.php"); // @ the process may hold it still
			@unlink("$temp.json"); // @ or have written nothing
		}

		$error = is_array($data)
			? $data['error'] ?? null
			: ($exit === null ? 'it did not end in time' : (trim($output) ?: "exit code $exit"));
		return match (true) {
			$error === 'none' => throw new ConfigurationException("File `$file` returns neither rules nor a PHP CS Fixer configuration."),
			$error !== null => throw new ConfigurationException(
				(($data['missingFixer'] ?? false)
					? "File `$file` needs the classes of PHP CS Fixer, which DressCode finds neither in `vendor/` nor in `tools/`: "
					: "File `$file` cannot be read: ")
				. rtrim((string) $error, '.') . '.',
			),
			default => new ForeignRules((array) $data['rules'], indent: (string) $data['indent'], lineEnding: (string) $data['lineEnding']),
		};
	}


	/** @return array<string, string>  rule set => preset */
	public static function getSets(): array
	{
		return [
			'@PER' => 'dresscode/perCs',
			'@PER-CS' => 'dresscode/perCs',
			'@PER-CS1.0' => 'dresscode/perCs',
			'@PER-CS2.0' => 'dresscode/perCs',
			'@PER-CS3.0' => 'dresscode/perCs',
			'@PSR1' => 'dresscode/psr12',
			'@PSR2' => 'dresscode/psr12',
			'@PSR12' => 'dresscode/psr12',
			'@Symfony' => 'dresscode/symfony',
		];
	}


	/**
	 * The sets that move the code to a version of PHP, by the rules and sets each turns on, as PHP CS Fixer 3.95 defines
	 * them without `clean_namespace`, `no_unset_cast` and `normalize_index_brace`, which fix what PHP 8.0 no longer
	 * parses; `@PHP84Migration` is the older name of `@PHP8x4Migration`.
	 * @return array<string, array<string, true|array<string, mixed>>>
	 */
	public static function getMigrationSets(): array
	{
		$afterHeredoc = ['after_heredoc' => true];
		return [
			'@PHP5x4Migration' => ['array_syntax' => true],
			'@PHP5x6Migration:risky' => ['pow_to_exponentiation' => true],
			'@PHP7x0Migration' => ['@PHP5x4Migration' => true, 'ternary_to_null_coalescing' => true],
			'@PHP7x0Migration:risky' => [
				'@PHP5x6Migration:risky' => true,
				'combine_nested_dirname' => true,
				'declare_strict_types' => true,
				'non_printable_character' => true,
				'random_api_migration' => ['replacements' => [
					'mt_getrandmax' => 'getrandmax',
					'mt_rand' => 'random_int',
					'mt_srand' => 'srand',
					'rand' => 'random_int',
				]],
			],
			'@PHP7x1Migration' => ['@PHP7x0Migration' => true, 'list_syntax' => true, 'modifier_keywords' => true],
			'@PHP7x1Migration:risky' => ['@PHP7x0Migration:risky' => true, 'void_return' => true],
			'@PHP7x3Migration' => [
				'@PHP7x1Migration' => true,
				'heredoc_indentation' => true,
				'method_argument_space' => $afterHeredoc,
				'no_whitespace_before_comma_in_array' => $afterHeredoc,
				'trailing_comma_in_multiline' => $afterHeredoc,
			],
			'@PHP7x4Migration' => [
				'@PHP7x3Migration' => true,
				'assign_null_coalescing_to_coalesce_equal' => true,
				'short_scalar_cast' => true,
			],
			'@PHP7x4Migration:risky' => [
				'@PHP7x1Migration:risky' => true,
				'implode_call' => true,
				'no_alias_functions' => true,
				'use_arrow_functions' => true,
			],
			'@PHP8x0Migration' => ['@PHP7x4Migration' => true],
			'@PHP8x0Migration:risky' => [
				'@PHP7x4Migration:risky' => true,
				'get_class_to_class_keyword' => true,
				'modernize_strpos' => true,
				'no_alias_functions' => ['sets' => ['@all']],
				'no_php4_constructor' => true,
				'no_unneeded_final_method' => true,
				'no_unreachable_default_argument_value' => true,
			],
			'@PHP8x1Migration' => ['@PHP8x0Migration' => true, 'octal_notation' => true],
			'@PHP8x1Migration:risky' => ['@PHP8x0Migration:risky' => true],
			'@PHP8x2Migration' => ['@PHP8x1Migration' => true, 'simple_to_complex_string_variable' => true],
			'@PHP8x2Migration:risky' => ['@PHP8x1Migration:risky' => true, 'phpdoc_readonly_class_comment_to_keyword' => true],
			'@PHP8x3Migration' => ['@PHP8x2Migration' => true],
			'@PHP8x3Migration:risky' => ['@PHP8x2Migration:risky' => true],
			'@PHP8x4Migration' => [
				'@PHP8x3Migration' => true,
				'new_expression_parentheses' => true,
				'nullable_type_declaration_for_default_null_value' => true,
			],
			'@PHP8x4Migration:risky' => ['@PHP8x3Migration:risky' => true],
			'@PHP8x5Migration' => ['@PHP8x4Migration' => true, 'switch_case_semicolon_to_colon' => true],
			'@PHP8x5Migration:risky' => ['@PHP8x4Migration:risky' => true, 'modern_serialization_methods' => true],
		];
	}
}
