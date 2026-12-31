<?php

namespace App\Repository;

use App\Entity\Event;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Event>
 */
class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    /** @return list<Event> les plus récents en premier */
    public function findAllByDateDesc(): array
    {
        return $this->findBy([], ['date' => 'DESC', 'id' => 'DESC']);
    }

    public function findActive(): ?Event
    {
        return $this->findOneBy(['active' => true]);
    }

    /** Événement montré quand on n'en a pas choisi : l'actif, sinon le prochain, sinon le plus récent. */
    public function findCurrent(\DateTimeImmutable $today): ?Event
    {
        return $this->findActive() ?? $this->findNext($today) ?? $this->findAllByDateDesc()[0] ?? null;
    }

    /** Prochain événement, celui du jour compris. */
    public function findNext(\DateTimeImmutable $today): ?Event
    {
        return $this->createQueryBuilder('e')
            ->where('e.date >= :today')
            ->setParameter('today', $today->setTime(0, 0), 'date_immutable')
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Événement de l'adresse (?evenement=12) ; null s'il n'existe pas. */
    public function findFromQuery(string $id): ?Event
    {
        return ctype_digit($id) ? $this->find((int) $id) : null;
    }

    /** Un seul événement actif à la fois : activer l'un désactive les autres. */
    public function activate(Event $event): void
    {
        $this->createQueryBuilder('e')
            ->update()
            ->set('e.active', ':inactive')
            ->where('e.id != :id')
            ->setParameter('inactive', false)
            ->setParameter('id', $event->getId())
            ->getQuery()
            ->execute();

        $event->setActive(true);
    }
}
