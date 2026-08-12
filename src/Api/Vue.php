<?php

namespace App\Api;

use App\Entity\Agent;
use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\DocumentCommercial;
use App\Entity\Formule;
use App\Entity\Livrable;
use App\Entity\Paiement;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\User;
use App\Entity\Vehicule;
use App\Service\BilanMarche;
use App\Service\BilanReglement;

/**
 * Mise en forme des entités pour l'API.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI UNE COUCHE À PART
 *
 *  Les entités ne sont **jamais** sérialisées directement. Trois raisons, et
 *  la troisième est la plus importante :
 *
 *   • elles portent des informations internes — chemins de stockage des
 *     fichiers, références d'opérateur, identifiants de formule — qui n'ont
 *     rien à faire dans une réponse publique ;
 *   • leur structure change au gré des besoins du back office, alors qu'un
 *     contrat d'API doit tenir dans le temps : une application mobile déjà
 *     installée ne se met pas à jour d'un claquement de doigts ;
 *   • un oubli de groupe de sérialisation est silencieux. Ici, ce qui n'est
 *     pas écrit n'est pas exposé — il n'y a rien à oublier.
 *
 *  Chaque méthode est donc le **contrat** de sa ressource, lisible d'un coup
 *  d'œil. Les montants sont des entiers en FCFA, les dates au format ISO 8601.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class Vue
{
    /**
     * @return array<string, mixed>
     */
    public static function utilisateur(User $user): array
    {
        return [
            'id' => $user->getId(),
            'email' => $user->getEmail(),
            'nom' => $user->getNom(),
            'prenom' => $user->getPrenom(),
            'nomComplet' => $user->getNomComplet(),
            'telephone' => $user->getTelephone(),
            'roles' => $user->getRoles(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function client(Client $client): array
    {
        return [
            'id' => $client->getId(),
            'nom' => $client->getNom(),
            'email' => $client->getEmail(),
            'telephone' => $client->getTelephonePrincipal()?->getNumero(),
            'lieuHabitation' => $client->getLieuHabitation(),
        ];
    }

    // -----------------------------------------------------------------
    // Catalogue
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public static function formule(Formule $formule): array
    {
        return [
            'id' => $formule->getId(),
            'libelle' => $formule->getLibelle(),
            'pole' => $formule->getPole()?->value,
            'typeTarif' => $formule->getTypeTarif()?->value,
            'typeTarifLibelle' => $formule->getTypeTarif()?->libelle(),
            'montant' => $formule->getMontant(),
            'devise' => 'XOF',
            'description' => $formule->getDescription(),
            'paliers' => array_map(
                static fn ($palier): array => [
                    'id' => $palier->getId(),
                    'libelle' => $palier->getLibelle(),
                    'montant' => $palier->getMontant(),
                    'valeurMin' => $palier->getValeurMin(),
                    'valeurMax' => $palier->getValeurMax(),
                ],
                iterator_to_array($formule->getPaliersActifs()),
            ),
        ];
    }

    /**
     * Véhicule tel qu'un client peut le voir : ni photo interne, ni état
     * d'exploitation détaillé.
     *
     * @return array<string, mixed>
     */
    public static function vehicule(Vehicule $vehicule, bool $pourAgence = false): array
    {
        $vue = [
            'id' => $vehicule->getId(),
            'immatriculation' => $vehicule->getImmatriculation(),
            'marque' => $vehicule->getMarque(),
            'modele' => $vehicule->getModele(),
            'designation' => $vehicule->getDesignation(),
            'categorie' => $vehicule->getCategorie()?->value,
            'categorieLibelle' => $vehicule->getCategorie()?->libelle(),
            'nombrePlaces' => $vehicule->getNombrePlaces(),
            'disponible' => $vehicule->estDisponible(),
        ];

        if ($pourAgence) {
            $vue['etat'] = $vehicule->getEtat()->value;
            $vue['etatLibelle'] = $vehicule->getEtat()->libelle();
        }

        return $vue;
    }

    // -----------------------------------------------------------------
    // Dossiers
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public static function commandeMarche(CommandeMarche $commande, ?BilanMarche $bilan = null): array
    {
        $vue = [
            'id' => $commande->getId(),
            'pole' => 'marche',
            'statut' => $commande->getStatut()->value,
            'statutLibelle' => $commande->getStatut()->libelle(),
            'listeCourses' => $commande->getListeCourses(),
            'budgetConfie' => $commande->getBudgetConfie(),
            'fraisService' => $commande->getFraisService()->getMontant(),
            'lieuLivraison' => $commande->getLieuLivraison(),
            'telephone' => $commande->getTelephone(),
            'dateCommande' => self::date($commande->getDateCommande()),
            'dateLivraison' => self::date($commande->getDateLivraison()),
            'client' => null !== $commande->getClient() ? self::client($commande->getClient()) : null,
            'collecteur' => self::agent($commande->getAgentCollecteur()),
        ];

        if (null !== $bilan) {
            // Les deux natures d'argent restent séparées jusque dans la
            // réponse : aucune clé « total » ne les additionne.
            $vue['finances'] = [
                'budgetConfie' => $bilan->budgetConfie,
                'totalDepenses' => $bilan->totalDepenses,
                'monnaieARendre' => $bilan->monnaieARendre,
                'depassement' => $bilan->depassement,
                'fraisService' => $bilan->fraisService,
                'coutTotalPourClient' => $bilan->coutTotalPourClient(),
            ];
            $vue['depenses'] = array_map(
                static fn ($depense): array => [
                    'id' => $depense->getId(),
                    'libelle' => $depense->getLibelle(),
                    'montant' => $depense->getMontant(),
                    'justificatif' => $depense->aUnJustificatif(),
                ],
                $commande->getDepenses()->toArray(),
            );
        }

        return $vue;
    }

    /**
     * @return array<string, mixed>
     */
    public static function prestation(Prestation $prestation, bool $detaille = false): array
    {
        $vue = [
            'id' => $prestation->getId(),
            'pole' => 'prestation',
            'type' => $prestation->getType()?->value,
            'typeLibelle' => $prestation->getType()?->libelle(),
            'statut' => $prestation->getStatut()->value,
            'statutLibelle' => $prestation->getStatut()->libelle(),
            'montant' => $prestation->getMontant(),
            'tarifLibelle' => $prestation->getTarif()->getLibelle(),
            'datePrevue' => self::date($prestation->getDatePrevue()),
            'lieu' => $prestation->getLieu(),
            'dateCreation' => self::date($prestation->getDateCreation()),
            'client' => null !== $prestation->getClient() ? self::client($prestation->getClient()) : null,
            'agent' => self::agent($prestation->getAgentAffecte()),
        ];

        if ($detaille) {
            $vue['options'] = $prestation->getOptionsLisibles();
            $vue['livrables'] = array_map(
                static fn (Livrable $livrable): array => [
                    'id' => $livrable->getId(),
                    'description' => $livrable->getDescription(),
                    'fichierDepose' => $livrable->aUnFichier(),
                    'remis' => $livrable->estLivre(),
                    'dateLivraison' => self::date($livrable->getDateLivraison()),
                ],
                $prestation->getLivrables()->toArray(),
            );
        }

        return $vue;
    }

    /**
     * @return array<string, mixed>
     */
    public static function reservation(Reservation $reservation): array
    {
        $caution = $reservation->getCaution();

        return [
            'id' => $reservation->getId(),
            'pole' => 'location',
            'statut' => $reservation->getStatut()->value,
            'statutLibelle' => $reservation->getStatut()->libelle(),
            'dateDebut' => self::date($reservation->getDateDebut()),
            'dateFin' => self::date($reservation->getDateFin()),
            'nombreDeJours' => $reservation->getNombreDeJours(),
            'montant' => $reservation->getMontant(),
            'tarifLibelle' => $reservation->getTarif()->getLibelle(),
            'avecChauffeur' => $reservation->isAvecChauffeur(),
            'chauffeur' => self::agent($reservation->getChauffeur()),
            'vehicule' => null !== $reservation->getVehicule()
                ? self::vehicule($reservation->getVehicule())
                : null,
            'client' => null !== $reservation->getClient() ? self::client($reservation->getClient()) : null,
            'caution' => $caution->estDemandee() ? [
                'montant' => $caution->getMontant(),
                'statut' => $caution->getStatut()?->value,
                'statutLibelle' => $caution->getStatut()?->libelle(),
                'montantRetenu' => $caution->getMontantRetenu(),
                'montantRestitue' => $caution->montantRestitue(),
                'motif' => $caution->getMotif(),
            ] : null,
            'dateCreation' => self::date($reservation->getDateCreation()),
        ];
    }

    // -----------------------------------------------------------------
    // Argent
    // -----------------------------------------------------------------

    /**
     * Un paiement tel que le client peut le voir.
     *
     * La référence interne — celle qui relie la notification de l'opérateur au
     * règlement — n'est **pas** exposée : la connaître permettrait de forger
     * une notification si le secret venait à fuir. L'URL de paiement, elle,
     * n'est rendue qu'à l'initiation.
     *
     * @return array<string, mixed>
     */
    public static function paiement(Paiement $paiement, bool $avecUrl = false): array
    {
        $vue = [
            'id' => $paiement->getId(),
            'montant' => $paiement->getMontant(),
            'devise' => 'XOF',
            'moyen' => $paiement->getMoyen()?->value,
            'moyenLibelle' => $paiement->getMoyen()?->libelle(),
            'type' => $paiement->getType()?->value,
            'typeLibelle' => $paiement->getType()?->libelle(),
            'statut' => $paiement->getStatut()->value,
            'statutLibelle' => $paiement->getStatut()->libelle(),
            'reference' => $paiement->getReferenceTransaction(),
            'date' => self::date($paiement->getDate()),
            'dateResolution' => self::date($paiement->getDateResolution()),
            'motifEchec' => $paiement->getCodeEchec(),
        ];

        if ($avecUrl) {
            $vue['urlPaiement'] = $paiement->getUrlPaiement();
        }

        return $vue;
    }

    /**
     * @return array<string, mixed>
     */
    public static function bilanReglement(BilanReglement $bilan): array
    {
        return [
            'totalDu' => $bilan->totalDu,
            'totalPaye' => $bilan->totalPaye,
            'totalEnAttente' => $bilan->totalEnAttente,
            'soldeRestant' => $bilan->soldeRestant(),
            'tropPercu' => $bilan->tropPercu(),
            'partConsignee' => $bilan->partConsignee,
            'estSolde' => $bilan->estSolde(),
            'tauxDeReglement' => $bilan->tauxDeReglement(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function document(DocumentCommercial $document): array
    {
        return [
            'id' => $document->getId(),
            'numero' => $document->getNumero(),
            'type' => $document->getType()?->value,
            'typeLibelle' => $document->getType()?->libelle(),
            'pole' => $document->getPole()?->value,
            'objet' => $document->getObjet(),
            'dateEmission' => self::date($document->getDateEmission()),
            'dateEcheance' => self::date($document->getDateEcheance()),
            'totalHt' => $document->getTotalHt(),
            'tauxTva' => $document->getTauxTva(),
            'totalTva' => $document->getTotalTva(),
            'totalNonTaxable' => $document->getTotalNonTaxable(),
            'totalTtc' => $document->getTotalTtc(),
        ];
    }

    // -----------------------------------------------------------------
    // Outils
    // -----------------------------------------------------------------

    /**
     * L'agent est réduit à son identité de travail : ni compte, ni rôles, ni
     * disponibilité. Un client n'a pas à savoir que son chauffeur est en congé.
     *
     * @return array<string, mixed>|null
     */
    public static function agent(?Agent $agent): ?array
    {
        if (null === $agent) {
            return null;
        }

        return [
            'id' => $agent->getId(),
            'nomComplet' => $agent->getNomComplet(),
            'type' => $agent->getType()->value,
        ];
    }

    /**
     * @param iterable<object>                     $elements
     * @param callable(object): array<string, mixed> $vue
     *
     * @return list<array<string, mixed>>
     */
    public static function liste(iterable $elements, callable $vue): array
    {
        $liste = [];

        foreach ($elements as $element) {
            $liste[] = $vue($element);
        }

        return $liste;
    }

    private static function date(?\DateTimeInterface $date): ?string
    {
        return $date?->format(\DateTimeInterface::ATOM);
    }
}
