<?php

namespace App\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * DQL "REPLACE(columna, buscar, reemplazo)" -> MySQL REPLACE(columna, buscar, reemplazo).
 * Usado por StockAdvisorQueryTrait::buscarConFiltros para ignorar guiones al
 * comparar códigos de producto: el mismo código Rockwell aparece con y sin
 * guión según cómo se cargó en Calypso (ej. "5034L9004TS" vs "5034-L9004TSXT").
 *
 * @see docs/contratos-busqueda-catalogo.md
 */
class ReplaceFunction extends FunctionNode
{
    public Node|string $firstStringPrimary;
    public Node|string $secondStringPrimary;
    public Node|string $thirdStringPrimary;

    public function getSql(SqlWalker $sqlWalker): string
    {
        return 'REPLACE('
            . $sqlWalker->walkStringPrimary($this->firstStringPrimary) . ', '
            . $sqlWalker->walkStringPrimary($this->secondStringPrimary) . ', '
            . $sqlWalker->walkStringPrimary($this->thirdStringPrimary) . ')';
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->firstStringPrimary = $parser->StringPrimary();

        $parser->match(TokenType::T_COMMA);

        $this->secondStringPrimary = $parser->StringPrimary();

        $parser->match(TokenType::T_COMMA);

        $this->thirdStringPrimary = $parser->StringPrimary();

        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
