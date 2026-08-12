import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Frise d'avancement d'une commande.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI TOUTES LES ÉTAPES, ET NON SEULEMENT LA COURANTE
///
///  Afficher « En course » seul répond à « où en est-on ? » mais pas à « et
///  après ? ». Un client qui voit les sept étapes sait combien il en reste,
///  et cesse de rappeler l'agence pour le demander.
///
///  Chaque étape porte son explication : « Affectée » ne veut rien dire pour
///  qui n'a pas le vocabulaire de l'agence.
/// ─────────────────────────────────────────────────────────────────────────
class FriseSuivi extends StatelessWidget {
  const FriseSuivi({super.key, required this.etape, this.couleur = Couleurs.poleMarche});

  final EtapeCommande etape;
  final Color couleur;

  @override
  Widget build(BuildContext context) {
    if (etape == EtapeCommande.annulee) return _Annulee(couleur: couleur);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (var i = 0; i < EtapeCommande.parcours.length; i++)
          _Etape(
            etape: EtapeCommande.parcours[i],
            franchie: EtapeCommande.parcours[i].estAtteinteDepuis(etape),
            courante: EtapeCommande.parcours[i] == etape,
            derniere: i == EtapeCommande.parcours.length - 1,
            couleur: couleur,
          ),
      ],
    );
  }
}

class _Etape extends StatelessWidget {
  const _Etape({
    required this.etape,
    required this.franchie,
    required this.courante,
    required this.derniere,
    required this.couleur,
  });

  final EtapeCommande etape;
  final bool franchie;
  final bool courante;
  final bool derniere;
  final Color couleur;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    // Trois états, trois traitements : franchie (plein), courante (anneau
    // épais), à venir (contour discret). La couleur seule ne suffirait pas en
    // plein soleil — la forme change aussi.
    final teinte = franchie ? couleur : Couleurs.outlineVariant;

    return IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Column(
            children: [
              // L'étape courante est plus grande et porte un halo : c'est le
              // seul point de la frise qu'on doit trouver sans la parcourir.
              Container(
                height: courante ? 28 : 22,
                width: courante ? 28 : 22,
                decoration: BoxDecoration(
                  color: franchie && !courante ? couleur : Colors.transparent,
                  shape: BoxShape.circle,
                  border: Border.all(color: teinte, width: courante ? 3 : 2),
                  boxShadow: courante
                      ? [
                          BoxShadow(
                            color: couleur.withValues(alpha: 0.12),
                            spreadRadius: 6,
                          ),
                        ]
                      : null,
                ),
                child: franchie && !courante
                    ? const Icon(Icons.check, size: 13, color: Colors.white)
                    : (courante
                        ? Center(
                            child: Container(
                              height: 9,
                              width: 9,
                              decoration: BoxDecoration(
                                  color: couleur, shape: BoxShape.circle),
                            ),
                          )
                        : null),
              ),
              if (!derniere)
                Expanded(
                  child: Container(
                    width: 2,
                    margin: const EdgeInsets.symmetric(vertical: 2),
                    color: teinte,
                  ),
                ),
            ],
          ),
          const SizedBox(width: Espace.md),
          Expanded(
            child: Padding(
              padding: EdgeInsets.only(bottom: derniere ? 0 : Espace.lg),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    etape.libelle,
                    style: textes.bodyLarge?.copyWith(
                      fontWeight: courante ? FontWeight.w700 : FontWeight.w500,
                      color: franchie ? Couleurs.onSurface : Couleurs.outline,
                    ),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    etape.explication,
                    style: textes.labelSmall?.copyWith(
                      color: franchie
                          ? Couleurs.onSurfaceVariant
                          : Couleurs.outlineVariant,
                    ),
                  ),
                  if (courante)
                    Padding(
                      padding: const EdgeInsets.only(top: Espace.xs),
                      child: Container(
                        padding: const EdgeInsets.symmetric(
                            horizontal: 8, vertical: 3),
                        decoration: BoxDecoration(
                          color: couleur.withValues(alpha: 0.12),
                          borderRadius: BorderRadius.circular(999),
                        ),
                        child: Text(
                          'En cours',
                          style: textes.labelSmall?.copyWith(
                              color: couleur, fontWeight: FontWeight.w700),
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _Annulee extends StatelessWidget {
  const _Annulee({required this.couleur});

  final Color couleur;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(Espace.md),
      decoration: BoxDecoration(
        color: Couleurs.errorContainer,
        borderRadius: BorderRadius.circular(8),
      ),
      child: Row(
        children: [
          const Icon(Icons.cancel_outlined, color: Couleurs.onErrorContainer),
          const SizedBox(width: Espace.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('Commande annulée',
                    style: Theme.of(context).textTheme.bodyLarge?.copyWith(
                        fontWeight: FontWeight.w700,
                        color: Couleurs.onErrorContainer)),
                Text('Cette commande ne sera pas exécutée.',
                    style: Theme.of(context)
                        .textTheme
                        .labelSmall
                        ?.copyWith(color: Couleurs.onErrorContainer)),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
