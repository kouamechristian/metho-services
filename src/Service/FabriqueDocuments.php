<?php

namespace App\Service;

use App\Entity\CommandeMarche;
use App\Entity\DocumentCommercial;
use App\Entity\LigneDocument;
use App\Entity\Prestation;
use App\Entity\Reglable;
use App\Entity\Reservation;
use App\Enum\Pole;
use App\Enum\TypeDocument;
use App\Repository\DocumentCommercialRepository;

/**
 * Construit un devis ou une facture à partir d'un dossier.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  UNE STRATÉGIE PAR PÔLE, ET UNE SEULE RÈGLE DE TVA
 *
 *  Les trois pôles ne se facturent pas de la même façon, mais tous obéissent
 *  au même principe : **la TVA ne porte que sur ce que l'agence gagne.**
 *
 *   • Prestations — le tarif est intégralement un produit : il est taxé.
 *   • Location    — le tarif est taxé ; la caution, somme consignée puis
 *                   rendue, ne l'est pas.
 *   • Marché      — seuls les frais de service sont taxés. Le budget confié
 *                   est l'argent du client : le taxer reviendrait à percevoir
 *                   une TVA sur des sommes qui ne nous appartiennent pas.
 *
 *  C'est le prolongement direct de la règle du pôle Marché
 *  (voir docs/finance-marche.md), portée jusqu'au document imprimé.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le service ne calcule aucun montant du pôle Marché : il les demande à
 * MarcheFinanceService, seule autorité en la matière.
 */
final class FabriqueDocuments
{
    public function __construct(
        private readonly NumeroteurDocuments $numeroteur,
        private readonly MarcheFinanceService $marche,
        private readonly DocumentCommercialRepository $documents,
        private readonly int $tauxTva,
        private readonly bool $assujettiTva,
    ) {
    }

    public function devisPour(Reglable $dossier): DocumentCommercial
    {
        return $this->construire($dossier, TypeDocument::DEVIS);
    }

    public function facturePour(Reglable $dossier): DocumentCommercial
    {
        return $this->construire($dossier, TypeDocument::FACTURE);
    }

    /**
     * Assemble le document, lui réserve un numéro et l'enregistre.
     *
     * Le numéro est demandé **en dernier**, une fois le contenu constitué :
     * un échec de composition ne doit pas consommer un rang de la série.
     */
    public function construire(Reglable $dossier, TypeDocument $type): DocumentCommercial
    {
        $lignes = $this->lignes($dossier, $type);

        $document = new DocumentCommercial(
            numero: $this->numeroteur->prochainNumero($type),
            type: $type,
            pole: $this->pole($dossier),
        );

        $document
            ->rattacherA($dossier)
            ->recopierLeClient($dossier->getClient())
            ->setObjet($this->objet($dossier))
            ->composer($lignes, $this->tauxApplicable($lignes))
            ->setMentions($this->mentions($dossier, $type))
        ;

        $this->documents->save($document);

        return $document;
    }

    /**
     * Taux appliqué au document. Zéro si l'entreprise n'est pas assujettie, ou
     * si aucune ligne n'est taxable — auquel cas afficher un taux serait
     * trompeur.
     *
     * @param list<LigneDocument> $lignes
     */
    private function tauxApplicable(array $lignes): int
    {
        if (!$this->assujettiTva) {
            return 0;
        }

        foreach ($lignes as $ligne) {
            if ($ligne->baseTaxable() > 0) {
                return $this->tauxTva;
            }
        }

        return 0;
    }

    private function pole(Reglable $dossier): Pole
    {
        return match (true) {
            $dossier instanceof CommandeMarche => Pole::MARCHE,
            $dossier instanceof Prestation => Pole::PRESTATION,
            $dossier instanceof Reservation => Pole::LOCATION,
            default => throw new \InvalidArgumentException(sprintf(
                'Aucun pôle ne correspond à un %s.',
                get_debug_type($dossier),
            )),
        };
    }

