<?php

namespace App\Tests\Enum;

use App\Enum\PaisCliente;
use PHPUnit\Framework\TestCase;

class PaisClienteTest extends TestCase
{
    public function testCodigoConPrefijo01EsArgentina(): void
    {
        $this->assertSame(PaisCliente::ARGENTINA, PaisCliente::fromCodigoCalipso('01008547'));
    }

    public function testCodigoConPrefijo02EsUruguay(): void
    {
        $this->assertSame(PaisCliente::URUGUAY, PaisCliente::fromCodigoCalipso('02000341'));
    }

    public function testSinCodigoActivoAsumeArgentina(): void
    {
        $this->assertSame(PaisCliente::ARGENTINA, PaisCliente::fromCodigoCalipso(null));
    }

    public function testPrefijoDesconocidoAsumeArgentina(): void
    {
        // "03" (Paraguay) aún no tiene tabla de catálogo propia: se asume AR, no se rompe.
        $this->assertSame(PaisCliente::ARGENTINA, PaisCliente::fromCodigoCalipso('03000001'));
    }
}
