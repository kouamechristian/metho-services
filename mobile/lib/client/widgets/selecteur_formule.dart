import 'package:flutter/material.dart';

import 'package:metho_services_mobile/client/modeles/formule.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Choix de la formule tarifaire.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI CE CHAMP EXISTE ALORS QU'ON NE L'A PAS DEMANDÉ
///
///  L'API exige un `formuleId` sur toute demande : c'est lui qui détermine le
///  prix, et le serveur le fige. On ne peut donc pas le passer sous silence.
///
///  Mais on peut éviter de le faire peser sur l'utilisateur : **quand le pôle
///  n'a qu'une formule active, elle est retenue d'office** et ce widget ne
///  s'affiche pas du tout. C'est le cas courant, et l'écran s'en trouve
///  allégé d'un champ que personne n'aurait choisi autrement.
/// ─────────────────────────────────────────────────────────────────────────
class SelecteurFormule extends StatelessWidget {
  const SelecteurFormule({
    super.key,
    required this.formules,
    required this.choisie,
    required this.onChange,
    required this.couleur,
    this.jours = 1,
  });

  final List<Formule> formules;
  final Formule? choisie;
  final ValueChanged<Formule> onChange;
  final Color couleur;

  /// Durée retenue, pour annoncer un ordre de grandeur sur les tarifs
  /// journaliers.
  final int jours;

  @override
  Widget build(BuildContext context) {
    // Une seule formule : rien à choisir, rien à afficher.
    if (formules.length <= 1) return const SizedBox.shrink();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text('Formule', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: Espace.sm),
        for (final formule in formules)
          Padding(
            padding: const EdgeInsets.only(bottom: Espace.sm),
            child: _Choix(
              formule: formule,
              retenue: choisie?.id == formule.id,
              couleur: couleur,
              jours: jours,
              onTap: () => onChange(formule),
            ),
          ),
      ],
    );
  }
}

class _Choix extends StatelessWidget {
  const _Choix({
    required this.formule,
    required this.retenue,
    required this.couleur,
    required this.jours,
    required this.onTap,
  });

  final Formule formule;
  final bool retenue;
  final Color couleur;
  final int jours;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(8),
      child: Container(
        // Bordure de 2 px sur l'élément retenu, comme le demande la maquette :
        // une teinte de fond seule ne se voit pas en plein soleil.
        constraints: const BoxConstraints(minHeight: ThemeMetho.cibleTactileMin),
        padding: const EdgeInsets.all(Espace.md),
        decoration: BoxDecoration(
          color: retenue ? couleur.withValues(alpha: 0.06) : Couleurs.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(8),
          border: Border.all(
            color: retenue ? couleur : Couleurs.outlineVariant,
            width: retenue ? 2 : 1,
          ),
        ),
        child: Row(
          children: [
            Icon(
              retenue ? Icons.radio_button_checked : Icons.radio_button_unchecked,
              color: retenue ? couleur : Couleurs.outline,
              size: 20,
            ),
            const SizedBox(width: Espace.md),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(formule.libelle,
                      style: textes.bodyLarge?.copyWith(
                          fontWeight: retenue ? FontWeight.w700 : FontWeight.w500)),
                  if (formule.description != null &&
                      formule.description!.isNotEmpty)
                    Padding(
                      padding: const EdgeInsets.only(top: Espace.xs),
                      child: Text(formule.description!, style: textes.labelSmall),
                    ),
                ],
              ),
            ),
            const SizedBox(width: Espace.sm),
            Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(
                  Formats.montant(formule.estimationPour(jours: jours)),
                  style: textes.bodyLarge
                      ?.copyWith(fontWeight: FontWeight.w700, color: couleur),
                ),
                if (formule.estParJour)
                  Text(jours > 1 ? 'pour ${Formats.jours(jours)}' : 'par jour',
                      style: textes.labelSmall),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
