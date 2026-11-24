<?php

namespace App\Repository;

use App\Entity\StockAdvisor;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<StockAdvisor>
 */
class StockAdvisorRepository extends ServiceEntityRepository
{
    use StockAdvisorQueryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StockAdvisor::class);
    }

    public function findByCodigo(string $codigoCalipso): ?StockAdvisor
    {
        return $this->find($codigoCalipso);
    }
}
