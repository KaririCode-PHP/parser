# Conformance report

Parser revision `b9ca750`, the parser alone; nikic/php-parser v5.10.0. Each target is compiled by the Zend version of the same minor (`php -n -l`).

| Target | Zend | Origin | Cases | Zend rejects | Agree | Parser rejects valid code | Parser accepts invalid code | Parser crashes | nikic rejects valid code | nikic accepts invalid code | Deprecations: same / missing / extra |
|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---|
| Php84 | 8.4.28 | php-src | 27,133 | 1,264 | 26,480 (97.59 %) | 1 | 652 | 0 | 0 | 1,014 | 72 / 2 / 0 |
| Php84 | 8.4.28 | packages | 15,808 | 21 | 15,807 (99.99 %) | 0 | 1 | 0 | 0 | 17 | 3 / 0 / 0 |
| Php85 | 8.5.13 | php-src | 27,133 | 1,082 | 26,484 (97.61 %) | 1 | 648 | 0 | 0 | 896 | 233 / 14 / 0 |
| Php85 | 8.5.13 | packages | 15,808 | 5 | 15,807 (99.99 %) | 0 | 1 | 0 | 0 | 2 | 3 / 0 / 0 |
| Php86 | 8.6.0 | php-src | 27,133 | 907 | 26,492 (97.64 %) | 1 | 640 | 0 | 0 | 721 | 339 / 16 / 0 |
| Php86 | 8.6.0 | packages | 15,808 | 4 | 15,807 (99.99 %) | 0 | 1 | 0 | 0 | 1 | 7 / 0 / 0 |

Skipped before comparison (per run): php-src: INI sets zend.multibyte 117; php-src: INI sets short_open_tag 21; php-src: external FILE 504; php-src: no FILE section 45; duplicate sources 43,281.

### The parser rejects what Zend compiles — Php84, php-src

| Cases | First parser error (pass — message shape) | Examples |
|---:|---|---|
| 1 | Parse — Resource limit exceeded: parser recursion | `php-8.6.0/Zend/tests/stack_limit/stack_limit_013.phpt` |

### The parser accepts what Zend rejects — Php84, php-src

