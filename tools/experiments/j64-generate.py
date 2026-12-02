"""Generate temporary backed property hooks for field-demand census only."""
import sys
from pathlib import Path

path = Path(sys.argv[1]) / "ValueObject/Token.php"
source = path.read_text()
old = """final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        public string    $lexeme,
        public Span      $span,
    ) {}"""
new = r"""final class Token
{
    public private(set) TokenKind $kind;
    public private(set) string $lexeme {
        get {
            \KcTokenDemand::read($this, 1);
            return $this->lexeme;
        }
    }
    public private(set) Span $span {
        get {
            \KcTokenDemand::read($this, 2);
            return $this->span;
        }
    }

    public function __construct(TokenKind $kind, string $lexeme, Span $span)
    {
        $this->kind = $kind;
        $this->lexeme = $lexeme;
        $this->span = $span;
        \KcTokenDemand::created($this, $kind->name);
    }"""
if source.count(old) != 1:
    raise SystemExit("Token constructor shape drift")
path.write_text(source.replace(old, new))
