<?php

declare(strict_types=1);

namespace KaririCode\Parser\Contract;

/**
 * Serializer interface for converting AST nodes to various formats.
 *
 * Serialization enables AST persistence, transmission, and transformation:
 * - JSON: API responses, cache storage, debugging
 * - PHP Code: Pretty-printing, code generation
 * - Array: Testing, comparison, analysis
 * - Diff: Version comparison, change detection
 *
 * KaririCode\Parser Serializers:
 * - JsonSerializer: AST → JSON (cache, API)
 * - PhpSerializer: AST → PHP code (code generation, formatting)
 * - DiffSerializer: Compare ASTs (version control)
 * - GraphSerializer: AST → GraphQL/visualization
 *
 * Use Cases:
 * - Code generation: Transform AST and serialize to PHP
 * - Cache: Serialize AST to JSON for fast loading
 * - API: Export AST as JSON for external tools
 * - Diff: Compare code versions via AST comparison
 * - Testing: Serialize for assertions
 *
 * @example JSON Serialization
 * ```php
 * $serializer = new JsonSerializer();
 * $json = $serializer->serialize($ast);
 *
 * // Save to cache
 * file_put_contents('ast.json', $json);
 *
 * // Load from cache
 * $ast = $serializer->deserialize(file_get_contents('ast.json'));
 * ```
 *
 * @example Pretty-Printing
 * ```php
 * $serializer = new PhpSerializer();
 * $code = $serializer->serialize($ast);
 *
 * // Output formatted PHP code
 * file_put_contents('User.php', $code);
 * ```
 *
 * @example AST Comparison
 * ```php
 * $oldAst = $parser->parseFile('User.php'); // v1.0
 * $newAst = $parser->parseFile('User.php'); // v2.0
 *
 * $diff = DiffSerializer::diff($oldAst, $newAst);
 * // Returns: ['added' => [...], 'removed' => [...], 'modified' => [...]]
 * ```
 *
 * @package KaririCode\Parser\Contract
 * @author  Walmir Silva <walmir.silva@kariricode.org>
 * @link    https://kariricode.org/parser
 * @since   1.0.0
 *
 * @see Node For AST node interface
 * @see Parser For AST generation
 */
interface Serializer
{
    /**
     * Serializes an AST node to the target format.
     *
     * Converts a type-safe AST node tree into a serialized representation:
     * - JSON: String containing JSON-encoded AST
     * - PHP: String containing formatted PHP source code
     * - Array: Nested array structure
     *
     * Serialization Options:
     * - 'pretty': bool - Pretty-print output (default: true)
     * - 'indent': string - Indentation (default: '    ' for PHP, 2 spaces for JSON)
     * - 'includeComments': bool - Include comment nodes (default: true)
     * - 'includePositions': bool - Include position data (default: false for PHP, true for JSON)
     *
     * Performance:
     * - Speed: ~1,000 nodes/sec for JSON, ~500 nodes/sec for PHP
     * - Memory: O(n) where n is node count
     *
     * @param Node $node Root node to serialize
     * @param array<string, mixed> $options Serialization options
     *
     * @return string Serialized representation
     *
     * @throws SerializationException If serialization fails
     *
     * @example JSON Serialization
     * ```php
     * $json = $serializer->serialize($ast, [
     *     'pretty' => true,
     *     'includePositions' => true,
     * ]);
     *
     * // Output:
     * // {
     * //   "type": "Program",
     * //   "body": [
     * //     {
     * //       "type": "ClassDeclaration",
     * //       "name": "User",
     * //       "position": {"line": 3, "column": 1}
     * //     }
     * //   ]
     * // }
     * ```
     *
     * @example PHP Code Generation
     * ```php
     * $code = $serializer->serialize($ast, [
     *     'indent' => '    ', // 4 spaces
     *     'includeComments' => true,
     * ]);
     *
     * // Output:
     * // <?php
     * //
     * // class User
     * // {
     * //     public function __construct(
     * //         private string $name
     * //     ) {}
     * // }
     * ```
     */
    public function serialize(Node $node, array $options = []): string;

