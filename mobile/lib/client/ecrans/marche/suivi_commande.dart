import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/client/depots/depot_commandes.dart';
import 'package:metho_services_mobile/noyau/modeles/commande.dart';
import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/client/notifications/service_notifications.dart';
import 'package:metho_services_mobile/client/ecrans/paiement/paiement.dart';
import 'package:metho_services_mobile/client/depots/depot_paiements.dart';
import 'package:metho_services_mobile/client/widgets/frise_suivi.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/carte_monnaie.dart';
import 'package:metho_services_mobile/noyau/widgets/etat_asynchrone.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Suivi d'une commande Marché, rafraîchi tant qu'elle avance.
///
/// L'écran s'appuie sur [suiviCommandeProvider], qui réinterroge le serveur
/// toutes les vingt secondes et s'arrête de lui-même une fois la commande
/// livrée ou annulée.
class EcranSuiviCommande extends ConsumerStatefulWidget {
  const EcranSuiviCommande({super.key, required this.id});

  final int id;

  @override
  ConsumerState<EcranSuiviCommande> createState() => _EcranSuiviCommandeState();
}

class _EcranSuiviCommandeState extends ConsumerState<EcranSuiviCommande> {
  static const _couleur = Couleurs.poleMarche;

  @override
  void initState() {
    super.initState();

    // Demande l'autorisation au moment où l'on a quelque chose à annoncer,
    // pas au premier lancement : un droit réclamé sans motif se refuse.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      ref.read(serviceNotificationsProvider).demanderLAutorisation();
    });
  }

  /// Annonce le changement d'étape, s'il y en a un.
  void _annoncerSiNouvelleEtape(CommandeDetail commande) {
    final memoire = ref.read(memoireDesEtapesProvider);

    if (!memoire.signaler(commande.id, commande.etape)) return;

    ref.read(serviceNotificationsProvider).annoncerLEtape(
          commandeId: commande.id,
          etape: commande.etape,
        );
  }

  @override
  Widget build(BuildContext context) {
    final suivi = ref.watch(suiviCommandeProvider(widget.id));

    return Scaffold(
      backgroundColor: Couleurs.surface,
      appBar: AppBar(
        title: Text('Commande n°${widget.id}'),
        foregroundColor: Couleurs.onPrimary,
        backgroundColor: Colors.transparent,
        // Le dégradé de l'en-tête se prolonge sous la barre : sans cela, un
        // aplat vert plat surmonterait un dégradé, et la couture se verrait.
        flexibleSpace:
            const DecoratedBox(decoration: BoxDecoration(gradient: Degrades.primaire)),
      ),
      body: EtatAsynchrone(
        valeur: suivi,
        reessayer: () => ref.invalidate(suiviCommandeProvider(widget.id)),
        donnees: (commande) {
          _annoncerSiNouvelleEtape(commande);

          return _contenu(commande);
        },
      ),
    );
  }

  Widget _contenu(CommandeDetail commande) {
    final textes = Theme.of(context).textTheme;
    final situation =
        ref.watch(situationReglementProvider(CleDossier('marche', commande.id)));

    return RefreshIndicator(
      onRefresh: () async {
        ref.invalidate(suiviCommandeProvider(widget.id));
        ref.invalidate(
            situationReglementProvider(CleDossier('marche', commande.id)));
      },
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(Espace.bord),
        children: [
          // --- Où en est-on ------------------------------------------
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(commande.statutLibelle, style: textes.headlineMedium),
                    if (commande.dateCommande != null)
                      Text('Commandée le ${Formats.dateCourte(commande.dateCommande)}',
                          style: textes.labelSmall),
                  ],
                ),
              ),
              if (!commande.etape.estFinale)
                Tooltip(
                  message: 'Actualisé automatiquement',
                  child: Row(
                    children: [
                      Container(
                        height: 8,
                        width: 8,
                        decoration: const BoxDecoration(
                            color: _couleur, shape: BoxShape.circle),
                      ),
                      const SizedBox(width: Espace.xs),
                      Text('en direct', style: textes.labelSmall),
                    ],
                  ),
                ),
            ],
          ),
          const SizedBox(height: Espace.lg),

          // --- Le règlement, s'il est attendu ------------------------
          situation.maybeWhen(
            data: (etat) => etat.bilan.estSolde || etat.bilan.soldeRestant <= 0
                ? const SizedBox.shrink()
                : Padding(
                    padding: const EdgeInsets.only(bottom: Espace.lg),
                    child: _AppelAuReglement(
                      solde: etat.bilan.soldeRestant,
                      enAttente: etat.bilan.totalEnAttente,
                      onPayer: () => context.push(
                        Chemins.paiement,
                        extra: DemandeDePaiement(
                          pole: 'marche',
                          dossierId: commande.id,
                          montant: etat.bilan.soldeRestant,
                          telephone: commande.telephone,
                          intitule: 'Commande n°${commande.id}',
                        ),
                      ),
                    ),
                  ),
            orElse: () => const SizedBox.shrink(),
          ),

          // --- Le chiffre qui compte ----------------------------------
          //
          // Promu tout en haut : « combien me reste-t-il ? » est la question
          // que le client se pose avant toute autre, et il la retrouve sous
          // la forme exacte que son collecteur a sous les yeux.
          if (commande.finances != null) ...[
            CarteMonnaie(
              finances: commande.finances!,
              libelle: 'Monnaie à vous rendre',
            ),
            const SizedBox(height: Espace.md),
          ],

          // --- La frise -----------------------------------------------
          _Carte(
            titre: 'Suivi de la commande',
            enfant: FriseSuivi(etape: commande.etape, couleur: _couleur),
          ),
          const SizedBox(height: Espace.md),

          // --- Le collecteur -------------------------------------------
          if (commande.collecteur != null) ...[
            _Carte(
              titre: 'Votre collecteur',
              enfant: Row(
                children: [
                  CircleAvatar(
                    backgroundColor: _couleur.withValues(alpha: 0.12),
                    child: const Icon(Icons.person_outline, color: _couleur),
                  ),
                  const SizedBox(width: Espace.md),
                  Expanded(
                    child: Text(commande.collecteur!,
                        style: textes.bodyLarge
                            ?.copyWith(fontWeight: FontWeight.w600)),
                  ),
                ],
              ),
            ),
            const SizedBox(height: Espace.md),
          ],

          // --- Le détail du compte -------------------------------------
          //
          // La carte de monnaie donne le solde ; celle-ci explique comment on
          // y arrive, et rappelle que le budget confié reste l'argent du
          // client. Les deux sont nécessaires : le chiffre seul se lit comme
          // une facture.
          if (commande.finances != null) ...[
            _Carte(
              titre: 'Le détail du compte',
              enfant: _Finances(finances: commande.finances!),
            ),
            const SizedBox(height: Espace.md),
          ],

          // --- Les dépenses justifiées ----------------------------------
          if (commande.depenses.isNotEmpty) ...[
            _Carte(
              titre: 'Dépenses (${commande.depenses.length})',
              enfant: Column(
                children: [
                  for (final depense in commande.depenses)
                    Padding(
                      padding: const EdgeInsets.only(bottom: Espace.sm),
                      child: Row(
                        children: [
                          Icon(
                            depense.justificatif
                                ? Icons.receipt_long
                                : Icons.receipt_long_outlined,
                            size: 18,
                            color: depense.justificatif
                                ? _couleur
                                : Couleurs.outlineVariant,
                          ),
                          const SizedBox(width: Espace.sm),
                          Expanded(child: Text(depense.libelle)),
                          Text(Formats.montant(depense.montant),
                              style: textes.bodyMedium
                                  ?.copyWith(fontWeight: FontWeight.w600)),
                        ],
                      ),
                    ),
                  Padding(
                    padding: const EdgeInsets.only(top: Espace.xs),
                    child: Text(
                      'Une icône pleine signale un reçu photographié sur place.',
                      style: textes.labelSmall,
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: Espace.md),
          ],

          // --- La liste et la livraison ---------------------------------
          _Carte(
            titre: 'Ma commande',
            enfant: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(commande.listeCourses, style: textes.bodyMedium),
                const Divider(height: Espace.lg * 1.5),
                _Ligne('Livraison', commande.lieuLivraison ?? '—'),
                _Ligne('Téléphone', commande.telephone ?? '—'),
                if (commande.dateLivraison != null)
                  _Ligne('Livrée le',
                      Formats.dateEtHeure(commande.dateLivraison)),
              ],
            ),
          ),

          const SizedBox(height: Espace.lg),
        ],
      ),
    );
  }
}

