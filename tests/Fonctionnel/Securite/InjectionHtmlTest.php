<?php

namespace App\Tests\Fonctionnel\Securite;

use App\DataFixtures\JeuDeDonnees;
use App\Entity\Client;
use App\Entity\CommandeMarche;
use App\Entity\MontantFige;
use App\Entity\User;
use App\Tests\Fonctionnel\CasApi;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les données saisies par un tiers ne doivent jamais être rendues comme du
 * balisage.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  LE CHEMIN D'ATTAQUE COUVERT ICI
 *
 *  Le site public accepte des demandes de visiteurs **anonymes** : lieu de
 *  livraison, nom, téléphone, liste de courses. Ces champs sont libres — seule
 *  leur longueur est contrainte, et c'est normal, une adresse ivoirienne ne se
 *  décrit pas par une expression régulière.
 *
 *  Ces mêmes valeurs sont ensuite affichées dans le back office, sous les yeux
 *  d'un superviseur authentifié. Si elles y étaient rendues sans échappement,
 *  un visiteur inconnu écrirait du script dans la session de l'agence : lecture
 *  des dossiers, création de comptes, tout ce que l'utilisateur peut faire.
 *
 *  C'est exactement ce que permettait la macro `fiche()`, qui rendait chaque
 *  valeur avec `|raw`. Ces tests montent la démonstration complète — dépôt
 *  anonyme, puis consultation par le personnel — et vérifient que la charge
 *  ressort inerte.
 * ─────────────────────────────────────────────────────────────────────────
 */
final class InjectionHtmlTest extends CasApi
{
    /**
     * Charges typiques, toutes inoffensives une fois échappées.
     *
     * @return iterable<string, array{string}>
     */
    public static function chargesHostiles(): iterable
    {
        yield 'balise image' => ['<img src=x onerror="alert(1)">'];
        yield 'balise script' => ['<script>alert(1)</script>'];
        yield 'gestionnaire en ligne' => ['" onmouseover="alert(1)'];
        yield 'iframe' => ['<iframe src="https://exemple.test"></iframe>'];
    }

    /**
     * Le cas le plus grave : un visiteur anonyme dépose une commande dont le
     * lieu de livraison porte du script, et le superviseur ouvre le dossier.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('chargesHostiles')]
    public function testUneCommandeDeposeeAnonymementNInjectePasDeBalisage(string $charge): void
    {
        $commande = $this->commandeAvecLieu($charge);

        $this->client->loginUser($this->superviseur());
        $this->client->request('GET', '/admin/marche/'.$commande->getId());

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());

        $this->assertBalisageInerte($charge);
    }

    /**
     * Le même dossier vu depuis l'espace client : la fiche y est rendue par une
     * autre macro, qui doit échapper tout autant.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('chargesHostiles')]
    public function testLEspaceClientNInjectePasDeBalisage(string $charge): void
    {
        $commande = $this->commandeAvecLieu($charge, pourLeClientPrincipal: true);

        $this->client->loginUser($this->clientConnecte());
        $this->client->request('GET', '/espace-client/commandes/'.$commande->getId());

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());

        $this->assertBalisageInerte($charge);
    }

    /**
     * Le nom du client remonte dans plusieurs écrans du back office — liste des
     * clients, fiche, règlements. Il vient lui aussi du formulaire public.
     */
    public function testLeNomDUnClientNInjectePasDeBalisage(): void
    {
        $charge = '<script>alert("client")</script>';

        $client = $this->trouver(Client::class, ['nom' => 'Kouassi Awa']);
        $client->setNom($charge);
        $this->em()->flush();
        $this->em()->clear();

        $this->client->loginUser($this->superviseur());
        $this->client->request('GET', '/admin/clients/'.$client->getId());

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
        $this->assertBalisageInerte($charge);
    }

    /**
     * Le journal d'audit conserve des valeurs venues de partout — dont
     * l'adresse IP et l'identité de l'auteur. Il les affiche telles quelles.
     */
    public function testLaFicheDUnVehiculeNInjectePasDeBalisage(): void
    {
        $charge = '<img src=x onerror="alert(1)">';

        $vehicule = $this->trouver(\App\Entity\Vehicule::class, [
            'immatriculation' => JeuDeDonnees::VEHICULE_LIBRE_IMMAT,
        ]);
        $vehicule->setMarque($charge);
        $this->em()->flush();
        $this->em()->clear();

        $this->client->loginUser($this->superviseur());
        $this->client->request('GET', '/admin/vehicules/'.$vehicule->getId());

        $this->assertStatut(Response::HTTP_OK, $this->client->getResponse());
        $this->assertBalisageInerte($charge);
    }

    // -----------------------------------------------------------------
    //  Aides
    // -----------------------------------------------------------------

    /**
     * La charge doit apparaître **échappée** dans la page : visible comme
     * texte, inerte comme balisage.
     */
    private function assertBalisageInerte(string $charge): void
    {
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertStringNotContainsString(
            $charge,
            $html,
            sprintf('La charge « %s » est rendue telle quelle : le balisage s\'exécuterait.', $charge),
        );

        // Et elle doit tout de même être affichée : échapper ne veut pas dire
        // effacer — le personnel doit lire ce que le client a écrit.
        $this->assertStringContainsString(
            htmlspecialchars($charge, \ENT_QUOTES, 'UTF-8'),
            $html,
            'La valeur doit rester lisible, sous forme échappée.',
        );
    }

    private function commandeAvecLieu(string $lieu, bool $pourLeClientPrincipal = false): CommandeMarche
    {
        $client = $this->trouver(Client::class, [
            'nom' => $pourLeClientPrincipal ? 'Kouassi Awa' : 'Entreprise Sikadi',
        ]);

        $commande = new CommandeMarche($client, new MontantFige(2_000, 'Frais de service'));
        $commande->setListeCourses('Riz, huile');
        $commande->setBudgetConfie(10_000);
        $commande->setLieuLivraison($lieu);
        $commande->setTelephone('+225 07 00 00 00 00');

        $this->em()->persist($commande);
        $this->em()->flush();
        $this->em()->clear();

        return $commande;
    }

    private function superviseur(): User
    {
        return $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_SUPERVISEUR]);
    }

    private function clientConnecte(): User
    {
        return $this->trouver(User::class, ['email' => JeuDeDonnees::EMAIL_CLIENT]);
    }
}
