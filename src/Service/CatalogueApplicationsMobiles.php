<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Les applications Android distribuées par le site, et leur état de publication.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 *  DEUX SOURCES, ET C'EST VOULU
 *
 *  Le **catalogue** — quelles applications existent, comment elles s'appellent,
 *  à qui elles s'adressent — est ici, en PHP. Il ne dépend pas d'un fichier
 *  déposé : une installation qui n'a encore rien publié affiche quand même les
 *  deux applications, marquées « pas encore publiée ».
 *
 *  Les **métadonnées de compilation** — version, empreinte, date, adresse d'API
 *  embarquée — viennent de `applications.json`, écrit par
 *  `mobile/construire_apk.ps1`. Elles ne peuvent pas être devinées : seul le
 *  poste qui a compilé les connaît.
 *
 *  La présence du binaire, elle, n'est lue ni d'un côté ni de l'autre mais
 *  vérifiée sur le disque. Un manifeste décrivant un fichier effacé afficherait
 *  sinon un lien de téléchargement qui rendrait 404.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * Voir docs/deploiement.md § Applications mobiles.
 */
final class CatalogueApplicationsMobiles
{
    /**
     * Le catalogue. L'ordre est celui d'affichage : le grand public d'abord.
     *
     * @var array<string, array{libelle: string, description: string}>
     */
    private const APPLICATIONS = [
        'client' => [
            'libelle' => 'Metho Services',
            'description' => 'Pour les clients : commander au marché, demander une prestation, '
                .'réserver un véhicule et suivre ses dossiers.',
        ],
        'collecteur' => [
            'libelle' => 'Metho Collecteur',
            'description' => 'Pour les agents : consulter ses missions affectées, saisir les '
                .'dépenses et photographier les reçus.',
        ],
    ];

    public function __construct(
        #[Autowire('%app.telechargements_dir%')]
        private readonly string $repertoire,
    ) {
    }

    /**
     * Les deux applications, publiées ou non.
     *
     * @return list<ApplicationMobile>
     */
    public function toutes(): array
    {
        $manifeste = $this->manifeste();

        return array_values(array_map(
            fn (string $code) => $this->application($code, $manifeste[$code] ?? []),
            array_keys(self::APPLICATIONS),
        ));
    }

    /** Une application nommée, ou null si le code est inconnu. */
    public function parCode(string $code): ?ApplicationMobile
    {
        if (!isset(self::APPLICATIONS[$code])) {
            return null;
        }

        return $this->application($code, $this->manifeste()[$code] ?? []);
    }

    /** Y a-t-il au moins un binaire à télécharger ? */
    public function auMoinsUnePubliee(): bool
    {
        foreach ($this->toutes() as $application) {
            if ($application->disponible) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $entree ligne du manifeste, éventuellement vide
     */
    private function application(string $code, array $entree): ApplicationMobile
    {
        $fiche = self::APPLICATIONS[$code];

        // Le nom du fichier vient du manifeste quand il existe, mais la
        // convention du script de compilation reste le repli : sans elle, un
        // APK déposé à la main sans son manifeste passerait pour absent.
        $fichier = \is_string($entree['fichier'] ?? null) ? basename($entree['fichier']) : "metho-$code.apk";
        $chemin = $this->repertoire.\DIRECTORY_SEPARATOR.$fichier;
        $disponible = is_file($chemin);

        return new ApplicationMobile(
            code: $code,
            libelle: $fiche['libelle'],
            description: $fiche['description'],
            fichier: $fichier,
            cheminPublic: '/apk/'.$fichier,
            disponible: $disponible,
            version: $this->chaine($entree, 'version'),
            // La taille se lit sur le disque : c'est le fichier réellement
            // servi qui fait foi, pas ce qu'en disait le manifeste.
            octets: $disponible ? (filesize($chemin) ?: null) : null,
            empreinte: $this->chaine($entree, 'empreinte'),
            publieLe: $this->date($entree),
            urlApi: $this->chaine($entree, 'urlApi'),
        );
    }

    /**
     * Manifeste de compilation, indexé par code d'application.
     *
     * Un manifeste absent, illisible ou mal formé rend un tableau vide plutôt
     * qu'une exception : les applications s'affichent alors sans leurs
     * métadonnées, et le téléchargement — la seule chose qui compte pour le
     * visiteur — continue de fonctionner.
     *
     * @return array<string, array<string, mixed>>
     */
    private function manifeste(): array
    {
        $chemin = $this->repertoire.\DIRECTORY_SEPARATOR.'applications.json';

        if (!is_file($chemin) || false === $contenu = @file_get_contents($chemin)) {
            return [];
        }

        try {
            $decode = json_decode($contenu, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!\is_array($decode) || !\is_array($decode['applications'] ?? null)) {
            return [];
        }

        $entrees = [];

        foreach ($decode['applications'] as $entree) {
            if (\is_array($entree) && \is_string($entree['application'] ?? null)) {
                $entrees[$entree['application']] = $entree;
            }
        }

        return $entrees;
    }

    /** @param array<string, mixed> $entree */
    private function chaine(array $entree, string $cle): ?string
    {
        $valeur = $entree[$cle] ?? null;

        return \is_string($valeur) && '' !== $valeur ? $valeur : null;
    }

    /** @param array<string, mixed> $entree */
    private function date(array $entree): ?\DateTimeImmutable
    {
        $valeur = $this->chaine($entree, 'compileLe');

        if (null === $valeur) {
            return null;
        }

        try {
            return new \DateTimeImmutable($valeur);
        } catch (\Exception) {
            return null;
        }
    }
}
