<?php

namespace App\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * DQL "REGEXP_LIKE(columna, patron)" -> MySQL REGEXP_LIKE(columna, patron).
 * Usado por StockAdvisorQueryTrait::buscarConFiltros para exigir coincidencia
 * de palabra completa (\b...\b) en vez de substring LIKE puro.
 *
 * @see docs/contratos-busqueda-catalogo.md
 */
class RegexpLikeFunction extends FunctionNode
{
    public Node|string $firstStringPrimary;
    public Node|string $secondStringPrimary;

    public function getSql(SqlWalker $sqlWalker): string
    {
        return 'REGEXP_LIKE('
            . $sqlWalker->walkStringPrimary($this->firstStringPrimary) . ', '
            . $sqlWalker->walkStringPrimary($this->secondStringPrimary) . ')';
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->firstStringPrimary = $parser->StringPrimary();

        $parser->match(TokenType::T_COMMA);

        $this->secondStringPrimary = $parser->StringPrimary();

        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
