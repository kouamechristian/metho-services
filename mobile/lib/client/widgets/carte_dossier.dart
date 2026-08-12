import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import 'package:metho_services_mobile/client/modeles/dossier.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Un dossier dans une liste.
///
/// Le liseré porte la couleur du pôle sur toute la hauteur : dans une liste
/// qui mélange Marché, Prestations et Location, c'est lui qu'on lit en
/// premier, avant même le titre.
///
/// Hauteur minimale de 70 px et chevron de drill-down, comme le demande la
/// maquette : sur le terrain, une cible plus petite se rate une fois sur trois.
class CarteDossier extends StatelessWidget {
  const CarteDossier({super.key, required this.dossier, this.onTap});

  final Dossier dossier;
  final VoidCallback? onTap;

  static final _montants = NumberFormat.decimalPattern('fr');
  static final _jour = DateFormat('d MMM', 'fr');

  /// Statuts après lesquels plus rien n'arrivera. La carte s'efface alors :
  /// un dossier clos ne doit pas attirer l'œil autant qu'un dossier vivant.
  static const _statutsClos = {
    'livree',
    'annulee',
    'terminee',
    'terminee_agent',
    'refusee',
    'cloturee',
  };

  bool get _estClos => _statutsClos.contains(dossier.statut);

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;
    final couleur = Couleurs.pole(dossier.pole);

    return CarteALisere(
      degrade: Degrades.pole(dossier.pole),
      teinte: couleur,
      attenuee: _estClos,
      surPression: onTap,
      enfant: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: 70 - 28),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Row(
                    children: [
                      Container(
                        height: 16,
                        width: 16,
                        decoration: BoxDecoration(
                          color: couleur,
                          borderRadius: BorderRadius.circular(5),
                        ),
                      ),
                      const SizedBox(width: Espace.sm),
                      Expanded(
                        child: Text(
                          dossier.titre,
                          style: textes.titleLarge?.copyWith(fontSize: 15),
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                      const SizedBox(width: Espace.sm),
                      Pastille(
                        libelle: dossier.statutLibelle,
                        couleur: couleur,
                        eteinte: _estClos,
                      ),
                    ],
                  ),
                  const SizedBox(height: Espace.sm),
                  Row(
                    children: [
                      if (dossier.date != null) ...[
                        Text(_jour.format(dossier.date!),
                            style: textes.labelSmall),
                        const SizedBox(width: Espace.sm),
                      ],
                      if (dossier.sousTitre != null)
                        Expanded(
                          child: Text(
                            dossier.sousTitre!,
                            style: textes.labelSmall,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        )
                      else
                        const Spacer(),
                      if (dossier.montant != null)
                        Text(
                          '${_montants.format(dossier.montant)} F',
                          style: textes.bodyMedium?.copyWith(
                            fontSize: 14,
                            fontWeight: FontWeight.w700,
                            // Le budget confié n'est pas un prix : il est
                            // rendu en neutre pour ne pas se lire comme une
                            // somme due à l'agence.
                            color: dossier.montantEstConsigne
                                ? Couleurs.onSurfaceVariant
                                : couleur,
                          ),
                        ),
                    ],
                  ),
                  if (dossier.montantEstConsigne && dossier.montant != null)
                    Padding(
                      padding: const EdgeInsets.only(top: 2),
                      child: Text(
                        'budget confié — votre argent',
                        style: textes.labelSmall?.copyWith(fontSize: 10),
                      ),
                    ),
                ],
              ),
            ),
            const Chevron(),
          ],
        ),
      ),
    );
  }
}
