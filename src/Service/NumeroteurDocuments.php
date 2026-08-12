<?php

namespace App\Service;

use App\Entity\CompteurDocument;
use App\Enum\TypeDocument;
use App\Repository\CompteurDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Attribue les numéros de devis et de factures.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  POURQUOI UN COMPTEUR, ET PAS AUTRE CHOSE
 *
 *  La numérotation des factures doit être **continue, sans trou et sans
 *  doublon** : c'est une exigence comptable, opposable en contrôle. Trois
 *  solutions plus simples ont été écartées :
 *
 *   • l'identifiant auto-incrémenté de la table — il laisse des trous à
 *     chaque transaction annulée, et MySQL ne rend jamais un numéro perdu ;
 *   • un `MAX(numero) + 1` calculé à l'émission — deux factures émises dans
 *     la même seconde liraient le même maximum et porteraient le même numéro ;
 *   • un horodatage ou un aléa — ni continu, ni vérifiable.
 *
 *  Reste le compteur dédié, incrémenté sous **verrou pessimiste** : la seconde
 *  transaction attend que la première ait fini. C'est la seule construction
 *  qui tienne sous concurrence.
 * ─────────────────────────────────────────────────────────────────────────
 *
 * Le format retenu — `FA-2026-00042` — porte la série, l'année et le rang.
 * Il se lit à l'œil nu, se trie naturellement, et la remise à zéro annuelle
 * évite d'atteindre des rangs à six chiffres.
 */
final class NumeroteurDocuments
{
    /** Nombre de chiffres du rang. 99 999 documents par an et par série. */
    private const LONGUEUR_RANG = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompteurDocumentRepository $compteurs,
    ) {
    }

    /**
     * Réserve et rend le prochain numéro de la série.
     *
     * L'opération est atomique : la transaction verrouille le compteur, lit,
     * incrémente et libère. Un numéro attribué l'est définitivement — s'il
     * n'est finalement pas utilisé, il manquera à la série, ce qui est
     * préférable à un doublon.
     */
    public function prochainNumero(TypeDocument $type, ?\DateTimeImmutable $date = null): string
    {
        $annee = (int) ($date ?? new \DateTimeImmutable())->format('Y');

        $rang = $this->em->wrapInTransaction(function () use ($type, $annee): int {
            $compteur = $this->compteurs->trouverVerrouille($type, $annee);

            if (null === $compteur) {
                // Première émission de l'année : le compteur naît ici. Deux
                // transactions simultanées ne peuvent pas en créer deux —
                // l'index unique (type, année) fait échouer la seconde, qui
                // relira alors la ligne de la première.
                $compteur = new CompteurDocument($type, $annee);
                $this->em->persist($compteur);
            }

            $rang = $compteur->suivant();
            $this->em->flush();

            return $rang;
        });

        return $this->formater($type, $annee, $rang);
    }

    /**
     * Compose un numéro sans rien réserver. Sert aux tests et à l'affichage
     * d'un exemple de format.
     */
    public function formater(TypeDocument $type, int $annee, int $rang): string
    {
        return sprintf(
            '%s-%d-%s',
            $type->prefixe(),
            $annee,
            str_pad((string) $rang, self::LONGUEUR_RANG, '0', \STR_PAD_LEFT),
        );
    }

    /**
     * Dernier rang attribué dans une série, sans rien réserver — pour le
     * suivi du registre.
     */
    public function dernierRang(TypeDocument $type, ?int $annee = null): int
    {
        $compteur = $this->compteurs->findOneBy([
            'type' => $type,
            'annee' => $annee ?? (int) (new \DateTimeImmutable())->format('Y'),
        ]);

        return $compteur?->getDernierNumero() ?? 0;
    }
}