| Cases | Zend message shape | Examples |
|---:|---|---|
| 21 | Fatal error: Attribute "…" cannot target class constant (allowed targets: method) | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_constant.phpt`, `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_enum_case.phpt` |
| 20 | Fatal error: Attribute "…" cannot target property (allowed targets: method) | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_prop.phpt`, `php-8.6.0/Zend/tests/attributes/override/properties_01.phpt` |
| 12 | Fatal error: Attribute "…" cannot target class (allowed targets: function, method, class constant) | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/validator_Deprecated.phpt`, `php-8.6.0/Zend/tests/attributes/deprecated/error_on_class.phpt` |
| 9 | Fatal error: X::y() has #[\Override] attribute, but no matching parent method exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_method.phpt`, `php-8.6.0/Zend/tests/attributes/override/003.phpt` |
| 9 | Fatal error: Cannot use "…" when no class scope is active | `php-8.6.0/Zend/tests/property_hooks/parent_get_not_in_class.phpt`, `php-8.6.0/Zend/tests/return_types/024.phpt` |
| 6 | Fatal error: Multiple access type modifiers are not allowed | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_001.phpt`, `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_002.phpt` |
| 6 | Fatal error: strict_types declaration must be the very first statement in the script | `php-8.6.0/Zend/tests/gh19719.phpt`, `php-8.6.0/Zend/tests/type_declarations/scalar_strict_declaration_placement_001.phpt` |
| 6 | Fatal error: X::y(): Parameter #N ($…) must be of type string when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_011.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_012.phpt` |
| 6 | Fatal error: Cannot redeclare static A::$… as non static B::$… | `php-8.6.0/tests/classes/property_override_protectedStatic_private.phpt`, `php-8.6.0/tests/classes/property_override_protectedStatic_protected.phpt` |
| 6 | Fatal error: Cannot redeclare non static A::$… as static B::$… | `php-8.6.0/tests/classes/property_override_protected_privateStatic.phpt`, `php-8.6.0/tests/classes/property_override_protected_protectedStatic.phpt` |
| 5 | Fatal error: Static property may not have asymmetric visibility | `php-8.6.0/Zend/tests/asymmetric_visibility/static_props.phpt`, `php-8.6.0/ext/reflection/tests/ReflectionProperty_isReadable_static.phpt` |
| 5 | Fatal error: X::y(): Return type must be void when declared | `php-8.6.0/Zend/tests/return_types/019.phpt`, `php-8.6.0/Zend/tests/return_types/033.phpt` |
| 4 | Fatal error: Cannot use the final modifier on an abstract method | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_007.phpt`, `php-8.6.0/tests/classes/abstract_final.phpt` |
| 4 | Fatal error: Constant expression contains invalid operations | `php-8.6.0/Zend/tests/attributes/010_unsupported_const_expression.phpt`, `php-8.6.0/Zend/tests/enum/backed-int-const-invalid-expr.phpt` |
| 4 | Fatal error: Illegal class name | `php-8.6.0/Zend/tests/bug69805.phpt`, `php-8.6.0/Zend/tests/bug70782.phpt` |
| 4 | Fatal error: Cannot use positional argument after named argument | `php-8.6.0/Zend/tests/call_user_functions/call_user_func_array_array_slice_named_args.phpt`, `php-8.6.0/Zend/tests/constexpr/new_positional_after_named.phpt` |
| 4 | Fatal error: Method X::y() cannot take arguments | `php-8.6.0/Zend/tests/enum/debugInfo/param_validation.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_serialize.phpt` |
| 4 | Fatal error: Enum Foo cannot include properties | `php-8.6.0/Zend/tests/enum/no-name-property.phpt`, `php-8.6.0/Zend/tests/enum/no-properties.phpt` |
| 4 | Fatal error: Case Bar of non-backed enum Foo must not have a value | `php-8.6.0/Zend/tests/enum/non-backed-enum-with-expr-value.phpt`, `php-8.6.0/Zend/tests/enum/non-backed-enum-with-int-value.phpt` |
| 4 | Fatal error: '…' into loop or switch statement is disallowed | `php-8.6.0/Zend/tests/jump/jump07.phpt`, `php-8.6.0/Zend/tests/jump/jump08.phpt` |
| 4 | Fatal error: X::y(): Parameter #N ($…) must be of type array when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_016.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_018.phpt` |
| 4 | Fatal error: A never-returning function must not return | `php-8.6.0/Zend/tests/return_types/never_disallowed1.phpt`, `php-8.6.0/Zend/tests/return_types/never_disallowed2.phpt` |
| 4 | Fatal error: Cannot use $… as parameter | `php-8.6.0/Zend/tests/this-reserved/bug41117_1.phpt`, `php-8.6.0/Zend/tests/this-reserved/bug71737.phpt` |
| 4 | Fatal error: jump out of a finally block is disallowed | `php-8.6.0/Zend/tests/try/try_finally_005.phpt`, `php-8.6.0/Zend/tests/try/try_finally_007.phpt` |
| 4 | Fatal error: Duplicate type array is redundant | `php-8.6.0/Zend/tests/type_declarations/iterable/iterable_alias_redundancy_array_1.phpt`, `php-8.6.0/Zend/tests/type_declarations/iterable/iterable_alias_redundancy_array_2.phpt` |
| … | 382 more shapes | |

### The parser accepts what Zend rejects — Php84, packages

| Cases | Zend message shape | Examples |
|---:|---|---|
| 1 | Fatal error: strict_types declaration must be the very first statement in the script | `packages/phpunit/php-code-coverage/tests/_files/source_with_inline_html.php` |

### The parser rejects what Zend compiles — Php85, php-src

| Cases | First parser error (pass — message shape) | Examples |
|---:|---|---|
| 1 | Parse — Resource limit exceeded: parser recursion | `php-8.6.0/Zend/tests/stack_limit/stack_limit_013.phpt` |

### The parser accepts what Zend rejects — Php85, php-src

