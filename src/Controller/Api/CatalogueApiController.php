<?php

namespace App\Controller\Api;

use App\Api\Vue;
use App\Entity\Periode;
use App\Enum\CategorieVehicule;
use App\Enum\Pole;
use App\Enum\TypePrestation;
use App\Repository\FormuleRepository;
use App\Repository\VehiculeRepository;
use App\Service\VerificateurDisponibilite;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Catalogue public : ce qu'un visiteur peut consulter sans compte.
 *
 * C'est la seule partie de l'API ouverte aux anonymes, et le choix est
 * délibéré : les tarifs et la flotte sont des informations commerciales, faites
 * pour être vues. Rien de ce qui est exposé ici ne concerne un dossier ou une
 * personne — ni client, ni agent, ni réservation.
 *
 * Les formules désactivées n'apparaissent pas : elles ne sont conservées que
 * pour la lecture de l'historique.
 */
#[Route('/api/catalogue')]
#[OA\Tag(name: 'Catalogue public')]
class CatalogueApiController extends AbstractController
{
    #[Route('/formules', name: 'api_catalogue_formules', methods: ['GET'])]
    #[OA\Get(
        summary: 'Grille tarifaire en vigueur',
        description: 'Formules actives, paliers compris. Filtrable par pôle.',
    )]
    #[OA\Parameter(
        name: 'pole',
        in: 'query',
        description: 'marche, prestation ou location',
        schema: new OA\Schema(type: 'string', enum: ['marche', 'prestation', 'location']),
    )]
    #[OA\Response(response: 200, description: 'Formules actives')]
    public function formules(Request $requete, FormuleRepository $formules): JsonResponse
    {
        $pole = Pole::tryFrom((string) $requete->query->get('pole', ''));

        return $this->json([
            'formules' => Vue::liste($formules->findActives($pole), Vue::formule(...)),
        ]);
    }

    /**
     * Nature des prestations proposées. Le catalogue est porté par une
     * énumération, pas par une table : il n'y a rien à administrer, et
     * l'application mobile peut s'y fier pour construire ses écrans.
     */
    #[Route('/prestations', name: 'api_catalogue_prestations', methods: ['GET'])]
    #[OA\Get(summary: 'Types de prestations proposés')]
    #[OA\Response(response: 200, description: 'Types de prestations')]
    public function prestations(FormuleRepository $formules): JsonResponse
    {
        return $this->json([
            'types' => array_map(
                static fn (TypePrestation $type): array => [
                    'code' => $type->value,
                    'libelle' => $type->libelle(),
                    'seDerouleSurPlace' => $type->seDerouleSurPlace(),
                    'factureeALaDuree' => $type->estFactureeALaDuree(),
                ],
                TypePrestation::cases(),
            ),
            'formules' => Vue::liste($formules->findActives(Pole::PRESTATION), Vue::formule(...)),
        ]);
    }

    /**
     * Flotte proposée à la location.
     *
     * Sans dates, la réponse décrit le parc. Avec `du` et `au`, elle ne retient
     * que les véhicules **réellement libres sur toute la période** : la
     * question « qu'est-ce qui est disponible ? » n'a pas de réponse hors d'un
     * créneau donné.
     */
    #[Route('/vehicules', name: 'api_catalogue_vehicules', methods: ['GET'])]
    #[OA\Get(
        summary: 'Véhicules du parc, et recherche de disponibilité',
        description: "Sans dates, rend le parc. Avec `du` et `au`, ne retient que les véhicules "
            .'libres sur toute la période demandée.',
    )]
    #[OA\Parameter(name: 'du', in: 'query', description: 'Début, ISO 8601', schema: new OA\Schema(type: 'string', format: 'date-time'))]
    #[OA\Parameter(name: 'au', in: 'query', description: 'Fin, ISO 8601', schema: new OA\Schema(type: 'string', format: 'date-time'))]
    #[OA\Parameter(name: 'categorie', in: 'query', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'places', in: 'query', description: 'Nombre de places minimum', schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Véhicules')]
    #[OA\Response(response: 400, description: 'Période mal formée')]
    public function vehicules(
        Request $requete,
        VehiculeRepository $vehicules,
        VerificateurDisponibilite $disponibilite,
    ): JsonResponse {
        $categorie = CategorieVehicule::tryFrom((string) $requete->query->get('categorie', ''));
        $places = $requete->query->getInt('places') ?: null;

        $du = $this->instant($requete->query->get('du'));
        $au = $this->instant($requete->query->get('au'));

        if (null === $du && null === $au) {
            $parc = $vehicules->findDisponibles($categorie, $places);

            return $this->json([
                'periode' => null,
                'vehicules' => Vue::liste($parc, static fn ($v): array => Vue::vehicule($v)),
            ]);
        }

        if (null === $du || null === $au) {
            return $this->json(
                ['erreur' => 'Les deux bornes « du » et « au » sont attendues, au format ISO 8601.'],
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        $periode = new Periode($du, $au);

        if (!$periode->estComplete()) {
            return $this->json(
                ['erreur' => 'La date de fin doit être postérieure à la date de début.'],
                JsonResponse::HTTP_BAD_REQUEST,
            );
        }

        $libres = $disponibilite->vehiculesDisponibles($periode);

        // Les filtres de catégorie et de capacité s'appliquent après la
        // disponibilité : c'est elle qui coûte, et la liste est déjà courte.
        $libres = array_values(array_filter($libres, static function ($vehicule) use ($categorie, $places): bool {
            if (null !== $categorie && $vehicule->getCategorie() !== $categorie) {
                return false;
            }

            return null === $places || (int) $vehicule->getNombrePlaces() >= $places;
        }));

        return $this->json([
            'periode' => [
                'du' => $du->format(\DateTimeInterface::ATOM),
                'au' => $au->format(\DateTimeInterface::ATOM),
                'nombreDeJours' => $periode->nombreDeJours(),
            ],
            'vehicules' => Vue::liste($libres, static fn ($v): array => Vue::vehicule($v)),
        ]);
    }

    private function instant(mixed $valeur): ?\DateTimeImmutable
    {
        if (!is_string($valeur) || '' === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur);
        } catch (\Exception) {
            return null;
        }
    }
}
