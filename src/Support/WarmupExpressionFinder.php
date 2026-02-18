<?php

declare(strict_types=1);

namespace CodeWithDennis\LaravelModelCache\Support;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Scans PHP source for ->warmup() method chains and extracts executable expressions.
 */
final class WarmupExpressionFinder
{
    private Parser $parser;

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
    }

    /**
     * @return list<array{expression: string, startPos: int, endPos: int}>
     */
    public function findInSource(string $source): array
    {
        $ast = $this->parse($source);
        if ($ast === null) {
            return [];
        }

        // Parent links required so we can walk from warmup() up to the full chain
        $traverser = new NodeTraverser;
        $traverser->addVisitor(new ParentConnectingVisitor);
        $ast = $traverser->traverse($ast);

        $finder = new NodeFinder;
        $warmupCalls = $finder->find($ast, fn (Node $node): bool => $node instanceof Node\Expr\MethodCall
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'warmup'
        );

        $results = [];
        foreach ($warmupCalls as $warmupNode) {
            if (! $warmupNode instanceof Node\Expr\MethodCall) {
                continue;
            }

            $root = $this->chainRoot($warmupNode);
            // Only chains that start with Model::query() (or similar); skip $var->warmup()
            if (! $root instanceof Node\Expr\StaticCall) {
                continue;
            }

            $top = $this->chainTop($warmupNode);
            $expression = substr($source, $root->getStartFilePos(), $top->getEndFilePos() - $root->getStartFilePos() + 1);
            if ($expression !== '') {
                $results[] = [
                    'expression' => $expression,
                    'startPos' => $root->getStartFilePos(),
                    'endPos' => $top->getEndFilePos(),
                ];
            }
        }

        return $results;
    }

    /**
     * @return array{namespace: string|null, uses: array<string, string>}
     */
    public function getNamespaceAndUses(string $source): array
    {
        $ast = $this->parse($source);
        if ($ast === null) {
            return ['namespace' => null, 'uses' => []];
        }

        $finder = new NodeFinder;
        $namespace = null;
        $nsNode = $finder->findFirst($ast, fn (Node $n) => $n instanceof Node\Stmt\Namespace_);

        if ($nsNode instanceof Node\Stmt\Namespace_ && $nsNode->name !== null) {
            $namespace = $nsNode->name->toString();
        }

        $uses = [];
        foreach ($finder->find($ast, fn (Node $n) => $n instanceof Node\Stmt\Use_) as $useStmt) {
            if (! $useStmt instanceof Node\Stmt\Use_) {
                continue;
            }
            foreach ($useStmt->uses as $use) {
                $uses[$use->alias?->toString() ?? $use->name->getLast()] = $use->name->toString();
            }
        }

        return ['namespace' => $namespace, 'uses' => $uses];
    }

    /**
     * @return array<int, Node>|null
     */
    private function parse(string $source): ?array
    {
        try {
            $ast = $this->parser->parse($source);

            // Normalise to 0-based list so PHPStan accepts array<int, Node>
            return $ast === null ? null : array_values($ast);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Walk left from this call to the start of the chain (e.g. User::query()). */
    private function chainRoot(Node\Expr\MethodCall $node): Node\Expr
    {
        $current = $node->var;
        while ($current instanceof Node\Expr\MethodCall) {
            $current = $current->var;
        }

        return $current;
    }

    /** Walk right to the end of the chain (e.g. ->get()). */
    private function chainTop(Node\Expr\MethodCall $node): Node\Expr\MethodCall
    {
        $top = $node;
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node\Expr\MethodCall) {
            $top = $parent;
            $parent = $parent->getAttribute('parent');
        }

        return $top;
    }
}
