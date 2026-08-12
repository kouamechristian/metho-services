import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Les surfaces récurrentes de la maquette.
///
/// Sept écrans répètent les mêmes quatre formes : un en-tête dégradé, une
/// carte blanche flottante, un bouton plein dégradé, une pastille de statut.
/// Les rassembler ici évite qu'un rayon de 18 se glisse là où les six autres
/// écrans en emploient 20 — une dérive qui ne se voit jamais sur un écran
/// isolé, seulement quand on les fait défiler l'un après l'autre.

/// En-tête dégradé, avec sa lueur d'angle.
///
/// La maquette pose sur chaque en-tête un halo radial décalé hors du cadre.
/// C'est ce qui empêche le dégradé de paraître plat sur les grandes surfaces
/// — un aplat de vert sur 280 px de haut fait tache d'imprimerie.
class EnTeteDegrade extends StatelessWidget {
  const EnTeteDegrade({
    super.key,
    required this.degrade,
    required this.enfant,
    this.hauteur,
    this.lueur = Couleurs.primaryFixed,
    this.remplissage =
        const EdgeInsets.fromLTRB(Espace.bord, 22, Espace.bord, 30),
  });

  final LinearGradient degrade;
  final Widget enfant;

  /// Hauteur imposée, si l'en-tête doit en avoir une (écran de connexion).
  /// Sinon il s'ajuste à son contenu.
  final double? hauteur;

  /// Teinte du halo. Menthe sur le vert, orange clair sur l'ardoise.
  final Color lueur;

  final EdgeInsets remplissage;

  @override
  Widget build(BuildContext context) {
    return Container(
      height: hauteur,
      width: double.infinity,
      decoration: BoxDecoration(gradient: degrade),
      child: Stack(
        children: [
          // Décalé hors cadre en haut à droite : seul son quart inférieur
          // gauche entre dans l'en-tête, ce qui produit une lueur d'angle
          // plutôt qu'une bulle posée au milieu.
          Positioned(
            top: -90,
            right: -60,
            child: _Halo(couleur: lueur, diametre: 200),
          ),
          Padding(padding: remplissage, child: enfant),
        ],
      ),
    );
  }
}

class _Halo extends StatelessWidget {
  const _Halo({required this.couleur, required this.diametre});

  final Color couleur;
  final double diametre;

  @override
  Widget build(BuildContext context) {
    return IgnorePointer(
      child: Container(
        height: diametre,
        width: diametre,
        decoration: BoxDecoration(
          shape: BoxShape.circle,
          gradient: RadialGradient(
            colors: [couleur.withValues(alpha: 0.22), couleur.withValues(alpha: 0)],
            stops: const [0, 0.7],
          ),
        ),
      ),
    );
  }
}

/// Carte blanche posée sur le fond de l'écran.
class CarteFlottante extends StatelessWidget {
  const CarteFlottante({
    super.key,
    required this.enfant,
    this.remplissage = const EdgeInsets.all(18),
    this.rayon = Rayons.carte,
    this.teinte,
    this.surPression,
  });

  final Widget enfant;
  final EdgeInsets remplissage;
  final double rayon;

  /// Couleur dont l'ombre s'imprègne. Nulle : ombre neutre.
  final Color? teinte;

  final VoidCallback? surPression;

  @override
  Widget build(BuildContext context) {
    final carte = Container(
      width: double.infinity,
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerLowest,
        borderRadius: BorderRadius.circular(rayon),
        boxShadow: teinte == null ? Ombres.carte : Ombres.carteTeintee(teinte!),
      ),
      padding: remplissage,
      child: enfant,
    );

    if (surPression == null) return carte;

    return Material(
      color: Colors.transparent,
      child: InkWell(
        onTap: surPression,
        borderRadius: BorderRadius.circular(rayon),
        child: carte,
      ),
    );
  }
}

/// Bouton plein à fond dégradé.
///
/// `FilledButton` ne sait pas peindre un dégradé : sa couleur de fond est un
/// `Color`. Le dégradé vit donc sur un conteneur, et l'`InkWell` par-dessus
/// rend l'ondulation au toucher — sans quoi le bouton paraîtrait mort.
class BoutonDegrade extends StatelessWidget {
  const BoutonDegrade({
    super.key,
    required this.libelle,
    required this.degrade,
    this.surPression,
    this.icone,
    this.enChargement = false,
    this.ombreDe,
  });

  final String libelle;
  final LinearGradient degrade;
  final VoidCallback? surPression;
  final IconData? icone;
  final bool enChargement;

