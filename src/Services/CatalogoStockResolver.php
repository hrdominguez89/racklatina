<?php

namespace App\Services;

use App\Entity\User;
use App\Enum\PaisCliente;
use App\Repository\StockAdvisorRepository;
use App\Repository\StockAdvisorUyRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resuelve qué tabla de catálogo (Advisor_Stock / Advisor_Stock_Uy) corresponde
 * mostrar según el país de la empresa activa del usuario. Sin empresa activa
 * (anónimo, o usuario con 2+ empresas sin elegir ninguna) se asume Argentina,
 * que es el comportamiento actual del catálogo.
 */
class CatalogoStockResolver
{
    public function __construct(
        private StockAdvisorRepository $stockAdvisorRepo,
        private StockAdvisorUyRepository $stockAdvisorUyRepo,
        #[Autowire(env: 'bool:CATALOGO_UY_ENABLED')]
        private bool $uyEnabled,
    ) {}

    public function paraUsuario(?User $user): StockAdvisorRepository|StockAdvisorUyRepository
    {
        if (!$this->uyEnabled) {
            return $this->stockAdvisorRepo;
        }

        $pais = PaisCliente::fromCodigoCalipso($user?->getActiveClienteCodigo());

        return match ($pais) {
            PaisCliente::URUGUAY => $this->stockAdvisorUyRepo,
            PaisCliente::ARGENTINA => $this->stockAdvisorRepo,
        };
    }
}