| Cases | Zend message shape | Examples |
|---:|---|---|
| 19 | Fatal error: Attribute "…" cannot target class constant (allowed targets: method, property) | `php-8.6.0/Zend/tests/attributes/override/constants/anon_failure.phpt`, `php-8.6.0/Zend/tests/attributes/override/constants/anon_interface.phpt` |
| 9 | Fatal error: X::y() has #[\Override] attribute, but no matching parent method exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_method.phpt`, `php-8.6.0/Zend/tests/attributes/override/003.phpt` |
| 8 | Fatal error: Cannot use "…" when no class scope is active | `php-8.6.0/Zend/tests/property_hooks/parent_get_not_in_class.phpt`, `php-8.6.0/Zend/tests/return_types/024.phpt` |
| 8 | Fatal error: Duplicate type Foo is redundant | `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_parent_type.phpt`, `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_self_type.phpt` |
| 7 | Fatal error: Cannot override final property A::$… | `php-8.6.0/Zend/tests/asymmetric_visibility/override_private_public.phpt`, `php-8.6.0/Zend/tests/property_hooks/final_prop.phpt` |
| 6 | Fatal error: Multiple access type modifiers are not allowed | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_001.phpt`, `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_002.phpt` |
| 6 | Fatal error: X::y(): Parameter #N ($…) must be of type string when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_011.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_012.phpt` |
| 6 | Fatal error: Cannot redeclare static A::$… as non static B::$… | `php-8.6.0/tests/classes/property_override_protectedStatic_private.phpt`, `php-8.6.0/tests/classes/property_override_protectedStatic_protected.phpt` |
| 6 | Fatal error: Cannot redeclare non static A::$… as static B::$… | `php-8.6.0/tests/classes/property_override_protected_privateStatic.phpt`, `php-8.6.0/tests/classes/property_override_protected_protectedStatic.phpt` |
| 5 | Fatal error: C::$… has #[\Override] attribute, but no matching parent property exists | `php-8.6.0/Zend/tests/attributes/override/properties_02.phpt`, `php-8.6.0/Zend/tests/attributes/override/properties_09.phpt` |
| 5 | Fatal error: X::y(): Return type must be void when declared | `php-8.6.0/Zend/tests/return_types/019.phpt`, `php-8.6.0/Zend/tests/return_types/033.phpt` |
| 5 | Fatal error: Type declaration '…' must be unqualified | `php-8.6.0/Zend/tests/type_declarations/iterable/bug76198.phpt`, `php-8.6.0/Zend/tests/type_declarations/relative_types/static/fully_qualified_static.phpt` |
| 4 | Fatal error: Cannot use the final modifier on an abstract method | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_007.phpt`, `php-8.6.0/tests/classes/abstract_final.phpt` |
| 4 | Fatal error: Constant expression contains invalid operations | `php-8.6.0/Zend/tests/attributes/010_unsupported_const_expression.phpt`, `php-8.6.0/Zend/tests/enum/backed-int-const-invalid-expr.phpt` |
| 4 | Fatal error: Illegal class name | `php-8.6.0/Zend/tests/bug69805.phpt`, `php-8.6.0/Zend/tests/bug70782.phpt` |
| 4 | Fatal error: Cannot use positional argument after named argument | `php-8.6.0/Zend/tests/call_user_functions/call_user_func_array_array_slice_named_args.phpt`, `php-8.6.0/Zend/tests/constexpr/new_positional_after_named.phpt` |
| 4 | Fatal error: Method X::y() cannot take arguments | `php-8.6.0/Zend/tests/enum/debugInfo/param_validation.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_serialize.phpt` |
| 4 | Fatal error: Enum Foo cannot include properties | `php-8.6.0/Zend/tests/enum/no-name-property.phpt`, `php-8.6.0/Zend/tests/enum/no-properties.phpt` |
| 4 | Fatal error: Case Bar of non-backed enum Foo must not have a value | `php-8.6.0/Zend/tests/enum/non-backed-enum-with-expr-value.phpt`, `php-8.6.0/Zend/tests/enum/non-backed-enum-with-int-value.phpt` |
| 4 | Fatal error: '…' into loop or switch statement is disallowed | `php-8.6.0/Zend/tests/jump/jump07.phpt`, `php-8.6.0/Zend/tests/jump/jump08.phpt` |
| 4 | Fatal error: X::y(): Parameter #N ($…) must be of type array when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_016.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_018.phpt` |
| 4 | Fatal error: A never-returning function must not return | `php-8.6.0/Zend/tests/return_types/never_disallowed1.phpt`, `php-8.6.0/Zend/tests/return_types/never_disallowed2.phpt` |
| 4 | Fatal error: Cannot use $… as parameter | `php-8.6.0/Zend/tests/this-reserved/bug41117_1.phpt`, `php-8.6.0/Zend/tests/this-reserved/bug71737.phpt` |
| 4 | Fatal error: jump out of a finally block is disallowed | `php-8.6.0/Zend/tests/try/try_finally_005.phpt`, `php-8.6.0/Zend/tests/try/try_finally_007.phpt` |
| 4 | Fatal error: Duplicate type array is redundant | `php-8.6.0/Zend/tests/type_declarations/iterable/iterable_alias_redundancy_array_1.phpt`, `php-8.6.0/Zend/tests/type_declarations/iterable/iterable_alias_redundancy_array_2.phpt` |
| … | 399 more shapes | |

