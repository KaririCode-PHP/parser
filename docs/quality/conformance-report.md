# Conformance report

Parser revision `efa3616`; nikic/php-parser v5.9.0. Each target is compiled by the Zend version of the same minor (`php -n -l`).

| Target | Zend | Origin | Cases | Zend rejects | Agree | Parser rejects valid code | Parser accepts invalid code | Parser crashes | nikic rejects valid code | nikic accepts invalid code | Deprecations: same / missing / extra |
|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---|
| Php84 | 8.4.28 | php-src | 27,133 | 1,264 | 26,415 (97.35 %) | 9 | 709 | 0 | 0 | 1,019 | 67 / 3 / 3 |
| Php84 | 8.4.28 | packages | 15,808 | 21 | 15,807 (99.99 %) | 0 | 1 | 0 | 0 | 17 | 3 / 0 / 0 |
| Php85 | 8.5.13 | php-src | 27,133 | 1,082 | 26,418 (97.36 %) | 9 | 706 | 0 | 0 | 901 | 228 / 15 / 5 |
| Php85 | 8.5.13 | packages | 15,808 | 5 | 15,807 (99.99 %) | 0 | 1 | 0 | 0 | 2 | 3 / 0 / 0 |
| Php86 | 8.6.0 | php-src | 27,133 | 907 | 26,425 (97.39 %) | 9 | 699 | 0 | 0 | 726 | 333 / 18 / 5 |
| Php86 | 8.6.0 | packages | 15,808 | 4 | 15,807 (99.99 %) | 0 | 1 | 0 | 0 | 1 | 7 / 0 / 0 |

Skipped before comparison (per run): php-src: INI sets zend.multibyte 117; php-src: INI sets short_open_tag 21; php-src: external FILE 504; php-src: no FILE section 45; duplicate sources 43,281.

### The parser rejects what Zend compiles — Php84, php-src

| Cases | First parser error (pass — message shape) | Examples |
|---:|---|---|
| 2 | Parse — Cannot use lexical variable $… as a parameter name | `php-8.6.0/Zend/tests/assert/expect_015.phpt`, `php-8.5.13/Zend/tests/assert/expect_015.phpt` |
| 2 | Parse — Expected Semicolon, got '…' | `php-8.6.0/Zend/tests/constants/halt_compiler/halt01.phpt`, `php-8.6.0/Zend/tests/constants/halt_compiler/halt02.phpt` |
| 2 | Parse — Unterminated or empty interpolation | `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-complex-test2.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-complex-test4.phpt` |
| 2 | Lex — Invalid character U+N | `php-8.6.0/ext/phar/tests/gh14603.phpt`, `php-8.5.13/ext/phar/tests/gh14603.phpt` |
| 1 | Parse — Resource limit exceeded: parser recursion | `php-8.6.0/Zend/tests/stack_limit/stack_limit_013.phpt` |

### The parser accepts what Zend rejects — Php84, php-src

