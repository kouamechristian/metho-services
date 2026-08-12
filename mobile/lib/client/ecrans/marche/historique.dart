import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/client/depots/depot_commandes.dart';
import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';

/// Historique des commandes Marché.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI SÉPARER « EN COURS » DE « TERMINÉES »
///
///  Les deux ne servent pas au même usage. Une commande en cours se consulte
///  pour savoir où elle en est ; une commande terminée se consulte pour
///  retrouver ce qu'on avait commandé, ou combien on avait payé.
///
///  Mêlées dans une seule liste, les secondes finissent par noyer les
///  premières — et c'est précisément l'inverse de ce qu'on veut au bout de
///  vingt commandes.
/// ─────────────────────────────────────────────────────────────────────────
class EcranHistoriqueCommandes extends ConsumerWidget {
  const EcranHistoriqueCommandes({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final historique = ref.watch(historiqueCommandesProvider);

    return Scaffold(
      appBar: AppBar(
        backgroundColor: Couleurs.poleMarche,
        title: const Text('Mes commandes'),
      ),
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(historiqueCommandesProvider),
        child: EtatAsynchrone(
          valeur: historique,
          reessayer: () => ref.invalidate(historiqueCommandesProvider),
          messageVide: "Vous n'avez encore passé aucune commande.\n"
              'Votre historique apparaîtra ici.',
          donnees: (commandes) {
            final enCours =
                commandes.where((c) => !c.etape.estFinale).toList();
            final terminees =
                commandes.where((c) => c.etape.estFinale).toList();

            return ListView(
              physics: const AlwaysScrollableScrollPhysics(),
              padding: const EdgeInsets.all(Espace.bord),
              children: [
                if (enCours.isNotEmpty) ...[
                  _Titre('En cours', enCours.length),
                  for (final commande in enCours)
                    Padding(
                      padding: const EdgeInsets.only(bottom: Espace.md),
                      child: _CarteCommande(commande: commande),
                    ),
                  const SizedBox(height: Espace.md),
                ],
                if (terminees.isNotEmpty) ...[
                  _Titre('Terminées', terminees.length),
                  for (final commande in terminees)
                    Padding(
                      padding: const EdgeInsets.only(bottom: Espace.md),
                      child: _CarteCommande(commande: commande),
                    ),
                ],
                const SizedBox(height: Espace.lg),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _Titre extends StatelessWidget {
  const _Titre(this.libelle, this.nombre);

  final String libelle;
  final int nombre;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: Espace.sm),
      child: Row(
        children: [
          Text(libelle, style: Theme.of(context).textTheme.labelLarge),
          const SizedBox(width: Espace.sm),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
            decoration: BoxDecoration(
              color: Couleurs.surfaceContainerHigh,
              borderRadius: BorderRadius.circular(999),
            ),
            child: Text('$nombre',
                style: Theme.of(context).textTheme.labelSmall),
          ),
        ],
      ),
    );
  }
}

class _CarteCommande extends StatelessWidget {
  const _CarteCommande({required this.commande});

  final CommandeDetail commande;

  static const _couleur = Couleurs.poleMarche;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;
    final annulee = commande.estAnnulee;
    final teinte = annulee ? Couleurs.error : _couleur;

    return InkWell(
      onTap: () => context.push('${Chemins.suiviCommande}/${commande.id}'),
      borderRadius: BorderRadius.circular(8),
      child: Container(
        padding: const EdgeInsets.all(Espace.md),
        decoration: BoxDecoration(
          color: Couleurs.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(8),
          border: Border.all(color: Couleurs.outlineVariant),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text('Commande n°${commande.id}',
                      style: textes.bodyLarge
                          ?.copyWith(fontWeight: FontWeight.w700)),
                ),
                Container(
                  padding:
                      const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(
                    color: teinte.withValues(alpha: 0.12),
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(commande.statutLibelle,
                      style: textes.labelSmall?.copyWith(
                          color: teinte, fontWeight: FontWeight.w700)),
                ),
              ],
            ),
            const SizedBox(height: Espace.xs),
            Text(Formats.dateCourte(commande.dateCommande),
                style: textes.labelSmall),
            const SizedBox(height: Espace.sm),

            Text(
              commande.listeCourses,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: textes.bodyMedium
                  ?.copyWith(color: Couleurs.onSurfaceVariant),
            ),
            const SizedBox(height: Espace.md),

            Row(
              children: [
                Expanded(
                  child: _Montant(
                    libelle: 'Budget confié',
                    valeur: commande.budgetConfie,
                    // Le budget confié n'est pas un prix : il est rendu en
                    // neutre pour ne pas se lire comme une somme due.
                    accent: Couleurs.onSurfaceVariant,
                  ),
                ),
                Expanded(
                  child: _Montant(
                    libelle: commande.finances?.budgetDepasse ?? false
                        ? 'Complément dû'
                        : 'Monnaie rendue',
                    valeur: commande.finances?.budgetDepasse ?? false
                        ? commande.finances!.depassement
                        : commande.finances?.monnaieARendre,
                    accent: commande.finances?.budgetDepasse ?? false
                        ? Couleurs.error
                        : _couleur,
                  ),
                ),
                Expanded(
                  child: _Montant(
                    libelle: 'Frais',
                    valeur: commande.fraisService,
                    accent: _couleur,
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

class _Montant extends StatelessWidget {
  const _Montant({
    required this.libelle,
    required this.valeur,
    required this.accent,
  });

  final String libelle;
  final int? valeur;
  final Color accent;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(libelle, style: Theme.of(context).textTheme.labelSmall),
        const SizedBox(height: 2),
        Text(
          Formats.montant(valeur),
          style: Theme.of(context)
              .textTheme
              .bodyMedium
              ?.copyWith(fontWeight: FontWeight.w700, color: accent),
        ),
      ],
    );
  }
}