### The parser accepts what Zend rejects — Php85, packages

| Cases | Zend message shape | Examples |
|---:|---|---|
| 1 | Fatal error: strict_types declaration must be the very first statement in the script | `packages/phpunit/php-code-coverage/tests/_files/source_with_inline_html.php` |

### The parser rejects what Zend compiles — Php86, php-src

| Cases | First parser error (pass — message shape) | Examples |
|---:|---|---|
| 1 | Parse — Resource limit exceeded: parser recursion | `php-8.6.0/Zend/tests/stack_limit/stack_limit_013.phpt` |

### The parser accepts what Zend rejects — Php86, php-src

| Cases | Zend message shape | Examples |
|---:|---|---|
| 9 | Fatal error: X::y() has #[\Override] attribute, but no matching parent method exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_method.phpt`, `php-8.6.0/Zend/tests/attributes/override/003.phpt` |
| 8 | Fatal error: Cannot use "…" when no class scope is active | `php-8.6.0/Zend/tests/property_hooks/parent_get_not_in_class.phpt`, `php-8.6.0/Zend/tests/return_types/024.phpt` |
| 8 | Fatal error: Duplicate type Foo is redundant | `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_parent_type.phpt`, `php-8.6.0/Zend/tests/type_declarations/union_types/redundant_types/duplicate_case_sensitive_relative_class_self_type.phpt` |
| 7 | Fatal error: Cannot override final property A::$… | `php-8.6.0/Zend/tests/asymmetric_visibility/override_private_public.phpt`, `php-8.6.0/Zend/tests/property_hooks/final_prop.phpt` |
| 6 | Fatal error: Multiple access type modifiers are not allowed | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_001.phpt`, `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_002.phpt` |
| 6 | Fatal error: X::y has #[\Override] attribute, but no matching parent constant exists | `php-8.6.0/Zend/tests/attributes/delayed_target_validation/with_Override_error_constant.phpt`, `php-8.6.0/Zend/tests/attributes/override/constants/failure.phpt` |
| 6 | Fatal error: X::y(): Parameter #N ($…) must be of type string when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_011.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_012.phpt` |
| 6 | Fatal error: Cannot redeclare static A::$… as non static B::$… | `php-8.6.0/tests/classes/property_override_protectedStatic_private.phpt`, `php-8.6.0/tests/classes/property_override_protectedStatic_protected.phpt` |
| 6 | Fatal error: Cannot redeclare non static A::$… as static B::$… | `php-8.6.0/tests/classes/property_override_protected_privateStatic.phpt`, `php-8.6.0/tests/classes/property_override_protected_protectedStatic.phpt` |
| 5 | Fatal error: Constant expression contains invalid operations | `php-8.6.0/Zend/tests/attributes/010_unsupported_const_expression.phpt`, `php-8.6.0/Zend/tests/enum/backed-int-const-invalid-expr.phpt` |
| 5 | Fatal error: C::$… has #[\Override] attribute, but no matching parent property exists | `php-8.6.0/Zend/tests/attributes/override/properties_02.phpt`, `php-8.6.0/Zend/tests/attributes/override/properties_09.phpt` |
| 5 | Fatal error: X::y(): Return type must be void when declared | `php-8.6.0/Zend/tests/return_types/019.phpt`, `php-8.6.0/Zend/tests/return_types/033.phpt` |
| 5 | Fatal error: Type declaration '…' must be unqualified | `php-8.6.0/Zend/tests/type_declarations/iterable/bug76198.phpt`, `php-8.6.0/Zend/tests/type_declarations/relative_types/static/fully_qualified_static.phpt` |
| 4 | Fatal error: Cannot use the final modifier on an abstract method | `php-8.6.0/Zend/tests/access_modifiers/access_modifiers_007.phpt`, `php-8.6.0/tests/classes/abstract_final.phpt` |
| 4 | Fatal error: Illegal class name | `php-8.6.0/Zend/tests/bug69805.phpt`, `php-8.6.0/Zend/tests/bug70782.phpt` |
| 4 | Fatal error: Cannot use positional argument after named argument | `php-8.6.0/Zend/tests/call_user_functions/call_user_func_array_array_slice_named_args.phpt`, `php-8.6.0/Zend/tests/constexpr/new_positional_after_named.phpt` |
| 4 | Fatal error: Method X::y() cannot take arguments | `php-8.6.0/Zend/tests/enum/debugInfo/param_validation.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_serialize.phpt` |
| 4 | Fatal error: Enum Foo cannot include properties | `php-8.6.0/Zend/tests/enum/no-name-property.phpt`, `php-8.6.0/Zend/tests/enum/no-properties.phpt` |
| 4 | Fatal error: Case Bar of non-backed enum Foo must not have a value | `php-8.6.0/Zend/tests/enum/non-backed-enum-with-expr-value.phpt`, `php-8.6.0/Zend/tests/enum/non-backed-enum-with-int-value.phpt` |
| 4 | Fatal error: '…' into loop or switch statement is disallowed | `php-8.6.0/Zend/tests/jump/jump07.phpt`, `php-8.6.0/Zend/tests/jump/jump08.phpt` |
| 4 | Fatal error: X::y(): Parameter #N ($…) must be of type array when declared | `php-8.6.0/Zend/tests/magic_methods/magic_methods_016.phpt`, `php-8.6.0/Zend/tests/magic_methods/magic_methods_018.phpt` |
| 4 | Fatal error: A never-returning function must not return | `php-8.6.0/Zend/tests/return_types/never_disallowed1.phpt`, `php-8.6.0/Zend/tests/return_types/never_disallowed2.phpt` |
| 4 | Fatal error: Cannot use $… as parameter | `php-8.6.0/Zend/tests/this-reserved/bug41117_1.phpt`, `php-8.6.0/Zend/tests/this-reserved/bug71737.phpt` |
| 4 | Fatal error: jump out of a finally block is disallowed | `php-8.6.0/Zend/tests/try/try_finally_005.phpt`, `php-8.6.0/Zend/tests/try/try_finally_007.phpt` |
| 4 | Fatal error: Duplicate type array is redundant | `php-8.6.0/Zend/tests/type_declarations/iterable/iterable_alias_redundancy_array_1.phpt`, `php-8.6.0/Zend/tests/type_declarations/iterable/iterable_alias_redundancy_array_2.phpt` |
| … | 402 more shapes | |

### The parser accepts what Zend rejects — Php86, packages

| Cases | Zend message shape | Examples |
|---:|---|---|
| 1 | Fatal error: strict_types declaration must be the very first statement in the script | `packages/phpunit/php-code-coverage/tests/_files/source_with_inline_html.php` |