    /**
     * @return list<LigneDocument>
     */
    private function lignes(Reglable $dossier, TypeDocument $type): array
    {
        return match (true) {
            $dossier instanceof CommandeMarche => $this->lignesMarche($dossier, $type),
            $dossier instanceof Prestation => $this->lignesPrestation($dossier),
            $dossier instanceof Reservation => $this->lignesReservation($dossier),
            default => throw new \InvalidArgumentException(sprintf(
                'Aucune règle de facturation ne couvre un %s.',
                get_debug_type($dossier),
            )),
        };
    }

    // -----------------------------------------------------------------
    // Pôle Prestations
    // -----------------------------------------------------------------

    /**
     * @return list<LigneDocument>
     */
    private function lignesPrestation(Prestation $prestation): array
    {
        $options = $prestation->getOptionsLisibles();
        $detail = [];

        foreach ($options as $libelle => $valeur) {
            $detail[] = sprintf('%s : %s', $libelle, $valeur);
        }

        if (null !== $prestation->getDatePrevue()) {
            $detail[] = 'Intervention du '.$prestation->getDatePrevue()->format('d/m/Y');
        }

        if (null !== $prestation->getLieu() && '' !== $prestation->getLieu()) {
            $detail[] = 'Lieu : '.$prestation->getLieu();
        }

        return [
            new LigneDocument(
                designation: $prestation->getTarif()->getLibelle() ?: $prestation->getType()?->libelle() ?? 'Prestation',
                prixUnitaire: $prestation->getMontant(),
                detail: [] !== $detail ? implode(' · ', $detail) : null,
            ),
        ];
    }

    // -----------------------------------------------------------------
    // Pôle Location
    // -----------------------------------------------------------------

    /**
     * @return list<LigneDocument>
     */
    private function lignesReservation(Reservation $reservation): array
    {
        $vehicule = $reservation->getVehicule();
        $detail = [(string) $reservation->getPeriode(), sprintf('%d jour(s)', $reservation->getNombreDeJours())];

        if ($reservation->isAvecChauffeur()) {
            $detail[] = 'avec chauffeur';
        }

        $lignes = [
            new LigneDocument(
                designation: sprintf(
                    'Location %s%s',
                    $vehicule?->getDesignation() ?? 'véhicule',
                    null !== $vehicule ? ' ('.$vehicule->getImmatriculation().')' : '',
                ),
                prixUnitaire: $reservation->getMontant(),
                detail: implode(' · ', $detail),
            ),
        ];

        $caution = $reservation->getCaution();

        if (!$caution->estDemandee()) {
            return $lignes;
        }

        // La caution n'est pas un produit : elle est due au comptoir mais
        // rendue au retour. Hors taxe de plein droit, donc, et informative une
        // fois réglée — elle ne serait sinon comptée qu'une seconde fois.
        $lignes[] = new LigneDocument(
            designation: 'Caution (somme consignée, restituable)',
            prixUnitaire: (int) $caution->getMontant(),
            taxable: false,
            detail: $caution->estReglee() ? (string) $caution : 'à consigner à la remise des clés',
            informative: $caution->estReglee(),
        );

        return $lignes;
    }

    // -----------------------------------------------------------------
    // Pôle Marché
    // -----------------------------------------------------------------

