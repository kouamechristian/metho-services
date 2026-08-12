<?php

namespace App\Service;

use App\Entity\Formule;
use App\Entity\MontantFige;
use App\Entity\PalierTarifaire;
use App\Enum\TypeTarif;
use App\Exception\TarifNonConfigureException;

/**
 * Point d'entrée unique du calcul des montants.
 *
 * Toute somme facturée par l'application passe par ce service : aucun montant
 * n'est écrit en dur ailleurs, et aucune valeur par défaut n'est inventée
 * lorsque le paramétrage est incomplet — une exception est levée.
 *
 * Le service est volontairement sans dépendance : il ne lit que les entités
 * qu'on lui passe. Les questions portant sur le passé (« quel prix
 * appliquions-nous le 12 mars ? ») relèvent de TarifHistoriqueRepository.
 */
final class Tarificateur
{
    /**
     * Montant actuellement applicable. Le palier, s'il est fourni, prime sur
     * le montant de base de la formule.
     */
    public function montantActuel(Formule $formule, ?PalierTarifaire $palier = null): int
    {
        if (null !== $palier) {
            $this->verifierAppartenance($formule, $palier);

            if (null === $palier->getMontant()) {
                throw new TarifNonConfigureException(sprintf(
                    'Le palier « %s » n\'a pas de montant configuré.',
                    $palier->getLibelle(),
                ));
            }

            return $palier->getMontant();
        }

        if (null === $formule->getMontant()) {
            throw new TarifNonConfigureException(sprintf(
                'La formule « %s » n\'a pas de montant configuré.',
                $formule->getLibelle(),
            ));
        }

        return $formule->getMontant();
    }

    /**
     * Palier couvrant la valeur mesurée (durée en secondes, rang d'option…),
     * ou null si aucun palier actif ne la couvre — l'appelant se rabat alors
     * sur le montant de base.
     */
    public function palierPour(Formule $formule, int $valeur): ?PalierTarifaire
    {
        foreach ($formule->getPaliersActifs() as $palier) {
            if ($palier->couvre($valeur)) {
                return $palier;
            }
        }

        return null;
    }

    /**
     * Montant applicable à une valeur mesurée : palier correspondant si l'un
     * couvre la valeur, montant de base sinon.
     */
    public function montantPourValeur(Formule $formule, int $valeur): int
    {
        return $this->montantActuel($formule, $this->palierPour($formule, $valeur));
    }

    /**
     * Fige le montant en vue de l'attacher à une commande.
     *
     * C'est cette recopie — et non une relecture ultérieure de la formule —
     * qui garantit qu'une commande déjà passée conserve son montant d'origine.
     *
     * @throws TarifNonConfigureException si la formule est désactivée ou si
     *                                    aucun montant n'est paramétré
     */
    public function figer(Formule $formule, ?PalierTarifaire $palier = null): MontantFige
    {
        if (!$formule->isActif()) {
            throw new TarifNonConfigureException(sprintf(
                'La formule « %s » est désactivée et ne peut plus être appliquée.',
                $formule->getLibelle(),
            ));
        }

        if (null !== $palier && !$palier->isActif()) {
            throw new TarifNonConfigureException(sprintf(
                'Le palier « %s » est désactivé et ne peut plus être appliqué.',
                $palier->getLibelle(),
            ));
        }

        return new MontantFige(
            montant: $this->montantActuel($formule, $palier),
            libelle: $this->libelle($formule, $palier),
            formuleId: $formule->getId(),
            palierId: $palier?->getId(),
        );
    }

    /**
     * Fige le montant correspondant à une valeur mesurée.
     */
    public function figerPourValeur(Formule $formule, int $valeur): MontantFige
    {
        return $this->figer($formule, $this->palierPour($formule, $valeur));
    }

    /**
     * Montant d'une prestation facturée à la journée — la location de
     * véhicule.
     *
     * Une formule PAR_JOUR porte un prix journalier : c'est la seule
     * multiplication de l'application, et elle est ici, dans le service qui
     * fait autorité sur les montants. Les autres types de formule ne se
     * multiplient pas : le nombre de jours y sert de valeur mesurée pour la
     * sélection d'un palier, ou reste sans effet sur un forfait.
     */
    public function montantPourJours(Formule $formule, int $jours): int
    {
        if ($jours < 1) {
            throw new TarifNonConfigureException('Une durée de location se compte en jours entiers, au moins un.');
        }

        if (TypeTarif::PAR_JOUR !== $formule->getTypeTarif()) {
            return $this->montantPourValeur($formule, $jours);
        }

        return $this->montantActuel($formule) * $jours;
    }

    /**
     * Fige le montant d'une location d'une durée donnée.
     *
     * @throws TarifNonConfigureException si la formule est désactivée, si
     *                                    aucun montant n'est paramétré ou si
     *                                    la durée est nulle
     */
    public function figerPourJours(Formule $formule, int $jours): MontantFige
    {
        if (TypeTarif::PAR_JOUR !== $formule->getTypeTarif()) {
            return $this->figerPourValeur($formule, $jours);
        }

        // Le contrôle d'activité de figer() doit s'appliquer aussi ici : on
        // fige d'abord au tarif journalier, puis on porte le total.
        $journalier = $this->figer($formule);

        return new MontantFige(
            montant: $this->montantPourJours($formule, $jours),
            libelle: mb_substr(sprintf(
                '%s — %d jour%s',
                $journalier->getLibelle(),
                $jours,
                $jours > 1 ? 's' : '',
            ), 0, 255),
            formuleId: $formule->getId(),
        );
    }

    private function libelle(Formule $formule, ?PalierTarifaire $palier): string
    {
        $libelle = null !== $palier
            ? sprintf('%s — %s', $formule->getLibelle(), $palier->getLibelle())
            : (string) $formule->getLibelle();

        return mb_substr($libelle, 0, 255);
    }

    private function verifierAppartenance(Formule $formule, PalierTarifaire $palier): void
    {
        if ($palier->getFormule() !== $formule) {
            throw new TarifNonConfigureException(sprintf(
                'Le palier « %s » n\'appartient pas à la formule « %s ».',
                $palier->getLibelle(),
                $formule->getLibelle(),
            ));
        }
    }
}
