import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Le compte de l'argent, en haut et en grand.
///
/// ═════════════════════════════════════════════════════════════════════════
///  LE MÊME BLOC DES DEUX CÔTÉS, ET C'EST VOULU
///
///  Le collecteur au marché et le client qui suit sa commande regardent le
///  même chiffre : ce qui reste du budget confié. Qu'ils le voient sous une
///  forme identique n'est pas une économie de code — c'est ce qui permet à
///  l'un de dire à l'autre « il me reste trois mille cinq cents » sans avoir à
///  expliquer où il le lit.
///
///  Le bloc passe au rouge dès que la projection tombe sous zéro, et non une
///  fois la dépense validée : le collecteur doit le voir **avant** de valider,
///  pas après.
/// ═════════════════════════════════════════════════════════════════════════
class CarteMonnaie extends StatelessWidget {
  const CarteMonnaie({
    super.key,
    required this.finances,
    this.projection,
    this.libelle = 'Monnaie à rendre',
  });

  final FinancesCommande finances;

  /// Monnaie qui resterait si la dépense en cours de saisie était validée.
  /// Nulle côté client : il ne saisit rien.
  final int? projection;

  final String libelle;

  @override
  Widget build(BuildContext context) {
    final depasse = finances.budgetDepasse;
    final projectionNegative = projection != null && projection! < 0;
    final alerte = depasse || projectionNegative;

    // En alerte, le bloc quitte la menthe pour le conteneur d'erreur : un
    // dépassement ne doit pas ressembler à un solde sain plus petit.
    final fond = alerte ? null : Degrades.menthe;
    final couleurFond = alerte ? Couleurs.errorContainer : null;
    final encre = alerte ? Couleurs.onErrorContainer : Couleurs.primarySombre;
    final encreDiscrete =
        alerte ? Couleurs.onErrorContainer : Couleurs.primaryProfond;

    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        gradient: fond,
        color: couleurFond,
        borderRadius: BorderRadius.circular(Rayons.carte),
        boxShadow: Ombres.carteTeintee(
          alerte ? Couleurs.error : Couleurs.primary,
        ),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            depasse ? 'Budget dépassé de' : libelle,
            style: TextStyle(
              fontSize: 11,
              fontWeight: FontWeight.w600,
              color: encreDiscrete,
            ),
          ),
          const SizedBox(height: 2),
          Text(
            Formats.montant(
                depasse ? finances.depassement : finances.monnaieARendre),
            style: TextStyle(
              fontSize: 32,
              fontWeight: FontWeight.w800,
              height: 1.1,
              color: encre,
            ),
          ),

          if (projection != null) ...[
            const SizedBox(height: Espace.xs),
            Text(
              projectionNegative
                  ? 'Après cet achat : dépassement de '
                      '${Formats.montant(projection!.abs())}'
                  : 'Après cet achat : ${Formats.montant(projection)}',
              style: TextStyle(
                fontSize: 13,
                fontWeight: FontWeight.w700,
                color: encreDiscrete,
              ),
            ),
          ],

          Container(
            height: 1,
            margin: const EdgeInsets.symmetric(vertical: 12),
            color: encre.withValues(alpha: 0.15),
          ),

          Row(
            children: [
              Expanded(
                child: _Petit(
                  libelle: 'Budget confié',
                  valeur: finances.budgetConfie,
                  encre: encre,
                ),
              ),
              Expanded(
                child: _Petit(
                  libelle: 'Déjà dépensé',
                  valeur: finances.totalDepenses,
                  encre: encre,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _Petit extends StatelessWidget {
  const _Petit({
    required this.libelle,
    required this.valeur,
    required this.encre,
  });

  final String libelle;
  final int valeur;
  final Color encre;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          libelle,
          style: TextStyle(
            fontSize: 10,
            color: encre.withValues(alpha: 0.7),
          ),
        ),
        Text(
          Formats.montant(valeur),
          style: TextStyle(
            fontSize: 15,
            fontWeight: FontWeight.w700,
            color: encre,
          ),
        ),
      ],
    );
  }
}