    /**
     * Le document du pôle Marché fait apparaître les quatre sommes
     * distinctement — budget confié, dépenses justifiées, monnaie rendue,
     * frais de service — mais **ne facture que les frais**.
     *
     * Le budget est l'argent du client : il ne se facture pas, il se rend
     * compte. Sur un devis, il figure en somme à avancer ; sur une facture, il
     * est rappelé pour mémoire avec l'emploi qui en a été fait.
     *
     * @return list<LigneDocument>
     */
    private function lignesMarche(CommandeMarche $commande, TypeDocument $type): array
    {
        $bilan = $this->marche->bilan($commande);

        if (TypeDocument::DEVIS === $type) {
            return [
                new LigneDocument(
                    designation: 'Budget confié pour les achats',
                    prixUnitaire: $bilan->budgetConfie,
                    taxable: false,
                    detail: 'Somme avancée par le client, employée en achats puis restituée en monnaie. Non soumise à TVA.',
                ),
                new LigneDocument(
                    designation: 'Frais de service Metho Services',
                    prixUnitaire: $bilan->fraisService,
                    detail: $commande->getFraisService()->getLibelle() ?: null,
                ),
            ];
        }

        $lignes = [
            new LigneDocument(
                designation: 'Budget confié (pour mémoire)',
                prixUnitaire: $bilan->budgetConfie,
                taxable: false,
                informative: true,
                detail: 'Somme reçue du client avant la course.',
            ),
            new LigneDocument(
                designation: 'Dépenses justifiées',
                prixUnitaire: $bilan->totalDepenses,
                taxable: false,
                informative: true,
                detail: sprintf('%d justificatif(s) au dossier.', $commande->getDepenses()->count()),
            ),
            new LigneDocument(
                designation: 'Monnaie rendue au client',
                prixUnitaire: $bilan->monnaieARendre,
                taxable: false,
                informative: true,
                detail: $bilan->budgetEntierementUtilise()
                    ? 'Budget intégralement employé.'
                    : 'Restituée à la livraison.',
            ),
        ];

        // Le collecteur a avancé au-delà du budget : cette somme est réellement
        // due par le client, elle entre donc au net à payer — sans TVA, ce sont
        // ses propres achats.
        if ($bilan->budgetDepasse()) {
            $lignes[] = new LigneDocument(
                designation: 'Complément avancé par l\'agence',
                prixUnitaire: $bilan->depassement,
                taxable: false,
                detail: 'Dépenses au-delà du budget confié, à rembourser.',
            );
        }

        $lignes[] = new LigneDocument(
            designation: 'Frais de service Metho Services',
            prixUnitaire: $bilan->fraisService,
            detail: $commande->getFraisService()->getLibelle() ?: null,
        );

        return $lignes;
    }

    // -----------------------------------------------------------------
    // Habillage
    // -----------------------------------------------------------------

    private function objet(Reglable $dossier): string
    {
        return match (true) {
            $dossier instanceof CommandeMarche => sprintf('Commande Marché n° %d', (int) $dossier->getId()),
            $dossier instanceof Prestation => sprintf(
                'Prestation %s n° %d',
                $dossier->getType()?->libelle() ?? '',
                (int) $dossier->getId(),
            ),
            $dossier instanceof Reservation => sprintf(
                'Location de véhicule n° %d — %s',
                (int) $dossier->getId(),
                $dossier->getVehicule()?->getImmatriculation() ?? '',
            ),
            default => 'Prestation',
        };
    }

    private function mentions(Reglable $dossier, TypeDocument $type): ?string
    {
        if (!$dossier instanceof CommandeMarche) {
            return null;
        }

        $bilan = $this->marche->bilan($dossier);

        if (TypeDocument::DEVIS === $type) {
            return 'Le budget confié reste la propriété du client : il est employé en achats sur '
                .'justificatifs, et le reliquat lui est restitué à la livraison. Seuls les frais de '
                .'service rémunèrent l\'agence.';
        }

        return sprintf(
            'Reddition des comptes : budget confié %s FCFA = dépenses justifiées %s FCFA '
            .'+ monnaie rendue %s FCFA%s. Seuls les frais de service sont facturés et soumis à TVA ; '
            .'le budget confié demeure la propriété du client.',
            $this->fcfa($bilan->budgetConfie),
            $this->fcfa($bilan->totalDepenses),
            $this->fcfa($bilan->monnaieARendre),
            $bilan->budgetDepasse()
                ? sprintf(' − complément avancé par l\'agence %s FCFA', $this->fcfa($bilan->depassement))
                : '',
        );
    }

    private function fcfa(int $montant): string
    {
        return number_format($montant, 0, ',', ' ');
    }
}
