<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\ClientTelephone;
use App\Entity\User;
use App\Exception\InscriptionRefuseeException;
use App\Repository\ClientRepository;
use App\Repository\UserRepository;
use App\Security\Google\IdentiteGoogle;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Inscription d'un client, quelle que soit la porte d'entrée : l'API mobile,
 * le formulaire du site public, ou un compte Google.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  CE QUE L'INSCRIPTION CRÉE, ET CE QU'ELLE NE CRÉE PAS
 *
 *  Deux objets naissent ensemble et ne se séparent jamais : un **compte**
 *  (User, ROLE_CLIENT) qui permet de se connecter, et une **fiche client**
 *  (Client) qui porte les dossiers. L'un sans l'autre ne sert à rien — un
 *  compte sans fiche n'ouvre aucun espace, une fiche sans compte ne se
 *  connecte pas.
 *
 *  L'inscription n'accorde **que** ROLE_CLIENT. Un rôle transmis dans la
 *  requête n'est pas lu : il n'existe aucun chemin par lequel un inscrit
 *  puisse se déclarer collaborateur. Les comptes du personnel se créent
 *  exclusivement depuis le back office.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * L'écriture est atomique : compte et fiche sont enregistrés dans la même
 * transaction, faute de quoi un incident laisserait un compte orphelin,
 * capable de se connecter mais sans espace client.
 */
final class InscriptionClient
{
    /** Longueur minimale d'un mot de passe accepté à l'inscription. */
    public const LONGUEUR_MINIMALE_MOT_DE_PASSE = 10;