| Cases | Zend message shape | Examples |
|---:|---|---|
| 21 | Fatal error: Attribute "…" cannot target class constant (allowed targets: method) | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_constant.phpt`, `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_enum_case.phpt` |
| 20 | Fatal error: Attribute "…" cannot target property (allowed targets: method) | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_prop.phpt`, `php-8.6.0/Zend/tests/attributes/override/properties_01.phpt` |
| 12 | Fatal error: Attribute "…" cannot target class (allowed targets: function, method, class constant) | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/validator_Deprecated.phpt`, `php-8.6.0/Zend/tests/attributes/deprecated/error_on_class.phpt` |
| 10 | Parse error: syntax error, unexpected identifier "…" | `php-8.6.0/Zend/tests/numeric_literal_separator/bug78454_1.phpt`, `php-8.6.0/Zend/tests/numeric_literal_separator/bug78454_2.phpt` |
| 9 | Fatal error: X::y() has #[\Override] attribute, but no matching parent method exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_method.phpt`, `php-8.6.0/Zend/tests/attributes/override/003.phpt` |
| 9 | Parse error: Invalid indentation - tabs and spaces cannot be mixed | `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-error1.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-error12.phpt` |
| 9 | Fatal error: Cannot use "…" when no class scope is active | `php-8.6.0/Zend/tests/property_hooks/parent_get_not_in_class.phpt`, `php-8.6.0/Zend/tests/return_types/024.phpt` |
| 7 | Parse error: Invalid body indentation level (expecting an indentation level of at least N) | `php-8.6.0/Zend/tests/grammar/bug78363.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/bug76439_2.phpt` |
| 6 | Fatal error: Multiple access type modifiers are not allowed | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_001.phpt`, `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_002.phpt` |
| 6 | Fatal error: strict_types declaration must be the very first statement in the script | `php-8.6.0/Zend/tests/gh19719.phpt`, `php-8.6.0/Zend/tests/type_declarations/scalar_strict_declaration_placement_001.phpt` |
| 6 | Fatal error: X::y(): Parameter #N ($…) must be of type string when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_011.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_012.phpt` |
| 6 | Fatal error: Cannot redeclare static A::$… as non static B::$… | `php-8.6.0/tests/classes/property_override_protectedStatic_private.phpt`, `php-8.6.0/tests/classes/property_override_protectedStatic_protected.phpt` |
| 6 | Fatal error: Cannot redeclare non static A::$… as static B::$… | `php-8.6.0/tests/classes/property_override_protected_privateStatic.phpt`, `php-8.6.0/tests/classes/property_override_protected_protectedStatic.phpt` |
| 5 | Fatal error: Static property may not have asymmetric visibility | `php-8.6.0/Zend/tests/asymmetric_visibility/static_props.phpt`, `php-8.6.0/ext/reflection/tests/ReflectionProperty_isReadable_static.phpt` |
| 5 | Parse error: syntax error, unexpected token "…", expecting identifier | `php-8.6.0/Zend/tests/exit/define_die_constant.phpt`, `php-8.6.0/Zend/tests/exit/define_die_constant_namespace.phpt` |
| 5 | Fatal error: X::y(): Return type must be void when declared | `php-8.6.0/Zend/tests/return_types/019.phpt`, `php-8.6.0/Zend/tests/return_types/033.phpt` |
| 5 | Parse error: Invalid UTF-N codepoint escape sequence | `php-8.6.0/tests/lang/string/unicode_escape_empty.phpt`, `php-8.6.0/tests/lang/string/unicode_escape_incomplete.phpt` |
| 4 | Fatal error: Cannot use the final modifier on an abstract method | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_007.phpt`, `php-8.6.0/tests/classes/abstract_final.phpt` |
| 4 | Fatal error: Constant expression contains invalid operations | `php-8.6.0/Zend/tests/attributes/010_unsupported_const_expression.phpt`, `php-8.6.0/Zend/tests/enum/backed-int-const-invalid-expr.phpt` |
| 4 | Fatal error: Illegal class name | `php-8.6.0/Zend/tests/bug69805.phpt`, `php-8.6.0/Zend/tests/bug70782.phpt` |
| 4 | Fatal error: Cannot use positional argument after named argument | `php-8.6.0/Zend/tests/call_user_functions/call_user_func_array_array_slice_named_args.phpt`, `php-8.6.0/Zend/tests/constexpr/new_positional_after_named.phpt` |
| 4 | Fatal error: Method X::y() cannot take arguments | `php-8.6.0/Zend/tests/enum/debugInfo/param_validation.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_serialize.phpt` |
| 4 | Fatal error: Enum Foo cannot include properties | `php-8.6.0/Zend/tests/enum/no-name-property.phpt`, `php-8.6.0/Zend/tests/enum/no-properties.phpt` |
| 4 | Fatal error: Case Bar of non-backed enum Foo must not have a value | `php-8.6.0/Zend/tests/enum/non-backed-enum-with-expr-value.phpt`, `php-8.6.0/Zend/tests/enum/non-backed-enum-with-int-value.phpt` |
| 4 | Fatal error: '…' into loop or switch statement is disallowed | `php-8.6.0/Zend/tests/jump/jump07.phpt`, `php-8.6.0/Zend/tests/jump/jump08.phpt` |
| … | 400 more shapes | |

### The parser accepts what Zend rejects — Php84, packages

| Cases | Zend message shape | Examples |
|---:|---|---|
| 1 | Fatal error: strict_types declaration must be the very first statement in the script | `packages/phpunit/php-code-coverage/tests/_files/source_with_inline_html.php` |

### The parser rejects what Zend compiles — Php85, php-src

| Cases | First parser error (pass — message shape) | Examples |
|---:|---|---|
| 2 | Parse — Cannot use lexical variable $… as a parameter name | `php-8.6.0/Zend/tests/assert/expect_015.phpt`, `php-8.5.13/Zend/tests/assert/expect_015.phpt` |
| 2 | Parse — Expected Semicolon, got '…' | `php-8.6.0/Zend/tests/constants/halt_compiler/halt01.phpt`, `php-8.6.0/Zend/tests/constants/halt_compiler/halt02.phpt` |
| 2 | Parse — Unterminated or empty interpolation | `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-complex-test2.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-complex-test4.phpt` |
| 2 | Lex — Invalid character U+N | `php-8.6.0/ext/phar/tests/gh14603.phpt`, `php-8.5.13/ext/phar/tests/gh14603.phpt` |
| 1 | Parse — Resource limit exceeded: parser recursion | `php-8.6.0/Zend/tests/stack_limit/stack_limit_013.phpt` |

### The parser accepts what Zend rejects — Php85, php-src

| Cases | Zend message shape | Examples |
|---:|---|---|
| 19 | Fatal error: Attribute "…" cannot target class constant (allowed targets: method, property) | `php-8.6.0/Zend/tests/attributes/override/constants/anon_failure.phpt`, `php-8.6.0/Zend/tests/attributes/override/constants/anon_interface.phpt` |
| 10 | Parse error: syntax error, unexpected identifier "…" | `php-8.6.0/Zend/tests/numeric_literal_separator/bug78454_1.phpt`, `php-8.6.0/Zend/tests/numeric_literal_separator/bug78454_2.phpt` |
| 9 | Fatal error: X::y() has #[\Override] attribute, but no matching parent method exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_method.phpt`, `php-8.6.0/Zend/tests/attributes/override/003.phpt` |
| 9 | Parse error: Invalid indentation - tabs and spaces cannot be mixed | `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-error1.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-error12.phpt` |
| 8 | Fatal error: Cannot use "…" when no class scope is active | `php-8.6.0/Zend/tests/property_hooks/parent_get_not_in_class.phpt`, `php-8.6.0/Zend/tests/return_types/024.phpt` |
| 8 | Fatal error: Duplicate type Foo is redundant | `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_parent_type.phpt`, `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_self_type.phpt` |
| 7 | Fatal error: Cannot override final property A::$… | `php-8.6.0/Zend/tests/asymmetric_visibility/override_private_public.phpt`, `php-8.6.0/Zend/tests/property_hooks/final_prop.phpt` |
| 7 | Parse error: Invalid body indentation level (expecting an indentation level of at least N) | `php-8.6.0/Zend/tests/grammar/bug78363.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/bug76439_2.phpt` |
| 6 | Fatal error: Multiple access type modifiers are not allowed | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_001.phpt`, `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_002.phpt` |
| 6 | Fatal error: X::y(): Parameter #N ($…) must be of type string when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_011.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_012.phpt` |
| 6 | Fatal error: Cannot redeclare static A::$… as non static B::$… | `php-8.6.0/tests/classes/property_override_protectedStatic_private.phpt`, `php-8.6.0/tests/classes/property_override_protectedStatic_protected.phpt` |
| 6 | Fatal error: Cannot redeclare non static A::$… as static B::$… | `php-8.6.0/tests/classes/property_override_protected_privateStatic.phpt`, `php-8.6.0/tests/classes/property_override_protected_protectedStatic.phpt` |
| 5 | Fatal error: C::$… has #[\Override] attribute, but no matching parent property exists | `php-8.6.0/Zend/tests/attributes/override/properties_02.phpt`, `php-8.6.0/Zend/tests/attributes/override/properties_09.phpt` |
| 5 | Parse error: syntax error, unexpected token "…", expecting identifier | `php-8.6.0/Zend/tests/exit/define_die_constant.phpt`, `php-8.6.0/Zend/tests/exit/define_die_constant_namespace.phpt` |
| 5 | Fatal error: X::y(): Return type must be void when declared | `php-8.6.0/Zend/tests/return_types/019.phpt`, `php-8.6.0/Zend/tests/return_types/033.phpt` |
| 5 | Fatal error: Type declaration '…' must be unqualified | `php-8.6.0/Zend/tests/type_declarations/iterable/bug76198.phpt`, `php-8.6.0/Zend/tests/type_declarations/relative_types/static/fully_qualified_static.phpt` |
| 5 | Parse error: Invalid UTF-N codepoint escape sequence | `php-8.6.0/tests/lang/string/unicode_escape_empty.phpt`, `php-8.6.0/tests/lang/string/unicode_escape_incomplete.phpt` |
| 4 | Fatal error: Cannot use the final modifier on an abstract method | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_007.phpt`, `php-8.6.0/tests/classes/abstract_final.phpt` |
| 4 | Fatal error: Constant expression contains invalid operations | `php-8.6.0/Zend/tests/attributes/010_unsupported_const_expression.phpt`, `php-8.6.0/Zend/tests/enum/backed-int-const-invalid-expr.phpt` |
| 4 | Fatal error: Illegal class name | `php-8.6.0/Zend/tests/bug69805.phpt`, `php-8.6.0/Zend/tests/bug70782.phpt` |
| 4 | Fatal error: Cannot use positional argument after named argument | `php-8.6.0/Zend/tests/call_user_functions/call_user_func_array_array_slice_named_args.phpt`, `php-8.6.0/Zend/tests/constexpr/new_positional_after_named.phpt` |
| 4 | Fatal error: Method X::y() cannot take arguments | `php-8.6.0/Zend/tests/enum/debugInfo/param_validation.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_serialize.phpt` |
| 4 | Fatal error: Enum Foo cannot include properties | `php-8.6.0/Zend/tests/enum/no-name-property.phpt`, `php-8.6.0/Zend/tests/enum/no-properties.phpt` |
| 4 | Fatal error: Case Bar of non-backed enum Foo must not have a value | `php-8.6.0/Zend/tests/enum/non-backed-enum-with-expr-value.phpt`, `php-8.6.0/Zend/tests/enum/non-backed-enum-with-int-value.phpt` |
| 4 | Fatal error: '…' into loop or switch statement is disallowed | `php-8.6.0/Zend/tests/jump/jump07.phpt`, `php-8.6.0/Zend/tests/jump/jump08.phpt` |
| … | 417 more shapes | |

### The parser accepts what Zend rejects — Php85, packages

| Cases | Zend message shape | Examples |
|---:|---|---|
| 1 | Fatal error: strict_types declaration must be the very first statement in the script | `packages/phpunit/php-code-coverage/tests/_files/source_with_inline_html.php` |

### The parser rejects what Zend compiles — Php86, php-src

| Cases | First parser error (pass — message shape) | Examples |
|---:|---|---|
| 2 | Parse — Cannot use lexical variable $… as a parameter name | `php-8.6.0/Zend/tests/assert/expect_015.phpt`, `php-8.5.13/Zend/tests/assert/expect_015.phpt` |
| 2 | Parse — Expected Semicolon, got '…' | `php-8.6.0/Zend/tests/constants/halt_compiler/halt01.phpt`, `php-8.6.0/Zend/tests/constants/halt_compiler/halt02.phpt` |
| 2 | Parse — Unterminated or empty interpolation | `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-complex-test2.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-complex-test4.phpt` |
| 2 | Lex — Invalid character U+N | `php-8.6.0/ext/phar/tests/gh14603.phpt`, `php-8.5.13/ext/phar/tests/gh14603.phpt` |
| 1 | Parse — Resource limit exceeded: parser recursion | `php-8.6.0/Zend/tests/stack_limit/stack_limit_013.phpt` |

### The parser accepts what Zend rejects — Php86, php-src

| Cases | Zend message shape | Examples |
|---:|---|---|
| 10 | Parse error: syntax error, unexpected identifier "…" | `php-8.6.0/Zend/tests/numeric_literal_separator/bug78454_1.phpt`, `php-8.6.0/Zend/tests/numeric_literal_separator/bug78454_2.phpt` |
| 9 | Fatal error: X::y() has #[\Override] attribute, but no matching parent method exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_method.phpt`, `php-8.6.0/Zend/tests/attributes/override/003.phpt` |
| 9 | Parse error: Invalid indentation - tabs and spaces cannot be mixed | `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-error1.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/flexible-heredoc-error12.phpt` |
| 8 | Fatal error: Cannot use "…" when no class scope is active | `php-8.6.0/Zend/tests/property_hooks/parent_get_not_in_class.phpt`, `php-8.6.0/Zend/tests/return_types/024.phpt` |
| 8 | Fatal error: Duplicate type Foo is redundant | `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_parent_type.phpt`, `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_self_type.phpt` |
| 7 | Fatal error: Cannot override final property A::$… | `php-8.6.0/Zend/tests/asymmetric_visibility/override_private_public.phpt`, `php-8.6.0/Zend/tests/property_hooks/final_prop.phpt` |
| 7 | Parse error: Invalid body indentation level (expecting an indentation level of at least N) | `php-8.6.0/Zend/tests/grammar/bug78363.phpt`, `php-8.6.0/Zend/tests/heredoc_nowdoc/bug76439_2.phpt` |
| 6 | Fatal error: Multiple access type modifiers are not allowed | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_001.phpt`, `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_002.phpt` |
| 6 | Fatal error: X::y has #[\Override] attribute, but no matching parent constant exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_constant.phpt`, `php-8.6.0/Zend/tests/attributes/override/constants/failure.phpt` |
| 6 | Fatal error: X::y(): Parameter #N ($…) must be of type string when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_011.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_012.phpt` |
| 6 | Fatal error: Cannot redeclare static A::$… as non static B::$… | `php-8.6.0/tests/classes/property_override_protectedStatic_private.phpt`, `php-8.6.0/tests/classes/property_override_protectedStatic_protected.phpt` |
| 6 | Fatal error: Cannot redeclare non static A::$… as static B::$… | `php-8.6.0/tests/classes/property_override_protected_privateStatic.phpt`, `php-8.6.0/tests/classes/property_override_protected_protectedStatic.phpt` |
| 5 | Fatal error: Constant expression contains invalid operations | `php-8.6.0/Zend/tests/attributes/010_unsupported_const_expression.phpt`, `php-8.6.0/Zend/tests/enum/backed-int-const-invalid-expr.phpt` |
| 5 | Fatal error: C::$… has #[\Override] attribute, but no matching parent property exists | `php-8.6.0/Zend/tests/attributes/override/properties_02.phpt`, `php-8.6.0/Zend/tests/attributes/override/properties_09.phpt` |
| 5 | Parse error: syntax error, unexpected token "…", expecting identifier | `php-8.6.0/Zend/tests/exit/define_die_constant.phpt`, `php-8.6.0/Zend/tests/exit/define_die_constant_namespace.phpt` |
| 5 | Fatal error: Cannot take reference of a nullsafe chain | `php-8.6.0/Zend/tests/gh20628_001.phpt`, `php-8.6.0/Zend/tests/nullsafe_operator/017.phpt` |
| 5 | Fatal error: X::y(): Return type must be void when declared | `php-8.6.0/Zend/tests/return_types/019.phpt`, `php-8.6.0/Zend/tests/return_types/033.phpt` |
| 5 | Fatal error: Type declaration '…' must be unqualified | `php-8.6.0/Zend/tests/type_declarations/iterable/bug76198.phpt`, `php-8.6.0/Zend/tests/type_declarations/relative_types/static/fully_qualified_static.phpt` |
| 5 | Parse error: Invalid UTF-N codepoint escape sequence | `php-8.6.0/tests/lang/string/unicode_escape_empty.phpt`, `php-8.6.0/tests/lang/string/unicode_escape_incomplete.phpt` |
| 4 | Fatal error: Cannot use the final modifier on an abstract method | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_007.phpt`, `php-8.6.0/tests/classes/abstract_final.phpt` |
| 4 | Fatal error: Illegal class name | `php-8.6.0/Zend/tests/bug69805.phpt`, `php-8.6.0/Zend/tests/bug70782.phpt` |
| 4 | Fatal error: Cannot use positional argument after named argument | `php-8.6.0/Zend/tests/call_user_functions/call_user_func_array_array_slice_named_args.phpt`, `php-8.6.0/Zend/tests/constexpr/new_positional_after_named.phpt` |
| 4 | Fatal error: Method X::y() cannot take arguments | `php-8.6.0/Zend/tests/enum/debugInfo/param_validation.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_serialize.phpt` |
| 4 | Fatal error: Enum Foo cannot include properties | `php-8.6.0/Zend/tests/enum/no-name-property.phpt`, `php-8.6.0/Zend/tests/enum/no-properties.phpt` |
| 4 | Fatal error: Case Bar of non-backed enum Foo must not have a value | `php-8.6.0/Zend/tests/enum/non-backed-enum-with-expr-value.phpt`, `php-8.6.0/Zend/tests/enum/non-backed-enum-with-int-value.phpt` |
| … | 420 more shapes | |

### The parser accepts what Zend rejects — Php86, packages

| Cases | Zend message shape | Examples |
|---:|---|---|
| 1 | Fatal error: strict_types declaration must be the very first statement in the script | `packages/phpunit/php-code-coverage/tests/_files/source_with_inline_html.php` |
