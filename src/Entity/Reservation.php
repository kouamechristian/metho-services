<?php

namespace App\Entity;

use App\Attribute\Auditable;
use App\Enum\StatutReservation;
use App\Enum\TypeAgent;
use App\Repository\ReservationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Réservation d'un véhicule du parc, pôle Location.
 *
 * La période d'occupation est portée par l'objet-valeur App\Entity\Periode,
 * qui définit à lui seul la notion de chevauchement. La détection des doubles
 * réservations relève de App\Service\VerificateurDisponibilite : l'entité ne
 * connaît pas les autres réservations et ne peut donc pas se prononcer sur la
 * disponibilité du véhicule.
 *
 * Le tarif est figé à l'enregistrement via App\Entity\MontantFige : faire
 * évoluer la grille ensuite reste sans effet sur les réservations déjà prises
 * (voir docs/tarification.md).
 *
 * La caution est distincte du tarif : c'est une somme consignée puis rendue,
 * jamais un revenu de l'agence. Les deux montants ne sont additionnés nulle
 * part.
 */
#[Auditable(libelle: 'Réservation')]
#[ORM\Entity(repositoryClass: ReservationRepository::class)]
#[ORM\Table(name: 'reservation')]
#[ORM\Index(name: 'idx_reservation_statut', columns: ['statut', 'periode_debut'])]
#[ORM\Index(name: 'idx_reservation_vehicule', columns: ['vehicule_id', 'periode_debut', 'periode_fin'])]
#[ORM\Index(name: 'idx_reservation_chauffeur', columns: ['chauffeur_id', 'statut'])]
class Reservation implements Reglable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * RESTRICT : un véhicule qui porte des réservations ne disparaît pas du
     * parc — l'historique de location doit rester lisible.
     */
    #[ORM\ManyToOne(targetEntity: Vehicule::class)]
    #[ORM\JoinColumn(name: 'vehicule_id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull(message: 'La réservation doit porter sur un véhicule.')]
    private ?Vehicule $vehicule = null;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(name: 'client_id', nullable: false, onDelete: 'RESTRICT')]
    #[Assert\NotNull(message: 'La réservation doit être rattachée à un client.')]
    private ?Client $client = null;

    /**
     * Période d'occupation du véhicule, bornes `[début, fin[`.
     */
    #[ORM\Embedded(class: Periode::class, columnPrefix: 'periode_')]
    private Periode $periode;

    /**
     * Location avec chauffeur de l'agence, ou véhicule confié au client.
     */
    #[ORM\Column]
    private bool $avecChauffeur = false;

    /**
     * Chauffeur affecté. Sans objet pour une location sans chauffeur ; la
     * réservation survit au départ du chauffeur, qui devra être remplacé.
     */
    #[ORM\ManyToOne(targetEntity: Agent::class)]
    #[ORM\JoinColumn(name: 'chauffeur_id', nullable: true, onDelete: 'SET NULL')]
    private ?Agent $chauffeur = null;

    /**
     * Tarif appliqué, recopié depuis la formule au moment de l'engagement.
     */
    #[ORM\Embedded(class: MontantFige::class, columnPrefix: 'tarif_')]
    private MontantFige $tarif;

    /**
     * Caution consignée. Facultative : toutes les locations n'en demandent
     * pas. Elle est rendue au retour du véhicule — ou retenue — et n'entre
     * jamais dans le chiffre d'affaires.
     */
    #[ORM\Embedded(class: Caution::class, columnPrefix: 'caution_')]
    private Caution $caution;

    #[ORM\Column(length: 20, enumType: StatutReservation::class)]
    private StatutReservation $statut = StatutReservation::DEMANDE;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $dateCreation;

    public function __construct(
        ?Vehicule $vehicule = null,
        ?Client $client = null,
        ?Periode $periode = null,
        ?MontantFige $tarif = null,
    ) {
        $this->vehicule = $vehicule;
        $this->client = $client;
        $this->periode = $periode ?? new Periode();
        $this->tarif = $tarif ?? new MontantFige();
        $this->caution = new Caution();
        $this->dateCreation = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getVehicule(): ?Vehicule
    {
        return $this->vehicule;
    }

    public function setVehicule(Vehicule $vehicule): static
    {
        $this->vehicule = $vehicule;

        return $this;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function setClient(Client $client): static
    {
        $this->client = $client;

        return $this;
    }

    public function getPeriode(): Periode
    {
        return $this->periode;
    }

    public function setPeriode(Periode $periode): static
    {
        $this->periode = $periode;

        return $this;
    }

    /**
     * Accesseurs de chaque borne : la période étant immuable, les modifier en
     * reconstruit une. Ce sont eux que le formulaire manipule, ce qui permet
     * de rattacher les messages d'erreur au bon champ.
     */
    public function getDateDebut(): ?\DateTimeImmutable
    {
        return $this->periode->getDebut();
    }

    public function setDateDebut(?\DateTimeImmutable $debut): static
    {
        $this->periode = new Periode($debut, $this->periode->getFin());

        return $this;
    }

    public function getDateFin(): ?\DateTimeImmutable
    {
        return $this->periode->getFin();
    }

    public function setDateFin(?\DateTimeImmutable $fin): static
    {
        $this->periode = new Periode($this->periode->getDebut(), $fin);

        return $this;
    }

    public function isAvecChauffeur(): bool
    {
        return $this->avecChauffeur;
    }

    public function setAvecChauffeur(bool $avecChauffeur): static
    {
        $this->avecChauffeur = $avecChauffeur;

        return $this;
    }

    public function getChauffeur(): ?Agent
    {
        return $this->chauffeur;
    }

    public function setChauffeur(?Agent $chauffeur): static
    {
        $this->chauffeur = $chauffeur;

        return $this;
    }

    public function getTarif(): MontantFige
    {
        return $this->tarif;
    }

    /**
     * Applique un tarif. Le MontantFige provient de
     * App\Service\Tarificateur : aucun montant n'est calculé ici.
     */
    public function setTarif(MontantFige $tarif): static
    {
        $this->tarif = $tarif;

        return $this;
    }

    public function getMontant(): int
    {
        return $this->tarif->getMontant();
    }

    public function getCaution(): Caution
    {
        return $this->caution;
    }

    public function setCaution(Caution $caution): static
    {
        $this->caution = $caution;

        return $this;
    }

    /**
     * Montant de la caution, exposé à part pour que le formulaire de saisie
     * s'y relie directement — la caution étant immuable, en changer la somme
     * en reconstruit une, remise à l'état consigné.
     */
    public function getMontantCaution(): ?int
    {
        return $this->caution->getMontant();
    }

    public function setMontantCaution(?int $montant): static
    {
        $this->caution = $this->caution->avecMontant($montant);

        return $this;
    }

    public function aUneCaution(): bool
    {
        return $this->caution->estDemandee();
    }

    /**
     * La caution ne se solde qu'une fois la location close : tant que le
     * véhicule est dehors, rien ne dit encore ce qu'il adviendra de la somme.
     */
    public function cautionEstSoldable(): bool
    {
        return $this->caution->estDemandee()
            && !$this->caution->estReglee()
            && $this->statut->estFinal();
    }

    public function restituerCaution(): static
    {
        $this->caution = $this->caution->restituer();

        return $this;
    }

    public function retenirCaution(?int $montantRetenu, ?string $motif): static
    {
        $this->caution = $this->caution->retenir($montantRetenu, $motif);

        return $this;
    }

    public function getStatut(): StatutReservation
    {
        return $this->statut;
    }

    public function setStatut(StatutReservation $statut): static
    {
        $this->statut = $statut;

        return $this;
    }

    public function getDateCreation(): \DateTimeImmutable
    {
        return $this->dateCreation;
    }

    /**
     * Cette réservation immobilise-t-elle le véhicule ? Seules celles-là
     * entrent en conflit avec une autre demande sur la même période.
     */
    public function immobiliseLeVehicule(): bool
    {
        return $this->statut->immobiliseLeVehicule();
    }

    public function getNombreDeJours(): int
    {
        return $this->periode->nombreDeJours();
    }

    /**
     * Chevauche-t-elle une autre réservation ? Vrai seulement si les deux
     * portent sur le même véhicule : deux véhicules distincts peuvent sortir
     * en même temps.
     */
    public function chevauche(self $autre): bool
    {
        return $this->vehicule === $autre->getVehicule()
            && $this->periode->chevauche($autre->getPeriode());
    }

    #[Assert\Callback]
    public function validerCoherence(ExecutionContextInterface $context): void
    {
        if (null === $this->periode->getDebut()) {
            $context->buildViolation('La date de début est obligatoire.')
                ->atPath('dateDebut')
                ->addViolation();
        }

        if (null === $this->periode->getFin()) {
            $context->buildViolation('La date de fin est obligatoire.')
                ->atPath('dateFin')
                ->addViolation();
        }

        if (null !== $this->periode->getDebut()
            && null !== $this->periode->getFin()
            && !$this->periode->estComplete()) {
            $context->buildViolation('La date de fin doit être postérieure à la date de début.')
                ->atPath('dateFin')
                ->addViolation();
        }

        if (!$this->avecChauffeur && null !== $this->chauffeur) {
            $context->buildViolation('Une location sans chauffeur ne peut pas avoir de chauffeur affecté.')
                ->atPath('chauffeur')
                ->addViolation();
        }

        if (null !== $this->chauffeur && TypeAgent::CHAUFFEUR !== $this->chauffeur->getType()) {
            $context->buildViolation('L\'agent affecté doit être un chauffeur.')
                ->atPath('chauffeur')
                ->addViolation();
        }

        // Une location avec chauffeur ne peut être engagée sans savoir qui
        // conduit : la demande peut rester en attente d'affectation, pas la
        // réservation confirmée.
        if ($this->avecChauffeur && $this->statut->estEngagee() && null === $this->chauffeur) {
            $context->buildViolation(sprintf(
                'Une réservation avec chauffeur au statut « %s » doit avoir un chauffeur affecté.',
                $this->statut->libelle(),
            ))
                ->atPath('chauffeur')
                ->addViolation();
        }

        $this->validerCaution($context);
    }

    private function validerCaution(ExecutionContextInterface $context): void
    {
        $montant = $this->caution->getMontant();

        if (null !== $montant && $montant < 0) {
            $context->buildViolation('La caution ne peut pas être négative.')
                ->atPath('montantCaution')
                ->addViolation();
        }

        $retenu = $this->caution->getMontantRetenu();

        if (null !== $retenu && $retenu > (int) $montant) {
            $context->buildViolation('La somme retenue ne peut pas dépasser la caution consignée.')
                ->atPath('montantCaution')
                ->addViolation();
        }
    }

    /**
     * Numéro du contrat de location, dérivé de l'identifiant et de l'année de
     * la demande : il est donc stable et ne demande aucun compteur à part.
     */
    public function getNumeroContrat(): string
    {
        return sprintf('CL-%s-%05d', $this->dateCreation->format('Y'), (int) $this->id);
    }

    public function __toString(): string
    {
        return sprintf(
            'Réservation n°%s — %s — %s',
            $this->id ?? '?',
            $this->vehicule?->getImmatriculation() ?? 'véhicule inconnu',
            $this->periode,
        );
    }
}
