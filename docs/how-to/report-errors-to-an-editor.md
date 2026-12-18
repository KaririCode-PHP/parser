# How to report errors to an editor

Turn the diagnostics of a parse into Language Server Protocol (LSP 3.17)
diagnostics, with positions counted in the encoding the editor negotiated, and
send them in a `textDocument/publishDiagnostics` notification. This guide
assumes you have a `ParseResult`; [the tutorial](../tutorials/first-checker.md)
shows how to get one.

## Convert the diagnostics

`LspDiagnosticBridge::toLsp()` takes the diagnostics and the source they point
into, and returns one LSP `Diagnostic` per diagnostic, as arrays ready for
`json_encode()`:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Integration\LspDiagnosticBridge;

$source = "<?php\n\$a = 1\n\$b = 2;\n";
$result = (new PhpParser())->parse($source);

$diagnostics = (new LspDiagnosticBridge())->toLsp($result->diagnostics, $source);

assert($diagnostics[0] === [
    'range' => ['start' => ['line' => 2, 'character' => 0], 'end' => ['line' => 2, 'character' => 2]],
    'message' => "Expected Semicolon, got '\$b'",
    'severity' => 1,
    'code' => 9610,
    'source' => 'kariricode-parser',
]);
assert($diagnostics[1]['severity'] === 4);   // the hint that records the repair
assert($diagnostics[1]['code'] === 9600);
```

LSP counts lines and characters from 0, so the error on the third line of the
file is on line 2. The severities are LSP's: 1 error, 2 warning,
3 information, 4 hint.

## Count characters in the negotiated encoding

An LSP client lists the position encodings it accepts in the
`general.positionEncodings` capability of `initialize`, and the server answers
with the one it chose in `capabilities.positionEncoding`; without one, both
use UTF-16. Pass the chosen encoding to `toLsp()`. The parser's own positions
count bytes, so the three encodings give three different characters for the
same point on a line with non-ASCII text:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Enum\PositionEncoding;
use KaririCode\Parser\Integration\LspDiagnosticBridge;

$source = "<?php\n\$greeting = '👋 olá' . ;\n";
$result = (new PhpParser())->parse($source);
$bridge = new LspDiagnosticBridge();

$character = static fn (PositionEncoding $encoding): int
    => $bridge->toLsp($result->diagnostics, $source, $encoding)[0]['range']['start']['character'];

assert($result->diagnostics->errors()[0]->span->start->column === 26);   // bytes
assert($character(PositionEncoding::Utf8) === 26);
assert($character(PositionEncoding::Utf16) === 23);   // 👋 is two UTF-16 code units
assert($character(PositionEncoding::Utf32) === 22);   // one code point each

// The LSP names of the encodings are the enum's values.
assert(PositionEncoding::from('utf-16') === PositionEncoding::Utf16);
```

The source must be the same text, as UTF-8, that the diagnostics were parsed
from: the bridge reads it to count characters, and needs no `mbstring`.

## Leave out the cascades

After an error it cannot repair, the parser skips to a point where parsing can
resume, and what goes wrong before that point is reported as information with
code 9603 and the message prefixed `(cascade)`. They tell a reader nothing the
first error does not, and an editor may leave them out:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Integration\LspDiagnosticBridge;

$source = "<?php\nfunction f( { return 1 + ; }\n";
$result = (new PhpParser())->parse($source);

$all = (new LspDiagnosticBridge())->toLsp($result->diagnostics, $source);
$shown = array_values(array_filter($all, static fn (array $diagnostic): bool => $diagnostic['code'] !== 9603));

assert(count($all) > count($shown));
assert(count($shown) === 1);
assert($shown[0]['message'] === "Expected 'Identifier', got 'LeftBrace'");
```

[Why a broken file still has a tree](../explanation/error-recovery.md)
explains repairs and cascades.

## Publish them

A language server sends the diagnostics of a document in one notification,
which replaces those it sent before for that document:

```php
use KaririCode\Parser\Core\Parser\PhpParser;
use KaririCode\Parser\Integration\LspDiagnosticBridge;

$uri = 'file:///srv/app/src/Order.php';
$source = "<?php\necho ;\n";

$notification = [
    'jsonrpc' => '2.0',
    'method' => 'textDocument/publishDiagnostics',
    'params' => [
        'uri' => $uri,
        'diagnostics' => (new LspDiagnosticBridge())->toLsp((new PhpParser())->parse($source)->diagnostics, $source),
    ],
];

$json = json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

assert(str_starts_with($json, '{"jsonrpc":"2.0","method":"textDocument/publishDiagnostics","params":{"uri":"file:///srv/app/src/Order.php","diagnostics":[{"range"'));
```

Send an empty `diagnostics` list when a document has none left: the editor
does not merge notifications, it replaces the old list, so an empty one clears
it. LSP's base protocol frames every message with a `Content-Length` header,
the length of the JSON in bytes.

## In a terminal or a log

Outside an editor, `DefaultDiagnosticFormatter` writes one line per
diagnostic, with the position counted from 1:

```php
use KaririCode\Parser\Core\Diagnostic\DefaultDiagnosticFormatter;
use KaririCode\Parser\Core\Parser\PhpParser;

$source = "<?php\necho ;\n";
$error = (new PhpParser())->parse($source)->diagnostics->errors()[0];

assert((new DefaultDiagnosticFormatter())->format($error, $source) === "Error[9601] Expected expression, got ';' (Semicolon) at 2:6 (Parse)");
```

## Related

- [`LspDiagnosticBridge`](../../src/Integration/LspDiagnosticBridge.php),
  [`PositionEncoding`](../../src/Enum/PositionEncoding.php) and
  [`DefaultDiagnosticFormatter`](../../src/Core/Diagnostic/DefaultDiagnosticFormatter.php)
  in the API reference.
- [Error-code ranges](../SPEC/SPEC-001-error-code-ranges.md): what each code
  means and which pass reports it.
- The [LSP 3.17 specification](https://microsoft.github.io/language-server-protocol/specifications/lsp/3.17/specification/)
  of `Diagnostic`, `PositionEncodingKind` and `publishDiagnostics`.
