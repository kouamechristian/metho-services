<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\ClientTelephone;
use App\Entity\CommandeMarche;
use App\Entity\Formule;
use App\Entity\Periode;
use App\Entity\Prestation;
use App\Entity\Reservation;
use App\Entity\Vehicule;
use App\Enum\TypePrestation;
use App\Exception\ChauffeurIndisponibleException;
use App\Exception\DemandeInvalideException;
use App\Exception\VehiculeIndisponibleException;
use App\Repository\ClientRepository;
use App\Repository\CommandeMarcheRepository;
use App\Repository\PrestationRepository;
use App\Repository\ReservationRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Enregistrement d'une demande, quelle que soit la porte d'entrée.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  UNE SEULE FAÇON DE CRÉER UN DOSSIER
 *
 *  Trois portes mènent au même endroit : le back office, l'API mobile et les
 *  formulaires du site public. Si chacune créait les dossiers à sa manière,
 *  les règles divergeraient — un tarif figé ici et pas là, une disponibilité
 *  vérifiée d'un côté seulement.
 *
 *  Ce service est donc le passage obligé. Il fige le tarif par le
 *  Tarificateur, vérifie la disponibilité par VerificateurDisponibilite, et
 *  laisse les machines à états faire avancer les statuts. Les contrôleurs ne
 *  font que traduire une requête en appel.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Un dossier déposé depuis le site naît au **premier statut** de son cycle :
 * commande NOUVELLE, prestation en DEVIS, réservation en DEMANDE. Rien n'est
 * engagé tant que l'agence n'a pas validé — un visiteur ne s'octroie pas un
 * véhicule.
 */
