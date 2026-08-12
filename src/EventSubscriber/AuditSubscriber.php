<?php

namespace App\EventSubscriber;

use App\Attribute\Auditable;
use App\Entity\AuditLog;
use App\Entity\User;
use App\Enum\AuditAction;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Journalise automatiquement les opérations sur les entités marquées
 * #[Auditable] : créations, modifications et suppressions.
 *
 * Fonctionnement en deux temps :
 *
 *  1. onFlush   — l'UnitOfWork connaît les objets programmés et, pour les
 *                 modifications, leur changeset (ancienne et nouvelle valeur).
 *                 Les entrées sont préparées en mémoire. Les objets créés
 *                 n'ont pas encore d'identifiant à ce stade.
 *  2. postFlush — les identifiants sont attribués : les entrées sont
 *                 complétées puis insérées directement en base (voir ecrire()).
 *
 * L'insertion a lieu après le commit de l'opération métier : si l'écriture
 * métier réussit mais que la journalisation échoue, la donnée est enregistrée
 * sans sa trace. Le compromis inverse (tout écrire dans la même transaction)
 * empêcherait de journaliser l'identifiant des objets créés.
 *
 * Note : la classe utilise #[AsDoctrineListener] et non l'interface
 * EventSubscriber de Doctrine, cette dernière étant dépréciée dans
 * DoctrineBundle 2.19. Le mécanisme et le rôle sont identiques.
 *
 * Ne sont pas couvertes les modifications de collections (ajout/retrait dans
 * un ManyToMany ou un OneToMany) : seules les valeurs scalaires et les
 * associations simples sont journalisées.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class AuditSubscriber
{
    private const VALEUR_MASQUEE = '••••••••';

    /**
     * Entrées préparées pendant onFlush, écrites pendant postFlush.
     *
     * @var list<array{
     *     action: AuditAction,
     *     entite: object,
     *     classe: string,
     *     libelle: string,
     *     identifiant: ?string,
     *     description: ?string,
     *     avant: ?array<string, mixed>,
     *     apres: ?array<string, mixed>
     * }>
     */
    private array $enAttente = [];

    /**
     * Cache des attributs #[Auditable] par classe. `false` = entité non auditée.
     *
     * @var array<string, Auditable|false>
     */
    private array $configurations = [];

    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entite) {
            if (null !== $conf = $this->configuration($em, $entite)) {
                $this->preparer($em, $entite, $conf, AuditAction::CREATION, null, $this->etatComplet($em, $entite, $conf));
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entite) {
            if (null === $conf = $this->configuration($em, $entite)) {
                continue;
            }

            [$avant, $apres] = $this->differences($uow->getEntityChangeSet($entite), $conf);

            // Rien de journalisable n'a changé (que des champs ignorés).
            if ([] === $apres) {
                continue;
            }

            $this->preparer($em, $entite, $conf, AuditAction::MODIFICATION, $avant, $apres);
        }

        foreach ($uow->getScheduledEntityDeletions() as $entite) {
            if (null !== $conf = $this->configuration($em, $entite)) {
                $this->preparer($em, $entite, $conf, AuditAction::SUPPRESSION, $this->etatComplet($em, $entite, $conf), null);
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ([] === $this->enAttente) {
            return;
        }

        $enAttente = $this->enAttente;
        $this->enAttente = [];

        $em = $args->getObjectManager();
        $auteur = $this->auteur($em);
        $email = $auteur?->getUserIdentifier() ?? $this->emailDuJeton();
        $ip = $this->requestStack->getCurrentRequest()?->getClientIp();

        foreach ($enAttente as $entree) {
            $this->ecrire($em, new AuditLog(
                action: $entree['action'],
                entiteClasse: $entree['classe'],
                entiteLibelle: $entree['libelle'],
                // L'identifiant d'une création n'est connu qu'ici.
                entiteId: $entree['identifiant'] ?? $this->identifiant($em, $entree['entite']),
                // Idem pour la description : un __toString() qui reprend
                // l'identifiant afficherait « n°? » s'il était capturé plus tôt.
                entiteDescription: AuditAction::CREATION === $entree['action']
                    ? $this->description($entree['entite'])
                    : $entree['description'],
                donneesAvant: $entree['avant'],
                donneesApres: $entree['apres'],
                utilisateur: $auteur,
                utilisateurEmail: $email,
                adresseIp: $ip,
            ));
        }
    }

    /**
     * Écrit l'entrée par un INSERT direct plutôt que par persist() + flush().
     *
     * Un second flush() sur l'EntityManager partagé parcourt l'intégralité de
     * l'UnitOfWork : n'importe quel objet resté en mémoire dans un état
     * incohérent — typiquement une entité encore rattachée à un User qui vient
     * d'être supprimé — ferait alors échouer la journalisation, et avec elle
     * l'opération métier appelante. L'écriture directe rend le journal
     * totalement indépendant du contenu de l'UnitOfWork.
     *
     * Effet de bord voulu : AuditLog n'étant jamais persistée via l'ORM, elle
     * ne peut pas déclencher sa propre journalisation.
     */
    private function ecrire(EntityManagerInterface $em, AuditLog $entree): void
    {
        $em->getConnection()->insert('audit_log', [
            'utilisateur_id' => $entree->getUtilisateur()?->getId(),
            'utilisateur_email' => $entree->getUtilisateurEmail(),
            'action' => $entree->getAction()->value,
            'entite_classe' => $entree->getEntiteClasse(),
            'entite_libelle' => $entree->getEntiteLibelle(),
            'entite_id' => $entree->getEntiteId(),
            'entite_description' => $entree->getEntiteDescription(),
            'donnees_avant' => $entree->getDonneesAvant(),
            'donnees_apres' => $entree->getDonneesApres(),
            'adresse_ip' => $entree->getAdresseIp(),
            'horodatage' => $entree->getHorodatage(),
        ], [
            'donnees_avant' => Types::JSON,
            'donnees_apres' => Types::JSON,
            'horodatage' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    /**
     * @param array<string, mixed>|null $avant
     * @param array<string, mixed>|null $apres
     */
    private function preparer(
        EntityManagerInterface $em,
        object $entite,
        Auditable $conf,
        AuditAction $action,
        ?array $avant,
        ?array $apres,
    ): void {
        $meta = $em->getClassMetadata($entite::class);

        $this->enAttente[] = [
            'action' => $action,
            'entite' => $entite,
            'classe' => $meta->getName(),
            'libelle' => '' !== $conf->libelle ? $conf->libelle : $this->nomCourt($meta->getName()),
            // Connu dès maintenant sauf pour une création.
            'identifiant' => $this->identifiant($em, $entite),
            'description' => $this->description($entite),
            'avant' => $avant,
            'apres' => $apres,
        ];
    }

    /**
     * Sépare un changeset Doctrine en deux tableaux avant / après, en
     * appliquant les exclusions et les masquages déclarés sur l'entité.
     *
     * @param array<string, array{0: mixed, 1: mixed}> $changeSet
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function differences(array $changeSet, Auditable $conf): array
    {
        $avant = [];
        $apres = [];

        foreach ($changeSet as $champ => [$ancienne, $nouvelle]) {
            if (in_array($champ, $conf->champsIgnores, true)) {
                continue;
            }

            if (in_array($champ, $conf->champsMasques, true)) {
                // La modification est tracée, jamais la valeur.
                $avant[$champ] = self::VALEUR_MASQUEE;
                $apres[$champ] = self::VALEUR_MASQUEE;
                continue;
            }

            $avant[$champ] = $this->normaliser($ancienne);
            $apres[$champ] = $this->normaliser($nouvelle);
        }

        return [$avant, $apres];
    }

    /**
     * État complet de l'entité, pour une création ou une suppression.
     *
     * @return array<string, mixed>
     */
    private function etatComplet(EntityManagerInterface $em, object $entite, Auditable $conf): array
    {
        $meta = $em->getClassMetadata($entite::class);
        $donnees = [];

        // L'identifiant dispose de sa propre colonne (entite_id) : l'inclure
        // ici le dupliquerait, et il vaut encore null lors d'une création.
        $identifiants = $meta->getIdentifierFieldNames();

        foreach ($meta->getFieldNames() as $champ) {
            if (in_array($champ, $identifiants, true) || in_array($champ, $conf->champsIgnores, true)) {
                continue;
            }

            $valeur = $meta->getFieldValue($entite, $champ);

            $donnees[$champ] = in_array($champ, $conf->champsMasques, true) && null !== $valeur
                ? self::VALEUR_MASQUEE
                : $this->normaliser($valeur);
        }

        foreach ($meta->getAssociationNames() as $champ) {
            // Les collections ne sont pas journalisées (voir en-tête de classe).
            if (!$meta->isSingleValuedAssociation($champ) || in_array($champ, $conf->champsIgnores, true)) {
                continue;
            }

            $donnees[$champ] = $this->normaliser($meta->getFieldValue($entite, $champ));
        }

        return $donnees;
    }

    /**
     * Rend une valeur représentable en JSON, sans déclencher de chargement
     * paresseux inutile sur les associations.
     */
    private function normaliser(mixed $valeur): mixed
    {
        return match (true) {
            null === $valeur, is_scalar($valeur) => $valeur,
            $valeur instanceof \DateTimeInterface => $valeur->format(\DateTimeInterface::ATOM),
            $valeur instanceof \BackedEnum => $valeur->value,
            $valeur instanceof \UnitEnum => $valeur->name,
            is_array($valeur) => array_map($this->normaliser(...), $valeur),
            is_object($valeur) => $this->decrireObjet($valeur),
            default => get_debug_type($valeur),
        };
    }

    private function decrireObjet(object $objet): string
    {
        $court = $this->nomCourt($objet::class);

        // getId() en premier : sur un proxy Doctrine, l'identifiant est déjà
        // connu et sa lecture ne provoque pas de requête supplémentaire.
        if (method_exists($objet, 'getId') && null !== $id = $objet->getId()) {
            return sprintf('%s#%s', $court, $id);
        }

        if (method_exists($objet, '__toString')) {
            return (string) $objet;
        }

        return $court;
    }

    private function description(object $entite): ?string
    {
        if (!method_exists($entite, '__toString')) {
            return null;
        }

        $description = trim((string) $entite);

        return '' !== $description ? mb_substr($description, 0, 255) : null;
    }

    private function identifiant(EntityManagerInterface $em, object $entite): ?string
    {
        $valeurs = $em->getClassMetadata($entite::class)->getIdentifierValues($entite);

        if ([] === $valeurs) {
            return null;
        }

        // Clé composite : on concatène pour rester lisible.
        return implode('-', array_map(strval(...), $valeurs));
    }

    /**
     * Attribut #[Auditable] de l'entité, ou null si elle n'est pas sensible.
     * Le résultat est mémorisé : l'introspection n'a lieu qu'une fois par classe.
     */
    private function configuration(EntityManagerInterface $em, object $entite): ?Auditable
    {
        // Passe par les métadonnées afin de résoudre les proxies Doctrine.
        $classe = $em->getClassMetadata($entite::class)->getName();

        if (!array_key_exists($classe, $this->configurations)) {
            $attributs = (new \ReflectionClass($classe))->getAttributes(Auditable::class);
            $this->configurations[$classe] = [] !== $attributs
                ? $attributs[0]->newInstance()
                : false;
        }

        return $this->configurations[$classe] ?: null;
    }

    /**
     * Auteur de l'action, rattaché à l'EntityManager courant. Null hors
     * contexte authentifié (commande console, tâche planifiée).
     */
    private function auteur(EntityManagerInterface $em): ?User
    {
        $utilisateur = $this->tokenStorage->getToken()?->getUser();

        if (!$utilisateur instanceof User || null === $id = $utilisateur->getId()) {
            return null;
        }

        // getReference évite de dépendre de l'état (managé ou non) de
        // l'instance portée par le jeton de sécurité.
        return $em->getReference(User::class, $id);
    }

    private function emailDuJeton(): ?string
    {
        return $this->tokenStorage->getToken()?->getUserIdentifier();
    }

    private function nomCourt(string $classe): string
    {
        $position = strrpos($classe, '\\');

        return false === $position ? $classe : substr($classe, $position + 1);
    }
}