    /**
     * Deserializes a string back into an AST node.
     *
     * Reconstructs a type-safe AST from serialized data:
     * - JSON → AST nodes
     * - Array → AST nodes
     *
     * Note: PHP code cannot be deserialized (parsing required).
     *
     * Deserialization Process:
     * 1. Parse serialized string (JSON, etc.)
     * 2. Validate structure
     * 3. Create Node objects
     * 4. Reconstruct tree relationships
     * 5. Restore positions (if available)
     *
     * @param string $data Serialized AST
     * @param array<string, mixed> $options Deserialization options
     *
     * @return Node Reconstructed root node
     *
     * @throws SerializationException If deserialization fails
     *
     * @example JSON Deserialization
     * ```php
     * $json = file_get_contents('ast.json');
     * $ast = $serializer->deserialize($json);
     *
     * // Traverse reconstructed AST
     * $classes = QueryBuilder::create($ast)->findClasses()->get();
     * ```
     */
    public function deserialize(string $data, array $options = []): Node;

    /**
     * Returns the serialization format.
     *
     * Possible formats:
     * - 'json': JSON format
     * - 'php': PHP source code
     * - 'array': PHP array
     * - 'xml': XML format (future)
     * - 'yaml': YAML format (future)
     *
     * @return string Format identifier
     *
     * @example
     * ```php
     * echo $serializer->format(); // 'json'
     * ```
     */
    public function format(): string;

    /**
     * Checks if this serializer supports deserialization.
     *
     * Not all formats can be deserialized:
     * - JSON: ✅ Supported (lossless)
     * - Array: ✅ Supported (lossless)
     * - PHP: ❌ Not supported (requires parsing)
     *
     * @return bool True if deserialization is supported
     *
     * @example
     * ```php
     * if ($serializer->supportsDeserialization()) {
     *     $ast = $serializer->deserialize($data);
     * } else {
     *     $ast = $parser->parse($data); // Parse instead
     * }
     * ```
     */
    public function supportsDeserialization(): bool;

    /**
     * Serializes only a subtree of the AST.
     *
     * Useful for:
     * - Partial serialization: Serialize only changed nodes
     * - Optimization: Serialize only relevant parts
     * - Debugging: Focus on specific constructs
     *
     * @param Node $node Subtree root
     * @param array<string, mixed> $options Serialization options
     *
     * @return string Serialized subtree
     *
     * @example
     * ```php
     * $ast = $parser->parse($code);
     * $class = QueryBuilder::create($ast)->findClass('User')->first();
     *
     * // Serialize only the User class
     * $classCode = $serializer->serializeSubtree($class);
     * ```
     */
    public function serializeSubtree(Node $node, array $options = []): string;

    /**
     * Validates serialized data without full deserialization.
     *
     * Performs lightweight validation:
     * - Check format (valid JSON, etc.)
     * - Check structure (required fields)
     * - Check types (node types valid)
     *
     * Use before deserialization to catch errors early.
     *
     * @param string $data Serialized data to validate
     *
     * @return bool True if data is valid
     *
     * @example
     * ```php
     * if ($serializer->validate($data)) {
     *     $ast = $serializer->deserialize($data);
     * } else {
     *     throw new \RuntimeException('Invalid AST data');
     * }
     * ```
     */
    public function validate(string $data): bool;

    /**
     * Compares two ASTs and returns the differences.
     *
     * This method is available only on DiffSerializer and generates a detailed
     * comparison of two AST versions:
     * - Nodes added
     * - Nodes removed
     * - Nodes modified
     * - Positions changed
     *
     * Use cases:
     * - Version control: Show code changes via AST
     * - Testing: Compare expected vs actual AST
     * - Refactoring: Verify semantic preservation
     *
     * @param Node $oldNode Original AST
     * @param Node $newNode Modified AST
     * @param array<string, mixed> $options Comparison options:
     *   - 'ignorePositions': bool - Ignore position changes (default: true)
     *   - 'ignoreComments': bool - Ignore comment changes (default: false)
     *   - 'ignoreWhitespace': bool - Ignore whitespace changes (default: true)
     *
     * @return array{added: array<Node>, removed: array<Node>, modified: array<array{old: Node, new: Node}>}
     *
     * @example
     * ```php
     * $oldAst = $parser->parseFile('User.php'); // v1.0
     * $newAst = $parser->parseFile('User.php'); // v2.0
     *
     * $diff = $serializer->diff($oldAst, $newAst);
     *
     * echo "Added: " . count($diff['added']) . " nodes\n";
     * echo "Removed: " . count($diff['removed']) . " nodes\n";
     * echo "Modified: " . count($diff['modified']) . " nodes\n";
     *
     * foreach ($diff['modified'] as $change) {
     *     echo "Changed: {$change['old']->getType()} → {$change['new']->getType()}\n";
     * }
     * ```
     */
    public function diff(Node $oldNode, Node $newNode, array $options = []): array;
}