    public function __construct(
        private readonly UserRepository $comptes,
        private readonly ClientRepository $clients,
        private readonly UserPasswordHasherInterface $hasheur,
        private readonly ValidatorInterface $validateur,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $donnees charge utile de la requête
     *
     * @throws InscriptionRefuseeException si les données sont invalides ou
     *                                     l'adresse déjà prise
     */
    public function inscrire(array $donnees): Client
    {
        $motDePasse = (string) ($donnees['motDePasse'] ?? '');
        $this->verifierLeMotDePasse($motDePasse);

        return $this->creer($donnees, motDePasse: $motDePasse, googleId: null);
    }

    /**
     * Inscription d'un client qui s'est présenté avec un compte Google.
     *
     * ─────────────────────────────────────────────────────────────────────
     *  POURQUOI CE CHEMIN EXISTE, ET CE QU'IL NE CHANGE PAS
     *
     *  Google atteste d'une adresse et d'un état civil ; il n'atteste ni d'un
     *  numéro de téléphone, ni d'un lieu de livraison, que la fiche client
     *  exige tous les deux. Il faut donc les demander — c'est ce que porte
     *  `$complement`, recueilli par un formulaire après le retour de Google.
     *
     *  Tout le reste est commun : même transaction unique, mêmes contraintes,
     *  même rôle unique. Ce qui vient de Google — adresse, nom, prénom — écrase
     *  ce que le formulaire aurait pu transmettre : l'identité est celle que
     *  Google a signée, pas celle que le navigateur affirme.
     * ─────────────────────────────────────────────────────────────────────
     *
     * Le compte créé n'a **pas** de mot de passe : il n'y en a aucun à
     * choisir, donc aucun à stocker. Il ne se connecte que par Google, jusqu'à
     * ce qu'un mot de passe lui soit défini.
     *
     * @param array<string, mixed> $complement téléphone, lieu d'habitation et
     *                                         raison sociale éventuelle
     *
     * @throws InscriptionRefuseeException
     */
    public function inscrireParGoogle(IdentiteGoogle $identite, array $complement = []): Client
    {
        $this->verifierQueLeCompteGoogleEstLibre($identite->sub);

        return $this->creer(
            array_merge($complement, [
                'email' => $identite->email,
                'prenom' => $identite->prenom,
                'nom' => $identite->nom,
            ]),
            motDePasse: null,
            googleId: $identite->sub,
        );
    }

    /**
     * Le tronc commun des deux inscriptions.
     *
     * @param array<string, mixed> $donnees
     *
     * @throws InscriptionRefuseeException
     */
    private function creer(array $donnees, ?string $motDePasse, ?string $googleId): Client
    {
        $email = mb_strtolower(trim((string) ($donnees['email'] ?? '')));
        $telephone = trim((string) ($donnees['telephone'] ?? ''));

        $this->verifierQueLAdresseEstLibre($email);

        $compte = (new User())
            ->setEmail($email)
            ->setNom(trim((string) ($donnees['nom'] ?? '')))
            ->setPrenom(trim((string) ($donnees['prenom'] ?? '')))
            ->setTelephone('' !== $telephone ? $telephone : null)
            ->setGoogleId($googleId)
            // Et rien d'autre : l'inscription n'accorde jamais un autre rôle.
            ->setRoles([User::ROLE_CLIENT])
        ;

        if (null !== $motDePasse) {
            $compte->setPassword($this->hasheur->hashPassword($compte, $motDePasse));
        }

        $client = (new Client())
            ->setNom(trim((string) ($donnees['nomClient'] ?? $compte->getNomComplet())))
            ->setEmail($email)
            ->setLieuHabitation(trim((string) ($donnees['lieuHabitation'] ?? '')))
            ->setUser($compte)
        ;

        if ('' !== $telephone) {
            $client->addTelephone((new ClientTelephone())->setNumero($telephone)->setPrincipal(true));
        }

        $this->verifier($compte);
        $this->verifier($client);

        // Une seule transaction : un compte sans fiche serait un compte qui se
        // connecte sans rien pouvoir faire.
        $this->clients->getEntityManager()->wrapInTransaction(function () use ($compte, $client): void {
            $this->comptes->save($compte, flush: false);
            $this->clients->save($client, flush: false);
            $this->clients->getEntityManager()->flush();
        });

        $this->logger->info('Inscription du client {email} ({voie}).', [
            'email' => $email,
            'voie' => null !== $googleId ? 'Google' : 'mot de passe',
        ]);

        return $client;
    }

    /**
     * @throws InscriptionRefuseeException
     */
    private function verifierLeMotDePasse(string $motDePasse): void
    {
        if (mb_strlen($motDePasse) < self::LONGUEUR_MINIMALE_MOT_DE_PASSE) {
            throw new InscriptionRefuseeException(
                sprintf('Le mot de passe doit comporter au moins %d caractères.', self::LONGUEUR_MINIMALE_MOT_DE_PASSE),
                ['motDePasse'],
            );
        }
    }

    /**
     * L'unicité est vérifiée ici **et** garantie par un index unique en base :
     * entre les deux, deux inscriptions simultanées pourraient passer le
     * contrôle applicatif. C'est l'index qui a le dernier mot.
     *
     * @throws InscriptionRefuseeException
     */
    private function verifierQueLAdresseEstLibre(string $email): void
    {
        if (null !== $this->comptes->findOneBy(['email' => $email])) {
            throw new InscriptionRefuseeException(
                'Un compte existe déjà pour cette adresse e-mail.',
                ['email'],
            );
        }
    }

    /**
     * Un compte Google n'ouvre qu'un seul compte applicatif.
     *
     * Comme pour l'adresse e-mail, le contrôle est fait ici **et** garanti par
     * un index unique en base — c'est l'index qui a le dernier mot si deux
     * connexions arrivent en même temps.
     *
     * @throws InscriptionRefuseeException
     */
    private function verifierQueLeCompteGoogleEstLibre(string $googleId): void
    {
        if (null !== $this->comptes->findOneBy(['googleId' => $googleId])) {
            throw new InscriptionRefuseeException(
                'Ce compte Google est déjà relié à un compte Metho Services.',
                ['googleId'],
            );
        }
    }

    /**
     * @throws InscriptionRefuseeException
     */
    private function verifier(object $entite): void
    {
        $violations = $this->validateur->validate($entite);

        if (0 === count($violations)) {
            return;
        }

        $details = [];

        foreach ($violations as $violation) {
            $details[] = [
                'champ' => $violation->getPropertyPath(),
                'message' => $violation->getMessage(),
            ];
        }

        throw new InscriptionRefuseeException('Les données transmises ont été refusées.', $details);
    }
}
