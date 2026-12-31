<?php

namespace App\Entity;

use App\Enum\DeviceRole;
use App\Enum\PaymentMethod;
use App\Repository\DeviceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Tablette jumelée. Le serveur ne garde que les empreintes SHA-256 du jeton
 * et du code de jumelage, jamais leur valeur.
 *
 * C'est aussi l'« utilisateur » Symfony des requêtes de l'API (pare-feu api).
 */
#[ORM\Entity(repositoryClass: DeviceRepository::class)]
#[ORM\UniqueConstraint(columns: ['event_id', 'till_letter'])]
class Device implements UserInterface
{
    public const STATE_WAITING = 'waiting';
    public const STATE_CODE_EXPIRED = 'code_expired';
    public const STATE_PAIRED = 'paired';
    public const STATE_EXPIRED = 'expired';
    public const STATE_REVOKED = 'revoked';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(length: 20, enumType: DeviceRole::class)]
    private DeviceRole $role;

    /**
     * Lettre de caisse (A, B…) attribuée par le serveur au jumelage,
     * unique par événement. Null pour les tablettes cuisine et affichage.
     */
    #[ORM\Column(length: 1, nullable: true)]
    private ?string $tillLetter = null;

    /**
     * Caisse : catégories du menu qu'elle vend (caisse de l'entrée : « Loto »).
     * Vide = tout le menu, y compris les catégories ajoutées plus tard.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $categories = [];

    /**
     * Caisse : moyens de paiement acceptés (valeurs de PaymentMethod). null : ceux par défaut
     * (espèces, carte, espèces + carte).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $paymentMethods = null;

    /** Caisse en vente directe : rien à appeler au comptoir, pas de grand numéro à la fin. */
    #[ORM\Column(options: ['default' => false])]
    private bool $directSale = false;

    /** Caisse qui encaisse la participation APE (l'entrée) : bouton « Participation APE » dans le panier. */
    #[ORM\Column(options: ['default' => false])]
    private bool $takesParticipations = false;

    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $tokenHash = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $pairingCodeHash = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $pairingCodeExpiresAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(Event $event, string $name, DeviceRole $role)
    {
        $this->event = $event;
        $this->name = $name;
        $this->role = $role;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getRole(): DeviceRole
    {
        return $this->role;
    }

    public function getTillLetter(): ?string
    {
        return $this->tillLetter;
    }

    public function setTillLetter(?string $tillLetter): static
    {
        $this->tillLetter = $tillLetter;

        return $this;
    }

    /** @return list<string> vide = tout le menu */
    public function getCategories(): array
    {
        return $this->categories;
    }

    /** @param list<string> $categories */
    public function setCategories(array $categories): static
    {
        $categories = array_values(array_unique($categories));
        sort($categories);
        $this->categories = $categories;

        return $this;
    }

    /** Vrai si la caisse vend cet article (sa catégorie fait partie des siennes). */
    public function sells(Product $product): bool
    {
        return [] === $this->categories || \in_array($product->getCategory(), $this->categories, true);
    }

    /**
     * Sans participation APE à l'événement, pas de tampon : « Offert » n'est proposé nulle part.
     *
     * @return list<PaymentMethod> dans l'ordre de l'énumération
     */
    public function getPaymentMethods(): array
    {
        if (null === $this->paymentMethods) {
            return PaymentMethod::defaults();
        }

        return array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $m): bool => \in_array($m->value, $this->paymentMethods, true)
            && (PaymentMethod::Offered !== $m || $this->event->getParticipationCents() > 0)));
    }

    /** Faux : caisse jamais réglée, qui accepte les moyens par défaut. */
    public function hasChosenPaymentMethods(): bool
    {
        return null !== $this->paymentMethods;
    }

    /** @param list<PaymentMethod> $methods */
    public function setPaymentMethods(array $methods): static
    {
        $this->paymentMethods = array_values(array_map(static fn (PaymentMethod $m): string => $m->value, array_filter(PaymentMethod::cases(), static fn (PaymentMethod $m): bool => \in_array($m, $methods, true))));

        return $this;
    }

    /**
     * « Espèces seulement », « Espèces, carte »… ; null : moyens par défaut, rien à signaler.
     * « Offert » n'y figure pas : son bouton suffit, l'étiquette ne parle que de l'argent.
     */
    public function getPaymentMethodsLabel(): ?string
    {
        $methods = array_values(array_filter($this->getPaymentMethods(), static fn (PaymentMethod $m): bool => PaymentMethod::Offered !== $m));
        if ($methods === PaymentMethod::defaults()) {
            return null;
        }

        if (1 === \count($methods)) {
            return $methods[0]->label().' seulement';
        }
        $labels = array_map(static fn (PaymentMethod $m): string => mb_lcfirst($m->label()), $methods);

        return mb_ucfirst(implode(', ', $labels));
    }

    public function accepts(PaymentMethod $method): bool
    {
        return \in_array($method, $this->getPaymentMethods(), true);
    }

    public function isDirectSale(): bool
    {
        return $this->directSale;
    }

    public function setDirectSale(bool $directSale): static
    {
        $this->directSale = $directSale;

        return $this;
    }

    public function takesParticipations(): bool
    {
        return $this->takesParticipations;
    }

    public function setTakesParticipations(bool $takesParticipations): static
    {
        $this->takesParticipations = $takesParticipations;

        return $this;
    }

    public function getTokenHash(): ?string
    {
        return $this->tokenHash;
    }

    public function setTokenHash(?string $tokenHash): static
    {
        $this->tokenHash = $tokenHash;

        return $this;
    }

    public function getPairingCodeHash(): ?string
    {
        return $this->pairingCodeHash;
    }

    public function setPairingCodeHash(?string $pairingCodeHash): static
    {
        $this->pairingCodeHash = $pairingCodeHash;

        return $this;
    }

    public function getPairingCodeExpiresAt(): ?\DateTimeImmutable
    {
        return $this->pairingCodeExpiresAt;
    }

    public function setPairingCodeExpiresAt(?\DateTimeImmutable $pairingCodeExpiresAt): static
    {
        $this->pairingCodeExpiresAt = $pairingCodeExpiresAt;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(?\DateTimeImmutable $lastSeenAt): static
    {
        $this->lastSeenAt = $lastSeenAt;

        return $this;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): static
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function setRevokedAt(?\DateTimeImmutable $revokedAt): static
    {
        $this->revokedAt = $revokedAt;

        return $this;
    }

    public function isPaired(): bool
    {
        return null !== $this->tokenHash;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return null !== $this->expiresAt && $this->expiresAt <= $now;
    }

    public function hasValidPairingCode(\DateTimeImmutable $now): bool
    {
        return null !== $this->pairingCodeHash && null !== $this->pairingCodeExpiresAt && $this->pairingCodeExpiresAt > $now;
    }

    /** État affiché dans l'administration (voir les constantes STATE_*). */
    public function getState(\DateTimeImmutable $now): string
    {
        return match (true) {
            $this->isRevoked() => self::STATE_REVOKED,
            $this->isPaired() && $this->isExpired($now) => self::STATE_EXPIRED,
            $this->isPaired() => self::STATE_PAIRED,
            $this->hasValidPairingCode($now) => self::STATE_WAITING,
            default => self::STATE_CODE_EXPIRED,
        };
    }

    public function getUserIdentifier(): string
    {
        return \sprintf('tablette:%d %s', $this->id, $this->name);
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        // Événement pas (ou plus) actif : la tablette attend. Sans cuisine : une tablette cuisine ou
        // affichage n'a rien à montrer. Dans les deux cas, seul /api/me reste ouvert.
        if (!$this->event->isActive() || !$this->isRoleAvailable()) {
            return ['ROLE_DEVICE'];
        }

        return ['ROLE_DEVICE', $this->role->securityRole()];
    }

    /** Faux pour une tablette cuisine ou affichage d'un événement sans cuisine. */
    public function isRoleAvailable(): bool
    {
        return !$this->role->needsKitchen() || $this->event->hasKitchen();
    }

    public function eraseCredentials(): void
    {
    }
}
