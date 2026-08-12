<?php

namespace App\DataFixtures;

use App\Entity\Client;
use App\Entity\ClientTelephone;
use App\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Fiches client.
 *
 * Trois fiches, qui couvrent les trois situations réelles :
 *
 *  • CLIENT_PRINCIPAL a un compte et des dossiers dans les trois pôles —
 *    c'est lui qui alimente les tests d'espace client ;
 *  • CLIENT_SANS_DOSSIER a un compte mais rien à afficher, ce qui doit
 *    produire des listes vides et non des erreurs ;
 *  • CLIENT_DE_COMPTOIR n'a aucun compte. Ses dossiers existent et servent
 *    de témoin : aucun d'eux ne doit jamais apparaître dans l'espace d'un
 *    autre client.
 */
final class ClientsFixtures extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    /**
     * Jeu de la suite de tests : les assertions portent sur ses valeurs exactes.
     * Le jeu de démonstration vit à part, dans le groupe « demo ».
     *
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['test'];
    }

    public function load(ObjectManager $manager): void
    {
        $principal = $this->fiche(
            'Kouassi Awa',
            'Cocody Angré 7e Tranche, Abidjan',
            '+225 07 00 00 00 01',
            $this->getReference(JeuDeDonnees::USER_CLIENT, User::class),
        );
        $principal->setEmail(JeuDeDonnees::EMAIL_CLIENT);
        $this->addReference(JeuDeDonnees::CLIENT_PRINCIPAL, $principal);
        $manager->persist($principal);

        $sansDossier = $this->fiche(
            'N\'Guessan Paul',
            'Yopougon Selmer, Abidjan',
            '+225 07 00 00 00 02',
            $this->getReference(JeuDeDonnees::USER_CLIENT_SANS_DOSSIER, User::class),
        );
        $sansDossier->setEmail(JeuDeDonnees::EMAIL_CLIENT_SANS_DOSSIER);
        $this->addReference(JeuDeDonnees::CLIENT_SANS_DOSSIER, $sansDossier);
        $manager->persist($sansDossier);

        // Pas de compte : le cas majoritaire au comptoir. La fiche doit
        // pouvoir porter des dossiers sans qu'aucun User n'existe.
        $comptoir = $this->fiche(
            'Entreprise Sikadi',
            'Treichville Zone 3, Abidjan',
            '+225 27 00 00 00 03',
            null,
        );
        $this->addReference(JeuDeDonnees::CLIENT_DE_COMPTOIR, $comptoir);
        $manager->persist($comptoir);

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [ComptesFixtures::class];
    }

    private function fiche(string $nom, string $lieu, string $telephone, ?User $user): Client
    {
        $client = new Client();
        $client->setNom($nom);
        $client->setLieuHabitation($lieu);
        $client->addTelephone(new ClientTelephone($telephone, 'Principal', true));

        if (null !== $user) {
            $client->setUser($user);
        }

        return $client;
    }
}
