<?php

declare(strict_types=1);

namespace KaririCode\Parser\Exception;

use Exception;
use KaririCode\Parser\Contract\Position;
use Throwable;

class ParsingError extends Exception
{
    private readonly ErrorSeverity $severity;

    /**
     * @var array<int, string>
     */
    private readonly array $context;

    /**
     * @var array<string>
     */
    private readonly array $suggestions;

    /**
     * Creates a new parsing error.
     *
     * @param string $message Human-readable error message
     * @param Position $position Error location in source
     * @param ErrorSeverity $severity Error severity (default: ERROR)
     * @param string $errorCode Error code (default: 'PARSE_ERROR')  ← RENOMEADO
     * @param array<int, string> $context Context lines around error
     * @param array<string> $suggestions Suggested fixes
     * @param Throwable|null $previous Previous exception in chain
     */
    public function __construct(
        string $message,
        private readonly Position $position,
        ErrorSeverity $severity = ErrorSeverity::ERROR,
        string $errorCode = 'PARSE_ERROR',  // ← Não é propriedade, só parâmetro
        array $context = [],
        array $suggestions = [],
        ?Throwable $previous = null,
    ) {
        $this->severity = $severity;
        $this->context = $context;
        $this->suggestions = $suggestions;

        // Build formatted message
        $formattedMessage = $this->formatMessage($message, $errorCode);

        // ✅ Usar o $code da classe pai Exception
        parent::__construct($formattedMessage, 0, $previous);
        $this->code = $errorCode;  // ← Seta na propriedade herdada
    }

    /**
     * Formats the error message with position and severity.
     */
    private function formatMessage(string $message, string $code): string
    {
        return sprintf(
            '[%s %s] %s at %s',
            $this->severity->value,
            $code,
            $message,
            $this->position->toString(),
        );
    }

    public function position(): Position
    {
        return $this->position;
    }

    public function severity(): ErrorSeverity
    {
        return $this->severity;
    }

    /**
     * Returns the error code.
     *
     * @return string Error code
     */
    public function code(): string
    {
        return $this->code;  // ← Usa a propriedade herdada
    }

    /**
     * @return array<int, string>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * @return array<string>
     */
    public function suggestions(): array
    {
        return $this->suggestions;
    }

    public function isFatal(): bool
    {
        return $this->severity === ErrorSeverity::ERROR;
    }

    public function isWarning(): bool
    {
        return $this->severity === ErrorSeverity::WARNING;
    }

    public function isInfo(): bool
    {
        return $this->severity === ErrorSeverity::INFO;
    }

    public function toDetailedString(): string
    {
        $output = $this->getMessage() . "\n\n";

        if (!empty($this->context)) {
            $output .= $this->formatContext();
        }

        if (!empty($this->suggestions)) {
            $output .= "\nSuggestions:\n";
            foreach ($this->suggestions as $suggestion) {
                $output .= "  - {$suggestion}\n";
            }
        }

        return $output;
    }

    private function formatContext(): string
    {
        $errorLine = $this->position->startLine();
        $errorColumn = $this->position->startColumn();

        $output = '';
        foreach ($this->context as $lineNum => $lineText) {
            $prefix = $lineNum === $errorLine ? '>' : ' ';
            $output .= sprintf("  %s %3d | %s\n", $prefix, $lineNum, $lineText);

            if ($lineNum === $errorLine) {
                $spaces = str_repeat(' ', $errorColumn + 7);
                $output .= $spaces . "^\n";
            }
        }

        return $output;
    }

    /**
     * @return array{
     *     message: string,
     *     position: array,
     *     severity: string,
     *     code: string,
     *     context: array<int, string>,
     *     suggestions: array<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'position' => $this->position->toArray(),
            'severity' => $this->severity->value,
            'code' => $this->code,
            'context' => $this->context,
            'suggestions' => $this->suggestions,
        ];
    }

    /**
     * @param array{
     *     message: string,
     *     position: array,
     *     severity?: string,
     *     code?: string,
     *     context?: array<int, string>,
     *     suggestions?: array<string>
     * } $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            message: $data['message'],
            position: Position::fromArray($data['position']),
            severity: isset($data['severity'])
                ? ErrorSeverity::from($data['severity'])
                : ErrorSeverity::ERROR,
            errorCode: $data['code'] ?? 'PARSE_ERROR',
            context: $data['context'] ?? [],
            suggestions: $data['suggestions'] ?? [],
        );
    }
}
