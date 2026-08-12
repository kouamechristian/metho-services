<?php

namespace App\DataFixtures;

use App\Entity\Agent;
use App\Entity\User;
use App\Enum\Disponibilite;
use App\Enum\TypeAgent;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Comptes de connexion et fiches agent.
 *
 * Un compte par rôle, plus trois cas particuliers qui existent uniquement
 * pour être refusés quelque part : le compte désactivé (ne doit obtenir aucun
 * jeton), le chauffeur en congé (ne doit être proposé par aucune affectation)
 * et le client sans dossier (son espace client doit être vide, pas en erreur).
 *
 * Les mots de passe sont réellement hachés — avec le coût abaissé du bloc
 * `when@test` de security.yaml — parce que les tests fonctionnels se
 * connectent pour de bon plutôt que de simuler un utilisateur.
 */
final class ComptesFixtures extends Fixture implements FixtureGroupInterface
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

    public function __construct(
        private readonly UserPasswordHasherInterface $hasheur,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        // --- Personnel de l'agence -------------------------------------

        $admin = $this->compte(
            JeuDeDonnees::EMAIL_ADMIN,
            'Konan',
            'Adjoua',
            [User::ROLE_ADMIN],
        );
        $this->addReference(JeuDeDonnees::USER_ADMIN, $admin);
        $manager->persist($admin);

        $superviseur = $this->compte(
            JeuDeDonnees::EMAIL_SUPERVISEUR,
            'Bamba',
            'Ibrahim',
            [User::ROLE_SUPERVISEUR],
        );
        $this->addReference(JeuDeDonnees::USER_SUPERVISEUR, $superviseur);
        $manager->persist($superviseur);

        $comptable = $this->compte(
            JeuDeDonnees::EMAIL_COMPTABLE,
            'Yao',
            'Mariam',
            [User::ROLE_COMPTABLE],
        );
        $this->addReference(JeuDeDonnees::USER_COMPTABLE, $comptable);
        $manager->persist($comptable);

        // --- Agents de terrain -----------------------------------------

        $userCollecteur = $this->compte(
            JeuDeDonnees::EMAIL_COLLECTEUR,
            'Traoré',
            'Seydou',
            [User::ROLE_AGENT_COLLECTEUR],
        );
        $this->addReference(JeuDeDonnees::USER_COLLECTEUR, $userCollecteur);
        $manager->persist($userCollecteur);

        $collecteur = new Agent($userCollecteur, TypeAgent::COLLECTEUR);
        $this->addReference(JeuDeDonnees::AGENT_COLLECTEUR, $collecteur);
        $manager->persist($collecteur);

        $userChauffeur = $this->compte(
            JeuDeDonnees::EMAIL_CHAUFFEUR,
            'Coulibaly',
            'Moussa',
            [User::ROLE_CHAUFFEUR],
        );
        $this->addReference(JeuDeDonnees::USER_CHAUFFEUR, $userChauffeur);
        $manager->persist($userChauffeur);

        $chauffeur = new Agent($userChauffeur, TypeAgent::CHAUFFEUR);
        $this->addReference(JeuDeDonnees::AGENT_CHAUFFEUR, $chauffeur);
        $manager->persist($chauffeur);

        // Chauffeur en congé : le type est bon, la disponibilité ne l'est pas.
        // Il doit être écarté de toute liste d'affectation.
        $userChauffeurEnConge = $this->compte(
            JeuDeDonnees::EMAIL_CHAUFFEUR_EN_CONGE,
            'Diarra',
            'Fatou',
            [User::ROLE_CHAUFFEUR],
        );
        $this->addReference(JeuDeDonnees::USER_CHAUFFEUR_EN_CONGE, $userChauffeurEnConge);
        $manager->persist($userChauffeurEnConge);

        $chauffeurEnConge = new Agent($userChauffeurEnConge, TypeAgent::CHAUFFEUR);
        $chauffeurEnConge->setDisponibilite(Disponibilite::CONGE);
        $this->addReference(JeuDeDonnees::AGENT_CHAUFFEUR_EN_CONGE, $chauffeurEnConge);
        $manager->persist($chauffeurEnConge);

        // --- Clients ----------------------------------------------------

        $client = $this->compte(
            JeuDeDonnees::EMAIL_CLIENT,
            'Kouassi',
            'Awa',
            [User::ROLE_CLIENT],
        );
        $this->addReference(JeuDeDonnees::USER_CLIENT, $client);
        $manager->persist($client);

        $clientSansDossier = $this->compte(
            JeuDeDonnees::EMAIL_CLIENT_SANS_DOSSIER,
            'N\'Guessan',
            'Paul',
            [User::ROLE_CLIENT],
        );
        $this->addReference(JeuDeDonnees::USER_CLIENT_SANS_DOSSIER, $clientSansDossier);
        $manager->persist($clientSansDossier);

        // --- Compte désactivé -------------------------------------------
        //
        // Identifiants parfaitement valides, compte fermé : c'est exactement
        // le cas que UserChecker doit intercepter, à la connexion comme à la
        // présentation d'un jeton encore dans sa durée de vie.
        $desactive = $this->compte(
            JeuDeDonnees::EMAIL_COMPTE_DESACTIVE,
            'Ancien',
            'Collaborateur',
            [User::ROLE_SUPERVISEUR],
        );
        $desactive->setActif(false);
        $this->addReference(JeuDeDonnees::USER_DESACTIVE, $desactive);
        $manager->persist($desactive);

        $manager->flush();
    }

    /**
     * @param list<string> $roles
     */
    private function compte(string $email, string $nom, string $prenom, array $roles): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setNom($nom);
        $user->setPrenom($prenom);
        $user->setTelephone('+225 07 00 00 00 00');
        $user->setRoles($roles);
        $user->setPassword($this->hasheur->hashPassword($user, JeuDeDonnees::MOT_DE_PASSE));

        return $user;
    }
}