final class DepotDemandes
{
    public function __construct(
        private readonly ClientRepository $clients,
        private readonly CommandeMarcheRepository $commandes,
        private readonly PrestationRepository $prestations,
        private readonly ReservationRepository $reservations,
        private readonly Tarificateur $tarificateur,
        private readonly VerificateurDisponibilite $disponibilite,
        private readonly ValidatorInterface $validateur,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Dernier filet avant l'écriture.
     *
     * Les formulaires du site et les contrôleurs de l'API valident déjà, mais
     * chacun à leur manière ; les contraintes portées par l'entité, elles, sont
     * les mêmes pour tout le monde. Les faire jouer ici garantit qu'aucune
     * porte d'entrée ne peut enregistrer un dossier que les autres refuseraient.
     *
     * @throws DemandeInvalideException
     */
    private function exigerQueCeSoitValide(object $dossier): void
    {
        $violations = $this->validateur->validate($dossier);

        if (count($violations) > 0) {
            throw new DemandeInvalideException($violations);
        }
    }

    // -----------------------------------------------------------------
    // Le client
    // -----------------------------------------------------------------

    /**
     * Retrouve la fiche client par son téléphone, ou la crée.
     *
     * Le numéro est la clé opérationnelle de ce métier : c'est par lui que
     * passe la livraison, et c'est ce qu'un client donne spontanément. Un
     * habitué qui repasse commande retrouve donc son dossier au lieu d'ouvrir
     * une fiche de plus.
     *
     * Le revers est assumé : quelqu'un qui saisirait le numéro d'un tiers
     * rattacherait sa demande à la fiche de ce tiers. Rien ne lui est
     * **divulgué** pour autant — consulter un dossier exige un compte (voir
     * App\Api\AccesApi) —, et la demande arrive au premier statut, sous les
     * yeux de l'agence avant tout engagement. La limitation de débit borne la
     * nuisance.
     *
     * @throws DemandeInvalideException si la fiche à créer est incomplète
     */
    public function trouverOuCreerLeClient(string $nom, string $telephone, string $lieu, ?string $email = null): Client
    {
        $normalise = $this->normaliserLeTelephone($telephone);
        $client = $this->clients->findOneParTelephone($normalise);

        if (null !== $client) {
            return $client;
        }

        $client = (new Client())
            ->setNom(trim($nom))
            ->setLieuHabitation(trim($lieu))
            ->setEmail(null !== $email && '' !== trim($email) ? trim($email) : null)
        ;
        $client->addTelephone((new ClientTelephone())->setNumero($telephone)->setPrincipal(true));

        // Une fiche déjà connue est rendue telle quelle : c'est une fiche
        // neuve, et elle seule, qui doit satisfaire les contraintes du jour.
        $this->exigerQueCeSoitValide($client);
        $this->clients->save($client);
        $this->logger->info('Fiche client créée depuis une demande publique : {nom}.', ['nom' => $client->getNom()]);

        return $client;
    }

    /**
     * Ramène un numéro à ses seuls chiffres, indicatif compris : « +225 07 00 »
     * et « 0700 » doivent désigner le même abonné.
     */
    public function normaliserLeTelephone(string $telephone): string
    {
        return (string) preg_replace('/[^0-9]/', '', $telephone);
    }

    // -----------------------------------------------------------------
    // Pôle Marché
    // -----------------------------------------------------------------

    /**
     * @throws DemandeInvalideException si les contraintes de l'entité refusent la demande
     */
    public function deposerUneCommande(
        Client $client,
        string $listeCourses,
        int $budget,
        string $lieuLivraison,
        string $telephone,
        Formule $formule,
    ): CommandeMarche {
        // Le tarif est figé ici : le demandeur ne décide pas de ce qu'il paie.
        $commande = new CommandeMarche($client, $this->tarificateur->figer($formule));
        $commande
            ->setListeCourses(trim($listeCourses))
            ->setBudgetConfie($budget)
            ->setLieuLivraison(trim($lieuLivraison))
            ->setTelephone(trim($telephone))
        ;

        $this->exigerQueCeSoitValide($commande);
        $this->commandes->save($commande);
        $this->logger->info('Commande Marché n°{id} déposée.', ['id' => $commande->getId()]);

        return $commande;
    }

    // -----------------------------------------------------------------
    // Pôle Prestations
    // -----------------------------------------------------------------

    /**
     * @throws DemandeInvalideException si les contraintes de l'entité refusent la demande
     */
    public function deposerUneDemandeDePrestation(
        Client $client,
        TypePrestation $type,
        Formule $formule,
        ?int $dureeSecondes = null,
        ?string $lieu = null,
        ?\DateTimeImmutable $datePrevue = null,
    ): Prestation {
        $prestation = new Prestation($client, $type);
        $prestation
            ->setLieu(null !== $lieu && '' !== trim($lieu) ? trim($lieu) : null)
            ->setDatePrevue($datePrevue)
        ;

        if (null !== $dureeSecondes && $dureeSecondes > 0) {
            $prestation->setDureeSecondes($dureeSecondes);
        }

        // Pour une formule à paliers, la durée détermine celui qui s'applique.
        $prestation->setTarif(null !== $dureeSecondes && $dureeSecondes > 0
            ? $this->tarificateur->figerPourValeur($formule, $dureeSecondes)
            : $this->tarificateur->figer($formule));

        $this->exigerQueCeSoitValide($prestation);
        $this->prestations->save($prestation);
        $this->logger->info('Demande de prestation n°{id} déposée.', ['id' => $prestation->getId()]);

        return $prestation;
    }

    // -----------------------------------------------------------------
    // Pôle Location
    // -----------------------------------------------------------------

    /**
     * @param int|null $montantCaution somme à consigner, quand l'agence en demande une
     *
     * @throws VehiculeIndisponibleException   si le créneau est déjà pris
     * @throws ChauffeurIndisponibleException  si le chauffeur demandé ne l'est pas
     * @throws DemandeInvalideException        si les contraintes de l'entité refusent la demande
     */
    public function deposerUneReservation(
        Client $client,
        Vehicule $vehicule,
        Periode $periode,
        Formule $formule,
        bool $avecChauffeur = false,
        ?int $montantCaution = null,
    ): Reservation {
        $reservation = new Reservation($vehicule, $client, $periode);
        $reservation
            ->setAvecChauffeur($avecChauffeur)
            ->setMontantCaution($montantCaution)
            ->setTarif($this->tarificateur->figerPourJours($formule, $periode->nombreDeJours()))
        ;

        // La disponibilité fait autorité, et elle est vérifiée avant toute
        // écriture : inutile d'enregistrer une demande que le créneau
        // condamne déjà.
        $this->disponibilite->verifierReservation($reservation);

        $this->exigerQueCeSoitValide($reservation);
        $this->reservations->save($reservation);
        $this->logger->info('Demande de réservation n°{id} déposée.', ['id' => $reservation->getId()]);

        return $reservation;
    }

    /**
     * Véhicules réellement libres sur une période — la recherche du site
     * public, qui n'écrit rien.
     *
     * @return list<Vehicule>
     */
    public function chercherLesVehiculesLibres(Periode $periode): array
    {
        return $this->disponibilite->vehiculesDisponibles($periode);
    }
}
