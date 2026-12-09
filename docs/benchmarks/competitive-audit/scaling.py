"""Generate exact-byte and exact-token fixtures for the benchmark harness."""
import argparse
from pathlib import Path

SIZES = [1024, 4096, 16384, 65535, 65536, 65537, 262144, 1048576, 4194304, 8388608, 16777216]
SHAPES = {
    'echo': b'echo $value + 1;\n',
    'interpolation': b'echo "hello $name {$obj->name}";\r\n',
    'heredoc': b'echo <<<TEXT\nhello $name\nTEXT;\n',
    'expressions': b'$x = (1 + 2 * 3) && match ($a) {0 => true, default => false};\n',
    'arrays': b'$x = [1, 2, 3, "x" => [4, 5, 6]];\n',
    'closures': b'$f = static function (A&B $x) { yield $x; }; $g = fn($x) => $f(x: $x);\n',
    'malformed': b'echo $x + ;\n',
}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    for kind, statement in SHAPES.items():
        for size in SIZES:
            source = b'<?php ' + statement * ((size - 6) // len(statement))
            (args.output / f'{kind}-{size}.php').write_bytes(source.ljust(size))
    for count in (16383, 16384, 16385):
        (args.output / f'tokens-{count}.php').write_bytes(b'<?php ' + b';' * (count - 2))


if __name__ == '__main__':
    main()