/// Bandeau d'appel au règlement.
class _AppelAuReglement extends StatelessWidget {
  const _AppelAuReglement({
    required this.solde,
    required this.enAttente,
    required this.onPayer,
  });

  final int solde;
  final int enAttente;
  final VoidCallback onPayer;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;

    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        color: Couleurs.secondaryFixed,
        borderRadius: BorderRadius.circular(Rayons.carte),
        boxShadow: Ombres.carteTeintee(Couleurs.secondary),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('Reste à régler', style: textes.labelSmall),
          const SizedBox(height: Espace.xs),
          Text(Formats.montant(solde),
              style: textes.headlineMedium
                  ?.copyWith(color: Couleurs.onSecondaryFixed)),
          if (enAttente > 0)
            Padding(
              padding: const EdgeInsets.only(top: Espace.xs),
              child: Text(
                '${Formats.montant(enAttente)} en attente de confirmation par '
                "l'opérateur.",
                style: textes.labelSmall,
              ),
            ),
          const SizedBox(height: Espace.md),
          BoutonDegrade(
            libelle: 'PAYER PAR MOBILE MONEY',
            degrade: Degrades.urgence,
            icone: Icons.smartphone,
            surPression: onPayer,
          ),
        ],
      ),
    );
  }
}

class _Finances extends StatelessWidget {
  const _Finances({required this.finances});

