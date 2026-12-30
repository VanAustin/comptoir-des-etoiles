<?php

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Product;
use App\Menu\Categories;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    /** @return list<Product> le menu (sans les articles retirés), dans l'ordre d'affichage */
    public function findForEvent(Event $event): array
    {
        return $this->findBy(['event' => $event, 'archivedAt' => null], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /** Article du menu de cet événement ; null s'il est retiré, inconnu, ou d'un autre événement. */
    public function findOneInEvent(Event $event, int $id): ?Product
    {
        return $this->findOneBy(['event' => $event, 'id' => $id, 'archivedAt' => null]);
    }

    /**
     * Menu et articles retirés : pour accepter une commande encaissée hors ligne
     * avant un retrait, et nommer les composants des commandes passées.
     *
     * @return list<Product>
     */
    public function findAllForEvent(Event $event): array
    {
        return $this->findBy(['event' => $event], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Catégories de la grille des caisses (articles vendus seuls), dans leur ordre d'affichage.
     *
     * @return list<string>
     */
    public function saleCategories(Event $event): array
    {
        $products = $this->findForEvent($event);
        $sold = array_map(static fn (Product $p): string => $p->getCategory(), array_filter($products, static fn (Product $p): bool => $p->isSoldAlone()));

        return array_values(array_intersect(array_column(Categories::of($event, $products), 'name'), $sold));
    }

    public function nextPosition(Event $event): int
    {
        $max = $this->createQueryBuilder('p')
            ->select('MAX(p.position)')
            ->where('p.event = :event')
            ->setParameter('event', $event)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $max + 1;
    }

    /** L'article fait-il partie d'au moins une formule ? */
    public function isUsedAsComponent(Product $product): bool
    {
        return (bool) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->innerJoin('f.components', 'c')
            ->where('c.component = :product')
            ->setParameter('product', $product)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
