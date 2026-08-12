<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Intervalle de temps borné, embarqué par les entités qui occupent une
 * ressource sur une durée — aujourd'hui la réservation d'un véhicule.
 *
 * L'intervalle est **semi-ouvert** : `[début, fin[`. Une période qui s'achève
 * à 10 h 00 et une autre qui commence à 10 h 00 ne se chevauchent donc pas —
 * c'est la convention qui permet d'enchaîner deux locations le même jour sans
 * déclarer un conflit fictif.
 *
 * C'est ici, et nulle part ailleurs, qu'est définie la notion de
 * chevauchement : le service de disponibilité comme les requêtes SQL s'y
 * conforment (voir App\Service\VerificateurDisponibilite).
 *
 * Objet-valeur immuable : toute modification produit une nouvelle instance.
 */
#[ORM\Embeddable]
class Periode
{
    /**
     * Les bornes sont déclarées nullables côté PHP — une réservation en cours
     * de saisie n'en a pas encore — mais non côté base : les contrôles de
     * l'entité porteuse refusent d'enregistrer une période incomplète, avec un
     * message rattaché au bon champ du formulaire.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $debut = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $fin = null;

    public function __construct(?\DateTimeImmutable $debut = null, ?\DateTimeImmutable $fin = null)
    {
        $this->debut = $debut;
        $this->fin = $fin;
    }

    /**
     * Période couvrant des journées entières, bornes incluses : le jour de
     * début à 0 h, le lendemain du jour de fin à 0 h. C'est la lecture d'un
     * calendrier, où « du 3 au 5 » compte trois jours.
     */
    public static function journees(\DateTimeImmutable $premierJour, \DateTimeImmutable $dernierJour): self
    {
        return new self(
            $premierJour->setTime(0, 0),
            $dernierJour->setTime(0, 0)->modify('+1 day'),
        );
    }

    public function getDebut(): ?\DateTimeImmutable
    {
        return $this->debut;
    }

    public function getFin(): ?\DateTimeImmutable
    {
        return $this->fin;
    }

    /**
     * Les deux bornes sont-elles renseignées et dans le bon ordre ? Une
     * période incomplète ne chevauche rien : les prédicats ci-dessous
     * répondent faux plutôt que de deviner.
     */
    public function estComplete(): bool
    {
        return null !== $this->debut && null !== $this->fin && $this->fin > $this->debut;
    }

    /**
     * Chevauchement de deux intervalles semi-ouverts : elles se recouvrent si
     * chacune commence avant que l'autre ne s'achève.
     */
    public function chevauche(self $autre): bool
    {
        if (!$this->estComplete() || !$autre->estComplete()) {
            return false;
        }

        return $this->debut < $autre->fin && $autre->debut < $this->fin;
    }

    public function contient(\DateTimeImmutable $instant): bool
    {
        return $this->estComplete() && $instant >= $this->debut && $instant < $this->fin;
    }

    /**
     * Nombre de jours entamés, plancher à 1 : une location de trois heures se
     * facture une journée. C'est cette valeur que le tarificateur multiplie
     * pour une formule « par jour ».
     */
    public function nombreDeJours(): int
    {
        if (!$this->estComplete()) {
            return 0;
        }

        $secondes = $this->fin->getTimestamp() - $this->debut->getTimestamp();

        return max(1, (int) ceil($secondes / 86400));
    }

    /**
     * Journées du calendrier touchées par la période, du jour de début au
     * jour de fin. La borne de fin étant exclue, une période qui s'achève à
     * minuit pile ne déborde pas sur le lendemain.
     *
     * @return list<\DateTimeImmutable> minuit de chaque journée
     */
    public function joursCouverts(): array
    {
        if (!$this->estComplete()) {
            return [];
        }

        $jours = [];
        $jour = $this->debut->setTime(0, 0);

        while ($jour < $this->fin) {
            $jours[] = $jour;
            $jour = $jour->modify('+1 day');
        }

        return $jours;
    }

    public function __toString(): string
    {
        if (!$this->estComplete()) {
            return 'période incomplète';
        }

        return sprintf(
            'du %s au %s',
            $this->debut->format('d/m/Y H:i'),
            $this->fin->format('d/m/Y H:i'),
        );
    }
}
