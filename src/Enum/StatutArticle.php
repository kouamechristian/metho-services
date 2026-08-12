<?php

namespace App\Enum;

/**
 * Où en est un article de la liste de courses.
 *
 * ─────────────────────────────────────────────────────────────────────────
 *  TROIS ÉTATS, ET LE TROISIÈME EST LE PLUS UTILE
 *
 *  « À acheter » et « acheté » vont de soi. « Introuvable » est celui qui
 *  fait la différence sur le terrain : un article manquant au marché n'est
 *  pas un oubli du collecteur, et le client doit le savoir sans avoir à
 *  déduire une absence d'un tableau.
 *
 *  Ce n'est pas une machine à états : un article va et vient entre ces
 *  états au gré de la course, sans transition à garder. Les statuts qui
 *  engagent — ceux de la commande — sont, eux, confiés au composant
 *  Workflow (voir StatutCommandeMarche).
 * ─────────────────────────────────────────────────────────────────────────
 */
enum StatutArticle: string
{
    case A_ACHETER = 'a_acheter';
    case ACHETE = 'achete';
    case INTROUVABLE = 'introuvable';

    public function libelle(): string
    {
        return match ($this) {
            self::A_ACHETER => 'À acheter',
            self::ACHETE => 'Acheté',
            self::INTROUVABLE => 'Introuvable',
        };
    }

    /**
     * Icône Material Symbols, commune aux deux écrans qui affichent le
     * tableau — la fiche du back office et le suivi client.
     *
     * Pas de méthode `couleur()` ici, à la différence des statuts de dossier :
     * dans ce projet, `couleur()` désigne le **ton du badge** du back office
     * (`creation`, `modification`, `suppression`), que `badge_statut()` sait
     * traduire — et tests/Enum/CouleursDeStatutTest.php le vérifie sur toutes
     * les énumérations. Un article ne s'affiche pas en badge mais en ligne de
     * tableau ; ses trois teintes sont écrites en clair dans le gabarit
     * partagé, où Tailwind sait les lire.
     */
    public function icone(): string
    {
        return match ($this) {
            self::A_ACHETER => 'radio_button_unchecked',
            self::ACHETE => 'check_circle',
            self::INTROUVABLE => 'remove_shopping_cart',
        };
    }
}
