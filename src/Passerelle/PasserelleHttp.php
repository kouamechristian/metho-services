<?php

namespace App\Passerelle;

use App\Exception\TransactionPasserelleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Mécanique commune aux passerelles qui dialoguent avec une API HTTP.
 *
 * Chaque opérateur en dérive une classe qui n'a plus à porter que ce qui lui
 * est propre : ses points d'entrée, la forme de ses charges utiles et son
 * vocabulaire de statuts.
 *
 * Deux partis pris sont pris ici une fois pour toutes :
 *
 *  • **aucune exception HTTP ne remonte telle quelle.** Tout est traduit en
 *    TransactionPasserelleException, avec un message exploitable. L'appelant
 *    n'a pas à connaître les exceptions du client HTTP.
 *  • **rien de secret n'est journalisé.** Les clés d'API et les signatures
 *    n'apparaissent jamais dans les traces ; seuls les identifiants de
 *    transaction y figurent.
 */
abstract class PasserelleHttp
{
    /** Délai au-delà duquel l'opérateur est considéré injoignable. */
    protected const DELAI_SECONDES = 15;

    public function __construct(
        protected readonly HttpClientInterface $http,
        protected readonly ConfigurationPasserelle $configuration,
        protected readonly SignatureWebhook $signatures,
        protected readonly LoggerInterface $logger,
    ) {
    }

    public function estConfiguree(): bool
    {
        return $this->configuration->permetLInitiation();
    }

    public function exigeUneConfirmationParStatut(): bool
    {
        return false;
    }

    /**
     * Nom de l'opérateur, pour les messages et les traces.
     */
    abstract protected function nom(): string;

    /**
     * Appelle l'opérateur et rend sa réponse décodée.
     *
     * @param array<string, mixed> $options options du client HTTP
     *
     * @return array<string, mixed>
     *
     * @throws TransactionPasserelleException
     */
    protected function appeler(string $methode, string $url, array $options = []): array
    {
        $options['timeout'] ??= self::DELAI_SECONDES;

        try {
            $reponse = $this->http->request($methode, $url, $options);
            $code = $reponse->getStatusCode();
            $contenu = $reponse->getContent(false);
        } catch (HttpExceptionInterface $erreur) {
            $this->logger->error('Passerelle {operateur} injoignable : {message}', [
                'operateur' => $this->nom(),
                'message' => $erreur->getMessage(),
            ]);

            throw new TransactionPasserelleException(sprintf(
                '%s est injoignable pour le moment. Le règlement n\'a pas été initié.',
                $this->nom(),
            ), previous: $erreur);
        }

        if ($code >= 400) {
            $this->logger->error('Passerelle {operateur} : réponse {code}', [
                'operateur' => $this->nom(),
                'code' => $code,
                // Tronqué : la réponse d'erreur peut être volumineuse, et rien
                // n'oblige un opérateur à la garder exempte de données.
                'extrait' => mb_substr($contenu, 0, 500),
            ]);

            throw new TransactionPasserelleException(sprintf(
                '%s a refusé la demande (code %d).',
                $this->nom(),
                $code,
            ));
        }

        return $this->decoder($contenu);
    }

    /**
     * Décode une charge utile JSON.
     *
     * @return array<string, mixed>
     *
     * @throws TransactionPasserelleException
     */
    protected function decoder(string $json): array
    {
        if ('' === trim($json)) {
            return [];
        }

        try {
            $donnees = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $erreur) {
            throw new TransactionPasserelleException(sprintf(
                'Réponse illisible de %s : %s',
                $this->nom(),
                $erreur->getMessage(),
            ), previous: $erreur);
        }

        return is_array($donnees) ? $donnees : [];
    }

    /**
     * Charge utile d'une notification entrante.
     *
     * @return array<string, mixed>
     *
     * @throws TransactionPasserelleException
     */
    protected function charge(Request $requete): array
    {
        return $this->decoder($requete->getContent());
    }

    /**
     * Lecture d'une valeur imbriquée, sans supposer la forme exacte de la
     * charge utile : les opérateurs déplacent volontiers leurs champs d'une
     * version d'API à l'autre.
     *
     * @param array<string, mixed> $donnees
     * @param list<string>         $chemins chemins « a.b.c » essayés dans l'ordre
     */
    protected function lire(array $donnees, array $chemins): ?string
    {
        foreach ($chemins as $chemin) {
            $valeur = $donnees;

            foreach (explode('.', $chemin) as $cle) {
                if (!is_array($valeur) || !array_key_exists($cle, $valeur)) {
                    $valeur = null;

                    break;
                }

                $valeur = $valeur[$cle];
            }

            if (is_scalar($valeur) && '' !== (string) $valeur) {
                return (string) $valeur;
            }
        }

        return null;
    }

    /**
     * Montant lu dans une charge utile. Les opérateurs annoncent le franc CFA
     * tantôt en entier, tantôt en chaîne, parfois avec des décimales nulles :
     * tout est ramené à l'entier de l'application.
     *
     * @param array<string, mixed> $donnees
     * @param list<string>         $chemins
     */
    protected function lireMontant(array $donnees, array $chemins): ?int
    {
        $brut = $this->lire($donnees, $chemins);

        return null !== $brut && is_numeric($brut) ? (int) round((float) $brut) : null;
    }
}
