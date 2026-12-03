# ADR-015: Comments in the AST — Token-Keyed Comments and Doc Comments

## Status

Accepted — [PR #148](https://github.com/KaririCode-PHP/parser/pull/148), merged 2026-12-03. Amended for PHP 8.6 parameter doc comments (below; ADR-016).

## Date

2026-12-02

## Context

Both lexers skipped comments, so the tree had no doc comments, the
printer dropped every comment and no tool built on the package could read
a `@var`, `@param` or `@phpstan-ignore` annotation. nikic/php-parser keeps
comments: after parsing, its `CommentAnnotatingVisitor` gives each run of
comments to the outermost node whose first token follows the run with
only whitespace between, and `getDocComment()` returns the last doc
comment of that run.

The change had to keep four things: the token streams of both lexers
(comments are trivia, not tokens), the serialized tree of a source without
comments, the reads a budgeted streaming parse makes (each read counts
toward the budget's checkpoints, ADR-013), and the cost of the indexed
path of ADR-014, which made the parser faster than nikic/php-parser.

### Prior Art

- nikic/php-parser 5: `CommentAnnotatingVisitor`, `Comment` and
  `Comment\Doc`, `NodeAbstract::getDocComment()`.
- The Zend scanner: `T_DOC_COMMENT` is `/**` followed by whitespace; a
  line comment ends before `\n`, `\r` or `?>`. Reflection binds the last
  doc comment before a declaration, attributes in between included.
- ADR-005 (lexer), ADR-013 (streaming cursor and budgets), ADR-014
  (indexed native path).

## Decision

1. Each lexer keys every comment by the index of the token that follows
   it, in a `CommentBuffer`. `NativeTokenStream` knows the row the next
   token takes and loads the whole map once, only when it accepts the
   source; rows it merges move the keys after them down. `PhpLexer`
   records each comment as pending; the parser's consumer of its tokens
   (the listed route's collector and the streamed route's generator)
   keys the pending comments to the index of the next token it receives,
   before the cursor can ask for that token.
2. The parser claims the comments of a construct after parsing it, from
   the index of its first token and, past its attribute groups, from the
   index of the token after them: one array test per construct, no token
   read. Statements, the first node of a class member declaration (PHP
   binds a doc comment to the first property or constant of a list),
   enum cases, trait uses, parameters, property hooks and switch cases
   claim comments. No construct inside one starts at either of its two
   tokens, so claiming late takes the same comments as claiming early.
3. A node keeps the entries — start offset, text, line, column — in its
   `comments` attribute. `Node::comments()` builds `Comment` values from
   them, in source order, and also returns `Comment` values a caller
   stored; `Node::docComment()` is the last doc comment, as in nikic.
   A node without comments has no `comments` attribute.
4. `PrettyPrinter` writes each comment on a line of its own at the
   construct's indentation, realigning block comments in the doc-comment
   layout as nikic's printer does, and a parameter's comments inside its
   signature (a line comment ends the line). Comments after attribute
   groups are printed before them; the reprint attaches the same list.
5. A line comment now ends at a carriage return as well, as the Zend
   scanner ends it: on old Mac line endings the rest of the line is code.
6. `KaririCodeCacheBridge` moves external entries to the `ast-v3`
   namespace, so a tree cached without comments is not served.

## Consequences

### Positive

- Declarations hold exactly the comments nikic/php-parser gives them:
  5,901 declarations (1,127 with comments) in the package's sources and
  8,037 (1,889) in the nikic/php-parser and Symfony corpora. The attached
  comments are exactly those nikic attaches to statements, parameters,
  property hooks and switch cases: 4,386 comments on 818 files, 0
  differences. `CommentOracleConformanceTest` keeps both checks on the
  package's sources.
- The tree of a source without comments serializes as before; budgeted
  parses reach the checkpoints and recursion depth of main, commented
  sources included (`BudgetAccountingContractTest`).
- The three routes attach the same comments; the tests compare the
  serialized trees.

### Negative

- Cost, measured with Valgrind Cachegrind (OPcache on, JIT off, two
  passes) against main `2504106`: +0.84 % instructions on the package's
  sources, +1.41 % on nikic/php-parser's (the densest in comments) and
  +0.80 % on Symfony components. About 4,100 instructions per attached
  doc comment and 1,700 per method without one (member, parameter and
  statement tests, one extra call per member). Paired wall-clock rounds
  on this 2-vCPU virtual machine gave medians of +1 % to +5 % with a
  spread of ±20 % per round, so they do not settle the figure; the
  margin over nikic/php-parser of SPEC-004 §5.2 narrows by about that
  much.
- nikic also attaches comments to expressions, array items, arguments,
  match arms and `else`/`catch`/`finally` clauses, and keeps comments
  before a closing brace or the end of the file in empty statements.
  This parser drops those comments for now; comments inside a token
  (`yield /* c */ from`) and inside interpolations are not comments to
  either parser.
- Comments after attribute groups are attached, as reflection binds
  them; nikic drops them.
- `Node::comments()` builds new `Comment` values on each call.

## Alternatives Considered

| Alternative | Reason not selected |
|---|---|
| A visitor after the parse, as nikic does | Nodes are immutable: attaching rebuilds every ancestor through reflection |
| Bounding comments by the byte offsets of the previous and current tokens | More reads per construct and a costlier claim: the first version cost +1.55 % to +2.76 % instructions |
| Building `Comment` values while parsing | About 2 points of wall time on the Symfony corpus in paired rounds |
| Empty statements for trailing comments | Changes the shape of trees of commented sources; left for a later change |
| A `ParseConfig` switch to turn comments off | The always-on cost is small; one tree shape is simpler for consumers |

## Amendment — PHP 8.6 parameter doc comments (2026-12-03)

PHP 8.6 adds `ReflectionParameter::getDocComment()`: the doc comment a
parameter holds is the one PHP lexed last before the end of the
parameter, written before it or after it up to the comma. A parameter
now claims the comments before each of its attribute groups, those
between its parts up to the first token of its default value, and those
after the default value up to the separator or the hook list;
`Node::docComment()` then gives what PHP 8.6 gives on the 33 placements
of `tests/Fixtures/php86-parameter-doc-cases.php`, three of them pinned
divergences (a doc comment between a function's name and `(`, one inside
a default value, one before a closure default, which the closure takes).
Comments inside attribute arguments, the default value and the hooks
stay unattached. nikic gives a parameter only the comments before it;
`CommentOracleConformanceTest` compares those. The printer writes a
parameter's inner and trailing comments after its default value.

## References

- PHP manual: [Comments](https://www.php.net/manual/en/language.basic-syntax.comments.php),
  [ReflectionFunctionAbstract::getDocComment](https://www.php.net/manual/en/reflectionfunctionabstract.getdoccomment.php).
- nikic/php-parser 5.10: `lib/PhpParser/NodeVisitor/CommentAnnotatingVisitor.php`,
  `lib/PhpParser/Comment.php`.
- ADR-005, ADR-013, ADR-014; SPEC-004 §5.2.
