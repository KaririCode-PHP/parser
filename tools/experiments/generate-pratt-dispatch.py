"""Generate isolated Pratt lookup candidates from the frozen canonical table."""
import re
import sys
from pathlib import Path

source = Path(sys.argv[1]).read_text()
out = Path(sys.argv[2])
out.mkdir(parents=True, exist_ok=True)
constants = {name: int(value) for name, value in re.findall(r'private const int (\w+)\s*=\s*(\d+);', source)}
rows = [(name, constants[power], assoc) for name, power, assoc in re.findall(
    r'TokenKind::(\w+)->name\s*=>\s*\[self::(\w+), OperatorAssociativity::(\w+)\]', source)]
if not rows or len({r[0] for r in rows}) != len(rows):
    raise SystemExit('Invalid canonical operator table')
start = source.index('    private const int NONE')
prefix = source[:start]
def right(power, assoc):
    return power + {'Left': 0, 'Right': -1, 'None': 1}[assoc]

def flat(name, values):
    return '    private const array ' + name + ' = [\n' + ''.join(
        f'        TokenKind::{kind}->name => {value},\n' for kind, value in values) + '    ];\n\n'

def method(name, type_, body):
    return f'    public static function {name}(TokenKind $kind): {type_}\n    {{\n{body}\n    }}\n\n'

left = [(k, str(p)) for k, p, a in rows]
rhs = [(k, str(right(p, a))) for k, p, a in rows]
assoc = [(k, 'OperatorAssociativity::' + a) for k, p, a in rows if a != 'None']
assign = [(k, 'true') for k, p, a in rows if p == constants['ASSIGN']]
flat_code = prefix + flat('LEFT', left) + flat('RIGHT', rhs) + flat('ASSOCIATIVITY', assoc) + flat('ASSIGNMENT', assign)
for name, type_, table, default in [('left','int','LEFT','0'),('right','int','RIGHT','0'),
                                    ('associativity','OperatorAssociativity','ASSOCIATIVITY','OperatorAssociativity::None'),
                                    ('isAssignment','bool','ASSIGNMENT','false')]:
    flat_code += method(name, type_, f'        return self::{table}[$kind->name] ?? {default};')
(out / 'flat.php').write_text(flat_code.rstrip() + '\n}\n')

def match_body(values, default):
    groups = {}
    for kind, value in values:
        groups.setdefault(value, []).append('TokenKind::' + kind)
    return '        return match ($kind) {\n' + ''.join(
        '            ' + ', '.join(kinds) + ' => ' + value + ',\n' for value, kinds in groups.items()
    ) + f'            default => {default},\n        }};'

match_code = prefix
for name, type_, values, default in [('left','int',left,'0'),('right','int',rhs,'0'),
                                    ('associativity','OperatorAssociativity',assoc,'OperatorAssociativity::None'),
                                    ('isAssignment','bool',assign,'false')]:
    match_code += method(name, type_, match_body(values, default))
(out / 'match.php').write_text(match_code.rstrip() + '\n}\n')
(out / 'baseline.php').write_text(source)
print(f'Generated {len(rows)} operator rules')
