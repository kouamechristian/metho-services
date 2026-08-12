<?php

namespace App\Passerelle;

use App\Exception\SignatureWebhookInvalideException;

/**
 * Vérification des signatures de webhooks, mutualisée entre les trois
 * opérateurs.
 *
 * Tous signent selon le même principe — un HMAC-SHA256 de la charge utile avec
 * un secret partagé — mais chacun l'emballe à sa façon : nom d'en-tête,
 * présence ou non d'un horodatage, encodage hexadécimal ou base64. Les
 * différences sont des paramètres ; la mécanique, elle, n'existe qu'ici.
 *
 * Trois précautions gouvernent la vérification, et aucune n'est facultative :
 *
 *  • **comparaison à temps constant** (`hash_equals`). Une comparaison
 *    ordinaire s'arrête au premier caractère différent : sa durée renseigne
 *    l'attaquant, qui peut reconstituer la signature octet par octet.
 *  • **signature calculée sur le corps brut**, jamais sur des données
 *    re-sérialisées : un `json_decode`/`json_encode` réordonne les clés et
 *    change les espaces, donc le condensat.
 *  • **fenêtre de tolérance** sur l'horodatage. Sans elle, une notification
 *    valide interceptée pourrait être rejouée indéfiniment.
 */
final class SignatureWebhook
{
    /**
     * Écart maximal admis entre l'horodatage signé et l'heure du serveur.
     *
     * Cinq minutes : assez large pour absorber une dérive d'horloge et une
     * retransmission de l'opérateur, assez étroite pour qu'une capture ne
     * serve pas longtemps.
     */
    public const TOLERANCE_SECONDES = 300;

    /**
     * Signature simple : le condensat du corps brut, seul, dans un en-tête.
     *
     * @param string $signatureRecue valeur de l'en-tête, éventuellement
     *                               préfixée (« sha256=… »)
     *
     * @throws SignatureWebhookInvalideException
     */
    public function verifier(string $corps, string $signatureRecue, string $secret): void
    {
        $attendue = hash_hmac('sha256', $corps, $secret);

        $this->comparer($attendue, $this->normaliser($signatureRecue));
    }

    /**
     * Signature horodatée : le condensat porte sur « horodatage + corps », et
     * l'horodatage voyage avec la signature.
     *
     * C'est le schéma de Wave, calqué sur celui de Stripe :
     *
     *     Wave-Signature: t=1735689600, v1=9f86d081...
     *
     * @param string $separateur chaîne insérée entre l'horodatage et le corps
     *
     * @throws SignatureWebhookInvalideException
     */
    public function verifierHorodatee(
        string $corps,
        string $enTete,
        string $secret,
        string $separateur = '',
        int $tolerance = self::TOLERANCE_SECONDES,
    ): void {
        $elements = $this->decouper($enTete);

        $horodatage = $elements['t'] ?? null;
        $signature = $elements['v1'] ?? null;

        if (null === $horodatage || null === $signature) {
            throw new SignatureWebhookInvalideException(
                'En-tête de signature mal formé : les éléments « t » et « v1 » sont attendus.'
            );
        }

        $this->verifierFraicheur((int) $horodatage, $tolerance);

        $attendue = hash_hmac('sha256', $horodatage.$separateur.$corps, $secret);

        $this->comparer($attendue, $this->normaliser($signature));
    }

    /**
     * L'horodatage signé est-il dans la fenêtre acceptée ?
     *
     * Le futur est refusé au même titre que le passé : une notification datée
     * de demain trahit soit une horloge déréglée, soit une fabrication.
     *
     * @throws SignatureWebhookInvalideException
     */
    public function verifierFraicheur(int $horodatage, int $tolerance = self::TOLERANCE_SECONDES): void
    {
        if ($horodatage <= 0) {
            throw new SignatureWebhookInvalideException('Horodatage de signature absent ou illisible.');
        }

        $ecart = abs(time() - $horodatage);

        if ($ecart > $tolerance) {
            throw new SignatureWebhookInvalideException(sprintf(
                'Notification hors de la fenêtre de tolérance : %d s d\'écart, %d s admises.',
                $ecart,
                $tolerance,
            ));
        }
    }

    /**
     * Découpe un en-tête « t=…, v1=… » en tableau associatif.
     *
     * @return array<string, string>
     */
    private function decouper(string $enTete): array
    {
        $elements = [];

        foreach (explode(',', $enTete) as $partie) {
            $couple = explode('=', trim($partie), 2);

            if (2 === count($couple) && '' !== $couple[0]) {
                $elements[trim($couple[0])] = trim($couple[1]);
            }
        }

        return $elements;
    }

    /**
     * Retire le préfixe d'algorithme que certains opérateurs ajoutent, et
     * ramène la valeur en minuscules — un condensat hexadécimal n'a pas de
     * casse.
     */
    private function normaliser(string $signature): string
    {
        $signature = trim($signature);

        if (false !== $position = strpos($signature, '=')) {
            $signature = substr($signature, $position + 1);
        }

        return strtolower($signature);
    }

    /**
     * @throws SignatureWebhookInvalideException
     */
    private function comparer(string $attendue, string $recue): void
    {
        if ('' === $recue) {
            throw new SignatureWebhookInvalideException('Signature absente de la notification.');
        }

        // hash_equals : comparaison à temps constant, indispensable ici.
        if (!hash_equals($attendue, $recue)) {
            throw new SignatureWebhookInvalideException('Signature de la notification invalide.');
        }
    }
}