  /// Couleur de l'ombre portée. À défaut, la première du dégradé.
  final Color? ombreDe;

  @override
  Widget build(BuildContext context) {
    final actif = surPression != null && !enChargement;
    final teinte = ombreDe ?? degrade.colors.first;

    return Opacity(
      // Un dégradé ne se grise pas comme un aplat : on baisse l'opacité de
      // l'ensemble plutôt que de recalculer chaque extrémité.
      opacity: actif ? 1 : 0.45,
      child: Container(
        height: 52,
        decoration: BoxDecoration(
          gradient: degrade,
          borderRadius: BorderRadius.circular(Rayons.bouton),
          boxShadow: actif ? Ombres.bouton(teinte) : null,
        ),
        child: Material(
          color: Colors.transparent,
          child: InkWell(
            onTap: actif ? surPression : null,
            borderRadius: BorderRadius.circular(Rayons.bouton),
            child: Center(
              child: enChargement
                  ? const SizedBox(
                      height: 20,
                      width: 20,
                      child: CircularProgressIndicator(
                        strokeWidth: 2,
                        color: Couleurs.onPrimary,
                      ),
                    )
                  : Row(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        if (icone != null) ...[
                          Icon(icone, size: 18, color: Couleurs.onPrimary),
                          const SizedBox(width: Espace.sm),
                        ],
                        Flexible(
                          child: Text(
                            libelle,
                            textAlign: TextAlign.center,
                            style: const TextStyle(
                              color: Couleurs.onPrimary,
                              fontSize: 14,
                              fontWeight: FontWeight.w700,
                              letterSpacing: 0.05 * 14,
                            ),
                          ),
                        ),
                      ],
                    ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Pastille de statut : texte court, teinte claire de sa propre couleur.
class Pastille extends StatelessWidget {
  const Pastille({super.key, required this.libelle, required this.couleur, this.eteinte = false});

  final String libelle;
  final Color couleur;

  /// Statut terminal : gris neutre plutôt que la couleur du pôle. Un dossier
  /// clos ne doit pas attirer l'œil autant qu'un dossier en cours.
  final bool eteinte;

  @override
  Widget build(BuildContext context) {
    final fond = eteinte
        ? Couleurs.surfaceContainerHigh
        : couleur.withValues(alpha: 0.12);
    final texte = eteinte ? Couleurs.onSurfaceVariant : couleur;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(
        color: fond,
        borderRadius: BorderRadius.circular(Rayons.pastille),
      ),
      child: Text(
        libelle.toUpperCase(),
        style: TextStyle(
          fontSize: 10,
          fontWeight: FontWeight.w700,
          color: texte,
          letterSpacing: 0.02 * 10,
        ),
      ),
    );
  }
}

/// Carte de liste à liseré vertical coloré.
///
/// Le liseré porte la couleur du pôle sur toute la hauteur : dans une liste
/// qui mélange Marché, Prestations et Location, c'est lui qu'on lit en
/// premier, avant même le titre.
class CarteALisere extends StatelessWidget {
  const CarteALisere({
    super.key,
    required this.degrade,
    required this.enfant,
    this.teinte,
    this.surPression,
    this.attenuee = false,
  });

  final LinearGradient degrade;
  final Widget enfant;
  final Color? teinte;
  final VoidCallback? surPression;

  /// Dossier terminé : la carte s'efface sans disparaître.
  final bool attenuee;

  @override
  Widget build(BuildContext context) {
    final carte = Container(
      decoration: BoxDecoration(
        color: Couleurs.surfaceContainerLowest,
        borderRadius: BorderRadius.circular(Rayons.carteCompacte),
        boxShadow:
            teinte == null ? Ombres.carte : Ombres.carteTeintee(teinte!),
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(Rayons.carteCompacte),
        child: IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Container(width: 5, decoration: BoxDecoration(gradient: degrade)),
              Expanded(
                child: Material(
                  color: Colors.transparent,
                  child: InkWell(
                    onTap: surPression,
                    child: Padding(
                      padding: const EdgeInsets.all(14),
                      child: enfant,
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );

    return attenuee ? Opacity(opacity: 0.62, child: carte) : carte;
  }
}

/// Chevron « allez-y » de la maquette : deux traits, pas une icône pleine.
class Chevron extends StatelessWidget {
  const Chevron({super.key, this.couleur = Couleurs.outlineVariant, this.taille = 16});

  final Color couleur;
  final double taille;

  @override
  Widget build(BuildContext context) {
    return Icon(Icons.chevron_right, size: taille + 6, color: couleur);
  }
}
