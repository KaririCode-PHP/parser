<?php

declare(strict_types=1);

/**
 * PHP-CS-Fixer configuration for KaririCode\Parser.
 * 
 * This configuration preserves ALL KaririCode premium comments,
 * including extensive PHPDoc (800-1200 lines), examples, benchmarks, and
 * detailed technical documentation.
 */

$finder = PhpCsFixer\Finder::create()
    ->in(__DIR__ . '/src')
    ->in(__DIR__ . '/tests')
    ->name('*.php')
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

$config = new PhpCsFixer\Config();

return $config
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        '@PHP84Migration' => true,

        // ===================================================================
        // COMMENT PRESERVATION RULES (CRITICAL)
        // ===================================================================

        // PHPDoc: DO NOT remove, DO NOT modify, DO NOT reorder
        'no_empty_phpdoc' => false,
        'no_superfluous_phpdoc_tags' => false, // CRITICAL!
        'phpdoc_no_useless_inheritdoc' => false,
        'phpdoc_no_access' => false,
        'phpdoc_no_package' => false,
        'phpdoc_summary' => false,
        'phpdoc_order' => false,
        'phpdoc_separation' => false,
        'phpdoc_tag_type' => false,
        'phpdoc_to_comment' => false,
        'phpdoc_add_missing_param_annotation' => false,
        'no_blank_lines_after_phpdoc' => false,

        // Inline comments: DO NOT modify
        'no_trailing_whitespace_in_comment' => false,
        'single_line_comment_style' => false,
        'multiline_comment_opening_closing' => false,

        // ===================================================================
        // BASIC FORMATTING RULES (MAINTAINED)
        // ===================================================================

        'array_syntax' => ['syntax' => 'short'],
        'binary_operator_spaces' => ['default' => 'single_space'],
        'blank_line_after_namespace' => true,
        'blank_line_after_opening_tag' => true,
        'cast_spaces' => ['space' => 'single'],
        'concat_space' => ['spacing' => 'one'],
        'declare_equal_normalize' => ['space' => 'none'],
        'declare_strict_types' => true,
        'fully_qualified_strict_types' => true,
        'function_typehint_space' => true,
        'global_namespace_import' => [
            'import_classes' => true,
            'import_constants' => true,
            'import_functions' => true,
        ],
        'lowercase_cast' => true,
        'method_argument_space' => ['on_multiline' => 'ensure_fully_multiline'],
        'native_function_casing' => true,
        'no_blank_lines_after_class_opening' => true,
        'no_empty_statement' => true,
        'no_extra_blank_lines' => ['tokens' => ['extra', 'throw', 'use']],
        'no_leading_import_slash' => true,
        'no_mixed_echo_print' => ['use' => 'echo'],
        'no_unused_imports' => true,
        'no_whitespace_in_blank_line' => true,
        'normalize_index_brace' => true,
        'object_operator_without_whitespace' => true,
        'ordered_imports' => [
            'sort_algorithm' => 'alpha',
            'imports_order' => ['class', 'function', 'const'],
        ],
        'phpdoc_align' => ['align' => 'vertical'],
        'phpdoc_indent' => true,
        'phpdoc_scalar' => true,
        'phpdoc_trim' => true,
        'phpdoc_types' => true,
        'return_type_declaration' => ['space_before' => 'none'],
        'short_scalar_cast' => true,
        'single_blank_line_before_namespace' => true,
        'single_class_element_per_statement' => true,
        'single_import_per_statement' => true,
        'single_line_after_imports' => true,
        'single_quote' => true,
        'standardize_not_equals' => true,
        'trailing_comma_in_multiline' => [
            'elements' => ['arrays', 'arguments', 'parameters'],
        ],
        'trim_array_spaces' => true,
        'unary_operator_spaces' => true,
        'whitespace_after_comma_in_array' => true,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.cache')
    ->setLineEnding("\n");