  final FinancesCommande finances;

  @override
  Widget build(BuildContext context) {
    return Column(
      children: [
        _Ligne('Budget confié', Formats.montant(finances.budgetConfie)),
        _Ligne('Dépenses justifiées', Formats.montant(finances.totalDepenses)),
        if (finances.budgetDepasse)
          _Ligne('Complément à régler', Formats.montant(finances.depassement),
              accent: Couleurs.error)
        else
          _Ligne('Monnaie à vous rendre',
              Formats.montant(finances.monnaieARendre),
              accent: Couleurs.poleMarche),
        const Divider(height: Espace.lg),
        _Ligne('Frais de service', Formats.montant(finances.fraisService),
            accent: Couleurs.poleMarche),
        Padding(
          padding: const EdgeInsets.only(top: Espace.sm),
          child: Text(
            'Le budget confié reste votre argent : il est dépensé sur '
            'justificatifs et le reliquat vous est rendu. Seuls les frais de '
            'service rémunèrent l\'agence.',
            style: Theme.of(context).textTheme.labelSmall,
          ),
        ),
      ],
    );
  }
}

class _Ligne extends StatelessWidget {
  const _Ligne(this.libelle, this.valeur, {this.accent});

  final String libelle;
  final String valeur;
  final Color? accent;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 5),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Expanded(
            flex: 2,
            child: Text(libelle,
                style: Theme.of(context).textTheme.labelSmall),
          ),
          Expanded(
            flex: 3,
            child: Text(
              valeur,
              textAlign: TextAlign.right,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                    fontWeight:
                        accent == null ? FontWeight.w500 : FontWeight.w700,
                    color: accent,
                  ),
            ),
          ),
        ],
      ),
    );
  }
}

class _Carte extends StatelessWidget {
  const _Carte({required this.titre, required this.enfant});

  final String titre;
  final Widget enfant;

  @override
  Widget build(BuildContext context) {
    return CarteFlottante(
      enfant: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            titre,
            style: Theme.of(context).textTheme.labelLarge?.copyWith(
                  fontSize: 13,
                  color: Couleurs.onSurfaceVariant,
                ),
          ),
          const SizedBox(height: 14),
          enfant,
        ],
      ),
    );
  }
}
