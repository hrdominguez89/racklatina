<?php

namespace App\Repository;

use App\Entity\StockAdvisorUy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StockAdvisorUy>
 */
class StockAdvisorUyRepository extends ServiceEntityRepository
{
    use StockAdvisorQueryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StockAdvisorUy::class);
    }

    public function findByCodigo(string $codigoCalipso): ?StockAdvisorUy
    {
        return $this->find($codigoCalipso);
    }
}
