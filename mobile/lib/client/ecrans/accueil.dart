import 'dart:math' as maths;

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/client/depots/depot_dossiers.dart';
import 'package:metho_services_mobile/client/navigation/routeur.dart';
import 'package:metho_services_mobile/noyau/auth/controleur_session.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/noyau/widgets/menu_compte.dart';
import 'package:metho_services_mobile/noyau/widgets/surfaces.dart';

/// Accueil client : les trois pôles, et le raccourci vers ses dossiers.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI LES PÔLES D'ABORD, ET LES DOSSIERS ENSUITE
///
///  Un client ouvre l'application pour **demander quelque chose** bien plus
///  souvent que pour consulter un dossier — il a en moyenne un dossier en
///  cours, et une envie de commander à chaque fois qu'il ouvre.
///
///  Les trois pôles occupent donc l'écran, et le suivi tient dans une carte
///  posée sur l'en-tête, qui ne s'affiche que s'il y a quelque chose à suivre.
/// ─────────────────────────────────────────────────────────────────────────
class EcranAccueil extends ConsumerWidget {
  const EcranAccueil({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final dossiers = ref.watch(mesDossiersProvider);
    final textes = Theme.of(context).textTheme;

    return Scaffold(
      backgroundColor: Couleurs.surface,
      body: RefreshIndicator(
        onRefresh: () async => ref.invalidate(mesDossiersProvider),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: EdgeInsets.zero,
          children: [
            _EnTete(dossiers: dossiers),
            Padding(
              padding: const EdgeInsets.fromLTRB(
                  Espace.bord, Espace.lg, Espace.bord, Espace.lg * 1.5),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    'NOS SERVICES',
                    style: textes.labelLarge?.copyWith(
                      fontSize: 13,
                      color: Couleurs.onSurfaceVariant,
                      letterSpacing: 0.03 * 13,
                    ),
                  ),
                  const SizedBox(height: 12),

                  // Les trois cartes sont très légèrement désaxées, en
                  // alternance. C'est ce qui empêche la pile de paraître
                  // imprimée ; l'angle reste sous le demi-degré, assez pour
                  // que l'œil le sente sans jamais lire « de travers ».
                  _CartePole(
                    code: 'marche',
                    icone: Icons.shopping_basket_outlined,
                    titre: 'Marché',
                    accroche: 'On fait vos courses, vous gardez le contrôle',
                    texte: 'Vous confiez une liste et un budget. Un collecteur '
                        'achète, rapporte les justificatifs et vous rend la '
                        'monnaie.',
                    action: 'Commander mes courses',
                    inclinaison: -0.3,
                    surPression: () => context.push(Chemins.commandeMarche),
                  ),
                  const SizedBox(height: 14),

                  _CartePole(
                    code: 'prestation',
                    icone: Icons.videocam_outlined,
                    titre: 'Prestations',
                    accroche: 'Communication, image et audiovisuel',
                    texte: 'Couverture d\'événement, reportage photo, montage '
                        'vidéo, infographie. Devis chiffré immédiatement.',
                    action: 'Demander un devis',
                    inclinaison: 0.3,
                    surPression: () => context.push(Chemins.demandePrestation),
                  ),
                  const SizedBox(height: 14),

                  _CartePole(
                    code: 'location',
                    icone: Icons.directions_car_outlined,
                    titre: 'Location',
                    accroche: 'Des véhicules, avec ou sans chauffeur',
                    texte: 'Berlines, pick-up, minibus. Indiquez vos dates : '
                        'nous vérifions la disponibilité sur toute la période.',
                    action: 'Réserver un véhicule',
                    inclinaison: -0.2,
                    surPression: () => context.push(Chemins.reservation),
                  ),

                  const SizedBox(height: Espace.lg),
                  Row(
                    children: [
                      Expanded(
                        child: _BoutonSecondaire(
                          libelle: 'Mes dossiers',
                          surPression: () => context.push(Chemins.mesDossiers),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: _BoutonSecondaire(
                          libelle: 'Historique',
                          surPression: () =>
                              context.push(Chemins.historiqueCommandes),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// En-tête vert : salutation, avatar, et la carte des dossiers en cours.
class _EnTete extends ConsumerWidget {
  const _EnTete({required this.dossiers});

  final AsyncValue<List<dynamic>> dossiers;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final profil = ref.watch(profilProvider);
    final prenom = profil?.utilisateur.prenom ?? '';

    return EnTeteDegrade(
      degrade: Degrades.primaire,
      remplissage: const EdgeInsets.fromLTRB(Espace.bord, 8, Espace.bord, 30),
      enfant: SafeArea(
        bottom: false,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    'Bonjour $prenom'.trim(),
                    style: const TextStyle(
                      fontSize: 22,
                      fontWeight: FontWeight.w800,
                      color: Couleurs.onPrimary,
                    ),
                  ),
                ),
                const MenuCompte(surFondSombre: true),
              ],
            ),
            const SizedBox(height: Espace.xs),
            Text(
              'Que pouvons-nous faire pour vous ?',
              style: TextStyle(
                fontSize: 13,
                color: Couleurs.primaryFixed.withValues(alpha: 0.9),
              ),
            ),

            // Muette tant qu'il n'y a rien à suivre : une carte « 0 dossier »
            // n'apprend rien et occupe la meilleure place de l'écran.
            dossiers.maybeWhen(
              data: (liste) => liste.isEmpty
                  ? const SizedBox.shrink()
                  : Padding(
                      padding: const EdgeInsets.only(top: Espace.md + 4),
                      child: _CarteDossiersEnCours(
                        nombre: liste.length,
                        surPression: () => context.push(Chemins.mesDossiers),
                      ),
                    ),
              orElse: () => const SizedBox.shrink(),
            ),
          ],
        ),
      ),
    );
  }
}

/// La carte blanche qui flotte sur le vert.
class _CarteDossiersEnCours extends StatelessWidget {
  const _CarteDossiersEnCours({
    required this.nombre,
    required this.surPression,
  });

  final int nombre;
  final VoidCallback surPression;

  @override
  Widget build(BuildContext context) {
    return Container(
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerLowest,
        borderRadius: BorderRadius.circular(Rayons.carteCompacte),
        boxShadow: Ombres.flottant(Couleurs.primarySombre),
      ),
      child: Material(
        color: Colors.transparent,
        child: InkWell(
          onTap: surPression,
          borderRadius: BorderRadius.circular(Rayons.carteCompacte),
          child: Padding(
            padding: const EdgeInsets.all(Espace.md),
            child: Row(
              children: [
                Container(
                  height: 34,
                  width: 34,
                  decoration: BoxDecoration(
                    gradient: Degrades.primaire,
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: const Icon(Icons.folder_open_outlined,
                      size: 18, color: Couleurs.onPrimary),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: Text(
                    '$nombre dossier${nombre > 1 ? 's' : ''} en cours',
                    style: const TextStyle(
                      fontSize: 14,
                      fontWeight: FontWeight.w700,
                      color: Couleurs.onSurface,
                    ),
                  ),
                ),
                const Chevron(couleur: Couleurs.primary),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _CartePole extends StatelessWidget {
  const _CartePole({
    required this.code,
    required this.icone,
    required this.titre,
    required this.accroche,
    required this.texte,
    required this.action,
    required this.inclinaison,
    required this.surPression,
  });

  /// Code API du pôle : `marche`, `prestation`, `location`. C'est lui qui
  /// porte la couleur, plutôt qu'une couleur passée à la main — le jour où la
  /// palette d'un pôle change, elle change ici pour tout le monde.
  final String code;

  final IconData icone;
  final String titre;
  final String accroche;
  final String texte;
  final String action;

  /// Désaxement, en degrés.
  final double inclinaison;

  final VoidCallback surPression;

  @override
  Widget build(BuildContext context) {
    final textes = Theme.of(context).textTheme;
    final couleur = Couleurs.pole(code);

    return Transform.rotate(
      angle: inclinaison * maths.pi / 180,
      child: Container(
        clipBehavior: Clip.antiAlias,
        decoration: BoxDecoration(
          color: Couleurs.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(Rayons.carte),
          boxShadow: Ombres.carteTeintee(couleur),
        ),
        child: Material(
          color: Colors.transparent,
          child: InkWell(
            onTap: surPression,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                // Bandeau dégradé : l'œil situe le pôle avant de lire le titre.
                Container(
                  decoration: BoxDecoration(gradient: Degrades.pole(code)),
                  padding: const EdgeInsets.fromLTRB(18, 16, 18, 16),
                  child: Row(
                    children: [
                      Container(
                        height: 30,
                        width: 30,
                        decoration: BoxDecoration(
                          color: Colors.white.withValues(alpha: 0.92),
                          borderRadius: BorderRadius.circular(9),
                        ),
                        child: Icon(icone, size: 18, color: couleur),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              titre,
                              style: const TextStyle(
                                fontSize: 16.5,
                                fontWeight: FontWeight.w700,
                                color: Couleurs.onPrimary,
                              ),
                            ),
                            const SizedBox(height: 2),
                            Text(
                              accroche,
                              style: TextStyle(
                                fontSize: 11,
                                color: Colors.white.withValues(alpha: 0.85),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.fromLTRB(18, 14, 18, 16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        texte,
                        style: textes.bodyMedium?.copyWith(
                          fontSize: 12.5,
                          height: 1.5,
                          color: Couleurs.onSurfaceVariant,
                        ),
                      ),
                      const SizedBox(height: 10),
                      Row(
                        children: [
                          Flexible(
                            child: Text(
                              action,
                              style: TextStyle(
                                fontSize: 13,
                                fontWeight: FontWeight.w700,
                                color: couleur,
                              ),
                            ),
                          ),
                          const SizedBox(width: 6),
                          Icon(Icons.arrow_forward, size: 15, color: couleur),
                        ],
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Bouton cerné, pour les destinations secondaires.
class _BoutonSecondaire extends StatelessWidget {
  const _BoutonSecondaire({required this.libelle, required this.surPression});

  final String libelle;
  final VoidCallback surPression;

  @override
  Widget build(BuildContext context) {
    return SizedBox(
      height: 46,
      child: OutlinedButton(
        onPressed: surPression,
        style: OutlinedButton.styleFrom(
          minimumSize: const Size.fromHeight(46),
          padding: EdgeInsets.zero,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(Rayons.controle),
          ),
          side: const BorderSide(color: Couleurs.primary, width: 1.5),
          foregroundColor: Couleurs.primary,
          textStyle: const TextStyle(
            fontSize: 12.5,
            fontWeight: FontWeight.w700,
          ),
        ),
        child: Text(libelle),
      ),
    );
  }
}
