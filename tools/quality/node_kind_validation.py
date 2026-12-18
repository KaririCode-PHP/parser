"""Validate direct observations separately from explicitly tested AST representations."""

ALTERNATIVES = {
    'StaticPropertyAccess': 'ClassConstAccess',
    'Instanceof': 'Binary',
    'Clone_': 'Unary',
    'ClosureUse': 'Closure',
    'Parenthesized': 'Variable',
    'ElseIf_': 'If_',
    'Else_': 'If_',
}


def validate_node_kind_census(census):
    counts = census['counts']
    references = census['ast_kind_references']
    if (not isinstance(counts, dict) or not counts
            or any(type(n) is not int or n < 0 for n in counts.values())
            or type(census['enum_cases']) is not int or census['enum_cases'] != len(counts)
            or set(references) != set(counts)
            or any(not isinstance(paths, list) or any(not isinstance(path, str) or not path.startswith('src/Core/AST/') for path in paths) for paths in references.values())
            or type(census['parsed_files']) is not int or census['parsed_files'] <= 0):
        raise ValueError('invalid NodeKind census population')
    raw = sorted(kind for kind, count in counts.items() if count == 0)
    if raw != census['unobserved'] or census['observed_cases'] != len(counts) - len(raw):
        raise ValueError('NodeKind observation count mismatch')
    verified = census['verified_alternative_representations']
    if set(verified) != set(ALTERNATIVES):
        raise ValueError('missing or unexpected NodeKind representation evidence')
    for kind, representation in ALTERNATIVES.items():
        evidence = verified[kind]
        if (kind not in raw or references[kind] or counts.get(representation, 0) <= 0
                or evidence.get('representation') != representation
                or not isinstance(evidence.get('source'), str) or not evidence['source'].startswith('<?php ')):
            raise ValueError(f'invalid NodeKind alternative evidence: {kind}')
    unresolved = sorted(set(raw) - set(verified))
    if unresolved != census['unresolved']:
        raise ValueError('NodeKind unresolved population mismatch')
    return unresolved
